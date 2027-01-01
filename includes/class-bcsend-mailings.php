<?php
/**
 * Newsletters sent by Beacon itself (Amazon SES).
 *
 * A mailing is prepared once, its recipients are written to the sends table,
 * and a background job works through them. Each recipient's row is claimed
 * before sending, so an interrupted run can never send somebody a second copy:
 * a row whose outcome is not known is marked "unknown" and left alone.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Table names are prefix + literal; IN lists use generated placeholders.

/**
 * Class Bcsend_Mailings
 */
class Bcsend_Mailings {

	/**
	 * Beacon's own mailing IDs start here. Smaller IDs are Brevo's.
	 */
	const FIRST_ID = 1000000000;

	/**
	 * Background job hook.
	 */
	const BATCH_HOOK = 'bcsend_mailing_batch';

	/**
	 * Seconds one run may send for. Many sites run their timer every five
	 * minutes, so a run has to get a good part of the list done.
	 */
	const RUN_TIME = 100;

	/**
	 * Seconds after which a run that stopped reporting counts as interrupted.
	 * Longer than one send can take.
	 */
	const LOCK_TIME = 90;

	/**
	 * Failures in a row after which a mailing pauses.
	 */
	const PAUSE_AFTER = 8;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::BATCH_HOOK, array( __CLASS__, 'process' ) );
		add_action( Bcsend_Subscriber_Ingest::RETRY_HOOK, array( __CLASS__, 'resume_stalled' ) );
		add_action( 'bcsend_daily_cleanup', array( __CLASS__, 'prune' ) );
	}

	/**
	 * Full table name.
	 *
	 * @param string $name mailings or sends.
	 * @return string
	 */
	private static function table( $name ) {
		return Bcsend_Contacts::table( $name );
	}

	/**
	 * Mailing row.
	 *
	 * @param int $id Mailing ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$table = self::table( 'mailings' );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
	}

	/**
	 * Create a mailing, or replace the content of one that has not started.
	 *
	 * @param array $data Campaign data: name, subject, htmlContent, replyTo, recipients.listIds.
	 * @param int   $id   Existing mailing.
	 * @return array|WP_Error Array with id.
	 */
	public static function save( $data, $id = 0 ) {
		global $wpdb;

		$table    = self::table( 'mailings' );
		$mailing  = $id ? self::get( $id ) : null;
		$prepared = self::prepare_html(
			isset( $data['htmlContent'] ) ? (string) $data['htmlContent'] : '',
			$mailing ? (array) json_decode( (string) $mailing['links_json'], true ) : array()
		);
		$row      = array(
			'name'          => isset( $data['name'] ) ? substr( (string) $data['name'], 0, 255 ) : '',
			'subject'       => isset( $data['subject'] ) ? (string) $data['subject'] : '',
			'html_content'  => $prepared['html'],
			'links_json'    => wp_json_encode( $prepared['links'] ),
			'reply_to'      => ! empty( $data['replyTo'] ) && is_email( $data['replyTo'] ) ? $data['replyTo'] : '',
			'list_ids_json' => wp_json_encode( isset( $data['recipients']['listIds'] ) ? array_map( 'intval', $data['recipients']['listIds'] ) : array() ),
		);

		if ( $id ) {
			if ( ! $mailing || ! in_array( $mailing['status'], array( 'draft', 'paused' ), true ) ) {
				return new WP_Error( 'bcsend_mailing_locked', __( 'This newsletter was already sent or is being sent. Make a new one to send it again.', 'beacon-campaign-sender' ) );
			}

			// After a pause, everyone who did not get it yet gets the corrected version.
			if ( false === $wpdb->update( $table, $row, array( 'id' => (int) $id ) ) ) {
				return new WP_Error( 'bcsend_storage_failed', __( 'The newsletter could not be saved.', 'beacon-campaign-sender' ) );
			}
			return array( 'id' => (int) $id );
		}

		$row['status']     = 'draft';
		$row['created_at'] = Bcsend_Contacts::now();
		$highest           = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		if ( $highest < self::FIRST_ID ) {
			$row['id'] = self::FIRST_ID;
		}

		if ( ! $wpdb->insert( $table, $row ) ) {
			return new WP_Error( 'bcsend_storage_failed', __( 'The newsletter could not be saved.', 'beacon-campaign-sender' ) );
		}

		return array( 'id' => (int) $wpdb->insert_id );
	}

	/**
	 * Start sending: write down who gets it, then send in the background.
	 *
	 * @param int $id Mailing ID.
	 * @return array|WP_Error
	 */
	public static function start( $id ) {
		global $wpdb;

		$mailing = self::get( $id );
		if ( ! $mailing ) {
			return new WP_Error( 'bcsend_mailing_missing', __( 'Newsletter not found.', 'beacon-campaign-sender' ) );
		}

		$table = self::table( 'mailings' );
		$sends = self::table( 'sends' );

		if ( ! get_option( 'bcsend_ses_reports_on' ) ) {
			return new WP_Error( 'bcsend_no_reports', __( 'Connect the bounce and complaint reports first (Beacon > Settings > Email Service). Without them Beacon would keep writing to people who reported the newsletter as spam.', 'beacon-campaign-sender' ) );
		}

		// Only one request can move it on.
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'preparing', started_at = %s, last_error = NULL, failures = 0 WHERE id = %d AND status IN ('draft', 'paused')", Bcsend_Contacts::now(), (int) $id ) );
		if ( 1 !== $claimed ) {
			return new WP_Error( 'bcsend_mailing_locked', __( 'This newsletter was already sent or is being sent.', 'beacon-campaign-sender' ) );
		}

		// After a pause or a crash: write the list down again. People who got it, or may have, keep their row and are never added twice.
		$wpdb->query( $wpdb->prepare( "UPDATE {$sends} SET status = 'unknown', error_message = 'Interrupted; not sent again.' WHERE mailing_id = %d AND status = 'sending'", (int) $id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$sends} WHERE mailing_id = %d AND status IN ('queued', 'failed', 'skipped')", (int) $id ) );

		$list_ids = array_filter( array_map( 'intval', (array) json_decode( (string) $mailing['list_ids_json'], true ) ) );
		if ( ! empty( $list_ids ) ) {
			$contacts = self::table( 'contacts' );
			$links    = self::table( 'list_contacts' );
			$blocked  = self::table( 'suppressions' );
			$marks    = implode( ',', array_fill( 0, count( $list_ids ), '%d' ) );
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$sends} (mailing_id, contact_id, email, status, created_at)
					SELECT DISTINCT %d, c.id, c.email, 'queued', %s FROM {$contacts} c
					INNER JOIN {$links} lc ON lc.contact_id = c.id
					LEFT JOIN {$blocked} s ON s.email = c.email
					WHERE lc.list_id IN ({$marks}) AND c.email_blocked = 0 AND s.email IS NULL",
					array_merge( array( (int) $id, Bcsend_Contacts::now() ), $list_ids )
				)
			);
		}

		$counts = self::counts( $id );
		if ( ! $counts['queued'] && ( $counts['sent'] || $counts['unknown'] ) ) {
			// It was paused at the very end: everybody was already served.
			self::finish( $id );
			return array( 'id' => (int) $id );
		}
		if ( ! $counts['queued'] ) {
			$wpdb->update( $table, array( 'status' => 'draft' ), array( 'id' => (int) $id ) );
			return new WP_Error( 'bcsend_no_recipients', __( 'Nobody on this list can receive the newsletter. The list is empty, everyone on it has unsubscribed, or they are customers or members who are not newsletter contacts yet. Add people who asked for the newsletter under Contacts.', 'beacon-campaign-sender' ) );
		}

		$wpdb->update(
			$table,
			array(
				'status'     => 'sending',
				'recipients' => array_sum( $counts ),
			),
			array(
				'id'     => (int) $id,
				'status' => 'preparing',
			)
		);
		self::schedule( $id );

		return array( 'id' => (int) $id );
	}

	/**
	 * Plan the next background run.
	 *
	 * Uses WordPress's own timer, not Action Scheduler: that also starts jobs from
	 * short background requests, which some web hosts stop halfway.
	 *
	 * @param int $id    Mailing ID.
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private static function schedule( $id, $delay = 0 ) {
		$args = array( (int) $id );

		wp_clear_scheduled_hook( self::BATCH_HOOK, $args );
		wp_schedule_single_event( time() + $delay, self::BATCH_HOOK, $args );
	}

	/**
	 * Restart mailings whose background job got lost. Runs every five minutes.
	 *
	 * @return void
	 */
	public static function resume_stalled() {
		global $wpdb;

		$table = self::table( 'mailings' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'sending' AND (locked_until IS NULL OR locked_until < %s)", Bcsend_Contacts::now() ) );
		foreach ( (array) $ids as $id ) {
			if ( ! wp_next_scheduled( self::BATCH_HOOK, array( (int) $id ) ) ) {
				self::schedule( $id );
			}
		}

		// Interrupted while the recipients were being written down: nothing was sent yet.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'preparing' AND started_at < %s", gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) );
		foreach ( (array) $ids as $id ) {
			self::pause( (int) $id, __( 'Interrupted before it started.', 'beacon-campaign-sender' ) );
		}
	}

	/**
	 * Send for a while, then plan the next run.
	 *
	 * @param int $id Mailing ID.
	 * @return void
	 */
	public static function process( $id ) {
		global $wpdb;

		$id       = (int) $id;
		$table    = self::table( 'mailings' );
		$sends    = self::table( 'sends' );
		$contacts = self::table( 'contacts' );
		$blocked  = self::table( 'suppressions' );

		$locked = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET locked_until = %s WHERE id = %d AND status = 'sending' AND (locked_until IS NULL OR locked_until < %s)",
				gmdate( 'Y-m-d H:i:s', time() + self::LOCK_TIME ),
				$id,
				Bcsend_Contacts::now()
			)
		);
		if ( 1 !== $locked ) {
			return;
		}
		$renewed = time();

		// In case the web host stops this run halfway: the next one is already planned.
		self::schedule( $id, self::LOCK_TIME + 5 );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::RUN_TIME + 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A long background run.
		}

		// Left over from a run that died in the middle of a send.
		$wpdb->query( $wpdb->prepare( "UPDATE {$sends} SET status = 'unknown', error_message = 'Interrupted; not sent again.' WHERE mailing_id = %d AND status = 'sending'", $id ) );

		$mailing = self::get( $id );
		if ( ! $mailing ) {
			// The database did not answer; the five-minute check starts it again.
			return;
		}
		$client   = new Bcsend_Ses_Client();
		$pause    = 1 / $client->max_send_rate();
		$failures = (int) $mailing['failures'];
		/**
		 * Filters how many seconds one background run sends newsletters. Lower it when the web host stops long jobs.
		 *
		 * @param int $seconds Seconds.
		 */
		$ends_at = time() + max( 10, (int) apply_filters( 'bcsend_newsletter_run_time', self::RUN_TIME ) );
		$delay   = 0;
		$error   = '';

		while ( time() < $ends_at ) {
			// Somebody pressed Stop Sending, or Beacon was switched off.
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $id ) );
			if ( null !== $status && 'sending' !== $status ) {
				return;
			}

			if ( time() - $renewed >= 5 ) {
				$renewed = time();
				$wpdb->update( $table, array( 'locked_until' => gmdate( 'Y-m-d H:i:s', $renewed + self::LOCK_TIME ) ), array( 'id' => $id ) );
			}

			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT s.id, s.email, s.contact_id, c.id AS known_contact, c.attributes_json, c.email_blocked, b.email AS suppressed
					FROM {$sends} s LEFT JOIN {$contacts} c ON c.id = s.contact_id LEFT JOIN {$blocked} b ON b.email = s.email
					WHERE s.mailing_id = %d AND s.status = 'queued' ORDER BY s.id LIMIT 1",
					$id
				),
				ARRAY_A
			);
			if ( ! $row ) {
				// A database hiccup looks the same as "nobody left", so count before closing.
				$left = '' === (string) $wpdb->last_error ? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sends} WHERE mailing_id = %d AND status = 'queued'", $id ) ) : null;
				if ( '0' === (string) $left ) {
					self::finish( $id );
					return;
				}
				$error = 'The database did not answer.';
				$delay = MINUTE_IN_SECONDS;
				break;
			}

			// Unsubscribed, or removed, since the newsletter started.
			if ( ! $row['known_contact'] || $row['email_blocked'] || $row['suppressed'] || ! self::may_send_to( $row['email'] ) ) {
				self::mark( $row['id'], 'skipped' );
				continue;
			}

			if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE {$sends} SET status = 'sending' WHERE id = %d AND status = 'queued'", (int) $row['id'] ) ) ) {
				continue;
			}

			$began  = microtime( true );
			$result = $client->send( self::personalize( $mailing, $row ), 1 );

			if ( ! is_wp_error( $result ) ) {
				self::mark( $row['id'], 'sent', '', $result['messageId'] );
				$failures = 0;
				usleep( (int) ( 1000000 * max( 0, $pause - ( microtime( true ) - $began ) ) ) );
				continue;
			}

			$error = $result->get_error_message();
			$kind  = Bcsend_Ses_Client::kind( $result );
			++$failures;

			if ( 'lost' === $kind ) {
				// It may have gone out, so it is not tried again.
				self::mark( $row['id'], 'unknown', $error );
			} elseif ( 'recipient' === $kind ) {
				self::mark( $row['id'], 'failed', $error );
			} else {
				self::mark( $row['id'], 'queued' );
				if ( 'throttle' === $kind ) {
					$failures = 0;
					$pause   *= 2;
					if ( $pause > 5 ) {
						$delay = MINUTE_IN_SECONDS;
						break;
					}
					usleep( (int) ( 1000000 * $pause ) );
				} elseif ( 'quota' === $kind ) {
					$failures = 0;
					$delay    = HOUR_IN_SECONDS;
					break;
				} elseif ( 'account' === $kind ) {
					self::pause( $id, $error );
					return;
				} else {
					$delay = 5 * MINUTE_IN_SECONDS;
				}
			}

			if ( $failures >= self::PAUSE_AFTER ) {
				self::pause( $id, $error );
				return;
			}

			if ( $delay ) {
				break;
			}
		}

		$wpdb->update(
			$table,
			array(
				'locked_until' => null,
				'failures'     => $failures,
				'last_error'   => '' !== $error ? $error : null,
			),
			array(
				'id'     => $id,
				'status' => 'sending',
			)
		);
		self::schedule( $id, $delay );

		// WordPress's timer only runs when somebody visits, and a quiet site may wait hours for that.
		if ( ! $delay && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
	}

	/**
	 * Stop a newsletter that is being sent. An email already on its way still arrives.
	 *
	 * @param int $id Mailing ID.
	 * @return true|WP_Error
	 */
	public static function stop( $id ) {
		$mailing = $id >= self::FIRST_ID ? self::get( $id ) : null;
		if ( ! $mailing || ! in_array( $mailing['status'], array( 'preparing', 'sending' ), true ) ) {
			return new WP_Error( 'bcsend_not_sending', __( 'This newsletter is not being sent any more.', 'beacon-campaign-sender' ) );
		}

		self::pause( (int) $id, __( 'Somebody pressed Stop Sending. Send Now goes on with the people who did not get it yet.', 'beacon-campaign-sender' ) );

		return true;
	}

	/**
	 * Pause everything that is being sent, so nothing goes out by surprise when the plugin is switched on again.
	 *
	 * @return void
	 */
	public static function pause_all() {
		global $wpdb;

		$table = self::table( 'mailings' );
		foreach ( (array) $wpdb->get_col( "SELECT id FROM {$table} WHERE status IN ('preparing', 'sending')" ) as $id ) {
			self::pause( (int) $id, __( 'Beacon was switched off while this newsletter was being sent.', 'beacon-campaign-sender' ) );
		}
		wp_unschedule_hook( self::BATCH_HOOK );
	}

	/**
	 * Whether this site may write to an address. Test sites use the filter to
	 * keep newsletters away from real people.
	 *
	 * @param string $email Address.
	 * @return bool
	 */
	private static function may_send_to( $email ) {
		/**
		 * Filters whether a newsletter may be sent to an address.
		 *
		 * @param bool   $allowed Allowed.
		 * @param string $email   Address.
		 */
		return (bool) apply_filters( 'bcsend_newsletter_recipient_allowed', true, $email );
	}

	/**
	 * Record the outcome for one recipient.
	 *
	 * @param int    $send_id    Row ID.
	 * @param string $status     Status.
	 * @param string $error      Error message.
	 * @param string $message_id SES message ID.
	 * @return void
	 */
	private static function mark( $send_id, $status, $error = '', $message_id = '' ) {
		global $wpdb;

		$data = array(
			'status'        => $status,
			'error_message' => '' !== $error ? substr( $error, 0, 500 ) : null,
		);
		if ( 'sent' === $status ) {
			$data['message_id'] = substr( $message_id, 0, 100 );
			$data['sent_at']    = Bcsend_Contacts::now();
		}
		$wpdb->update( self::table( 'sends' ), $data, array( 'id' => (int) $send_id ) );
	}

	/**
	 * Close a finished mailing, and tell its campaign who was missed.
	 *
	 * @param int $id Mailing ID.
	 * @return void
	 */
	private static function finish( $id ) {
		global $wpdb;

		$wpdb->update(
			self::table( 'mailings' ),
			array(
				'status'       => 'sent',
				'locked_until' => null,
				'completed_at' => Bcsend_Contacts::now(),
			),
			array( 'id' => (int) $id )
		);
		wp_clear_scheduled_hook( self::BATCH_HOOK, array( (int) $id ) );

		$counts = self::counts( $id );
		$missed = array();
		if ( $counts['failed'] ) {
			/* translators: %d: number of people */
			$missed[] = sprintf( _n( '%d person did not get it, because Amazon refused the address.', '%d people did not get it, because Amazon refused the address.', $counts['failed'], 'beacon-campaign-sender' ), $counts['failed'] );
		}
		if ( $counts['unknown'] ) {
			/* translators: %d: number of people */
			$missed[] = sprintf( _n( '%d person may not have got it: the connection broke while sending. Beacon does not send it again, so nobody gets it twice.', '%d people may not have got it: the connection broke while sending. Beacon does not send it again, so nobody gets it twice.', $counts['unknown'], 'beacon-campaign-sender' ), $counts['unknown'] );
		}
		$wpdb->update( $wpdb->prefix . 'bcsend_campaigns', array( 'last_error' => $missed ? implode( ' ', $missed ) : null ), array( 'brevo_campaign_id' => (int) $id ) );
		Bcsend_Logger::log( 'campaign_send', 'Newsletter finished', wp_json_encode( array( 'mailing_id' => (int) $id ) + $counts ), $missed ? 'warning' : 'info' );
	}

	/**
	 * Pause a mailing and show its campaign as failed, so it can be sent on
	 * once the problem is solved. Only people who did not get it yet will.
	 *
	 * @param int    $id    Mailing ID.
	 * @param string $error What went wrong.
	 * @return void
	 */
	private static function pause( $id, $error ) {
		global $wpdb;

		$wpdb->update(
			self::table( 'mailings' ),
			array(
				'status'       => 'paused',
				'locked_until' => null,
				'last_error'   => $error,
			),
			array( 'id' => (int) $id )
		);
		wp_clear_scheduled_hook( self::BATCH_HOOK, array( (int) $id ) );

		$counts  = self::counts( $id );
		$message = sprintf(
			/* translators: 1: number sent, 2: number waiting, 3: error message */
			__( 'Sending paused after %1$d emails, %2$d still waiting: %3$s', 'beacon-campaign-sender' ),
			$counts['sent'],
			$counts['queued'],
			$error
		);
		$wpdb->update(
			$wpdb->prefix . 'bcsend_campaigns',
			array(
				'status'       => 'failed',
				'email_status' => 'failed',
				'last_error'   => $message,
			),
			array( 'brevo_campaign_id' => (int) $id )
		);
		Bcsend_Logger::log( 'campaign_send', $message, wp_json_encode( array( 'mailing_id' => (int) $id ) ), 'error' );
	}

	/**
	 * Address behind an unsubscribe link, also when the contact was deleted since.
	 *
	 * @param int $id         Mailing ID.
	 * @param int $contact_id Contact ID.
	 * @return string '' when it is not known any more.
	 */
	public static function address_of( $id, $contact_id ) {
		global $wpdb;

		$contact = Bcsend_Contacts::find_by_id( $contact_id );
		if ( $contact ) {
			return $contact['email'];
		}

		$sends = self::table( 'sends' );

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$sends} WHERE mailing_id = %d AND contact_id = %d", (int) $id, (int) $contact_id ) );
	}

	/**
	 * How far a newsletter is, while it is still being sent.
	 *
	 * @param int $id Mailing ID.
	 * @return string '' when it is finished, or was sent by Brevo.
	 */
	public static function progress( $id ) {
		$mailing = $id >= self::FIRST_ID ? self::get( $id ) : null;
		if ( ! $mailing || ! in_array( $mailing['status'], array( 'preparing', 'sending' ), true ) ) {
			return '';
		}

		$counts = self::counts( $id );
		$due    = wp_next_scheduled( self::BATCH_HOOK, array( (int) $id ) );
		if ( $due && $due < time() - 15 * MINUTE_IN_SECONDS ) {
			/* translators: 1: number sent, 2: number of people */
			return sprintf( __( '%1$d of %2$d sent, but WordPress\'s timer (WP-Cron) has not run for more than 15 minutes. Ask your web host to call wp-cron.php every five minutes.', 'beacon-campaign-sender' ), $counts['sent'], array_sum( $counts ) );
		}

		/* translators: 1: number sent, 2: number of people */
		return sprintf( __( '%1$d of %2$d sent. The rest follows in the background.', 'beacon-campaign-sender' ), $counts['sent'], array_sum( $counts ) );
	}

	/**
	 * Recipients per status.
	 *
	 * @param int $id Mailing ID.
	 * @return array
	 */
	public static function counts( $id ) {
		global $wpdb;

		$sends  = self::table( 'sends' );
		$counts = array_fill_keys( array( 'queued', 'sending', 'sent', 'failed', 'skipped', 'unknown' ), 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$sends} WHERE mailing_id = %d GROUP BY status", (int) $id ), ARRAY_A ) as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Report in the shape Beacon's analytics already read from Brevo.
	 *
	 * @param int $id Mailing ID.
	 * @return array|null Null when this site has no such mailing.
	 */
	public static function stats( $id ) {
		global $wpdb;

		$mailing = self::get( $id );
		if ( ! $mailing ) {
			return null;
		}
		if ( ! empty( $mailing['stats_json'] ) ) {
			$stats = json_decode( $mailing['stats_json'], true );
			return is_array( $stats ) ? $stats : array();
		}

		$sends = self::table( 'sends' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(status = 'sent'), 0) AS sent,
					COALESCE(SUM(status = 'sent' AND bounce_type = 'hard'), 0) AS hardBounces,
					COALESCE(SUM(status = 'sent' AND bounce_type IN ('soft', 'dead')), 0) AS softBounces,
					COALESCE(SUM(status = 'sent' AND bounce_type = 'auto'), 0) AS autoReplies,
					COALESCE(SUM(status = 'sent' AND bounce_type = 'unclear' AND opened_at IS NULL AND complained_at IS NULL), 0) AS unclear,
					COUNT(complained_at) AS complaints, COUNT(opened_at) AS uniqueViews,
					COUNT(clicked_at) AS uniqueClicks, COUNT(unsubscribed_at) AS unsubscriptions
				FROM {$sends} WHERE mailing_id = %d",
				(int) $id
			),
			ARRAY_A
		);
		$row   = array_map( 'intval', (array) $row );

		// An automatic reply proves delivery, and so does opening. What Amazon could not explain is not counted as delivered, but not as a bounce either.
		$row['delivered'] = $row['sent'] - $row['hardBounces'] - $row['softBounces'] - $row['unclear'];

		return array( 'globalStats' => $row );
	}

	/**
	 * How many people a finished newsletter reached, in one line.
	 *
	 * @param int $id Mailing ID.
	 * @return string '' when Brevo sent it.
	 */
	public static function delivery_line( $id ) {
		$stats = $id >= self::FIRST_ID ? self::stats( $id ) : null;
		$stats = isset( $stats['globalStats'] ) ? $stats['globalStats'] : array();
		if ( empty( $stats['sent'] ) ) {
			return '';
		}

		/* translators: 1: number delivered, 2: number sent */
		$line   = sprintf( __( '%1$d of %2$d delivered.', 'beacon-campaign-sender' ), $stats['delivered'], $stats['sent'] );
		$failed = $stats['hardBounces'] + $stats['softBounces'];
		if ( $failed ) {
			/* translators: %d: number of people */
			$line .= ' ' . sprintf( __( '%d not delivered.', 'beacon-campaign-sender' ), $failed );
		}
		if ( ! empty( $stats['unclear'] ) ) {
			/* translators: %d: number of people */
			$line .= ' ' . sprintf( __( '%d unclear.', 'beacon-campaign-sender' ), $stats['unclear'] );
		}

		return $line;
	}

	/**
	 * Delete old per-recipient rows, keeping the totals.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;

		$table  = self::table( 'mailings' );
		$sends  = self::table( 'sends' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * Bcsend_Settings::get_retention_days( 'retention_sends_days' ) );

		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'sent' AND stats_json IS NULL AND completed_at < %s", $cutoff ) ) as $id ) {
			$saved = $wpdb->update( $table, array( 'stats_json' => wp_json_encode( self::stats( $id ) ) ), array( 'id' => (int) $id ) );
			if ( $saved ) {
				$wpdb->delete( $sends, array( 'mailing_id' => (int) $id ) );
			}
		}
	}

	/**
	 * Prepare the HTML once per mailing: footer, tags, tracked links.
	 *
	 * @param string $html  Campaign HTML.
	 * @param array  $links Links of an earlier version. Their numbers stay, because readers may already have them.
	 * @return array html and links.
	 */
	public static function prepare_html( $html, $links = array() ) {
		$unsubscribe = '{{unsubscribe_url}}';

		// Newsletters written for Brevo may use its own tags.
		$html = (string) ( preg_replace( '/\{\{\s*unsubscribe(_url)?\s*\}\}/i', $unsubscribe, $html ) ?? $html );
		$html = Bcsend_Compliance::fill_legacy_placeholders( $html, $unsubscribe );
		$html = Bcsend_Compliance::apply_footer( $html, $unsubscribe );

		$settings = get_option( 'bcsend_settings', array() );
		if ( isset( $settings['newsletter_tracking'] ) && ! $settings['newsletter_tracking'] ) {
			return array(
				'html'  => $html,
				'links' => array_values( $links ),
			);
		}

		$links  = array_values( $links );
		$marked = preg_replace_callback(
			'/(<a\b[^>]*?\shref\s*=\s*)(["\'])\s*(https?:\/\/.*?)\s*\2/is',
			static function ( $m ) use ( &$links ) {
				// An address that changes per reader cannot be shared by all.
				if ( false !== strpos( $m[3], '{{' ) ) {
					return $m[0];
				}
				$url   = html_entity_decode( $m[3], ENT_QUOTES, 'UTF-8' );
				$index = array_search( $url, $links, true );
				if ( false === $index ) {
					$links[] = $url;
					$index   = count( $links ) - 1;
				}
				return $m[1] . $m[2] . '{{bcsend_link_' . $index . '}}' . $m[2];
			},
			$html
		);
		// Broken HTML can be too much for the search: send it without click counts rather than empty.
		$html = null === $marked ? $html : $marked;

		$pixel = '<img src="{{bcsend_open}}" width="1" height="1" alt="" style="display:none;border:0;" />';
		$html  = false !== stripos( $html, '</body>' ) ? (string) preg_replace( '/<\/body>/i', $pixel . '</body>', $html, 1 ) : $html . $pixel;

		return array(
			'html'  => $html,
			'links' => $links,
		);
	}

	/**
	 * Email payload for one reader.
	 *
	 * @param array $mailing Mailing row.
	 * @param array $row     Send row joined with the contact.
	 * @return array
	 */
	public static function personalize( $mailing, $row ) {
		$settings    = get_option( 'bcsend_settings', array() );
		$attributes  = Bcsend_Contacts::attributes( $row );
		$contact_id  = (int) $row['contact_id'];
		$mailing_id  = (int) $mailing['id'];
		$unsubscribe = Bcsend_Public_Links::url( 'u', $contact_id, $mailing_id );
		$vars        = array(
			'first_name'      => isset( $attributes['FIRSTNAME'] ) ? $attributes['FIRSTNAME'] : '',
			'last_name'       => isset( $attributes['LASTNAME'] ) ? $attributes['LASTNAME'] : '',
			'email'           => $row['email'],
			'unsubscribe_url' => $unsubscribe,
		);
		$attributes += array( 'EMAIL' => $row['email'] );

		$html = self::fill_brevo_tags( $mailing['html_content'], $attributes, false );
		$html = Bcsend_Merge_Tags::render( $html, $vars );
		$text = Bcsend_Ses_Client::html_to_text( self::replace_links( $html, $mailing, 0 ) );
		$html = self::replace_links( $html, $mailing, $contact_id );
		$html = str_replace( '{{bcsend_open}}', esc_url( Bcsend_Public_Links::url( 'o', $contact_id, $mailing_id ) ), $html );

		$payload = array(
			'sender'      => array(
				'name'  => isset( $settings['brevo_sender_name'] ) ? $settings['brevo_sender_name'] : '',
				'email' => isset( $settings['brevo_sender_email'] ) ? $settings['brevo_sender_email'] : '',
			),
			'to'          => array( array( 'email' => $row['email'] ) ),
			'subject'     => Bcsend_Merge_Tags::render( self::fill_brevo_tags( $mailing['subject'], $attributes, true ), $vars, true ),
			'htmlContent' => $html,
			'textContent' => $text,
			// Gmail and Yahoo require one-click unsubscribe for newsletters.
			'headers'     => array(
				'List-Unsubscribe'      => '<' . $unsubscribe . '>',
				'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
			),
		);
		if ( ! empty( $mailing['reply_to'] ) ) {
			$payload['replyTo'] = array( 'email' => $mailing['reply_to'] );
		}

		return $payload;
	}

	/**
	 * Fill Brevo-style tags such as {{ contact.FIRSTNAME | default : "there" }}.
	 *
	 * @param string $content    Content.
	 * @param array  $attributes Contact attributes.
	 * @param bool   $plain      Plain text (no escaping).
	 * @return string
	 */
	private static function fill_brevo_tags( $content, $attributes, $plain ) {
		return (string) preg_replace_callback(
			'/\{\{\s*contact\.([A-Z0-9_]+)\s*(?:\|\s*default\s*:\s*(?:"|\'|&quot;)(.*?)(?:"|\'|&quot;)\s*)?\}\}/i',
			static function ( $m ) use ( $attributes, $plain ) {
				$key   = strtoupper( $m[1] );
				$value = isset( $attributes[ $key ] ) ? trim( (string) $attributes[ $key ] ) : '';
				$value = '' !== $value ? $value : ( isset( $m[2] ) ? $m[2] : '' );
				return $plain ? $value : esc_html( $value );
			},
			(string) $content
		);
	}

	/**
	 * Put real addresses back in place of the link marks.
	 *
	 * @param string $html       Prepared HTML.
	 * @param array  $mailing    Mailing row.
	 * @param int    $contact_id Contact for tracked links, 0 for the plain addresses.
	 * @return string
	 */
	private static function replace_links( $html, $mailing, $contact_id ) {
		$links   = (array) json_decode( (string) $mailing['links_json'], true );
		$replace = array();
		foreach ( $links as $index => $url ) {
			$replace[ '{{bcsend_link_' . $index . '}}' ] = $contact_id ? esc_url( Bcsend_Public_Links::url( 'c', $contact_id, (int) $mailing['id'], $index ) ) : esc_url( $url );
		}

		return strtr( $html, $replace );
	}

	/**
	 * Record an open, click or unsubscribe.
	 *
	 * @param int    $mailing_id Mailing ID.
	 * @param int    $contact_id Contact ID.
	 * @param string $event      opened, clicked or unsubscribed.
	 * @return void
	 */
	public static function record( $mailing_id, $contact_id, $event ) {
		global $wpdb;

		if ( ! in_array( $event, array( 'opened', 'clicked', 'unsubscribed' ), true ) ) {
			return;
		}

		$sends  = self::table( 'sends' );
		$column = $event . '_at';
		$wpdb->query( $wpdb->prepare( "UPDATE {$sends} SET {$column} = COALESCE({$column}, %s) WHERE mailing_id = %d AND contact_id = %d", Bcsend_Contacts::now(), (int) $mailing_id, (int) $contact_id ) );

		// A click proves the email was opened, even with pictures switched off.
		if ( 'clicked' === $event ) {
			self::record( $mailing_id, $contact_id, 'opened' );
		}
	}
}

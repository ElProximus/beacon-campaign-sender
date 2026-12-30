<?php
/**
 * Second chances for website emails (receipts, password resets).
 *
 * When neither the email service nor the web host's own mail could take an
 * email, it is kept here, encrypted, and tried again a few times. What still
 * could not be sent after six hours is shown to the site's managers.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are prefix + literal.

/**
 * Class Bcsend_Mail_Outbox
 */
class Bcsend_Mail_Outbox {

	/**
	 * Minutes to wait before each new try. Together a little under ALERT_HOURS.
	 */
	const DELAYS = array( 5, 30, 120, 180 );

	/**
	 * An email waiting longer than this needs a person.
	 */
	const ALERT_HOURS = 6;

	/**
	 * Days an email that could not be sent is kept for a person to send again.
	 */
	const KEEP_DAYS = 14;

	/**
	 * Largest email kept, in bytes.
	 */
	const MAX_BYTES = 8388608;

	/**
	 * Register hooks. Runs with the five-minute subscriber job.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( Bcsend_Subscriber_Ingest::RETRY_HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Keep an email for later.
	 *
	 * @param array $payload Email payload.
	 * @param int   $log_id  Its line in the Email Log.
	 * @return bool
	 */
	public static function add( $payload, $log_id ) {
		global $wpdb;

		$json = (string) wp_json_encode( $payload );
		if ( '' === $json || strlen( $json ) > self::MAX_BYTES ) {
			return false;
		}

		// Password resets and receipts must not lie around in readable form.
		$stored = defined( 'AUTH_KEY' ) && AUTH_KEY ? Bcsend_Encryption::encrypt( $json ) : '';
		if ( ! Bcsend_Encryption::is_encrypted( $stored ) ) {
			return false;
		}

		return (bool) $wpdb->insert(
			Bcsend_Contacts::table( 'outbox' ),
			array(
				'log_id'      => (int) $log_id,
				'payload'     => $stored,
				'tries'       => 0,
				'next_try_at' => gmdate( 'Y-m-d H:i:s', time() + self::DELAYS[0] * MINUTE_IN_SECONDS ),
				'created_at'  => Bcsend_Contacts::now(),
			)
		);
	}

	/**
	 * Try the emails that are due.
	 *
	 * @return void
	 */
	public static function run() {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'outbox' );
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ) as $id ) {
			self::remove( (int) $id );
		}

		// Its line in the Email Log was deleted, so nobody could act on it any more.
		$log = $wpdb->prefix . Bcsend_Email_Log::TABLE;
		$wpdb->query( $wpdb->prepare( "DELETE o FROM {$table} o LEFT JOIN {$log} l ON l.id = o.log_id WHERE o.log_id > 0 AND l.id IS NULL AND o.tries >= %d", count( self::DELAYS ) ) );

		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE next_try_at <= %s AND tries < %d ORDER BY id LIMIT 20", Bcsend_Contacts::now(), count( self::DELAYS ) ) );
		foreach ( $ids as $id ) {
			self::attempt( (int) $id );
		}
	}

	/**
	 * Stop trying to send an email. Its line in the Email Log stays.
	 *
	 * @param int $id Outbox row ID.
	 * @return void
	 */
	public static function remove( $id ) {
		global $wpdb;

		$table  = Bcsend_Contacts::table( 'outbox' );
		$log_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT log_id FROM {$table} WHERE id = %d", $id ) );
		if ( $wpdb->delete( $table, array( 'id' => $id ) ) ) {
			Bcsend_Email_Log::update( $log_id, array( 'status' => 'failed' ) );
		}
	}

	/**
	 * Try one waiting email: the email service first, then the web host.
	 *
	 * @param int $id Outbox row ID.
	 * @return true|WP_Error
	 */
	public static function attempt( $id ) {
		global $wpdb;

		// The timed job and a person's click must not both send it.
		$lock = $wpdb->prefix . 'bcsend_outbox_' . $id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return new WP_Error( 'bcsend_busy', __( 'This email is being sent right now.', 'beacon-campaign-sender' ) );
		}

		$result = self::attempt_locked( $id );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

		return $result;
	}

	/**
	 * The work of attempt(), once nobody else can touch the row.
	 *
	 * @param int $id Outbox row ID.
	 * @return true|WP_Error
	 */
	private static function attempt_locked( $id ) {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'outbox' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'bcsend_gone', __( 'This email was already sent or removed.', 'beacon-campaign-sender' ) );
		}

		// Counted before sending, so a crash halfway cannot repeat it without end.
		$tries = min( (int) $row['tries'] + 1, count( self::DELAYS ) );
		$wait  = self::DELAYS[ min( $tries, count( self::DELAYS ) - 1 ) ];
		$wpdb->update(
			$table,
			array(
				'tries'       => $tries,
				'next_try_at' => gmdate( 'Y-m-d H:i:s', time() + $wait * MINUTE_IN_SECONDS ),
			),
			array( 'id' => $id )
		);

		$payload = self::payload( $row );
		if ( null === $payload ) {
			return new WP_Error( 'bcsend_unreadable', __( 'The stored email can no longer be read.', 'beacon-campaign-sender' ) );
		}

		$result = bcsend_mail_api( 'site' )->send_transactional( $payload );
		$to     = implode( ', ', wp_list_pluck( $payload['to'], 'email' ) );
		$log    = array(
			'status'        => 'sent',
			'error_message' => null,
		);

		if ( is_wp_error( $result ) ) {
			if ( 'blocked' === Bcsend_Ses_Client::kind( $result ) ) {
				self::remove( $id );
				Bcsend_Email_Log::update( (int) $row['log_id'], array( 'error_message' => $result->get_error_message() ) );
				Bcsend_Logger::log( 'wp_email', sprintf( 'Not sent: "%s" to %s. %s', $payload['subject'], $to, $result->get_error_message() ), '', 'error' );
				return $result;
			}
			if ( 'ses' === bcsend_get_email_provider_slug( 'site' ) ) {
				list( $payload ) = Bcsend_Contacts::without_suppressed( $payload );
			}
			if ( ! self::send_by_host( $payload ) ) {
				Bcsend_Email_Log::update( (int) $row['log_id'], array( 'error_message' => $result->get_error_message() ) );
				if ( $tries >= count( self::DELAYS ) ) {
					Bcsend_Logger::log( 'wp_email', sprintf( 'Could not send "%s" to %s after %d more tries: %s', $payload['subject'], $to, $tries, $result->get_error_message() ), '', 'error' );
				}
				return $result;
			}
			$log['status']        = 'fallback_sent';
			$log['error_message'] = $result->get_error_message();
		} else {
			$log['brevo_message_id'] = isset( $result['messageId'] ) ? substr( (string) $result['messageId'], 0, 100 ) : null;
		}

		$wpdb->delete( $table, array( 'id' => $id ) );
		Bcsend_Email_Log::update( (int) $row['log_id'], $log );

		return true;
	}

	/**
	 * The stored email in readable form.
	 *
	 * @param array $row Outbox row.
	 * @return array|null
	 */
	private static function payload( $row ) {
		$payload = json_decode( (string) Bcsend_Encryption::decrypt( $row['payload'] ), true );

		return is_array( $payload ) && ! empty( $payload['to'] ) ? $payload + array( 'subject' => '' ) : null;
	}

	/**
	 * Send a stored email with the web host's own mail.
	 *
	 * @param array $payload Email payload.
	 * @return bool
	 */
	public static function send_by_host( $payload ) {
		$address = static function ( $person ) {
			// wp_mail() splits at commas and keeps quotes, so the name goes without them.
			$name = empty( $person['name'] ) ? '' : trim( preg_replace( '/[",<>\r\n]+/', ' ', $person['name'] ) );
			return '' === $name ? $person['email'] : $name . ' <' . $person['email'] . '>';
		};
		$headers = array(
			'Content-Type: ' . ( empty( $payload['htmlContent'] ) ? 'text/plain' : 'text/html' ) . '; charset=UTF-8',
			'From: ' . $address( $payload['sender'] ),
		);
		foreach ( array(
			'cc'  => 'Cc',
			'bcc' => 'Bcc',
		) as $key => $name ) {
			foreach ( isset( $payload[ $key ] ) ? $payload[ $key ] : array() as $person ) {
				$headers[] = $name . ': ' . $address( $person );
			}
		}
		if ( ! empty( $payload['replyTo']['email'] ) ) {
			$headers[] = 'Reply-To: ' . $address( $payload['replyTo'] );
		}

		// The original files may be gone by now; the stored copies are used instead.
		$attach = static function ( $mailer ) use ( $payload ) {
			foreach ( isset( $payload['attachment'] ) ? $payload['attachment'] : array() as $file ) {
				$mailer->addStringAttachment( base64_decode( $file['content'] ), $file['name'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Email attachment.
			}
		};

		add_action( 'phpmailer_init', $attach );
		Bcsend_Smtp::$bypass_once = true;
		$sent                     = wp_mail( array_map( $address, $payload['to'] ), $payload['subject'], empty( $payload['htmlContent'] ) ? $payload['textContent'] : $payload['htmlContent'], $headers );
		Bcsend_Smtp::$bypass_once = false;
		remove_action( 'phpmailer_init', $attach );

		return $sent;
	}

	/**
	 * How many emails need a person.
	 *
	 * @return int
	 */
	public static function overdue() {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'outbox' );

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::ALERT_HOURS * HOUR_IN_SECONDS ) ) );
	}

	/**
	 * Waiting emails, keyed by their line in the Email Log.
	 *
	 * @return array Log ID => id, next (timestamp, 0 when a person has to act).
	 */
	public static function waiting() {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'outbox' );
		$list  = array();
		foreach ( $wpdb->get_results( "SELECT id, log_id, tries, next_try_at FROM {$table} ORDER BY id LIMIT 500", ARRAY_A ) as $row ) {
			$list[ (int) $row['log_id'] ] = array(
				'id'   => (int) $row['id'],
				'next' => (int) $row['tries'] < count( self::DELAYS ) ? (int) strtotime( $row['next_try_at'] . ' UTC' ) : 0,
			);
		}

		return $list;
	}

	/**
	 * Tell the site's admin that the backup is doing the work, at most once a day.
	 *
	 * @param string $error What the email service said.
	 * @return void
	 */
	public static function alert( $error ) {
		if ( get_transient( 'bcsend_fallback_alerted' ) ) {
			return;
		}
		set_transient( 'bcsend_fallback_alerted', 1, DAY_IN_SECONDS );

		$message = sprintf(
			/* translators: 1: site name, 2: error message, 3: Email Log address */
			__( "The email service for %1\$s had a problem, so an email was handed to your web host instead.\n\nThe service said: %2\$s\n\nBeacon keeps trying the service for every new email. Check the Email Log to see what was sent:\n%3\$s\n\nYou will get this message at most once a day.", 'beacon-campaign-sender' ),
			get_bloginfo( 'name' ),
			$error,
			admin_url( 'admin.php?page=bcsend-email-log' )
		);

		// Sent by the web host, since the service is what failed.
		Bcsend_Smtp::$bypass_once = true;
		wp_mail( get_option( 'admin_email' ), __( 'Your website is using its backup for email', 'beacon-campaign-sender' ), $message );
		Bcsend_Smtp::$bypass_once = false;
	}
}

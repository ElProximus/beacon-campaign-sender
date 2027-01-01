<?php
/**
 * To Review: addresses an email did not reach, for a person to decide about.
 *
 * Dead addresses and spam complaints are blocked at once and never come here.
 * This list holds what Amazon reported without calling it permanent. Beacon
 * explains each report and never takes anyone off a list by itself.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own tables; names are prefix + literal.

/**
 * Class Bcsend_Reviews
 */
class Bcsend_Reviews {

	/**
	 * How much a report says, from least to most. A later report about the same
	 * email replaces an earlier one only when it says more.
	 */
	const RANK = array(
		'auto'    => 1,
		'unclear' => 2,
		'soft'    => 3,
		'dead'    => 4,
		'hard'    => 5,
	);

	/**
	 * Address of the list.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=bcsend-contacts#bcsend-to-review' );
	}

	/**
	 * What a bounce report means.
	 *
	 * Amazon names automatic replies itself. Everything else that is not
	 * permanent is judged by what the mail server's own report says; without
	 * one it stays unclear.
	 *
	 * @param array $bounce    The report's bounce part.
	 * @param array $recipient One of its recipients.
	 * @return array Type (auto, unclear, soft, dead or hard) and reason code.
	 */
	public static function classify( $bounce, $recipient ) {
		$text    = static function ( $from, $key ) {
			return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? (string) $from[ $key ] : '';
		};
		$subtype = $text( $bounce, 'bounceSubType' );
		$status  = $text( $recipient, 'status' );
		$action  = strtolower( $text( $recipient, 'action' ) );
		$detail  = $text( $recipient, 'diagnosticCode' );

		if ( 'Permanent' === $text( $bounce, 'bounceType' ) ) {
			return array( 'hard', 'hard' );
		}

		$known = array(
			'AutoReply'          => array( 'auto', 'auto' ),
			'MailboxFull'        => array( 'soft', 'full' ),
			'MessageTooLarge'    => array( 'soft', 'too_large' ),
			'ContentRejected'    => array( 'soft', 'content' ),
			'AttachmentRejected' => array( 'soft', 'content' ),
		);
		if ( isset( $known[ $subtype ] ) ) {
			return $known[ $subtype ];
		}

		// The mail server is still trying, or passed the email on.
		if ( in_array( $action, array( 'delayed', 'delivered', 'relayed', 'expanded' ), true ) ) {
			return array( 'unclear', 'delayed' );
		}

		// RFC 3463 codes for a mailbox or domain that does not exist. 5.1.7 and 5.1.8 are about the sender.
		if ( preg_match( '/(?<![\d.])5\.1\.(1|2|3|6|10)(?![\d.])/', $status . ' ' . $detail ) ) {
			return array( 'dead', 'no_address' );
		}

		// Some servers complain with the same words about the sender's domain.
		if ( preg_match( '/unable to lookup dns|nxdomain|no such domain|domain (does not exist|not found)|host (unknown|not found)/i', $detail ) && ! preg_match( '/sender|spf|helo|client host/i', $detail ) ) {
			return array( 'dead', 'no_server' );
		}

		if ( preg_match( '/(?<![\d.])[45]\.4\.\d/', $status . ' ' . $detail ) || false !== stripos( $detail, 'message expired' ) ) {
			return array( 'soft', 'no_answer' );
		}

		if ( 'failed' === $action || preg_match( '/^[45]\./', $status ) || preg_match( '/(?<![\d.])[45]\d\d(?![\d.])/', $detail ) ) {
			return array( 'soft', 'refused' );
		}

		return array( 'unclear', 'unclear' );
	}

	/**
	 * Put a report on the list, once per email and address.
	 *
	 * @param string     $message_id SES message ID.
	 * @param string     $email      Address the email was written to.
	 * @param string     $type       soft, dead or unclear.
	 * @param string     $why        Reason code.
	 * @param string     $detail     What the mail server said.
	 * @param array|null $send       Newsletter row, when it was a newsletter.
	 * @return void
	 */
	public static function add( $message_id, $email, $type, $why, $detail, $send ) {
		global $wpdb;

		if ( '' === $message_id || '' === $email ) {
			return;
		}

		$table = Bcsend_Contacts::table( 'reviews' );
		$known = $wpdb->get_row( $wpdb->prepare( "SELECT id, type FROM {$table} WHERE message_id = %s AND email = %s", $message_id, $email ), ARRAY_A );
		if ( $known ) {
			if ( self::RANK[ $type ] > self::RANK[ $known['type'] ] ) {
				$wpdb->update(
					$table,
					array(
						'type'   => $type,
						'why'    => $why,
						'detail' => $detail,
					),
					array( 'id' => (int) $known['id'] )
				);
			}
			return;
		}

		$log     = $wpdb->prefix . Bcsend_Email_Log::TABLE;
		$mailing = $send ? Bcsend_Mailings::get( (int) $send['mailing_id'] ) : null;
		$website = $send ? null : $wpdb->get_row( $wpdb->prepare( "SELECT id, subject, created_at FROM {$log} WHERE brevo_message_id = %s", $message_id ), ARRAY_A );
		$about   = $mailing ? $mailing['name'] : ( $website ? $website['subject'] : '' );
		$sent_at = $send ? $send['sent_at'] : ( $website ? get_gmt_from_date( $website['created_at'] ) : null );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (message_id, email, type, why, detail, mailing_id, log_id, about, sent_at, created_at) VALUES (%s, %s, %s, %s, %s, %d, %d, %s, NULLIF(%s, ''), %s)",
				$message_id,
				$email,
				$type,
				$why,
				$detail,
				$send ? (int) $send['mailing_id'] : 0,
				$website ? (int) $website['id'] : 0,
				mb_substr( (string) $about, 0, 190 ),
				(string) $sent_at,
				Bcsend_Contacts::now()
			)
		);
	}

	/**
	 * What still needs a decision, one entry per address, newest first.
	 *
	 * Left out: addresses that are blocked by now, newsletter readers who are on
	 * no list any more, and unclear reports about a newsletter that was opened.
	 *
	 * @return array Rows with times, contact_id and on_list.
	 */
	public static function open() {
		global $wpdb;

		$table    = Bcsend_Contacts::table( 'reviews' );
		$contacts = Bcsend_Contacts::table( 'contacts' );
		$links    = Bcsend_Contacts::table( 'list_contacts' );
		$blocked  = Bcsend_Contacts::table( 'suppressions' );
		$sends    = Bcsend_Contacts::table( 'sends' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, c.id AS contact_id,
					CASE WHEN c.email_blocked = 0 AND EXISTS (SELECT 1 FROM {$links} lc WHERE lc.contact_id = c.id) THEN 1 ELSE 0 END AS on_list
				FROM {$table} r
				LEFT JOIN {$contacts} c ON c.email = r.email
				LEFT JOIN {$blocked} b ON b.email = r.email AND b.reason <> %s
				LEFT JOIN {$sends} s ON s.message_id = r.message_id AND s.email = r.email
				WHERE r.state = 'open' AND b.email IS NULL
					AND NOT (r.type = 'unclear' AND (s.opened_at IS NOT NULL OR s.complained_at IS NOT NULL))
				ORDER BY r.id DESC LIMIT 1000",
				Bcsend_Contacts::NEWSLETTER_ONLY
			),
			ARRAY_A
		);

		$people = array();
		foreach ( (array) $rows as $row ) {
			if ( $row['mailing_id'] && ! $row['on_list'] ) {
				continue;
			}
			if ( isset( $people[ $row['email'] ] ) ) {
				++$people[ $row['email'] ]['times'];
				$people[ $row['email'] ]['is_new'] = $people[ $row['email'] ]['is_new'] || empty( $row['told_at'] );
				continue;
			}
			$row['times']            = 1;
			$row['is_new']           = empty( $row['told_at'] );
			$people[ $row['email'] ] = $row;
		}

		return array_values( $people );
	}

	/**
	 * Remember that the weekly email mentioned everything that is open now.
	 *
	 * @return void
	 */
	public static function mark_told() {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'reviews' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET told_at = %s WHERE state = 'open' AND told_at IS NULL", Bcsend_Contacts::now() ) );
	}

	/**
	 * Carry out a decision.
	 *
	 * Taking someone off removes them from every list and also marks them, so
	 * that a later import cannot put them back unnoticed. Receipts still go out,
	 * and the person can sign up again through a confirmation email, which
	 * proves that the address works.
	 *
	 * @param string $email    Address.
	 * @param bool   $take_off Take off the lists, or keep.
	 * @return bool Whether the address was on the list.
	 */
	public static function decide( $email, $take_off ) {
		global $wpdb;

		$email = Bcsend_Contacts::normalize( $email );
		$done  = '' === $email ? 0 : $wpdb->update(
			Bcsend_Contacts::table( 'reviews' ),
			array( 'state' => $take_off ? 'removed' : 'kept' ),
			array(
				'email' => $email,
				'state' => 'open',
			)
		);
		if ( ! $done ) {
			return false;
		}

		$contact = $take_off ? Bcsend_Contacts::find( $email ) : null;
		if ( $contact ) {
			$lists = Bcsend_Contacts::list_ids_for( array( $contact['id'] ) );
			foreach ( $lists[ (int) $contact['id'] ] as $list_id ) {
				Bcsend_Contacts::remove_from_list( $list_id, array( $email ) );
			}
			Bcsend_Contacts::block( $email, 'undeliverable' );
		}

		return true;
	}

	/**
	 * Reports from before Beacon kept reasons: nobody knows any more which were automatic replies.
	 *
	 * @return void
	 */
	public static function adopt_old() {
		global $wpdb;

		$table    = Bcsend_Contacts::table( 'reviews' );
		$sends    = Bcsend_Contacts::table( 'sends' );
		$mailings = Bcsend_Contacts::table( 'mailings' );
		$wpdb->query(
			"INSERT IGNORE INTO {$table} (message_id, email, type, why, detail, mailing_id, about, sent_at, created_at)
			SELECT s.message_id, s.email, 'unclear', 'old', '', s.mailing_id, SUBSTRING(m.name, 1, 190), s.sent_at, s.bounced_at
			FROM {$sends} s INNER JOIN {$mailings} m ON m.id = s.mailing_id
			WHERE s.bounce_type = 'soft' AND s.bounce_reason IS NULL AND s.message_id IS NOT NULL AND s.bounced_at IS NOT NULL"
		);
		$wpdb->query( "UPDATE {$sends} SET bounce_type = 'unclear' WHERE bounce_type = 'soft' AND bounce_reason IS NULL" );

		// Test reports used to put Amazon's own test address on the block list.
		$blocked = Bcsend_Contacts::table( 'suppressions' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$blocked} WHERE email LIKE %s", '%@simulator.amazonses.com' ) );
	}

	/**
	 * Forget decided entries after the time newsletter details are kept.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;

		$table  = Bcsend_Contacts::table( 'reviews' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * Bcsend_Settings::get_retention_days( 'retention_sends_days' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE state <> 'open' AND created_at < %s", $cutoff ) );
	}

	/**
	 * A report type in plain words, with its badge class.
	 *
	 * @param string $type soft, dead or unclear.
	 * @return array
	 */
	public static function badge( $type ) {
		$badges = array(
			'dead' => array( __( 'Looks dead', 'beacon-campaign-sender' ), 'bcsend-status-error' ),
			'soft' => array( __( 'Not delivered', 'beacon-campaign-sender' ), 'bcsend-status-warning' ),
		);

		return isset( $badges[ $type ] ) ? $badges[ $type ] : array( __( 'Unclear', 'beacon-campaign-sender' ), 'bcsend-status-inactive' );
	}

	/**
	 * Why an email did not arrive, in plain words.
	 *
	 * @param array $row Entry.
	 * @return string
	 */
	public static function explain( $row ) {
		$reasons = array(
			'no_address' => __( 'The mail server says this address does not exist.', 'beacon-campaign-sender' ),
			'no_server'  => __( 'No mail server was found for this address, and Amazon gave up trying.', 'beacon-campaign-sender' ),
			'forward'    => __( 'Mail to this person is passed on to another address, and that one does not work.', 'beacon-campaign-sender' ),
			'full'       => __( 'The mailbox is full. It may work again later.', 'beacon-campaign-sender' ),
			'too_large'  => __( 'The email was too large for this mailbox. The address itself may be fine.', 'beacon-campaign-sender' ),
			'content'    => __( 'The mail server refused what was in the email. The address itself may be fine.', 'beacon-campaign-sender' ),
			'no_answer'  => __( 'The mail server did not take the email for hours, and Amazon gave up trying.', 'beacon-campaign-sender' ),
			'refused'    => __( 'The mail server refused the email.', 'beacon-campaign-sender' ),
			'delayed'    => __( 'The mail server reported a delay. The email may still have arrived.', 'beacon-campaign-sender' ),
			'old'        => __( 'Beacon did not keep the reason when this report came in. It may have been an automatic reply.', 'beacon-campaign-sender' ),
			'unclear'    => __( 'Amazon could not tell why something came back. It may have been an automatic reply.', 'beacon-campaign-sender' ),
		);
		$text    = isset( $reasons[ $row['why'] ] ) ? $reasons[ $row['why'] ] : $reasons['unclear'];

		if ( 'unclear' === $row['type'] && ! empty( $row['sent_at'] ) ) {
			/* translators: %s: time, for example "14 hours" */
			$text .= ' ' . sprintf( __( 'The report came %s after sending.', 'beacon-campaign-sender' ), human_time_diff( strtotime( $row['sent_at'] . ' UTC' ), strtotime( $row['created_at'] . ' UTC' ) ) );
		}

		return $text;
	}
}

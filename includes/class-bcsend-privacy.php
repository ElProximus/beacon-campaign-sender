<?php
/**
 * Privacy integration for Beacon Campaign Sender.
 *
 * Registers privacy policy content plus personal data exporters and erasers
 * for subscriber and email log records managed by the plugin.
 *
 * @package Bcsend_Plugin
 * @since   2.5.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Privacy
 */
class Bcsend_Privacy {

	/**
	 * Number of rows to process per export/erase page.
	 *
	 * @var int
	 */
	const PAGE_SIZE = 50;

	/**
	 * Register privacy hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_erasers' ) );

		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
		}
	}

	/**
	 * Register personal data exporters.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporters( $exporters ) {
		$exporters['bcsend-devices'] = array(
			'exporter_friendly_name' => __( 'Beacon Campaign Sender Push Devices', 'beacon-campaign-sender' ),
			'callback'               => array( __CLASS__, 'export_devices' ),
		);

		$exporters['beacon-campaign-sender-subscribers'] = array(
			'exporter_friendly_name' => __( 'Beacon Campaign Sender Subscribers', 'beacon-campaign-sender' ),
			'callback'               => array( __CLASS__, 'export_subscribers' ),
		);

		$exporters['beacon-campaign-sender-contacts'] = array(
			'exporter_friendly_name' => __( 'Beacon Campaign Sender Newsletter Contact', 'beacon-campaign-sender' ),
			'callback'               => array( __CLASS__, 'export_contact' ),
		);

		$exporters['beacon-campaign-sender-email-log'] = array(
			'exporter_friendly_name' => __( 'Beacon Campaign Sender Email Log', 'beacon-campaign-sender' ),
			'callback'               => array( __CLASS__, 'export_email_logs' ),
		);

		return $exporters;
	}

	/**
	 * Register personal data erasers.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_erasers( $erasers ) {
		$erasers['bcsend-devices'] = array(
			'eraser_friendly_name' => __( 'Beacon Campaign Sender Push Devices', 'beacon-campaign-sender' ),
			'callback'             => array( __CLASS__, 'erase_devices' ),
		);

		$erasers['beacon-campaign-sender-subscribers'] = array(
			'eraser_friendly_name' => __( 'Beacon Campaign Sender Subscribers', 'beacon-campaign-sender' ),
			'callback'             => array( __CLASS__, 'erase_subscribers' ),
		);

		$erasers['beacon-campaign-sender-contacts'] = array(
			'eraser_friendly_name' => __( 'Beacon Campaign Sender Newsletter Contact', 'beacon-campaign-sender' ),
			'callback'             => array( __CLASS__, 'erase_contact' ),
		);

		$erasers['beacon-campaign-sender-email-log'] = array(
			'eraser_friendly_name' => __( 'Beacon Campaign Sender Email Log', 'beacon-campaign-sender' ),
			'callback'             => array( __CLASS__, 'erase_email_logs' ),
		);

		return $erasers;
	}

	/**
	 * Add privacy policy guidance for the plugin.
	 *
	 * @return void
	 */
	public static function add_privacy_policy_content() {
		$content  = '<p>' . esc_html__( 'Beacon Campaign Sender can store subscriber sign-up records, including email address, name, consent text, source, IP address, browser user agent, and referrer metadata to document newsletter sign-ups and delivery attempts.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Beacon Campaign Sender can also store transactional email log records, including recipient addresses, message subject, message body, headers, attachments metadata, sender details, delivery status, and error details to support troubleshooting and resend workflows.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If newsletters are sent with Amazon SES, Beacon Campaign Sender keeps the contacts, their lists and which newsletters they were sent, opened and clicked on this site. Addresses that unsubscribed, stopped working or reported an email as spam are kept on a do-not-send list, also after the contact is erased. Emails that could not be sent are kept encrypted for up to 14 days.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If enabled, Beacon Campaign Sender sends data to external services including Brevo or Amazon SES for email delivery (and Brevo, if used, for contacts), OpenAI or Anthropic for AI content generation, Firebase for push delivery, and Zernio for social publishing. Review your site privacy policy to disclose which integrations are enabled on your installation.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'When AI content generation is used, Beacon Campaign Sender temporarily stores the generation request (including the prompt and selected campaign content) and the generated result in a background job record, retained for up to 30 days and then deleted automatically.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'If push notifications are enabled, Beacon Campaign Sender stores a device token for each browser or app that subscribes, along with the device platform, the subscription date, and the WordPress account it belongs to when the subscriber is logged in. Tokens are used only to deliver notifications and are removed when a subscriber unsubscribes or the token stops working.', 'beacon-campaign-sender' ) . '</p>';
		$content .= '<p>' . esc_html__( 'Beacon Campaign Sender honors WordPress personal data export and erasure requests for subscriber, email log, and push device records stored locally by the plugin.', 'beacon-campaign-sender' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Beacon Campaign Sender', 'beacon-campaign-sender' ), wp_kses_post( $content ) );
	}

	/**
	 * Export the newsletter contact and what was sent to it.
	 *
	 * @param string $email_address Email address.
	 * @return array
	 */
	public static function export_contact( $email_address ) {
		global $wpdb;

		$contact = Bcsend_Contacts::find( $email_address );
		$items   = array();

		if ( $contact ) {
			$data = array(
				__( 'Email address', 'beacon-campaign-sender' ) => $contact['email'],
				__( 'Added', 'beacon-campaign-sender' ) => $contact['created_at'],
				__( 'Gets newsletters', 'beacon-campaign-sender' ) => $contact['email_blocked'] ? __( 'No', 'beacon-campaign-sender' ) : __( 'Yes', 'beacon-campaign-sender' ),
			);
			foreach ( Bcsend_Contacts::attributes( $contact ) as $name => $value ) {
				$data[ $name ] = (string) $value;
			}

			$sends = $wpdb->prefix . 'bcsend_sends';
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT sent_at, opened_at, clicked_at FROM {$sends} WHERE contact_id = %d AND sent_at IS NOT NULL ORDER BY id", (int) $contact['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $index => $row ) {
				/* translators: %d: number of the newsletter */
				$data[ sprintf( __( 'Newsletter %d: sent, opened, clicked', 'beacon-campaign-sender' ), $index + 1 ) ] = implode( ', ', array_map( 'strval', $row ) );
			}

			$pairs = array();
			foreach ( $data as $name => $value ) {
				$pairs[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
			$items[] = array(
				'group_id'    => 'beacon-campaign-sender-contacts',
				'group_label' => __( 'Beacon Campaign Sender Newsletter Contact', 'beacon-campaign-sender' ),
				'item_id'     => 'beacon-campaign-sender-contact-' . (int) $contact['id'],
				'data'        => $pairs,
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erase the newsletter contact. A dead or spam-reported address stays on
	 * the block list, so nobody writes to it again by mistake.
	 *
	 * @param string $email_address Email address.
	 * @return array
	 */
	public static function erase_contact( $email_address ) {
		global $wpdb;

		$email    = Bcsend_Contacts::normalize( $email_address );
		$removed  = Bcsend_Contacts::delete( $email );
		$removed  = (bool) $wpdb->delete( $wpdb->prefix . 'bcsend_sends', array( 'email' => $email ) ) || $removed;
		$removed  = (bool) $wpdb->delete( Bcsend_Contacts::table( 'reviews' ), array( 'email' => $email ) ) || $removed; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		$stops    = Bcsend_Contacts::table( 'suppressions' );
		$retained = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$stops} WHERE email = %s", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'The address stays on the "do not send" list, so it is not written to again.', 'beacon-campaign-sender' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * Export subscriber records for an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function export_subscribers( $email_address, $page = 1 ) {
		global $wpdb;

		$table  = $wpdb->prefix . 'bcsend_subscribers';
		$page   = max( 1, (int) $page );
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		$email  = sanitize_email( $email_address );
		$items  = array();
		$rows   = array();

		if ( is_email( $email ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE email = %s ORDER BY id ASC LIMIT %d OFFSET %d",
					$email,
					self::PAGE_SIZE,
					$offset
				),
				ARRAY_A
			);
		}

		foreach ( $rows as $row ) {
			$metadata = ! empty( $row['metadata_json'] ) ? json_decode( $row['metadata_json'], true ) : array();
			$list_ids = ! empty( $row['list_ids_json'] ) ? json_decode( $row['list_ids_json'], true ) : array();

			$data = array(
				array(
					'name'  => __( 'Email address', 'beacon-campaign-sender' ),
					'value' => isset( $row['email'] ) ? $row['email'] : '',
				),
				array(
					'name'  => __( 'First name', 'beacon-campaign-sender' ),
					'value' => isset( $row['first_name'] ) ? $row['first_name'] : '',
				),
				array(
					'name'  => __( 'Last name', 'beacon-campaign-sender' ),
					'value' => isset( $row['last_name'] ) ? $row['last_name'] : '',
				),
				array(
					'name'  => __( 'Source', 'beacon-campaign-sender' ),
					'value' => isset( $row['source'] ) ? $row['source'] : '',
				),
				array(
					'name'  => __( 'Consent text', 'beacon-campaign-sender' ),
					'value' => isset( $row['consent_text'] ) ? $row['consent_text'] : '',
				),
				array(
					'name'  => __( 'IP address', 'beacon-campaign-sender' ),
					'value' => isset( $row['ip_address'] ) ? $row['ip_address'] : '',
				),
				array(
					'name'  => __( 'User agent', 'beacon-campaign-sender' ),
					'value' => isset( $row['user_agent'] ) ? $row['user_agent'] : '',
				),
				array(
					'name'  => __( 'Status', 'beacon-campaign-sender' ),
					'value' => isset( $row['status'] ) ? $row['status'] : '',
				),
				array(
					'name'  => __( 'Submitted at', 'beacon-campaign-sender' ),
					'value' => isset( $row['submitted_at'] ) ? $row['submitted_at'] : '',
				),
				array(
					'name'  => __( 'Confirmed at', 'beacon-campaign-sender' ),
					'value' => isset( $row['confirmed_at'] ) ? $row['confirmed_at'] : '',
				),
				array(
					'name'  => __( 'List IDs', 'beacon-campaign-sender' ),
					'value' => ! empty( $list_ids ) && is_array( $list_ids ) ? implode( ', ', array_map( 'strval', $list_ids ) ) : '',
				),
				array(
					'name'  => __( 'Metadata', 'beacon-campaign-sender' ),
					'value' => ! empty( $metadata ) && is_array( $metadata ) ? wp_json_encode( $metadata ) : '',
				),
			);

			$items[] = array(
				'group_id'    => 'beacon-campaign-sender-subscribers',
				'group_label' => __( 'Beacon Campaign Sender Subscribers', 'beacon-campaign-sender' ),
				'item_id'     => 'beacon-campaign-sender-subscriber-' . (int) $row['id'],
				'data'        => $data,
			);
		}

		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Export email log rows for an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function export_email_logs( $email_address, $page = 1 ) {
		global $wpdb;

		$table  = $wpdb->prefix . Bcsend_Email_Log::TABLE;
		$page   = max( 1, (int) $page );
		$offset = ( $page - 1 ) * self::PAGE_SIZE;
		$email  = sanitize_email( $email_address );
		$items  = array();
		$rows   = array();

		if ( is_email( $email ) ) {
			$like = '%' . $wpdb->esc_like( $email ) . '%';
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE to_email LIKE %s OR cc LIKE %s OR bcc LIKE %s ORDER BY id ASC LIMIT %d OFFSET %d",
					$like,
					$like,
					$like,
					self::PAGE_SIZE,
					$offset
				),
				ARRAY_A
			);
		}

		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'beacon-campaign-sender-email-log',
				'group_label' => __( 'Beacon Campaign Sender Email Log', 'beacon-campaign-sender' ),
				'item_id'     => 'beacon-campaign-sender-email-log-' . (int) $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'To', 'beacon-campaign-sender' ),
						'value' => isset( $row['to_email'] ) ? $row['to_email'] : '',
					),
					array(
						'name'  => __( 'CC', 'beacon-campaign-sender' ),
						'value' => isset( $row['cc'] ) ? $row['cc'] : '',
					),
					array(
						'name'  => __( 'BCC', 'beacon-campaign-sender' ),
						'value' => isset( $row['bcc'] ) ? $row['bcc'] : '',
					),
					array(
						'name'  => __( 'Subject', 'beacon-campaign-sender' ),
						'value' => isset( $row['subject'] ) ? $row['subject'] : '',
					),
					array(
						'name'  => __( 'Body', 'beacon-campaign-sender' ),
						'value' => isset( $row['body'] ) ? $row['body'] : '',
					),
					array(
						'name'  => __( 'Headers', 'beacon-campaign-sender' ),
						'value' => isset( $row['headers'] ) ? $row['headers'] : '',
					),
					array(
						'name'  => __( 'Attachments', 'beacon-campaign-sender' ),
						'value' => isset( $row['attachments'] ) ? $row['attachments'] : '',
					),
					array(
						'name'  => __( 'From name', 'beacon-campaign-sender' ),
						'value' => isset( $row['from_name'] ) ? $row['from_name'] : '',
					),
					array(
						'name'  => __( 'From email', 'beacon-campaign-sender' ),
						'value' => isset( $row['from_email'] ) ? $row['from_email'] : '',
					),
					array(
						'name'  => __( 'Status', 'beacon-campaign-sender' ),
						'value' => isset( $row['status'] ) ? $row['status'] : '',
					),
					array(
						'name'  => __( 'Error message', 'beacon-campaign-sender' ),
						'value' => isset( $row['error_message'] ) ? $row['error_message'] : '',
					),
					array(
						'name'  => __( 'Logged at', 'beacon-campaign-sender' ),
						'value' => isset( $row['created_at'] ) ? $row['created_at'] : '',
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Erase subscriber records for an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function erase_subscribers( $email_address, $page = 1 ) {
		global $wpdb;

		$table         = $wpdb->prefix . 'bcsend_subscribers';
		$email         = sanitize_email( $email_address );
		$items_removed = false;

		if ( is_email( $email ) ) {
			$deleted       = $wpdb->delete( $table, array( 'email' => $email ), array( '%s' ) );
			$items_removed = ! empty( $deleted );
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Erase email log records for an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function erase_email_logs( $email_address, $page = 1 ) {
		global $wpdb;

		$table         = $wpdb->prefix . Bcsend_Email_Log::TABLE;
		$email         = sanitize_email( $email_address );
		$items_removed = false;

		if ( is_email( $email ) ) {
			$like   = '%' . $wpdb->esc_like( $email ) . '%';
			$outbox = $wpdb->prefix . 'bcsend_outbox';
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$outbox} WHERE log_id IN (SELECT id FROM {$table} WHERE to_email LIKE %s OR cc LIKE %s OR bcc LIKE %s)", $like, $like, $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$deleted       = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE to_email LIKE %s OR cc LIKE %s OR bcc LIKE %s",
					$like,
					$like,
					$like
				)
			);
			$items_removed = ! empty( $deleted );
		}

		return array(
			'items_removed'  => $items_removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Export push device records linked to a user's email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function export_devices( $email_address, $page = 1 ) {
		$user = get_user_by( 'email', $email_address );

		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bcsend_user_devices';
		$rows  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT platform, status, created_at, last_seen_at FROM {$table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user->ID
			)
		);

		$export = array();

		foreach ( $rows as $index => $row ) {
			$export[] = array(
				'group_id'    => 'bcsend-devices',
				'group_label' => __( 'Push Notification Devices', 'beacon-campaign-sender' ),
				'item_id'     => 'bcsend-device-' . ( $index + 1 ),
				'data'        => array(
					array(
						'name'  => __( 'Platform', 'beacon-campaign-sender' ),
						'value' => $row->platform,
					),
					array(
						'name'  => __( 'Status', 'beacon-campaign-sender' ),
						'value' => $row->status,
					),
					array(
						'name'  => __( 'Subscribed', 'beacon-campaign-sender' ),
						'value' => $row->created_at,
					),
					array(
						'name'  => __( 'Last seen', 'beacon-campaign-sender' ),
						'value' => $row->last_seen_at,
					),
				),
			);
		}

		return array(
			'data' => $export,
			'done' => true,
		);
	}

	/**
	 * Erase push device records linked to a user's email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function erase_devices( $email_address, $page = 1 ) {
		$user = get_user_by( 'email', $email_address );

		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'bcsend_user_devices';
		$deleted = (int) $wpdb->delete( $table, array( 'user_id' => $user->ID ), array( '%d' ) );

		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}

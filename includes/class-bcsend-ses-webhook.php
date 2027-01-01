<?php
/**
 * Bounce and complaint reports from Amazon (SNS).
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Ses_Webhook
 */
class Bcsend_Ses_Webhook {

	/**
	 * Register the REST route.
	 *
	 * @return void
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'beacon-campaign-sender/v1',
			'/ses/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				// Amazon has no login here; every message's signature is checked instead.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Address Amazon sends its reports to.
	 *
	 * @return string
	 */
	public static function url() {
		return rest_url( 'beacon-campaign-sender/v1/ses/events' );
	}

	/**
	 * Handle one SNS message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$body = $request->get_body();
		// SNS messages are at most 256 KB.
		$message  = strlen( $body ) <= 300000 ? json_decode( $body, true ) : null;
		$settings = get_option( 'bcsend_settings', array() );
		$topic    = isset( $settings['ses_topic_arn'] ) ? (string) $settings['ses_topic_arn'] : '';

		if ( ! is_array( $message ) || '' === $topic || ! isset( $message['TopicArn'] ) || $message['TopicArn'] !== $topic || ! self::is_authentic( $message ) ) {
			return new WP_REST_Response( array( 'message' => 'Not accepted.' ), 403 );
		}

		if ( 'SubscriptionConfirmation' === $message['Type'] ) {
			$confirmed = self::is_sns_url( $message['SubscribeURL'], $topic ) ? wp_remote_get( $message['SubscribeURL'], array( 'timeout' => 10 ) ) : null;
			$ok        = 200 === (int) wp_remote_retrieve_response_code( $confirmed );
			if ( $ok ) {
				// Only a real report proves that the domain is linked to the topic as well.
				update_option( 'bcsend_ses_subscribed', time(), false );
			}
			Bcsend_Logger::log( 'ses', $ok ? 'Amazon bounce and complaint reports are connected.' : 'Confirming the Amazon reports failed.', '', $ok ? 'info' : 'error' );
			return new WP_REST_Response( array( 'confirmed' => $ok ), $ok ? 200 : 500 );
		}

		if ( 'Notification' === $message['Type'] ) {
			$event = json_decode( (string) $message['Message'], true );
			update_option( 'bcsend_ses_reports_on', time(), false );
			if ( is_array( $event ) ) {
				self::process( $event );
			}
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Apply one SES report. Safe to run twice for the same report.
	 *
	 * @param array $event Report.
	 * @return void
	 */
	public static function process( $event ) {
		$type       = isset( $event['notificationType'] ) ? $event['notificationType'] : ( isset( $event['eventType'] ) ? $event['eventType'] : '' );
		$message_id = isset( $event['mail']['messageId'] ) ? (string) $event['mail']['messageId'] : '';

		if ( 'Bounce' === $type && isset( $event['bounce']['bouncedRecipients'] ) ) {
			// A forwarded address can fail under another name, so the one Beacon wrote to counts.
			$written_to = isset( $event['mail']['destination'] ) && is_array( $event['mail']['destination'] ) && 1 === count( $event['mail']['destination'] ) ? self::address( (string) reset( $event['mail']['destination'] ) ) : '';
			foreach ( (array) $event['bounce']['bouncedRecipients'] as $recipient ) {
				$email  = isset( $recipient['emailAddress'] ) ? self::address( $recipient['emailAddress'] ) : '';
				$detail = isset( $recipient['diagnosticCode'] ) ? (string) $recipient['diagnosticCode'] : '';
				$person = '' !== $written_to ? $written_to : $email;
				$send   = self::find_send( $message_id, $person );
				if ( ! $send && Bcsend_Ses_Client::is_simulator( $person ) ) {
					// Beacon's own test. That it arrived is all it should show.
					continue;
				}

				list( $type, $why ) = Bcsend_Reviews::classify( $event['bounce'], $recipient );
				// Amazon puts the most useful part between < and >, which would be removed as if it were HTML.
				$detail = substr( sanitize_text_field( str_replace( array( '<', '>' ), array( ' (', ')' ), $detail ) ), 0, 500 );
				if ( 'hard' === $type ) {
					Bcsend_Contacts::suppress( $email, 'hard_bounce', $detail );
					if ( $email !== $person ) {
						$type = 'dead';
						$why  = 'forward';
					}
				}

				self::update_bounce( $send, $type, $detail );
				if ( in_array( $type, array( 'soft', 'dead', 'unclear' ), true ) && ! Bcsend_Contacts::suppressed( array( $person ) ) ) {
					Bcsend_Reviews::add( $message_id, $person, $type, $why, $detail, $send );
				}

				if ( 'hard' === $type ) {
					self::note_in_email_log( $message_id, 'Bounced: ' . $email . ' ' . $detail );
				} elseif ( in_array( $type, array( 'soft', 'dead' ), true ) && ! Bcsend_Contacts::suppressed( array( $person ) ) ) {
					self::note_in_email_log( $message_id, 'Not delivered: ' . $email . ' ' . $detail );
				}
			}
		}

		if ( 'Complaint' === $type && isset( $event['complaint']['complainedRecipients'] ) ) {
			if ( isset( $event['complaint']['complaintFeedbackType'] ) && 'not-spam' === $event['complaint']['complaintFeedbackType'] ) {
				return;
			}
			foreach ( (array) $event['complaint']['complainedRecipients'] as $recipient ) {
				$email = isset( $recipient['emailAddress'] ) ? self::address( $recipient['emailAddress'] ) : '';
				if ( Bcsend_Ses_Client::is_simulator( $email ) && ! self::find_send( $message_id, $email ) ) {
					continue;
				}
				Bcsend_Contacts::suppress( $email, 'spam_complaint' );
				self::update_send( $message_id, $email, array( 'complained_at' => Bcsend_Contacts::now() ) );
				self::note_in_email_log( $message_id, 'Reported as spam: ' . $email );
			}
		}
	}

	/**
	 * Bare address from "Name <address>".
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function address( $value ) {
		return Bcsend_Contacts::normalize( preg_match( '/<([^<>]+)>/', $value, $m ) ? $m[1] : $value );
	}

	/**
	 * The newsletter row a report is about.
	 *
	 * @param string $message_id SES message ID.
	 * @param string $email      Address.
	 * @return array|null
	 */
	private static function find_send( $message_id, $email ) {
		global $wpdb;

		$table = Bcsend_Contacts::table( 'sends' );

		return '' === $message_id ? null : $wpdb->get_row( $wpdb->prepare( "SELECT id, mailing_id, sent_at, bounce_type FROM {$table} WHERE message_id = %s AND email = %s", $message_id, $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- The plugin's own table; its name is prefix + literal.
	}

	/**
	 * Write a bounce on its newsletter row. Reports can come twice and in any
	 * order, so one that says less never replaces one that says more.
	 *
	 * @param array|null $send   Newsletter row.
	 * @param string     $type   Type from Bcsend_Reviews::classify().
	 * @param string     $detail What the mail server said.
	 * @return void
	 */
	private static function update_bounce( $send, $type, $detail ) {
		global $wpdb;

		$known = $send && isset( Bcsend_Reviews::RANK[ $send['bounce_type'] ] ) ? Bcsend_Reviews::RANK[ $send['bounce_type'] ] : 0;
		if ( $send && Bcsend_Reviews::RANK[ $type ] > $known ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
				Bcsend_Contacts::table( 'sends' ),
				array(
					'bounce_type'   => $type,
					'bounce_reason' => $detail,
					'bounced_at'    => Bcsend_Contacts::now(),
				),
				array( 'id' => (int) $send['id'] )
			);
		}
	}

	/**
	 * Update the newsletter row this report is about.
	 *
	 * @param string $message_id SES message ID.
	 * @param string $email      Address.
	 * @param array  $data       Columns.
	 * @return void
	 */
	private static function update_send( $message_id, $email, $data ) {
		global $wpdb;

		if ( '' === $message_id || '' === $email ) {
			return;
		}
		$wpdb->update(
			Bcsend_Contacts::table( 'sends' ),
			$data,
			array(
				'message_id' => $message_id,
				'email'      => $email,
			)
		);
	}

	/**
	 * Show the problem in the Email Log.
	 *
	 * @param string $message_id SES message ID.
	 * @param string $note       Note.
	 * @return void
	 */
	private static function note_in_email_log( $message_id, $note ) {
		global $wpdb;

		if ( '' !== $message_id ) {
			$wpdb->update(
				$wpdb->prefix . 'bcsend_email_log',
				array(
					'status'        => 'failed',
					'error_message' => substr( sanitize_text_field( $note ), 0, 1000 ),
				),
				array( 'brevo_message_id' => $message_id )
			);
		}
	}

	/**
	 * Whether an address belongs to Amazon SNS.
	 *
	 * @param mixed  $url   URL.
	 * @param string $topic Topic ARN, which names the region.
	 * @return bool
	 */
	private static function is_sns_url( $url, $topic ) {
		$parts = explode( ':', $topic );

		return is_string( $url ) && isset( $parts[3] ) && 0 === strpos( $url, 'https://sns.' . $parts[3] . '.amazonaws.com/' );
	}

	/**
	 * Check Amazon's signature on a message.
	 *
	 * @param array $message SNS message.
	 * @return bool
	 */
	private static function is_authentic( $message ) {
		$type   = isset( $message['Type'] ) ? $message['Type'] : '';
		$fields = 'Notification' === $type
			? array( 'Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type' )
			: array( 'Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type' );
		$signed = '';
		foreach ( $fields as $field ) {
			if ( ! isset( $message[ $field ] ) ) {
				if ( 'Subject' === $field ) {
					continue;
				}
				return false;
			}
			if ( ! is_string( $message[ $field ] ) ) {
				return false;
			}
			$signed .= $field . "\n" . $message[ $field ] . "\n";
		}

		$cert_url  = isset( $message['SigningCertURL'] ) ? $message['SigningCertURL'] : '';
		$signature = isset( $message['Signature'] ) && is_string( $message['Signature'] ) ? base64_decode( $message['Signature'], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SNS signatures are base64.
		if ( ! $signature || ! self::is_sns_url( $cert_url, $message['TopicArn'] ) || ! preg_match( '#amazonaws\.com/SimpleNotificationService-[a-zA-Z0-9]+\.pem$#', $cert_url ) ) {
			return false;
		}

		$certificate = self::certificate( $cert_url );
		$key         = '' !== $certificate ? openssl_pkey_get_public( $certificate ) : false;
		$algorithm   = isset( $message['SignatureVersion'] ) && '2' === (string) $message['SignatureVersion'] ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

		return $key && 1 === openssl_verify( $signed, $signature, $key, $algorithm );
	}

	/**
	 * Amazon's signing certificate, kept for a week.
	 *
	 * @param string $url Certificate address, already checked.
	 * @return string PEM or ''.
	 */
	private static function certificate( $url ) {
		$key         = 'bcsend_sns_' . md5( $url );
		$certificate = get_transient( $key );
		if ( is_string( $certificate ) && '' !== $certificate ) {
			return $certificate;
		}

		// Made-up certificate names must not make this site fetch without end.
		$fetches = (int) get_transient( 'bcsend_sns_fetches' );
		if ( $fetches >= 10 ) {
			return '';
		}
		set_transient( 'bcsend_sns_fetches', $fetches + 1, HOUR_IN_SECONDS );

		$response    = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);
		$certificate = 200 === (int) wp_remote_retrieve_response_code( $response ) ? (string) wp_remote_retrieve_body( $response ) : '';
		if ( false === strpos( $certificate, '-----BEGIN CERTIFICATE-----' ) ) {
			return '';
		}
		set_transient( $key, $certificate, WEEK_IN_SECONDS );

		return $certificate;
	}
}

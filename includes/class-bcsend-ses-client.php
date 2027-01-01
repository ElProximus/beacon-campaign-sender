<?php
/**
 * Amazon SES client for Beacon Campaign Sender.
 *
 * Talks to the SES v2 API directly (signed requests, no AWS SDK) and turns
 * Beacon's email payloads into MIME messages.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Ses_Client
 *
 * Every error it returns carries a 'kind' in its data, so callers can tell
 * whether an email may be tried again:
 *   - connect   Amazon was never reached.
 *   - lost      The answer got lost; the email may have been accepted.
 *   - throttle  Too fast; try again shortly.
 *   - quota     The daily limit is used up.
 *   - server    Amazon had a problem of its own.
 *   - account   Key, permission or account problem; affects every email.
 *   - recipient This one email was refused.
 *   - blocked   Every recipient is on Beacon's own block list.
 */
class Bcsend_Ses_Client {

	/**
	 * Transient counting recent connection failures.
	 */
	const DOWN_TRANSIENT = 'bcsend_ses_down';

	/**
	 * Connection failures after which Amazon is skipped for a while.
	 */
	const DOWN_AFTER = 2;

	/**
	 * Largest message (before encoding) sent through the API.
	 */
	const MAX_BYTES = 28311552;

	/**
	 * Access key ID.
	 *
	 * @var string
	 */
	private $access_key = '';

	/**
	 * Secret access key.
	 *
	 * @var string
	 */
	private $secret_key = '';

	/**
	 * AWS region.
	 *
	 * @var string
	 */
	private $region = '';

	/**
	 * Constructor. Reads the saved (or wp-config) credentials.
	 */
	public function __construct() {
		$settings     = get_option( 'bcsend_settings', array() );
		$this->region = isset( $settings['ses_region'] ) && self::is_region( $settings['ses_region'] ) ? $settings['ses_region'] : 'us-east-1';

		if ( defined( 'BCSEND_SES_ACCESS_KEY' ) && defined( 'BCSEND_SES_SECRET_KEY' ) ) {
			$this->access_key = (string) BCSEND_SES_ACCESS_KEY;
			$this->secret_key = (string) BCSEND_SES_SECRET_KEY;
			return;
		}

		$this->access_key = ! empty( $settings['ses_access_key'] ) ? (string) Bcsend_Encryption::decrypt( $settings['ses_access_key'] ) : '';
		$this->secret_key = ! empty( $settings['ses_secret_key'] ) ? (string) Bcsend_Encryption::decrypt( $settings['ses_secret_key'] ) : '';
	}

	/**
	 * Whether a value looks like an AWS region (it becomes part of a hostname).
	 *
	 * @param string $region Region.
	 * @return bool
	 */
	public static function is_region( $region ) {
		return (bool) preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', (string) $region );
	}

	/**
	 * Whether credentials are present.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->access_key && '' !== $this->secret_key;
	}

	/**
	 * Whether Amazon failed to answer several times in the last minutes.
	 *
	 * @return bool
	 */
	public static function is_down() {
		return (int) get_transient( self::DOWN_TRANSIENT ) >= self::DOWN_AFTER;
	}

	/**
	 * Account status: sandbox or production, limits, sending enabled.
	 *
	 * @return array|WP_Error
	 */
	public function get_account() {
		return $this->request( 'GET', '/v2/email/account' );
	}

	/**
	 * Verification and DKIM details of a domain.
	 *
	 * @param string $domain Domain.
	 * @return array|WP_Error
	 */
	public function get_identity( $domain ) {
		return $this->request( 'GET', '/v2/email/identities/' . rawurlencode( strtolower( $domain ) ) );
	}

	/**
	 * Emails per second Amazon allows, cached for an hour.
	 *
	 * @return float
	 */
	public function max_send_rate() {
		$rate = get_transient( 'bcsend_ses_rate' );
		if ( false === $rate ) {
			$account = $this->get_account();
			$rate    = ! is_wp_error( $account ) && ! empty( $account['SendQuota']['MaxSendRate'] ) ? (float) $account['SendQuota']['MaxSendRate'] : 1.0;
			set_transient( 'bcsend_ses_rate', $rate, HOUR_IN_SECONDS );
		}

		return max( 0.5, (float) $rate );
	}

	/**
	 * Send one email.
	 *
	 * @param array $payload  Beacon email payload: sender, to, cc, bcc, replyTo, subject,
	 *                        htmlContent, textContent, attachment[{name,content}], headers[name=>value].
	 * @param int   $attempts How often to try when Amazon was surely not reached or too busy.
	 * @return array|WP_Error Array with messageId.
	 */
	public function send( $payload, $attempts = 2 ) {
		$mime = $this->build_mime( $payload );
		if ( is_wp_error( $mime ) ) {
			return $mime;
		}

		$destination = array();
		foreach ( array(
			'to'  => 'ToAddresses',
			'cc'  => 'CcAddresses',
			'bcc' => 'BccAddresses',
		) as $key => $name ) {
			if ( ! empty( $payload[ $key ] ) ) {
				$destination[ $name ] = array_values( wp_list_pluck( $payload[ $key ], 'email' ) );
			}
		}

		// Amazon puts this in place of the From line of the message, so it must carry the name too.
		$from = preg_match( '/^From: (.+(?:\r?\n[ \t].+)*)/m', $mime, $m ) ? trim( preg_replace( '/\r?\n[ \t]+/', ' ', $m[1] ) ) : $payload['sender']['email'];

		$body = array(
			'FromEmailAddress' => $from,
			'Destination'      => $destination,
			'Content'          => array( 'Raw' => array( 'Data' => base64_encode( $mime ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by the SES API.
		);

		for ( $attempt = 1; ; $attempt++ ) {
			$began    = microtime( true );
			$response = $this->request( 'POST', '/v2/email/outbound-emails', $body );
			if ( ! is_wp_error( $response ) ) {
				return array( 'messageId' => isset( $response['MessageId'] ) ? (string) $response['MessageId'] : '' );
			}

			// Somebody may be waiting at the checkout: no second try after a slow first one.
			if ( $attempt >= $attempts || microtime( true ) - $began > 3 || ! in_array( self::kind( $response ), array( 'connect', 'throttle', 'server' ), true ) ) {
				return $response;
			}

			usleep( 700000 );
		}
	}

	/**
	 * Write to one of Amazon's own test mailboxes. Nobody gets this email, and it
	 * counts neither for the daily limit nor for the account's reputation.
	 *
	 * @param string $mailbox success or bounce.
	 * @param string $subject Subject.
	 * @return array|WP_Error Array with messageId.
	 */
	public function send_test( $mailbox, $subject ) {
		$settings = get_option( 'bcsend_settings', array() );

		return $this->send(
			array(
				'sender'      => array(
					'name'  => isset( $settings['brevo_sender_name'] ) ? $settings['brevo_sender_name'] : '',
					'email' => isset( $settings['brevo_sender_email'] ) ? $settings['brevo_sender_email'] : '',
				),
				'to'          => array( array( 'email' => $mailbox . '@simulator.amazonses.com' ) ),
				'subject'     => $subject,
				'textContent' => $subject,
			)
		);
	}

	/**
	 * Whether an address is one of Amazon's test mailboxes.
	 *
	 * @param string $email Address.
	 * @return bool
	 */
	public static function is_simulator( $email ) {
		return (bool) preg_match( '/@simulator\.amazonses\.com$/i', $email );
	}

	/**
	 * The kind of a client error (see the class description).
	 *
	 * @param mixed $error Error.
	 * @return string
	 */
	public static function kind( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;

		return is_array( $data ) && isset( $data['kind'] ) ? (string) $data['kind'] : '';
	}

	/**
	 * Build the raw message with WordPress's own PHPMailer.
	 *
	 * @param array $payload Email payload.
	 * @return string|WP_Error
	 */
	private function build_mime( $payload ) {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		try {
			$mailer                                    = new \PHPMailer\PHPMailer\PHPMailer( true );
			\PHPMailer\PHPMailer\PHPMailer::$validator = static function ( $email ) {
				return (bool) is_email( $email );
			};

			// "smtp" keeps Bcc out of the headers; nothing is sent from here.
			$mailer->Mailer   = 'smtp';
			$mailer->CharSet  = 'UTF-8';
			$mailer->Encoding = 'quoted-printable';
			$mailer->XMailer  = ' ';
			$mailer->setFrom( $payload['sender']['email'], isset( $payload['sender']['name'] ) ? $payload['sender']['name'] : '', false );

			foreach ( array(
				'to'  => 'addAddress',
				'cc'  => 'addCC',
				'bcc' => 'addBCC',
			) as $key => $method ) {
				foreach ( isset( $payload[ $key ] ) ? $payload[ $key ] : array() as $recipient ) {
					$mailer->$method( $recipient['email'], isset( $recipient['name'] ) ? $recipient['name'] : '' );
				}
			}

			if ( ! empty( $payload['replyTo']['email'] ) ) {
				$mailer->addReplyTo( $payload['replyTo']['email'], isset( $payload['replyTo']['name'] ) ? $payload['replyTo']['name'] : '' );
			}

			$mailer->Subject = isset( $payload['subject'] ) ? wp_specialchars_decode( (string) $payload['subject'], ENT_QUOTES ) : '';

			if ( ! empty( $payload['htmlContent'] ) ) {
				$mailer->isHTML( true );
				$mailer->Body    = $payload['htmlContent'];
				$mailer->AltBody = ! empty( $payload['textContent'] ) ? $payload['textContent'] : self::html_to_text( $payload['htmlContent'] );
			} else {
				$mailer->isHTML( false );
				$mailer->Body = isset( $payload['textContent'] ) && '' !== $payload['textContent'] ? $payload['textContent'] : ' ';
			}

			// Quoted-printable would otherwise write a bare line feed as "=0A", which strict mail programs do not read as a line break.
			$mailer->Body    = \PHPMailer\PHPMailer\PHPMailer::normalizeBreaks( (string) $mailer->Body, "\r\n" );
			$mailer->AltBody = \PHPMailer\PHPMailer\PHPMailer::normalizeBreaks( (string) $mailer->AltBody, "\r\n" );

			foreach ( isset( $payload['headers'] ) ? $payload['headers'] : array() as $name => $value ) {
				$mailer->addCustomHeader( $name, $value );
			}

			foreach ( isset( $payload['attachment'] ) ? $payload['attachment'] : array() as $file ) {
				$mailer->addStringAttachment( base64_decode( $file['content'] ), $file['name'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Attachment content is carried as base64.
			}

			$mailer->preSend();
			$mime = $mailer->getSentMIMEMessage();
		} catch ( \Exception $e ) {
			return self::error( 'recipient', $e->getMessage(), 400 );
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		if ( strlen( $mime ) > self::MAX_BYTES ) {
			return self::error( 'recipient', __( 'This email and its attachments are too large for Amazon SES.', 'beacon-campaign-sender' ), 400 );
		}

		return $mime;
	}

	/**
	 * Plain-text version of an HTML email, keeping link addresses.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function html_to_text( $html ) {
		$text = preg_replace( '/<(style|script|head|title)\b[^>]*>.*?<\/\1>/is', '', (string) $html );
		$text = preg_replace_callback(
			'/<a\b[^>]*?href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is',
			static function ( $m ) {
				$label = trim( wp_strip_all_tags( $m[3] ) );
				$url   = trim( $m[2] );
				if ( '' === $label || $label === $url || 0 !== stripos( $url, 'http' ) ) {
					return '' !== $label ? $label : '';
				}
				return $label . ' (' . $url . ')';
			},
			(string) $text
		);
		$text = preg_replace( '/<li\b[^>]*>/i', "\n- ", (string) $text );
		$text = preg_replace( '/<(br|\/p|\/div|\/h[1-6]|\/tr|\/table|\/ul|\/ol)\b[^>]*>/i', "\n", (string) $text );
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text );
		$text = preg_replace( '/ ?\n ?/', "\n", (string) $text );

		return trim( (string) preg_replace( '/\n{3,}/', "\n\n", (string) $text ) );
	}

	/**
	 * Make a signed request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   API path.
	 * @param array|null $body   Request body.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null ) {
		if ( ! $this->is_configured() ) {
			return self::error( 'account', __( 'The Amazon SES access key is missing.', 'beacon-campaign-sender' ), 403 );
		}

		$host    = 'email.' . $this->region . '.amazonaws.com';
		$payload = null === $body ? '' : (string) wp_json_encode( $body );
		$headers = $this->sign( $method, $host, $path, $payload, time() );

		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_request(
			'https://' . $host . $path,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => '' === $payload ? null : $payload,
				// Large attachments need time to upload; a normal email must not hold up a checkout.
				'timeout'     => strlen( $payload ) > 1048576 ? 45 : 12,
				'redirection' => 0,
			)
		);

		if ( is_wp_error( $response ) ) {
			// These happen before anything was sent, so trying again is safe. "Operation timed out" is not one of them.
			$kind = preg_match( '/cURL error (6|7|35)\b|cURL error 28: (Connection timed out|Failed to connect|Resolving timed out|SSL connection timeout)/i', $response->get_error_message() ) ? 'connect' : 'lost';
			$this->note_health( false );
			return self::error( $kind, $response->get_error_message(), 0 );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( $code >= 200 && $code < 300 ) {
			$this->note_health( true );
			return $data;
		}

		$this->note_health( $code < 500 );

		$type    = (string) wp_remote_retrieve_header( $response, 'x-amzn-errortype' );
		$type    = '' !== $type ? $type : ( isset( $data['__type'] ) ? (string) $data['__type'] : '' );
		$type    = preg_replace( '/^.*#|:.*$/', '', $type );
		$message = isset( $data['message'] ) ? (string) $data['message'] : ( isset( $data['Message'] ) ? (string) $data['Message'] : '' );
		$message = '' !== $message ? $message : 'Amazon SES returned HTTP ' . $code;

		return self::error( $this->classify( $code, $type, $message ), $message, $code, $type );
	}

	/**
	 * Sort an API error into a kind.
	 *
	 * @param int    $code    HTTP status.
	 * @param string $type    AWS error type.
	 * @param string $message Message.
	 * @return string
	 */
	private function classify( $code, $type, $message ) {
		if ( $code >= 500 ) {
			return 'server';
		}

		if ( 429 === $code || 'LimitExceededException' === $type ) {
			return false !== stripos( $message, 'daily' ) ? 'quota' : 'throttle';
		}

		if ( 403 === $code || 401 === $code || in_array( $type, array( 'AccountSuspendedException', 'SendingPausedException', 'MailFromDomainNotVerifiedException', 'NotFoundException' ), true ) ) {
			return 'account';
		}

		// "Email address is not verified" names the sender when our own domain is the problem.
		$settings = get_option( 'bcsend_settings', array() );
		$sender   = isset( $settings['brevo_sender_email'] ) ? (string) $settings['brevo_sender_email'] : '';
		if ( 'MessageRejected' === $type && '' !== $sender && false !== stripos( $message, $sender ) ) {
			return 'account';
		}

		return 'recipient';
	}

	/**
	 * Remember whether Amazon answered, so an outage does not slow every page.
	 *
	 * @param bool $answered Whether it answered.
	 * @return void
	 */
	private function note_health( $answered ) {
		$failures = (int) get_transient( self::DOWN_TRANSIENT );

		if ( $answered ) {
			if ( $failures ) {
				delete_transient( self::DOWN_TRANSIENT );
			}
			return;
		}

		set_transient( self::DOWN_TRANSIENT, $failures + 1, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Build an error.
	 *
	 * @param string $kind    Error kind.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param string $type    AWS error type.
	 * @return WP_Error
	 */
	public static function error( $kind, $message, $status = 0, $type = '' ) {
		return new WP_Error(
			'bcsend_ses_error',
			$message,
			array(
				'kind'        => $kind,
				'status_code' => $status,
				'aws_type'    => $type,
			)
		);
	}

	/**
	 * AWS Signature Version 4 headers.
	 *
	 * @param string $method  HTTP method.
	 * @param string $host    Host.
	 * @param string $path    Path, already URL-encoded once.
	 * @param string $payload Body.
	 * @param int    $time    Unix time.
	 * @return array
	 */
	public function sign( $method, $host, $path, $payload, $time ) {
		$stamp = gmdate( 'Ymd\THis\Z', $time );
		$day   = substr( $stamp, 0, 8 );
		$scope = $day . '/' . $this->region . '/ses/aws4_request';

		// Every service but S3 signs the path encoded a second time.
		$canonical_path = str_replace( '%2F', '/', rawurlencode( $path ) );
		$canonical      = implode( "\n", array( $method, $canonical_path, '', 'host:' . $host, 'x-amz-date:' . $stamp, '', 'host;x-amz-date', hash( 'sha256', $payload ) ) );
		$to_sign        = implode( "\n", array( 'AWS4-HMAC-SHA256', $stamp, $scope, hash( 'sha256', $canonical ) ) );

		$key = 'AWS4' . $this->secret_key;
		foreach ( array( $day, $this->region, 'ses', 'aws4_request' ) as $part ) {
			$key = hash_hmac( 'sha256', $part, $key, true );
		}

		return array(
			'X-Amz-Date'    => $stamp,
			'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . $this->access_key . '/' . $scope . ', SignedHeaders=host;x-amz-date, Signature=' . hash_hmac( 'sha256', $to_sign, $key ),
		);
	}
}

<?php
/**
 * Email routing for all WordPress emails, via Brevo or Amazon SES.
 *
 * Intercepts wp_mail() via the pre_wp_mail filter and sends through
 * the email service chosen in Beacon Campaign Sender. No separate SMTP credentials needed.
 *
 * @package Bcsend_Plugin
 * @since   2.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Smtp
 *
 * Routes WordPress email through Brevo's transactional email API,
 * overrides From headers, logs success/failure, and detects conflicts
 * with WP Mail SMTP.
 *
 * @since 2.2.0
 */
class Bcsend_Smtp {

	/**
	 * Failure counter transient key.
	 *
	 * @var string
	 */
	const FAILURE_TRANSIENT = 'bcsend_smtp_failure_count';

	/**
	 * Failure notice dismissal transient key.
	 *
	 * @var string
	 */
	const FAILURE_DISMISSED_TRANSIENT = 'bcsend_smtp_failure_dismissed';

	/**
	 * Sender verification transient key.
	 *
	 * @var string
	 */
	const DOMAIN_STATUS_TRANSIENT = 'bcsend_sender_domain_verified';

	/**
	 * Failure count threshold before showing the admin notice.
	 *
	 * @var int
	 */
	const FAILURE_THRESHOLD = 3;

	/**
	 * Original email log ID when a resend is in progress.
	 *
	 * @var int|null
	 */
	public static $resend_from_id = null;

	/**
	 * One-shot flag to bypass Beacon Campaign Sender SMTP interception for the next wp_mail() call.
	 *
	 * @var bool
	 */
	public static $bypass_once = false;

	/**
	 * Whether an email nobody could send is kept and tried again. Off for messages that their sender repeats itself.
	 *
	 * @var bool
	 */
	public static $keep_failed = true;

	/**
	 * Whether email routing is enabled.
	 *
	 * @var bool
	 */
	private $enabled;

	/**
	 * Whether to force From name/email on all emails.
	 *
	 * @var bool
	 */
	private $force_from;

	/**
	 * Email service for website mail (Brevo or Amazon SES).
	 *
	 * @var Bcsend_Brevo_API|Bcsend_SES_API
	 */
	private $service;

	/**
	 * Email handed to the web host because the service failed: payload and error.
	 *
	 * @var array|null
	 */
	private $handed_over = null;

	/**
	 * Sender name from Beacon Campaign Sender settings.
	 *
	 * @var string
	 */
	private $sender_name;

	/**
	 * Sender email from Beacon Campaign Sender settings.
	 *
	 * @var string
	 */
	private $sender_email;

	/**
	 * Constructor. Reads settings and picks the email service.
	 */
	public function __construct() {
		$settings = get_option( 'bcsend_settings', array() );

		$this->enabled      = ! empty( $settings['smtp_routing_enabled'] );
		$this->force_from   = ! empty( $settings['smtp_force_from'] );
		$this->sender_name  = isset( $settings['brevo_sender_name'] ) ? $settings['brevo_sender_name'] : '';
		$this->sender_email = isset( $settings['brevo_sender_email'] ) ? $settings['brevo_sender_email'] : '';
		$this->service      = bcsend_mail_api( 'site' );
	}

	/**
	 * Register hooks. Only adds mail hooks when the feature is enabled. With a
	 * missing or unreadable key every email goes to the web host, but it is
	 * still logged and tried again.
	 *
	 * @return void
	 */
	public function init() {
		// Conflict notice on admin pages (always registered when enabled).
		if ( is_admin() && $this->enabled ) {
			add_action( 'admin_notices', array( $this, 'admin_conflict_notice' ) );
			add_action( 'admin_notices', array( $this, 'admin_failure_notice' ) );
			add_action( 'admin_notices', array( $this, 'admin_domain_notice' ) );
			add_action( 'wp_ajax_bcsend_dismiss_smtp_failure', array( __CLASS__, 'ajax_dismiss_failure_notice' ) );
		}

		if ( ! $this->enabled ) {
			return;
		}

		// No key was ever saved, so there is no service to use. A key that cannot be read any more is another matter: that is logged and reported.
		$settings = get_option( 'bcsend_settings', array() );
		if ( ! $this->service->is_configured() && ! $this->service instanceof Bcsend_SES_API && empty( $settings['brevo_api_key'] ) ) {
			return;
		}

		// Intercept wp_mail() and send via the email service (WP 5.7+).
		add_filter( 'pre_wp_mail', array( $this, 'send_via_api' ), 10, 2 );

		// See how it ended when the web host had to take over.
		add_action( 'wp_mail_succeeded', array( $this, 'host_delivered' ) );
		add_action( 'wp_mail_failed', array( $this, 'host_failed' ) );

		// Force From name/email if enabled.
		if ( $this->force_from && ! empty( $this->sender_email ) ) {
			add_filter( 'wp_mail_from', array( $this, 'override_from' ), PHP_INT_MAX );
			add_filter( 'wp_mail_from_name', array( $this, 'override_from_name' ), PHP_INT_MAX );
		}
	}

	/**
	 * Intercept wp_mail() and send via Brevo transactional API.
	 *
	 * @param null|bool $pre  Short-circuit return value. Null to continue with default.
	 * @param array     $atts wp_mail attributes: to, subject, message, headers, attachments.
	 * @return bool|null True on success, false on failure, null to fall through.
	 */
	public function send_via_api( $pre, $atts ) {
		// If another filter already handled it, don't interfere.
		if ( null !== $pre ) {
			return $pre;
		}

		if ( self::$bypass_once ) {
			self::$bypass_once = false;
			return null;
		}

		$to          = isset( $atts['to'] ) ? $atts['to'] : '';
		$subject     = isset( $atts['subject'] ) ? $atts['subject'] : '';
		$message     = isset( $atts['message'] ) ? $atts['message'] : '';
		$headers     = isset( $atts['headers'] ) ? $atts['headers'] : '';
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();

		// Parse recipients.
		$to_addresses = $this->parse_recipients( $to );
		if ( empty( $to_addresses ) ) {
			$this->log_error( $to, $subject, 'No valid recipients.' );
			return false;
		}

		// Parse headers for CC, BCC, Reply-To, Content-Type.
		$parsed   = $this->parse_headers( $headers );
		$cc       = $parsed['cc'];
		$bcc      = $parsed['bcc'];
		$reply_to = $parsed['reply_to'];
		$is_html  = $parsed['is_html'];

		// Determine sender.
		$from_email = $this->force_from ? $this->sender_email : ( $parsed['from_email'] ?: $this->sender_email );
		$from_name  = $this->force_from ? $this->sender_name : ( $parsed['from_name'] ?: $this->sender_name );

		// Build API payload.
		$payload = array(
			'sender'  => array(
				'name'  => $from_name,
				'email' => $from_email,
			),
			'to'      => $to_addresses,
			'subject' => $subject,
		);

		// Content.
		if ( $is_html ) {
			$payload['htmlContent'] = $message;
		} else {
			$payload['textContent'] = $message;
		}

		// CC.
		if ( ! empty( $cc ) ) {
			$payload['cc'] = $cc;
		}

		// BCC.
		if ( ! empty( $bcc ) ) {
			$payload['bcc'] = $bcc;
		}

		// Reply-To.
		if ( ! empty( $reply_to ) ) {
			$payload['replyTo'] = $reply_to;
		}

		// Attachments.
		$missing = array();
		if ( ! empty( $attachments ) ) {
			list( $api_attachments, $missing ) = $this->process_attachments( $attachments );
			if ( ! empty( $api_attachments ) ) {
				$payload['attachment'] = $api_attachments;
			}
		}

		// Dead and spam-reported addresses. Never write to them, also not through the web host.
		$left_out = array();
		if ( $this->service instanceof Bcsend_SES_API ) {
			list( $cleaned, $left_out ) = Bcsend_Contacts::without_suppressed( $payload );
			$payload                    = empty( $cleaned['to'] ) ? $payload : $cleaned;
		}

		$notes = array();
		if ( $missing ) {
			/* translators: %s: file names */
			$notes[] = sprintf( __( 'Sent without these files, which could not be read or are too large: %s.', 'beacon-campaign-sender' ), implode( ', ', $missing ) );
		}
		if ( $left_out ) {
			/* translators: %s: email addresses */
			$notes[] = sprintf( __( 'Not sent to these blocked addresses: %s.', 'beacon-campaign-sender' ), implode( ', ', $left_out ) );
		}
		$notes = implode( ' ', $notes );

		$log_data = array(
			'to_email'           => is_array( $to ) ? implode( ', ', $to ) : $to,
			'cc'                 => ! empty( $cc ) ? wp_json_encode( $cc ) : null,
			'bcc'                => ! empty( $bcc ) ? wp_json_encode( $bcc ) : null,
			'subject'            => $subject,
			'body'               => $message,
			'headers'            => is_array( $headers ) ? implode( "\r\n", $headers ) : $headers,
			'is_html'            => $is_html ? 1 : 0,
			'attachments'        => ! empty( $attachments ) ? wp_json_encode( $attachments ) : null,
			'from_name'          => $from_name,
			'from_email'         => $from_email,
			'resent_from_log_id' => self::$resend_from_id ? (int) self::$resend_from_id : null,
		);
		$log_data = Bcsend_Email_Log::prepare_log_data( $log_data );

		$response = $this->service->is_configured()
			? $this->service->send_transactional( $payload )
			: new WP_Error( 'bcsend_not_configured', __( 'The key of the email service is missing or cannot be read. Enter it again under Beacon > Settings.', 'beacon-campaign-sender' ) );

		// Success (201 = created, 202 = accepted/scheduled).
		if ( ! is_wp_error( $response ) ) {
			$log_data['status']        = 'sent';
			$log_data['error_message'] = '' !== $notes ? $notes : null;
			// Brevo IDs look like "<...@smtp-relay...>"; sanitize_text_field()
			// would strip them as HTML tags, so keep printable ASCII instead.
			$log_data['brevo_message_id'] = isset( $response['messageId'] ) ? substr( preg_replace( '/[^\x21-\x7E]/', '', (string) $response['messageId'] ), 0, 100 ) : null;
			Bcsend_Email_Log::insert( $log_data );

			$to_log = is_array( $to ) ? implode( ', ', $to ) : $to;
			Bcsend_Logger::log( 'wp_email', sprintf( 'Email sent to %s: %s', $to_log, $subject ) );

			// Fire the success action so other plugins know.
			do_action( 'wp_mail_succeeded', $atts );

			return true;
		}

		$error_data = $response->get_error_data();
		$error_code = is_array( $error_data ) && isset( $error_data['status_code'] )
			? (int) $error_data['status_code']
			: 0;
		$error_msg  = trim( $response->get_error_message() . ' ' . $notes );

		self::record_smtp_failure();

		if ( ! $this->is_retryable_error( $error_code, $response ) ) {
			$log_data['status']        = 'failed';
			$log_data['error_message'] = $error_msg;
			Bcsend_Email_Log::insert( $log_data );

			$this->log_error( $to, $subject, $error_msg );
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $error_msg, $atts ) );
			return false;
		}

		$to_log = is_array( $to ) ? implode( ', ', $to ) : $to;

		$log_data['status']        = 'fallback_attempted';
		$log_data['error_message'] = $error_msg;
		$log_id                    = (int) Bcsend_Email_Log::insert( $log_data );

		Bcsend_Logger::log(
			'wp_email',
			sprintf( 'The email service failed for "%s" to %s. Handing it to the web host.', $subject, $to_log ),
			$error_msg,
			'warning'
		);

		if ( $left_out ) {
			// WordPress would also write to the blocked addresses, so the host gets the cleaned email.
			if ( Bcsend_Mail_Outbox::send_by_host( $payload ) ) {
				Bcsend_Email_Log::update( $log_id, array( 'status' => 'fallback_sent' ) );
				Bcsend_Mail_Outbox::alert( $error_msg );
				return true;
			}
			$this->keep_for_later( $payload, $log_id );
			return false;
		}

		$this->handed_over = array(
			'payload' => $payload,
			'error'   => $error_msg,
			'log_id'  => $log_id,
		);

		remove_filter( 'pre_wp_mail', array( $this, 'send_via_api' ), 10 );
		add_action( 'phpmailer_init', array( $this, 'restore_pre_wp_mail_filter' ), PHP_INT_MAX );

		return null;
	}

	/**
	 * Determine whether a Brevo failure is retryable.
	 *
	 * @param int      $status_code HTTP status code if present.
	 * @param WP_Error $error       Brevo error object.
	 * @return bool
	 */
	private function is_retryable_error( $status_code, $error ) {
		// Amazon: hand over everything except mail to addresses on our own block list.
		if ( 'bcsend_ses_error' === $error->get_error_code() ) {
			return 'blocked' !== Bcsend_Ses_Client::kind( $error );
		}

		// Brevo refused the key or the account, not this email: the web host can still send it.
		if ( in_array( $status_code, array( 401, 403 ), true ) ) {
			return true;
		}

		if ( in_array( $status_code, array( 400, 404 ), true ) ) {
			return false;
		}

		if ( $status_code >= 500 || 0 === $status_code ) {
			return true;
		}

		return 'brevo_api_error' === $error->get_error_code();
	}

	/**
	 * Parse recipients into Brevo API format.
	 *
	 * Handles string (comma-separated) and array input.
	 *
	 * @param string|array $to Recipients.
	 * @return array Array of {email, name} objects.
	 */
	private function parse_recipients( $to ) {
		if ( ! is_array( $to ) ) {
			$to = explode( ',', $to );
		}

		$addresses = array();

		foreach ( $to as $recipient ) {
			$recipient = trim( $recipient );
			if ( empty( $recipient ) ) {
				continue;
			}

			// Handle "Name <email>" format.
			if ( preg_match( '/^(.*)<(.+)>$/', $recipient, $matches ) ) {
				$address = array( 'email' => trim( $matches[2] ) );
				$name    = trim( $matches[1], ' "' );
				if ( '' !== $name ) {
					$address = array( 'name' => $name ) + $address;
				}
				$addresses[] = $address;
			} elseif ( is_email( $recipient ) ) {
				$addresses[] = array( 'email' => $recipient );
			}
		}

		return $addresses;
	}

	/**
	 * Parse email headers string or array into structured data.
	 *
	 * @param string|array $headers Raw headers.
	 * @return array Parsed data with cc, bcc, reply_to, from_email, from_name, is_html.
	 */
	private function parse_headers( $headers ) {
		$result = array(
			'cc'         => array(),
			'bcc'        => array(),
			'reply_to'   => null,
			'from_email' => '',
			'from_name'  => '',
			'is_html'    => false,
		);
		$type   = 'text/plain';

		if ( ! is_array( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", $headers ) );
		}

		foreach ( $headers as $header ) {
			$header = trim( $header );
			if ( empty( $header ) ) {
				continue;
			}

			// Split into name: value.
			$parts = explode( ':', $header, 2 );
			if ( count( $parts ) < 2 ) {
				continue;
			}

			$name  = strtolower( trim( $parts[0] ) );
			$value = trim( $parts[1] );

			switch ( $name ) {
				case 'content-type':
					$type = trim( explode( ';', $value )[0] );
					break;

				case 'cc':
					$parsed       = $this->parse_recipients( $value );
					$result['cc'] = array_merge( $result['cc'], $parsed );
					break;

				case 'bcc':
					$parsed        = $this->parse_recipients( $value );
					$result['bcc'] = array_merge( $result['bcc'], $parsed );
					break;

				case 'reply-to':
					$parsed = $this->parse_recipients( $value );
					if ( ! empty( $parsed ) ) {
						$result['reply_to'] = $parsed[0]; // Brevo accepts single reply-to.
					}
					break;

				case 'from':
					if ( preg_match( '/^(.*)<(.+)>$/', $value, $matches ) ) {
						$result['from_name']  = trim( $matches[1], ' "' );
						$result['from_email'] = trim( $matches[2] );
					} elseif ( is_email( $value ) ) {
						$result['from_email'] = $value;
					}
					break;
			}
		}

		// Other plugins choose the type with this WordPress filter instead of a header.
		// WooCommerce's "multipart" emails carry the HTML version as their text.
		$type              = strtolower( (string) apply_filters( 'wp_mail_content_type', $type ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
		$result['is_html'] = in_array( $type, array( 'text/html', 'multipart/alternative' ), true );

		return $result;
	}

	/**
	 * Process file attachments into Brevo API format.
	 *
	 * @param array|string $attachments File paths, one per line when a string. Text keys are the names to show.
	 * @return array Attachment objects with name and content (base64), and the names of files left out.
	 */
	private function process_attachments( $attachments ) {
		$result  = array();
		$missing = array();

		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}

		foreach ( $attachments as $name => $path ) {
			$path = trim( (string) $path );
			if ( '' === $path ) {
				continue;
			}
			$name = is_string( $name ) && '' !== $name ? $name : basename( $path );

			// Brevo has a 10MB total attachment limit.
			$content = is_file( $path ) && is_readable( $path ) && filesize( $path ) <= 10 * 1024 * 1024 ? file_get_contents( $path ) : false;
			if ( false === $content ) {
				$missing[] = $name;
				continue;
			}

			$result[] = array(
				'name'    => $name,
				'content' => base64_encode( $content ),
			);
		}

		return array( $result, $missing );
	}

	/**
	 * Log an email failure.
	 *
	 * @param string|array $to      Recipients.
	 * @param string       $subject Email subject.
	 * @param string       $error   Error message.
	 */
	private function log_error( $to, $subject, $error ) {
		$to_str = is_array( $to ) ? implode( ', ', $to ) : $to;

		$message = ! empty( $subject )
			? sprintf( 'Email to %s failed (%s): %s', $to_str, $subject, $error )
			: sprintf( 'Email to %s failed: %s', $to_str, $error );

		Bcsend_Logger::log( 'wp_email', $message, '', 'error' );
	}

	/**
	 * Track final SMTP failures for admin alerting.
	 *
	 * @return void
	 */
	private static function record_smtp_failure() {
		$count = (int) get_transient( self::FAILURE_TRANSIENT );
		$count = min( self::FAILURE_THRESHOLD + 1, $count + 1 );

		set_transient( self::FAILURE_TRANSIENT, $count, HOUR_IN_SECONDS );
	}

	/**
	 * Re-register the Brevo mail interceptor after a PHP mail fallback attempt.
	 *
	 * @return void
	 */
	public function restore_pre_wp_mail_filter() {
		remove_action( 'phpmailer_init', array( $this, 'restore_pre_wp_mail_filter' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', array( $this, 'send_via_api' ), 10, 2 );
	}

	/**
	 * The web host took an email the service could not send.
	 *
	 * @return void
	 */
	public function host_delivered() {
		if ( null === $this->handed_over ) {
			return;
		}

		$error = $this->handed_over['error'];
		Bcsend_Email_Log::update( $this->handed_over['log_id'], array( 'status' => 'fallback_sent' ) );
		$this->handed_over = null;
		Bcsend_Mail_Outbox::alert( $error );
	}

	/**
	 * The web host failed too: keep the email and try again later.
	 *
	 * @return void
	 */
	public function host_failed() {
		if ( null === $this->handed_over ) {
			return;
		}

		$payload           = $this->handed_over['payload'];
		$log_id            = $this->handed_over['log_id'];
		$this->handed_over = null;
		if ( ! has_filter( 'pre_wp_mail', array( $this, 'send_via_api' ) ) ) {
			$this->restore_pre_wp_mail_filter();
		}
		$this->keep_for_later( $payload, $log_id );
	}

	/**
	 * Keep an email that nobody could send, to try it again.
	 *
	 * @param array $payload Email payload.
	 * @param int   $log_id  Its line in the Email Log.
	 * @return void
	 */
	private function keep_for_later( $payload, $log_id ) {
		if ( ! self::$keep_failed ) {
			Bcsend_Email_Log::update( $log_id, array( 'status' => 'failed' ) );
		} elseif ( Bcsend_Mail_Outbox::add( $payload, $log_id ) ) {
			Bcsend_Email_Log::update( $log_id, array( 'status' => 'waiting' ) );
			Bcsend_Logger::log( 'wp_email', sprintf( 'The web host could not send "%s" either. Beacon will try again in a few minutes.', $payload['subject'] ), '', 'warning' );
		} else {
			Bcsend_Email_Log::update( $log_id, array( 'status' => 'failed' ) );
			Bcsend_Logger::log( 'wp_email', sprintf( 'Lost: "%s" could not be sent, and could not be kept for later.', $payload['subject'] ), '', 'error' );
		}
	}

	/**
	 * Override the From email address.
	 *
	 * @param string $from Original From email.
	 * @return string Overridden From email.
	 */
	public function override_from( $from ) {
		return $this->sender_email;
	}

	/**
	 * Override the From name.
	 *
	 * @param string $name Original From name.
	 * @return string Overridden From name.
	 */
	public function override_from_name( $name ) {
		return $this->sender_name;
	}

	/**
	 * Show admin notice when WP Mail SMTP is active alongside Beacon Campaign Sender.
	 *
	 * @return void
	 */
	public function admin_conflict_notice() {
		if ( ! self::is_wp_mail_smtp_active() ) {
			return;
		}

		$plugins_url = admin_url( 'plugins.php' );

		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'Beacon Campaign Sender:', 'beacon-campaign-sender' ),
			esc_html__( 'Email routing is enabled but WP Mail SMTP is also active. Both plugins will attempt to handle email delivery. For best results, deactivate WP Mail SMTP.', 'beacon-campaign-sender' ),
			esc_url( $plugins_url ),
			esc_html__( 'Go to Plugins', 'beacon-campaign-sender' )
		);
	}

	/**
	 * Show an admin notice when repeated SMTP failures have occurred.
	 *
	 * @return void
	 */
	public function admin_failure_notice() {
		if ( get_transient( self::FAILURE_DISMISSED_TRANSIENT ) ) {
			return;
		}

		$count = (int) get_transient( self::FAILURE_TRANSIENT );
		if ( $count < self::FAILURE_THRESHOLD ) {
			return;
		}

		if ( ! current_user_can( 'manage_bcsend' ) ) {
			return;
		}

		$logs_url = admin_url( 'admin.php?page=bcsend-logs' );
		$ajax_url = admin_url( 'admin-ajax.php' );
		$nonce    = wp_create_nonce( 'bcsend_nonce' );
		wp_register_script( 'bcsend-smtp-notice', false, array(), BCSEND_VERSION, true );
		wp_enqueue_script( 'bcsend-smtp-notice' );
		wp_add_inline_script(
			'bcsend-smtp-notice',
			'document.addEventListener("click",function(event){var button=event.target.closest("[data-bcsend-dismiss=\\"smtp-failure\\"] .notice-dismiss");if(!button){return;}var notice=button.closest("[data-bcsend-dismiss=\\"smtp-failure\\"]");if(!notice||notice.dataset.bcsendDismissSent==="1"){return;}notice.dataset.bcsendDismissSent="1";var body=new URLSearchParams();body.append("action","bcsend_dismiss_smtp_failure");body.append("nonce",notice.getAttribute("data-bcsend-nonce"));if(window.fetch){fetch(notice.getAttribute("data-bcsend-ajax-url"),{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded; charset=UTF-8"},body:body.toString()});}});'
		);

		printf(
			'<div class="notice notice-error is-dismissible" data-bcsend-dismiss="smtp-failure" data-bcsend-ajax-url="%1$s" data-bcsend-nonce="%2$s"><p><strong>%3$s</strong> %4$s <a href="%5$s">%6$s</a></p></div>',
			esc_url( $ajax_url ),
			esc_attr( $nonce ),
			esc_html__( 'Beacon Campaign Sender:', 'beacon-campaign-sender' ),
			esc_html(
				sprintf(
					/* translators: %d is the number of failures in the last hour. */
					_n(
						'WordPress email delivery has failed %d time in the last hour.',
						'WordPress email delivery has failed %d times in the last hour.',
						$count,
						'beacon-campaign-sender'
					),
					$count
				)
			),
			esc_url( $logs_url ),
			esc_html__( 'Review logs', 'beacon-campaign-sender' )
		);
	}

	/**
	 * Show an admin warning when the sender domain is known to be unverified.
	 *
	 * @return void
	 */
	public function admin_domain_notice() {
		$status = get_transient( self::DOMAIN_STATUS_TRANSIENT );

		if ( empty( $status ) || 'verified' === $status ) {
			return;
		}

		if ( 0 !== strpos( $status, 'unverified:' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_bcsend' ) ) {
			return;
		}

		$domain       = substr( $status, strlen( 'unverified:' ) );
		$settings_url = admin_url( 'admin.php?page=bcsend-settings' );

		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Beacon Campaign Sender:', 'beacon-campaign-sender' ),
			esc_html(
				sprintf(
					/* translators: %s is the sender domain. */
					__( 'The sender domain "%s" is not verified in Brevo. Transactional emails may fail or land in spam.', 'beacon-campaign-sender' ),
					$domain
				)
			),
			esc_url( $settings_url ),
			esc_html__( 'Open settings', 'beacon-campaign-sender' )
		);
	}

	/**
	 * Dismiss the SMTP failure notice for one hour.
	 *
	 * @return void
	 */
	public static function ajax_dismiss_failure_notice() {
		check_ajax_referer( 'bcsend_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_bcsend' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'beacon-campaign-sender' ) ), 403 );
		}

		set_transient( self::FAILURE_DISMISSED_TRANSIENT, 1, HOUR_IN_SECONDS );

		wp_send_json_success();
	}

	/**
	 * Check if WP Mail SMTP (Lite or Pro) is active.
	 *
	 * @return bool
	 */
	public static function is_wp_mail_smtp_active() {
		$active_plugins = (array) get_option( 'active_plugins', array() );

		foreach ( $active_plugins as $plugin ) {
			if ( false !== strpos( $plugin, 'wp-mail-smtp' ) || false !== strpos( $plugin, 'wp_mail_smtp' ) ) {
				return true;
			}
		}

		if ( is_multisite() ) {
			$network_plugins = (array) get_site_option( 'active_sitewide_plugins', array() );

			foreach ( array_keys( $network_plugins ) as $plugin ) {
				if ( false !== strpos( $plugin, 'wp-mail-smtp' ) || false !== strpos( $plugin, 'wp_mail_smtp' ) ) {
					return true;
				}
			}
		}

		return false;
	}
}

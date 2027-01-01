<?php
/**
 * Sending-settings AJAX endpoints for Beacon Campaign Sender.
 *
 * Read-only status checks shown on the Settings > Sending tab.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Ajax_Sending
 *
 * @since 1.2.0
 */
class Bcsend_Ajax_Sending {

	/**
	 * Register AJAX actions.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_ajax_bcsend_email_auth_check', array( $this, 'ajax_email_auth_check' ) );
		add_action( 'wp_ajax_bcsend_test_ses', array( $this, 'ajax_test_ses' ) );
		add_action( 'wp_ajax_bcsend_test_ses_reports', array( $this, 'ajax_test_ses_reports' ) );
		add_action( 'wp_ajax_bcsend_check_ses', array( $this, 'ajax_check_ses' ) );
		add_action( 'wp_ajax_bcsend_stop_sending', array( $this, 'ajax_stop_sending' ) );
		add_action( 'wp_ajax_bcsend_brevo_import', array( $this, 'ajax_brevo_import' ) );
		add_filter( 'bcsend_email_auth_context', array( $this, 'add_ses_dkim_tokens' ), 10, 3 );
	}

	/**
	 * Stop unless a manager made this request.
	 *
	 * @return void
	 */
	private static function require_manager() {
		check_ajax_referer( 'bcsend_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_bcsend' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'beacon-campaign-sender' ) ), 403 );
		}
	}

	/**
	 * AJAX: check the saved Amazon keys and say what the account may do.
	 *
	 * @return void
	 */
	public function ajax_test_ses() {
		self::require_manager();

		$client = new Bcsend_Ses_Client();
		if ( ! $client->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Enter both Amazon keys and save first.', 'beacon-campaign-sender' ) ) );
		}

		$account = $client->get_account();
		if ( is_wp_error( $account ) ) {
			Bcsend_Logger::log( 'api', 'Amazon SES connection test failed: ' . $account->get_error_message(), '', 'error' );
			wp_send_json_error( array( 'message' => $account->get_error_message() ) );
		}

		delete_transient( 'bcsend_ses_rate' );
		$message = __( 'Connected.', 'beacon-campaign-sender' ) . ' ';
		if ( empty( $account['SendingEnabled'] ) ) {
			$message .= __( 'Amazon has paused sending for this account. See the SES console.', 'beacon-campaign-sender' );
		} elseif ( empty( $account['ProductionAccessEnabled'] ) ) {
			$message .= __( 'Amazon is still in test mode: it only delivers to addresses you verified there.', 'beacon-campaign-sender' );
		} else {
			$message .= sprintf(
				/* translators: 1: emails sent, 2: daily limit */
				__( '%1$s of %2$s emails sent in the last 24 hours.', 'beacon-campaign-sender' ),
				number_format_i18n( isset( $account['SendQuota']['SentLast24Hours'] ) ? $account['SendQuota']['SentLast24Hours'] : 0 ),
				number_format_i18n( isset( $account['SendQuota']['Max24HourSend'] ) ? $account['SendQuota']['Max24HourSend'] : 0 )
			);
		}

		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * AJAX: write to Amazon's own dead test address, so its report shows whether everything is linked.
	 *
	 * @return void
	 */
	public function ajax_test_ses_reports() {
		self::require_manager();

		$settings = Bcsend_Settings::get_settings();
		$client   = new Bcsend_Ses_Client();
		if ( ! $client->is_configured() || '' === $settings['ses_topic_arn'] || ! is_email( $settings['brevo_sender_email'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter the keys, the topic and a sender email, and save first.', 'beacon-campaign-sender' ) ) );
		}

		$sent = $client->send_test( 'bounce', 'Beacon test' );
		if ( is_wp_error( $sent ) ) {
			wp_send_json_error( array( 'message' => $sent->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Test sent to a dead address that belongs to Amazon. Reload this page in a minute: it should say Connected, just now.', 'beacon-campaign-sender' ) ) );
	}

	/**
	 * AJAX: run the nightly check now.
	 *
	 * @return void
	 */
	public function ajax_check_ses() {
		self::require_manager();

		$result = Bcsend_Ses_Check::check_now();
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success( array( 'message' => $result['message'] ) );
	}

	/**
	 * AJAX: stop a newsletter that is being sent. Whoever may send one may also stop it.
	 *
	 * @return void
	 */
	public function ajax_stop_sending() {
		check_ajax_referer( 'bcsend_nonce', 'nonce' );

		if ( ! current_user_can( 'operate_bcsend_campaigns' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'beacon-campaign-sender' ) ), 403 );
		}

		global $wpdb;
		$mailing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT brevo_campaign_id FROM {$wpdb->prefix}bcsend_campaigns WHERE id = %d", isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0 ) );
		$result  = Bcsend_Mailings::stop( $mailing );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Stopped.', 'beacon-campaign-sender' ) ) );
	}

	/**
	 * AJAX: copy one page from Brevo.
	 *
	 * @return void
	 */
	public function ajax_brevo_import() {
		self::require_manager();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in require_manager().
		$step   = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : 'lists';
		$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = Bcsend_Brevo_Import::run( $step, $offset );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		if ( $result['done'] ) {
			$all     = Bcsend_Contacts::query( array( 'limit' => 1 ) );
			$blocked = Bcsend_Contacts::query(
				array(
					'limit'   => 1,
					'blocked' => true,
				)
			);

			$result['message'] = sprintf(
				/* translators: 1: contacts, 2: contacts that get no newsletters */
				__( 'Done. %1$s contacts are here now; %2$s of them get no newsletters.', 'beacon-campaign-sender' ),
				number_format_i18n( $all['total'] ),
				number_format_i18n( $blocked['total'] )
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Give the DNS check the domain's DKIM names from Amazon.
	 *
	 * @param array  $context  Details.
	 * @param string $domain   Domain.
	 * @param string $provider Provider slug.
	 * @return array
	 */
	public function add_ses_dkim_tokens( $context, $domain, $provider ) {
		if ( 'ses' === $provider && '' !== (string) $domain ) {
			$client   = new Bcsend_Ses_Client();
			$identity = $client->get_identity( $domain );
			if ( ! is_wp_error( $identity ) && ! empty( $identity['DkimAttributes']['Tokens'] ) ) {
				$context['dkim_tokens'] = $identity['DkimAttributes']['Tokens'];
			}
		}

		return $context;
	}

	/**
	 * From addresses whose domains should be checked, keyed by purpose.
	 *
	 * @return array<string, array{label: string, email: string}>
	 */
	public static function from_addresses() {
		$settings  = Bcsend_Settings::get_settings();
		$addresses = array(
			'campaign' => array(
				'label' => __( 'Campaign From', 'beacon-campaign-sender' ),
				'email' => ! empty( $settings['campaign_from_email'] ) ? $settings['campaign_from_email'] : $settings['brevo_sender_email'],
			),
		);

		if ( ! empty( $settings['site_mail_from_email'] ) ) {
			$addresses['site'] = array(
				'label' => __( 'Site Mail From', 'beacon-campaign-sender' ),
				'email' => $settings['site_mail_from_email'],
			);
		}

		return $addresses;
	}

	/**
	 * AJAX: SPF / DKIM / DMARC status for the From domain(s).
	 *
	 * @return void
	 */
	public function ajax_email_auth_check() {
		self::require_manager();

		$force    = ! empty( $_POST['force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in require_manager().
		$provider = bcsend_get_email_provider_slug();
		$results  = array();
		$seen     = array();

		foreach ( self::from_addresses() as $purpose => $from ) {
			$domain = Bcsend_Email_Auth_Check::domain_of( $from['email'] );
			if ( isset( $seen[ $domain ] ) ) {
				$results[ $seen[ $domain ] ]['label'] .= ' + ' . $from['label'];
				continue;
			}
			$seen[ $domain ] = $purpose;

			/**
			 * Filters provider details passed to the authentication check
			 * (for example the SES DKIM tokens of the domain).
			 *
			 * @param array  $context  Details.
			 * @param string $domain   Domain.
			 * @param string $provider Provider slug.
			 */
			$context = (array) apply_filters( 'bcsend_email_auth_context', array(), $domain, $provider );

			$results[ $purpose ] = array(
				'label'  => $from['label'],
				'email'  => $from['email'],
				'result' => Bcsend_Email_Auth_Check::check( $domain, $provider, $force, $context ),
			);
		}

		wp_send_json_success( array( 'checks' => array_values( $results ) ) );
	}
}

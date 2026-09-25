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
		check_ajax_referer( 'bcsend_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_bcsend' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'beacon-campaign-sender' ) ) );
		}

		$force    = ! empty( $_POST['force'] );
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

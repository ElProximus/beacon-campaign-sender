<?php
/**
 * Settings page view for Beacon Campaign Sender.
 *
 * Renders a tabbed settings interface with sections for Brevo,
 * Push, Brand Voice, Base Template, AI, Abilities Bridge, and Logs.
 *
 * @package Bcsend_Plugin
 * @since   1.0.0
 *
 * @var array $settings Decrypted settings array from Bcsend_Settings.
 * @var array $access_users Users shown on the Access tab.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'email-service';
$env        = Bcsend_Environment::get_instance();

$settings_tabs              = array(
	'email-service'    => __( 'Email Service', 'beacon-campaign-sender' ),
	'brevo'            => __( 'Brevo', 'beacon-campaign-sender' ),
	'sending'          => __( 'Sending', 'beacon-campaign-sender' ),
	'push'             => __( 'Push', 'beacon-campaign-sender' ),
	'social'           => __( 'Social', 'beacon-campaign-sender' ),
	'brand-voice'      => __( 'Brand Voice', 'beacon-campaign-sender' ),
	'ai'               => __( 'AI', 'beacon-campaign-sender' ),
	'abilities-bridge' => __( 'Abilities', 'beacon-campaign-sender' ),
	'access'           => __( 'Access', 'beacon-campaign-sender' ),
	'logs'             => __( 'Logs', 'beacon-campaign-sender' ),
);
$zernio_accounts            = get_option( 'bcsend_zernio_accounts', array() );
$zernio_profiles            = get_option( 'bcsend_zernio_profiles', array() );
$zernio_profile_name        = get_option( 'bcsend_zernio_profile_name', '' );
$zernio_webhook_diagnostics = get_option( 'bcsend_zernio_webhook_diagnostics', array() );
?>
<div class="wrap bcsend-wrap bcsend-settings-wrap">
	<hr class="wp-header-end" />
	<div class="bcsend-page-header">
		<div class="bcsend-page-title-group">
			<span class="bcsend-page-eyebrow"><?php esc_html_e( 'Configuration', 'beacon-campaign-sender' ); ?></span>
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p class="bcsend-page-lede"><?php esc_html_e( 'Connections, sending defaults, AI behavior, and bridge settings all live here. Each tab is meant to answer one operational question quickly.', 'beacon-campaign-sender' ); ?></p>
		</div>
		<div class="bcsend-page-actions">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=beacon-campaign-sender' ) ); ?>" class="button"><?php esc_html_e( 'Back to Dashboard', 'beacon-campaign-sender' ); ?></a>
		</div>
	</div>

	<?php settings_errors( 'bcsend_settings' ); ?>

	<?php $bcsend_unreadable_secrets = Bcsend_Settings::get_unreadable_secret_labels(); ?>
	<?php if ( ! empty( $bcsend_unreadable_secrets ) ) : ?>
		<div class="notice notice-warning bcsend-unreadable-secrets">
			<p>
				<strong><?php esc_html_e( 'Some saved keys can no longer be read.', 'beacon-campaign-sender' ); ?></strong>
				<?php esc_html_e( 'This happens when the site\'s WordPress security keys (AUTH_KEY) change or the site moves to a new host. Enter these again below and save; Beacon cannot use them until you do:', 'beacon-campaign-sender' ); ?>
				<?php echo esc_html( implode( ', ', $bcsend_unreadable_secrets ) ); ?>
			</p>
		</div>
	<?php endif; ?>

	<nav class="nav-tab-wrapper bcsend-nav-tab-wrapper">
		<?php foreach ( $settings_tabs as $tab_slug => $tab_label ) : ?>
			<a href="
			<?php
			echo esc_url(
				add_query_arg(
					array(
						'page' => 'bcsend-settings',
						'tab'  => $tab_slug,
					),
					admin_url( 'admin.php' )
				)
			);
			?>
						"
				class="nav-tab <?php echo ( $active_tab === $tab_slug ) ? 'nav-tab-active' : ''; ?>">
				<?php echo esc_html( $tab_label ); ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<form method="post" action="options.php" class="bcsend-settings-form">
		<?php settings_fields( Bcsend_Settings::SETTINGS_GROUP ); ?>

		<!-- Email Service Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'email-service' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-email-service">
			<?php require __DIR__ . '/settings-email-service.php'; ?>
		</div>

		<!-- Brevo Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'brevo' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-brevo">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="bcsend-brevo-api-key"><?php esc_html_e( 'API Key', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<?php if ( ! empty( $settings['brevo_api_key'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'API key saved. Leave blank to keep existing key.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_brevo_api_key]"
										value="1" />
								<?php esc_html_e( 'Replace saved API key', 'beacon-campaign-sender' ); ?>
							</label><br />
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[remove_brevo_api_key]"
										value="1" />
								<?php esc_html_e( 'Disconnect Brevo: delete the saved key. Contacts and reports already copied stay here.', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<input type="password"
								id="bcsend-brevo-api-key"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[brevo_api_key]"
								class="regular-text"
								autocomplete="new-password"
								data-lpignore="true"
								data-1p-ignore="true"
								spellcheck="false"
								placeholder="<?php echo ! empty( $settings['brevo_api_key'] ) ? esc_attr__( 'Enter a new key only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Enter your Brevo API key.', 'beacon-campaign-sender' ); ?>" />
						<p class="description"><?php esc_html_e( 'Beacon saves this encrypted and never prints the saved value back into the form.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-brevo-sender-name"><?php esc_html_e( 'Sender Name', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-brevo-sender-name"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[brevo_sender_name]"
								value="<?php echo esc_attr( $settings['brevo_sender_name'] ); ?>"
								class="regular-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-brevo-sender-email"><?php esc_html_e( 'Sender Email', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="email"
								id="bcsend-brevo-sender-email"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[brevo_sender_email]"
								value="<?php echo esc_attr( $settings['brevo_sender_email'] ); ?>"
								class="regular-text" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-reply-to-email"><?php esc_html_e( 'Default Reply-To Address', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="email"
								id="bcsend-reply-to-email"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[reply_to_email]"
								value="<?php echo esc_attr( $settings['reply_to_email'] ); ?>"
								class="regular-text" />
						<p class="description">
							<?php echo esc_html__( "This Reply-To applies only to campaigns and test emails sent by Beacon Campaign Sender. It does not change the Reply-To for other WordPress email, even when Beacon's WordPress Email Routing delivers that mail, each of those keeps its own Reply-To. Leave blank to reply to the Sender Email (From) above.", 'beacon-campaign-sender' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-subscribe-enabled"><?php esc_html_e( 'Signup Forms', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<label>
							<input type="checkbox"
									id="bcsend-subscribe-enabled"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[subscribe_enabled]"
									value="1"
									<?php checked( $settings['subscribe_enabled'], 1 ); ?> />
							<?php esc_html_e( 'Enable the public signup form and its submit handler', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'When unchecked, the [bcsend_subscribe_form] shortcode renders nothing, the submit script and form CSS are not loaded on any page, and the subscribe endpoint stops accepting submissions.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-default-subscriber-lists"><?php esc_html_e( 'Default Subscriber Lists', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-default-subscriber-lists"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[default_subscriber_lists]"
								value="<?php echo esc_attr( implode( ', ', (array) $settings['default_subscriber_lists'] ) ); ?>"
								class="regular-text"
								placeholder="14" />
						<p class="description"><?php esc_html_e( 'Numbers of the lists new subscribers are added to, separated by commas, when a form does not name its own.', 'beacon-campaign-sender' ); ?></p>
						<?php if ( 'ses' === bcsend_get_email_provider_slug() ) : ?>
							<?php
							$bcsend_own_lists = array();
							foreach ( Bcsend_Contacts::lists() as $bcsend_own_list ) {
								$bcsend_own_lists[] = $bcsend_own_list['name'] . ' = ' . $bcsend_own_list['id'];
							}
							?>
							<p class="description">
								<?php
								/* translators: %s: list names with their numbers */
								echo esc_html( $bcsend_own_lists ? sprintf( __( 'Your lists: %s', 'beacon-campaign-sender' ), implode( ', ', $bcsend_own_lists ) ) : __( 'You have no lists yet. Make one under Contacts.', 'beacon-campaign-sender' ) );
								?>
							</p>
							<?php if ( empty( $settings['default_subscriber_lists'] ) ) : ?>
								<div class="notice notice-warning inline"><p><?php esc_html_e( 'No list is chosen. People who sign up are saved as contacts, but are on no list, so they get no newsletter.', 'beacon-campaign-sender' ); ?></p></div>
							<?php endif; ?>
						<?php endif; ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: subscribe form shortcode, 2: shortcode with list_ids override. */
								esc_html__( 'Add the signup form to any page or post with the shortcode %1$s. New subscribers are added to the list IDs above. To send a specific form to different lists instead, pass a list_ids attribute, for example %2$s.', 'beacon-campaign-sender' ),
								'<code>[bcsend_subscribe_form]</code>',
								'<code>[bcsend_subscribe_form list_ids="14,15"]</code>'
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-subscribe-terms-url"><?php esc_html_e( 'Subscribe Terms URL', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="url"
								id="bcsend-subscribe-terms-url"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[subscribe_terms_url]"
								value="<?php echo esc_attr( $settings['subscribe_terms_url'] ); ?>"
								class="regular-text"
								placeholder="<?php echo esc_attr( home_url( '/terms-of-service/' ) ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional fine-print link shown below the public subscribe form. Defaults to /terms-of-service/ so the form is ready out of the box.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-subscribe-terms-text"><?php esc_html_e( 'Subscribe Fine Print', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-subscribe-terms-text"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[subscribe_terms_text]"
								value="<?php echo esc_attr( $settings['subscribe_terms_text'] ); ?>"
								class="regular-text"
								placeholder="<?php esc_attr_e( 'By signing up, you agree to our', 'beacon-campaign-sender' ); ?>" />
						<p class="description"><?php esc_html_e( 'Optional lead-in text shown before the terms link. Leave blank to hide the fine print entirely.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-subscribe-terms-link-text"><?php esc_html_e( 'Terms Link Label', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-subscribe-terms-link-text"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[subscribe_terms_link_text]"
								value="<?php echo esc_attr( $settings['subscribe_terms_link_text'] ); ?>"
								class="regular-text"
								placeholder="<?php esc_attr_e( 'Terms of Service', 'beacon-campaign-sender' ); ?>" />
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-subscribe-custom-css"><?php esc_html_e( 'Subscribe Form CSS', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<textarea id="bcsend-subscribe-custom-css"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[subscribe_custom_css]"
								rows="8"
								class="large-text code"
								spellcheck="false"
								placeholder=".bcsend-subscribe-form button { background: #175cd3; }"><?php echo esc_textarea( $settings['subscribe_custom_css'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Optional CSS applied to every subscribe form on the site (shortcode or custom HTML), loaded after the form’s default styles so your rules win. Scope rules to .bcsend-subscribe-form (or a class you add via the shortcode’s class="" attribute) to avoid affecting the rest of the page.', 'beacon-campaign-sender' ); ?></p>
						<p class="description">
							<?php esc_html_e( 'Class hooks you can target:', 'beacon-campaign-sender' ); ?>
							<code>.bcsend-subscribe-form</code>, <code>.bcsend-subscribe-form-row</code>, <code>.bcsend-subscribe-form-consent</code>, <code>.bcsend-subscribe-form-fine-print</code>, <code>.bcsend-subscribe-form-message</code>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Embed in Custom HTML', 'beacon-campaign-sender' ); ?></th>
					<td>
						<p class="description"><?php esc_html_e( 'For most sites the [bcsend_subscribe_form] shortcode is easiest. To use your own markup, build any form with the class, REST URL, and field names below — the plugin’s script handles submission automatically on every front-end page.', 'beacon-campaign-sender' ); ?></p>
						<?php
						$bcsend_subscribe_rest_url  = esc_url( rest_url( 'beacon-campaign-sender/v1/subscribe' ) );
						$bcsend_custom_html_snippet = sprintf(
							'<form class="bcsend-subscribe-form" data-bcsend-rest-url="%s">' . "\n" .
							'  <input type="email" name="email" required placeholder="Email address" />' . "\n" .
							'  <label><input type="checkbox" name="consent" value="1" required /> I agree to receive emails.</label>' . "\n" .
							'  <input type="text" name="first_name" placeholder="First name" />' . "\n" .
							'  <input type="text" name="last_name" placeholder="Last name" />' . "\n" .
							'  <input type="hidden" name="list_ids" value="" />' . "\n" .
							'  <input type="text" name="honeypot" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px;" />' . "\n" .
							'  <button type="submit">Sign me up</button>' . "\n" .
							'  <div class="bcsend-subscribe-form-message" aria-live="polite"></div>' . "\n" .
							'</form>',
							$bcsend_subscribe_rest_url
						);
						?>
						<textarea readonly rows="11" class="large-text code" spellcheck="false" onclick="this.select();"><?php echo esc_textarea( $bcsend_custom_html_snippet ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Required: the bcsend-subscribe-form class, the data-bcsend-rest-url attribute, an email field, and a consent checkbox. first_name, last_name, list_ids (defaults to the lists above when empty), the honeypot anti-spam field, and the message div are optional.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection Test', 'beacon-campaign-sender' ); ?></th>
					<td>
						<button type="button" class="button bcsend-test-connection" data-service="brevo">
							<?php esc_html_e( 'Test Connection', 'beacon-campaign-sender' ); ?>
						</button>
						<span class="bcsend-test-result" id="bcsend-brevo-test-result"></span>
					</td>
				</tr>
			</table>

			<hr style="margin: 30px 0 20px;" />
			<h3><?php esc_html_e( 'WordPress Email Routing', 'beacon-campaign-sender' ); ?></h3>
			<p class="description" style="margin-bottom: 15px;">
				<?php esc_html_e( 'Route all WordPress system emails (password resets, WooCommerce orders, notifications, etc.) through the service chosen for website emails on the Email Service tab.', 'beacon-campaign-sender' ); ?>
			</p>
			<?php
			$email_routing_active = ! empty( $settings['smtp_routing_enabled'] ) && bcsend_mail_api( 'site' )->is_configured();
			?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Routing Status', 'beacon-campaign-sender' ); ?></th>
					<td>
						<?php if ( $email_routing_active ) : ?>
							<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Active', 'beacon-campaign-sender' ); ?></span>
							<p class="description"><?php esc_html_e( 'Beacon Campaign Sender is currently set to intercept global wp_mail() traffic and route it through your email service.', 'beacon-campaign-sender' ); ?></p>
						<?php else : ?>
							<span class="bcsend-status-badge bcsend-status-inactive"><?php esc_html_e( 'Inactive', 'beacon-campaign-sender' ); ?></span>
							<p class="description"><?php esc_html_e( 'Global wp_mail() override is off. Beacon Campaign Sender will not reroute WordPress core or other plugin email until Email Routing is enabled and an email service is set up.', 'beacon-campaign-sender' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-smtp-routing"><?php esc_html_e( 'Enable Email Routing', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<label>
							<input type="checkbox"
									id="bcsend-smtp-routing"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[smtp_routing_enabled]"
									value="1"
									<?php checked( $settings['smtp_routing_enabled'], 1 ); ?> />
							<?php esc_html_e( 'Route all WordPress email through Beacon', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'When enabled, all emails sent by WordPress core and other plugins via wp_mail() will be delivered by your email service. This replaces the need for a separate SMTP plugin.', 'beacon-campaign-sender' ); ?>
						</p>
						<p class="description">
							<?php esc_html_e( 'Beacon Campaign Sender tries your email service first. Some failure types can fall back to the site’s normal WordPress mail transport, while others are logged as delivery failures.', 'beacon-campaign-sender' ); ?>
						</p>
						<?php if ( Bcsend_Smtp::is_wp_mail_smtp_active() ) : ?>
							<p style="color: #d63638; margin-top: 8px;">
								<strong><?php esc_html_e( 'Warning:', 'beacon-campaign-sender' ); ?></strong>
								<?php esc_html_e( 'WP Mail SMTP is currently active. Both plugins will attempt to configure email delivery. Deactivate WP Mail SMTP before enabling this feature.', 'beacon-campaign-sender' ); ?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr class="bcsend-smtp-force-from-row" <?php echo empty( $settings['smtp_routing_enabled'] ) ? 'style="display:none;"' : ''; ?>>
					<th scope="row">
						<label for="bcsend-smtp-force-from"><?php esc_html_e( 'Force From Name & Email', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<label>
							<input type="checkbox"
									id="bcsend-smtp-force-from"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[smtp_force_from]"
									value="1"
									<?php checked( $settings['smtp_force_from'], 1 ); ?> />
							<?php esc_html_e( 'Override From name and email on all WordPress emails', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description">
							<?php
							printf(
								/* translators: 1: sender name, 2: sender email */
								esc_html__( 'All emails will be sent as "%1$s" <%2$s> using the Sender Name and Sender Email configured above.', 'beacon-campaign-sender' ),
								esc_html( $settings['brevo_sender_name'] ),
								esc_html( $settings['brevo_sender_email'] )
							);
							?>
						</p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Sending Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'sending' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-sending">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="bcsend-mailing-address"><?php esc_html_e( 'Mailing Address', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<textarea id="bcsend-mailing-address"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[mailing_address]"
								rows="4"
								class="large-text"
								placeholder="<?php esc_attr_e( "Example Company\n123 Main Street\nSpringfield, ST 12345\nUSA", 'beacon-campaign-sender' ); ?>"><?php echo esc_textarea( $settings['mailing_address'] ); ?></textarea>
						<?php if ( '' === trim( (string) $settings['mailing_address'] ) ) : ?>
							<p class="bcsend-field-error"><?php esc_html_e( 'Required before any campaign can be sent.', 'beacon-campaign-sender' ); ?></p>
						<?php endif; ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: merge tag */
								esc_html__( 'Anti-spam laws (such as CAN-SPAM) require a valid postal address, a street address or a registered PO box, in every marketing email. Beacon prints it in each campaign\'s footer above the unsubscribe link. To place it yourself, put %s in the email; Beacon then will not add it twice.', 'beacon-campaign-sender' ),
								'<code>{{mailing_address}}</code>'
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email Authentication', 'beacon-campaign-sender' ); ?></th>
					<td>
						<div id="bcsend-auth-check" class="bcsend-auth-check" data-loaded="0">
							<p class="description"><?php esc_html_e( 'Checking SPF, DKIM and DMARC for your From domain...', 'beacon-campaign-sender' ); ?></p>
						</div>
						<p>
							<button type="button" class="button" id="bcsend-auth-recheck"><?php esc_html_e( 'Re-check', 'beacon-campaign-sender' ); ?></button>
							<span class="bcsend-inline-status" id="bcsend-auth-recheck-status"></span>
						</p>
						<p class="description"><?php esc_html_e( 'Gmail, Yahoo and Outlook expect SPF, DKIM and DMARC on the domain you send from. Beacon only reads your DNS; add or fix records at your DNS host. Results are cached for an hour.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Push Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'push' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-push">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Push Configuration', 'beacon-campaign-sender' ); ?></th>
					<td>
						<fieldset>
							<label>
								<input type="radio"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[push_mode]"
										value="auto"
										<?php checked( $settings['push_mode'], 'auto' ); ?> />
								<?php esc_html_e( 'Auto-detect (recommended)', 'beacon-campaign-sender' ); ?>
							</label>
							<br />
							<label>
								<input type="radio"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[push_mode]"
										value="manual"
										<?php checked( $settings['push_mode'], 'manual' ); ?> />
								<?php esc_html_e( 'Manual configuration', 'beacon-campaign-sender' ); ?>
							</label>
						</fieldset>
					</td>
				</tr>
				<tr class="bcsend-push-auto-row">
					<th scope="row"><?php esc_html_e( 'Detection Status', 'beacon-campaign-sender' ); ?></th>
					<td>
						<?php if ( $env->is( 'buddyboss_present' ) ) : ?>
							<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'BuddyBoss App detected', 'beacon-campaign-sender' ); ?></span>
							<p class="description"><?php esc_html_e( 'Push notifications will use the BuddyBoss App Firebase configuration.', 'beacon-campaign-sender' ); ?></p>
						<?php else : ?>
							<span class="bcsend-status-badge bcsend-status-warning"><?php esc_html_e( 'BuddyBoss App not detected', 'beacon-campaign-sender' ); ?></span>
							<p class="description"><?php esc_html_e( 'Switch to manual mode and provide Firebase credentials.', 'beacon-campaign-sender' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr class="bcsend-push-manual-row">
					<th scope="row">
						<label for="bcsend-firebase-json"><?php esc_html_e( 'Firebase Service Account JSON', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<?php if ( ! empty( $settings['firebase_service_account_json'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'Firebase credentials saved. Leave blank to keep existing credentials.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_firebase_service_account_json]"
										value="1" />
								<?php esc_html_e( 'Replace saved Firebase credentials', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<textarea id="bcsend-firebase-json"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[firebase_service_account_json]"
									rows="10"
									class="large-text code"
									autocomplete="new-password"
									data-lpignore="true"
									data-1p-ignore="true"
									spellcheck="false"
									placeholder="<?php echo ! empty( $settings['firebase_service_account_json'] ) ? esc_attr__( 'Paste new JSON only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Paste your Firebase service account JSON here...', 'beacon-campaign-sender' ); ?>"></textarea>
						<p class="description"><?php esc_html_e( 'Paste the full JSON contents only when adding or replacing credentials.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr class="bcsend-push-manual-row">
					<th scope="row">
						<label for="bcsend-firebase-project-id"><?php esc_html_e( 'Firebase Project ID', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-firebase-project-id"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[firebase_project_id]"
								value="<?php echo esc_attr( $settings['firebase_project_id'] ); ?>"
								class="regular-text" />
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection Test', 'beacon-campaign-sender' ); ?></th>
					<td>
						<button type="button" class="button bcsend-test-connection" data-service="firebase">
							<?php esc_html_e( 'Test Connection', 'beacon-campaign-sender' ); ?>
						</button>
						<span class="bcsend-test-result" id="bcsend-firebase-test-result"></span>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Web Push (browsers)', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[webpush_enabled]"
									value="1"
									<?php checked( ! empty( $settings['webpush_enabled'] ), true ); ?> />
							<?php esc_html_e( 'Let visitors subscribe to push notifications in their browser — no mobile app required', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Place the subscribe button anywhere with the [bcsend_push_subscribe] shortcode. Subscribers receive pushes on desktop and Android; iPhones require the site to be added to the Home Screen (an Apple limitation).', 'beacon-campaign-sender' ); ?></p>
						<?php if ( class_exists( 'Bcsend_Devices' ) ) : ?>
							<?php $bcsend_device_counts = Bcsend_Devices::counts(); ?>
							<p class="description">
								<?php
								printf(
									/* translators: 1: active devices, 2: web devices, 3: app devices. */
									esc_html__( 'Registered devices: %1$d active (%2$d web, %3$d app).', 'beacon-campaign-sender' ),
									(int) $bcsend_device_counts['active'],
									(int) $bcsend_device_counts['web'],
									(int) $bcsend_device_counts['app']
								);
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-firebase-web-config"><?php esc_html_e( 'Firebase Web App Config', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<textarea id="bcsend-firebase-web-config"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[firebase_web_config]"
								rows="7"
								class="large-text code"
								placeholder='{"apiKey":"...","authDomain":"...","projectId":"...","messagingSenderId":"...","appId":"..."}'><?php echo esc_textarea( isset( $settings['firebase_web_config'] ) ? $settings['firebase_web_config'] : '' ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Firebase Console > Project settings > General > Your apps > Web app > "Config" — paste the JSON object here. (Different from the service account above: this one is public and identifies your app to browsers.)', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-firebase-vapid-key"><?php esc_html_e( 'Web Push Certificate Key (VAPID)', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<input type="text"
								id="bcsend-firebase-vapid-key"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[firebase_vapid_key]"
								value="<?php echo esc_attr( isset( $settings['firebase_vapid_key'] ) ? $settings['firebase_vapid_key'] : '' ); ?>"
								class="large-text" />
						<p class="description"><?php esc_html_e( 'Firebase Console > Project settings > Cloud Messaging > Web configuration > Web Push certificates > "Key pair".', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'App Registration Key', 'beacon-campaign-sender' ); ?></th>
					<td>
						<?php if ( class_exists( 'Bcsend_Devices' ) ) : ?>
							<code style="user-select: all;"><?php echo esc_html( Bcsend_Devices::get_app_key() ); ?></code>
							<p class="description">
								<?php esc_html_e( 'Custom mobile apps can register device tokens by POSTing {"token":"…","platform":"android"} to the URL below with this key in an X-Bcsend-App-Key header. The app key alone registers an anonymous device for All Subscribers. To enable role or specific-user targeting, the same request must also use per-user WordPress REST authentication recognized by your site (for example an Application Password, JWT, or OAuth); Beacon never trusts a submitted user ID. On app logout, POST the same token with "release_owner":true or DELETE it. Browser subscribers handle login and logout ownership automatically.', 'beacon-campaign-sender' ); ?><br />
								<code><?php echo esc_url( rest_url( 'bcsend/v1/devices' ) ); ?></code>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Floating Bell', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[webpush_bell]"
									value="1"
									<?php checked( ! empty( $settings['webpush_bell'] ), true ); ?> />
							<?php esc_html_e( 'Show a floating bell button on the site so visitors can subscribe from any page', 'beacon-campaign-sender' ); ?>
						</label>
					</td>
				</tr>
			</table>
		</div>

		<!-- Social Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'social' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-social">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="bcsend-zernio-api-key"><?php esc_html_e( 'Zernio API Key', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<?php if ( ! empty( $settings['zernio_api_key'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'API key saved. Leave blank to keep existing key.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_zernio_api_key]"
										value="1" />
								<?php esc_html_e( 'Replace saved API key', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<input type="password"
								id="bcsend-zernio-api-key"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[zernio_api_key]"
								class="regular-text"
								placeholder="<?php echo ! empty( $settings['zernio_api_key'] ) ? esc_attr__( 'Enter a new key only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Enter your Zernio API key.', 'beacon-campaign-sender' ); ?>"
								autocomplete="new-password"
								data-lpignore="true"
								data-1p-ignore="true"
								spellcheck="false" />
						<p class="description"><?php esc_html_e( 'Enter your Zernio API key (Bearer token). Saved keys are encrypted and not rendered back into this form.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connection Test', 'beacon-campaign-sender' ); ?></th>
					<td>
						<button type="button" class="button bcsend-test-connection" data-service="zernio">
							<?php esc_html_e( 'Test Connection', 'beacon-campaign-sender' ); ?>
						</button>
						<span class="bcsend-test-result" id="bcsend-zernio-test-result"></span>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-zernio-profile"><?php esc_html_e( 'Active Profile', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<select id="bcsend-zernio-profile" name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[zernio_profile_id]" class="regular-text">
							<?php if ( ! empty( $zernio_profiles ) && is_array( $zernio_profiles ) ) : ?>
								<?php foreach ( $zernio_profiles as $profile ) : ?>
									<?php
									if ( ! is_array( $profile ) ) {
										continue;
									}

									$profile_id = '';
									if ( isset( $profile['id'] ) ) {
										$profile_id = (string) $profile['id'];
									} elseif ( isset( $profile['_id'] ) ) {
										$profile_id = (string) $profile['_id'];
									} elseif ( isset( $profile['profileId'] ) ) {
										$profile_id = (string) $profile['profileId'];
									} elseif ( isset( $profile['profile_id'] ) ) {
										$profile_id = (string) $profile['profile_id'];
									} elseif ( isset( $profile['uuid'] ) ) {
										$profile_id = (string) $profile['uuid'];
									}

									$profile_label = '';
									if ( isset( $profile['name'] ) ) {
										$profile_label = (string) $profile['name'];
									} elseif ( isset( $profile['displayName'] ) ) {
										$profile_label = (string) $profile['displayName'];
									} elseif ( isset( $profile['title'] ) ) {
										$profile_label = (string) $profile['title'];
									} elseif ( isset( $profile['label'] ) ) {
										$profile_label = (string) $profile['label'];
									}

									if ( '' === $profile_id ) {
										continue;
									}
									?>
									<option value="<?php echo esc_attr( $profile_id ); ?>" <?php selected( $settings['zernio_profile_id'], $profile_id ); ?>>
										<?php echo esc_html( $profile_label ? $profile_label : $profile_id ); ?>
									</option>
								<?php endforeach; ?>
							<?php elseif ( ! empty( $settings['zernio_profile_id'] ) ) : ?>
								<option value="<?php echo esc_attr( $settings['zernio_profile_id'] ); ?>" selected="selected">
									<?php echo esc_html( $zernio_profile_name ? $zernio_profile_name : $settings['zernio_profile_id'] ); ?>
								</option>
							<?php else : ?>
								<option value=""><?php esc_html_e( 'Load profiles first', 'beacon-campaign-sender' ); ?></option>
							<?php endif; ?>
						</select>
						<button type="button" class="button" id="bcsend-zernio-fetch-profiles"><?php esc_html_e( 'Load Profiles', 'beacon-campaign-sender' ); ?></button>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Connected Accounts', 'beacon-campaign-sender' ); ?></th>
					<td>
						<p>
							<button type="button" class="button" id="bcsend-zernio-sync-accounts"><?php esc_html_e( 'Sync Connected Accounts', 'beacon-campaign-sender' ); ?></button>
							<span id="bcsend-zernio-sync-status" class="bcsend-inline-status"></span>
						</p>
						<p class="description"><?php esc_html_e( 'Manage account connections in Zernio, then use sync here to pull the latest connected accounts for the selected profile.', 'beacon-campaign-sender' ); ?></p>
						<div id="bcsend-zernio-accounts-list">
							<?php if ( ! empty( $zernio_accounts ) ) : ?>
								<table class="widefat striped">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Platform', 'beacon-campaign-sender' ); ?></th>
											<th><?php esc_html_e( 'Username', 'beacon-campaign-sender' ); ?></th>
											<th><?php esc_html_e( 'Account ID', 'beacon-campaign-sender' ); ?></th>
											<th><?php esc_html_e( 'Default', 'beacon-campaign-sender' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<?php
										$bcsend_default_accounts = isset( $settings['social_default_accounts'] ) && is_array( $settings['social_default_accounts'] ) ? array_map( 'strval', $settings['social_default_accounts'] ) : array();
										?>
										<?php foreach ( $zernio_accounts as $account ) : ?>
											<?php
											$account_id = '';
											if ( isset( $account['id'] ) ) {
												$account_id = (string) $account['id'];
											} elseif ( isset( $account['_id'] ) ) {
												$account_id = (string) $account['_id'];
											} elseif ( isset( $account['accountId'] ) ) {
												$account_id = (string) $account['accountId'];
											} elseif ( isset( $account['account_id'] ) ) {
												$account_id = (string) $account['account_id'];
											} elseif ( isset( $account['uuid'] ) ) {
												$account_id = (string) $account['uuid'];
											}
											?>
											<tr>
												<td><?php echo esc_html( isset( $account['platform'] ) ? $account['platform'] : '' ); ?></td>
												<td><?php echo esc_html( isset( $account['username'] ) ? $account['username'] : ( isset( $account['handle'] ) ? $account['handle'] : ( isset( $account['displayName'] ) ? $account['displayName'] : '' ) ) ); ?></td>
												<td><code><?php echo esc_html( $account_id ); ?></code></td>
												<td>
													<label>
														<input type="checkbox"
																name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[social_default_accounts][]"
																data-platform="<?php echo esc_attr( isset( $account['platform'] ) ? $account['platform'] : '' ); ?>"
																value="<?php echo esc_attr( $account_id ); ?>"
																<?php checked( in_array( $account_id, $bcsend_default_accounts, true ) ); ?> />
														<?php esc_html_e( 'Pre-select in composer', 'beacon-campaign-sender' ); ?>
													</label>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
								<p class="description"><?php esc_html_e( 'Default accounts are pre-selected automatically when you create a new campaign.', 'beacon-campaign-sender' ); ?></p>
							<?php else : ?>
								<p class="description"><?php esc_html_e( 'No synced accounts yet.', 'beacon-campaign-sender' ); ?></p>
							<?php endif; ?>
						</div>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Composer Defaults', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[social_default_enabled]"
									value="1"
									<?php checked( ! empty( $settings['social_default_enabled'] ), true ); ?> />
							<?php esc_html_e( 'Check "Include Social Posts" automatically on new campaigns', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'New campaigns will start with social posting on and your default accounts (marked above) already selected, so generated campaigns include social copy without extra clicks.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-zernio-post-mode"><?php esc_html_e( 'Zernio Post Mode', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<select id="bcsend-zernio-post-mode" name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[zernio_post_mode]" class="regular-text">
							<option value="single" <?php selected( isset( $settings['zernio_post_mode'] ) ? $settings['zernio_post_mode'] : 'single', 'single' ); ?>>
								<?php esc_html_e( 'Single post for selected accounts', 'beacon-campaign-sender' ); ?>
							</option>
							<option value="per_platform" <?php selected( isset( $settings['zernio_post_mode'] ) ? $settings['zernio_post_mode'] : 'single', 'per_platform' ); ?>>
								<?php esc_html_e( 'Separate post per platform', 'beacon-campaign-sender' ); ?>
							</option>
						</select>
						<p class="description"><?php esc_html_e( 'Single post mode uses one Zernio post for all selected social accounts. Separate mode keeps platform-specific copy and media but uses more Zernio post quota.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Webhook Sync', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[zernio_webhook_enabled]"
									value="1"
									<?php checked( $settings['zernio_webhook_enabled'], 1 ); ?> />
							<?php esc_html_e( 'Enable Zernio webhook status syncing', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Choose any private secret here. Beacon Campaign Sender will save it and use it to verify that incoming webhook requests really came from Zernio. You do not need to get a secret key from Zernio. Saving settings will automatically sync the webhook configuration for you.', 'beacon-campaign-sender' ); ?></p>
						<?php if ( ! empty( $settings['zernio_webhook_secret'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'Webhook secret saved. Leave blank to keep existing secret.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_zernio_webhook_secret]"
										value="1" />
								<?php esc_html_e( 'Replace saved webhook secret', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<input type="password"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[zernio_webhook_secret]"
								class="regular-text"
								placeholder="<?php echo ! empty( $settings['zernio_webhook_secret'] ) ? esc_attr__( 'Enter a new secret only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Enter a webhook secret.', 'beacon-campaign-sender' ); ?>"
								autocomplete="new-password"
								data-lpignore="true"
								data-1p-ignore="true"
								spellcheck="false" />
						<p class="description">
							<?php esc_html_e( 'Webhook endpoint:', 'beacon-campaign-sender' ); ?>
							<code><?php echo esc_html( rest_url( 'beacon-campaign-sender/v1/zernio/webhook' ) ); ?></code>
						</p>
						<p>
							<button type="button" class="button" id="bcsend-zernio-sync-webhook"><?php esc_html_e( 'Retry Webhook Sync', 'beacon-campaign-sender' ); ?></button>
							<span id="bcsend-zernio-webhook-status" class="bcsend-inline-status"></span>
						</p>
						<p class="description"><?php esc_html_e( 'Usually not needed. Save Changes syncs the webhook automatically. Use this only if you want to retry the sync manually.', 'beacon-campaign-sender' ); ?></p>
						<p>
							<button type="button" class="button" id="bcsend-zernio-test-webhook"><?php esc_html_e( 'Write Local Test Event', 'beacon-campaign-sender' ); ?></button>
							<button type="button" class="button" id="bcsend-zernio-clear-webhook"><?php esc_html_e( 'Clear Diagnostics', 'beacon-campaign-sender' ); ?></button>
						</p>
						<div class="bcsend-zernio-webhook-diagnostics">
							<h4><?php esc_html_e( 'Webhook Diagnostics', 'beacon-campaign-sender' ); ?></h4>
							<table class="widefat striped">
								<tbody>
									<tr>
										<th><?php esc_html_e( 'Last Received', 'beacon-campaign-sender' ); ?></th>
										<td id="bcsend-zernio-last-received"><?php echo ! empty( $zernio_webhook_diagnostics['last_received_at'] ) ? esc_html( $zernio_webhook_diagnostics['last_received_at'] ) : esc_html__( 'Never', 'beacon-campaign-sender' ); ?></td>
									</tr>
									<tr>
										<th><?php esc_html_e( 'Last Status', 'beacon-campaign-sender' ); ?></th>
										<td id="bcsend-zernio-last-status"><?php echo ! empty( $zernio_webhook_diagnostics['last_status'] ) ? esc_html( $zernio_webhook_diagnostics['last_status'] ) : esc_html__( 'N/A', 'beacon-campaign-sender' ); ?></td>
									</tr>
									<tr>
										<th><?php esc_html_e( 'Last Event', 'beacon-campaign-sender' ); ?></th>
										<td id="bcsend-zernio-last-event"><?php echo ! empty( $zernio_webhook_diagnostics['last_event'] ) ? esc_html( $zernio_webhook_diagnostics['last_event'] ) : esc_html__( 'N/A', 'beacon-campaign-sender' ); ?></td>
									</tr>
									<tr>
										<th><?php esc_html_e( 'Signature Header', 'beacon-campaign-sender' ); ?></th>
										<td id="bcsend-zernio-last-signature"><?php echo ! empty( $zernio_webhook_diagnostics['last_signature_header'] ) ? esc_html( $zernio_webhook_diagnostics['last_signature_header'] ) : esc_html__( 'N/A', 'beacon-campaign-sender' ); ?></td>
									</tr>
									<tr>
										<th><?php esc_html_e( 'Last Error', 'beacon-campaign-sender' ); ?></th>
										<td id="bcsend-zernio-last-error"><?php echo ! empty( $zernio_webhook_diagnostics['last_error'] ) ? esc_html( $zernio_webhook_diagnostics['last_error'] ) : esc_html__( 'None', 'beacon-campaign-sender' ); ?></td>
									</tr>
								</tbody>
							</table>
							<?php if ( ! empty( $zernio_webhook_diagnostics['last_payload'] ) ) : ?>
								<p class="description"><?php esc_html_e( 'Last payload excerpt', 'beacon-campaign-sender' ); ?></p>
								<textarea readonly rows="8" class="large-text code" id="bcsend-zernio-last-payload"><?php echo esc_textarea( $zernio_webhook_diagnostics['last_payload'] ); ?></textarea>
							<?php else : ?>
								<textarea readonly rows="8" class="large-text code" id="bcsend-zernio-last-payload" placeholder="<?php esc_attr_e( 'No webhook payload received yet.', 'beacon-campaign-sender' ); ?>"></textarea>
							<?php endif; ?>
						</div>
					</td>
				</tr>
			</table>
		</div>

		<!-- Brand Voice Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'brand-voice' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-brand-voice">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="bcsend-brand-voice"><?php esc_html_e( 'Brand Voice', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<textarea id="bcsend-brand-voice"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[brand_voice]"
									rows="12"
									class="large-text"
									placeholder="<?php esc_attr_e( 'Describe your brand tone, personality, writing style, and any specific language or phrases to use or avoid. This will be used by AI when generating campaign content.', 'beacon-campaign-sender' ); ?>"><?php echo esc_textarea( $settings['brand_voice'] ); ?></textarea>
						<p class="description"><?php esc_html_e( 'This description is included in every AI content generation request to maintain consistent brand messaging. It can also carry standing instructions the AI should follow even when a campaign prompt is short or empty — e.g. "always include a free-shipping banner" or "close every email with our tagline". Email design does not belong here: the visual starting point is your default template on the Templates screen.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- AI Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'ai' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-ai">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">
						<label for="bcsend-ai-provider"><?php esc_html_e( 'AI Provider', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<select id="bcsend-ai-provider"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[ai_provider]">
							<option value="anthropic" <?php selected( $settings['ai_provider'], 'anthropic' ); ?>>
								<?php esc_html_e( 'Anthropic Claude', 'beacon-campaign-sender' ); ?>
							</option>
							<option value="openai" <?php selected( $settings['ai_provider'], 'openai' ); ?>>
								<?php esc_html_e( 'OpenAI', 'beacon-campaign-sender' ); ?>
							</option>
						</select>
						<p class="description"><?php esc_html_e( 'Beacon Campaign Sender will use this provider for campaign generation, HTML regeneration, push copy regeneration, and sample generation.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-anthropic-api-key"><?php esc_html_e( 'Anthropic API Key', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<?php if ( ! empty( $settings['anthropic_api_key'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'API key saved. Leave blank to keep existing key.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_anthropic_api_key]"
										value="1" />
								<?php esc_html_e( 'Replace saved API key', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<input type="password"
								id="bcsend-anthropic-api-key"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[anthropic_api_key]"
								class="regular-text"
								autocomplete="new-password"
								data-lpignore="true"
								data-1p-ignore="true"
								spellcheck="false"
								placeholder="<?php echo ! empty( $settings['anthropic_api_key'] ) ? esc_attr__( 'Enter a new key only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Enter your Anthropic API key.', 'beacon-campaign-sender' ); ?>" />
						<p class="description"><?php esc_html_e( 'Your Anthropic API key for AI-powered content generation. Saved keys are encrypted and not rendered back into this form.', 'beacon-campaign-sender' ); ?></p>
						<p>
							<button type="button" class="button bcsend-test-connection" data-service="anthropic">
								<?php esc_html_e( 'Test Anthropic Connection', 'beacon-campaign-sender' ); ?>
							</button>
							<span class="bcsend-test-result" id="bcsend-anthropic-test-result"></span>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-anthropic-model"><?php esc_html_e( 'Model', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<select id="bcsend-anthropic-model"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[anthropic_model]">
							<?php foreach ( Bcsend_Model_Catalog::grouped_options( 'anthropic' ) as $model_group => $model_options ) : ?>
								<optgroup label="<?php echo esc_attr( Bcsend_Model_Catalog::group_label( $model_group ) ); ?>">
									<?php foreach ( $model_options as $model_id => $model_label ) : ?>
										<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $settings['anthropic_model'], $model_id ); ?>>
											<?php echo esc_html( $model_label ); ?>
										</option>
									<?php endforeach; ?>
								</optgroup>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Claude Fable 5.2 costs about twice as much as Opus 5.5 and takes longer to generate. Choose it only for unusually complex campaign work.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Fable Fallback', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[fable_fallback_enabled]"
									value="1"
									<?php checked( ! empty( $settings['fable_fallback_enabled'] ), true ); ?> />
							<?php esc_html_e( 'If a Claude Fable model declines a request, automatically retry it once with Claude Opus 5.5', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Fable models have stricter safety systems that can occasionally decline ordinary marketing content. With this enabled (recommended), such requests are completed by Opus 5.5 instead, and the result is labeled with the model that produced it. Only refusals trigger the fallback — never errors or timeouts.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-openai-api-key"><?php esc_html_e( 'OpenAI API Key', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<?php if ( ! empty( $settings['openai_api_key'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'API key saved. Leave blank to keep existing key.', 'beacon-campaign-sender' ); ?></p>
							<label>
								<input type="checkbox"
										name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[replace_openai_api_key]"
										value="1" />
								<?php esc_html_e( 'Replace saved API key', 'beacon-campaign-sender' ); ?>
							</label><br />
						<?php endif; ?>
						<input type="password"
								id="bcsend-openai-api-key"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[openai_api_key]"
								class="regular-text"
								autocomplete="new-password"
								data-lpignore="true"
								data-1p-ignore="true"
								spellcheck="false"
								placeholder="<?php echo ! empty( $settings['openai_api_key'] ) ? esc_attr__( 'Enter a new key only when replacing.', 'beacon-campaign-sender' ) : esc_attr__( 'Enter your OpenAI API key.', 'beacon-campaign-sender' ); ?>" />
						<p class="description"><?php esc_html_e( 'Your OpenAI API key for AI-powered content generation. Saved keys are encrypted and not rendered back into this form.', 'beacon-campaign-sender' ); ?></p>
						<p>
							<button type="button" class="button bcsend-test-connection" data-service="openai">
								<?php esc_html_e( 'Test OpenAI Connection', 'beacon-campaign-sender' ); ?>
							</button>
							<span class="bcsend-test-result" id="bcsend-openai-test-result"></span>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="bcsend-openai-model"><?php esc_html_e( 'OpenAI Model', 'beacon-campaign-sender' ); ?></label>
					</th>
					<td>
						<select id="bcsend-openai-model"
								name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[openai_model]">
							<?php foreach ( Bcsend_Model_Catalog::grouped_options( 'openai' ) as $model_group => $model_options ) : ?>
								<optgroup label="<?php echo esc_attr( Bcsend_Model_Catalog::group_label( $model_group ) ); ?>">
									<?php foreach ( $model_options as $model_id => $model_label ) : ?>
										<option value="<?php echo esc_attr( $model_id ); ?>" <?php selected( $settings['openai_model'], $model_id ); ?>>
											<?php echo esc_html( $model_label ); ?>
										</option>
									<?php endforeach; ?>
								</optgroup>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Current GPT models run generation on OpenAI\'s servers in the background, which is more reliable on shared hosting.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<!-- Abilities Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'abilities-bridge' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-abilities-bridge">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Register Abilities', 'beacon-campaign-sender' ); ?></th>
					<td>
						<label>
							<input type="checkbox"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[abilities_bridge_enabled]"
									value="1"
									<?php checked( $settings['abilities_bridge_enabled'], 1 ); ?> />
							<?php esc_html_e( 'Register Beacon Campaign Sender abilities with the WordPress Abilities API', 'beacon-campaign-sender' ); ?>
						</label>
						<p class="description">
							<?php esc_html_e( 'When enabled, Beacon Campaign Sender registers abilities that any compatible plugin (Abilities Bridge, MCP clients, etc.) can discover and use.', 'beacon-campaign-sender' ); ?>
						</p>
						<?php if ( ! function_exists( 'wp_register_ability' ) ) : ?>
							<p class="bcsend-notice-inline" style="color: #d63638; margin-top: 8px;">
								<?php esc_html_e( 'The WordPress Abilities API is not available. Install and activate the Abilities API plugin.', 'beacon-campaign-sender' ); ?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Registered Abilities', 'beacon-campaign-sender' ); ?></th>
					<td>
						<?php
						$bcsend_ability_ids = class_exists( 'Bcsend_Abilities_Bridge' )
							? Bcsend_Abilities_Bridge::get_ability_manifest()
							: array();
						$api_exists         = function_exists( 'wp_get_ability' );
						?>
						<table class="widefat fixed striped bcsend-tools-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Ability', 'beacon-campaign-sender' ); ?></th>
									<th><?php esc_html_e( 'Description', 'beacon-campaign-sender' ); ?></th>
									<th><?php esc_html_e( 'Status', 'beacon-campaign-sender' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $bcsend_ability_ids as $ability_id => $ability_meta ) : ?>
									<?php
									$is_registered = $api_exists && $settings['abilities_bridge_enabled'] && wp_get_ability( $ability_id );
									?>
									<tr>
										<td><code><?php echo esc_html( $ability_id ); ?></code></td>
										<td><?php echo esc_html( $ability_meta['settings_label'] ); ?></td>
										<td>
											<?php if ( $is_registered ) : ?>
												<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Registered', 'beacon-campaign-sender' ); ?></span>
											<?php elseif ( $settings['abilities_bridge_enabled'] ) : ?>
												<span class="bcsend-status-badge bcsend-status-warning"><?php esc_html_e( 'Pending', 'beacon-campaign-sender' ); ?></span>
											<?php else : ?>
												<span class="bcsend-status-badge bcsend-status-inactive"><?php esc_html_e( 'Disabled', 'beacon-campaign-sender' ); ?></span>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</td>
				</tr>
			</table>
		</div>

		<!-- Access Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'access' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-access">
			<input type="hidden"
					name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[campaign_access_save]"
					value="<?php echo 'access' === $active_tab ? '1' : '0'; ?>" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Campaign Access', 'beacon-campaign-sender' ); ?></th>
					<td>
						<p class="description">
							<?php esc_html_e( 'Assign campaign workspace access to existing WordPress users who are already Author-level or higher. Administrators have full Beacon access automatically.', 'beacon-campaign-sender' ); ?>
						</p>
						<table class="widefat fixed striped bcsend-access-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'User', 'beacon-campaign-sender' ); ?></th>
									<th><?php esc_html_e( 'Role', 'beacon-campaign-sender' ); ?></th>
									<th><?php esc_html_e( 'Campaign Access', 'beacon-campaign-sender' ); ?></th>
									<th><?php esc_html_e( 'Status', 'beacon-campaign-sender' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php if ( empty( $access_users ) ) : ?>
									<tr>
										<td colspan="4"><?php esc_html_e( 'No Author-level users are available yet.', 'beacon-campaign-sender' ); ?></td>
									</tr>
								<?php else : ?>
									<?php foreach ( $access_users as $access_user ) : ?>
										<tr>
											<td>
												<strong><?php echo esc_html( $access_user['name'] ); ?></strong><br />
												<span><?php echo esc_html( $access_user['email'] ); ?></span>
											</td>
											<td><?php echo esc_html( $access_user['roles'] ); ?></td>
											<td>
												<?php if ( $access_user['is_full_access'] ) : ?>
													<label>
														<input type="checkbox" checked="checked" disabled="disabled" />
														<?php esc_html_e( 'Full plugin access', 'beacon-campaign-sender' ); ?>
													</label>
												<?php elseif ( $access_user['is_eligible'] ) : ?>
													<label>
														<input type="checkbox"
																name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[campaign_access_user_ids][]"
																value="<?php echo esc_attr( $access_user['id'] ); ?>"
																<?php checked( $access_user['is_assigned'] ); ?> />
														<?php esc_html_e( 'Allow campaign workspace access', 'beacon-campaign-sender' ); ?>
													</label>
												<?php else : ?>
													<label>
														<input type="checkbox" disabled="disabled" />
														<?php esc_html_e( 'Not eligible', 'beacon-campaign-sender' ); ?>
													</label>
												<?php endif; ?>
											</td>
											<td>
												<?php if ( $access_user['is_full_access'] ) : ?>
													<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Admin', 'beacon-campaign-sender' ); ?></span>
												<?php elseif ( $access_user['is_eligible'] && $access_user['is_assigned'] ) : ?>
													<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Assigned', 'beacon-campaign-sender' ); ?></span>
												<?php elseif ( $access_user['is_eligible'] ) : ?>
													<span class="bcsend-status-badge bcsend-status-inactive"><?php esc_html_e( 'Available', 'beacon-campaign-sender' ); ?></span>
												<?php else : ?>
													<span class="bcsend-status-badge bcsend-status-warning"><?php esc_html_e( 'Role must be Author+', 'beacon-campaign-sender' ); ?></span>
												<?php endif; ?>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
					</td>
				</tr>
			</table>
		</div>

		<!-- Logs Tab -->
		<div class="bcsend-tab-content" <?php echo ( 'logs' !== $active_tab ) ? 'style="display:none;"' : 'style="display:block;"'; ?> id="bcsend-tab-logs">
			<table class="form-table" role="presentation">
				<?php
				$bcsend_retention_fields = array(
					'retention_logs_days'      => array( __( 'Activity Logs', 'beacon-campaign-sender' ), __( 'Beacon\'s own activity and error log (Logs screen).', 'beacon-campaign-sender' ) ),
					'retention_email_log_days' => array( __( 'Email Log', 'beacon-campaign-sender' ), __( 'Record of every email the site sent through Beacon.', 'beacon-campaign-sender' ) ),
					'retention_sends_days'     => array( __( 'Per-Recipient Send Details', 'beacon-campaign-sender' ), __( 'Who received each campaign and what happened to that email. Campaign totals are kept after these are deleted.', 'beacon-campaign-sender' ) ),
					'retention_events_days'    => array( __( 'Provider Reports', 'beacon-campaign-sender' ), __( 'Delivery, bounce, complaint, open and click reports, including IP address and browser for opens and clicks.', 'beacon-campaign-sender' ) ),
					'retention_intake_days'    => array( __( 'Sign-up Records', 'beacon-campaign-sender' ), __( 'Raw sign-up form submissions (the audit trail). Contacts themselves are kept.', 'beacon-campaign-sender' ) ),
				);
				// Per-recipient sends and provider reports only exist when
				// Beacon itself sends (Amazon SES); Brevo keeps its own.
				if ( 'ses' !== bcsend_get_email_provider_slug() ) {
					unset( $bcsend_retention_fields['retention_sends_days'] );
				}
				// Beacon keeps only the time of an open or click, never the IP address or browser.
				unset( $bcsend_retention_fields['retention_events_days'] );
				?>
				<?php foreach ( $bcsend_retention_fields as $bcsend_retention_key => $bcsend_retention_meta ) : ?>
					<tr>
						<th scope="row">
							<label for="bcsend-<?php echo esc_attr( str_replace( '_', '-', $bcsend_retention_key ) ); ?>"><?php echo esc_html( $bcsend_retention_meta[0] ); ?></label>
						</th>
						<td>
							<input type="number"
									id="bcsend-<?php echo esc_attr( str_replace( '_', '-', $bcsend_retention_key ) ); ?>"
									name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[<?php echo esc_attr( $bcsend_retention_key ); ?>]"
									value="<?php echo esc_attr( $settings[ $bcsend_retention_key ] ); ?>"
									min="1"
									max="3650"
									class="small-text" />
							<?php esc_html_e( 'days', 'beacon-campaign-sender' ); ?>
							<p class="description"><?php echo esc_html( $bcsend_retention_meta[1] ); ?></p>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email Log Privacy Mode', 'beacon-campaign-sender' ); ?></th>
					<td>
						<fieldset class="bcsend-segmented" aria-label="<?php esc_attr_e( 'Email Log Privacy Mode', 'beacon-campaign-sender' ); ?>">
							<label>
								<input type="radio" name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[email_log_detail_level]" value="minimal" <?php checked( $settings['email_log_detail_level'], 'minimal' ); ?> />
								<span><?php esc_html_e( 'Minimal', 'beacon-campaign-sender' ); ?></span>
							</label>
							<label>
								<input type="radio" name="<?php echo esc_attr( Bcsend_Settings::OPTION_NAME ); ?>[email_log_detail_level]" value="full" <?php checked( $settings['email_log_detail_level'], 'full' ); ?> />
								<span><?php esc_html_e( 'Full', 'beacon-campaign-sender' ); ?></span>
							</label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Minimal stores recipient, sender, subject, status and delivery details only. Full also stores the body, headers, CC/BCC and attachment names so you can preview and resend emails.', 'beacon-campaign-sender' ); ?></p>
					</td>
				</tr>
			</table>
		</div>

		<?php submit_button( __( 'Save Settings', 'beacon-campaign-sender' ) ); ?>
	</form>
</div>

<?php
/**
 * Settings > Email Service: who delivers the email.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 *
 * @var array $settings Decrypted settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$bcsend_option       = Bcsend_Settings::OPTION_NAME;
$bcsend_ses_constant = defined( 'BCSEND_SES_ACCESS_KEY' ) && defined( 'BCSEND_SES_SECRET_KEY' );
$bcsend_reports_on   = (int) get_option( 'bcsend_ses_reports_on' );
$bcsend_subscribed   = (int) get_option( 'bcsend_ses_subscribed' );
$bcsend_imported     = (int) get_option( 'bcsend_brevo_imported' );
$bcsend_separate     = __( 'Beacon does not keep them in step. Someone who signs up or unsubscribes in one is not changed in the other. Copy From Brevo copies once, when you press it. After that you are responsible for checking your Brevo account and blocking anyone who unsubscribed there, under Contacts.', 'beacon-campaign-sender' );
$bcsend_choices      = array(
	'site_mail_provider' => array( __( 'Website Emails', 'beacon-campaign-sender' ), __( 'Password resets, receipts, notifications and everything else the website sends to one person.', 'beacon-campaign-sender' ) ),
	'email_provider'     => array( __( 'Newsletters', 'beacon-campaign-sender' ), __( 'Campaigns, together with the contact lists and reports. Copy your contacts from Brevo (below) before you switch to Amazon.', 'beacon-campaign-sender' ) ),
);
$bcsend_ses_keys     = array(
	'ses_access_key' => __( 'Access Key', 'beacon-campaign-sender' ),
	'ses_secret_key' => __( 'Secret Key', 'beacon-campaign-sender' ),
);
$bcsend_copy_labels  = array(
	'lists'    => __( 'Copying lists...', 'beacon-campaign-sender' ),
	'blocked'  => __( 'Copying blocked addresses...', 'beacon-campaign-sender' ),
	'contacts' => __( 'Copying contacts...', 'beacon-campaign-sender' ),
	'reports'  => __( 'Copying old newsletter reports...', 'beacon-campaign-sender' ),
	'stopped'  => __( 'The copy stopped. Click again to go on.', 'beacon-campaign-sender' ),
);
?>
<table class="form-table" role="presentation">
	<?php foreach ( $bcsend_choices as $bcsend_key => $bcsend_choice ) : ?>
		<tr>
			<th scope="row"><?php echo esc_html( $bcsend_choice[0] ); ?></th>
			<td>
				<fieldset class="bcsend-segmented" aria-label="<?php echo esc_attr( $bcsend_choice[0] ); ?>">
					<?php
					foreach ( array(
						'brevo' => 'Brevo',
						'ses'   => 'Amazon SES',
					) as $bcsend_value => $bcsend_label ) :
						?>
						<label>
							<input type="radio" name="<?php echo esc_attr( $bcsend_option ); ?>[<?php echo esc_attr( $bcsend_key ); ?>]" value="<?php echo esc_attr( $bcsend_value ); ?>" <?php checked( $settings[ $bcsend_key ], $bcsend_value ); ?> />
							<span><?php echo esc_html( $bcsend_label ); ?></span>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php echo esc_html( $bcsend_choice[1] ); ?></p>
				<?php if ( 'email_provider' === $bcsend_key && ! empty( $settings['brevo_api_key'] ) ) : ?>
					<div class="notice notice-warning inline" id="bcsend-separate" data-saved="<?php echo esc_attr( $settings['email_provider'] ); ?>">
						<p><strong><?php esc_html_e( 'Brevo and Amazon are separate systems', 'beacon-campaign-sender' ); ?></strong></p>
						<p><?php echo esc_html( $bcsend_separate ); ?></p>
						<p>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $bcsend_option ); ?>[services_are_separate]" value="1" />
								<?php esc_html_e( 'I understand. I will compare the contacts and unsubscribes myself.', 'beacon-campaign-sender' ); ?>
							</label>
						</p>
					</div>
				<?php endif; ?>
			</td>
		</tr>
	<?php endforeach; ?>
</table>
<?php if ( empty( $settings['smtp_routing_enabled'] ) ) : ?>
	<div class="notice notice-warning inline"><p><?php esc_html_e( 'Website emails still go through your web host. To send them with the service chosen here, tick Enable Email Routing on the Brevo tab.', 'beacon-campaign-sender' ); ?></p></div>
<?php endif; ?>
<p class="description"><?php esc_html_e( 'The sender name, sender email and reply-to address on the Brevo tab are used with both services.', 'beacon-campaign-sender' ); ?></p>

<hr style="margin: 30px 0 20px;" />
<h3><?php esc_html_e( 'Amazon SES', 'beacon-campaign-sender' ); ?></h3>
<table class="form-table" role="presentation">
	<tr>
		<th scope="row"><label for="bcsend-ses-region"><?php esc_html_e( 'Region', 'beacon-campaign-sender' ); ?></label></th>
		<td>
			<input type="text" id="bcsend-ses-region" name="<?php echo esc_attr( $bcsend_option ); ?>[ses_region]" value="<?php echo esc_attr( $settings['ses_region'] ); ?>" class="regular-text" spellcheck="false" />
			<p class="description"><?php esc_html_e( 'The region where your domain is verified, for example us-east-1.', 'beacon-campaign-sender' ); ?></p>
		</td>
	</tr>
	<?php if ( $bcsend_ses_constant ) : ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Keys', 'beacon-campaign-sender' ); ?></th>
			<td><p><?php esc_html_e( 'The keys are set in wp-config.php.', 'beacon-campaign-sender' ); ?></p></td>
		</tr>
	<?php else : ?>
		<?php foreach ( $bcsend_ses_keys as $bcsend_key => $bcsend_label ) : ?>
			<tr>
				<th scope="row"><label for="bcsend-<?php echo esc_attr( $bcsend_key ); ?>"><?php echo esc_html( $bcsend_label ); ?></label></th>
				<td>
					<?php if ( ! empty( $settings[ $bcsend_key ] ) ) : ?>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $bcsend_option ); ?>[replace_<?php echo esc_attr( $bcsend_key ); ?>]" value="1" />
							<?php esc_html_e( 'A key is saved. Tick to replace it.', 'beacon-campaign-sender' ); ?>
						</label><br />
					<?php endif; ?>
					<input type="password" id="bcsend-<?php echo esc_attr( $bcsend_key ); ?>" name="<?php echo esc_attr( $bcsend_option ); ?>[<?php echo esc_attr( $bcsend_key ); ?>]" class="regular-text" autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" spellcheck="false" />
				</td>
			</tr>
		<?php endforeach; ?>
	<?php endif; ?>
	<tr>
		<th scope="row"><?php esc_html_e( 'Connection Test', 'beacon-campaign-sender' ); ?></th>
		<td>
			<button type="button" class="button bcsend-test-connection" data-service="ses"><?php esc_html_e( 'Test Connection', 'beacon-campaign-sender' ); ?></button>
			<span class="bcsend-test-result" id="bcsend-ses-test-result" style="display:inline-block;" role="status"></span>
			<p class="description"><?php esc_html_e( 'Save first. This checks the saved keys and sends nothing.', 'beacon-campaign-sender' ); ?></p>
		</td>
	</tr>
	<tr>
		<th scope="row"><label for="bcsend-ses-topic"><?php esc_html_e( 'Bounce and Complaint Reports', 'beacon-campaign-sender' ); ?></label></th>
		<td>
			<input type="text" id="bcsend-ses-topic" name="<?php echo esc_attr( $bcsend_option ); ?>[ses_topic_arn]" value="<?php echo esc_attr( $settings['ses_topic_arn'] ); ?>" class="large-text" placeholder="arn:aws:sns:us-east-1:123456789012:email-reports" spellcheck="false" />
			<p class="description">
				<?php esc_html_e( 'Amazon tells Beacon about dead addresses and spam complaints, and Beacon stops writing to them. Make an SNS topic, paste its ARN here and save. Then add an HTTPS subscription to the topic with this address:', 'beacon-campaign-sender' ); ?>
				<br /><code><?php echo esc_html( Bcsend_Ses_Webhook::url() ); ?></code>
				<br /><?php esc_html_e( 'Last step, in Amazon SES: open your domain, then Notifications, and choose this topic for bounces and for complaints.', 'beacon-campaign-sender' ); ?>
			</p>
			<p>
				<?php if ( $bcsend_reports_on ) : ?>
					<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Connected', 'beacon-campaign-sender' ); ?></span>
					<?php
					/* translators: %s: how long ago */
					echo esc_html( sprintf( __( 'Last heard from Amazon %s ago.', 'beacon-campaign-sender' ), human_time_diff( $bcsend_reports_on ) ) );
					?>
				<?php elseif ( $bcsend_subscribed ) : ?>
					<span class="bcsend-status-badge bcsend-status-warning"><?php esc_html_e( 'Waiting for the first report', 'beacon-campaign-sender' ); ?></span>
					<?php esc_html_e( 'The subscription works. Do the last step in Amazon SES, then press Test Reports.', 'beacon-campaign-sender' ); ?>
				<?php else : ?>
					<span class="bcsend-status-badge bcsend-status-inactive"><?php esc_html_e( 'Not connected yet', 'beacon-campaign-sender' ); ?></span>
				<?php endif; ?>
			</p>
			<p>
				<button type="button" class="button bcsend-test-connection" data-service="ses-reports"><?php esc_html_e( 'Test Reports', 'beacon-campaign-sender' ); ?></button>
				<span class="bcsend-test-result" id="bcsend-ses-reports-test-result" style="display:inline-block;" role="status"></span>
			</p>
		</td>
	</tr>
	<?php if ( Bcsend_Ses_Check::uses_amazon() ) : ?>
		<?php $bcsend_check = Bcsend_Ses_Check::status(); ?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Nightly Check', 'beacon-campaign-sender' ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $bcsend_option ); ?>[ses_checks]" value="0" />
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $bcsend_option ); ?>[ses_checks]" value="1" <?php checked( $settings['ses_checks'], 1 ); ?> />
					<?php esc_html_e( 'Check the connection every night, and tell me on Mondays when there are addresses to review', 'beacon-campaign-sender' ); ?>
				</label>
				<p>
					<span class="bcsend-status-badge <?php echo esc_attr( $bcsend_check[1] ); ?>"><?php echo esc_html( $bcsend_check[0] ); ?></span>
					<?php echo esc_html( $bcsend_check[2] ); ?>
				</p>
				<p>
					<button type="button" class="button bcsend-test-connection" data-service="ses-check"><?php esc_html_e( 'Check Now', 'beacon-campaign-sender' ); ?></button>
					<span class="bcsend-test-result" id="bcsend-ses-check-test-result" style="display:inline-block;" role="status"></span>
				</p>
				<p class="description">
					<?php esc_html_e( 'Beacon asks Amazon how your account stands and sends one email to Amazon\'s own test mailbox, which nobody reads. You only hear about it when something is wrong, and once when it works again: here in WordPress, by email, and by push if you use it.', 'beacon-campaign-sender' ); ?>
					<br /><?php esc_html_e( 'When email does not go out, Beacon checks again every 15 minutes for an hour, then every hour for a day. It writes after 15 minutes, 4, 8, 16 and 24 hours, and after that checks only at night.', 'beacon-campaign-sender' ); ?>
					<br /><?php esc_html_e( 'After a week without bounce reports, Beacon also causes one to see if it arrives. If Amazon emails you about bounces as well, you get a notice about this test. You can switch those emails off in Amazon SES, under your domain, Notifications, Email Feedback Forwarding.', 'beacon-campaign-sender' ); ?>
					<br /><?php esc_html_e( 'This check runs on your website, so it cannot warn you when the whole website is down.', 'beacon-campaign-sender' ); ?>
				</p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="bcsend-ses-alert-emails"><?php esc_html_e( 'Send Warnings To', 'beacon-campaign-sender' ); ?></label></th>
			<td>
				<textarea id="bcsend-ses-alert-emails" name="<?php echo esc_attr( $bcsend_option ); ?>[ses_alert_emails]" rows="3" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" aria-describedby="bcsend-ses-alert-emails-help" spellcheck="false"><?php echo esc_textarea( $settings['ses_alert_emails'] ); ?></textarea>
				<?php foreach ( get_settings_errors( 'bcsend_settings' ) as $bcsend_error ) : ?>
					<?php if ( 'bcsend_ses_alert_emails' === $bcsend_error['code'] ) : ?>
						<p><span class="bcsend-test-result is-error" style="display:inline-block;"><?php echo esc_html( $bcsend_error['message'] ); ?></span></p>
					<?php endif; ?>
				<?php endforeach; ?>
				<p class="description" id="bcsend-ses-alert-emails-help">
					<?php
					/* translators: 1: number of addresses, 2: email address */
					echo esc_html( sprintf( __( 'Up to %1$d addresses, separated by commas or new lines. They also get the Monday email about addresses to review. Leave it empty to use the site\'s administration address, %2$s.', 'beacon-campaign-sender' ), Bcsend_Ses_Check::MAX_ADDRESSES, get_option( 'admin_email' ) ) );
					?>
				</p>
			</td>
		</tr>
	<?php endif; ?>
	<tr>
		<th scope="row"><?php esc_html_e( 'Opens and Clicks', 'beacon-campaign-sender' ); ?></th>
		<td>
			<input type="hidden" name="<?php echo esc_attr( $bcsend_option ); ?>[newsletter_tracking]" value="0" />
			<label>
				<input type="checkbox" name="<?php echo esc_attr( $bcsend_option ); ?>[newsletter_tracking]" value="1" <?php checked( $settings['newsletter_tracking'], 1 ); ?> />
				<?php esc_html_e( 'Count who opens newsletters and clicks their links', 'beacon-campaign-sender' ); ?>
			</label>
			<p class="description"><?php esc_html_e( 'Applies to newsletters sent through Amazon. In some countries you need your readers\' permission for this.', 'beacon-campaign-sender' ); ?></p>
		</td>
	</tr>
</table>

<hr style="margin: 30px 0 20px;" />
<h3><?php esc_html_e( 'Copy Contacts From Brevo', 'beacon-campaign-sender' ); ?></h3>
<p class="description"><?php esc_html_e( 'Copies your lists, contacts, everyone who may not be emailed, and the reports of old newsletters to this website. Nothing changes in Brevo.', 'beacon-campaign-sender' ); ?></p>
<div class="notice notice-info inline"><p><?php echo esc_html( $bcsend_separate ); ?></p></div>
<p>
	<button type="button" class="button" id="bcsend-brevo-import" data-labels="<?php echo esc_attr( wp_json_encode( $bcsend_copy_labels ) ); ?>"><?php esc_html_e( 'Copy From Brevo', 'beacon-campaign-sender' ); ?></button>
	<span class="bcsend-test-result" id="bcsend-brevo-import-status" style="display:inline-block;" role="status">
		<?php
		if ( $bcsend_imported ) {
			/* translators: %s: how long ago */
			echo esc_html( sprintf( __( 'Last copied %s ago.', 'beacon-campaign-sender' ), human_time_diff( $bcsend_imported ) ) );
		}
		?>
	</span>
</p>

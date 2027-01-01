<?php
/**
 * To Review, on the Contacts screen: addresses an email did not reach.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 *
 * @var array    $reviews          Entries from Bcsend_Reviews::open().
 * @var mixed    $note             Message to show.
 * @var bool     $bcsend_in_review Whether the message belongs here.
 * @var callable $bcsend_form      Prints the hidden fields of a form.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$bcsend_own_newsletters = 'ses' === bcsend_get_email_provider_slug();
$bcsend_dates           = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
?>
<div class="bcsend-card" id="bcsend-to-review" style="margin-bottom:24px;">
	<div class="bcsend-card-header"><h2><?php esc_html_e( 'To Review', 'beacon-campaign-sender' ); ?></h2></div>
	<div class="bcsend-card-body">
		<?php if ( $bcsend_in_review ) : ?>
			<div class="notice notice-<?php echo 'error' === $note['type'] ? 'error' : 'success'; ?> inline" role="status"><p><?php echo esc_html( $note['message'] ); ?></p></div>
		<?php endif; ?>
		<?php if ( empty( $reviews ) ) : ?>
			<p><?php esc_html_e( 'Nothing to review.', 'beacon-campaign-sender' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'An email to these people did not arrive, or something unclear came back. You decide; Beacon never takes anyone off by itself. Addresses that surely do not exist and spam complaints are blocked already and are not shown here.', 'beacon-campaign-sender' ); ?></p>
			<?php if ( in_array( 'unclear', array_column( $reviews, 'type' ), true ) ) : ?>
				<p><?php esc_html_e( 'If it is unclear: an automatic reply usually comes within minutes. Many hours usually mean that Amazon tried for a long time and gave up.', 'beacon-campaign-sender' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped bcsend-tools-table bcsend-review-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Email', 'beacon-campaign-sender' ); ?></th>
						<th><?php esc_html_e( 'What happened', 'beacon-campaign-sender' ); ?></th>
						<th><?php esc_html_e( 'Which email', 'beacon-campaign-sender' ); ?></th>
						<th><?php esc_html_e( 'When', 'beacon-campaign-sender' ); ?></th>
						<th><?php esc_html_e( 'Your decision', 'beacon-campaign-sender' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $reviews as $bcsend_row ) : ?>
						<?php
						$bcsend_badge = Bcsend_Reviews::badge( $bcsend_row['type'] );
						$bcsend_off   = $bcsend_own_newsletters && $bcsend_row['on_list'];
						if ( $bcsend_row['mailing_id'] ) {
							$bcsend_source = __( 'Newsletter', 'beacon-campaign-sender' );
						} else {
							$bcsend_source = $bcsend_row['log_id'] ? __( 'Website email', 'beacon-campaign-sender' ) : __( 'Not in the Email Log', 'beacon-campaign-sender' );
						}
						?>
						<tr>
							<td>
								<?php if ( $bcsend_row['contact_id'] ) : ?>
									<a href="<?php echo esc_url( Bcsend_Contacts_Admin::url( array( 'contact' => (int) $bcsend_row['contact_id'] ) ) ); ?>"><?php echo esc_html( $bcsend_row['email'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $bcsend_row['email'] ); ?>
								<?php endif; ?>
							</td>
							<td>
								<span class="bcsend-status-badge <?php echo esc_attr( $bcsend_badge[1] ); ?>"><?php echo esc_html( $bcsend_badge[0] ); ?></span>
								<?php echo esc_html( Bcsend_Reviews::explain( $bcsend_row ) ); ?>
								<?php
								if ( $bcsend_row['times'] > 1 ) {
									/* translators: %d: number of emails */
									echo ' ' . esc_html( sprintf( __( 'This happened with %d emails.', 'beacon-campaign-sender' ), $bcsend_row['times'] ) );
								}
								?>
								<?php if ( '' !== $bcsend_row['detail'] ) : ?>
									<details>
										<summary><?php esc_html_e( 'Technical message', 'beacon-campaign-sender' ); ?></summary>
										<code><?php echo esc_html( $bcsend_row['detail'] ); ?></code>
									</details>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( $bcsend_source ); ?>
								<?php if ( '' !== $bcsend_row['about'] ) : ?>
									<br /><?php echo esc_html( $bcsend_row['about'] ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( get_date_from_gmt( $bcsend_row['created_at'], $bcsend_dates ) ); ?></td>
							<td>
								<form method="post" class="bcsend-review-buttons">
									<?php $bcsend_form( 'review' ); ?>
									<input type="hidden" name="email" value="<?php echo esc_attr( $bcsend_row['email'] ); ?>" />
									<?php if ( $bcsend_off ) : ?>
										<button type="submit" class="button" name="decision" value="take_off"><?php esc_html_e( 'Take Off List', 'beacon-campaign-sender' ); ?></button>
										<button type="submit" class="button" name="decision" value="keep"><?php esc_html_e( 'Keep', 'beacon-campaign-sender' ); ?></button>
									<?php else : ?>
										<button type="submit" class="button" name="decision" value="keep"><?php esc_html_e( 'Dismiss', 'beacon-campaign-sender' ); ?></button>
										<small><?php echo $bcsend_own_newsletters ? esc_html__( 'Not on a newsletter list.', 'beacon-campaign-sender' ) : esc_html__( 'Your newsletters go through Brevo, which keeps its own list.', 'beacon-campaign-sender' ); ?></small>
									<?php endif; ?>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
</div>

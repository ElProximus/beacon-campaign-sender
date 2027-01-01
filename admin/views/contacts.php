<?php
/**
 * Contacts screen.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 *
 * @var array      $lists         Lists with counts.
 * @var array      $found         rows and total.
 * @var array      $contact_lists Contact ID => list IDs.
 * @var array|null $contact       Contact being edited.
 * @var array      $own_lists     Lists of that contact.
 * @var array      $reviews       Entries from Bcsend_Reviews::open().
 * @var mixed      $note          Message to show.
 * @var string     $search        Search words.
 * @var string     $state         yes, no or ''.
 * @var int        $list_id       List filter.
 * @var int        $paged         Page.
 * @var int        $total_pages   Pages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$bcsend_names = wp_list_pluck( $lists, 'name', 'id' );
$bcsend_form  = static function ( $action ) {
	wp_nonce_field( 'bcsend_contacts' );
	echo '<input type="hidden" name="bcsend_contacts_action" value="' . esc_attr( $action ) . '" />';
};
?>
<div class="wrap bcsend-wrap">
	<hr class="wp-header-end" />
	<div class="bcsend-page-header">
		<div class="bcsend-page-title-group">
			<span class="bcsend-page-eyebrow"><?php esc_html_e( 'Audience Ops', 'beacon-campaign-sender' ); ?></span>
			<h1><?php esc_html_e( 'Contacts', 'beacon-campaign-sender' ); ?></h1>
			<p class="bcsend-page-lede"><?php esc_html_e( 'The people who get your newsletters when Beacon sends them through Amazon.', 'beacon-campaign-sender' ); ?></p>
		</div>
		<div class="bcsend-page-actions">
			<form method="post">
				<?php $bcsend_form( 'export' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Download All', 'beacon-campaign-sender' ); ?></button>
			</form>
		</div>
	</div>

	<?php $bcsend_in_review = is_array( $note ) && ! empty( $note['place'] ); ?>
	<?php if ( is_array( $note ) && ! $bcsend_in_review ) : ?>
		<div class="notice notice-<?php echo 'error' === $note['type'] ? 'error' : 'success'; ?>"><p><?php echo esc_html( $note['message'] ); ?></p></div>
	<?php endif; ?>
	<?php if ( 'ses' !== bcsend_get_email_provider_slug() ) : ?>
		<div class="notice notice-info"><p><?php esc_html_e( 'Newsletters still go through Brevo, which uses its own contacts. Changes here count once newsletters are switched to Amazon.', 'beacon-campaign-sender' ); ?></p></div>
	<?php endif; ?>

	<?php if ( $reviews || $bcsend_in_review || Bcsend_Ses_Check::uses_amazon() ) : ?>
		<?php include __DIR__ . '/contacts-review.php'; ?>
	<?php endif; ?>

	<?php if ( $contact ) : ?>
		<?php $bcsend_attributes = Bcsend_Contacts::attributes( $contact ); ?>
		<div class="bcsend-card" style="margin-bottom:24px;">
			<div class="bcsend-card-header"><h2 style="overflow-wrap:anywhere;"><?php echo esc_html( $contact['email'] ); ?></h2></div>
			<div class="bcsend-card-body">
				<form method="post">
					<?php $bcsend_form( 'save_contact' ); ?>
					<input type="hidden" name="email" value="<?php echo esc_attr( $contact['email'] ); ?>" />
					<p>
						<label><?php esc_html_e( 'First name', 'beacon-campaign-sender' ); ?> <input type="text" name="first_name" value="<?php echo esc_attr( isset( $bcsend_attributes['FIRSTNAME'] ) ? $bcsend_attributes['FIRSTNAME'] : '' ); ?>" /></label>
						<label><?php esc_html_e( 'Last name', 'beacon-campaign-sender' ); ?> <input type="text" name="last_name" value="<?php echo esc_attr( isset( $bcsend_attributes['LASTNAME'] ) ? $bcsend_attributes['LASTNAME'] : '' ); ?>" /></label>
					</p>
					<fieldset>
						<legend><strong><?php esc_html_e( 'Lists', 'beacon-campaign-sender' ); ?></strong></legend>
						<?php foreach ( $bcsend_names as $bcsend_id => $bcsend_name ) : ?>
							<label style="display:inline-block;margin:0 16px 6px 0;"><input type="checkbox" name="list_ids[]" value="<?php echo esc_attr( $bcsend_id ); ?>" <?php checked( in_array( (int) $bcsend_id, $own_lists, true ) ); ?> /> <?php echo esc_html( $bcsend_name ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<?php if ( $contact['email_blocked'] ) : ?>
						<p>
							<strong><?php esc_html_e( 'Gets no newsletters:', 'beacon-campaign-sender' ); ?></strong> <?php echo esc_html( Bcsend_Contacts_Admin::reason_label( $contact['block_reason'] ) ); ?><br />
							<label><input type="checkbox" name="allow" value="1" /> <?php esc_html_e( 'Allow newsletters again', 'beacon-campaign-sender' ); ?></label><br />
							<label><input type="checkbox" name="asked" value="1" /> <?php esc_html_e( 'This person asked me to', 'beacon-campaign-sender' ); ?></label>
						</p>
					<?php else : ?>
						<p><label><input type="checkbox" name="stop" value="1" /> <?php esc_html_e( 'Stop sending newsletters to this person', 'beacon-campaign-sender' ); ?></label></p>
					<?php endif; ?>
					<p>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Contact', 'beacon-campaign-sender' ); ?></button>
						<a class="button" href="<?php echo esc_url( Bcsend_Contacts_Admin::url() ); ?>"><?php esc_html_e( 'Close', 'beacon-campaign-sender' ); ?></a>
					</p>
				</form>
				<form method="post">
					<?php $bcsend_form( 'delete_contact' ); ?>
					<input type="hidden" name="email" value="<?php echo esc_attr( $contact['email'] ); ?>" />
					<p>
						<label><input type="checkbox" name="sure" value="1" required /> <?php esc_html_e( 'Delete this contact. If the person is blocked, Beacon keeps remembering not to write to them.', 'beacon-campaign-sender' ); ?></label><br />
						<button type="submit" class="button" style="margin-top:8px;"><?php esc_html_e( 'Delete Contact', 'beacon-campaign-sender' ); ?></button>
					</p>
				</form>
			</div>
		</div>
	<?php endif; ?>

	<form method="get" class="bcsend-logs-filter-bar">
		<input type="hidden" name="page" value="bcsend-contacts" />
		<label class="screen-reader-text" for="bcsend-contact-search"><?php esc_html_e( 'Search contacts', 'beacon-campaign-sender' ); ?></label>
		<input type="search" id="bcsend-contact-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Name or email', 'beacon-campaign-sender' ); ?>" />
		<select name="list" aria-label="<?php esc_attr_e( 'List', 'beacon-campaign-sender' ); ?>">
			<option value="0"><?php esc_html_e( 'All Lists', 'beacon-campaign-sender' ); ?></option>
			<?php foreach ( $bcsend_names as $bcsend_id => $bcsend_name ) : ?>
				<option value="<?php echo esc_attr( $bcsend_id ); ?>" <?php selected( $list_id, (int) $bcsend_id ); ?>><?php echo esc_html( $bcsend_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<select name="state" aria-label="<?php esc_attr_e( 'Newsletters', 'beacon-campaign-sender' ); ?>">
			<option value=""><?php esc_html_e( 'Everyone', 'beacon-campaign-sender' ); ?></option>
			<option value="yes" <?php selected( $state, 'yes' ); ?>><?php esc_html_e( 'Gets newsletters', 'beacon-campaign-sender' ); ?></option>
			<option value="no" <?php selected( $state, 'no' ); ?>><?php esc_html_e( 'Gets no newsletters', 'beacon-campaign-sender' ); ?></option>
		</select>
		<button type="submit" class="button"><?php esc_html_e( 'Search', 'beacon-campaign-sender' ); ?></button>
		<span class="bcsend-log-count">
			<?php
			/* translators: %s: number of contacts */
			echo esc_html( sprintf( _n( '%s contact', '%s contacts', $found['total'], 'beacon-campaign-sender' ), number_format_i18n( $found['total'] ) ) );
			?>
		</span>
	</form>

	<table class="widefat fixed striped bcsend-tools-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Email', 'beacon-campaign-sender' ); ?></th>
				<th><?php esc_html_e( 'Name', 'beacon-campaign-sender' ); ?></th>
				<th><?php esc_html_e( 'Lists', 'beacon-campaign-sender' ); ?></th>
				<th><?php esc_html_e( 'Newsletters', 'beacon-campaign-sender' ); ?></th>
				<th><?php esc_html_e( 'Added', 'beacon-campaign-sender' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $found['rows'] ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No contacts found.', 'beacon-campaign-sender' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $found['rows'] as $bcsend_row ) : ?>
				<?php $bcsend_attributes = Bcsend_Contacts::attributes( $bcsend_row ); ?>
				<tr>
					<td><a href="<?php echo esc_url( Bcsend_Contacts_Admin::url( array( 'contact' => (int) $bcsend_row['id'] ) ) ); ?>"><?php echo esc_html( $bcsend_row['email'] ); ?></a></td>
					<td><?php echo esc_html( trim( ( isset( $bcsend_attributes['FIRSTNAME'] ) ? $bcsend_attributes['FIRSTNAME'] : '' ) . ' ' . ( isset( $bcsend_attributes['LASTNAME'] ) ? $bcsend_attributes['LASTNAME'] : '' ) ) ); ?></td>
					<td><?php echo esc_html( implode( ', ', array_intersect_key( $bcsend_names, array_flip( $contact_lists[ (int) $bcsend_row['id'] ] ) ) ) ); ?></td>
					<td>
						<?php if ( $bcsend_row['email_blocked'] ) : ?>
							<span class="bcsend-status-badge bcsend-status-inactive"><?php echo esc_html( Bcsend_Contacts_Admin::reason_label( $bcsend_row['block_reason'] ) ); ?></span>
						<?php else : ?>
							<span class="bcsend-status-badge bcsend-status-success"><?php esc_html_e( 'Yes', 'beacon-campaign-sender' ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( get_date_from_gmt( $bcsend_row['created_at'], get_option( 'date_format' ) ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( $total_pages > 1 ) : ?>
		<div class="tablenav"><div class="tablenav-pages">
			<?php
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $total_pages,
					)
				)
			);
			?>
		</div></div>
	<?php endif; ?>

	<div class="bcsend-card" style="margin-top:24px;">
		<div class="bcsend-card-header"><h2><?php esc_html_e( 'Add People', 'beacon-campaign-sender' ); ?></h2></div>
		<div class="bcsend-card-body">
			<form method="post">
				<?php $bcsend_form( 'add' ); ?>
				<p>
					<label for="bcsend-people"><?php esc_html_e( 'One person per line: email, first name, last name. You can paste from a spreadsheet. Only add people who asked for your newsletter.', 'beacon-campaign-sender' ); ?></label><br />
					<textarea id="bcsend-people" name="people" rows="5" class="large-text" required></textarea>
				</p>
				<p>
					<?php foreach ( $bcsend_names as $bcsend_id => $bcsend_name ) : ?>
						<label style="display:inline-block;margin:0 16px 6px 0;"><input type="checkbox" name="list_ids[]" value="<?php echo esc_attr( $bcsend_id ); ?>" /> <?php echo esc_html( $bcsend_name ); ?></label>
					<?php endforeach; ?>
				</p>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Add People', 'beacon-campaign-sender' ); ?></button></p>
			</form>
		</div>
	</div>

	<div class="bcsend-card" style="margin-top:24px;">
		<div class="bcsend-card-header"><h2><?php esc_html_e( 'Lists', 'beacon-campaign-sender' ); ?></h2></div>
		<div class="bcsend-card-body">
			<?php foreach ( array_merge( $lists, array( null ) ) as $bcsend_list ) : ?>
				<form method="post" style="margin-bottom:8px;">
					<?php $bcsend_form( 'save_list' ); ?>
					<input type="hidden" name="list_id" value="<?php echo esc_attr( $bcsend_list ? $bcsend_list['id'] : 0 ); ?>" />
					<input type="text" name="list_name" class="regular-text" aria-label="<?php esc_attr_e( 'List name', 'beacon-campaign-sender' ); ?>" value="<?php echo esc_attr( $bcsend_list ? $bcsend_list['name'] : '' ); ?>" placeholder="<?php esc_attr_e( 'New list name', 'beacon-campaign-sender' ); ?>" required />
					<button type="submit" class="button"><?php echo $bcsend_list ? esc_html__( 'Rename', 'beacon-campaign-sender' ) : esc_html__( 'Add List', 'beacon-campaign-sender' ); ?></button>
					<?php if ( $bcsend_list ) : ?>
						<span class="description">
							<?php
							/* translators: 1: list number, 2: people who get newsletters, 3: everyone on the list */
							echo esc_html( sprintf( __( 'List %1$d: %2$d of %3$d people get newsletters', 'beacon-campaign-sender' ), $bcsend_list['id'], $bcsend_list['reachable'], $bcsend_list['total'] ) );
							?>
						</span>
					<?php endif; ?>
				</form>
			<?php endforeach; ?>
		</div>
	</div>
</div>

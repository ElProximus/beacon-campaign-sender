<?php
/**
 * Website warning when emails have not gone out for six hours.
 *
 * An email cannot report that email is broken, so this shows on the website
 * itself: a red item in the admin bar and a notice in wp-admin. The Email Log
 * shows where each email stands, with "Send Now".
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Mail_Alert
 */
class Bcsend_Mail_Alert {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 90 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_bcsend_outbox', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Overdue emails, for people who may do something about it.
	 *
	 * @return int
	 */
	private static function overdue() {
		static $count = null;

		if ( null === $count ) {
			$count = current_user_can( 'manage_bcsend' ) ? Bcsend_Mail_Outbox::overdue() : 0; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
		}

		return $count;
	}

	/**
	 * Address of the waiting emails in the Email Log.
	 *
	 * @return string
	 */
	private static function url() {
		return admin_url( 'admin.php?page=bcsend-email-log&status=waiting' );
	}

	/**
	 * Red item at the top of every page, also outside wp-admin.
	 *
	 * @param WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function admin_bar( $bar ) {
		$count = self::overdue();
		if ( ! $count ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'bcsend-unsent',
				/* translators: %d: number of emails */
				'title' => '<span style="display:inline-block;padding:0 8px;background:#b32d2e;color:#fff;">' . esc_html( sprintf( __( 'Emails not sent: %d', 'beacon-campaign-sender' ), $count ) ) . '</span>',
				'href'  => self::url(),
			)
		);
	}

	/**
	 * Notice in wp-admin. It stays until the emails are sent or removed.
	 *
	 * @return void
	 */
	public static function notice() {
		$count = self::overdue();
		if ( ! $count ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			/* translators: %d: number of emails */
			esc_html( sprintf( _n( '%d email has been waiting for more than 6 hours.', '%d emails have been waiting for more than 6 hours.', $count, 'beacon-campaign-sender' ), $count ) ),
			esc_html( _n( 'Neither the email service nor the web host could send it.', 'Neither the email service nor the web host could send them.', $count, 'beacon-campaign-sender' ) ),
			esc_url( self::url() ),
			esc_html__( 'Open the Email Log', 'beacon-campaign-sender' )
		);
	}

	/**
	 * Send Now, Send All Now or Stop Trying.
	 *
	 * @return void
	 */
	public static function handle() {
		check_admin_referer( 'bcsend_outbox' );
		if ( ! current_user_can( 'manage_bcsend' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			wp_die( esc_html__( 'Permission denied.', 'beacon-campaign-sender' ), '', array( 'response' => 403 ) );
		}

		$id     = isset( $_POST['email_id'] ) ? absint( $_POST['email_id'] ) : 0;
		$remove = isset( $_POST['what'] ) && 'remove' === $_POST['what'];
		$type   = 'success';

		if ( $remove ) {
			Bcsend_Mail_Outbox::remove( $id );
			$message = __( 'Stopped. This email will not be sent.', 'beacon-campaign-sender' );
		} else {
			// A few at a time, so the page answers even while a service is slow.
			$ids   = $id ? array( $id ) : array_slice( array_column( Bcsend_Mail_Outbox::waiting(), 'id' ), 0, 10 );
			$sent  = 0;
			$error = '';
			foreach ( $ids as $one ) {
				$result = Bcsend_Mail_Outbox::attempt( $one );
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
				} else {
					++$sent;
				}
			}
			/* translators: 1: emails sent, 2: emails tried */
			$message = sprintf( __( '%1$d of %2$d sent.', 'beacon-campaign-sender' ), $sent, count( $ids ) );
			if ( '' !== $error ) {
				$type     = 'error';
				$message .= ' ' . $error;
			}
		}

		set_transient( 'bcsend_outbox_note_' . get_current_user_id(), compact( 'message', 'type' ), MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=bcsend-email-log' ) );
		exit;
	}

	/**
	 * What the last click did, above the Email Log.
	 *
	 * @return void
	 */
	public static function render_note() {
		$note_key = 'bcsend_outbox_note_' . get_current_user_id();
		$note     = get_transient( $note_key );
		delete_transient( $note_key );

		if ( is_array( $note ) ) {
			printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', 'error' === $note['type'] ? 'error' : 'success', esc_html( $note['message'] ) );
		}
	}

	/**
	 * A Send Now or Stop Trying button.
	 *
	 * @param int    $id    Outbox row ID, 0 for all.
	 * @param string $what  send or remove.
	 * @param string $label Button text.
	 * @return void
	 */
	public static function button( $id, $what, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 4px 4px 0;">
			<?php wp_nonce_field( 'bcsend_outbox', '_wpnonce', false ); ?>
			<input type="hidden" name="action" value="bcsend_outbox" />
			<input type="hidden" name="email_id" value="<?php echo esc_attr( $id ); ?>" />
			<button type="submit" class="button button-small" name="what" value="<?php echo esc_attr( $what ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Where one email stands: badge, next try and what went wrong.
	 *
	 * @param object     $email   Email Log row.
	 * @param array|null $waiting Its entry from Bcsend_Mail_Outbox::waiting().
	 * @return void
	 */
	public static function render_status( $email, $waiting ) {
		$labels = Bcsend_Email_Log::statuses();
		$label  = isset( $labels[ $email->status ] ) ? $labels[ $email->status ] : $email->status;
		$badges = array(
			'sent'   => 'bcsend-badge-sent',
			'failed' => 'bcsend-badge-failed',
		);
		$class  = isset( $badges[ $email->status ] ) ? $badges[ $email->status ] : 'bcsend-badge-fallback';
		$next   = '';

		if ( $waiting && $waiting['next'] ) {
			/* translators: %s: time, for example "28 minutes" */
			$next = $waiting['next'] > time() ? sprintf( __( 'Next try in %s', 'beacon-campaign-sender' ), human_time_diff( time(), $waiting['next'] ) ) : __( 'Next try in a few minutes', 'beacon-campaign-sender' );
		} elseif ( $waiting ) {
			$label = $labels['failed'];
			$class = 'bcsend-badge-failed';
			$next  = __( 'Beacon stopped trying. Use Send Now.', 'beacon-campaign-sender' );
		}

		printf( '<span class="bcsend-badge %1$s">%2$s</span>', esc_attr( $class ), esc_html( $label ) );
		foreach ( array( $next, (string) $email->error_message ) as $line ) {
			if ( '' !== $line ) {
				printf( '<br /><small title="%1$s">%2$s</small>', esc_attr( $line ), esc_html( mb_strimwidth( $line, 0, 90, '...' ) ) );
			}
		}
	}
}

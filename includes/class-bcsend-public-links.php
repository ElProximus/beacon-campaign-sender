<?php
/**
 * Unsubscribe page, open pixel and tracked links in newsletters.
 *
 * Every address is signed, so nobody can unsubscribe somebody else or use the
 * link redirect to send people elsewhere.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Public_Links
 */
class Bcsend_Public_Links {

	/**
	 * Query variable.
	 */
	const VAR_NAME = 'bcsend_n';

	/**
	 * How long a link to start the newsletter again works.
	 */
	const RETURN_TIME = 7 * DAY_IN_SECONDS;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'handle' ), 1 );
	}

	/**
	 * Address for one reader.
	 *
	 * @param string $type       u (unsubscribe), o (open) or c (click).
	 * @param int    $contact_id Contact ID.
	 * @param int    $mailing_id Mailing ID.
	 * @param int    $index      Link number, for clicks.
	 * @return string
	 */
	public static function url( $type, $contact_id, $mailing_id, $index = 0 ) {
		$value = implode( '.', array( $type, (int) $contact_id, (int) $mailing_id, (int) $index ) );

		return home_url( '/?' . self::VAR_NAME . '=' . $value . '.' . self::signature( $value ) );
	}

	/**
	 * Signature of a link value.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function signature( $value ) {
		// Its own secret: unsubscribe links must survive a change of the site's security keys.
		$secret = get_option( 'bcsend_link_secret' );
		if ( ! $secret ) {
			add_option( 'bcsend_link_secret', wp_generate_password( 64, false ), '', false );
			$secret = get_option( 'bcsend_link_secret' );
		}

		return substr( hash_hmac( 'sha256', $value, (string) $secret ), 0, 32 );
	}

	/**
	 * Answer a visit to one of these addresses.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification -- The signature in the link is the authorization; mail programs post here without a session.
		if ( empty( $_GET[ self::VAR_NAME ] ) || ! is_string( $_GET[ self::VAR_NAME ] ) ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'Beacon newsletter link' );
		nocache_headers();

		$raw = sanitize_text_field( wp_unslash( $_GET[ self::VAR_NAME ] ) );
		if ( ! preg_match( '/^(([uocr])\.(\d{1,18})\.(\d{1,18})\.(\d{1,4}))\.([a-f0-9]{32})$/', $raw, $m ) || ! hash_equals( self::signature( $m[1] ), $m[6] ) ) {
			self::page( __( 'This link is not valid', 'beacon-campaign-sender' ), __( 'Please use the link in the email exactly as it was sent to you.', 'beacon-campaign-sender' ), '', 400 );
		}

		$contact_id = (int) $m[3];
		$mailing_id = (int) $m[4];

		if ( 'r' === $m[2] ) {
			self::handle_return( $contact_id, $mailing_id );
		}

		if ( 'o' === $m[2] ) {
			Bcsend_Mailings::record( $mailing_id, $contact_id, 'opened' );
			header( 'Content-Type: image/gif' );
			echo base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A fixed one-pixel image.
			exit;
		}

		if ( 'c' === $m[2] ) {
			Bcsend_Mailings::record( $mailing_id, $contact_id, 'clicked' );
			$mailing = Bcsend_Mailings::get( $mailing_id );
			$links   = $mailing ? (array) json_decode( (string) $mailing['links_json'], true ) : array();
			$url     = isset( $links[ (int) $m[5] ] ) ? $links[ (int) $m[5] ] : home_url( '/' );
			wp_redirect( esc_url_raw( $url ), 302, 'Beacon' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The address comes from the newsletter itself, never from the visitor.
			exit;
		}

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			// Security scanners open every link in an email, so opening it must not unsubscribe anyone.
			$form = '<form method="post"><button type="submit">' . esc_html__( 'Unsubscribe', 'beacon-campaign-sender' ) . '</button></form>';
			self::page( __( 'Unsubscribe from our newsletter?', 'beacon-campaign-sender' ), self::other_mail(), $form );
		}

		$email = Bcsend_Mailings::address_of( $mailing_id, $contact_id );
		if ( '' === $email ) {
			self::page( __( 'You are not on our list', 'beacon-campaign-sender' ), __( 'We no longer have the address this email was sent to, so you will not get our newsletter there.', 'beacon-campaign-sender' ), '' );
		}
		Bcsend_Contacts::block( $email, 'user_unsubscribed' );
		Bcsend_Mailings::record( $mailing_id, $contact_id, 'unsubscribed' );
		self::page( __( 'You are unsubscribed', 'beacon-campaign-sender' ), __( 'We will not send you our newsletter any more.', 'beacon-campaign-sender' ) . ' ' . self::other_mail(), self::return_form( $email ) );
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * What people still get after unsubscribing.
	 *
	 * @return string
	 */
	private static function other_mail() {
		return class_exists( 'WooCommerce' )
			? __( 'You will still get emails about your orders and your account.', 'beacon-campaign-sender' )
			: __( 'You may still get emails about your account.', 'beacon-campaign-sender' );
	}

	/**
	 * Button for someone who changes their mind right after unsubscribing.
	 *
	 * @param string $email Address.
	 * @return string Safe HTML.
	 */
	private static function return_form( $email ) {
		$contact = Bcsend_Contacts::find( $email );
		if ( ! $contact || 'may_return' !== Bcsend_Contacts::return_state( $email ) ) {
			return '';
		}

		return '<form method="post" action="' . esc_url( self::url( 'r', $contact['id'], time() ) ) . '"><p>' . esc_html__( 'Changed your mind?', 'beacon-campaign-sender' ) . '</p><button type="submit">' . esc_html__( 'Sign up again', 'beacon-campaign-sender' ) . '</button></form>';
	}

	/**
	 * Someone who is blocked wants the newsletter.
	 *
	 * @param int $contact_id Contact ID.
	 * @param int $made_at    When the link was made.
	 * @return void
	 */
	private static function handle_return( $contact_id, $made_at ) {
		if ( time() - $made_at > self::RETURN_TIME ) {
			self::page( __( 'This link is too old', 'beacon-campaign-sender' ), __( 'Please sign up again on our website and we will send you a new one.', 'beacon-campaign-sender' ), '', 410 );
		}

		$contact = Bcsend_Contacts::find_by_id( $contact_id );
		$state   = $contact ? Bcsend_Contacts::return_state( $contact['email'] ) : 'blocked';
		if ( 'blocked' === $state ) {
			self::page( __( 'We cannot sign you up', 'beacon-campaign-sender' ), __( 'We cannot send our newsletter to this address. Please use another address, or write to us.', 'beacon-campaign-sender' ) );
		}

		// Security scanners open every link in an email, so only the button counts.
		if ( 'may_return' === $state && ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) ) {
			$form = '<form method="post"><button type="submit">' . esc_html__( 'Yes, sign me up', 'beacon-campaign-sender' ) . '</button></form>';
			self::page( __( 'Get our newsletter?', 'beacon-campaign-sender' ), __( 'Press the button and you will get our next newsletter.', 'beacon-campaign-sender' ), $form );
		}

		if ( 'may_return' === $state ) {
			Bcsend_Contacts::unblock( $contact['email'] );
			Bcsend_Logger::log( 'subscriber_ingest', 'A blocked contact confirmed by email that they want the newsletter', array( 'contact_id' => (int) $contact_id ) );
		}
		self::page( __( 'You are subscribed', 'beacon-campaign-sender' ), __( 'Welcome! You will get our next newsletter. You can unsubscribe at any time.', 'beacon-campaign-sender' ) );
	}

	/**
	 * Ask someone who is blocked to confirm that they want the newsletter.
	 *
	 * Anyone can type any address into a form, so the owner of the mailbox decides.
	 *
	 * @param string $email Address.
	 * @return void
	 */
	public static function ask_to_return( $email ) {
		$contact = Bcsend_Contacts::find( $email );
		$key     = 'bcsend_return_' . md5( strtolower( $email ) );
		if ( ! $contact || get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, HOUR_IN_SECONDS );

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		wp_mail(
			$contact['email'],
			/* translators: %s: site name */
			sprintf( __( 'Please confirm your %s newsletter sign-up', 'beacon-campaign-sender' ), $site ),
			sprintf(
				/* translators: 1: site name, 2: link */
				__( "Someone, hopefully you, asked to get the %1\$s newsletter at this address.\n\nIf it was you, open this link within 7 days and press the button:\n%2\$s\n\nIf it was not you, do nothing and you will not get the newsletter.", 'beacon-campaign-sender' ),
				$site,
				self::url( 'r', $contact['id'], time() )
			)
		);
	}

	/**
	 * Show a small page and stop.
	 *
	 * @param string $title  Title.
	 * @param string $text   Text.
	 * @param string $form   Safe HTML of a form.
	 * @param int    $status HTTP status.
	 * @return void
	 */
	private static function page( $title, $text, $form = '', $status = 200 ) {
		status_header( $status );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $title . ' - ' . get_bloginfo( 'name' ) ); ?></title>
<style>
body{margin:0;background:#f6f6f4;color:#222;font:18px/1.6 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:520px;margin:12vh auto;padding:40px 28px;background:#fff;border-radius:12px;text-align:center}
h1{font-size:26px;line-height:1.3;margin:0 0 12px}
button{font:inherit;font-weight:600;padding:12px 32px;border:0;border-radius:8px;background:#222;color:#fff;cursor:pointer}
button:focus-visible,a:focus-visible{outline:3px solid #4a90d9;outline-offset:2px}
a{color:#222}
</style>
</head>
<body>
<main>
<h1><?php echo esc_html( $title ); ?></h1>
<p><?php echo esc_html( $text ); ?></p>
		<?php echo $form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built above from escaped parts. ?>
<p><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a></p>
</main>
</body>
</html>
		<?php
		exit;
	}
}

<?php
/**
 * Merge tags for Beacon Campaign Sender.
 *
 * Beacon's own tags: {{first_name}}, {{last_name}}, {{email}},
 * {{unsubscribe_url}}, {{mailing_address}}, {{site_name}}, each with an
 * optional fallback: {{first_name|there}}.
 *
 * On Brevo sites the tags are translated to Brevo's syntax before the
 * campaign is created; on sites where Beacon sends itself they are rendered
 * per recipient.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Merge_Tags
 *
 * @since 1.2.0
 */
class Bcsend_Merge_Tags {

	/**
	 * Pattern matching one Beacon merge tag with optional fallback.
	 *
	 * Group 1 = tag name, group 2 = fallback (may be absent).
	 *
	 * @var string
	 */
	const PATTERN = '/\{\{\s*(first_name|last_name|email|unsubscribe_url|mailing_address|site_name)\s*(?:\|\s*([^}]*?)\s*)?\}\}/i';

	/**
	 * Brevo contact attributes for personal tags.
	 *
	 * @var array<string, string>
	 */
	private static $brevo_attributes = array(
		'first_name' => 'FIRSTNAME',
		'last_name'  => 'LASTNAME',
		'email'      => 'EMAIL',
	);

	/**
	 * Translate Beacon merge tags to Brevo's template syntax.
	 *
	 * @param string $html Campaign HTML.
	 * @return string
	 */
	public static function to_brevo( $html ) {
		return (string) preg_replace_callback(
			self::PATTERN,
			static function ( $m ) {
				$tag      = strtolower( $m[1] );
				$fallback = isset( $m[2] ) ? $m[2] : '';

				switch ( $tag ) {
					case 'unsubscribe_url':
						return Bcsend_Compliance::BREVO_UNSUBSCRIBE_TAG;
					case 'site_name':
						return esc_html( get_bloginfo( 'name' ) );
					case 'mailing_address':
						return Bcsend_Compliance::address_html();
				}

				$expression = 'contact.' . self::$brevo_attributes[ $tag ];
				if ( '' !== $fallback ) {
					$expression .= ' | default : "' . str_replace( '"', '', $fallback ) . '"';
				}

				return '{{ ' . $expression . ' }}';
			},
			(string) $html
		);
	}

	/**
	 * Render merge tags for one recipient.
	 *
	 * Values are HTML-escaped unless $plain is true (subject lines, text).
	 *
	 * @param string $content Content with merge tags.
	 * @param array  $vars    first_name, last_name, email, unsubscribe_url.
	 * @param bool   $plain   Plain-text context (no escaping, address kept on lines).
	 * @return string
	 */
	public static function render( $content, $vars, $plain = false ) {
		return (string) preg_replace_callback(
			self::PATTERN,
			static function ( $m ) use ( $vars, $plain ) {
				$tag      = strtolower( $m[1] );
				$fallback = isset( $m[2] ) ? $m[2] : '';

				if ( 'mailing_address' === $tag ) {
					return $plain ? Bcsend_Compliance::get_mailing_address() : Bcsend_Compliance::address_html();
				}

				if ( 'site_name' === $tag ) {
					$value = get_bloginfo( 'name' );
				} elseif ( 'unsubscribe_url' === $tag ) {
					$value = isset( $vars['unsubscribe_url'] ) ? (string) $vars['unsubscribe_url'] : '';
					return $plain ? $value : esc_url( $value );
				} else {
					$value = isset( $vars[ $tag ] ) ? trim( (string) $vars[ $tag ] ) : '';
				}

				if ( '' === $value ) {
					$value = $fallback;
				}

				return $plain ? $value : esc_html( $value );
			},
			(string) $content
		);
	}
}

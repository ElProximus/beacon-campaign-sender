<?php
/**
 * Campaign compliance helpers for Beacon Campaign Sender.
 *
 * Mailing address (anti-spam laws require a postal address in every
 * commercial email), the standard footer, legacy template placeholders and
 * the pre-send link check.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Compliance
 *
 * @since 1.2.0
 */
class Bcsend_Compliance {

	/**
	 * Merge tag that renders the mailing address.
	 *
	 * @var string
	 */
	const ADDRESS_TAG = '{{mailing_address}}';

	/**
	 * Brevo's unsubscribe merge tag.
	 *
	 * @var string
	 */
	const BREVO_UNSUBSCRIBE_TAG = '{{ unsubscribe }}';

	/**
	 * Marker placed around the footer Beacon adds, so it is never added twice.
	 *
	 * @var string
	 */
	const FOOTER_MARKER = 'bcsend-footer';

	/**
	 * The saved mailing address (plain text, may contain line breaks).
	 *
	 * @return string
	 */
	public static function get_mailing_address() {
		$settings = get_option( 'bcsend_settings', array() );
		$address  = isset( $settings['mailing_address'] ) ? trim( (string) $settings['mailing_address'] ) : '';

		/**
		 * Filters the postal mailing address printed in campaign footers.
		 *
		 * @param string $address Address from Settings.
		 */
		return trim( (string) apply_filters( 'bcsend_mailing_address', $address ) );
	}

	/**
	 * Whether a mailing address is configured.
	 *
	 * @return bool
	 */
	public static function has_mailing_address() {
		return '' !== self::get_mailing_address();
	}

	/**
	 * Error returned when a campaign cannot go out without an address.
	 *
	 * @return WP_Error
	 */
	public static function missing_address_error() {
		return new WP_Error(
			'bcsend_missing_mailing_address',
			__( 'Add your mailing address in Settings > Sending before sending campaigns. Anti-spam laws require a postal address in every marketing email.', 'beacon-campaign-sender' )
		);
	}

	/**
	 * The mailing address as safe inline HTML (line breaks become <br>).
	 *
	 * @return string
	 */
	public static function address_html() {
		$lines = preg_split( '/\r\n|\r|\n/', self::get_mailing_address() );
		$lines = array_filter( array_map( 'trim', (array) $lines ), 'strlen' );

		return implode( '<br>', array_map( 'esc_html', $lines ) );
	}

	/**
	 * Whether the HTML already shows the address (typed into the template).
	 *
	 * Every non-empty line of the configured address must appear in the
	 * visible text, ignoring case, punctuation and whitespace differences.
	 * A business name alone is not enough: when any line is missing, the
	 * full address footer is added. Showing it twice is harmless; leaving
	 * it out is not.
	 *
	 * @param string $html Email HTML.
	 * @return bool
	 */
	public static function html_contains_address( $html ) {
		$lines = preg_split( '/\r\n|\r|\n/', self::get_mailing_address() );
		$lines = array_filter( array_map( array( __CLASS__, 'normalize_text' ), (array) $lines ), 'strlen' );
		if ( empty( $lines ) ) {
			return false;
		}

		// A space before every tag keeps "Name<br>123 Main St" as two words.
		$text = ' ' . self::normalize_text( wp_strip_all_tags( str_replace( '<', ' <', (string) $html ) ) ) . ' ';
		foreach ( $lines as $line ) {
			if ( false === strpos( $text, ' ' . $line . ' ' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Lower-case text reduced to letters and digits separated by single
	 * spaces, for loose comparisons.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize_text( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $text ), 'UTF-8' ) : strtolower( trim( (string) $text ) );
	}

	/**
	 * Fill the placeholders used by the bundled default template.
	 *
	 * {{COMPANY_NAME}}, {{COMPANY_ADDRESS}}, {{UNSUBSCRIBE_URL}} and
	 * {{PREFERENCES_URL}} predate Beacon's merge tags; any campaign built from
	 * that template gets them filled here so none reach a recipient raw.
	 *
	 * @param string $html            Email HTML.
	 * @param string $unsubscribe_url URL (or provider merge tag) for unsubscribe links.
	 * @return string
	 */
	public static function fill_legacy_placeholders( $html, $unsubscribe_url ) {
		$settings     = get_option( 'bcsend_settings', array() );
		$company_name = ! empty( $settings['campaign_from_name'] ) ? $settings['campaign_from_name'] : '';
		if ( '' === $company_name && ! empty( $settings['brevo_sender_name'] ) ) {
			$company_name = $settings['brevo_sender_name'];
		}
		if ( '' === $company_name ) {
			$company_name = get_bloginfo( 'name' );
		}

		return str_replace(
			array( '{{COMPANY_NAME}}', '{{COMPANY_ADDRESS}}', '{{UNSUBSCRIBE_URL}}', '{{PREFERENCES_URL}}' ),
			array( esc_html( $company_name ), self::address_html(), $unsubscribe_url, $unsubscribe_url ),
			$html
		);
	}

	/**
	 * Prepare campaign HTML for a Brevo campaign.
	 *
	 * Fills legacy placeholders and {{mailing_address}}, then appends one
	 * footer carrying whatever is still missing: the postal address and/or
	 * Brevo's unsubscribe link.
	 *
	 * @param string $html Campaign HTML.
	 * @return string
	 */
	public static function prepare_brevo_html( $html ) {
		$html = Bcsend_Merge_Tags::to_brevo( (string) $html );
		$html = self::fill_legacy_placeholders( $html, self::BREVO_UNSUBSCRIBE_TAG );

		return self::apply_footer( $html, self::BREVO_UNSUBSCRIBE_TAG );
	}

	/**
	 * Replace {{mailing_address}} and add the footer parts still missing.
	 *
	 * @param string $html            Email HTML.
	 * @param string $unsubscribe_url Unsubscribe URL or provider merge tag.
	 * @return string
	 */
	public static function apply_footer( $html, $unsubscribe_url ) {
		$html = (string) preg_replace( '/\{\{\s*mailing_address\s*\}\}/i', self::ADDRESS_TAG, (string) $html );
		// Accept the unsubscribe tag written with or without spaces.
		if ( preg_match( '/^\{\{\s*(\w+)\s*\}\}$/', (string) $unsubscribe_url, $tag ) ) {
			$html = (string) preg_replace( '/\{\{\s*' . preg_quote( $tag[1], '/' ) . '\s*\}\}/i', $unsubscribe_url, $html );
		}
		$has_address   = false !== strpos( $html, self::ADDRESS_TAG ) || self::html_contains_address( $html );
		$html          = str_replace( self::ADDRESS_TAG, self::address_html(), $html );
		$needs_unsub   = false === strpos( $html, $unsubscribe_url );
		$needs_address = ! $has_address && self::has_mailing_address();

		if ( ! $needs_unsub && ! $needs_address ) {
			return $html;
		}

		$parts = array();
		if ( $needs_address ) {
			$parts[] = self::address_html();
		}
		if ( $needs_unsub ) {
			$parts[] = '<a href="' . esc_attr( $unsubscribe_url ) . '" style="color:#999;">' . esc_html__( 'Unsubscribe', 'beacon-campaign-sender' ) . '</a>';
		}

		$footer = '<p class="' . self::FOOTER_MARKER . '" style="text-align:center;font-size:12px;line-height:1.6;color:#999;margin-top:30px;">'
			. implode( '<br><br>', $parts )
			. '</p>';

		if ( false !== stripos( $html, '</body>' ) ) {
			return preg_replace( '/<\/body>/i', $footer . '</body>', $html, 1 );
		}

		return $html . $footer;
	}

	/**
	 * Merge tags Beacon understands (braces stripped, lower-case).
	 *
	 * @return string[]
	 */
	public static function known_merge_tags() {
		$tags = array( 'first_name', 'last_name', 'email', 'unsubscribe_url', 'mailing_address', 'site_name', 'unsubscribe' );

		/**
		 * Filters the merge tags the pre-send check accepts.
		 *
		 * @param string[] $tags Tag names without braces or fallbacks.
		 */
		return (array) apply_filters( 'bcsend_known_merge_tags', $tags );
	}

	/**
	 * Pre-send check of campaign HTML.
	 *
	 * Returns problems that block sending ('errors') and problems worth a
	 * second look ('warnings'). Warnings never block.
	 *
	 * @param string $html Campaign HTML.
	 * @return array{errors: string[], warnings: string[]}
	 */
	public static function check_campaign_html( $html ) {
		$errors   = array();
		$warnings = array();

		if ( ! self::has_mailing_address() ) {
			$errors[] = self::missing_address_error()->get_error_message();
		}

		$links = self::extract_links( (string) $html );
		$dead  = array();
		$unsub = array();

		foreach ( $links as $link ) {
			$href = trim( $link['href'] );
			$text = '' !== $link['text'] ? $link['text'] : __( '(image or empty link)', 'beacon-campaign-sender' );

			if ( null === $link['href_raw'] || '' === $href || '#' === $href ) {
				$dead[] = $text;
			} elseif ( 0 === stripos( $href, 'javascript:' ) ) {
				$dead[] = $text;
			}

			if ( false !== stripos( $link['text'], 'unsubscribe' ) ) {
				$unsub[] = $link;
			}
		}

		foreach ( array_unique( $dead ) as $text ) {
			$warnings[] = sprintf(
				/* translators: %s: visible link text */
				__( 'The link "%s" does not go anywhere (its address is empty, "#" or a script). Fix or remove it before sending.', 'beacon-campaign-sender' ),
				wp_trim_words( $text, 12 )
			);
		}

		if ( count( $unsub ) > 1 ) {
			$warnings[] = __( 'This email has more than one unsubscribe link. Beacon adds a working one automatically, so remove any extra or placeholder unsubscribe lines.', 'beacon-campaign-sender' );
		}

		if ( preg_match_all( '/\{\{\s*([^}|]+?)\s*(?:\|[^}]*)?\}\}/', (string) $html, $matches ) ) {
			$known   = self::known_merge_tags();
			$legacy  = array( 'COMPANY_NAME', 'COMPANY_ADDRESS', 'UNSUBSCRIBE_URL', 'PREFERENCES_URL' );
			$unknown = array();
			foreach ( $matches[1] as $tag ) {
				$tag = trim( $tag );
				if ( in_array( $tag, $legacy, true ) || in_array( strtolower( $tag ), $known, true ) || 0 === strpos( $tag, 'contact.' ) || 0 === strpos( $tag, 'params.' ) ) {
					continue;
				}
				$unknown[ $tag ] = true;
			}
			if ( ! empty( $unknown ) ) {
				$warnings[] = sprintf(
					/* translators: %s: comma-separated placeholder names */
					__( 'These placeholders will not be filled in and would reach readers as-is: %s', 'beacon-campaign-sender' ),
					implode( ', ', array_map( static fn( $t ) => '{{' . $t . '}}', array_keys( $unknown ) ) )
				);
			}
		}

		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
		);
	}

	/**
	 * Extract anchors from HTML.
	 *
	 * @param string $html HTML.
	 * @return array<int, array{href: string, href_raw: string|null, text: string}>
	 */
	public static function extract_links( $html ) {
		$links = array();
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return $links;
		}

		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		foreach ( $doc->getElementsByTagName( 'a' ) as $anchor ) {
			$has_href = $anchor->hasAttribute( 'href' );
			// Named anchors (<a name="top">) are not links.
			if ( ! $has_href && $anchor->hasAttribute( 'name' ) ) {
				continue;
			}
			$links[] = array(
				'href'     => $has_href ? (string) $anchor->getAttribute( 'href' ) : '',
				'href_raw' => $has_href ? (string) $anchor->getAttribute( 'href' ) : null,
				'text'     => trim( preg_replace( '/\s+/u', ' ', (string) $anchor->textContent ) ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			);
		}

		return $links;
	}
}

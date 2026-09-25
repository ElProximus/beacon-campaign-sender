<?php
/**
 * Email authentication (SPF / DKIM / DMARC) check for Beacon Campaign Sender.
 *
 * Looks up the From domain's DNS records and reports, in plain English,
 * what is present and what the site owner should add. Read-only: Beacon
 * never changes DNS.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Email_Auth_Check
 *
 * @since 1.2.0
 */
class Bcsend_Email_Auth_Check {

	/**
	 * Transient prefix for cached results.
	 *
	 * @var string
	 */
	const CACHE_PREFIX = 'bcsend_authchk_';

	/**
	 * Cache lifetime.
	 *
	 * @var int
	 */
	const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Seconds all lookups of one check may take before the rest are skipped.
	 *
	 * @var int
	 */
	const TIME_BUDGET = 5;

	/**
	 * When the current run started (microtime), for the time budget.
	 *
	 * @var float
	 */
	private static $run_started = 0.0;

	/**
	 * Whether the current run ran out of time.
	 *
	 * @var bool
	 */
	private static $timed_out = false;

	/**
	 * Check a domain, using the one-hour cache unless forced.
	 *
	 * @param string $domain   Domain of the From address.
	 * @param string $provider Sending provider slug ('brevo', 'ses', ...).
	 * @param bool   $force    Skip the cache.
	 * @param array  $context  Provider details, e.g. array( 'dkim_tokens' => array(...) ) for SES.
	 * @return array Result (see run()).
	 */
	public static function check( $domain, $provider = 'brevo', $force = false, $context = array() ) {
		$domain = strtolower( trim( (string) $domain ) );
		$key    = self::CACHE_PREFIX . md5( $domain . '|' . $provider . '|' . wp_json_encode( $context ) );

		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$result = self::run( $domain, $provider, $context );

		// A timed-out check says nothing about the records; do not keep it.
		if ( empty( $result['timed_out'] ) ) {
			set_transient( $key, $result, self::CACHE_TTL );
		}

		return $result;
	}

	/**
	 * Domain part of an email address.
	 *
	 * @param string $email Email address.
	 * @return string Empty when invalid.
	 */
	public static function domain_of( $email ) {
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return '';
		}

		return (string) substr( strrchr( $email, '@' ), 1 );
	}

	/**
	 * Run the lookups.
	 *
	 * @param string $domain   Domain.
	 * @param string $provider Provider slug.
	 * @param array  $context  Provider details.
	 * @return array{domain: string, provider: string, available: bool, checked_at: int, spf: array, dkim: array, dmarc: array}
	 */
	public static function run( $domain, $provider, $context = array() ) {
		$result = array(
			'domain'     => $domain,
			'provider'   => $provider,
			'available'  => function_exists( 'dns_get_record' ),
			'checked_at' => time(),
			'spf'        => array(),
			'dkim'       => array(),
			'dmarc'      => array(),
		);

		if ( '' === $domain || ! $result['available'] ) {
			$message = '' === $domain
				? __( 'Enter a From email address first.', 'beacon-campaign-sender' )
				: __( 'This server cannot look up DNS records, so Beacon cannot check them. Use your email provider\'s dashboard instead.', 'beacon-campaign-sender' );
			foreach ( array( 'spf', 'dkim', 'dmarc' ) as $part ) {
				$result[ $part ] = self::item( 'unknown', $message );
			}
			return $result;
		}

		self::$run_started = microtime( true );
		self::$timed_out   = false;

		$result['spf']   = self::check_spf( $domain, $provider );
		$result['dkim']  = self::check_dkim( $domain, $provider, $context );
		$result['dmarc'] = self::check_dmarc( $domain );

		// A slow DNS resolver answers nothing within the budget; report that
		// honestly instead of claiming records are missing.
		$result['timed_out'] = self::$timed_out;
		if ( self::$timed_out ) {
			foreach ( array( 'spf', 'dkim', 'dmarc' ) as $part ) {
				if ( 'ok' !== $result[ $part ]['status'] ) {
					$result[ $part ] = self::item( 'unknown', __( 'DNS lookups timed out on this server. Try Re-check later.', 'beacon-campaign-sender' ) );
				}
			}
		}

		return $result;
	}

	/**
	 * Build a result item.
	 *
	 * @param string $status  ok | warning | missing | unknown.
	 * @param string $message Plain-English explanation / fix.
	 * @param string $found   Record found, if any.
	 * @return array
	 */
	private static function item( $status, $message, $found = '' ) {
		return array(
			'status'  => $status,
			'message' => $message,
			'found'   => $found,
		);
	}

	/**
	 * SPF check.
	 *
	 * @param string $domain   Domain.
	 * @param string $provider Provider.
	 * @return array
	 */
	private static function check_spf( $domain, $provider ) {
		$spf = array();
		foreach ( self::txt_records( $domain ) as $txt ) {
			if ( 0 === stripos( $txt, 'v=spf1' ) ) {
				$spf[] = $txt;
			}
		}

		if ( empty( $spf ) ) {
			if ( 'ses' === $provider ) {
				// Amazon SES passes SPF on its own bounce domain; with DKIM
				// aligned, DMARC passes without an SPF record here.
				return self::item( 'warning', __( 'No SPF record found. Amazon SES still passes DMARC through DKIM, but adding an SPF record (and a custom MAIL FROM domain in SES) is recommended.', 'beacon-campaign-sender' ) );
			}
			return self::item(
				'missing',
				sprintf(
					/* translators: 1: domain, 2: example SPF record */
					__( 'No SPF record found on %1$s. Add a TXT record such as: %2$s', 'beacon-campaign-sender' ),
					$domain,
					self::expected_spf_example( $provider )
				)
			);
		}

		if ( count( $spf ) > 1 ) {
			return self::item( 'warning', __( 'More than one SPF record found. Mail servers treat this as an error; merge them into a single record.', 'beacon-campaign-sender' ), implode( ' | ', $spf ) );
		}

		$include = self::expected_spf_include( $provider );
		if ( '' !== $include && false === stripos( $spf[0], $include ) ) {
			return self::item(
				'warning',
				sprintf(
					/* translators: %s: SPF include mechanism */
					__( 'SPF record found, but %s is missing from it. Add it before the final ~all or -all.', 'beacon-campaign-sender' ),
					'include:' . $include
				),
				$spf[0]
			);
		}

		return self::item( 'ok', __( 'SPF record found.', 'beacon-campaign-sender' ), $spf[0] );
	}

	/**
	 * SPF include expected for a provider.
	 *
	 * @param string $provider Provider.
	 * @return string
	 */
	private static function expected_spf_include( $provider ) {
		$includes = array(
			'brevo' => 'spf.brevo.com',
		);

		/**
		 * Filters the SPF include each provider expects on the From domain.
		 *
		 * @param array $includes Provider slug => include host.
		 */
		$includes = (array) apply_filters( 'bcsend_spf_includes', $includes );

		return isset( $includes[ $provider ] ) ? (string) $includes[ $provider ] : '';
	}

	/**
	 * Example SPF record for the fix text.
	 *
	 * @param string $provider Provider.
	 * @return string
	 */
	private static function expected_spf_example( $provider ) {
		$include = self::expected_spf_include( $provider );

		return '' !== $include ? 'v=spf1 include:' . $include . ' ~all' : 'v=spf1 ~all';
	}

	/**
	 * DKIM check.
	 *
	 * @param string $domain   Domain.
	 * @param string $provider Provider.
	 * @param array  $context  Provider details (SES DKIM tokens).
	 * @return array
	 */
	private static function check_dkim( $domain, $provider, $context ) {
		$selectors = array();
		if ( 'brevo' === $provider ) {
			$selectors = array( 'brevo1', 'brevo2', 'mail' );
		} elseif ( 'ses' === $provider && ! empty( $context['dkim_tokens'] ) ) {
			$selectors = array_map( 'strval', (array) $context['dkim_tokens'] );
		}

		/**
		 * Filters the DKIM selectors checked for a provider.
		 *
		 * @param string[] $selectors Selectors (the part before ._domainkey).
		 * @param string   $provider  Provider slug.
		 * @param string   $domain    Domain being checked.
		 */
		$selectors = array_filter( array_map( 'sanitize_text_field', (array) apply_filters( 'bcsend_dkim_selectors', $selectors, $provider, $domain ) ) );

		if ( empty( $selectors ) ) {
			return self::item( 'unknown', __( 'Beacon does not know which DKIM selector this provider uses yet. Check DKIM in your provider\'s dashboard.', 'beacon-campaign-sender' ) );
		}

		$found   = array();
		$missing = array();
		foreach ( $selectors as $selector ) {
			$host = $selector . '._domainkey.' . $domain;
			if ( self::host_has_record( $host ) ) {
				$found[] = $host;
			} else {
				$missing[] = $host;
			}
		}

		if ( 'ses' === $provider ) {
			// SES publishes three CNAMEs and needs all of them.
			if ( empty( $missing ) ) {
				return self::item( 'ok', __( 'All DKIM records for Amazon SES found.', 'beacon-campaign-sender' ), implode( ', ', $found ) );
			}
			return self::item(
				'missing',
				sprintf(
					/* translators: %s: DNS host names */
					__( 'Missing DKIM CNAME records: %s. Copy them from the SES console (Verified identities > your domain > DKIM).', 'beacon-campaign-sender' ),
					implode( ', ', $missing )
				),
				implode( ', ', $found )
			);
		}

		if ( ! empty( $found ) ) {
			return self::item( 'ok', __( 'DKIM record found.', 'beacon-campaign-sender' ), implode( ', ', $found ) );
		}

		return self::item(
			'missing',
			sprintf(
				/* translators: %s: domain */
				__( 'No DKIM record found for %s. In your email provider, authenticate the domain and add the DKIM records it gives you.', 'beacon-campaign-sender' ),
				$domain
			)
		);
	}

	/**
	 * DMARC check (falls back to the parent domain for subdomains).
	 *
	 * @param string $domain Domain.
	 * @return array
	 */
	private static function check_dmarc( $domain ) {
		$candidates = array( $domain );
		$labels     = explode( '.', $domain );
		$depth      = count( $labels );
		while ( $depth > 2 ) {
			array_shift( $labels );
			--$depth;
			$candidates[] = implode( '.', $labels );
		}

		foreach ( $candidates as $candidate ) {
			foreach ( self::txt_records( '_dmarc.' . $candidate ) as $txt ) {
				if ( 0 !== stripos( $txt, 'v=DMARC1' ) ) {
					continue;
				}
				$policy = preg_match( '/\bp\s*=\s*(none|quarantine|reject)/i', $txt, $m ) ? strtolower( $m[1] ) : '';
				if ( 'none' === $policy ) {
					return self::item( 'ok', __( 'DMARC record found (policy "none": monitoring only). That meets Gmail and Yahoo\'s requirement; tighten to quarantine later once reports look clean.', 'beacon-campaign-sender' ), $txt );
				}
				if ( '' === $policy ) {
					return self::item( 'warning', __( 'DMARC record found but it has no valid p= policy.', 'beacon-campaign-sender' ), $txt );
				}
				return self::item( 'ok', __( 'DMARC record found.', 'beacon-campaign-sender' ), $txt );
			}
		}

		return self::item(
			'missing',
			sprintf(
				/* translators: 1: DNS host, 2: example record */
				__( 'No DMARC record found. Gmail and Yahoo require one for bulk senders. Add a TXT record at %1$s such as: %2$s', 'beacon-campaign-sender' ),
				'_dmarc.' . $domain,
				'v=DMARC1; p=none;'
			)
		);
	}

	/**
	 * TXT records at a host (joined strings), empty on failure.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	private static function txt_records( $host ) {
		$records = self::lookup( $host, DNS_TXT );
		$out     = array();
		foreach ( $records as $record ) {
			if ( isset( $record['entries'] ) && is_array( $record['entries'] ) ) {
				$out[] = implode( '', $record['entries'] );
			} elseif ( isset( $record['txt'] ) ) {
				$out[] = (string) $record['txt'];
			}
		}
		return $out;
	}

	/**
	 * Whether a host has a TXT or CNAME record.
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	private static function host_has_record( $host ) {
		return ! empty( self::lookup( $host, DNS_CNAME ) ) || ! empty( self::lookup( $host, DNS_TXT ) );
	}

	/**
	 * Wrapper around dns_get_record() that never raises PHP warnings.
	 *
	 * @param string $host Host name.
	 * @param int    $type DNS_* constant.
	 * @return array
	 */
	private static function lookup( $host, $type ) {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return array();
		}

		/**
		 * Short-circuits DNS lookups (used by tests).
		 *
		 * @param array|null $records Records, or null to query DNS.
		 * @param string     $host    Host name.
		 * @param int        $type    DNS_* constant.
		 */
		$pre = apply_filters( 'bcsend_pre_dns_lookup', null, $host, $type );
		if ( is_array( $pre ) ) {
			return $pre;
		}

		if ( self::$run_started > 0 && ( microtime( true ) - self::$run_started ) > self::TIME_BUDGET ) {
			self::$timed_out = true;
			return array();
		}

		// dns_get_record() emits a warning on SERVFAIL/NXDOMAIN; a missing
		// record is a normal answer here.
		set_error_handler( '__return_true' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		try {
			$records = dns_get_record( $host, $type );
		} catch ( Throwable $e ) {
			$records = array();
		}
		restore_error_handler();

		return is_array( $records ) ? $records : array();
	}
}

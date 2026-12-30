<?php
/**
 * Copies contacts, lists, blocks and old reports from Brevo to this site.
 *
 * Reads from Brevo only; nothing there is changed. Running it again is safe:
 * it adds what is new, never lifts a block made here, and does not undo what
 * was changed here since. That also makes it the way to fetch people who
 * unsubscribed through an old Brevo email.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Brevo_Import
 */
class Bcsend_Brevo_Import {

	/**
	 * Steps, in order.
	 */
	const STEPS = array( 'lists', 'blocked', 'contacts', 'reports' );

	/**
	 * Do one page of one step.
	 *
	 * @param string $step   Step.
	 * @param int    $offset Offset within the step.
	 * @return array|WP_Error step, offset (of what comes next), done, count.
	 */
	public static function run( $step, $offset = 0 ) {
		$brevo = new Bcsend_Brevo_API();
		if ( ! $brevo->is_configured() ) {
			return new WP_Error( 'not_configured', __( 'Enter your Brevo API key first, so Beacon can read your contacts there.', 'beacon-campaign-sender' ) );
		}
		if ( ! in_array( $step, self::STEPS, true ) ) {
			$step = self::STEPS[0];
		}

		$offset = max( 0, (int) $offset );
		$count  = self::$step( $brevo, $offset );
		if ( is_wp_error( $count ) ) {
			return $count;
		}

		$sizes = array(
			'lists'    => 50,
			'blocked'  => 100,
			'contacts' => 250,
			'reports'  => 10,
		);
		if ( $count >= $sizes[ $step ] ) {
			return array(
				'step'   => $step,
				'offset' => $offset + $sizes[ $step ],
				'done'   => false,
				'count'  => $count,
			);
		}

		if ( 'contacts' === $step ) {
			// The people are what matters before newsletters move; old reports may still follow later.
			update_option( 'bcsend_brevo_imported', time(), false );
		}

		$next = array_search( $step, self::STEPS, true ) + 1;
		if ( isset( self::STEPS[ $next ] ) ) {
			return array(
				'step'   => self::STEPS[ $next ],
				'offset' => 0,
				'done'   => false,
				'count'  => $count,
			);
		}

		return array(
			'step'   => '',
			'offset' => 0,
			'done'   => true,
			'count'  => $count,
		);
	}

	/**
	 * Lists, keeping Brevo's IDs so audiences and sign-up forms keep working.
	 *
	 * @param Bcsend_Brevo_API $brevo  Brevo.
	 * @param int              $offset Offset.
	 * @return int|WP_Error
	 */
	private static function lists( $brevo, $offset ) {
		$page = $brevo->read( 'contacts/lists?limit=50&offset=' . $offset );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$lists = isset( $page['lists'] ) ? $page['lists'] : array();
		foreach ( $lists as $list ) {
			Bcsend_Contacts::save_list( $list['name'], (int) $list['id'] );
		}

		return count( $lists );
	}

	/**
	 * Dead addresses and spam reports: these get no email at all.
	 *
	 * @param Bcsend_Brevo_API $brevo  Brevo.
	 * @param int              $offset Offset.
	 * @return int|WP_Error
	 */
	private static function blocked( $brevo, $offset ) {
		$page = $brevo->read( 'smtp/blockedContacts?limit=100&offset=' . $offset );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$reasons = array(
			'hardBounce'           => 'hard_bounce',
			'contactFlaggedAsSpam' => 'spam_complaint',
		);
		$rows    = isset( $page['contacts'] ) ? $page['contacts'] : array();
		foreach ( $rows as $row ) {
			if ( self::allowed_here( $row['email'], isset( $row['blockedAt'] ) ? $row['blockedAt'] : '' ) ) {
				continue;
			}
			$code = isset( $row['reason']['code'] ) ? $row['reason']['code'] : '';
			if ( isset( $reasons[ $code ] ) ) {
				Bcsend_Contacts::suppress( $row['email'], $reasons[ $code ], 'From Brevo' );
			} else {
				$unsubscribed = 0 === strpos( $code, 'unsubscribed' );
				Bcsend_Contacts::block( $row['email'], $unsubscribed ? 'user_unsubscribed' : 'admin_or_import' );
			}
		}

		return count( $rows );
	}

	/**
	 * Whether a manager allowed this person again after Brevo blocked them.
	 *
	 * @param string $email      Address.
	 * @param string $blocked_at When Brevo blocked them, '' when it does not say.
	 * @return bool
	 */
	private static function allowed_here( $email, $blocked_at = '' ) {
		$contact = Bcsend_Contacts::find( $email );
		if ( ! $contact || empty( $contact['allowed_at'] ) ) {
			return false;
		}

		return ! $blocked_at || strtotime( $blocked_at ) <= strtotime( $contact['allowed_at'] . ' UTC' );
	}

	/**
	 * Contacts with their details, lists and "do not email" marks.
	 *
	 * @param Bcsend_Brevo_API $brevo  Brevo.
	 * @param int              $offset Offset.
	 * @return int|WP_Error
	 */
	private static function contacts( $brevo, $offset ) {
		global $wpdb;

		// Oldest first, so a sign-up during the import cannot push someone onto a page already read.
		$page = $brevo->read( 'contacts?sort=asc&limit=250&offset=' . $offset );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$rows = isset( $page['contacts'] ) ? $page['contacts'] : array();
		foreach ( $rows as $row ) {
			if ( empty( $row['email'] ) ) {
				continue;
			}
			$saved = Bcsend_Contacts::save( $row['email'] );
			if ( is_wp_error( $saved ) ) {
				Bcsend_Logger::log( 'import', 'A Brevo contact could not be copied: ' . $saved->get_error_message(), '', 'error' );
				continue;
			}

			$stamp = ! empty( $row['createdAt'] ) ? strtotime( $row['createdAt'] ) : false;
			$wpdb->update(
				Bcsend_Contacts::table( 'contacts' ),
				array( 'sms_blocked' => empty( $row['smsBlacklisted'] ) ? 0 : 1 ) + ( $stamp ? array( 'created_at' => gmdate( 'Y-m-d H:i:s', $stamp ) ) : array() ),
				array( 'id' => $saved['id'] )
			);

			$suppressed = Bcsend_Contacts::suppressed( array( $row['email'] ) );
			if ( ! empty( $row['emailBlacklisted'] ) || $suppressed ) {
				if ( $suppressed || ! self::allowed_here( $row['email'] ) ) {
					Bcsend_Contacts::block( $row['email'], $suppressed ? reset( $suppressed ) : 'unknown' );
				}
			}

			// Blocked first, then put on lists. Once newsletters are sent from here, this site knows better about people it already has.
			$contact = Bcsend_Contacts::find( $row['email'] );
			$bare    = $contact && ! empty( $contact['email_blocked'] ) && ! Bcsend_Contacts::attributes( $contact ) && ! array_filter( Bcsend_Contacts::list_ids_for( array( $contact['id'] ) ) ); // Made by the step before this one.
			if ( $saved['created'] || $bare || 'ses' !== bcsend_get_email_provider_slug() ) {
				$left_lists = isset( $row['listUnsubscribed'] ) ? (array) $row['listUnsubscribed'] : array();
				Bcsend_Contacts::save(
					$row['email'],
					isset( $row['attributes'] ) ? (array) $row['attributes'] : array(),
					array_diff( isset( $row['listIds'] ) ? (array) $row['listIds'] : array(), $left_lists )
				);
			}
		}

		return count( $rows );
	}

	/**
	 * Results of newsletters Brevo sent, so old reports stay after leaving Brevo.
	 *
	 * @param Bcsend_Brevo_API $brevo  Brevo.
	 * @param int              $offset Offset.
	 * @return int|WP_Error
	 */
	private static function reports( $brevo, $offset ) {
		global $wpdb;

		$page = $brevo->read( 'emailCampaigns?status=sent&excludeHtmlContent=true&sort=asc&limit=10&offset=' . $offset );
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		$rows = isset( $page['campaigns'] ) ? $page['campaigns'] : array();
		foreach ( $rows as $row ) {
			$sent = ! empty( $row['sentDate'] ) ? strtotime( $row['sentDate'] ) : false;
			$have = Bcsend_Mailings::get( (int) $row['id'] );
			if ( $have && ! empty( $have['stats_json'] ) && $sent && $sent < time() - 30 * DAY_IN_SECONDS ) {
				continue; // Copied before, and nobody opens it any more. Brevo limits how many reports can be read per hour.
			}

			$stats = $brevo->get_campaign_stats( (int) $row['id'] );
			if ( is_wp_error( $stats ) ) {
				$data = $stats->get_error_data();
				if ( is_array( $data ) && isset( $data['status_code'] ) && 429 === (int) $data['status_code'] ) {
					return new WP_Error( 'brevo_limit', __( 'All your contacts are copied. Brevo only allows so many old reports to be read per hour, so please press the button again in an hour for the rest.', 'beacon-campaign-sender' ) );
				}
				return $stats;
			}
			$sent = $sent ? gmdate( 'Y-m-d H:i:s', $sent ) : null;
			$wpdb->replace(
				Bcsend_Contacts::table( 'mailings' ),
				array(
					'id'           => (int) $row['id'],
					'name'         => substr( (string) $row['name'], 0, 255 ),
					'subject'      => isset( $row['subject'] ) ? (string) $row['subject'] : '',
					'status'       => 'sent',
					'stats_json'   => wp_json_encode( $stats ),
					'created_at'   => $sent ? $sent : Bcsend_Contacts::now(),
					'completed_at' => $sent,
				)
			);
		}

		return count( $rows );
	}
}

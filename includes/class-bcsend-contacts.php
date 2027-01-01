<?php
/**
 * Contacts, lists and the block list, stored on this site.
 *
 * Used when Beacon sends newsletters itself (Amazon SES). There are two
 * separate marks:
 *   - email_blocked on a contact: no newsletters. Receipts still go out.
 *   - a row in the suppressions table: the address is dead or its owner
 *     reported spam. Nothing is sent to it at all.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Table names are prefix + literal; IN lists use generated placeholders.

/**
 * Class Bcsend_Contacts
 */
class Bcsend_Contacts {

	/**
	 * Reason in the suppressions table that stops newsletters only. It keeps an
	 * unsubscribe when the contact itself is deleted.
	 */
	const NEWSLETTER_ONLY = 'user_unsubscribed';

	/**
	 * First ID of lists made here, far above Brevo's, so an import cannot mix them up.
	 */
	const FIRST_LIST_ID = 1000000;

	/**
	 * Full table name.
	 *
	 * @param string $name contacts, lists, list_contacts or suppressions.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;

		return $wpdb->prefix . 'bcsend_' . $name;
	}

	/**
	 * Current time as stored (UTC).
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Lower-case, valid address or ''.
	 *
	 * @param string $email Address.
	 * @return string
	 */
	public static function normalize( $email ) {
		$given = strtolower( trim( (string) $email ) );
		$email = strtolower( sanitize_email( $given ) );

		// sanitize_email() drops wrong characters, which could turn a typo into somebody else's address.
		return $email === $given && is_email( $email ) && strlen( $email ) <= 191 ? $email : '';
	}

	/**
	 * Contact row by address.
	 *
	 * @param string $email Address.
	 * @return array|null
	 */
	public static function find( $email ) {
		global $wpdb;

		$table = self::table( 'contacts' );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE email = %s", self::normalize( $email ) ), ARRAY_A );
	}

	/**
	 * Contact row by ID.
	 *
	 * @param int $id Contact ID.
	 * @return array|null
	 */
	public static function find_by_id( $id ) {
		global $wpdb;

		$table = self::table( 'contacts' );

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
	}

	/**
	 * Create a contact, or add to an existing one. Never lifts a block.
	 *
	 * @param string $email      Address.
	 * @param array  $attributes Upper-case attribute names and values.
	 * @param array  $list_ids   Lists to add the contact to.
	 * @return array|WP_Error Array with id and created.
	 */
	public static function save( $email, $attributes = array(), $list_ids = array() ) {
		global $wpdb;

		$email = self::normalize( $email );
		if ( '' === $email ) {
			return new WP_Error( 'invalid_email', __( 'A valid email address is required.', 'beacon-campaign-sender' ) );
		}

		$table = self::table( 'contacts' );
		$now   = self::now();

		// INSERT IGNORE: two sign-ups at the same moment must not fail or make two rows.
		$created = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (email, attributes_json, created_at, modified_at) VALUES (%s, %s, %s, %s)",
				$email,
				'{}',
				$now,
				$now
			)
		);

		if ( 1 === (int) $created ) {
			// Deleted earlier, but the wish not to get newsletters was kept.
			$stops  = self::table( 'suppressions' );
			$reason = $wpdb->get_var( $wpdb->prepare( "SELECT reason FROM {$stops} WHERE email = %s", $email ) );
			if ( $reason ) {
				self::block( $email, $reason );
			}
		}

		$contact = self::find( $email );
		if ( ! $contact ) {
			return new WP_Error( 'bcsend_storage_failed', __( 'The contact could not be saved.', 'beacon-campaign-sender' ) );
		}

		if ( ! empty( $attributes ) ) {
			$merged = array_merge( self::attributes( $contact ), self::clean_attributes( $attributes ) );
			$wpdb->update(
				$table,
				array(
					// Readable letters, so a search finds names like José. Old databases cannot store them all.
					'attributes_json' => wp_json_encode( (object) $merged, 'utf8mb4' === $wpdb->charset ? JSON_UNESCAPED_UNICODE : 0 ),
					'modified_at'     => $now,
				),
				array( 'id' => (int) $contact['id'] )
			);
		}

		foreach ( $list_ids as $list_id ) {
			self::add_to_list( (int) $list_id, array( $email ) );
		}

		return array(
			'id'      => (int) $contact['id'],
			'created' => 1 === (int) $created,
		);
	}

	/**
	 * Attributes of a contact row.
	 *
	 * @param array $contact Row.
	 * @return array
	 */
	public static function attributes( $contact ) {
		$attributes = ! empty( $contact['attributes_json'] ) ? json_decode( $contact['attributes_json'], true ) : array();

		return is_array( $attributes ) ? $attributes : array();
	}

	/**
	 * Clean attributes for storage.
	 *
	 * @param array $attributes Attributes.
	 * @return array
	 */
	private static function clean_attributes( $attributes ) {
		$clean = array();
		foreach ( $attributes as $key => $value ) {
			$key = strtoupper( sanitize_key( (string) $key ) );
			if ( '' === $key || 'EMAIL' === $key || ! ( is_scalar( $value ) || null === $value ) ) {
				continue;
			}
			$clean[ $key ] = is_string( $value ) ? sanitize_text_field( $value ) : $value;
		}

		return $clean;
	}

	/**
	 * Change a contact's address.
	 *
	 * @param int    $id    Contact ID.
	 * @param string $email New address.
	 * @return true|WP_Error
	 */
	public static function change_email( $id, $email ) {
		global $wpdb;

		$email = self::normalize( $email );
		if ( '' === $email ) {
			return new WP_Error( 'invalid_email', __( 'A valid email address is required.', 'beacon-campaign-sender' ) );
		}

		$other = self::find( $email );
		if ( $other && (int) $other['id'] !== (int) $id ) {
			return new WP_Error( 'bcsend_contact_exists', __( 'Another contact already has this email address.', 'beacon-campaign-sender' ) );
		}

		$wpdb->update(
			self::table( 'contacts' ),
			array(
				'email'       => $email,
				'modified_at' => self::now(),
			),
			array( 'id' => (int) $id )
		);

		return true;
	}

	/**
	 * Stop newsletters to an address. Creates the contact when it is unknown,
	 * so a later import or sign-up cannot forget the wish.
	 *
	 * @param string $email  Address.
	 * @param string $reason user_unsubscribed, hard_bounce, spam_complaint, undeliverable, admin_or_import or unknown.
	 * @return void
	 */
	public static function block( $email, $reason ) {
		global $wpdb;

		if ( is_wp_error( self::save( $email ) ) ) {
			return;
		}

		$table = self::table( 'contacts' );

		// The first reason stays: someone who unsubscribed and later bounced still unsubscribed.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET email_blocked = 1, block_reason = %s, blocked_at = %s, modified_at = %s WHERE email = %s AND email_blocked = 0",
				$reason,
				self::now(),
				self::now(),
				self::normalize( $email )
			)
		);
	}

	/**
	 * Allow newsletters again, and lift a full block.
	 *
	 * @param string $email Address.
	 * @return void
	 */
	public static function unblock( $email ) {
		global $wpdb;

		$email = self::normalize( $email );
		$wpdb->update(
			self::table( 'contacts' ),
			array(
				'email_blocked' => 0,
				'block_reason'  => null,
				'blocked_at'    => null,
				'allowed_at'    => self::now(),
				'modified_at'   => self::now(),
			),
			array( 'email' => $email )
		);
		$wpdb->delete( self::table( 'suppressions' ), array( 'email' => $email ) );
	}

	/**
	 * Whether a blocked person may start the newsletter themselves.
	 *
	 * Yes when they stopped it themselves, when emails did not arrive (confirming by email proves that they do now), and when no reason is known: Brevo marks customers who never asked for the newsletter that way.
	 *
	 * @param string $email Address.
	 * @return string '' (not blocked), 'may_return' or 'blocked'.
	 */
	public static function return_state( $email ) {
		if ( self::suppressed( array( $email ) ) ) {
			return 'blocked';
		}

		$contact = self::find( $email );
		if ( ! $contact || empty( $contact['email_blocked'] ) ) {
			return '';
		}

		return in_array( $contact['block_reason'], array( self::NEWSLETTER_ONLY, 'undeliverable', 'unknown' ), true ) ? 'may_return' : 'blocked';
	}

	/**
	 * Stop every email to an address (dead address or spam complaint).
	 *
	 * @param string $email  Address.
	 * @param string $reason hard_bounce or spam_complaint.
	 * @param string $detail What the mail server said.
	 * @return void
	 */
	public static function suppress( $email, $reason, $detail = '' ) {
		global $wpdb;

		$email = self::normalize( $email );
		if ( '' === $email ) {
			return;
		}

		$table = self::table( 'suppressions' );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (email, reason, detail, created_at) VALUES (%s, %s, %s, %s)
				ON DUPLICATE KEY UPDATE detail = IF(reason = %s, VALUES(detail), detail), reason = IF(reason = %s, VALUES(reason), reason)",
				$email,
				$reason,
				substr( sanitize_text_field( $detail ), 0, 500 ),
				self::now(),
				self::NEWSLETTER_ONLY,
				self::NEWSLETTER_ONLY
			)
		);

		if ( self::find( $email ) ) {
			self::block( $email, $reason );
		}
	}

	/**
	 * Which of these addresses may get no email at all.
	 *
	 * @param array $emails Addresses.
	 * @return array Address => reason.
	 */
	public static function suppressed( $emails ) {
		global $wpdb;

		$emails = array_values( array_filter( array_map( 'strtolower', array_map( 'trim', $emails ) ) ) );
		if ( empty( $emails ) ) {
			return array();
		}

		$table = self::table( 'suppressions' );
		$marks = implode( ',', array_fill( 0, count( $emails ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT email, reason FROM {$table} WHERE email IN ({$marks}) AND reason <> %s", array_merge( $emails, array( self::NEWSLETTER_ONLY ) ) ), ARRAY_A );

		return wp_list_pluck( (array) $rows, 'reason', 'email' );
	}

	/**
	 * Take addresses that may get no email at all out of an email.
	 *
	 * @param array $payload Email payload with to, cc and bcc.
	 * @return array The payload, and the addresses left out.
	 */
	public static function without_suppressed( $payload ) {
		$emails = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
			$emails = array_merge( $emails, ! empty( $payload[ $key ] ) ? wp_list_pluck( $payload[ $key ], 'email' ) : array() );
		}

		$suppressed = self::suppressed( $emails );
		foreach ( $suppressed ? array( 'to', 'cc', 'bcc' ) : array() as $key ) {
			if ( empty( $payload[ $key ] ) ) {
				continue;
			}
			$payload[ $key ] = array_values(
				array_filter(
					$payload[ $key ],
					static function ( $recipient ) use ( $suppressed ) {
						return ! isset( $suppressed[ strtolower( $recipient['email'] ) ] );
					}
				)
			);
		}

		return array( $payload, array_keys( $suppressed ) );
	}

	/**
	 * All lists with the number of contacts that can get newsletters.
	 *
	 * @return array Rows with id, name, total, reachable.
	 */
	public static function lists() {
		global $wpdb;

		$lists    = self::table( 'lists' );
		$links    = self::table( 'list_contacts' );
		$contacts = self::table( 'contacts' );

		return (array) $wpdb->get_results(
			"SELECT l.id, l.name, l.folder_id, COUNT(c.id) AS total, COALESCE(SUM(c.email_blocked = 0), 0) AS reachable
			FROM {$lists} l
			LEFT JOIN {$links} lc ON lc.list_id = l.id
			LEFT JOIN {$contacts} c ON c.id = lc.contact_id
			GROUP BY l.id, l.name, l.folder_id ORDER BY l.name",
			ARRAY_A
		);
	}

	/**
	 * Whether a list exists.
	 *
	 * @param int $list_id List ID.
	 * @return bool
	 */
	public static function list_exists( $list_id ) {
		global $wpdb;

		$table = self::table( 'lists' );

		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", (int) $list_id ) );
	}

	/**
	 * Create a list, or rename the one with this ID.
	 *
	 * @param string $name List name.
	 * @param int    $id   Fixed ID (imports keep Brevo's, so audiences and forms keep working).
	 * @return int List ID, 0 on failure.
	 */
	public static function save_list( $name, $id = 0 ) {
		global $wpdb;

		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return 0;
		}

		$table = self::table( 'lists' );
		if ( $id && self::list_exists( $id ) ) {
			$wpdb->update( $table, array( 'name' => $name ), array( 'id' => (int) $id ) );
			return (int) $id;
		}

		$row = array(
			'name'       => $name,
			'created_at' => self::now(),
		);
		if ( ! $id && (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" ) < self::FIRST_LIST_ID ) {
			$id = self::FIRST_LIST_ID;
		}
		if ( $id ) {
			$row['id'] = (int) $id;
		}

		return $wpdb->insert( $table, $row ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Put existing contacts on a list.
	 *
	 * @param int   $list_id List ID.
	 * @param array $emails  Addresses.
	 * @return array success and failure addresses.
	 */
	public static function add_to_list( $list_id, $emails ) {
		global $wpdb;

		$result = array(
			'success' => array(),
			'failure' => array(),
		);
		if ( ! self::list_exists( $list_id ) ) {
			$result['failure'] = $emails;
			return $result;
		}

		$links = self::table( 'list_contacts' );
		foreach ( $emails as $email ) {
			$contact = self::find( $email );
			if ( ! $contact ) {
				$result['failure'][] = $email;
				continue;
			}
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$links} (list_id, contact_id, added_at) VALUES (%d, %d, %s)", (int) $list_id, (int) $contact['id'], self::now() ) );
			$result['success'][] = $email;
		}

		return $result;
	}

	/**
	 * Every address on a list, without loading everything else about these people.
	 *
	 * @param int $list_id List ID.
	 * @return array
	 */
	public static function emails_on_list( $list_id ) {
		global $wpdb;

		$contacts = self::table( 'contacts' );
		$links    = self::table( 'list_contacts' );

		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT c.email FROM {$contacts} c INNER JOIN {$links} lc ON lc.contact_id = c.id WHERE lc.list_id = %d", (int) $list_id ) );
	}

	/**
	 * Take contacts off a list.
	 *
	 * @param int   $list_id List ID.
	 * @param array $emails  Addresses.
	 * @return void
	 */
	public static function remove_from_list( $list_id, $emails ) {
		global $wpdb;

		foreach ( $emails as $email ) {
			$contact = self::find( $email );
			if ( $contact ) {
				$wpdb->delete(
					self::table( 'list_contacts' ),
					array(
						'list_id'    => (int) $list_id,
						'contact_id' => (int) $contact['id'],
					)
				);
			}
		}
	}

	/**
	 * List IDs per contact.
	 *
	 * @param array $contact_ids Contact IDs.
	 * @return array Contact ID => list IDs.
	 */
	public static function list_ids_for( $contact_ids ) {
		global $wpdb;

		$contact_ids = array_map( 'intval', $contact_ids );
		$found       = array_fill_keys( $contact_ids, array() );
		if ( empty( $contact_ids ) ) {
			return $found;
		}

		$links = self::table( 'list_contacts' );
		$marks = implode( ',', array_fill( 0, count( $contact_ids ), '%d' ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT contact_id, list_id FROM {$links} WHERE contact_id IN ({$marks})", $contact_ids ), ARRAY_A ) as $row ) {
			$found[ (int) $row['contact_id'] ][] = (int) $row['list_id'];
		}

		return $found;
	}

	/**
	 * Search contacts.
	 *
	 * @param array $args list_id, blocked (true/false/null), search, created_since, modified_since, sort, limit, offset.
	 * @return array rows and total.
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$contacts = self::table( 'contacts' );
		$links    = self::table( 'list_contacts' );
		$join     = '';
		$where    = array( '1=1' );
		$values   = array();

		if ( ! empty( $args['list_id'] ) ) {
			$join     = "INNER JOIN {$links} lc ON lc.contact_id = c.id AND lc.list_id = %d";
			$values[] = (int) $args['list_id'];
		}
		if ( isset( $args['blocked'] ) ) {
			$where[]  = 'c.email_blocked = %d';
			$values[] = $args['blocked'] ? 1 : 0;
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(c.email LIKE %s OR c.attributes_json LIKE %s)';
			$values[] = $like;
			$values[] = $like;
		}
		foreach ( array(
			'created_since'  => 'created_at',
			'modified_since' => 'modified_at',
		) as $key => $column ) {
			$time = ! empty( $args[ $key ] ) ? strtotime( $args[ $key ] ) : false;
			if ( $time ) {
				$where[]  = "c.{$column} >= %s";
				$values[] = gmdate( 'Y-m-d H:i:s', $time );
			}
		}

		$from   = "FROM {$contacts} c {$join} WHERE " . implode( ' AND ', $where );
		$count  = "SELECT COUNT(*) {$from}";
		$total  = (int) $wpdb->get_var( empty( $values ) ? $count : $wpdb->prepare( $count, $values ) );
		$order  = isset( $args['sort'] ) && 'asc' === $args['sort'] ? 'ASC' : 'DESC';
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT c.* {$from} ORDER BY c.id {$order} LIMIT %d OFFSET %d", array_merge( $values, array( $limit, $offset ) ) ), ARRAY_A );

		return array(
			'rows'  => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Remove a contact and its list memberships.
	 *
	 * @param string $email Address.
	 * @return bool Whether something was removed.
	 */
	public static function delete( $email ) {
		global $wpdb;

		$contact = self::find( $email );
		if ( ! $contact ) {
			return false;
		}

		if ( $contact['email_blocked'] ) {
			// Otherwise a later import or sign-up form would write to them again.
			$stops = self::table( 'suppressions' );
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$stops} (email, reason, created_at) VALUES (%s, %s, %s)", $contact['email'], self::NEWSLETTER_ONLY, self::now() ) );
		}

		$wpdb->delete( self::table( 'list_contacts' ), array( 'contact_id' => (int) $contact['id'] ) );
		$wpdb->delete( self::table( 'contacts' ), array( 'id' => (int) $contact['id'] ) );

		return true;
	}
}

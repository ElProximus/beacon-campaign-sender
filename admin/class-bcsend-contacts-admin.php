<?php
/**
 * Contacts screen: look up, add, block and export newsletter contacts.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Contacts_Admin
 */
class Bcsend_Contacts_Admin {

	/**
	 * Contacts per page.
	 */
	const PER_PAGE = 50;

	/**
	 * Most addresses added in one go.
	 */
	const MAX_ADD = 2000;

	/**
	 * Address of the screen.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array( 'page' => 'bcsend-contacts' ) + $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Why a contact gets no newsletters, in plain words.
	 *
	 * @param string $reason Reason code.
	 * @return string
	 */
	public static function reason_label( $reason ) {
		$labels = array(
			'user_unsubscribed' => __( 'Unsubscribed', 'beacon-campaign-sender' ),
			'hard_bounce'       => __( 'Address does not exist', 'beacon-campaign-sender' ),
			'spam_complaint'    => __( 'Reported as spam', 'beacon-campaign-sender' ),
			'undeliverable'     => __( 'Taken off, emails did not arrive', 'beacon-campaign-sender' ),
			'admin_or_import'   => __( 'Blocked by you', 'beacon-campaign-sender' ),
		);

		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : __( 'Blocked in Brevo', 'beacon-campaign-sender' );
	}

	/**
	 * Handle a form on this screen, before anything is printed.
	 *
	 * @return void
	 */
	public static function handle() {
		$action = isset( $_POST['bcsend_contacts_action'] ) ? sanitize_key( wp_unslash( $_POST['bcsend_contacts_action'] ) ) : '';
		if ( '' === $action ) {
			return;
		}

		check_admin_referer( 'bcsend_contacts' );
		if ( ! current_user_can( 'manage_bcsend' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			wp_die( esc_html__( 'Permission denied.', 'beacon-campaign-sender' ), '', array( 'response' => 403 ) );
		}

		$list_ids = isset( $_POST['list_ids'] ) ? array_filter( array_map( 'absint', (array) wp_unslash( $_POST['list_ids'] ) ) ) : array();
		$email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		switch ( $action ) {
			case 'export':
				self::export();
				return;

			case 'add':
				$pasted = isset( $_POST['people'] ) ? sanitize_textarea_field( str_replace( array( '<', '>' ), ' ', wp_unslash( $_POST['people'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_textarea_field() around it.
				self::finish( self::add_people( $pasted, $list_ids ) );
				return;

			case 'review':
				$take_off = isset( $_POST['decision'] ) && 'take_off' === $_POST['decision'];
				$decided  = Bcsend_Reviews::decide( $email, $take_off );
				if ( ! $decided ) {
					/* translators: %s: email address */
					$message = __( '%s was already decided.', 'beacon-campaign-sender' );
				} elseif ( $take_off ) {
					/* translators: %s: email address */
					$message = __( '%s is off your list and gets no more newsletters.', 'beacon-campaign-sender' );
				} else {
					/* translators: %s: email address */
					$message = __( 'Nothing changed for %s. Beacon lists the address again if another email does not arrive.', 'beacon-campaign-sender' );
				}
				self::finish( sprintf( $message, $email ), $decided ? 'success' : 'error', array(), 'bcsend-to-review' );
				return;

			case 'save_list':
				$list_id = isset( $_POST['list_id'] ) ? absint( $_POST['list_id'] ) : 0;
				$name    = isset( $_POST['list_name'] ) ? sanitize_text_field( wp_unslash( $_POST['list_name'] ) ) : '';
				$saved   = Bcsend_Contacts::save_list( $name, $list_id );
				if ( $saved ) {
					// The composer offers audiences, so a new list has to become one.
					Bcsend_Segment_Engine::sync_from_brevo();
				}
				self::finish( $saved ? __( 'List saved.', 'beacon-campaign-sender' ) : __( 'Give the list a name.', 'beacon-campaign-sender' ), $saved ? 'success' : 'error' );
				return;

			case 'delete_contact':
				$deleted = ! empty( $_POST['sure'] ) && Bcsend_Contacts::delete( $email );
				self::finish( $deleted ? __( 'Contact deleted.', 'beacon-campaign-sender' ) : __( 'Not deleted. Tick the box first.', 'beacon-campaign-sender' ), $deleted ? 'success' : 'error' );
				return;

			case 'save_contact':
				$contact = Bcsend_Contacts::find( $email );
				if ( ! $contact ) {
					self::finish( __( 'Contact not found.', 'beacon-campaign-sender' ), 'error' );
				}
				Bcsend_Contacts::save(
					$email,
					array(
						'FIRSTNAME' => isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '',
						'LASTNAME'  => isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '',
					),
					$list_ids
				);
				$current = Bcsend_Contacts::list_ids_for( array( $contact['id'] ) );
				foreach ( array_diff( $current[ (int) $contact['id'] ], $list_ids ) as $list_id ) {
					Bcsend_Contacts::remove_from_list( $list_id, array( $email ) );
				}

				$message = __( 'Contact saved.', 'beacon-campaign-sender' );
				if ( ! empty( $_POST['stop'] ) ) {
					Bcsend_Contacts::block( $email, 'admin_or_import' );
				} elseif ( ! empty( $_POST['allow'] ) ) {
					if ( empty( $_POST['asked'] ) ) {
						self::finish( __( 'Saved, but still blocked. Tick the box that says this person asked for it to allow newsletters again.', 'beacon-campaign-sender' ), 'error', array( 'contact' => $contact['id'] ) );
					}
					Bcsend_Contacts::unblock( $email );
				}
				self::finish( $message, 'success', array( 'contact' => $contact['id'] ) );
				return;
		}
	}

	/**
	 * Go back to the screen with a message.
	 *
	 * @param string $message Message.
	 * @param string $type    success or error.
	 * @param array  $args    Extra query arguments.
	 * @param string $place   Part of the screen to show the message in.
	 * @return void
	 */
	private static function finish( $message, $type = 'success', $args = array(), $place = '' ) {
		set_transient(
			'bcsend_contacts_note_' . get_current_user_id(),
			array(
				'message' => $message,
				'type'    => $type,
				'place'   => $place,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url( $args ) . ( '' !== $place ? '#' . $place : '' ) );
		exit;
	}

	/**
	 * Add people pasted one per line: "email", "email, first, last" or "First Last <email>".
	 *
	 * @param string $pasted   Text.
	 * @param array  $list_ids Lists.
	 * @return string What happened.
	 */
	public static function add_people( $pasted, $list_ids ) {
		// Spreadsheet programs paste tabs between columns.
		$all     = array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $pasted ) ) );
		$lines   = array_slice( $all, 0, self::MAX_ADD );
		$added   = 0;
		$known   = 0;
		$bad     = 0;
		$blocked = 0;

		foreach ( $lines as $line ) {
			if ( ! preg_match( '/[^\s<>,;"\']+@[^\s<>,;"\']+/', $line, $m ) ) {
				++$bad;
				continue;
			}

			$parts = array_values( array_filter( array_map( 'trim', preg_split( '/[,;\t]/', str_replace( array( $m[0], '<', '>', '"' ), array( '', '', '', '' ), $line ) ) ), 'strlen' ) );
			if ( 1 === count( $parts ) ) {
				$parts = preg_split( '/\s+/', $parts[0], 2 );
			}
			$attributes = array_filter(
				array(
					'FIRSTNAME' => isset( $parts[0] ) ? $parts[0] : '',
					'LASTNAME'  => isset( $parts[1] ) ? $parts[1] : '',
				),
				'strlen'
			);

			$saved = Bcsend_Contacts::save( $m[0], $attributes, $list_ids );
			if ( is_wp_error( $saved ) ) {
				++$bad;
				continue;
			}
			$saved['created'] ? ++$added : ++$known;
			$contact  = Bcsend_Contacts::find_by_id( $saved['id'] );
			$blocked += $contact && $contact['email_blocked'] ? 1 : 0;
		}

		$message = sprintf(
			/* translators: 1: new contacts, 2: contacts that were already there, 3: lines without a valid address */
			__( '%1$d added, %2$d already here, %3$d lines without a valid address.', 'beacon-campaign-sender' ),
			$added,
			$known,
			$bad
		);
		if ( $blocked ) {
			/* translators: %d: number of people */
			$message .= ' ' . sprintf( __( '%d of them unsubscribed or were blocked before, so they still get no newsletters.', 'beacon-campaign-sender' ), $blocked );
		}

		if ( count( $all ) > count( $lines ) ) {
			/* translators: 1: lines read, 2: lines not read */
			$message .= ' ' . sprintf( __( 'Only the first %1$d lines were read. Paste the other %2$d again.', 'beacon-campaign-sender' ), count( $lines ), count( $all ) - count( $lines ) );
		}

		return $message;
	}

	/**
	 * Download all contacts as a spreadsheet file.
	 *
	 * @return void
	 */
	private static function export() {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="contacts-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$names  = wp_list_pluck( Bcsend_Contacts::lists(), 'name', 'id' );
		$out    = fopen( 'php://output', 'w' );
		$offset = 0;
		$titles = array(
			__( 'Email', 'beacon-campaign-sender' ),
			__( 'First name', 'beacon-campaign-sender' ),
			__( 'Last name', 'beacon-campaign-sender' ),
			__( 'Newsletters', 'beacon-campaign-sender' ),
			__( 'Reason', 'beacon-campaign-sender' ),
			__( 'Lists', 'beacon-campaign-sender' ),
			__( 'Added', 'beacon-campaign-sender' ),
		);
		fputcsv( $out, $titles, ',', '"', '\\' );

		do {
			$found = Bcsend_Contacts::query(
				array(
					'limit'  => 500,
					'offset' => $offset,
					'sort'   => 'asc',
				)
			);
			$lists = Bcsend_Contacts::list_ids_for( wp_list_pluck( $found['rows'], 'id' ) );
			foreach ( $found['rows'] as $row ) {
				$attributes = Bcsend_Contacts::attributes( $row );
				$cells      = array(
					$row['email'],
					isset( $attributes['FIRSTNAME'] ) ? $attributes['FIRSTNAME'] : '',
					isset( $attributes['LASTNAME'] ) ? $attributes['LASTNAME'] : '',
					$row['email_blocked'] ? __( 'No', 'beacon-campaign-sender' ) : __( 'Yes', 'beacon-campaign-sender' ),
					$row['email_blocked'] ? self::reason_label( $row['block_reason'] ) : '',
					implode( ' | ', array_intersect_key( $names, array_flip( $lists[ (int) $row['id'] ] ) ) ),
					$row['created_at'],
				);
				// A name that starts like a formula must not run in a spreadsheet program.
				$cells = array_map(
					static function ( $cell ) {
						return preg_match( '/^[=+\-@\t\r]/', (string) $cell ) ? "'" . $cell : (string) $cell;
					},
					$cells
				);
				fputcsv( $out, $cells, ',', '"', '\\' );
			}
			$offset += 500;
		} while ( $offset < $found['total'] );
		exit;
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$search     = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$list_id    = isset( $_GET['list'] ) ? absint( $_GET['list'] ) : 0;
		$state      = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$paged      = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$contact_id = isset( $_GET['contact'] ) ? absint( $_GET['contact'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$note_key = 'bcsend_contacts_note_' . get_current_user_id();
		$note     = get_transient( $note_key );
		delete_transient( $note_key );

		$lists   = Bcsend_Contacts::lists();
		$reviews = Bcsend_Reviews::open();
		$args    = array(
			'search'  => $search,
			'list_id' => $list_id,
			'limit'   => self::PER_PAGE,
			'offset'  => ( $paged - 1 ) * self::PER_PAGE,
		);
		if ( in_array( $state, array( 'yes', 'no' ), true ) ) {
			$args['blocked'] = 'no' === $state;
		}
		$found         = Bcsend_Contacts::query( $args );
		$contact_lists = Bcsend_Contacts::list_ids_for( wp_list_pluck( $found['rows'], 'id' ) );
		$contact       = $contact_id ? Bcsend_Contacts::find_by_id( $contact_id ) : null;
		$own_lists     = $contact ? Bcsend_Contacts::list_ids_for( array( $contact_id ) ) : array();
		$own_lists     = $contact ? $own_lists[ $contact_id ] : array();
		$total_pages   = max( 1, (int) ceil( $found['total'] / self::PER_PAGE ) );

		include __DIR__ . '/views/contacts.php';
	}
}

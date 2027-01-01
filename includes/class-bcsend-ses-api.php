<?php
/**
 * Amazon SES as Beacon's email service.
 *
 * Offers the same methods and answers as Bcsend_Brevo_API, so the rest of the
 * plugin works with either. Contacts, lists and reports live on this site;
 * Amazon only delivers.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_SES_API
 */
class Bcsend_SES_API {

	/**
	 * SES client.
	 *
	 * @var Bcsend_Ses_Client
	 */
	private $client;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->client = new Bcsend_Ses_Client();
	}

	/**
	 * Whether Amazon can be used.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return $this->client->is_configured();
	}

	/**
	 * Send one email. Dead and spam-reported addresses are left out.
	 *
	 * @param array $payload Email payload.
	 * @return array|WP_Error
	 */
	public function send_transactional( $payload ) {
		list( $payload ) = Bcsend_Contacts::without_suppressed( $payload );
		if ( empty( $payload['to'] ) ) {
			return Bcsend_Ses_Client::error(
				'blocked',
				__( 'Not sent: this address does not exist any more, or its owner reported our email as spam. See Beacon > Contacts.', 'beacon-campaign-sender' ),
				400
			);
		}

		if ( Bcsend_Ses_Client::is_down() ) {
			return Bcsend_Ses_Client::error( 'connect', __( 'Amazon SES did not answer a moment ago, so it is skipped for a few minutes.', 'beacon-campaign-sender' ) );
		}

		return $this->client->send( $payload );
	}

	/**
	 * All lists.
	 *
	 * @return array
	 */
	public function get_lists() {
		return array_map( array( $this, 'shape_list' ), Bcsend_Contacts::lists() );
	}

	/**
	 * One list.
	 *
	 * @param int $list_id List ID.
	 * @return array|WP_Error
	 */
	public function get_list( $list_id ) {
		foreach ( Bcsend_Contacts::lists() as $list ) {
			if ( (int) $list['id'] === (int) $list_id ) {
				return $this->shape_list( $list );
			}
		}

		return $this->list_missing( $list_id );
	}

	/**
	 * A list the way Brevo describes it.
	 *
	 * @param array $row List row.
	 * @return array
	 */
	private function shape_list( $row ) {
		return array(
			'id'                => (int) $row['id'],
			'name'              => $row['name'],
			'folderId'          => (int) $row['folder_id'],
			'uniqueSubscribers' => (int) $row['reachable'],
			'totalSubscribers'  => (int) $row['reachable'],
			'totalBlacklisted'  => (int) $row['total'] - (int) $row['reachable'],
		);
	}

	/**
	 * A contact the way Brevo describes it.
	 *
	 * @param array $row      Contact row.
	 * @param array $list_ids Its lists.
	 * @return array
	 */
	private function shape_contact( $row, $list_ids ) {
		$statistics = array();
		if ( $row['email_blocked'] ) {
			$mark = array( array( 'eventTime' => $row['blocked_at'] ) );
			switch ( $row['block_reason'] ) {
				case 'user_unsubscribed':
					$statistics['unsubscriptions'] = array( 'userUnsubscription' => $mark );
					break;
				case 'hard_bounce':
					$statistics['hardBounces'] = $mark;
					break;
				case 'spam_complaint':
					$statistics['complaints'] = $mark;
					break;
				case 'undeliverable':
				case 'admin_or_import':
					$statistics['unsubscriptions'] = array( 'adminUnsubscription' => $mark );
					break;
			}
		}

		return array(
			'id'               => (int) $row['id'],
			'email'            => $row['email'],
			'attributes'       => Bcsend_Contacts::attributes( $row ),
			'listIds'          => $list_ids,
			'emailBlacklisted' => (bool) $row['email_blocked'],
			'smsBlacklisted'   => (bool) $row['sms_blocked'],
			'createdAt'        => mysql_to_rfc3339( $row['created_at'] ) . 'Z',
			'modifiedAt'       => mysql_to_rfc3339( $row['modified_at'] ) . 'Z',
			'statistics'       => $statistics,
		);
	}

	/**
	 * Error for an unknown contact.
	 *
	 * @param string $email Address.
	 * @return WP_Error
	 */
	private function contact_missing( $email ) {
		/* translators: %s: email address */
		return new WP_Error( 'brevo_contact_not_found', sprintf( __( 'Contact %s not found.', 'beacon-campaign-sender' ), $email ), array( 'status_code' => 404 ) );
	}

	/**
	 * Error for an unknown list.
	 *
	 * @param int $list_id List ID.
	 * @return WP_Error
	 */
	private function list_missing( $list_id ) {
		/* translators: %d: list ID */
		return new WP_Error( 'brevo_list_not_found', sprintf( __( 'List %d not found.', 'beacon-campaign-sender' ), (int) $list_id ), array( 'status_code' => 404 ) );
	}

	/**
	 * One contact.
	 *
	 * @param string $email Address.
	 * @return array|WP_Error
	 */
	public function get_contact( $email ) {
		$contact = Bcsend_Contacts::find( $email );
		if ( ! $contact ) {
			return $this->contact_missing( $email );
		}

		$lists = Bcsend_Contacts::list_ids_for( array( $contact['id'] ) );

		return $this->shape_contact( $contact, $lists[ (int) $contact['id'] ] );
	}

	/**
	 * Create a contact or add to an existing one. A block stays in place.
	 *
	 * @param string $email      Address.
	 * @param array  $attributes Attributes.
	 * @param array  $list_ids   Lists.
	 * @return array|WP_Error Array with id for a new contact, empty for a known one, as Brevo does.
	 */
	public function create_contact( $email, $attributes = array(), $list_ids = array() ) {
		$saved = Bcsend_Contacts::save( $email, is_array( $attributes ) ? $attributes : array(), is_array( $list_ids ) ? $list_ids : array() );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// Never call it done when the person is not on the list: sign-ups are tried again.
		foreach ( is_array( $list_ids ) ? $list_ids : array() as $list_id ) {
			if ( ! Bcsend_Contacts::list_exists( $list_id ) ) {
				/* translators: %d: list ID */
				return new WP_Error( 'bcsend_list_missing', sprintf( __( 'List %d does not exist in Beacon yet. Copy your lists from Brevo, or choose another list in the settings.', 'beacon-campaign-sender' ), (int) $list_id ), array( 'status_code' => 0 ) );
			}
		}

		return $saved['created'] ? array( 'id' => $saved['id'] ) : array();
	}

	/**
	 * Change a contact.
	 *
	 * @param string $email Address.
	 * @param array  $data  attributes, listIds, unlinkListIds, emailBlacklisted, smsBlacklisted.
	 * @return array|WP_Error
	 */
	public function update_contact( $email, $data = array() ) {
		global $wpdb;

		$contact = Bcsend_Contacts::find( $email );
		if ( ! $contact ) {
			return $this->contact_missing( $email );
		}

		$attributes = isset( $data['attributes'] ) && is_array( $data['attributes'] ) ? $data['attributes'] : array();
		if ( ! empty( $attributes['EMAIL'] ) ) {
			$changed = Bcsend_Contacts::change_email( $contact['id'], $attributes['EMAIL'] );
			if ( is_wp_error( $changed ) ) {
				return $changed;
			}
			$email = $attributes['EMAIL'];
		}

		Bcsend_Contacts::save( $email, $attributes, isset( $data['listIds'] ) ? (array) $data['listIds'] : array() );
		foreach ( isset( $data['unlinkListIds'] ) ? (array) $data['unlinkListIds'] : array() as $list_id ) {
			Bcsend_Contacts::remove_from_list( $list_id, array( $email ) );
		}

		if ( isset( $data['emailBlacklisted'] ) ) {
			if ( $data['emailBlacklisted'] ) {
				Bcsend_Contacts::block( $email, 'admin_or_import' );
			} else {
				Bcsend_Contacts::unblock( $email );
			}
		}
		if ( isset( $data['smsBlacklisted'] ) ) {
			$wpdb->update( Bcsend_Contacts::table( 'contacts' ), array( 'sms_blocked' => $data['smsBlacklisted'] ? 1 : 0 ), array( 'id' => (int) $contact['id'] ) );
		}

		return array();
	}

	/**
	 * Contacts, newest first unless asked otherwise.
	 *
	 * @param array $args limit, offset, sort, createdSince, modifiedSince.
	 * @return array
	 */
	public function list_contacts( $args = array() ) {
		return $this->query( 0, $args );
	}

	/**
	 * Contacts on a list.
	 *
	 * @param int   $list_id List ID.
	 * @param array $args    See list_contacts().
	 * @return array|WP_Error
	 */
	public function list_list_contacts( $list_id, $args = array() ) {
		return Bcsend_Contacts::list_exists( $list_id ) ? $this->query( (int) $list_id, $args ) : $this->list_missing( $list_id );
	}

	/**
	 * Run a contact query in Brevo's terms.
	 *
	 * @param int   $list_id List ID or 0.
	 * @param array $args    Arguments.
	 * @return array
	 */
	private function query( $list_id, $args ) {
		$found = Bcsend_Contacts::query(
			array(
				'list_id'        => $list_id,
				'limit'          => isset( $args['limit'] ) ? $args['limit'] : 50,
				'offset'         => isset( $args['offset'] ) ? $args['offset'] : 0,
				'sort'           => isset( $args['sort'] ) ? $args['sort'] : 'desc',
				'created_since'  => isset( $args['createdSince'] ) ? $args['createdSince'] : '',
				'modified_since' => isset( $args['modifiedSince'] ) ? $args['modifiedSince'] : '',
			)
		);
		$lists = Bcsend_Contacts::list_ids_for( wp_list_pluck( $found['rows'], 'id' ) );

		$contacts = array();
		foreach ( $found['rows'] as $row ) {
			$contacts[] = $this->shape_contact( $row, $lists[ (int) $row['id'] ] );
		}

		return array(
			'contacts' => $contacts,
			'count'    => $found['total'],
		);
	}

	/**
	 * Create a list.
	 *
	 * @param string   $name      Name.
	 * @param int|null $folder_id Unused; Brevo only.
	 * @return array|WP_Error
	 */
	public function create_or_update_contact_list( $name, $folder_id = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Same signature as Bcsend_Brevo_API.
		$id = Bcsend_Contacts::save_list( $name );

		return $id ? array( 'id' => $id ) : new WP_Error( 'bcsend_storage_failed', __( 'The list could not be created.', 'beacon-campaign-sender' ) );
	}

	/**
	 * Put known contacts on a list.
	 *
	 * @param int   $list_id List ID.
	 * @param array $emails  Addresses.
	 * @return array|WP_Error
	 */
	public function add_contacts_to_list( $list_id, $emails ) {
		if ( ! Bcsend_Contacts::list_exists( $list_id ) ) {
			return $this->list_missing( $list_id );
		}

		return array( 'contacts' => Bcsend_Contacts::add_to_list( $list_id, $emails ) );
	}

	/**
	 * Take contacts off a list.
	 *
	 * @param int   $list_id List ID.
	 * @param array $emails  Addresses.
	 * @return array
	 */
	public function remove_contacts_from_list( $list_id, $emails ) {
		Bcsend_Contacts::remove_from_list( $list_id, $emails );

		return array( 'contacts' => array( 'success' => $emails ) );
	}

	/**
	 * Every address on a list.
	 *
	 * @param int $list_id List ID.
	 * @return array|WP_Error
	 */
	public function get_list_contacts( $list_id ) {
		if ( ! Bcsend_Contacts::list_exists( $list_id ) ) {
			return $this->list_missing( $list_id );
		}

		return Bcsend_Contacts::emails_on_list( $list_id );
	}

	/**
	 * How many people on a list can get newsletters.
	 *
	 * @param int $list_id List ID.
	 * @return int|WP_Error
	 */
	public function get_subscriber_count( $list_id ) {
		$list = $this->get_list( $list_id );

		return is_wp_error( $list ) ? $list : $list['uniqueSubscribers'];
	}

	/**
	 * Create a newsletter.
	 *
	 * @param array $data Campaign data.
	 * @return array|WP_Error
	 */
	public function create_campaign( $data ) {
		return Bcsend_Mailings::save( $data );
	}

	/**
	 * Change a newsletter that has not gone out.
	 *
	 * @param int   $id   Mailing ID.
	 * @param array $data Campaign data.
	 * @return array|WP_Error
	 */
	public function update_campaign( $id, $data ) {
		return Bcsend_Mailings::save( $data, (int) $id );
	}

	/**
	 * Send a newsletter in the background.
	 *
	 * @param int $id Mailing ID.
	 * @return array|WP_Error
	 */
	public function send_campaign( $id ) {
		return Bcsend_Mailings::start( (int) $id );
	}

	/**
	 * Report of a newsletter, also of the ones Brevo sent before.
	 *
	 * @param int $id Mailing or Brevo campaign ID.
	 * @return array|WP_Error
	 */
	public function get_campaign_stats( $id ) {
		$stats = Bcsend_Mailings::stats( (int) $id );
		if ( null !== $stats ) {
			return $stats;
		}

		if ( (int) $id < Bcsend_Mailings::FIRST_ID ) {
			$brevo = new Bcsend_Brevo_API();
			if ( $brevo->is_configured() ) {
				return $brevo->get_campaign_stats( (int) $id );
			}
		}

		return new WP_Error( 'bcsend_no_report', __( 'There is no report for this newsletter.', 'beacon-campaign-sender' ) );
	}
}

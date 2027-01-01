<?php
/**
 * Fired during plugin activation.
 *
 * Creates database tables, sets default options, and registers capabilities.
 *
 * @package Bcsend_Plugin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Activator
 */
class Bcsend_Activator {

	/**
	 * Activate the plugin.
	 *
	 * @param bool $network_wide True when network-activated on multisite.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			// Network activation must set up EVERY site, not just the main
			// one - otherwise the rest of the network runs Beacon with no
			// tables or capabilities. (The init self-heal would eventually
			// catch each site lazily; this makes setup explicit and
			// immediate.)
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_single_site();
				restore_current_blog();
			}

			return;
		}

		self::activate_single_site();
	}

	/**
	 * Run the per-site activation setup for the current site.
	 */
	public static function activate_single_site() {
		self::create_tables();
		self::set_default_options();
		self::migrate_settings();
		self::register_capabilities();
		flush_rewrite_rules();
	}

	/**
	 * Tables used when Beacon keeps contacts and sends newsletters itself.
	 *
	 * @param string $charset_collate Charset clause.
	 * @return void
	 */
	private static function create_own_sending_tables( $charset_collate ) {
		global $wpdb;

		$prefix = $wpdb->prefix . 'bcsend_';

		dbDelta(
			"CREATE TABLE {$prefix}contacts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(191) NOT NULL,
			attributes_json longtext DEFAULT NULL,
			email_blocked tinyint(1) NOT NULL DEFAULT 0,
			block_reason varchar(32) DEFAULT NULL,
			blocked_at datetime DEFAULT NULL,
			allowed_at datetime DEFAULT NULL,
			sms_blocked tinyint(1) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			modified_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY email_blocked (email_blocked)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}lists (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			folder_id bigint(20) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}list_contacts (
			list_id bigint(20) unsigned NOT NULL,
			contact_id bigint(20) unsigned NOT NULL,
			added_at datetime NOT NULL,
			PRIMARY KEY  (list_id,contact_id),
			KEY contact_id (contact_id)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}suppressions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(191) NOT NULL,
			reason varchar(32) NOT NULL,
			detail varchar(500) DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}mailings (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL DEFAULT '',
			subject text DEFAULT NULL,
			html_content longtext DEFAULT NULL,
			links_json longtext DEFAULT NULL,
			reply_to varchar(255) DEFAULT NULL,
			list_ids_json text DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			recipients int(10) unsigned NOT NULL DEFAULT 0,
			failures int(10) unsigned NOT NULL DEFAULT 0,
			last_error text DEFAULT NULL,
			stats_json longtext DEFAULT NULL,
			locked_until datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			started_at datetime DEFAULT NULL,
			completed_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}sends (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			mailing_id bigint(20) unsigned NOT NULL,
			contact_id bigint(20) unsigned NOT NULL,
			email varchar(191) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'queued',
			message_id varchar(100) DEFAULT NULL,
			error_message varchar(500) DEFAULT NULL,
			bounce_type varchar(10) DEFAULT NULL,
			bounce_reason varchar(500) DEFAULT NULL,
			created_at datetime NOT NULL,
			sent_at datetime DEFAULT NULL,
			opened_at datetime DEFAULT NULL,
			clicked_at datetime DEFAULT NULL,
			unsubscribed_at datetime DEFAULT NULL,
			bounced_at datetime DEFAULT NULL,
			complained_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY mailing_email (mailing_id,email),
			KEY mailing_status (mailing_id,status),
			KEY message_id (message_id),
			KEY contact_id (contact_id)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}outbox (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			log_id bigint(20) unsigned NOT NULL DEFAULT 0,
			payload longtext NOT NULL,
			tries tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_try_at datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY next_try_at (next_try_at),
			KEY log_id (log_id)
		) $charset_collate;"
		);
		dbDelta(
			"CREATE TABLE {$prefix}reviews (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_id varchar(100) NOT NULL,
			email varchar(191) NOT NULL,
			type varchar(10) NOT NULL,
			why varchar(20) NOT NULL,
			detail varchar(500) NOT NULL DEFAULT '',
			mailing_id bigint(20) unsigned NOT NULL DEFAULT 0,
			log_id bigint(20) unsigned NOT NULL DEFAULT 0,
			about varchar(190) NOT NULL DEFAULT '',
			state varchar(10) NOT NULL DEFAULT 'open',
			sent_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			told_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY message_email (message_id(90),email(100)),
			KEY state (state),
			KEY email (email)
		) $charset_collate;"
		);
	}

	/**
	 * Create database tables using dbDelta.
	 */
	private static function create_tables() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		// -----------------------------------------------------------------
		// Campaigns table.
		// -----------------------------------------------------------------
		$table_campaigns = $wpdb->prefix . 'bcsend_campaigns';
		$sql_campaigns   = "CREATE TABLE $table_campaigns (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			subject varchar(255) DEFAULT NULL,
			preview_text varchar(255) DEFAULT NULL,
			html_content longtext DEFAULT NULL,
			plain_text longtext DEFAULT NULL,
			push_title varchar(50) DEFAULT NULL,
			push_message text DEFAULT NULL,
			send_email tinyint(1) NOT NULL DEFAULT 1,
			send_push tinyint(1) NOT NULL DEFAULT 1,
			send_social tinyint(1) NOT NULL DEFAULT 0,
			reply_to varchar(255) DEFAULT NULL,
			segment_id bigint(20) unsigned DEFAULT NULL,
			push_segment_id bigint(20) unsigned DEFAULT NULL,
			push_target_type varchar(32) DEFAULT 'all_users',
			push_target_data text DEFAULT NULL,
			product_id bigint(20) unsigned DEFAULT NULL,
			scheduled_at datetime DEFAULT NULL,
			social_scheduled_at datetime DEFAULT NULL,
			social_post_mode varchar(20) NOT NULL DEFAULT 'single',
			status varchar(20) NOT NULL DEFAULT 'draft',
			email_status varchar(20) DEFAULT NULL,
			push_status varchar(20) DEFAULT NULL,
			social_status varchar(20) DEFAULT NULL,
			last_error text DEFAULT NULL,
			attempt_count tinyint(3) unsigned DEFAULT 0,
			brevo_campaign_id bigint(20) unsigned DEFAULT NULL,
			social_post_id varchar(255) DEFAULT NULL,
			send_config_snapshot longtext DEFAULT NULL,
			content_library longtext DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			approved_at datetime DEFAULT NULL,
			queued_at datetime DEFAULT NULL,
			sent_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY scheduled_at (scheduled_at),
			KEY segment_id (segment_id),
			KEY push_segment_id (push_segment_id),
			KEY product_id (product_id)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Segments table.
		// -----------------------------------------------------------------
		$table_segments = $wpdb->prefix . 'bcsend_segments';
		$sql_segments   = "CREATE TABLE $table_segments (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			type varchar(20) NOT NULL,
			brevo_list_id bigint(20) unsigned DEFAULT NULL,
			query_type varchar(50) DEFAULT NULL,
			query_params text DEFAULT NULL,
			contact_count int(10) unsigned DEFAULT 0,
			last_synced datetime DEFAULT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Templates table.
		// -----------------------------------------------------------------
		$table_templates = $wpdb->prefix . 'bcsend_templates';
		$sql_templates   = "CREATE TABLE $table_templates (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			html_content longtext DEFAULT NULL,
			plain_text longtext DEFAULT NULL,
			thumbnail text DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Logs table.
		// -----------------------------------------------------------------
		$table_logs = $wpdb->prefix . 'bcsend_logs';
		$sql_logs   = "CREATE TABLE $table_logs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL,
			message text DEFAULT NULL,
			payload longtext DEFAULT NULL,
			status varchar(20) DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY type (type),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Push notifications table (standalone push, separate from campaigns).
		// -----------------------------------------------------------------
		$table_push = $wpdb->prefix . 'bcsend_push_notifications';
		$sql_push   = "CREATE TABLE $table_push (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(50) NOT NULL,
			message text NOT NULL,
			link_url varchar(2048) DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			is_scheduled tinyint(1) NOT NULL DEFAULT 0,
			scheduled_at datetime DEFAULT NULL,
			expires_at datetime DEFAULT NULL,
			target_type varchar(20) NOT NULL DEFAULT 'all_users',
			target_data longtext DEFAULT NULL,
			sent_by bigint(20) unsigned NOT NULL DEFAULT 0,
			total_tokens int(10) unsigned DEFAULT 0,
			sent_count int(10) unsigned DEFAULT 0,
			failed_count int(10) unsigned DEFAULT 0,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			sent_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY scheduled_at (scheduled_at),
			KEY sent_by (sent_by)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Push delivery history (per-device tracking).
		// -----------------------------------------------------------------
		$table_push_history = $wpdb->prefix . 'bcsend_push_history';
		$sql_push_history   = "CREATE TABLE $table_push_history (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			push_id bigint(20) unsigned NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			device_token_hash varchar(64) NOT NULL DEFAULT '',
			platform varchar(10) NOT NULL DEFAULT '',
			status tinyint(1) NOT NULL DEFAULT 0,
			error_message text DEFAULT NULL,
			fcm_response text DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY push_id (push_id),
			KEY user_id (user_id),
			KEY status (status)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Content snippets table (reusable email blocks).
		// -----------------------------------------------------------------
		$table_snippets = $wpdb->prefix . 'bcsend_snippets';
		$sql_snippets   = "CREATE TABLE $table_snippets (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(255) NOT NULL,
			category varchar(100) DEFAULT 'general',
			html_content longtext DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Email log table (transactional email history).
		// -----------------------------------------------------------------
		$table_email_log = $wpdb->prefix . 'bcsend_email_log';
		$sql_email_log   = "CREATE TABLE $table_email_log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			to_email text DEFAULT NULL,
			cc text DEFAULT NULL,
			bcc text DEFAULT NULL,
			subject varchar(255) DEFAULT NULL,
			body longtext DEFAULT NULL,
			headers text DEFAULT NULL,
			is_html tinyint(1) NOT NULL DEFAULT 0,
			attachments text DEFAULT NULL,
			from_name varchar(255) DEFAULT NULL,
			from_email varchar(255) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'sent',
			brevo_message_id varchar(100) DEFAULT NULL,
			error_message text DEFAULT NULL,
			resent_from_log_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY created_at (created_at),
			KEY to_email (to_email(191)),
			KEY resent_from_log_id (resent_from_log_id)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Social posts table.
		// -----------------------------------------------------------------
		$table_social = $wpdb->prefix . 'bcsend_social_posts';
		$sql_social   = "CREATE TABLE $table_social (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) unsigned DEFAULT NULL,
			zernio_post_id varchar(255) DEFAULT NULL,
			platform varchar(50) NOT NULL,
			account_id varchar(255) NOT NULL,
			content text DEFAULT NULL,
			media_items longtext DEFAULT NULL,
			link_mode varchar(32) DEFAULT NULL,
			link_url text DEFAULT NULL,
			link_label varchar(190) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'draft',
			scheduled_for datetime DEFAULT NULL,
			published_at datetime DEFAULT NULL,
			last_error text DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY campaign_id (campaign_id),
			KEY account_id (account_id),
			KEY status (status)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Subscribers table (ingest ledger + retry queue).
		// -----------------------------------------------------------------
		$table_subscribers = $wpdb->prefix . 'bcsend_subscribers';
		$sql_subscribers   = "CREATE TABLE $table_subscribers (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(254) NOT NULL,
			first_name varchar(100) DEFAULT NULL,
			last_name varchar(100) DEFAULT NULL,
			source varchar(64) NOT NULL,
			consent_text text DEFAULT NULL,
			ip_address varchar(45) DEFAULT NULL,
			user_agent varchar(500) DEFAULT NULL,
			list_ids_json longtext DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			brevo_contact_id bigint(20) unsigned DEFAULT NULL,
			brevo_response_json longtext DEFAULT NULL,
			retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_retry_at datetime DEFAULT NULL,
			submitted_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			confirmed_at datetime DEFAULT NULL,
			metadata_json longtext DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_email (email),
			KEY idx_source (source),
			KEY idx_status (status),
			KEY idx_next_retry (next_retry_at),
			KEY idx_submitted (submitted_at)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// AI generation jobs table (durable background job ledger).
		// -----------------------------------------------------------------
		$table_ai_jobs = $wpdb->prefix . 'bcsend_ai_jobs';
		$sql_ai_jobs   = "CREATE TABLE $table_ai_jobs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			public_token varchar(64) NOT NULL,
			runner_token varchar(64) NOT NULL,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			job_type varchar(20) NOT NULL,
			provider varchar(20) NOT NULL DEFAULT '',
			requested_model varchar(100) NOT NULL DEFAULT '',
			effective_model varchar(100) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'queued',
			input_json longtext DEFAULT NULL,
			input_hash varchar(64) NOT NULL DEFAULT '',
			result_json longtext DEFAULT NULL,
			provider_job_id varchar(191) NOT NULL DEFAULT '',
			provider_request_id varchar(191) NOT NULL DEFAULT '',
			lock_token varchar(64) NOT NULL DEFAULT '',
			lease_expires_at datetime DEFAULT NULL,
			heartbeat_at datetime DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			started_at datetime DEFAULT NULL,
			completed_at datetime DEFAULT NULL,
			error_code varchar(64) NOT NULL DEFAULT '',
			error_message text DEFAULT NULL,
			fallback_used tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_public_token (public_token),
			KEY idx_campaign (campaign_id),
			KEY idx_user (user_id),
			KEY idx_status (status),
			KEY idx_created (created_at)
		) $charset_collate;";

		// -----------------------------------------------------------------
		// Push device registry (Beacon's own tokens: web push, custom apps,
		// imports; BuddyBoss's table remains a read-only fallback source).
		// -----------------------------------------------------------------
		$table_devices = $wpdb->prefix . 'bcsend_user_devices';
		$sql_devices   = "CREATE TABLE $table_devices (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			token text NOT NULL,
			token_hash char(64) NOT NULL,
			platform varchar(20) NOT NULL DEFAULT 'app',
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_seen_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY idx_token_hash (token_hash),
			KEY idx_user (user_id),
			KEY idx_status_platform (status, platform)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql_campaigns );
		dbDelta( $sql_segments );
		dbDelta( $sql_templates );
		dbDelta( $sql_logs );
		dbDelta( $sql_push );
		dbDelta( $sql_push_history );
		dbDelta( $sql_snippets );
		dbDelta( $sql_email_log );
		dbDelta( $sql_social );
		dbDelta( $sql_subscribers );
		dbDelta( $sql_ai_jobs );
		dbDelta( $sql_devices );
		// The version is saved by the main plugin file, once the tables are really there.
		self::create_own_sending_tables( $charset_collate );
	}

	/**
	 * Set default plugin options.
	 */
	private static function set_default_options() {
		$defaults = array(
			'brevo_api_key'                 => '',
			'anthropic_api_key'             => '',
			'anthropic_model'               => Bcsend_Model_Catalog::default_model( 'anthropic' ),
			'ai_provider'                   => 'anthropic',
			'openai_api_key'                => '',
			'openai_model'                  => Bcsend_Model_Catalog::default_model( 'openai' ),
			'brevo_sender_name'             => get_bloginfo( 'name' ),
			'brevo_sender_email'            => get_option( 'admin_email' ),
			'push_mode'                     => 'auto',
			'firebase_service_account_json' => '',
			'zernio_api_key'                => '',
			'zernio_profile_id'             => '',
			'zernio_webhook_secret'         => '',
			'zernio_webhook_enabled'        => 0,
			'zernio_post_mode'              => 'single',
			'log_retention_days'            => 30,
			'email_log_detail_level'        => 'minimal',
			'default_subscriber_lists'      => array(),
		);

		if ( ! get_option( 'bcsend_settings' ) ) {
			add_option( 'bcsend_settings', $defaults );
		}
	}

	/**
	 * Migrate legacy settings keys to the canonical push_mode key.
	 *
	 * @since 1.1.0
	 */
	private static function migrate_settings() {
		$settings = get_option( 'bcsend_settings', array() );
		$changed  = false;
		$defaults = array(
			'ai_provider'              => 'anthropic',
			'openai_api_key'           => '',
			'openai_model'             => Bcsend_Model_Catalog::default_model( 'openai' ),
			'zernio_api_key'           => '',
			'zernio_profile_id'        => '',
			'zernio_webhook_secret'    => '',
			'zernio_webhook_enabled'   => 0,
			'zernio_post_mode'         => 'single',
			'email_log_detail_level'   => 'minimal',
			'default_subscriber_lists' => array(),
		);

		foreach ( $defaults as $key => $value ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = $value;
				$changed          = true;
			}
		}

		// Migrate push_source → push_mode.
		if ( isset( $settings['push_source'] ) && ! isset( $settings['push_mode'] ) ) {
			$value = $settings['push_source'];
			// Map old values to new.
			if ( 'buddyboss' === $value ) {
				$settings['push_mode'] = 'auto';
			} else {
				$settings['push_mode'] = $value; // 'auto' or 'manual' carry over.
			}
			unset( $settings['push_source'] );
			$changed = true;
		}

		// Migrate push_method → push_mode (even older key).
		if ( isset( $settings['push_method'] ) && ! isset( $settings['push_mode'] ) ) {
			$settings['push_mode'] = 'auto';
			unset( $settings['push_method'] );
			$changed = true;
		}

		foreach ( array( 'zernio_api_key', 'zernio_webhook_secret' ) as $secret_key ) {
			if ( ! empty( $settings[ $secret_key ] ) && ! Bcsend_Encryption::is_encrypted( $settings[ $secret_key ] ) ) {
				$settings[ $secret_key ] = Bcsend_Encryption::encrypt( $settings[ $secret_key ] );
				$changed                 = true;
			}
		}

		if ( $changed ) {
			update_option( 'bcsend_settings', $settings );
		}
	}

	/**
	 * Public wrapper for migrate_settings so it can be called externally.
	 *
	 * @since 1.1.0
	 */
	public static function migrate_settings_public() {
		self::migrate_settings();
	}

	/**
	 * Public wrapper for capability registration so upgrades self-heal.
	 *
	 * @return void
	 */
	public static function register_capabilities_public() {
		self::register_capabilities();
	}

	/**
	 * Ensure campaign schema includes required upgraded columns.
	 *
	 * @since 1.0.0
	 */
	public static function maybe_upgrade_schema_public() {
		global $wpdb;

		$table       = $wpdb->prefix . 'bcsend_campaigns';
		$product_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'product_id' ) );

		if ( empty( $product_col ) ) {
			self::create_tables();
		}

		// v2.0.0: Add send_push column.
		$send_email_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'send_email' ) );

		if ( empty( $send_email_col ) ) {
			self::create_tables();
		}

		$send_push_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'send_push' ) );

		if ( empty( $send_push_col ) ) {
			self::create_tables();
		}

		// v2.0.2: Add reply_to column.
		$reply_to_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'reply_to' ) );

		if ( empty( $reply_to_col ) ) {
			self::create_tables();
		}

		// v2.2.0: Add content_library column.
		$cl_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'content_library' ) );

		if ( empty( $cl_col ) ) {
			self::create_tables();
		}

		$send_social_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'send_social' ) );
		if ( empty( $send_social_col ) ) {
			self::create_tables();
		}

		$push_segment_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'push_segment_id' ) );
		if ( empty( $push_segment_col ) ) {
			self::create_tables();
		}

		$push_target_type_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'push_target_type' ) );
		if ( empty( $push_target_type_col ) ) {
			self::create_tables();
		}

		$social_status_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'social_status' ) );
		if ( empty( $social_status_col ) ) {
			self::create_tables();
		}

		$social_post_mode_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'social_post_mode' ) );
		if ( empty( $social_post_mode_col ) ) {
			self::create_tables();
		}

		// v1.0.6: the Base Template setting became the default template on the
		// Templates screen. Migrate an existing base template into a real
		// template once, and make sure a default template is chosen.
		if ( ! get_option( 'bcsend_default_template_id' ) ) {
			$templates_table = $wpdb->prefix . 'bcsend_templates';
			$settings_row    = get_option( 'bcsend_settings', array() );
			$base_html       = isset( $settings_row['base_template'] ) ? trim( (string) $settings_row['base_template'] ) : '';

			if ( '' !== $base_html ) {
				$wpdb->insert(
					$templates_table,
					array(
						'name'         => __( 'Starter Template (migrated from Base Template)', 'beacon-campaign-sender' ),
						'html_content' => $base_html,
						'plain_text'   => '',
						'thumbnail'    => '',
					),
					array( '%s', '%s', '%s', '%s' )
				);
				if ( $wpdb->insert_id ) {
					update_option( 'bcsend_default_template_id', (int) $wpdb->insert_id );
					unset( $settings_row['base_template'] );
					update_option( 'bcsend_settings', $settings_row );
				}
			} else {
				$newest = (int) $wpdb->get_var( "SELECT id FROM {$templates_table} ORDER BY created_at DESC, id DESC LIMIT 1" );
				if ( $newest ) {
					update_option( 'bcsend_default_template_id', $newest );
				}
			}
		}

		// v1.0.6: push device registry table.
		$devices_table  = $wpdb->prefix . 'bcsend_user_devices';
		$devices_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $devices_table ) );

		if ( empty( $devices_exists ) ) {
			self::create_tables();
		}

		// v1.0.6: AI background jobs table.
		$ai_jobs_table  = $wpdb->prefix . 'bcsend_ai_jobs';
		$ai_jobs_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ai_jobs_table ) );

		if ( empty( $ai_jobs_exists ) ) {
			self::create_tables();
		}

		$email_log_table  = $wpdb->prefix . 'bcsend_email_log';
		$email_log_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $email_log_table ) );

		if ( empty( $email_log_exists ) ) {
			self::create_tables();
		}

		$social_posts_table  = $wpdb->prefix . 'bcsend_social_posts';
		$social_posts_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $social_posts_table ) );

		if ( empty( $social_posts_exists ) ) {
			self::create_tables();
		}

		$link_mode_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$social_posts_table} LIKE %s", 'link_mode' ) );
		if ( empty( $link_mode_col ) ) {
			self::create_tables();
		}

		$link_url_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$social_posts_table} LIKE %s", 'link_url' ) );
		if ( empty( $link_url_col ) ) {
			self::create_tables();
		}

		$link_label_col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$social_posts_table} LIKE %s", 'link_label' ) );
		if ( empty( $link_label_col ) ) {
			self::create_tables();
		}

		$wpdb->query( "UPDATE {$social_posts_table} SET link_mode = 'none' WHERE link_mode IS NULL OR link_mode = ''" );

		$subscribers_table  = $wpdb->prefix . 'bcsend_subscribers';
		$subscribers_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $subscribers_table ) );

		if ( empty( $subscribers_exists ) ) {
			self::create_tables();
		}

		// v1.2.0: runs once per version, and adds whatever table or column is missing.
		self::create_tables();
	}

	/**
	 * Register custom capabilities on the administrator role.
	 */
	private static function register_capabilities() {
		$admin_role = get_role( 'administrator' );

		// No-op when the admin role already carries the caps, so the self-heal
		// on every admin_init stays cheap.
		if ( $admin_role && ! $admin_role->has_cap( 'operate_bcsend_campaigns' ) ) {
			$admin_role->add_cap( 'manage_bcsend' );
			$admin_role->add_cap( 'edit_bcsend_campaigns' );
			$admin_role->add_cap( 'operate_bcsend_campaigns' );
			$admin_role->add_cap( 'view_bcsend_logs' );
		}
	}
}

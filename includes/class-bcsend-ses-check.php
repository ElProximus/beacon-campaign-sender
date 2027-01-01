<?php
/**
 * Regular checks for sites that send through Amazon SES.
 *
 * Every night: does Amazon answer, may this account send, and does it take a
 * real email? Once a week without news: do Amazon's reports still arrive?
 * On Monday morning: is there anything new under To Review?
 *
 * When email does not go out any more, that is an outage: it is checked more
 * often for a day, and people are warned a few times. Everything else that can
 * be wrong is mentioned once.
 *
 * It runs with the plugin's five-minute job, so it needs no schedule of its
 * own. It cannot notice that the whole website or WordPress's timer is down;
 * a stopped timer shows once somebody opens wp-admin.
 *
 * @package Bcsend_Plugin
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Bcsend_Ses_Check
 */
class Bcsend_Ses_Check {

	/**
	 * Option holding the last results.
	 */
	const OPTION = 'bcsend_ses_check';

	/**
	 * Hour of the nightly check, site time.
	 */
	const NIGHT_HOUR = 3;

	/**
	 * Hour of the Monday email, site time.
	 */
	const MONDAY_HOUR = 8;

	/**
	 * Share of the daily limit that counts as nearly used.
	 */
	const QUOTA_SHARE = 0.8;

	/**
	 * Problems with which email does not go out.
	 */
	const SEVERE = array( 'amazon', 'sandbox' );

	/**
	 * When to warn during an outage, in seconds after the first failed check.
	 * With the last one, Beacon goes back to checking once a night.
	 */
	const WARN_AFTER = array( 15 * MINUTE_IN_SECONDS, 4 * HOUR_IN_SECONDS, 8 * HOUR_IN_SECONDS, 16 * HOUR_IN_SECONDS, DAY_IN_SECONDS );

	/**
	 * The five-minute job never comes on the second: this much too early still counts.
	 */
	const EARLY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Most addresses that can get the warnings.
	 */
	const MAX_ADDRESSES = 10;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( Bcsend_Subscriber_Ingest::RETRY_HOOK, array( __CLASS__, 'run' ) );
		add_action( 'bcsend_daily_cleanup', array( 'Bcsend_Reviews', 'prune' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'update_option_bcsend_settings', array( __CLASS__, 'settings_changed' ), 10, 2 );
	}

	/**
	 * Whether any of this site's email goes through Amazon.
	 *
	 * @return bool
	 */
	public static function uses_amazon() {
		$settings = get_option( 'bcsend_settings', array() );

		return 'ses' === bcsend_get_email_provider_slug() || ( ! empty( $settings['smtp_routing_enabled'] ) && 'ses' === bcsend_get_email_provider_slug( 'site' ) );
	}

	/**
	 * Whether the checks are switched on.
	 *
	 * @return bool
	 */
	private static function is_on() {
		$settings = get_option( 'bcsend_settings', array() );

		return self::uses_amazon() && ( ! isset( $settings['ses_checks'] ) || $settings['ses_checks'] );
	}

	/**
	 * Saved results. Times are Unix times, 0 for none.
	 *
	 * Checks: night (last one by the timer), week (last Monday email), at (last one of any kind), problems, note.
	 * Outage: since (first failed check), next (next extra check), mails and pushed (warnings done, see WARN_AFTER), warned (whether anybody got one).
	 * Other problems: seen (since when), told (codes people know about).
	 * Bounce reports: reports_test, reports_tries.
	 *
	 * @return array
	 */
	private static function state() {
		$state = get_option( self::OPTION );
		$state = is_array( $state ) ? $state : array();

		return ( $state && ! isset( $state['since'] ) ? self::upgrade( $state ) : $state ) + array(
			'night'         => 0,
			'week'          => 0,
			'at'            => 0,
			'problems'      => array(),
			'note'          => '',
			'since'         => 0,
			'next'          => 0,
			'mails'         => 0,
			'pushed'        => 0,
			'warned'        => false,
			'seen'          => 0,
			'told'          => array(),
			'reports_test'  => 0,
			'reports_tries' => 0,
		);
	}

	/**
	 * Results saved before outages had a schedule: what was wrong goes on from the last check.
	 *
	 * @param array $state Saved results.
	 * @return array
	 */
	private static function upgrade( $state ) {
		$state += array(
			'at'       => 0,
			'retry'    => 0,
			'problems' => array(),
			'told'     => array(),
		);

		$down           = array_intersect( self::SEVERE, array_keys( $state['problems'] ) );
		$state['since'] = (int) ( $down ? $state['at'] : $state['retry'] );
		$state['next']  = $state['since'] ? $state['since'] + self::WARN_AFTER[0] : 0;
		$state['mails'] = $down && array_intersect( self::SEVERE, $state['told'] ) ? 1 : 0;
		$state['told']  = array_values( array_diff( $state['told'], self::SEVERE ) );
		$state['seen']  = array_diff( array_keys( $state['problems'] ), self::SEVERE ) ? $state['at'] : 0;

		$state['pushed'] = $state['mails'];
		$state['warned'] = (bool) $state['mails'];
		unset( $state['retry'] );

		return $state;
	}

	/**
	 * Whether email does not go out, as far as the last check could tell.
	 *
	 * @param array $state State.
	 * @return bool
	 */
	private static function is_down( $state ) {
		return (bool) array_intersect( self::SEVERE, array_keys( $state['problems'] ) );
	}

	/**
	 * Let only one check work on the saved results at a time, and read them fresh.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;

		if ( '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $wpdb->prefix . self::OPTION ) ) ) {
			return false;
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( self::OPTION, 'options' );

		return true;
	}

	/**
	 * Let the next one in.
	 *
	 * @return void
	 */
	private static function unlock() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . self::OPTION ) );
	}

	/**
	 * Forget everything when the checks no longer apply, and look again soon when the connection was changed because of a problem.
	 *
	 * @param mixed $before Settings before.
	 * @param mixed $after  Settings now.
	 * @return void
	 */
	public static function settings_changed( $before, $after ) {
		if ( ! self::is_on() ) {
			delete_option( self::OPTION );
			return;
		}

		$keys  = array_flip( array( 'ses_access_key', 'ses_secret_key', 'ses_region', 'brevo_sender_email' ) );
		$state = self::state();
		if ( $state['problems'] && array_intersect_key( (array) $before, $keys ) !== array_intersect_key( (array) $after, $keys ) ) {
			$state['next'] = time();
			update_option( self::OPTION, $state );
		}
	}

	/**
	 * When to look again during an outage: every 15 minutes in the first hour, then every hour, after a day only at night.
	 * Counted from the first failed check, so a late or extra check does not move the others.
	 *
	 * @param int $since First failed check, 0 for no outage.
	 * @param int $now   Time of the current check.
	 * @return int Unix time, 0 for the coming night.
	 */
	private static function next_check( $since, $now ) {
		$passed = $now - $since + self::EARLY;
		if ( ! $since || $passed >= DAY_IN_SECONDS ) {
			return 0;
		}

		$step = $passed < HOUR_IN_SECONDS ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS;

		return $since + ( (int) floor( $passed / $step ) + 1 ) * $step;
	}

	/**
	 * The last time it was a certain hour here.
	 *
	 * @param int  $hour   Hour, site time.
	 * @param bool $monday Only on Mondays.
	 * @return int Unix time.
	 */
	private static function last( $hour, $monday = false ) {
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$then = $now->setTime( $hour, 0 );
		if ( $monday ) {
			$then = $then->modify( '-' . ( (int) $now->format( 'N' ) - 1 ) . ' days' );
		}
		if ( $then > $now ) {
			$then = $then->modify( $monday ? '-7 days' : '-1 day' );
		}

		return $then->getTimestamp();
	}

	/**
	 * Do whatever is due. Runs every five minutes.
	 *
	 * @return void
	 */
	public static function run() {
		if ( self::is_on() && self::lock() ) {
			self::run_locked();
			self::unlock();
		}
	}

	/**
	 * The work of run(), once no other check is running.
	 *
	 * @return void
	 */
	private static function run_locked() {
		$state = self::state();
		if ( ! $state['night'] ) {
			// Just switched on: start with the coming night and the coming Monday.
			$state['night'] = time();
			$state['week']  = time();
			update_option( self::OPTION, $state );
			return;
		}

		$now = time();
		if ( $state['next'] ? $now >= $state['next'] - self::EARLY : $state['night'] < self::last( self::NIGHT_HOUR ) ) {
			// Written down before the work, so a crash halfway cannot repeat it every five minutes.
			$state['night'] = $now;
			$state['next']  = self::next_check( $state['since'], $now );
			update_option( self::OPTION, $state );

			$found = self::ask_amazon();
			$state = self::record( $state, $found, $now );
			$state = $found['problems'] ? $state : self::test_reports( $state );
			$state = self::tell( $state, $now );
			update_option( self::OPTION, $state );
		}

		$watched = self::watch_reports( $state );
		if ( $watched !== $state ) {
			// During an outage, only the checks above send messages.
			$state = $watched['problems'] !== $state['problems'] && ! $state['since'] ? self::tell( $watched, $now ) : $watched;
			update_option( self::OPTION, $state );
		}

		if ( $state['week'] < self::last( self::MONDAY_HOUR, true ) ) {
			$state['week'] = time();
			update_option( self::OPTION, $state );
			self::weekly_email();
		}
	}

	/**
	 * The check behind the Check Now button. Whoever pressed it sees the result, so it sends no warning.
	 *
	 * @return array ok and message.
	 */
	public static function check_now() {
		if ( ! self::lock() ) {
			return array(
				'ok'      => false,
				'message' => __( 'A check is running right now. Try again in a minute.', 'beacon-campaign-sender' ),
			);
		}

		$now   = time();
		$found = self::ask_amazon();
		if ( self::is_on() ) {
			update_option( self::OPTION, self::tell( self::record( self::state(), $found, $now ), $now, false ) );
		}
		self::unlock();

		return array(
			'ok'      => ! $found['problems'],
			'message' => $found['problems'] ? implode( ' ', $found['problems'] ) : trim( __( 'Working: Amazon answered and took a test email.', 'beacon-campaign-sender' ) . ' ' . $found['note'] ),
		);
	}

	/**
	 * Ask Amazon how the account stands, and send one real email to its test mailbox.
	 *
	 * @return array problems (code => sentence) and note.
	 */
	private static function ask_amazon() {
		$client   = new Bcsend_Ses_Client();
		$problems = array();
		$note     = '';

		if ( ! $client->is_configured() ) {
			$problems['amazon'] = __( 'The Amazon key is missing or cannot be read. Enter it again.', 'beacon-campaign-sender' );
			return compact( 'problems', 'note' );
		}

		$account = $client->get_account();
		if ( is_wp_error( $account ) ) {
			/* translators: %s: error message */
			$note = sprintf( __( 'Amazon did not say how the account stands: %s', 'beacon-campaign-sender' ), $account->get_error_message() );
			$data = $account->get_error_data();
			if ( 0 === strpos( (string) $data['aws_type'], 'AccessDenied' ) ) {
				$note = __( 'The key may not read the account status, so a review by Amazon or a nearly used limit would not be noticed. Allow ses:GetAccount for it in AWS.', 'beacon-campaign-sender' );
			}
		} else {
			$standing = isset( $account['EnforcementStatus'] ) ? $account['EnforcementStatus'] : '';
			$limit    = isset( $account['SendQuota']['Max24HourSend'] ) ? (float) $account['SendQuota']['Max24HourSend'] : 0;
			$used     = isset( $account['SendQuota']['SentLast24Hours'] ) ? (float) $account['SendQuota']['SentLast24Hours'] : 0;

			if ( 'SHUTDOWN' === $standing || ( isset( $account['SendingEnabled'] ) && ! $account['SendingEnabled'] ) ) {
				$problems['amazon'] = __( 'Amazon has paused sending for this account. The Amazon SES console says why.', 'beacon-campaign-sender' );
			} elseif ( 'PROBATION' === $standing ) {
				$problems['review'] = __( 'Amazon still sends, but has put this account under review. Open the Amazon SES console soon, or sending may be paused.', 'beacon-campaign-sender' );
			}
			if ( isset( $account['ProductionAccessEnabled'] ) && ! $account['ProductionAccessEnabled'] ) {
				$problems['sandbox'] = __( 'Amazon is in test mode: it only delivers to addresses you verified there.', 'beacon-campaign-sender' );
			}
			// A limit of -1 means no limit.
			if ( $limit > 0 && $used >= $limit * self::QUOTA_SHARE ) {
				$problems['quota'] = sprintf(
					/* translators: 1: emails sent, 2: daily limit */
					__( 'The daily limit is nearly used: %1$s of %2$s emails in the last 24 hours. If this happens often, ask Amazon for a higher limit.', 'beacon-campaign-sender' ),
					number_format_i18n( $used ),
					number_format_i18n( $limit )
				);
			}
		}

		if ( ! isset( $problems['amazon'] ) ) {
			$sent = $client->send_test( 'success', 'Beacon nightly check' );
			if ( is_wp_error( $sent ) ) {
				/* translators: %s: error message */
				$problems['amazon'] = sprintf( __( 'Amazon did not take a test email: %s', 'beacon-campaign-sender' ), rtrim( $sent->get_error_message(), '.' ) . '.' );
			}
		}

		return compact( 'problems', 'note' );
	}

	/**
	 * Take over the result of a finished check. The state of the reports has its own test.
	 *
	 * @param array $state State.
	 * @param array $found Result of ask_amazon().
	 * @param int   $now   When the check began.
	 * @return array State.
	 */
	private static function record( $state, $found, $now ) {
		$state['at']       = $now;
		$state['note']     = $found['note'];
		$state['problems'] = $found['problems'] + array_intersect_key( $state['problems'], array( 'reports' => 1 ) );

		if ( self::is_down( $state ) && ! $state['since'] ) {
			$state['since'] = $now;
			$state['next']  = self::next_check( $now, $now );
			if ( $state['reports_tries'] ) {
				// A report that does not come now would prove nothing. The test starts again later.
				$state['reports_test']  = 0;
				$state['reports_tries'] = 0;
			}
		}

		return $state;
	}

	/**
	 * After a week without any report, cause one: a silent connection looks the same as a broken one.
	 *
	 * @param array $state State.
	 * @return array State.
	 */
	private static function test_reports( $state ) {
		$settings = get_option( 'bcsend_settings', array() );
		$heard    = (int) get_option( 'bcsend_ses_reports_on' );
		if ( ! $heard || empty( $settings['ses_topic_arn'] ) || $state['reports_tries'] || max( $heard, $state['reports_test'] ) > time() - WEEK_IN_SECONDS + HOUR_IN_SECONDS ) {
			return $state;
		}

		$client = new Bcsend_Ses_Client();
		if ( ! is_wp_error( $client->send_test( 'bounce', 'Beacon weekly test of bounce reports, please ignore' ) ) ) {
			$state['reports_test']  = time();
			$state['reports_tries'] = 1;
		}

		return $state;
	}

	/**
	 * See whether the report that was caused has arrived.
	 *
	 * @param array $state State.
	 * @return array State.
	 */
	private static function watch_reports( $state ) {
		if ( ! $state['reports_test'] ) {
			return $state;
		}

		if ( (int) get_option( 'bcsend_ses_reports_on' ) >= $state['reports_test'] ) {
			$state['reports_test']  = 0;
			$state['reports_tries'] = 0;
			unset( $state['problems']['reports'] );
			return $state;
		}

		if ( ! $state['reports_tries'] || time() - $state['reports_test'] < HOUR_IN_SECONDS * $state['reports_tries'] ) {
			return $state;
		}

		if ( 1 === $state['reports_tries'] ) {
			$client = new Bcsend_Ses_Client();
			$client->send_test( 'bounce', 'Beacon weekly test of bounce reports, please ignore' );
			$state['reports_tries'] = 2;
			return $state;
		}

		$state['reports_tries']       = 0;
		$state['problems']['reports'] = __( 'Amazon\'s reports about dead addresses and spam complaints do not reach this website any more. Check the SNS topic and its subscription in AWS, then press Test Reports.', 'beacon-campaign-sender' );

		return $state;
	}

	/**
	 * Tell people what they need to know after a check.
	 *
	 * @param array $state State.
	 * @param int   $now   When the check began.
	 * @param bool  $warn  Whether to send warnings. "Works again" is always sent.
	 * @return array State.
	 */
	private static function tell( $state, $now, $warn = true ) {
		$mild = array_values( array_diff( array_keys( $state['problems'] ), self::SEVERE ) );
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		if ( self::is_down( $state ) ) {
			return $warn ? self::warn( $state, $now, $mild, $name ) : $state;
		}

		$warned = $state['warned'];
		$since  = $state['since'];

		$state['since']  = 0;
		$state['next']   = 0;
		$state['mails']  = 0;
		$state['pushed'] = 0;
		$state['warned'] = false;
		$state['seen']   = $mild ? ( $state['seen'] ? $state['seen'] : $now ) : 0;

		if ( $warned || ( $state['told'] && ! $mild ) ) {
			$text = $warned
				/* translators: 1: how long, for example "4 hours", 2: date and time */
				? sprintf( __( 'Email through Amazon works again. It did not work for %1$s, since %2$s.', 'beacon-campaign-sender' ), human_time_diff( $since, $now ), self::when( $since ) )
				: __( 'Beacon checked the connection to Amazon again. The problem it warned you about is gone.', 'beacon-campaign-sender' );
			if ( $warned && 'ses' === bcsend_get_email_provider_slug() ) {
				$text .= "\n\n" . __( 'If a newsletter stopped halfway, press Send Now for it in the Campaign Queue. Beacon goes on with the people who did not get it yet.', 'beacon-campaign-sender' );
			}
			if ( $mild ) {
				$text .= "\n\n" . __( 'Email goes out, but this still needs attention:', 'beacon-campaign-sender' ) . "\n" . implode( "\n", $state['problems'] );
			}
			/* translators: %s: site name */
			$subject = sprintf( __( 'Email works again on %s', 'beacon-campaign-sender' ), $name );
			self::mail( $subject, $text . "\n\n" . self::url() );
			self::push( $subject, $text );
			$state['told'] = $mild;
		} elseif ( $warn && array_diff( $mild, $state['told'] ) ) {
			/* translators: %s: site name */
			$subject = sprintf( __( 'Email problem on %s', 'beacon-campaign-sender' ), $name );
			$text    = __( 'Email goes out, but this needs attention:', 'beacon-campaign-sender' ) . "\n" . implode( "\n", $state['problems'] );

			// The next check tries again, so a copy kept for later would arrive twice.
			Bcsend_Smtp::$keep_failed = false;
			$sent                     = self::mail( $subject, $text . "\n\n" . self::url() );
			Bcsend_Smtp::$keep_failed = true;
			$sent                     = self::push( $subject, $text ) || $sent;
			// Not taken by anybody: try again with the next check. The notice in wp-admin stays anyway.
			$state['told'] = $sent ? $mild : array_values( array_intersect( $state['told'], $mild ) );
			Bcsend_Logger::log( 'ses', 'Email check: ' . implode( ' ', $state['problems'] ), '', 'warning' );
		} else {
			$state['told'] = array_values( array_intersect( $state['told'], $mild ) );
		}

		return $state;
	}

	/**
	 * Send the warning that is due during an outage. After a long sleep only the latest one, and one that nobody took again with the next check.
	 *
	 * @param array  $state State.
	 * @param int    $now   When the check began.
	 * @param array  $mild  Codes of problems that do not stop email.
	 * @param string $name  Site name.
	 * @return array State.
	 */
	private static function warn( $state, $now, $mild, $name ) {
		$passed = $now - $state['since'];
		$due    = 0;
		foreach ( self::WARN_AFTER as $seconds ) {
			$due += $passed + self::EARLY >= $seconds ? 1 : 0;
		}
		if ( $due <= $state['mails'] ) {
			return $state;
		}

		$problem = implode( "\n", $state['problems'] );
		$last    = count( self::WARN_AFTER ) === $due;
		/* translators: %s: site name */
		$subject = sprintf( $due > 1 ? __( 'Email still does not work on %s', 'beacon-campaign-sender' ) : __( 'Email problem on %s', 'beacon-campaign-sender' ), $name );
		$text    = array(
			/* translators: 1: date and time, 2: how long, for example "4 hours" */
			sprintf( __( 'Beacon has not been able to send email through Amazon SES since %1$s (%2$s).', 'beacon-campaign-sender' ), self::when( $state['since'] ), human_time_diff( $state['since'], $now ) ),
			__( 'What is wrong:', 'beacon-campaign-sender' ) . "\n" . $problem,
			__( 'What to do:', 'beacon-campaign-sender' ) . "\n" . ( isset( $state['problems']['amazon'] )
				? __( 'Look in the Amazon SES console for a message about your account, and check the key in Beacon\'s settings. If Amazon just cannot be reached, it often comes back by itself. Press Check Now in the settings to see if it works again:', 'beacon-campaign-sender' )
				: __( 'Ask Amazon for production access in the Amazon SES console. Press Check Now in Beacon\'s settings to see if it works again:', 'beacon-campaign-sender' ) ) . "\n" . self::url(),
			__( 'Until then:', 'beacon-campaign-sender' ) . "\n" . self::meanwhile(),
			$last
				? __( 'It is still not working and needs a person. From now on Beacon only checks once a night. It writes once more, when email works again.', 'beacon-campaign-sender' )
				: __( 'Beacon keeps checking, and writes when email works again.', 'beacon-campaign-sender' ),
		);

		// The next check tries again, so a copy kept for later would arrive twice.
		Bcsend_Smtp::$keep_failed = false;
		$sent                     = self::mail( $subject, implode( "\n\n", $text ), true );
		Bcsend_Smtp::$keep_failed = true;
		if ( $sent ) {
			$state['mails'] = $due;
			$state['told']  = array_values( array_unique( array_merge( $state['told'], $mild ) ) );
		}
		if ( $due > $state['pushed'] ) {
			$sent            = self::push( $subject, $problem ) || $sent;
			$state['pushed'] = $due;
		}
		$state['warned'] = $state['warned'] || $sent;
		Bcsend_Logger::log( 'ses', 'Email check failed: ' . $problem, '', 'error' );

		return $state;
	}

	/**
	 * What happens to email while Amazon does not take it.
	 *
	 * @return string
	 */
	private static function meanwhile() {
		$settings = get_option( 'bcsend_settings', array() );
		$lines    = array();

		if ( empty( $settings['smtp_routing_enabled'] ) || 'ses' !== bcsend_get_email_provider_slug( 'site' ) ) {
			$lines[] = __( 'Website emails such as receipts and password resets do not use Amazon and are not affected.', 'beacon-campaign-sender' );
		} else {
			$lines[] = __( 'Website emails such as receipts and password resets go out through your web host instead. If the host does not take one either, it waits, and Beacon tries it again for about 6 hours. The Email Log shows every one.', 'beacon-campaign-sender' );
		}
		if ( 'ses' === bcsend_get_email_provider_slug() ) {
			$lines[] = __( 'A newsletter that is on its way stops after several tries. When email works again, press Send Now for it in the Campaign Queue, and Beacon goes on with the people who did not get it yet.', 'beacon-campaign-sender' );
		}

		return implode( "\n", $lines );
	}

	/**
	 * A date and time for people.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function when( $time ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Address of the settings.
	 *
	 * @return string
	 */
	private static function url() {
		return admin_url( 'admin.php?page=bcsend-settings&tab=email-service' );
	}

	/**
	 * Sort typed addresses into good and bad ones.
	 *
	 * @param string $typed Addresses, separated by commas or new lines.
	 * @return array Good ones and bad ones.
	 */
	public static function parse_addresses( $typed ) {
		$good = array();
		$bad  = array();
		foreach ( array_filter( array_map( 'trim', preg_split( '/[,;\r\n]+/', (string) $typed ) ) ) as $address ) {
			// Also "Name <address>", as mail programs copy it.
			$email = preg_match( '/<([^<>]+)>$/', $address, $found ) ? trim( $found[1] ) : $address;
			if ( is_email( $email ) ) {
				$good[ strtolower( $email ) ] = $email;
			} else {
				$bad[] = $address;
			}
		}

		return array( array_values( $good ), $bad );
	}

	/**
	 * Who gets the warnings and the Monday email.
	 *
	 * @return array Addresses.
	 */
	private static function addresses() {
		$settings     = get_option( 'bcsend_settings', array() );
		list( $good ) = self::parse_addresses( isset( $settings['ses_alert_emails'] ) ? $settings['ses_alert_emails'] : '' );

		return $good ? array_slice( $good, 0, self::MAX_ADDRESSES ) : array( get_option( 'admin_email' ) );
	}

	/**
	 * Send a message to everybody, one by one: an address that is refused does not stop the others.
	 *
	 * @param string $subject Subject.
	 * @param string $text    Text.
	 * @param bool   $down    Whether Amazon is what failed.
	 * @return bool Whether at least one was taken.
	 */
	private static function mail( $subject, $text, $down = false ) {
		// When Amazon failed and also carries the website's email, the web host sends this one itself.
		$by_host = $down && 'ses' === bcsend_get_email_provider_slug( 'site' );
		$taken   = false;
		foreach ( self::addresses() as $address ) {
			$taken = ( $by_host ? self::mail_by_host( $address, $subject, $text ) : wp_mail( $address, $subject, $text ) ) || $taken;
		}

		return $taken;
	}

	/**
	 * Send a message with the web host's own mail.
	 *
	 * Mail programs compare the From address with the server that sent the email. The host can
	 * only pass for the website's own domain, so Beacon's sender address is used when it is on
	 * that domain, and WordPress's usual address otherwise. The return address is the same one:
	 * left to the host it would name the server, which does not count for DMARC.
	 *
	 * @param string $to      Address.
	 * @param string $subject Subject.
	 * @param string $text    Text.
	 * @return bool
	 */
	private static function mail_by_host( $to, $subject, $text ) {
		$settings = get_option( 'bcsend_settings', array() );
		$site     = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$from     = isset( $settings['brevo_sender_email'] ) ? (string) $settings['brevo_sender_email'] : '';
		$domain   = strtolower( substr( (string) strrchr( $from, '@' ), 1 ) );
		$related  = '' !== $domain && ( $domain === $site || substr( $site, -strlen( '.' . $domain ) ) === '.' . $domain || substr( $domain, -strlen( '.' . $site ) ) === '.' . $site );
		$from     = $related ? $from : 'wordpress@' . $site;
		$name     = ! empty( $settings['brevo_sender_name'] ) ? $settings['brevo_sender_name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer properties.
		$changed    = null;
		$set_sender = static function ( $mailer ) use ( $from, $name, &$changed ) {
			// Another plugin with its own mail server knows better which sender that server takes.
			if ( 'smtp' !== $mailer->Mailer && is_email( $from ) ) {
				$changed = array( $mailer, $mailer->Sender );
				$mailer->setFrom( $from, $name, false );
				$mailer->Sender = $from;
			}
		};

		add_action( 'phpmailer_init', $set_sender, PHP_INT_MAX );
		Bcsend_Smtp::$bypass_once = true;
		$sent                     = wp_mail( $to, $subject, $text );
		remove_action( 'phpmailer_init', $set_sender, PHP_INT_MAX );
		if ( $changed ) {
			// WordPress uses the same mailer again and does not clear this.
			$changed[0]->Sender = $changed[1];
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		if ( ! $sent ) {
			// Some hosts refuse a return address: once more the way WordPress does it.
			Bcsend_Smtp::$bypass_once = true;
			$sent                     = wp_mail( $to, $subject, $text );
		}
		Bcsend_Smtp::$bypass_once = false;

		return $sent;
	}

	/**
	 * Send a message by push to managers who registered a device.
	 *
	 * @param string $subject Subject.
	 * @param string $text    Text.
	 * @return bool Whether a device took it.
	 */
	private static function push( $subject, $text ) {
		$push = new Bcsend_Push_Service();
		$sent = false;
		if ( ! $push->is_configured() ) {
			return $sent;
		}

		$managers = array_filter(
			Bcsend_Push_Manager::resolve_recipients( 'all_users', array() ),
			static function ( $user_id ) {
				return user_can( $user_id, 'manage_bcsend' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			}
		);
		foreach ( Bcsend_Push_Manager::collect_tokens_for_target( 'specific_users', $managers ) as $device ) {
			$sent = true === $push->send_single( $device->device_token, $subject, $text, (int) $device->user_id, self::url(), false, $device->platform ) || $sent;
		}

		return $sent;
	}

	/**
	 * Monday's email, only when there is something new to review.
	 *
	 * @return void
	 */
	private static function weekly_email() {
		$new = count( array_filter( array_column( Bcsend_Reviews::open(), 'is_new' ) ) );
		if ( ! $new ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: number of addresses, 2: site name */
			_n( '%1$d email address to review on %2$s', '%1$d email addresses to review on %2$s', $new, 'beacon-campaign-sender' ),
			$new,
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$text = __( 'Some emails did not arrive. Beacon explains why, and you decide who comes off your list:', 'beacon-campaign-sender' );

		if ( self::mail( $subject, $text . "\n\n" . Bcsend_Reviews::url() ) ) {
			Bcsend_Reviews::mark_told();
		}
	}

	/**
	 * Where things stand, for the settings screen.
	 *
	 * @return array Badge text, badge class and sentence.
	 */
	public static function status() {
		$state = self::state();
		if ( ! $state['at'] && ! $state['problems'] ) {
			return array( __( 'Not checked yet', 'beacon-campaign-sender' ), 'bcsend-status-inactive', self::is_on() ? __( 'The first check runs tonight.', 'beacon-campaign-sender' ) : '' );
		}

		$when = self::last_check( $state );
		if ( $state['problems'] ) {
			return array( __( 'Problem', 'beacon-campaign-sender' ), 'bcsend-status-error', implode( ' ', $state['problems'] ) . ' ' . $when );
		}

		return array( __( 'Working', 'beacon-campaign-sender' ), 'bcsend-status-success', trim( $when . ' ' . $state['note'] ) );
	}

	/**
	 * When it was last checked, and since when something is wrong.
	 *
	 * @param array $state State.
	 * @return string
	 */
	private static function last_check( $state ) {
		$since = $state['since'] ? $state['since'] : $state['seen'];
		/* translators: %s: date and time */
		$text = sprintf( __( 'Last check: %s.', 'beacon-campaign-sender' ), self::when( $state['at'] ? $state['at'] : $state['night'] ) );

		/* translators: %s: date and time */
		return $since ? sprintf( __( 'Since %s.', 'beacon-campaign-sender' ), self::when( $since ) ) . ' ' . $text : $text;
	}

	/**
	 * Notice in wp-admin while something is wrong.
	 *
	 * @return void
	 */
	public static function notice() {
		if ( ! current_user_can( 'manage_bcsend' ) || ! self::is_on() ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Plugin capability registered in Bcsend_Activator.
			return;
		}

		$state = self::state();
		$lines = $state['problems'];
		if ( $lines ) {
			$lines[] = self::last_check( $state );
		}
		if ( $state['night'] && $state['night'] < time() - 2 * DAY_IN_SECONDS ) {
			/* translators: %s: how long ago */
			$lines[] = sprintf( __( 'The nightly check has not run for %s, so WordPress\'s timer (WP-Cron) seems to have stopped. Newsletters wait for it too. Ask your web host to call wp-cron.php every five minutes.', 'beacon-campaign-sender' ), human_time_diff( $state['night'] ) );
		}
		if ( ! $lines ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'Email problem.', 'beacon-campaign-sender' ),
			esc_html( implode( ' ', $lines ) ),
			esc_url( self::url() ),
			esc_html__( 'Open the settings', 'beacon-campaign-sender' )
		);
	}
}

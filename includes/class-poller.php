<?php
/**
 * Cron fallback: checks tracked branches/tags for new commits when webhooks can't reach the site
 * (localhost, staging behind basic auth or a firewall, missed deliveries).
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Poller {

	const HOOK = 'git_pilot_poll';
	const NOW  = 'git_pilot_poll_now';

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::NOW, array( __CLASS__, 'run' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	public static function schedules( $schedules ) {
		$schedules['git_pilot_5min']  = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Every 5 minutes (Git Pilot)',
		);
		$schedules['git_pilot_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes (Git Pilot)',
		);
		return $schedules;
	}

	public static function schedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$interval = Git_Pilot_Store::settings()['poll_interval'];
		if ( 'never' === $interval ) {
			return;
		}
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		wp_schedule_event( time() + 60, $interval, self::HOOK );
	}

	public static function activate() {
		self::schedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::NOW );
	}

	/** Check every package that has polling on. */
	public static function run() {
		foreach ( Git_Pilot_Store::all() as $pkg ) {
			if ( ! Git_Pilot_Deployer::busy( $pkg['id'] ) ) {
				Git_Pilot_Deployer::recover( $pkg );
			}
			if ( ! $pkg['poll'] || 'off' === $pkg['mode'] || '' === $pkg['deployed_sha'] ) {
				continue; // Never auto-install something that was not deployed once by hand.
			}
			self::check( $pkg, 'poll' );
		}
		Git_Pilot_Deployer::follow_folders();
		Git_Pilot_Webhook::connect_all();
		Git_Pilot_Self_Update::auto_now(); // Last, because it can replace the running plugin.
	}

	/** May a new commit be installed without asking? Never replaces a folder that was not deployed from Git before. */
	private static function installs_itself( array $pkg ) {
		return 'auto' === $pkg['mode'] && '' === $pkg['pinned'] && '' !== $pkg['deployed_sha'];
	}

	/** Start the scheduled check now, in the background. */
	public static function start_now() {
		if ( ! wp_next_scheduled( self::NOW ) ) {
			wp_schedule_single_event( time(), self::NOW );
			spawn_cron();
		}
	}

	/**
	 * Look for a new commit and install it when the package updates by itself; else only report it.
	 *
	 * @return array|WP_Error state = latest | installed | available, and a message.
	 */
	public static function check_and_install( array $pkg ) {
		$commit = self::check( $pkg, 'check' );
		if ( is_wp_error( $commit ) ) {
			return $commit;
		}
		if ( null === $commit ) {
			return array( 'state' => 'latest', 'message' => 'up to date' );
		}
		if ( ! self::installs_itself( $pkg ) ) {
			return array( 'state' => 'available', 'message' => 'update available: ' . $commit['short'] . ' ' . $commit['message'] );
		}
		$res = Git_Pilot_Deployer::deploy( $pkg['id'], $commit['sha'], 'check', is_string( $ref = Git_Pilot_Deployer::tracked_ref( $pkg ) ) ? $ref : null );
		return is_wp_error( $res ) ? $res : array( 'state' => 'installed', 'message' => 'installed ' . ( '' !== $res['version'] ? 'version ' . $res['version'] : $commit['short'] ) );
	}

	private static function remember( $id, array $commit ) {
		Git_Pilot_Store::patch(
			$id,
			array(
				'latest_sha'  => $commit['sha'],
				'latest_msg'  => $commit['message'],
				'latest_date' => $commit['date'],
				'checked_at'  => time(),
			)
		);
	}

	/**
	 * Newest commit on what the package tracks, re-checked when older than $max_age seconds.
	 *
	 * @return array Package with fresh latest_* fields (unchanged if the check failed).
	 */
	public static function refresh( array $pkg, $max_age = 900 ) {
		if ( $pkg['checked_at'] && time() - $pkg['checked_at'] < $max_age ) {
			return $pkg;
		}
		$provider = Git_Pilot_Provider::for_package( $pkg, true );
		$ref      = Git_Pilot_Deployer::tracked_ref( $pkg, $provider );
		$commit   = is_wp_error( $ref ) ? $ref : $provider->resolve( $ref );
		if ( is_wp_error( $commit ) ) {
			return $pkg;
		}
		Git_Pilot_Store::follow_rename( $pkg, $provider );
		self::remember( $pkg['id'], $commit );
		if ( $pkg['poll'] && self::installs_itself( $pkg ) && $commit['sha'] !== $pkg['deployed_sha'] ) {
			self::start_now();
		}
		return Git_Pilot_Store::get( $pkg['id'] );
	}

	/**
	 * Is the installed copy the newest one? Returns [ state, label ]:
	 * state = latest | update | unknown | missing.
	 */
	public static function status( array $pkg ) {
		$inst = Git_Pilot_Deployer::installed( $pkg );
		if ( ! $inst ) {
			return array( 'missing', 'not installed' );
		}
		if ( '' === $pkg['latest_sha'] ) {
			return array( 'unknown', 'not checked yet' );
		}
		if ( $pkg['deployed_sha'] ) {
			if ( $pkg['deployed_sha'] === $pkg['latest_sha'] ) {
				return array( 'latest', 'latest' );
			}
		} else {
			// Installed by other means: compare version numbers.
			$rv = Git_Pilot_Deployer::repo_version( $pkg, $pkg['latest_sha'] );
			if ( is_string( $rv ) && '' !== $rv && '' !== $inst['version'] ) {
				if ( version_compare( $rv, $inst['version'], '=' ) ) {
					return array( 'latest', 'latest (same version as repository)' );
				}
				if ( version_compare( $rv, $inst['version'], '<' ) ) {
					return array( 'latest', 'installed is newer than repository (' . $rv . ')' );
				}
			}
		}
		$rv    = Git_Pilot_Deployer::repo_version( $pkg, $pkg['latest_sha'] );
		$label = is_string( $rv ) && '' !== $rv && $rv !== $inst['version']
			? 'update available: ' . $rv . ' (' . substr( $pkg['latest_sha'], 0, 7 ) . ')'
			: 'update available: newer commit ' . substr( $pkg['latest_sha'], 0, 7 );
		return array( 'update', $label );
	}

	/** @return array|WP_Error|null Newest commit if newer than deployed, null if up to date. */
	public static function check( array $pkg, $trigger = 'poll' ) {
		$provider = Git_Pilot_Provider::for_package( $pkg, true );
		$ref      = Git_Pilot_Deployer::tracked_ref( $pkg, $provider );
		if ( is_wp_error( $ref ) ) {
			return $ref;
		}
		$commit = $provider->resolve( $ref );
		if ( is_wp_error( $commit ) ) {
			Git_Pilot_Store::patch( $pkg['id'], array( 'last_error' => $commit->get_error_message() ) );
			return $commit;
		}
		$pkg = Git_Pilot_Store::follow_rename( $pkg, $provider );
		self::remember( $pkg['id'], $commit );
		if ( $commit['sha'] === $pkg['deployed_sha'] ) {
			return null;
		}
		if ( 'poll' === $trigger ) {
			Git_Pilot_Webhook::dispatch( $pkg, $commit['sha'], $ref, 'poll' );
		}
		return $commit;
	}
}

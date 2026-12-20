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

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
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
	}

	/** Check every package that has polling on. */
	public static function run() {
		foreach ( Git_Pilot_Store::all() as $pkg ) {
			if ( ! $pkg['poll'] || 'off' === $pkg['mode'] || '' === $pkg['deployed_sha'] ) {
				continue; // Never auto-install something that was not deployed once by hand.
			}
			self::check( $pkg, 'poll' );
		}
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
		if ( $commit['sha'] === $pkg['deployed_sha'] ) {
			return null;
		}
		if ( 'poll' === $trigger ) {
			Git_Pilot_Webhook::dispatch( $pkg, $commit['sha'], $ref, 'poll' );
		}
		return $commit;
	}
}

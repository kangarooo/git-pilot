<?php
/**
 * Deployment log (last 200 entries) and notifications.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Log {

	const OPTION = 'git_pilot_log';
	const MAX    = 200;

	/**
	 * @param array $entry package, sha, ref, message, trigger, status (ok|error|skipped|pending), detail, seconds.
	 */
	public static function add( array $entry ) {
		$entry = array_merge(
			array(
				'time'    => time(),
				'package' => '',
				'label'   => '',
				'sha'     => '',
				'ref'     => '',
				'message' => '',
				'trigger' => 'manual',
				'status'  => 'ok',
				'detail'  => '',
				'seconds' => 0,
				'user'    => get_current_user_id() ? wp_get_current_user()->user_login : '',
			),
			$entry
		);
		$log = get_site_option( self::OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift( $log, $entry );
		update_site_option( self::OPTION, array_slice( $log, 0, self::MAX ) );
		self::notify( $entry );
	}

	public static function all() {
		$log = get_site_option( self::OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function clear() {
		update_site_option( self::OPTION, array() );
	}

	private static function notify( array $entry ) {
		$settings = Git_Pilot_Store::settings();
		$to       = $settings['notify_email'];
		if ( '' === $to || 'none' === $settings['notify_on'] || 'skipped' === $entry['status'] ) {
			return;
		}
		if ( 'failure' === $settings['notify_on'] && ! in_array( $entry['status'], array( 'error', 'pending' ), true ) ) {
			return;
		}
		$site    = wp_parse_url( home_url(), PHP_URL_HOST );
		$subject = sprintf( '[Git Pilot] %s: %s %s on %s', strtoupper( $entry['status'] ), $entry['label'], substr( $entry['sha'], 0, 7 ), $site );
		$body    = sprintf(
			"Site: %s\nEnvironment: %s\nPackage: %s\nRef: %s\nCommit: %s\nMessage: %s\nTrigger: %s\nDetail: %s\n\nManage: %s",
			home_url(),
			$settings['environment'],
			$entry['label'],
			$entry['ref'],
			$entry['sha'],
			$entry['message'],
			$entry['trigger'],
			$entry['detail'],
			network_admin_url( 'admin.php?page=git-pilot' )
		);
		wp_mail( $to, $subject, $body );
	}
}

<?php
/**
 * Removes Git Pilot settings. Deployed plugins/themes and backups are left in place.
 *
 * @package Git_Pilot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array_keys( (array) get_site_option( 'git_pilot_packages', array() ) ) as $git_pilot_id ) {
	delete_site_option( 'git_pilot_hook_seen_' . $git_pilot_id );
}
foreach ( array( 'git_pilot_packages', 'git_pilot_settings', 'git_pilot_log', 'git_pilot_app_cache', 'git_pilot_folders_caught_up' ) as $option ) {
	delete_site_option( $option );
}
wp_clear_scheduled_hook( 'git_pilot_poll' );

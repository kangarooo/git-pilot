<?php
/**
 * Removes Git Pilot settings. Deployed plugins/themes and backups are left in place.
 *
 * @package Git_Pilot
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'git_pilot_packages', 'git_pilot_settings', 'git_pilot_log', 'git_pilot_app_cache' ) as $option ) {
	delete_site_option( $option );
}
wp_clear_scheduled_hook( 'git_pilot_poll' );

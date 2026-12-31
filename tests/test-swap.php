<?php
/** Replacing a plugin folder: short gap, no leftovers, recovery after a crash. See bootstrap.php. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/bootstrap.php';

$old = WP_PLUGIN_DIR . '/.git-pilot-old-alpha';
$new = WP_PLUGIN_DIR . '/.git-pilot-new-alpha';
$v2  = array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ) );
function has( $dir ) {
	return is_file( $dir . '/alpha.php' );
}

echo "Normal update leaves nothing behind and keeps the backup\n";
$id = fresh();
push( sha( 'b' ), $v2 );
Git_Pilot_Deployer::deploy( $id );
check( 'updated', '2.0', Git_Pilot_Deployer::installed_version( Git_Pilot_Store::get( $id ) ) );
check( 'no temporary folders', array( false, false ), array( file_exists( $old ), file_exists( $new ) ) );
check( 'one backup', 1, count( Git_Pilot_Deployer::backups( Git_Pilot_Store::get( $id ) ) ) );

echo "Server died in the middle of an update: the scheduled check puts the plugin back\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
rename( WP_PLUGIN_DIR . '/alpha', $old );
set_site_transient( 'git_pilot_lock_' . $id, 1, 600 );
Git_Pilot_Poller::run();
check( 'not while an update may still be running', false, has( WP_PLUGIN_DIR . '/alpha' ) );
delete_site_transient( 'git_pilot_lock_' . $id );
Git_Pilot_Poller::run();
check( 'plugin is back', array( true, false ), array( has( WP_PLUGIN_DIR . '/alpha' ), file_exists( $old ) ) );
check( 'still active', array( 'alpha/alpha.php' ), active_here() );

echo "Next update after a crash also recovers, and backs up the old version\n";
$id = fresh();
rename( WP_PLUGIN_DIR . '/alpha', $old );
push( sha( 'b' ), $v2 );
Git_Pilot_Deployer::deploy( $id );
check( 'updated', '2.0', Git_Pilot_Deployer::installed_version( Git_Pilot_Store::get( $id ) ) );
check( 'old version is a backup', 1, count( Git_Pilot_Deployer::backups( Git_Pilot_Store::get( $id ) ) ) );

echo "Broken commit: the installed version is never touched\n";
$id = fresh();
push( sha( 'b' ), array( 'readme.txt' => 'no plugin here' ) );
check( 'refused', true, is_wp_error( Git_Pilot_Deployer::deploy( $id ) ) );
check( 'still installed', array( true, 0 ), array( has( WP_PLUGIN_DIR . '/alpha' ), count( Git_Pilot_Deployer::backups( Git_Pilot_Store::get( $id ) ) ) ) );

finish();

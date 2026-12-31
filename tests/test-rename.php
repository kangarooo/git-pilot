<?php
/**
 * Tests for renamed repositories, main files and folders, against a real WordPress and a fake GitHub.
 *
 *   php tests/test-rename.php /path/to/wordpress
 *
 * Use a throw-away WordPress (single site or network) with Git Pilot active. The tests delete all Git Pilot packages.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
$_SERVER['HTTP_HOST']   = getenv( 'WP_HOST' ) ? getenv( 'WP_HOST' ) : 'localhost';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define( 'WP_ADMIN', true );
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
wp_set_current_user( 1 );

$state_file = tempnam( sys_get_temp_dir(), 'gps' );
$port       = 8000 + wp_rand( 100, 900 );
$server     = proc_open(
	array( PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fake-github.php' ),
	array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ),
	$pipes,
	null,
	array( 'FAKE_GITHUB_STATE' => $state_file )
);
usleep( 500000 );

// Send api.github.com to the fake one with real HTTP, so real redirects are followed.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $port ) {
		global $requests;
		if ( 0 !== strpos( $url, 'https://api.github.com' ) ) {
			return 0 === strpos( $url, 'http://127.0.0.1:' . $port ) ? $pre : new WP_Error( 'offline', 'offline' );
		}
		$requests[] = $url;
		return wp_remote_request( str_replace( 'https://api.github.com', 'http://127.0.0.1:' . $port, $url ), $args );
	},
	10,
	3
);

$failed = 0;
function check( $what, $want, $got ) {
	global $failed;
	if ( $want === $got ) {
		echo "  ok   $what\n";
		return;
	}
	++$failed;
	echo "  FAIL $what\n       want " . wp_json_encode( $want ) . "\n       got  " . wp_json_encode( $got ) . "\n";
}
function plugin_code( $name, $version = '1.0', $extra = '' ) {
	return "<?php\n/**\n * Plugin Name: $name\n * Version: $version\n$extra */\n";
}
function sha( $c ) {
	return str_repeat( $c, 40 );
}
function github( array $changes ) {
	global $state_file, $state;
	$state = array_merge( $state, $changes );
	file_put_contents( $state_file, wp_json_encode( $state ) );
}
/** Clean site with one deployed plugin "alpha" from owner/alpha at commit a. */
function fresh( array $files = array(), array $pkg = array() ) {
	global $state, $wp_filesystem, $requests;
	Git_Pilot_Deployer::filesystem();
	deactivate_plugins( array( 'alpha/alpha.php', 'alpha/beta.php', 'beta/alpha.php', 'beta/beta.php' ), true );
	foreach ( Git_Pilot_Store::all() as $id => $p ) {
		Git_Pilot_Store::delete( $id );
	}
	foreach ( array( 'alpha', 'beta', 'other' ) as $d ) {
		$wp_filesystem->delete( WP_PLUGIN_DIR . '/' . $d, true );
	}
	$wp_filesystem->delete( Git_Pilot_Deployer::backup_root(), true );
	Git_Pilot_Log::clear();
	wp_clean_plugins_cache( true );
	$state = array();
	github(
		array(
			'name'    => 'owner/alpha',
			'old'     => array(),
			'head'    => sha( 'a' ),
			'commits' => array( sha( 'a' ) => $files ? $files : array( 'alpha.php' => plugin_code( 'Alpha' ) ) ),
		)
	);
	$pkg = Git_Pilot_Store::save( array_merge( array( 'slug' => 'alpha', 'repo' => 'owner/alpha' ), $pkg ) );
	$res = Git_Pilot_Deployer::deploy( $pkg['id'] );
	if ( is_wp_error( $res ) ) {
		die( 'setup: ' . $res->get_error_message() . "\n" ); // phpcs:ignore
	}
	$requests = array();
	return $pkg['id'];
}
function push( $sha, array $files, array $more = array() ) {
	global $state;
	github( array_merge( array( 'head' => $sha, 'commits' => $state['commits'] + array( $sha => $files ) ), $more ) );
}
function active_here() {
	return array_values( array_diff( (array) get_option( 'active_plugins', array() ), array( 'git-pilot/git-pilot.php', 'sqlite-database-integration/load.php' ) ) );
}
function details() {
	return implode( ' | ', wp_list_pluck( Git_Pilot_Log::all(), 'detail' ) );
}
function message( $res ) {
	return is_wp_error( $res ) ? $res->get_error_message() : 'no error';
}

/* ---------- repository renamed ---------- */

echo "Renamed repository: a check saves the new link\n";
$id = fresh();
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
$res = Git_Pilot_Poller::check( Git_Pilot_Store::get( $id ), 'check' );
check( 'check still works', null, $res );
check( 'new link saved', 'owner/beta', Git_Pilot_Store::get( $id )['repo'] );
check( 'folder unchanged', 'alpha', Git_Pilot_Store::get( $id )['slug'] );
check( 'written to the log', true, false !== strpos( details(), 'owner/alpha' ) && false !== strpos( details(), 'owner/beta' ) );
$requests = array();
Git_Pilot_Poller::check( Git_Pilot_Store::get( $id ), 'check' );
check( 'next check goes straight to the new address, one request', array( 'https://api.github.com/repos/owner/beta/commits/main' ), $requests );

echo "Renamed repository: opening the package list saves it too\n";
$id = fresh();
github( array( 'name' => 'new-owner/beta', 'old' => array( 'owner/alpha' ) ) );
$p = Git_Pilot_Poller::refresh( Git_Pilot_Store::get( $id ), 0 );
check( 'fresh package returned with new link', 'new-owner/beta', $p['repo'] );

echo "Renamed repository: a deploy saves it and installs\n";
$id = fresh();
push( sha( 'b' ), array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ) ), array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
$res = Git_Pilot_Deployer::deploy( $id );
check( 'deployed', '2.0', is_wp_error( $res ) ? message( $res ) : $res['version'] );
check( 'new link saved', 'owner/beta', Git_Pilot_Store::get( $id )['repo'] );

echo "Poll deploys the new commit of a renamed repository\n";
$id = fresh();
push( sha( 'b' ), array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ) ), array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Poller::run();
check( 'version', '2.0', Git_Pilot_Deployer::installed_version( Git_Pilot_Store::get( $id ) ) );
check( 'new link saved', 'owner/beta', Git_Pilot_Store::get( $id )['repo'] );

echo "Not renamed: nothing changes and no extra request\n";
$id = fresh();
Git_Pilot_Poller::check( Git_Pilot_Store::get( $id ), 'check' );
check( 'one request', 1, count( $requests ) );
check( 'link unchanged', 'owner/alpha', Git_Pilot_Store::get( $id )['repo'] );

/* ---------- main file renamed ---------- */

echo "Main file renamed: plugin stays active\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
check( 'active before', array( 'alpha/alpha.php' ), active_here() );
update_site_option( 'auto_update_plugins', array( 'x/x.php', 'alpha/alpha.php' ) );
push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta', '2.0' ) ) );
$res = Git_Pilot_Deployer::deploy( $id );
check( 'active under the new file', array( 'alpha/beta.php' ), active_here() );
check( 'auto-update choice kept', array( 'x/x.php', 'alpha/beta.php' ), get_site_option( 'auto_update_plugins' ) );
check( 'WordPress finds nothing wrong', array(), array_diff_key( validate_active_plugins(), array( 'git-pilot/git-pilot.php' => 1 ) ) );
check( 'mentioned in the result', true, false !== strpos( is_wp_error( $res ) ? message( $res ) : $res['detail'], 'alpha.php' ) );

echo "Restoring the backup from before the rename keeps it active\n";
$backups = Git_Pilot_Deployer::backups( Git_Pilot_Store::get( $id ) );
check( 'restored', true, Git_Pilot_Deployer::restore_backup( $id, $backups[0]['name'] ) );
check( 'active under the old file', array( 'alpha/alpha.php' ), active_here() );

echo "Main file renamed, plugin was inactive: stays inactive\n";
$id = fresh();
push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta' ) ) );
Git_Pilot_Deployer::deploy( $id );
check( 'inactive', array(), active_here() );

echo "Old main file still exists but is no longer the plugin\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
push( sha( 'b' ), array( 'alpha.php' => "<?php // moved\n", 'beta.php' => plugin_code( 'Beta' ) ) );
Git_Pilot_Deployer::deploy( $id );
check( 'active under the new file', array( 'alpha/beta.php' ), active_here() );

echo "Main file unchanged: active list is not touched\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
push( sha( 'b' ), array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ), 'beta.php' => plugin_code( 'Beta' ) ) );
Git_Pilot_Deployer::deploy( $id );
check( 'still active, extra plugin not', array( 'alpha/alpha.php' ), active_here() );

echo "Unclear which file replaces the old one: do not guess, say so\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta' ), 'gamma.php' => plugin_code( 'Gamma' ) ) );
$res = Git_Pilot_Deployer::deploy( $id );
check( 'nothing switched on by guess', false, (bool) array_intersect( array( 'alpha/beta.php', 'alpha/gamma.php' ), active_here() ) );
check( 'result says to activate by hand', true, false !== strpos( is_wp_error( $res ) ? '' : $res['detail'], 'activate' ) );

/* ---------- rename folder ---------- */

echo "Rename folder: files, backups, active state\n";
$id = fresh();
push( sha( 'b' ), array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ) ) );
Git_Pilot_Deployer::deploy( $id );
activate_plugin( 'alpha/alpha.php' );
update_option( 'uninstall_plugins', array( 'alpha/alpha.php' => 'cb' ) );
check( 'result', true, Git_Pilot_Deployer::rename_folder( $id, 'beta' ) );
check( 'folder moved', array( false, true ), array( is_dir( WP_PLUGIN_DIR . '/alpha' ), is_file( WP_PLUGIN_DIR . '/beta/alpha.php' ) ) );
check( 'package follows', 'beta', Git_Pilot_Store::get( $id )['slug'] );
check( 'backups follow', 1, count( Git_Pilot_Deployer::backups( Git_Pilot_Store::get( $id ) ) ) );
check( 'still active', array( 'beta/alpha.php' ), active_here() );
check( 'uninstall hook kept', array( 'beta/alpha.php' => 'cb' ), get_option( 'uninstall_plugins' ) );
delete_option( 'uninstall_plugins' );
push( sha( 'c' ), array( 'alpha.php' => plugin_code( 'Alpha', '3.0' ) ) );
Git_Pilot_Deployer::deploy( $id );
check( 'next update goes to the new folder', array( '3.0', false ), array( Git_Pilot_Deployer::installed_version( Git_Pilot_Store::get( $id ) ), is_dir( WP_PLUGIN_DIR . '/alpha' ) ) );

echo "Rename folder: refusals leave everything in place\n";
$id = fresh();
wp_mkdir_p( WP_PLUGIN_DIR . '/beta' );
check( 'target exists', true, is_wp_error( Git_Pilot_Deployer::rename_folder( $id, 'beta' ) ) );
rmdir( WP_PLUGIN_DIR . '/beta' );
$two = Git_Pilot_Store::save( array( 'slug' => 'beta', 'repo' => 'owner/two' ) );
check( 'another package uses the name', true, is_wp_error( Git_Pilot_Deployer::rename_folder( $id, 'beta' ) ) );
Git_Pilot_Store::delete( $two['id'] );
foreach ( array( '', 'alpha', '../evil', 'a/b', 'Be ta' ) as $bad ) {
	check( 'bad name "' . $bad . '"', true, is_wp_error( Git_Pilot_Deployer::rename_folder( $id, $bad ) ) );
}
wp_mkdir_p( WP_PLUGIN_DIR . '/other' );
file_put_contents( WP_PLUGIN_DIR . '/other/other.php', plugin_code( 'Other', '1', " * Requires Plugins: alpha\n" ) );
wp_clean_plugins_cache( false );
check( 'another plugin requires this folder name', true, false !== strpos( message( Git_Pilot_Deployer::rename_folder( $id, 'beta' ) ), 'Other' ) );
$theme = Git_Pilot_Store::save( array( 'type' => 'theme', 'slug' => get_option( 'stylesheet' ), 'repo' => 'owner/theme' ) );
check( 'themes', true, is_wp_error( Git_Pilot_Deployer::rename_folder( $theme['id'], 'beta' ) ) );
check( 'nothing moved', array( true, 'alpha' ), array( is_dir( WP_PLUGIN_DIR . '/alpha' ), Git_Pilot_Store::get( $id )['slug'] ) );

echo "Edit form: another folder name does not create a second copy\n";
$id  = fresh();
$old = Git_Pilot_Store::get( $id );
check( 'installed keeps its folder', 'alpha', Git_Pilot_Admin::keep_slug( $old, 'beta' ) );
$wp_filesystem->delete( WP_PLUGIN_DIR . '/alpha', true );
check( 'not installed can change', 'beta', Git_Pilot_Admin::keep_slug( $old, 'beta' ) );

/* ---------- network ---------- */

if ( is_multisite() ) {
	echo "Network: active on one sub-site and network-wide\n";
	$id   = fresh();
	$site = (int) max( get_sites( array( 'fields' => 'ids' ) ) );
	switch_to_blog( $site );
	activate_plugin( 'alpha/alpha.php' );
	restore_current_blog();
	push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta' ) ) );
	Git_Pilot_Deployer::deploy( $id );
	check( 'sub-site follows the file', array( 'alpha/beta.php' ), array_values( get_blog_option( $site, 'active_plugins' ) ) );
	check( 'main site stays off', array(), active_here() );
	Git_Pilot_Deployer::rename_folder( $id, 'beta' );
	check( 'sub-site follows the folder', array( 'beta/beta.php' ), array_values( get_blog_option( $site, 'active_plugins' ) ) );
	update_blog_option( $site, 'active_plugins', array() );
	$id = fresh();
	activate_plugin( 'alpha/alpha.php', '', true );
	push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta' ) ) );
	Git_Pilot_Deployer::deploy( $id );
	check( 'network-active follows the file', array( false, true ), array( is_plugin_active_for_network( 'alpha/alpha.php' ), is_plugin_active_for_network( 'alpha/beta.php' ) ) );
}

fresh();
foreach ( Git_Pilot_Store::all() as $id => $p ) {
	Git_Pilot_Store::delete( $id );
}
proc_terminate( $server );
unlink( $state_file );
echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );

<?php
/**
 * Shared start of the tests: loads a real WordPress and starts a fake GitHub.
 *
 *   php tests/test-rename.php /path/to/wordpress
 *   php tests/test-instant.php /path/to/wordpress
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
		if ( strpos( $url, '://api.wordpress.org' ) ) {
			return array( 'headers' => array(), 'body' => '{"plugins":[],"themes":[],"translations":[],"no_update":[],"offers":[]}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
		}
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
	file_put_contents( $GLOBALS['state_file'] . '.hooks', '[]' );
	Git_Pilot_Store::save_settings( array_merge( Git_Pilot_Store::settings(), array( 'tokens' => array() ) ) );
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

function finish() {
	global $server, $state_file, $failed;
	fresh();
	foreach ( Git_Pilot_Store::all() as $id => $p ) {
		Git_Pilot_Store::delete( $id );
	}
	proc_terminate( $server );
	unlink( $state_file );
	unlink( $state_file . '.hooks' );
	echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
	exit( $failed ? 1 : 0 );
}

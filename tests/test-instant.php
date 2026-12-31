<?php
/** Updates install at once: webhooks, "Check", overlapping pushes, Git Pilot itself. See bootstrap.php. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/bootstrap.php';

function hooks() {
	global $state_file;
	return json_decode( file_get_contents( $state_file . '.hooks' ), true );
}
function save_token() {
	$s                         = Git_Pilot_Store::settings();
	$s['tokens']['github.com'] = Git_Pilot_Crypto::encrypt( 'tok' );
	Git_Pilot_Store::save_settings( $s );
}
function pkg( $id ) {
	return Git_Pilot_Store::get( $id );
}
function version( $id ) {
	return Git_Pilot_Deployer::installed_version( pkg( $id ) );
}
/** What GitHub sends to this site. */
function deliver( $id, array $body, $event = 'push' ) {
	$r = new WP_REST_Request( 'POST', '/git-pilot/v1/hook/' . $id );
	$r->set_body( wp_json_encode( $body ) );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_header( 'X-GitHub-Event', $event );
	$r->set_header( 'X-Hub-Signature-256', 'sha256=' . hash_hmac( 'sha256', $r->get_body(), pkg( $id )['secret'] ) );
	return rest_do_request( $r )->get_data();
}
$v2 = array( 'alpha.php' => plugin_code( 'Alpha', '2.0' ) );

echo "Saving a token sets up webhooks for packages added earlier\n";
$id = fresh();
github( array( 'hooks_allowed' => true ) );
check( 'without a token: nothing tried', array( '', array() ), array( ( Git_Pilot_Webhook::connect_all() || 1 ) ? pkg( $id )['hook_state'] : '', hooks() ) );
save_token();
Git_Pilot_Webhook::connect_all();
check( 'one webhook, this site\'s address', array( Git_Pilot_Webhook::url( pkg( $id ) ) ), wp_list_pluck( wp_list_pluck( hooks(), 'config' ), 'url' ) );
check( 'remembered', 'on', pkg( $id )['hook_state'] );
$requests = array();
Git_Pilot_Webhook::connect_all();
check( 'not asked again', array(), $requests );

echo "Scheduled check connects packages by itself after this update\n";
$id = fresh();
github( array( 'hooks_allowed' => true ) );
save_token();
Git_Pilot_Poller::run();
check( 'webhook made', 1, count( hooks() ) );

echo "Repository where the token may not add webhooks\n";
$id = fresh();
save_token();
Git_Pilot_Webhook::connect_all();
check( 'reason remembered', true, false !== strpos( pkg( $id )['hook_state'], 'may not add webhooks' ) );
$requests = array();
Git_Pilot_Webhook::connect_all();
check( 'not retried on every check', array(), $requests );
github( array( 'hooks_allowed' => true ) );
Git_Pilot_Webhook::connect_all( true );
check( 'retried on request', 'on', pkg( $id )['hook_state'] );

echo "Packages with auto-pull off get no webhook\n";
$id = fresh( array(), array( 'mode' => 'off' ) );
github( array( 'hooks_allowed' => true ) );
save_token();
Git_Pilot_Webhook::connect_all( true );
check( 'none', array(), hooks() );

echo "Push is installed during the webhook call\n";
$id = fresh();
push( sha( 'b' ), $v2 );
check( 'not seen before', 0, Git_Pilot_Webhook::seen( $id ) );
$res = deliver( $id, array( 'ref' => 'refs/heads/main', 'after' => sha( 'b' ) ) );
check( 'deployed', array( 'deployed', '2.0' ), array( $res['status'], version( $id ) ) );
check( 'contact remembered', true, Git_Pilot_Webhook::seen( $id ) > time() - 60 );

echo "Second push while the first is still installing is not lost\n";
$id   = fresh();
push( sha( 'b' ), $v2 );
$once = static function () use ( $id, &$once, &$second ) {
	remove_action( 'git_pilot_flush_caches', $once );
	push( sha( 'c' ), array( 'alpha.php' => plugin_code( 'Alpha', '3.0' ) ) );
	$second = deliver( $id, array( 'ref' => 'refs/heads/main', 'after' => sha( 'c' ) ) );
};
add_action( 'git_pilot_flush_caches', $once );
deliver( $id, array( 'ref' => 'refs/heads/main', 'after' => sha( 'b' ) ) );
check( 'second is queued, not an error', 'queued', isset( $second['status'] ) ? $second['status'] : $second );
check( 'newest version installed', '3.0', version( $id ) );

echo "\"Check\" installs\n";
$id = fresh();
push( sha( 'b' ), $v2 );
$res = Git_Pilot_Poller::check_and_install( pkg( $id ) );
check( 'installed', array( 'installed', '2.0' ), array( is_array( $res ) ? $res['state'] : $res, version( $id ) ) );
check( 'second time up to date', 'latest', Git_Pilot_Poller::check_and_install( pkg( $id ) )['state'] );
foreach ( array( array( 'mode' => 'approve' ), array( 'mode' => 'off' ), array( 'pinned' => sha( 'a' ) ) ) as $hold ) {
	$id = fresh( array(), $hold );
	push( sha( 'b' ), $v2 );
	$res = Git_Pilot_Poller::check_and_install( pkg( $id ) );
	check( 'only reported with ' . key( $hold ) . ' ' . substr( current( $hold ), 0, 7 ), array( 'available', '1.0' ), array( $res['state'], version( $id ) ) );
}
$id = fresh();
Git_Pilot_Store::patch( $id, array( 'deployed_sha' => '' ) );
push( sha( 'b' ), $v2 );
Git_Pilot_Poller::check_and_install( pkg( $id ) );
check( 'never replaces a folder not deployed from Git before', '1.0', version( $id ) );

echo "Package list finds a new commit: install starts in the background\n";
$id = fresh();
wp_clear_scheduled_hook( Git_Pilot_Poller::NOW );
Git_Pilot_Poller::refresh( pkg( $id ), 0 );
check( 'nothing new, nothing queued', false, wp_next_scheduled( Git_Pilot_Poller::NOW ) );
push( sha( 'b' ), $v2 );
Git_Pilot_Poller::refresh( pkg( $id ), 0 );
check( 'queued for now', true, wp_next_scheduled( Git_Pilot_Poller::NOW ) <= time() && wp_next_scheduled( Git_Pilot_Poller::NOW ) > 0 );
do_action( Git_Pilot_Poller::NOW );
check( 'installed', '2.0', version( $id ) );
wp_clear_scheduled_hook( Git_Pilot_Poller::NOW );

echo "Git Pilot itself\n";
$id = fresh();
github( array( 'name' => 'kangarooo/git-pilot', 'head' => sha( 'd' ), 'commits' => array( sha( 'd' ) => array( 'git-pilot.php' => plugin_code( 'Git Pilot', '99.0' ) ) ) ) );
$offered = 0;
add_filter( 'auto_update_plugin', $spy = static function ( $u, $item ) use ( &$offered ) {
	$offered += isset( $item->new_version ) && '99.0' === $item->new_version ? 1 : 0;
	return false; // Do not really replace the plugin under test.
}, 99, 2 );
add_filter( 'automatic_updates_is_vcs_checkout', '__return_false' );
set_site_transient( Git_Pilot_Self_Update::TRANSIENT, array( 'version' => GIT_PILOT_VERSION, 'sha' => sha( 'a' ), 'message' => '', 'date' => '', 'auth' => false, 'checked' => time() - 1000 ), HOUR_IN_SECONDS );
delete_site_transient( 'git_pilot_self_tried' );
Git_Pilot_Self_Update::auto_now();
check( 'update handed to WordPress at once', true, $offered > 0 );
$offered = 0;
Git_Pilot_Self_Update::auto_now();
check( 'same version not tried over and over', 0, $offered );
delete_site_transient( 'git_pilot_self_tried' );
Git_Pilot_Store::save_settings( array_merge( Git_Pilot_Store::settings(), array( 'self_update' => 'off' ) ) );
Git_Pilot_Self_Update::auto_now();
check( 'not when switched off', 0, $offered );
Git_Pilot_Store::save_settings( array_merge( Git_Pilot_Store::settings(), array( 'self_update' => 'on' ) ) );
Git_Pilot_Self_Update::clear();
delete_site_transient( 'git_pilot_self_tried' );
delete_site_transient( 'update_plugins' );

finish();

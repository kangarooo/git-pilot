<?php
/** Renamed repositories, main files and folders. See bootstrap.php. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
require __DIR__ . '/bootstrap.php';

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

/* ---------- folder follows the repository ---------- */

function on_disk() {
	return array( is_dir( WP_PLUGIN_DIR . '/alpha' ), is_dir( WP_PLUGIN_DIR . '/beta' ) );
}

echo "Folder named after the repository follows its new name at the next scheduled check\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Poller::run();
check( 'link and folder', array( 'owner/beta', 'beta' ), array( Git_Pilot_Store::get( $id )['repo'], Git_Pilot_Store::get( $id )['slug'] ) );
check( 'moved', array( false, true ), on_disk() );
check( 'still active', array( 'beta/alpha.php' ), active_here() );

echo "A pull of a renamed repository renames the folder when it is done\n";
$id = fresh();
activate_plugin( 'alpha/alpha.php' );
push( sha( 'b' ), array( 'beta.php' => plugin_code( 'Beta', '2.0' ) ), array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
wp_clear_scheduled_hook( Git_Pilot_Poller::NOW );
Git_Pilot_Deployer::deploy( $id );
check( 'started in the background', true, (bool) wp_next_scheduled( Git_Pilot_Poller::NOW ) );
do_action( Git_Pilot_Poller::NOW );
wp_clear_scheduled_hook( Git_Pilot_Poller::NOW );
check( 'new version in the new folder', array( false, true, '2.0' ), array_merge( on_disk(), array( Git_Pilot_Deployer::installed_version( Git_Pilot_Store::get( $id ) ) ) ) );
check( 'active with new folder and new file', array( 'beta/beta.php' ), active_here() );

echo "Folder with a name of its own stays\n";
$id = fresh();
Git_Pilot_Deployer::rename_folder( $id, 'other' );
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Poller::run();
check( 'link new, folder kept', array( 'owner/beta', 'other' ), array( Git_Pilot_Store::get( $id )['repo'], Git_Pilot_Store::get( $id )['slug'] ) );

echo "Only the owner changed: folder stays\n";
$id = fresh();
github( array( 'name' => 'new-owner/alpha', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Poller::run();
check( 'link new, folder kept', array( 'new-owner/alpha', 'alpha' ), array( Git_Pilot_Store::get( $id )['repo'], Git_Pilot_Store::get( $id )['slug'] ) );

echo "New folder name is taken: nothing breaks, reason in the log, not retried\n";
$id = fresh();
wp_mkdir_p( WP_PLUGIN_DIR . '/beta' );
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Poller::run();
check( 'old folder kept', 'alpha', Git_Pilot_Store::get( $id )['slug'] );
check( 'reason logged', 1, substr_count( details(), 'already exists' ) );
Git_Pilot_Poller::run();
check( 'once', 1, substr_count( details(), 'already exists' ) );

echo "Repository renamed while an older Git Pilot (1.14, 1.15) was installed\n";
$id = fresh();
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Store::patch( $id, array( 'repo' => 'owner/beta' ) );
Git_Pilot_Log::add( array( 'package' => $id, 'message' => 'Repository renamed', 'trigger' => 'rename', 'detail' => 'Repository link changed from owner/alpha to owner/beta, as the git host reported. The folder on this site stays "alpha".' ) );
delete_site_option( 'git_pilot_folders_caught_up' );
Git_Pilot_Deployer::follow_folders();
check( 'folder catches up', array( 'beta', false, true ), array_merge( array( Git_Pilot_Store::get( $id )['slug'] ), on_disk() ) );
Git_Pilot_Deployer::rename_folder( $id, 'alpha' );
Git_Pilot_Deployer::follow_folders();
check( 'a later choice by hand is kept', 'alpha', Git_Pilot_Store::get( $id )['slug'] );

echo "New link was typed in by hand in an older Git Pilot: the deploy log still knows the old name\n";
$id = fresh();
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
Git_Pilot_Store::patch( $id, array( 'repo' => 'owner/beta' ) );
delete_site_option( 'git_pilot_folders_caught_up' );
Git_Pilot_Deployer::follow_folders();
check( 'folder catches up', 'beta', Git_Pilot_Store::get( $id )['slug'] );
$id = fresh();
Git_Pilot_Store::patch( $id, array( 'repo' => 'owner/unrelated' ) );
delete_site_option( 'git_pilot_folders_caught_up' );
Git_Pilot_Deployer::follow_folders();
check( 'not when it is another repository', 'alpha', Git_Pilot_Store::get( $id )['slug'] );
check( 'dots in repository names', 'astravitapro-voice', Git_Pilot_Store::folder_after_move( array_merge( Git_Pilot_Store::package_defaults(), array( 'slug' => 'astravitapro-vote', 'repo' => 'kangarooo/astravita.pro-vote' ) ), 'kangarooo/astravita.pro-voice' ) );

echo "New link typed in by hand\n";
$id  = fresh();
$old = Git_Pilot_Store::get( $id );
github( array( 'name' => 'owner/beta', 'old' => array( 'owner/alpha' ) ) );
check( 'same repository under its new name', 'beta', Git_Pilot_Store::folder_after_move( $old, 'owner/beta', true ) );
check( 'a different repository', '', Git_Pilot_Store::folder_after_move( $old, 'owner/else', true ) );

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

finish();

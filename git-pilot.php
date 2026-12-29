<?php
/**
 * Plugin Name:       Git Pilot
 * Plugin URI:        https://github.com/kangarooo/git-pilot
 * Description:       Deploy plugins and themes from GitHub, GitLab, Bitbucket and Gitea/Forgejo. Public repos need no login, private repos use a token or a "connect with code" sign-in. Auto-pull on push (signed webhooks + polling fallback), pick any commit, tag or branch, pin versions, one-click rollback and staging/production branch mapping. Free, no paid tier.
 * Version:           1.13.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Git Pilot contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       git-pilot
 * GitHub Plugin URI: kangarooo/git-pilot
 */

defined( 'ABSPATH' ) || exit;

define( 'GIT_PILOT_VERSION', '1.13.0' );
define( 'GIT_PILOT_FILE', __FILE__ );
if ( ! defined( 'GIT_PILOT_GITHUB_CLIENT_ID' ) ) {
	// Public Client ID of Git Pilot's own GitHub OAuth App (Device Flow on). Not a secret. Empty = not registered yet.
	define( 'GIT_PILOT_GITHUB_CLIENT_ID', '' );
}
define( 'GIT_PILOT_DIR', plugin_dir_path( __FILE__ ) );

require_once GIT_PILOT_DIR . 'includes/class-crypto.php';
require_once GIT_PILOT_DIR . 'includes/class-store.php';
require_once GIT_PILOT_DIR . 'includes/class-log.php';
require_once GIT_PILOT_DIR . 'includes/class-provider.php';
require_once GIT_PILOT_DIR . 'includes/class-deployer.php';
require_once GIT_PILOT_DIR . 'includes/class-webhook.php';
require_once GIT_PILOT_DIR . 'includes/class-poller.php';
require_once GIT_PILOT_DIR . 'includes/class-device-flow.php';
require_once GIT_PILOT_DIR . 'includes/class-github-app.php';
require_once GIT_PILOT_DIR . 'includes/class-self-update.php';
require_once GIT_PILOT_DIR . 'includes/class-admin.php';
require_once GIT_PILOT_DIR . 'includes/class-bulk.php';

register_activation_hook( __FILE__, array( 'Git_Pilot_Poller', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Git_Pilot_Poller', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		Git_Pilot_Webhook::init();
		Git_Pilot_Poller::init();
		Git_Pilot_Self_Update::init();
		if ( is_admin() ) {
			Git_Pilot_Admin::init();
			Git_Pilot_Bulk::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once GIT_PILOT_DIR . 'includes/class-cli.php';
			WP_CLI::add_command( 'git-pilot', 'Git_Pilot_CLI' );
		}
	}
);

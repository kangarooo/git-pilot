<?php
/**
 * WP-CLI: wp git-pilot <list|add|deploy|commits|pin|unpin|check|backups|restore|rename-folder|export|import>
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_CLI {

	private function find( $key ) {
		foreach ( Git_Pilot_Store::all() as $p ) {
			if ( $p['id'] === $key || $p['slug'] === $key ) {
				return $p;
			}
		}
		WP_CLI::error( "No package with id or folder '$key'." );
	}

	/**
	 * List linked packages.
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml. Default table.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = array();
		foreach ( Git_Pilot_Store::all() as $p ) {
			$rows[] = array(
				'id'       => $p['id'],
				'type'     => $p['type'],
				'slug'     => $p['slug'],
				'repo'     => $p['provider'] . ':' . $p['repo'],
				'tracks'   => 'tag' === $p['track'] ? 'newest tag' : Git_Pilot_Store::branch_for( $p ),
				'version'  => Git_Pilot_Deployer::installed_version( $p ),
				'updated'  => $p['deployed_at'] ? wp_date( 'Y-m-d H:i', $p['deployed_at'] ) : '',
				'status'   => Git_Pilot_Poller::status( Git_Pilot_Poller::refresh( $p ) )[1],
				'deployed' => substr( $p['deployed_sha'], 0, 7 ),
				'mode'     => $p['mode'] . ( $p['pinned'] ? ' (pinned)' : '' ),
				'pending'  => substr( $p['pending_sha'], 0, 7 ),
			);
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'id', 'type', 'slug', 'version', 'updated', 'status', 'repo', 'tracks', 'deployed', 'mode', 'pending' ) );
	}

	/**
	 * Link a repository.
	 *
	 * <url>
	 * : Repository URL, e.g. https://github.com/owner/plugin
	 *
	 * [--type=<type>]
	 * : plugin, theme or auto. Default auto (detected from the repository).
	 *
	 * [--slug=<folder>]
	 * : Folder name. Default: repository name.
	 *
	 * [--branch=<branch>]
	 * : Branch to track. Default: the repository's main branch.
	 *
	 * [--subdir=<path>]
	 * : Folder inside the repository.
	 *
	 * [--token=<token>]
	 * : Access token for a private repository.
	 *
	 * [--mode=<mode>]
	 * : auto, approve or off. Default auto.
	 *
	 * [--tags]
	 * : Deploy the newest tag instead of a branch.
	 *
	 * [--deploy]
	 * : Deploy right away.
	 */
	public function add( $args, $assoc ) {
		$in = array(
			'repo_url' => $args[0],
			'type'     => isset( $assoc['type'] ) ? $assoc['type'] : 'auto',
			'slug'     => isset( $assoc['slug'] ) ? $assoc['slug'] : '',
			'branch'   => isset( $assoc['branch'] ) ? $assoc['branch'] : 'main',
			'subdir'   => isset( $assoc['subdir'] ) ? $assoc['subdir'] : '',
			'mode'     => isset( $assoc['mode'] ) ? $assoc['mode'] : 'auto',
			'track'    => isset( $assoc['tags'] ) ? 'tag' : 'branch',
			'poll'     => 1,
		);
		$pkg = array_merge( Git_Pilot_Store::package_defaults(), Git_Pilot_Admin::sanitize_package( $in ) );
		if ( ! empty( $assoc['token'] ) ) {
			$pkg['token'] = Git_Pilot_Crypto::encrypt( $assoc['token'] );
		}
		if ( empty( $assoc['branch'] ) ) {
			$main = Git_Pilot_Provider::for_package( $pkg, true )->default_branch();
			if ( ! is_wp_error( $main ) ) {
				$pkg['branch'] = $main;
			}
		}
		$auto = 'auto' === $pkg['type'];
		$note = Git_Pilot_Admin::resolve_type( $pkg );
		if ( '' !== $note ) {
			WP_CLI::warning( trim( $note ) );
		} elseif ( $auto ) {
			WP_CLI::log( 'Detected: ' . $pkg['type'] );
		}
		$pkg = Git_Pilot_Store::save( $pkg );
		if ( ! empty( $assoc['token'] ) ) {
			Git_Pilot_Self_Update::token_added();
		}
		WP_CLI::success( sprintf( 'Linked %s as %s %s (id %s).', $pkg['repo'], $pkg['type'], $pkg['slug'], $pkg['id'] ) );
		WP_CLI::log( 'Webhook URL: ' . Git_Pilot_Webhook::url( $pkg ) );
		WP_CLI::log( 'Secret:      ' . $pkg['secret'] );
		if ( isset( $assoc['deploy'] ) ) {
			$this->deploy( array( $pkg['id'] ), array() );
		}
	}

	/**
	 * Deploy the tracked branch/tag, or a given commit, tag or branch.
	 *
	 * <package>
	 * : Package id or folder name.
	 *
	 * [--ref=<ref>]
	 * : Commit SHA, tag or branch.
	 *
	 * [--pin]
	 * : Keep this version until unpinned.
	 */
	public function deploy( $args, $assoc ) {
		$p   = $this->find( $args[0] );
		$res = Git_Pilot_Deployer::deploy( $p['id'], isset( $assoc['ref'] ) ? $assoc['ref'] : null, 'cli' );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		Git_Pilot_Store::patch( $p['id'], array( 'pinned' => isset( $assoc['pin'] ) ? $res['sha'] : '' ) );
		WP_CLI::success( sprintf( 'Deployed %s %s (%s). %s%s', substr( $res['sha'], 0, 7 ), $res['message'], $res['ref'], $res['detail'], isset( $assoc['pin'] ) ? ' Pinned.' : '' ) );
	}

	/**
	 * Show recent commits.
	 *
	 * <package>
	 * : Package id or folder name.
	 *
	 * [--branch=<branch>]
	 * : Branch. Default: the tracked branch.
	 *
	 * [--limit=<n>]
	 * : How many. Default 15.
	 */
	public function commits( $args, $assoc ) {
		$p    = $this->find( $args[0] );
		$list = Git_Pilot_Provider::for_package( $p, true )->commits( isset( $assoc['branch'] ) ? $assoc['branch'] : Git_Pilot_Store::branch_for( $p ), isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 15 );
		if ( is_wp_error( $list ) ) {
			WP_CLI::error( $list->get_error_message() );
		}
		foreach ( $list as &$c ) {
			$c['running'] = $c['sha'] === $p['deployed_sha'] ? '*' : '';
		}
		WP_CLI\Utils\format_items( 'table', $list, array( 'running', 'short', 'message', 'author', 'date' ) );
	}

	/**
	 * Pin a package to the commit it runs now.
	 *
	 * <package>
	 * : Package id or folder name.
	 */
	public function pin( $args ) {
		$p = $this->find( $args[0] );
		Git_Pilot_Store::patch( $p['id'], array( 'pinned' => $p['deployed_sha'] ) );
		WP_CLI::success( 'Pinned.' );
	}

	/**
	 * Unpin a package.
	 *
	 * <package>
	 * : Package id or folder name.
	 */
	public function unpin( $args ) {
		$p = $this->find( $args[0] );
		Git_Pilot_Store::patch( $p['id'], array( 'pinned' => '' ) );
		WP_CLI::success( 'Unpinned.' );
	}

	/**
	 * Check all packages for new commits (and deploy them where auto-pull is on).
	 */
	public function check() {
		foreach ( Git_Pilot_Store::all() as $p ) {
			$res = Git_Pilot_Poller::check( $p, 'cli-check' );
			if ( is_wp_error( $res ) ) {
				WP_CLI::warning( $p['slug'] . ': ' . $res->get_error_message() );
			} else {
				WP_CLI::log( $p['slug'] . ': ' . ( null === $res ? 'up to date' : 'new commit ' . $res['short'] . ' ' . $res['message'] ) );
			}
		}
	}

	/**
	 * List local backups.
	 *
	 * <package>
	 * : Package id or folder name.
	 */
	public function backups( $args ) {
		$p = $this->find( $args[0] );
		WP_CLI\Utils\format_items( 'table', Git_Pilot_Deployer::backups( $p ), array( 'name', 'sha' ) );
	}

	/**
	 * Restore a local backup.
	 *
	 * <package>
	 * : Package id or folder name.
	 *
	 * <backup>
	 * : Backup name from `wp git-pilot backups`.
	 */
	public function restore( $args ) {
		$p   = $this->find( $args[0] );
		$res = Git_Pilot_Deployer::restore_backup( $p['id'], $args[1] );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Restored.' );
	}

	/**
	 * Rename the folder of an installed plugin; its backups and active state follow.
	 *
	 * <package>
	 * : Package id or folder name.
	 *
	 * <folder>
	 * : New folder name.
	 *
	 * @subcommand rename-folder
	 */
	public function rename_folder( $args ) {
		$p   = $this->find( $args[0] );
		$res = Git_Pilot_Deployer::rename_folder( $p['id'], $args[1] );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Renamed %s to %s.', $p['slug'], $args[1] ) );
	}

	/**
	 * Check GitHub for a newer Git Pilot and install it.
	 *
	 * [--check-only]
	 * : Only report, do not install.
	 *
	 * @subcommand self-update
	 */
	public function self_update( $args, $assoc ) {
		$remote = Git_Pilot_Self_Update::check_now();
		if ( is_wp_error( $remote ) ) {
			WP_CLI::error( $remote->get_error_message() );
		}
		WP_CLI::log( sprintf( 'Installed %s, newest %s (%s). Self-update is %s.', GIT_PILOT_VERSION, $remote['version'], substr( $remote['sha'], 0, 7 ), Git_Pilot_Self_Update::enabled() ? 'on' : 'off' ) );
		if ( isset( $assoc['check-only'] ) || ! version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			return;
		}
		$res = Git_Pilot_Self_Update::update_now(); // Works with self-update off and without a token.
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}
		WP_CLI::success( 'Git Pilot updated to ' . $res . '.' );
	}

	/**
	 * Print the package list as JSON (no tokens).
	 */
	public function export() {
		WP_CLI::line( wp_json_encode( array( 'git_pilot' => 1, 'packages' => Git_Pilot_Store::export() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Import a package list exported from another site.
	 *
	 * <file>
	 * : JSON file.
	 */
	public function import( $args ) {
		$data = json_decode( (string) file_get_contents( $args[0] ), true ); // phpcs:ignore
		if ( ! isset( $data['packages'] ) ) {
			WP_CLI::error( 'Not a Git Pilot export.' );
		}
		WP_CLI::success( sprintf( 'Imported %d package(s).', Git_Pilot_Store::import( $data['packages'] ) ) );
	}
}

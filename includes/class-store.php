<?php
/**
 * Package and settings storage. Uses site options so one config covers a whole multisite network
 * (plugins and themes folders are shared across the network).
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Store {

	const PACKAGES = 'git_pilot_packages';
	const SETTINGS = 'git_pilot_settings';

	/** Default package fields. */
	public static function package_defaults() {
		return array(
			'id'            => '',
			'type'          => 'plugin',   // plugin | theme.
			'slug'          => '',         // Folder name in wp-content/plugins or themes.
			'provider'      => 'github',   // github | gitlab | bitbucket | gitea.
			'host'          => '',         // Empty = provider's cloud host; set for self-hosted.
			'repo'          => '',         // owner/name (GitLab: group/subgroup/name).
			'subdir'        => '',         // Optional folder inside the repo (monorepos).
			'track'         => 'branch',   // branch | tag (newest tag / release).
			'branch'        => 'main',
			'env_branches'  => array(),    // environment => branch, e.g. staging => develop.
			'token'         => '',         // Encrypted. Empty = public repo / use global token.
			'secret'        => '',         // Webhook secret.
			'mode'          => 'auto',     // auto | approve | off  (what to do when a push arrives).
			'poll'          => true,       // Cron fallback that checks for new commits.
			'pinned'        => '',         // Commit SHA the package is pinned to.
			'keep_backups'  => 3,
			'activate'      => false,      // Activate plugin after its first install.
			'deployed_sha'  => '',
			'deployed_ref'  => '',
			'deployed_msg'  => '',
			'deployed_at'   => 0,
			'pending_sha'   => '',
			'pending_ref'   => '',
			'pending_msg'   => '',
			'last_error'    => '',
			'latest_sha'    => '',         // Newest commit on the tracked branch/tag at the last check.
			'latest_msg'    => '',
			'latest_date'   => '',
			'checked_at'    => 0,
			'folder_todo'   => '',         // New folder name to move the plugin to, after its repository was renamed.
			'hook_state'    => '',         // '' = webhook not tried yet, 'on' = set up at the git host, else why not.
		);
	}

	public static function settings() {
		$defaults = array(
			'environment'   => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'poll_interval' => 'git_pilot_15min',
			'notify_email'  => '',
			'notify_on'     => 'failure',  // none | failure | all.
			'github_client' => '',         // OAuth App client ID for the device-code sign-in.
			'tokens'        => array(),    // host => encrypted token (account-wide tokens).
			'gitlab_host'   => '',         // Self-hosted GitLab from the GitLab tab; '' = gitlab.com.
			'github_apps'   => array(),    // One-click GitHub connections, see Git_Pilot_GitHub_App.
			'self_update'   => 'on', // on | off: keep Git Pilot itself updated (older versions also saved when_token = on).
		);
		$saved = get_site_option( self::SETTINGS, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	public static function save_settings( array $settings ) {
		update_site_option( self::SETTINGS, $settings );
	}

	public static function all() {
		$list = get_site_option( self::PACKAGES, array() );
		if ( ! is_array( $list ) ) {
			return array();
		}
		foreach ( $list as $id => $pkg ) {
			$list[ $id ] = array_merge( self::package_defaults(), $pkg );
		}
		return $list;
	}

	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function save( array $pkg ) {
		$pkg = array_merge( self::package_defaults(), $pkg );
		if ( 'auto' === $pkg['type'] ) {
			Git_Pilot_Admin::resolve_type( $pkg );
		}
		if ( '' === $pkg['id'] ) {
			$pkg['id'] = strtolower( wp_generate_password( 10, false, false ) );
		}
		if ( '' === $pkg['secret'] ) {
			$pkg['secret'] = wp_generate_password( 40, false, false );
		}
		$all              = self::all();
		$all[ $pkg['id'] ] = $pkg;
		update_site_option( self::PACKAGES, $all );
		return $pkg;
	}

	/** Update a few fields of a stored package. */
	public static function patch( $id, array $fields ) {
		$pkg = self::get( $id );
		if ( ! $pkg ) {
			return null;
		}
		return self::save( array_merge( $pkg, $fields ) );
	}

	/** Folder name a repository gets when none is chosen. */
	public static function default_folder( $repo ) {
		return str_replace( '_', '-', sanitize_key( basename( $repo ) ) );
	}

	/**
	 * Folder name a plugin should move to when its repository is now called $new, '' to leave it.
	 * Only a folder named after the old repository follows; a name chosen by hand stays. Themes stay, as their settings hang on the name.
	 *
	 * @param bool $verify Ask the git host whether $new really is the old repository under a new name.
	 */
	public static function folder_after_move( array $pkg, $new, $verify = false ) {
		$folder = self::default_folder( $new );
		if ( 'plugin' !== $pkg['type'] || '' !== $pkg['subdir'] || $pkg['slug'] !== self::default_folder( $pkg['repo'] ) || $folder === $pkg['slug'] ) {
			return '';
		}
		if ( $verify ) {
			$provider = Git_Pilot_Provider::for_package( $pkg, true );
			if ( is_wp_error( $provider->default_branch() ) || 0 !== strcasecmp( $provider->moved_to(), $new ) ) {
				return '';
			}
		}
		return $folder;
	}

	/** Save the new link of a repository that was renamed at the git host. Returns the package as it is now. */
	public static function follow_rename( array $pkg, Git_Pilot_Provider $provider ) {
		$new = $provider->moved_to();
		if ( '' === $new ) {
			return $pkg;
		}
		$folder = self::folder_after_move( $pkg, $new );
		$fresh  = self::patch( $pkg['id'], array( 'repo' => $new, 'folder_todo' => $folder ) );
		if ( ! $fresh ) {
			return $pkg;
		}
		if ( '' !== $folder ) {
			Git_Pilot_Poller::start_now(); // The folder is renamed there, not while something may still use it.
		}
		Git_Pilot_Log::add(
			array(
				'package' => $pkg['id'],
				'label'   => $pkg['slug'] . ' (' . $new . ')',
				'message' => 'Repository renamed',
				'trigger' => 'rename',
				'detail'  => sprintf( 'Repository link changed from %s to %s, as the git host reported. ', $pkg['repo'], $new ) . ( '' !== $folder ? sprintf( 'The folder is renamed from "%s" to "%s" next.', $pkg['slug'], $folder ) : sprintf( 'The folder on this site stays "%s".', $pkg['slug'] ) ),
			)
		);
		return $fresh;
	}

	public static function delete( $id ) {
		$all = self::all();
		unset( $all[ $id ] );
		update_site_option( self::PACKAGES, $all );
	}

	/** Branch this site should track for a package, honouring the environment map (staging/production). */
	public static function branch_for( array $pkg ) {
		$env = self::settings()['environment'];
		if ( ! empty( $pkg['env_branches'][ $env ] ) ) {
			return $pkg['env_branches'][ $env ];
		}
		return $pkg['branch'];
	}

	/** Token to use for a package: its own, else the account token saved for its host. */
	public static function token_for( array $pkg ) {
		$own = Git_Pilot_Crypto::decrypt( $pkg['token'] );
		if ( '' !== $own ) {
			return $own;
		}
		$host   = Git_Pilot_Provider::for_package( $pkg )->host();
		$tokens = self::settings()['tokens'];
		if ( isset( $tokens[ $host ] ) ) {
			return Git_Pilot_Crypto::decrypt( $tokens[ $host ] );
		}
		return 'github.com' === $host ? Git_Pilot_GitHub_App::token_for_repo( $pkg['repo'] ) : '';
	}

	/** Config export without secrets or tokens, to copy packages between staging and production. */
	public static function export() {
		$out = array();
		foreach ( self::all() as $pkg ) {
			$out[] = array_intersect_key(
				$pkg,
				array_flip( array( 'type', 'slug', 'provider', 'host', 'repo', 'subdir', 'track', 'branch', 'env_branches', 'mode', 'poll', 'keep_backups', 'activate' ) )
			);
		}
		return $out;
	}

	public static function import( array $items ) {
		$count    = 0;
		$existing = array();
		foreach ( self::all() as $pkg ) {
			$existing[ $pkg['type'] . ':' . $pkg['slug'] ] = $pkg;
		}
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['repo'] ) || empty( $item['slug'] ) ) {
				continue;
			}
			$clean = Git_Pilot_Admin::sanitize_package( $item );
			Git_Pilot_Admin::resolve_type( $clean );
			$key   = $clean['type'] . ':' . $clean['slug'];
			if ( isset( $existing[ $key ] ) ) {
				$clean = array_merge( $existing[ $key ], $clean );
			}
			self::save( $clean );
			++$count;
		}
		return $count;
	}
}

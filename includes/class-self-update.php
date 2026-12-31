<?php
/**
 * Keeps Git Pilot itself up to date from its own GitHub repository, through WordPress's normal
 * plugin updater (Dashboard → Updates, Plugins screen, auto-updates).
 *
 * On by default, with or without a token; can be switched off in Settings. A saved GitHub token is used for the
 * check (higher API limits); the repository is public, so a failing token falls back to an anonymous check.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Self_Update {

	const REPO      = 'kangarooo/git-pilot';
	const BRANCH    = 'main';
	const TRANSIENT = 'git_pilot_self_update';

	/** @var bool Set while "Update now" runs, so the update is offered even with self-update off. */
	private static $force = false;

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_filter( 'auto_update_plugin', array( __CLASS__, 'auto_update' ), 10, 2 );
		add_filter( 'http_request_args', array( __CLASS__, 'auth_download' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear' ) );
	}

	public static function basename() {
		return plugin_basename( GIT_PILOT_FILE );
	}

	/** On unless switched off in Settings. */
	public static function enabled() {
		return self::$force || 'off' !== Git_Pilot_Store::settings()['self_update'];
	}

	/** Best GitHub token available: account token for github.com, else any github.com package token. */
	private static function github_token() {
		$tokens = Git_Pilot_Store::settings()['tokens'];
		if ( ! empty( $tokens['github.com'] ) ) {
			return Git_Pilot_Crypto::decrypt( $tokens['github.com'] );
		}
		foreach ( Git_Pilot_Store::all() as $pkg ) {
			if ( 'github' === $pkg['provider'] && '' === $pkg['host'] && '' !== $pkg['token'] ) {
				return Git_Pilot_Crypto::decrypt( $pkg['token'] );
			}
		}
		return '';
	}

	private static function api( $path, $token ) {
		$headers = array(
			'User-Agent' => 'Git-Pilot-WordPress/' . GIT_PILOT_VERSION,
			'Accept'     => 'application/vnd.github+json',
		);
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . $path,
			array(
				'headers' => $headers,
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'git_pilot_self_update', 'GitHub answered HTTP ' . $code, array( 'status' => $code ) );
		}
		return json_decode( wp_remote_retrieve_body( $res ), true );
	}

	/**
	 * Newest version published on the main branch: [version, sha, message, date] or WP_Error.
	 * Cached for 6 hours; $force skips the cache.
	 */
	public static function remote( $force = false ) {
		$cached = get_site_transient( self::TRANSIENT );
		if ( ! $force && is_array( $cached ) ) {
			// A failed check is remembered for 10 minutes, so screens do not wait for GitHub again and again.
			return isset( $cached['error'] ) ? new WP_Error( 'git_pilot_self_update', $cached['error'] ) : $cached;
		}
		$info = self::fetch_remote();
		if ( is_wp_error( $info ) ) {
			set_site_transient( self::TRANSIENT, array( 'error' => $info->get_error_message() ), 10 * MINUTE_IN_SECONDS );
			return $info;
		}
		set_site_transient( self::TRANSIENT, $info, 6 * HOUR_IN_SECONDS );
		return $info;
	}

	private static function fetch_remote() {
		$token = self::github_token();
		$data  = self::api( '/commits/' . self::BRANCH, $token );
		if ( is_wp_error( $data ) && '' !== $token ) {
			$token = '';
			$data  = self::api( '/commits/' . self::BRANCH, '' ); // Public repo: retry without a broken token.
		}
		if ( is_wp_error( $data ) || empty( $data['sha'] ) ) {
			return is_wp_error( $data ) ? $data : new WP_Error( 'git_pilot_self_update', 'No commit data.' );
		}
		$known = get_site_transient( self::TRANSIENT );
		if ( is_array( $known ) && ! empty( $known['version'] ) && isset( $known['sha'] ) && $known['sha'] === $data['sha'] ) {
			return array_merge( $known, array( 'auth' => '' !== $token, 'checked' => time() ) ); // Same commit: no second request.
		}
		$file = self::api( '/contents/git-pilot.php?ref=' . $data['sha'], $token );
		if ( is_wp_error( $file ) || empty( $file['content'] ) ) {
			return is_wp_error( $file ) ? $file : new WP_Error( 'git_pilot_self_update', 'Could not read git-pilot.php.' );
		}
		$php = base64_decode( $file['content'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( ! preg_match( '/^[ \t\/*#@]*Version:\s*(\S+)/mi', (string) $php, $m ) ) {
			return new WP_Error( 'git_pilot_self_update', 'No Version header found.' );
		}
		return array(
			'version' => $m[1],
			'sha'     => $data['sha'],
			'message' => strtok( (string) $data['commit']['message'], "\n" ),
			'date'    => $data['commit']['committer']['date'],
			'auth'    => '' !== $token, // Token worked: also send it with the download.
			'checked' => time(),
		);
	}

	private static function package_url( $sha ) {
		return 'https://api.github.com/repos/' . self::REPO . '/zipball/' . $sha;
	}

	/** Add Git Pilot to WordPress's list of available plugin updates. */
	public static function inject( $transient ) {
		if ( ! is_object( $transient ) || ! self::enabled() ) {
			return $transient;
		}
		$remote = self::remote();
		if ( is_wp_error( $remote ) ) {
			return $transient;
		}
		$item = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => dirname( self::basename() ),
			'plugin'       => self::basename(),
			'new_version'  => $remote['version'],
			'url'          => 'https://github.com/' . self::REPO,
			'package'      => self::package_url( $remote['sha'] ),
			'requires_php' => '7.4',
			'icons'        => array(),
		);
		if ( version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			$transient->response[ self::basename() ] = $item;
			unset( $transient->no_update[ self::basename() ] );
		} else {
			$transient->no_update[ self::basename() ] = $item;
		}
		return $transient;
	}

	/** "View details" popup. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( self::basename() ) !== $args->slug ) {
			return $result;
		}
		$remote = self::remote();
		if ( is_wp_error( $remote ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Git Pilot',
			'slug'          => $args->slug,
			'version'       => $remote['version'],
			'author'        => 'Git Pilot contributors',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => self::package_url( $remote['sha'] ),
			'last_updated'  => $remote['date'],
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => 'Deploy WordPress plugins and themes from Git. Updates come from <a href="https://github.com/' . self::REPO . '">github.com/' . self::REPO . '</a>.',
				'changelog'   => esc_html( 'Latest commit ' . substr( $remote['sha'], 0, 7 ) . ': ' . $remote['message'] ),
			),
		);
	}

	/** GitHub zips unpack to "owner-repo-sha/"; rename to the folder Git Pilot is installed in. */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( empty( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . dirname( self::basename() ) . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		global $wp_filesystem;
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new WP_Error( 'git_pilot_self_update', 'Could not rename the downloaded Git Pilot folder.' );
	}

	/** Install Git Pilot updates automatically while self-update is on. */
	public static function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && self::basename() === $item->plugin && self::enabled() ) {
			return true;
		}
		return $update;
	}

	/** Send the saved GitHub token with the update download (higher limits; needed if the repo is ever made private). */
	public static function auth_download( $args, $url ) {
		if ( 0 === strpos( $url, 'https://api.github.com/repos/' . self::REPO . '/zipball/' ) ) {
			$remote = get_site_transient( self::TRANSIENT );
			$token  = self::github_token();
			if ( '' !== $token && ( ! is_array( $remote ) || ! empty( $remote['auth'] ) ) ) {
				$args['headers']['Authorization'] = 'Bearer ' . $token;
			}
		}
		return $args;
	}

	/**
	 * Run by the scheduled check: when a newer Git Pilot exists, let WordPress's own automatic updater install it now
	 * instead of at its next twice-daily run. That updater respects the site's update settings and can roll back.
	 */
	public static function auto_now() {
		if ( ! self::enabled() || ! is_main_site() ) {
			return;
		}
		$known  = get_site_transient( self::TRANSIENT );
		$recent = is_array( $known ) && ( isset( $known['error'] ) || ( ! empty( $known['checked'] ) && time() - $known['checked'] < 4 * MINUTE_IN_SECONDS ) );
		$remote = self::remote( ! $recent );
		if ( is_wp_error( $remote ) || ! version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) || get_site_transient( 'git_pilot_self_tried' ) === $remote['version'] ) {
			return;
		}
		set_site_transient( 'git_pilot_self_tried', $remote['version'], 6 * HOUR_IN_SECONDS );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_maybe_auto_update();
	}

	public static function clear() {
		delete_site_transient( self::TRANSIENT );
	}

	/** Check now and refresh WordPress's update list. */
	public static function check_now() {
		self::clear();
		$remote = self::remote( true );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		return $remote;
	}

	/**
	 * Newer version on GitHub, or null. Uses the 6-hour cache, so it is cheap to call on every screen.
	 *
	 * @return array|null
	 */
	public static function available() {
		$remote = self::remote();
		if ( is_wp_error( $remote ) || ! version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			return null;
		}
		return $remote;
	}

	/** What screens show about Git Pilot itself: [ state, label, checked timestamp, updated timestamp ]. */
	public static function state() {
		$remote  = self::remote();
		$updated = (int) filemtime( GIT_PILOT_FILE );
		if ( is_wp_error( $remote ) ) {
			return array( 'unknown', 'could not check for updates: ' . $remote->get_error_message(), 0, $updated );
		}
		$checked = empty( $remote['checked'] ) ? 0 : (int) $remote['checked'];
		if ( version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			return array( 'update', 'update available: ' . $remote['version'], $checked, $updated );
		}
		return array( 'latest', 'up to date', $checked, $updated );
	}

	/**
	 * Install the newest version right now, whatever the self-update setting and with or without a token
	 * (the repository is public). Uses WordPress's own plugin upgrader; the plugin stays active.
	 *
	 * @return string|WP_Error New version number.
	 */
	public static function update_now() {
		$remote = self::check_now();
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}
		if ( ! version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			return new WP_Error( 'git_pilot_up_to_date', 'Git Pilot ' . GIT_PILOT_VERSION . ' is already the newest version.' );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		$plugin         = self::basename();
		$was_active     = is_plugin_active( $plugin );
		$network_active = is_multisite() && is_plugin_active_for_network( $plugin );

		self::$force = true;
		delete_site_transient( 'update_plugins' );
		wp_update_plugins(); // Runs inject() with the force flag, so WordPress knows the update.
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->upgrade( self::basename() );
		self::$force = false;

		// The upgrader deactivates a plugin while replacing it; switch Git Pilot back on (silently).
		wp_clean_plugins_cache( true );
		if ( $was_active && ! is_plugin_active( $plugin ) ) {
			activate_plugin( $plugin, '', $network_active, true );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new WP_Error( 'git_pilot_self_update', $skin->get_error_messages() );
		}
		if ( ! $result ) {
			return new WP_Error( 'git_pilot_self_update', 'WordPress could not install the update (check file permissions).' );
		}
		self::clear();
		wp_clean_plugins_cache( true );
		return $remote['version'];
	}

	/** Called after a token is saved: set up the webhooks it allows, and check Git Pilot itself. */
	public static function token_added() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		Git_Pilot_Webhook::connect_all( true );
		if ( self::enabled() ) {
			self::check_now();
		}
	}
}

<?php
/**
 * Downloads a commit and swaps it into place, keeping the previous build as a local backup.
 * If anything fails after the old folder was moved, the old folder is put back.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Deployer {

	public static function backup_root() {
		return WP_CONTENT_DIR . '/git-pilot-backups';
	}

	public static function target_dir( array $pkg ) {
		$base = 'theme' === $pkg['type'] ? get_theme_root() : WP_PLUGIN_DIR;
		return trailingslashit( $base ) . $pkg['slug'];
	}

	private static function label( array $pkg ) {
		return $pkg['slug'] . ' (' . $pkg['repo'] . ')';
	}

	/** What ref should "deploy latest" use for this package on this site. */
	public static function tracked_ref( array $pkg, $provider = null ) {
		if ( 'tag' === $pkg['track'] ) {
			$provider = $provider ? $provider : Git_Pilot_Provider::for_package( $pkg, true );
			return $provider->latest_tag();
		}
		return Git_Pilot_Store::branch_for( $pkg );
	}

	/**
	 * Deploy a ref (branch, tag or SHA). Ref null = tracked branch/newest tag.
	 *
	 * @return array|WP_Error Commit info on success.
	 */
	public static function deploy( $id, $ref = null, $trigger = 'manual', $ref_label = null ) {
		$pkg = Git_Pilot_Store::get( $id );
		if ( ! $pkg ) {
			return new WP_Error( 'git_pilot_missing', 'Unknown package.' );
		}
		$lock = 'git_pilot_lock_' . $id;
		if ( get_site_transient( $lock ) ) {
			return new WP_Error( 'git_pilot_locked', 'A deployment of this package is already running.' );
		}
		set_site_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
		$start = microtime( true );

		try {
			$result = self::run( $pkg, $ref );
			if ( ! is_wp_error( $result ) && $ref_label ) {
				$result['ref'] = $ref_label;
			}
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'git_pilot_exception', $e->getMessage() );
		}
		delete_site_transient( $lock );

		$seconds = round( microtime( true ) - $start, 1 );
		if ( is_wp_error( $result ) ) {
			Git_Pilot_Store::patch( $id, array( 'last_error' => $result->get_error_message() ) );
			Git_Pilot_Log::add(
				array(
					'package' => $id,
					'label'   => self::label( $pkg ),
					'ref'     => (string) $ref,
					'trigger' => $trigger,
					'status'  => 'error',
					'detail'  => $result->get_error_message(),
					'seconds' => $seconds,
				)
			);
			return $result;
		}

		Git_Pilot_Store::patch(
			$id,
			array(
				'deployed_sha' => $result['sha'],
				'deployed_ref' => $result['ref'],
				'deployed_msg' => $result['message'],
				'deployed_at'  => time(),
				'pending_sha'  => $result['sha'] === $pkg['pending_sha'] ? '' : $pkg['pending_sha'],
				'pending_ref'  => $result['sha'] === $pkg['pending_sha'] ? '' : $pkg['pending_ref'],
				'pending_msg'  => $result['sha'] === $pkg['pending_sha'] ? '' : $pkg['pending_msg'],
				'last_error'   => '',
				'checked_at'   => 0, // Re-check "is it the latest" on next view.
			)
		);
		Git_Pilot_Log::add(
			array(
				'package' => $id,
				'label'   => self::label( $pkg ),
				'sha'     => $result['sha'],
				'ref'     => $result['ref'],
				'message' => $result['message'],
				'trigger' => $trigger,
				'status'  => 'ok',
				'detail'  => $result['detail'],
				'seconds' => $seconds,
			)
		);
		do_action( 'git_pilot_deployed', $pkg, $result, $trigger );
		return $result;
	}

	private static function run( array $pkg, $ref ) {
		@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$provider = Git_Pilot_Provider::for_package( $pkg, true );

		if ( null === $ref || '' === $ref ) {
			$ref = self::tracked_ref( $pkg, $provider );
			if ( is_wp_error( $ref ) ) {
				return $ref;
			}
		}
		$commit = $provider->resolve( $ref );
		if ( is_wp_error( $commit ) ) {
			return $commit;
		}
		$pkg = Git_Pilot_Store::follow_rename( $pkg, $provider );

		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}

		$zip = $provider->download( $commit['sha'] );
		if ( is_wp_error( $zip ) ) {
			return $zip;
		}

		$work = trailingslashit( WP_CONTENT_DIR ) . 'upgrade/git-pilot-' . $pkg['id'] . '-' . time();
		wp_mkdir_p( $work );
		$unzipped = unzip_file( $zip, $work );
		wp_delete_file( $zip );
		if ( is_wp_error( $unzipped ) ) {
			$fs->delete( $work, true );
			return $unzipped;
		}

		$source = self::find_root( $work, $pkg['subdir'] );
		if ( is_wp_error( $source ) ) {
			$fs->delete( $work, true );
			return $source;
		}
		$found = self::detect_local( $source );
		if ( '' !== $found && $found !== $pkg['type'] ) {
			if ( '' === $pkg['deployed_sha'] && ! is_dir( self::target_dir( $pkg ) ) ) {
				// First install and nothing in the way: trust what the repository contains.
				$pkg = Git_Pilot_Store::patch( $pkg['id'], array( 'type' => $found ) );
			} else {
				$fs->delete( $work, true );
				return new WP_Error( 'git_pilot_type', sprintf( 'This commit contains a %1$s, but the package is set up as a %2$s. Edit the package and choose "%1$s" (or "Detect automatically").', $found, $pkg['type'] ) );
			}
		}
		$check = self::validate( $source, $pkg['type'] );
		if ( is_wp_error( $check ) ) {
			$fs->delete( $work, true );
			return $check;
		}

		$target = self::target_dir( $pkg );
		self::recover( $pkg );
		$had_before = is_dir( $target );
		$old_ver    = self::installed_version( $pkg );
		$old_files  = self::plugin_files( $pkg );
		$swapped    = self::swap( $source, $target, self::backup_path( $pkg, $pkg['deployed_sha'] ) );
		if ( is_wp_error( $swapped ) ) {
			$fs->delete( $work, true );
			return $swapped;
		}
		$renamed = self::follow_main_file( $pkg, $old_files );
		$fs->delete( $work, true );
		self::prune_backups( $pkg );
		self::after_deploy( $pkg, $had_before );

		$new_ver = self::installed_version( $pkg );
		if ( ! $had_before ) {
			$detail = 'Installed' . ( '' !== $new_ver ? ' version ' . $new_ver : '' ) . '.';
		} elseif ( $old_ver !== $new_ver ) {
			$detail = sprintf( 'Updated version %s → %s; previous version kept as backup.', '' !== $old_ver ? $old_ver : '?', '' !== $new_ver ? $new_ver : '?' );
		} else {
			$detail = 'Updated' . ( '' !== $new_ver ? ' (version ' . $new_ver . ' unchanged)' : '' ) . '; previous version kept as backup.';
		}
		return array(
			'sha'     => $commit['sha'],
			'ref'     => $ref,
			'message' => $commit['message'],
			'author'  => $commit['author'],
			'version' => $new_ver,
			'detail'  => $detail . $renamed,
		);
	}

	/** Names of the PHP files in the package's folder that WordPress sees as plugins. Empty for themes. */
	private static function plugin_files( array $pkg ) {
		$out = array();
		if ( 'plugin' === $pkg['type'] ) {
			foreach ( (array) glob( self::target_dir( $pkg ) . '/*.php' ) as $file ) {
				if ( '' !== get_file_data( $file, array( 'name' => 'Plugin Name' ) )['name'] ) {
					$out[] = basename( $file );
				}
			}
		}
		return $out;
	}

	/**
	 * WordPress remembers active plugins as "folder/file.php" and switches them off when that file is gone.
	 * When a new version renamed its main file, carry the active state over to the new one.
	 *
	 * @param array $old Result of plugin_files() before the files were swapped.
	 * @return string Note for the log, '' when nothing was renamed.
	 */
	private static function follow_main_file( array $pkg, array $old ) {
		$new  = self::plugin_files( $pkg );
		$gone = array_values( array_diff( $old, $new ) );
		if ( ! $gone || ! $new ) {
			return '';
		}
		$added = array_values( array_diff( $new, $old ) );
		if ( 1 === count( $new ) ) {
			$to = $new[0];
		} elseif ( 1 === count( $gone ) && 1 === count( $added ) ) {
			$to = $added[0];
		} else {
			return ' Main file ' . implode( ', ', $gone ) . ' is gone and several files could replace it (' . implode( ', ', $new ) . '). If the plugin was active, activate the right one on the Plugins screen.';
		}
		$map = array();
		foreach ( $gone as $file ) {
			$map[ $pkg['slug'] . '/' . $file ] = $pkg['slug'] . '/' . $to;
		}
		self::rename_active( $map );
		return ' Main file renamed from ' . implode( ', ', $gone ) . ' to ' . $to . '; the plugin keeps its active or inactive state.';
	}

	/** Replace plugin paths ("folder/file.php") wherever WordPress stores them, on every site of a network. */
	private static function rename_active( array $map ) {
		$values = static function ( $list ) use ( $map ) { // [ path, path ].
			foreach ( $list as $k => $file ) {
				if ( is_string( $file ) && isset( $map[ $file ] ) ) {
					$list[ $k ] = $map[ $file ];
				}
			}
			return array_unique( $list, SORT_REGULAR );
		};
		$keys   = static function ( $list ) use ( $map ) { // [ path => anything ].
			$out = array();
			foreach ( $list as $file => $v ) {
				$out[ isset( $map[ $file ] ) ? $map[ $file ] : $file ] = $v;
			}
			return $out;
		};
		$site   = static function () use ( $values, $keys ) {
			$active = get_option( 'active_plugins' );
			if ( is_array( $active ) && $values( $active ) !== $active ) {
				update_option( 'active_plugins', array_values( $values( $active ) ) );
			}
			$uninstall = get_option( 'uninstall_plugins' );
			if ( is_array( $uninstall ) && $keys( $uninstall ) !== $uninstall ) {
				update_option( 'uninstall_plugins', $keys( $uninstall ) );
			}
		};
		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins' );
			if ( is_array( $network ) && $keys( $network ) !== $network ) {
				update_site_option( 'active_sitewide_plugins', $keys( $network ) );
			}
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog ) {
				switch_to_blog( $blog );
				$site();
				restore_current_blog();
			}
		} else {
			$site();
		}
		$auto = get_site_option( 'auto_update_plugins' );
		if ( is_array( $auto ) && $values( $auto ) !== $auto ) {
			update_site_option( 'auto_update_plugins', array_values( $values( $auto ) ) );
		}
	}

	/** Rename the folders of plugins whose repository was renamed. Each is tried once; a refusal goes to the log. */
	public static function follow_folders() {
		if ( ! get_site_option( 'git_pilot_folders_caught_up' ) ) {
			update_site_option( 'git_pilot_folders_caught_up', 1 );
			self::catch_up();
		}
		foreach ( Git_Pilot_Store::all() as $id => $pkg ) {
			if ( '' === $pkg['folder_todo'] || self::busy( $id ) ) {
				continue;
			}
			Git_Pilot_Store::patch( $id, array( 'folder_todo' => '' ) );
			if ( ! self::installed( $pkg ) ) {
				continue;
			}
			$res = self::rename_folder( $id, $pkg['folder_todo'] );
			if ( is_wp_error( $res ) ) {
				Git_Pilot_Log::add(
					array(
						'package' => $id,
						'label'   => self::label( $pkg ),
						'message' => 'Folder not renamed',
						'trigger' => 'rename',
						'status'  => 'error',
						'detail'  => sprintf( 'The folder stays "%s"; updates keep working. %s', $pkg['slug'], $res->get_error_message() ),
					)
				);
			}
		}
	}

	/** Older versions followed or accepted a new repository link but left the folder. The log still has the old name. */
	private static function catch_up() {
		$done = array();
		foreach ( Git_Pilot_Log::all() as $e ) {
			$pkg = Git_Pilot_Store::get( $e['package'] );
			if ( ! $pkg || isset( $done[ $pkg['id'] ] ) ) {
				continue;
			}
			// "Repository link changed from old to new, as ..." or a deploy labelled "folder (old)".
			if ( ! preg_match( '/^Repository link changed from (\S+) to /', $e['detail'], $m ) && ! preg_match( '/\((\S+)\)$/', $e['label'], $m ) ) {
				continue;
			}
			if ( 0 === strcasecmp( $m[1], $pkg['repo'] ) ) {
				continue;
			}
			$done[ $pkg['id'] ] = true;
			$folder             = Git_Pilot_Store::folder_after_move( array_merge( $pkg, array( 'repo' => $m[1] ) ), $pkg['repo'], true );
			if ( '' !== $folder ) {
				Git_Pilot_Store::patch( $pkg['id'], array( 'folder_todo' => $folder ) );
			}
		}
	}

	/**
	 * Move an installed plugin to another folder name, with its backups and its active state.
	 *
	 * @return true|WP_Error
	 */
	public static function rename_folder( $id, $new ) {
		$pkg = Git_Pilot_Store::get( $id );
		$new = (string) $new;
		if ( ! $pkg ) {
			return new WP_Error( 'git_pilot_missing', 'Unknown package.' );
		}
		if ( 'plugin' !== $pkg['type'] ) {
			return new WP_Error( 'git_pilot_rename', 'Only plugin folders can be renamed. WordPress stores a theme\'s settings under its folder name, so they would be lost.' );
		}
		if ( ! preg_match( '/^[a-z0-9][a-z0-9\-]*$/', $new ) ) {
			return new WP_Error( 'git_pilot_rename', 'Use only small letters, numbers and dashes in the folder name.' );
		}
		if ( $new === $pkg['slug'] ) {
			return new WP_Error( 'git_pilot_rename', 'The folder already has this name.' );
		}
		$from = self::target_dir( $pkg );
		$to   = self::target_dir( array_merge( $pkg, array( 'slug' => $new ) ) );
		if ( is_link( $from ) || ! self::installed( $pkg ) ) {
			return new WP_Error( 'git_pilot_rename', is_link( $from ) ? 'The folder is a symbolic link; rename it on the server.' : 'The plugin is not installed.' );
		}
		if ( file_exists( $to ) ) {
			return new WP_Error( 'git_pilot_rename', sprintf( 'A folder named "%s" already exists in the plugins folder.', $new ) );
		}
		foreach ( Git_Pilot_Store::all() as $other ) {
			if ( 'plugin' === $other['type'] && $other['slug'] === $new ) {
				return new WP_Error( 'git_pilot_rename', sprintf( 'Another package (%s) already uses the folder name "%s".', $other['repo'], $new ) );
			}
		}
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		foreach ( get_plugins() as $file => $data ) {
			$needs = isset( $data['RequiresPlugins'] ) ? array_map( 'trim', explode( ',', $data['RequiresPlugins'] ) ) : array();
			if ( in_array( $pkg['slug'], $needs, true ) && dirname( $file ) !== $pkg['slug'] ) {
				return new WP_Error( 'git_pilot_rename', sprintf( 'The plugin "%s" requires the folder name "%s". Change its "Requires Plugins" line first.', $data['Name'], $pkg['slug'] ) );
			}
		}
		$lock = 'git_pilot_lock_' . $id;
		if ( get_site_transient( $lock ) ) {
			return new WP_Error( 'git_pilot_locked', 'A deployment of this package is running. Try again in a minute.' );
		}
		set_site_transient( $lock, 1, 10 * MINUTE_IN_SECONDS );
		$map = array();
		foreach ( self::plugin_files( $pkg ) as $file ) {
			$map[ $pkg['slug'] . '/' . $file ] = $new . '/' . $file;
		}
		if ( ! self::move( $from, $to ) ) {
			delete_site_transient( $lock );
			return new WP_Error( 'git_pilot_rename', 'The server did not allow renaming the folder. Nothing was changed.' );
		}
		self::rename_active( $map );
		Git_Pilot_Store::patch( $id, array( 'slug' => $new ) );
		$backups = self::backup_root() . '/plugin-';
		if ( is_dir( $backups . $pkg['slug'] ) && ! file_exists( $backups . $new ) ) {
			self::move( $backups . $pkg['slug'], $backups . $new );
		}
		delete_site_transient( $lock );
		$pkg['slug'] = $new;
		self::after_deploy( $pkg, true );
		Git_Pilot_Log::add(
			array(
				'package' => $id,
				'label'   => self::label( $pkg ),
				'sha'     => $pkg['deployed_sha'],
				'message' => 'Folder renamed',
				'trigger' => 'rename',
				'detail'  => sprintf( 'Plugin folder renamed from "%s" to "%s".', basename( $from ), $new ),
			)
		);
		return true;
	}

	public static function filesystem() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! WP_Filesystem() ) {
			return new WP_Error( 'git_pilot_fs', 'WordPress cannot write files directly on this server (FS_METHOD). Set define( \'FS_METHOD\', \'direct\' ) or give the web server write access to wp-content.' );
		}
		global $wp_filesystem;
		return $wp_filesystem;
	}

	/** Archives wrap everything in one top folder (owner-repo-sha). Step into it, then into the optional subdir. */
	private static function find_root( $work, $subdir ) {
		$entries = array_values( array_diff( scandir( $work ), array( '.', '..', '__MACOSX' ) ) );
		$root    = $work;
		if ( 1 === count( $entries ) && is_dir( $work . '/' . $entries[0] ) ) {
			$root = $work . '/' . $entries[0];
		}
		$subdir = trim( str_replace( '..', '', (string) $subdir ), '/' );
		if ( '' !== $subdir ) {
			$root .= '/' . $subdir;
			if ( ! is_dir( $root ) ) {
				return new WP_Error( 'git_pilot_subdir', sprintf( 'Folder "%s" was not found in the repository.', $subdir ) );
			}
		}
		return $root;
	}

	/**
	 * What is installed in the package's folder right now, read from its own header.
	 *
	 * @return array|null [ name, version, file ] or null when the folder has no plugin/theme.
	 */
	public static function installed( array $pkg ) {
		$dir = self::target_dir( $pkg );
		if ( ! is_dir( $dir ) ) {
			return null;
		}
		if ( 'theme' === $pkg['type'] ) {
			if ( ! file_exists( $dir . '/style.css' ) ) {
				return null;
			}
			$data = get_file_data( $dir . '/style.css', array( 'name' => 'Theme Name', 'version' => 'Version' ) );
			return '' === $data['name'] ? null : $data + array( 'file' => 'style.css' );
		}
		$files = (array) glob( $dir . '/*.php' );
		$guess = $dir . '/' . $pkg['slug'] . '.php';
		usort(
			$files,
			static function ( $a, $b ) use ( $guess ) {
				return ( $b === $guess ) - ( $a === $guess );
			}
		);
		foreach ( $files as $file ) {
			$data = get_file_data( $file, array( 'name' => 'Plugin Name', 'version' => 'Version' ) );
			if ( '' !== $data['name'] ) {
				return $data + array( 'file' => basename( $file ) );
			}
		}
		return null;
	}

	/** Installed version number, '' when unknown or not installed. */
	public static function installed_version( array $pkg ) {
		$info = self::installed( $pkg );
		return $info ? (string) $info['version'] : '';
	}

	/**
	 * Version number written in the repository at a ref (branch, tag or SHA). Cached 15 minutes.
	 *
	 * @return string|WP_Error
	 */
	public static function repo_version( array $pkg, $ref ) {
		$key    = 'git_pilot_rv_' . md5( $pkg['id'] . '|' . $pkg['type'] . '|' . $pkg['subdir'] . '|' . $ref );
		$cached = get_site_transient( $key );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$info   = self::installed( $pkg );
		$main   = 'theme' === $pkg['type'] ? 'style.css' : ( $info ? $info['file'] : $pkg['slug'] . '.php' );
		$prefix = '' === $pkg['subdir'] ? '' : trim( $pkg['subdir'], '/' ) . '/';
		$text   = Git_Pilot_Provider::for_package( $pkg, true )->file( $prefix . $main, $ref );
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$version = self::header_value( $text, 'Version' );
		set_site_transient( $key, $version, 15 * MINUTE_IN_SECONDS );
		return $version;
	}

	/** Read one WordPress file header (e.g. "Plugin Name") from file text. */
	public static function header_value( $text, $header ) {
		$text = substr( (string) $text, 0, 8192 );
		if ( preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $text, $m ) ) {
			return trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
		}
		return '';
	}

	/** What is in an unpacked folder: 'theme', 'plugin' or ''. */
	public static function detect_local( $dir ) {
		if ( file_exists( $dir . '/style.css' ) && self::header_value( file_get_contents( $dir . '/style.css', false, null, 0, 8192 ), 'Theme Name' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return 'theme';
		}
		foreach ( (array) glob( $dir . '/*.php' ) as $file ) {
			if ( self::header_value( file_get_contents( $file, false, null, 0, 8192 ), 'Plugin Name' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				return 'plugin';
			}
		}
		return '';
	}

	private static function validate( $dir, $type ) {
		if ( 'theme' === $type ) {
			$style = $dir . '/style.css';
			if ( ! file_exists( $style ) ) {
				return new WP_Error( 'git_pilot_invalid', 'No style.css found: this does not look like a theme. Check the repository folder setting.' );
			}
			$data = get_file_data( $style, array( 'Name' => 'Theme Name' ) );
			return '' === $data['Name'] ? new WP_Error( 'git_pilot_invalid', 'style.css has no "Theme Name" header.' ) : true;
		}
		foreach ( glob( $dir . '/*.php' ) as $file ) {
			$data = get_file_data( $file, array( 'Name' => 'Plugin Name' ) );
			if ( '' !== $data['Name'] ) {
				return true;
			}
		}
		return new WP_Error( 'git_pilot_invalid', 'No PHP file with a "Plugin Name" header at the top level: this does not look like a plugin. Check the repository folder setting.' );
	}

	/** Hidden folders next to the target; WordPress skips names that start with a dot. */
	private static function beside( $target, $which ) {
		return dirname( $target ) . '/.git-pilot-' . $which . '-' . basename( $target );
	}

	/**
	 * Put $source in place of $target and keep the old folder as $backup.
	 * Slow copying happens before and after, so the plugin or theme is missing only for the instant between two renames.
	 *
	 * @return true|WP_Error On error the old version is still, or again, in place.
	 */
	private static function swap( $source, $target, $backup ) {
		global $wp_filesystem;
		$new = self::beside( $target, 'new' );
		$old = self::beside( $target, 'old' );
		if ( is_dir( $old ) && ! is_dir( $target ) ) {
			return new WP_Error( 'git_pilot_swap', sprintf( 'An earlier update was interrupted and the old version could not be put back. On the server, rename "%s" to "%s".', basename( $old ), basename( $target ) ) );
		}
		foreach ( array( $new, $old ) as $left ) { // Left by a crash; the target is complete.
			if ( file_exists( $left ) ) {
				$wp_filesystem->delete( $left, true );
			}
		}
		if ( ! self::move( $source, $new ) ) {
			return new WP_Error( 'git_pilot_swap', 'Could not copy the new version next to the current one. Nothing was changed.' );
		}
		$had = is_dir( $target );
		if ( $had && ! @rename( $target, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$wp_filesystem->delete( $new, true );
			return new WP_Error( 'git_pilot_backup', 'Could not move the current version aside. Nothing was changed.' );
		}
		if ( ! @rename( $new, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $had ) {
				rename( $old, $target );
			}
			$wp_filesystem->delete( $new, true );
			return new WP_Error( 'git_pilot_swap', 'Could not move the new version into place. The previous version was restored.' );
		}
		if ( $had ) {
			wp_mkdir_p( dirname( $backup ) );
			self::move( $old, $backup );
		}
		return true;
	}

	/** If the server died between the two renames of swap(), put the old version back. */
	public static function recover( array $pkg ) {
		$target = self::target_dir( $pkg );
		$old    = self::beside( $target, 'old' );
		if ( '' !== $pkg['slug'] && ! file_exists( $target ) && is_dir( $old ) && rename( $old, $target ) ) {
			Git_Pilot_Log::add(
				array(
					'package' => $pkg['id'],
					'label'   => self::label( $pkg ),
					'message' => 'Interrupted update',
					'trigger' => 'recover',
					'detail'  => 'An update was interrupted by the server. The previous version was put back.',
				)
			);
		}
	}

	/** True while a deploy of this package may be running. */
	public static function busy( $id ) {
		return (bool) get_site_transient( 'git_pilot_lock_' . $id );
	}

	private static function move( $from, $to ) {
		if ( @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return true;
		}
		global $wp_filesystem;
		wp_mkdir_p( $to );
		$copied = copy_dir( $from, $to );
		if ( is_wp_error( $copied ) ) {
			$wp_filesystem->delete( $to, true );
			return false;
		}
		$wp_filesystem->delete( $from, true );
		return true;
	}

	private static function protect_backup_root() {
		$root = self::backup_root();
		wp_mkdir_p( $root );
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			file_put_contents( $root . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	private static function backup_path( array $pkg, $sha ) {
		self::protect_backup_root();
		$name = gmdate( 'Ymd-His' ) . '-' . ( $sha ? $sha : 'unknown' );
		return self::backup_root() . '/' . $pkg['type'] . '-' . $pkg['slug'] . '/' . $name;
	}

	/** Local backups, newest first: array of [name, sha, time]. */
	public static function backups( array $pkg ) {
		$dir = self::backup_root() . '/' . $pkg['type'] . '-' . $pkg['slug'];
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$out = array();
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			if ( ! is_dir( $dir . '/' . $name ) || ! preg_match( '/^(\d{8}-\d{6})-(\w+)$/', $name, $m ) ) {
				continue;
			}
			$time  = DateTime::createFromFormat( 'Ymd-His', $m[1], new DateTimeZone( 'UTC' ) );
			$out[] = array(
				'name' => $name,
				'sha'  => 'unknown' === $m[2] ? '' : $m[2],
				'time' => $time ? $time->getTimestamp() : 0,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b['name'], $a['name'] );
			}
		);
		return $out;
	}

	private static function prune_backups( array $pkg ) {
		global $wp_filesystem;
		$keep = max( 0, (int) $pkg['keep_backups'] );
		$dir  = self::backup_root() . '/' . $pkg['type'] . '-' . $pkg['slug'];
		foreach ( array_slice( self::backups( $pkg ), $keep ) as $old ) {
			$wp_filesystem->delete( $dir . '/' . $old['name'], true );
		}
	}

	/** Swap a local backup back in (works even when the git host is unreachable). */
	public static function restore_backup( $id, $name ) {
		$pkg = Git_Pilot_Store::get( $id );
		if ( ! $pkg || ! preg_match( '/^\d{8}-\d{6}-\w+$/', $name ) ) {
			return new WP_Error( 'git_pilot_missing', 'Unknown package or backup.' );
		}
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$files  = self::plugin_files( $pkg );
		$src    = self::backup_root() . '/' . $pkg['type'] . '-' . $pkg['slug'] . '/' . $name;
		$target = self::target_dir( $pkg );
		if ( ! is_dir( $src ) ) {
			return new WP_Error( 'git_pilot_missing', 'Backup folder not found.' );
		}
		self::recover( $pkg );
		$swapped = self::swap( $src, $target, self::backup_path( $pkg, $pkg['deployed_sha'] ) );
		if ( is_wp_error( $swapped ) ) {
			return $swapped;
		}
		$renamed = self::follow_main_file( $pkg, $files );
		$sha     = substr( $name, 16 );
		$sha = 'unknown' === $sha ? '' : $sha;
		Git_Pilot_Store::patch(
			$id,
			array(
				'deployed_sha' => $sha,
				'deployed_ref' => 'backup ' . $name,
				'deployed_msg' => 'Restored from local backup',
				'deployed_at'  => time(),
				'checked_at'   => 0,
				'pending_sha'  => $sha && $sha === $pkg['pending_sha'] ? '' : $pkg['pending_sha'],
			)
		);
		self::after_deploy( $pkg, true );
		Git_Pilot_Log::add(
			array(
				'package' => $id,
				'label'   => self::label( $pkg ),
				'sha'     => $sha,
				'ref'     => 'backup',
				'message' => 'Restored local backup ' . $name,
				'trigger' => 'rollback',
				'detail'  => trim( $renamed ),
			)
		);
		return true;
	}

	private static function after_deploy( array $pkg, $was_installed ) {
		if ( 'plugin' === $pkg['type'] ) {
			wp_clean_plugins_cache( true );
			if ( ! $was_installed && $pkg['activate'] ) {
				$plugins = get_plugins( '/' . $pkg['slug'] );
				if ( $plugins ) {
					activate_plugin( $pkg['slug'] . '/' . key( $plugins ), '', is_multisite() );
				}
			}
		} else {
			wp_clean_themes_cache( true );
		}
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		self::flush_caches();
	}

	/** Clear common page caches so visitors see the new code. */
	public static function flush_caches() {
		wp_cache_flush();
		$calls = array(
			'rocket_clean_domain',         // WP Rocket.
			'w3tc_flush_all',              // W3 Total Cache.
			'wp_cache_clear_cache',        // WP Super Cache.
			'sg_cachepress_purge_cache',   // SiteGround.
			'wpfc_clear_all_cache',        // WP Fastest Cache.
		);
		foreach ( $calls as $fn ) {
			if ( function_exists( $fn ) ) {
				call_user_func( $fn );
			}
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
		}
		do_action( 'litespeed_purge_all' );
		do_action( 'breeze_clear_all_cache' );
		do_action( 'cache_enabler_clear_complete_cache' );
		do_action( 'git_pilot_flush_caches' );
	}
}

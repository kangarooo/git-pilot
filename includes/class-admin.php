<?php
/**
 * Admin screens: package list, add/edit, versions (choose any commit/tag/branch, pin, rollback),
 * settings (environment, polling, notifications, GitHub code sign-in, account tokens), log.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Admin {

	const PAGE = 'git-pilot';

	/** Branches, commits or tags fetched per request on the versions page. */
	const PER_PAGE = 30;

	public static function init() {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( __CLASS__, 'menu' ) );
		$actions = array( 'save', 'delete', 'deploy', 'pin', 'unpin', 'restore', 'settings', 'import', 'export', 'check', 'new_secret', 'clear_log', 'disconnect', 'dismiss', 'self_check', 'check_all', 'update_all', 'self_update', 'app_start', 'app_remove', 'host_token', 'hook', 'quick_add', 'rename', 'hook_all' );
		foreach ( $actions as $a ) {
			add_action( 'admin_post_git_pilot_' . $a, array( __CLASS__, 'action_' . $a ) );
		}
		add_action( 'wp_ajax_git_pilot_device_start', array( __CLASS__, 'ajax_device_start' ) );
		add_action( 'wp_ajax_git_pilot_device_poll', array( __CLASS__, 'ajax_device_poll' ) );
		add_action( 'wp_ajax_git_pilot_token_page', array( __CLASS__, 'ajax_token_page' ) );
		add_action( 'wp_ajax_git_pilot_repos', array( __CLASS__, 'ajax_repos' ) );
		add_action( 'wp_ajax_git_pilot_browse', array( __CLASS__, 'ajax_browse' ) );
		add_action( 'wp_ajax_git_pilot_more', array( __CLASS__, 'ajax_more' ) );
		add_action( 'admin_post', array( __CLASS__, 'github_return' ) ); // GitHub comes back to admin-post.php without an action.
		add_action( 'after_plugin_row', array( __CLASS__, 'plugin_row' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'plugin_meta' ), 10, 2 );
	}

	/** Plugins screen: last update, up to date or not, and auto-update state, for Git Pilot and every plugin it deploys. */
	public static function plugin_meta( $meta, $file ) {
		if ( ! current_user_can( self::cap() ) ) {
			return $meta;
		}
		$format = get_option( 'date_format' ) . ' H:i';
		if ( Git_Pilot_Self_Update::basename() === $file ) {
			$state = Git_Pilot_Self_Update::state();
			list( , , $checked, $updated ) = $state;
			$auto = Git_Pilot_Self_Update::enabled() ? 'auto-update on' : 'auto-update off';
			$link = self::url( array( 'view' => 'settings' ) );
		} else {
			$pkg = null;
			foreach ( Git_Pilot_Store::all() as $p ) {
				if ( 'plugin' === $p['type'] && dirname( $file ) === $p['slug'] ) {
					$pkg = $p;
					break;
				}
			}
			if ( ! $pkg ) {
				return $meta;
			}
			$updated = $pkg['deployed_at'] ? (int) $pkg['deployed_at'] : (int) @filemtime( WP_PLUGIN_DIR . '/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$checked = (int) $pkg['checked_at'];
			$state   = Git_Pilot_Poller::status( $pkg );
			$modes   = array(
				'auto'    => 'auto-update on',
				'approve' => 'updates wait for approval',
				'off'     => 'auto-update off',
			);
			$auto    = $pkg['pinned'] ? 'pinned to ' . substr( $pkg['pinned'], 0, 7 ) : $modes[ $pkg['mode'] ];
			$link    = self::url( array( 'view' => 'versions', 'id' => $pkg['id'] ) );
		}
		if ( $updated ) {
			$meta[] = 'Last updated ' . esc_html( wp_date( $format, $updated ) );
		}
		$colors = array(
			'latest' => '#007017',
			'update' => '#996800',
		);
		$meta[] = sprintf(
			'<strong style="color:%s">%s</strong>%s',
			isset( $colors[ $state[0] ] ) ? $colors[ $state[0] ] : 'inherit',
			esc_html( ucfirst( $state[1] ) ),
			$checked ? ' (checked ' . esc_html( human_time_diff( $checked ) ) . ' ago)' : ''
		);
		$meta[] = sprintf( '<a href="%s">Git Pilot: %s</a>', esc_url( $link ), esc_html( $auto ) );
		return $meta;
	}

	/** "Update now" link under Git Pilot on the Plugins screen when self-update is off and a newer version exists. */
	public static function plugin_row( $file ) {
		if ( Git_Pilot_Self_Update::basename() !== $file || Git_Pilot_Self_Update::enabled() || ! current_user_can( self::cap() ) ) {
			return;
		}
		$new = Git_Pilot_Self_Update::available();
		if ( ! $new ) {
			return;
		}
		printf(
			'<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange"><div class="update-message notice inline notice-warning notice-alt"><p>Git Pilot %s is available. <a href="%s">Update now</a></p></div></td></tr>',
			esc_html( $new['version'] ),
			esc_url( self::action_url( 'self_update' ) )
		);
	}

	public static function cap() {
		return is_multisite() ? 'manage_network_plugins' : 'install_plugins';
	}

	public static function menu() {
		add_menu_page( 'Git Pilot', 'Git Pilot', self::cap(), self::PAGE, array( __CLASS__, 'render' ), 'dashicons-cloud-upload', 65 );
	}

	public static function url( array $args = array() ) {
		$base = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), $base );
	}

	private static function action_url( $action, array $args = array() ) {
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'git_pilot_' . $action ), $args ), admin_url( 'admin-post.php' ) ), 'git_pilot_' . $action );
	}

	private static function guard( $action ) {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'git-pilot' ), 403 );
		}
		check_admin_referer( 'git_pilot_' . $action );
	}

	public static function back( $message, $type = 'success', array $args = array() ) {
		set_transient( 'git_pilot_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	private static function req( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification -- every caller ran guard() first.
		return isset( $_REQUEST[ $key ] ) ? wp_unslash( $_REQUEST[ $key ] ) : $default;
	}

	/** Clean a package array coming from the form or an import file. */
	public static function sanitize_package( array $in ) {
		$out = array();
		if ( ! empty( $in['repo_url'] ) ) {
			$parsed = Git_Pilot_Provider::parse_url( sanitize_text_field( $in['repo_url'] ), isset( $in['provider'] ) ? $in['provider'] : 'github' );
			$in     = array_merge( $in, $parsed );
		}
		$out['type']     = isset( $in['type'] ) && in_array( $in['type'], array( 'theme', 'plugin', 'auto' ), true ) ? $in['type'] : 'auto';
		$out['provider'] = isset( $in['provider'], Git_Pilot_Provider::DEFAULT_HOSTS[ $in['provider'] ] ) ? $in['provider'] : 'github';
		$out['host']     = isset( $in['host'] ) ? strtolower( preg_replace( '/[^A-Za-z0-9.\-:]/', '', $in['host'] ) ) : '';
		$out['repo']     = isset( $in['repo'] ) ? trim( preg_replace( '#[^A-Za-z0-9._/\-]#', '', $in['repo'] ), '/' ) : '';
		$out['subdir']   = isset( $in['subdir'] ) ? trim( preg_replace( '#[^A-Za-z0-9._/\-]#', '', str_replace( '..', '', $in['subdir'] ) ), '/' ) : '';
		$repo_base       = basename( $out['repo'] );
		$out['slug']     = sanitize_key( ! empty( $in['slug'] ) ? $in['slug'] : ( '' !== $out['subdir'] ? basename( $out['subdir'] ) : $repo_base ) );
		$out['slug']     = preg_replace( '/[^a-z0-9_\-]/', '', str_replace( '_', '-', $out['slug'] ) );
		$out['track']    = ( isset( $in['track'] ) && 'tag' === $in['track'] ) ? 'tag' : 'branch';
		$out['branch']   = isset( $in['branch'] ) && '' !== trim( $in['branch'] ) ? preg_replace( '#[^A-Za-z0-9._/\-]#', '', $in['branch'] ) : 'main';
		$out['mode']     = isset( $in['mode'] ) && in_array( $in['mode'], array( 'auto', 'approve', 'off' ), true ) ? $in['mode'] : 'auto';
		$out['poll']     = ! empty( $in['poll'] );
		$out['activate'] = ! empty( $in['activate'] );
		$out['keep_backups'] = isset( $in['keep_backups'] ) ? max( 0, min( 20, (int) $in['keep_backups'] ) ) : 3;

		$env = array();
		if ( isset( $in['env_branches'] ) && is_array( $in['env_branches'] ) ) {
			foreach ( $in['env_branches'] as $k => $v ) {
				$k = sanitize_key( $k );
				$v = preg_replace( '#[^A-Za-z0-9._/\-]#', '', (string) $v );
				if ( '' !== $k && '' !== $v ) {
					$env[ $k ] = $v;
				}
			}
		}
		$out['env_branches'] = $env;
		return $out;
	}

	/**
	 * Replace type "auto" with what the repository really contains.
	 * Returns a note for the user ('' when detection worked).
	 */
	public static function resolve_type( array &$pkg ) {
		if ( 'auto' !== $pkg['type'] ) {
			return '';
		}
		$prov = Git_Pilot_Provider::for_package( $pkg, true );
		$ref  = 'tag' === $pkg['track'] ? $prov->latest_tag() : Git_Pilot_Store::branch_for( $pkg );
		$found = is_wp_error( $ref ) ? $ref : $prov->detect_with_folder( $ref, $pkg['subdir'] );
		if ( is_wp_error( $found ) ) {
			$pkg['type'] = 'plugin';
			return ' Type could not be detected (' . $found->get_error_message() . ') — saved as plugin for now; a deploy will refuse until the files are a real plugin or theme.';
		}
		$pkg['type'] = $found[0];
		if ( $found[1] !== $pkg['subdir'] ) {
			$was_default  = sanitize_key( basename( $pkg['repo'] ) ) === $pkg['slug'];
			$pkg['subdir'] = $found[1];
			if ( $was_default ) {
				$pkg['slug'] = sanitize_key( basename( $found[1] ) ); // Name the folder after the sub-folder.
			}
			return ' Found it in the repository folder "' . $found[1] . '"; "Folder in repository" was set for you.';
		}
		return '';
	}

	/** Folder name to save: an installed package keeps its folder, or the next deploy would install a second copy. */
	public static function keep_slug( array $existing, $wanted ) {
		return Git_Pilot_Deployer::installed( $existing ) ? $existing['slug'] : $wanted;
	}

	/* ---------- actions ---------- */

	public static function action_rename() {
		self::guard( 'rename' );
		$id   = sanitize_key( self::req( 'id' ) );
		$pkg  = Git_Pilot_Store::get( $id );
		$new  = strtolower( trim( sanitize_text_field( self::req( 'folder' ) ) ) );
		$res  = Git_Pilot_Deployer::rename_folder( $id, $new );
		$args = array( 'view' => 'edit', 'id' => $id );
		if ( is_wp_error( $res ) ) {
			self::back( 'Folder not renamed. ' . $res->get_error_message(), 'error', $args );
		}
		self::back( sprintf( 'Folder renamed from "%s" to "%s". Check that the plugin still works.', $pkg['slug'], $new ), 'success', $args );
	}

	public static function action_save() {
		self::guard( 'save' );
		$id    = sanitize_key( self::req( 'id' ) );
		$input = (array) self::req( 'pkg', array() );
		$clean = self::sanitize_package( $input );
		if ( '' === $clean['repo'] || '' === $clean['slug'] ) {
			self::back( 'Repository and folder name are required.', 'error', array( 'view' => 'edit', 'id' => $id ) );
		}
		if ( 'theme' !== $clean['type'] && dirname( Git_Pilot_Self_Update::basename() ) === $clean['slug'] ) {
			self::back( 'Git Pilot is already in the list and updates itself.', 'error' );
		}
		$existing = $id ? Git_Pilot_Store::get( $id ) : null;
		$pkg      = $existing ? array_merge( $existing, $clean ) : $clean;
		$pkg      = array_merge( Git_Pilot_Store::package_defaults(), $pkg );
		$token    = isset( $input['token'] ) ? trim( $input['token'] ) : '';
		if ( ! empty( $input['token_clear'] ) ) {
			$pkg['token'] = '';
		} elseif ( '' !== $token ) {
			$pkg['token'] = Git_Pilot_Crypto::encrypt( $token );
			$token_added  = true;
		}
		$type_note = self::resolve_type( $pkg );
		if ( $existing ) {
			$wanted      = $pkg['slug'];
			$pkg['slug'] = self::keep_slug( $existing, $wanted );
			$type_note  .= $wanted !== $pkg['slug'] ? ' The folder name was not changed; use "Rename folder" below for that.' : '';
		}
		foreach ( Git_Pilot_Store::all() as $other ) {
			if ( $other['id'] !== $pkg['id'] && $other['type'] === $pkg['type'] && $other['slug'] === $pkg['slug'] ) {
				self::back( 'Another package already deploys to that folder.', 'error', array( 'view' => 'edit', 'id' => $id ) );
			}
		}
		if ( $existing && 0 !== strcasecmp( $existing['repo'], $pkg['repo'] ) && $existing['provider'] === $pkg['provider'] && $existing['host'] === $pkg['host'] ) {
			$pkg['folder_todo'] = Git_Pilot_Store::folder_after_move( $existing, $pkg['repo'], true );
		}
		// Check access straight away so a wrong repo or missing token shows up now, not at deploy time.
		$probe = Git_Pilot_Provider::for_package( $pkg, true )->resolve( Git_Pilot_Store::branch_for( $pkg ) );
		if ( is_wp_error( $probe ) && ! $existing && 'main' === $pkg['branch'] ) {
			$main = Git_Pilot_Provider::for_package( $pkg, true )->default_branch(); // Not every repository uses "main".
			if ( ! is_wp_error( $main ) && 'main' !== $main ) {
				$pkg['branch'] = $main;
				$pkg['type']   = $clean['type'];
				$type_note     = self::resolve_type( $pkg );
				$probe         = Git_Pilot_Provider::for_package( $pkg, true )->resolve( Git_Pilot_Store::branch_for( $pkg ) );
			}
		}
		$pkg   = Git_Pilot_Store::save( $pkg );
		if ( '' !== $pkg['folder_todo'] ) {
			Git_Pilot_Deployer::follow_folders();
			$pkg = Git_Pilot_Store::get( $pkg['id'] );
		}
		if ( ! empty( $input['hook'] ) && ! is_wp_error( $probe ) && Git_Pilot_Provider::can_webhook( $pkg ) && '' !== Git_Pilot_Store::token_for( $pkg ) ) {
			$hook       = Git_Pilot_Webhook::connect( $pkg );
			$type_note .= is_wp_error( $hook ) ? ' Webhook not set up: ' . $hook->get_error_message() : '';
			$hook_note  = is_wp_error( $hook ) ? '' : ' Webhook set up.';
		}
		if ( ! empty( $token_added ) ) {
			Git_Pilot_Self_Update::token_added();
		}
		if ( is_wp_error( $probe ) ) {
			self::back( 'Saved, but the repository could not be read: ' . $probe->get_error_message() . $type_note, 'warning', array( 'view' => 'edit', 'id' => $pkg['id'] ) );
		}
		$exists = is_dir( Git_Pilot_Deployer::target_dir( $pkg ) );
		$what   = sprintf( '%s "%s"', ucfirst( $pkg['type'] ), $pkg['slug'] ) . ( 'auto' === $clean['type'] && '' === $type_note ? ' (detected automatically)' : '' );
		self::back(
			( $exists && ! $pkg['deployed_sha']
				? sprintf( 'Saved %s. That folder already exists; the first deploy will replace it (a backup is kept). Latest commit: %s', $what, $probe['short'] . ' ' . $probe['message'] )
				: sprintf( 'Saved %s. Latest commit on %s: %s %s', $what, Git_Pilot_Store::branch_for( $pkg ), $probe['short'], $probe['message'] ) ) . ( isset( $hook_note ) ? $hook_note : '' ) . $type_note,
			'' === $type_note ? 'success' : 'warning',
			array( 'view' => 'versions', 'id' => $pkg['id'] )
		);
	}

	public static function action_delete() {
		self::guard( 'delete' );
		$pkg  = Git_Pilot_Store::get( sanitize_key( self::req( 'id' ) ) );
		$hook = $pkg ? Git_Pilot_Bulk::unlink( $pkg ) : false;
		self::back( 'Package unlinked. Its files were left in place.' . ( true === $hook ? ' Its webhook was removed from the repository.' : '' ) . ( is_wp_error( $hook ) ? ' Webhook could not be checked: ' . $hook->get_error_message() . '.' : '' ) );
	}

	public static function action_deploy() {
		self::guard( 'deploy' );
		$id  = sanitize_key( self::req( 'id' ) );
		$ref = trim( sanitize_text_field( self::req( 'ref' ) ) );
		$pin = ! empty( self::req( 'pin' ) );
		$res = Git_Pilot_Deployer::deploy( $id, '' === $ref ? null : $ref, $pin ? 'manual+pin' : 'manual' );
		if ( is_wp_error( $res ) ) {
			self::back( 'Deploy failed: ' . $res->get_error_message(), 'error', array( 'view' => 'versions', 'id' => $id ) );
		}
		$res['message'] .= '' !== $res['version'] ? ' — version ' . $res['version'] : '';
		Git_Pilot_Store::patch( $id, array( 'pinned' => $pin ? $res['sha'] : '' ) );
		self::back(
			sprintf( '%s: deployed %s (%s)%s.', Git_Pilot_Store::get( $id )['slug'], substr( $res['sha'], 0, 7 ), esc_html( $res['message'] ), $pin ? ' and pinned: auto-pull will wait until you unpin' : '' ),
			'success'
		);
	}

	public static function action_pin() {
		self::guard( 'pin' );
		$id  = sanitize_key( self::req( 'id' ) );
		$pkg = Git_Pilot_Store::get( $id );
		if ( $pkg && $pkg['deployed_sha'] ) {
			Git_Pilot_Store::patch( $id, array( 'pinned' => $pkg['deployed_sha'] ) );
		}
		self::back( 'Pinned to the current commit. New pushes are recorded as pending, not deployed.', 'success', array( 'view' => 'versions', 'id' => $id ) );
	}

	public static function action_unpin() {
		self::guard( 'unpin' );
		$id = sanitize_key( self::req( 'id' ) );
		Git_Pilot_Store::patch( $id, array( 'pinned' => '' ) );
		self::back( 'Unpinned. Auto-pull is active again (use "Deploy pending" to catch up now).', 'success', array( 'view' => 'versions', 'id' => $id ) );
	}

	public static function action_restore() {
		self::guard( 'restore' );
		$id  = sanitize_key( self::req( 'id' ) );
		$res = Git_Pilot_Deployer::restore_backup( $id, sanitize_file_name( self::req( 'backup' ) ) );
		if ( is_wp_error( $res ) ) {
			self::back( $res->get_error_message(), 'error', array( 'view' => 'versions', 'id' => $id ) );
		}
		Git_Pilot_Store::patch( $id, array( 'pinned' => (string) Git_Pilot_Store::get( $id )['deployed_sha'] ) );
		self::back( 'Backup restored and pinned, so auto-pull will not overwrite it. Unpin when ready.' );
	}

	public static function action_check() {
		self::guard( 'check' );
		$id  = sanitize_key( self::req( 'id' ) );
		$pkg = Git_Pilot_Store::get( $id );
		$res = $pkg ? Git_Pilot_Poller::check_and_install( $pkg ) : new WP_Error( 'x', 'Unknown package.' );
		if ( is_wp_error( $res ) ) {
			self::back( $res->get_error_message(), 'error' );
		}
		Git_Pilot_Deployer::follow_folders();
		$now = Git_Pilot_Store::get( $id );
		if ( $now['slug'] !== $pkg['slug'] ) {
			$res['message'] .= sprintf( '. The repository was renamed, so the folder is now "%s"', $now['slug'] );
		}
		self::back( $pkg['slug'] . ': ' . $res['message'] . '.', 'available' === $res['state'] ? 'warning' : 'success' );
	}

	public static function action_self_update() {
		self::guard( 'self_update' );
		$res = Git_Pilot_Self_Update::update_now();
		if ( is_wp_error( $res ) ) {
			self::back( 'Git Pilot update: ' . $res->get_error_message(), 'git_pilot_up_to_date' === $res->get_error_code() ? 'success' : 'error', array( 'view' => 'settings' ) );
		}
		self::back( 'Git Pilot was updated to version ' . $res . '.', 'success' );
	}

	/** Packages "Update all" installs: a newer commit exists and the package is not pinned. */
	private static function updatable() {
		$out = array();
		foreach ( Git_Pilot_Store::all() as $id => $p ) {
			if ( '' === $p['pinned'] && 'update' === Git_Pilot_Poller::status( $p )[0] ) {
				$out[ $id ] = $p['slug'];
			}
		}
		return $out;
	}

	public static function action_update_all() {
		self::guard( 'update_all' );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$done   = array();
		$failed = array();
		foreach ( self::updatable() as $id => $slug ) {
			$res = Git_Pilot_Deployer::deploy( $id, null, 'manual' );
			if ( is_wp_error( $res ) ) {
				$failed[] = $slug . ' (' . $res->get_error_message() . ')';
			} else {
				Git_Pilot_Store::patch( $id, array( 'latest_sha' => $res['sha'] ) );
				$done[] = $slug . ( '' !== $res['version'] ? ' ' . $res['version'] : '' );
			}
		}
		if ( 'update' === Git_Pilot_Self_Update::state()[0] ) { // Last, because it replaces the running plugin.
			$res = Git_Pilot_Self_Update::update_now();
			if ( is_wp_error( $res ) ) {
				$failed[] = 'git-pilot (' . $res->get_error_message() . ')';
			} else {
				$done[] = 'git-pilot ' . $res;
			}
		}
		$msg = ( $done ? 'Updated: ' . implode( ', ', $done ) . '.' : '' ) . ( $failed ? ' Not updated: ' . implode( '; ', $failed ) . '.' : '' );
		self::back( '' !== $msg ? trim( $msg ) : 'Nothing to update.', $failed ? 'error' : 'success' );
	}

	public static function action_check_all() {
		self::guard( 'check_all' );
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		Git_Pilot_Self_Update::check_now();
		$found  = array();
		$failed = array();
		foreach ( Git_Pilot_Store::all() as $pkg ) {
			$res = Git_Pilot_Poller::check_and_install( $pkg );
			if ( is_wp_error( $res ) ) {
				$failed[] = $pkg['slug'] . ' (' . $res->get_error_message() . ')';
			} elseif ( 'latest' !== $res['state'] ) {
				$found[] = $pkg['slug'] . ' ' . $res['message'];
			}
		}
		$before = wp_list_pluck( Git_Pilot_Store::all(), 'slug' );
		Git_Pilot_Deployer::follow_folders();
		foreach ( Git_Pilot_Store::all() as $id => $pkg ) {
			if ( $pkg['slug'] !== $before[ $id ] ) {
				$found[] = 'folder ' . $before[ $id ] . ' renamed to ' . $pkg['slug'];
			}
		}
		$msg = ( $found ? implode( '; ', $found ) . '.' : '' ) . ( $failed ? ' Problems: ' . implode( '; ', $failed ) . '.' : '' );
		self::back( '' !== $msg ? trim( $msg ) : 'Everything is on the latest version.', $failed ? 'error' : 'success' );
	}

	/** Set up all missing webhooks. */
	public static function action_hook_all() {
		self::guard( 'hook_all' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		list( $ok, $bad ) = Git_Pilot_Webhook::connect_all( true );
		self::back( sprintf( 'Webhooks set up: %d.', $ok ) . ( $bad ? sprintf( ' Not possible for %d; the reason is in the Auto-pull column.', $bad ) : '' ), $bad ? 'warning' : 'success' );
	}

	/** When a push reaches this package: at once, or at the next scheduled check and why. */
	private static function speed_cell( array $p ) {
		if ( 'off' === $p['mode'] ) {
			return;
		}
		$seen = Git_Pilot_Webhook::seen( $p['id'] );
		if ( $seen ) {
			echo '<br><span class="gp-badge gp-ok" title="last message from the git host: ' . esc_attr( human_time_diff( $seen ) ) . ' ago">instant</span>';
			return;
		}
		if ( 'on' === $p['hook_state'] ) {
			echo '<br><span class="gp-badge">instant</span> <small>webhook set up, no message received yet</small>';
			return;
		}
		$every = array( 'git_pilot_5min' => 'every 5 min', 'git_pilot_15min' => 'every 15 min', 'hourly' => 'hourly', 'twicedaily' => 'twice a day', 'never' => 'not checked' );
		$poll  = Git_Pilot_Store::settings()['poll_interval'];
		$why   = '' !== $p['hook_state'] ? $p['hook_state'] : ( Git_Pilot_Provider::can_webhook( $p ) && '' === Git_Pilot_Store::token_for( $p ) ? 'No token saved, so no webhook.' : 'No webhook yet.' );
		echo '<br><span class="gp-badge gp-pending">' . esc_html( $p['poll'] && isset( $every[ $poll ] ) ? $every[ $poll ] : 'not checked' ) . '</span><br><small>' . esc_html( $why ) . '</small>';
	}

	/** Create or update the webhook on GitHub. */
	public static function action_hook() {
		self::guard( 'hook' );
		$id  = sanitize_key( self::req( 'id' ) );
		$pkg = Git_Pilot_Store::get( $id );
		$res = $pkg ? Git_Pilot_Webhook::connect( $pkg ) : new WP_Error( 'git_pilot_hook', 'Unknown package.' );
		if ( is_wp_error( $res ) ) {
			self::back( 'Webhook not set up. ' . $res->get_error_message(), 'error', array( 'view' => 'edit', 'id' => $id ) );
		}
		self::back( 'Webhook is set up. A push now updates this site straight away.', 'success', array( 'view' => 'edit', 'id' => $id ) );
	}

	/** "Pick from GitHub": the repositories the saved GitHub token can see. */
	public static function ajax_repos() {
		check_ajax_referer( 'git_pilot_browse' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$provider = sanitize_key( wp_unslash( isset( $_POST['provider'] ) ? $_POST['provider'] : 'github' ) );
		$provider = in_array( $provider, array( 'github', 'gitlab', 'bitbucket' ), true ) ? $provider : 'github';
		$settings = Git_Pilot_Store::settings();
		$host     = 'gitlab' === $provider && '' !== $settings['gitlab_host'] ? $settings['gitlab_host'] : Git_Pilot_Provider::DEFAULT_HOSTS[ $provider ];
		$token    = isset( $settings['tokens'][ $host ] ) ? Git_Pilot_Crypto::decrypt( $settings['tokens'][ $host ] ) : '';
		$label    = Git_Pilot_Provider::labels()[ $provider ];
		if ( '' === $token ) {
			wp_send_json_error( sprintf( 'No %1$s token saved yet. Open the %1$s tab and press "Obtain a %1$s token".', $label ) );
		}
		$list = Git_Pilot_Provider::account_repos( $provider, $host, $token );
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( $list->get_error_message() );
		}
		foreach ( $list as $k => $r ) {
			$list[ $k ]['provider'] = $provider;
			$list[ $k ]['state']    = Git_Pilot_Bulk::state( $r['url'], $provider );
		}
		wp_send_json_success( $list );
	}

	public static function action_new_secret() {
		self::guard( 'new_secret' );
		$id = sanitize_key( self::req( 'id' ) );
		$pkg = Git_Pilot_Store::patch( $id, array( 'secret' => wp_generate_password( 40, false, false ) ) );
		if ( $pkg && 'on' === $pkg['hook_state'] && ! is_wp_error( Git_Pilot_Webhook::connect( $pkg ) ) ) {
			self::back( 'New webhook secret created and saved at the git host.', 'success', array( 'view' => 'edit', 'id' => $id ) );
		}
		self::back( 'New webhook secret created. Press "Set up webhook for me" again, or update it at your git host.', 'warning', array( 'view' => 'edit', 'id' => $id ) );
	}

	public static function action_dismiss() {
		self::guard( 'dismiss' );
		$id = sanitize_key( self::req( 'id' ) );
		Git_Pilot_Store::patch( $id, array( 'pending_sha' => '', 'pending_ref' => '', 'pending_msg' => '' ) );
		self::back( 'Pending update dismissed.', 'success', array( 'view' => 'versions', 'id' => $id ) );
	}

	public static function action_settings() {
		self::guard( 'settings' );
		$in       = (array) self::req( 's', array() );
		$settings = Git_Pilot_Store::settings();
		$old      = $settings['poll_interval'];

		$settings['environment']   = sanitize_key( isset( $in['environment'] ) ? $in['environment'] : 'production' );
		$settings['poll_interval'] = isset( $in['poll_interval'] ) && in_array( $in['poll_interval'], array( 'git_pilot_5min', 'git_pilot_15min', 'hourly', 'twicedaily', 'never' ), true ) ? $in['poll_interval'] : 'git_pilot_15min';
		$settings['notify_email']  = sanitize_email( isset( $in['notify_email'] ) ? $in['notify_email'] : '' );
		$settings['notify_on']     = isset( $in['notify_on'] ) && in_array( $in['notify_on'], array( 'none', 'failure', 'all' ), true ) ? $in['notify_on'] : 'failure';
		$settings['self_update']   = isset( $in['self_update'] ) && 'off' === $in['self_update'] ? 'off' : 'on';
		$settings['github_client'] = preg_replace( '/[^A-Za-z0-9._\-]/', '', isset( $in['github_client'] ) ? $in['github_client'] : '' );

		$host  = strtolower( preg_replace( '/[^A-Za-z0-9.\-:]/', '', isset( $in['token_host'] ) ? $in['token_host'] : '' ) );
		$token = isset( $in['token_value'] ) ? trim( $in['token_value'] ) : '';
		if ( '' !== $host && '' !== $token ) {
			$settings['tokens'][ $host ] = Git_Pilot_Crypto::encrypt( $token );
		}
		Git_Pilot_Store::save_settings( $settings );
		if ( $old !== $settings['poll_interval'] ) {
			Git_Pilot_Poller::schedule();
		}
		Git_Pilot_Self_Update::clear();
		if ( Git_Pilot_Self_Update::enabled() ) {
			Git_Pilot_Self_Update::check_now();
		}
		self::back( 'Settings saved.', 'success', array( 'view' => 'settings' ) );
	}

	/** Send the browser to GitHub with the app details filled in (GitHub only accepts them as a POST form). */
	public static function action_app_start() {
		self::guard( 'app_start' );
		$org                = preg_replace( '/[^A-Za-z0-9-]/', '', (string) self::req( 'org' ) );
		list( $url, $data ) = Git_Pilot_GitHub_App::start( $org );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		printf(
			'<!DOCTYPE html><meta charset="utf-8"><title>Connecting to GitHub</title><form id="f" method="post" action="%s"><input type="hidden" name="manifest" value="%s"><p>Taking you to GitHub… <button>Continue</button></p></form><script>document.getElementById("f").submit();</script>',
			esc_url( $url ),
			esc_attr( wp_json_encode( $data ) )
		);
		exit;
	}

	/** Browser returning from GitHub: first after creating the app, then after choosing repositories. */
	public static function github_return() {
		// phpcs:disable WordPress.Security.NonceVerification -- protected by the one-time state value.
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$setup = isset( $_GET['installation_id'], $_GET['setup_action'] );
		// phpcs:enable
		$created = '' !== $code && 0 === strpos( $state, 'gp' );
		if ( ( ! $created && ! $setup ) || ! current_user_can( self::cap() ) ) {
			return;
		}
		if ( $created ) {
			$app = Git_Pilot_GitHub_App::finish( $code, $state );
			if ( is_wp_error( $app ) ) {
				self::back( 'GitHub was not connected. ' . $app->get_error_message(), 'error', array( 'view' => 'github' ) );
			}
			Git_Pilot_Self_Update::token_added();
			wp_redirect( Git_Pilot_GitHub_App::install_url( $app ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- github.com.
			exit;
		}
		Git_Pilot_GitHub_App::forget();
		self::back( 'GitHub is connected. The repositories you chose now work without a token.', 'success', array( 'view' => 'github' ) );
	}

	public static function action_app_remove() {
		self::guard( 'app_remove' );
		Git_Pilot_GitHub_App::remove( (int) self::req( 'app' ) );
		self::back( 'GitHub connection removed from this site. You can also delete the app on GitHub: Settings → Developer settings → GitHub Apps.', 'success', array( 'view' => 'github' ) );
	}

	/** Token pasted in the GitHub, Bitbucket or GitLab tab: check it, then save it for all repositories on that host. */
	public static function action_host_token() {
		self::guard( 'host_token' );
		$provider = sanitize_key( self::req( 'provider' ) );
		$provider = in_array( $provider, array( 'github', 'gitlab', 'bitbucket' ), true ) ? $provider : 'github';
		$label    = Git_Pilot_Provider::labels()[ $provider ];
		$tab      = array( 'view' => $provider );
		$token    = trim( (string) self::req( 'token' ) );
		$host     = Git_Pilot_Provider::DEFAULT_HOSTS[ $provider ];
		if ( 'gitlab' === $provider && '' !== trim( (string) self::req( 'host' ) ) ) {
			$host = strtolower( preg_replace( array( '#^https?://#i', '#/.*$#', '/[^A-Za-z0-9.\-:]/' ), '', trim( (string) self::req( 'host' ) ) ) );
		}
		if ( '' === $token || '' === $host ) {
			self::back( 'Paste the token first.', 'error', $tab );
		}
		$login = Git_Pilot_Provider::account_login( $provider, $host, $token );
		if ( is_wp_error( $login ) && 'git_pilot_bad_token' === $login->get_error_code() ) {
			self::back( 'Not saved. ' . $login->get_error_message(), 'error', $tab );
		}
		$settings                    = Git_Pilot_Store::settings();
		$settings['tokens'][ $host ] = Git_Pilot_Crypto::encrypt( $token );
		if ( 'gitlab' === $provider ) {
			$settings['gitlab_host'] = 'gitlab.com' === $host ? '' : $host;
		}
		Git_Pilot_Store::save_settings( $settings );
		Git_Pilot_Self_Update::token_added();
		if ( is_wp_error( $login ) ) {
			self::back( 'Token saved, but it could not be checked: ' . $login->get_error_message(), 'warning', $tab );
		}
		self::back( sprintf( 'Token saved. Connected to %s as %s.', $label, $login ), 'success', $tab );
	}

	/** One pasted link: find branch, type and folder, set up the webhook and install. Uses the saved token. */
	public static function action_quick_add() {
		self::guard( 'quick_add' );
		$res   = Git_Pilot_Bulk::install( trim( (string) self::req( 'url' ) ) );
		$types = array(
			'installed' => 'success',
			'error'     => 'error',
		);
		self::back( $res[1], isset( $types[ $res[0] ] ) ? $types[ $res[0] ] : 'warning' );
	}

	public static function action_disconnect() {
		self::guard( 'disconnect' );
		$settings = Git_Pilot_Store::settings();
		unset( $settings['tokens'][ sanitize_text_field( self::req( 'host' ) ) ] );
		Git_Pilot_Store::save_settings( $settings );
		self::back( 'Token removed.', 'success', array( 'view' => in_array( self::req( 'tab' ), array( 'github', 'gitlab', 'bitbucket' ), true ) ? self::req( 'tab' ) : 'settings' ) );
	}

	public static function action_self_check() {
		self::guard( 'self_check' );
		$remote = Git_Pilot_Self_Update::check_now();
		if ( is_wp_error( $remote ) ) {
			self::back( 'Could not check for a Git Pilot update: ' . $remote->get_error_message(), 'error', array( 'view' => 'settings' ) );
		}
		if ( version_compare( $remote['version'], GIT_PILOT_VERSION, '>' ) ) {
			self::back( sprintf( 'Git Pilot %s is available (you run %s). Use "Update Git Pilot now" above.', $remote['version'], GIT_PILOT_VERSION ), 'warning', array( 'view' => 'settings' ) );
		}
		self::back( sprintf( 'Git Pilot %s is the newest version.', GIT_PILOT_VERSION ), 'success', array( 'view' => 'settings' ) );
	}

	public static function action_export() {
		self::guard( 'export' );
		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'Content-Disposition: attachment; filename=git-pilot-' . gmdate( 'Ymd' ) . '.json' );
		echo wp_json_encode( array( 'git_pilot' => 1, 'packages' => Git_Pilot_Store::export() ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	public static function action_import() {
		self::guard( 'import' );
		$json = (string) self::req( 'json' );
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( '' === trim( $json ) && ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
			$json = (string) file_get_contents( $_FILES['file']['tmp_name'] ); // phpcs:ignore
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || ! isset( $data['packages'] ) || ! is_array( $data['packages'] ) ) {
			self::back( 'That is not a Git Pilot export file.', 'error', array( 'view' => 'settings' ) );
		}
		$n = Git_Pilot_Store::import( $data['packages'] );
		self::back( sprintf( 'Imported %d package(s). Add tokens for private repositories, then deploy each once.', $n ) );
	}

	public static function action_clear_log() {
		self::guard( 'clear_log' );
		Git_Pilot_Log::clear();
		self::back( 'Log cleared.', 'success', array( 'view' => 'log' ) );
	}

	public static function ajax_device_start() {
		check_ajax_referer( 'git_pilot_device' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$res = Git_Pilot_Device_Flow::start();
		is_wp_error( $res ) ? wp_send_json_error( $res->get_error_message() ) : wp_send_json_success( $res );
	}

	/**
	 * List branches, tags or commits of a repository straight from the form, before or after saving.
	 * Uses the token typed in the form, else the package's saved token, else the account token for the host.
	 */
	public static function ajax_browse() {
		check_ajax_referer( 'git_pilot_browse' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$url = sanitize_text_field( wp_unslash( isset( $_POST['repo_url'] ) ? $_POST['repo_url'] : '' ) );
		if ( '' === trim( $url ) ) {
			wp_send_json_error( 'Enter the repository URL first.' );
		}
		$pkg   = array_merge( Git_Pilot_Store::package_defaults(), Git_Pilot_Provider::parse_url( $url, sanitize_key( wp_unslash( isset( $_POST['provider'] ) ? $_POST['provider'] : 'github' ) ) ) );
		$saved = Git_Pilot_Store::get( sanitize_key( wp_unslash( isset( $_POST['id'] ) ? $_POST['id'] : '' ) ) );
		$typed = trim( (string) wp_unslash( isset( $_POST['token'] ) ? $_POST['token'] : '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $typed ) {
			$pkg['token'] = Git_Pilot_Crypto::encrypt( $typed );
		} elseif ( $saved && $saved['repo'] === $pkg['repo'] ) {
			$pkg['token'] = $saved['token'];
		}
		$prov = Git_Pilot_Provider::for_package( $pkg, true );
		$kind = sanitize_key( wp_unslash( isset( $_POST['kind'] ) ? $_POST['kind'] : 'branches' ) );
		if ( 'commits' === $kind ) {
			$branch = preg_replace( '#[^A-Za-z0-9._/\-]#', '', (string) wp_unslash( isset( $_POST['branch'] ) ? $_POST['branch'] : '' ) );
			$list   = $prov->commits( '' !== $branch ? $branch : 'main', 25 );
		} else {
			$list = $prov->refs( 'tags' === $kind ? 'tags' : 'branches', 100 );
		}
		if ( is_wp_error( $list ) ) {
			wp_send_json_error( $list->get_error_message() );
		}
		wp_send_json_success(
			array(
				'items'    => $list,
				'deployed' => $saved ? $saved['deployed_sha'] : '',
			)
		);
	}

	/** Open the token page that matches the repository typed in the form. */
	public static function ajax_token_page() {
		check_ajax_referer( 'git_pilot_browse' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( 'forbidden', 403 );
		}
		$provider = sanitize_key( wp_unslash( isset( $_GET['provider'] ) ? $_GET['provider'] : 'github' ) );
		$url      = sanitize_text_field( wp_unslash( isset( $_GET['repo_url'] ) ? $_GET['repo_url'] : '' ) );
		$in       = self::sanitize_package( Git_Pilot_Provider::parse_url( $url, $provider ) );
		wp_redirect( Git_Pilot_Provider::token_page( $in['provider'], $in['host'], $in['repo'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- the admin's own git host.
		exit;
	}

	public static function ajax_device_poll() {
		check_ajax_referer( 'git_pilot_device' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		$res = Git_Pilot_Device_Flow::poll();
		is_wp_error( $res ) ? wp_send_json_error( $res->get_error_message() ) : wp_send_json_success( $res );
	}

	/* ---------- screens ---------- */

	public static function render() {
		if ( ! current_user_can( self::cap() ) ) {
			return;
		}
		$view = sanitize_key( isset( $_GET['view'] ) ? wp_unslash( $_GET['view'] ) : 'list' ); // phpcs:ignore WordPress.Security.NonceVerification
		$id   = sanitize_key( isset( $_GET['id'] ) ? wp_unslash( $_GET['id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification
		$env  = Git_Pilot_Store::settings()['environment'];
		echo '<div class="wrap git-pilot"><h1 class="wp-heading-inline">Git Pilot</h1> ';
		printf( '<span class="gp-env gp-env-%1$s">%1$s</span>', esc_html( $env ) );
		self::styles();
		$tabs = array(
			'list'     => 'Packages',
			'edit'     => 'Add package',
			'github'    => 'GitHub',
			'bitbucket' => 'Bitbucket',
			'gitlab'    => 'GitLab',
			'settings' => 'Settings',
			'log'      => 'Log',
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $label ) {
			$active = ( $k === $view || ( 'versions' === $view && 'list' === $k ) ) && ! ( 'edit' === $k && $id );
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( array( 'view' => $k ) ) ), $active ? ' nav-tab-active' : '', esc_html( 'edit' === $k && $id && 'edit' === $view ? 'Edit package' : $label ) );
		}
		echo '</nav>';
		$new = Git_Pilot_Self_Update::available();
		if ( $new ) {
			printf(
				'<div class="notice notice-info"><p>Git Pilot <strong>%s</strong> is available (you run %s). %s <a class="button button-primary" href="%s">Update Git Pilot now</a></p></div>',
				esc_html( $new['version'] ),
				esc_html( GIT_PILOT_VERSION ),
				Git_Pilot_Self_Update::enabled() ? 'It also installs by itself at the next scheduled check.' : 'Automatic updates are off, so use the button.',
				esc_url( self::action_url( 'self_update' ) )
			);
		}
		$notice = get_transient( 'git_pilot_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'git_pilot_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
		switch ( $view ) {
			case 'edit':
				self::screen_edit( $id );
				break;
			case 'versions':
				self::screen_versions( $id );
				break;
			case 'github':
				self::screen_github();
				break;
			case 'bitbucket':
			case 'gitlab':
				self::screen_host( $view );
				break;
			case 'settings':
				self::screen_settings();
				break;
			case 'log':
				self::screen_log();
				break;
			default:
				self::screen_list();
		}
		echo '</div>';
	}

	private static function styles() {
		?>
		<style>
			.git-pilot .gp-env{display:inline-block;padding:2px 10px;border-radius:12px;font-weight:600;text-transform:uppercase;font-size:11px;background:#dcdcde;vertical-align:middle}
			.git-pilot .gp-env-production{background:#d63638;color:#fff}.git-pilot .gp-env-staging{background:#dba617;color:#000}.git-pilot .gp-env-development,.git-pilot .gp-env-local{background:#00a32a;color:#fff}
			.git-pilot code.gp-sha{font-size:12px}.git-pilot .gp-badge{display:inline-block;padding:1px 7px;border-radius:9px;font-size:11px;background:#f0f0f1;margin-left:4px}
			.git-pilot .gp-pinned{background:#2271b1;color:#fff}.git-pilot .gp-ok{background:#00a32a;color:#fff}.git-pilot .gp-pending{background:#dba617}.git-pilot .gp-err{color:#b32d2e}
			.git-pilot .gp-hook{font-family:monospace;width:100%;max-width:640px}.git-pilot .gp-box{background:#fff;border:1px solid #c3c4c7;padding:12px 16px;margin:16px 0;max-width:1100px}
			.git-pilot .gp-current{background:#edfaef}.git-pilot table.widefat td{vertical-align:middle}.git-pilot .gp-inline{display:inline}.git-pilot .gp-section{scroll-margin-top:40px;margin-top:24px}.git-pilot .gp-section h2 small{font-weight:400}.git-pilot .gp-load-error{color:#b32d2e}.git-pilot .gp-scroll{max-height:420px;overflow:auto}.git-pilot .button.gp-danger{color:#b32d2e;border-color:#b32d2e}.git-pilot .gp-scroll .check-column{padding:8px 4px 8px 10px}.git-pilot table.widefat th.check-column{vertical-align:middle}.git-pilot th.check-column input{margin-top:0}
		</style>
		<?php
	}

	private static function screen_list() {
		$all = Git_Pilot_Store::all();
		Git_Pilot_Bulk::panel();
		if ( ! $all ) {
			printf( '<p>No packages yet. Paste a link above, or use <a href="%s">Add package</a> to choose the options yourself. Private repositories need a token from the GitHub, Bitbucket or GitLab tab first.</p>', esc_url( self::url( array( 'view' => 'edit' ) ) ) );
		}
		$refreshed = 0;
		foreach ( $all as $k => $p ) {
			if ( $refreshed < 5 && ( ! $p['checked_at'] || time() - $p['checked_at'] > 900 ) ) {
				$all[ $k ] = Git_Pilot_Poller::refresh( $p ); // A few live checks per page view; the rest come from the scheduled check.
				++$refreshed;
			}
		}
		$names = array_values( self::updatable() );
		if ( 'update' === Git_Pilot_Self_Update::state()[0] ) {
			$names[] = 'git-pilot';
		}
		printf( '<p style="margin-top:12px"><a class="button" href="%s">Check all for updates now</a>', esc_url( self::action_url( 'check_all' ) ) );
		if ( $names ) {
			$more = count( $names ) - 6;
			printf(
				' <a class="button button-primary" id="gp-update-all" href="%s" title="%s" onclick="if(this.dataset.busy)return false;this.dataset.busy=1;this.textContent=\'Updating…\'">Update all (%s)</a>',
				esc_url( self::action_url( 'update_all' ) ),
				esc_attr( implode( ', ', $names ) ),
				esc_html( implode( ', ', array_slice( $names, 0, 6 ) ) . ( $more > 0 ? ' and ' . $more . ' more' : '' ) )
			);
		}
		$slow = array_filter(
			$all,
			static function ( $p ) {
				return 'off' !== $p['mode'] && 'on' !== $p['hook_state'] && ! Git_Pilot_Webhook::seen( $p['id'] ) && Git_Pilot_Provider::can_webhook( $p );
			}
		);
		if ( $slow ) {
			printf( ' <a class="button" href="%s">Make updates instant (%d)</a>', esc_url( self::action_url( 'hook_all' ) ), count( $slow ) );
		}
		echo '</p>';
		printf( '<form method="post" id="gp-packages" action="%s"><input type="hidden" name="action" value="git_pilot_remove">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'git_pilot_remove' );
		if ( $all ) {
			echo '<p>With ticked: <button class="button" name="unlink_ticked" value="1">Remove link</button> <button class="button gp-danger" name="delete_ticked" value="1">Delete from site</button> <span class="description">Remove link keeps the files on the site. Delete also removes the files.</span></p>';
		}
		echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" aria-label="Tick all packages"></td><th>Package</th><th>Repository</th><th>Tracks</th><th>Installed version</th><th>Deployed</th><th>Auto-pull</th><th>Actions</th></tr></thead><tbody>';
		self::self_row();
		foreach ( $all as $p ) {
			$prov = Git_Pilot_Provider::for_package( $p );
			printf( '<tr><th class="check-column"><input type="checkbox" name="ids[]" value="%s" data-name="%s" aria-label="Tick %s"></th>', esc_attr( $p['id'] ), esc_attr( $p['slug'] ), esc_attr( $p['slug'] ) );
			echo '<td><strong>' . esc_html( $p['slug'] ) . '</strong> <span class="gp-badge">' . esc_html( $p['type'] ) . '</span>';
			if ( $p['pinned'] ) {
				echo '<span class="gp-badge gp-pinned">pinned</span>';
			}
			if ( $p['pending_sha'] ) {
				echo '<span class="gp-badge gp-pending">update waiting</span>';
			}
			if ( $p['last_error'] ) {
				echo '<br><small class="gp-err">' . esc_html( $p['last_error'] ) . '</small>';
			}
			echo '</td><td><a href="' . esc_url( $prov->web_url() ) . '" target="_blank" rel="noopener">' . esc_html( $p['repo'] ) . '</a><br><small>' . esc_html( Git_Pilot_Provider::labels()[ $p['provider'] ] . ( $p['subdir'] ? ' · /' . $p['subdir'] : '' ) ) . '</small></td>';
			echo '<td>' . esc_html( 'tag' === $p['track'] ? 'newest tag' : Git_Pilot_Store::branch_for( $p ) ) . '</td><td>';
			self::version_cell( $p );
			echo '</td><td>';
			if ( $p['deployed_sha'] ) {
				printf( '<a href="%s" target="_blank" rel="noopener"><code class="gp-sha">%s</code></a> %s<br><small>%s ago</small>', esc_url( $prov->commit_url( $p['deployed_sha'] ) ), esc_html( substr( $p['deployed_sha'], 0, 7 ) ), esc_html( wp_trim_words( $p['deployed_msg'], 8 ) ), esc_html( human_time_diff( $p['deployed_at'] ) ) );
			} else {
				echo '<em>never</em>';
			}
			$modes = array( 'auto' => 'on push', 'approve' => 'needs approval', 'off' => 'off' );
			echo '</td><td>' . esc_html( $modes[ $p['mode'] ] );
			self::speed_cell( $p );
			echo '</td><td>';
			printf( '<a class="button button-primary" href="%s">Deploy latest</a> ', esc_url( self::action_url( 'deploy', array( 'id' => $p['id'] ) ) ) );
			$versions = self::url( array( 'view' => 'versions', 'id' => $p['id'] ) );
			foreach ( array( 'branches' => 'Branches', 'commits' => 'Commits', 'tags' => 'Tags' ) as $k => $l ) {
				printf( '<a class="button" href="%s">%s</a> ', esc_url( $versions . '#gp-' . $k ), esc_html( $l ) );
			}
			printf( '<a class="button" href="%s">Check</a> ', esc_url( self::action_url( 'check', array( 'id' => $p['id'] ) ) ) );
			printf( '<a class="button" href="%s">Edit</a> ', esc_url( self::url( array( 'view' => 'edit', 'id' => $p['id'] ) ) ) );
			printf( '<button class="button" name="unlink_one" value="%1$s" data-name="%2$s">Remove link</button> <button class="button gp-danger" name="delete_one" value="%1$s" data-name="%2$s">Delete</button>', esc_attr( $p['id'] ), esc_attr( $p['slug'] ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></form>';
		?>
		<script>
		document.getElementById('gp-packages').addEventListener('submit',function(e){
			var b=e.submitter,n=b&&b.dataset.name?[b.dataset.name]:[].map.call(this.querySelectorAll('[name="ids[]"]:checked'),function(x){return x.dataset.name;});
			if(!b||!n.length){e.preventDefault();if(b)alert('Tick at least one package first.');return;}
			var del=b.name.indexOf('delete')===0;
			if(!confirm(del?'Delete from this site, files included?\n\n'+n.join('\n')+'\n\nActive plugins are switched off first, and a plugin may remove its own data. In the repository only the webhook for this site is removed; the code is not touched.':'Remove the link to Git?\n\n'+n.join('\n')+'\n\nThe files stay on the site but no longer update from Git. The webhook in the repository is removed too.'))e.preventDefault();
		});
		</script>
		<?php
	}

	/** Git Pilot itself: always first in the list, cannot be removed or edited, updates itself. */
	private static function self_row() {
		list( $state, $label, $checked, $updated ) = Git_Pilot_Self_Update::state();
		$badge = array(
			'latest' => 'gp-ok',
			'update' => 'gp-pending',
		);
		$repo  = 'https://github.com/' . Git_Pilot_Self_Update::REPO;
		echo '<tr id="gp-self"><th class="check-column"></th><td><strong>git-pilot</strong> <span class="gp-badge">plugin</span><span class="gp-badge">built in</span></td>';
		printf( '<td><a href="%s" target="_blank" rel="noopener">%s</a><br><small>GitHub</small></td><td>%s</td>', esc_url( $repo ), esc_html( Git_Pilot_Self_Update::REPO ), esc_html( Git_Pilot_Self_Update::BRANCH ) );
		printf(
			'<td><strong>%s</strong><br><small>updated %s</small><br><span class="gp-badge %s">%s</span>%s</td>',
			esc_html( GIT_PILOT_VERSION ),
			esc_html( wp_date( get_option( 'date_format' ) . ' H:i', $updated ) ),
			esc_attr( isset( $badge[ $state ] ) ? $badge[ $state ] : '' ),
			esc_html( $label ),
			$checked ? ' <small title="last checked">' . esc_html( human_time_diff( $checked ) ) . ' ago</small>' : ''
		);
		echo '<td><em>through WordPress updates</em></td><td>' . ( Git_Pilot_Self_Update::enabled() ? 'automatic' : 'off' ) . '</td><td>';
		if ( 'update' === $state ) {
			printf( '<a class="button button-primary" href="%s">Update now</a> ', esc_url( self::action_url( 'self_update' ) ) );
		}
		printf( '<a class="button" href="%s">Check</a> ', esc_url( self::action_url( 'self_check' ) ) );
		printf( '<a class="button" href="%s">Settings</a></td></tr>', esc_url( self::url( array( 'view' => 'settings' ) ) ) );
	}

	/** "1.7.2 · updated 20 Dec 2026 · latest" block. */
	private static function version_cell( array $p ) {
		$inst = Git_Pilot_Deployer::installed( $p );
		if ( ! $inst ) {
			echo '<em>not installed</em>';
			return;
		}
		echo '<strong>' . esc_html( '' !== $inst['version'] ? $inst['version'] : '(no version)' ) . '</strong>';
		if ( $p['deployed_at'] ) {
			$when = wp_date( get_option( 'date_format' ) . ' H:i', $p['deployed_at'] );
		} else {
			$mtime = @filemtime( Git_Pilot_Deployer::target_dir( $p ) . '/' . $inst['file'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$when  = $mtime ? wp_date( get_option( 'date_format' ), $mtime ) . ' (file date)' : '';
		}
		if ( $when ) {
			echo '<br><small>updated ' . esc_html( $when ) . '</small>';
		}
		list( $state, $label ) = Git_Pilot_Poller::status( $p );
		$class = array(
			'latest'  => 'gp-ok',
			'update'  => 'gp-pending',
			'unknown' => '',
			'missing' => '',
		);
		echo '<br><span class="gp-badge ' . esc_attr( $class[ $state ] ) . '">' . esc_html( $label ) . '</span>';
		if ( $p['checked_at'] ) {
			echo ' <small title="last checked">' . esc_html( human_time_diff( $p['checked_at'] ) ) . ' ago</small>';
		}
	}

	private static function screen_edit( $id ) {
		$p     = $id ? Git_Pilot_Store::get( $id ) : null;
		$isnew = ! $p;
		$p     = $p ? $p : Git_Pilot_Store::package_defaults();
		$repo  = '' === $p['repo'] ? '' : Git_Pilot_Provider::for_package( $p )->web_url();
		$fixed = ! $isnew && Git_Pilot_Deployer::installed( $p );
		if ( $isnew ) {
			Git_Pilot_Bulk::panel();
			echo '<h2>Or add one with your own options</h2>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="git_pilot_save">
			<input type="hidden" name="id" value="<?php echo esc_attr( $p['id'] ); ?>">
			<?php wp_nonce_field( 'git_pilot_save' ); ?>
			<table class="form-table" role="presentation">
				<tr><th><label for="gp-url">Repository URL</label></th><td>
					<input id="gp-url" name="pkg[repo_url]" type="text" class="regular-text code" required value="<?php echo esc_attr( $repo ); ?>" placeholder="https://github.com/owner/my-plugin">
					<p class="description">GitHub, GitLab, Bitbucket, Gitea, Forgejo or Codeberg, including self-hosted servers. Paste the address from your browser.</p>
					<p><label>Host type for self-hosted URLs: <select id="gp-provider" name="pkg[provider]">
					<?php foreach ( Git_Pilot_Provider::labels() as $k => $l ) : ?>
						<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $p['provider'], $k ); ?>><?php echo esc_html( $l ); ?></option>
					<?php endforeach; ?>
					</select></label></p>
				</td></tr>
				<tr><th>Type</th><td>
					<label><input type="radio" name="pkg[type]" value="auto" <?php checked( $isnew ); ?>> Detect automatically</label> &nbsp;
					<label><input type="radio" name="pkg[type]" value="plugin" <?php checked( ! $isnew && 'plugin' === $p['type'] ); ?>> Plugin</label> &nbsp;
					<label><input type="radio" name="pkg[type]" value="theme" <?php checked( ! $isnew && 'theme' === $p['type'] ); ?>> Theme</label>
					<p class="description">Detection looks for a <code>style.css</code> with “Theme Name” (theme) or a PHP file with “Plugin Name” (plugin).</p>
				</td></tr>
				<tr><th><label for="gp-slug">Folder name</label></th><td>
					<input id="gp-slug" name="pkg[slug]" type="text" class="regular-text code" value="<?php echo esc_attr( $p['slug'] ); ?>" placeholder="defaults to the repository name"<?php echo $fixed ? ' readonly' : ''; ?>>
					<?php if ( $fixed ) : ?>
						<p class="description"><?php echo 'plugin' === $p['type'] ? 'The plugin is installed here. To change the name, use <a href="#gp-rename">Rename folder</a> below.' : 'The theme is installed here. WordPress stores its settings under this name, so it stays the same.'; ?></p>
					<?php else : ?>
						<p class="description">Folder inside wp-content/plugins or wp-content/themes. Use an existing folder's name to take over a plugin/theme you already have.</p>
					<?php endif; ?>
				</td></tr>
				<tr><th><label for="gp-subdir">Folder in repository</label></th><td>
					<input id="gp-subdir" name="pkg[subdir]" type="text" class="regular-text code" value="<?php echo esc_attr( $p['subdir'] ); ?>" placeholder="(repository root)">
					<p class="description">For monorepos, e.g. <code>wp-content/themes/my-theme</code>.</p>
				</td></tr>
				<tr><th>Deploy from</th><td>
					<label><input type="radio" name="pkg[track]" value="branch" <?php checked( $p['track'], 'branch' ); ?>> Branch</label>
					<input id="gp-branch" name="pkg[branch]" type="text" class="code" value="<?php echo esc_attr( $p['branch'] ); ?>"> &nbsp;
					<label><input type="radio" name="pkg[track]" value="tag" <?php checked( $p['track'], 'tag' ); ?>> Newest tag / release</label>
					<p>
						<button type="button" class="button gp-browse" data-kind="branches">List branches</button>
						<button type="button" class="button gp-browse" data-kind="commits">Show commits</button>
						<button type="button" class="button gp-browse" data-kind="tags">List tags</button>
						<span id="gp-browse-status" class="description"></span>
					</p>
					<div id="gp-browse-out"></div>
					<p class="description">Click a branch to use it and see its commits.<?php echo $isnew ? ' Works before saving; private repositories need the token above.' : ' Deploy buttons appear for this package.'; ?></p>
				</td></tr>
				<tr><th>Branch per environment</th><td>
					<?php
					$envs = array( 'production', 'staging', 'development', 'local' );
					foreach ( $envs as $e ) {
						printf( '<label style="display:inline-block;margin-right:12px">%s <input name="pkg[env_branches][%s]" type="text" class="code" size="12" value="%s" placeholder="(default)"></label>', esc_html( $e ), esc_attr( $e ), esc_attr( isset( $p['env_branches'][ $e ] ) ? $p['env_branches'][ $e ] : '' ) );
					}
					?>
					<p class="description">Optional. This site is <strong><?php echo esc_html( Git_Pilot_Store::settings()['environment'] ); ?></strong>. Example: staging follows <code>develop</code>, production follows <code>main</code>. Export the config from one site and import it on the other.</p>
				</td></tr>
				<tr><th><label for="gp-token">Access token</label></th><td>
					<input id="gp-token" name="pkg[token]" type="password" class="regular-text code" autocomplete="new-password" placeholder="<?php echo $p['token'] ? esc_attr( 'saved — leave empty to keep' ) : esc_attr( 'only for private repositories' ); ?>">
					<?php if ( $p['token'] ) : ?>
						<label><input type="checkbox" name="pkg[token_clear]" value="1"> remove saved token</label>
					<?php endif; ?>
					<a class="button" id="gp-get-token" target="_blank" rel="noopener" href="<?php echo esc_url( Git_Pilot_Provider::token_page( $p['provider'], $p['host'], $p['repo'] ) ); ?>">Get a token</a>
					<p class="description">Leave empty for public repositories, and for GitHub repositories connected in <a href="<?php echo esc_url( self::url( array( 'view' => 'github' ) ) ); ?>">the GitHub tab</a>. <em>Get a token</em> opens the right page for the repository above; the token needs read access to code. Stored encrypted.</p>
				</td></tr>
				<tr><th>When you push</th><td>
					<label><input type="radio" name="pkg[mode]" value="auto" <?php checked( $p['mode'], 'auto' ); ?>> Pull and deploy automatically</label><br>
					<label><input type="radio" name="pkg[mode]" value="approve" <?php checked( $p['mode'], 'approve' ); ?>> Wait for my approval (shows "update waiting")</label><br>
					<label><input type="radio" name="pkg[mode]" value="off" <?php checked( $p['mode'], 'off' ); ?>> Do nothing (manual deploys only)</label><br><br>
					<label><input type="checkbox" name="pkg[poll]" value="1" <?php checked( $p['poll'] ); ?>> Also check for new commits on a schedule (works when the git host can't reach this site)</label>
					<?php if ( $isnew ) : ?>
						<br><label><input type="checkbox" name="pkg[hook]" value="1" checked> Set up the webhook for me (needs a saved GitHub, Bitbucket or GitLab token)</label>
					<?php endif; ?>
				</td></tr>
				<tr><th>Backups</th><td>
					Keep <input name="pkg[keep_backups]" type="number" min="0" max="20" value="<?php echo esc_attr( $p['keep_backups'] ); ?>" class="small-text"> previous versions on the server for instant rollback.
					<p class="description">Old versions go to <code>wp-content/git-pilot-backups</code>. WordPress does not run them; the version in use is always in the plugins or themes folder.</p>
				</td></tr>
				<tr><th>First install</th><td><label><input type="checkbox" name="pkg[activate]" value="1" <?php checked( $p['activate'] ); ?>> Activate the plugin after it is installed the first time</label></td></tr>
			</table>
			<?php submit_button( $isnew ? 'Add package' : 'Save changes' ); ?>
		</form>
		<?php self::browse_script( $p['id'] ); ?>
		<?php
		if ( $fixed && 'plugin' === $p['type'] ) {
			?>
			<div class="gp-box" id="gp-rename">
				<h2>Rename folder</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Rename the plugin folder to '+this.folder.value+'?')">
					<input type="hidden" name="action" value="git_pilot_rename"><input type="hidden" name="id" value="<?php echo esc_attr( $p['id'] ); ?>">
					<?php wp_nonce_field( 'git_pilot_rename' ); ?>
					<p><code>plugins/</code><input name="folder" type="text" class="regular-text code" required aria-label="New folder name" value="<?php echo esc_attr( sanitize_title( str_replace( array( '.', '_' ), '-', basename( '' !== $p['subdir'] ? $p['subdir'] : $p['repo'] ) ) ) ); ?>"> <button class="button">Rename folder</button></p>
					<p class="description">Moves the plugin and its backups and keeps it active. After a repository is renamed this happens by itself when the folder had the repository's name. A few plugins store their own folder path, so check the site afterwards.</p>
				</form>
			</div>
			<?php
		}
		if ( ! $isnew ) {
			self::webhook_help( $p );
			printf(
				'<p><a class="button-link-delete" href="%s" onclick="return confirm(\'Unlink this package? Files stay in place.\')">Unlink package</a></p>',
				esc_url( self::action_url( 'delete', array( 'id' => $p['id'] ) ) )
			);
		}
	}

	private static function browse_script( $id ) {
		$deploy = $id ? wp_nonce_url( add_query_arg( array( 'action' => 'git_pilot_deploy', 'id' => $id ), admin_url( 'admin-post.php' ) ), 'git_pilot_deploy' ) : '';
		?>
		<script>
		(function(){
			var out=document.getElementById('gp-browse-out'),status=document.getElementById('gp-browse-status'),branch=document.getElementById('gp-branch');
			var deployUrl=<?php echo wp_json_encode( $deploy ); ?>;
			function esc(t){var d=document.createElement('div');d.textContent=t==null?'':String(t);return d.innerHTML;}
			function ago(d){if(!d)return '';var s=(Date.now()-new Date(d))/1000;if(s<3600)return Math.max(1,Math.round(s/60))+' min ago';if(s<86400)return Math.round(s/3600)+' h ago';return Math.round(s/86400)+' days ago';}
			function deployLinks(ref){if(!deployUrl)return '';var u=deployUrl+'&ref='+encodeURIComponent(ref);return '<a class="button button-small" href="'+u+'">Deploy</a> <a class="button button-small" href="'+u+'&pin=1">Deploy &amp; pin</a>';}
			function load(kind){
				var f=new FormData();
				f.append('action','git_pilot_browse');f.append('_ajax_nonce',<?php echo wp_json_encode( wp_create_nonce( 'git_pilot_browse' ) ); ?>);
				f.append('id',<?php echo wp_json_encode( $id ); ?>);f.append('kind',kind);
				f.append('repo_url',document.getElementById('gp-url').value);
				f.append('provider',document.getElementById('gp-provider').value);
				f.append('token',(document.getElementById('gp-token')||{}).value||'');
				f.append('branch',branch.value);
				status.textContent='Loading…';
				fetch(ajaxurl,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(r){
					if(!r.success){status.textContent='';out.innerHTML='<div class="notice notice-error inline"><p>'+esc(r.data)+'</p></div>';return;}
					var items=r.data.items,dep=r.data.deployed,h='';
					status.textContent=items.length+' '+kind+(kind==='commits'?' on '+branch.value:'');
					if(kind==='commits'){
						h='<table class="widefat striped" style="max-width:1000px"><thead><tr><th>Commit</th><th>Message</th><th>Author</th><th>When</th><th></th></tr></thead><tbody>';
						items.forEach(function(c){var cur=dep&&c.sha===dep;h+='<tr'+(cur?' class="gp-current"':'')+'><td><a target="_blank" rel="noopener" href="'+esc(c.url)+'"><code>'+esc(c.short)+'</code></a></td><td>'+esc(c.message)+(cur?' <span class="gp-badge">running</span>':'')+'</td><td>'+esc(c.author)+'</td><td>'+esc(ago(c.date))+'</td><td>'+(cur?'':deployLinks(c.sha))+'</td></tr>';});
						h+='</tbody></table>';
					}else{
						h='<table class="widefat striped" style="max-width:1000px"><thead><tr><th>'+(kind==='tags'?'Tag':'Branch')+'</th><th>Commit</th><th></th></tr></thead><tbody>';
						items.forEach(function(b){var cur=dep&&b.sha===dep;h+='<tr'+(cur?' class="gp-current"':'')+'><td><strong>'+esc(b.name)+'</strong>'+(b.name===branch.value&&kind==='branches'?' <span class="gp-badge">selected</span>':'')+(cur?' <span class="gp-badge">running</span>':'')+'</td><td><code>'+esc((b.sha||'').substr(0,7))+'</code></td><td>'+(kind==='branches'?'<button type="button" class="button button-small gp-use" data-b="'+esc(b.name)+'">Use &amp; show commits</button> ':'')+deployLinks(b.name)+'</td></tr>';});
						h+='</tbody></table>';
					}
					out.innerHTML=h;
				}).catch(function(e){status.textContent='';out.textContent=String(e);});
			}
			var get=document.getElementById('gp-get-token');
			if(get){get.addEventListener('click',function(){
				get.href=ajaxurl+'?action=git_pilot_token_page&_ajax_nonce='+<?php echo wp_json_encode( wp_create_nonce( 'git_pilot_browse' ) ); ?>+'&provider='+encodeURIComponent(document.getElementById('gp-provider').value)+'&repo_url='+encodeURIComponent(document.getElementById('gp-url').value);
			});}
			document.querySelectorAll('.gp-browse').forEach(function(b){b.addEventListener('click',function(){load(b.getAttribute('data-kind'));});});
			out.addEventListener('click',function(e){var t=e.target.closest('.gp-use');if(!t)return;branch.value=t.getAttribute('data-b');var r=document.querySelector('input[name="pkg[track]"][value="branch"]');if(r)r.checked=true;load('commits');});
		})();
		</script>
		<?php
	}

	private static function webhook_help( array $p ) {
		$url = Git_Pilot_Webhook::url( $p );
		?>
		<div class="gp-box">
			<h2>Auto-pull on push (webhook)</h2>
			<?php if ( Git_Pilot_Provider::can_webhook( $p ) ) : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( self::action_url( 'hook', array( 'id' => $p['id'] ) ) ); ?>">Set up webhook for me</a> or add it by hand:</p>
			<?php endif; ?>
			<p><label>Payload URL<br><input class="gp-hook" readonly onclick="this.select()" value="<?php echo esc_attr( $url ); ?>"></label></p>
			<p><label>Secret<br><input class="gp-hook" readonly onclick="this.select()" value="<?php echo esc_attr( $p['secret'] ); ?>"></label>
			<a href="<?php echo esc_url( self::action_url( 'new_secret', array( 'id' => $p['id'] ) ) ); ?>">make a new secret</a></p>
			<ul style="list-style:disc;margin-left:20px">
				<li><strong>GitHub / Gitea / Forgejo:</strong> Settings → Webhooks → Add webhook. Content type <code>application/json</code>, paste the secret, event: <em>push</em> (add <em>release</em> if you deploy tags).</li>
				<li><strong>GitLab:</strong> Settings → Webhooks. URL above, put the secret in <em>Secret token</em>, trigger: <em>Push events</em> (and <em>Tag push</em>).</li>
				<li><strong>Bitbucket:</strong> Repository settings → Webhooks. URL above, paste the secret, trigger: <em>Repository push</em>.</li>
				<li><strong>GitHub Actions / any CI:</strong> <code>curl -fsS -X POST -H "X-Git-Pilot-Secret: $SECRET" "<?php echo esc_html( $url ); ?>"</code> (deploys the newest commit this site tracks; add <code>-d '{"ref":"refs/heads/main","after":"&lt;sha&gt;"}'</code> for an exact commit).</li>
			</ul>
		</div>
		<?php
	}

	private static function deploy_button( $id, $ref, $label = 'Deploy', $primary = false ) {
		printf( '<a class="button%s" href="%s">%s</a> ', $primary ? ' button-primary' : '', esc_url( self::action_url( 'deploy', array( 'id' => $id, 'ref' => $ref ) ) ), esc_html( $label ) );
		printf( '<a class="button" title="Deploy and keep this version until you unpin" href="%s">Deploy &amp; pin</a>', esc_url( self::action_url( 'deploy', array( 'id' => $id, 'ref' => $ref, 'pin' => 1 ) ) ) );
	}

	private static function screen_versions( $id ) {
		$p = Git_Pilot_Store::get( $id );
		if ( ! $p ) {
			echo '<p>Unknown package.</p>';
			return;
		}
		$prov   = Git_Pilot_Provider::for_package( $p, true );
		$branch = sanitize_text_field( isset( $_GET['branch'] ) ? wp_unslash( $_GET['branch'] ) : Git_Pilot_Store::branch_for( $p ) ); // phpcs:ignore WordPress.Security.NonceVerification

		echo '<div class="gp-box"><h2 style="margin-top:0">' . esc_html( $p['slug'] ) . ' <small>' . esc_html( $p['repo'] ) . '</small></h2>';
		if ( $p['deployed_sha'] ) {
			printf( '<p>Running: <a href="%s" target="_blank" rel="noopener"><code>%s</code></a> %s <small>(%s, %s ago)</small>', esc_url( $prov->commit_url( $p['deployed_sha'] ) ), esc_html( substr( $p['deployed_sha'], 0, 7 ) ), esc_html( $p['deployed_msg'] ), esc_html( $p['deployed_ref'] ), esc_html( human_time_diff( $p['deployed_at'] ) ) );
		} else {
			echo '<p>Not deployed yet.';
		}
		echo '</p><p>';
		$p = Git_Pilot_Poller::refresh( $p, 60 );
		list( , $status_label ) = Git_Pilot_Poller::status( $p );
		$updated = $p['deployed_at'] ? wp_date( get_option( 'date_format' ) . ' H:i', $p['deployed_at'] ) : '';
		$inst = Git_Pilot_Deployer::installed( $p );
		printf( 'Installed version: <strong>%s</strong>', esc_html( $inst ? ( '' !== $inst['version'] ? $inst['version'] : '(no version header)' ) : 'not installed' ) );
		$track_ref = Git_Pilot_Deployer::tracked_ref( $p, $prov );
		if ( ! is_wp_error( $track_ref ) ) {
			$rv = Git_Pilot_Deployer::repo_version( $p, $track_ref );
			if ( is_string( $rv ) && '' !== $rv ) {
				$newer = $inst && '' !== $inst['version'] && version_compare( $rv, $inst['version'], '>' );
				printf( ' &nbsp;·&nbsp; In repository (%s): <strong>%s</strong>%s', esc_html( $track_ref ), esc_html( $rv ), $newer ? ' <span class="gp-badge gp-pending">newer</span>' : '' );
			}
		}
		if ( $p['pending_sha'] ) {
			$pv = Git_Pilot_Deployer::repo_version( $p, $p['pending_sha'] );
			if ( is_string( $pv ) && '' !== $pv ) {
				printf( ' &nbsp;·&nbsp; Waiting update: <strong>%s</strong>', esc_html( $pv ) );
			}
		}
		printf( ' &nbsp;·&nbsp; %s%s', $updated ? 'updated ' . esc_html( $updated ) . ' &nbsp;·&nbsp; ' : '', '<span class="gp-badge ' . ( 0 === strpos( $status_label, 'latest' ) ? 'gp-ok' : 'gp-pending' ) . '">' . esc_html( $status_label ) . '</span>' );
		if ( $p['pinned'] ) {
			printf( ' <span class="gp-badge gp-pinned">pinned</span> <a href="%s">unpin</a>', esc_url( self::action_url( 'unpin', array( 'id' => $id ) ) ) );
		} elseif ( $p['deployed_sha'] ) {
			printf( ' &nbsp;<a href="%s" title="Keep this version; new pushes wait">pin this version</a>', esc_url( self::action_url( 'pin', array( 'id' => $id ) ) ) );
		}
		echo '</p>';
		if ( $p['pending_sha'] ) {
			printf( '<p><span class="gp-badge gp-pending">update waiting</span> <code>%s</code> %s (%s) ', esc_html( substr( $p['pending_sha'], 0, 7 ) ), esc_html( $p['pending_msg'] ), esc_html( $p['pending_ref'] ) );
			self::deploy_button( $id, $p['pending_sha'], 'Deploy pending', true );
			printf( ' <a href="%s">dismiss</a></p>', esc_url( self::action_url( 'dismiss', array( 'id' => $id ) ) ) );
		}
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gp-inline">
			<input type="hidden" name="action" value="git_pilot_deploy"><input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'git_pilot_deploy', '_wpnonce', false ); ?>
			Deploy any commit SHA, tag or branch: <input name="ref" type="text" class="code" placeholder="e.g. a1b2c3d or v1.4.0" required>
			<label><input type="checkbox" name="pin" value="1"> pin</label>
			<button class="button">Deploy</button>
		</form>
		<?php
		echo '</div>';

		// Everything on one page. Each list shows 5 rows; "Load more" reveals the rest, then fetches the next page.
		$tracked  = Git_Pilot_Store::branch_for( $p );
		$commits  = $prov->commits( $branch, self::PER_PAGE );
		$branches = $prov->refs( 'branches', self::PER_PAGE );
		$tags     = $prov->refs( 'tags', self::PER_PAGE );
		$more_b   = ! is_wp_error( $branches ) && count( $branches ) >= self::PER_PAGE;
		if ( ! is_wp_error( $branches ) ) {
			// The followed branch goes first, even when the host lists it far down.
			$first = array();
			foreach ( $branches as $k => $r ) {
				if ( $r['name'] === $tracked ) {
					$first = array( $r );
					unset( $branches[ $k ] );
				}
			}
			if ( ! $first && $more_b && $branch === $tracked && ! is_wp_error( $commits ) && $commits ) {
				$first = array( array( 'name' => $tracked, 'sha' => $commits[0]['sha'] ) );
			}
			$branches = array_merge( $first, array_values( $branches ) );
		}
		self::version_section( $p, 'branches', 'Branches', array( 'Name', 'Commit', '' ), $branches, $more_b );
		self::version_section( $p, 'commits', 'Commits', array( 'Commit', 'Message', 'Author', 'Date', '' ), $commits, ! is_wp_error( $commits ) && count( $commits ) >= self::PER_PAGE, $branch );
		self::version_section( $p, 'tags', 'Tags', array( 'Name', 'Commit', '' ), $tags, ! is_wp_error( $tags ) && count( $tags ) >= self::PER_PAGE );
		self::version_section( $p, 'backups', 'Local backups', array( 'Saved', 'Commit', '' ), Git_Pilot_Deployer::backups( $p ), false );
		?>
		<script>
		document.querySelectorAll('.git-pilot .gp-load').forEach(function(btn){
			var body=btn.closest('.gp-section').querySelector('tbody'),err=btn.nextElementSibling;
			function reveal(){
				var h=body.querySelectorAll('tr[hidden]');
				for(var i=0;i<h.length&&i<10;i++)h[i].hidden=false;
				if(h.length<=10&&btn.dataset.more!=='1')btn.hidden=true;
				return h.length;
			}
			btn.addEventListener('click',function(){
				err.textContent='';
				if(reveal())return;
				btn.disabled=true;
				var d=new FormData();
				d.append('action','git_pilot_more');d.append('_wpnonce',<?php echo wp_json_encode( wp_create_nonce( 'git_pilot_more' ) ); ?>);
				d.append('id',<?php echo wp_json_encode( $id ); ?>);d.append('kind',btn.dataset.kind);d.append('branch',btn.dataset.branch);d.append('page',+btn.dataset.page+1);
				fetch(ajaxurl,{method:'POST',credentials:'same-origin',body:d}).then(function(r){return r.json();}).then(function(r){
					if(!r.success)throw new Error(r.data||'Could not load more.');
					btn.dataset.page=+btn.dataset.page+1;btn.dataset.more=r.data.more?'1':'';
					body.insertAdjacentHTML('beforeend',r.data.html);reveal();
				}).catch(function(e){err.textContent=e.message;}).then(function(){btn.disabled=false;});
			});
		});
		</script>
		<?php
	}

	/** One list on the versions page: 5 rows visible, the rest behind "Load more". */
	private static function version_section( $p, $kind, $title, array $heads, $items, $more, $branch = '' ) {
		printf( '<div class="gp-section" id="gp-%s"><h2>%s%s</h2>', esc_attr( $kind ), esc_html( $title ), '' !== $branch ? ' <small>on ' . esc_html( $branch ) . ', newest first</small>' : '' );
		if ( is_wp_error( $items ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $items->get_error_message() ) . '</p></div></div>';
			return;
		}
		if ( ! $items ) {
			echo '<p>' . ( 'backups' === $kind ? 'No local backups yet. One is kept each time a deploy replaces the previous version.' : 'None in this repository.' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		self::version_rows( $p, $kind, $items, 5 );
		echo '</tbody></table>';
		if ( $more || count( $items ) > 5 ) {
			printf( '<p><button type="button" class="button gp-load" data-kind="%s" data-branch="%s" data-page="1" data-more="%s">Load more</button> <span class="gp-load-error" role="alert"></span></p>', esc_attr( $kind ), esc_attr( $branch ), $more ? '1' : '' );
		}
		echo '</div>';
	}

	/** Table rows for branches, commits, tags or backups; rows after $visible start hidden. */
	private static function version_rows( $p, $kind, array $items, $visible ) {
		$id      = $p['id'];
		$tracked = Git_Pilot_Store::branch_for( $p );
		foreach ( array_values( $items ) as $n => $r ) {
			$current = 'backups' !== $kind && $r['sha'] && $r['sha'] === $p['deployed_sha'];
			$running = $current ? ' <span class="gp-badge">running</span>' : '';
			echo '<tr' . ( $current ? ' class="gp-current"' : '' ) . ( $n >= $visible ? ' hidden' : '' ) . '>';
			if ( 'backups' === $kind ) {
				printf(
					'<td>%s</td><td><code>%s</code></td><td><a class="button" href="%s" onclick="return confirm(\'Restore this backup?\')">Restore</a></td>',
					esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $r['time'] ), 'Y-m-d H:i' ) ),
					esc_html( $r['sha'] ? substr( $r['sha'], 0, 7 ) : 'unknown' ),
					esc_url( self::action_url( 'restore', array( 'id' => $id, 'backup' => $r['name'] ) ) )
				);
			} elseif ( 'commits' === $kind ) {
				printf(
					'<td><a href="%s" target="_blank" rel="noopener"><code>%s</code></a></td><td>%s%s</td><td>%s</td><td>%s</td><td>',
					esc_url( $r['url'] ),
					esc_html( $r['short'] ),
					esc_html( $r['message'] ),
					$running, // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup.
					esc_html( $r['author'] ),
					esc_html( $r['date'] ? human_time_diff( strtotime( $r['date'] ) ) . ' ago' : '' )
				);
				if ( ! $current ) {
					self::deploy_button( $id, $r['sha'] );
				}
				echo '</td>';
			} else {
				$follow = 'branches' === $kind && $r['name'] === $tracked ? ' <span class="gp-badge">followed</span>' : '';
				echo '<td><strong>' . esc_html( $r['name'] ) . '</strong>' . $follow . $running . '</td><td><code>' . esc_html( substr( $r['sha'], 0, 7 ) ) . '</code></td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup.
				self::deploy_button( $id, $r['name'] );
				if ( 'branches' === $kind ) {
					printf( ' <a class="button-link" href="%s">show commits</a>', esc_url( self::url( array( 'view' => 'versions', 'id' => $id, 'branch' => rawurlencode( $r['name'] ) ) ) . '#gp-commits' ) );
				}
				echo '</td>';
			}
			echo '</tr>';
		}
	}

	/** "Load more": the next page of branches, commits or tags as table rows. */
	public static function ajax_more() {
		check_ajax_referer( 'git_pilot_more' );
		if ( ! current_user_can( self::cap() ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
		$p    = Git_Pilot_Store::get( sanitize_key( self::req( 'id' ) ) );
		$kind = sanitize_key( self::req( 'kind' ) );
		if ( ! $p || ! in_array( $kind, array( 'branches', 'commits', 'tags' ), true ) ) {
			wp_send_json_error( 'Unknown package or list.' );
		}
		$prov  = Git_Pilot_Provider::for_package( $p, true );
		$page  = max( 2, (int) self::req( 'page' ) );
		$items = 'commits' === $kind ? $prov->commits( sanitize_text_field( self::req( 'branch' ) ), self::PER_PAGE, $page ) : $prov->refs( $kind, self::PER_PAGE, $page );
		if ( is_wp_error( $items ) ) {
			wp_send_json_error( $items->get_error_message() );
		}
		$more = count( $items ) >= self::PER_PAGE;
		if ( 'branches' === $kind ) {
			$tracked = Git_Pilot_Store::branch_for( $p ); // Already shown first.
			$items   = array_filter(
				$items,
				function ( $r ) use ( $tracked ) {
					return $r['name'] !== $tracked;
				}
			);
		}
		ob_start();
		self::version_rows( $p, $kind, $items, 0 );
		wp_send_json_success( array( 'html' => ob_get_clean(), 'more' => $more ) );
	}

	/** GitHub tab: obtain a token, paste it, save it. */
	private static function screen_github() {
		$s      = Git_Pilot_Store::settings();
		$post   = admin_url( 'admin-post.php' );
		$saved  = isset( $s['tokens']['github.com'] );
		$signin = '' !== Git_Pilot_Device_Flow::client_id();
		?>
		<div class="gp-box" id="gp-github">
			<h2>GitHub token</h2>
			<p>Needed for private repositories. Public ones work without it.</p>
			<?php if ( $saved ) : ?>
				<p><span class="gp-badge gp-ok">A GitHub token is saved</span> <a href="<?php echo esc_url( self::action_url( 'disconnect', array( 'host' => 'github.com', 'tab' => 'github' ) ) ); ?>" onclick="return confirm('Remove the saved GitHub token?')">remove</a></p>
			<?php endif; ?>
			<p><a class="button button-primary button-hero" id="gp-obtain" target="_blank" rel="noopener" href="<?php echo esc_url( Git_Pilot_Provider::quick_token_page() ); ?>">Obtain a GitHub token</a></p>
			<?php if ( $signin ) : ?>
				<p id="gp-device" class="description">You get a short code to enter on GitHub. Press <em>Authorize</em> there and the token is saved here by itself.</p>
			<?php else : ?>
				<p class="description">GitHub opens with everything filled in. Press the green <em>Generate token</em> button at the bottom, copy the token and paste it here:</p>
			<?php endif; ?>
			<form method="post" id="gp-paste" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="git_pilot_host_token"><input type="hidden" name="provider" value="github"><?php wp_nonce_field( 'git_pilot_host_token' ); ?>
				<p><label for="gp-gh-token"><strong>GitHub token</strong></label><br>
				<input id="gp-gh-token" name="token" type="password" class="regular-text code" autocomplete="new-password" placeholder="<?php echo $saved ? 'saved; paste a new one to replace it' : 'paste the token here'; ?>"> <button class="button button-primary">Save GitHub token</button></p>
				<p class="description">Saved and checked as soon as you paste. This token can read <strong>and write</strong> all your repositories; a token made on GitHub's page also stops working on the expiry date shown there. Safer: a <a target="_blank" rel="noopener" href="<?php echo esc_url( Git_Pilot_Provider::token_page( 'github' ) ); ?>">read-only token for chosen repositories</a>, pasted in the same field.</p>
			</form>
		</div>
		<div class="gp-box">
			<h2>Or connect without a token</h2>
			<?php
			foreach ( Git_Pilot_GitHub_App::apps() as $app ) {
				$on    = Git_Pilot_GitHub_App::installations( $app );
				$names = is_wp_error( $on ) ? array() : array_filter( array_map( static function ( $i ) {
					return isset( $i['account']['login'] ) ? $i['account']['login'] : '';
				}, $on ) );
				$text  = is_wp_error( $on ) ? 'Problem: ' . $on->get_error_message() : ( $names ? 'Connected to ' . implode( ', ', $names ) . '.' : 'Almost done: choose which repositories this site may read.' );
				printf(
					'<p><span class="gp-badge %s">%s</span> <a class="button" href="%s">Choose repositories</a> <a href="%s" onclick="return confirm(\'Remove this GitHub connection?\')">remove</a></p>',
					$names ? 'gp-ok' : 'gp-pending',
					esc_html( $text ),
					esc_url( Git_Pilot_GitHub_App::install_url( $app ) ),
					esc_url( self::action_url( 'app_remove', array( 'app' => $app['id'] ) ) )
				);
			}
			?>
			<form method="post" action="<?php echo esc_url( $post ); ?>">
				<input type="hidden" name="action" value="git_pilot_app_start"><?php wp_nonce_field( 'git_pilot_app_start' ); ?>
				<p><button class="button">Connect GitHub automatically</button>
				<label>&nbsp; Organization, if the repositories belong to one: <input name="org" class="code" size="18" placeholder="(my own account)"></label></p>
				<p class="description">Nothing to copy. GitHub opens: press <em>Create GitHub App</em>, choose repositories, press <em>Install</em>, and you come back here connected. This site gets read-only access to the code you choose.</p>
			</form>
		</div>
		<script>
		(function(){
			document.getElementById('gp-gh-token').addEventListener('paste',function(){var f=this.form;setTimeout(function(){if(f.token.value.trim()){f.submit();}},50);});
			<?php if ( $signin ) : ?>
			var btn=document.getElementById('gp-obtain'),out=document.getElementById('gp-device'),busy=false;
			function call(action){var f=new FormData();f.append('action',action);f.append('_ajax_nonce',<?php echo wp_json_encode( wp_create_nonce( 'git_pilot_device' ) ); ?>);return fetch(ajaxurl,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json();});}
			function fail(t){out.textContent=t;busy=false;}
			btn.addEventListener('click',function(e){
				e.preventDefault();if(busy){return;}busy=true;out.textContent='Asking GitHub for a code…';
				call('git_pilot_device_start').then(function(r){
					if(!r.success){fail(r.data);return;}
					out.textContent='Your code: ';
					var code=document.createElement('input');code.readOnly=true;code.value=r.data.user_code;code.size=10;code.style.cssText='font:bold 20px monospace;letter-spacing:2px;text-align:center';
					var go=document.createElement('button');go.type='button';go.className='button button-primary';go.textContent='Copy code and open GitHub';
					var note=document.createElement('span');note.textContent=' Paste it there and press Authorize. Waiting…';
					go.addEventListener('click',function(){code.select();document.execCommand('copy');window.open(r.data.verification_uri,'_blank','noopener');});
					out.append(code,' ',go,note);
					var wait=(Math.max(5,r.data.interval)+1)*1000;
					(function poll(){setTimeout(function(){call('git_pilot_device_poll').then(function(p){
						if(p.success&&p.data==='done'){out.textContent='Connected. The token is saved.';setTimeout(function(){location.reload();},1200);}
						else if(p.success){poll();}
						else{fail(p.data);}
					},poll);},wait);})();
				},function(){fail('Could not reach this site. Try again.');});
			});
			<?php endif; ?>
		})();
		</script>
		<?php
	}

	/** Bitbucket and GitLab tabs: obtain a token, paste it, save it. */
	private static function screen_host( $provider ) {
		$s     = Git_Pilot_Store::settings();
		$label = Git_Pilot_Provider::labels()[ $provider ];
		$gl    = 'gitlab' === $provider;
		$host  = $gl && '' !== $s['gitlab_host'] ? $s['gitlab_host'] : Git_Pilot_Provider::DEFAULT_HOSTS[ $provider ];
		$saved = isset( $s['tokens'][ $host ] );
		?>
		<div class="gp-box" id="gp-host">
			<h2><?php echo esc_html( $label ); ?> token</h2>
			<p>Needed for private repositories. Public ones work without it.</p>
			<?php if ( $saved ) : ?>
				<p><span class="gp-badge gp-ok">A token for <?php echo esc_html( $host ); ?> is saved</span> <a href="<?php echo esc_url( self::action_url( 'disconnect', array( 'host' => $host, 'tab' => $provider ) ) ); ?>" onclick="return confirm('Remove the saved token?')">remove</a></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="git_pilot_host_token"><input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>"><?php wp_nonce_field( 'git_pilot_host_token' ); ?>
				<?php if ( $gl ) : ?>
					<p><label>GitLab address <input name="host" class="regular-text code" value="<?php echo esc_attr( $host ); ?>"></label> <span class="description">Change it only for your own GitLab server.</span></p>
				<?php endif; ?>
				<p><a class="button button-primary button-hero" id="gp-obtain" target="_blank" rel="noopener" href="<?php echo esc_url( Git_Pilot_Provider::token_page( $provider, $host ) ); ?>">Obtain a <?php echo esc_html( $label ); ?> token</a></p>
				<?php if ( $gl ) : ?>
					<p class="description">GitLab opens with the name and access filled in. Create the token, copy it and paste it here:</p>
				<?php else : ?>
					<ol>
						<li>Press <em>Create API token with scopes</em>, give it a name and an expiry date, and choose <em>Bitbucket</em>.</li>
						<li>Tick these scopes: <code>read:repository</code>, <code>read:user</code>, <code>read:workspace</code>, <code>read:webhook</code>, <code>write:webhook</code>.</li>
						<li>Create the token, copy it and paste it here:</li>
					</ol>
				<?php endif; ?>
				<p><label for="gp-host-token"><strong><?php echo esc_html( $label ); ?> token</strong></label><br>
				<input id="gp-host-token" name="token" type="password" class="regular-text code" autocomplete="new-password" placeholder="<?php echo $saved ? 'saved; paste a new one to replace it' : 'paste the token here'; ?>"> <button class="button button-primary">Save <?php echo esc_html( $label ); ?> token</button></p>
				<p class="description">Saved and checked as soon as you paste, and stored encrypted. It stops working on its expiry date.
				<?php echo $gl ? 'The <code>api</code> access lets this site read <strong>and change</strong> your projects; it is needed for automatic webhooks. For read-only, tick <code>read_api</code> instead and add webhooks by hand.' : 'These scopes can read code and add webhooks, but not change code.'; ?></p>
			</form>
		</div>
		<script>
		(function(){
			var t=document.getElementById('gp-host-token'),f=t.form;
			t.addEventListener('paste',function(){setTimeout(function(){if(t.value.trim()){f.submit();}},50);});
			if(f.host){document.getElementById('gp-obtain').addEventListener('click',function(){
				var h=f.host.value.trim().replace(/^https?:\/\//i,'').replace(/\/.*$/,'');
				if(h){this.href=this.href.replace(/^https:\/\/[^\/]+/,'https://'+h);}
			});}
		})();
		</script>
		<?php
	}

	private static function screen_settings() {
		$s     = Git_Pilot_Store::settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="git_pilot_settings">
			<?php wp_nonce_field( 'git_pilot_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr><th>This site is</th><td><select name="s[environment]">
					<?php foreach ( array( 'production', 'staging', 'development', 'local' ) as $e ) : ?>
						<option value="<?php echo esc_attr( $e ); ?>" <?php selected( $s['environment'], $e ); ?>><?php echo esc_html( $e ); ?></option>
					<?php endforeach; ?>
				</select><p class="description">Chooses which branch each package follows when "Branch per environment" is set. Defaults to WP_ENVIRONMENT_TYPE.</p></td></tr>
				<tr><th>Check for new commits</th><td><select name="s[poll_interval]">
					<?php
					$opts = array( 'git_pilot_5min' => 'every 5 minutes', 'git_pilot_15min' => 'every 15 minutes', 'hourly' => 'hourly', 'twicedaily' => 'twice a day', 'never' => 'never (webhooks only)' );
					foreach ( $opts as $k => $l ) {
						printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['poll_interval'], $k, false ), esc_html( $l ) );
					}
					?>
				</select><p class="description">Only a safety net: packages marked <em>instant</em> are updated by a webhook as soon as you push. WordPress runs this check when someone visits the site.</p></td></tr>
				<tr><th>Email</th><td><input type="email" name="s[notify_email]" class="regular-text" value="<?php echo esc_attr( $s['notify_email'] ); ?>" placeholder="no emails">
					<select name="s[notify_on]">
						<option value="failure" <?php selected( $s['notify_on'], 'failure' ); ?>>on failures and waiting updates</option>
						<option value="all" <?php selected( $s['notify_on'], 'all' ); ?>>on every deploy</option>
						<option value="none" <?php selected( $s['notify_on'], 'none' ); ?>>never</option>
					</select></td></tr>
				<tr><th>Update Git Pilot itself</th><td>
					<?php
					$su_opts = array(
						'on'  => 'Automatically (default)',
						'off' => 'Only when I press the update button',
					);
					foreach ( $su_opts as $k => $l ) {
						printf( '<label><input type="radio" name="s[self_update]" value="%s" %s> %s</label><br>', esc_attr( $k ), checked( 'off' === $s['self_update'] ? 'off' : 'on', $k, false ), esc_html( $l ) );
					}
					printf(
						'<p class="description">Updates come from github.com/%s and install through the normal WordPress updater. Now: <strong>%s</strong>, version %s. <a href="%s">Check now</a>. The <em>Update Git Pilot now</em> button (shown when a new version exists) works either way. No token is needed.</p>',
						esc_html( Git_Pilot_Self_Update::REPO ),
						Git_Pilot_Self_Update::enabled() ? 'on' : 'off',
						esc_html( GIT_PILOT_VERSION ),
						esc_url( self::action_url( 'self_check' ) )
					);
					?>
				</td></tr>
				<tr><th>GitHub OAuth App (developers)</th><td>
					<input name="s[github_client]" class="regular-text code" value="<?php echo esc_attr( $s['github_client'] ); ?>" placeholder="Client ID (optional)">
					<p class="description">Optional. With the Client ID of an OAuth App that has <em>Enable Device Flow</em> ticked, <em>Obtain a GitHub token</em> becomes a sign-in and saves the token by itself.</p>
				</td></tr>
				<tr><th>Account tokens</th><td>
					<?php if ( $s['tokens'] ) : ?>
						<ul>
						<?php foreach ( array_keys( $s['tokens'] ) as $host ) : ?>
							<li><code><?php echo esc_html( $host ); ?></code> connected — <a href="<?php echo esc_url( self::action_url( 'disconnect', array( 'host' => $host ) ) ); ?>">remove</a></li>
						<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<input name="s[token_host]" class="code" placeholder="gitlab.com"> <input name="s[token_value]" type="password" class="regular-text code" autocomplete="new-password" placeholder="token used for every private repo on this host">
					<p class="description">Used for any package on that host that has no token of its own.</p>
				</td></tr>
			</table>
			<?php submit_button( 'Save settings' ); ?>
		</form>

		<div class="gp-box">
			<h2>Move packages between staging and production</h2>
			<p><a class="button" href="<?php echo esc_url( self::action_url( 'export' ) ); ?>">Export package list (JSON, no tokens)</a></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="git_pilot_import"><?php wp_nonce_field( 'git_pilot_import' ); ?>
				<input type="file" name="file" accept=".json,application/json"> <button class="button">Import</button>
			</form>
		</div>
		<?php
	}

	private static function screen_log() {
		$log = Git_Pilot_Log::all();
		printf( '<p><a class="button" href="%s">Clear log</a></p>', esc_url( self::action_url( 'clear_log', array() ) ) );
		if ( ! $log ) {
			echo '<p>Nothing deployed yet.</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>When</th><th>Package</th><th>Status</th><th>Commit</th><th>Trigger</th><th>Detail</th></tr></thead><tbody>';
		foreach ( $log as $e ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td><strong class="%s">%s</strong></td><td><code>%s</code> %s<br><small>%s</small></td><td>%s%s</td><td>%s%s</td></tr>',
				esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $e['time'] ), 'Y-m-d H:i:s' ) ),
				esc_html( $e['label'] ),
				'error' === $e['status'] ? 'gp-err' : '',
				esc_html( $e['status'] ),
				esc_html( substr( $e['sha'], 0, 7 ) ),
				esc_html( $e['message'] ),
				esc_html( $e['ref'] ),
				esc_html( $e['trigger'] ),
				$e['user'] ? '<br><small>' . esc_html( $e['user'] ) . '</small>' : '',
				esc_html( $e['detail'] ),
				$e['seconds'] ? ' <small>(' . esc_html( $e['seconds'] ) . 's)</small>' : ''
			);
		}
		echo '</tbody></table>';
	}
}

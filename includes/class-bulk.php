<?php
/**
 * Add several repositories at once (pasted links or tick boxes) and remove them again,
 * either just the link or the plugin/theme with its files.
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Bulk {

	public static function init() {
		add_action( 'wp_ajax_git_pilot_lookup', array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_ajax_git_pilot_install', array( __CLASS__, 'ajax_install' ) );
		add_action( 'admin_post_git_pilot_remove', array( __CLASS__, 'action_remove' ) );
	}

	/** Package settings for a pasted link. */
	private static function clean( $url, $provider = '', $branch = '' ) {
		return Git_Pilot_Admin::sanitize_package(
			array(
				'repo_url' => (string) $url,
				'provider' => isset( Git_Pilot_Provider::DEFAULT_HOSTS[ $provider ] ) ? $provider : 'github',
				'branch'   => (string) $branch,
				'poll'     => 1,
			)
		);
	}

	private static function is_self( array $pkg ) {
		return 0 === strcasecmp( Git_Pilot_Self_Update::REPO, $pkg['repo'] ) || dirname( Git_Pilot_Self_Update::basename() ) === $pkg['slug'];
	}

	/** The package that already uses this repository, or null. */
	private static function linked( array $clean ) {
		foreach ( Git_Pilot_Store::all() as $p ) {
			if ( $p['provider'] === $clean['provider'] && $p['host'] === $clean['host'] && 0 === strcasecmp( $p['repo'], $clean['repo'] ) ) {
				return $p;
			}
		}
		return null;
	}

	/** What this site already has of a repository: '' (nothing), 'linked' or 'folder' (same folder, not from Git Pilot). */
	public static function state( $url, $provider ) {
		$clean = self::clean( $url, $provider );
		if ( self::is_self( $clean ) ) {
			return array( 'linked', 'version ' . GIT_PILOT_VERSION );
		}
		$p = self::linked( $clean );
		if ( $p ) {
			$inst = Git_Pilot_Deployer::installed( $p );
			return array( 'linked', $inst ? 'version ' . $inst['version'] : 'in the list, no files yet' );
		}
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			if ( '' !== $clean['slug'] && is_dir( Git_Pilot_Deployer::target_dir( array( 'type' => $type, 'slug' => $clean['slug'] ) ) ) ) {
				return array( 'folder', $type );
			}
		}
		return array( '', '' );
	}

	/**
	 * Add one repository and install it. Never replaces an existing folder, never activates.
	 *
	 * @param string $branch Empty = the repository's own main branch.
	 * @return array{0:string,1:string} installed | linked | exists | error, and a message.
	 */
	public static function install( $url, $provider = '', $branch = '' ) {
		$clean = self::clean( $url, $provider, $branch );
		if ( false === strpos( $clean['repo'], '/' ) ) {
			return array( 'error', 'Paste the full link of a repository, e.g. https://github.com/owner/my-plugin' );
		}
		if ( self::is_self( $clean ) ) {
			return array( 'exists', 'Git Pilot is already in the list and updates itself.' );
		}
		$old = self::linked( $clean );
		if ( $old ) {
			Git_Pilot_Poller::refresh( $old, 0 );
			Git_Pilot_Deployer::follow_folders(); // The link may have been pasted because the repository has a new name.
			$now = Git_Pilot_Store::get( $old['id'] );
			return array( 'exists', sprintf( 'Already in the list: %s "%s".', $now['type'], $now['slug'] ) . ( $now['slug'] !== $clean['slug'] && 'plugin' === $now['type'] ? ' To give it the name of the repository, use Edit → Rename folder.' : '' ) );
		}
		$pkg   = array_merge( Git_Pilot_Store::package_defaults(), $clean );
		$label = Git_Pilot_Provider::labels()[ $pkg['provider'] ];
		$token = Git_Pilot_Store::token_for( $pkg );
		$prov  = Git_Pilot_Provider::for_package( $pkg, true );
		if ( '' === $branch ) {
			$branch = $prov->default_branch();
			if ( is_wp_error( $branch ) ) {
				return array( 'error', 'Not added: ' . self::unreadable( $pkg, $branch ) );
			}
			$pkg['branch'] = $branch;
		}
		$note = Git_Pilot_Admin::resolve_type( $pkg );
		if ( 0 === strpos( $note, ' Type could not' ) ) {
			$found = $prov->detect_with_folder( $pkg['branch'], $pkg['subdir'] );
			return array( 'error', 'Not added. ' . ( is_wp_error( $found ) ? $found->get_error_message() : 'No plugin or theme found.' ) );
		}
		foreach ( Git_Pilot_Store::all() as $other ) {
			if ( $other['type'] === $pkg['type'] && $other['slug'] === $pkg['slug'] ) {
				return array( 'exists', sprintf( 'Already in the list: %s "%s", from %s.', $pkg['type'], $pkg['slug'], $other['repo'] ) );
			}
		}
		$pkg   = Git_Pilot_Store::save( $pkg );
		$msg   = sprintf( 'Added %s "%s" (branch %s).', $pkg['type'], $pkg['slug'], $pkg['branch'] ) . $note;
		$state = 'installed';
		if ( is_dir( Git_Pilot_Deployer::target_dir( $pkg ) ) ) {
			$msg  .= ' That folder already exists on this site, so nothing was replaced. Press "Deploy latest" to switch it to the repository version (a backup is kept).';
			$state = 'linked';
		} else {
			$res = Git_Pilot_Deployer::deploy( $pkg['id'] );
			if ( is_wp_error( $res ) ) {
				return array( 'error', $msg . ' Install failed: ' . $res->get_error_message() );
			}
			$msg .= ( '' !== $res['version'] ? ' Installed version ' . $res['version'] . '.' : ' Installed.' ) . ' Activate it on the ' . ( 'theme' === $pkg['type'] ? 'Themes' : 'Plugins' ) . ' page.';
		}
		if ( '' !== $token && Git_Pilot_Provider::can_webhook( $pkg ) ) {
			$hook = Git_Pilot_Webhook::connect( $pkg );
			$msg .= is_wp_error( $hook ) ? ' Webhook not set up, so new pushes are found by the scheduled check: ' . $hook->get_error_message() : ( 'linked' === $state ? ' The next push also replaces that folder.' : ' New pushes install by themselves.' );
		} else {
			$msg .= ' New pushes are found by the scheduled check.';
		}
		return array( $state, $msg );
	}

	private static function unreadable( array $pkg, WP_Error $error ) {
		$label = Git_Pilot_Provider::labels()[ $pkg['provider'] ];
		$tab   = 'gitea' === $pkg['provider'] ? 'Settings' : $label;
		return $pkg['repo'] . ' could not be read. ' . ( '' === Git_Pilot_Store::token_for( $pkg )
			? 'If it is private, save a token in the ' . $tab . ' tab first, then paste the link again.'
			: 'The saved ' . $label . ' token may not have access to it. ' . $error->get_error_message() );
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked by ajax_guard().
	}

	private static function ajax_guard() {
		check_ajax_referer( 'git_pilot_browse' );
		if ( ! current_user_can( Git_Pilot_Admin::cap() ) ) {
			wp_send_json_error( 'Not allowed.', 403 );
		}
	}

	/** One pasted link: name, main branch and whether it is installed. */
	public static function ajax_lookup() {
		self::ajax_guard();
		$clean = self::clean( self::post( 'url' ) );
		if ( false === strpos( $clean['repo'], '/' ) ) {
			wp_send_json_error( 'This is not a repository link.' );
		}
		$pkg    = array_merge( Git_Pilot_Store::package_defaults(), $clean );
		$prov   = Git_Pilot_Provider::for_package( $pkg, true );
		$state  = self::state( self::post( 'url' ), $clean['provider'] );
		$branch = 'linked' === $state[0] ? '' : $prov->default_branch();
		if ( is_wp_error( $branch ) ) {
			wp_send_json_error( self::unreadable( $pkg, $branch ) );
		}
		wp_send_json_success(
			array(
				'repo'     => $clean['repo'],
				'url'      => $prov->web_url(),
				'provider' => $clean['provider'],
				'branch'   => $branch,
				'private'  => false,
				'state'    => $state,
			)
		);
	}

	public static function ajax_install() {
		self::ajax_guard();
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$res = self::install( self::post( 'url' ), self::post( 'provider' ), self::post( 'branch' ) );
		wp_send_json_success( array( 'state' => $res[0], 'message' => $res[1] ) );
	}

	/** Remove links, or delete plugins/themes with their files. */
	public static function action_remove() {
		if ( ! current_user_can( Git_Pilot_Admin::cap() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'git-pilot' ), 403 );
		}
		check_admin_referer( 'git_pilot_remove' );
		// Row buttons send one id; the buttons above the table use the ticked rows.
		$delete = isset( $_POST['delete_one'] ) || isset( $_POST['delete_ticked'] );
		if ( isset( $_POST['delete_one'] ) ) {
			$ids = array( sanitize_key( wp_unslash( $_POST['delete_one'] ) ) );
		} elseif ( isset( $_POST['unlink_one'] ) ) {
			$ids = array( sanitize_key( wp_unslash( $_POST['unlink_one'] ) ) );
		} else {
			$ids = isset( $_POST['ids'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['ids'] ) ) : array();
		}
		$done   = array();
		$failed = array();
		$hooks  = array();
		$kept   = array();
		foreach ( array_unique( $ids ) as $id ) {
			$pkg = Git_Pilot_Store::get( $id );
			if ( ! $pkg ) {
				continue;
			}
			$res = $delete ? self::delete_files( $pkg ) : true;
			if ( is_wp_error( $res ) ) {
				$failed[] = $pkg['slug'] . ' (' . $res->get_error_message() . ')';
				continue;
			}
			$hook = self::unlink( $pkg );
			if ( true === $hook ) {
				$hooks[] = $pkg['slug'];
			} elseif ( is_wp_error( $hook ) ) {
				$kept[] = $pkg['repo'] . ' (' . $hook->get_error_message() . ')';
			}
			$done[] = $pkg['slug'];
		}
		if ( ! $done && ! $failed ) {
			Git_Pilot_Admin::back( 'Tick at least one package first.', 'warning' );
		}
		$msg = '';
		if ( $done ) {
			$msg = $delete ? 'Deleted from this site: ' . implode( ', ', $done ) . '.' : 'Link removed: ' . implode( ', ', $done ) . '. The files were left in place and no longer update from Git.';
		}
		if ( $hooks ) {
			$msg .= ' Webhook removed from the repository: ' . implode( ', ', $hooks ) . '.';
		}
		if ( $kept ) {
			$msg .= ' Webhook could not be checked: ' . implode( '; ', $kept ) . '. If the repository settings list a webhook for this site, delete it there. It no longer does anything.';
		}
		if ( $failed ) {
			$msg .= ' Not deleted: ' . implode( '; ', $failed ) . '.';
		}
		Git_Pilot_Admin::back( trim( $msg ), $failed ? 'error' : 'success' );
	}

	/**
	 * Take a package off the list and its webhook off the repository. A webhook problem never blocks the removal.
	 *
	 * @return bool|WP_Error See Git_Pilot_Provider::remove_webhook().
	 */
	public static function unlink( array $pkg ) {
		$hook = Git_Pilot_Provider::remove_webhook( $pkg, Git_Pilot_Webhook::url( $pkg ) );
		Git_Pilot_Store::delete( $pkg['id'] );
		delete_site_option( 'git_pilot_hook_seen_' . $pkg['id'] );
		return $hook;
	}

	/** @return true|WP_Error */
	private static function delete_files( array $pkg ) {
		$dir   = Git_Pilot_Deployer::target_dir( $pkg );
		$theme = 'theme' === $pkg['type'];
		if ( '' === $pkg['slug'] || self::is_self( $pkg ) ) {
			return new WP_Error( 'git_pilot_delete', 'Git Pilot cannot delete itself here' );
		}
		if ( ! current_user_can( $theme ? 'delete_themes' : 'delete_plugins' ) ) {
			return new WP_Error( 'git_pilot_delete', 'you are not allowed to delete ' . $pkg['type'] . 's on this site' );
		}
		if ( is_link( $dir ) ) {
			return new WP_Error( 'git_pilot_delete', 'the folder is a symbolic link; remove it on the server' );
		}
		if ( ! is_dir( $dir ) ) {
			return true; // Files are already gone.
		}
		$fs = Git_Pilot_Deployer::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		if ( $theme ) {
			if ( self::theme_in_use( $pkg['slug'] ) ) {
				return new WP_Error( 'git_pilot_delete', 'the theme is in use; activate another theme first' );
			}
			require_once ABSPATH . 'wp-admin/includes/theme.php';
			$res = delete_theme( $pkg['slug'] );
		} else {
			$info = Git_Pilot_Deployer::installed( $pkg );
			if ( ! $info ) {
				return new WP_Error( 'git_pilot_delete', 'no plugin found in its folder; use "Remove link"' );
			}
			wp_clean_plugins_cache( false );
			$files = array();
			foreach ( array_keys( get_plugins( '/' . $pkg['slug'] ) ) as $file ) {
				$files[] = $pkg['slug'] . '/' . $file;
			}
			deactivate_plugins( $files );
			$res = delete_plugins( array( $pkg['slug'] . '/' . $info['file'] ) ); // Also runs the plugin's own uninstall.
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $res && ! is_dir( $dir ) ? true : new WP_Error( 'git_pilot_delete', 'WordPress could not remove the folder' );
	}

	/** Active theme or parent of it, on any site of the network. */
	private static function theme_in_use( $slug ) {
		if ( ! is_multisite() ) {
			return in_array( $slug, array( get_option( 'stylesheet' ), get_option( 'template' ) ), true );
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site ) {
			if ( in_array( $slug, array( get_blog_option( $site, 'stylesheet' ), get_blog_option( $site, 'template' ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** The "Add plugins and themes" box. */
	public static function panel() {
		?>
		<div class="gp-box" id="gp-quick">
			<h2>Add plugins and themes</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="git_pilot_quick_add"><?php wp_nonce_field( 'git_pilot_quick_add' ); ?>
				<p><textarea name="url" rows="2" class="large-text code" style="max-width:44em" autocomplete="off" aria-label="Repository links" placeholder="paste one or more repository links, public or private"></textarea></p>
				<p><button class="button button-primary">Add links</button> &nbsp;or choose from
				<?php foreach ( array( 'github', 'bitbucket', 'gitlab' ) as $k ) : ?>
					<button type="button" class="button gp-from" data-p="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( Git_Pilot_Provider::labels()[ $k ] ); ?></button>
				<?php endforeach; ?>
				<span class="description" id="gp-quick-status" role="status"></span></p>
				<p class="description">One link is installed as soon as you paste it. With several you first see a list where you can choose. Nothing is activated, and adding never replaces an existing folder.</p>
			</form>
			<div id="gp-choose" hidden>
				<p><input type="search" id="gp-filter" placeholder="search by name" aria-label="Search by name">
					<label><input type="checkbox" id="gp-all"> tick all shown</label> &nbsp;
					<button type="button" class="button" id="gp-main">Use main branch for all</button>
					<span class="description" id="gp-count"></span></p>
				<div class="gp-scroll"><table class="widefat striped"><thead><tr><td class="check-column"></td><th>Repository</th><th>Branch</th><th>Status</th></tr></thead><tbody></tbody></table></div>
				<p><button type="button" class="button button-primary" id="gp-install" disabled>Install selected</button></p>
				<div id="gp-result" role="status"></div>
			</div>
		</div>
		<script>
		(function(){
			var $=function(i){return document.getElementById(i);},form=document.querySelector('#gp-quick form'),status=$('gp-quick-status'),body=document.querySelector('#gp-choose tbody'),rows=[],busy=false,sent=false;
			var nonce=<?php echo wp_json_encode( wp_create_nonce( 'git_pilot_browse' ) ); ?>,names=<?php echo wp_json_encode( Git_Pilot_Provider::labels() ); ?>,listUrl=<?php echo wp_json_encode( Git_Pilot_Admin::url() ); ?>;
			function api(action,data){
				var f=new FormData();f.append('action','git_pilot_'+action);f.append('_ajax_nonce',nonce);
				Object.keys(data).forEach(function(k){f.append(k,data[k]);});
				return fetch(ajaxurl,{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json().catch(function(){throw new Error('The server gave no proper answer (HTTP '+r.status+').');});}).then(function(r){if(!r.success)throw new Error(r.data||'Failed.');return r.data;});
			}
			function el(tag,text,cls){var e=document.createElement(tag);if(text)e.textContent=text;if(cls)e.className=cls;return e;}
			function links(){return form.url.value.split(/[\s,]+/).filter(function(x,i,a){return x&&a.indexOf(x)===i;});}
			function refresh(){
				var n=rows.filter(function(r){return r.box.checked;}).length,have=rows.filter(function(r){return r.have;}).length;
				$('gp-count').textContent=rows.length+' repositories'+(have?', '+have+' already installed':'')+(n?', '+n+' ticked':'');
				$('gp-install').disabled=busy||!n;$('gp-install').textContent=n?'Install selected ('+n+')':'Install selected';
			}
			function setState(r,text,cls){r.status.textContent='';r.status.appendChild(el('span',text,cls||''));}
			function setBranch(r){
				r.cell.textContent='';r.branch='';
				if(r.have)return;
				r.cell.appendChild(el('span',r.data.branch+' '));
				var b=el('button','change','button-link');b.type='button';b.setAttribute('aria-label','Change branch of '+r.data.repo);r.cell.appendChild(b);
				b.addEventListener('click',function(){
					b.disabled=true;b.textContent='loading…';
					api('browse',{kind:'branches',repo_url:r.data.url,provider:r.data.provider}).then(function(d){
						var s=el('select');s.setAttribute('aria-label','Branch of '+r.data.repo);
						var list=d.items.map(function(x){return x.name;}).filter(function(x){return x!==r.data.branch;});
						s.add(new Option(r.data.branch+' (main)',''));list.forEach(function(x){s.add(new Option(x,x));});
						s.addEventListener('change',function(){r.branch=s.value;if(!r.box.disabled){r.box.checked=true;refresh();}});
						r.cell.textContent='';r.cell.appendChild(s);s.focus();
					}).catch(function(e){b.disabled=false;b.textContent='try again';setState(r,e.message,'gp-err');});
				});
			}
			function add(data,tick){
				var key=(data.provider+' '+data.url).toLowerCase(),r=rows.find(function(x){return x.key===key;});
				if(r){if(tick&&!r.box.disabled)r.box.checked=true;return;}
				r={key:key,data:data,have:data.state[0]==='linked',folder:data.state[0]==='folder',branch:''};
				var tr=el('tr'),th=el('th','','check-column'),name=el('td'),a=el('a',data.repo);
				r.tr=tr;r.box=el('input');r.box.type='checkbox';r.box.setAttribute('aria-label','Install '+data.repo);r.box.disabled=r.have;r.box.checked=tick&&!r.have;r.box.addEventListener('change',refresh);
				th.appendChild(r.box);a.href=data.url;a.target='_blank';a.rel='noopener';name.appendChild(a);name.appendChild(el('small',' '+names[data.provider]+(data.private?', private':'')));
				r.cell=el('td');r.status=el('td');[th,name,r.cell,r.status].forEach(function(x){tr.appendChild(x);});
				if(r.have)setState(r,'installed, '+data.state[1],'gp-badge gp-ok');
				else if(r.folder)setState(r,'This '+data.state[1]+' folder already exists. It will be linked, not replaced.');
				setBranch(r);
				if(tick)body.insertBefore(tr,body.firstChild);else body.appendChild(tr);
				rows.push(r);
			}
			function show(){$('gp-choose').hidden=false;filter();refresh();}
			function filter(){var q=$('gp-filter').value.trim().toLowerCase();rows.forEach(function(r){r.tr.hidden=q!==''&&r.data.repo.toLowerCase().indexOf(q)<0;});$('gp-all').checked=false;}
			function lookup(list){
				var bad=[];status.textContent='Reading '+list.length+' links…';
				Promise.all(list.map(function(u){return api('lookup',{url:u}).then(function(d){add(d,true);},function(e){bad.push(u+': '+e.message);});})).then(function(){
					status.textContent='';form.url.value='';
					$('gp-result').textContent='';bad.forEach(function(x){$('gp-result').appendChild(el('p',x,'gp-err'));});
					show();
				});
			}
			form.addEventListener('submit',function(e){
				var l=links();
				if(busy||sent||!l.length){e.preventDefault();return;}
				if(l.length>1){e.preventDefault();lookup(l);return;}
				sent=true;status.textContent='Adding and installing…';
			});
			form.url.addEventListener('paste',function(){setTimeout(function(){var l=links();if(l.length&&l.every(function(x){return /^(https?:\/\/|git@)\S+\/\S+$/.test(x);}))form.requestSubmit();},50);});
			document.querySelectorAll('.gp-from').forEach(function(b){b.addEventListener('click',function(){
				status.textContent='Loading…';
				api('repos',{provider:b.dataset.p}).then(function(d){status.textContent=d.length?'':'No repositories found.';d.forEach(function(x){add(x,false);});if(rows.length){show();$('gp-filter').focus();}}).catch(function(e){status.textContent=e.message;});
			});});
			$('gp-filter').addEventListener('input',filter);
			$('gp-all').addEventListener('change',function(){var on=this.checked;rows.forEach(function(r){if(!r.tr.hidden&&!r.box.disabled&&!(on&&r.folder))r.box.checked=on;});refresh();});
			$('gp-main').addEventListener('click',function(){if(!busy)rows.forEach(setBranch);});
			window.addEventListener('beforeunload',function(e){if(busy)e.preventDefault();});
			$('gp-install').addEventListener('click',function(){
				// One at a time: each install writes the package list.
				var todo=rows.filter(function(r){return r.box.checked;}),out={installed:[],linked:[],exists:[],error:[]},i=0;
				busy=true;$('gp-result').textContent='';refresh();
				document.querySelectorAll('#gp-choose input[type=checkbox],#gp-choose select,#gp-choose .button-link,#gp-main').forEach(function(x){x.disabled=true;});
				(function next(){
					if(i>=todo.length)return finish();
					var r=todo[i++];$('gp-install').textContent='Installing '+i+' of '+todo.length+'…';setState(r,'installing…');
					api('install',{url:r.data.url,provider:r.data.provider,branch:r.branch}).catch(function(e){return {state:'error',message:e.message};}).then(function(d){
						out[d.state].push(r.data.repo);if(d.state!=='error'){r.have=true;}
						setState(r,d.message,d.state==='error'?'gp-err':'');next();
					});
				})();
				function finish(){
					busy=false;$('gp-all').checked=false;rows.forEach(function(r){r.box.checked=false;r.box.disabled=r.have;if(r.have)r.cell.textContent=r.branch||r.data.branch;});
					document.querySelectorAll('#gp-choose select,#gp-choose .button-link,#gp-main,#gp-all').forEach(function(x){x.disabled=false;});
					var box=$('gp-result');[['installed','Installed now'],['linked','Linked, files not replaced'],['exists','Was already installed'],['error','Failed']].forEach(function(x){
						if(out[x[0]].length){var p=el('p','',x[0]==='error'?'gp-err':'');p.appendChild(el('strong',x[1]+' ('+out[x[0]].length+'): '));p.appendChild(document.createTextNode(out[x[0]].join(', ')));box.appendChild(p);}
					});
					var a=el('a','Show in the package list','button');a.href=listUrl;box.appendChild(a);refresh();
				}
			});
		})();
		</script>
		<?php
	}
}

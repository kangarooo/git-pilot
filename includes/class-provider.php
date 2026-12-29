<?php
/**
 * Git host API client: GitHub (+ Enterprise), GitLab (+ self-hosted), Bitbucket Cloud, Gitea/Forgejo/Codeberg.
 * Public repositories work without any token; private ones send the token in the right header per host.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Provider {

	const DEFAULT_HOSTS = array(
		'github'    => 'github.com',
		'gitlab'    => 'gitlab.com',
		'bitbucket' => 'bitbucket.org',
		'gitea'     => 'codeberg.org',
	);

	/** @var string */
	private $provider;
	/** @var string */
	private $host;
	/** @var string */
	private $repo;
	/** @var string */
	private $token;

	public function __construct( $provider, $host, $repo, $token = '' ) {
		$this->provider = isset( self::DEFAULT_HOSTS[ $provider ] ) ? $provider : 'github';
		$this->host     = '' !== $host ? strtolower( $host ) : self::DEFAULT_HOSTS[ $this->provider ];
		$this->repo     = trim( $repo, '/' );
		$this->token    = (string) $token;
	}

	public static function for_package( array $pkg, $with_token = false ) {
		$token = $with_token ? Git_Pilot_Store::token_for( $pkg ) : '';
		return new self( $pkg['provider'], $pkg['host'], $pkg['repo'], $token );
	}

	public static function labels() {
		return array(
			'github'    => 'GitHub',
			'gitlab'    => 'GitLab',
			'bitbucket' => 'Bitbucket',
			'gitea'     => 'Gitea / Forgejo / Codeberg',
		);
	}

	/**
	 * Turn a pasted repository URL into provider/host/repo.
	 * Accepts https://github.com/owner/repo(.git), git@host:owner/repo.git, owner/repo.
	 */
	public static function parse_url( $url, $fallback_provider = 'github' ) {
		$url = trim( $url );
		if ( preg_match( '#^git@([^:]+):(.+?)(?:\.git)?/?$#', $url, $m ) ) {
			$host = strtolower( $m[1] );
			$path = $m[2];
		} elseif ( preg_match( '#^https?://([^/]+)/(.+?)(?:\.git)?/?$#i', $url, $m ) ) {
			$host = strtolower( preg_replace( '/^[^@]+@/', '', $m[1] ) );
			$path = preg_replace( '#/(-/)?(tree|src|blob|commits?)/.*$#', '', $m[2] );
		} else {
			return array(
				'provider' => $fallback_provider,
				'host'     => '',
				'repo'     => trim( $url, '/' ),
			);
		}
		$provider = $fallback_provider;
		if ( false !== strpos( $host, 'github' ) ) {
			$provider = 'github';
		} elseif ( false !== strpos( $host, 'gitlab' ) ) {
			$provider = 'gitlab';
		} elseif ( false !== strpos( $host, 'bitbucket' ) ) {
			$provider = 'bitbucket';
		} elseif ( preg_match( '/gitea|forgejo|codeberg/', $host ) ) {
			$provider = 'gitea';
		}
		if ( 'gitlab' !== $provider ) {
			$parts = explode( '/', $path );
			$path  = implode( '/', array_slice( $parts, 0, 2 ) );
		}
		return array(
			'provider' => $provider,
			'host'     => self::DEFAULT_HOSTS[ $provider ] === $host ? '' : $host,
			'repo'     => $path,
		);
	}

	public function host() {
		return $this->host;
	}

	public function web_url() {
		return 'https://' . $this->host . '/' . $this->repo;
	}

	public function commit_url( $sha ) {
		switch ( $this->provider ) {
			case 'gitlab':
				return $this->web_url() . '/-/commit/' . $sha;
			case 'bitbucket':
				return $this->web_url() . '/commits/' . $sha;
			default:
				return $this->web_url() . '/commit/' . $sha;
		}
	}

	private function api_base() {
		switch ( $this->provider ) {
			case 'github':
				$root = 'github.com' === $this->host ? 'https://api.github.com' : 'https://' . $this->host . '/api/v3';
				return $root . '/repos/' . $this->repo;
			case 'gitlab':
				return 'https://' . $this->host . '/api/v4/projects/' . rawurlencode( $this->repo );
			case 'bitbucket':
				return 'https://api.bitbucket.org/2.0/repositories/' . $this->repo;
			default:
				return 'https://' . $this->host . '/api/v1/repos/' . $this->repo;
		}
	}

	private function auth_headers() {
		$headers = array(
			'User-Agent' => 'Git-Pilot-WordPress/' . GIT_PILOT_VERSION,
			'Accept'     => 'application/json',
		);
		if ( 'github' === $this->provider ) {
			$headers['Accept']               = 'application/vnd.github+json';
			$headers['X-GitHub-Api-Version'] = '2022-11-28';
		}
		if ( '' === $this->token ) {
			return $headers;
		}
		switch ( $this->provider ) {
			case 'gitlab':
				$headers['PRIVATE-TOKEN'] = $this->token;
				break;
			case 'bitbucket':
				// "user:app_password" = Basic auth; anything else = repository/workspace access token.
				$headers['Authorization'] = false !== strpos( $this->token, ':' )
					? 'Basic ' . base64_encode( $this->token ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
					: 'Bearer ' . $this->token;
				break;
			case 'gitea':
				$headers['Authorization'] = 'token ' . $this->token;
				break;
			default:
				$headers['Authorization'] = 'Bearer ' . $this->token;
		}
		return $headers;
	}

	/** Call api.github.com with a token. Returns decoded array or WP_Error. */
	private static function github_call( $method, $path, $token, $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'User-Agent'    => 'Git-Pilot-WordPress/' . GIT_PILOT_VERSION,
				'Accept'        => 'application/vnd.github+json',
				'Authorization' => 'Bearer ' . $token,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( 'https://api.github.com' . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 300 ) {
			$msg = isset( $data['errors'][0]['message'] ) ? $data['errors'][0]['message'] : ( isset( $data['message'] ) ? $data['message'] : 'HTTP ' . $code );
			return new WP_Error( 'git_pilot_api', 'GitHub: ' . $msg, array( 'status' => $code ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/** Repositories the token can see, most recently pushed first (up to 300): [ repo, branch, private ]. */
	public static function github_repos( $token ) {
		$list = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$data = self::github_call( 'GET', '/user/repos?per_page=100&sort=pushed&page=' . $page, $token );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( $data as $r ) {
				$list[] = array(
					'repo'    => $r['full_name'],
					'branch'  => $r['default_branch'],
					'private' => ! empty( $r['private'] ),
				);
			}
			if ( count( $data ) < 100 ) {
				break;
			}
		}
		return $list;
	}

	/** Create this package's webhook on github.com, or update the one already there. True or WP_Error. */
	public static function ensure_github_webhook( array $pkg, $url ) {
		$token = Git_Pilot_Store::token_for( $pkg );
		if ( 'github' !== $pkg['provider'] || '' !== $pkg['host'] || '' === $token ) {
			return new WP_Error( 'git_pilot_hook', 'A GitHub token is needed. Get one in the GitHub tab.' );
		}
		$path = '/repos/' . $pkg['repo'] . '/hooks';
		$body = array(
			'active' => true,
			'events' => 'tag' === $pkg['track'] ? array( 'push', 'release' ) : array( 'push' ),
			'config' => array(
				'url'          => $url,
				'content_type' => 'json',
				'secret'       => $pkg['secret'],
				'insecure_ssl' => '0',
			),
		);
		$hooks = self::github_call( 'GET', $path . '?per_page=100', $token );
		if ( ! is_wp_error( $hooks ) ) {
			foreach ( $hooks as $hook ) {
				if ( isset( $hook['config']['url'] ) && $hook['config']['url'] === $url ) {
					$res = self::github_call( 'PATCH', $path . '/' . (int) $hook['id'], $token, $body );
					return is_wp_error( $res ) ? $res : true;
				}
			}
			$hooks = self::github_call( 'POST', $path, $token, array( 'name' => 'web' ) + $body );
		}
		if ( is_wp_error( $hooks ) ) {
			$info = $hooks->get_error_data();
			if ( isset( $info['status'] ) && in_array( $info['status'], array( 403, 404 ), true ) ) {
				return new WP_Error( 'git_pilot_hook', 'This GitHub token may not add webhooks to ' . $pkg['repo'] . '. Use "Obtain a GitHub token" in the GitHub tab, or add the webhook by hand.' );
			}
			return $hooks;
		}
		return true;
	}

	/** GET a JSON API path. Returns decoded array or WP_Error. */
	private function get( $path, array $query = array() ) {
		$url = $this->api_base() . $path;
		if ( $query ) {
			$url = add_query_arg( array_map( 'rawurlencode', $query ), $url );
		}
		$res = wp_remote_get(
			$url,
			array(
				'headers' => $this->auth_headers(),
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 ) {
			$msg = is_array( $body ) && isset( $body['message'] ) ? ( is_string( $body['message'] ) ? $body['message'] : wp_json_encode( $body['message'] ) ) : 'HTTP ' . $code;
			if ( in_array( $code, array( 401, 403, 404 ), true ) && '' === $this->token ) {
				$msg .= ' — if this repository is private, add an access token.';
			}
			return new WP_Error( 'git_pilot_api', sprintf( '%s API: %s', self::labels()[ $this->provider ], $msg ), array( 'status' => $code ) );
		}
		return is_array( $body ) ? $body : array();
	}

	private function normalize_commit( array $c ) {
		switch ( $this->provider ) {
			case 'gitlab':
				$sha     = $c['id'];
				$message = isset( $c['message'] ) ? $c['message'] : $c['title'];
				$author  = isset( $c['author_name'] ) ? $c['author_name'] : '';
				$date    = isset( $c['committed_date'] ) ? $c['committed_date'] : '';
				break;
			case 'bitbucket':
				$sha     = $c['hash'];
				$message = isset( $c['message'] ) ? $c['message'] : '';
				$author  = isset( $c['author']['user']['display_name'] ) ? $c['author']['user']['display_name'] : ( isset( $c['author']['raw'] ) ? $c['author']['raw'] : '' );
				$date    = isset( $c['date'] ) ? $c['date'] : '';
				break;
			default: // GitHub and Gitea share a shape.
				$sha     = $c['sha'];
				$message = isset( $c['commit']['message'] ) ? $c['commit']['message'] : '';
				$author  = isset( $c['commit']['author']['name'] ) ? $c['commit']['author']['name'] : '';
				$date    = isset( $c['commit']['author']['date'] ) ? $c['commit']['author']['date'] : '';
		}
		$lines = preg_split( '/\r?\n/', trim( (string) $message ) );
		return array(
			'sha'     => $sha,
			'short'   => substr( $sha, 0, 7 ),
			'message' => $lines[0],
			'author'  => $author,
			'date'    => $date,
			'url'     => $this->commit_url( $sha ),
		);
	}

	/** Resolve a branch, tag or SHA to one commit. */
	public function resolve( $ref ) {
		switch ( $this->provider ) {
			case 'gitlab':
				$c = $this->get( '/repository/commits/' . rawurlencode( $ref ) );
				break;
			case 'bitbucket':
				$c = $this->get( '/commit/' . rawurlencode( $ref ) );
				break;
			case 'gitea':
				$list = $this->get( '/commits', array( 'sha' => $ref, 'limit' => '1', 'stat' => 'false' ) );
				$c    = is_wp_error( $list ) ? $list : ( isset( $list[0] ) ? $list[0] : new WP_Error( 'git_pilot_api', 'Ref not found: ' . $ref ) );
				break;
			default:
				$c = $this->get( '/commits/' . rawurlencode( $ref ) );
		}
		return is_wp_error( $c ) ? $c : $this->normalize_commit( $c );
	}

	/** Recent commits on a branch. */
	public function commits( $branch, $limit = 20 ) {
		switch ( $this->provider ) {
			case 'gitlab':
				$list = $this->get( '/repository/commits', array( 'ref_name' => $branch, 'per_page' => (string) $limit ) );
				break;
			case 'bitbucket':
				$list = $this->get( '/commits/' . rawurlencode( $branch ), array( 'pagelen' => (string) $limit ) );
				$list = is_wp_error( $list ) ? $list : ( isset( $list['values'] ) ? $list['values'] : array() );
				break;
			case 'gitea':
				$list = $this->get( '/commits', array( 'sha' => $branch, 'limit' => (string) $limit, 'stat' => 'false' ) );
				break;
			default:
				$list = $this->get( '/commits', array( 'sha' => $branch, 'per_page' => (string) $limit ) );
		}
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		return array_map( array( $this, 'normalize_commit' ), array_values( $list ) );
	}

	/** Branch or tag names with their head SHA. $kind = branches|tags. */
	public function refs( $kind = 'branches', $limit = 50 ) {
		$kind = 'tags' === $kind ? 'tags' : 'branches';
		switch ( $this->provider ) {
			case 'gitlab':
				$list = $this->get( '/repository/' . $kind, array( 'per_page' => (string) $limit ) );
				break;
			case 'bitbucket':
				$list = $this->get( '/refs/' . $kind, array( 'pagelen' => (string) $limit, 'sort' => '-target.date' ) );
				$list = is_wp_error( $list ) ? $list : ( isset( $list['values'] ) ? $list['values'] : array() );
				break;
			case 'gitea':
				$list = $this->get( '/' . $kind, array( 'limit' => (string) $limit ) );
				break;
			default:
				$list = $this->get( '/' . $kind, array( 'per_page' => (string) $limit ) );
		}
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$out = array();
		foreach ( $list as $r ) {
			$sha = '';
			if ( isset( $r['commit']['sha'] ) ) {
				$sha = $r['commit']['sha'];          // GitHub.
			} elseif ( isset( $r['commit']['id'] ) ) {
				$sha = $r['commit']['id'];           // GitLab / Gitea.
			} elseif ( isset( $r['target']['hash'] ) ) {
				$sha = $r['target']['hash'];         // Bitbucket.
			}
			$out[] = array(
				'name' => $r['name'],
				'sha'  => $sha,
			);
		}
		return $out;
	}

	/** Raw text of one file at a ref, or WP_Error. */
	public function file( $path, $ref ) {
		$path = ltrim( $path, '/' );
		$enc  = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		switch ( $this->provider ) {
			case 'gitlab':
				$url = $this->api_base() . '/repository/files/' . rawurlencode( $path ) . '/raw?ref=' . rawurlencode( $ref );
				break;
			case 'bitbucket':
				$url = $this->api_base() . '/src/' . rawurlencode( $ref ) . '/' . $enc;
				break;
			case 'gitea':
				$url = $this->api_base() . '/raw/' . $enc . '?ref=' . rawurlencode( $ref );
				break;
			default:
				$url = $this->api_base() . '/contents/' . $enc . '?ref=' . rawurlencode( $ref );
		}
		$headers = $this->auth_headers();
		if ( 'github' === $this->provider ) {
			$headers['Accept'] = 'application/vnd.github.raw';
		} else {
			unset( $headers['Accept'] );
		}
		$res = wp_remote_get(
			$url,
			array(
				'headers' => $headers,
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return new WP_Error( 'git_pilot_api', 'File not found: ' . $path, array( 'status' => $code ) );
		}
		return wp_remote_retrieve_body( $res );
	}

	/** File names (not folders) directly inside a folder at a ref, or WP_Error. */
	public function files( $dir, $ref, $want_dirs = false ) {
		$dir = trim( $dir, '/' );
		$enc = implode( '/', array_map( 'rawurlencode', explode( '/', $dir ) ) );
		switch ( $this->provider ) {
			case 'gitlab':
				$q = array( 'ref' => $ref, 'per_page' => '100' );
				if ( '' !== $dir ) {
					$q['path'] = $dir;
				}
				$list = $this->get( '/repository/tree', $q );
				$type = $want_dirs ? 'tree' : 'blob';
				break;
			case 'bitbucket':
				$list = $this->get( '/src/' . rawurlencode( $ref ) . '/' . ( '' !== $dir ? $enc . '/' : '' ), array( 'pagelen' => '100' ) );
				$list = is_wp_error( $list ) ? $list : ( isset( $list['values'] ) ? $list['values'] : array() );
				$type = $want_dirs ? 'commit_directory' : 'commit_file';
				break;
			default: // GitHub, Gitea.
				$list = $this->get( '/contents' . ( '' !== $dir ? '/' . $enc : '' ), array( 'ref' => $ref ) );
				$type = $want_dirs ? 'dir' : 'file';
		}
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$out = array();
		foreach ( $list as $item ) {
			if ( isset( $item['type'] ) && $type === $item['type'] ) {
				$out[] = basename( rtrim( isset( $item['name'] ) ? $item['name'] : $item['path'], '/' ) );
			}
		}
		return $out;
	}

	/**
	 * Look at the repository (or its sub-folder) and tell whether it is a theme or a plugin.
	 * Returns 'theme', 'plugin' or WP_Error.
	 */
	public function detect_type( $ref, $subdir = '' ) {
		$found = $this->detect_in( $ref, $subdir );
		return is_array( $found ) ? $found[0] : $found;
	}

	/**
	 * Like detect_type(), but when the folder itself is neither, look one level down
	 * (repos that keep the plugin/theme in a sub-folder).
	 *
	 * @return array|WP_Error [ type, subdir ]
	 */
	public function detect_with_folder( $ref, $subdir = '' ) {
		$found = $this->detect_in( $ref, $subdir );
		if ( ! is_wp_error( $found ) || 'git_pilot_detect' !== $found->get_error_code() ) {
			return $found;
		}
		$base = trim( $subdir, '/' );
		$dirs = $this->files( $base, $ref, true );
		if ( is_wp_error( $dirs ) ) {
			return $found;
		}
		$skip = array( 'node_modules', 'vendor', 'tests', 'test', 'docs', 'assets', 'languages', 'src', 'build', 'dist', 'bin' );
		$hits = array();
		foreach ( array_slice( array_diff( $dirs, $skip ), 0, 10 ) as $d ) {
			if ( '.' === $d[0] ) {
				continue;
			}
			$path = ( '' !== $base ? $base . '/' : '' ) . $d;
			$type = $this->detect_in( $ref, $path );
			if ( is_array( $type ) ) {
				$hits[] = $type;
			}
		}
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		if ( count( $hits ) > 1 ) {
			$names = array();
			foreach ( $hits as $h ) {
				$names[] = $h[1] . ' (' . $h[0] . ')';
			}
			return new WP_Error( 'git_pilot_detect', 'This repository holds several plugins/themes: ' . implode( ', ', $names ) . '. Add one package per folder using "Folder in repository".' );
		}
		return $found;
	}

	/** @return array|WP_Error [ type, subdir ] */
	private function detect_in( $ref, $subdir ) {
		$subdir = trim( $subdir, '/' );
		$prefix = '' === $subdir ? '' : $subdir . '/';
		$files  = $this->files( $prefix, $ref );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		if ( in_array( 'style.css', $files, true ) ) {
			$css = $this->file( $prefix . 'style.css', $ref );
			if ( is_string( $css ) && Git_Pilot_Deployer::header_value( $css, 'Theme Name' ) ) {
				return array( 'theme', $subdir );
			}
		}
		$php = array_values( preg_grep( '/\.php$/i', $files ) );
		// Check the file named like the folder first (my-plugin/my-plugin.php), then the rest.
		$guess = basename( '' !== $prefix ? $prefix : $this->repo ) . '.php';
		usort(
			$php,
			static function ( $a, $b ) use ( $guess ) {
				return ( $b === $guess ) - ( $a === $guess );
			}
		);
		foreach ( array_slice( $php, 0, 15 ) as $name ) {
			$code = $this->file( $prefix . $name, $ref );
			if ( is_string( $code ) && Git_Pilot_Deployer::header_value( $code, 'Plugin Name' ) ) {
				return array( 'plugin', $subdir );
			}
		}
		if ( in_array( 'theme.json', $files, true ) && in_array( 'style.css', $files, true ) ) {
			return array( 'theme', $subdir );
		}
		return new WP_Error( 'git_pilot_detect', 'Could not tell whether this is a theme or a plugin: no style.css with "Theme Name" and no PHP file with "Plugin Name" at the top of ' . ( '' === $prefix ? 'the repository' : '"' . $prefix . '"' ) . '. Choose the type by hand, or set "Folder in repository".' );
	}

	/** Page where a read-only token for this host is created, filled in as far as the host allows. */
	public static function token_page( $provider, $host = '', $repo = '' ) {
		$host = '' !== $host ? $host : self::DEFAULT_HOSTS[ $provider ];
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		switch ( $provider ) {
			case 'gitlab':
				return 'https://' . $host . '/-/user_settings/personal_access_tokens?name=' . rawurlencode( 'Git Pilot ' . $site ) . '&scopes=read_api';
			case 'bitbucket':
				return '' !== $repo ? 'https://bitbucket.org/' . $repo . '/admin/access-tokens' : 'https://bitbucket.org/account/settings/';
			case 'gitea':
				return 'https://' . $host . '/user/settings/applications';
			default:
				if ( 'github.com' !== $host ) {
					return 'https://' . $host . '/settings/tokens/new';
				}
				$owner = false !== strpos( $repo, '/' ) ? strtok( $repo, '/' ) : '';
				return 'https://github.com/settings/personal-access-tokens/new?name=' . rawurlencode( substr( 'Git Pilot ' . $site, 0, 40 ) )
					. '&description=' . rawurlencode( 'Lets Git Pilot on ' . $site . ' read repositories' )
					. '&expires_in=366&contents=read' . ( '' !== $owner ? '&target_name=' . rawurlencode( $owner ) : '' );
		}
	}

	/** GitHub's classic token page with name and access filled in: one button to press, no repositories to choose. */
	public static function quick_token_page() {
		return 'https://github.com/settings/tokens/new?scopes=repo&description=' . rawurlencode( 'Git Pilot ' . (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Ask github.com who a token belongs to.
	 *
	 * @return string|WP_Error Login name; error code git_pilot_bad_token when GitHub rejects the token.
	 */
	public static function github_login( $token ) {
		$res = wp_remote_get(
			'https://api.github.com/user',
			array(
				'headers' => array(
					'User-Agent'    => 'Git-Pilot-WordPress/' . GIT_PILOT_VERSION,
					'Authorization' => 'Bearer ' . $token,
				),
				'timeout' => 15,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code ) {
			return new WP_Error( 'git_pilot_bad_token', 'GitHub does not accept this token. Copy it again; it starts with github_pat_ or ghp_.' );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return isset( $data['login'] ) ? $data['login'] : new WP_Error( 'git_pilot_api', 'GitHub answered HTTP ' . $code );
	}

	/** Newest tag name (by API order, which is newest-first on every supported host), or WP_Error. */
	public function latest_tag() {
		$tags = $this->refs( 'tags', 20 );
		if ( is_wp_error( $tags ) ) {
			return $tags;
		}
		if ( ! $tags ) {
			return new WP_Error( 'git_pilot_no_tags', 'Repository has no tags.' );
		}
		$names = wp_list_pluck( $tags, 'name' );
		usort(
			$names,
			static function ( $a, $b ) {
				return version_compare( ltrim( $a, 'vV' ), ltrim( $b, 'vV' ) );
			}
		);
		return end( $names );
	}

	/** Archive (zip) download URL for an exact commit SHA. */
	public function archive_url( $sha ) {
		switch ( $this->provider ) {
			case 'gitlab':
				return $this->api_base() . '/repository/archive.zip?sha=' . rawurlencode( $sha );
			case 'bitbucket':
				return 'https://bitbucket.org/' . $this->repo . '/get/' . rawurlencode( $sha ) . '.zip';
			case 'gitea':
				return $this->api_base() . '/archive/' . rawurlencode( $sha ) . '.zip';
			default:
				return $this->api_base() . '/zipball/' . rawurlencode( $sha );
		}
	}

	/** Download the archive for a SHA into a temp file. Returns path or WP_Error. */
	public function download( $sha ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp     = wp_tempnam( 'git-pilot-' . substr( $sha, 0, 7 ) . '.zip' );
		$headers = $this->auth_headers();
		unset( $headers['Accept'] );
		$res = wp_remote_get(
			$this->archive_url( $sha ),
			array(
				'headers'  => $headers,
				'timeout'  => 300,
				'stream'   => true,
				'filename' => $tmp,
			)
		);
		if ( is_wp_error( $res ) ) {
			wp_delete_file( $tmp );
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		if ( 200 !== (int) $code ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'git_pilot_download', sprintf( 'Download failed (HTTP %d). %s', $code, '' === $this->token ? 'Private repository? Add an access token.' : 'Check that the token can read this repository.' ) );
		}
		return $tmp;
	}
}

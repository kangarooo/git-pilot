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
	/** @var bool The host answered with a redirect: the repository was renamed or moved. */
	private $redirected = false;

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
		} elseif ( $host === Git_Pilot_Store::settings()['gitlab_host'] ) {
			$provider = 'gitlab';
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

	/** Call the host's API outside one repository (or any path) with a token. Returns decoded array or WP_Error. */
	private static function call( $provider, $host, $method, $path, $token, $body = null ) {
		$host  = '' !== $host ? $host : self::DEFAULT_HOSTS[ $provider ];
		$roots = array(
			'github'    => 'github.com' === $host ? 'https://api.github.com' : 'https://' . $host . '/api/v3',
			'gitlab'    => 'https://' . $host . '/api/v4',
			'bitbucket' => 'https://api.bitbucket.org/2.0',
			'gitea'     => 'https://' . $host . '/api/v1',
		);
		$self  = new self( $provider, $host, '', $token );
		$args  = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => $self->auth_headers(),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( $roots[ $provider ] . $path, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 300 ) {
			$msg = 'HTTP ' . $code;
			foreach ( array( array( 'errors', 0, 'message' ), array( 'error', 'message' ), array( 'message' ) ) as $keys ) {
				$v = $data;
				foreach ( $keys as $k ) {
					$v = is_array( $v ) && isset( $v[ $k ] ) ? $v[ $k ] : null;
				}
				if ( $v ) {
					$msg = is_string( $v ) ? $v : wp_json_encode( $v );
					break;
				}
			}
			return new WP_Error( 'git_pilot_api', self::labels()[ $provider ] . ': ' . $msg, array( 'status' => $code ) );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function status_of( $error ) {
		$data = is_wp_error( $error ) ? $error->get_error_data() : null;
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Who does this token belong to?
	 *
	 * @return string|WP_Error Login name; error code git_pilot_bad_token when the host rejects the token.
	 */
	public static function account_login( $provider, $host, $token ) {
		$data = self::call( $provider, $host, 'GET', '/user', $token );
		if ( 401 === self::status_of( $data ) ) {
			return new WP_Error( 'git_pilot_bad_token', self::labels()[ $provider ] . ' does not accept this token. Copy it again.' );
		}
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		foreach ( array( 'login', 'username', 'nickname', 'display_name' ) as $k ) {
			if ( ! empty( $data[ $k ] ) ) {
				return (string) $data[ $k ];
			}
		}
		return new WP_Error( 'git_pilot_api', 'No account name in the answer.' );
	}

	/** Repositories the token can see, newest activity first: [ repo, url, branch, private ]. */
	public static function account_repos( $provider, $host, $token ) {
		$web  = 'https://' . ( '' !== $host ? $host : self::DEFAULT_HOSTS[ $provider ] ) . '/';
		$list = array();
		if ( 'bitbucket' === $provider ) {
			// Bitbucket has no "all my repositories" list any more: go through the user's workspaces.
			$spaces = self::call( $provider, $host, 'GET', '/user/workspaces?pagelen=50', $token );
			if ( is_wp_error( $spaces ) ) {
				return $spaces;
			}
			foreach ( array_slice( isset( $spaces['values'] ) ? $spaces['values'] : array(), 0, 10 ) as $space ) {
				$data = self::call( $provider, $host, 'GET', '/repositories/' . rawurlencode( $space['workspace']['slug'] ) . '?role=member&sort=-updated_on&pagelen=100', $token );
				if ( is_wp_error( $data ) ) {
					return $data;
				}
				foreach ( $data['values'] as $r ) {
					$list[] = array(
						'repo'    => $r['full_name'],
						'url'     => $web . $r['full_name'],
						'branch'  => isset( $r['mainbranch']['name'] ) ? $r['mainbranch']['name'] : 'main',
						'private' => ! empty( $r['is_private'] ),
					);
				}
			}
			return $list;
		}
		$path = 'gitlab' === $provider
			? '/projects?membership=true&order_by=last_activity_at&per_page=100&page='
			: '/user/repos?per_page=100&sort=pushed&page=';
		for ( $page = 1; $page <= 3; $page++ ) {
			$data = self::call( $provider, $host, 'GET', $path . $page, $token );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			foreach ( $data as $r ) {
				$name   = 'gitlab' === $provider ? $r['path_with_namespace'] : $r['full_name'];
				$list[] = array(
					'repo'    => $name,
					'url'     => $web . $name,
					'branch'  => ! empty( $r['default_branch'] ) ? $r['default_branch'] : 'main',
					'private' => 'gitlab' === $provider ? 'public' !== $r['visibility'] : ! empty( $r['private'] ),
				);
			}
			if ( count( $data ) < 100 ) {
				break;
			}
		}
		return $list;
	}

	/** Hosts where Git Pilot can create the webhook itself. */
	public static function can_webhook( array $pkg ) {
		return in_array( $pkg['provider'], array( 'github', 'gitlab', 'bitbucket' ), true );
	}

	private static function hooks_path( array $pkg ) {
		switch ( $pkg['provider'] ) {
			case 'gitlab':
				return '/projects/' . rawurlencode( $pkg['repo'] ) . '/hooks';
			case 'bitbucket':
				return '/repositories/' . $pkg['repo'] . '/hooks';
			default:
				return '/repos/' . $pkg['repo'] . '/hooks';
		}
	}

	/** Ids of the repository's webhooks that call exactly this address. */
	private static function find_webhooks( array $pkg, $url, $token ) {
		$p   = $pkg['provider'];
		$res = self::call( $p, $pkg['host'], 'GET', self::hooks_path( $pkg ) . ( 'bitbucket' === $p ? '?pagelen=100' : '?per_page=100' ), $token );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$ids = array();
		foreach ( 'bitbucket' === $p ? ( isset( $res['values'] ) ? $res['values'] : array() ) : $res as $hook ) {
			if ( $url === ( 'github' === $p ? ( isset( $hook['config']['url'] ) ? $hook['config']['url'] : '' ) : $hook['url'] ) ) {
				$ids[] = 'bitbucket' === $p ? $hook['uuid'] : (int) $hook['id'];
			}
		}
		return $ids;
	}

	/**
	 * Remove this package's webhook at the git host. Other webhooks, other sites' included, are left alone.
	 *
	 * @return bool|WP_Error True = removed, false = there was none.
	 */
	public static function remove_webhook( array $pkg, $url ) {
		$label = self::labels()[ $pkg['provider'] ];
		$token = Git_Pilot_Store::token_for( $pkg );
		if ( ! self::can_webhook( $pkg ) || '' === $token ) {
			return new WP_Error( 'git_pilot_hook', 'no ' . $label . ' token that can manage webhooks' );
		}
		$ids = self::find_webhooks( $pkg, $url, $token );
		$res = $ids;
		if ( ! is_wp_error( $ids ) ) {
			foreach ( $ids as $id ) {
				$res = self::call( $pkg['provider'], $pkg['host'], 'DELETE', self::hooks_path( $pkg ) . '/' . rawurlencode( $id ), $token );
				if ( is_wp_error( $res ) && 404 !== self::status_of( $res ) ) {
					break;
				}
				$res = true;
			}
		}
		if ( in_array( self::status_of( $res ), array( 401, 403, 404 ), true ) ) {
			return new WP_Error( 'git_pilot_hook', 'the ' . $label . ' token may not manage webhooks' );
		}
		return is_wp_error( $res ) ? $res : (bool) $ids;
	}

	/** Create this package's webhook at the git host, or update the one already there. True or WP_Error. */
	public static function ensure_webhook( array $pkg, $url ) {
		$p     = $pkg['provider'];
		$label = self::labels()[ $p ];
		$token = Git_Pilot_Store::token_for( $pkg );
		if ( ! self::can_webhook( $pkg ) || '' === $token ) {
			return new WP_Error( 'git_pilot_hook', 'A ' . $label . ' token is needed. Get one in the ' . $label . ' tab.' );
		}
		$tags = 'tag' === $pkg['track'];
		if ( 'gitlab' === $p ) {
			$update = 'PUT';
			$body   = array(
				'url'                     => $url,
				'token'                   => $pkg['secret'],
				'push_events'             => true,
				'tag_push_events'         => $tags,
				'enable_ssl_verification' => true,
			);
		} elseif ( 'bitbucket' === $p ) {
			$update = 'PUT';
			$body   = array(
				'description' => 'Git Pilot',
				'url'         => $url,
				'active'      => true,
				'secret'      => $pkg['secret'],
				'events'      => array( 'repo:push' ),
			);
		} else {
			$update = 'PATCH';
			$body   = array(
				'name'   => 'web',
				'active' => true,
				'events' => $tags ? array( 'push', 'release' ) : array( 'push' ),
				'config' => array(
					'url'          => $url,
					'content_type' => 'json',
					'secret'       => $pkg['secret'],
					'insecure_ssl' => '0',
				),
			);
		}
		$path = self::hooks_path( $pkg );
		$res  = self::find_webhooks( $pkg, $url, $token );
		if ( ! is_wp_error( $res ) ) {
			$old = $res ? end( $res ) : null;
			if ( null !== $old && 'github' === $p ) {
				unset( $body['name'] );
			}
			$res = null !== $old
				? self::call( $p, $pkg['host'], $update, $path . '/' . rawurlencode( $old ), $token, $body )
				: self::call( $p, $pkg['host'], 'POST', $path, $token, $body );
		}
		if ( in_array( self::status_of( $res ), array( 401, 403, 404 ), true ) ) {
			return new WP_Error( 'git_pilot_hook', 'This ' . $label . ' token may not add webhooks to ' . $pkg['repo'] . '. Get a token in the ' . $label . ' tab, or add the webhook by hand.' );
		}
		return is_wp_error( $res ) ? $res : true;
	}

	/** The repository's main branch, or WP_Error when it cannot be read. */
	public function default_branch() {
		$data = $this->get( '' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$name = 'bitbucket' === $this->provider ? ( isset( $data['mainbranch']['name'] ) ? $data['mainbranch']['name'] : '' ) : ( isset( $data['default_branch'] ) ? $data['default_branch'] : '' );
		return $name ? $name : new WP_Error( 'git_pilot_api', 'The repository is empty.' );
	}

	/**
	 * New owner/name when an earlier call of this object was redirected because the repository was renamed, else ''.
	 * Costs one extra request, and only after a redirect.
	 */
	public function moved_to() {
		if ( ! $this->redirected ) {
			return '';
		}
		$data = $this->get( '' );
		$key  = 'gitlab' === $this->provider ? 'path_with_namespace' : 'full_name';
		$name = is_array( $data ) && isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
		return $name !== $this->repo && preg_match( '#^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)+$#', $name ) ? $name : '';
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
		$http = isset( $res['http_response'] ) && $res['http_response'] instanceof WP_HTTP_Requests_Response ? $res['http_response']->get_response_object() : null;
		if ( $http && $http->redirects > 0 ) {
			$this->redirected = true;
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
	public function commits( $branch, $limit = 20, $page = 1 ) {
		switch ( $this->provider ) {
			case 'gitlab':
				$list = $this->get( '/repository/commits', array( 'ref_name' => $branch, 'per_page' => (string) $limit, 'page' => (string) $page ) );
				break;
			case 'bitbucket':
				$list = $this->get( '/commits/' . rawurlencode( $branch ), array( 'pagelen' => (string) $limit, 'page' => (string) $page ) );
				$list = is_wp_error( $list ) ? $list : ( isset( $list['values'] ) ? $list['values'] : array() );
				break;
			case 'gitea':
				$list = $this->get( '/commits', array( 'sha' => $branch, 'limit' => (string) $limit, 'page' => (string) $page, 'stat' => 'false' ) );
				break;
			default:
				$list = $this->get( '/commits', array( 'sha' => $branch, 'per_page' => (string) $limit, 'page' => (string) $page ) );
		}
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		return array_map( array( $this, 'normalize_commit' ), array_values( $list ) );
	}

	/** Branch or tag names with their head SHA. $kind = branches|tags. */
	public function refs( $kind = 'branches', $limit = 50, $page = 1 ) {
		$kind = 'tags' === $kind ? 'tags' : 'branches';
		switch ( $this->provider ) {
			case 'gitlab':
				$list = $this->get( '/repository/' . $kind, array( 'per_page' => (string) $limit, 'page' => (string) $page ) );
				break;
			case 'bitbucket':
				$list = $this->get( '/refs/' . $kind, array( 'pagelen' => (string) $limit, 'page' => (string) $page, 'sort' => '-target.date' ) );
				$list = is_wp_error( $list ) ? $list : ( isset( $list['values'] ) ? $list['values'] : array() );
				break;
			case 'gitea':
				$list = $this->get( '/' . $kind, array( 'limit' => (string) $limit, 'page' => (string) $page ) );
				break;
			default:
				$list = $this->get( '/' . $kind, array( 'per_page' => (string) $limit, 'page' => (string) $page ) );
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
				return 'https://' . $host . '/-/user_settings/personal_access_tokens?name=' . rawurlencode( 'Git Pilot ' . $site ) . '&description=' . rawurlencode( 'Deploys plugins and themes to ' . $site ) . '&scopes=api';
			case 'bitbucket':
				return '' !== $repo ? 'https://bitbucket.org/' . $repo . '/admin/access-tokens' : 'https://id.atlassian.com/manage-profile/security/api-tokens';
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
		if ( ! is_wp_error( $res ) && 'bitbucket' === $this->provider && '' !== $this->token && false === strpos( $this->token, ':' ) && 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			// The download address belongs to Bitbucket's website, which may want the token the way Git sends it.
			$headers['Authorization'] = 'Basic ' . base64_encode( 'x-bitbucket-api-token-auth:' . $this->token ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$res                      = wp_remote_get(
				$this->archive_url( $sha ),
				array(
					'headers'  => $headers,
					'timeout'  => 300,
					'stream'   => true,
					'filename' => $tmp,
				)
			);
		}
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

<?php
/**
 * Push-to-deploy endpoint: POST /wp-json/git-pilot/v1/hook/{package-id}
 *
 * Verifies, per host:
 *  - GitHub / Gitea / Forgejo / Bitbucket: HMAC-SHA256 of the body (X-Hub-Signature-256, X-Gitea-Signature,
 *    X-Forgejo-Signature, X-Hub-Signature)
 *  - GitLab: X-Gitlab-Token header
 *  - Anything else (GitHub Actions, CI, curl): X-Git-Pilot-Secret header or ?secret= query
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Webhook {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'git-pilot/v1',
			'/hook/(?P<id>[a-z0-9]+)',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Authenticated by the per-package secret below.
			)
		);
	}

	public static function url( array $pkg ) {
		return rest_url( 'git-pilot/v1/hook/' . $pkg['id'] );
	}

	/** When the git host last reached this package's address, 0 = never. Kept apart from the package, as it can arrive mid-deploy. */
	public static function seen( $id ) {
		return (int) get_site_option( 'git_pilot_hook_seen_' . $id, 0 );
	}

	/** Set up the webhook at the git host and remember the outcome. True or WP_Error. */
	public static function connect( array $pkg ) {
		$res = Git_Pilot_Provider::ensure_webhook( $pkg, self::url( $pkg ) );
		Git_Pilot_Store::patch( $pkg['id'], array( 'hook_state' => is_wp_error( $res ) ? $res->get_error_message() : 'on' ) );
		return $res;
	}

	/**
	 * Set up missing webhooks for every package that updates on push and has a token.
	 *
	 * @param bool $retry Also try packages that failed before.
	 * @return array{0:int,1:int} Webhooks set up, and failed.
	 */
	public static function connect_all( $retry = false ) {
		$out = array( 0, 0 );
		foreach ( Git_Pilot_Store::all() as $pkg ) {
			if ( 'on' === $pkg['hook_state'] || ( '' !== $pkg['hook_state'] && ! $retry ) || 'off' === $pkg['mode'] ) {
				continue;
			}
			if ( ! Git_Pilot_Provider::can_webhook( $pkg ) || '' === Git_Pilot_Store::token_for( $pkg ) ) {
				continue;
			}
			++$out[ is_wp_error( self::connect( $pkg ) ) ? 1 : 0 ];
		}
		return $out;
	}

	/** Verify the request against the package secret. */
	public static function verify( WP_REST_Request $request, $secret ) {
		$body = $request->get_body();
		foreach ( array( 'x_hub_signature_256', 'x_hub_signature', 'x_gitea_signature', 'x_forgejo_signature', 'x_gogs_signature' ) as $h ) {
			$sig = (string) $request->get_header( $h );
			if ( '' === $sig ) {
				continue;
			}
			$sig = preg_replace( '/^sha256=/', '', $sig );
			return hash_equals( hash_hmac( 'sha256', $body, $secret ), $sig );
		}
		$token = (string) $request->get_header( 'x_gitlab_token' );
		if ( '' === $token ) {
			$token = (string) $request->get_header( 'x_git_pilot_secret' );
		}
		if ( '' === $token ) {
			$token = (string) $request->get_param( 'secret' );
		}
		return '' !== $token && hash_equals( $secret, $token );
	}

	/**
	 * Pull pushed ref + SHA out of any host's payload.
	 *
	 * @return array [ ref_type (branch|tag|''), ref_name, sha ]
	 */
	public static function parse_payload( WP_REST_Request $request ) {
		$data = json_decode( $request->get_body(), true );
		if ( ! is_array( $data ) ) {
			$data = $request->get_params(); // form-encoded GitHub payload or CI call.
			if ( isset( $data['payload'] ) && is_string( $data['payload'] ) ) {
				$decoded = json_decode( $data['payload'], true );
				$data    = is_array( $decoded ) ? $decoded : $data;
			}
		}
		$ref = '';
		$sha = '';
		if ( isset( $data['push']['changes'][0]['new'] ) ) { // Bitbucket.
			$new = $data['push']['changes'][0]['new'];
			$ref = ( 'tag' === $new['type'] ? 'refs/tags/' : 'refs/heads/' ) . $new['name'];
			$sha = isset( $new['target']['hash'] ) ? $new['target']['hash'] : '';
		} elseif ( isset( $data['release']['tag_name'] ) ) { // GitHub/Gitea release event.
			$ref = 'refs/tags/' . $data['release']['tag_name'];
		} else {
			$ref = isset( $data['ref'] ) ? (string) $data['ref'] : '';
			if ( ! empty( $data['checkout_sha'] ) ) {
				$sha = $data['checkout_sha']; // GitLab.
			} elseif ( ! empty( $data['after'] ) ) {
				$sha = $data['after'];
			} elseif ( ! empty( $data['sha'] ) ) {
				$sha = $data['sha'];
			}
		}
		if ( preg_match( '/^0+$/', $sha ) ) {
			$sha = ''; // Branch deletion.
		}
		$type = '';
		if ( 0 === strpos( $ref, 'refs/heads/' ) ) {
			$type = 'branch';
			$ref  = substr( $ref, 11 );
		} elseif ( 0 === strpos( $ref, 'refs/tags/' ) ) {
			$type = 'tag';
			$ref  = substr( $ref, 10 );
		} elseif ( '' !== $ref ) {
			$type = 'branch';
		}
		return array( $type, $ref, preg_match( '/^[0-9a-f]{7,40}$/i', $sha ) ? strtolower( $sha ) : '' );
	}

	public static function handle( WP_REST_Request $request ) {
		$pkg = Git_Pilot_Store::get( $request['id'] );
		if ( ! $pkg || ! self::verify( $request, $pkg['secret'] ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'Unknown package or bad secret/signature.' ), 401 );
		}
		update_site_option( 'git_pilot_hook_seen_' . $pkg['id'], time() );
		$event = strtolower( (string) ( $request->get_header( 'x_github_event' ) ?: $request->get_header( 'x_gitea_event' ) ?: $request->get_header( 'x_gitlab_event' ) ?: $request->get_header( 'x_event_key' ) ) );
		if ( 'ping' === $event ) {
			return new WP_REST_Response( array( 'ok' => true, 'pong' => true ) );
		}

		list( $type, $name, $sha ) = self::parse_payload( $request );

		// Plain CI call without payload = "deploy what this site tracks".
		if ( '' === $type ) {
			if ( 'tag' === $pkg['track'] ) {
				$type = 'tag';
				$name = '';
			} else {
				$type = 'branch';
				$name = Git_Pilot_Store::branch_for( $pkg );
			}
		}

		if ( 'tag' === $type && '' === $name && 'tag' === $pkg['track'] ) {
			$name = Git_Pilot_Deployer::tracked_ref( $pkg );
			if ( is_wp_error( $name ) ) {
				return new WP_REST_Response( array( 'ok' => false, 'error' => $name->get_error_message() ), 502 );
			}
		}

		$wanted_branch = Git_Pilot_Store::branch_for( $pkg );
		if ( 'branch' === $pkg['track'] && ( 'branch' !== $type || $name !== $wanted_branch ) ) {
			return self::skip( $pkg, sprintf( 'Push to %s "%s" ignored; this site tracks branch "%s".', $type, $name, $wanted_branch ) );
		}
		if ( 'tag' === $pkg['track'] && 'tag' !== $type ) {
			return self::skip( $pkg, 'Branch push ignored; this package deploys tags only.' );
		}

		$ref = '' !== $sha ? $sha : ( '' !== $name ? $name : null );
		return self::dispatch( $pkg, $ref, '' !== $name ? $name : $wanted_branch, 'webhook' );
	}

	/** Apply pin / approve / auto rules, then deploy. Shared by webhook and poller. */
	public static function dispatch( array $pkg, $ref, $ref_label, $trigger ) {
		if ( 'off' === $pkg['mode'] && 'webhook' === $trigger ) {
			return self::skip( $pkg, 'Auto-deploy is off for this package.' );
		}
		if ( '' !== $pkg['pinned'] || 'approve' === $pkg['mode'] ) {
			$provider = Git_Pilot_Provider::for_package( $pkg, true );
			$commit   = $provider->resolve( null === $ref ? $ref_label : $ref );
			if ( is_wp_error( $commit ) ) {
				return new WP_REST_Response( array( 'ok' => false, 'error' => $commit->get_error_message() ), 502 );
			}
			if ( $commit['sha'] === $pkg['pending_sha'] || $commit['sha'] === $pkg['deployed_sha'] ) {
				return new WP_REST_Response( array( 'ok' => true, 'status' => 'unchanged' ) );
			}
			Git_Pilot_Store::patch(
				$pkg['id'],
				array(
					'pending_sha' => $commit['sha'],
					'pending_ref' => $ref_label,
					'pending_msg' => $commit['message'],
				)
			);
			$why = '' !== $pkg['pinned'] ? 'Package is pinned' : 'Waiting for approval';
			Git_Pilot_Log::add(
				array(
					'package' => $pkg['id'],
					'label'   => $pkg['slug'] . ' (' . $pkg['repo'] . ')',
					'sha'     => $commit['sha'],
					'ref'     => $ref_label,
					'message' => $commit['message'],
					'trigger' => $trigger,
					'status'  => 'pending',
					'detail'  => $why . '; deploy it from the Git Pilot screen.',
				)
			);
			return new WP_REST_Response( array( 'ok' => true, 'status' => 'pending', 'sha' => $commit['sha'] ) );
		}

		if ( null !== $ref && $ref === $pkg['deployed_sha'] ) {
			return new WP_REST_Response( array( 'ok' => true, 'status' => 'unchanged' ) );
		}
		ignore_user_abort( true );
		$result = Git_Pilot_Deployer::deploy( $pkg['id'], $ref, $trigger, $ref_label );
		if ( is_wp_error( $result ) && 'git_pilot_locked' === $result->get_error_code() ) {
			// The running deploy looks for newer commits when it is done.
			set_site_transient( 'git_pilot_again_' . $pkg['id'], 1, 10 * MINUTE_IN_SECONDS );
			return new WP_REST_Response( array( 'ok' => true, 'status' => 'queued' ) );
		}
		if ( get_site_transient( 'git_pilot_again_' . $pkg['id'] ) ) {
			delete_site_transient( 'git_pilot_again_' . $pkg['id'] );
			Git_Pilot_Poller::check( Git_Pilot_Store::get( $pkg['id'] ), 'poll' );
		}
		if ( is_wp_error( $result ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => $result->get_error_message() ), 500 );
		}
		return new WP_REST_Response(
			array(
				'ok'     => true,
				'status' => 'deployed',
				'sha'    => $result['sha'],
				'ref'    => $result['ref'],
			)
		);
	}

	private static function skip( array $pkg, $why ) {
		return new WP_REST_Response( array( 'ok' => true, 'status' => 'skipped', 'reason' => $why ) );
	}
}

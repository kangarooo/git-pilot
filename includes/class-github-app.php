<?php
/**
 * One-click GitHub connection without copying a token (GitHub App manifest flow).
 *
 * 1. The site sends the browser to GitHub with a pre-filled private app (read-only access to code).
 * 2. The user presses "Create"; GitHub sends the browser back with a one-time code.
 * 3. The site swaps the code for the app's key, then the user picks which repositories it may read.
 * 4. From then on the site makes its own short-lived (1 hour) tokens whenever it needs one.
 *
 * The browser carries the answer back, so this also works on localhost and firewalled staging sites.
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_GitHub_App {

	const API = 'https://api.github.com';

	/** Connected apps: id => [ id, slug, owner, pem (encrypted) ]. */
	public static function apps() {
		$apps = Git_Pilot_Store::settings()['github_apps'];
		return is_array( $apps ) ? $apps : array();
	}

	/** GitHub returns here. No query string of our own, because GitHub adds ?code=…&state=… itself. */
	public static function callback_url() {
		return admin_url( 'admin-post.php' );
	}

	private static function state_key() {
		return 'git_pilot_app_state_' . get_current_user_id();
	}

	/** Start: remember a one-time state value and return [ form action, manifest ]. */
	public static function start( $organization = '' ) {
		$state = 'gp' . wp_generate_password( 32, false, false );
		set_site_transient( self::state_key(), $state, HOUR_IN_SECONDS );
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$manifest = array(
			// App names are unique across GitHub and at most 34 characters.
			'name'                => 'Git Pilot ' . substr( $host, 0, 18 ) . ' ' . strtolower( wp_generate_password( 5, false, false ) ),
			'url'                 => home_url( '/' ),
			'description'         => 'Lets the WordPress site ' . $host . ' read the repositories it deploys (Git Pilot).',
			'redirect_url'        => self::callback_url(),
			'setup_url'           => self::callback_url(),
			'public'              => false,
			'default_permissions' => array(
				'contents' => 'read',
				'metadata' => 'read',
			),
		);
		$base = '' !== $organization
			? 'https://github.com/organizations/' . rawurlencode( $organization ) . '/settings/apps/new'
			: 'https://github.com/settings/apps/new';
		return array( $base . '?state=' . rawurlencode( $state ), $manifest );
	}

	/** Swap GitHub's one-time code for the app's key and save it. Returns the app or WP_Error. */
	public static function finish( $code, $state ) {
		$expected = get_site_transient( self::state_key() );
		delete_site_transient( self::state_key() );
		if ( ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $state ) ) {
			return new WP_Error( 'git_pilot_app', 'This connection link is not valid or has expired. Press Connect again.' );
		}
		$data = self::request( 'POST', '/app-manifests/' . rawurlencode( $code ) . '/conversions' );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['id'] ) || empty( $data['pem'] ) || empty( $data['slug'] ) ) {
			return new WP_Error( 'git_pilot_app', 'GitHub did not send the app details. Press Connect again.' );
		}
		$app = array(
			'id'    => (int) $data['id'],
			'slug'  => sanitize_key( $data['slug'] ),
			'owner' => isset( $data['owner']['login'] ) ? sanitize_text_field( $data['owner']['login'] ) : '',
			'pem'   => Git_Pilot_Crypto::encrypt( $data['pem'] ),
		);
		$settings                                = Git_Pilot_Store::settings();
		$settings['github_apps'][ $app['id'] ] = $app;
		Git_Pilot_Store::save_settings( $settings );
		self::forget();
		return $app;
	}

	/** Page where the user picks the repositories the app may read. */
	public static function install_url( array $app ) {
		return 'https://github.com/apps/' . rawurlencode( $app['slug'] ) . '/installations/new';
	}

	public static function remove( $id ) {
		$settings = Git_Pilot_Store::settings();
		unset( $settings['github_apps'][ (int) $id ] );
		Git_Pilot_Store::save_settings( $settings );
		self::forget();
	}

	/** Drop cached tokens and "no access" answers, e.g. after repositories were added. */
	public static function forget() {
		update_site_option( 'git_pilot_app_cache', time() . wp_rand() );
	}

	/** Accounts the app is installed on, or WP_Error. */
	public static function installations( array $app ) {
		$jwt = self::jwt( $app );
		return is_wp_error( $jwt ) ? $jwt : self::request( 'GET', '/app/installations', $jwt );
	}

	/** Short-lived read token for one github.com repository; '' when no connected app may read it. */
	public static function token_for_repo( $repo ) {
		$apps = self::apps();
		if ( ! $apps || ! preg_match( '#^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$#', $repo ) ) {
			return '';
		}
		$key    = 'git_pilot_app_' . md5( get_site_option( 'git_pilot_app_cache', '' ) . strtolower( $repo ) );
		$cached = get_site_transient( $key );
		if ( is_string( $cached ) ) {
			return 'none' === $cached ? '' : Git_Pilot_Crypto::decrypt( $cached );
		}
		$no_access = true;
		foreach ( $apps as $app ) {
			$jwt = self::jwt( $app );
			if ( is_wp_error( $jwt ) ) {
				$no_access = false;
				continue;
			}
			$install = self::request( 'GET', '/repos/' . $repo . '/installation', $jwt );
			if ( is_wp_error( $install ) ) {
				$status    = $install->get_error_data();
				$no_access = $no_access && is_array( $status ) && 404 === $status['status'];
				continue;
			}
			$token = self::request( 'POST', '/app/installations/' . (int) $install['id'] . '/access_tokens', $jwt );
			if ( is_wp_error( $token ) || empty( $token['token'] ) ) {
				$no_access = false;
				continue;
			}
			set_site_transient( $key, Git_Pilot_Crypto::encrypt( $token['token'] ), 50 * MINUTE_IN_SECONDS );
			return $token['token'];
		}
		if ( $no_access ) {
			set_site_transient( $key, 'none', 10 * MINUTE_IN_SECONDS ); // Not cached on temporary errors.
		}
		return '';
	}

	/** Signed proof that we are the app (RS256 JWT, valid 9 minutes). */
	private static function jwt( array $app ) {
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'git_pilot_app', 'PHP on this server has no OpenSSL. Paste an access token instead.' );
		}
		$pem = Git_Pilot_Crypto::decrypt( $app['pem'] );
		if ( '' === $pem ) {
			return new WP_Error( 'git_pilot_app', 'The saved GitHub key can no longer be read (were the wp-config.php salts changed?). Remove the connection and connect again.' );
		}
		$body = self::b64( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . self::b64(
			wp_json_encode(
				array(
					'iat' => time() - 60,
					'exp' => time() + 540,
					'iss' => (string) $app['id'],
				)
			)
		);
		$signature = '';
		if ( ! openssl_sign( $body, $signature, $pem, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'git_pilot_app', 'Could not sign with the saved GitHub key.' );
		}
		return $body . '.' . self::b64( $signature );
	}

	private static function b64( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private static function request( $method, $path, $bearer = '' ) {
		$headers = array(
			'User-Agent' => 'Git-Pilot-WordPress/' . GIT_PILOT_VERSION,
			'Accept'     => 'application/vnd.github+json',
		);
		if ( '' !== $bearer ) {
			$headers['Authorization'] = 'Bearer ' . $bearer;
		}
		$res = wp_remote_request(
			self::API . $path,
			array(
				'method'  => $method,
				'headers' => $headers,
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code >= 300 || ! is_array( $data ) ) {
			return new WP_Error( 'git_pilot_app', 'GitHub: ' . ( isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : 'HTTP ' . $code ), array( 'status' => $code ) );
		}
		return $data;
	}
}

<?php
/**
 * "Connect with a code" sign-in for GitHub (OAuth device flow): the site shows a short code,
 * you type it at github.com/login/device, and the site receives a token for private repos.
 * No callback URL needed, so it works on localhost and staging behind a firewall.
 * Needs the Client ID of a GitHub OAuth App with "Enable Device Flow" switched on (no secret is used).
 *
 * @package Git_Pilot
 */

defined( 'ABSPATH' ) || exit;

class Git_Pilot_Device_Flow {

	const TRANSIENT = 'git_pilot_device';

	/** Client ID from Settings, else the one built into Git Pilot. */
	public static function client_id() {
		$own = Git_Pilot_Store::settings()['github_client'];
		return '' !== $own ? $own : GIT_PILOT_GITHUB_CLIENT_ID;
	}

	private static function post( $url, array $body ) {
		$res = wp_remote_post(
			$url,
			array(
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => $body,
				'timeout' => 20,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return is_array( $data ) ? $data : new WP_Error( 'git_pilot_device', 'Unexpected answer from GitHub.' );
	}

	/** Step 1: ask GitHub for a user code. */
	public static function start() {
		$client = self::client_id();
		if ( '' === $client ) {
			return new WP_Error( 'git_pilot_device', 'Enter the Client ID of your GitHub OAuth App first.' );
		}
		$data = self::post(
			'https://github.com/login/device/code',
			array(
				'client_id' => $client,
				'scope'     => 'repo',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['device_code'] ) ) {
			return new WP_Error( 'git_pilot_device', isset( $data['error_description'] ) ? $data['error_description'] : 'GitHub refused the request. Is Device Flow enabled on the OAuth App?' );
		}
		set_site_transient( self::TRANSIENT . '_' . get_current_user_id(), $data, (int) $data['expires_in'] );
		return array(
			'user_code'        => $data['user_code'],
			'verification_uri' => $data['verification_uri'],
			'interval'         => (int) $data['interval'],
		);
	}

	/** Step 2: poll until the user typed the code. Returns 'pending', 'done' or WP_Error. */
	public static function poll() {
		$key  = self::TRANSIENT . '_' . get_current_user_id();
		$flow = get_site_transient( $key );
		if ( ! $flow ) {
			return new WP_Error( 'git_pilot_device', 'The code expired. Start again.' );
		}
		$data = self::post(
			'https://github.com/login/oauth/access_token',
			array(
				'client_id'   => self::client_id(),
				'device_code' => $flow['device_code'],
				'grant_type'  => 'urn:ietf:params:oauth:grant-type:device_code',
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! empty( $data['access_token'] ) ) {
			$settings                         = Git_Pilot_Store::settings();
			$settings['tokens']['github.com'] = Git_Pilot_Crypto::encrypt( $data['access_token'] );
			Git_Pilot_Store::save_settings( $settings );
			delete_site_transient( $key );
			Git_Pilot_Self_Update::token_added();
			return 'done';
		}
		$error = isset( $data['error'] ) ? $data['error'] : '';
		if ( in_array( $error, array( 'authorization_pending', 'slow_down' ), true ) ) {
			return 'pending';
		}
		delete_site_transient( $key );
		return new WP_Error( 'git_pilot_device', isset( $data['error_description'] ) ? $data['error_description'] : 'Sign-in failed: ' . $error );
	}
}

<?php
/**
 * Tiny stand-in for api.github.com used by test-rename.php. Runs only under PHP's built-in test server.
 * State (JSON file in FAKE_GITHUB_STATE): name, old[], head, commits { sha: { file: text } }.
 */

if ( 'cli-server' !== PHP_SAPI ) {
	exit;
}
$state = json_decode( file_get_contents( getenv( 'FAKE_GITHUB_STATE' ) ), true );
$path  = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$query = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY );
$base  = 'http://' . $_SERVER['HTTP_HOST'];

function answer( $data, $code = 200 ) {
	http_response_code( $code );
	header( 'Content-Type: application/json' );
	echo json_encode( $data );
	exit;
}

if ( preg_match( '#^/repos/([^/]+/[^/]+)(/.*)?$#', $path, $m ) ) {
	$rest = isset( $m[2] ) ? $m[2] : '';
	if ( in_array( $m[1], $state['old'], true ) ) { // Renamed: GitHub points to the numeric address.
		header( 'Location: ' . $base . '/repositories/1' . $rest . ( $query ? '?' . $query : '' ), true, 'GET' === $_SERVER['REQUEST_METHOD'] ? 301 : 307 );
		exit;
	}
	if ( $m[1] !== $state['name'] ) {
		answer( array( 'message' => 'Not Found' ), 404 );
	}
} elseif ( preg_match( '#^/repositories/1(/.*)?$#', $path, $m ) ) {
	$rest = isset( $m[1] ) ? $m[1] : '';
} else {
	answer( array( 'message' => 'Not Found' ), 404 );
}

if ( preg_match( '#^/hooks(?:/(\d+))?$#', $rest, $m ) ) {
	if ( empty( $state['hooks_allowed'] ) || empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		answer( array( 'message' => 'Not Found' ), 404 );
	}
	$file  = getenv( 'FAKE_GITHUB_STATE' ) . '.hooks';
	$hooks = json_decode( file_get_contents( $file ), true );
	if ( 'GET' === $_SERVER['REQUEST_METHOD'] ) {
		answer( $hooks );
	}
	$body = json_decode( file_get_contents( 'php://input' ), true );
	$id   = isset( $m[1] ) ? (int) $m[1] : count( $hooks ) + 1;
	$hooks[ $id - 1 ] = array( 'id' => $id, 'config' => $body['config'] );
	file_put_contents( $file, json_encode( $hooks ) );
	answer( $hooks[ $id - 1 ], isset( $m[1] ) ? 200 : 201 );
}
if ( '' === $rest ) {
	answer( array( 'full_name' => $state['name'], 'default_branch' => 'main' ) );
}
if ( preg_match( '#^/commits/(.+)$#', $rest, $m ) ) {
	$sha = isset( $state['commits'][ $m[1] ] ) ? $m[1] : $state['head'];
	answer( array( 'sha' => $sha, 'commit' => array( 'message' => 'commit ' . $sha[0], 'author' => array( 'name' => 'T', 'date' => '2026-01-01T00:00:00Z' ), 'committer' => array( 'date' => '2026-01-01T00:00:00Z' ) ) ) );
}
if ( preg_match( '#^/zipball/(\w+)$#', $rest, $m ) ) {
	$tmp = tempnam( sys_get_temp_dir(), 'fgh' );
	$zip = new ZipArchive();
	$zip->open( $tmp, ZipArchive::OVERWRITE );
	foreach ( $state['commits'][ $m[1] ] as $file => $text ) {
		$zip->addFromString( 'owner-repo-' . substr( $m[1], 0, 7 ) . '/' . $file, $text );
	}
	$zip->close();
	header( 'Content-Type: application/zip' );
	readfile( $tmp );
	unlink( $tmp );
	exit;
}
if ( preg_match( '#^/contents/(.+)$#', $rest, $m ) ) {
	parse_str( (string) $query, $q );
	if ( isset( $state['commits'][ $q['ref'] ][ $m[1] ] ) ) {
		$text = $state['commits'][ $q['ref'] ][ $m[1] ];
		if ( false === strpos( $_SERVER['HTTP_ACCEPT'], 'raw' ) ) {
			answer( array( 'content' => base64_encode( $text ) ) );
		}
		echo $text;
		exit;
	}
}
answer( array( 'message' => 'Not Found' ), 404 );

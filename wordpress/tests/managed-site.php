<?php
/**
 * Client website access plugin tests over real HTTP. Needs no WordPress on the runner.
 *
 * php wordpress/tests/managed-site.php https://disposable-site.example BANKS_MANAGED_SITE_KEY
 *
 * Install banks-managed-site.php as a must-use plugin on a disposable WordPress site first. The test pauses
 * and restores that site, so never point it at a customer site. The run ends with the site live.
 */

$base = rtrim( $argv[1] ?? '', '/' );
$key  = $argv[2] ?? '';
if ( ! $base || ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
	fwrite( STDERR, "Usage: php managed-site.php https://site BANKS_MANAGED_SITE_KEY\n" );
	exit( 2 );
}

function ms_http( string $method, string $url, ?string $body = null, array $headers = array() ): array {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array(
		CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
		CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers,
	) );
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$raw  = (string) curl_exec( $ch );
	$size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	$out  = array( 'status' => (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), 'headers' => strtolower( substr( $raw, 0, $size ) ), 'body' => substr( $raw, $size ) );
	curl_close( $ch );
	return $out;
}

function ms_command( string $base, string $key, string $state, ?int $version = null, ?string $signing_key = null ): array {
	$body = json_encode( array( 'state' => $state, 'version' => $version ?? (int) ( microtime( true ) * 1000000 ) ) );
	return ms_http( 'POST', $base . '/?rest_route=/banks-managed/v1/state', $body, array(
		'Content-Type: application/json', 'X-Banks-Signature: ' . hash_hmac( 'sha256', $body, $signing_key ?? $key ),
	) );
}

function ms_check( string $description, bool $passed ): void {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL: {$description}\n" );
		exit( 1 );
	}
	echo "PASS: {$description}\n";
}

$tag = static fn( array $r ): string => preg_match( '/x-banks-website: (\w+)/', $r['headers'], $m ) ? $m[1] : '';
$paths = array( '/', '/?p=1', '/?s=test', '/?feed=rss2', '/wp-json/wp/v2/posts' );

ms_command( $base, $key, 'live' ); // start from a known state
ms_check( 'forged signature is refused', in_array( ms_command( $base, $key, 'paused', null, str_repeat( 'a', 64 ) )['status'], array( 401, 403 ), true ) );
ms_check( 'unsigned command is refused', in_array( ms_http( 'POST', $base . '/?rest_route=/banks-managed/v1/state', '{"state":"paused","version":1}', array( 'Content-Type: application/json' ) )['status'], array( 401, 403 ), true ) );
ms_check( 'a refused command leaves the site live', 'live' === $tag( ms_http( 'GET', $base . '/' ) ) );
ms_check( 'skewed command version is refused', 400 === ms_command( $base, $key, 'paused', (int) ( microtime( true ) * 1000000 ) - 600000000 )['status'] );
ms_check( 'unknown state is refused', 400 === ms_command( $base, $key, 'deleted' )['status'] );

$pause = ms_command( $base, $key, 'paused' );
ms_check( 'signed pause is acknowledged', 200 === $pause['status'] && 'paused' === ( json_decode( $pause['body'], true )['state'] ?? '' ) );
foreach ( $paths as $path ) {
	$r = ms_http( 'GET', $base . $path );
	ms_check( "paused {$path} answers 503" . ( str_contains( $path, 'wp-json' ) ? '' : ' with the pause marker' ), 503 === $r['status'] && ( str_contains( $path, 'wp-json' ) || 'paused' === $tag( $r ) ) );
}
$home = ms_http( 'GET', $base . '/' );
ms_check( 'paused page is not cacheable and carries no billing language', str_contains( $home['headers'], 'no-store' ) && ! preg_match( '/invoice|overdue|payment|unpaid|naira|₦/i', $home['body'] ) );
ms_check( 'ajax is blocked for visitors while paused', 503 === ms_http( 'POST', $base . '/wp-admin/admin-ajax.php', 'action=heartbeat' )['status'] );
ms_check( 'wc-ajax is blocked for visitors while paused', 503 === ms_http( 'GET', $base . '/?wc-ajax=checkout' )['status'] );
ms_check( 'admin sign-in stays reachable while paused', 200 === ms_http( 'GET', $base . '/wp-login.php' )['status'] );

$old = ms_command( $base, $key, 'live', (int) ( microtime( true ) * 1000000 ) - 30000000 );
ms_check( 'a delayed older restore cannot undo the newer pause', 409 === $old['status'] && 'paused' === $tag( ms_http( 'GET', $base . '/' ) ) );
$replay = ms_command( $base, $key, 'paused' );
ms_check( 'a repeated pause is idempotent', 200 === $replay['status'] );

$restore = ms_command( $base, $key, 'live' );
$home    = ms_http( 'GET', $base . '/' );
ms_check( 'signed restore brings the public site back', 200 === $restore['status'] && 200 === $home['status'] && 'live' === $tag( $home ) );
$stale = ms_command( $base, $key, 'paused', (int) ( microtime( true ) * 1000000 ) - 20000000 );
ms_check( 'a delayed older pause cannot undo the newer restore', 409 === $stale['status'] && 'live' === $tag( ms_http( 'GET', $base . '/' ) ) );
ms_check( 'interior pages are live again', 'live' === $tag( ms_http( 'GET', $base . '/?p=1' ) ) );

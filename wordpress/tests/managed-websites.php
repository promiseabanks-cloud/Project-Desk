<?php
/**
 * Managed website integration tests for a disposable WordPress + MySQL environment.
 *
 * php wordpress/tests/managed-websites.php /path/to/wordpress
 */

define( 'PD_MANAGED_PAYSTACK_SECRET', 'sk_test_project_desk_fixture' );
define( 'PD_MANAGED_GATE_MASTER', 'managed-website-fixture-key-for-local-tests-only' );
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '203.0.113.18';
require rtrim( $argv[1], '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
activate_plugin( 'project-desk/project-desk.php' );
pd_install();

function managed_check( string $description, bool $passed ): void {
	if ( ! $passed ) {
		fwrite( STDERR, "FAIL: {$description}\n" );
		exit( 1 );
	}
	echo "PASS: {$description}\n";
}

add_filter( 'pre_wp_mail', '__return_true' );
$transactions = array();
$public_state = 'live';
$gate_requests = array();
$gateway_unavailable = false;
$host = 'https://managed-client.example.com';
$timestamp = time();
add_filter( 'pre_http_request', static function ( $pre, array $args, string $url ) use ( &$transactions, &$public_state, &$gate_requests, &$gateway_unavailable, $host ) {
	$data = array();
	$status = 200;
	$headers = array();
	if ( 'https://api.paystack.co/transaction/initialize' === $url ) {
		$body = json_decode( $args['body'], true );
		$transactions[ $body['reference'] ] = array( 'status' => 'pending', 'reference' => $body['reference'], 'amount' => $body['amount'],
			'currency' => $body['currency'], 'customer' => array( 'email' => $body['email'] ) );
		$data = array( 'status' => true, 'data' => array( 'authorization_url' => 'https://checkout.paystack.com/test' ) );
	} elseif ( str_starts_with( $url, 'https://api.paystack.co/transaction/verify/' ) ) {
		if ( $gateway_unavailable ) {
			return new WP_Error( 'fixture_unavailable', 'Provider unavailable' );
		}
		$ref = basename( $url );
		$data = array( 'status' => true, 'data' => $transactions[ $ref ] ?? array( 'status' => 'unstarted' ) );
	} elseif ( str_starts_with( $url, $host . '/?' ) ) {
		$public_state = json_decode( $args['body'], true )['state'];
		$gate_requests[] = $public_state;
		$data = array( 'state' => $public_state );
	} elseif ( $host . '/' === $url ) {
		$headers['x-banks-website'] = $public_state;
		$status = 'paused' === $public_state ? 503 : 200;
	} else {
		return new WP_Error( 'unexpected_http', 'Unexpected test HTTP request' );
	}
	return array( 'headers' => $headers, 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $status ) );
}, 10, 3 );

function managed_webhook( string $ref, bool $valid = true ) {
	$request = new WP_REST_Request( 'POST', '/project-desk/v1/managed-websites/paystack' );
	$body = wp_json_encode( array( 'event' => 'charge.success', 'data' => array( 'reference' => $ref ) ) );
	$request->set_body( $body );
	if ( $valid ) {
		$request->set_header( 'x-paystack-signature', hash_hmac( 'sha512', $body, PD_MANAGED_PAYSTACK_SECRET ) );
	}
	return rest_do_request( $request );
}

$key = pd_managed_ref();
$email = 'managed-' . substr( $key, 0, 12 ) . '@example.com';
$order = array( 'order' => $key, 'plan' => 'launch', 'email' => $email, 'terms' => 'yes',
	'company' => 'Example Crafts', 'contact' => 'Test Client',
	'brief' => 'A website for a home renovation company that serves customers across Lagos.' );
managed_check( 'checkout starts at the server-side plan price', 'https://checkout.paystack.com/test' === pd_managed_signup( $order + array( 'amount' => 1 ) ) );
$site = pd_managed_find( 'managed_sites', 'order_key', $key );
$initial = pd_managed_add_cycle( $site, 'initial', null );
$ref = $initial['reference'];
managed_check( 'signup on an unpaid checkout has no Project Desk account', ! $site['project_id'] && ! get_user_by( 'email', $email ) && 1990000 === $transactions[ $ref ]['amount'] );
managed_check( 'refreshing the same signup reuses checkout', 'https://checkout.paystack.com/test' === pd_managed_signup( $order ) && 1 === count( $transactions ) );
managed_check( 'unsigned webhook rejected', 403 === managed_webhook( $ref, false )->get_status() );
$transactions[ $ref ]['status'] = 'success';
$transactions[ $ref ]['paid_at'] = gmdate( 'c', $timestamp );
$transactions[ $ref ]['amount'] = 1;
managed_check( 'completed payment with wrong amount rejected', 409 === managed_webhook( $ref )->get_status() );
$transactions[ $ref ]['amount'] = 1990000;
managed_check( 'verified payment creates a client, project and first invoice', 200 === managed_webhook( $ref )->get_status() );
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
$id = (int) $site['project_id'];
$project = pd_get_row( 'projects', $id );
$initial = pd_get_row( 'managed_cycles', (int) $initial['id'] );
$doc = pd_rows_in( 'documents', 'project_id', array( $id ) )[0];
$phases = pd_rows_in( 'phases', 'project_id', array( $id ), 'position ASC' );
managed_check( 'payment replay leaves one deposit and no billing date before launch', 200 === managed_webhook( $ref )->get_status() &&
	1 === count( pd_rows_in( 'payments', 'project_id', array( $id ) ) ) && ! $site['paid_through'] &&
	'paid' === pd_get_row( 'payments', (int) $initial['payment_id'] )['status'] );
managed_check( 'launch requires signed agreement and preview approval', is_wp_error( pd_managed_mark_live( $id, $host ) ) );
$client = pd_get_row( 'clients', (int) $project['client_id'] );
pd_sign_document( (int) $doc['id'], (int) $client['id'], (int) $client['user_id'], 'Test Client', 'data:image/png;base64,' . base64_encode( 'fixture' ), true );
managed_check( 'signature unlocks existing project phases without a second invoice', pd_work_unlocked( $id ) &&
	1 === count( pd_rows_in( 'payments', 'project_id', array( $id ) ) ) && (bool) pd_get_row( 'projects', $id )['due_date'] );
$review = array_values( array_filter( $phases, static fn( $p ) => ! empty( $p['signoff'] ) ) )[0];
pd_set_phase_status( (int) $review['id'], 'ongoing', '', false );
pd_approve_phase( (int) $review['id'], (int) $client['id'], (int) $client['user_id'], 'Approved' );
pd_set_phase_status( (int) $review['id'], 'completed', '', false );
managed_check( 'verified go-live anchors the first renewal', ! is_wp_error( pd_managed_mark_live( $id, $host ) ) );
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
managed_check( 'go-live verified a live site and duplicate launch is rejected', 'live' === $site['site_state'] && $site['launched_at'] &&
	$site['paid_through'] === pd_managed_next_month( $site['launched_at'], pd_managed_local_day( $site['launched_at'] ) ) &&
	is_wp_error( pd_managed_mark_live( $id, $host ) ) );
managed_check( 'end-of-month anniversary returns after February', '2025-03-31 14:00:00' === pd_managed_next_month( pd_managed_next_month( '2025-01-31 14:00:00', 31 ), 31 ) );
$due = strtotime( $site['paid_through'] . ' UTC' );
$cutoff = pd_managed_cutoff( $site['paid_through'] );
pd_managed_tick( $due - DAY_IN_SECONDS );
$cycle = pd_managed_add_cycle( $site, gmdate( 'YmdHis', $due ), $site['paid_through'] );
managed_check( 'cron creates one renewal and a payment link before expiry', ! empty( $cycle['payment_id'] ) && 2 === count( pd_rows_in( 'payments', 'project_id', array( $id ) ) ) );
pd_managed_tick( $due + DAY_IN_SECONDS );
managed_check( 'a late invoice stays live during its grace period', 'live' === $public_state );
pd_managed_checkout( $site, $cycle );
$gateway_unavailable = true;
pd_managed_tick( $cutoff );
managed_check( 'verification outage leaves a possibly paid website live', 'live' === $public_state );
$gateway_unavailable = false;
pd_managed_tick( $cutoff + 60 );
managed_check( 'confirmed overdue website pauses automatically', 'paused' === $public_state && 'paused' === pd_get_row( 'managed_sites', (int) $site['id'] )['site_state'] );
$transactions[ $cycle['reference'] ]['status'] = 'success';
$transactions[ $cycle['reference'] ]['paid_at'] = gmdate( 'c', $cutoff + 120 );
managed_check( 'late renewal is verified by webhook', 200 === managed_webhook( $cycle['reference'] )->get_status() );
pd_managed_tick( $cutoff + 120 );
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
managed_check( 'verified late payment restores the site and starts a fresh paid month', 'live' === $public_state && 'live' === $site['site_state'] &&
	$site['paid_through'] === pd_managed_next_month( pd_managed_now( $cutoff + 120 ), pd_managed_local_day( pd_managed_now( $cutoff + 120 ) ) ) &&
	array( 'live', 'paused', 'live' ) === $gate_requests );
managed_check( 'managed status and payment trail appear in the existing portal payload',
	'live' === pd_load_projects( (int) $client['id'], false )[0]['managedWebsite']['state'] );

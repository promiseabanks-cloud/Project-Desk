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
global $wpdb;
foreach ( array( 'managed_log', 'managed_cycles', 'managed_sites' ) as $managed_table ) {
	$wpdb->query( 'TRUNCATE TABLE ' . pd_table( $managed_table ) ); // Disposable site only: lets the test run repeatedly.
}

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
$astro_state = 'live';
$astro_signed = '';
$host = 'https://managed-client.example.com';
$timestamp = time();
add_filter( 'pre_http_request', static function ( $pre, array $args, string $url ) use ( &$transactions, &$public_state, &$gate_requests, &$gateway_unavailable, &$astro_state, &$astro_signed, $host ) {
	$data = array();
	$status = 200;
	$headers = array();
	if ( 'https://api.paystack.co/transaction/initialize' === $url ) {
		$body = json_decode( $args['body'], true );
		$transactions[ $body['reference'] ] = array( 'status' => 'abandoned', 'reference' => $body['reference'], 'amount' => $body['amount'],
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
	} elseif ( 'https://astro-client.example.com/_banks/state' === $url ) {
		$astro_state = json_decode( $args['body'], true )['state'];
		$astro_signed = $args['headers']['X-Banks-Signature'] ?? '';
		$data = array( 'state' => $astro_state );
	} elseif ( 'https://astro-client.example.com/' === $url ) {
		$headers['x-banks-website'] = $astro_state;
		$status = 'paused' === $astro_state ? 503 : 200;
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
managed_check( 'checkout starts at two months of the server-side plan price', 'https://checkout.paystack.com/test' === pd_managed_signup( $order + array( 'amount' => 1 ) ) );
$site = pd_managed_find( 'managed_sites', 'order_key', $key );
$initial = pd_managed_add_cycle( $site, 'initial', null );
$ref = $initial['reference'];
managed_check( 'signup on an unpaid checkout has no Project Desk account', ! $site['project_id'] && ! get_user_by( 'email', $email ) && 3980000 === $transactions[ $ref ]['amount'] );
managed_check( 'refreshing the same signup reuses checkout', 'https://checkout.paystack.com/test' === pd_managed_signup( $order ) && 1 === count( $transactions ) );
managed_check( 'unsigned webhook rejected', 403 === managed_webhook( $ref, false )->get_status() );
$transactions[ $ref ]['status'] = 'success';
$transactions[ $ref ]['paid_at'] = gmdate( 'c', $timestamp );
$transactions[ $ref ]['amount'] = 1;
managed_check( 'completed payment with wrong amount rejected', 409 === managed_webhook( $ref )->get_status() );
$transactions[ $ref ]['amount'] = 1990000;
managed_check( 'paying one month of a two-month first invoice gives no credit', 409 === managed_webhook( $ref )->get_status() );
$transactions[ $ref ]['amount'] = 3980000;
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
managed_check( 'the first invoice and agreement say two months and the .com.ng rule', str_starts_with( pd_get_row( 'payments', (int) $initial['payment_id'] )['label'], 'First 2 months' ) &&
	3980000 === (int) pd_get_row( 'payments', (int) $initial['payment_id'] )['amount'] && str_contains( $site['terms'], 'such as .com or .org, is paid for separately' ) && ! str_contains( $site['terms'], 'six' ) );
managed_check( 'verified go-live anchors the first renewal two months on', ! is_wp_error( pd_managed_mark_live( $id, $host ) ) );
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
managed_check( 'go-live verified a live site and duplicate launch is rejected', 'live' === $site['site_state'] && $site['launched_at'] &&
	$site['paid_through'] === pd_managed_next_month( pd_managed_next_month( $site['launched_at'], pd_managed_local_day( $site['launched_at'] ) ), pd_managed_local_day( $site['launched_at'] ) ) &&
	is_wp_error( pd_managed_mark_live( $id, $host ) ) );
managed_check( 'end-of-month anniversary returns after February', '2025-03-31 14:00:00' === pd_managed_next_month( pd_managed_next_month( '2025-01-31 14:00:00', 31 ), 31 ) );
$due = strtotime( $site['paid_through'] . ' UTC' );
$cutoff = pd_managed_cutoff( $site['paid_through'] );
pd_managed_tick( $due - DAY_IN_SECONDS );
$cycle = pd_managed_add_cycle( $site, gmdate( 'YmdHis', $due ), $site['paid_through'] );
managed_check( 'a renewal charges one month', 1990000 === pd_managed_cycle_amount( $site, $cycle ) && 1990000 === (int) pd_get_row( 'payments', (int) $cycle['payment_id'] )['amount'] );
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

/* ---- Additional acceptance scenarios ------------------------------------------------------------------ */

// Abandoned and failed first checkouts never create access.
$abandoned_key = pd_managed_ref();
$abandoned_email = 'abandoned-' . substr( $abandoned_key, 0, 12 ) . '@example.com';
$abandoned = array( 'email' => $abandoned_email, 'order' => $abandoned_key ) + $order;
pd_managed_signup( $abandoned );
$abandoned_site = pd_managed_find( 'managed_sites', 'order_key', $abandoned_key );
$abandoned_cycle = pd_managed_add_cycle( $abandoned_site, 'initial', null );
$transactions[ $abandoned_cycle['reference'] ]['status'] = 'abandoned';
managed_check( 'abandoned checkout is not a payment', false === pd_managed_payment_event( $abandoned_cycle['reference'] ) );
$transactions[ $abandoned_cycle['reference'] ]['status'] = 'failed';
managed_check( 'failed checkout is not a payment', 503 === managed_webhook( $abandoned_cycle['reference'] )->get_status() );
$abandoned_site = pd_managed_find( 'managed_sites', 'order_key', $abandoned_key );
managed_check( 'abandoned and failed checkouts leave no project, user or invoice', ! $abandoned_site['project_id'] && ! get_user_by( 'email', $abandoned_email ) &&
	! pd_get_row( 'managed_cycles', (int) $abandoned_cycle['id'] )['verified_at'] );
managed_check( 'the abandoned order can still be retried with the same checkout', 'https://checkout.paystack.com/test' === pd_managed_signup( $abandoned ) );

// Wrong reference, currency, customer or amount never credit, and staff can see why.
foreach ( array(
	'currency' => array( 'currency', 'USD' ),
	'customer' => array( 'customer', array( 'email' => 'someone-else@example.com' ) ),
	'reference' => array( 'reference', 'pdw-' . str_repeat( 'a', 32 ) ),
) as $name => $change ) {
	$transactions[ $abandoned_cycle['reference'] ] = array( 'status' => 'success', 'reference' => $abandoned_cycle['reference'], 'amount' => 3980000,
		'currency' => 'NGN', 'customer' => array( 'email' => $abandoned_email ), 'paid_at' => gmdate( 'c', $timestamp ) );
	$transactions[ $abandoned_cycle['reference'] ][ $change[0] ] = $change[1];
	managed_check( "mismatched {$name} is rejected without credit", 409 === managed_webhook( $abandoned_cycle['reference'] )->get_status() &&
		! pd_managed_find( 'managed_sites', 'order_key', $abandoned_key )['project_id'] );
}
managed_check( 'mismatches are visible in the audit trail without secrets', 3 <= (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . pd_table( 'managed_log' ) . " WHERE site_id = %d AND event = 'payment_mismatch'", $abandoned_site['id'] ) ) &&
	! str_contains( (string) $wpdb->get_var( 'SELECT GROUP_CONCAT(detail) FROM ' . pd_table( 'managed_log' ) ), PD_MANAGED_PAYSTACK_SECRET ) );
$transactions[ $abandoned_cycle['reference'] ] = array( 'status' => 'success', 'reference' => $abandoned_cycle['reference'], 'amount' => 3980000,
	'currency' => 'NGN', 'customer' => array( 'email' => $abandoned_email ), 'paid_at' => gmdate( 'c', $timestamp ) );
managed_check( 'a correct payment on the same order then succeeds', 200 === managed_webhook( $abandoned_cycle['reference'] )->get_status() &&
	(bool) pd_managed_find( 'managed_sites', 'order_key', $abandoned_key )['project_id'] );
managed_check( 'a second order for another business never touched the first public site', array( 'live', 'paused', 'live' ) === $gate_requests );

// A renewal paid early extends the original anniversary once. A replayed webhook cannot extend it twice.
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
$before = $site['paid_through'];
$due = strtotime( $before . ' UTC' );
pd_managed_tick( $due - 2 * DAY_IN_SECONDS );
$cycle = pd_managed_add_cycle( $site, gmdate( 'YmdHis', $due ), $before );
pd_managed_checkout( $site, $cycle );
$transactions[ $cycle['reference'] ] = array( 'status' => 'success', 'reference' => $cycle['reference'], 'amount' => 1990000, 'currency' => 'NGN',
	'customer' => array( 'email' => $site['email'] ), 'paid_at' => gmdate( 'c', $due - DAY_IN_SECONDS ) );
managed_check( 'early renewal payment is verified', 200 === managed_webhook( $cycle['reference'] )->get_status() );
$after = pd_get_row( 'managed_sites', (int) $site['id'] )['paid_through'];
managed_check( 'early renewal extends the paid-through date by one month on the same anniversary', $after === pd_managed_next_month( $before, (int) $site['anchor_day'] ) );
managed_webhook( $cycle['reference'] );
managed_webhook( $cycle['reference'] );
managed_check( 'replayed renewal webhooks extend once and keep one invoice per cycle', $after === pd_get_row( 'managed_sites', (int) $site['id'] )['paid_through'] &&
	1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . pd_table( 'payments' ) . ' WHERE id = %d', $cycle['payment_id'] ) ) );
managed_check( 'an on-time renewal never pauses the site', 'live' === $public_state );

// A payment Paystack still shows as in progress holds the pause and alerts staff.
$site = pd_get_row( 'managed_sites', (int) $site['id'] );
$due = strtotime( $site['paid_through'] . ' UTC' );
$cutoff = pd_managed_cutoff( $site['paid_through'] );
pd_managed_tick( $due - DAY_IN_SECONDS );
$cycle = pd_managed_add_cycle( $site, gmdate( 'YmdHis', $due ), $site['paid_through'] );
pd_managed_checkout( $site, $cycle );
$transactions[ $cycle['reference'] ] = array( 'status' => 'ongoing', 'reference' => $cycle['reference'], 'amount' => 1990000, 'currency' => 'NGN',
	'customer' => array( 'email' => $site['email'] ) );
pd_managed_tick( $cutoff + 60 );
managed_check( 'a payment still in progress at the gateway holds the pause', 'live' === $public_state && '' !== pd_get_row( 'managed_sites', (int) $site['id'] )['last_error'] );
$transactions[ $cycle['reference'] ]['status'] = 'abandoned';
pd_managed_tick( $cutoff + 120 );
managed_check( 'once the gateway reports it abandoned the site pauses', 'paused' === $public_state );
$transactions[ $cycle['reference'] ]['status'] = 'success';
$transactions[ $cycle['reference'] ]['paid_at'] = gmdate( 'c', $cutoff + 300 );
managed_webhook( $cycle['reference'] );
pd_managed_tick( $cutoff + 300 );
managed_check( 'a late success on the earlier link restores the site once', 'live' === $public_state && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . pd_table( 'payments' ) . " WHERE project_id = %d AND status = 'paid' AND label LIKE 'Website renewal%%' AND id = %d", $id, $cycle['payment_id'] ) ) );
$events = array_column( pd_managed_map( pd_get_row( 'managed_sites', (int) $site['id'] ), true )['log'], 'event' );
managed_check( 'the audit trail shows the pause, the restore and the verified payments', in_array( 'site_paused', $events, true ) && in_array( 'site_live', $events, true ) && in_array( 'payment_verified', $events, true ) );
managed_check( 'customers never receive the audit trail or errors', array() === pd_managed_map( pd_get_row( 'managed_sites', (int) $site['id'] ), false )['log'] && '' === pd_managed_map( pd_get_row( 'managed_sites', (int) $site['id'] ), false )['error'] );
managed_check( 'a repeated launch cannot reset the billing date', is_wp_error( pd_managed_mark_live( $id, $host ) ) && pd_get_row( 'managed_sites', (int) $site['id'] )['launched_at'] === $site['launched_at'] );

// Staff pause and resume.
$gate_before = count( $gate_requests );
managed_check( 'a staff pause needs a reason', is_wp_error( pd_managed_set_state( $id, 'pause', 'x' ) ) && 'live' === $public_state );
$paused = pd_managed_set_state( $id, 'pause', 'Customer asked us to take the site down' );
managed_check( 'staff pause takes the public site down and records a hold', ! is_wp_error( $paused ) && 'paused' === $public_state && 'paused' === pd_get_row( 'managed_sites', (int) $site['id'] )['hold'] );
pd_managed_tick( time() + 60 );
pd_managed_tick( time() + 3600 );
managed_check( 'billing never restores a site that staff paused', 'paused' === $public_state && 'paused' === pd_get_row( 'managed_sites', (int) $site['id'] )['site_state'] );
$resumed = pd_managed_set_state( $id, 'resume', 'Customer confirmed, back online' );
managed_check( 'staff resume brings the site back and hands control to billing', ! is_wp_error( $resumed ) && 'live' === $public_state && '' === pd_get_row( 'managed_sites', (int) $site['id'] )['hold'] && false === $resumed['willPauseAgain'] );
$trail = array_column( pd_managed_map( pd_get_row( 'managed_sites', (int) $site['id'] ), true )['log'], 'event' );
managed_check( 'the pause and resume are in the audit trail with who and why', in_array( 'staff_pause', $trail, true ) && in_array( 'staff_resume', $trail, true ) );
managed_check( 'a website that is not connected cannot be paused', is_wp_error( pd_managed_set_state( (int) pd_managed_find( 'managed_sites', 'order_key', $abandoned_key )['project_id'], 'pause', 'Testing the guard' ) ) );
managed_check( 'the staff list shows live sites with renewal and state', in_array( 'live', array_column( pd_managed_list(), 'state' ), true ) );

// Non-WordPress client sites (Astro and others) use the same signed contract on /_banks/state.
$astro_host = 'https://astro-client.example.com';
managed_check( 'Astro and WordPress sites get their own endpoints', $astro_host . '/_banks/state' === pd_managed_gate_endpoint( $astro_host, 'astro' ) && str_contains( urldecode( pd_managed_gate_endpoint( $host, 'wordpress' ) ), 'rest_route=/banks-managed/v1/state' ) );
managed_check( 'an Astro site is paused and restored through the same signed command', true === pd_managed_gate( $astro_host, 'paused', 'astro' ) && 'paused' === $astro_state && true === pd_managed_gate( $astro_host, 'live', 'astro' ) && 'live' === $astro_state );
managed_check( 'the Astro command carries a signature made with that host\'s own key', hash_hmac( 'sha256', wp_json_encode( array( 'state' => 'live', 'version' => 1 ) ), pd_managed_gate_key( 'astro-client.example.com' ) ) !== hash_hmac( 'sha256', wp_json_encode( array( 'state' => 'live', 'version' => 1 ) ), pd_managed_gate_key( 'managed-client.example.com' ) ) && 64 === strlen( $astro_signed ) );
managed_check( 'an unknown platform cannot be launched', is_wp_error( pd_managed_mark_live( $id, 'https://other.example.com', 'drupal' ) ) );

// Stores are priced by catalogue size, and orders sold on one month upfront keep that deal.
$store_prices = array( 'store20' => 2500000, 'store50' => 4000000, 'store100' => 6500000 );
managed_check( 'store plans carry their prices', $store_prices === array_map( static fn( $p ) => $p[1], array_intersect_key( pd_managed_plans(), $store_prices ) ) );
$store_key = pd_managed_ref();
pd_managed_signup( array( 'plan' => 'store50', 'order' => $store_key, 'email' => 'store-' . substr( $store_key, 0, 12 ) . '@example.com' ) + $order );
$store_site = pd_managed_find( 'managed_sites', 'order_key', $store_key );
$store_cycle = pd_managed_add_cycle( $store_site, 'initial', null );
managed_check( 'a store order checks out at two months of its own price', 8000000 === $transactions[ $store_cycle['reference'] ]['amount'] );
managed_check( 'an order sold on one month upfront still owes one month', 4000000 === pd_managed_cycle_amount( array( 'upfront_months' => 1 ) + $store_site, $store_cycle ) );

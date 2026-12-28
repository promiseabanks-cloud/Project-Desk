<?php
/**
 * Plugin Name: Banks Solutions Managed Website
 * Description: Applies the public website status sent by Project Desk.
 * Requires PHP: 8.1
 *
 * Install as a must-use plugin on the separately hosted client website.
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'BANKS_MANAGED_SITE_KEY' ) || ! preg_match( '/^[a-f0-9]{64}$/D', BANKS_MANAGED_SITE_KEY ) ) {
	return;
}

add_action( 'rest_api_init', static function () {
	register_rest_route( 'banks-managed/v1', '/state', array(
		'methods' => 'POST',
		'permission_callback' => static function ( WP_REST_Request $r ) {
			return strlen( $r->get_body() ) <= 180 && hash_equals( hash_hmac( 'sha256', $r->get_body(), BANKS_MANAGED_SITE_KEY ), (string) $r->get_header( 'x-banks-signature' ) );
		},
		'callback' => static function ( WP_REST_Request $r ) {
			global $wpdb;
			$data = $r->get_json_params();
			$version = $data['version'] ?? 0;
			$state = $data['state'] ?? '';
			$now = (int) ( microtime( true ) * 1000000 );
			if ( ! is_int( $version ) || abs( $version - $now ) > 120000000 || ! in_array( $state, array( 'live', 'paused' ), true ) ) {
				return new WP_Error( 'banks_invalid_state', 'Invalid website state.', array( 'status' => 400 ) );
			}
			// Save atomically. A delayed or replayed command cannot overwrite a newer one.
			$value = sprintf( '%016d:%s', $version, $state );
			$result = $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('banks_managed_state', %s, 'no')
				ON DUPLICATE KEY UPDATE option_value = IF(CAST(LEFT(option_value, 16) AS UNSIGNED) < %d, %s, option_value)",
				$value, $version, $value
			) );
			wp_cache_delete( 'banks_managed_state', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$saved = get_option( 'banks_managed_state', '' );
			if ( false === $result || $saved !== $value ) {
				return new WP_Error( 'banks_stale_state', 'A newer website state is recorded.', array( 'status' => 409 ) );
			}
			return array( 'state' => $state );
		},
	) );
} );

function banks_managed_site_paused(): bool {
	return str_ends_with( (string) get_option( 'banks_managed_state', '' ), ':paused' );
}

add_action( 'template_redirect', static function () {
	$paused = banks_managed_site_paused();
	header( 'X-Banks-Website: ' . ( $paused ? 'paused' : 'live' ) );
	if ( ! $paused ) {
		return;
	}
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();
	header( 'Retry-After: 3600' );
	wp_die( 'Please check back later.', 'Website temporarily unavailable', array( 'response' => 503 ) );
}, 0 );

add_filter( 'rest_pre_dispatch', static function ( $result, $server, WP_REST_Request $r ) {
	if ( banks_managed_site_paused() && '/banks-managed/v1/state' !== $r->get_route() && ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'banks_website_paused', 'Website temporarily unavailable.', array( 'status' => 503 ) );
	}
	return $result;
}, 10, 3 );

add_action( 'init', static function () {
	// WooCommerce Ajax (add to cart, checkout) is blocked like admin-ajax. Payment gateways use ?wc-api= callbacks,
	// which WooCommerce handles earlier and which stay available so in-flight orders can finish.
	$wc_ajax = isset( $_GET['wc-ajax'] ) && '' !== $_GET['wc-ajax']; // phpcs:ignore WordPress.Security.NonceVerification
	if ( ( wp_doing_ajax() || $wc_ajax ) && banks_managed_site_paused() && ! current_user_can( 'manage_options' ) ) {
		nocache_headers();
		wp_die( 'Website temporarily unavailable.', '', array( 'response' => 503 ) );
	}
}, 0 );

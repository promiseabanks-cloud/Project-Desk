<?php
/**
 * Managed website orders, Paystack billing, and the public website's delivery state.
 *
 * @package Project_Desk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pd_managed_enabled(): bool {
	return defined( 'PD_MANAGED_PAYSTACK_SECRET' ) && '' !== PD_MANAGED_PAYSTACK_SECRET;
}

/** True once customers can really pay. With a test key the checkout only runs trial payments. */
function pd_managed_live(): bool {
	return pd_managed_enabled() && str_starts_with( PD_MANAGED_PAYSTACK_SECRET, 'sk_live_' );
}

/** Key => name, monthly price in kobo, launch target in working days, what it covers. Stores are priced by catalogue size. */
function pd_managed_plans(): array {
	$store = 'The store built and set up, with your own login to a dashboard where you add products, change prices and see orders and sales. One payment gateway, standard delivery or pickup rules, training and 90 minutes of small edits each month. We handle the technical side.';
	return array(
		'launch'   => array( 'One-page website', 1650000, 2, 'One page, enquiry form, WhatsApp link and 30 minutes of small edits each month.' ),
		'business' => array( 'Website with up to 5 pages', 2490000, 10, 'Up to five pages, enquiry form, analytics and 60 minutes of small edits each month.' ),
		'store30'  => array( 'Online store, up to 30 products', 2500000, 15, $store ),
		'store50'  => array( 'Online store, 31 to 50 products', 3000000, 15, $store ),
		'store100' => array( 'Online store, 51 to 100 products', 4000000, 15, $store ),
	);
}

/** Months a new customer pays for before the build. They start counting when the website goes live. */
function pd_managed_upfront_months(): int {
	return 2;
}

/** What one cycle charges. Each order keeps the upfront months it was sold with. */
function pd_managed_cycle_amount( array $site, array $cycle ): int {
	return (int) $site['amount'] * ( 'initial' === $cycle['cycle_key'] ? max( 1, (int) $site['upfront_months'] ) : 1 );
}

/** Calendar days of grace after a renewal falls due. Pilot default is five; confirm before launch. */
function pd_managed_grace_days(): int {
	$days = defined( 'PD_MANAGED_GRACE_DAYS' ) ? (int) PD_MANAGED_GRACE_DAYS : 5;
	return max( 1, min( 30, $days ) );
}

function pd_managed_service(): array {
	return array(
		'label' => 'Managed website',
		'recurring' => true,
		'phases' => array(
			array( 'name' => 'Brief and website build', 'signoff' => false ),
			array( 'name' => 'Quality check and client preview', 'signoff' => true ),
			array( 'name' => 'Launch', 'signoff' => false ),
		),
	);
}

function pd_managed_schema( string $collation ): array {
	return array(
		'CREATE TABLE ' . pd_table( 'managed_sites' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			order_key char(32) NOT NULL,
			plan varchar(30) NOT NULL,
			label varchar(120) NOT NULL,
			amount bigint unsigned NOT NULL,
			upfront_months tinyint unsigned NOT NULL DEFAULT 1,
			terms text NOT NULL,
			email varchar(190) NOT NULL,
			contact varchar(160) NOT NULL,
			company varchar(160) NOT NULL,
			brief text NOT NULL,
			target_days smallint unsigned NOT NULL,
			project_id bigint unsigned NULL,
			url varchar(200) NULL,
			launched_at datetime NULL,
			paid_through datetime NULL,
			anchor_day tinyint unsigned NOT NULL DEFAULT 1,
			site_state varchar(20) NOT NULL DEFAULT 'pending',
			hold varchar(10) NOT NULL DEFAULT '',
			platform varchar(12) NOT NULL DEFAULT 'wordpress',
			last_error varchar(255) NOT NULL DEFAULT '',
			next_check datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY order_key (order_key),
			UNIQUE KEY project_id (project_id),
			UNIQUE KEY url (url),
			KEY next_check (next_check)
		) ENGINE=InnoDB $collation;",
		'CREATE TABLE ' . pd_table( 'managed_cycles' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint unsigned NOT NULL,
			cycle_key varchar(24) NOT NULL,
			reference varchar(80) NOT NULL,
			due_at datetime NULL,
			checkout_url varchar(255) NOT NULL DEFAULT '',
			payment_id bigint unsigned NULL,
			notice_stage tinyint unsigned NOT NULL DEFAULT 0,
			verified_at datetime NULL,
			gateway_status varchar(20) NOT NULL DEFAULT '',
			checked_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY site_cycle (site_id,cycle_key),
			UNIQUE KEY reference (reference),
			UNIQUE KEY payment_id (payment_id)
		) ENGINE=InnoDB $collation;",
		'CREATE TABLE ' . pd_table( 'managed_log' ) . " (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			site_id bigint unsigned NOT NULL,
			event varchar(40) NOT NULL,
			detail varchar(255) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY site_id (site_id,id)
		) ENGINE=InnoDB $collation;",
	);
}

/** Append-only trail of intended and observed billing and site changes. Never store secrets here. */
function pd_managed_log( int $site_id, string $event, string $detail = '' ): void {
	global $wpdb;
	$wpdb->insert( pd_table( 'managed_log' ), array(
		'site_id' => $site_id, 'event' => $event, 'detail' => mb_substr( $detail, 0, 255 ), 'created_at' => pd_managed_now(),
	) );
}

function pd_managed_terms( array $plan ): string {
	$months = pd_managed_upfront_months();
	return sprintf(
		"%1\$s costs %2\$s per month. You pay the first %3\$d months together, %4\$s, before we start the build. There is no separate setup fee. Those %3\$d months start when your website goes live. After them you pay %2\$s each month through Paystack, and you can stop before any renewal by telling us in Project Desk. The public website may pause %5\$d calendar days after an unpaid renewal and is restored once the outstanding payment is verified.\n\n%6\$s Hosting, SSL, maintenance and an eligible .com.ng domain in your name are included while subscribed. Any other domain, such as .com or .org, is paid for separately. One consolidated revision round is included before launch. The target is %7\$d business days once the agreement is signed and we have your payment and complete brief. Delays in approvals, assets or domain access move the target. Contact Banks Solutions through Project Desk to discuss cancellation, transfer or work outside the plan.",
		$plan[0],
		pd_format_money( $plan[1], 'NGN' ),
		$months,
		pd_format_money( $plan[1] * $months, 'NGN' ),
		pd_managed_grace_days(),
		$plan[3],
		$plan[2]
	);
}

function pd_managed_ref(): string {
	return str_replace( '-', '', wp_generate_uuid4() );
}

function pd_managed_now( ?int $now = null ): string {
	return gmdate( 'Y-m-d H:i:s', $now ?? time() );
}

/** Preserve the anniversary after short months. Nigeria observes UTC+1 year-round. */
function pd_managed_next_month( string $from, int $anchor ): string {
	$zone = new DateTimeZone( 'Africa/Lagos' );
	$date = ( new DateTimeImmutable( $from, new DateTimeZone( 'UTC' ) ) )->setTimezone( $zone );
	$next = $date->modify( 'first day of next month' );
	return $next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'n' ), min( $anchor, (int) $next->format( 't' ) ) )
		->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

function pd_managed_local_day( string $date ): int {
	return (int) wp_date( 'j', strtotime( $date . ' UTC' ), new DateTimeZone( 'Africa/Lagos' ) );
}

function pd_managed_cutoff( string $due ): int {
	return strtotime( $due . ' UTC' ) + pd_managed_grace_days() * DAY_IN_SECONDS;
}

/** Serialize changes to a single subscription across requests and cron. */
function pd_managed_lock( string $scope, callable $fn ) {
	global $wpdb;
	$lock = 'pd_' . substr( hash( 'sha256', pd_table( 'managed_sites' ) . ':' . $scope ), 0, 50 );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) {
		return pd_error( 'This order is being updated. Please try again shortly.', 503 );
	}
	try {
		return $fn();
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

function pd_managed_find( string $table, string $column, string $value ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . pd_table( $table ) . " WHERE {$column} = %s", $value ), ARRAY_A ) ?: null;
}

function pd_managed_paystack( string $path, ?array $body = null ) {
	if ( ! pd_managed_enabled() ) {
		return pd_error( 'Online payments are currently unavailable.', 503 );
	}
	$response = wp_remote_request(
		'https://api.paystack.co/' . $path,
		array(
			'method'      => null === $body ? 'GET' : 'POST',
			'timeout'     => 12,
			'redirection' => 0,
			'headers'     => array( 'Authorization' => 'Bearer ' . PD_MANAGED_PAYSTACK_SECRET, 'Content-Type' => 'application/json' ),
			'body'        => null === $body ? null : wp_json_encode( $body ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return pd_error( 'Paystack could not be reached. Please try again.', 503 );
	}
	$code = wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 === $code && is_array( $data['data'] ?? null ) && ! empty( $data['status'] ) ) {
		return $data['data'];
	}
	if ( 404 === $code && str_starts_with( $path, 'transaction/verify/' ) ) {
		return array( 'status' => 'unstarted' );
	}
	return pd_error( 'Paystack could not complete this request. Please try again.', 503 );
}

function pd_managed_checkout( array $site, array $cycle ) {
	global $wpdb;
	if ( $cycle['verified_at'] ) {
		return pd_error( 'This payment has already been confirmed.', 409 );
	}
	if ( $cycle['checkout_url'] ) {
		if ( 'https' === wp_parse_url( $cycle['checkout_url'], PHP_URL_SCHEME ) && 'checkout.paystack.com' === wp_parse_url( $cycle['checkout_url'], PHP_URL_HOST ) ) {
			return $cycle['checkout_url'];
		}
		return pd_error( 'The saved checkout link is invalid. Contact support.', 503 );
	}
	$data = pd_managed_paystack(
		'transaction/initialize',
		array(
			'email'        => $site['email'],
			'amount'       => pd_managed_cycle_amount( $site, $cycle ),
			'currency'     => 'NGN',
			'reference'    => $cycle['reference'],
			'callback_url' => add_query_arg( 'confirm', $cycle['reference'], pd_managed_public_url() ),
		)
	);
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$url = (string) ( $data['authorization_url'] ?? '' );
	if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || 'checkout.paystack.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
		return pd_error( 'Paystack returned an invalid checkout link.', 503 );
	}
	if ( false === $wpdb->update( pd_table( 'managed_cycles' ), array( 'checkout_url' => $url ), array( 'id' => $cycle['id'] ) ) ) {
		return pd_error( 'Could not save checkout. Please try again.', 503 );
	}
	return $url;
}

function pd_managed_add_cycle( array $site, string $key, ?string $due ): ?array {
	global $wpdb;
	$wpdb->query( $wpdb->prepare(
		'INSERT IGNORE INTO ' . pd_table( 'managed_cycles' ) . ' (site_id, cycle_key, reference, due_at) VALUES (%d, %s, %s, NULLIF(%s, \'\'))',
		$site['id'], $key, 'pdw-' . pd_managed_ref(), $due ?? ''
	) );
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . pd_table( 'managed_cycles' ) . ' WHERE site_id = %d AND cycle_key = %s', $site['id'], $key ), ARRAY_A ) ?: null;
}

function pd_managed_signup( array $input ) {
	global $wpdb;
	$key = (string) ( $input['order'] ?? '' );
	$plan_key = sanitize_key( (string) ( $input['plan'] ?? '' ) );
	$plan = pd_managed_plans()[ $plan_key ] ?? null;
	$email = strtolower( sanitize_email( (string) ( $input['email'] ?? '' ) ) );
	$company = pd_text( $input['company'] ?? '', 160 );
	$contact = pd_text( $input['contact'] ?? '', 160 );
	$brief = pd_textarea( $input['brief'] ?? '', 2000 );
	if ( ! pd_managed_enabled() || ! $plan || ! preg_match( '/^[a-f0-9]{32}$/D', $key ) || ! is_email( $email ) || ! $company || ! $contact || mb_strlen( $brief ) < 20 || empty( $input['terms'] ) ) {
		return pd_error( 'Choose a plan, complete your business details and brief, and agree to the service terms.' );
	}
	return pd_managed_lock( $key, static function () use ( $wpdb, $key, $plan_key, $plan, $email, $company, $contact, $brief ) {
		$site = pd_managed_find( 'managed_sites', 'order_key', $key );
		if ( ! $site ) {
			$saved = $wpdb->insert( pd_table( 'managed_sites' ), array(
				'order_key' => $key, 'plan' => $plan_key, 'label' => $plan[0], 'amount' => $plan[1], 'upfront_months' => pd_managed_upfront_months(),
				'terms' => pd_managed_terms( $plan ), 'target_days' => $plan[2], 'email' => $email,
				'company' => $company, 'contact' => $contact, 'brief' => $brief,
				'next_check' => pd_managed_now(), 'created_at' => pd_managed_now(),
			) );
			$site = $saved ? pd_get_row( 'managed_sites', (int) $wpdb->insert_id ) : null;
		}
		if ( ! $site || $email !== $site['email'] || $plan_key !== $site['plan'] ) {
			return pd_error( 'Could not start this order. Refresh the form and try again.', 409 );
		}
		$cycle = pd_managed_add_cycle( $site, 'initial', null );
		return $cycle ? pd_managed_checkout( $site, $cycle ) : pd_error( 'Could not start payment.', 503 );
	} );
}

/** Create the existing Project Desk records only after the first payment is verified. */
function pd_managed_project( array $site ) {
	global $wpdb;
	if ( $site['project_id'] ) {
		return (int) $site['project_id'];
	}
	return pd_managed_lock( 'client:' . $site['email'], static function () use ( $wpdb, $site ) {
		$client = pd_managed_find( 'clients', 'email', $site['email'] );
		$user_id = $client ? (int) $client['user_id'] : 0;
		$needs_invite = ! $user_id;
		if ( ! $user_id ) {
			$user_id = pd_invite_user( $site['email'], $site['contact'], 'pd_client', false );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
		}
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( ! $client ) {
				if ( ! $wpdb->insert( pd_table( 'clients' ), array(
					'user_id' => $user_id, 'company' => $site['company'], 'contact_name' => $site['contact'],
					'email' => $site['email'], 'status' => 'onboarding', 'created_at' => pd_now(),
				) ) ) {
					throw new RuntimeException();
				}
				$client_id = (int) $wpdb->insert_id;
			} else {
				$client_id = (int) $client['id'];
				if ( $needs_invite && false === $wpdb->update( pd_table( 'clients' ), array( 'user_id' => $user_id ), array( 'id' => $client_id ) ) ) {
					throw new RuntimeException();
				}
			}
			$project_id = pd_create_project( $client_id, pd_text( $site['company'] . ' — ' . $site['label'], 160 ), 'managed_website', $site['brief'], null, null, pd_managed_cycle_amount( $site, array( 'cycle_key' => 'initial' ) ), 100, array(), pd_managed_service() );
			if ( is_wp_error( $project_id ) || ! $project_id || ! pd_create_document( $client_id, $project_id, 'Managed website agreement', $site['terms'] ) ||
				! $wpdb->update( pd_table( 'managed_sites' ), array( 'project_id' => $project_id ), array( 'id' => $site['id'] ) ) ) {
				throw new RuntimeException();
			}
			$wpdb->query( 'COMMIT' );
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			return pd_error( 'The payment was received but the project setup needs to retry.', 503 );
		}
		if ( $needs_invite ) {
			pd_send_invite( get_user_by( 'id', $user_id ) );
		}
		pd_managed_notice( $site, $project_id, 'Your website order is in', 'Your next step is to sign the agreement in Project Desk. You can also upload your logo, photos and copy there.', pd_app_link( 'documents' ), 'Open Project Desk' );
		pd_notify( array( array(
			'audience' => 'staff', 'client_id' => $client_id, 'project_id' => $project_id,
			'title' => 'New managed website order',
			'body' => sprintf( '%s paid for %s. The brief is in Project Desk and the agreement is ready for their signature.', $site['company'], $site['label'] ),
			'channels' => array( 'email' ), 'link' => pd_app_link( 'projects/' . $project_id ), 'button' => 'Open project',
		) ) );
		return $project_id;
	} );
}

function pd_managed_notice( array $site, int $project_id, string $title, string $body, string $url = '', string $button = 'Open Project Desk' ): void {
	$project = pd_get_row( 'projects', $project_id );
	if ( $project ) {
		pd_notify( array( array(
			'audience' => 'client', 'project_id' => $project_id, 'client_id' => (int) $project['client_id'],
			'email' => $site['email'], 'title' => $title, 'body' => $body, 'channels' => array( 'email' ),
			'link' => $url ?: pd_app_link( 'projects/' . $project_id ), 'button' => $button,
		) ) );
	}
}

function pd_managed_invoice( array $site, array $cycle, int $project_id ) {
	global $wpdb;
	if ( $cycle['payment_id'] ) {
		return (int) $cycle['payment_id'];
	}
	$project = pd_get_row( 'projects', $project_id );
	$initial = 'initial' === $cycle['cycle_key'];
	$upfront = (int) $site['upfront_months'];
	$wpdb->query( 'START TRANSACTION' );
	$inserted = $wpdb->insert( pd_table( 'payments' ), array(
		'project_id' => $project_id, 'client_id' => $project['client_id'], 'kind' => $initial ? 'deposit' : 'monthly',
		'label' => $initial ? ( $upfront > 1 ? 'First ' . $upfront . ' months — ' : 'First month — ' ) . $site['label'] : 'Website renewal — ' . $site['label'],
		'amount' => pd_managed_cycle_amount( $site, $cycle ), 'currency' => 'NGN', 'status' => 'due',
		'due_date' => $cycle['due_at'] ? substr( $cycle['due_at'], 0, 10 ) : null,
		'external_url' => $initial ? '' : add_query_arg( 'pay', $cycle['reference'], pd_managed_public_url() ),
		'reminder_stage' => 2, 'created_at' => pd_now(),
	) );
	$id = (int) $wpdb->insert_id;
	if ( ! $inserted || ! $wpdb->update( pd_table( 'managed_cycles' ), array( 'payment_id' => $id ), array( 'id' => $cycle['id'] ) ) ) {
		$wpdb->query( 'ROLLBACK' );
		return pd_error( 'Could not save the Project Desk invoice. Please try again.', 503 );
	}
	$wpdb->query( 'COMMIT' );
	return $id;
}

/** Paystack states that mean a payment may still complete. */
function pd_managed_gateway_open( string $status ): bool {
	return in_array( $status, array( 'ongoing', 'pending', 'processing', 'queued' ), true );
}

/** Record which checks failed, never the amounts' secrets, and tell staff once a day. */
function pd_managed_mismatch( array $site, array $cycle, array $data ): void {
	global $wpdb;
	$reasons = array();
	$expected = pd_managed_cycle_amount( $site, $cycle );
	if ( $cycle['reference'] !== ( $data['reference'] ?? '' ) ) {
		$reasons[] = 'reference';
	}
	if ( $expected !== (int) ( $data['amount'] ?? 0 ) ) {
		$reasons[] = sprintf( 'amount (expected %d, got %d kobo)', $expected, (int) ( $data['amount'] ?? 0 ) );
	}
	if ( 'NGN' !== ( $data['currency'] ?? '' ) ) {
		$reasons[] = 'currency';
	}
	if ( $site['email'] !== strtolower( (string) ( $data['customer']['email'] ?? '' ) ) ) {
		$reasons[] = 'customer email';
	}
	$detail = 'Mismatch on ' . $cycle['cycle_key'] . ': ' . implode( ', ', $reasons );
	$recent = $wpdb->get_var( $wpdb->prepare(
		'SELECT id FROM ' . pd_table( 'managed_log' ) . " WHERE site_id = %d AND event = 'payment_mismatch' AND detail = %s AND created_at > %s LIMIT 1",
		$site['id'], mb_substr( $detail, 0, 255 ), pd_managed_now( time() - DAY_IN_SECONDS )
	) );
	if ( $recent ) {
		return;
	}
	pd_managed_log( (int) $site['id'], 'payment_mismatch', $detail );
	$project = $site['project_id'] ? pd_get_row( 'projects', (int) $site['project_id'] ) : null;
	pd_notify( array( array(
		'audience' => 'staff', 'client_id' => $project ? (int) $project['client_id'] : null, 'project_id' => $project ? (int) $project['id'] : null,
		'title' => 'Managed website payment did not match', 'body' => $site['company'] . ': ' . $detail . '. No credit was given.',
		'channels' => array( 'email' ),
	) ) );
}

function pd_managed_verify( array $site, array $cycle ) {
	global $wpdb;
	if ( $cycle['verified_at'] ) {
		return true;
	}
	$data = pd_managed_paystack( 'transaction/verify/' . rawurlencode( $cycle['reference'] ) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$gateway = preg_replace( '/[^a-z_]/', '', strtolower( (string) ( $data['status'] ?? '' ) ) );
	if ( 'success' !== $gateway ) {
		if ( $gateway !== $cycle['gateway_status'] ) {
			$wpdb->update( pd_table( 'managed_cycles' ), array( 'gateway_status' => substr( $gateway, 0, 20 ), 'checked_at' => pd_managed_now() ), array( 'id' => $cycle['id'] ) );
		} elseif ( pd_managed_gateway_open( $gateway ) ) {
			$wpdb->update( pd_table( 'managed_cycles' ), array( 'checked_at' => pd_managed_now() ), array( 'id' => $cycle['id'] ) );
		}
		return false;
	}
	if ( $cycle['reference'] !== ( $data['reference'] ?? '' ) || pd_managed_cycle_amount( $site, $cycle ) !== (int) ( $data['amount'] ?? 0 ) ||
		'NGN' !== ( $data['currency'] ?? '' ) || $site['email'] !== strtolower( (string) ( $data['customer']['email'] ?? '' ) ) ) {
		pd_managed_mismatch( $site, $cycle, $data );
		return pd_error( 'The payment details did not match this invoice. Contact support.', 409 );
	}
	$paid_at = strtotime( (string) ( $data['paid_at'] ?? '' ) );
	if ( ! $paid_at ) {
		return pd_error( 'Paystack has not supplied the payment date.', 503 );
	}
	$project_id = pd_managed_project( $site );
	if ( is_wp_error( $project_id ) ) {
		return $project_id;
	}
	$id = pd_managed_invoice( $site, $cycle, $project_id );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	pd_mark_payment_paid( $id, 'Paystack', 'managed_paystack' );
	if ( 'paid' !== ( pd_get_row( 'payments', $id )['status'] ?? '' ) ) {
		return pd_error( 'Could not record the payment. Please try again.', 503 );
	}
	if ( $cycle['due_at'] && $site['paid_through'] === $cycle['due_at'] ) {
		$anchor = (int) $site['anchor_day'];
		$base = $cycle['due_at'];
		if ( $paid_at >= pd_managed_cutoff( $base ) ) {
			$base = pd_managed_now( $paid_at );
			$anchor = pd_managed_local_day( $base );
		}
		if ( false === $wpdb->update( pd_table( 'managed_sites' ), array(
			'paid_through' => pd_managed_next_month( $base, $anchor ), 'anchor_day' => $anchor, 'next_check' => pd_managed_now(),
		), array( 'id' => $site['id'] ) ) ) {
			return pd_error( 'Could not update the subscription. Please try again.', 503 );
		}
	}
	if ( false === $wpdb->update( pd_table( 'managed_cycles' ), array( 'verified_at' => pd_managed_now( $paid_at ) ), array( 'id' => $cycle['id'] ) ) ) {
		return pd_error( 'Could not finish recording the payment. Please try again.', 503 );
	}
	pd_managed_log( (int) $site['id'], 'payment_verified', $cycle['cycle_key'] . ' ' . $cycle['reference'] );
	return true;
}

function pd_managed_payment_event( string $reference ) {
	$cycle = pd_managed_find( 'managed_cycles', 'reference', $reference );
	$site = $cycle ? pd_get_row( 'managed_sites', (int) $cycle['site_id'] ) : null;
	if ( ! $site ) {
		return null;
	}
	return pd_managed_lock( $site['order_key'], static function () use ( $site, $cycle ) {
		return pd_managed_verify( pd_get_row( 'managed_sites', (int) $site['id'] ), pd_get_row( 'managed_cycles', (int) $cycle['id'] ) );
	} );
}

function pd_managed_webhook( WP_REST_Request $request ) {
	$raw = $request->get_body();
	if ( ! pd_managed_enabled() || strlen( $raw ) > 100000 || ! hash_equals( hash_hmac( 'sha512', $raw, PD_MANAGED_PAYSTACK_SECRET ), (string) $request->get_header( 'x-paystack-signature' ) ) ) {
		return pd_error( 'Invalid webhook signature.', 403 );
	}
	$data = json_decode( $raw, true );
	if ( 'charge.success' === ( $data['event'] ?? '' ) && preg_match( '/^pdw-[a-f0-9]{32}$/D', (string) ( $data['data']['reference'] ?? '' ) ) ) {
		$result = pd_managed_payment_event( $data['data']['reference'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( false === $result ) {
			return pd_error( 'Waiting for Paystack to confirm this payment.', 503 );
		}
	}
	return array( 'ok' => true );
}

/** The client site receives a different key from every other site. */
function pd_managed_gate_key( string $host ): string {
	return defined( 'PD_MANAGED_GATE_MASTER' ) && strlen( PD_MANAGED_GATE_MASTER ) >= 32 ? hash_hmac( 'sha256', $host, PD_MANAGED_GATE_MASTER ) : '';
}

function pd_managed_site_origin( string $url ): string {
	$parts = wp_parse_url( trim( $url ) );
	if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) ||
		array_intersect( array( 'user', 'pass', 'port', 'query', 'fragment' ), array_keys( $parts ) ) || ! in_array( $parts['path'] ?? '', array( '', '/' ), true ) ) {
		return '';
	}
	$host = strtolower( $parts['host'] );
	return preg_match( '/^[a-z0-9.-]+\.[a-z]{2,63}$/D', $host ) && ! filter_var( $host, FILTER_VALIDATE_IP ) ? 'https://' . $host : '';
}

/** Where each kind of client site listens for Project Desk's signed commands. The wire contract is the same everywhere. */
function pd_managed_platforms(): array {
	return array( 'wordpress' => 'WordPress', 'astro' => 'Astro or other website' );
}

function pd_managed_gate_endpoint( string $url, string $platform ): string {
	return 'astro' === $platform ? $url . '/_banks/state' : add_query_arg( 'rest_route', '/banks-managed/v1/state', $url . '/' );
}

function pd_managed_gate( string $url, string $state, string $platform = 'wordpress' ) {
	$result = pd_managed_gate_apply( $url, $state, $platform );
	$site = pd_managed_find( 'managed_sites', 'url', (string) $url );
	if ( $site ) {
		global $wpdb;
		$detail = is_wp_error( $result ) ? 'failed: ' . $result->get_error_message() : 'confirmed by public probe';
		$last = $wpdb->get_row( $wpdb->prepare( 'SELECT event, detail FROM ' . pd_table( 'managed_log' ) . ' WHERE site_id = %d ORDER BY id DESC LIMIT 1', $site['id'] ), ARRAY_A );
		if ( ! $last || 'site_' . $state !== $last['event'] || $detail !== $last['detail'] ) {
			pd_managed_log( (int) $site['id'], 'site_' . $state, $detail );
		}
	}
	return $result;
}

function pd_managed_gate_apply( string $url, string $state, string $platform = 'wordpress' ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	$key = pd_managed_gate_key( $host );
	if ( ! $key || $host === wp_parse_url( home_url(), PHP_URL_HOST ) || $host === wp_parse_url( pd_settings()['portal_url'], PHP_URL_HOST ) ) {
		return pd_error( 'Connect a separate client site and configure the website control key.', 409 );
	}
	$body = wp_json_encode( array( 'state' => $state, 'version' => (int) ( microtime( true ) * 1000000 ) ) );
	$response = wp_safe_remote_post( pd_managed_gate_endpoint( $url, $platform ), array(
		'timeout' => 8, 'redirection' => 0, 'body' => $body,
		'headers' => array( 'Content-Type' => 'application/json', 'X-Banks-Signature' => hash_hmac( 'sha256', $body, $key ) ),
	) );
	$ack = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || $state !== ( $ack['state'] ?? '' ) ) {
		return pd_error( 'The client website did not acknowledge the change. Check the connection or cache settings.', 503 );
	}
	$public = wp_safe_remote_get( $url . '/', array( 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 4096 ) );
	$status = (int) wp_remote_retrieve_response_code( $public );
	if ( $state !== wp_remote_retrieve_header( $public, 'x-banks-website' ) ||
		( 'paused' === $state ? 503 !== $status : ( $status < 200 || $status >= 300 ) ) ) {
		return pd_error( 'The public website did not confirm the change. Check routing or cache settings.', 503 );
	}
	return true;
}

function pd_managed_mark_live( int $project_id, string $raw_url, string $platform = 'wordpress' ) {
	global $wpdb;
	$site = pd_managed_find( 'managed_sites', 'project_id', (string) $project_id );
	$url = pd_managed_site_origin( $raw_url );
	if ( ! $site || ! $url || ! isset( pd_managed_platforms()[ $platform ] ) ) {
		return pd_error( 'Enter the HTTPS homepage of the client website.' );
	}
	return pd_managed_lock( $site['order_key'], static function () use ( $wpdb, $site, $project_id, $url, $platform ) {
		$site = pd_get_row( 'managed_sites', (int) $site['id'] );
		if ( $site['launched_at'] ) {
			return pd_error( 'This website already has a launch date.', 409 );
		}
		$approved = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . pd_table( 'phases' ) . " WHERE project_id = %d AND signoff = 1 AND status = 'completed' AND approved_at IS NOT NULL", $project_id ) );
		if ( ! $approved || ! pd_work_unlocked( $project_id ) ) {
			return pd_error( 'Confirm the first payment, signed agreement and client approval before launch.', 409 );
		}
		$attached = pd_managed_find( 'managed_sites', 'url', $url );
		if ( $attached && (int) $attached['id'] !== (int) $site['id'] ) {
			return pd_error( 'That website is already connected to another subscription.', 409 );
		}
		if ( false === $wpdb->update( pd_table( 'managed_sites' ), array( 'url' => $url, 'platform' => $platform ), array( 'id' => $site['id'] ) ) ) {
			return pd_error( 'Could not attach this website.', 409 );
		}
		$check = pd_managed_gate( $url, 'live', $platform );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$now = pd_managed_now();
		$anchor = pd_managed_local_day( $now );
		$months = max( 1, (int) $site['upfront_months'] );
		$paid = $now;
		for ( $i = 0; $i < $months; $i++ ) {
			$paid = pd_managed_next_month( $paid, $anchor );
		}
		if ( ! $wpdb->update( pd_table( 'managed_sites' ), array(
			'launched_at' => $now, 'anchor_day' => $anchor, 'paid_through' => $paid,
			'site_state' => 'live', 'last_error' => '', 'next_check' => $now,
		), array( 'id' => $site['id'] ) ) ) {
			return pd_error( 'The site responded but the launch date could not be saved. Retry the launch action.', 503 );
		}
		$launch_phase = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . pd_table( 'phases' ) . " WHERE project_id = %d AND stage = 'work' ORDER BY position DESC LIMIT 1", $project_id ) );
		if ( $launch_phase ) {
			pd_set_phase_status( (int) $launch_phase, 'completed', 'Live website verified. Monthly service started.', false );
		}
		pd_managed_notice( $site, $project_id, 'Your website is live', sprintf( 'Your first %s today. Your next payment is due on %s.', $months > 1 ? $months . ' months start' : 'month starts', wp_date( 'j F Y', strtotime( $paid . ' UTC' ), new DateTimeZone( 'Africa/Lagos' ) ) ), $url, 'Visit your website' );
		return array( 'ok' => true );
	} );
}

function pd_managed_set_deadline( int $project_id ): void {
	global $wpdb;
	$site = pd_managed_find( 'managed_sites', 'project_id', (string) $project_id );
	if ( ! $site ) {
		return;
	}
	$today = new DateTimeImmutable( 'today', new DateTimeZone( 'Africa/Lagos' ) );
	$due = $today->modify( '+' . (int) $site['target_days'] . ' weekdays' );
	$wpdb->query( $wpdb->prepare( 'UPDATE ' . pd_table( 'projects' ) . ' SET due_date = %s WHERE id = %d AND due_date IS NULL', $due->format( 'Y-m-d' ), $project_id ) );
}

/** Fatal errors and verification outages leave the current public state in place. */
function pd_managed_tick_site( array $site, int $now ) {
	global $wpdb;
	$project_id = (int) $site['project_id'];
	if ( ! $site['launched_at'] ) {
		$cycle = pd_managed_add_cycle( $site, 'initial', null );
		if ( ! $cycle || ! $cycle['checkout_url'] || $cycle['verified_at'] ) {
			return true;
		}
		return pd_managed_verify( $site, $cycle );
	}
	$due = strtotime( $site['paid_through'] . ' UTC' );
	if ( $now >= $due - 3 * DAY_IN_SECONDS ) {
		$cycle = pd_managed_add_cycle( $site, gmdate( 'YmdHis', $due ), $site['paid_through'] );
		if ( ! $cycle ) {
			return pd_error( 'Could not open the renewal invoice.', 503 );
		}
		$payment = pd_managed_invoice( $site, $cycle, $project_id );
		if ( is_wp_error( $payment ) ) {
			return $payment;
		}
		if ( $cycle['checkout_url'] && ! $cycle['verified_at'] ) {
			$verified = pd_managed_verify( $site, $cycle );
			if ( is_wp_error( $verified ) ) {
				return $verified;
			}
			if ( $verified ) {
				$site = pd_get_row( 'managed_sites', (int) $site['id'] );
				$due = strtotime( $site['paid_through'] . ' UTC' );
			}
		}
		if ( $cycle['due_at'] === $site['paid_through'] ) {
			$stage = $now < $due ? 1 : 2;
			if ( (int) $cycle['notice_stage'] < $stage ) {
				$link = add_query_arg( 'pay', $cycle['reference'], pd_managed_public_url() );
				pd_managed_notice( $site, $project_id, 1 === $stage ? 'Your website renewal is coming up' : 'Your website renewal is overdue',
					sprintf( 'Your website renewal is %s. To keep the site online, pay by %s (Lagos time).',
						pd_format_money( (int) $site['amount'], 'NGN' ),
						wp_date( 'j F, H:i', $due + pd_managed_grace_days() * DAY_IN_SECONDS, new DateTimeZone( 'Africa/Lagos' ) )
					), $link, 'Pay renewal' );
				$wpdb->update( pd_table( 'managed_cycles' ), array( 'notice_stage' => $stage ), array( 'id' => $cycle['id'] ) );
			}
		}
	}
	$wanted = $now >= $due + pd_managed_grace_days() * DAY_IN_SECONDS ? 'paused' : 'live';
	if ( 'paused' === $site['hold'] ) {
		$wanted = 'paused'; // A staff pause stays until staff resume the site, however billing stands.
	}
	if ( 'paused' === $wanted && 'paused' !== $site['site_state'] ) {
		// A payment the gateway still reports as in progress may complete; hold the pause and alert staff.
		$open = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . pd_table( 'managed_cycles' ) . ' WHERE site_id = %d AND cycle_key = %s', $site['id'], gmdate( 'YmdHis', $due ) ), ARRAY_A );
		if ( $open && ! $open['verified_at'] && pd_managed_gateway_open( $open['gateway_status'] ) &&
			$open['checked_at'] && strtotime( $open['checked_at'] . ' UTC' ) > time() - 2 * HOUR_IN_SECONDS ) {
			return pd_error( 'A renewal payment is still processing at Paystack. The pause is on hold.', 503 );
		}
	}
	if ( $site['site_state'] === $wanted && '' === $site['last_error'] ) {
		return true;
	}
	$changed = pd_managed_gate( $site['url'], $wanted, $site['platform'] );
	if ( is_wp_error( $changed ) ) {
		return $changed;
	}
	if ( false === $wpdb->update( pd_table( 'managed_sites' ), array( 'site_state' => $wanted ), array( 'id' => $site['id'] ) ) ) {
		return pd_error( 'The website responded but its status could not be saved.', 503 );
	}
	if ( $site['site_state'] !== $wanted ) {
		pd_managed_notice( $site, $project_id, 'paused' === $wanted ? 'Your website is paused' : 'Your website is back online',
			'paused' === $wanted ? 'Your renewal is still outstanding. Open Payments to restore the public website.' : 'We verified that the public site is available again.',
			'paused' === $wanted ? pd_app_link( 'payments' ) : $site['url'], 'paused' === $wanted ? 'Open Payments' : 'Visit your website' );
	}
	return true;
}

function pd_managed_tick( ?int $custom_now = null ): void {
	global $wpdb;
	if ( ! pd_managed_enabled() ) {
		return;
	}
	$now = $custom_now ?? time();
	$cycles = pd_table( 'managed_cycles' );
	$sites = $wpdb->get_results( $wpdb->prepare(
		'SELECT s.* FROM ' . pd_table( 'managed_sites' ) . " s WHERE s.next_check <= %s AND
			(s.launched_at IS NOT NULL OR (s.created_at > %s AND EXISTS (
				SELECT 1 FROM {$cycles} c WHERE c.site_id = s.id AND c.cycle_key = 'initial' AND c.verified_at IS NULL AND c.checkout_url != ''
			))) ORDER BY s.next_check, s.id LIMIT 20",
		pd_managed_now( $now ), pd_managed_now( $now - 7 * DAY_IN_SECONDS )
	), ARRAY_A );
	$started = time();
	foreach ( $sites as $queued ) {
		if ( time() - $started >= 40 ) {
			break;
		}
		pd_managed_lock( $queued['order_key'], static function () use ( $wpdb, $queued, $now ) {
			$site = pd_get_row( 'managed_sites', (int) $queued['id'] );
			if ( $site['next_check'] > pd_managed_now( $now ) ) {
				return;
			}
			$result = pd_managed_tick_site( $site, $now );
			$error = is_wp_error( $result ) ? $result->get_error_message() : '';
			$wpdb->update( pd_table( 'managed_sites' ), array(
				'next_check' => pd_managed_now( $now + ( $site['launched_at'] ? 60 : 900 ) ),
				'last_error' => $error,
			), array( 'id' => $site['id'] ) );
			if ( $error && $error !== $site['last_error'] && $site['project_id'] ) {
				$project = pd_get_row( 'projects', (int) $site['project_id'] );
				pd_notify( array( array(
					'audience' => 'staff', 'client_id' => (int) $project['client_id'], 'project_id' => (int) $project['id'],
					'title' => 'Managed website needs attention', 'body' => $error, 'channels' => array( 'email' ),
				) ) );
			}
		} );
	}
}

/** Seconds past the due time after which billing would pause the site on its own. */
function pd_managed_overdue( array $site, ?int $now = null ): bool {
	return $site['paid_through'] && ( $now ?? time() ) >= pd_managed_cutoff( $site['paid_through'] );
}

/** Staff pause or resume. A pause holds until staff resume; a resume hands control back to billing. */
function pd_managed_set_state( int $project_id, string $action, string $reason ) {
	global $wpdb;
	$site = pd_managed_find( 'managed_sites', 'project_id', (string) $project_id );
	$reason = pd_text( $reason, 160 );
	if ( ! $site || ! $site['launched_at'] || ! $site['url'] || ! in_array( $action, array( 'pause', 'resume' ), true ) ) {
		return pd_error( 'This website is not live yet.', 409 );
	}
	if ( strlen( $reason ) < 3 ) {
		return pd_error( 'Add a short reason so the team can see why.' );
	}
	return pd_managed_lock( $site['order_key'], static function () use ( $wpdb, $site, $action, $reason ) {
		$site = pd_get_row( 'managed_sites', (int) $site['id'] );
		$state = 'pause' === $action ? 'paused' : 'live';
		$changed = pd_managed_gate( $site['url'], $state, $site['platform'] );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$user = wp_get_current_user();
		if ( false === $wpdb->update( pd_table( 'managed_sites' ), array(
			'site_state' => $state, 'hold' => 'pause' === $action ? 'paused' : '', 'last_error' => '', 'next_check' => pd_managed_now(),
		), array( 'id' => $site['id'] ) ) ) {
			return pd_error( 'The website changed but the status could not be saved. Check it again.', 503 );
		}
		pd_managed_log( (int) $site['id'], 'pause' === $action ? 'staff_pause' : 'staff_resume', ( $user->display_name ?: 'Staff' ) . ': ' . $reason );
		$fresh = pd_get_row( 'managed_sites', (int) $site['id'] );
		return array( 'ok' => true, 'willPauseAgain' => 'live' === $state && pd_managed_overdue( $fresh ) ) + array( 'website' => pd_managed_map( $fresh, true ) );
	} );
}

/** Every managed subscription for the staff Websites page. */
function pd_managed_list(): array {
	global $wpdb;
	$sites = $wpdb->get_results(
		'SELECT s.*, p.name AS project_name, c.company AS client_company FROM ' . pd_table( 'managed_sites' ) . ' s
			LEFT JOIN ' . pd_table( 'projects' ) . ' p ON p.id = s.project_id
			LEFT JOIN ' . pd_table( 'clients' ) . ' c ON c.id = p.client_id
			WHERE s.project_id IS NOT NULL ORDER BY s.id DESC LIMIT 200',
		ARRAY_A
	) ?: array();
	return array_map( static fn( $s ) => array(
		'projectId' => (int) $s['project_id'], 'client' => (string) $s['client_company'], 'name' => (string) $s['project_name'],
		'launched' => (bool) $s['launched_at'], 'overdue' => pd_managed_overdue( $s ),
	) + pd_managed_map( $s, true ), $sites );
}

function pd_managed_recent_log( int $site_id ): array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT event, detail, created_at FROM ' . pd_table( 'managed_log' ) . ' WHERE site_id = %d ORDER BY id DESC LIMIT 15', $site_id ), ARRAY_A ) ?: array();
	return array_map( static fn( $r ) => array( 'event' => $r['event'], 'detail' => $r['detail'], 'at' => pd_iso( $r['created_at'] ) ), $rows );
}

function pd_managed_map( ?array $site, bool $staff ): ?array {
	if ( ! $site ) {
		return null;
	}
	return array(
		'plan' => $site['label'], 'state' => $site['site_state'], 'url' => $site['url'],
		'launchedAt' => pd_iso( $site['launched_at'] ), 'paidThrough' => pd_iso( $site['paid_through'] ),
		'error' => $staff ? (string) $site['last_error'] : '',
		'hold' => $staff ? (string) $site['hold'] : '',
		'platform' => $staff ? (string) $site['platform'] : '',
		'log' => $staff ? pd_managed_recent_log( (int) $site['id'] ) : array(),
	);
}

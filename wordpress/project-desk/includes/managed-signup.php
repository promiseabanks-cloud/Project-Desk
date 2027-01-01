<?php
/**
 * Public checkout and return page on the Banks Solutions WordPress site.
 *
 * @package Project_Desk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pd_managed_public_url(): string {
	return home_url( '/managed-websites/' );
}

function pd_managed_post_value( string $name ): string {
	return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : '';
}

function pd_managed_query_ref( string $name ): string {
	$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? wp_unslash( $_GET[ $name ] ) : '';
	return preg_match( '/^pdw-[a-f0-9]{32}$/D', $value ) ? $value : '';
}

function pd_managed_public_page(): void {
	$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( untrailingslashit( (string) $path ) !== untrailingslashit( (string) wp_parse_url( pd_managed_public_url(), PHP_URL_PATH ) ) || ! pd_managed_enabled() ) {
		return;
	}
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	$status = null;
	$input = array();
	$confirm = pd_managed_query_ref( 'confirm' );
	$pay = pd_managed_query_ref( 'pay' );
	$payment = $pay ? pd_managed_find( 'managed_cycles', 'reference', $pay ) : null;
	$site = $payment ? pd_get_row( 'managed_sites', (int) $payment['site_id'] ) : null;
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$nonce = pd_managed_post_value( 'pd_nonce' );
		if ( ! wp_verify_nonce( $nonce, 'pd_managed:' . ( $pay ?: 'signup' ) ) || ! pd_rate_limit( 'managed_signup:' . pd_client_ip(), 12, HOUR_IN_SECONDS ) ) {
			$status = pd_error( 'Please refresh the page and try again.', 429 );
		} elseif ( $pay && $site ) {
			$status = pd_managed_lock( $site['order_key'], static function () use ( $site, $payment ) {
				return pd_managed_checkout( $site, pd_get_row( 'managed_cycles', (int) $payment['id'] ) );
			} );
		} elseif ( ! $pay && '' === pd_managed_post_value( 'company_website_check' ) ) {
			foreach ( array( 'plan', 'order', 'company', 'contact', 'email', 'brief', 'terms' ) as $field ) {
				$input[ $field ] = pd_managed_post_value( $field );
			}
			$status = pd_managed_signup( $input );
		}
		if ( is_string( $status ) ) {
			// The checkout URL comes from the server-side Paystack call and its host is verified.
			wp_redirect( $status, 303, 'Project Desk' );
			exit;
		}
	}
	if ( $confirm && 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		$status = pd_managed_payment_event( $confirm );
	}
	status_header( 200 );
	// The theme may present the plans and signup itself; receipts and renewals stay here.
	$view = $confirm || $pay ? '' : locate_template( 'page-managed-websites.php' );
	if ( $view ) {
		load_template( $view, true, array( 'input' => $input, 'error' => is_wp_error( $status ) ? $status->get_error_message() : '' ) );
		exit;
	}
	header( 'X-Robots-Tag: noindex' );
	add_filter( 'pre_get_document_title', static fn() => 'Managed Websites · ' . get_bloginfo( 'name' ) );
	get_header();
	?>
	<section class="b-wrap pd-managed-page" aria-label="Managed websites">
		<?php if ( $confirm ) : ?>
			<div class="pd-managed-focus">
				<h1><?php echo true === $status ? 'Payment confirmed' : 'Checking your payment'; ?></h1>
				<?php if ( true === $status ) : ?>
					<p>Open Project Desk to see your receipt and next step. If this is your first project, check your email for your invitation.</p>
					<a class="b-btn b-btn--signal" href="<?php echo esc_url( pd_settings()['portal_url'] ); ?>">Open Project Desk</a>
				<?php else : ?>
					<p role="status"><?php echo esc_html( is_wp_error( $status ) && 409 === ( $status->get_error_data()['status'] ?? null ) ? $status->get_error_message() : 'If you just paid, give the confirmation a moment and check again. You only need to pay once.' ); ?></p>
					<a class="b-btn b-btn--signal" href="<?php echo esc_url( add_query_arg( 'confirm', $confirm, pd_managed_public_url() ) ); ?>">Check again</a>
				<?php endif; ?>
			</div>
		<?php elseif ( $pay ) : ?>
			<div class="pd-managed-focus">
				<h1>Website renewal</h1>
				<?php if ( is_wp_error( $status ) ) : ?>
					<p role="alert"><?php echo esc_html( $status->get_error_message() ); ?></p>
				<?php endif; ?>
				<?php if ( $site && $payment['verified_at'] ) : ?>
					<p>This payment has been confirmed.</p>
					<a class="b-btn b-btn--signal" href="<?php echo esc_url( pd_app_link( 'payments' ) ); ?>">Open Payments</a>
				<?php elseif ( $site && 'initial' !== $payment['cycle_key'] ) : ?>
					<p><?php echo esc_html( $site['label'] . ' · ' . pd_format_money( (int) $site['amount'], 'NGN' ) ); ?></p>
					<form method="post">
						<?php wp_nonce_field( 'pd_managed:' . $pay, 'pd_nonce', false ); ?>
						<button class="b-btn b-btn--signal" type="submit">Continue to Paystack</button>
					</form>
				<?php else : ?>
					<p>Open Payments in Project Desk for the latest invoice.</p>
				<?php endif; ?>
			</div>
		<?php else : ?>
			<header class="pd-managed-focus">
				<p class="b-eyebrow">Banks Solutions · Managed websites</p>
				<h1>Your business website, built and looked after.</h1>
				<p>Choose a plan and tell us about your business. We build and maintain your site, and the two months you pay for first start when it goes live.</p>
			</header>
			<?php if ( is_wp_error( $status ) ) : ?>
				<p class="pd-managed-error" role="alert"><?php echo esc_html( $status->get_error_message() ); ?></p>
			<?php endif; ?>
			<form class="pd-managed-form" method="post">
				<?php wp_nonce_field( 'pd_managed:signup', 'pd_nonce', false ); ?>
				<input type="hidden" name="order" value="<?php echo esc_attr( $input['order'] ?? pd_managed_ref() ); ?>">
				<div hidden><input name="company_website_check" type="text" tabindex="-1" autocomplete="off"></div>
				<fieldset>
					<legend>Choose your plan</legend>
					<div class="pd-managed-plans">
						<?php foreach ( pd_managed_plans() as $key => $plan ) : ?>
							<label class="pd-managed-plan">
								<input type="radio" name="plan" value="<?php echo esc_attr( $key ); ?>" <?php checked( $input['plan'] ?? 'launch', $key ); ?> required>
								<strong><?php echo esc_html( $plan[0] ); ?></strong>
								<span class="pd-managed-price"><?php echo esc_html( pd_format_money( $plan[1], 'NGN' ) ); ?> <small>/ month</small></span>
								<span><?php echo esc_html( sprintf( 'First payment: %s for %d months', pd_format_money( $plan[1] * pd_managed_upfront_months(), 'NGN' ), pd_managed_upfront_months() ) ); ?></span>
								<span><?php echo esc_html( $plan[3] ); ?></span>
								<span><?php echo esc_html( 'Launch target: ' . $plan[2] . ' business days' ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</fieldset>
				<fieldset class="pd-managed-focus">
					<legend>Tell us about your business</legend>
					<label>Business name<input name="company" maxlength="160" autocomplete="organization" required value="<?php echo esc_attr( $input['company'] ?? '' ); ?>"></label>
					<label>Your name<input name="contact" maxlength="160" autocomplete="name" required value="<?php echo esc_attr( $input['contact'] ?? '' ); ?>"></label>
					<label>Work email<input type="email" name="email" maxlength="190" autocomplete="email" required value="<?php echo esc_attr( $input['email'] ?? '' ); ?>"></label>
					<label>Website brief<textarea name="brief" rows="5" minlength="20" maxlength="2000" required placeholder="Describe your services, customers and location. Include the best way for visitors to contact you."><?php echo esc_textarea( $input['brief'] ?? '' ); ?></textarea></label>
					<p>Hosting, maintenance and an eligible .com.ng domain are included. A .com, .org or other domain is paid for separately. The launch target starts once your payment, signed agreement and complete brief are in.</p>
					<label class="pd-managed-accept"><input type="checkbox" name="terms" value="yes" required <?php checked( $input['terms'] ?? '', 'yes' ); ?>> <span>I agree to pay the first <?php echo (int) pd_managed_upfront_months(); ?> months now, then month by month. An unpaid renewal may pause the public site after <?php echo (int) pd_managed_grace_days(); ?> calendar days.</span></label>
					<button class="b-btn b-btn--signal" type="submit">Pay first <?php echo (int) pd_managed_upfront_months(); ?> months with Paystack</button>
					<p>After payment, we email your Project Desk access so you can sign the agreement and follow your build.</p>
				</fieldset>
			</form>
		<?php endif; ?>
	</section>
	<?php
	get_footer();
	exit;
}

function pd_managed_page_styles(): void {
	$path = wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
	if ( untrailingslashit( (string) $path ) === untrailingslashit( (string) wp_parse_url( pd_managed_public_url(), PHP_URL_PATH ) ) ) {
		wp_enqueue_style( 'pd-managed-websites', plugins_url( 'assets/managed-websites.css', PD_FILE ), array(), PD_VERSION );
	}
}

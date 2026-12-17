<?php
/**
 * Plugin Name: Joyful Peptides – First Order Bar
 * Description: "40% off your first order" promo for new researchers: a large promo block under the header on the homepage, and a bold strip directly under the research-use-only banner on every other page, logged out and logged in, desktop and phone. Logged out, it opens the Welcome Offer popup (or My Account signup). Signed-in researchers with no paid order get 40% off applied to their cart automatically (no code); it stacks with other non-exclusive coupons, and never doubles with a welcome code. Hidden, and the discount refused, for anyone whose account, email, shipping address or phone already has a paid order (processing or completed). Works alongside Members Only Catalog and Welcome Offer. Deactivate to remove the promo and the automatic discount; nothing is deleted.
 * Version: 1.1.0
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const JPFOB_PERCENT   = 40;
const JPFOB_AUTO_CODE = 'first-order-40'; // virtual coupon, never stored as a post
const JPFOB_COOKIE    = 'jp_fob_customer';

/* -------------------------------------------------------------------------
 * Who is a returning customer
 * ---------------------------------------------------------------------- */

/** True when this user ID or email has at least one paid (processing/completed) order. */
function jpfob_has_paid_order( $user_id = 0, $email = '' ) {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return false;
	}
	$statuses = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' );
	$base     = array(
		'status' => $statuses,
		'limit'  => 1,
		'return' => 'ids',
		'type'   => 'shop_order',
	);
	if ( $user_id && wc_get_orders( $base + array( 'customer_id' => (int) $user_id ) ) ) {
		return true;
	}
	$email = strtolower( trim( (string) $email ) );
	if ( $email && is_email( $email ) && wc_get_orders( $base + array( 'billing_email' => $email ) ) ) {
		return true;
	}
	return false;
}

/** Remember on this browser that the visitor is a returning customer (page cache can't know). */
function jpfob_mark_customer() {
	if ( headers_sent() ) {
		return;
	}
	setcookie( JPFOB_COOKIE, '1', array(
		'expires'  => time() + YEAR_IN_SECONDS,
		'path'     => COOKIEPATH ? COOKIEPATH : '/',
		'domain'   => COOKIE_DOMAIN,
		'secure'   => is_ssl(),
		'httponly' => false, // read by the bar's inline script
		'samesite' => 'Lax',
	) );
	$_COOKIE[ JPFOB_COOKIE ] = '1';
}

add_action( 'wp_login', function ( $login, $user ) {
	if ( $user instanceof WP_User && jpfob_has_paid_order( $user->ID, $user->user_email ) ) {
		jpfob_mark_customer();
	}
}, 10, 2 );

/* The buyer's own browser lands on the thank-you page after paying. */
add_action( 'woocommerce_thankyou', function ( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( $order && $order->is_paid() ) {
		jpfob_mark_customer();
	}
} );

/* -------------------------------------------------------------------------
 * Should the bar render on this request
 * ---------------------------------------------------------------------- */

/** Admin-only preview: ?fob_preview=new (signed-in, no paid order) or ?fob_preview=paid (hidden). */
function jpfob_preview() {
	if ( empty( $_GET['fob_preview'] ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return '';
	}
	$p = sanitize_key( wp_unslash( $_GET['fob_preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	return in_array( $p, array( 'new', 'paid' ), true ) ? $p : '';
}

function jpfob_should_render() {
	static $answer = null;
	if ( null !== $answer ) {
		return $answer;
	}
	if ( is_admin() || wp_doing_ajax() || is_feed() ) {
		return $answer = false;
	}
	$preview = jpfob_preview();
	if ( 'paid' === $preview ) {
		return $answer = false;
	}
	if ( 'new' === $preview ) {
		return $answer = true;
	}
	if ( is_user_logged_in() ) {
		$u = wp_get_current_user();
		if ( jpfob_has_paid_order( $u->ID, $u->user_email ) || jpfob_address_has_paid_order() ) {
			jpfob_mark_customer();
			return $answer = false;
		}
	}
	return $answer = true;
}

/* -------------------------------------------------------------------------
 * Same shipping address or phone as an earlier paid order
 * (stops "new email, new 40%"). Postcode-scoped, so it stays cheap.
 * ---------------------------------------------------------------------- */

function jpfob_norm( $s ) {
	return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $s ) );
}

function jpfob_phone10( $s ) {
	$d = preg_replace( '/\D/', '', (string) $s );
	return strlen( $d ) >= 10 ? substr( $d, -10 ) : '';
}

function jpfob_address_has_paid_order() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	if ( ! function_exists( 'WC' ) || ! WC()->customer || ! function_exists( 'wc_get_orders' ) ) {
		return $cache = false;
	}
	$c     = WC()->customer;
	$addr  = jpfob_norm( $c->get_shipping_address_1() ? $c->get_shipping_address_1() : $c->get_billing_address_1() );
	$pc    = trim( (string) ( $c->get_shipping_postcode() ? $c->get_shipping_postcode() : $c->get_billing_postcode() ) );
	$phone = jpfob_phone10( $c->get_billing_phone() ? $c->get_billing_phone() : $c->get_shipping_phone() );
	$base  = array(
		'status' => function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : array( 'processing', 'completed' ),
		'limit'  => 50,
		'type'   => 'shop_order',
	);
	if ( $pc && ( $addr || $phone ) ) {
		foreach ( array( 'shipping_postcode', 'billing_postcode' ) as $key ) {
			foreach ( wc_get_orders( $base + array( $key => $pc ) ) as $o ) {
				if ( $addr && ( jpfob_norm( $o->get_shipping_address_1() ) === $addr || jpfob_norm( $o->get_billing_address_1() ) === $addr ) ) {
					return $cache = true;
				}
				if ( $phone && jpfob_phone10( $o->get_billing_phone() ) === $phone ) {
					return $cache = true;
				}
			}
		}
	}
	if ( $phone && $c->get_billing_phone() && wc_get_orders( $base + array( 'billing_phone' => $c->get_billing_phone(), 'limit' => 1, 'return' => 'ids' ) ) ) {
		return $cache = true;
	}
	return $cache = false;
}

/* -------------------------------------------------------------------------
 * Markup
 * ---------------------------------------------------------------------- */

function jpfob_signup_url() {
	$url = function_exists( 'jpmo_account_url' ) ? jpmo_account_url() : wc_get_page_permalink( 'myaccount' );
	return $url . '#customer_login';
}

/** CTA text + URL for the current visitor. */
function jpfob_cta() {
	if ( is_user_logged_in() ) {
		return array( 'Shop the catalog', wc_get_page_permalink( 'shop' ), 'shop' );
	}
	return array( 'Create free account', jpfob_signup_url(), 'popup' );
}

/** Inline guard: logged-out returning customers on cached pages lose the promo before paint. */
function jpfob_guard_js( $id ) {
	if ( is_user_logged_in() ) {
		return '';
	}
	return '<script>(function(){if(document.cookie.split("; ").some(function(c){return c.indexOf(' . wp_json_encode( JPFOB_COOKIE . '=' ) . ')===0;})){var b=document.getElementById(' . wp_json_encode( $id ) . ');if(b){b.parentNode.removeChild(b);}}})();</script>';
}

function jpfob_strip_html() {
	list( $label, $url, $mode ) = jpfob_cta();
	$sub = is_user_logged_in() ? 'Your first-order discount is applied automatically at checkout.' : 'New researchers &middot; your first research order &middot; no code needed';
	ob_start();
	?>
<div class="jp-fob" id="jp-fob" data-mode="<?php echo esc_attr( $mode ); ?>">
	<?php echo jpfob_guard_js( 'jp-fob' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<div class="jp-fob-inner">
		<p class="jp-fob-copy"><span class="jp-fob-big"><?php echo (int) JPFOB_PERCENT; ?>% off</span> <span class="jp-fob-line">your first order</span><span class="jp-fob-sub"><?php echo wp_kses_post( $sub ); ?></span></p>
		<a class="jp-fob-btn jp-fob-go" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?> <span aria-hidden="true">&rarr;</span></a>
	</div>
</div>
	<?php
	return trim( ob_get_clean() );
}

function jpfob_hero_html() {
	list( $label, $url, $mode ) = jpfob_cta();
	$how = is_user_logged_in()
		? 'Already in your account: add products and <strong>' . (int) JPFOB_PERCENT . '% comes off automatically</strong> at checkout. No code needed.'
		: 'Create a free researcher account and <strong>' . (int) JPFOB_PERCENT . '% comes off your first order automatically</strong> at checkout. No code needed.';
	ob_start();
	?>
<div class="jp-fob-hero" id="jp-fob-hero" data-mode="<?php echo esc_attr( $mode ); ?>" role="region" aria-label="First order offer">
	<?php echo jpfob_guard_js( 'jp-fob-hero' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<div class="jp-fob-hero-left">
		<p class="jp-fob-kicker">Joyful Peptides <span aria-hidden="true">&#10022;</span> First order</p>
		<h2 class="jp-fob-hero-title">New researcher?<br><em><?php echo (int) JPFOB_PERCENT; ?>% off</em> your first order.</h2>
		<p class="jp-fob-hero-ruo">For in vitro research use only. Not for human or veterinary use.</p>
	</div>
	<div class="jp-fob-hero-panel">
		<p class="jp-fob-hero-num"><?php echo (int) JPFOB_PERCENT; ?>%<span>OFF</span></p>
		<p class="jp-fob-hero-how"><?php echo wp_kses_post( $how ); ?></p>
		<a class="jp-fob-btn jp-fob-go jp-fob-hero-btn" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?> <span aria-hidden="true">&rarr;</span></a>
		<p class="jp-fob-fine">One first order per researcher, email and shipping address.</p>
	</div>
</div>
	<?php
	return trim( ob_get_clean() );
}

/* Homepage: big promo block at the top of <main>. Everywhere else: the strip under the RUO banner. */
add_filter( 'render_block', function ( $html, $block ) {
	static $done = false;
	if ( $done || ! is_string( $html ) || empty( $block['blockName'] ) ) {
		return $html;
	}
	if ( is_front_page() ) {
		if ( 'core/group' === $block['blockName'] && false !== strpos( $html, 'jp-hero' ) && preg_match( '#^\s*<section[^>]*class="[^"]*\bjp-hero\b#', $html ) ) {
			if ( ! jpfob_should_render() ) {
				return $html;
			}
			$done = true;
			return jpfob_hero_html() . $html;
		}
		return $html;
	}
	if ( 'core/html' !== $block['blockName'] ) {
		return $html;
	}
	if ( false !== strpos( $html, 'class="jp-topbar"' ) ) {
		if ( ! jpfob_should_render() ) {
			return $html;
		}
		$done = true;
		return $html . jpfob_strip_html();
	}
	if ( false !== strpos( $html, 'class="jp-lp-ruo"' ) ) {
		if ( ! jpfob_should_render() ) {
			return $html;
		}
		$done = true;
		return preg_replace( '#(<p class="jp-lp-ruo"[^>]*>.*?</p>)#s', '$1' . jpfob_strip_html(), $html, 1 );
	}
	return $html;
}, 40, 2 );

/* -------------------------------------------------------------------------
 * Styles + behavior
 * ---------------------------------------------------------------------- */

add_action( 'wp_head', function () {
	if ( ! jpfob_should_render() ) {
		return;
	}
	?>
<style id="jp-fob-css">
/* Strip (every page but home) */
.jp-fob{position:relative;z-index:49;color:#fff;font-family:var(--jp-sans,Inter,sans-serif);background:#12181F;background:linear-gradient(110deg,#0b1015 0%,#12181F 52%,#05474E 52.05%,#076069 100%);overflow:hidden}
.jp-fob-inner{display:flex;align-items:center;justify-content:center;gap:.75rem 2rem;flex-wrap:wrap;min-height:68px;box-sizing:border-box;padding:.7rem 1.5rem;max-width:1200px;margin:0 auto}
.jp-fob-copy{margin:0;display:flex;align-items:baseline;flex-wrap:wrap;gap:.1rem .55rem;line-height:1.15}
.jp-fob-big{font-family:var(--jp-serif,Georgia,serif);font-size:1.9rem;font-weight:700;font-style:italic;color:#80DEEA;letter-spacing:-.01em}
.jp-fob-line{font-size:1.15rem;font-weight:700}
.jp-fob-sub{flex-basis:100%;font-family:var(--jp-mono,monospace);font-size:.68rem;letter-spacing:.12em;text-transform:uppercase;color:rgba(255,255,255,.72)}
.jp-fob-btn{display:inline-flex;align-items:center;gap:.5rem;min-height:44px;box-sizing:border-box;padding:.6rem 1.25rem;border-radius:10px;background:#80DEEA;color:#12181F;font-weight:800;font-size:.95rem;letter-spacing:.02em;text-decoration:none;white-space:nowrap;box-shadow:0 6px 18px rgba(0,0,0,.25);transition:transform .14s ease,background .14s ease}
.jp-fob-btn:hover{background:#B2ECF3;transform:translateY(-1px)}
.jp-fob-btn:focus-visible{outline:3px solid #fff;outline-offset:2px}
.jp-lp-ruo + .jp-fob{margin:0 0 1rem}
@media (max-width:781px){
 .jp-fob{background:linear-gradient(160deg,#0b1015 0%,#12181F 60%,#05474E 100%)}
 .jp-fob-inner{gap:.55rem;padding:.65rem 1rem;text-align:center;justify-content:center}
 .jp-fob-copy{justify-content:center}
 .jp-fob-big{font-size:1.6rem}.jp-fob-line{font-size:1.02rem}
 .jp-fob-sub{font-size:.62rem}
 .jp-fob-btn{width:100%;justify-content:center;max-width:360px}
}
/* Homepage hero block */
.jp-fob-hero{position:relative;display:grid;grid-template-columns:1.1fr 1fr;min-height:380px;background:#0b1015;color:#fff;font-family:var(--jp-sans,Inter,sans-serif);overflow:hidden}
.jp-fob-hero-left{display:flex;flex-direction:column;justify-content:center;padding:3rem clamp(1.25rem,5vw,4.5rem);position:relative;z-index:1}
.jp-fob-kicker{margin:0 0 1rem;font-family:var(--jp-mono,monospace);font-size:.8rem;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:#fff}
.jp-fob-kicker span{color:#80DEEA;margin:0 .4rem}
.jp-fob-hero-title{margin:0;font-family:var(--jp-serif,Georgia,serif);font-size:clamp(2.4rem,5.2vw,4.4rem);line-height:1.02;font-weight:700;letter-spacing:-.02em;color:#fff}
.jp-fob-hero-title em{color:#80DEEA}
.jp-fob-hero-ruo{margin:1.4rem 0 0;font-family:var(--jp-mono,monospace);font-size:.72rem;letter-spacing:.1em;text-transform:uppercase;color:rgba(255,255,255,.6)}
.jp-fob-hero-panel{position:relative;display:flex;flex-direction:column;justify-content:center;align-items:flex-start;padding:2.5rem clamp(1.25rem,4vw,3.5rem) 2.5rem clamp(4rem,9vw,7.5rem);background:#076069;background:linear-gradient(135deg,#0a7f8b 0%,#076069 55%,#05474E 100%);clip-path:polygon(14% 0,100% 0,100% 100%,0 100%)}
.jp-fob-hero-panel::after{content:"";position:absolute;inset:0;background:repeating-linear-gradient(135deg,rgba(255,255,255,.05) 0 2px,transparent 2px 14px);pointer-events:none}
.jp-fob-hero-num{margin:0;font-family:var(--jp-serif,Georgia,serif);font-size:clamp(5rem,11vw,9rem);font-weight:800;font-style:italic;line-height:.85;letter-spacing:-.04em;color:#fff;position:relative;z-index:1}
.jp-fob-hero-num span{display:block;margin-top:.5rem;font-family:var(--jp-sans,Inter,sans-serif);font-style:italic;font-weight:900;font-size:.3em;letter-spacing:.02em;color:#80DEEA}
.jp-fob-hero-how{margin:1.25rem 0 1.4rem;max-width:34ch;font-size:1.02rem;line-height:1.45;color:#fff;position:relative;z-index:1}
.jp-fob-hero-how strong{color:#B2ECF3}
.jp-fob-hero-btn{position:relative;z-index:1;font-size:1.02rem;padding:.8rem 1.5rem;border-radius:4px;background:#12181F;color:#fff;text-transform:uppercase;letter-spacing:.08em}
.jp-fob-hero-btn:hover{background:#000}
.jp-fob-fine{margin:.9rem 0 0;font-size:.74rem;color:rgba(255,255,255,.75);position:relative;z-index:1}
@media (max-width:900px){
 .jp-fob-hero{grid-template-columns:1fr;min-height:0}
 .jp-fob-hero-left{padding:2rem 1.25rem 1.5rem;text-align:left}
 .jp-fob-hero-title{font-size:clamp(2.1rem,9vw,2.8rem)}
 .jp-fob-hero-ruo{margin-top:1rem}
 .jp-fob-hero-panel{clip-path:polygon(0 18px,100% 0,100% 100%,0 100%);padding:2.25rem 1.25rem 1.75rem;align-items:stretch}
 .jp-fob-hero-num{font-size:5.2rem}
 .jp-fob-hero-btn{justify-content:center}
}
</style>
	<?php
} );

add_action( 'wp_footer', function () {
	if ( ! jpfob_should_render() || is_user_logged_in() ) {
		return;
	}
	?>
<script>
(function(){
	/* Logged out: open the Welcome Offer popup; the link falls back to My Account signup. */
	document.querySelectorAll('.jp-fob-go').forEach(function(a){
		a.addEventListener('click',function(e){
			if(typeof window.jpwoOpen==='function' && document.getElementById('jpwo')){ e.preventDefault(); window.jpwoOpen(true); }
		});
	});
})();
</script>
	<?php
}, 40 );

/* -------------------------------------------------------------------------
 * The automatic 40% (virtual coupon "first-order-40")
 * ---------------------------------------------------------------------- */

add_filter( 'woocommerce_get_shop_coupon_data', function ( $data, $code ) {
	if ( wc_format_coupon_code( $code ) !== JPFOB_AUTO_CODE ) {
		return $data;
	}
	return array(
		'discount_type'  => 'percent',
		'amount'         => JPFOB_PERCENT,
		'individual_use' => false, // stacks with other non-exclusive coupons
		'description'    => 'Automatic first-order discount (First Order Bar)',
	);
}, 10, 2 );

function jpfob_is_welcome_code( $code ) {
	return (bool) preg_match( '/^welcome\d+-/i', (string) $code );
}

function jpfob_is_first_order_code( $code ) {
	return jpfob_is_welcome_code( $code ) || wc_format_coupon_code( $code ) === JPFOB_AUTO_CODE;
}

/** Signed-in account / email, cart billing email, or shipping address/phone already has a paid order. */
function jpfob_buyer_has_paid_order( $billing_email = '' ) {
	$uid   = get_current_user_id();
	$email = $uid ? wp_get_current_user()->user_email : '';
	if ( jpfob_has_paid_order( $uid, $email ) ) {
		return true;
	}
	if ( ! $billing_email && function_exists( 'WC' ) && WC()->customer ) {
		$billing_email = WC()->customer->get_billing_email();
	}
	if ( $billing_email && strtolower( $billing_email ) !== strtolower( $email ) && jpfob_has_paid_order( 0, $billing_email ) ) {
		return true;
	}
	return jpfob_address_has_paid_order();
}

/** Apply the automatic 40% when this cart qualifies. */
function jpfob_maybe_auto_apply() {
	static $running = false;
	if ( $running || is_admin() && ! wp_doing_ajax() || ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
		return;
	}
	$cart = WC()->cart;
	if ( $cart->is_empty() || $cart->has_discount( JPFOB_AUTO_CODE ) || WC()->session->get( 'jpfob_optout' ) ) {
		return;
	}
	foreach ( $cart->get_applied_coupons() as $code ) {
		if ( jpfob_is_welcome_code( $code ) ) {
			return; // their welcome code already is the first-order 40%
		}
		$c = new WC_Coupon( $code );
		if ( $c->get_individual_use() ) {
			return; // an exclusive coupon is in the cart; WooCommerce would refuse ours
		}
	}
	if ( jpfob_buyer_has_paid_order() ) {
		return;
	}
	$running = true;
	$cart->apply_coupon( JPFOB_AUTO_CODE );
	$running = false;
}
add_action( 'woocommerce_cart_loaded_from_session', 'jpfob_maybe_auto_apply', 20 );
add_action( 'woocommerce_add_to_cart', 'jpfob_maybe_auto_apply', 20 );
add_action( 'woocommerce_store_api_cart_update_customer_from_request', 'jpfob_maybe_auto_apply', 20 );

/* If they take it off themselves, leave it off for this cart session. */
add_action( 'woocommerce_removed_coupon', function ( $code ) {
	if ( wc_format_coupon_code( $code ) === JPFOB_AUTO_CODE && function_exists( 'WC' ) && WC()->session ) {
		WC()->session->set( 'jpfob_optout', 1 );
	}
} );

add_filter( 'woocommerce_coupon_message', function ( $msg, $msg_code, $coupon ) {
	if ( $coupon instanceof WC_Coupon && $coupon->get_code() === JPFOB_AUTO_CODE && WC_Coupon::WC_COUPON_SUCCESS === $msg_code ) {
		return sprintf( 'Welcome, researcher: %d%% off your first order has been applied.', JPFOB_PERCENT );
	}
	return $msg;
}, 10, 3 );

add_filter( 'woocommerce_cart_totals_coupon_label', function ( $label, $coupon ) {
	if ( $coupon instanceof WC_Coupon && $coupon->get_code() === JPFOB_AUTO_CODE ) {
		return sprintf( 'First-order discount (%d%%)', JPFOB_PERCENT );
	}
	return $label;
}, 10, 2 );

/* -------------------------------------------------------------------------
 * Enforcement: first-order discounts (auto or WELCOME codes)
 * ---------------------------------------------------------------------- */

const JPFOB_FIRST_ONLY_MSG = 'The 40% discount is for a first order only, and this account, email, shipping address or phone already has one.';

add_filter( 'woocommerce_coupon_is_valid', function ( $valid, $coupon ) {
	if ( ! $valid || ! ( $coupon instanceof WC_Coupon ) || ! jpfob_is_first_order_code( $coupon->get_code() ) ) {
		return $valid;
	}
	if ( $coupon->get_code() === JPFOB_AUTO_CODE ) {
		if ( ! is_user_logged_in() ) {
			throw new Exception( 'Sign in to your researcher account to use the first-order discount.', 100 );
		}
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_applied_coupons() as $other ) {
				if ( jpfob_is_welcome_code( $other ) ) {
					throw new Exception( 'Your welcome code already gives you 40% off this first order.', 100 );
				}
			}
		}
	}
	if ( jpfob_buyer_has_paid_order() ) {
		throw new Exception( esc_html( JPFOB_FIRST_ONLY_MSG ), 100 );
	}
	return $valid;
}, 20, 2 );

/* Classic checkout: the billing email and address are final here - check again. */
add_action( 'woocommerce_after_checkout_validation', function ( $data, $errors ) {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	$billing = isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '';
	foreach ( WC()->cart->get_applied_coupons() as $code ) {
		if ( jpfob_is_first_order_code( $code ) && jpfob_buyer_has_paid_order( $billing ) ) {
			WC()->cart->remove_coupon( $code );
			$errors->add( 'jpfob_first_order', JPFOB_FIRST_ONLY_MSG . ' Your total has been updated.' );
			break;
		}
	}
}, 20, 2 );

<?php
/**
 * Plugin Name: Joyful Peptides – First Order Bar
 * Description: A slim "New researchers: 40% off your first order" bar directly under the research-use-only banner on every page, for logged-out and logged-in visitors, on desktop and phone. Clicking it opens the Welcome Offer popup (or My Account signup if the popup is not available). Signed-in researchers without a paid order get their own one-time code in a small panel instead. Hidden for anyone with a paid order (processing or completed), including after they log out on that browser. Also makes checkout enforce "first order": welcome codes are refused for an account or billing email that already has a paid order. Works alongside Members Only Catalog and Welcome Offer. Deactivate to remove the bar and the first-order check; nothing is deleted.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const JPFOB_TEXT   = 'New researchers: 40% off your first order';
const JPFOB_CTA    = 'get your code';
const JPFOB_COOKIE = 'jp_fob_customer';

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
		if ( jpfob_has_paid_order( $u->ID, $u->user_email ) ) {
			jpfob_mark_customer();
			return $answer = false;
		}
	}
	return $answer = true;
}

/* -------------------------------------------------------------------------
 * Markup: injected directly under the RUO banner
 * ---------------------------------------------------------------------- */

function jpfob_signup_url() {
	if ( function_exists( 'jpmo_account_url' ) ) {
		$url = jpmo_account_url(); // Members Only: My Account, then back to the shop.
	} else {
		$url = wc_get_page_permalink( 'myaccount' );
	}
	return $url . '#customer_login';
}

function jpfob_bar_html() {
	$logged_in = is_user_logged_in();
	$mode      = $logged_in ? 'code' : 'popup';
	ob_start();
	?>
<div class="jp-fob" id="jp-fob" data-mode="<?php echo esc_attr( $mode ); ?>">
	<script>/* returning customer on a cached page: remove before paint */(function(){if(document.cookie.split('; ').some(function(c){return c.indexOf('<?php echo esc_js( JPFOB_COOKIE ); ?>=')===0;})&&<?php echo $logged_in ? 'false' : 'true'; ?>){var b=document.getElementById('jp-fob');if(b){b.parentNode.removeChild(b);}}})();</script>
	<a class="jp-fob-link" href="<?php echo esc_url( jpfob_signup_url() ); ?>">
		<span class="jp-fob-text"><?php echo esc_html( JPFOB_TEXT ); ?></span>
		<span class="jp-fob-dash" aria-hidden="true">&mdash;</span>
		<span class="jp-fob-cta"><?php echo esc_html( JPFOB_CTA ); ?>&nbsp;&rarr;</span>
	</a>
</div>
	<?php
	return trim( ob_get_clean() );
}

add_filter( 'render_block', function ( $html, $block ) {
	static $done = false;
	if ( $done || ! is_string( $html ) || empty( $block['blockName'] ) || 'core/html' !== $block['blockName'] ) {
		return $html;
	}
	if ( false !== strpos( $html, 'class="jp-topbar"' ) ) {
		if ( ! jpfob_should_render() ) {
			return $html;
		}
		$done = true;
		return $html . jpfob_bar_html();
	}
	/* /research landing template: its own one-line RUO notice. */
	if ( false !== strpos( $html, 'class="jp-lp-ruo"' ) ) {
		if ( ! jpfob_should_render() ) {
			return $html;
		}
		$done = true;
		return preg_replace( '#(<p class="jp-lp-ruo"[^>]*>.*?</p>)#s', '$1' . jpfob_bar_html(), $html, 1 );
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
.jp-fob{background:var(--jp-accent,#076069);color:#fff;font-family:var(--jp-sans,Inter,sans-serif);text-align:center;position:relative;z-index:49}
.jp-fob-link{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:.15rem .5rem;min-height:40px;box-sizing:border-box;padding:.5rem 1.25rem;color:#fff;text-decoration:none;font-size:.9rem;line-height:1.35}
.jp-fob-text{font-weight:600}
.jp-fob-cta{font-weight:700;text-decoration:underline;text-underline-offset:3px;text-decoration-thickness:1px}
.jp-fob-link:hover .jp-fob-cta,.jp-fob-link:focus-visible .jp-fob-cta{text-decoration-thickness:2px}
.jp-fob-link:focus-visible{outline:2px solid #fff;outline-offset:-4px}
.jp-fob:hover{background:var(--jp-accent-strong,#05474E)}
.jp-fob-panel{display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:.5rem .75rem;padding:0 1rem .65rem;font-size:.88rem}
.jp-fob-panel[hidden]{display:none}
.jp-fob-panel code{font-family:var(--jp-mono,monospace);font-weight:700;letter-spacing:.06em;background:#fff;color:var(--jp-ink,#12181F);padding:.3rem .6rem;border-radius:6px}
.jp-fob-panel button{border:1px solid rgba(255,255,255,.7);background:transparent;color:#fff;border-radius:999px;padding:.25rem .8rem;font-weight:600;cursor:pointer;min-height:32px}
.jp-lp-ruo + .jp-fob{margin:0 0 1rem}
@media (max-width:781px){.jp-fob-link{font-size:.84rem;padding:.45rem 1rem;min-height:44px}.jp-fob-dash{display:none}.jp-fob-text,.jp-fob-cta{flex-basis:100%}}
</style>
	<?php
} );

add_action( 'wp_footer', function () {
	if ( ! jpfob_should_render() ) {
		return;
	}
	$ajax  = admin_url( 'admin-ajax.php' );
	$nonce = is_user_logged_in() ? wp_create_nonce( 'jpfob_code' ) : '';
	?>
<script>
(function(){
	var bar=document.getElementById('jp-fob'); if(!bar){return;}
	var link=bar.querySelector('.jp-fob-link');
	link.addEventListener('click',function(e){
		if(bar.getAttribute('data-mode')==='code'){
			e.preventDefault(); showCode(); return;
		}
		/* Welcome Offer popup (logged out). Falls back to My Account signup. */
		if(typeof window.jpwoOpen==='function' && document.getElementById('jpwo')){
			e.preventDefault(); window.jpwoOpen(true);
		}
	});
	var panel=null;
	function showCode(){
		if(panel){panel.hidden=!panel.hidden; return;}
		panel=document.createElement('div'); panel.className='jp-fob-panel'; panel.setAttribute('role','status');
		panel.textContent='Getting your code\u2026'; bar.appendChild(panel);
		var fd=new FormData(); fd.append('action','jpfob_code'); fd.append('_wpnonce',<?php echo wp_json_encode( $nonce ); ?>);
		fetch(<?php echo wp_json_encode( $ajax ); ?>,{method:'POST',body:fd,credentials:'same-origin'})
			.then(function(r){return r.json();})
			.then(function(d){
				panel.textContent='';
				if(!d||!d.success){ panel.textContent=(d&&d.data&&d.data.message)||'Something went wrong. Please try again.'; return; }
				var t=document.createElement('span'); t.textContent='Your one-time code (works with your account email):';
				var c=document.createElement('code'); c.textContent=d.data.code;
				var b=document.createElement('button'); b.type='button'; b.textContent='Copy';
				b.addEventListener('click',function(){ if(navigator.clipboard){navigator.clipboard.writeText(d.data.code).then(function(){b.textContent='Copied';});} });
				panel.appendChild(t); panel.appendChild(c); panel.appendChild(b);
			})
			.catch(function(){ panel.textContent='Something went wrong. Please try again.'; });
	}
})();
</script>
	<?php
}, 40 );

/* -------------------------------------------------------------------------
 * Signed-in researchers: issue (or reuse) their welcome code
 * Not added to the Researcher List and no marketing email - they did not
 * opt in here; this only hands them the code.
 * ---------------------------------------------------------------------- */

add_action( 'wp_ajax_jpfob_code', function () {
	check_ajax_referer( 'jpfob_code' );
	if ( ! function_exists( 'jpwo_issue_code' ) ) {
		wp_send_json_error( array( 'message' => 'The welcome offer is not available right now.' ) );
	}
	$u     = wp_get_current_user();
	$email = strtolower( $u->user_email );
	if ( jpfob_has_paid_order( $u->ID, $email ) ) {
		wp_send_json_error( array( 'message' => 'Welcome codes are for first orders only.' ) );
	}

	/* 1) code saved on the account, 2) code they got from the popup with this email, 3) a new one. */
	$code = (string) get_user_meta( $u->ID, '_jpfob_code', true );
	if ( ! $code || ! wc_get_coupon_id_by_code( $code ) ) {
		$code = '';
		$sub  = post_type_exists( 'jp_subscriber' ) ? get_posts( array(
			'post_type'      => 'jp_subscriber',
			'title'          => $email,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		) ) : array();
		if ( $sub ) {
			$existing = (string) get_post_meta( (int) $sub[0], '_jpwo_code', true );
			if ( $existing && wc_get_coupon_id_by_code( $existing ) ) {
				$code = $existing;
			}
		}
		if ( ! $code ) {
			$code = jpwo_issue_code( $email, 0 );
		}
		update_user_meta( $u->ID, '_jpfob_code', $code );
	}
	wp_send_json_success( array( 'code' => strtoupper( $code ) ) );
} );

/* -------------------------------------------------------------------------
 * Checkout enforces "first order" for welcome codes (WELCOME40-XXXXXX)
 * ---------------------------------------------------------------------- */

function jpfob_is_welcome_code( $code ) {
	return (bool) preg_match( '/^welcome\d+-/i', (string) $code );
}

/** Emails/user to check: the signed-in account plus the billing email on the cart/checkout. */
function jpfob_buyer_has_paid_order( $billing_email = '' ) {
	$uid   = get_current_user_id();
	$email = $uid ? wp_get_current_user()->user_email : '';
	if ( jpfob_has_paid_order( $uid, $email ) ) {
		return true;
	}
	if ( ! $billing_email && function_exists( 'WC' ) && WC()->customer ) {
		$billing_email = WC()->customer->get_billing_email();
	}
	return $billing_email && strtolower( $billing_email ) !== strtolower( $email ) && jpfob_has_paid_order( 0, $billing_email );
}

const JPFOB_FIRST_ONLY_MSG = 'Welcome codes are for a first order only, and this account or email already has one.';

add_filter( 'woocommerce_coupon_is_valid', function ( $valid, $coupon ) {
	if ( $valid && $coupon instanceof WC_Coupon && jpfob_is_welcome_code( $coupon->get_code() ) && jpfob_buyer_has_paid_order() ) {
		throw new Exception( esc_html( JPFOB_FIRST_ONLY_MSG ), 100 );
	}
	return $valid;
}, 20, 2 );

/* At checkout the billing email is final - check it against the code too. */
add_action( 'woocommerce_after_checkout_validation', function ( $data, $errors ) {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	$billing = isset( $data['billing_email'] ) ? (string) $data['billing_email'] : '';
	foreach ( WC()->cart->get_applied_coupons() as $code ) {
		if ( jpfob_is_welcome_code( $code ) && jpfob_buyer_has_paid_order( $billing ) ) {
			WC()->cart->remove_coupon( $code );
			$errors->add( 'jpfob_first_order', JPFOB_FIRST_ONLY_MSG );
			break;
		}
	}
}, 20, 2 );

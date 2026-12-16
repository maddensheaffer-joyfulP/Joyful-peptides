<?php
/**
 * Plugin Name: Joyful Peptides – Members Only Catalog
 * Description: Only signed-in researchers can browse products. Logged-out visitors who open the shop, a product, a product category or tag, or a product search are sent to My Account to sign in or create a free account, then returned to the page they wanted. Those pages are marked noindex and taken out of the sitemap; product data is withheld from logged-out visitors in the Store API, the WordPress REST API, link previews and product RSS feeds, and logged-out visitors cannot add to cart. The homepage, About, FAQ, COA Library, policies and contact stay public. On the homepage and other public pages, product sections are replaced by a single "Members only" sign-in prompt. New signups must tick a required 21+ research-use attestation; the time, IP address and text version are saved on the user and shown on their wp-admin profile (existing customers are not asked to re-attest; the checkout attestation is unchanged). Admins and signed-in customers see everything as before. Deactivate to make the catalog public again; nothing is deleted.
 * Version: 0.2.0
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const JPMO_LOGIN_NOTE = 'Create a free researcher account to view our catalog and batch COAs.';

/* -------------------------------------------------------------------------
 * Which requests are gated
 * ---------------------------------------------------------------------- */

/** True for any front-end view whose purpose is showing products. */
function jpmo_is_catalog_view() {
	if ( is_admin() || ! function_exists( 'is_shop' ) ) {
		return false;
	}
	if ( is_shop() || is_product() || is_product_taxonomy() || is_post_type_archive( 'product' ) ) {
		return true;
	}
	if ( is_search() ) {
		$type = (array) get_query_var( 'post_type' );
		return in_array( 'product', $type, true );
	}
	return false;
}

/** The URL the visitor asked for, to send them back after sign-in. */
function jpmo_current_url() {
	$host = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : wp_parse_url( home_url(), PHP_URL_HOST );
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	return set_url_scheme( 'http://' . $host . $uri );
}

/** A safe same-site return URL from ?redirect_to= (or the posted form), or ''. */
function jpmo_requested_return() {
	if ( empty( $_REQUEST['redirect_to'] ) || ! is_string( $_REQUEST['redirect_to'] ) ) {
		return '';
	}
	return (string) wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), '' );
}

/* -------------------------------------------------------------------------
 * The gate: catalog pages -> My Account, and back again after sign-in
 * ---------------------------------------------------------------------- */

add_action( 'template_redirect', function () {
	if ( is_user_logged_in() ) {
		/* Already signed in (e.g. another tab) but holding a return link: go there. */
		if ( function_exists( 'is_account_page' ) && is_account_page() && 'GET' === $_SERVER['REQUEST_METHOD'] ) {
			$back = jpmo_requested_return();
			if ( $back && false === strpos( $back, 'redirect_to' ) ) {
				wp_safe_redirect( $back, 302, 'Joyful Members Only' );
				exit;
			}
		}
		return;
	}

	if ( ! jpmo_is_catalog_view() ) {
		return;
	}

	nocache_headers();
	header( 'X-Robots-Tag: noindex, nofollow' );

	/* Feeds are read by software, not people: no product data, no login page. */
	if ( is_feed() ) {
		status_header( 404 );
		exit;
	}

	$login = add_query_arg(
		'redirect_to',
		rawurlencode( jpmo_current_url() ),
		wc_get_page_permalink( 'myaccount' )
	);
	/* 302, not 301: nothing here should be remembered once the plugin is off. */
	wp_safe_redirect( $login, 302, 'Joyful Members Only' );
	exit;
}, 1 );

/* Carry the return URL through the registration form. WooCommerce sends the
   user to a posted "redirect" field after registration; the login form
   already gets that field from WooCommerce itself when ?redirect_to= is set. */
add_action( 'woocommerce_register_form', function () {
	$back = jpmo_requested_return();
	if ( $back ) {
		printf( '<input type="hidden" name="redirect" value="%s" />', esc_url( $back ) );
	}
} );

/* The note above the sign-in / create-account forms. */
add_action( 'woocommerce_before_customer_login_form', function () {
	echo '<div class="woocommerce-info jpmo-login-note">' . esc_html( JPMO_LOGIN_NOTE ) . '</div>';
} );

/* Gated pages carry noindex for anyone who does get to see them. */
add_filter( 'wp_robots', function ( $robots ) {
	if ( jpmo_is_catalog_view() ) {
		$robots['noindex'] = true;
		unset( $robots['index'] );
	}
	return $robots;
}, 99 );

/* -------------------------------------------------------------------------
 * Sitemap: no products, no product categories/tags, no shop page
 * ---------------------------------------------------------------------- */

add_filter( 'wp_sitemaps_post_types', function ( $types ) {
	unset( $types['product'] );
	return $types;
} );

add_filter( 'wp_sitemaps_taxonomies', function ( $taxonomies ) {
	foreach ( array_keys( $taxonomies ) as $tax ) {
		if ( in_array( 'product', (array) get_taxonomy( $tax )->object_type, true ) ) {
			unset( $taxonomies[ $tax ] );
		}
	}
	return $taxonomies;
}, 20 );

add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'page' === $post_type && function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
		$args['post__not_in'] = array_merge(
			isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(),
			array( wc_get_page_id( 'shop' ) )
		);
	}
	return $args;
}, 30, 2 );

/* -------------------------------------------------------------------------
 * APIs: no product data for logged-out requests
 * ---------------------------------------------------------------------- */

/* WordPress REST API (/wp/v2/product, product_cat, product_tag, brands,
   and products inside /wp/v2/search): products are simply not exposed to
   the REST API for visitors who are not signed in. */
add_filter( 'register_post_type_args', function ( $args, $post_type ) {
	if ( 'product' === $post_type && ! is_user_logged_in() ) {
		$args['show_in_rest'] = false;
	}
	return $args;
}, 99, 2 );

add_filter( 'register_taxonomy_args', function ( $args, $taxonomy, $object_type ) {
	if ( in_array( 'product', (array) $object_type, true ) && ! is_user_logged_in() ) {
		$args['show_in_rest'] = false;
	}
	return $args;
}, 99, 3 );

/* WooCommerce Store API: product routes and add-to-cart routes need an account.
   Cart, checkout and everything else are untouched. */
add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
	if ( null !== $result || is_user_logged_in() ) {
		return $result;
	}
	$route = $request->get_route();
	if ( ! preg_match( '#^/wc/store(?:/v\d+)?/#', $route ) ) {
		return $result;
	}
	$is_products = preg_match( '#^/wc/store(?:/v\d+)?/products(?:/|$)#', $route );
	$is_add      = preg_match( '#^/wc/store(?:/v\d+)?/cart/add-item$#', $route )
		|| ( 'POST' === $request->get_method() && preg_match( '#^/wc/store(?:/v\d+)?/cart/items$#', $route ) );
	if ( $is_products || $is_add ) {
		return new WP_Error( 'jpmo_members_only', 'Sign in to view products.', array( 'status' => 401 ) );
	}
	return $result;
}, 10, 3 );

/* Link previews (oEmbed) of a product URL. */
add_filter( 'oembed_request_post_id', function ( $post_id ) {
	if ( $post_id && ! is_user_logged_in() && 'product' === get_post_type( $post_id ) ) {
		return 0;
	}
	return $post_id;
} );

/* -------------------------------------------------------------------------
 * Add to cart needs an account (?add-to-cart=, AJAX, Store API)
 *
 * Otherwise a product id alone would reveal a name and price. Joyful Peptides
 * Core's "add the wanted product after sign-in" adds directly to the cart and
 * does not pass through this check.
 * ---------------------------------------------------------------------- */

add_filter( 'woocommerce_add_to_cart_validation', function ( $passed ) {
	if ( ! is_user_logged_in() ) {
		wc_add_notice( 'Sign in or create a free researcher account to order.', 'error' );
		return false;
	}
	return $passed;
}, 1 );

/* A failed AJAX add-to-cart would otherwise answer with the product URL. */
add_filter( 'woocommerce_cart_redirect_after_error', function ( $url ) {
	return is_user_logged_in() ? $url : wc_get_page_permalink( 'myaccount' );
}, 99 );

/* -------------------------------------------------------------------------
 * Public pages: product sections become one "Members only" call to action
 * ---------------------------------------------------------------------- */

const JPMO_CTA_TEXT = 'Members only — sign in or create an account to view the catalog';

/** My Account, returning to the shop after sign-in. */
function jpmo_account_url() {
	return add_query_arg( 'redirect_to', rawurlencode( wc_get_page_permalink( 'shop' ) ), wc_get_page_permalink( 'myaccount' ) );
}

/** The call-to-action panel that stands in for a product section. */
function jpmo_cta_html() {
	return '<div class="jpmo-cta">'
		. '<p class="jpmo-cta-text">' . esc_html( JPMO_CTA_TEXT ) . '</p>'
		. '<a class="jpmo-cta-btn" href="' . esc_url( jpmo_account_url() ) . '">Sign in or create an account</a>'
		. '</div>';
}

/* Homepage "From the catalog" section: keep the section and its label so the
   page rhythm (and the hero's scroll arrow) stays; replace heading, intro and
   product grid with the call to action. */
add_filter( 'render_block', function ( $html, $block ) {
	if ( is_user_logged_in() || ! is_string( $html ) || 'core/group' !== $block['blockName']
		|| false === strpos( (string) ( $block['attrs']['className'] ?? '' ), 'jp-home-catalog' ) ) {
		return $html;
	}
	if ( ! preg_match( '#^\s*(<section[^>]*>)#', $html, $open ) ) {
		return $html;
	}
	$kicker = preg_match( '#<p class="jp-kicker[^"]*"[^>]*>.*?</p>#s', $html, $k ) ? $k[0] : '';
	return $open[1] . $kicker . jpmo_cta_html() . '</section>';
}, 5, 2 );

/* /research landing page: its "A sample of the catalog" section. */
add_filter( 'do_shortcode_tag', function ( $out, $tag ) {
	if ( 'jp_landing' !== $tag || is_user_logged_in() || ! is_string( $out ) ) {
		return $out;
	}
	$new = preg_replace_callback(
		'#<section class="jp-lp-section">(?:(?!</section>).)*?jp-lp-grid(?:(?!</section>).)*</section>#s',
		function ( $m ) {
			$kicker = preg_match( '#<p class="jp-lp-kicker">.*?</p>#s', $m[0], $k ) ? $k[0] : '';
			return '<section class="jp-lp-section">' . $kicker . jpmo_cta_html() . '</section>';
		},
		$out
	);
	return is_string( $new ) ? $new : $out;
}, 10, 2 );

/* Any other product listing on a public page (theme shortcodes, WooCommerce
   shortcodes) becomes the same call to action; header category buttons and
   product search are hidden. */
add_filter( 'do_shortcode_tag', function ( $out, $tag ) {
	if ( is_user_logged_in() ) {
		return $out;
	}
	if ( in_array( $tag, array( 'jp_header_pills', 'jp_product_search', 'add_to_cart', 'add_to_cart_url', 'product_categories' ), true ) ) {
		return '';
	}
	$listings = array(
		'jp_featured_grid', 'jp_product_row', 'jp_category_shelves',
		'products', 'product', 'product_page', 'product_category', 'recent_products', 'sale_products',
		'best_selling_products', 'top_rated_products', 'featured_products', 'product_attribute',
	);
	return in_array( $tag, $listings, true ) ? jpmo_cta_html() : $out;
}, 20, 2 );

/* WooCommerce product blocks placed on a public page. */
add_filter( 'render_block', function ( $html, $block ) {
	if ( is_user_logged_in() || empty( $block['blockName'] ) ) {
		return $html;
	}
	$listing_blocks = array(
		'woocommerce/product-collection', 'woocommerce/all-products', 'woocommerce/handpicked-products',
		'woocommerce/product-best-sellers', 'woocommerce/product-category', 'woocommerce/product-new',
		'woocommerce/product-on-sale', 'woocommerce/product-tag', 'woocommerce/product-top-rated',
		'woocommerce/products-by-attribute', 'woocommerce/featured-product', 'woocommerce/single-product',
		'woocommerce/product-categories',
	);
	return in_array( $block['blockName'], $listing_blocks, true ) ? jpmo_cta_html() : $html;
}, 10, 2 );

/* Call-to-action styling, built on the theme's own colour and type tokens. */
add_action( 'wp_head', function () {
	if ( is_user_logged_in() ) {
		return;
	}
	echo '<style id="jpmo-cta">'
		. '.jpmo-cta,.jpmo-cta *{box-sizing:border-box}.jpmo-cta{display:flex;flex-direction:column;align-items:center;gap:1.25rem;margin:1.5rem auto .5rem;padding:2.5rem 1.5rem;max-width:44rem;'
		. 'text-align:center;background:var(--jp-surface,#EDF0F3);border-radius:var(--jp-radius,10px)}'
		. '.jpmo-cta-text{margin:0;font-family:var(--jp-serif,Georgia,serif);font-size:clamp(1.25rem,1.05rem + .9vw,1.75rem);line-height:1.3;color:var(--jp-ink,#12181F);text-wrap:balance}'
		. 'a.jpmo-cta-btn{display:inline-flex;max-width:100%;margin:0;align-items:center;justify-content:center;gap:.6em;padding:.95rem 2.2rem;border-radius:var(--jp-radius-pill,999px);'
		. 'background:var(--jp-accent,#076069);color:#fff;font-family:var(--jp-sans,Inter,system-ui,sans-serif);font-size:1.05rem;font-weight:700;text-decoration:none;'
		. 'transition:background .15s ease,transform .15s ease}'
		. 'a.jpmo-cta-btn::after{content:"\\2192"}'
		. 'a.jpmo-cta-btn:hover,a.jpmo-cta-btn:focus-visible{background:var(--jp-accent-strong,#05474E);color:#fff;transform:translateY(-1px)}'
		. 'a.jpmo-cta-btn:focus-visible{outline:3px solid #80DEEA;outline-offset:3px}'
		. '@media (max-width:600px){.jpmo-cta{padding:2rem 1.1rem}a.jpmo-cta-btn{width:100%;padding:.95rem 1.25rem;font-size:1rem}}'
		. '</style>' . "\n";
}, 100 );

/* -------------------------------------------------------------------------
 * Signup: required 21+ research-use attestation, recorded on the user
 *
 * Same wording as the checkout attestation in Joyful Peptides Core, with
 * "the products in this order" changed to "any products I purchase from
 * Joyful Peptides" because no order exists yet at signup. The checkout
 * attestation is untouched. Existing customers are not asked to re-attest.
 * When the wording changes, change JPMO_ATTEST_VERSION too, so each user's
 * record names the text they actually agreed to.
 * ---------------------------------------------------------------------- */

const JPMO_ATTEST_VERSION = 'signup-2026-12-16.v1';
const JPMO_ATTEST_TEXT    = 'I certify that I am at least 21 years of age; that I am qualified to receive and handle research chemicals safely; that any products I purchase from Joyful Peptides are purchased solely for in vitro research use; that I will not administer them to humans or animals, use them for any clinical, diagnostic, or therapeutic purpose, or resell or redistribute them for any such use; and that the information I have provided is true. I understand that misuse of research-use-only products is unlawful.';
const JPMO_ATTEST_ERROR   = 'Please confirm the research-use attestation (21+, laboratory research only) to create an account.';

/* The checkbox, just above the Register button. Stays ticked if the form
   comes back with some other error. */
add_action( 'woocommerce_register_form', function () {
	$checked = ! empty( $_POST['jpmo_signup_attestation'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only re-displays the box state.
	?>
	<div class="jp-attestation jpmo-attest">
		<label for="jpmo_signup_attestation">
			<input type="checkbox" name="jpmo_signup_attestation" id="jpmo_signup_attestation" value="1" required <?php checked( $checked ); ?> />
			<span><?php echo esc_html( JPMO_ATTEST_TEXT ); ?> <abbr class="required" title="required">*</abbr></span>
		</label>
	</div>
	<?php
}, 15 );

/* Server-side check. This filter runs only for the My Account registration
   form (WooCommerce's form handler), so account creation anywhere else is
   unaffected. Logged-out visitors cannot reach checkout anyway. */
add_filter( 'woocommerce_process_registration_errors', function ( $errors ) {
	if ( empty( $_POST['jpmo_signup_attestation'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the register nonce before this filter.
		$errors->add( 'jpmo_signup_attestation', JPMO_ATTEST_ERROR );
	} else {
		$GLOBALS['jpmo_attested_signup'] = true;
	}
	return $errors;
} );

/* Save the record on the new user: time (UTC), IP, text version, exact text. */
add_action( 'woocommerce_created_customer', function ( $customer_id ) {
	if ( empty( $GLOBALS['jpmo_attested_signup'] ) ) {
		return;
	}
	unset( $GLOBALS['jpmo_attested_signup'] );
	$ip = class_exists( 'WC_Geolocation' ) ? WC_Geolocation::get_ip_address() : ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	update_user_meta( $customer_id, '_jpmo_attest_time', gmdate( 'c' ) );
	update_user_meta( $customer_id, '_jpmo_attest_ip', sanitize_text_field( (string) $ip ) );
	update_user_meta( $customer_id, '_jpmo_attest_version', JPMO_ATTEST_VERSION );
	update_user_meta( $customer_id, '_jpmo_attest_text', JPMO_ATTEST_TEXT );
}, 5 );

/* Show the record on the user's profile in wp-admin (read only). */
function jpmo_attest_profile_section( $user ) {
	$time = get_user_meta( $user->ID, '_jpmo_attest_time', true );
	echo '<h2 id="jpmo-attestation">Research attestation (signup)</h2>';
	echo '<table class="form-table" role="presentation"><tbody>';
	if ( ! $time ) {
		echo '<tr><th scope="row">Status</th><td>No signup attestation on file. (Accounts created before this was added, or by an admin, have none. Every order still carries its own checkout attestation.)</td></tr>';
	} else {
		$rows = array(
			'Status'       => 'Agreed at signup',
			'Agreed at'    => $time . ' (UTC)',
			'IP address'   => get_user_meta( $user->ID, '_jpmo_attest_ip', true ),
			'Text version' => get_user_meta( $user->ID, '_jpmo_attest_version', true ),
		);
		foreach ( $rows as $label => $value ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}
		printf(
			'<tr><th scope="row">Exact text agreed to</th><td><blockquote style="margin:0;max-width:48rem">%s</blockquote></td></tr>',
			esc_html( get_user_meta( $user->ID, '_jpmo_attest_text', true ) )
		);
	}
	echo '</tbody></table>';
}
add_action( 'show_user_profile', 'jpmo_attest_profile_section' );
add_action( 'edit_user_profile', 'jpmo_attest_profile_section' );

/* Box styling on the account page; mirrors the checkout box so it still looks
   right if Joyful Peptides Core is ever off. */
add_action( 'wp_head', function () {
	if ( is_user_logged_in() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
		return;
	}
	echo '<style id="jpmo-attest">'
		. '.jpmo-attest{margin:1rem 0;padding:1rem;border:1px solid var(--wp--preset--color--accent,#076069);background:var(--wp--preset--color--surface,#EDF0F3)}'
		. '.jpmo-attest label{display:flex;gap:.6rem;align-items:flex-start;font-size:.92rem;line-height:1.5;font-weight:400}'
		. '.jpmo-attest input{margin-top:.25rem;flex:0 0 auto}'
		. '</style>' . "\n";
}, 100 );

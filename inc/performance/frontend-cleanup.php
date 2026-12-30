<?php
/**
 * Frontend performance cleanup hooks.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * The BSC checkout renders a classic form, and /cart/ normally redirects back
 * to it. WooCommerce otherwise prefetches the unused cart block and its React
 * dependencies whenever the customer has something in their bag.
 */
function bsc_skip_unused_cart_block_prefetch( string $template ): string {
	if ( 'page-checkout.php' !== basename( $template ) || ! function_exists( 'is_checkout' ) || ! is_checkout()
		|| ! has_action( 'template_redirect', 'bsc_2_0_redirect_cart_page_to_checkout' )
		|| ( function_exists( 'bsc_workshops_cart_has_tickets' ) && bsc_workshops_cart_has_tickets() )
		|| ! class_exists( \Automattic\WooCommerce\Blocks\Package::class ) ) {
		return $template;
	}

	try {
		$controller = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\AssetsController::class );
		remove_filter( 'wp_resource_hints', array( $controller, 'add_resource_hints' ), 10 );
	} catch ( Throwable $error ) {
		// Keep WooCommerce's defaults when a version has a different asset controller.
	}
	return $template;
}
add_filter( 'template_include', 'bsc_skip_unused_cart_block_prefetch', 99 );

/** The head and the slider must choose the same first slide, including ties. */
function bsc_home_slides_query(): WP_Query {
	static $query = null;
	if ( null === $query ) {
		$query = new WP_Query( array(
			'post_type'      => 'home_slide',
			'post_status'    => 'publish',
			'posts_per_page' => 10,
			'orderby'        => array( 'menu_order' => 'ASC', 'date' => 'DESC', 'ID' => 'ASC' ),
			'no_found_rows'  => true,
			// A promotion past its end date leaves the carousel on its own, even from a stale cache.
			'meta_query'     => array(
				'relation' => 'OR',
				array( 'key' => '_slide_valid_until', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_slide_valid_until', 'value' => '' ),
				array( 'key' => '_slide_valid_until', 'value' => '0' ),
				array( 'key' => '_slide_valid_until', 'value' => time(), 'type' => 'NUMERIC', 'compare' => '>' ),
			),
		) );
	}
	return clone $query;
}

/** Earliest end of a visible, time-limited slide: the page must not be cached beyond it. */
function bsc_home_slides_next_expiry( ?int $now = null ): int {
	$now  = $now ?? time();
	$next = 0;
	foreach ( bsc_home_slides_query()->posts as $post ) {
		$until = (int) get_post_meta( $post->ID, '_slide_valid_until', true );
		if ( $until > $now && ( ! $next || $until < $next ) ) {
			$next = $until;
		}
	}
	return $next;
}

/** Resolve missing or obsolete uploads identically in the preload and the picture. */
function bsc_home_slide_images( int $post_id ): array {
	$desktop = (int) get_post_thumbnail_id( $post_id );
	$mobile  = (int) get_post_meta( $post_id, '_slide_mobile_image_id', true );
	$desktop = $desktop && wp_attachment_is_image( $desktop ) ? $desktop : 0;
	$mobile  = $mobile && wp_attachment_is_image( $mobile ) ? $mobile : 0;
	return array( $desktop ?: $mobile, $mobile ?: $desktop );
}

function bsc_preload_first_home_slide( array $resources ): array {
	if ( ! is_front_page() || is_paged() || is_feed() ) {
		return $resources;
	}
	$first = bsc_home_slides_query()->posts[0] ?? null;
	if ( ! $first instanceof WP_Post ) {
		return $resources;
	}
	list( $desktop, $mobile ) = bsc_home_slide_images( $first->ID );
	if ( ! $desktop ) {
		return $resources;
	}
	// Only one media condition can match. Never preload the neighbors of the hero.
	$images = $desktop === $mobile
		? array( $desktop => '' )
		: array( $mobile => '(max-width: 800px)', $desktop => 'not all and (max-width: 800px)' );
	foreach ( $images as $id => $media ) {
		$url = wp_get_attachment_image_url( $id, 'full' );
		if ( ! $url ) {
			continue;
		}
		$item = array( 'as' => 'image', 'href' => $url, 'fetchpriority' => 'high' );
		if ( $media ) {
			$item['media'] = $media;
		}
		$srcset = wp_get_attachment_image_srcset( $id, 'full' );
		if ( $srcset ) {
			$item['imagesrcset'] = $srcset;
			$item['imagesizes']  = '100vw';
		}
		$resources[] = $item;
	}
	return $resources;
}
add_filter( 'wp_preload_resources', 'bsc_preload_first_home_slide' );

/** Only the two custom templates that render their own catalog and booking controls. */
function bsc_uses_landing_assets(): bool {
	return ! is_admin() && ! is_rtl() && ! is_customize_preview()
		&& ( is_front_page() || ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) )
		&& is_readable( get_template_directory() . '/storefront-landing.css' );
}

add_action( 'wp_enqueue_scripts', static function () {
	if ( ! bsc_uses_landing_assets() ) {
		return;
	}

	// These are the legacy plugin's widgets. Keep WooCommerce and the theme's cart and tabs.
	// Product hearts on the home page still rely on spacing from this stylesheet.
	if ( ! is_front_page() ) {
		wp_dequeue_style( 'bsc-plugin-styles' );
	}
	foreach ( array( 'bsc-filter-multicheck-style', 'bsc-fixed-carousel', 'bsc-tabs-carousel', 'wc-bsc-shortcode-styles' ) as $handle ) {
		wp_dequeue_style( $handle );
	}
	foreach ( array( 'bsc-ajax-script', 'bsc_wc_shop_product_filters_script', 'bsc-filter-multicheck-script', 'bsc-tabs-carousel-js' ) as $handle ) {
		wp_dequeue_script( $handle );
	}
}, 110 );

/**
 * Return true for responses that contain private/session state.
 */
function bsc_should_bypass_page_cache(): bool {
	if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) || ( function_exists( 'is_preview' ) && is_preview() ) || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
		return true;
	}

	$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized before comparison.
	if ( ! in_array( $request_method, array( 'GET', 'HEAD' ), true ) ) {
		return true;
	}

	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		return true;
	}

	if ( ( function_exists( 'bsc_meta_is_private_view' ) && bsc_meta_is_private_view() )
		|| ( function_exists( 'bsc_analytics_sensitive_request' ) && bsc_analytics_sensitive_request() ) ) {
		return true;
	}

	foreach ( array( 'wc-ajax', 'add-to-cart', 'order-pay', 'key', 'routine_run', 'bsc_recover_cart', 'taller_resultado', 'bsc_wompi_transaction_id', 'transaction_id' ) as $query_arg ) {
		if ( isset( $_GET[ $query_arg ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cache routing only; no state is changed.
			return true;
		}
	}

	if ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) {
		return true;
	}

	if ( function_exists( 'is_cart' ) && is_cart() ) {
		return true;
	}

	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		return true;
	}

	if ( function_exists( 'is_account_page' ) && is_account_page() ) {
		return true;
	}
	// Custom authentication pages carry nonces and reset/registration state.
	if ( function_exists( 'is_page' ) && is_page( array( 'login', 'register', 'registro-familia-bubbles', 'forgot-password', 'reset-password' ) ) ) {
		return true;
	}
	if ( function_exists( 'is_page_template' ) && is_page_template( array( 'page-login.php', 'page-register.php' ) ) ) {
		return true;
	}

	if ( function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) ) {
		return true;
	}

	foreach ( array_keys( wp_unslash( $_COOKIE ) ) as $cookie_name ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cookie names only determine cache variation.
		if ( preg_match( '/^(?:wordpress_logged_in_|wordpress_sec_|wp-settings-|woocommerce_|wp_woocommerce_session_|comment_author_)/', (string) $cookie_name ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Keep private/session responses out of page caches while allowing anonymous
 * home, catalog and product pages to be cached by a reverse proxy.
 *
 * @param array<string, string> $headers Response headers prepared by WordPress.
 * @return array<string, string>
 */
function bsc_frontend_page_cache_headers( array $headers ): array {
	if ( bsc_should_bypass_page_cache() ) {
		$headers['Cache-Control']   = 'private, no-store, no-cache, must-revalidate, max-age=0';
		$headers['Pragma']          = 'no-cache';
		$headers['Expires']         = 'Wed, 11 Jan 1984 05:00:00 GMT';
		$headers['X-Accel-Expires'] = '0';
		return $headers;
	}

	$ttl = 300;
	// Pages that promote workshops or time-limited slides must expire with the date they show.
	if ( function_exists( 'bsc_workshops_cache_ttl' ) && ! is_admin()
		&& ( is_front_page() || ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) ) ) {
		$ttl = bsc_workshops_cache_ttl( $ttl, null, is_front_page() ? bsc_home_slides_next_expiry() : 0 );
	}
	$headers['Cache-Control']   = "public, max-age=0, s-maxage={$ttl}, stale-while-revalidate=" . ( $ttl < 300 ? 0 : 30 );
	if ( function_exists( 'is_product' ) && is_product() ) {
		$headers['Cache-Control'] = "public, max-age=0, s-maxage={$ttl}, must-revalidate";
	}
	$headers['X-Accel-Expires'] = (string) $ttl;
	unset( $headers['Pragma'], $headers['Expires'] );

	return $headers;
}
add_filter( 'wp_headers', 'bsc_frontend_page_cache_headers', PHP_INT_MAX );

/**
 * Keep WordPress cache plugins and reverse proxies from storing private pages.
 */
function bsc_disable_frontend_page_cache(): void {
	if ( ! bsc_should_bypass_page_cache() ) {
		return;
	}

	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}

	if ( ! headers_sent() ) {
		nocache_headers();
		header( 'X-Accel-Expires: 0' );
	}
}
add_action( 'template_redirect', 'bsc_disable_frontend_page_cache', -100 );

// The legacy Kitify callback prints CSS during wp, before template_redirect can set cache headers.
// Product categories use this theme's own templates. Preserve the legacy sidebar decision.
add_action( 'wp', static function (): void {
	if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
		return;
	}
	if ( remove_action( 'wp', array( 'WC_BSC_Template', 'remove_sidebar_based_on_url' ), 10 ) ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term && count( get_ancestors( $term->term_id, 'product_cat' ) ) < 2 ) {
			remove_action( 'woocommerce_sidebar', 'woocommerce_get_sidebar', 9000 );
		}
	}
}, 1 );

remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
remove_action( 'wp_print_styles', 'print_emoji_styles' );
remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
remove_action( 'admin_print_styles', 'print_emoji_styles' );
remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );

remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
remove_action( 'wp_head', 'wlwmanifest_link' );
remove_action( 'wp_head', 'rsd_link' );
remove_action( 'wp_head', 'wp_generator' );

add_filter( 'woocommerce_should_load_block_assets', 'bsc_should_load_woocommerce_block_assets', 20 );

/**
 * Avoid WooCommerce block assets on catalog/product pages handled by custom templates.
 *
 * @param bool $should_load Whether WooCommerce wants to load block assets.
 */
function bsc_should_load_woocommerce_block_assets( bool $should_load ): bool {
	if ( is_admin() ) {
		return $should_load;
	}

	if ( function_exists( 'is_cart' ) && is_cart() ) {
		return $should_load;
	}

	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		return $should_load;
	}

	return false;
}

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_dequeue_style( 'wp-block-library' );
		wp_dequeue_style( 'wp-block-library-theme' );
		wp_dequeue_style( 'wc-blocks-style' );
		wp_dequeue_style( 'wc-blocks-vendors-style' );

		if ( function_exists( 'is_shop' ) && ( is_shop() || is_product_category() || is_product_tag() ) ) {
			wp_dequeue_script( 'bsc-filter-slider-script' );
		}

		if ( ! ( function_exists( 'is_cart' ) && is_cart() ) && ! ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			$block_asset_handles = array(
				'wc-blocks',
				'wc-blocks-registry',
				'wc-blocks-middleware',
				'wc-blocks-data-store',
				'wc-blocks-checkout',
				'wc-cart-checkout-base',
				'wc-cart-checkout-vendors',
				'wc-blocks-components',
			);

			foreach ( $block_asset_handles as $handle ) {
				wp_dequeue_script( $handle );
				wp_deregister_script( $handle );
			}
		}
	},
	100
);

/**
 * Avoid shipping the password-strength dictionary where no password can be entered.
 * WooCommerce enqueues it on classic cart pages and on empty checkout responses,
 * despite those views not rendering an account/password form.
 */
function bsc_dequeue_password_meter_without_password_form(): void {
	if ( is_admin() ) {
		return;
	}

	$should_dequeue = function_exists( 'is_cart' ) && is_cart();

	if ( ! $should_dequeue && function_exists( 'is_checkout' ) && is_checkout() && function_exists( 'WC' ) ) {
		$woocommerce = WC();
		$should_dequeue = $woocommerce && $woocommerce->cart instanceof WC_Cart && $woocommerce->cart->is_empty();
	}

	if ( ! $should_dequeue ) {
		return;
	}

	foreach ( array( 'wc-password-strength-meter', 'password-strength-meter', 'zxcvbn-async', 'zxcvbn' ) as $handle ) {
		wp_dequeue_script( $handle );
	}
}
add_action( 'wp_enqueue_scripts', 'bsc_dequeue_password_meter_without_password_form', PHP_INT_MAX );

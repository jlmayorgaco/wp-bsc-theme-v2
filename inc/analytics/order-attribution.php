<?php
/**
 * Consent and field boundaries for the WooCommerce order attribution feature.
 * Leave WooCommerce responsible for attribution and the order metadata.
 */
defined( 'ABSPATH' ) || exit;

/** Cached pages must start with tracking off. The browser checks its preference
 * before WooCommerce initializes Sourcebuster, retaining any upstream veto.
 */
function bsc_order_attribution_default( $permitted ): bool {
	if ( wp_script_is( 'wc-order-attribution', 'enqueued' ) ) {
		wp_add_inline_script(
			'wc-order-attribution',
			'if (window.bscPrepareOrderAttribution) window.bscPrepareOrderAttribution(window.wc_order_attribution, '
				. ( wc_string_to_bool( $permitted ) ? 'true' : 'false' ) . ');',
			'before'
		);
		wp_add_inline_script(
			'wc-order-attribution',
			'if (window.bscBindOrderAttribution) window.bscBindOrderAttribution(window.wc_order_attribution);',
			'after'
		);
	}
	return false;
}
add_filter( 'wc_order_attribution_allow_tracking', 'bsc_order_attribution_default', PHP_INT_MAX );

add_action( 'wp_enqueue_scripts', static function (): void {
	$scripts = wp_scripts();
	if ( ! wp_script_is( 'wc-order-attribution', 'enqueued' ) || ! wp_script_is( 'bsc-2-0-analytics', 'enqueued' ) ) {
		return;
	}
	$deps = &$scripts->registered['wc-order-attribution']->deps;
	if ( ! in_array( 'bsc-2-0-analytics', $deps, true ) ) {
		$deps[] = 'bsc-2-0-analytics';
	}
}, PHP_INT_MAX );

/** Reject phone-shaped parameters without stripping long numeric campaign IDs. */
function bsc_campaign_sensitive_value( string $key, string $value ): bool {
	$value = rawurldecode( $value );
	if ( preg_match( '/@|[\x00-\x1F]/', $value ) ) {
		return true;
	}
	if ( preg_match( '/^(?:gclid|gbraid|wbraid|dclid|fbclid|msclkid)$/iD', $key )
		&& preg_match( '/^(?=.*[a-z])[a-z0-9._~-]{8,512}$/iD', $value ) ) {
		return false;
	}
	if ( preg_match( '/^utm_(?:campaign|id)$/iD', $key ) && preg_match( '/^\d{13,22}$/D', $value ) ) {
		return false;
	}
	return (bool) preg_match( '/(?:\d[\s().+-]*){7,}/', $value );
}

/** Retain a public entry path and only the origin of a referrer. Never save their query or fragment. */
function bsc_attribution_origin( string $value, bool $entry ): string {
	$parts = wp_parse_url( $value );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] )
		|| ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) ) {
		return '';
	}
	$host = strtolower( $parts['host'] );
	if ( ! preg_match( '/^[a-z0-9.-]+$/D', $host ) ) {
		return '';
	}
	if ( ! $entry ) {
		return strtolower( $parts['scheme'] ) . '://' . $host . '/';
	}
	$path = $parts['path'] ?? '/';
	$home = wp_parse_url( home_url( '/' ) );
	if ( $host !== strtolower( (string) ( $home['host'] ?? '' ) )
		|| bsc_campaign_sensitive_value( 'path', $path )
		|| preg_match( '~/(?:order-pay|order-received|view-order|reset-password|lost-password)(?:/|$)~i', rawurldecode( $path ) ) ) {
		return '';
	}
	$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
	return $home['scheme'] . '://' . $host . $port . '/' . ltrim( $path, '/' );
}

function bsc_order_attribution_permitted(): bool {
	return 'granted' === ( $_COOKIE['bsc_analytics_consent'] ?? '' )
		&& ( ! function_exists( 'wp_has_consent' ) || wp_has_consent( 'marketing' ) );
}

// WooCommerce can emit a Tracks event even if all submitted attribution fields are empty.
add_filter( 'woocommerce_apply_user_tracking', static function ( $enabled ) {
	return doing_action( 'woocommerce_order_save_attribution_data' ) ? $enabled && bsc_order_attribution_permitted() : $enabled;
}, PHP_INT_MAX );

/** Do not trust hidden fields left over from an old checkout page or another tab. */
function bsc_clean_order_attribution( array $values ): array {
	if ( ! bsc_order_attribution_permitted() ) {
		return array();
	}
	$out = array();
	foreach ( $values as $key => $value ) {
		if ( ! is_string( $value ) || '' === $value || '(none)' === $value || strlen( $value ) > 1024 ) {
			continue;
		}
		if ( 'session_entry' === $key || 'referrer' === $key ) {
			$value = bsc_attribution_origin( $value, 'session_entry' === $key );
		} elseif ( preg_match( '/^utm_(?:source|medium|campaign|id|content|term|source_platform|creative_format|marketing_tactic)$/D', $key ) ) {
			if ( strlen( $value ) > 160 || bsc_campaign_sensitive_value( $key, $value ) || preg_match( '~[/?#&=]~', $value ) ) {
				continue;
			}
		} elseif ( 'source_type' === $key ) {
			if ( ! in_array( $value, array( 'utm', 'organic', 'referral', 'typein' ), true ) ) {
				continue;
			}
		} elseif ( 'session_start_time' === $key ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) {
				continue;
			}
		} elseif ( 'session_pages' === $key || 'session_count' === $key ) {
			if ( ! preg_match( '/^\d{1,6}$/D', $value ) ) {
				continue;
			}
		} elseif ( 'user_agent' === $key ) {
			// Use only the browser that submitted the checkout, not a posted string.
			$value = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 512 );
			if ( str_contains( $value, '@' ) ) {
				continue;
			}
		} else {
			continue;
		}
		if ( '' !== $value ) {
			$out[ $key ] = $value;
		}
	}
	return $out;
}

function bsc_filter_checkout_attribution(): void {
	$prefix = trim( (string) apply_filters( 'wc_order_attribution_tracking_field_prefix', 'wc_order_attribution_' ), '_' ) . '_';
	if ( '_' === $prefix ) {
		return;
	}
	$values = array();
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce validates the forms. Only redact optional attribution fields.
	foreach ( $_POST as $key => $value ) {
		if ( str_starts_with( (string) $key, $prefix ) ) {
			$values[ substr( $key, strlen( $prefix ) ) ] = wp_unslash( $value );
			unset( $_POST[ $key ] );
		}
	}
	foreach ( bsc_clean_order_attribution( $values ) as $key => $value ) {
		$_POST[ $prefix . $key ] = wp_slash( $value );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}
add_action( 'woocommerce_checkout_order_created', 'bsc_filter_checkout_attribution', 1 );
add_action( 'user_register', 'bsc_filter_checkout_attribution', 1 );

function bsc_filter_store_attribution( $order, $request ): void {
	$extensions = $request->get_param( 'extensions' );
	$key        = 'woocommerce/order-attribution';
	if ( ! is_array( $extensions ) || ! isset( $extensions[ $key ] ) ) {
		return;
	}
	$clean = bsc_clean_order_attribution( (array) $extensions[ $key ] );
	if ( $clean ) {
		// The Store API passes the array straight to the metadata handler, which
		// reads every configured key. Match the classic form's missing-value marker.
		$fields = array(
			'source_type', 'referrer', 'utm_campaign', 'utm_source', 'utm_medium', 'utm_content',
			'utm_id', 'utm_term', 'utm_source_platform', 'utm_creative_format', 'utm_marketing_tactic',
			'session_entry', 'session_start_time', 'session_pages', 'session_count', 'user_agent',
		);
		$extensions[ $key ] = $clean + array_fill_keys( $fields, '(none)' );
	} else {
		unset( $extensions[ $key ] );
	}
	$request->set_param( 'extensions', $extensions );
}
add_action( 'woocommerce_store_api_checkout_update_order_from_request', 'bsc_filter_store_attribution', 1, 2 );

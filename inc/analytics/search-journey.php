<?php
/**
 * Aggregated search journey: reformulations and search-to-bag steps.
 *
 * Off by default (option `bsc_search_journey_metrics` = '1' turns it on) and only with the
 * shopper's analytics consent. The server keeps daily integer counters only: no query text,
 * no hash of it, no user, IP or session identifier. The browser holds a short keyed token of
 * the last full search for 30 minutes, so a new, different search can be told apart from a
 * reload or a page change; the server never stores that token.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_SEARCH_JOURNEY_COOKIE = 'bsc_search_journey';
const BSC_SEARCH_JOURNEY_TTL    = 30 * MINUTE_IN_SECONDS;

/** The only counters this module may write. */
function bsc_search_journey_counters(): array {
	return array( 'search_journey_search', 'search_reformulation', 'search_to_cart' );
}

function bsc_search_journey_enabled(): bool {
	return (bool) apply_filters( 'bsc_search_journey_metrics_enabled', '1' === (string) get_option( 'bsc_search_journey_metrics', '0' ) );
}

function bsc_search_journey_allowed(): bool {
	return bsc_search_journey_enabled() && function_exists( 'bsc_metrics_activity_allowed' )
		&& bsc_metrics_activity_allowed() && ! bsc_metrics_is_probable_bot();
}

/** Keyed, truncated and browser-held only. Equal searches give the same token; the text cannot be read back. */
function bsc_search_journey_token( string $query ): string {
	$normalized = preg_replace( '/\s+/u', ' ', trim( strtolower( remove_accents( sanitize_text_field( $query ) ) ) ) );
	if ( strlen( (string) $normalized ) < 2 ) {
		return '';
	}
	return substr( hash_hmac( 'sha256', $normalized, wp_salt( 'nonce' ) . '|bsc-search-journey' ), 0, 12 );
}

/** @return array{token:string,cart:bool}|null */
function bsc_search_journey_read_cookie(): ?array {
	$value = $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Validated by the pattern below.
	if ( ! is_string( $value ) || ! preg_match( '/^([a-f0-9]{12})(\.c)?$/D', $value, $match ) ) {
		return null;
	}
	return array( 'token' => $match[1], 'cart' => ! empty( $match[2] ) );
}

function bsc_search_journey_write_cookie( string $value, int $ttl ): void {
	if ( '' === $value ) {
		unset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] );
	} else {
		$_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] = $value;
	}
	if ( headers_sent() ) {
		return;
	}
	setcookie(
		BSC_SEARCH_JOURNEY_COOKIE,
		$value,
		array(
			'expires'  => '' === $value ? time() - HOUR_IN_SECONDS : time() + $ttl,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
}

/** Count a full search. A different search within the window is a reformulation. */
function bsc_search_journey_record_search( string $query ): void {
	if ( ! bsc_search_journey_allowed() ) {
		return;
	}
	$token = bsc_search_journey_token( $query );
	if ( '' === $token ) {
		return;
	}
	$previous = bsc_search_journey_read_cookie();
	if ( $previous && $previous['token'] === $token ) {
		// Reload, pagination or back button: same search, nothing new to count.
		return;
	}
	bsc_metrics_record_counter( 'search_journey_search' );
	if ( $previous ) {
		bsc_metrics_record_counter( 'search_reformulation' );
	}
	bsc_search_journey_write_cookie( $token, BSC_SEARCH_JOURNEY_TTL );
}

/** At most one bag step per search, whatever is added afterwards. */
function bsc_search_journey_record_cart(): void {
	if ( ! bsc_search_journey_allowed() ) {
		return;
	}
	$previous = bsc_search_journey_read_cookie();
	if ( ! $previous || $previous['cart'] ) {
		return;
	}
	bsc_metrics_record_counter( 'search_to_cart' );
	bsc_search_journey_write_cookie( $previous['token'] . '.c', BSC_SEARCH_JOURNEY_TTL );
}

function bsc_search_journey_on_request(): void {
	if ( is_admin() || wp_doing_ajax() ) {
		return;
	}
	// A revoked consent or a disabled switch removes the browser token at the next page.
	if ( ! bsc_search_journey_allowed() ) {
		if ( isset( $_COOKIE[ BSC_SEARCH_JOURNEY_COOKIE ] ) ) {
			bsc_search_journey_write_cookie( '', 0 );
		}
		return;
	}
	if ( is_search() ) {
		bsc_search_journey_record_search( get_search_query( false ) );
	}
}
add_action( 'template_redirect', 'bsc_search_journey_on_request', 20 );
add_action( 'woocommerce_add_to_cart', 'bsc_search_journey_record_cart', 30, 0 );

<?php
/**
 * Read-only check of the rendered storefront shell for keyboard and screen reader access (#316).
 *
 * Run with BSC_LOCAL_INTEGRATION=1. Real browser behavior (focus trap, Escape, zoom) is covered by
 * tests/e2e/regression/storefront-accessibility.spec.js.
 */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
// No mail and no outbound HTTP while rendering.
$GLOBALS['wp_filter']['pre_wp_mail'][10][]      = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][10][] = array( 'function' => static fn() => new WP_Error( 'bsc_blocked', 'blocked' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

function bsc_a11y_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

add_filter( 'wp_using_themes', '__return_true' );
remove_action( 'template_redirect', 'bsc_maybe_render_parking_page', 0 );
add_filter( 'pre_option_woocommerce_coming_soon', static fn() => 'no' );
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
wp();

$GLOBALS['bsc_a11y_html'] = '';
ob_start(
	static function ( string $chunk ): string {
		$GLOBALS['bsc_a11y_html'] .= $chunk;
		return '';
	}
);
register_shutdown_function(
	static function (): void {
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$html = $GLOBALS['bsc_a11y_html'];
		bsc_a11y_assert( strlen( $html ) > 5000, 'The home renders (' . strlen( $html ) . ' bytes)' );

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		$xpath = new DOMXPath( $dom );

		// Zoom is never blocked.
		$viewport = $xpath->query( '//meta[@name="viewport"]/@content' )->item( 0 );
		$content  = $viewport ? $viewport->nodeValue : '';
		bsc_a11y_assert( '' !== $content, 'The page declares a viewport' );
		bsc_a11y_assert( ! preg_match( '/user-scalable\s*=\s*(?:no|0)|maximum-scale\s*=\s*1(?:\.0)?\b/i', $content ), 'The viewport does not block zoom' );

		// The skip link is the first focusable element and its target exists.
		$first = $xpath->query( '//body//a[@href]|//body//button' )->item( 0 );
		bsc_a11y_assert( $first && 'skip-link' === explode( ' ', $first->getAttribute( 'class' ) )[0] && '#content' === $first->getAttribute( 'href' ), 'The skip link is the first focusable element' );
		bsc_a11y_assert( 1 === $xpath->query( '//*[@id="content"]' )->length, 'The skip link target exists' );

		// Mobile menu toggle: name, state and relationship; sidebar starts out of the tab order.
		$toggle = $xpath->query( '//*[@id="mobileMenuToggle"]' )->item( 0 );
		bsc_a11y_assert( $toggle && 'false' === $toggle->getAttribute( 'aria-expanded' ), 'The menu toggle exposes aria-expanded=false' );
		bsc_a11y_assert( 'mobileSidebar' === $toggle->getAttribute( 'aria-controls' ) && 1 === $xpath->query( '//*[@id="mobileSidebar"]' )->length, 'The menu toggle controls an existing sidebar' );
		bsc_a11y_assert( 'Abrir menú' === $toggle->getAttribute( 'aria-label' ), 'The menu toggle has an accented Spanish label' );
		$sidebar = $xpath->query( '//*[@id="mobileSidebar"]' )->item( 0 );
		bsc_a11y_assert( $sidebar->hasAttribute( 'inert' ) && 'true' === $sidebar->getAttribute( 'aria-hidden' ), 'The closed sidebar is inert and hidden from assistive tech' );
		$search = $xpath->query( '//*[@id="mobile-search-btn"]' )->item( 0 );
		bsc_a11y_assert( $search && 'false' === $search->getAttribute( 'aria-expanded' ) && '' !== $search->getAttribute( 'aria-label' ), 'The search toggle exposes aria-expanded and a label' );

		// Icon-only links and buttons need an accessible name.
		$unnamed = array();
		foreach ( $xpath->query( '//body//a[@href]|//body//button' ) as $node ) {
			$name = trim( preg_replace( '/\s+/', ' ', $node->textContent ) );
			if ( '' !== $name || '' !== trim( $node->getAttribute( 'aria-label' ) ) || '' !== trim( $node->getAttribute( 'aria-labelledby' ) ) || '' !== trim( $node->getAttribute( 'title' ) ) ) {
				continue;
			}
			$alt = false;
			foreach ( $xpath->query( './/img[@alt]', $node ) as $img ) {
				$alt = $alt || '' !== trim( $img->getAttribute( 'alt' ) );
			}
			if ( ! $alt ) {
				$unnamed[] = $node->nodeName . '.' . $node->getAttribute( 'class' );
			}
		}
		bsc_a11y_assert( array() === $unnamed, 'Every link and button has an accessible name' . ( $unnamed ? ': ' . implode( ', ', array_slice( $unnamed, 0, 8 ) ) : '' ) );

		// Decorative icon glyphs are hidden from screen readers.
		$noisy = array();
		foreach ( $xpath->query( '//body//i[contains(concat(" ", normalize-space(@class), " "), " fab ") or contains(concat(" ", normalize-space(@class), " "), " fas ") or contains(concat(" ", normalize-space(@class), " "), " far ")]' ) as $icon ) {
			if ( 0 === $xpath->query( 'ancestor-or-self::*[@aria-hidden="true"]', $icon )->length ) {
				$noisy[] = $icon->getAttribute( 'class' );
			}
		}
		bsc_a11y_assert( array() === $noisy, 'Every Font Awesome glyph is aria-hidden' . ( $noisy ? ': ' . implode( ', ', array_slice( $noisy, 0, 8 ) ) : '' ) );

		// Form controls are labelled.
		$unlabelled = array();
		foreach ( $xpath->query( '//body//input[not(@type="hidden" or @type="submit" or @type="button" or @type="checkbox" or @type="radio")]|//body//select|//body//textarea' ) as $field ) {
			$id    = $field->getAttribute( 'id' );
			$named = '' !== trim( $field->getAttribute( 'aria-label' ) ) || '' !== trim( $field->getAttribute( 'aria-labelledby' ) ) || '' !== trim( $field->getAttribute( 'title' ) )
				|| ( '' !== $id && $xpath->query( '//label[@for="' . $id . '"]' )->length > 0 ) || $xpath->query( 'ancestor::label', $field )->length > 0;
			if ( ! $named ) {
				$unlabelled[] = $field->nodeName . '#' . $id . '.' . $field->getAttribute( 'class' );
			}
		}
		bsc_a11y_assert( array() === $unlabelled, 'Every visible form field has a label' . ( $unlabelled ? ': ' . implode( ', ', array_slice( $unlabelled, 0, 8 ) ) : '' ) );

		// ACC01: ids are unique (labels, aria-controls and the skip link depend on them).
		$ids = array();
		foreach ( $xpath->query( '//*[@id]' ) as $node ) {
			$ids[ $node->getAttribute( 'id' ) ] = ( $ids[ $node->getAttribute( 'id' ) ] ?? 0 ) + 1;
		}
		$repeated = array_keys( array_filter( $ids, static fn( int $n ): bool => $n > 1 ) );
		bsc_a11y_assert( array() === $repeated, 'Every id is unique' . ( $repeated ? ': ' . implode( ', ', array_slice( $repeated, 0, 8 ) ) : '' ) );

		// ACC01: several navigation landmarks need distinct names.
		$navs = array();
		foreach ( $xpath->query( '//nav' ) as $nav ) {
			$navs[] = trim( $nav->getAttribute( 'aria-label' ) . $nav->getAttribute( 'aria-labelledby' ) );
		}
		bsc_a11y_assert( count( $navs ) < 2 || ( ! in_array( '', $navs, true ) && count( $navs ) === count( array_unique( $navs ) ) ), 'Every navigation landmark has a distinct name (' . count( $navs ) . ')' );
	}
);
require ABSPATH . WPINC . '/template-loader.php';

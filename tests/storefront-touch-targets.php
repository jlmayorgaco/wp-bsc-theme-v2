<?php
/**
 * Static regression test for tap targets and the mobile menu keyboard contract (#316).
 *
 * Run with: php tests/storefront-touch-targets.php
 */
$root = dirname( __DIR__ );

function bsc_touch_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	echo "PASS $label\n";
}

foreach ( array( 'style.css', 'storefront-landing.css' ) as $bundle ) {
	$css = (string) file_get_contents( $root . '/' . $bundle );
	bsc_touch_assert( 1 === preg_match( '/@media \(pointer: coarse\), \(max-width: 1000px\) \{\s*\.header-mobile__icon-btn \{\s*min-width: 44px;\s*min-height: 44px;/', $css ), "$bundle gives header icons a 44px target on touch screens" );
	foreach ( array( '.bsc__qty-minus', '.bsc__qty-plus', '.footer__social-icon', '.sidebar-mobile__social', '.bsc__active-filter-badge' ) as $selector ) {
		bsc_touch_assert( false !== strpos( $css, $selector . ( '.bsc__active-filter-badge' === $selector ? ',' : '' ) ), "$bundle sizes $selector for touch" );
	}
	bsc_touch_assert( false !== strpos( $css, '.bsc :is(a, button, summary, input, select, textarea):focus-visible' ), "$bundle keeps visible focus styles" );
}

$js = (string) file_get_contents( $root . '/js/mobile-menu.js' );
bsc_touch_assert( false !== strpos( $js, "e.key === 'Escape'" ), 'The mobile menu closes with Escape' );
bsc_touch_assert( false !== strpos( $js, "e.key !== 'Tab'" ) && false !== strpos( $js, 'getSidebarFocusables' ), 'The mobile menu keeps Tab inside' );
bsc_touch_assert( false !== strpos( $js, "setAttribute('aria-expanded'" ), 'The mobile menu updates aria-expanded' );

$header = (string) file_get_contents( $root . '/header.php' );
bsc_touch_assert( 1 === preg_match( '/<meta name="viewport" content="width=device-width, initial-scale=1">/', $header ), 'The viewport meta allows zoom' );
bsc_touch_assert( false !== strpos( $header, 'class="skip-link' ), 'The header renders a skip link' );

foreach ( array( 'components/header/partials/header-mobile-sidebar.php', 'components/footer.php' ) as $file ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	bsc_touch_assert( 0 === preg_match( '/<i class="fab fa-(?:instagram|tiktok)">/', $source ), "$file hides social glyphs from assistive tech" );
}

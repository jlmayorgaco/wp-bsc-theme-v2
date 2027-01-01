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

// ACC01: contrast and touch targets found by the local audit.
foreach ( array( 'style.css', 'storefront-landing.css' ) as $bundle ) {
	$css = (string) file_get_contents( $root . '/' . $bundle );
	bsc_touch_assert( false !== strpos( $css, '--color--muted: #6f6f6f;' ) && false === strpos( $css, '--color--muted: #888888;' ), "$bundle uses an AA muted text colour" );
	bsc_touch_assert( 0 === preg_match( '/var\(--color--muted, #888888\)/', $css ), "$bundle has no #888 muted fallback" );
	bsc_touch_assert( false !== strpos( $css, '--color-gray: #6f6f6f;' ), "$bundle darkens the home grey text" );
	bsc_touch_assert( 1 === preg_match( '/\.bsc-analytics-consent__close \{[^}]*width: 44px;[^}]*height: 44px;/', $css ), "$bundle gives the consent close button 44px" );
	bsc_touch_assert( 0 === preg_match( '/\.header-mobile__icon-btn \{[^}]*min-width: 42px;/', $css ), "$bundle keeps header icons at 44px or more" );
}
$style = (string) file_get_contents( $root . '/style.css' );
bsc_touch_assert( 1 === preg_match( '/\.bsc-password-toggle \{[^}]*width: 44px;[^}]*height: 44px;/', $style ), 'The password toggle is 44px' );
bsc_touch_assert( 1 === preg_match( '/#seguimiento > summary \{[^}]*min-height: 44px;/', $style ), 'The contact follow-up summary is 44px tall' );
bsc_touch_assert( 1 === preg_match( '/^\.quantity-btn,\n\.delete-btn \{\n  min-height: 24px;/m', $style ), 'Cart steppers keep 24px with a mouse' );
$app = (string) file_get_contents( $root . '/plugins/bsc-chat/assets/css/app.css' );
bsc_touch_assert( 1 === preg_match( '/\.bsc-app__channel summary \{[^}]*min-block-size: var\(--bsc-app-touch\);/', $app ), 'Panel channel health summaries use the 44px touch size' );
bsc_touch_assert( 1 === preg_match( '/\[data-demo-exit\] \{[^}]*min-height: 44px;/', $app ), 'Panel demo exit button is 44px tall' );
bsc_touch_assert( 0 === preg_match( '/\[data-cancel\] \{[^}]*width: 40px;/', $app ), 'Panel campaign icon buttons are not 40px' );

$front = (string) file_get_contents( $root . '/front-page.php' );
bsc_touch_assert( false === strpos( $front, 'id="Capa_1"' ), 'Home tab icons do not repeat an id' );
bsc_touch_assert( substr_count( $front, '<svg class="tab__icon' ) === preg_match_all( '/<svg class="tab__icon[^>]*aria-hidden="true"/', $front ), 'Home tab icons are hidden from assistive tech' );
$nav = (string) file_get_contents( $root . '/components/header/BSC_HeaderNav.class.php' );
bsc_touch_assert( false !== strpos( $nav, '$this->id . \'_Content\'' ) && 2 === substr_count( $nav, 'aria-label=' ), 'Header nav landmarks have unique ids and labels' );
$swiper = (string) file_get_contents( $root . '/js/swiper-init.js' );
bsc_touch_assert( false !== strpos( $swiper, 'slide.inert = index !== swiper.activeIndex' ), 'Off-screen hero slides are inert' );
$navigation = (string) file_get_contents( $root . '/js/navigation.js' );
bsc_touch_assert( false === strpos( $navigation, "btn.addEventListener('focus', showMenu)" ) && false !== strpos( $navigation, "btn.addEventListener('blur', delayedHideMenu)" ), 'Desktop menu panels do not open on focus and close on blur' );
bsc_touch_assert( 1 === preg_match( '/\.bsc__menu-nav--content \{[^}]*visibility: hidden;/', $style ) && 1 === preg_match( '/\.bsc__menu-nav--content\.visible \{\s*visibility: visible;/', $style ), 'Closed desktop menu panels leave the Tab order' );
$rotator = (string) file_get_contents( $root . '/js/bsc-slider-mobile-hint.js' );
bsc_touch_assert( false !== strpos( $rotator, 'prefers-reduced-motion: reduce' ) && false !== strpos( $rotator, "addEventListener('focusin', pause)" ), 'The home info rotator stops for reduced motion and focus' );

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

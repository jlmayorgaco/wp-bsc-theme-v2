<?php
/**
 * Third-party asset enqueue — Font Awesome & Swiper (served locally).
 * CDN removed for performance and privacy: files copied to vendor/ directory.
 */

/**
 * Font Awesome 6.5.0 — local, served from theme vendor/ directory.
 * The page loads a trimmed stylesheet with only the icons the theme and its plugins use
 * (vendor/fontawesome/bsc-icons.min.css, built by tools/build-fontawesome-subset.js).
 * The full all.min.css stays in the repo as the source for that tool. Webfonts live at
 * vendor/webfonts/ (CSS uses relative ../webfonts/ paths).
 */
function bsc_enqueue_fontawesome() {
	wp_enqueue_style(
		'fontawesome',
		get_template_directory_uri() . '/vendor/fontawesome/bsc-icons.min.css',
		array(),
		bsc_get_asset_version( 'vendor/fontawesome/bsc-icons.min.css' )
	);
}
add_action( 'wp_enqueue_scripts', 'bsc_enqueue_fontawesome' );

/**
 * Swiper 12 — local, served from theme vendor/swiper/ directory.
 * Only loaded on the front page (hero slider).
 */
function bsc_enqueue_swiper_assets() {
	if ( ! is_front_page() ) {
		return;
	}
	wp_enqueue_style(
		'swiper-css',
		get_template_directory_uri() . '/vendor/swiper/swiper-bundle.min.css',
		array(),
		bsc_get_asset_version( 'vendor/swiper/swiper-bundle.min.css' )
	);
	wp_enqueue_script(
		'swiper-js',
		get_template_directory_uri() . '/vendor/swiper/swiper-bundle.min.js',
		array(),
		bsc_get_asset_version( 'vendor/swiper/swiper-bundle.min.js' ),
		true
	);
}
add_action( 'wp_enqueue_scripts', 'bsc_enqueue_swiper_assets' );

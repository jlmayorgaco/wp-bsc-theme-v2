<?php
/** Read-only check of the rendered home page, with BSC_LOCAL_INTEGRATION=1. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

function bsc_home_images_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

// The helper reads the intrinsic size of a theme file and the size suffix of an upload URL.
bsc_home_images_assert( ' width="501" height="116"' === bsc_get_theme_image_size_attrs( 'images/bsc_logo_header.png' ), 'Theme image size comes from the file' );
bsc_home_images_assert( '' === bsc_get_theme_image_size_attrs( 'images/missing-file.png' ), 'A missing theme image adds no attributes' );
bsc_home_images_assert( ' width="400" height="400"' === bsc_get_url_size_attrs( 'https://example.test/wp-content/uploads/2026/11/a-400x400.webp' ), 'Upload size comes from the URL suffix' );
bsc_home_images_assert( '' === bsc_get_url_size_attrs( 'https://example.test/wp-content/uploads/2026/11/a.webp' ), 'An unsized upload URL adds no attributes' );

add_filter( 'wp_using_themes', '__return_true' );
remove_action( 'template_redirect', 'bsc_maybe_render_parking_page', 0 );
add_filter( 'pre_option_woocommerce_coming_soon', static fn() => 'no' );
$_SERVER['REQUEST_URI']    = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
wp();

// The template may exit or flush while rendering: collect every chunk and judge it at shutdown.
$GLOBALS['bsc_home_html'] = '';
ob_start(
	static function ( string $chunk ): string {
		$GLOBALS['bsc_home_html'] .= $chunk;
		return '';
	}
);
register_shutdown_function(
	static function (): void {
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$html = $GLOBALS['bsc_home_html'];
		$ok   = is_front_page();
		bsc_home_images_assert( $ok, 'The request resolved to the front page' );
		preg_match_all( '/<img\b[^>]*>/is', $html, $images );
		bsc_home_images_assert( count( $images[0] ) >= 10, 'The home renders its images (' . count( $images[0] ) . ')' );

		$missing = array();
		foreach ( $images[0] as $tag ) {
			if ( ! preg_match( '/\swidth=["\']?\d+/i', $tag ) || ! preg_match( '/\sheight=["\']?\d+/i', $tag ) ) {
				$missing[] = substr( preg_replace( '/\s+/', ' ', $tag ), 0, 140 );
			}
		}
		echo implode( "\n", $missing ) . ( $missing ? "\n" : '' );
		bsc_home_images_assert( array() === $missing, 'Every home image declares width and height' );
	}
);
require ABSPATH . WPINC . '/template-loader.php';

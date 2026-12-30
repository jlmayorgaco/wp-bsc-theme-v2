<?php
/**
 * Responsive theme image helpers.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalize a theme-relative image path.
 *
 * @param string $relative_path Theme-relative image path.
 * @return string
 */
function bsc_normalize_theme_image_path( string $relative_path ): string {
	return ltrim( str_replace( '\\', '/', $relative_path ), '/' );
}

/**
 * Build a public URL for a theme-relative image.
 *
 * @param string $relative_path Theme-relative image path.
 * @return string
 */
function bsc_get_theme_image_url( string $relative_path ): string {
	return trailingslashit( get_template_directory_uri() ) . bsc_normalize_theme_image_path( $relative_path );
}

/**
 * Build an absolute filesystem path for a theme-relative image.
 *
 * @param string $relative_path Theme-relative image path.
 * @return string
 */
function bsc_get_theme_image_file( string $relative_path ): string {
	return trailingslashit( get_template_directory() ) . bsc_normalize_theme_image_path( $relative_path );
}

/**
 * Get generated responsive variants for a theme image.
 *
 * Expected filenames: image-480w.webp, image-480w.avif, etc.
 *
 * @param string $relative_path Theme-relative source image path.
 * @param string $extension Variant extension.
 * @return array<int, string>
 */
function bsc_get_theme_image_srcset_items( string $relative_path, string $extension ): array {
	$relative_path = bsc_normalize_theme_image_path( $relative_path );
	$path_info     = pathinfo( $relative_path );
	$directory     = $path_info['dirname'] ?? '';
	$filename      = $path_info['filename'] ?? '';
	$source_dir    = dirname( bsc_get_theme_image_file( $relative_path ) );
	$pattern       = $source_dir . DIRECTORY_SEPARATOR . $filename . '-*w.' . $extension;
	$files         = glob( $pattern );

	if ( ! is_array( $files ) || empty( $files ) ) {
		return array();
	}

	$items = array();

	foreach ( $files as $file ) {
		$basename = basename( $file );

		if ( ! preg_match( '/-(\d+)w\.' . preg_quote( $extension, '/' ) . '$/', $basename, $matches ) ) {
			continue;
		}

		$width           = (int) $matches[1];
		$variant_path    = ( '.' === $directory ? '' : trailingslashit( $directory ) ) . $basename;
		$items[ $width ] = esc_url( bsc_get_theme_image_url( $variant_path ) ) . ' ' . $width . 'w';
	}

	ksort( $items, SORT_NUMERIC );

	return array_values( $items );
}

/**
 * Render a responsive theme image with AVIF/WebP sources and an original fallback.
 *
 * @param string               $relative_path Theme-relative source image path.
 * @param string               $alt           Image alt text.
 * @param array<string,string> $attrs         Image attributes.
 * @param string               $sizes         Responsive sizes attribute.
 * @return string
 */
function bsc_get_responsive_theme_image_html( string $relative_path, string $alt = '', array $attrs = array(), string $sizes = '100vw' ): string {
	$relative_path = bsc_normalize_theme_image_path( $relative_path );
	$file          = bsc_get_theme_image_file( $relative_path );
	$attrs         = array_merge(
		array(
			'decoding' => 'async',
		),
		$attrs
	);

	if ( file_exists( $file ) && ( empty( $attrs['width'] ) || empty( $attrs['height'] ) ) ) {
		$dimensions = getimagesize( $file );

		if ( is_array( $dimensions ) ) {
			$attrs['width']  = $attrs['width'] ?? (string) $dimensions[0];
			$attrs['height'] = $attrs['height'] ?? (string) $dimensions[1];
		}
	}

	$attrs['src']   = bsc_get_theme_image_url( $relative_path );
	$attrs['alt']   = $alt;
	$attrs['sizes'] = $sizes;

	$image_attrs = '';

	foreach ( $attrs as $name => $value ) {
		if ( null === $value || false === $value || '' === $name ) {
			continue;
		}

		$image_attrs .= sprintf( ' %s="%s"', esc_attr( $name ), esc_attr( (string) $value ) );
	}

	$avif_srcset = bsc_get_theme_image_srcset_items( $relative_path, 'avif' );
	$webp_srcset = bsc_get_theme_image_srcset_items( $relative_path, 'webp' );

	if ( empty( $avif_srcset ) && empty( $webp_srcset ) ) {
		return '<img' . $image_attrs . '>';
	}

	$html = '<picture>';

	if ( ! empty( $avif_srcset ) ) {
		$html .= sprintf(
			'<source type="image/avif" srcset="%s" sizes="%s">',
			esc_attr( implode( ', ', $avif_srcset ) ),
			esc_attr( $sizes )
		);
	}

	if ( ! empty( $webp_srcset ) ) {
		$html .= sprintf(
			'<source type="image/webp" srcset="%s" sizes="%s">',
			esc_attr( implode( ', ', $webp_srcset ) ),
			esc_attr( $sizes )
		);
	}

	$html .= '<img' . $image_attrs . '>';
	$html .= '</picture>';

	return $html;
}

/**
 * Echo a responsive theme image.
 *
 * @param string               $relative_path Theme-relative source image path.
 * @param string               $alt           Image alt text.
 * @param array<string,string> $attrs         Image attributes.
 * @param string               $sizes         Responsive sizes attribute.
 * @return void
 */
function bsc_responsive_theme_image( string $relative_path, string $alt = '', array $attrs = array(), string $sizes = '100vw' ): void {
	echo bsc_get_responsive_theme_image_html( $relative_path, $alt, $attrs, $sizes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * Build width/height attributes from the intrinsic size of a theme image.
 *
 * Reserves the layout box before the image loads. CSS keeps controlling the
 * rendered size; the attributes only provide the aspect ratio.
 *
 * @param string $relative_path Theme-relative image path.
 * @return string Attribute string with a leading space, or an empty string.
 */
function bsc_get_theme_image_size_attrs( string $relative_path ): string {
	static $cache = array();

	$relative_path = bsc_normalize_theme_image_path( $relative_path );

	if ( ! isset( $cache[ $relative_path ] ) ) {
		$file = bsc_get_theme_image_file( $relative_path );
		$size = is_readable( $file ) ? wp_getimagesize( $file ) : false;

		$cache[ $relative_path ] = ( is_array( $size ) && $size[0] > 0 && $size[1] > 0 )
			? sprintf( ' width="%d" height="%d"', (int) $size[0], (int) $size[1] )
			: '';
	}

	return $cache[ $relative_path ];
}

/**
 * Build width/height attributes from a "-WIDTHxHEIGHT" upload URL suffix.
 *
 * @param string $url Image URL.
 * @return string Attribute string with a leading space, or an empty string.
 */
function bsc_get_url_size_attrs( string $url ): string {
	if ( 1 === preg_match( '/-(\d{2,4})x(\d{2,4})\.[a-z0-9]+(?:\?.*)?$/i', $url, $match ) ) {
		return sprintf( ' width="%d" height="%d"', (int) $match[1], (int) $match[2] );
	}

	return '';
}

<?php
/** Static previews from public, trusted catalog data. No external downloads or request text. */
defined( 'ABSPATH' ) || exit;

/** Prefer medium local files. Never pass a remote URL to the GD decoder. */
function bsc_social_cover_source( int $id ): string {
	if ( $id ) {
		$path = get_attached_file( $id );
		$size = image_get_intermediate_size( $id, 'medium_large' );
		if ( $path && ! empty( $size['file'] ) ) {
			$scaled = dirname( $path ) . '/' . wp_basename( $size['file'] );
			if ( ! wp_is_stream( $scaled ) && is_file( $scaled ) ) {
				$path = $scaled;
			}
		}
		if ( $path && ! wp_is_stream( $path ) && is_readable( $path ) && is_file( $path ) ) {
			return $path;
		}
	}
	return get_template_directory() . '/images/bsc_profile_logo.png';
}

function bsc_social_card_lines( string $title, string $font, int $size, int $width ): array {
	$line  = '';
	$lines = array();
	foreach ( preg_split( '/\s+/u', trim( $title ) ) as $word ) {
		$next = trim( $line . ' ' . $word );
		$box  = imagettfbbox( $size, 0, $font, $next );
		if ( $box[2] - $box[0] > $width && $line ) {
			$lines[] = $line;
			$line = $word;
		} else {
			$line = $next;
		}
	}
	$lines[] = $line;
	return $lines;
}

/** One immutable 1200 x 630 JPEG per title, label and source revision. */
function bsc_social_card( string $title, string $label, int $attachment ): string {
	if ( ! function_exists( 'imagettftext' ) || ! function_exists( 'imagejpeg' ) || ! function_exists( 'imagecreatefromstring' ) ) {
		return '';
	}
	$font   = get_template_directory() . '/fonts/Lato-Bold.ttf';
	$file   = bsc_social_cover_source( $attachment );
	$upload = wp_get_upload_dir();
	if ( ! empty( $upload['error'] ) || ! is_readable( $font ) || ! is_readable( $file ) ) {
		return '';
	}
	$title = trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$label = trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	$key = md5( wp_json_encode( array( 'v1', $title, $label, $attachment, wp_basename( $file ), filemtime( $file ) ) ) );
	$dir = $upload['basedir'] . '/bsc-social';
	$path = $dir . '/' . $key . '.jpg';
	$url  = $upload['baseurl'] . '/bsc-social/' . $key . '.jpg';
	if ( is_file( $path ) ) {
		return $url;
	}
	$size = wp_getimagesize( $file );
	if ( ! $size || $size[0] * $size[1] > 6000000 || filesize( $file ) > 8388608 || ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
		return '';
	}
	// A damaged or unsupported product image must not break wp_head.
	$photo = @imagecreatefromstring( file_get_contents( $file ) );
	if ( ! $photo ) {
		return '';
	}
	$canvas = imagecreatetruecolor( 1200, 630 );
	$ink    = imagecolorallocate( $canvas, 45, 34, 53 );
	$rose   = imagecolorallocate( $canvas, 140, 46, 81 );
	$paper  = imagecolorallocate( $canvas, 255, 255, 255 );
	imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 255, 235, 239 ) );
	imagefilledrectangle( $canvas, 664, 0, 1199, 629, $paper );
	$scale = min( 478 / $size[0], 518 / $size[1] );
	$w = (int) round( $scale * $size[0] );
	$h = (int) round( $scale * $size[1] );
	imagecopyresampled( $canvas, $photo, 932 - intdiv( $w, 2 ), 315 - intdiv( $h, 2 ), 0, 0, $w, $h, $size[0], $size[1] );
	imagettftext( $canvas, 24, 0, 65, 98, $rose, $font, 'Bubbles Skin Care' );
	imagefilledrectangle( $canvas, 65, 133, 141, 139, $rose );
	foreach ( array( array( $title, 38, 4, 320, $ink ), array( $label, 22, 2, 525, $rose ) ) as list( $text, $pt, $limit, $middle, $color ) ) {
		do {
			$lines = bsc_social_card_lines( $text, $font, $pt, 535 );
			$fits = count( $lines ) <= $limit;
			foreach ( $lines as $line ) {
				$fits = $fits && imagettfbbox( $pt, 0, $font, $line )[2] <= 540;
			}
			if ( $fits ) {
				break;
			}
			$pt -= 2;
		} while ( $pt >= 14 );
		if ( ! $fits ) {
			return '';
		}
		$step = (int) round( $pt * 1.65 );
		$y = $middle - intdiv( $step * ( count( $lines ) - 1 ), 2 ) + intdiv( $pt, 2 );
		foreach ( $lines as $line ) {
			imagettftext( $canvas, $pt, 0, 65, $y, $color, $font, $line );
			$y += $step;
		}
	}
	$tmp = $path . '.' . wp_generate_password( 10, false ) . '.tmp';
	if ( imagejpeg( $canvas, $tmp, 89 ) && is_file( $tmp ) && filesize( $tmp ) && @rename( $tmp, $path ) ) {
		return $url;
	}
	if ( is_file( $tmp ) ) {
		wp_delete_file( $tmp );
	}
	return is_file( $path ) ? $url : '';
}

/** Manual category images win. Otherwise choose from this category's current public catalog. */
function bsc_social_category_attachment( WP_Term $term ): int {
	$id = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
	if ( $id ) {
		return $id;
	}
	$visibility = wc_get_product_visibility_term_ids();
	$ids = get_posts( array(
		'post_type' => 'product', 'post_status' => 'publish', 'has_password' => false,
		'fields' => 'ids', 'numberposts' => 1, 'orderby' => array( 'menu_order' => 'ASC', 'ID' => 'ASC' ),
		'tax_query' => array(
			array( 'taxonomy' => 'product_cat', 'terms' => array( $term->term_id ) ),
			array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array( $visibility['exclude-from-catalog'] ), 'operator' => 'NOT IN' ),
		),
		'meta_query' => array(
			bsc_catalog_sellable_meta_clause(),
			array( 'key' => '_thumbnail_id', 'compare' => '>', 'value' => 0, 'type' => 'NUMERIC' ),
			array(
				'relation' => 'OR',
				array( 'key' => '_bsc_product_archived', 'compare' => 'NOT EXISTS' ),
				array( 'key' => '_bsc_product_archived', 'value' => '1', 'compare' => '!=' ),
			),
		),
	) );
	return $ids ? (int) get_post_thumbnail_id( $ids[0] ) : 0;
}

/** Generate only public cards. Keep the native product images in catalog, schema and feeds. */
function bsc_social_preview( ?WC_Product $product, ?array $choice ): string {
	if ( is_preview() || is_paged() || bsc_seo_should_noindex() ) {
		return '';
	}
	if ( $product && 'publish' === $product->get_status() ) {
		return bsc_social_card( $product->get_name(), $choice['label'] ?? 'Tienda en línea · Colombia', (int) $product->get_image_id() );
	}
	if ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			return bsc_social_card( bsc_get_product_category_display_name( $term ), ( bsc_seo_category_section( $term ) ?: 'Belleza coreana' ) . ' · Colombia', bsc_social_category_attachment( $term ) );
		}
	}
	if ( is_page( 'contact-us' ) && 'publish' === get_post_status( get_queried_object_id() ) ) {
		return bsc_social_card( 'Showroom de skincare coreano en Bogotá', 'Visitas con cita · Retiro confirmado', (int) get_post_thumbnail_id( get_queried_object_id() ) );
	}
	return '';
}

/** Advertise the file WordPress actually served, including fallback image sizes. */
add_filter( 'site_icon_meta_tags', static function ( array $tags ): array {
	$id = (int) get_option( 'site_icon' );
	if ( ! $id ) {
		return $tags;
	}
	foreach ( $tags as $i => $tag ) {
		if ( ! preg_match( '/sizes="(\d+)x\d+"/', $tag, $match ) ) {
			continue;
		}
		$px = (int) $match[1];
		$image = wp_get_attachment_image_src( $id, array( $px, $px ) );
		if ( $image && str_contains( $tag, esc_url( $image[0] ) ) ) {
			$tags[ $i ] = str_replace( $match[0], sprintf( 'sizes="%dx%d"', $image[1], $image[2] ), $tag );
		}
	}
	return $tags;
} );

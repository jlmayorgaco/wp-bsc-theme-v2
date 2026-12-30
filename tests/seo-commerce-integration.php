<?php
/** Local checks of real permutations, links and serialized HTML. No external services or orders. */
if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(localhost|127\.0\.0\.1)(:\d+)?$/D', DB_HOST ) ) {
	exit( 2 );
}

function bsc_path_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}

function bsc_path_query( array $args ): void {
	$query = new WP_Query();
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = $query;
	$query->query( $args + array( 'posts_per_page' => 1, 'no_found_rows' => true ) );
	if ( $query->have_posts() ) {
		$query->the_post();
	}
}

function bsc_path_output( callable $render ): string {
	ob_start();
	$render();
	return (string) ob_get_clean();
}

$terms = get_terms( apply_filters( 'wp_sitemaps_taxonomies_query_args', array( 'hide_empty' => true ), 'product_cat' ) + array( 'taxonomy' => 'product_cat' ) );
$by_url = array();
$parents = array();
foreach ( $terms as $term ) {
	$by_url[ get_term_link( $term ) ] = $term;
	$parents[ $term->parent ] = true;
}
$_GET = array();
$found = array();
$queue = array( 0 );
while ( $queue ) {
	$parent = array_shift( $queue );
	bsc_path_query( $parent ? array( 'product_cat' => $found[ $parent ]->slug ) : array( 'post_type' => 'product' ) );
	$html = bsc_path_output( 'bsc_catalog_render_paths' );
	preg_match_all( '/href="([^"]+)"/', $html, $matches );
	foreach ( $matches[1] as $url ) {
		$next = $by_url[ html_entity_decode( $url ) ] ?? null;
		if ( $next && ! isset( $found[ $next->term_id ] ) ) {
			$found[ $next->term_id ] = $next;
			if ( isset( $parents[ $next->term_id ] ) ) {
				$queue[] = $next->term_id;
			}
		}
	}
}
bsc_path_check( $found && count( $found ) === count( $by_url ), count( $found ) . '/' . count( $by_url ) . ' sitemap categories reachable through shop links' );
$_GET['min_price'] = '1';
bsc_path_check( bsc_seo_should_noindex() && '' === bsc_path_output( 'bsc_catalog_render_paths' ), 'Filtered results keep noindex' );
$_GET = array();

$choice = null;
$checked = 0;
foreach ( wc_get_products( array( 'limit' => -1, 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock' ) ) as $item ) {
	if ( 'hidden' === $item->get_catalog_visibility() || '1' === (string) $item->get_meta( '_bsc_product_archived' ) || post_password_required( $item->get_id() ) ) {
		continue;
	}
	$description = bsc_seo_product_summary( $item );
	if ( ! $description || str_ends_with( $description, '...' ) ) {
		throw new RuntimeException( 'Incomplete description ' . $item->get_id() );
	}
	++$checked;
	if ( ! $choice ) {
		$choices = bsc_shopping_choices( $item );
		if ( $choices && $item->get_image_id() ) {
			$choice = reset( $choices );
			$id     = $item->get_id();
		}
	}
}
bsc_path_check( $checked > 0 && $choice, "$checked product summaries and at least one public choice" );
bsc_path_query( array( 'p' => $id, 'post_type' => 'product' ) );
$parent = bsc_seo_get_canonical_url();
$base = bsc_path_output( 'bsc_seo_output_meta_tags' );
$_GET = array( 'bsc_option' => $choice['key'], 'utm_source' => 'qa' );
$tags = bsc_path_output( 'bsc_seo_output_meta_tags' );
bsc_path_check( str_contains( $tags, 'rel="canonical" href="' . esc_url( $parent ) . '"' ) && str_contains( $tags, 'property="og:url" content="' . esc_url( $choice['url'] ) . '"' ) && ! str_contains( $tags, 'utm_source' ), 'Choice is shareable and canonical stays on parent' );
bsc_path_check( str_contains( $tags, 'og:image:alt' ) && str_contains( $tags, 'twitter:image:alt' ) && str_contains( $tags, esc_attr( $choice['label'] ) ), 'Social description and selected option' );
if ( function_exists( 'imagettftext' ) && function_exists( 'imagejpeg' ) ) {
	preg_match( '/property="og:image" content="([^"]+)"/', $tags, $image );
	$file = wp_get_upload_dir()['basedir'] . '/bsc-social/' . wp_basename( $image[1] );
	$size = is_file( $file ) ? wp_getimagesize( $file ) : array();
	bsc_path_check( ! str_contains( $base, $image[1] ) && 1200 === ( $size[0] ?? 0 ) && 630 === $size[1] && 'image/jpeg' === $size['mime'], 'Validated distinct JPEG for selected presentation' );
}
$_GET = array( 'bsc_option' => 'not-a-key' );
bsc_path_check( $base === bsc_path_output( 'bsc_seo_output_meta_tags' ), 'Invalid option falls back to parent, without arbitrary input' );

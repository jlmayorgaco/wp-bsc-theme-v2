<?php
/**
 * CAP-05: conservar las visitas que llegan a categorías con un slug antiguo o con otra jerarquía.
 *
 * - Slug renombrado: al editar una categoría se guarda el slug anterior. Una visita al slug
 *   antiguo que hoy daría 404 recibe un 301 al enlace vigente de esa misma categoría.
 * - Categoría movida o enlace plano (`/product-category/{slug}/`): WordPress ya la resuelve por el
 *   último segmento y sirve una copia con otra URL. Se consolida con un 301 al enlace vigente.
 *
 * Siempre un solo salto al enlace calculado en ese momento, nunca a una página genérica.
 * Se conservan la página del listado y los parámetros de campaña. Un slug que vuelve a usarse
 * deja de redirigir, así que no hay cadenas ni bucles.
 *
 * Los productos renombrados ya los atiende WordPress con `_wp_old_slug`.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_TERM_OLD_SLUG_META  = '_bsc_old_slug';
const BSC_TERM_OLD_SLUG_LIMIT = 10;

$GLOBALS['bsc_term_slug_before'] = array();

/** Slug anterior a la edición. */
function bsc_term_capture_slug( $term_id, $taxonomy ): void {
	if ( 'product_cat' !== $taxonomy ) {
		return;
	}
	$term = get_term( (int) $term_id, 'product_cat' );
	if ( $term instanceof WP_Term ) {
		$GLOBALS['bsc_term_slug_before'][ (int) $term_id ] = $term->slug;
	}
}
add_action( 'edit_terms', 'bsc_term_capture_slug', 10, 2 );

/**
 * Guarda el slug anterior en la categoría editada. Un slug solo puede apuntar a una categoría y
 * deja de ser antiguo cuando una categoría vuelve a usarlo.
 */
function bsc_term_remember_old_slug( $term_id ): void {
	$term_id = (int) $term_id;
	$term    = get_term( $term_id, 'product_cat' );
	if ( ! $term instanceof WP_Term ) {
		return;
	}
	// El slug vigente nunca es antiguo, ni de esta ni de otra categoría.
	delete_metadata( 'term', 0, BSC_TERM_OLD_SLUG_META, $term->slug, true );

	$old = (string) ( $GLOBALS['bsc_term_slug_before'][ $term_id ] ?? '' );
	unset( $GLOBALS['bsc_term_slug_before'][ $term_id ] );
	if ( '' === $old || $old === $term->slug || get_term_by( 'slug', $old, 'product_cat' ) ) {
		return;
	}
	delete_metadata( 'term', 0, BSC_TERM_OLD_SLUG_META, $old, true );
	add_term_meta( $term_id, BSC_TERM_OLD_SLUG_META, $old );

	$kept = get_term_meta( $term_id, BSC_TERM_OLD_SLUG_META );
	if ( count( $kept ) > BSC_TERM_OLD_SLUG_LIMIT ) {
		foreach ( array_slice( $kept, 0, count( $kept ) - BSC_TERM_OLD_SLUG_LIMIT ) as $drop ) {
			delete_term_meta( $term_id, BSC_TERM_OLD_SLUG_META, $drop );
		}
	}
}
add_action( 'edited_product_cat', 'bsc_term_remember_old_slug', 10, 1 );
add_action( 'created_product_cat', 'bsc_term_remember_old_slug', 10, 1 );

/** Categoría que tuvo ese slug, o null si no hay una sola. */
function bsc_term_by_old_slug( string $slug ): ?WP_Term {
	$slug = sanitize_title( $slug );
	if ( '' === $slug ) {
		return null;
	}
	$terms = get_terms( array(
		'taxonomy'   => 'product_cat',
		'hide_empty' => false,
		'number'     => 2,
		'meta_query' => array( array( 'key' => BSC_TERM_OLD_SLUG_META, 'value' => $slug ) ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Only on 404 under the category base.
	) );
	return is_array( $terms ) && 1 === count( $terms ) && $terms[0] instanceof WP_Term ? $terms[0] : null;
}

function bsc_category_base(): string {
	$base = function_exists( 'wc_get_permalink_structure' ) ? (string) wc_get_permalink_structure()['category_rewrite_slug'] : 'product-category';
	return trim( $base, '/' );
}

/**
 * Destino de un 301 para una ruta pedida, o '' si no corresponde.
 *
 * @param string $request Ruta relativa sin barras extremas ($wp->request).
 * @param string $query   Cadena de consulta original, sin el signo de interrogación.
 */
function bsc_category_redirect_target( string $request, string $query, bool $not_found, ?WP_Term $current ): string {
	$base = bsc_category_base();
	if ( '' === $base || ! preg_match( '#^' . preg_quote( $base, '#' ) . '/(.+?)(?:/page/([0-9]+))?$#D', strtolower( rawurldecode( $request ) ), $m ) ) {
		return '';
	}
	$path = trim( $m[1], '/' );
	$page = isset( $m[2] ) ? (int) $m[2] : 0;
	if ( $not_found ) {
		$term = bsc_term_by_old_slug( basename( $path ) );
	} else {
		$term = $current;
	}
	if ( ! $term instanceof WP_Term || 'product_cat' !== $term->taxonomy ) {
		return '';
	}
	$link = get_term_link( $term );
	if ( ! is_string( $link ) || '' === $link ) {
		return '';
	}
	$canonical = trim( strtolower( rawurldecode( (string) wp_parse_url( $link, PHP_URL_PATH ) ) ), '/' );
	$home      = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
	if ( '' !== $home && str_starts_with( $canonical, $home . '/' ) ) {
		$canonical = substr( $canonical, strlen( $home ) + 1 );
	}
	if ( $canonical === $base . '/' . $path ) {
		return '';
	}
	if ( $page > 1 ) {
		$link = trailingslashit( $link ) . user_trailingslashit( 'page/' . $page, 'paged' );
	}
	if ( '' !== $query ) {
		$link .= '?' . $query;
	}
	return $link;
}

function bsc_category_redirect(): void {
	if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) || is_feed() || is_admin() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compared to fixed methods.
		return;
	}
	$not_found = is_404();
	$current   = null;
	if ( ! $not_found ) {
		if ( ! is_product_category() ) {
			return;
		}
		$object  = get_queried_object();
		$current = $object instanceof WP_Term ? $object : null;
	}
	$query  = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Appended verbatim to a same-site URL built by WordPress.
	$target = bsc_category_redirect_target( trim( (string) ( $GLOBALS['wp']->request ?? '' ), '/' ), $query, $not_found, $current );
	if ( '' !== $target ) {
		wp_safe_redirect( $target, 301 );
		exit;
	}
}
add_action( 'template_redirect', 'bsc_category_redirect', 2 );

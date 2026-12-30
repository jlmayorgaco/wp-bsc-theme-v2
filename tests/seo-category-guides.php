<?php
/** Standalone tests for the editorial defaults. */
define( 'ABSPATH', __DIR__ );
class WP_Term {
	public $term_id = 1;
	public $description = '';
	public $slug = 'sk-tipo-piel-grasa';
	public $parent = 0;
}
$term = new WP_Term();
$fields = array();
$paged = false;
function add_action() {}
function add_filter() {}
function remove_action() {}
function is_search() { return false; }
function is_404() { return false; }
function is_front_page() { return false; }
function is_home() { return false; }
function is_singular() { return false; }
function is_paged() { return $GLOBALS['paged']; }
function is_product_category() { return true; }
function get_queried_object() { return $GLOBALS['term']; }
function get_term_meta( $id, $name ) { return $GLOBALS['fields'][ $name ] ?? ''; }
function get_bloginfo() { return 'Bubbles'; }
function bsc_get_product_category_display_name() { return 'Otros'; }
function get_term_link( $slug, $taxonomy ) { return $GLOBALS['missing'] ? false : '/catalogo/' . $slug . '/'; }
function is_wp_error( $value ) { return false === $value; }
function wp_unslash( $s ) { return $s; }
function sanitize_key( $s ) { return $s; }
function wpautop( $s ) { return $s; }
function wp_kses_post( $s ) { return $s; }
function esc_url( $s ) { return $s; }
function esc_html( $s ) { return $s; }
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }

require __DIR__ . '/../inc/seo/meta.php';
function content_for_test() {
	ob_start();
	bsc_seo_render_product_category_content( get_queried_object() );
	return ob_get_clean();
}
function expect_guide( $condition ) {
	if ( ! $condition ) {
		throw new RuntimeException( 'Fallo en la línea ' . debug_backtrace()[0]['line'] );
	}
}
expect_guide( str_contains( bsc_seo_get_current_title(), 'piel grasa en Colombia' ) );
expect_guide( str_contains( bsc_seo_get_current_description(), 'texturas' ) );
expect_guide( '' === content_for_test() );
$term->slug = 'sk-rutina-s10-protectores-solares-crema';
$term->description = 'Descripción de la tienda';
expect_guide( str_contains( bsc_seo_get_current_title(), 'Protectores solares coreanos' ) );
expect_guide( bsc_seo_get_current_description() === $term->description );
expect_guide( '' === content_for_test() );
$paged = true;
expect_guide( '' === content_for_test() );
$paged = false;
$_GET['min_price'] = '1000';
expect_guide( '' === content_for_test() );
$_GET = array( 'utm_source' => 'instagram' );
expect_guide( '' === content_for_test() );
$fields = array( 'bsc_seo_bottom_copy' => 'Manual', 'bsc_seo_title' => 'Título', 'bsc_seo_description' => 'Texto' );
expect_guide( bsc_seo_get_current_title() === 'Título' && bsc_seo_get_current_description() === 'Texto' );
expect_guide( str_contains( content_for_test(), 'Manual' ) && ! str_contains( content_for_test(), 'sérum' ) );
$fields = array();
$term->slug = 'sk-marca-round-lab';
$term->description = '';
expect_guide( str_contains( bsc_seo_get_current_title(), 'Round Lab en Colombia' ) );
expect_guide( str_contains( content_for_test(), 'Dokdo' ) );
$paged = true;
expect_guide( '' === content_for_test() );
$paged = false;
$term->slug = 'otra';
$fields = array();
expect_guide( '' === content_for_test() && 'Otros | Bubbles' === bsc_seo_get_current_title() );
echo "OK. Guías de categorías y prioridad editorial.\n";

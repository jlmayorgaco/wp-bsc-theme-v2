<?php
/** Render the theme's real carousel and invitation with local, fixed-time fixtures. */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'BSC_OFFER_ENDS_META', '_bsc_offer_ends_at' );
function get_template_directory() { return dirname( __DIR__, 2 ); }
function get_template_directory_uri() { return '/theme'; }
function add_action() {}
function add_filter() {}
function apply_filters( $hook, $value ) { return $value; }
function wp_cache_add_non_persistent_groups() {}
function get_option( $key ) { return 'bsc_first_purchase_offer_enabled' === $key; }
function is_admin() { return false; }
function is_feed() { return false; }
function is_page_template() { return false; }
function is_user_logged_in() { return false; }
function get_privacy_policy_url() { return '/privacy/'; }
function esc_attr( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return esc_attr( $s ); }
function esc_url( $s ) { return esc_attr( $s ); }
function get_post_thumbnail_id( $post ) { return $post->ID; }
function _prime_post_caches() {}
function wp_reset_postdata() {}
function get_the_ID() { return $GLOBALS['slide_id']; }
function get_the_title() { return 2 === get_the_ID() ? 'Bubble Points' : 'Oferta ' . get_the_ID(); }
function get_post_meta( $id, $key ) {
	return match ( $key ) {
		BSC_OFFER_ENDS_META  => 1800000000 + ( $id - 1 ) * 60,
		'_slide_button_text' => 'Ver ' . $id,
		'_slide_button_link' => '/shop/',
		default              => '',
	};
}
function bsc_home_slide_images( $id ) { return array( $id, $id ); }
function wp_get_attachment_image( $id, $size, $icon, $attributes ) {
	return sprintf( '<img width="1440" height="700" src="/%d.svg" loading="%s" fetchpriority="%s" alt="%s">', $id, $attributes['loading'], $attributes['fetchpriority'], esc_attr( $attributes['alt'] ) );
}
function bsc_workshops_slide_cta( $text, $link ) { return array( $text, $link ); }
function bsc_home_slides_query() {
	return new class {
		public array $posts;
		private int $index = 0;
		public function __construct() {
			$this->posts = array_map( static fn( $id ) => (object) array( 'ID' => $id ), range( 1, 5 ) );
		}
		public function have_posts() { return $this->index < count( $this->posts ); }
		public function the_post() { $GLOBALS['slide_id'] = $this->posts[ $this->index++ ]->ID; }
	};
}
require get_template_directory() . '/components/swiper.php';
require get_template_directory() . '/inc/first-purchase-offer.php';
bsc_fpo_render_inline();
bsc_fpo_render_bar();

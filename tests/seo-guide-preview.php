<?php
/** Isolated template and link checks, without modifying any WordPress posts. */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ );
class WP_Post {
	public function __construct( public int $ID, public int $post_parent, public string $post_status, public string $post_password = '' ) {}
}
const OBJECT = 'OBJECT';
$parent = new WP_Post( 1, 0, 'draft' );
$child  = new WP_Post( 2, 1, 'draft' );
$editor = false;
$preview = false;
$role = 'index';
function is_page() { return true; }
function is_preview() { return $GLOBALS['preview']; }
function get_queried_object() { return $GLOBALS['child']; }
function get_post_status( $id ) { return $GLOBALS['parent']->post_status; }
function post_password_required( $id = null ) { return '' !== $GLOBALS[ $id ? 'parent' : 'child' ]->post_password; }
function get_post_meta( $id, $key, $single ) { return 1 === $id ? $GLOBALS['role'] : ''; }
function current_user_can( $action, $id ) { return $GLOBALS['editor']; }
function get_page_by_path( $path, $format, $types ) { return $GLOBALS[ 'blog' === $path ? 'parent' : 'child' ]; }
function get_permalink( $page ) { return 1 === $page->ID ? '/blog/' : '/blog/test/'; }
function add_filter( $hook, $callback ) {}
function add_action( $hook, $callback ) {}
require dirname( __DIR__ ) . '/inc/seo/guides.php';

function check_guide_visibility( string $kind, string $url, string $label ): void {
	if ( bsc_guide_kind() !== $kind || bsc_guide_url( 'blog/test' ) !== $url ) {
		throw new RuntimeException( $label );
	}
	echo "PASS $label\n";
}
check_guide_visibility( '', '', 'Anonymous request cannot select a draft index' );
$preview = true;
check_guide_visibility( '', '', 'A preview parameter grants no permission' );
$editor = true;
check_guide_visibility( 'article', '', 'Editor preview works before the index is published' );
$preview = false;
check_guide_visibility( 'article', '', 'An editor opening a draft by page ID gets the template' );
$parent->post_password = 'fixture';
check_guide_visibility( '', '', 'Password-protected parent' );
$parent->post_password = '';
$parent->post_status = 'trash';
check_guide_visibility( '', '', 'Trashed parent' );
$parent->post_status = 'draft';
$child->post_status = 'publish';
$editor = false;
check_guide_visibility( '', '', 'A published child does not expose a draft index' );
$parent->post_status = 'publish';
check_guide_visibility( 'article', '/blog/test/', 'Public article with a public index' );
$role = '';
check_guide_visibility( '', '', 'Unrelated pages keep the default template' );

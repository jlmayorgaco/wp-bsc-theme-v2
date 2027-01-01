<?php
/**
 * Explicit provisioning only, never triggered by a page view or a deploy.
 * On the local fixture: BSC_LOCAL_INTEGRATION=1 php tools/seo/install-guides.php publish
 * On WordPress: wp eval-file /private/path/install-guides.php draft|publish
 * Editorial batch #351: draft demanda (no bulk publication).
 */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) && '1' === getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	require dirname( __DIR__, 5 ) . '/wp-load.php';
	$args = array_slice( $argv, 1 );
	if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(localhost|127\.0\.0\.1)(:\d+)?$/D', DB_HOST ) ) {
		exit( 2 );
	}
}
if ( ! defined( 'ABSPATH' ) || ! in_array( $args[0] ?? '', array( 'draft', 'publish' ), true ) ) {
	exit( 3 );
}
$mode = $args[0];
if ( 'publish' === $mode && ! function_exists( 'bsc_guide_kind' ) ) {
	throw new RuntimeException( 'Primero publica y valida la plantilla de guías.' );
}
$copy = require __DIR__ . '/guide-copy.php';
if ( isset( $args[1] ) ) {
	if ( 'demanda' !== $args[1] || 'draft' !== $mode || count( $args ) !== 2 ) {
		throw new RuntimeException( 'El lote editorial solo admite draft demanda.' );
	}
	$copy = array( 'blog' => $copy['blog'] ) + ( require __DIR__ . '/guide-drafts.php' );
}
$planned = array();
foreach ( $copy as $slug => list( $title, $intro, $body ) ) {
	$role = array( 'blog' => 'index', 'asesoria-skincare' => 'service' )[ $slug ] ?? 'article';
	$path = 'article' === $role ? "blog/$slug" : $slug;
	$existing = get_page_by_path( $path, OBJECT, array( 'page', 'attachment' ) );
	if ( $existing && ( 'page' !== $existing->post_type || $path !== get_post_meta( $existing->ID, '_bsc_guide_path', true ) ) ) {
		throw new RuntimeException( 'Revisa la ruta existente antes de continuar. ' . $path );
	}
	$body = preg_replace_callback( '/\{cat:([a-z0-9-]+)\}/', static function ( $match ) {
		$link = get_term_link( $match[1], 'product_cat' );
		if ( is_wp_error( $link ) ) {
			throw new RuntimeException( 'Falta la categoría ' . $match[1] );
		}
		return esc_url( $link );
	}, $body );
	$planned[ $slug ] = compact( 'title', 'intro', 'body', 'path', 'role', 'existing' );
}
foreach ( $planned as $slug => $plan ) {
	$existing = $plan['existing'];
	if ( $existing ) {
		$id = $existing->ID;
		// Never overwrite edits, intentionally hidden pages or an unrelated draft.
		if ( 'publish' === $mode && 'draft' === $existing->post_status && '1' === get_post_meta( $id, '_bsc_guide_pending', true ) ) {
			$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( $result->get_error_message() );
			}
			delete_post_meta( $id, '_bsc_guide_pending' );
		}
	} else {
		$meta = array( '_bsc_guide_path' => $plan['path'], '_bsc_seo_description' => $plan['intro'] );
		if ( 'article' !== $plan['role'] ) {
			$meta['_bsc_guide_root'] = $plan['role'];
		}
		if ( 'draft' === $mode ) {
			$meta['_bsc_guide_pending'] = '1';
		}
		$id = wp_insert_post( wp_slash( array(
			'post_type' => 'page', 'post_status' => $mode, 'post_name' => $slug,
			'post_parent' => 'article' === $plan['role'] ? $blog_id : 0,
			'post_title' => $plan['title'], 'post_excerpt' => $plan['intro'],
			'post_content' => $plan['body'], 'comment_status' => 'closed', 'ping_status' => 'closed',
			'meta_input' => $meta,
		) ), true );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
	}
	if ( 'blog' === $slug ) {
		$blog_id = $id;
	}
	if ( get_page_uri( $id ) !== $plan['path'] || ( 'publish' === $mode && 'publish' !== get_post_status( $id ) ) ) {
		throw new RuntimeException( 'Verifica la ruta y el estado de ' . $plan['path'] );
	}
	echo get_post_status( $id ) . ' ' . $id . ' ' . get_page_uri( $id ) . "\n";
}

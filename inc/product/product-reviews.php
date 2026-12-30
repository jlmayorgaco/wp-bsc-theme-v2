<?php
/**
 * Product reviews behind a switch in BSC → Configuración.
 *
 * Off (the default): no form, no hearts and no rating in structured data, as before.
 * On: only customers who bought the product may write a review; every review waits
 * for approval, and ratings show only once at least one review is approved.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Whether the store shows and accepts product reviews. */
function bsc_product_reviews_enabled(): bool {
	return (bool) get_option( 'bsc_reviews_enabled', 0 );
}

/** Whether a user bought the product, so their review can be published. */
function bsc_product_review_author_is_buyer( int $product_id, int $user_id ): bool {
	if ( $user_id <= 0 || ! function_exists( 'wc_customer_bought_product' ) ) {
		return false;
	}
	$user = get_userdata( $user_id );

	return $user instanceof WP_User && wc_customer_bought_product( $user->user_email, $user_id, $product_id );
}

// With the switch off, ratings read as zero on the storefront, so cards and schema stay as they were.
foreach ( array( 'woocommerce_product_get_average_rating', 'woocommerce_product_get_review_count' ) as $bsc_rating_hook ) {
	add_filter(
		$bsc_rating_hook,
		static function ( $value ) {
			return bsc_product_reviews_enabled() || ( is_admin() && ! wp_doing_ajax() ) ? $value : 0;
		},
		20
	);
}
unset( $bsc_rating_hook );

// Closed comments also make wp-comments-post.php reject a review sent directly.
add_filter( 'comments_open', 'bsc_product_reviews_comments_open', 20, 2 );
function bsc_product_reviews_comments_open( $open, $post_id ) {
	return 'product' === get_post_type( $post_id ) ? bsc_product_reviews_enabled() : $open;
}

// Only buyers, with a rating, signed in.
add_filter( 'preprocess_comment', 'bsc_product_reviews_require_buyer', 5 );
function bsc_product_reviews_require_buyer( array $comment ): array {
	$product_id = (int) ( $comment['comment_post_ID'] ?? 0 );
	if ( 'product' !== get_post_type( $product_id ) ) {
		return $comment;
	}
	if ( ! bsc_product_reviews_enabled() ) {
		wp_die( esc_html( 'Las opiniones no están disponibles.' ), '', array( 'response' => 403, 'back_link' => true ) );
	}
	if ( ! bsc_product_review_author_is_buyer( $product_id, get_current_user_id() ) ) {
		wp_die( esc_html( 'Solo quienes compraron este producto pueden opinar.' ), '', array( 'response' => 403, 'back_link' => true ) );
	}
	$nonce = is_string( $_POST['bsc_review_nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['bsc_review_nonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'bsc_review_' . $product_id ) ) {
		wp_die( esc_html( 'Vuelve a cargar la ficha antes de enviar tu opinión.' ), '', array( 'response' => 403, 'back_link' => true ) );
	}
	$rating = $_POST['rating'] ?? '';
	if ( ! is_scalar( $rating ) || ! preg_match( '/^[1-5]$/D', (string) $rating ) ) {
		wp_die( esc_html( 'Elige de 1 a 5 corazones.' ), '', array( 'response' => 400, 'back_link' => true ) );
	}
	$comment['comment_type'] = 'review';

	return $comment;
}

// Every review waits for a person to approve it.
add_filter( 'pre_comment_approved', 'bsc_product_reviews_hold_for_moderation', 20, 2 );
function bsc_product_reviews_hold_for_moderation( $approved, array $comment ) {
	if ( is_wp_error( $approved ) ) {
		return $approved;
	}
	if ( 'product' === get_post_type( (int) ( $comment['comment_post_ID'] ?? 0 ) ) && 'spam' !== $approved && 'trash' !== $approved ) {
		return 0;
	}

	return $approved;
}

// Return to the review section with a confirmation instead of the comment anchor.
add_filter( 'comment_post_redirect', 'bsc_product_reviews_redirect', 20, 2 );
function bsc_product_reviews_redirect( string $location, WP_Comment $comment ): string {
	if ( 'product' !== get_post_type( (int) $comment->comment_post_ID ) ) {
		return $location;
	}

	return add_query_arg( 'bsc_review', 'pendiente', get_permalink( (int) $comment->comment_post_ID ) ) . '#bsc-reviews';
}

/** Hearts for a rating, the same marks the product cards use. */
function bsc_product_reviews_hearts( float $rating ): string {
	$full = (int) round( min( 5, max( 0, $rating ) ) );
	$html = '';
	for ( $i = 1; $i <= 5; $i++ ) {
		$html .= '<i class="' . ( $i <= $full ? 'fas' : 'far' ) . ' fa-heart" aria-hidden="true"></i>';
	}

	return $html;
}

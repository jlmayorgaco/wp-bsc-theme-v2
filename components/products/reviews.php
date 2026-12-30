<?php
/**
 * Approved reviews and, for buyers, the review form. Rendered only with the switch on.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

$product = $args['product'] ?? null;
if ( ! $product instanceof WC_Product || ! function_exists( 'bsc_product_reviews_enabled' ) || ! bsc_product_reviews_enabled() ) {
	return;
}

$product_id = $product->get_id();
$reviews    = get_comments(
	array(
		'post_id' => $product_id,
		'status'  => 'approve',
		'type'    => 'review',
		'number'  => 20,
	)
);
$count      = (int) $product->get_review_count();
$average    = (float) $product->get_average_rating();
$user_id    = get_current_user_id();
$can_review = bsc_product_review_author_is_buyer( $product_id, $user_id );
$pending    = isset( $_GET['bsc_review'] ) && 'pendiente' === $_GET['bsc_review']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only confirmation.
?>
<section class="bsc-reviews" id="bsc-reviews" aria-labelledby="bsc-reviews-title">
	<div class="section__container">
		<h2 class="bsc__title" id="bsc-reviews-title"><strong>Opiniones</strong> de clientas</h2>

		<?php if ( $count > 0 ) : ?>
			<p class="bsc-reviews__summary">
				<span class="bsc-reviews__hearts" role="img" aria-label="<?php echo esc_attr( sprintf( 'Valoración de %s sobre 5', wc_format_decimal( $average, 1 ) ) ); ?>">
					<?php echo bsc_product_reviews_hearts( $average ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?>
				</span>
				<?php echo esc_html( sprintf( '%s de 5 · %d %s', wc_format_decimal( $average, 1 ), $count, 1 === $count ? 'opinión' : 'opiniones' ) ); ?>
			</p>
			<ul class="bsc-reviews__list">
				<?php foreach ( $reviews as $review ) : ?>
					<?php $rating = (int) get_comment_meta( $review->comment_ID, 'rating', true ); ?>
					<li class="bsc-reviews__item">
						<p class="bsc-reviews__meta">
							<span class="bsc-reviews__hearts" role="img" aria-label="<?php echo esc_attr( sprintf( '%d de 5', $rating ) ); ?>"><?php echo bsc_product_reviews_hearts( $rating ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?></span>
							<strong><?php echo esc_html( $review->comment_author ); ?></strong>
							<?php if ( 'yes' === get_option( 'woocommerce_review_rating_verification_label' ) && wc_review_is_from_verified_owner( $review->comment_ID ) ) : ?>
								<span class="bsc-reviews__verified">Compra verificada</span>
							<?php endif; ?>
							<time datetime="<?php echo esc_attr( get_comment_date( 'c', $review ) ); ?>"><?php echo esc_html( get_comment_date( 'j M Y', $review ) ); ?></time>
						</p>
						<div class="bsc-reviews__text"><?php echo wp_kses_post( wpautop( $review->comment_content ) ); ?></div>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="bsc-reviews__empty">Aún no hay opiniones de este producto.</p>
		<?php endif; ?>

		<?php if ( $pending ) : ?>
			<p class="bsc-reviews__notice" role="status">Gracias. Tu opinión quedó pendiente de revisión.</p>
		<?php elseif ( $can_review ) : ?>
			<form class="bsc-reviews__form" action="<?php echo esc_url( site_url( '/wp-comments-post.php' ) ); ?>" method="post">
				<fieldset class="bsc-reviews__rating">
					<legend>Tu valoración</legend>
					<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
						<input type="radio" id="bsc-review-rating-<?php echo esc_attr( $i ); ?>" name="rating" value="<?php echo esc_attr( $i ); ?>" required>
						<label for="bsc-review-rating-<?php echo esc_attr( $i ); ?>" title="<?php echo esc_attr( $i . ' de 5' ); ?>"><i class="fas fa-heart" aria-hidden="true"></i><span class="screen-reader-text"><?php echo esc_html( $i . ' de 5' ); ?></span></label>
					<?php endfor; ?>
				</fieldset>
				<label for="bsc-review-comment">Cuéntanos cómo te fue</label>
				<textarea id="bsc-review-comment" name="comment" rows="4" maxlength="2000" required></textarea>
				<input type="hidden" name="comment_post_ID" value="<?php echo esc_attr( $product_id ); ?>">
				<?php wp_nonce_field( 'bsc_review_' . $product_id, 'bsc_review_nonce', false ); ?>
				<?php wp_comment_form_unfiltered_html_nonce(); ?>
				<button type="submit" class="bsc__button">Enviar opinión</button>
				<p class="bsc-reviews__hint">Revisamos cada opinión antes de publicarla.</p>
			</form>
		<?php elseif ( $user_id <= 0 ) : ?>
			<p class="bsc-reviews__hint">¿Ya lo compraste? <a href="<?php echo esc_url( wp_login_url( get_permalink( $product_id ) . '#bsc-reviews' ) ); ?>">Inicia sesión</a> para dejar tu opinión.</p>
		<?php else : ?>
			<p class="bsc-reviews__hint">Solo quienes compraron este producto pueden opinar.</p>
		<?php endif; ?>
	</div>
</section>

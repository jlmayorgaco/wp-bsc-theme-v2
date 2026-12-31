<?php
/**
 * BSC custom single product layout.
 *
 * Reviewed against WooCommerce single-product.php 1.6.4.
 *
 * @package WooCommerce\Templates
 * @version 1.6.4
 */

defined( 'ABSPATH' ) || exit;

get_header();

global $product;
if (!$product instanceof WC_Product) {
	$product = wc_get_product( get_the_ID() );
}

require_once get_template_directory() . '/helpers/recommended_products.php';

if (!class_exists( 'BSC_Products_Card' )) {
	require_once get_template_directory() . '/components/products/card.php';
}

if (!class_exists( 'BSC_Products_Sliders' )) {
	require_once get_template_directory() . '/components/products/slider.php';
}

if (!class_exists( 'BSC_Product_Category_Meta' )) {
	require_once get_template_directory() . '/components/products/categories-meta.php';
}

$card = new BSC_Products_Card();
$card->setProduct( $product );

$meta_renderer = new BSC_Product_Category_Meta( $product );

$product_id = get_the_ID();
$shopping_choice = bsc_shopping_selected( $product );
$variant_matrix = function_exists( 'bsc_get_product_variant_matrix_public_data' )
	? bsc_get_product_variant_matrix_public_data( (int) $product_id )
	: array();
// Match storefront tax settings, including options inheriting the product price.
foreach ( $variant_matrix as $index => $row ) {
	foreach ( array( 'price', 'regular_price', 'sale_price' ) as $field ) {
		$amount = $row[ $field ] ?? '';
		if ( 'price' === $field && '' === $amount ) {
			$amount = $product->get_price();
		}
		$variant_matrix[ $index ][ 'display_' . $field ] = is_numeric( $amount )
			? wc_get_price_to_display( $product, array( 'price' => (float) $amount ) )
			: '';
	}
}
$color_variants = function_exists( 'bsc_get_product_color_variants' )
	? bsc_get_product_color_variants( (int) $product_id )
	: array();
$size_variants = function_exists( 'bsc_get_product_size_variants' )
	? bsc_get_product_size_variants( (int) $product_id )
	: array();
$base_price_html = function_exists( 'bsc_get_product_available_price_html' )
	? bsc_get_product_available_price_html( $product )
	: $product->get_price_html();
?>

<main class="bsc bsc__product--page">
	<div class="bsc__container">
	<div class="bsc__breadcrumbs">
		<nav class="woocommerce-breadcrumb" aria-label="Ruta de navegación">
			<?php
			$trail = bsc_seo_get_breadcrumb_schema()['itemListElement'];
			foreach ( $trail as $index => $crumb ) :
				if ( $index > 0 ) :
					?><span aria-hidden="true"> / </span><?php
				endif;
				if ( $index === count( $trail ) - 1 ) :
					?><span aria-current="page"><?php echo esc_html( $crumb['name'] ); ?></span><?php
				else :
					?><a href="<?php echo esc_url( $crumb['item'] ); ?>"><?php echo esc_html( $crumb['name'] ); ?></a><?php
				endif;
			endforeach;
			?>
		</nav>
	</div>

	<div class="bsc__product-layout">
		<div class="bsc__product-gallery">
		<?php
		$main_image_id            = (int) $product->get_image_id();
		$discount_badge_rendered = false;
		$discount_badge_filter   = static function ( string $html, int|string $attachment_id ) use ( $card, $main_image_id, &$discount_badge_rendered ): string {
			$attachment_id = absint( $attachment_id );
			if ( $discount_badge_rendered || $main_image_id <= 0 || $attachment_id !== $main_image_id ) {
				return $html;
			}

			ob_start();
			$card->render_discount_badge();
			$discount_badge = (string) ob_get_clean();

			if ( $discount_badge === '' ) {
				return $html;
			}

			$closing_div_position = strrpos( $html, '</div>' );
			if ( $closing_div_position === false ) {
				return $html;
			}

			$discount_badge_rendered = true;

			return substr_replace( $html, $discount_badge, $closing_div_position, 0 );
		};

		add_filter( 'woocommerce_single_product_image_thumbnail_html', $discount_badge_filter, 10, 2 );
		woocommerce_show_product_images();
		remove_filter( 'woocommerce_single_product_image_thumbnail_html', $discount_badge_filter, 10 );
		?>
		</div>

		<div class="bsc__product-info">
		<h1 class="bsc__title bsc__title--product">
			<strong><?php the_title(); ?></strong>
		</h1>
		<?php bsc_catalog_product_paths( $product ); ?>

		<?php if ( ! $shopping_choice && is_string( $_GET['bsc_option'] ?? null ) && preg_match( '/^[a-f0-9]{16}$/D', $_GET['bsc_option'] ) ) : ?>
			<p role="status">La presentación de este enlace ya no está disponible. Revisa las otras opciones antes de agregar el producto a tu bolsa.</p>
		<?php endif; ?>
		<div class="bsc__product-price bsc__price">
			<?php if ( $shopping_choice ) : ?>
				<?php echo wp_kses_post( bsc_format_product_available_price_html( $shopping_choice ) ); ?>
			<?php else : ?>
				<?php $card->render_price(); ?>
			<?php endif; ?>
		</div>
		<?php
		// BSC-15: approved reviews summarized next to the price, linking to the full list below.
		$review_count = function_exists( 'bsc_product_reviews_enabled' ) && bsc_product_reviews_enabled() ? (int) $product->get_review_count() : 0;
		if ( $review_count > 0 ) :
			$review_average = (float) $product->get_average_rating();
			?>
			<a class="bsc-product-rating" href="#bsc-reviews">
				<span class="bsc-reviews__hearts" aria-hidden="true"><?php echo bsc_product_reviews_hearts( $review_average ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?></span>
				<span><?php echo esc_html( sprintf( '%s de 5 · %d %s', wc_format_decimal( $review_average, 1 ), $review_count, 1 === $review_count ? 'opinión' : 'opiniones' ) ); ?></span>
			</a>
		<?php endif; ?>

		<?php if ( ! empty( $color_variants ) || ! empty( $size_variants ) ) : ?>
		<div class="bsc-product-options" data-bsc-product-options data-base-price-html="<?php echo esc_attr( $base_price_html ); ?>">
			<h2 class="screen-reader-text">Opciones del producto</h2>
			<input type="hidden" data-bsc-selected-color-name value="<?php echo esc_attr( $shopping_choice['color'] ?? '' ); ?>" />
			<input type="hidden" data-bsc-selected-color-hex value="<?php echo esc_attr( $shopping_choice['hex'] ?? '' ); ?>" />
			<input type="hidden" data-bsc-selected-size-name value="<?php echo esc_attr( $shopping_choice['size'] ?? '' ); ?>" />
			<input type="hidden" data-bsc-selected-variant-key value="<?php echo esc_attr( $shopping_choice['key'] ?? '' ); ?>" />
			<script type="application/json" data-bsc-product-variant-matrix><?php echo wp_json_encode( $variant_matrix, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>

			<?php if ( ! empty( $color_variants ) ) : ?>
			<section class="bsc-product-options__group bsc-product-options__group--color" aria-label="Tono">
				<div class="bsc-product-options__header">
					<span class="bsc-product-options__label">Tono</span>
					<span class="bsc-product-options__selected" data-bsc-color-current-label><?php echo esc_html( $shopping_choice['color'] ?? '' ); ?></span>
				</div>
				<div class="bsc-product-options__color-list" data-bsc-color-list role="group" aria-label="Tono">
					<?php foreach ( $color_variants as $variant ) : ?>
					<?php
					$color_label = sprintf( 'Tono %s', (string) $variant['name'] );
					$selected = $shopping_choice && $shopping_choice['color'] === $variant['name'] && 0 === strcasecmp( $shopping_choice['hex'], $variant['hex'] );
					?>
					<button
						type="button"
						class="bsc-product-options__color-option<?php echo $selected ? ' is-selected' : ''; ?>"
						data-bsc-color-option
						data-name="<?php echo esc_attr( $variant['name'] ); ?>"
						data-hex="<?php echo esc_attr( $variant['hex'] ); ?>"
						data-price="<?php echo esc_attr( $variant['price'] ); ?>"
						aria-pressed="<?php echo $selected ? 'true' : 'false'; ?>"
						aria-label="<?php echo esc_attr( $color_label ); ?>"
						title="<?php echo esc_attr( (string) $variant['name'] ); ?>"
					>
						<span class="bsc-product-options__option-swatch" data-bsc-option-swatch data-color-hex="<?php echo esc_attr( $variant['hex'] ); ?>" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php echo esc_html( (string) $variant['name'] ); ?></span>
					</button>
					<?php endforeach; ?>
				</div>
			</section>
			<?php endif; ?>

			<?php if ( ! empty( $size_variants ) ) : ?>
			<section class="bsc-product-options__group bsc-product-options__group--size" aria-label="Tamaño">
				<div class="bsc-product-options__header">
					<span class="bsc-product-options__label">Tama&ntilde;o</span>
					<span class="bsc-product-options__selected" data-bsc-size-current-label><?php echo esc_html( $shopping_choice['size'] ?? '' ); ?></span>
				</div>
				<div class="bsc-product-options__size-list" role="group" aria-label="Tamaño">
					<?php foreach ( $size_variants as $variant ) : ?>
					<?php $selected = $shopping_choice && $shopping_choice['size'] === $variant['name']; ?>
					<button
						type="button"
						class="bsc-product-options__size-option<?php echo $selected ? ' is-selected' : ''; ?>"
						data-bsc-size-option
						data-name="<?php echo esc_attr( $variant['name'] ); ?>"
						data-price="<?php echo esc_attr( $variant['price'] ); ?>"
						aria-pressed="<?php echo $selected ? 'true' : 'false'; ?>"
					>
						<span class="bsc-product-options__option-name"><?php echo esc_html( $variant['name'] ); ?></span>
						<?php if ( $variant['price'] !== '' ) : ?>
						<span class="bsc-product-options__option-price"><?php echo wp_kses_post( wc_price( (float) $variant['price'] ) ); ?></span>
						<?php endif; ?>
					</button>
					<?php endforeach; ?>
				</div>
			</section>
			<?php endif; ?>
			<p class="bsc-product-options__stock" data-bsc-variant-stock-status data-stock-threshold="<?php echo (int) bsc_product_stock_hint_threshold(); ?>" aria-live="polite"></p>
		</div>
		<?php endif; ?>

		<?php // BSC-15: the main action follows price and options, so a long description never pushes it below the first screen. ?>
		<div class="bsc__product-cart bsc__product-cart--add-to-cart-button">
			<?php $card->render_button( '', true ); ?>
		</div>

		<?php
		get_template_part( 'components/products/shipping-estimate', null, array(
			'product' => $product,
			'options' => ! empty( $variant_matrix ) || ! empty( $color_variants ) || ! empty( $size_variants ),
		) );
		get_template_part( 'components/trust-strip', null, array( 'modifier' => 'product' ) );
		?>

		<?php if ( ! $product->is_in_stock() ) : ?>
			<?php get_template_part( 'components/products/sold-out-help', null, array( 'product' => $product ) ); ?>
		<?php elseif ( function_exists( 'bsc_render_product_availability' ) ) : ?>
			<?php bsc_render_product_availability( $product, ! empty( $color_variants ) || ! empty( $size_variants ) ); ?>
		<?php endif; ?>

		<div class="bsc__product-shortdesc">
			<h2 class="screen-reader-text">Descripción de <?php echo esc_html( $product->get_name() ); ?></h2>
			<?php the_excerpt(); ?>
		</div>

		<?php if ( $product->is_in_stock() ) { bsc_render_complementary( 'product', array( (int) $product_id ) ); } ?>

		<button type="button" hidden class="bsc-product-share" data-bsc-share="<?php echo esc_url( $product->get_permalink() ); ?>">Compartir producto</button>
		<span class="bsc-share-result" role="status"></span>
		<div class="bsc__product-meta">
			<?php $meta_renderer->render(); ?>
		</div>
		</div>
	</div>

	<?php
	$cover_desktop_id = (int) get_post_meta( $product_id, 'bsc_cover_desktop', true );
	$cover_mobile_id  = (int) get_post_meta( $product_id, 'bsc_cover_mobile', true );

	// Fallback: mobile → desktop, desktop → mobile
	$render_desktop = $cover_desktop_id ?: $cover_mobile_id;
	$render_mobile  = $cover_mobile_id ?: $cover_desktop_id;

	$extra_images = array();
	for ($i = 1; $i <= 3; $i++) {
		$extra_id = (int) get_post_meta( $product_id, "_bsc_extra_image_{$i}", true );
		if ($extra_id > 0) {
			$extra_images[ $i ] = $extra_id;
		}
	}
	?>

	<?php if ($render_desktop || $render_mobile) : ?>
		<div class="bsc__product-cover">
		<?php if ($render_desktop) : ?>
			<div class="bsc__product-cover--desktop">
			<?php
			echo wp_get_attachment_image(
				$render_desktop,
				'full',
				false,
				array(
					'class'    => 'bsc__product-cover-img',
					'loading'  => 'lazy',
					'decoding' => 'async',
				)
			);
			?>
			</div>
		<?php endif; ?>

		<?php if ($render_mobile) : ?>
			<div class="bsc__product-cover--mobile">
			<?php
			echo wp_get_attachment_image(
				$render_mobile,
				'full',
				false,
				array(
					'class'    => 'bsc__product-cover-img',
					'loading'  => 'lazy',
					'decoding' => 'async',
				)
			);
			?>
			</div>
		<?php endif; ?>
		</div>
	<?php endif; ?>

	<?php if (!empty( $extra_images )) : ?>
		<div class="bsc__product-extra-images">
		<?php foreach ($extra_images as $index => $extra_image_id) : ?>
			<div class="bsc__product-extra-image bsc__product-extra-image--<?php echo esc_attr( $index ); ?>">
			<?php
			echo wp_get_attachment_image(
				$extra_image_id,
				'full',
				false,
				array(
					'class'    => 'bsc__product-extra-image-img',
					'loading'  => 'lazy',
					'decoding' => 'async',
				)
			);
			?>
			</div>
		<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php get_template_part( 'components/products/reviews', null, array( 'product' => $product ) ); ?>
	<?php bsc_guide_related_link( $product->get_slug() ); ?>

	<div class="bsc__product-recommendations">
		<div class="section__container">
		<h2 class="bsc__title">
			<strong>Recomendados</strong> para ti
		</h2>

		<?php
		$key            = 'bsc-recomended-products';
		$products_limit = 5;
		$product_tokens = get_related_product_skus( $product_id, $products_limit );
		$slider         = new BSC_Products_Sliders();
		$slider->setMax( $products_limit );
		$slider->setSkus( $product_tokens );
		$slider->set_excluded_product_ids( array( $product_id ) );
		$slider->setSlug( $key );

		ob_start();
		$slider->render();
		$recommendations_html = trim( (string) ob_get_clean() );

		if ('' === $recommendations_html) {
			echo '<p class="bsc__empty-recommendations">No hay productos disponibles.</p>';
		} else {
			// The slider renderer escapes its dynamic values and this markup must retain
			// WordPress responsive image attributes such as srcset and sizes.
			echo $recommendations_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated by the escaped internal product-card renderer.
		}
		?>
		</div>
	</div>

	</div>
</main>

<?php
do_action( 'woocommerce_after_single_product' );
get_footer();
?>

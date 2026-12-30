<?php
/**
 * Home hero slider with responsive desktop and mobile images.
 *
 * @package BSC_2_0
 */

$slides_query = bsc_home_slides_query();

$slides = array();
$workshop_availability = function_exists( 'bsc_workshops_public_availability' ) ? bsc_workshops_public_availability() : array( 'open' => true );

if ($slides_query->have_posts()) {
	// Warm the attachment and size metadata for the entire loop with one batch.
	$slide_images = array();
	foreach ( $slides_query->posts as $slide_post ) {
		$slide_images[] = (int) get_post_thumbnail_id( $slide_post );
		$slide_images[] = (int) get_post_meta( $slide_post->ID, '_slide_mobile_image_id', true );
	}
	_prime_post_caches( array_values( array_unique( array_filter( $slide_images ) ) ), false, true );

	while ($slides_query->have_posts()) {
		$slides_query->the_post();

		$slide_post_id = get_the_ID();
		list( $render_desktop_image_id, $render_mobile_image_id ) = bsc_home_slide_images( $slide_post_id );

		$button_text = (string) get_post_meta( $slide_post_id, '_slide_button_text', true );
		$button_link = (string) get_post_meta( $slide_post_id, '_slide_button_link', true );
		$slide_title    = get_the_title();
		$slide_subtitle = (string) get_post_meta( $slide_post_id, '_slide_subtitle', true );
		if ( empty( $workshop_availability['open'] ) && bsc_workshops_slide_is_promo( $button_text, $button_link ) ) {
			// No bookable date: never keep a date or an invitation to book in the slide copy.
			$closed         = bsc_workshops_slide_closed_copy();
			$slide_title    = $closed['title'];
			$slide_subtitle = $closed['subtitle'];
		}
		list( $button_text, $button_link ) = bsc_workshops_slide_cta( $button_text, $button_link, $workshop_availability );

		$slides[] = array(
			'promotion_id'     => 'slide_' . (int) $slide_post_id,
			'title'            => $slide_title,
			'subtitle'         => $slide_subtitle,
			'desktop_image_id' => $render_desktop_image_id,
			'mobile_image_id'  => $render_mobile_image_id,
			'button_text'      => $button_text,
			'button_link'      => $button_link,
			'ends_at'          => (int) get_post_meta( $slide_post_id, BSC_OFFER_ENDS_META, true ),
		);
	}
	wp_reset_postdata();
}

$repeated_slides = $slides;

if (count( $repeated_slides ) > 0) : ?>

	<div class="bsc bsc__home-swiper">

		<div class="swiper-wrapper">
			<?php foreach ($repeated_slides as $i => $slide) : ?>
			<div class="swiper-slide bsc-swiper__slide" data-bsc-promotion="<?php echo esc_attr( $slide['promotion_id'] ); ?>"<?php if ( $slide['ends_at'] > 0 ) : ?> data-bsc-ends-at="<?php echo esc_attr( (string) $slide['ends_at'] ); ?>"<?php endif; ?>>
				<div class="slide__image">
				<?php
				// Keep the first image and both swipe neighbors discoverable without loading the entire loop.
				$defer_picture = $i > 1 && $i < count( $repeated_slides ) - 1;
				if ( $defer_picture ) :
					?>
					<template data-slide-picture>
				<?php endif; ?>
				<?php
				$image_attrs = array(
					'alt'      => $slide['title'],
					'loading'  => $i < 2 ? 'eager' : 'lazy',
					'decoding' => 0 === $i ? 'sync' : 'async',
					'sizes'    => '100vw',
				);

				if (0 === $i) {
					$image_attrs['fetchpriority'] = 'high';
				} else {
					$image_attrs['fetchpriority'] = 'low';
				}

				$desktop_image_id = (int) $slide['desktop_image_id'];
				$mobile_image_id  = (int) $slide['mobile_image_id'];

				if ( $desktop_image_id > 0 ) {
					?>
					<picture>
						<?php if ( $mobile_image_id > 0 && $mobile_image_id !== $desktop_image_id ) : ?>
							<?php
							$mobile_srcset = wp_get_attachment_image_srcset( $mobile_image_id, 'full' );
							$mobile_srcset = $mobile_srcset ? $mobile_srcset : wp_get_attachment_image_url( $mobile_image_id, 'full' );
							$mobile_image  = wp_get_attachment_image_src( $mobile_image_id, 'full' );
							$mobile_width  = is_array( $mobile_image ) ? absint( $mobile_image[1] ) : 0;
							$mobile_height = is_array( $mobile_image ) ? absint( $mobile_image[2] ) : 0;
							?>
							<source media="(max-width: 800px)" srcset="<?php echo esc_attr( (string) $mobile_srcset ); ?>" sizes="100vw"<?php if ( $mobile_width > 0 && $mobile_height > 0 ) : ?> width="<?php echo esc_attr( (string) $mobile_width ); ?>" height="<?php echo esc_attr( (string) $mobile_height ); ?>"<?php endif; ?>>
						<?php endif; ?>
						<?php echo wp_get_attachment_image( $desktop_image_id, 'full', false, $image_attrs ); ?>
					</picture>
					<?php
				} else {
					printf(
						'<img src="%s" alt="%s" width="1440" height="700" loading="%s" decoding="%s"%s>',
						esc_url( get_template_directory_uri() . '/images/bsc__placeholder_product.jpg' ),
						esc_attr( $slide['title'] ),
						esc_attr( $image_attrs['loading'] ),
						esc_attr( $image_attrs['decoding'] ),
						0 === $i ? ' fetchpriority="high"' : ''
					);
				}
				?>
				<?php if ( $defer_picture ) : ?>
					</template>
				<?php endif; ?>
				</div>
				<div class="slide__content">
				<div class="slide__container">
					<div class="slide__hero">
					<?php if ( '' !== trim( $slide['title'] ) ) : ?>
					<h2 class="hero__title"><?php echo esc_html( $slide['title'] ); ?></h2>
					<?php endif; ?>
					<p class="hero__text"><?php echo esc_html( $slide['subtitle'] ); ?></p>
					<?php if ( '' !== trim( (string) $slide['button_text'] ) ) : ?>
					<a class="hero__button" href="<?php echo esc_url( $slide['button_link'] ); ?>">
						<?php echo esc_html( $slide['button_text'] ); ?>
					</a>
					<?php endif; ?>
					</div>
				</div>
				</div>
			</div>
			<?php endforeach; ?>
		</div>

		<!-- Navigation Arrows -->
		<div class="swiper-button-prev bsc-swiper__nav bsc-swiper__nav--prev"></div>
		<div class="swiper-button-next bsc-swiper__nav bsc-swiper__nav--next"></div>

	</div>

<?php else : ?>

	<!-- Fallback hero: shown when no Home Slide CPT posts exist.
		To replace: WP Admin → Home Slides → Add New → set title, subtitle, featured image, button. -->
	<div class="bsc bsc__home-swiper bsc__home-swiper--fallback">
		<div class="swiper-slide bsc-swiper__slide" data-bsc-promotion="fallback">
		<div class="slide__image">
			<img
			src="<?php echo esc_url( get_template_directory_uri() ); ?>/images/bsc__placeholder_product.jpg"
			alt="Bubbles Skin Care"
			width="1440"
			height="700"
			loading="eager"
			fetchpriority="high"
			decoding="sync"
			>
		</div>
		<div class="slide__content">
			<div class="slide__container">
			<div class="slide__hero fade-in">
				<h2 class="hero__title">K-Beauty para tu piel</h2>
				<p class="hero__text">Descubre nuestra selección de skincare coreano</p>
				<a class="hero__button" href="<?php echo esc_url( wc_get_page_permalink( 'shop' ) ); ?>">Ver tienda</a>
			</div>
			</div>
		</div>
		</div>
	</div>

<?php endif; ?>


<!-- Swiper init enqueued via js/swiper-init.js -->

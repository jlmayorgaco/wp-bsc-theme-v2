<?php
/** Blog, individual guides and online consultations. */
defined( 'ABSPATH' ) || exit;

$kind = bsc_guide_kind();
$guide_page = get_queried_object();
$blog = bsc_guide_url( 'blog' );
$service = bsc_guide_url( 'asesoria-skincare' );
$index = 'index' === $kind;
$article = 'article' === $kind;
get_header();
the_post();
?>
<main id="primary" class="bsc bsc-guides">
	<nav aria-label="Ruta de navegación">
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>">Inicio</a>
		<?php if ( $article && $blog ) : ?>
			<span aria-hidden="true"> / </span><a href="<?php echo esc_url( $blog ); ?>">Blog de skincare</a>
		<?php endif; ?>
		<span aria-hidden="true"> / </span><span aria-current="page"><?php the_title(); ?></span>
	</nav>
	<article>
		<div class="bsc-guides__intro">
			<div>
				<h1><?php the_title(); ?></h1>
				<?php if ( $article ) : ?>
					<p>Por <?php echo esc_html( get_bloginfo( 'name' ) ); ?> · Actualizado el <time datetime="<?php echo esc_attr( get_the_modified_date( DATE_W3C ) ); ?>"><?php echo esc_html( get_the_modified_date( 'j M Y' ) ); ?></time></p>
				<?php endif; ?>
				<?php if ( ! $article ) : ?>
					<?php the_content(); ?>
				<?php else : ?>
					<p><?php echo esc_html( get_the_excerpt() ); ?></p>
				<?php endif; ?>
				<?php if ( 'service' === $kind ) : ?>
					<a data-bsc-intent="consultation" class="bsc-guide-button" href="<?php echo esc_url( bsc_get_whatsapp_url( 'asesoria' ) ); ?>">Agendar por WhatsApp</a>
				<?php endif; ?>
			</div>
			<img src="<?php echo esc_url( bsc_guide_image( $guide_page ) ); ?>" alt="" width="680" height="510" fetchpriority="high">
		</div>
		<?php if ( $index ) : ?>
			<div class="bsc-guides__list">
			<?php
			$guides = get_pages( array(
				'parent' => $guide_page->ID, 'hierarchical' => false, 'post_status' => 'publish',
				'sort_column' => 'post_date,ID', 'sort_order' => 'DESC',
			) );
			foreach ( $guides as $guide ) :
				if ( '' !== $guide->post_password ) {
					continue;
				}
				?>
				<a href="<?php echo esc_url( get_permalink( $guide ) ); ?>">
					<img loading="lazy" width="440" height="330" src="<?php echo esc_url( bsc_guide_image( $guide ) ); ?>" alt="">
					<h2><?php echo esc_html( $guide->post_title ); ?></h2>
					<p><?php echo esc_html( wp_trim_words( get_the_excerpt( $guide ), 23 ) ); ?></p>
					<span>Leer guía →</span>
				</a>
			<?php endforeach; ?>
			</div>
		<?php elseif ( $article ) : ?>
			<div class="bsc-guides__body">
				<?php the_content(); ?>
			</div>
			<?php
			$items = bsc_guide_products( $guide_page->post_name );
			if ( $items ) :
				?>
				<section class="bsc-guides__body" aria-label="Productos disponibles">
					<h2>En la tienda</h2>
					<?php foreach ( $items as $entry ) : ?>
						<?php $item = $entry['product']; ?>
						<div class="bsc-guides__item">
							<?php echo wp_kses_post( $item->get_image( 'woocommerce_thumbnail', array( 'alt' => '', 'loading' => 'lazy' ) ) ); ?>
							<div>
								<a data-bsc-intent="guide_product" href="<?php echo esc_url( get_permalink( $item->get_id() ) ); ?>"><?php echo esc_html( $item->get_name() ); ?></a>
								<?php if ( $entry['options'] ) : ?>
									<?php foreach ( $entry['options'] as $choice ) : ?>
										<a data-bsc-intent="guide_product" href="<?php echo esc_url( $choice['url'] ); ?>"><?php echo esc_html( $choice['label'] ); ?> · <?php echo wp_kses_post( wc_price( $choice['price'] ) ); ?></a>
									<?php endforeach; ?>
								<?php else : ?>
									<?php echo wp_kses_post( bsc_get_product_available_price_html( $item ) ); ?>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
					<?php if ( 'rutina-skincare-presupuesto' === $guide_page->post_name && 3 === count( $items ) ) : ?>
						<p><strong>Total desde <?php echo wp_kses_post( wc_price( array_sum( array_column( $items, 'price' ) ) ) ); ?> COP</strong> por las tres opciones de menor precio, sin envío. Revisa el tamaño de cada presentación.</p>
					<?php endif; ?>
				</section>
			<?php endif; ?>
		<?php endif; ?>
	</article>
	<div class="bsc-guide-actions">
		<a class="bsc-guide-button" href="<?php echo esc_url( bsc_guide_catalog_url() ); ?>">Comprar skincare</a>
		<?php if ( $service && 'service' !== $kind ) : ?>
			<a href="<?php echo esc_url( $service ); ?>">Asesoría online</a>
		<?php endif; ?>
		<a href="<?php echo esc_url( home_url( '/contact-us/' ) ); ?>">Showroom en Bogotá</a>
		<?php if ( $blog && ! $index ) : ?><a href="<?php echo esc_url( $blog ); ?>">Ver todas las guías</a><?php endif; ?>
	</div>
</main>
<?php get_footer(); ?>

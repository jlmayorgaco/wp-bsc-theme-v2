<?php
/** Blog, individual guides and online consultations. */
defined( 'ABSPATH' ) || exit;

$kind       = bsc_guide_kind();
$guide_page = get_queried_object();
$blog       = bsc_guide_url( 'blog' );
$service    = bsc_guide_url( 'asesoria-skincare' );
$index      = 'index' === $kind;
$article    = 'article' === $kind;
$items      = $article ? bsc_guide_products( $guide_page->post_name ) : array();
$guides     = array();
if ( $index ) {
	$guides = bsc_guide_siblings( $guide_page->ID );
} elseif ( $article && $blog ) {
	$guides = bsc_guide_siblings( $guide_page->post_parent, $guide_page->ID );
}
get_header();
the_post();
?>
<main id="primary" class="bsc bsc-guides bsc-guides--<?php echo esc_attr( $kind ); ?>">
	<nav aria-label="Ruta de navegación">
		<a href="<?php echo esc_url( home_url( '/' ) ); ?>">Inicio</a>
		<?php if ( $article && $blog ) : ?>
			<span aria-hidden="true"> / </span><a href="<?php echo esc_url( $blog ); ?>">Blog de skincare</a>
		<?php endif; ?>
		<span aria-hidden="true"> / </span><span aria-current="page"><?php the_title(); ?></span>
	</nav>
	<article>
		<div class="bsc-guides__cover">
			<div class="bsc-guides__strip">
				<span><?php echo 'service' === $kind ? 'Bubbles Skin Care' : 'Bubble blog'; ?></span>
				<span class="bsc-guides__dots" aria-hidden="true"></span>
			</div>
			<div class="bsc-guides__intro">
				<div class="bsc-guides__lead">
					<h1><?php the_title(); ?></h1>
					<?php if ( $article ) : ?>
						<p><?php echo esc_html( get_the_excerpt() ); ?></p>
						<p class="bsc-guides__credit">Por Bubbles Skin Care <span aria-hidden="true">·</span> <time datetime="<?php echo esc_attr( get_the_modified_date( DATE_W3C ) ); ?>">Actualizado el <?php echo esc_html( get_the_modified_date( 'd/m/Y' ) ); ?></time></p>
						<a class="bsc-guides__jump" href="<?php echo $items ? '#productos-guia' : '#leer-guia'; ?>"><?php echo $items ? 'Ver productos y precios' : 'Leer la guía'; ?> <span aria-hidden="true">↓</span></a>
					<?php else : ?>
						<?php the_content(); ?>
						<?php if ( 'service' === $kind ) : ?>
							<a data-bsc-intent="consultation" class="bsc-guides__jump" href="<?php echo esc_url( bsc_get_whatsapp_url( 'asesoria' ) ); ?>">Agendar por WhatsApp</a>
						<?php elseif ( $guides ) : ?>
							<a class="bsc-guides__jump" href="#guias">Explorar las guías <span aria-hidden="true">↓</span></a>
						<?php endif; ?>
					<?php endif; ?>
				</div>
				<div class="bsc-guides__photo">
					<img src="<?php echo esc_url( bsc_guide_image( $guide_page ) ); ?>" alt="" width="680" height="510" fetchpriority="high">
				</div>
			</div>
		</div>
		<?php if ( $article ) : ?>
			<div class="bsc-guides__columns" id="leer-guia">
				<div class="bsc-guides__body"><?php the_content(); ?></div>
				<?php if ( $items ) : ?>
					<?php get_template_part( 'template-parts/guide-products', null, array( 'items' => $items, 'slug' => $guide_page->post_name ) ); ?>
				<?php else : ?>
					<aside class="bsc-guides__help">
						<h2>¿Te ayudamos a elegir?</h2>
						<p>Cuéntanos qué usas y cuánto quieres invertir en tu rutina.</p>
						<a class="bsc-guide-button" href="<?php echo esc_url( $service ?: home_url( '/contact-us/' ) ); ?>"><?php echo $service ? 'Ver la asesoría online' : 'Hablar con Bubbles'; ?></a>
					</aside>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php if ( $guides ) : ?>
			<section id="guias" aria-labelledby="titulo-guias">
				<h2 class="bsc-guides__heading" id="titulo-guias"><?php echo $article ? 'Sigue leyendo' : 'Últimas guías'; ?></h2>
				<div class="bsc-guides__list">
					<?php foreach ( $guides as $guide ) : ?>
						<a href="<?php echo esc_url( get_permalink( $guide ) ); ?>">
							<img loading="lazy" width="440" height="330" src="<?php echo esc_url( bsc_guide_image( $guide ) ); ?>" alt="">
							<h3><?php echo esc_html( $guide->post_title ); ?></h3>
							<p><?php echo esc_html( wp_trim_words( get_the_excerpt( $guide ), 23 ) ); ?></p>
							<span>Leer guía <span aria-hidden="true">→</span></span>
						</a>
					<?php endforeach; ?>
				</div>
			</section>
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

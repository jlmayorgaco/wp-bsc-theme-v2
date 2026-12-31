<?php
/**
 * Template Name: Entrada de campaña
 * BSC-20: entrada móvil de una campaña. Configuración en la caja «Entrada de campaña» (inc/campaign-landing.php).
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

require_once get_template_directory() . '/components/products/card.php';

get_header();

$bsc_cl_page_id  = (int) get_queried_object_id();
$bsc_cl_config   = bsc_campaign_landing_config( $bsc_cl_page_id );
$bsc_cl_state    = bsc_campaign_landing_state( $bsc_cl_config );
$bsc_cl_active   = 'active' === $bsc_cl_state;
$bsc_cl_fallback = bsc_campaign_landing_fallback_url( $bsc_cl_config );
$bsc_cl_term     = bsc_campaign_landing_category( $bsc_cl_config );
$bsc_cl_more     = $bsc_cl_term ? sprintf( 'Ver más en %s', $bsc_cl_term->name ) : 'Ver la tienda';
// Fuera de la ventana no se repite el contenido de la campaña ni su cupón: solo productos disponibles.
$bsc_cl_result   = $bsc_cl_active ? bsc_campaign_landing_items( $bsc_cl_config ) : array(
	'items'         => array_map( static fn( $product ) => array( 'product' => $product, 'replaces' => '' ), bsc_campaign_landing_category_products( $bsc_cl_config, array(), 4 ) ),
	'sold_out'      => array(),
	'from_category' => true,
);
$bsc_cl_offer    = $bsc_cl_active ? bsc_campaign_landing_offer( $bsc_cl_config ) : null;
$bsc_cl_hero_id  = $bsc_cl_active ? (int) get_post_thumbnail_id( $bsc_cl_page_id ) : 0;
?>
<main id="primary" class="bsc bsc-campaign" data-bsc-campaign-state="<?php echo esc_attr( $bsc_cl_state ); ?>">
	<?php if ( ! $bsc_cl_active && current_user_can( 'edit_post', $bsc_cl_page_id ) ) : ?>
		<p class="bsc-campaign__preview" role="status">
			<?php echo esc_html( 'scheduled' === $bsc_cl_state ? 'Vista previa: la campaña aún no empieza. Los visitantes ven el aviso de abajo.' : 'Vista previa: la campaña terminó. Los visitantes ven el aviso de abajo.' ); ?>
			<?php if ( 'redirect' === $bsc_cl_config['ended_action'] ) : ?>
				<?php echo esc_html( 'Con «redirigir» elegido, los visitantes van directo al destino.' ); ?>
			<?php endif; ?>
		</p>
	<?php endif; ?>

	<?php if ( $bsc_cl_active ) : ?>
		<header class="bsc-campaign__hero">
			<?php if ( $bsc_cl_hero_id ) : ?>
				<?php
				echo wp_get_attachment_image(
					$bsc_cl_hero_id,
					'large',
					false,
					array(
						'class'         => 'bsc-campaign__hero-image',
						'loading'       => 'eager',
						'fetchpriority' => 'high',
						'decoding'      => 'async',
						'sizes'         => '(max-width: 767px) 100vw, 720px',
						'alt'           => '',
					)
				);
				?>
			<?php endif; ?>
			<h1 class="bsc-campaign__title"><?php echo esc_html( get_the_title( $bsc_cl_page_id ) ); ?></h1>
			<?php
			$bsc_cl_content = (string) get_post_field( 'post_content', $bsc_cl_page_id );
			if ( '' !== trim( $bsc_cl_content ) ) :
				?>
				<div class="bsc-campaign__intro"><?php echo wp_kses_post( apply_filters( 'the_content', $bsc_cl_content ) ); ?></div>
			<?php endif; ?>
		</header>

		<?php if ( $bsc_cl_offer ) : ?>
			<section class="bsc-campaign__offer" aria-label="<?php esc_attr_e( 'Código de la campaña', 'bsc-2-0' ); ?>">
				<p class="bsc-campaign__offer-code">
					<?php esc_html_e( 'Código', 'bsc-2-0' ); ?> <strong><?php echo esc_html( strtoupper( $bsc_cl_offer['code'] ) ); ?></strong>
				</p>
				<?php if ( '' !== $bsc_cl_offer['discount'] ) : ?>
					<p class="bsc-campaign__offer-value"><?php echo esc_html( $bsc_cl_offer['discount'] ); ?></p>
				<?php endif; ?>
				<ul class="bsc-campaign__offer-terms">
					<?php if ( $bsc_cl_offer['free_shipping'] ) : ?>
						<li><?php esc_html_e( 'Incluye envío gratis.', 'bsc-2-0' ); ?></li>
					<?php endif; ?>
					<?php if ( '' !== $bsc_cl_offer['minimum'] ) : ?>
						<li><?php echo esc_html( sprintf( 'Compra mínima de %s.', $bsc_cl_offer['minimum'] ) ); ?></li>
					<?php endif; ?>
					<?php if ( $bsc_cl_offer['restricted'] ) : ?>
						<li><?php esc_html_e( 'Aplica solo a algunos productos.', 'bsc-2-0' ); ?></li>
					<?php endif; ?>
					<?php
					$bsc_cl_until = $bsc_cl_offer['expires'] > 0 && ( $bsc_cl_config['ends'] <= 0 || $bsc_cl_offer['expires'] < $bsc_cl_config['ends'] ) ? $bsc_cl_offer['expires'] : $bsc_cl_config['ends'];
					if ( $bsc_cl_until > 0 ) :
						?>
						<li><?php echo esc_html( sprintf( 'Válido hasta el %s.', wp_date( 'j \d\e F \a \l\a\s g:i a', $bsc_cl_until, bsc_offer_timezone() ) ) ); ?></li>
					<?php endif; ?>
					<li><?php esc_html_e( 'Escríbelo al pagar. El descuento final lo calcula el carrito.', 'bsc-2-0' ); ?></li>
				</ul>
			</section>
		<?php endif; ?>
	<?php else : ?>
		<section class="bsc-campaign__state" aria-labelledby="bsc-campaign-state-title">
			<h1 id="bsc-campaign-state-title" class="bsc-campaign__title">
				<?php echo esc_html( 'scheduled' === $bsc_cl_state ? 'Esta campaña aún no empieza' : 'Esta campaña terminó' ); ?>
			</h1>
			<p>
				<?php
				echo esc_html(
					'ended' === $bsc_cl_state && '' !== $bsc_cl_config['ended_text']
						? $bsc_cl_config['ended_text']
						: ( $bsc_cl_result['items'] ? 'Estos productos siguen disponibles.' : 'Mira los productos disponibles en la tienda.' )
				);
				?>
			</p>
		</section>
	<?php endif; ?>

	<?php if ( $bsc_cl_result['sold_out'] ) : ?>
		<p class="bsc-campaign__notice" role="status">
			<?php
			echo esc_html(
				sprintf(
					1 === count( $bsc_cl_result['sold_out'] ) ? 'Se agotó %s.' : 'Se agotaron: %s.',
					implode( ', ', $bsc_cl_result['sold_out'] )
				) . ( $bsc_cl_result['items'] ? ' Te mostramos opciones disponibles.' : '' )
			);
			?>
		</p>
	<?php endif; ?>

	<?php if ( $bsc_cl_result['items'] ) : ?>
		<ul class="bsc-campaign__grid shop__products" aria-label="<?php esc_attr_e( 'Productos', 'bsc-2-0' ); ?>">
			<?php foreach ( $bsc_cl_result['items'] as $bsc_cl_index => $bsc_cl_item ) : ?>
				<li class="bsc-campaign__item">
					<?php if ( '' !== $bsc_cl_item['replaces'] ) : ?>
						<p class="bsc-campaign__replaces"><?php echo esc_html( sprintf( 'Alternativa a %s', $bsc_cl_item['replaces'] ) ); ?></p>
					<?php endif; ?>
					<?php
					$bsc_cl_card = new BSC_Products_Card();
					$bsc_cl_card->setProduct( $bsc_cl_item['product'] );
					$bsc_cl_card->setImagePriority( 0 === $bsc_cl_index && ! $bsc_cl_hero_id );
					$bsc_cl_card->render();
					?>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php elseif ( $bsc_cl_active ) : ?>
		<p class="bsc-campaign__notice" role="status"><?php esc_html_e( 'Por ahora no hay productos disponibles para esta campaña.', 'bsc-2-0' ); ?></p>
	<?php endif; ?>

	<p class="bsc-campaign__more">
		<a class="bsc-campaign__more-link" href="<?php echo esc_url( $bsc_cl_fallback ); ?>"><?php echo esc_html( $bsc_cl_more ); ?></a>
	</p>
</main>
<?php
get_footer();

<?php
/** Search-only recovery for an identifiable sold-out product. No automatic enrollment. */
defined( 'ABSPATH' ) || exit;

$phone = function_exists( 'bsc_get_whatsapp_number' ) ? bsc_get_whatsapp_number() : '';
$shop  = wc_get_page_permalink( 'shop' );
?>
<div class="bsc-search-stock">
	<h2><?php echo 1 === count( $args['unavailable'] ) ? 'Agotado por ahora' : 'Agotados por ahora'; ?></h2>
	<?php if ( $phone ) : ?>
		<p>Si quieres un aviso cuando vuelva el producto, envía tu solicitud por WhatsApp. Esto no reserva unidades.</p>
	<?php endif; ?>
	<ul>
		<?php foreach ( $args['unavailable'] as $item_id ) : ?>
			<?php
			$item = wc_get_product( $item_id );
			if ( ! $item instanceof WC_Product ) {
				continue;
			}
			$name = html_entity_decode( wp_strip_all_tags( $item->get_name() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			// Only the public catalog name and ID belong in the draft. Never forward the search text.
			$message = sprintf( 'Hola, ¿me pueden avisar por aquí solo cuando vuelva %s (ref. %d)? Gracias.', $name, $item_id );
			$link    = 'https://api.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode( $message );
			?>
			<li>
				<a class="bsc-search-stock__item" href="<?php echo esc_url( get_permalink( $item_id ) ); ?>">
					<?php echo wp_kses_post( $item->get_image( 'woocommerce_thumbnail', array( 'alt' => '', 'loading' => 'lazy' ) ) ); ?>
					<span><?php echo esc_html( $name ); ?></span>
				</a>
				<?php if ( $phone ) : ?>
					<a class="bsc-search-stock__request" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="noopener noreferrer nofollow"
						aria-label="<?php echo esc_attr( 'Pedir aviso por WhatsApp para ' . $name . ' (se abre en otra pestaña)' ); ?>">Pedir aviso</a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( ! empty( $args['alternatives'] ) || ! empty( $args['ids'] ) ) : ?>
		<h2>Otras opciones disponibles</h2>
	<?php else : ?>
		<a href="<?php echo esc_url( $shop ); ?>" class="bsc__button">Volver a la tienda</a>
	<?php endif; ?>
</div>

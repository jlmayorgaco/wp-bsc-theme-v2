<?php
/** Anonymous product-page quote. No cart, address, geolocation or customer session. */
defined( 'ABSPATH' ) || exit;
$item = $args['product'] ?? null;
if ( ! $item instanceof WC_Product || ! $item->needs_shipping() || ! $item->is_in_stock() || ! $item->is_purchasable() ) {
	return;
}
$rates = array(
	'Bogotá y Cundinamarca'   => bsc_get_bogota_shipping_price(),
	'San Andrés y Providencia' => bsc_get_san_andres_shipping_price(),
	'Resto de Colombia'        => bsc_get_other_shipping_price(),
);
$limit = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) );
$fixed = $item->is_type( 'simple' ) && empty( $args['options'] ) && ! $item->is_on_backorder( 1 );
$price = $fixed ? (float) wc_get_price_to_display( $item ) : null;
// The checkout threshold uses discounted shippable lines excluding tax.
$free = 0 === $limit || ( $fixed && wc_get_price_excluding_tax( $item ) >= $limit );
?>
<details class="bsc-shipping-estimate">
	<summary><?php echo $fixed ? '¿Cuánto pago con envío y cuándo llega?' : 'Ver tarifas y tiempos de envío'; ?></summary>
	<p><?php echo $fixed ? 'Estimado por una unidad sin cupón' : 'Tarifas antes de descuentos y envío gratis'; ?></p>
	<ul>
		<?php foreach ( $rates as $zone => $rate ) : ?>
			<?php $cost = $free ? 0 : $rate; ?>
			<li><?php echo esc_html( $zone ); ?> ·
				<?php if ( $fixed ) : ?>
					<strong><?php echo wp_kses_post( wc_price( $price + $cost ) ); ?> en total</strong> ·
				<?php endif; ?>
				<?php echo esc_html( $cost ? 'envío de ' . bsc_format_cop_shipping_price( $cost ) : 'envío gratis' ); ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( $limit > 0 ) : ?>
		<p>Envío gratis desde <?php echo esc_html( bsc_format_cop_shipping_price( $limit ) ); ?> en artículos para envío después de descuentos. Confirma el valor de tu bolsa al elegir ciudad.</p>
	<?php endif; ?>
	<?php if ( $item->is_on_backorder( 1 ) ) : ?>
		<p>Por encargo. Confirma con nosotros la fecha de entrega antes de pagar.</p>
	<?php else : ?>
		<p>Despacho habitual al siguiente día hábil del pago. En temporada alta puede tomar hasta cinco días hábiles. Después del despacho, estima de uno a tres días hábiles en ciudades principales y de uno a ocho en los demás destinos.</p>
	<?php endif; ?>
	<a href="<?php echo esc_url( home_url( '/shipping-returns/' ) ); ?>">Consultar cobertura, encargos y devoluciones</a>
</details>

<?php
/**
 * Stock and delivery time next to the buy button.
 *
 * The delivery lines stay hidden until logistics fills them in BSC → Configuración,
 * so the store never promises a date nobody confirmed.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Units at or below which the page says how many are left. Zero turns the hint off. */
function bsc_product_stock_hint_threshold(): int {
	return max( 0, (int) get_option( 'bsc_stock_hint_threshold', 3 ) );
}

/**
 * Delivery lines configured by logistics, in display order.
 *
 * @return array<int, array{zone: string, days: string}>
 */
function bsc_product_delivery_estimates(): array {
	$zones = array(
		'bsc_delivery_days_bogota'     => 'Bogotá y Cundinamarca',
		'bsc_delivery_days_national'   => 'Resto del país',
		'bsc_delivery_days_san_andres' => 'San Andrés y Providencia',
	);
	$lines = array();
	foreach ( $zones as $option => $zone ) {
		$days = trim( (string) get_option( $option, '' ) );
		if ( '' !== $days ) {
			$lines[] = array(
				'zone' => $zone,
				'days' => $days,
			);
		}
	}

	return $lines;
}

/** Cut-off time for same-day dispatch, as H:i, or an empty string. */
function bsc_product_dispatch_cutoff(): string {
	$cutoff = trim( (string) get_option( 'bsc_dispatch_cutoff', '' ) );

	return preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $cutoff ) ? $cutoff : '';
}

/** Cut-off written for a shopper, for example 2:00 p. m. */
function bsc_product_dispatch_cutoff_label( string $cutoff ): string {
	[ $hour, $minute ] = array_map( 'intval', explode( ':', $cutoff ) );
	$suffix            = $hour >= 12 ? 'p. m.' : 'a. m.';
	$hour12            = 0 === $hour % 12 ? 12 : $hour % 12;

	return sprintf( '%d:%02d %s', $hour12, $minute, $suffix );
}

/** Stock line for a product without selectable options, or an empty string. */
function bsc_product_stock_hint( WC_Product $product ): string {
	if ( ! $product->is_in_stock() || $product->is_on_backorder( 1 ) ) {
		return '';
	}
	$threshold = bsc_product_stock_hint_threshold();
	$stock     = class_exists( 'BSC_Stock' ) && BSC_Stock::has_dual_stock( $product->get_id() )
		? BSC_Stock::get_total_stock( $product->get_id() )
		: $product->get_stock_quantity();
	if ( null !== $stock && $stock <= 0 ) {
		return '';
	}
	if ( $threshold > 0 && null !== $stock && $stock > 0 && $stock <= $threshold ) {
		return 1 === (int) $stock ? 'Queda 1 unidad' : sprintf( 'Quedan %d unidades', (int) $stock );
	}

	return 'Disponible para envío';
}

/** Render stock and delivery below the buy button. */
function bsc_render_product_availability( WC_Product $product, bool $has_options ): void {
	$stock = $has_options || $product->is_type( 'variable' ) ? '' : bsc_product_stock_hint( $product );
	if ( ! $product->needs_shipping() || $product->is_on_backorder( 1 ) || ! $product->is_in_stock() ) {
		return;
	}
	bsc_render_delivery_information( $stock );
}

/** Never promise standard shipping for a basket containing items on backorder. */
function bsc_render_cart_delivery_information(): void {
	$cart = WC()->cart;
	if ( ! $cart || ! $cart->needs_shipping() ) {
		return;
	}
	foreach ( $cart->get_cart() as $line ) {
		$product = $line['data'] ?? null;
		if ( ! $product instanceof WC_Product || ! $product->is_in_stock() || $product->is_on_backorder( (int) $line['quantity'] ) ) {
			return;
		}
	}
	bsc_render_delivery_information();
}
add_action( 'woocommerce_after_cart_totals', 'bsc_render_cart_delivery_information' );

/** Display only configured ranges. The checkout and the product page share one source. */
function bsc_render_delivery_information( string $stock = '' ): void {
	$estimates = bsc_product_delivery_estimates();
	$cutoff    = $estimates ? bsc_product_dispatch_cutoff() : '';
	if ( '' === $stock && empty( $estimates ) ) {
		return;
	}
	?>
	<div class="bsc-availability">
		<?php if ( '' !== $stock ) : ?>
			<p class="bsc-availability__stock<?php echo 0 === strpos( $stock, 'Qued' ) ? ' is-low' : ''; ?>">
				<i class="fas fa-circle-check" aria-hidden="true"></i> <?php echo esc_html( $stock ); ?>
			</p>
		<?php endif; ?>
		<?php if ( $estimates ) : ?>
			<div class="bsc-availability__delivery">
				<p class="bsc-availability__heading"><i class="fas fa-truck" aria-hidden="true"></i> Tiempo estimado de entrega</p>
				<ul>
					<?php foreach ( $estimates as $line ) : ?>
						<li><?php echo esc_html( $line['zone'] ); ?>: <strong><?php echo esc_html( $line['days'] . ' días hábiles' ); ?></strong></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( '' !== $cutoff ) : ?>
					<p class="bsc-availability__cutoff">Si pagas antes de las <?php echo esc_html( bsc_product_dispatch_cutoff_label( $cutoff ) ); ?> en un día hábil, despachamos ese mismo día.</p>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

<?php
/**
 * BSC-17: combos en WooCommerce local. Agotamiento de un componente (también variación),
 * cantidades frente a stock, IVA calculado por WooCommerce, cambio de cantidades y devoluciones.
 * Run: BSC_LOCAL_INTEGRATION=1 php tests/combo-integration.php (solo WordPress local bsc.local).
 * Productos, clase de impuesto, tasa y pedidos sintéticos; todo se borra al final. Sin correo ni red.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
// Bloqueos antes de cargar WordPress: ningún correo ni llamada externa sale de este proceso.
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array( 'function' => static fn() => true, 'accepted_args' => 1 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'bsc_test_offline', 'offline' ), 'accepted_args' => 1 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || 'local' !== wp_get_environment_type() ) {
	exit( 2 );
}
add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
// IVA solo en este proceso y solo para la clase de impuesto sintética.
add_filter( 'pre_option_woocommerce_calc_taxes', static fn() => 'yes' );
add_filter( 'pre_option_woocommerce_prices_include_tax', static fn() => 'no' );
add_filter( 'pre_option_woocommerce_tax_round_at_subtotal', static fn() => 'no' );

$checks   = 0;
$failures = array();
function ci_check( bool $ok, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
}
function ci_reasons( array $preview ): array {
	return array_column( $preview['excluded'], 'reason' );
}
function ci_component_reasons( array $preview ): array {
	return array_column( $preview['excluded'][0]['component_exclusions'] ?? array(), 'reason' );
}
function ci_order( array $lines, int $shipping ): WC_Order {
	$order = wc_create_order();
	$order->set_currency( 'COP' );
	foreach ( $lines as $line ) {
		$order->add_product( $line['product'], $line['qty'], array( 'subtotal' => $line['qty'] * $line['unit'], 'total' => $line['qty'] * $line['unit'] * 0.9 ) );
	}
	$ship = new WC_Order_Item_Shipping();
	$ship->set_method_title( 'BSC17 QA envío' );
	$ship->set_total( $shipping );
	$order->add_item( $ship );
	$order->calculate_totals( true );
	$order->save();
	return wc_get_order( $order->get_id() );
}
function ci_item( WC_Order $order, int $product_id ): WC_Order_Item_Product {
	foreach ( $order->get_items() as $item ) {
		if ( $item->get_variation_id() === $product_id || ( ! $item->get_variation_id() && $item->get_product_id() === $product_id ) ) {
			return $item;
		}
	}
	throw new RuntimeException( 'missing_item' );
}
function ci_refund( WC_Order $order, WC_Order_Item_Product $item, int $qty ) {
	$unit_total = (float) $item->get_total() / $item->get_quantity();
	$taxes      = array();
	foreach ( $item->get_taxes()['total'] as $rate_id => $tax ) {
		$taxes[ $rate_id ] = (float) $tax / $item->get_quantity() * $qty;
	}
	return wc_create_refund( array(
		'order_id'      => $order->get_id(),
		'amount'        => $unit_total * $qty + array_sum( $taxes ),
		'reason'        => 'BSC17 QA devolución sintética',
		'restock_items' => false,
		'line_items'    => array( $item->get_id() => array( 'qty' => $qty, 'refund_total' => $unit_total * $qty, 'refund_tax' => $taxes ) ),
	) );
}

$suffix     = strtolower( wp_generate_password( 6, false ) );
$tax_slug   = '';
$tax_rate   = 0;
$products   = array();
$orders     = array();
$cron_before = _get_cron_array();
$cron_before = is_array( $cron_before ) ? $cron_before : array();
try {
	$class = WC_Tax::create_tax_class( 'BSC17 QA ' . $suffix );
	if ( is_wp_error( $class ) ) {
		throw new RuntimeException( 'tax_class' );
	}
	$tax_slug = $class['slug'];
	$tax_rate = WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => '', 'tax_rate' => '19.0000', 'tax_rate_name' => 'IVA QA', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_order' => 0, 'tax_rate_class' => $tax_slug ) );

	$source = new WC_Product_Simple();
	$source->set_name( 'BSC17 QA fuente ' . $suffix );
	$source->set_status( 'draft' );
	$source->set_regular_price( '50000' );
	$source->save();
	$products[] = $source->get_id();

	$cleanser = new WC_Product_Simple();
	$cleanser->set_name( 'BSC17 QA limpiador ' . $suffix );
	$cleanser->set_status( 'publish' );
	$cleanser->set_regular_price( '40000' );
	$cleanser->set_tax_class( $tax_slug );
	$cleanser->save();
	$products[] = $cleanser->get_id();
	update_post_meta( $cleanser->get_id(), '_stock_bodega', 2 );
	update_post_meta( $cleanser->get_id(), '_stock_tienda', 1 );
	BSC_Stock::sync_stock_status( $cleanser->get_id() );

	$serum = new WC_Product_Variable();
	$serum->set_name( 'BSC17 QA sérum ' . $suffix );
	$serum->set_status( 'publish' );
	$serum->set_tax_class( $tax_slug );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Tamano QA' );
	$attribute->set_options( array( '30 ml', '50 ml' ) );
	$attribute->set_visible( true );
	$attribute->set_variation( true );
	$serum->set_attributes( array( $attribute ) );
	$serum->save();
	$products[] = $serum->get_id();
	$variations = array();
	foreach ( array( '30 ml' => 2, '50 ml' => 5 ) as $size => $stock ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $serum->get_id() );
		$variation->set_attributes( array( 'tamano-qa' => $size ) );
		$variation->set_regular_price( '60000' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( $stock );
		$variation->save();
		$variations[ $size ] = $variation->get_id();
		$products[] = $variation->get_id();
	}
	WC_Product_Variable::sync( $serum->get_id() );
	$small = $variations['30 ml'];

	$component = static fn( int $product, int $variation = 0, int $qty = 1 ): array => array_filter( array(
		'source_id'    => $source->get_id(),
		'product_id'   => $product,
		'variation_id' => $variation,
		'approved'     => true,
		'reason'       => 'Componente de combo aprobado',
		'evidence'     => 'BSC-95-QA',
		'quantity'     => $qty,
	) );
	$combo = static fn( int $cleanser_qty = 1, int $serum_qty = 1 ): array => array(
		'source_ids' => array( $source->get_id() ),
		'components' => array( $component( $cleanser->get_id(), 0, $cleanser_qty ), $component( $serum->get_id(), $small, $serum_qty ) ),
		'approved'   => true,
		'reason'     => 'Componente de combo aprobado',
		'evidence'   => 'BSC-95-QA-C1',
		'economics'  => array( 'gross_item_revenue_cop' => 100000, 'discount_cop' => 10000, 'cogs_cop' => 43000, 'incremental_shipping_cop' => 12000, 'minimum_contribution_rate' => 0.25 ),
	);

	// Disponibilidad y cantidades frente al stock real de bodega/tienda y de la variación.
	$preview = bsc_build_combo_preview( array( $combo() ) );
	ci_check( 1 === count( $preview['combos'] ) && $small === $preview['combos'][0]['components'][1]['variation_id'], 'Combo con stock en ambos componentes se presenta con la variación exacta' );
	ci_check( false === $preview['activation_allowed'] && false === $preview['combos'][0]['discount_activation'], 'La vista previa no activa descuento ni combo' );
	ci_check( 1 === count( bsc_build_combo_preview( array( $combo( 3, 2 ) ) )['combos'] ), 'Cantidades iguales al stock (3 limpiadores, 2 sérum) se admiten' );
	$short = bsc_build_combo_preview( array( $combo( 4, 1 ) ) );
	ci_check( array() === $short['combos'] && array( 'component_stock_below_combo_quantity' ) === ci_reasons( $short ) && 3 === $short['excluded'][0]['component_exclusions'][0]['available'], 'Cuatro limpiadores con stock 3 bloquean el combo' );
	ci_check( 'component_stock_below_combo_quantity' === ci_reasons( bsc_build_combo_preview( array( $combo( 1, 3 ) ) ) )[0], 'Tres sérum con stock 2 de la variación bloquean el combo' );

	// Se agota la variación elegida: la otra presentación con stock no la reemplaza.
	wc_update_product_stock( $small, 0, 'set' );
	$sold_variation = bsc_build_combo_preview( array( $combo() ) );
	ci_check( array() === $sold_variation['combos'] && in_array( 'not_public_purchasable_and_in_stock', ci_component_reasons( $sold_variation ), true ), 'Variación agotada retira el combo aunque otra presentación tenga stock' );
	wc_update_product_stock( $small, 2, 'set' );
	ci_check( 1 === count( bsc_build_combo_preview( array( $combo() ) )['combos'] ), 'Al reponer la variación el combo vuelve' );

	// Se agota el limpiador en bodega y tienda.
	update_post_meta( $cleanser->get_id(), '_stock_bodega', 0 );
	update_post_meta( $cleanser->get_id(), '_stock_tienda', 0 );
	BSC_Stock::sync_stock_status( $cleanser->get_id() );
	$sold_simple = bsc_build_combo_preview( array( $combo() ) );
	ci_check( array() === $sold_simple['combos'] && 'component_unavailable_or_not_approved' === ci_reasons( $sold_simple )[0], 'Limpiador agotado retira el combo completo' );
	update_post_meta( $cleanser->get_id(), '_stock_bodega', 3 );
	BSC_Stock::sync_stock_status( $cleanser->get_id() );

	// Pedido con dos combos, 10 % de descuento por línea e IVA 19 % calculado por WooCommerce.
	$components = array(
		array( 'product_id' => $cleanser->get_id(), 'unit_cogs_cop' => 18000 ),
		array( 'product_id' => $serum->get_id(), 'variation_id' => $small, 'unit_cogs_cop' => 25000 ),
	);
	$costs = array( 'incentive_cost_cop' => 3000, 'shipping_charged_ex_tax_cop' => 10000, 'shipping_cost_cop' => 12000, 'return_shipping_cost_cop' => 0, 'minimum_contribution_rate' => 0.25 );
	$order = ci_order( array( array( 'product' => wc_get_product( $cleanser->get_id() ), 'qty' => 2, 'unit' => 40000 ), array( 'product' => wc_get_product( $small ), 'qty' => 2, 'unit' => 60000 ) ), 10000 );
	$orders[] = $order->get_id();
	ci_check( 34200.0 === (float) $order->get_total_tax() && 224200.0 === (float) $order->get_total(), 'WooCommerce cobra IVA sobre el precio con descuento (34.200; total 224.200)' );
	$read = bsc_combo_order_lines( $order, $components );
	ci_check( array() === $read['missing'] && 2 === $read['lines'][1]['quantity'] && 20520.0 === $read['lines'][1]['tax_cop'], 'El lector toma cantidad e IVA de cada línea del pedido' );
	$costs['shipping_charged_ex_tax_cop'] = (float) $order->get_shipping_total();
	$intact = bsc_calculate_combo_order_economics( $read['lines'], $costs );
	ci_check( 180000.0 === $intact['net_item_revenue_ex_tax_cop'] && 34200.0 === $intact['tax_collected_cop'] && 89000.0 === $intact['contribution_cop'] && 0.4944 === $intact['contribution_rate'], 'Dos combos: venta 180.000, IVA aparte y contribución 89.000' );
	ci_check( 'intact' === $intact['combo_status'] && 2 === $intact['sets_kept'] && true === $intact['passes_floor'], 'Pedido sin devoluciones: dos combos intactos' );

	// Devolución parcial: un sérum sin reposición y luego con reposición declarada.
	$refund = ci_refund( $order, ci_item( $order, $small ), 1 );
	ci_check( ! is_wp_error( $refund ), 'Reembolso parcial sintético creado' );
	$order    = wc_get_order( $order->get_id() );
	$damaged  = bsc_calculate_combo_order_economics( bsc_combo_order_lines( $order, $components )['lines'], $costs );
	ci_check( 1 === $damaged['refunded_units'] && 126000.0 === $damaged['net_item_revenue_ex_tax_cop'] && 23940.0 === $damaged['tax_collected_cop'], 'La devolución resta 54.000 de venta y 10.260 de IVA' );
	ci_check( 'partially_returned' === $damaged['combo_status'] && 1 === $damaged['sets_kept'] && 86000.0 === $damaged['cogs_cop'] && 35000.0 === $damaged['contribution_cop'], 'Sin reposición el costo se mantiene: contribución 35.000 y un combo conservado' );
	$restocked = bsc_calculate_combo_order_economics( bsc_combo_order_lines( $order, $components, array( 1 => 1 ) )['lines'], $costs );
	ci_check( 61000.0 === $restocked['cogs_cop'] && 60000.0 === $restocked['contribution_cop'] && 0.4762 === $restocked['contribution_rate'], 'Con reposición se recupera el costo: contribución 60.000' );
	$return_cost = bsc_calculate_combo_order_economics( bsc_combo_order_lines( $order, $components )['lines'], array_merge( $costs, array( 'return_shipping_cost_cop' => 8000 ) ) );
	ci_check( 27000.0 === $return_cost['contribution_cop'] && 0.2143 === $return_cost['contribution_rate'] && false === $return_cost['passes_floor'], 'La guía de devolución deja el pedido bajo el piso' );

	// Cambio de cantidad en un pedido: de un combo a tres; WooCommerce recalcula el IVA.
	$second = ci_order( array( array( 'product' => wc_get_product( $cleanser->get_id() ), 'qty' => 1, 'unit' => 40000 ), array( 'product' => wc_get_product( $small ), 'qty' => 1, 'unit' => 60000 ) ), 0 );
	$orders[] = $second->get_id();
	$costs['shipping_charged_ex_tax_cop'] = 0;
	$single = bsc_calculate_combo_order_economics( bsc_combo_order_lines( $second, $components )['lines'], $costs );
	ci_check( 1 === $single['sets_ordered'] && 17100.0 === $single['tax_collected_cop'] && 32000.0 === $single['contribution_cop'], 'Un combo: IVA 17.100 y contribución 32.000' );
	foreach ( array( $cleanser->get_id() => 40000, $small => 60000 ) as $product_id => $unit ) {
		$item = ci_item( $second, $product_id );
		$item->set_quantity( 3 );
		$item->set_subtotal( 3 * $unit );
		$item->set_total( 3 * $unit * 0.9 );
		$item->save();
	}
	$second->calculate_totals( true );
	$second->save();
	$second = wc_get_order( $second->get_id() );
	$triple = bsc_calculate_combo_order_economics( bsc_combo_order_lines( $second, $components )['lines'], $costs );
	ci_check( 51300.0 === (float) $second->get_total_tax() && 51300.0 === $triple['tax_collected_cop'], 'Tres combos: WooCommerce y la vista previa coinciden en IVA 51.300' );
	ci_check( 3 === $triple['sets_ordered'] && 126000.0 === $triple['contribution_cop'] && 42000.0 === $triple['contribution_per_kept_set_cop'], 'Tres combos: contribución 126.000, 42.000 por combo' );

	// Devolver todos los sérum disuelve el combo.
	ci_check( ! is_wp_error( ci_refund( $second, ci_item( $second, $small ), 3 ) ), 'Reembolso de todos los sérum creado' );
	$dissolved = bsc_calculate_combo_order_economics( bsc_combo_order_lines( wc_get_order( $second->get_id() ), $components )['lines'], $costs );
	ci_check( 'dissolved' === $dissolved['combo_status'] && 0 === $dissolved['sets_kept'] && false === $dissolved['passes_floor'], 'Sin el sérum el combo queda disuelto y no pasa el piso' );

	// Pedido que no trae la variación del combo.
	$third = ci_order( array( array( 'product' => wc_get_product( $cleanser->get_id() ), 'qty' => 1, 'unit' => 40000 ), array( 'product' => wc_get_product( $variations['50 ml'] ), 'qty' => 1, 'unit' => 60000 ) ), 0 );
	$orders[] = $third->get_id();
	$missing = bsc_combo_order_lines( $third, $components );
	ci_check( array( 1 ) === $missing['missing'] && false === bsc_calculate_combo_order_economics( $missing['lines'], $costs )['available'], 'Otra presentación no cuenta como componente del combo' );
	ci_check( false === strpos( wp_json_encode( array( $intact, $damaged, $triple ) ), '@' ), 'La salida no lleva datos personales' );
} catch ( Throwable $error ) {
	ci_check( false, 'Error inesperado: ' . get_class( $error ) . ' ' . $error->getMessage() );
} finally {
	foreach ( $orders as $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			foreach ( $order->get_refunds() as $refund ) {
				$refund_items = array_keys( $refund->get_items( array( 'line_item', 'tax', 'shipping', 'fee' ) ) );
				$refund->delete( true );
				// El borrado de un reembolso HPOS deja sus líneas; se quitan aparte.
				array_map( 'wc_delete_order_item', $refund_items );
			}
			$order->delete( true );
		}
	}
	foreach ( array_reverse( $products ) as $product_id ) {
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$product->delete( true );
		}
		wc_delete_product_transients( $product_id );
	}
	if ( $tax_rate ) {
		WC_Tax::_delete_tax_rate( $tax_rate );
	}
	if ( '' !== $tax_slug ) {
		WC_Tax::delete_tax_class_by( 'slug', $tax_slug );
	}
	$cron_after = _get_cron_array();
	foreach ( is_array( $cron_after ) ? $cron_after : array() as $timestamp => $hooks ) {
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $key => $event ) {
				if ( ! isset( $cron_before[ $timestamp ][ $hook ][ $key ] ) ) {
					wp_unschedule_event( $timestamp, $hook, $event['args'] );
				}
			}
		}
	}
	$left = 0;
	foreach ( $orders as $order_id ) {
		$left += wc_get_order( $order_id ) ? 1 : 0;
	}
	foreach ( $products as $product_id ) {
		$left += get_post( $product_id ) ? 1 : 0;
	}
	global $wpdb;
	$left += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items WHERE order_item_name LIKE %s", '%' . $wpdb->esc_like( $suffix ) . '%' ) );
	ci_check( 0 === $left, 'Limpieza: no quedan pedidos, líneas ni productos sintéticos' );
}

echo PHP_EOL . ( $checks - count( $failures ) ) . '/' . $checks . ' comprobaciones' . PHP_EOL;
exit( $failures ? 1 : 0 );

<?php
/** Offline contract checks for curated, reversible complement suggestions. */
define( 'ABSPATH', __DIR__ );

function absint( $value ): int { return abs( (int) $value ); }

class WC_Product {
	public function __construct( public int $id, public string $name, public bool $stock = true, public bool $purchasable = true, public string $status = 'publish', public bool $variable = false, public string $price = '10000' ) {}
	public function get_id(): int { return $this->id; }
	public function get_name(): string { return $this->name; }
	public function get_parent_id(): int { return 0; }
	public function get_status(): string { return $this->status; }
	public function get_price(): string { return $this->price; }
	public function is_purchasable(): bool { return $this->purchasable; }
	public function is_in_stock(): bool { return $this->stock; }
	public function is_type( string $type ): bool { return 'variable' === $type && $this->variable; }
}

class WC_Product_Variation extends WC_Product {
	public function __construct( int $id, public int $parent_id, string $name, bool $stock = true ) { parent::__construct( $id, $name, $stock ); }
	public function get_parent_id(): int { return $this->parent_id; }
}

$GLOBALS['bsc_preview_products'] = array(
	1  => new WC_Product( 1, 'Producto base' ),
	11 => new WC_Product( 11, 'Complemento disponible', true, true, 'publish', false, '18000' ),
	12 => new WC_Product( 12, 'Complemento agotado', false ),
	13 => new WC_Product( 13, 'Producto variable', true, true, 'publish', true ),
	14 => new WC_Product( 14, 'Producto padre de variación', true, true, 'publish', true ),
	15 => new WC_Product_Variation( 15, 14, 'Variante exacta', true ),
	16 => new WC_Product( 16, 'Ya en la bolsa' ),
	17 => new WC_Product( 17, 'Pendiente de revisión' ),
	18 => new WC_Product( 18, 'Producto con variante BSC' ),
);
$GLOBALS['bsc_preview_variants'] = array(
	18 => array(
		array( 'key' => 'tone-a', 'enabled' => true, 'stock_bodega' => 2, 'stock_tienda' => 1, 'regular_price' => '22000' ),
		array( 'key' => 'tone-out', 'enabled' => true, 'stock_bodega' => 0, 'stock_tienda' => 0, 'regular_price' => '22000' ),
		array( 'key' => 'tone-disabled', 'enabled' => false, 'stock_bodega' => 9, 'stock_tienda' => 9, 'regular_price' => '22000' ),
	),
);
function wc_get_product( int $id ): ?WC_Product { return $GLOBALS['bsc_preview_products'][ $id ] ?? null; }
function bsc_product_is_publicly_listable( WC_Product $product ): bool { return 'publish' === $product->get_status(); }
function bsc_get_product_variant_matrix( int $product_id, bool $include_disabled = false ): array { return $GLOBALS['bsc_preview_variants'][ $product_id ] ?? array(); }
function bsc_find_product_variant_matrix_row( int $product_id, string $variant_key = '' ): ?array {
	foreach ( bsc_get_product_variant_matrix( $product_id, true ) as $row ) {
		if ( $row['key'] === $variant_key && ! empty( $row['enabled'] ) ) { return $row; }
	}
	return null;
}
function bsc_product_variant_is_publicly_available( array $variant ): bool { return ! empty( $variant['enabled'] ) && bsc_product_variant_stock_total( $variant ) > 0; }
function bsc_product_variant_stock_total( array $variant ): int { return max( 0, (int) $variant['stock_bodega'] ) + max( 0, (int) $variant['stock_tienda'] ); }
function bsc_product_variant_effective_price( array $variant ): string { return (string) $variant['regular_price']; }
// Units by stock pool, as the bag reads them; null means the product has no managed quantity.
$GLOBALS['bsc_preview_stock'] = array( '11' => 3, '15' => 1, '18:tone-a' => 3 );
function bsc_cart_item_stock_total( array $item ): ?int {
	if ( '' !== $item['bsc_product_variant_key'] ) { return $GLOBALS['bsc_preview_stock'][ $item['product_id'] . ':' . $item['bsc_product_variant_key'] ] ?? 0; }
	return $GLOBALS['bsc_preview_stock'][ (string) ( $item['variation_id'] ?: $item['product_id'] ) ] ?? null;
}

require dirname( __DIR__ ) . '/inc/product/complement-preview.php';

function preview_check( bool $pass, string $message ): void {
	if ( ! $pass ) {
		throw new RuntimeException( $message );
	}
	echo 'PASS ' . $message . PHP_EOL;
}

$approved = static fn( int $product, int $variation = 0, int $source = 1 ): array => array(
	'source_id'    => $source,
	'product_id'   => $product,
	'variation_id' => $variation,
	'approved'     => true,
	'reason'       => 'Complemento de rutina revisado',
	'evidence'     => 'Revisión comercial sintética R-01',
);
$rules = array(
	$approved( 11 ),
	$approved( 11 ),
	$approved( 12 ),
	$approved( 13 ),
	$approved( 14, 15 ),
	$approved( 16 ),
	array( 'source_id' => 1, 'product_id' => 17, 'approved' => false ),
	$approved( 11, 0, 999 ),
);
$before = array_map( static fn( WC_Product $product ): string => $product->get_price(), $GLOBALS['bsc_preview_products'] );
$preview = bsc_build_complement_preview( array( 1 ), $rules, array( 16 ) );

preview_check( 2 === count( $preview['suggestions'] ), 'Solo una compatibilidad revisada simple y una variante exacta' );
preview_check( 11 === $preview['suggestions'][0]['product_id'] && 15 === $preview['suggestions'][1]['variation_id'], 'Sugerencia conserva el ID de variante aprobado' );
preview_check( 'explicit_add_to_cart' === $preview['suggestions'][0]['action'] && true === $preview['suggestions'][0]['reversible'], 'La sugerencia requiere una adición explícita y es reversible' );
preview_check( false === $preview['activation_allowed'] && false === $preview['suggestions'][0]['price_change'], 'Preview no activa recomendación ni precio' );
preview_check( in_array( 'not_public_purchasable_and_in_stock', array_column( $preview['excluded'], 'reason' ), true ), 'Producto agotado excluido' );
preview_check( in_array( 'variable_product_requires_exact_variant', array_column( $preview['excluded'], 'reason' ), true ), 'Producto variable sin variante exacta excluido' );
preview_check( in_array( 'compatibility_requires_approval_and_evidence', array_column( $preview['excluded'], 'reason' ), true ), 'Compatibilidad sin evidencia y aprobación excluida' );
preview_check( $before === array_map( static fn( WC_Product $product ): string => $product->get_price(), $GLOBALS['bsc_preview_products'] ), 'Preview no cambia precios ni objetos de producto' );
preview_check( array() === bsc_build_complement_preview( array( 1 ), $rules, array(), 0 )['suggestions'], 'Límite cero produce preview vacío' );
$variant_rule = array( 'source_id' => 1, 'product_id' => 18, 'variant_key' => 'tone-a', 'approved' => true, 'reason' => 'Tono revisado', 'evidence' => 'R-18' );
$variant_preview = bsc_build_complement_preview( array( 1 ), array( $variant_rule ) );
preview_check( 'tone-a' === $variant_preview['suggestions'][0]['variant_key'] && '22000' === $variant_preview['suggestions'][0]['price'], 'La variación BSC conserva clave y precio de la matriz vigente' );
$variant_rule['variant_key'] = 'tone-out';
$out_variant = bsc_build_complement_preview( array( 1 ), array( $variant_rule ) );
preview_check( 'custom_variant_missing_disabled_or_out_of_stock' === $out_variant['excluded'][0]['reason'], 'Variación BSC agotada excluida aunque el producto padre tenga stock' );
$variant_rule['variant_key'] = 'tone-a';
unset( $variant_rule['variant_key'] );
$missing_variant = bsc_build_complement_preview( array( 1 ), array( $variant_rule ) );
preview_check( 'custom_variant_requires_exact_key' === $missing_variant['excluded'][0]['reason'], 'Producto con variantes BSC exige seleccionar la clave exacta' );

$margin = bsc_calculate_complement_margin_preview( array(
	'gross_item_revenue_cop' => 18000,
	'discount_cop' => 1000,
	'cogs_cop' => 9000,
	'incremental_shipping_cop' => 2000,
	'minimum_contribution_rate' => 0.40,
) );
preview_check( 6000.0 === $margin['contribution_cop'] && false === $margin['passes_floor'], 'La contribución usa venta neta, costo y envío incremental' );
preview_check( false === $margin['activation_allowed'], 'El margen calculado sigue siendo solo una revisión' );
$missing_cost = bsc_calculate_complement_margin_preview( array( 'gross_item_revenue_cop' => 18000, 'discount_cop' => 1000, 'incremental_shipping_cop' => 0, 'minimum_contribution_rate' => 0.20 ) );
preview_check( false === $missing_cost['available'] && false === $missing_cost['passes_floor'], 'Sin costo conocido no se declara margen ni aprobación' );

$combo = array(
	'source_ids' => array( 1 ),
	'components' => array( $approved( 11 ), $approved( 14, 15 ) ),
	'approved' => true,
	'reason' => 'Rutina revisada en conjunto',
	'evidence' => 'QA-COMBO-01',
	'economics' => array(
		'gross_item_revenue_cop' => 40000,
		'discount_cop' => 2000,
		'cogs_cop' => 20000,
		'incremental_shipping_cop' => 5000,
		'minimum_contribution_rate' => 0.25,
	),
);
$combo_preview = bsc_build_combo_preview( array( $combo ) );
preview_check( 1 === count( $combo_preview['combos'] ) && 2 === count( $combo_preview['combos'][0]['components'] ), 'Combo preview requires every exact component and margin floor' );
preview_check( false === $combo_preview['combos'][0]['discount_activation'] && false === $combo_preview['activation_allowed'], 'Combo preview cannot activate a discount or recommendation' );
$bad_combo = $combo;
$bad_combo['components'][1] = $approved( 12 );
$blocked_combo = bsc_build_combo_preview( array( $bad_combo ) );
preview_check( array() === $blocked_combo['combos'] && 'component_unavailable_or_not_approved' === $blocked_combo['excluded'][0]['reason'], 'An exhausted combo component blocks the full bundle' );
$unapproved_combo = $combo;
$unapproved_combo['approved'] = false;
preview_check( 'combo_requires_approval_and_evidence' === bsc_build_combo_preview( array( $unapproved_combo ) )['excluded'][0]['reason'], 'El combo completo exige aprobación y referencia separadas' );

$cli_input = array(
	'source_ids' => array( 1 ),
	'rules' => array( array( 'source_id' => 1, 'product_id' => 11, 'approved' => true, 'reason_code' => 'routine_pair', 'evidence_ref' => 'BSC-95' ) ),
	'combos' => array(),
);
$normalized = bsc_normalize_complement_preview_input( $cli_input );
preview_check( 'BSC-95' === $normalized['rules'][0]['evidence'] && 'Complemento de rutina aprobado' === $normalized['rules'][0]['reason'], 'CLI normaliza reglas a referencia y texto cerrado sin PII' );
foreach ( array(
	array_merge( $cli_input, array( 'email' => 'qa@example.invalid' ) ),
	array( 'source_ids' => array( '1' ), 'rules' => array() ),
	array( 'source_ids' => array( 1 ), 'rules' => array( array( 'source_id' => 1, 'product_id' => 11, 'approved' => true, 'reason_code' => 'custom freeform', 'evidence_ref' => 'QA-RULE-01' ) ) ),
	array( 'source_ids' => array( 1 ), 'rules' => array( array( 'source_id' => 1, 'product_id' => 11, 'approved' => true, 'reason_code' => 'routine_pair', 'evidence_ref' => 'PERSONA' ) ) ),
	array( 'source_ids' => array( 1 ), 'rules' => array( array( 'source_id' => 1, 'product_id' => 18, 'approved' => true, 'reason_code' => 'routine_pair', 'evidence_ref' => 'BSC-95', 'variant_key' => 'Tone A' ) ) ),
) as $bad_input ) {
	$rejected = false;
	try { bsc_normalize_complement_preview_input( $bad_input ); } catch ( InvalidArgumentException ) { $rejected = true; }
	preview_check( $rejected, 'CLI rechaza entrada fuera del contrato cerrado' );
}
$bad_bundle = $cli_input;
$bad_bundle['combos'] = array( array( 'source_ids' => array( 1 ), 'components' => array( $cli_input['rules'][0], $cli_input['rules'][0] ), 'approved' => true, 'reason_code' => 'bundle_component', 'evidence_ref' => 'BSC-95-COMBO', 'economics' => array( 'gross_item_revenue_cop' => 10000 ) ) );
$rejected = false;
try { bsc_normalize_complement_preview_input( $bad_bundle ); } catch ( InvalidArgumentException $exception ) { $rejected = 'complete_combo_economics_required' === $exception->getMessage(); }
preview_check( $rejected, 'CLI bloquea combos sin todos los datos económicos' );

// BSC-17: cantidades por componente frente al stock vigente.
$qty_combo = $combo;
$qty_combo['components'][0]['quantity'] = 3;
$qty_preview = bsc_build_combo_preview( array( $qty_combo ) );
preview_check( 1 === count( $qty_preview['combos'] ) && 3 === $qty_preview['combos'][0]['components'][0]['quantity'] && 1 === $qty_preview['combos'][0]['components'][1]['quantity'], 'Combo con 3 unidades de un componente y stock 3 se presenta con su cantidad' );
$qty_combo['components'][0]['quantity'] = 4;
$short_preview = bsc_build_combo_preview( array( $qty_combo ) );
preview_check( array() === $short_preview['combos'] && 'component_stock_below_combo_quantity' === $short_preview['excluded'][0]['reason'] && 3 === $short_preview['excluded'][0]['component_exclusions'][0]['available'], 'Pedir más unidades que el stock bloquea el combo completo' );
$qty_combo['components'][0]['quantity'] = 1;
$qty_combo['components'][1]['quantity'] = 2;
preview_check( 'component_stock_below_combo_quantity' === bsc_build_combo_preview( array( $qty_combo ) )['excluded'][0]['reason'], 'La variante Woo con una unidad no cubre dos por combo' );
$GLOBALS['bsc_preview_stock']['15'] = 0;
$qty_combo['components'][1]['quantity'] = 1;
preview_check( 'component_stock_below_combo_quantity' === bsc_build_combo_preview( array( $qty_combo ) )['excluded'][0]['reason'], 'Variante agotada en el inventario bloquea el combo aunque el estado diga disponible' );
$GLOBALS['bsc_preview_stock']['15'] = 1;
$unmanaged = $combo;
$unmanaged['components'][0] = $approved( 16 );
$unmanaged['components'][0]['quantity'] = 2;
preview_check( 'component_stock_below_combo_quantity' === bsc_build_combo_preview( array( $unmanaged ) )['excluded'][0]['reason'], 'Sin cantidad administrada solo se admite una unidad' );
$variant_combo = $combo;
$variant_combo['components'][1] = array_merge( $variant_rule, array( 'variant_key' => 'tone-a', 'quantity' => 3 ) );
preview_check( 1 === count( bsc_build_combo_preview( array( $variant_combo ) )['combos'] ), 'Variante BSC con stock suficiente se admite' );
$GLOBALS['bsc_preview_variants'][18][0]['stock_bodega'] = 0;
$GLOBALS['bsc_preview_variants'][18][0]['stock_tienda'] = 0;
$sold_variant = bsc_build_combo_preview( array( $variant_combo ) );
preview_check( array() === $sold_variant['combos'] && 'custom_variant_missing_disabled_or_out_of_stock' === $sold_variant['excluded'][0]['component_exclusions'][0]['reason'], 'Agotar la variante BSC de un componente retira el combo' );
$qty_input = $cli_input;
$qty_input['rules'] = array();
$qty_input['combos'] = array( array( 'source_ids' => array( 1 ), 'components' => array( array_merge( $cli_input['rules'][0], array( 'quantity' => 2 ) ), array( 'source_id' => 1, 'product_id' => 15, 'approved' => true, 'reason_code' => 'bundle_component', 'evidence_ref' => 'BSC-95-B' ) ), 'approved' => true, 'reason_code' => 'bundle_component', 'evidence_ref' => 'BSC-95-COMBO', 'economics' => array( 'gross_item_revenue_cop' => 10000, 'discount_cop' => 0, 'cogs_cop' => 5000, 'incremental_shipping_cop' => 0, 'minimum_contribution_rate' => 0.2 ) ) );
$normalized_qty = bsc_normalize_complement_preview_input( $qty_input );
preview_check( 2 === $normalized_qty['combos'][0]['components'][0]['quantity'] && 1 === $normalized_qty['combos'][0]['components'][1]['quantity'], 'CLI acepta cantidad por componente y usa 1 por defecto' );
foreach ( array( 0, 11, '2' ) as $bad_qty ) {
	$qty_input['combos'][0]['components'][0]['quantity'] = $bad_qty;
	$rejected = false;
	try { bsc_normalize_complement_preview_input( $qty_input ); } catch ( InvalidArgumentException $exception ) { $rejected = 'invalid_component_quantity' === $exception->getMessage(); }
	preview_check( $rejected, 'CLI rechaza cantidad de componente fuera de 1..10' );
}
$rule_with_qty = $cli_input;
$rule_with_qty['rules'][0]['quantity'] = 2;
$rejected = false;
try { bsc_normalize_complement_preview_input( $rule_with_qty ); } catch ( InvalidArgumentException ) { $rejected = true; }
preview_check( $rejected, 'Una regla suelta no admite cantidad' );

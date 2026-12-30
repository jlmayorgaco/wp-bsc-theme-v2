<?php
/** Reviewed alternatives for out-of-stock products. Never substitute cart lines. */
defined( 'ABSPATH' ) || exit;

add_action( 'woocommerce_product_options_related', static function (): void {
	global $product_object;
	if ( ! $product_object instanceof WC_Product || ! current_user_can( 'edit_post', $product_object->get_id() ) ) {
		return;
	}
	?>
	<p class="form-field">
		<label for="bsc_alternatives">Alternativas si se agota</label>
		<select class="wc-product-search" multiple="multiple" data-sortable="true" id="bsc_alternatives" name="bsc_alternatives[]"
			data-placeholder="Buscar producto" data-action="woocommerce_json_search_products" data-exclude="<?php echo (int) $product_object->get_id(); ?>">
			<?php foreach ( wp_parse_id_list( $product_object->get_meta( '_bsc_alternatives', true ) ) as $id ) :
				$item = wc_get_product( $id );
				if ( $item instanceof WC_Product ) : ?>
					<option value="<?php echo (int) $id; ?>" selected><?php echo esc_html( wp_strip_all_tags( $item->get_formatted_name() ) ); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
		<input type="hidden" name="bsc_alternatives_present" value="1">
		<span class="description">Elige hasta tres referencias revisadas por uso, tamaño y precio. Solo se mostrarán las disponibles.</span>
	</p>
	<?php
} );

add_action( 'woocommerce_admin_process_product_object', static function ( WC_Product $product ): void {
	// WooCommerce checks the product nonce before dispatch. Absent field means a different editor.
	if ( ! current_user_can( 'edit_post', $product->get_id() ) || '1' !== ( $_POST['bsc_alternatives_present'] ?? '' ) ) {
		return;
	}
	$raw = $_POST['bsc_alternatives'] ?? array();
	if ( ! is_array( $raw ) ) {
		return;
	}
	$ids = array_filter( wp_parse_id_list( array_filter( $raw, 'is_scalar' ) ), static function ( $id ) use ( $product ) {
		return $id && $product->get_id() !== $id && 'product' === get_post_type( $id ) && current_user_can( 'read_post', $id );
	} );
	$product->update_meta_data( '_bsc_alternatives', array_slice( array_values( $ids ), 0, 3 ) );
} );

function bsc_product_alternatives( WC_Product $source ): array {
	if ( $source->is_in_stock() ) {
		return array();
	}
	$items = array();
	foreach ( array_slice( wp_parse_id_list( $source->get_meta( '_bsc_alternatives', true ) ), 0, 3 ) as $id ) {
		if ( ! $id || $id === $source->get_id() ) {
			continue;
		}
		$item = wc_get_product( $id );
		if ( ! $item instanceof WC_Product || ! $item->is_type( array( 'simple', 'variable' ) )
			|| ! bsc_product_is_publicly_listable( $item ) || ! $item->is_purchasable()
			|| 'instock' !== $item->get_stock_status() || (float) $item->get_price() <= 0
			|| $item->get_meta( '_bsc_workshop_id', true ) || '' !== (string) get_post_field( 'post_password', $id, 'raw' ) ) {
			continue;
		}
		if ( $item->is_type( 'simple' ) && bsc_get_product_variant_matrix( $id, true ) && ! bsc_shopping_choices( $item ) ) {
			continue;
		}
		$items[] = $item;
	}
	return $items;
}

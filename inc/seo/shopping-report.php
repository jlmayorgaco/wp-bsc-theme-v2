<?php
/** Preview the Google feed in Products, without exporting customer data or contacting Google. */
defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', static function (): void {
	if ( class_exists( 'WooCommerce' ) ) {
		add_submenu_page( 'edit.php?post_type=product', 'Catálogo de Google Shopping', 'Google Shopping', 'manage_woocommerce', 'bsc-shopping', 'bsc_shopping_report' );
	}
}, 60 );

/** Report exactly the same products and presentations as the feed writer, including explicit omissions. */
function bsc_shopping_report_rows( WC_Product $product, ?WC_Product $parent = null ): iterable {
	if ( ! $parent && $product->is_type( 'variable' ) && $product->get_children() ) {
		foreach ( $product->get_children() as $id ) {
			$variation = wc_get_product( $id );
			if ( $variation instanceof WC_Product ) {
				yield from bsc_shopping_report_rows( $variation, $product );
			}
		}
		return;
	}
	$reason = bsc_merchant_center_exclusion_reason( $product, $parent );
	if ( $reason ) {
		yield array( 'name' => $product->get_name(), 'reason' => $reason );
		return;
	}
	$choices = $parent ? array() : bsc_shopping_choices( $product );
	$brand   = bsc_merchant_center_get_brand( $product, $parent );
	foreach ( $choices ?: array( null ) as $choice ) {
		$ids = $choice ?? bsc_merchant_center_get_identifier( $product );
		$status = $choice && bsc_product_needs_option_identifiers( $product )
			? ( $ids['gtin'] || $ids['mpn'] ? 'supplied' : 'pending' )
			: bsc_merchant_identifier_status( $product, $ids );
		yield array(
			'reason' => '',
			'name' => bsc_merchant_center_get_title( $product, $parent, $choice ),
			'id' => $choice['id'] ?? bsc_merchant_center_get_item_id( $product ),
			'url' => $choice['url'] ?? $product->get_permalink(),
			'price' => $choice ? bsc_merchant_display_price( $choice['price'] ) : bsc_merchant_center_price( $product ),
			'stock' => bsc_merchant_center_get_availability( $product ),
			'brand' => $brand,
			'status' => $status,
			'gtin' => $ids['gtin'],
			'mpn' => $ids['mpn'],
		);
	}
}

function bsc_shopping_report(): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
	$search = is_string( $_GET['bsc_q'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['bsc_q'] ) ) : '';
	$page   = is_string( $_GET['paged'] ?? null ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$args = array(
		'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 25, 'paged' => $page,
		'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids',
	);
	if ( '' !== $search ) {
		if ( ctype_digit( $search ) ) {
			$args['post__in'] = array( absint( $search ) );
		} else {
			$args['s'] = $search;
		}
	}
	$query = new WP_Query( $args );
	$reasons = array(
		'not_public' => 'No visible en catálogo', 'workshop' => 'Taller',
		'out_of_stock' => 'Agotado. Volverá al feed cuando haya existencias.',
		'missing_price' => 'Falta precio válido', 'not_purchasable' => 'No se puede comprar',
		'no_selectable_option' => 'Sin presentaciones disponibles', 'missing_image' => 'Falta imagen',
		'missing_title' => 'Falta título', 'missing_description' => 'Falta descripción',
	);
	$availability = array( 'in_stock' => 'Disponible', 'out_of_stock' => 'Agotado', 'backorder' => 'Bajo pedido' );
	$states = array( 'pending' => 'Revisar envase o fabricante', 'supplied' => 'Código registrado', 'not_assigned' => 'Sin código según revisión' );
	?>
	<div class="wrap">
	<h1>Catálogo de Google Shopping</h1>
	<p>Vista previa de WooCommerce. Consulta en Merchant Center la última descarga, los rechazos y las fichas aprobadas.</p>
	<p><?php if ( bsc_merchant_center_is_enabled() ) : ?>
		<a href="<?php echo esc_url( bsc_merchant_center_feed_url() ); ?>">Abrir catálogo XML</a>
	<?php else : ?>
		<strong>La publicación del catálogo está desactivada.</strong>
	<?php endif; ?></p>
	<form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>">
		<input type="hidden" name="post_type" value="product"><input type="hidden" name="page" value="bsc-shopping">
		<label for="bsc-q">Buscar por texto o ID de producto</label>
		<input id="bsc-q" type="search" name="bsc_q" value="<?php echo esc_attr( $search ); ?>">
		<button type="submit" class="button">Buscar</button>
	</form>
	<p><?php echo (int) $query->found_posts; ?> productos publicados en la selección. Cada fila incluye una oferta o el motivo de exclusión. Verifica los códigos de cada presentación en Inventario.</p>
	<table class="widefat striped">
	<thead><tr><th scope="col">Producto</th><th scope="col">Precio y existencia</th><th scope="col">Marca y códigos</th><th scope="col">Acción</th></tr></thead>
	<tbody>
	<?php foreach ( $query->posts as $id ) :
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || ! current_user_can( 'read_post', $id ) ) {
			continue;
		}
		foreach ( bsc_shopping_report_rows( $product ) as $row ) :
			?>
			<tr>
			<?php if ( $row['reason'] ) : ?>
				<th scope="row"><?php echo esc_html( $row['name'] ); ?></th>
				<td colspan="2">Excluido · <?php echo esc_html( $reasons[ $row['reason'] ] ?? 'Revisar producto' ); ?></td>
			<?php else : ?>
				<th scope="row"><a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['name'] ); ?></a><br><?php echo esc_html( $row['id'] ); ?></th>
				<td><?php echo esc_html( $row['price'] ); ?><br><?php echo esc_html( $availability[ $row['stock'] ] ); ?></td>
				<td><?php echo esc_html( $row['brand'] ?: 'Falta marca' ); ?> · <?php echo esc_html( $states[ $row['status'] ] ); ?>
				<?php foreach ( array( 'gtin', 'mpn' ) as $code ) : ?>
					<?php if ( '' !== $row[ $code ] ) : ?><br><?php echo esc_html( strtoupper( $code ) . ' ' . $row[ $code ] ); ?><?php endif; ?>
				<?php endforeach; ?></td>
			<?php endif; ?>
			<td><?php if ( current_user_can( 'edit_post', $id ) ) : ?><a href="<?php echo esc_url( get_edit_post_link( $id ) ); ?>">Editar producto</a><?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
	<?php endforeach; ?>
	</tbody></table>
	<?php
	$url = add_query_arg( array( 'post_type' => 'product', 'page' => 'bsc-shopping', 'bsc_q' => $search, 'paged' => 9999999 ), admin_url( 'edit.php' ) );
	echo wp_kses_post( paginate_links( array(
		'base' => str_replace( 'paged=9999999', 'paged=%#%', esc_url_raw( $url ) ),
		'current' => $page, 'total' => $query->max_num_pages, 'prev_text' => 'Anterior', 'next_text' => 'Siguiente',
	) ) );
	?>
	</div>
	<?php
}

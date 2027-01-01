<?php
/**
 * LOG-01: bandeja de picking. Solo administración.
 *
 * Lista los pedidos con pago acreditado que están por preparar, línea por línea (ubicación, cantidad, variante),
 * deja que el equipo de bodega verifique cada línea escaneando el SKU y solo entonces autoriza la salida.
 * No crea guías (LOG-02 lee `bsc_picking_order_is_released()`) y nunca toca el inventario.
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/bsc-picking-guides.php';

const BSC_PICKING_LINE_META    = '_bsc_picking_check';
const BSC_PICKING_ERROR_META   = '_bsc_picking_scan_error';
const BSC_PICKING_RELEASE_META = '_bsc_picking_released';
const BSC_PICKING_NOTE_META    = '_bsc_picking_packaging_note';
const BSC_PICKING_ADDRESS_META = '_bsc_picking_address_ref';

/** Si la persona actual puede operar la bandeja. */
function bsc_picking_user_can(): bool {
	return function_exists( 'bsc_current_user_has_bsc_page_access' ) && bsc_current_user_has_bsc_page_access( 'bsc-orders' );
}

/**
 * Línea de taller (entrada): no es mercancía, no se alista. La marca puede estar en la línea (checkout)
 * o solo en el producto del taller (línea añadida desde la administración).
 */
function bsc_picking_item_is_workshop( WC_Order_Item $item ): bool {
	if ( '' !== (string) $item->get_meta( '_bsc_workshop_id' ) ) {
		return true;
	}
	return $item instanceof WC_Order_Item_Product
		&& (int) $item->get_product_id() > 0
		&& '' !== (string) get_post_meta( (int) $item->get_product_id(), '_bsc_workshop_id', true );
}

/** Líneas de mercancía física del pedido. */
function bsc_picking_goods_items( WC_Order $order ): array {
	$items = array();
	foreach ( $order->get_items() as $item ) {
		if ( $item instanceof WC_Order_Item_Product && ! bsc_picking_item_is_workshop( $item ) ) {
			$items[ $item->get_id() ] = $item;
		}
	}
	return $items;
}

/** Tipo de salida: envio | recogida | encargo | venta_fisica | taller. */
function bsc_picking_order_kind( WC_Order $order ): string {
	if ( array() === bsc_picking_goods_items( $order ) && array() !== $order->get_items() ) {
		return 'taller';
	}
	if ( '1' === (string) $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
		return 'venta_fisica';
	}
	if ( '1' === (string) $order->get_meta( '_bsc_special_order', true ) ) {
		return 'encargo';
	}
	return function_exists( 'bsc_order_ships_by_carrier' ) && ! bsc_order_ships_by_carrier( $order ) ? 'recogida' : 'envio';
}

function bsc_picking_kind_label( string $kind ): string {
	$labels = array(
		'envio'        => 'Envío',
		'recogida'     => 'Recogida',
		'encargo'      => 'Encargo',
		'venta_fisica' => 'Venta física',
		'taller'       => 'Taller',
	);
	return $labels[ $kind ] ?? $kind;
}

/**
 * Pedido candidato: pago acreditado (misma regla que analítica/Wompi) y estado de preparación.
 * Pendiente, en espera, abono pendiente o pago sin confirmar nunca entran.
 */
function bsc_picking_order_is_candidate( WC_Order $order ): bool {
	return $order->has_status( array( 'processing', 'preparing' ) )
		&& function_exists( 'bsc_analytics_order_is_paid' )
		&& bsc_analytics_order_is_paid( $order );
}

/** Código esperado en el escaneo: el SKU de la línea (o el de la variante); si no tiene, el código de ubicación. */
function bsc_picking_expected_code( WC_Order_Item_Product $item ): string {
	$product = $item->get_product();
	$sku     = $product ? strtoupper( trim( (string) $product->get_sku() ) ) : '';
	if ( '' !== $sku ) {
		return $sku;
	}
	return function_exists( 'bsc_get_product_location_code' ) ? bsc_get_product_location_code( (int) $item->get_product_id() ) : '';
}

/** Huella de la línea que se verificó: si cambia producto, variante o cantidad la verificación deja de valer. */
function bsc_picking_line_fingerprint( WC_Order_Item_Product $item ): string {
	return (int) $item->get_product_id() . ':' . (int) $item->get_variation_id() . ':' . (int) $item->get_quantity();
}

function bsc_picking_line_is_verified( WC_Order_Item_Product $item ): bool {
	$check = $item->get_meta( BSC_PICKING_LINE_META, true );
	return is_array( $check ) && ( $check['fingerprint'] ?? '' ) === bsc_picking_line_fingerprint( $item );
}

/** Huella de la dirección de entrega al autorizar. */
function bsc_picking_address_fingerprint( WC_Order $order ): string {
	return md5(
		wp_json_encode(
			array(
				$order->get_shipping_address_1(),
				$order->get_shipping_address_2(),
				$order->get_shipping_city(),
				$order->get_shipping_state(),
				$order->get_billing_address_1(),
				$order->get_billing_city(),
			)
		)
	);
}

/**
 * Motivos por los que el pedido no puede salir. Vacío = listo para autorizar.
 *
 * @return string[] Códigos: payment, no_goods, unverified, scan_error, address_missing, address_change, address_changed.
 */
function bsc_picking_blockers( WC_Order $order ): array {
	$blockers = array();
	if ( ! bsc_picking_order_is_candidate( $order ) ) {
		return array( 'payment' );
	}
	$goods = bsc_picking_goods_items( $order );
	if ( array() === $goods ) {
		$blockers[] = 'no_goods';
	}
	foreach ( $goods as $item ) {
		if ( is_array( $item->get_meta( BSC_PICKING_ERROR_META, true ) ) ) {
			$blockers[] = 'scan_error';
			break;
		}
	}
	foreach ( $goods as $item ) {
		if ( ! bsc_picking_line_is_verified( $item ) ) {
			$blockers[] = 'unverified';
			break;
		}
	}
	if ( 'envio' === bsc_picking_order_kind( $order ) && '' === trim( $order->get_shipping_address_1() . $order->get_billing_address_1() ) ) {
		$blockers[] = 'address_missing';
	}
	if ( function_exists( 'bsc_orders_address_change_mark' ) && null !== bsc_orders_address_change_mark( $order ) ) {
		$blockers[] = 'address_change';
	}
	$reference = (string) $order->get_meta( BSC_PICKING_ADDRESS_META, true );
	if ( '' !== $reference && $reference !== bsc_picking_address_fingerprint( $order ) ) {
		$blockers[] = 'address_changed';
	}
	return $blockers;
}

/** Guarda la dirección con la que se empezó a preparar, si aún no hay una. */
function bsc_picking_remember_address( WC_Order $order ): void {
	if ( '' === (string) $order->get_meta( BSC_PICKING_ADDRESS_META, true ) ) {
		$order->update_meta_data( BSC_PICKING_ADDRESS_META, bsc_picking_address_fingerprint( $order ) );
		$order->save();
	}
}

/**
 * La bodega confirma que revisó la dirección nueva. Retira la autorización anterior (si la había) para que la salida
 * se vuelva a autorizar con la dirección vigente. No cambia líneas ni inventario.
 */
function bsc_picking_review_address( WC_Order $order ): bool {
	if ( ! in_array( 'address_changed', bsc_picking_blockers( $order ), true ) ) {
		return false;
	}
	$order->update_meta_data( BSC_PICKING_ADDRESS_META, bsc_picking_address_fingerprint( $order ) );
	$order->delete_meta_data( BSC_PICKING_RELEASE_META );
	$order->add_order_note( 'Picking: la bodega revisó el cambio de dirección. La salida debe autorizarse de nuevo.' );
	$order->save();
	return true;
}

function bsc_picking_blocker_label( string $code ): string {
	$labels = array(
		'payment'         => 'Pago sin acreditar o pedido fuera de preparación',
		'no_goods'        => 'No tiene mercancía para alistar',
		'unverified'      => 'Faltan líneas por verificar',
		'scan_error'      => 'Escaneo erróneo: el código o la cantidad no coinciden con la línea',
		'address_missing' => 'Falta la dirección de entrega',
		'address_change'  => 'Cambio de dirección pendiente: revisa el chat',
		'address_changed' => 'La dirección cambió después de empezar a preparar: revísala antes de autorizar',
	);
	return $labels[ $code ] ?? $code;
}

/**
 * Verifica una línea con el código escaneado. Un código distinto marca el error y no cambia inventario.
 * Con `$counted` (unidades contadas en bodega, como en la pantalla) una cantidad distinta también detiene la salida.
 *
 * @return array{ok:bool,code:string}
 */
function bsc_picking_verify_line( WC_Order $order, int $item_id, string $scanned, ?int $counted = null ): array {
	$item = $order->get_item( $item_id );
	if ( ! $item instanceof WC_Order_Item_Product || bsc_picking_item_is_workshop( $item ) ) {
		return array( 'ok' => false, 'code' => 'not_found' );
	}
	if ( ! bsc_picking_order_is_candidate( $order ) ) {
		return array( 'ok' => false, 'code' => 'payment' );
	}
	$scanned  = strtoupper( trim( sanitize_text_field( $scanned ) ) );
	$expected = bsc_picking_expected_code( $item );
	$user     = get_current_user_id();
	$wrong_code = '' === $scanned || '' === $expected || $scanned !== $expected;
	if ( $wrong_code || ( null !== $counted && $counted !== (int) $item->get_quantity() ) ) {
		$item->update_meta_data( BSC_PICKING_ERROR_META, array( 'scanned' => $scanned, 'counted' => $counted, 'user' => $user, 'at' => time() ) );
		$item->delete_meta_data( BSC_PICKING_LINE_META );
		$item->save();
		// A wrong scan withdraws any earlier release: after fixing the line the team must authorize again.
		$order->delete_meta_data( BSC_PICKING_RELEASE_META );
		$order->save();
		$order->add_order_note( sprintf( 'Picking: %s en «%s». Se detuvo la salida; el inventario no cambió.', $wrong_code ? 'escaneo erróneo' : 'cantidad contada distinta', $item->get_name() ) );
		return array( 'ok' => false, 'code' => $wrong_code ? 'mismatch' : 'quantity' );
	}
	$item->update_meta_data( BSC_PICKING_LINE_META, array( 'fingerprint' => bsc_picking_line_fingerprint( $item ), 'user' => $user, 'at' => time() ) );
	$item->delete_meta_data( BSC_PICKING_ERROR_META );
	$item->save();
	bsc_picking_remember_address( $order );
	return array( 'ok' => true, 'code' => 'verified' );
}

/**
 * Autoriza la salida de la mercancía. Sin bloqueos guarda quién y cuándo, más la dirección vigente.
 *
 * @return array{ok:bool,blockers:string[]}
 */
function bsc_picking_release( WC_Order $order ): array {
	$blockers = bsc_picking_blockers( $order );
	if ( array() !== $blockers ) {
		return array( 'ok' => false, 'blockers' => $blockers );
	}
	$order->update_meta_data(
		BSC_PICKING_RELEASE_META,
		array(
			'user'    => get_current_user_id(),
			'at'      => time(),
			'address' => bsc_picking_address_fingerprint( $order ),
			'lines'   => implode( '|', array_map( 'bsc_picking_line_fingerprint', bsc_picking_goods_items( $order ) ) ),
		)
	);
	$order->update_meta_data( BSC_PICKING_ADDRESS_META, bsc_picking_address_fingerprint( $order ) );
	$order->add_order_note( 'Picking: salida autorizada por el equipo de bodega.' );
	$order->save();
	return array( 'ok' => true, 'blockers' => array() );
}

/**
 * Lo que LOG-02 debe consultar antes de crear una guía: la autorización sigue vigente solo si el pago sigue acreditado,
 * la dirección y las líneas son las mismas y no hay bloqueos nuevos.
 */
function bsc_picking_order_is_released( WC_Order $order ): bool {
	$release = $order->get_meta( BSC_PICKING_RELEASE_META, true );
	if ( ! is_array( $release ) || array() !== bsc_picking_blockers( $order ) ) {
		return false;
	}
	return ( $release['address'] ?? '' ) === bsc_picking_address_fingerprint( $order )
		&& ( $release['lines'] ?? '' ) === implode( '|', array_map( 'bsc_picking_line_fingerprint', bsc_picking_goods_items( $order ) ) );
}

/**
 * El bulto que LOG-02 puede pasar a guía: solo la mercancía física verificada de un pedido con salida autorizada y
 * vigente que viaja por transportadora. Las entradas de taller nunca forman parte del bulto. Null si no hay nada que guiar
 * (sin autorizar, pago incierto, dirección por revisar, recogida, venta física o pedido solo de taller).
 *
 * @return array{order_id:int,lines:array<int,array{item_id:int,product_id:int,variation_id:int,code:string,quantity:int}>}|null
 */
function bsc_picking_authorized_parcel( WC_Order $order ): ?array {
	if ( ! bsc_picking_order_is_released( $order ) || ! function_exists( 'bsc_order_ships_by_carrier' ) || ! bsc_order_ships_by_carrier( $order ) ) {
		return null;
	}
	$lines = array();
	foreach ( bsc_picking_goods_items( $order ) as $item_id => $item ) {
		$lines[] = array(
			'item_id'      => (int) $item_id,
			'product_id'   => (int) $item->get_product_id(),
			'variation_id' => (int) $item->get_variation_id(),
			'code'         => bsc_picking_expected_code( $item ),
			'quantity'     => (int) $item->get_quantity(),
		);
	}
	return array() === $lines ? null : array( 'order_id' => (int) $order->get_id(), 'lines' => $lines );
}

/** Pedidos acreditados por preparar. */
function bsc_picking_get_orders( int $limit = 50 ): array {
	$limit = max( 1, min( 200, $limit ) );
	$found = array();
	// Page through the queue so unpaid orders at the front never hide paid ones behind them.
	for ( $page = 1; $page <= 10 && count( $found ) < $limit; $page++ ) {
		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array( 'processing', 'preparing' ),
				'limit'   => 100,
				'paged'   => $page,
				'orderby' => 'date',
				'order'   => 'ASC',
				'return'  => 'objects',
			)
		);
		foreach ( $orders as $o ) {
			if ( $o instanceof WC_Order && bsc_picking_order_is_candidate( $o ) ) {
				$found[] = $o;
				if ( count( $found ) >= $limit ) {
					break;
				}
			}
		}
		if ( count( $orders ) < 100 ) {
			break;
		}
	}
	return $found;
}

/**
 * Marca o desmarca un pedido como encargo. Solo el equipo (bandeja o edit_shop_orders).
 * Deja una nota interna con quién y cuándo; no incluye datos del cliente.
 * Devuelve false si no hay permiso; true si quedó en el estado pedido (haya cambiado o no).
 */
function bsc_picking_set_special_order( WC_Order $order, bool $flag ): bool {
	if ( ! bsc_picking_user_can() && ! current_user_can( 'edit_shop_orders' ) ) {
		return false;
	}
	if ( ( '1' === (string) $order->get_meta( '_bsc_special_order', true ) ) === $flag ) {
		return true;
	}
	if ( $flag ) {
		$order->update_meta_data( '_bsc_special_order', '1' );
	} else {
		$order->delete_meta_data( '_bsc_special_order' );
	}
	$user = wp_get_current_user();
	$order->add_order_note(
		sprintf(
			'Encargo: %s por %s el %s.',
			$flag ? 'marcado' : 'desmarcado',
			'' !== (string) $user->display_name ? $user->display_name : 'usuario #' . $user->ID,
			wp_date( 'Y-m-d H:i' )
		)
	);
	$order->save();
	return true;
}

/** Casilla "Encargo" en la pantalla de edición del pedido (HPOS y legado). */
add_action( 'woocommerce_admin_order_data_after_order_details', 'bsc_picking_render_special_order_field' );
function bsc_picking_render_special_order_field( $order ): void {
	if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_orders' ) ) {
		return;
	}
	wp_nonce_field( 'bsc_special_order', 'bsc_special_order_nonce' );
	?>
	<p class="form-field form-field-wide">
		<input type="hidden" name="bsc_special_order_present" value="1">
		<label for="bsc_special_order">
			<input type="checkbox" id="bsc_special_order" name="bsc_special_order" value="1" <?php checked( '1', (string) $order->get_meta( '_bsc_special_order', true ) ); ?>>
			Encargo (pedido especial)
		</label>
	</p>
	<?php
}

add_action( 'woocommerce_process_shop_order_meta', 'bsc_picking_save_special_order_field', 20, 1 );
function bsc_picking_save_special_order_field( $order_id ): void {
	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['bsc_special_order_present'] ) ) {
		return;
	}
	$nonce = isset( $_POST['bsc_special_order_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_special_order_nonce'] ) ) : '';
	if ( ! wp_verify_nonce( $nonce, 'bsc_special_order' ) ) {
		return;
	}
	$order = wc_get_order( absint( $order_id ) );
	if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
		bsc_picking_set_special_order( $order, ! empty( $_POST['bsc_special_order'] ) );
	}
}

add_action( 'admin_post_bsc_picking', 'bsc_picking_handle_post' );
function bsc_picking_handle_post(): void {
	if ( ! bsc_picking_user_can() ) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'bsc_picking', 'bsc_picking_nonce' );

	$order_id = absint( wp_unslash( $_POST['order_id'] ?? 0 ) );
	$step     = sanitize_key( wp_unslash( $_POST['step'] ?? '' ) );
	$order    = wc_get_order( $order_id );
	$result   = 'not_found';
	if ( $order instanceof WC_Order && 'shop_order' === $order->get_type() ) {
		if ( 'verify' === $step ) {
			$counted = isset( $_POST['counted'] ) ? absint( wp_unslash( $_POST['counted'] ) ) : null;
			$result  = bsc_picking_verify_line( $order, absint( wp_unslash( $_POST['item_id'] ?? 0 ) ), sanitize_text_field( wp_unslash( $_POST['scan'] ?? '' ) ), $counted )['code'];
		} elseif ( in_array( $step, bsc_picking_guides_steps(), true ) ) {
			$result = bsc_picking_guides_handle( $order, $step, wp_unslash( $_POST ) ); // Cada campo se valida en el módulo de guías.
		} elseif ( 'release' === $step ) {
			$release = bsc_picking_release( $order );
			$result  = $release['ok'] ? 'released' : 'blocked';
		} elseif ( 'encargo' === $step ) {
			$on     = '1' === (string) $order->get_meta( '_bsc_special_order', true );
			$result = bsc_picking_set_special_order( $order, ! $on ) ? ( $on ? 'encargo_off' : 'encargo_on' ) : 'denied';
		} elseif ( 'address_review' === $step ) {
			$result = bsc_picking_review_address( $order ) ? 'address_reviewed' : 'blocked';
		} elseif ( 'note' === $step ) {
			$order->update_meta_data( BSC_PICKING_NOTE_META, sanitize_textarea_field( wp_unslash( $_POST['packaging_note'] ?? '' ) ) );
			$order->save();
			$result = 'note_saved';
		}
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-picking', 'bsc_picking_result' => $result ), admin_url( 'admin.php' ) ) );
	exit;
}

add_action( 'admin_enqueue_scripts', 'bsc_picking_enqueue_assets' );
function bsc_picking_enqueue_assets( string $hook_suffix ): void {
	if ( false !== strpos( $hook_suffix, 'bsc-picking' ) && function_exists( 'bsc_enqueue_admin_ui_assets' ) ) {
		bsc_enqueue_admin_ui_assets();
	}
}

function bsc_picking_register_menu(): void {
	if ( bsc_current_user_has_bsc_page_access( 'bsc-orders' ) ) {
		add_submenu_page( 'bsc-dashboard', __( 'Picking BSC', 'bsc-2-0' ), __( 'Picking', 'bsc-2-0' ), 'read', 'bsc-picking', 'bsc_render_picking_page' );
	}
}
add_action( 'admin_menu', 'bsc_picking_register_menu', 20 );

function bsc_picking_post_form( WC_Order $order, string $step, string $button, string $fields = '' ): string {
	ob_start();
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bsc-picking-form">
		<input type="hidden" name="action" value="bsc_picking">
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
		<input type="hidden" name="step" value="<?php echo esc_attr( $step ); ?>">
		<?php wp_nonce_field( 'bsc_picking', 'bsc_picking_nonce' ); ?>
		<?php echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Campos armados con esc_* por quien llama. ?>
		<button type="submit" class="button"><?php echo esc_html( $button ); ?></button>
	</form>
	<?php
	return (string) ob_get_clean();
}

function bsc_render_picking_page(): void {
	if ( ! bsc_picking_user_can() ) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ) );
	}
	$messages = array(
		'verified'   => array( 'success', 'Línea verificada.' ),
		'mismatch'   => array( 'error', 'El código no coincide con la línea. Se detuvo la salida y el inventario no cambió.' ),
		'released'   => array( 'success', 'Salida autorizada. El pedido ya puede pasar a guía.' ),
		'blocked'    => array( 'error', 'No se pudo autorizar: revisa los bloqueos del pedido.' ),
		'note_saved' => array( 'success', 'Nota de empaque guardada.' ),
		'address_reviewed' => array( 'success', 'Dirección revisada. Autoriza la salida de nuevo cuando esté lista.' ),
		'encargo_on'  => array( 'success', 'Pedido marcado como encargo.' ),
		'encargo_off' => array( 'success', 'Pedido desmarcado como encargo.' ),
		'denied'      => array( 'error', 'No tienes permiso para cambiar el encargo.' ),
		'payment'    => array( 'error', 'El pago de este pedido no está acreditado.' ),
		'not_found'  => array( 'error', 'No se encontró el pedido o la línea.' ),
		'quantity'   => array( 'error', 'La cantidad contada no coincide con la línea. Se detuvo la salida y el inventario no cambió.' ),
	) + bsc_picking_guides_messages();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo elige un aviso fijo; no cambia datos.
	$result = isset( $_GET['bsc_picking_result'] ) ? sanitize_key( wp_unslash( $_GET['bsc_picking_result'] ) ) : '';
	?>
	<div class="wrap bsc-picking">
		<h1>Picking</h1>
		<p>Pedidos con pago acreditado por preparar. Escanea o escribe el SKU de cada línea; solo con todas verificadas puedes autorizar la salida.</p>
		<?php if ( isset( $messages[ $result ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $messages[ $result ][0] ); ?>"><p><?php echo esc_html( $messages[ $result ][1] ); ?></p></div>
		<?php endif; ?>
		<?php
		$orders = bsc_picking_get_orders();
		if ( array() === $orders ) {
			echo '<p>No hay pedidos acreditados por preparar.</p></div>';
			return;
		}
		foreach ( $orders as $order ) :
			$kind     = bsc_picking_order_kind( $order );
			$blockers = bsc_picking_blockers( $order );
			$released = bsc_picking_order_is_released( $order );
			$address  = trim( implode( ', ', array_filter( array( $order->get_shipping_address_1() ?: $order->get_billing_address_1(), $order->get_shipping_city() ?: $order->get_billing_city() ) ) ) );
			$has_workshop = count( bsc_picking_goods_items( $order ) ) < count( $order->get_items() );
			?>
			<div class="postbox bsc-picking__order">
				<div class="inside">
					<h2>#<?php echo esc_html( $order->get_order_number() ); ?> · <?php echo esc_html( bsc_picking_kind_label( $kind ) ); ?>
						<?php echo $has_workshop ? ' · incluye taller (no se alista)' : ''; ?></h2>
					<?php $is_special = '1' === (string) $order->get_meta( '_bsc_special_order', true ); ?>
					<p>
						<?php if ( $is_special ) : ?>
							<span class="bsc-picking__badge bsc-picking__badge--encargo">Encargo</span>
						<?php endif; ?>
						<?php echo bsc_picking_post_form( $order, 'encargo', $is_special ? 'Quitar marca de encargo' : 'Marcar como encargo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*. ?>
					</p>
					<p><strong>Dirección:</strong> <?php echo esc_html( '' !== $address ? $address : 'Sin dirección' ); ?></p>
					<?php if ( '' !== (string) $order->get_customer_note() ) : ?>
						<p><strong>Nota del cliente:</strong> <?php echo esc_html( $order->get_customer_note() ); ?></p>
					<?php endif; ?>
					<table class="widefat striped">
						<thead><tr><th>Producto</th><th>SKU</th><th>Ubicación</th><th>Cant.</th><th>Variante</th><th>Verificación</th></tr></thead>
						<tbody>
						<?php foreach ( bsc_picking_goods_items( $order ) as $item ) :
							$product  = $item->get_product();
							$location = bsc_get_product_location_code( (int) $item->get_product_id() );
							$variant  = function_exists( 'bsc_get_order_item_product_variant_data' ) ? bsc_get_order_item_product_variant_data( $item ) : array();
							$parts    = (array) ( $variant['parts'] ?? array() );
							?>
							<tr>
								<td><?php echo esc_html( $item->get_name() ); ?></td>
								<td><?php echo esc_html( $product ? (string) $product->get_sku() : '' ); ?></td>
								<td><?php echo esc_html( '' !== $location ? $location : 'Sin ubicación' ); ?></td>
								<td><?php echo esc_html( (string) $item->get_quantity() ); ?></td>
								<td><?php echo esc_html( array() !== $parts ? implode( ' / ', $parts ) : '—' ); ?></td>
								<td>
									<?php if ( bsc_picking_line_is_verified( $item ) ) : ?>
										Verificada
									<?php else : ?>
										<?php if ( is_array( $item->get_meta( BSC_PICKING_ERROR_META, true ) ) ) : ?>
											<strong>Escaneo erróneo.</strong>
										<?php endif; ?>
										<?php
										echo bsc_picking_post_form( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*.
											$order,
											'verify',
											'Verificar',
											'<input type="hidden" name="item_id" value="' . esc_attr( (string) $item->get_id() ) . '"><input type="text" name="scan" required autocomplete="off" aria-label="SKU escaneado" placeholder="SKU"><input type="number" name="counted" required min="1" step="1" aria-label="Unidades contadas" placeholder="Unidades">'
										);
										?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php
					echo bsc_picking_post_form( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*.
						$order,
						'note',
						'Guardar nota de empaque',
						'<textarea name="packaging_note" rows="2" cols="50" placeholder="Nota de empaque">' . esc_textarea( (string) $order->get_meta( BSC_PICKING_NOTE_META, true ) ) . '</textarea>'
					);
					?>
					<?php if ( $released ) : ?>
						<?php
						$release = (array) $order->get_meta( BSC_PICKING_RELEASE_META, true );
						$actor   = get_userdata( (int) ( $release['user'] ?? 0 ) );
						?>
						<p><strong>Salida autorizada.</strong> Por <?php echo esc_html( $actor ? $actor->display_name : 'usuario #' . (int) ( $release['user'] ?? 0 ) ); ?> el <?php echo esc_html( wp_date( 'Y-m-d H:i', (int) ( $release['at'] ?? 0 ) ) ); ?>.</p>
					<?php else : ?>
						<?php if ( array() !== $blockers ) : ?>
							<ul>
								<?php foreach ( array_unique( $blockers ) as $code ) : ?>
									<li><?php echo esc_html( bsc_picking_blocker_label( $code ) ); ?></li>
								<?php endforeach; ?>
							</ul>
							<?php if ( in_array( 'address_changed', $blockers, true ) ) : ?>
								<?php echo bsc_picking_post_form( $order, 'address_review', 'Ya revisé la dirección nueva' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*. ?>
							<?php endif; ?>
						<?php else : ?>
							<?php echo bsc_picking_post_form( $order, 'release', 'Autorizar salida' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*. ?>
						<?php endif; ?>
					<?php endif; ?>
					<?php echo bsc_picking_guides_render( $order ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*. ?>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
}

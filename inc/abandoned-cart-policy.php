<?php
/**
 * Checkout stays in the WooCommerce session unless a first-party provider confirms
 * a specific cart email permission and a shared contact gate is installed.
 */

defined( 'ABSPATH' ) || exit;

function bsc_abandoned_cart_has_provider(): bool {
	return has_filter( 'bsc_abandoned_cart_email_consent' )
		&& has_filter( 'bsc_cart_reminder_allowed' )
		&& has_action( 'bsc_cart_reminder_outcome' );
}

/**
 * This is a read-only consent check. Reserving a contact belongs to the shared
 * reminder gate immediately before sending. A billing field is not permission.
 */
function bsc_abandoned_cart_authorized_email( int $customer_id ): string {
	if ( $customer_id < 1 || ! bsc_abandoned_cart_is_enabled() || ! bsc_abandoned_cart_has_provider() ) {
		return '';
	}

	$customer = get_userdata( $customer_id );
	$email    = $customer ? strtolower( sanitize_email( $customer->user_email ) ) : '';
	if ( ! is_email( $email ) ) {
		return '';
	}

	try {
		return true === apply_filters( 'bsc_abandoned_cart_email_consent', false, $customer_id, $email ) ? $email : '';
	} catch ( Throwable $error ) {
		return '';
	}
}

/** Require proof tied to the account and the same address at capture and contact. */
function bsc_abandoned_cart_has_permission( array $row ): bool {
	if ( empty( $row['authorized_at'] ) || empty( $row['email'] ) || empty( $row['items'] )
		|| ! empty( $row['converted_at'] ) || ! empty( $row['recovered_at'] ) || ! empty( $row['stopped_at'] )
		|| ! bsc_abandoned_cart_prune_rows( array( $row ) ) ) {
		return false;
	}

	$channel = bsc_abandoned_cart_row_channel( $row );
	if ( '' === $channel ) {
		return false;
	}
	// Cada canal exige su propio permiso vigente; el del correo no cubre WhatsApp.
	if ( 'email' !== $channel ) {
		return bsc_abandoned_cart_channel_consent( (int) ( $row['customer_id'] ?? 0 ), $channel );
	}

	$email = bsc_abandoned_cart_authorized_email( (int) ( $row['customer_id'] ?? 0 ) );
	return '' !== $email && hash_equals( $email, (string) $row['email'] );
}

function bsc_abandoned_cart_can_contact( bool $eligible, array $row ): bool {
	return $eligible && bsc_abandoned_cart_has_permission( $row ) && ! bsc_abandoned_cart_has_open_payment_order( $row )
		&& ! bsc_abandoned_cart_has_recent_purchase( $row ) && bsc_abandoned_cart_available_items( $row ) !== array();
}
add_filter( 'bsc_abandoned_cart_contact_eligible', 'bsc_abandoned_cart_can_contact', PHP_INT_MAX, 2 );

/**
 * Suppress cart contact while this account has any current pending or on-hold WooCommerce order.
 *
 * A failed or unavailable order query is treated as an exclusion: the caller
 * must never infer that an account has no order from an incomplete read.
 */
function bsc_abandoned_cart_has_open_payment_order( array $row ): bool {
	$customer_id = (int) ( $row['customer_id'] ?? 0 );
	if ( $customer_id < 1 || ! function_exists( 'wc_get_orders' ) ) {
		return true;
	}
	try {
		$orders = wc_get_orders(
			array(
				'customer_id' => $customer_id,
				'status'      => array( 'pending', 'on-hold' ),
				'limit'       => 1,
				'return'      => 'ids',
			)
		);
		if ( ! is_array( $orders ) ) {
			return true;
		}
		return ! empty( $orders );
	} catch ( Throwable ) {
		return true;
	}
	return false;
}

/**
 * Una compra pagada después de guardar la bolsa suprime el recordatorio, también si entró por un canal
 * que no pasa por el checkout web o como invitado con el mismo correo. Una lectura fallida excluye.
 */
function bsc_abandoned_cart_has_recent_purchase( array $row ): bool {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return true;
	}
	try {
		$zone  = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$since = ( new DateTimeImmutable( (string) ( $row['updated_at'] ?? '' ), $zone ) )->getTimestamp();
		$who   = array( 'customer_id' => (int) ( $row['customer_id'] ?? 0 ), 'billing_email' => (string) ( $row['email'] ?? '' ) );
		foreach ( array_filter( $who ) as $key => $value ) {
			$orders = wc_get_orders(
				array(
					$key           => $value,
					'status'       => array( 'processing', 'preparing', 'shipped', 'completed' ),
					'date_created' => '>=' . $since,
					'limit'        => 1,
					'return'       => 'ids',
				)
			);
			if ( ! is_array( $orders ) || $orders ) {
				return true;
			}
		}
		return false;
	} catch ( Throwable $error ) {
		return true;
	}
}

/**
 * Rebuild the whole selection at today's prices. Do not substitute a parent
 * product for a missing size or shade, or combine different inventory pools.
 */
function bsc_abandoned_cart_available_items( array $row ): array {
	if ( ! is_array( $row['items'] ?? null ) || ! function_exists( 'wc_get_product' ) ) {
		return array();
	}

	$lines = array();
	$units = array();
	foreach ( $row['items'] as $item ) {
		if ( ! is_array( $item ) || ! is_numeric( $item['unit_price'] ?? null ) ) {
			return array();
		}
		$id        = (int) ( $item['product_id'] ?? 0 );
		$variation = (int) ( $item['variation_id'] ?? 0 );
		$quantity  = (int) ( $item['quantity'] ?? 0 );
		$key       = (string) ( $item['bsc_product_variant_key'] ?? '' );
		$product   = wc_get_product( $variation ?: $id );
		if ( $id < 1 || $quantity < 1 || $variation < 0 || ! $product instanceof WC_Product
			|| ! $product->is_purchasable() || ! $product->is_in_stock()
			|| ( $variation && $id !== (int) $product->get_parent_id() )
			|| ( $product->is_sold_individually() && $quantity > 1 ) ) {
			return array();
		}

		$options = bsc_build_product_variant_cart_item_data( $id, array(
			'bsc_product_variant_key' => $key,
			'quantity'                => $quantity,
		) );
		if ( is_wp_error( $options ) || $key !== (string) ( $options['bsc_product_variant_key'] ?? '' ) ) {
			return array();
		}

		$price = $options['bsc_product_variant_price'] ?? $product->get_price();
		if ( ! is_numeric( $price ) || (float) $price !== (float) $item['unit_price'] ) {
			return array();
		}

		$line = array(
			'product_id'   => $id,
			'variation_id' => $variation,
			'variation'    => is_array( $item['variation'] ?? null ) ? $item['variation'] : array(),
			'quantity'     => $quantity,
			'data'         => $product,
			'options'      => $options,
		) + $options;
		$pool = bsc_cart_item_stock_key( $line );
		$units[ $pool ] = ( $units[ $pool ] ?? 0 ) + $quantity;
		if ( ! bsc_cart_item_has_enough_stock( $line, $units[ $pool ] )
			|| ! $product->has_enough_stock( $units[ $pool ] ) ) {
			return array();
		}
		$lines[] = $line;
	}
	return $lines;
}

/** Canales de contacto conocidos. El permiso de uno nunca vale para otro. */
function bsc_abandoned_cart_channels(): array {
	return array( 'email', 'whatsapp' );
}

/** Canal por el que se emitió el enlace; las filas antiguas solo conocían el correo. */
function bsc_abandoned_cart_row_channel( array $row ): string {
	$channel = isset( $row['channel'] ) && is_string( $row['channel'] ) ? $row['channel'] : 'email';
	return in_array( $channel, bsc_abandoned_cart_channels(), true ) ? $channel : '';
}

/**
 * Permiso vigente de la cuenta para un canal concreto. WhatsApp no tiene proveedor propio:
 * sin el filtro `bsc_abandoned_cart_whatsapp_consent` el permiso es siempre negativo.
 */
function bsc_abandoned_cart_channel_consent( int $customer_id, string $channel ): bool {
	if ( $customer_id < 1 ) {
		return false;
	}
	if ( 'email' === $channel ) {
		return '' !== bsc_abandoned_cart_authorized_email( $customer_id );
	}
	if ( 'whatsapp' === $channel ) {
		try {
			return true === apply_filters( 'bsc_abandoned_cart_whatsapp_consent', false, $customer_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}
	return false;
}

/** Días de vigencia del enlace privado, contados desde que se emitió. Nunca más que la retención de la fila. */
function bsc_abandoned_cart_link_ttl_days(): int {
	$retention = max( 1, (int) bsc_abandoned_cart_setting( 'retention_days' ) );
	return min( $retention, max( 1, (int) get_option( 'bsc_abandoned_cart_link_ttl_days', 7 ) ) );
}

/** Un enlace sin fecha de emisión no es válido: no hay desde cuándo contar. */
function bsc_abandoned_cart_link_expired( array $row ): bool {
	$issued = strtotime( (string) ( $row['reminded_at'] ?? '' ) );
	return false === $issued || ( $issued + bsc_abandoned_cart_link_ttl_days() * DAY_IN_SECONDS ) < current_time( 'timestamp' );
}

/**
 * Vuelve a cotizar la bolsa guardada con el precio y las existencias de hoy.
 * Lo agotado se descarta (no se muestra como disponible), las cantidades se ajustan a lo que hay
 * y el precio vigente reemplaza al guardado. No bloquea la compra por cambios de precio.
 *
 * @return array{lines:array<int,array>,dropped:string[],reduced:array<int,array{name:string,quantity:int}>,repriced:string[]}
 */
function bsc_abandoned_cart_requote_items( array $row ): array {
	$report = array( 'lines' => array(), 'dropped' => array(), 'reduced' => array(), 'repriced' => array() );
	if ( ! is_array( $row['items'] ?? null ) || ! function_exists( 'wc_get_product' ) ) {
		return $report;
	}

	$units = array();
	foreach ( $row['items'] as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$name      = trim( wp_strip_all_tags( (string) ( $item['name'] ?? '' ) ) );
		$name      = '' !== $name ? $name : 'Un producto';
		$id        = (int) ( $item['product_id'] ?? 0 );
		$variation = (int) ( $item['variation_id'] ?? 0 );
		$wanted    = min( 999, max( 1, (int) ( $item['quantity'] ?? 1 ) ) );
		$key       = (string) ( $item['bsc_product_variant_key'] ?? '' );
		$product   = $id > 0 && $variation >= 0 ? wc_get_product( $variation ?: $id ) : false;
		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock()
			|| ( $variation && $id !== (int) $product->get_parent_id() ) ) {
			$report['dropped'][] = $name;
			continue;
		}

		// Con cantidad 1 solo se comprueba que la opción exista y tenga algo de stock; la cantidad se ajusta abajo.
		$options = bsc_build_product_variant_cart_item_data( $id, array( 'bsc_product_variant_key' => $key, 'quantity' => 1 ) );
		if ( is_wp_error( $options ) || $key !== (string) ( $options['bsc_product_variant_key'] ?? '' ) ) {
			$report['dropped'][] = $name;
			continue;
		}

		$wanted = $product->is_sold_individually() ? 1 : $wanted;
		$line   = array(
			'product_id'   => $id,
			'variation_id' => $variation,
			'variation'    => is_array( $item['variation'] ?? null ) ? $item['variation'] : array(),
			'quantity'     => $wanted,
			'data'         => $product,
			'options'      => $options,
		) + $options;
		$pool   = bsc_cart_item_stock_key( $line );
		$used   = $units[ $pool ] ?? 0;
		$qty    = $wanted;
		while ( $qty > 0 && ! ( bsc_cart_item_has_enough_stock( $line, $used + $qty ) && $product->has_enough_stock( $used + $qty ) ) ) {
			--$qty;
		}
		if ( $qty < 1 ) {
			$report['dropped'][] = $name;
			continue;
		}
		if ( $qty < $wanted ) {
			$report['reduced'][] = array( 'name' => $name, 'quantity' => $qty );
		}

		$price = $options['bsc_product_variant_price'] ?? $product->get_price();
		if ( is_numeric( $price ) && is_numeric( $item['unit_price'] ?? null ) && abs( (float) $price - (float) $item['unit_price'] ) >= 0.01 ) {
			$report['repriced'][] = $name;
		}

		$units[ $pool ]    = $used + $qty;
		$line['quantity']  = $qty;
		$report['lines'][] = $line;
	}

	return $report;
}

/**
 * Avisos en español para quien abre el enlace. Sin presión: informan y la compra sigue libre.
 *
 * @param array<string,mixed>      $report Resultado de bsc_abandoned_cart_requote_items().
 * @param array<string,mixed>|null $shipping Resultado de bsc_get_free_shipping_progress_payload().
 * @return string[]
 */
function bsc_abandoned_cart_restore_messages( array $report, ?array $shipping = null ): array {
	$messages = array();
	if ( ! empty( $report['dropped'] ) ) {
		$messages[] = empty( $report['lines'] )
			? 'Lo sentimos, los productos de tu bolsa ya no están disponibles. Puedes seguir mirando el resto de la tienda.'
			: 'Lo sentimos, estos productos ya no están disponibles y no los pasamos a tu bolsa: ' . implode( ', ', $report['dropped'] ) . '.';
	}
	foreach ( (array) ( $report['reduced'] ?? array() ) as $item ) {
		$messages[] = sprintf( 'De %1$s solo nos quedan %2$d, así que dejamos esa cantidad en tu bolsa.', $item['name'], $item['quantity'] );
	}
	if ( ! empty( $report['repriced'] ) ) {
		$messages[] = 'Actualizamos el precio de: ' . implode( ', ', $report['repriced'] ) . '. Ya ves el valor vigente en tu bolsa.';
	}
	if ( ! empty( $report['lines'] ) && is_array( $shipping ) && ! empty( $shipping['message'] ) ) {
		$messages[] = (string) $shipping['message'];
	}
	return $messages;
}

<?php
/**
 * Lightweight abandoned cart capture and recovery.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/abandoned-cart-policy.php';
require_once __DIR__ . '/abandoned-cart-experiment.php';

function bsc_abandoned_cart_defaults(): array {
	return array(
		'enabled'        => 1,
		'delay_hours'    => 4,
		'retention_days' => 14,
		'max_rows'       => 250,
	);
}

function bsc_abandoned_cart_setting( string $key ) {
	$defaults = bsc_abandoned_cart_defaults();
	return get_option( 'bsc_abandoned_cart_' . $key, $defaults[ $key ] ?? null );
}

function bsc_abandoned_cart_is_enabled(): bool {
	return (bool) bsc_abandoned_cart_setting( 'enabled' );
}

function bsc_abandoned_cart_get_rows(): array {
	$rows = get_option( 'bsc_abandoned_carts', array() );
	return is_array( $rows ) ? $rows : array();
}

function bsc_abandoned_cart_save_rows( array $rows ): void {
	$max_rows = max( 50, (int) bsc_abandoned_cart_setting( 'max_rows' ) );
	update_option( 'bsc_abandoned_carts', array_slice( array_values( $rows ), -1 * $max_rows ), false );
}

/** Keep read/modify/write operations short and never hold this lock during delivery. */
function bsc_abandoned_cart_update_rows( callable $edit ): void {
	$update = static function () use ( $edit ): void {
		wp_cache_delete( 'bsc_abandoned_carts', 'options' );
		$rows = bsc_abandoned_cart_get_rows();
		$next = $edit( $rows );
		if ( $next !== $rows ) {
			bsc_abandoned_cart_save_rows( $next );
		}
	};
	if ( class_exists( 'BSC_DB_Lock' ) ) {
		BSC_DB_Lock::run( 'abandoned-cart-rows', $update, 2 );
	} else {
		$update();
	}
}

function bsc_abandoned_cart_get_cart_items(): array {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return array();
	}

	$items = array();

	foreach ( WC()->cart->get_cart() as $cart_item ) {
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof WC_Product || ! empty( $cart_item['bsc_workshop_slot'] ) ) {
			return array();
		}

		$unit_price = (float) ( $cart_item['bsc_product_variant_price'] ?? $product->get_price() );
		$selection  = $cart_item['bsc_product_options'] ?? array();
		$labels     = array_filter( array( $product->get_name(), $selection['color']['name'] ?? '', $selection['size']['name'] ?? '' ), 'strlen' );
		$items[]    = array(
			'bsc_product_variant_key' => (string) ( $cart_item['bsc_product_variant_key'] ?? '' ),
			'unit_price'              => $unit_price,
			'product_id'              => (int) ( $cart_item['product_id'] ?? $product->get_id() ),
			'variation_id'            => (int) ( $cart_item['variation_id'] ?? 0 ),
			'variation'               => is_array( $cart_item['variation'] ?? null ) ? $cart_item['variation'] : array(),
			'quantity'                => max( 1, (int) ( $cart_item['quantity'] ?? 1 ) ),
			'name'                    => wp_strip_all_tags( implode( ' · ', $labels ) ),
			'url'                     => get_permalink( $product->get_id() ),
			'image_url'               => wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) ?: '',
			'price_html'              => wp_strip_all_tags( wc_price( $unit_price ) ),
		);
	}

	return $items;
}

function bsc_abandoned_cart_capture(): void {
	check_ajax_referer( 'bsc_ajax_action', 'nonce' );

	$customer = get_current_user_id();
	$email    = bsc_abandoned_cart_authorized_email( $customer );
	if ( '' === $email ) {
		wp_send_json_success( array( 'captured' => false ) );
	}
	if ( function_exists( 'bsc_rate_limit' ) ) {
		bsc_rate_limit( 'abandoned_cart', 30, MINUTE_IN_SECONDS );
	}

	$items = bsc_abandoned_cart_get_cart_items();
	if ( empty( $items ) ) {
		wp_send_json_success( array( 'captured' => false ) );
	}

	$result = BSC_DB_Lock::run( 'abandoned-cart-rows', static function () use ( $items, $email, $customer ): bool {
		wp_cache_delete( 'bsc_abandoned_carts', 'options' );
		$rows = bsc_abandoned_cart_prune_rows( bsc_abandoned_cart_get_rows() );
		$now  = current_time( 'mysql' );
		$hash = md5( $customer . '|' . $email );
		$data = array(
			'cart_hash'     => $hash,
			'customer_id'   => $customer,
			'authorized_at' => $now,
			'email'         => $email,
			'items'         => $items,
			'total_html'    => wp_strip_all_tags( WC()->cart->get_total() ),
			'updated_at'    => $now,
			'measure_steps' => function_exists( 'bsc_ga4_has_consent' ) && bsc_ga4_has_consent(),
		);
		foreach ( $rows as $index => $row ) {
			if ( ( $row['cart_hash'] ?? '' ) !== $hash ) {
				continue;
			}
			// A late tab must not reopen a purchase or rearm a stopped reminder.
			if ( ! empty( $row['converted_at'] ) || ! empty( $row['reminded_at'] ) || ! empty( $row['stopped_at'] )
				|| ! empty( $row['suppressed_at'] ) || ! empty( $row['recovered_at'] ) || 'control' === ( $row['group'] ?? '' ) ) {
				return false;
			}
			$rows[ $index ] = array_merge( $row, $data );
			bsc_abandoned_cart_save_rows( $rows );
			return true;
		}
		$rows[] = $data + array(
			'token'        => wp_generate_password( 32, false, false ),
			'created_at'   => $now,
			'reminded_at'  => '',
			'recovered_at' => '',
			'converted_at' => '',
		);
		bsc_abandoned_cart_save_rows( $rows );
		if ( function_exists( 'bsc_metrics_record_counter' ) ) {
			bsc_metrics_record_counter( 'abandoned_cart_capture' );
		}
		return true;
	}, 1 );

	wp_send_json_success( array( 'captured' => true === $result ) );
}
add_action( 'wp_ajax_bsc_capture_abandoned_cart', 'bsc_abandoned_cart_capture' );
add_action( 'wp_ajax_nopriv_bsc_capture_abandoned_cart', 'bsc_abandoned_cart_capture' );

function bsc_abandoned_cart_prune_rows( array $rows ): array {
	$retention_seconds = max( 1, (int) bsc_abandoned_cart_setting( 'retention_days' ) ) * DAY_IN_SECONDS;
	$threshold         = current_time( 'timestamp' ) - $retention_seconds;

	return array_values(
		array_filter(
			$rows,
			static function ( $row ) use ( $threshold ): bool {
				if ( ! is_array( $row ) ) {
					return false;
				}

				$updated_at = strtotime( (string) ( $row['updated_at'] ?? $row['created_at'] ?? '' ) );
				return false !== $updated_at && $updated_at >= $threshold;
			}
		)
	);
}

function bsc_abandoned_cart_schedule(): void {
	if ( ! wp_next_scheduled( 'bsc_process_abandoned_carts' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'bsc_process_abandoned_carts' );
	}
}
add_action( 'init', 'bsc_abandoned_cart_schedule' );

function bsc_abandoned_cart_recover_url( array $row ): string {
	return add_query_arg(
		array(
			'bsc_recover_cart' => (string) ( $row['token'] ?? '' ),
		),
		wc_get_checkout_url()
	);
}

/**
 * Lee de nuevo una fila del carrito: el barrido trabaja con una foto y una compra o un cambio pueden llegar mientras tanto.
 *
 * @param string $cart_hash Hash del carrito.
 * @return array<string,mixed>|null
 */
function bsc_abandoned_cart_find_row( string $cart_hash ): ?array {
	// Otro proceso (el pago, otra ejecución) pudo escribir la opción: la caché de objetos de este proceso quedaría desactualizada.
	wp_cache_delete( 'bsc_abandoned_carts', 'options' );

	foreach ( bsc_abandoned_cart_get_rows() as $row ) {
		if ( is_array( $row ) && (string) ( $row['cart_hash'] ?? '' ) === $cart_hash ) {
			return $row;
		}
	}

	return null;
}

/**
 * Cambia campos de una sola fila sobre la lectura más reciente, sin pisar lo que otro proceso escribió.
 *
 * @param string              $cart_hash Hash del carrito.
 * @param array<string,mixed> $fields Campos a cambiar.
 */
function bsc_abandoned_cart_patch_row( string $cart_hash, array $fields ): void {
	bsc_abandoned_cart_update_rows( static function ( array $rows ) use ( $cart_hash, $fields ): array {
		foreach ( $rows as $index => $row ) {
			if ( is_array( $row ) && (string) ( $row['cart_hash'] ?? '' ) === $cart_hash ) {
				$rows[ $index ] = array_merge( $row, $fields );
			}
		}
		return $rows;
	} );
}

/** Emptying the bag cancels the pending snapshot, even after withdrawing permission. */
function bsc_abandoned_cart_cancel_empty(): void {
	$customer = get_current_user_id();
	if ( ! $customer || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->is_empty() ) {
		return;
	}
	bsc_abandoned_cart_update_rows( static function ( array $rows ) use ( $customer ): array {
		foreach ( $rows as $index => $row ) {
			if ( $customer === (int) ( $row['customer_id'] ?? 0 ) && empty( $row['converted_at'] ) && empty( $row['stopped_at'] ) ) {
				$rows[ $index ]['stopped_at'] = current_time( 'mysql' );
				$rows[ $index ]['emptied_at'] = $rows[ $index ]['stopped_at'];
				$rows[ $index ]['token']      = '';
			}
		}
		return $rows;
	} );
}
add_action( 'woocommerce_cart_emptied', 'bsc_abandoned_cart_cancel_empty' );
add_action( 'woocommerce_cart_item_removed', 'bsc_abandoned_cart_cancel_empty' );

/**
 * Una baja revoca de inmediato los enlaces y pendientes de esa persona, haya o no coordinación entre canales.
 * Un permiso nuevo no revive lo anterior.
 *
 * @param mixed $identity `user_id` y `email`.
 */
function bsc_abandoned_cart_revoke_on_withdrawn( $identity ): void {
	if ( ! is_array( $identity ) ) {
		return;
	}
	$customer = (int) ( $identity['user_id'] ?? 0 );
	$email    = strtolower( trim( (string) ( $identity['email'] ?? '' ) ) );
	if ( $customer < 1 && '' === $email ) {
		return;
	}
	bsc_abandoned_cart_update_rows( static function ( array $rows ) use ( $customer, $email ): array {
		foreach ( $rows as $index => $row ) {
			$same = ( $customer > 0 && $customer === (int) ( $row['customer_id'] ?? 0 ) )
				|| ( '' !== $email && strtolower( (string) ( $row['email'] ?? '' ) ) === $email );
			if ( $same && ( ! empty( $row['token'] ) || empty( $row['stopped_at'] ) ) ) {
				if ( empty( $row['stopped_at'] ) ) {
					$rows[ $index ]['stopped_at']  = current_time( 'mysql' );
					$rows[ $index ]['stop_reason'] = 'withdrawn';
				}
				$rows[ $index ]['token'] = '';
			}
		}
		return $rows;
	} );
}
// Después de la coordinación (10): si está encendida, ella cuenta y detiene primero.
add_action( 'bsc_contact_withdrawn', 'bsc_abandoned_cart_revoke_on_withdrawn', 20, 1 );

/** Retained, consented snapshots only. Do not rebuild guest journeys from account or network identifiers. */
function bsc_abandoned_cart_windows( string $from, string $to ): array {
	$now     = current_time( 'timestamp' );
	$windows = array();
	$periods = array( 'm30' => 30 * MINUTE_IN_SECONDS, 'h24' => DAY_IN_SECONDS, 'd7' => 7 * DAY_IN_SECONDS );
	foreach ( $periods as $name => $span ) {
		$windows[ $name ] = array_fill_keys( array( 'eligible', 'unlinked', 'emptied', 'stopped', 'ordered', 'paid', 'paid_later' ), 0 );
	}
	foreach ( bsc_abandoned_cart_prune_rows( bsc_abandoned_cart_get_rows() ) as $row ) {
		$day = substr( (string) ( $row['updated_at'] ?? '' ), 0, 10 );
		if ( empty( $row['measure_steps'] ) || $day < $from || $day > $to ) {
			continue;
		}
		$start    = strtotime( $row['updated_at'] );
		$ordered  = strtotime( $row['checkout_at'] ?? '' );
		$paid     = strtotime( $row['converted_at'] ?? '' );
		$emptied  = strtotime( $row['emptied_at'] ?? '' );
		$stopped  = strtotime( $row['stopped_at'] ?? '' );
		foreach ( $periods as $name => $span ) {
			$end = $start + $span;
			if ( $end > $now ) {
				continue;
			}
			$state = match ( true ) {
				$ordered && $ordered <= $end && $paid && $paid <= $end => 'paid',
				$ordered && $ordered <= $end => 'ordered',
				$emptied && $emptied <= $end => 'emptied',
				$stopped && $stopped <= $end => 'stopped',
				default => 'unlinked',
			};
			++$windows[ $name ]['eligible'];
			++$windows[ $name ][ $state ];
			if ( $ordered && $paid && $paid > $end && $paid <= $now ) {
				++$windows[ $name ]['paid_later'];
			}
		}
	}
	return $windows;
}

function bsc_process_abandoned_carts(): int {
	if ( ! bsc_abandoned_cart_is_enabled() || ! function_exists( 'wc_get_checkout_url' ) ) {
		return 0;
	}

	$rows          = bsc_abandoned_cart_get_rows();
	$delay_seconds = max( 1, (int) bsc_abandoned_cart_setting( 'delay_hours' ) ) * HOUR_IN_SECONDS;
	$now_timestamp = current_time( 'timestamp' );
	$sent_count    = 0;

	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || ! empty( $row['reminded_at'] ) || ! empty( $row['recovered_at'] )
			|| ! empty( $row['converted_at'] ) || ! empty( $row['stopped_at'] ) || 'control' === ( $row['group'] ?? '' ) ) {
			continue;
		}

		// Una fila que el chat u otra regla ya cubrió no se reintenta después de un día: evita un recordatorio viejo por correo.
		$suppressed_at = strtotime( (string) ( $row['suppressed_at'] ?? '' ) );
		if ( false !== $suppressed_at && ( $suppressed_at + DAY_IN_SECONDS ) < $now_timestamp ) {
			continue;
		}

		$updated_at = strtotime( (string) ( $row['updated_at'] ?? $row['created_at'] ?? '' ) );
		if ( false === $updated_at || ( $updated_at + $delay_seconds ) > $now_timestamp ) {
			continue;
		}

		$email = sanitize_email( (string) ( $row['email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			continue;
		}

		// Justo antes de enviar: la compra o el recordatorio de otra ejecución pudieron llegar después de la foto inicial.
		$cart_hash = (string) ( $row['cart_hash'] ?? '' );
		$fresh     = bsc_abandoned_cart_find_row( $cart_hash );
		if ( $fresh !== $row || ! empty( $fresh['reminded_at'] ) || ! empty( $fresh['converted_at'] ) ) {
			continue;
		}
		if ( true !== apply_filters( 'bsc_abandoned_cart_contact_eligible', true, $fresh ) ) {
			bsc_abandoned_cart_patch_row( $cart_hash, array( 'stopped_at' => current_time( 'mysql' ), 'token' => '' ) );
			continue;
		}

		// BSC-13: el grupo se fija una vez, antes de la compuerta de contacto, para comparar por asignación.
		$group = empty( $row['group'] ) ? bsc_abandoned_cart_group( (int) ( $row['customer_id'] ?? 0 ) ) : '';
		if ( '' !== $group ) {
			bsc_abandoned_cart_patch_row( $cart_hash, array( 'group' => $group, 'group_at' => time() ) );
			if ( function_exists( 'bsc_metrics_record_counter' ) ) {
				bsc_metrics_record_counter( 'abandoned_cart_group_' . $group );
			}
			$row = bsc_abandoned_cart_find_row( $cart_hash );
			if ( null === $row || 'control' === $group ) {
				continue;
			}
		}

		$origin = new DateTimeImmutable( (string) ( $row['updated_at'] ?? $row['created_at'] ?? '' ), function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) );
		$subject = bsc_marketing_reminder_context( $email, $origin->getTimestamp() );
		if ( function_exists( 'bsc_recovery_tag' ) ) {
			$subject = bsc_recovery_tag( $subject, bsc_recovery_cart_object( $row ) );
		}
		$result  = bsc_marketing_reminder_send(
			'cart',
			$subject,
			static function () use ( $email, $row, $cart_hash ): bool {
				// Re-read status, consent, stock and open payment orders after the shared contact reservation.
				$latest = bsc_abandoned_cart_find_row( $cart_hash );
				if ( $latest !== $row || ! empty( $latest['reminded_at'] ) || ! empty( $latest['converted_at'] )
					|| true !== apply_filters( 'bsc_abandoned_cart_contact_eligible', true, $latest ) ) {
					return false;
				}
				return bsc_send_email_from_template(
					$email,
					'Tu bolsa de BSC te está esperando',
					'bsc-abandoned-cart.php',
					array(
						'customer_name' => (string) ( $row['name'] ?? '' ),
						'items'         => is_array( $row['items'] ?? null ) ? $row['items'] : array(),
						'total_html'    => (string) ( $row['total_html'] ?? '' ),
						'recover_url'   => bsc_abandoned_cart_recover_url( $row ),
						'shop_url'      => function_exists( 'bsc_get_email_shop_url' ) ? bsc_get_email_shop_url() : wc_get_page_permalink( 'shop' ),
					)
				);
			}
		);

		if ( 'suppressed' === $result || 'blocked' === $result ) {
			if ( 'blocked' === $result ) {
				$now = current_time( 'mysql' );
				bsc_abandoned_cart_patch_row( $cart_hash, array( 'suppressed_at' => $now, 'stopped_at' => $now, 'token' => '' ) );
			} elseif ( empty( $row['suppressed_at'] ) ) {
				bsc_abandoned_cart_patch_row( $cart_hash, array( 'suppressed_at' => current_time( 'mysql' ) ) );
			}
			continue;
		}

		if ( 'sent' === $result ) {
			bsc_abandoned_cart_patch_row( $cart_hash, array( 'reminded_at' => current_time( 'mysql' ), 'suppressed_at' => '', 'channel' => 'email' ) );
			if ( function_exists( 'bsc_metrics_record_counter' ) ) {
				bsc_metrics_record_counter( 'abandoned_cart_email' );
			}
			++$sent_count;
		}
	}

	bsc_abandoned_cart_update_rows( 'bsc_abandoned_cart_prune_rows' );
	update_option( 'bsc_abandoned_cart_last_run', current_time( 'mysql' ), false );

	return $sent_count;
}
// Continue retention cleanup even when optional contacts are paused.
function bsc_abandoned_cart_scheduled(): void {
	if ( bsc_abandoned_cart_is_enabled() && bsc_abandoned_cart_has_provider()
		&& has_filter( 'bsc_abandoned_cart_contact_eligible', 'bsc_abandoned_cart_can_contact' ) ) {
		bsc_process_abandoned_carts();
		return;
	}
	bsc_abandoned_cart_update_rows( 'bsc_abandoned_cart_prune_rows' );
}
add_action( 'bsc_process_abandoned_carts', 'bsc_abandoned_cart_scheduled' );

/** Avisos de WooCommerce solo si hay sesión; en pruebas sin tienda no hacen nada. */
function bsc_abandoned_cart_notify( array $messages ): void {
	if ( ! function_exists( 'wc_add_notice' ) ) {
		return;
	}
	foreach ( $messages as $message ) {
		wc_add_notice( $message, 'notice' );
	}
}

/** Keep an existing session intact, and never reveal which check rejected a link. */
function bsc_abandoned_cart_restore( string $token ): bool {
	if ( ! preg_match( '/^[a-zA-Z0-9]{32}$/D', $token ) || ! function_exists( 'WC' ) || ! WC()->cart
		|| ! WC()->cart->is_empty() || ! get_current_user_id() || ! bsc_abandoned_cart_has_provider() ) {
		return false;
	}

	return true === BSC_DB_Lock::run( 'abandoned-cart-rows', static function () use ( $token ): bool {
		wp_cache_delete( 'bsc_abandoned_carts', 'options' );
		$rows = bsc_abandoned_cart_prune_rows( bsc_abandoned_cart_get_rows() );
		foreach ( $rows as $index => $row ) {
			if ( ! hash_equals( (string) ( $row['token'] ?? '' ), $token ) || empty( $row['reminded_at'] )
				|| ! empty( $row['suppressed_at'] ) || get_current_user_id() !== (int) ( $row['customer_id'] ?? 0 )
				|| ! bsc_abandoned_cart_has_permission( $row ) ) {
				continue;
			}
			// El enlace vence: pasado el plazo se anula y deja de servir aunque la fila siga guardada.
			if ( bsc_abandoned_cart_link_expired( $row ) ) {
				$rows[ $index ]['token'] = '';
				bsc_abandoned_cart_save_rows( $rows );
				return false;
			}
			// Se vuelve a cotizar precio, existencias y envío: lo agotado se descarta y el resto se restaura.
			$report = bsc_abandoned_cart_requote_items( $row );
			if ( ! $report['lines'] ) {
				bsc_abandoned_cart_notify( bsc_abandoned_cart_restore_messages( $report ) );
				return false;
			}

			$added = array();
			foreach ( $report['lines'] as $item ) {
				$key = WC()->cart->add_to_cart(
					$item['product_id'], $item['quantity'], $item['variation_id'], $item['variation'], $item['options']
				);
				if ( ! $key ) {
					foreach ( $added as $cart_key ) {
						WC()->cart->remove_cart_item( $cart_key );
					}
					return false;
				}
				$added[] = $key;
			}
			if ( method_exists( WC()->cart, 'calculate_totals' ) ) {
				WC()->cart->calculate_totals();
			}
			$shipping = function_exists( 'bsc_get_free_shipping_progress_payload' ) ? bsc_get_free_shipping_progress_payload() : null;
			bsc_abandoned_cart_notify( bsc_abandoned_cart_restore_messages( $report, $shipping ) );
			$rows[ $index ]['recovered_at'] = current_time( 'mysql' );
			$rows[ $index ]['token']        = '';
			bsc_abandoned_cart_save_rows( $rows );
			if ( function_exists( 'bsc_metrics_record_counter' ) ) {
				bsc_metrics_record_counter( 'abandoned_cart_recovered' );
			}
			return true;
		}
		return false;
	}, 1 );
}

function bsc_abandoned_cart_restore_from_token(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Private recovery link.
	if ( ! isset( $_GET['bsc_recover_cart'] ) || ! function_exists( 'wc_get_checkout_url' ) ) {
		return;
	}
	$token = is_string( $_GET['bsc_recover_cart'] ) ? wp_unslash( $_GET['bsc_recover_cart'] ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	nocache_headers();
	if ( ! headers_sent() ) {
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	// Mensaje único y genérico: no revela qué comprobación falló. Si ya hay un aviso (p. ej. todo agotado), no se repite.
	if ( ! bsc_abandoned_cart_restore( $token ) && ( ! function_exists( 'wc_notice_count' ) || 0 === wc_notice_count( 'notice' ) ) ) {
		bsc_abandoned_cart_notify( array( 'No pudimos abrir ese enlace. Puedes seguir comprando con normalidad.' ) );
	}
	wp_safe_redirect( remove_query_arg( 'bsc_recover_cart', wc_get_checkout_url() ), 303 );
	exit;
}
add_action( 'template_redirect', 'bsc_abandoned_cart_restore_from_token', 5 );

/** Stop reminders immediately. Bind at most one current, matching cart to the order. */
function bsc_abandoned_cart_note_order( int $order_id ): void {
	try {
		bsc_abandoned_cart_bind_order( $order_id );
	} catch ( Throwable $error ) {
		// Optional cart storage must never prevent checkout.
	}
}
add_action( 'woocommerce_checkout_order_processed', 'bsc_abandoned_cart_note_order', 20 );

function bsc_abandoned_cart_bind_order( int $order_id ): void {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || ! bsc_analytics_is_checkout_order( $order ) || $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
		return;
	}

	$email    = strtolower( sanitize_email( (string) $order->get_billing_email() ) );
	$customer = (int) $order->get_customer_id();
	if ( '' === $email && ! $customer ) {
		return;
	}

	$products = array();
	foreach ( $order->get_items() as $item ) {
		$products[] = array( $item->get_product_id(), $item->get_variation_id(), (string) $item->get_meta( '_bsc_product_variant_key', true ) );
	}
	BSC_DB_Lock::run( 'abandoned-cart-rows', static function () use ( $order_id, $customer, $email, $products ): void {
		wp_cache_delete( 'bsc_abandoned_carts', 'options' );
		$rows    = bsc_abandoned_cart_get_rows();
		$changed = false;
		$match   = null;
		$bound   = false;
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( $order_id === (int) ( $row['order_id'] ?? 0 ) ) {
				$bound = true;
				continue;
			}
			if ( ! empty( $row['converted_at'] ) || ! empty( $row['stopped_at'] ) || ! empty( $row['order_id'] ) ) {
				continue;
			}
			$matches_customer = $customer && $customer === (int) ( $row['customer_id'] ?? 0 );
			$matches_email    = '' !== $email && strtolower( (string) ( $row['email'] ?? '' ) ) === $email;
			if ( ! $matches_customer && ! $matches_email ) {
				continue;
			}
			$rows[ $index ]['stopped_at'] = current_time( 'mysql' );
			$rows[ $index ]['token']      = '';
			$changed                      = true;
			// An email match alone can suppress outreach but cannot establish a sale.
			if ( ! $matches_customer || ! bsc_abandoned_cart_prune_rows( array( $row ) ) ) {
				continue;
			}
			foreach ( $row['items'] ?? array() as $line ) {
				$key = array( (int) ( $line['product_id'] ?? 0 ), (int) ( $line['variation_id'] ?? 0 ), (string) ( $line['bsc_product_variant_key'] ?? '' ) );
				if ( in_array( $key, $products, true ) && ( null === $match || ( $row['updated_at'] ?? '' ) > ( $rows[ $match ]['updated_at'] ?? '' ) ) ) {
					$match = $index;
				}
			}
		}
		if ( ! $bound && null !== $match ) {
			if ( ! function_exists( 'bsc_ga4_has_consent' ) || ! bsc_ga4_has_consent() ) {
				$rows[ $match ]['measure_steps'] = false;
			}
			$rows[ $match ]['order_id']    = $order_id;
			$rows[ $match ]['checkout_at'] = current_time( 'mysql' );
		}
		if ( $changed ) {
			bsc_abandoned_cart_save_rows( $rows );
			if ( ! $bound && null !== $match && function_exists( 'bsc_metrics_record_counter' ) ) {
				bsc_metrics_record_counter( 'abandoned_cart_order' );
			}
		}
	}, 2 );
}

/** Only a verified payment for the bound order qualifies. Never relabel legacy rows. */
function bsc_abandoned_cart_mark_converted( int $order_id ): void {
	try {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! bsc_analytics_is_checkout_order( $order )
			|| ! bsc_analytics_order_is_paid( $order ) || $order->get_meta( '_bsc_is_showroom_sale', true ) ) {
			return;
		}
		BSC_DB_Lock::run( 'abandoned-cart-rows', static function () use ( $order_id ): void {
			wp_cache_delete( 'bsc_abandoned_carts', 'options' );
			$rows = bsc_abandoned_cart_get_rows();
			foreach ( $rows as $index => $row ) {
				if ( empty( $row['checkout_at'] ) || $order_id !== (int) ( $row['order_id'] ?? 0 ) || ! empty( $row['converted_at'] ) ) {
					continue;
				}
				$rows[ $index ]['converted_at'] = current_time( 'mysql' );
				bsc_abandoned_cart_save_rows( $rows );
				if ( function_exists( 'bsc_metrics_record_counter' ) ) {
					bsc_metrics_record_counter( 'abandoned_cart_paid' );
					if ( ! empty( $row['recovered_at'] ) ) {
						bsc_metrics_record_counter( 'abandoned_cart_recovered_paid' );
					}
				}
				return;
			}
		}, 2 );
	} catch ( Throwable $error ) {
		// Cart diagnostics must never interrupt payment or reconciliation.
	}
}
add_action( 'woocommerce_payment_complete', 'bsc_abandoned_cart_mark_converted', 20 );
add_action( 'bsc_wompi_payment_verified', 'bsc_abandoned_cart_mark_converted', 20 );
add_action( 'woocommerce_order_status_changed', 'bsc_abandoned_cart_mark_converted', 90 );

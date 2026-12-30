<?php
/**
 * BSC-21: simulacion de recompra y reposicion. Solo lectura, sin contactar a nadie.
 *
 * Calcula, a partir de pedidos pagados, cuantas personas estarian en cada segmento de
 * reposicion. Devuelve unicamente conteos agregados: nunca nombres, correos ni telefonos.
 * No programa envios. Enviar exige RET-01/AUT-01 (permiso verificable) y textos aprobados.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** La simulacion queda apagada hasta que el equipo la active en BSC > Configuracion. */
function bsc_repurchase_simulation_enabled(): bool {
	return (bool) get_option( 'bsc_repurchase_simulation_enabled', 0 );
}

/** @return array{min_gaps:int,recent_days:int,cap_days:int,window_factor:float} */
function bsc_repurchase_simulation_defaults(): array {
	return array(
		'min_gaps'      => 3,   // Recompras observadas por producto para fiar su periodo.
		'recent_days'   => 30,  // Una compra reciente de cualquier producto excluye a la persona.
		'cap_days'      => 30,  // Separacion minima entre contactos.
		'window_factor' => 3.0, // Pasado este multiplo del periodo se considera cliente perdido.
	);
}

/** Etiqueta del segmento segun el periodo observado del producto (dias). */
function bsc_repurchase_segment_for_period( int $period_days ): string {
	if ( $period_days <= 45 ) {
		return 'hasta_45_dias';
	}
	if ( $period_days <= 90 ) {
		return 'de_46_a_90_dias';
	}
	if ( $period_days <= 180 ) {
		return 'de_91_a_180_dias';
	}
	return 'mas_de_180_dias';
}

/**
 * Evalua compras sinteticas o ya normalizadas.
 *
 * @param array<int,array{person:string,product_id:int,ts:int,order_id:int,refunded?:bool}> $purchases Lineas de pedidos pagados.
 * @param array{opted_out?:array<string,bool>,last_contact?:array<string,int>,consent?:array<string,bool>,sellable?:array<int,bool>,options?:array<string,mixed>} $context
 *        opted_out/last_contact/consent van indexados por la clave anonima de persona; sellable por producto.
 * @param int $now Marca de tiempo Unix.
 * @return array<string,mixed>
 */
function bsc_repurchase_simulate( array $purchases, array $context, int $now ): array {
	$opts      = array_merge( bsc_repurchase_simulation_defaults(), (array) ( $context['options'] ?? array() ) );
	$opted_out = (array) ( $context['opted_out'] ?? array() );
	$last_ct   = (array) ( $context['last_contact'] ?? array() );
	$consent   = (array) ( $context['consent'] ?? array() );
	$sellable  = (array) ( $context['sellable'] ?? array() );
	$day       = DAY_IN_SECONDS;

	// Agrupa por persona y producto, ignorando lineas devueltas.
	$by_pair     = array();
	$all_by_user = array();
	$refunded    = 0;
	foreach ( $purchases as $line ) {
		$person = (string) ( $line['person'] ?? '' );
		$pid    = (int) ( $line['product_id'] ?? 0 );
		$ts     = (int) ( $line['ts'] ?? 0 );
		if ( '' === $person || $pid < 1 || $ts < 1 || $ts > $now ) {
			continue;
		}
		if ( ! empty( $line['refunded'] ) ) {
			++$refunded;
			continue;
		}
		$oid                        = (int) ( $line['order_id'] ?? 0 );
		$by_pair[ $person ][ $pid ][ $oid ] = $ts;
		$all_by_user[ $person ]     = max( $all_by_user[ $person ] ?? 0, $ts );
	}

	// Periodo observado por producto: mediana de los intervalos entre compras de la misma persona.
	$gaps = array();
	foreach ( $by_pair as $products ) {
		foreach ( $products as $pid => $orders ) {
			$times = array_values( $orders );
			sort( $times );
			for ( $i = 1; $i < count( $times ); $i++ ) {
				$gap = (int) round( ( $times[ $i ] - $times[ $i - 1 ] ) / $day );
				if ( $gap >= 1 ) {
					$gaps[ $pid ][] = $gap;
				}
			}
		}
	}
	$period = array();
	foreach ( $gaps as $pid => $list ) {
		if ( count( $list ) < (int) $opts['min_gaps'] ) {
			continue;
		}
		sort( $list );
		$n            = count( $list );
		$period[ $pid ] = $n % 2 ? $list[ intdiv( $n, 2 ) ] : (int) round( ( $list[ $n / 2 - 1 ] + $list[ $n / 2 ] ) / 2 );
	}

	$excluded = array(
		'sin_periodo_observado' => 0,
		'aun_no_toca'           => 0,
		'cliente_perdido'       => 0,
		'compra_reciente'       => 0,
		'baja'                  => 0,
		'sin_existencias'       => 0,
		'limite_de_frecuencia'  => 0,
		'sin_permiso'           => 0,
	);
	$segments   = array();
	$by_product = array();
	$candidates = 0;
	$contactable = 0;

	foreach ( $by_pair as $person => $products ) {
		// Mejor candidato por persona: el producto mas atrasado respecto a su periodo (un solo contacto).
		$best = null;
		foreach ( $products as $pid => $orders ) {
			if ( ! isset( $period[ $pid ] ) ) {
				++$excluded['sin_periodo_observado'];
				continue;
			}
			$last   = max( $orders );
			$due_at = $last + $period[ $pid ] * $day;
			if ( $now < $due_at ) {
				++$excluded['aun_no_toca'];
				continue;
			}
			if ( $now > $last + (int) round( $period[ $pid ] * (float) $opts['window_factor'] ) * $day ) {
				++$excluded['cliente_perdido'];
				continue;
			}
			if ( empty( $sellable[ $pid ] ) ) {
				++$excluded['sin_existencias'];
				continue;
			}
			if ( null === $best || $due_at < $best['due_at'] ) {
				$best = array( 'pid' => $pid, 'due_at' => $due_at );
			}
		}
		if ( null === $best ) {
			continue;
		}
		if ( ! empty( $opted_out[ $person ] ) ) {
			++$excluded['baja'];
			continue;
		}
		if ( $now - $all_by_user[ $person ] < (int) $opts['recent_days'] * $day ) {
			++$excluded['compra_reciente'];
			continue;
		}
		if ( isset( $last_ct[ $person ] ) && $now - (int) $last_ct[ $person ] < (int) $opts['cap_days'] * $day ) {
			++$excluded['limite_de_frecuencia'];
			continue;
		}
		++$candidates;
		$pid     = $best['pid'];
		$segment = bsc_repurchase_segment_for_period( (int) $period[ $pid ] );
		$segments[ $segment ]           = ( $segments[ $segment ] ?? 0 ) + 1;
		$by_product[ $pid ]['personas'] = ( $by_product[ $pid ]['personas'] ?? 0 ) + 1;
		$by_product[ $pid ]['periodo_dias'] = (int) $period[ $pid ];
		if ( ! empty( $consent[ $person ] ) ) {
			++$contactable;
			$by_product[ $pid ]['con_permiso'] = ( $by_product[ $pid ]['con_permiso'] ?? 0 ) + 1;
		} else {
			++$excluded['sin_permiso'];
		}
	}

	ksort( $segments );
	uasort( $by_product, static fn( $a, $b ) => $b['personas'] <=> $a['personas'] );

	return array(
		'mode'                 => 'simulation',
		'contacts_sent'        => 0,
		'people_analyzed'      => count( $by_pair ),
		'lines_refunded'       => $refunded,
		'products_with_period' => count( $period ),
		'candidates'           => $candidates,
		'contactable_now'      => $contactable,
		'segments'             => $segments,
		'by_product'           => $by_product,
		'excluded'             => $excluded,
	);
}

/** Clave anonima de persona: cuenta o correo, nunca se muestra. */
function bsc_repurchase_person_key( WC_Order $order ): string {
	$customer = (int) $order->get_customer_id();
	if ( $customer > 0 ) {
		return 'u' . $customer;
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	return is_email( $email ) ? 'e' . hash( 'sha256', $email ) : '';
}

/**
 * Lee pedidos pagados y arma el contexto. Solo lectura.
 *
 * @return array{purchases:array<int,array<string,mixed>>,context:array<string,mixed>}
 */
function bsc_repurchase_collect( int $now, int $months = 24, int $max_orders = 5000 ): array {
	$purchases = array();
	$sellable  = array();
	$consent   = array();
	$opted_out = array();
	$last_ct   = array();
	$emails    = array();

	$unsubscribed = array();
	if ( function_exists( 'bsc_newsletter_get_subscribers' ) ) {
		foreach ( bsc_newsletter_get_subscribers() as $subscriber ) {
			if ( 'discarded' === ( $subscriber['status'] ?? '' ) && ! empty( $subscriber['email'] ) ) {
				$unsubscribed[ strtolower( $subscriber['email'] ) ] = true;
			}
		}
	}

	$page = 1;
	$seen = 0;
	do {
		$orders = wc_get_orders(
			array(
				'status'       => array( 'processing', 'completed' ),
				'type'         => 'shop_order',
				'date_created' => '>=' . ( $now - $months * 30 * DAY_IN_SECONDS ),
				'limit'        => 200,
				'paged'        => $page,
				'orderby'      => 'date',
				'order'        => 'ASC',
			)
		);
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$person = bsc_repurchase_person_key( $order );
			if ( '' === $person ) {
				continue;
			}
			$email = strtolower( trim( (string) $order->get_billing_email() ) );
			if ( isset( $unsubscribed[ $email ] ) ) {
				$opted_out[ $person ] = true;
			}
			$emails[ $person ] = $emails[ $person ] ?? $email;
			$ts = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			foreach ( $order->get_items() as $item_id => $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}
				$pid  = (int) $item->get_product_id();
				$qty  = (int) $item->get_quantity();
				$back = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
				$purchases[] = array(
					'person'     => $person,
					'product_id' => $pid,
					'ts'         => $ts,
					'order_id'   => $order->get_id(),
					'refunded'   => $qty > 0 && $back >= $qty,
				);
				if ( $pid > 0 && ! isset( $sellable[ $pid ] ) ) {
					$status           = (string) get_post_meta( $pid, '_stock_status', true );
					$sellable[ $pid ] = 'publish' === get_post_status( $pid ) && 'outofstock' !== $status;
				}
			}
		}
		$seen += count( $orders );
		++$page;
	} while ( count( $orders ) === 200 && $seen < $max_orders );

	// Permiso y ultimo contacto solo existen si un proveedor verificable los entrega (RET-01/AUT-01).
	foreach ( $emails as $person => $email ) {
		$user_id = str_starts_with( $person, 'u' ) ? (int) substr( $person, 1 ) : 0;
		if ( true === apply_filters( 'bsc_repurchase_contact_consent', false, $user_id, $email ) ) {
			$consent[ $person ] = true;
		}
		if ( apply_filters( 'bsc_repurchase_opted_out', false, $user_id, $email ) ) {
			$opted_out[ $person ] = true;
		}
		$contacted = (int) apply_filters( 'bsc_repurchase_last_contact', 0, $user_id, $email );
		if ( $contacted > 0 ) {
			$last_ct[ $person ] = $contacted;
		}
	}

	return array(
		'purchases' => $purchases,
		'context'   => compact( 'sellable', 'consent', 'opted_out' ) + array( 'last_contact' => $last_ct ),
	);
}

/** Simulacion completa sobre los pedidos reales. */
function bsc_repurchase_run_simulation( ?int $now = null ): array {
	$now  = $now ?? time();
	$data = bsc_repurchase_collect( $now );
	return bsc_repurchase_simulate( $data['purchases'], $data['context'], $now );
}

/** Pestana de Informes. Solo cifras agregadas. */
function bsc_reports_tab_recompra(): void {
	$result = bsc_repurchase_run_simulation();
	$labels = array(
		'hasta_45_dias'    => 'Periodo hasta 45 dias',
		'de_46_a_90_dias'  => 'Periodo de 46 a 90 dias',
		'de_91_a_180_dias' => 'Periodo de 91 a 180 dias',
		'mas_de_180_dias'  => 'Periodo de mas de 180 dias',
	);
	$why    = array(
		'sin_periodo_observado' => 'Producto sin periodo observado (pocas recompras)',
		'aun_no_toca'           => 'Aun no les toca reponer',
		'cliente_perdido'       => 'Pasaron mas de 3 periodos sin comprar',
		'compra_reciente'       => 'Compraron hace poco',
		'baja'                  => 'Se dieron de baja',
		'sin_existencias'       => 'Producto sin existencias',
		'limite_de_frecuencia'  => 'Ya recibieron un contacto reciente',
		'sin_permiso'           => 'Sin permiso verificable para escribirles',
	);
	echo '<h2>Simulacion de recompra</h2>';
	echo '<p><strong>Solo lectura.</strong> No se envia ningun mensaje ni se programa nada. Se muestran cifras agregadas, sin datos personales.</p>';
	printf( '<p>Personas analizadas: <strong>%d</strong>. Productos con periodo observado: <strong>%d</strong>. Candidatas a recordatorio: <strong>%d</strong>. Contactables hoy con permiso verificable: <strong>%d</strong>. Contactos enviados: <strong>0</strong>.</p>', (int) $result['people_analyzed'], (int) $result['products_with_period'], (int) $result['candidates'], (int) $result['contactable_now'] );
	echo '<p>Para contactar clientes faltan el permiso verificable (RET-01/AUT-01) y los textos aprobados por el negocio.</p>';
	echo '<h3>Segmentos</h3><table class="widefat striped"><thead><tr><th>Segmento</th><th>Personas</th></tr></thead><tbody>';
	foreach ( $labels as $key => $label ) {
		printf( '<tr><td>%s</td><td>%d</td></tr>', esc_html( $label ), (int) ( $result['segments'][ $key ] ?? 0 ) );
	}
	echo '</tbody></table><h3>Por producto</h3><table class="widefat striped"><thead><tr><th>Producto</th><th>Periodo (dias)</th><th>Personas</th><th>Con permiso</th></tr></thead><tbody>';
	foreach ( array_slice( $result['by_product'], 0, 50, true ) as $pid => $row ) {
		printf( '<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>', esc_html( get_the_title( (int) $pid ) ), (int) $row['periodo_dias'], (int) $row['personas'], (int) ( $row['con_permiso'] ?? 0 ) );
	}
	if ( ! $result['by_product'] ) {
		echo '<tr><td colspan="4">Aun no hay candidatas.</td></tr>';
	}
	echo '</tbody></table><h3>Excluidas</h3><table class="widefat striped"><tbody>';
	foreach ( $why as $key => $label ) {
		printf( '<tr><td>%s</td><td>%d</td></tr>', esc_html( $label ), (int) $result['excluded'][ $key ] );
	}
	echo '</tbody></table>';
}

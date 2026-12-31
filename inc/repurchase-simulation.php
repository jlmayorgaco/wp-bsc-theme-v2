<?php
/**
 * BSC-21: simulacion de recompra y reposicion. Solo lectura, sin contactar a nadie.
 *
 * Calcula, a partir de pedidos pagados, cuantas personas estarian en cada segmento de
 * reposicion. Devuelve unicamente conteos agregados: nunca nombres, correos ni telefonos.
 * No programa envios. Enviar exige RET-01/AUT-01 (permiso verificable) y textos aprobados.
 *
 * Segmento: producto con periodo de reposicion observado (mediana de intervalos entre compras
 * pagadas de una misma persona) y persona cuya ultima compra pagada de ese producto cae entre
 * 1 y `window_factor` periodos atras. Exclusiones: baja, devolucion o reembolso del producto,
 * compra reciente, pedido pendiente, sin permiso en el canal, producto agotado, precio que
 * subio mas de `max_price_increase`, enlace que no pasa la revision y limite de frecuencia
 * compartido entre campanas.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** La simulacion queda apagada hasta que el equipo la active en BSC > Configuracion. */
function bsc_repurchase_simulation_enabled(): bool {
	return (bool) get_option( 'bsc_repurchase_simulation_enabled', 0 );
}

/** @return array<string,mixed> */
function bsc_repurchase_simulation_defaults(): array {
	return array(
		'min_gaps'           => 3,       // Recompras observadas por producto para fiar su periodo.
		'recent_days'        => 30,      // Una compra reciente de cualquier producto excluye a la persona.
		'cap_days'           => 30,      // Separacion minima entre contactos de cualquier campana.
		'cap_window_days'    => 90,      // Ventana del tope de contactos.
		'cap_max_contacts'   => 2,       // Maximo de contactos (todas las campanas) dentro de la ventana.
		'window_factor'      => 3.0,     // Pasado este multiplo del periodo se considera cliente perdido.
		'pending_days'       => 30,      // Un pedido sin pagar mas nuevo que esto excluye a la persona.
		'max_price_increase' => 0.10,    // Subida maxima del precio frente al ultimo pagado (10 %).
		'channel'            => 'email', // Canal que se simula; el permiso se exige para este canal.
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
 * Enlace de recompra: la ficha del producto con parametros de campana y nada mas.
 * No lleva precio, cupon, correo, telefono ni identificador de persona: el precio y las
 * existencias se leen en la tienda al abrirlo. Conserva la consulta propia del enlace
 * permanente (p. ej. `?product=slug` con enlaces simples).
 */
function bsc_repurchase_reorder_link( string $permalink, string $segment ): string {
	$base = strtok( $permalink, '#' );
	if ( false === $base || '' === $base ) {
		return '';
	}
	$query = http_build_query(
		array(
			'utm_source'   => 'bsc',
			'utm_medium'   => 'recompra',
			'utm_campaign' => 'reposicion_' . preg_replace( '/[^a-z0-9_]/', '', strtolower( $segment ) ),
		)
	);
	return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . $query;
}

/**
 * Revisa que el enlace apunte a la tienda y no lleve datos personales, precios ni cupones.
 *
 * @param string $permalink Enlace permanente de la ficha; sus propios parametros se admiten.
 */
function bsc_repurchase_link_is_safe( string $url, string $store_host, string $permalink = '' ): bool {
	$parts = parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
		return false;
	}
	if ( '' === $store_host || strtolower( $parts['host'] ) !== strtolower( $store_host ) || isset( $parts['user'] ) || isset( $parts['fragment'] ) ) {
		return false;
	}
	$decoded = rawurldecode( $url );
	if ( false !== strpos( $decoded, '@' ) || preg_match( '/\d{7,}/', $decoded ) ) {
		return false; // Correo o numero con forma de telefono o documento.
	}
	$own = array();
	parse_str( (string) parse_url( $permalink, PHP_URL_QUERY ), $own );
	parse_str( (string) ( $parts['query'] ?? '' ), $query );
	$allowed = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content' );
	foreach ( $query as $key => $value ) {
		$key = (string) $key;
		if ( in_array( $key, $allowed, true ) || ( array_key_exists( $key, $own ) && $own[ $key ] === $value ) ) {
			continue;
		}
		return false; // Precio, cupon, add-to-cart, usuario o cualquier otro parametro.
	}
	return true;
}

/** ¿La persona tiene permiso verificable en el canal? Acepta true (canal simulado) o mapa canal => bool. */
function bsc_repurchase_has_channel_consent( $consent, string $channel ): bool {
	if ( is_array( $consent ) ) {
		return ! empty( $consent[ $channel ] );
	}
	return true === $consent;
}

/**
 * Evalua compras sinteticas o ya normalizadas.
 *
 * @param array<int,array{person:string,product_id:int,ts:int,order_id:int,refunded?:bool,returned?:bool,unit_price?:float}> $purchases Lineas de pedidos pagados.
 *        `refunded`: la linea se devolvio entera (no cuenta como compra). `returned`: hubo devolucion o reembolso parcial.
 * @param array<string,mixed> $context Indexado por clave anonima de persona: opted_out, last_contact (int), contact_log (int[]),
 *        consent (true o canal => bool), pending (bool). Indexado por producto: sellable, current_price, permalink.
 *        Ademas store_host y options.
 * @param int $now Marca de tiempo Unix.
 * @return array<string,mixed>
 */
function bsc_repurchase_simulate( array $purchases, array $context, int $now ): array {
	$opts      = array_merge( bsc_repurchase_simulation_defaults(), (array) ( $context['options'] ?? array() ) );
	$opted_out = (array) ( $context['opted_out'] ?? array() );
	$last_ct   = (array) ( $context['last_contact'] ?? array() );
	$log       = (array) ( $context['contact_log'] ?? array() );
	$consent   = (array) ( $context['consent'] ?? array() );
	$pending   = (array) ( $context['pending'] ?? array() );
	$sellable  = (array) ( $context['sellable'] ?? array() );
	$prices    = (array) ( $context['current_price'] ?? array() );
	$links     = (array) ( $context['permalink'] ?? array() );
	$host      = (string) ( $context['store_host'] ?? '' );
	$channel   = (string) $opts['channel'];
	$day       = DAY_IN_SECONDS;

	// Agrupa por persona y producto. Las lineas devueltas enteras no cuentan como compra.
	$by_pair     = array();
	$paid_price  = array();
	$returned    = array();
	$all_by_user = array();
	$refunded    = 0;
	foreach ( $purchases as $line ) {
		$person = (string) ( $line['person'] ?? '' );
		$pid    = (int) ( $line['product_id'] ?? 0 );
		$ts     = (int) ( $line['ts'] ?? 0 );
		if ( '' === $person || $pid < 1 || $ts < 1 || $ts > $now ) {
			continue;
		}
		if ( ! empty( $line['refunded'] ) || ! empty( $line['returned'] ) ) {
			$returned[ $person ][ $pid ] = true;
		}
		if ( ! empty( $line['refunded'] ) ) {
			++$refunded;
			continue;
		}
		$oid                                = (int) ( $line['order_id'] ?? 0 );
		$by_pair[ $person ][ $pid ][ $oid ] = $ts;
		$all_by_user[ $person ]             = max( $all_by_user[ $person ] ?? 0, $ts );
		if ( isset( $line['unit_price'] ) && $ts >= ( $paid_price[ $person ][ $pid ]['ts'] ?? 0 ) ) {
			$paid_price[ $person ][ $pid ] = array( 'ts' => $ts, 'price' => (float) $line['unit_price'] );
		}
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
		$n              = count( $list );
		$period[ $pid ] = $n % 2 ? $list[ intdiv( $n, 2 ) ] : (int) round( ( $list[ $n / 2 - 1 ] + $list[ $n / 2 ] ) / 2 );
	}

	$excluded    = array(
		'sin_periodo_observado' => 0,
		'aun_no_toca'           => 0,
		'cliente_perdido'       => 0,
		'devolucion'            => 0,
		'sin_existencias'       => 0,
		'precio_cambiado'       => 0,
		'enlace_no_valido'      => 0,
		'compra_reciente'       => 0,
		'pedido_pendiente'      => 0,
		'baja'                  => 0,
		'limite_de_frecuencia'  => 0,
		'sin_permiso'           => 0,
	);
	$segments    = array();
	$by_product  = array();
	$candidates  = 0;
	$contactable = 0;
	$links_ok    = 0;
	$max_rise    = (float) $opts['max_price_increase'];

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
			if ( ! empty( $returned[ $person ][ $pid ] ) ) {
				++$excluded['devolucion'];
				continue;
			}
			if ( empty( $sellable[ $pid ] ) ) {
				++$excluded['sin_existencias'];
				continue;
			}
			$paid = (float) ( $paid_price[ $person ][ $pid ]['price'] ?? 0 );
			if ( isset( $prices[ $pid ] ) && $paid > 0 && (float) $prices[ $pid ] > $paid * ( 1 + $max_rise ) + 0.005 ) {
				++$excluded['precio_cambiado'];
				continue;
			}
			$link = '';
			if ( isset( $links[ $pid ] ) ) {
				$link = bsc_repurchase_reorder_link( (string) $links[ $pid ], bsc_repurchase_segment_for_period( (int) $period[ $pid ] ) );
				if ( ! bsc_repurchase_link_is_safe( $link, $host, (string) $links[ $pid ] ) ) {
					++$excluded['enlace_no_valido'];
					continue;
				}
			}
			if ( null === $best || $due_at < $best['due_at'] ) {
				$best = array( 'pid' => $pid, 'due_at' => $due_at, 'link' => '' !== $link );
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
		if ( ! empty( $pending[ $person ] ) ) {
			++$excluded['pedido_pendiente'];
			continue;
		}
		// Tope compartido: cualquier campana (recompra, inactividad, carrito) cuenta.
		$contacts = array_map( 'intval', (array) ( $log[ $person ] ?? array() ) );
		if ( isset( $last_ct[ $person ] ) ) {
			$contacts[] = (int) $last_ct[ $person ];
		}
		$latest    = $contacts ? max( $contacts ) : 0;
		$in_window = count( array_filter( $contacts, static fn( $t ) => $t <= $now && $now - $t < (int) $opts['cap_window_days'] * $day ) );
		if ( ( $latest > 0 && $now - $latest < (int) $opts['cap_days'] * $day ) || $in_window >= (int) $opts['cap_max_contacts'] ) {
			++$excluded['limite_de_frecuencia'];
			continue;
		}
		++$candidates;
		$pid     = $best['pid'];
		$segment = bsc_repurchase_segment_for_period( (int) $period[ $pid ] );
		$segments[ $segment ]               = ( $segments[ $segment ] ?? 0 ) + 1;
		$by_product[ $pid ]['personas']     = ( $by_product[ $pid ]['personas'] ?? 0 ) + 1;
		$by_product[ $pid ]['periodo_dias'] = (int) $period[ $pid ];
		if ( $best['link'] ) {
			++$links_ok;
		}
		if ( bsc_repurchase_has_channel_consent( $consent[ $person ] ?? false, $channel ) ) {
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
		'channel'              => $channel,
		'definition'           => array(
			'min_gaps'           => (int) $opts['min_gaps'],
			'window_factor'      => (float) $opts['window_factor'],
			'recent_days'        => (int) $opts['recent_days'],
			'pending_days'       => (int) $opts['pending_days'],
			'cap_days'           => (int) $opts['cap_days'],
			'cap_window_days'    => (int) $opts['cap_window_days'],
			'cap_max_contacts'   => (int) $opts['cap_max_contacts'],
			'max_price_increase' => (float) $opts['max_price_increase'],
		),
		'people_analyzed'      => count( $by_pair ),
		'lines_refunded'       => $refunded,
		'products_with_period' => count( $period ),
		'candidates'           => $candidates,
		'contactable_now'      => $contactable,
		'links_checked'        => $links_ok,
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

/** Metadatos de pedido que registran un contacto comercial ya enviado (tope compartido). */
function bsc_repurchase_contact_meta_keys(): array {
	return array(
		'_bsc_repurchase_recommendation_email_sent_at',
		'_bsc_inactivity_5_month_email_sent_at',
		'_bsc_review_request_sent_at',
	);
}

/** Convierte una fecha de metadato (local o Unix) a marca de tiempo. */
function bsc_repurchase_meta_timestamp( $raw ): int {
	if ( is_numeric( $raw ) ) {
		return (int) $raw;
	}
	$value = trim( (string) $raw );
	if ( '' === $value ) {
		return 0;
	}
	try {
		return ( new DateTimeImmutable( $value, wp_timezone() ) )->getTimestamp();
	} catch ( Exception $exception ) {
		return 0;
	}
}

/**
 * Lee pedidos pagados y arma el contexto. Solo lectura.
 *
 * @return array{purchases:array<int,array<string,mixed>>,context:array<string,mixed>}
 */
function bsc_repurchase_collect( int $now, int $months = 24, int $max_orders = 5000, array $options = array() ): array {
	$opts      = array_merge( bsc_repurchase_simulation_defaults(), $options );
	$channel   = (string) $opts['channel'];
	$purchases = array();
	$sellable  = array();
	$prices    = array();
	$links     = array();
	$consent   = array();
	$opted_out = array();
	$last_ct   = array();
	$log       = array();
	$pending   = array();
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
				'status'       => array( 'processing', 'completed', 'refunded' ),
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
			foreach ( bsc_repurchase_contact_meta_keys() as $meta_key ) {
				$sent = bsc_repurchase_meta_timestamp( $order->get_meta( $meta_key, true ) );
				if ( $sent > 0 ) {
					$log[ $person ][] = $sent;
				}
			}
			$ts            = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			$whole_refund  = 'refunded' === $order->get_status();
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
					'refunded'   => $whole_refund || ( $qty > 0 && $back >= $qty ),
					'returned'   => $back > 0,
					'unit_price' => $qty > 0 ? (float) $order->get_item_subtotal( $item, wc_prices_include_tax(), false ) : 0.0,
				);
				if ( $pid > 0 && ! isset( $sellable[ $pid ] ) ) {
					$product          = wc_get_product( $pid );
					$sellable[ $pid ] = $product && 'publish' === $product->get_status() && $product->is_purchasable() && $product->is_in_stock();
					if ( $product ) {
						$prices[ $pid ] = (float) $product->get_price();
						$links[ $pid ]  = (string) get_permalink( $pid );
					}
				}
			}
		}
		$seen += count( $orders );
		++$page;
	} while ( count( $orders ) === 200 && $seen < $max_orders );

	// Pedidos sin pagar recientes: la persona ya esta comprando, no se le recuerda nada.
	$open = wc_get_orders(
		array(
			'status'       => array( 'pending', 'on-hold' ),
			'type'         => 'shop_order',
			'date_created' => '>=' . ( $now - (int) $opts['pending_days'] * DAY_IN_SECONDS ),
			'limit'        => 500,
		)
	);
	foreach ( $open as $order ) {
		if ( $order instanceof WC_Order ) {
			$person = bsc_repurchase_person_key( $order );
			if ( '' !== $person ) {
				$pending[ $person ] = true;
			}
		}
	}

	// Permiso y ultimo contacto solo existen si un proveedor verificable los entrega (RET-01/AUT-01).
	foreach ( $emails as $person => $email ) {
		$user_id = str_starts_with( $person, 'u' ) ? (int) substr( $person, 1 ) : 0;
		if ( true === apply_filters( 'bsc_repurchase_contact_consent', false, $user_id, $email, $channel ) ) {
			$consent[ $person ] = array( $channel => true );
		}
		if ( apply_filters( 'bsc_repurchase_opted_out', false, $user_id, $email ) ) {
			$opted_out[ $person ] = true;
		}
		$contacted = (int) apply_filters( 'bsc_repurchase_last_contact', 0, $user_id, $email );
		if ( $contacted > 0 ) {
			$last_ct[ $person ] = $contacted;
		}
		$extra = (array) apply_filters( 'bsc_repurchase_contact_log', array(), $user_id, $email );
		foreach ( $extra as $sent ) {
			if ( (int) $sent > 0 ) {
				$log[ $person ][] = (int) $sent;
			}
		}
	}

	return array(
		'purchases' => $purchases,
		'context'   => array(
			'sellable'      => $sellable,
			'current_price' => $prices,
			'permalink'     => $links,
			'store_host'    => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'consent'       => $consent,
			'opted_out'     => $opted_out,
			'pending'       => $pending,
			'last_contact'  => $last_ct,
			'contact_log'   => $log,
			'options'       => $opts,
		),
	);
}

/** Simulacion completa sobre los pedidos reales. */
function bsc_repurchase_run_simulation( ?int $now = null ): array {
	$now     = $now ?? time();
	$options = (array) apply_filters( 'bsc_repurchase_simulation_options', array() );
	$data    = bsc_repurchase_collect( $now, 24, 5000, $options );
	return bsc_repurchase_simulate( $data['purchases'], $data['context'], $now );
}

/** Pestana de Informes. Solo cifras agregadas. */
function bsc_reports_tab_recompra(): void {
	$result = bsc_repurchase_run_simulation();
	$def    = $result['definition'];
	$labels = array(
		'hasta_45_dias'    => 'Periodo hasta 45 días',
		'de_46_a_90_dias'  => 'Periodo de 46 a 90 días',
		'de_91_a_180_dias' => 'Periodo de 91 a 180 días',
		'mas_de_180_dias'  => 'Periodo de más de 180 días',
	);
	$why    = array(
		'sin_periodo_observado' => 'Producto sin periodo observado (pocas recompras)',
		'aun_no_toca'           => 'Aún no les toca reponer',
		'cliente_perdido'       => sprintf( 'Pasaron más de %s periodos sin comprar', (string) $def['window_factor'] ),
		'devolucion'            => 'Devolvieron o les reembolsaron ese producto',
		'sin_existencias'       => 'Producto sin existencias o no disponible',
		'precio_cambiado'       => sprintf( 'El precio subió más de %d %% desde su última compra', (int) round( $def['max_price_increase'] * 100 ) ),
		'enlace_no_valido'      => 'El enlace no pasó la revisión de privacidad',
		'compra_reciente'       => sprintf( 'Compraron en los últimos %d días', (int) $def['recent_days'] ),
		'pedido_pendiente'      => sprintf( 'Tienen un pedido sin pagar de los últimos %d días', (int) $def['pending_days'] ),
		'baja'                  => 'Se dieron de baja',
		'limite_de_frecuencia'  => sprintf( 'Ya recibieron un contacto en %d días o %d en %d días', (int) $def['cap_days'], (int) $def['cap_max_contacts'], (int) $def['cap_window_days'] ),
		'sin_permiso'           => 'Sin permiso verificable en el canal',
	);
	echo '<h2>Simulación de recompra</h2>';
	echo '<p><strong>Solo lectura.</strong> No se envía ningún mensaje ni se programa nada. Se muestran cifras agregadas, sin datos personales.</p>';
	printf( '<p>Canal simulado: <strong>%s</strong>. Personas analizadas: <strong>%d</strong>. Productos con periodo observado: <strong>%d</strong>. Candidatas a recordatorio: <strong>%d</strong>. Enlaces revisados: <strong>%d</strong>. Contactables hoy con permiso verificable: <strong>%d</strong>. Contactos enviados: <strong>0</strong>.</p>', esc_html( (string) $result['channel'] ), (int) $result['people_analyzed'], (int) $result['products_with_period'], (int) $result['candidates'], (int) $result['links_checked'], (int) $result['contactable_now'] );
	echo '<p>Para contactar clientes faltan el permiso verificable (RET-01/AUT-01), los textos y canales aprobados por el negocio y la comparación con una cohorte de control.</p>';
	echo '<h3>Segmentos</h3><table class="widefat striped"><thead><tr><th>Segmento</th><th>Personas</th></tr></thead><tbody>';
	foreach ( $labels as $key => $label ) {
		printf( '<tr><td>%s</td><td>%d</td></tr>', esc_html( $label ), (int) ( $result['segments'][ $key ] ?? 0 ) );
	}
	echo '</tbody></table><h3>Por producto</h3><table class="widefat striped"><thead><tr><th>Producto</th><th>Periodo (días)</th><th>Personas</th><th>Con permiso</th></tr></thead><tbody>';
	foreach ( array_slice( $result['by_product'], 0, 50, true ) as $pid => $row ) {
		printf( '<tr><td>%s</td><td>%d</td><td>%d</td><td>%d</td></tr>', esc_html( get_the_title( (int) $pid ) ), (int) $row['periodo_dias'], (int) $row['personas'], (int) ( $row['con_permiso'] ?? 0 ) );
	}
	if ( ! $result['by_product'] ) {
		echo '<tr><td colspan="4">Aún no hay candidatas.</td></tr>';
	}
	echo '</tbody></table><h3>Excluidas</h3><table class="widefat striped"><tbody>';
	foreach ( $why as $key => $label ) {
		printf( '<tr><td>%s</td><td>%d</td></tr>', esc_html( $label ), (int) $result['excluded'][ $key ] );
	}
	echo '</tbody></table>';
}

<?php
/**
 * SIM08: tienda ficticia coherente y reproducible.
 *
 * Genera los dos tamaños, comprueba la reproducibilidad contra la fixture de semilla 42, reconcilia totales, neto y cola con el
 * detalle (recalculados aquí, sin usar la proyección) y carga la tienda en el mundo aislado de una ejecución real de SIM01.
 * Sin WordPress, sin red y sin base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Infrastructure\Simulation\SeedShop;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Tests\Fakes\FixedClock;

$root = dirname( __DIR__, 2 );
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(
	static function ( string $class ) use ( $root ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function check_sim08( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
}

/** Recorre una proyección y comprueba la regla de las métricas: solo `value` lleva número. */
function metrics_sim08( mixed $node, array &$seen, string $path = '' ): void {
	if ( ! is_array( $node ) ) {
		return;
	}
	if ( isset( $node['status'], $node['reason'] ) && array_key_exists( 'value', $node ) && in_array( $node['status'], array( 'value', 'empty', 'hidden' ), true ) ) {
		$seen[ $node['status'] ] = ( $seen[ $node['status'] ] ?? 0 ) + 1;
		check_sim08( 'value' === $node['status'] ? is_int( $node['value'] ) : null === $node['value'], "métrica {$path}: {$node['status']} con valor " . json_encode( $node['value'] ) );
		return;
	}
	foreach ( $node as $key => $child ) {
		metrics_sim08( $child, $seen, $path . '/' . $key );
	}
}

/**
 * Reconcilia un conjunto de datos con su detalle. Todo se recalcula desde las entidades base.
 *
 * @param array<string,mixed> $data Resultado de `SeedShop::generate()`.
 */
function audit_sim08( array $data, string $size, string $tag ): void {
	$full   = 'full' === $size;
	$start  = strtotime( $data['meta']['start'] );
	$from   = strtotime( $data['meta']['from'] );
	$closed = array( strtotime( $data['meta']['closed'][0]['from'] ), strtotime( $data['meta']['closed'][0]['until'] ) );
	$inside = static fn( string $iso ): bool => strtotime( $iso ) >= $from && strtotime( $iso ) < $start;
	$open   = static fn( string $iso ): bool => strtotime( $iso ) < $closed[0] || strtotime( $iso ) >= $closed[1];
	$json   = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );

	// Tamaño, ventana y datos ficticios.
	check_sim08( count( $data['customers'] ) === ( $full ? 50 : 8 ) && $data['meta']['days'] === ( $full ? 182 : 30 ) && 'COP' === $data['meta']['currency'], "$tag tamaño" );
	check_sim08( count( $data['products'] ) === ( $full ? 24 : 12 ), "$tag productos" );
	check_sim08( 1 !== preg_match( '#https?:|www\.|file:|data:#i', $json ), "$tag sin direcciones" );
	preg_match_all( '/[A-Za-z0-9._-]+@[A-Za-z0-9.-]+/', $json, $mails );
	foreach ( $mails[0] as $mail ) {
		check_sim08( str_ends_with( $mail, '@example.invalid' ), "$tag correo fuera de example.invalid: $mail" );
	}
	$phones = array_column( $data['customers'], 'phone' );
	$emails = array_column( $data['customers'], 'email' );
	check_sim08( count( array_unique( $phones ) ) === count( $phones ) && count( array_unique( $emails ) ) === count( $emails ), "$tag teléfonos y correos únicos" );
	foreach ( $phones as $phone ) {
		check_sim08( 1 === preg_match( '/^57000555\d{4}$/D', $phone ), "$tag teléfono fuera del rango no asignable: $phone" );
	}
	$real = array( 'Shakira', 'Vergara', 'Falcao', 'Juanes', 'Uribe', 'Petro', 'Santos', 'Maluma', 'Karol', 'Mebarak', 'Cabello', 'Bolívar' );
	foreach ( array_merge( array_column( $data['customers'], 'name' ), array_column( $data['team'], 'name' ) ) as $name ) {
		check_sim08( array() === array_intersect( explode( ' ', $name ), $real ), "$tag nombre de persona conocida: $name" );
	}
	$groups = array();
	foreach ( $data['customers'] as $customer ) {
		$groups[ $customer['name'] ][] = $customer['id'];
	}
	$same = array_values( array_filter( $groups, static fn( array $g ): bool => count( $g ) > 1 ) );
	check_sim08( 1 === count( $same ) && 2 === count( $same[0] ), "$tag exactamente dos clientas con el mismo nombre" );
	$h = array_map( static fn( string $id ): array => $data['customers'][ (int) substr( $id, 1 ) - 1 ], $same[0] );
	check_sim08( $h[0]['phone'] !== $h[1]['phone'] && $h[0]['email'] !== $h[1]['email'] && $h[0]['id'] !== $h[1]['id'], "$tag homónimas con cuentas distintas" );
	$by_customer = array();
	foreach ( $data['threads'] as $thread ) {
		$by_customer[ $thread['customer'] ][] = $thread['id'];
	}
	check_sim08( isset( $by_customer[ $same[0][0] ], $by_customer[ $same[0][1] ] ) && array() === array_intersect( $by_customer[ $same[0][0] ], $by_customer[ $same[0][1] ] ), "$tag homónimas con hilos propios" );

	// Catálogo: marcas, variantes, tamaños, precios y stock.
	$brands   = array_unique( array_column( $data['products'], 'brand' ) );
	$families = array_unique( array_column( $data['products'], 'family' ) );
	check_sim08( count( $brands ) >= ( $full ? 6 : 3 ) && count( $families ) >= ( $full ? 12 : 8 ), "$tag marcas y familias" );
	$catalog = array();
	$status  = array();
	foreach ( $data['products'] as $product ) {
		check_sim08( count( $product['variants'] ) >= 1, "$tag producto sin variantes" );
		foreach ( $product['variants'] as $variant ) {
			check_sim08( ! isset( $catalog[ $variant['sku'] ] ), "$tag sku repetido" );
			check_sim08( 0 === $variant['price_cop'] % 100 && $variant['price_cop'] >= 1000 && $variant['price_cop'] <= 400000, "$tag precio COP {$variant['sku']}" );
			check_sim08( '' !== $variant['size'] && $variant['stock_now'] >= 0, "$tag tamaño y stock" );
			$catalog[ $variant['sku'] ] = $variant;
			$status[ $variant['status'] ] = true;
			check_sim08( $variant['status'] === ( 0 === $variant['stock_now'] ? 'agotado' : ( $variant['stock_now'] <= 4 ? 'bajo' : 'disponible' ) ), "$tag estado de stock" );
		}
	}
	check_sim08( isset( $status['agotado'], $status['bajo'], $status['disponible'] ), "$tag hay agotados, bajos y disponibles" );

	// Pedidos: líneas, envío, total, pago, devolución y orden.
	$sold     = array();
	$returned = array();
	$gross    = 0;
	$refunds  = 0;
	$pending  = 0;
	$paid     = 0;
	$customers = array_column( $data['customers'], null, 'id' );
	foreach ( $data['orders'] as $i => $order ) {
		check_sim08( 1001 + $i === $order['number'] && ( 0 === $i || $data['orders'][ $i - 1 ]['created_at'] <= $order['created_at'] ), "$tag numeración cronológica" );
		check_sim08( $inside( $order['created_at'] ) && $open( $order['created_at'] ), "$tag pedido {$order['number']} fuera de la ventana o en el cierre" );
		check_sim08( $order['created_at'] > $customers[ $order['customer'] ]['joined_at'], "$tag pedido antes de existir la clienta" );
		$subtotal = 0;
		foreach ( $order['lines'] as $line ) {
			check_sim08( isset( $catalog[ $line['sku'] ] ) && $catalog[ $line['sku'] ]['price_cop'] === $line['unit_cop'] && $line['qty'] >= 1, "$tag línea con sku o precio ajeno" );
			$subtotal += $line['qty'] * $line['unit_cop'];
			if ( 'cancelled' !== $order['status'] ) {
				$sold[ $line['sku'] ] = ( $sold[ $line['sku'] ] ?? 0 ) + $line['qty'];
			}
		}
		$fee = $customers[ $order['customer'] ]['shipping_fee_cop'];
		check_sim08( $subtotal === $order['subtotal_cop'] && $order['shipping_cop'] === ( $subtotal >= 150000 ? 0 : $fee ) && $order['total_cop'] === $subtotal + $order['shipping_cop'] - $order['discount_cop'], "$tag total del pedido {$order['number']}" );
		$approved = 'approved' === $order['payment']['status'];
		check_sim08( $approved === ! in_array( $order['status'], array( 'pending_payment', 'cancelled' ), true ), "$tag estado y pago {$order['number']}" );
		check_sim08( $order['payment']['amount_cop'] === ( $approved ? $order['total_cop'] : 0 ) && ( $approved ? 'pay-' . $order['number'] === $order['payment']['id'] : '' === $order['payment']['id'] ), "$tag cobro {$order['number']}" );
		if ( $approved ) {
			++$paid;
			$gross += $order['total_cop'];
		}
		if ( 'pending_payment' === $order['status'] ) {
			$pending += $order['total_cop'];
			check_sim08( 'pending' === $order['payment']['status'] && null !== $order['expires_at'], "$tag pendiente" );
		}
		if ( null !== $order['refund'] ) {
			$r = $order['refund'];
			check_sim08( $approved && $r['cop'] >= 1 && $r['cop'] <= $order['total_cop'] && $inside( $r['at'] ) && $open( $r['at'] ) && $r['at'] > $order['payment']['approved_at'], "$tag devolución {$order['number']}" );
			check_sim08( ( $r['cop'] === $order['total_cop'] ) === ( 'full' === $r['kind'] ) && ( 'full' === $r['kind'] ) === ( 'refunded' === $order['status'] ), "$tag tipo de devolución {$order['number']}" );
			$refunds += $r['cop'];
			foreach ( $r['units'] as $unit ) {
				$returned[ $unit['sku'] ] = ( $returned[ $unit['sku'] ] ?? 0 ) + $unit['qty'];
			}
		}
	}
	foreach ( $catalog as $sku => $variant ) {
		check_sim08( ( $sold[ $sku ] ?? 0 ) === $variant['sold'] && ( $returned[ $sku ] ?? 0 ) === $variant['returned'] && $variant['stock_start'] - $variant['sold'] + $variant['returned'] === $variant['stock_now'], "$tag stock de $sku no cuadra con los pedidos" );
	}

	// Totales, neto, períodos y cola desde el detalle y comparados con la proyección.
	$derived = SeedShop::derive( $data );
	$proj    = $derived['projection'];
	$totals  = $proj['reports']['totals']['COP'];
	check_sim08( $totals['orders_paid'] === $paid && $totals['gross_cop'] === $gross && $totals['refunds_cop'] === $refunds && $totals['net_cop'] === $gross - $refunds && $totals['pending_cop'] === $pending, "$tag totales COP" );
	check_sim08( array( 'COP' ) === array_keys( $proj['reports']['totals'] ), "$tag una sola moneda" );
	$sum = array( 'orders' => 0, 'gross' => 0, 'refunds' => 0, 'net' => 0 );
	$empty_periods = 0;
	$true_zero     = false;
	foreach ( $proj['reports']['periods'] as $period ) {
		foreach ( $sum as $key => $value ) {
			$sum[ $key ] += $period[ $key ]['value'] ?? 0;
		}
		if ( 'empty' === $period['status'] ) {
			++$empty_periods;
			check_sim08( null === $period['orders']['value'] && null === $period['net']['value'] && 'empty' === $period['orders']['status'], "$tag período vacío con cifra" );
		} elseif ( $period['orders']['value'] > 0 && 0 === $period['refunds']['value'] ) {
			$true_zero = true;
		}
	}
	check_sim08( $sum['orders'] === $paid && $sum['gross'] === $gross && $sum['refunds'] === $refunds && $sum['net'] === $gross - $refunds, "$tag los períodos suman los totales" );
	check_sim08( 1 === $empty_periods && $true_zero, "$tag período vacío distinto de cero real" );
	$queue = array( 'waiting' => 0, 'human' => 0, 'paused' => 0 );
	foreach ( $data['threads'] as $thread ) {
		if ( isset( $queue[ $thread['state'] ] ) ) {
			++$queue[ $thread['state'] ];
		}
	}
	$queue['total'] = array_sum( $queue );
	check_sim08( $queue === $proj['home']['queue'] && $queue === $proj['conversations']['queue'] && $queue === $proj['reports']['queue'] && $queue === $derived['expected']['queue'], "$tag cola reconciliada" );
	check_sim08( $queue['total'] === array_sum( array_map( static fn( array $a ): int => $a['open'], $proj['team']['agents'] ) ) + $proj['team']['unassigned_queue'], "$tag cola por responsable" );
	check_sim08( count( $data['threads'] ) === count( $proj['conversations']['threads'] ) && count( $data['threads'] ) === array_sum( $proj['conversations']['by_state'] ) && count( $data['threads'] ) === array_sum( $proj['conversations']['by_channel'] ), "$tag hilos por canal y estado" );
	check_sim08( array( 'home', 'conversations', 'assistant', 'automations', 'campaigns', 'reports', 'team', 'settings' ) === array_keys( $proj ), "$tag ocho secciones" );
	foreach ( $proj as $section => $view ) {
		check_sim08( is_array( $view ) && array() !== $view, "$tag sección vacía $section" );
	}
	$seen = array();
	metrics_sim08( $proj, $seen );
	check_sim08( ( $seen['empty'] ?? 0 ) >= 1 && ( $seen['hidden'] ?? 0 ) >= 1 && ( $seen['value'] ?? 0 ) >= 1, "$tag hay métricas con valor, vacías y ocultas" );
	check_sim08( $data['meta']['closed'][0]['until'] > $data['meta']['closed'][0]['from'], "$tag cierre" );

	// Conversaciones.
	$channels = array();
	$audio    = 0;
	$shots    = 0;
	$stories  = array();
	foreach ( $data['threads'] as $thread ) {
		$channels[ $thread['channel'] ] = true;
		$stories[ $thread['story'] ]    = $thread;
		check_sim08( in_array( $thread['channel'], array( 'web', 'whatsapp', 'instagram' ), true ) && $thread['version'] === count( $thread['messages'] ), "$tag hilo {$thread['id']}" );
		$previous = '';
		foreach ( $thread['messages'] as $n => $message ) {
			check_sim08( $n + 1 === $message['seq'] && $message['at'] >= $previous && $inside( $message['at'] ) && $open( $message['at'] ), "$tag mensaje {$message['id']}" );
			$previous = $message['at'];
			check_sim08( ! in_array( $message['author'], array( 'note', 'system' ), true ) || 'internal' === $message['delivery'], "$tag nota visible" );
			if ( isset( $message['attachment'] ) ) {
				$a = $message['attachment'];
				check_sim08( true === $a['synthetic'] && 1 === preg_match( '/^sim-(audio|shot)-\d{3}$/D', $a['asset_key'] ) && ! isset( $a['url'] ), "$tag adjunto sintético" );
				$audio += 'audio' === $a['kind'] ? 1 : 0;
				$shots += 'image' === $a['kind'] ? 1 : 0;
			}
		}
		$unread = 0;
		for ( $i = count( $thread['messages'] ) - 1; $i >= 0; $i-- ) {
			if ( in_array( $thread['messages'][ $i ]['author'], array( 'bot', 'agent', 'campaign' ), true ) ) {
				break;
			}
			$unread += 'customer' === $thread['messages'][ $i ]['author'] ? 1 : 0;
		}
		check_sim08( $unread === $thread['unread'], "$tag no leídos {$thread['id']}" );
	}
	check_sim08( 3 === count( $channels ) && $audio >= 1 && $shots >= 1, "$tag canales, audio y pantallazo" );
	foreach ( array( 'long_wait', 'paused', 'purchase_pending', 'cart', 'opt_out', 'delivery', 'voice_shot', 'web_reaction', 'return_ref' ) as $story ) {
		check_sim08( isset( $stories[ $story ] ), "$tag falta la historia $story" );
	}
	check_sim08( 'waiting' === $stories['long_wait']['state'] && $start - strtotime( $stories['long_wait']['waiting_since'] ) >= 48 * 3600 && null === $stories['long_wait']['owner'], "$tag espera larga" );
	check_sim08( 'paused' === $stories['paused']['state'] && null !== $stories['paused']['owner'], "$tag pausa" );
	$orders_by_number = array_column( $data['orders'], null, 'number' );
	check_sim08( 'pending_payment' === $orders_by_number[ $stories['purchase_pending']['order'] ]['status'], "$tag pago pendiente" );
	check_sim08( 'resolved' === $stories['delivery']['state'] && 'delivered' === $orders_by_number[ $stories['delivery']['order'] ]['delivery']['status'], "$tag entrega" );
	check_sim08( 'bot' === $stories['cart']['state'] && 'sent' === $data['carts'][0]['reminder']['result'] && 'abandoned' === $data['carts'][0]['status'], "$tag carrito" );
	check_sim08( 'human' === $stories['voice_shot']['state'] && 'pending_payment' === $orders_by_number[ $stories['voice_shot']['order'] ]['status'], "$tag pantallazo sin cambiar el pago" );

	// Baja y campañas: ningún contacto promocional tras el retiro, control sin envíos, una conversión por destinataria.
	$opted = array_values( array_filter( $data['customers'], static fn( array $c ): bool => null !== $c['opted_out_at'] ) );
	check_sim08( 1 === count( $opted ), "$tag una baja" );
	$claimed = array();
	$hidden_campaign = false;
	foreach ( $data['campaigns'] as $campaign ) {
		$ids = array_column( $campaign['recipients'], 'customer' );
		check_sim08( array() === array_intersect( $ids, $campaign['control'] ) && count( $ids ) + count( $campaign['control'] ) === $campaign['audience'], "$tag control y destinatarias" );
		check_sim08( $inside( $campaign['sent_at'] ) && $open( $campaign['sent_at'] ), "$tag campaña en el cierre" );
		foreach ( $campaign['recipients'] as $r ) {
			$c = $customers[ $r['customer'] ];
			check_sim08( $c['consent_marketing'] && $r['sent_at'] === $campaign['sent_at'] && ( null === $c['opted_out_at'] || $r['sent_at'] < $c['opted_out_at'] ), "$tag envío sin consentimiento o tras la baja" );
			check_sim08( ! $r['replied'] || $r['read'], "$tag respondió sin leer" );
		}
		$ctl = count( $campaign['control'] );
		$hidden_campaign = $hidden_campaign || $ctl < SeedShop::MIN_COHORT;
	}
	foreach ( $data['orders'] as $order ) {
		if ( null === $order['campaign_id'] ) {
			continue;
		}
		$campaign = array_column( $data['campaigns'], null, 'id' )[ $order['campaign_id'] ];
		$key      = $campaign['id'] . '|' . $order['customer'];
		check_sim08( ! isset( $claimed[ $key ] ) && in_array( $order['customer'], array_column( $campaign['recipients'], 'customer' ), true ), "$tag conversión repetida o de control" );
		$claimed[ $key ] = true;
		$gap = strtotime( $order['created_at'] ) - strtotime( $campaign['sent_at'] );
		check_sim08( $gap >= 0 && $gap <= 7 * 86400, "$tag conversión fuera de ventana" );
	}
	$campaign_total = 0;
	foreach ( $proj['campaigns']['items'] as $item ) {
		$campaign_total += $item['net_cop'];
		check_sim08( $item['control'] < SeedShop::MIN_COHORT ? ( 'hidden' === $item['return_pct']['status'] && 'hidden' === $item['control_converted']['status'] ) : 'hidden' !== $item['control_converted']['status'], "$tag ocultar con grupo de control pequeño" );
		check_sim08( $item['sent'] >= $item['delivered'] && $item['delivered'] >= $item['read'] && $item['read'] >= $item['replied'], "$tag embudo" );
	}
	$attributed = 0;
	foreach ( $data['orders'] as $order ) {
		$attributed += null === $order['campaign_id'] ? 0 : $order['total_cop'] - ( $order['refund']['cop'] ?? 0 );
	}
	check_sim08( $campaign_total === $attributed && $hidden_campaign, "$tag campañas cuadran con los pedidos" );
	foreach ( $data['threads'] as $thread ) {
		foreach ( $thread['messages'] as $message ) {
			check_sim08( null === $customers[ $thread['customer'] ]['opted_out_at'] || ! isset( $message['automation'] ) || $message['at'] < $customers[ $thread['customer'] ]['opted_out_at'], "$tag automatización tras la baja" );
			check_sim08( null === $customers[ $thread['customer'] ]['opted_out_at'] || 'campaign' !== $message['author'] || $message['at'] < $customers[ $thread['customer'] ]['opted_out_at'], "$tag campaña tras la baja" );
		}
	}
	check_sim08( 0 === $proj['automations']['contacts_after_opt_out'] && 1 === $proj['automations']['opt_outs'], "$tag contactos tras la baja" );
	check_sim08( $proj['assistant']['spend_cop'] === $proj['assistant']['bot_messages'] * 25 && $proj['reports']['spend_cop']['total'] === $proj['campaigns']['spend_cop'] + $proj['assistant']['spend_cop'], "$tag gasto derivado de los mismos eventos" );

	// Puntos: saldo nunca negativo y coherente con pedidos y devoluciones.
	$running = array();
	foreach ( $data['points'] as $row ) {
		$running[ $row['customer'] ] = ( $running[ $row['customer'] ] ?? 0 ) + $row['points'];
		check_sim08( $running[ $row['customer'] ] >= 0 && $running[ $row['customer'] ] === $row['balance'], "$tag saldo de puntos" );
	}
	foreach ( $data['customers'] as $customer ) {
		check_sim08( ( $running[ $customer['id'] ] ?? 0 ) === $customer['points_balance'], "$tag saldo final de {$customer['id']}" );
	}
	foreach ( $data['orders'] as $order ) {
		$earn = 0;
		foreach ( $data['points'] as $row ) {
			$earn += $row['note'] === 'Compra #' . $order['number'] || $row['note'] === 'Devolución del pedido #' . $order['number'] ? $row['points'] : 0;
		}
		$expect = 'approved' === $order['payment']['status'] ? intdiv( $order['total_cop'], 1000 ) - intdiv( $order['refund']['cop'] ?? 0, 1000 ) : 0;
		check_sim08( $earn === $expect, "$tag puntos del pedido {$order['number']}" );
	}

	// Talleres.
	$ws_net = 0;
	foreach ( $data['workshops'] as $workshop ) {
		$taken = 0;
		$ids   = array();
		foreach ( $workshop['reservations'] as $r ) {
			$taken += in_array( $r['status'], array( 'paid', 'attended', 'no_show' ), true ) ? 1 : 0;
			$ws_net += $r['paid_cop'] - $r['refunded_cop'];
			$ids[]  = $r['customer'];
			check_sim08( 'interested' === $r['status'] ? 0 === $r['paid_cop'] : $workshop['price_cop'] === $r['paid_cop'], "$tag precio del taller" );
			check_sim08( 'cancelled' !== $r['status'] || $r['refunded_cop'] === $r['paid_cop'], "$tag reembolso de plaza cancelada" );
		}
		check_sim08( $taken <= $workshop['capacity'] && count( array_unique( $ids ) ) === count( $ids ), "$tag aforo del taller {$workshop['id']}" );
	}
	$upcoming = array_values( array_filter( $proj['home']['workshops'], static fn( array $w ): bool => 1 === $w['seats_left'] ) );
	check_sim08( 1 === count( $upcoming ) && $ws_net === $proj['reports']['totals']['COP']['workshops_net_cop'], "$tag una última plaza y neto de talleres" );
	$last = array_column( $data['workshops'], null, 'id' )[ $upcoming[0]['id'] ];
	$wanting = array_column( array_filter( $last['reservations'], static fn( array $r ): bool => 'interested' === $r['status'] ), 'customer' );
	check_sim08( $wanting === $same[0], "$tag las dos homónimas disputan la última plaza" );

	// Cohortes: las pequeñas no se publican.
	foreach ( $proj['reports']['cohorts'] as $cohort ) {
		check_sim08( ( $cohort['customers'] < SeedShop::MIN_COHORT ) === ( 'hidden' === $cohort['repeat_rate_pct']['status'] ), "$tag cohorte oculta" );
	}
	check_sim08( array_sum( array_column( $proj['reports']['cohorts'], 'net_cop' ) ) === $gross - $refunds, "$tag cohortes suman el neto" );

	// Compra y devolución de referencia para SIM09.
	$ref = $derived['expected']['purchase_return'];
	$o   = $orders_by_number[ $ref['order'] ];
	check_sim08( 'ref' === $o['story'] && $ref['net_cop'] === $o['total_cop'] - $o['refund']['cop'] && $ref['points_net'] === intdiv( $o['total_cop'], 1000 ) - intdiv( $o['refund']['cop'], 1000 ) && $ref['total_cop'] === $ref['subtotal_cop'] + $ref['shipping_cop'], "$tag compra y devolución esperadas" );
}

$start = new DateTimeImmutable( '2026-12-21T14:00:00Z' );
$zone  = 'America/Bogota';

// 1. Reproducibilidad: misma semilla y reloj dan los mismos bytes; otra semilla u hora, otro contenido.
$t   = microtime( true );
$min = SeedShop::generate( 42, $start, $zone, 'min' );
$ms  = ( microtime( true ) - $t ) * 1000;
check_sim08( $ms < 1000, 'la muestra mínima se genera en menos de un segundo (' . round( $ms ) . ' ms)' );
$t    = microtime( true );
$full = SeedShop::generate( 42, $start, $zone, 'full' );
check_sim08( ( microtime( true ) - $t ) < 5, 'la muestra de exhibición se genera en pocos segundos' );
check_sim08( SeedShop::encode( $min ) === SeedShop::encode( SeedShop::generate( 42, $start, $zone, 'min' ) ), 'min determinista' );
check_sim08( SeedShop::content_hash( $full ) === SeedShop::content_hash( SeedShop::generate( 42, new DateTimeImmutable( '2026-12-21 09:00:00', new DateTimeZone( $zone ) ), $zone, 'full' ) ), 'full determinista, también con la hora expresada en Bogotá' );
check_sim08( SeedShop::content_hash( $min ) !== SeedShop::content_hash( SeedShop::generate( 43, $start, $zone, 'min' ) ), 'otra semilla, otro contenido' );
check_sim08( SeedShop::content_hash( $min ) !== SeedShop::content_hash( SeedShop::generate( 42, $start->modify( '+1 day' ), $zone, 'min' ) ), 'otro reloj, otro contenido' );
foreach ( array( array( -1, 'min' ), array( Run::MAX_SEED + 1, 'min' ), array( 42, 'huge' ) ) as $bad ) {
	try {
		SeedShop::generate( $bad[0], $start, $zone, $bad[1] );
		check_sim08( false, 'entrada inválida aceptada' );
	} catch ( InvalidArgumentException ) {
		check_sim08( true, 'rechazo' );
	}
}
$fixture = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/tests/fixtures/simulation/seed-42.json' ) );
$count   = static fn( array $d ): array => array(
	'customers' => count( $d['customers'] ),
	'products'  => count( $d['products'] ),
	'orders'    => count( $d['orders'] ),
	'threads'   => count( $d['threads'] ),
	'messages'  => array_sum( array_map( static fn( array $t ): int => count( $t['messages'] ), $d['threads'] ) ),
	'campaigns' => count( $d['campaigns'] ),
	'workshops' => count( $d['workshops'] ),
	'points'    => count( $d['points'] ),
);
$dm = SeedShop::derive( $min );
$df = SeedShop::derive( $full );
$built = array(
	'seed'     => 42,
	'start'    => '2026-12-21T14:00:00Z',
	'timezone' => $zone,
	'min'      => array( 'data' => $min, 'projection' => $dm['projection'], 'expected' => $dm['expected'] ),
	'full'     => array( 'content_hash' => SeedShop::content_hash( $full ), 'counts' => $count( $full ), 'totals' => $df['projection']['reports']['totals'], 'expected' => $df['expected'] ),
);
check_sim08( SeedShop::encode( $built ) === $fixture, 'la generación coincide con tests/fixtures/simulation/seed-42.json' );
check_sim08( 1 !== preg_match( '#https?:#i', $fixture ), 'la fixture no contiene direcciones' );

// 2. Coherencia interna de los dos tamaños y de otras semillas.
audit_sim08( $min, 'min', 'min/42' );
audit_sim08( $full, 'full', 'full/42' );
foreach ( array( 0, 7, 99999, Run::MAX_SEED ) as $other ) {
	audit_sim08( SeedShop::generate( $other, $start, $zone, 'min' ), 'min', "min/$other" );
}
audit_sim08( SeedShop::generate( 7, $start, $zone, 'full' ), 'full', 'full/7' );
check_sim08( count( $full['threads'] ) > count( $min['threads'] ) && count( $full['orders'] ) > count( $min['orders'] ), 'full es mayor que min' );
$months = array();
foreach ( $full['orders'] as $order ) {
	$months[ substr( $order['created_at'], 0, 7 ) ] = true;
}
check_sim08( count( $months ) >= 6, 'seis meses de actividad en full' );

// 3. Cargado en el mundo aislado de una ejecución de SIM01.
$real    = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
$store   = World::memory_store();
$factory = World::factory();
$begin   = static fn( int $actor = 7 ): Run => Run::start( $store, $factory, $real, 'bsc.test', $actor, 42, $zone, new DateTimeImmutable( '2026-12-21 09:00:00', new DateTimeZone( $zone ) ) );
$a       = $begin();
$b       = $begin();
$la      = SeedShop::load( $a, 'min' );
$lb      = SeedShop::load( $b, 'min' );
check_sim08( $la['content_hash'] === SeedShop::content_hash( $min ) && SeedShop::encode( $la['data'] ) === SeedShop::encode( $lb['data'] ) && SeedShop::encode( $la['projection'] ) === SeedShop::encode( $lb['projection'] ), 'dos ejecuciones, mismo contenido comercial' );
check_sim08( $la['run_id'] !== $lb['run_id'] && $la['ids'] !== $lb['ids'], 'dos ejecuciones, identificadores de aislamiento distintos' );
$flat_a = array_merge( ...array_values( array_map( 'array_values', $la['ids'] ) ) );
$flat_b = array_merge( ...array_values( array_map( 'array_values', $lb['ids'] ) ) );
check_sim08( array() === array_intersect( $flat_a, $flat_b ) && count( array_unique( $flat_a ) ) === count( $flat_a ), 'ningún identificador opaco se repite entre ejecuciones' );
foreach ( $flat_a as $opaque ) {
	check_sim08( 1 === preg_match( '/^sim-[0-9a-f]{20}$/D', $opaque ), 'identificador opaco' );
}
check_sim08( count( $la['ids']['customer'] ) === 8 && count( $la['ids']['order'] ) === count( $min['orders'] ) && array_keys( $la['ids']['customer'] ) === array_column( $min['customers'], 'id' ), 'referencias cruzadas por clienta y pedido' );
check_sim08( 'system' === $la['event']['role'] && 'seed_load' === $la['event']['kind'] && 1 === $la['event']['version'] && false === $la['event']['replayed'], 'evento de carga' );
$world = $dm['expected']['world'];
check_sim08( $la['world'] === $world && $a->effects()['woo'] === $world['orders'] && $a->effects()['payments'] === $world['charges'] + $world['refunds'], 'el libro y la pasarela falsos reciben la tienda' );
foreach ( array( 'meta', 'mail', 'ai', 'analytics', 'network' ) as $slot ) {
	check_sim08( 0 === $a->effects()[ $slot ] && 0 === $b->effects()[ $slot ], "cero efectos en $slot" );
}
$ref      = $la['expected']['purchase_return'];
$payments = $a->slot( 'payments' );
$charge   = $payments->charge( 'seed-pay-' . $ref['order'], $ref['order'], $ref['total_cop'] );
check_sim08( $payments->net( $charge['id'] ) === $ref['net_cop'] && $a->effects()['payments'] === $world['charges'] + $world['refunds'], 'el neto de la compra devuelta coincide en la pasarela falsa' );
$sum = 0;
foreach ( $min['orders'] as $order ) {
	if ( 'approved' === $order['payment']['status'] ) {
		$sum += $payments->net( $payments->charge( 'seed-pay-' . $order['number'], $order['number'], $order['total_cop'] )['id'] );
	}
}
check_sim08( $sum === $la['projection']['reports']['totals']['COP']['net_cop'], 'el neto de la pasarela suma el neto del informe' );
check_sim08( 'completed' === $a->slot( 'woo' )->find( 1002 )['status'] || null !== $a->slot( 'woo' )->find( 1002 ), 'pedidos en el libro' );
$a->slot( 'woo' )->mark( 1001, 'cancelled' );
check_sim08( 'cancelled' !== $b->slot( 'woo' )->find( 1001 )['status'], 'el mundo de B no ve el cambio de A' );

// 4. Repetir y reanudar no duplica; reiniciar con un acuse pendiente no lo incorpora.
$again = SeedShop::load( $a, 'min' );
check_sim08( true === $again['event']['replayed'] && $a->effects()['woo'] === $world['orders'] && 1 === count( $a->events() ), 'repetir la carga devuelve el evento original' );
$resumed = Run::resume( $store, $factory, $real, $b->id(), 'bsc.test', 7 );
check_sim08( 0 === $resumed->effects()['woo'], 'mundo nuevo tras reanudar' );
$rl = SeedShop::load( $resumed, 'min' );
check_sim08( true === $rl['event']['replayed'] && $resumed->effects()['woo'] === $world['orders'] && 1 === count( $resumed->events() ) && $rl['ids'] === $lb['ids'], 'reanudar rehidrata sin repetir el evento' );

$c   = $begin( 8 );
$lc  = SeedShop::load( $c, 'min' );
$old = $c->callback( 'ack', 'a1' );
$rec = $store->find( $c->id() );
$put = $store->append( $c->id(), $rec['generation'], 1, array( 'event_id' => 'ack-1', 'hash' => hash( 'sha256', 'ack' ), 'role' => 'system', 'kind' => 'ack', 'at' => '2026-12-21T14:00:00Z', 'data' => array() ), null );
check_sim08( 'stored' === $put['status'] && 2 === count( $c->events() ) && true === $c->events()[1]['pending'], 'acuse pendiente en la generación 1' );
$c->restart();
check_sim08( 2 === $c->describe()['generation'] && array() === $c->events() && 0 === $c->effects()['woo'], 'reiniciar descarta eventos y mundo' );
check_sim08( false === $store->settle( $c->id(), 1, 'ack-1', array( 'ok' => true ) ) && false === $c->accept( $old, 'ack', 'a1' ), 'el acuse y el callback viejos ya no se aceptan' );
$lc2 = SeedShop::load( $c, 'min' );
$events = $c->events();
check_sim08( 1 === count( $events ) && 'seed_load' === $events[0]['kind'] && ! str_contains( json_encode( array( $events, $lc2['data'] ), JSON_THROW_ON_ERROR ), 'ack-1' ), 'la nueva generación no incorpora el acuse pendiente' );
check_sim08( $lc2['content_hash'] === $lc['content_hash'] && 2 === $lc2['generation'] && $c->effects()['woo'] === $world['orders'], 'mismo contenido comercial y pedidos sin duplicar tras reiniciar' );
$new_ids = array_merge( ...array_values( array_map( 'array_values', $lc2['ids'] ) ) );
$old_ids = array_merge( ...array_values( array_map( 'array_values', $lc['ids'] ) ) );
check_sim08( array() === array_intersect( $new_ids, $old_ids ), 'reiniciar renueva los identificadores opacos' );
$c->end();

// 5. Cero lecturas de clientes, catálogo, imágenes y pedidos reales: por construcción.
foreach ( array( 'wp_mail', 'wp_remote_get', 'get_option', 'get_posts', 'wc_get_orders', 'wc_get_products', 'get_users' ) as $function ) {
	check_sim08( ! function_exists( $function ), "función disponible: $function" );
}
check_sim08( ! isset( $GLOBALS['wpdb'] ), 'sin wpdb' );
foreach ( array( 'src/Infrastructure/Simulation/SeedShop.php', 'src/Infrastructure/Simulation/ScenarioData.php' ) as $file ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	$code   = '';
	foreach ( token_get_all( $source ) as $token ) {
		if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			$code .= is_array( $token ) ? $token[1] : $token;
		}
	}
	check_sim08( 1 !== preg_match( '/\b(?:wp_\w+|wpdb|WP_\w+|WC_\w+|wc_\w+|get_option|update_option|get_posts|get_users|get_transient|set_transient|do_action|apply_filters|curl_\w+|fsockopen|stream_socket\w*|file_get_contents|file_put_contents|fopen|getenv|putenv|mysqli\w*|PDO|setcookie|session_start|\$_ENV|\$_SERVER|\$_COOKIE|\$_GET|\$_POST|\$_REQUEST)\b/', $code ), "referencia prohibida en $file" );
	check_sim08( 1 !== preg_match( '#https?://#i', $source ), "dirección remota en $file" );
}
$attachments = 0;
foreach ( $full['threads'] as $thread ) {
	foreach ( $thread['messages'] as $message ) {
		$attachments += isset( $message['attachment'] ) ? 1 : 0;
		check_sim08( ! isset( $message['attachment']['url'] ) && ! isset( $message['attachment']['src'] ), 'adjunto sin ruta remota' );
	}
}
check_sim08( $attachments >= 2, 'adjuntos sintéticos presentes' );

echo "SIM08 OK\n";

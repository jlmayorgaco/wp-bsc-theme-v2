<?php
/**
 * BI09: compra única en Pixel, servidor y GA4.
 *
 * Prueba de contrato sobre el circuito real del tema (`inc/analytics/*.php`) con transporte falso: no llama a Meta ni a GA4.
 * Cada escenario parte de un mundo limpio. La suite corre en orden normal, inverso y mezclado, y dos veces seguidas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\RecordReferral;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AnalyticsStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

require __DIR__ . '/meta-purchase-contract.php';

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi09( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI09 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Compara números con tolerancia.
 *
 * @param mixed $a Valor.
 * @param mixed $b Valor.
 */
function num_bi09( mixed $a, mixed $b ): bool {
	return is_numeric( $a ) && is_numeric( $b ) && abs( (float) $a - (float) $b ) < 0.0001;
}

/**
 * Rutas de una carga: las listas se escriben `[]`.
 *
 * @param mixed  $node Nodo.
 * @param string $prefix Ruta.
 * @return list<string>
 */
function paths_bi09( mixed $node, string $prefix = '' ): array {
	if ( ! is_array( $node ) ) {
		return array( $prefix );
	}
	$out = array();
	if ( array_is_list( $node ) ) {
		foreach ( $node as $item ) {
			$out = array_merge( $out, paths_bi09( $item, $prefix . '[]' ) );
		}
		return $out ? $out : array( $prefix . '[]' );
	}
	foreach ( $node as $key => $value ) {
		$out = array_merge( $out, paths_bi09( $value, '' === $prefix ? (string) $key : $prefix . '.' . $key ) );
	}
	return $out;
}

/**
 * La carga solo lleva campos documentados y ningún dato personal centinela.
 *
 * @param array<string,mixed> $fx Fixture.
 * @param string              $kind `meta_server`, `meta_browser` o `ga4_server`.
 * @param mixed               $payload Carga.
 */
function fields_bi09( array $fx, string $kind, mixed $payload ): void {
	$allowed = array_keys( $fx['allowed_paths'][ $kind ] );
	foreach ( array_unique( paths_bi09( $payload ) ) as $path ) {
		if ( ! in_array( $path, $allowed, true ) ) {
			$why = '';
			foreach ( $fx['forbidden_fragments'] as $fragment ) {
				if ( str_contains( strtolower( $path ), $fragment ) ) {
					$why = " (contiene «{$fragment}»)";
				}
			}
			check_bi09( false, "{$kind}: campo no documentado `{$path}`{$why}" );
		}
	}
	$text = (string) json_encode( $payload );
	foreach ( $fx['personal_sentinels'] as $sentinel ) {
		check_bi09( ! str_contains( $text, $sentinel ), "{$kind}: dato personal en la carga: {$sentinel}" );
	}
}

/**
 * Cifras que debe llevar una compra, calculadas del fixture sin pasar por el tema.
 *
 * @param array<string,mixed> $spec Pedido.
 * @return array<string,mixed>
 */
function expect_bi09( array $spec ): array {
	$contents = array();
	$items    = array();
	$lines    = 0;
	foreach ( $spec['items'] as $index => $line ) {
		$contents[] = array(
			'id'       => 'catalog-' . $line['product_id'],
			'quantity' => $line['qty'],
		);
		$items[]    = array(
			'item_id'   => $line['sku'],
			'item_name' => $line['name'],
			'price'     => $line['total'] / $line['qty'],
			'quantity'  => $line['qty'],
			'index'     => $index,
		);
		$lines     += $line['total'];
	}
	return array(
		'content_ids' => array_values( array_unique( array_column( $contents, 'id' ) ) ),
		'contents'    => $contents,
		'lines'       => $lines,
		'items'       => $items,
	);
}

/**
 * Trabajos pendientes de un gancho.
 *
 * @param string $hook Gancho.
 */
function jobs_bi09( string $hook ): int {
	return count( array_filter( $GLOBALS['bi09']['jobs'], static fn( array $job ): bool => $job['hook'] === $hook ) );
}

/** Lo que el navegador haría con las cargas recibidas: una sola vez por sesión del navegador (modelo de `js/analytics.js`).
 *
 * @param array<int,array{meta:array<int,array<string,mixed>>,ga4:array<int,array<string,mixed>>}> $loads Cargas de página.
 * @param bool                                                                                      $same_session Si todas ocurren en una misma sesión.
 * @return array{fbq:array<int,array<string,mixed>>,gtag:array<int,array<string,mixed>>}
 */
function browser_bi09( array $loads, bool $same_session ): array {
	$seen = array();
	$fbq  = array();
	$gtag = array();
	foreach ( $loads as $load ) {
		if ( ! $same_session ) {
			$seen = array();
		}
		foreach ( $load['meta'] as $payload ) {
			$key = 'bsc_meta_purchase_' . $payload['event_id'];
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$fbq[]        = $payload;
			}
		}
		foreach ( $load['ga4'] as $payload ) {
			if ( 'purchase' !== $payload['event'] ) {
				continue;
			}
			$key = (string) $payload['key'];
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$gtag[]       = $payload;
			}
		}
	}
	return array(
		'fbq'  => $fbq,
		'gtag' => $gtag,
	);
}

/** Almacén analítico en memoria para el crédito del chat (copia mínima del de BI05). */
class Bi09Store implements AnalyticsStore {
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	public function put( string $table, array $fact ): void {
		$key = 'order_credit' === $table ? $fact['order_id'] . ':' . $fact['model_version'] : (string) ( $fact['touch_key'] ?? $fact['id'] ?? '' );
		if ( 'order_credit' !== $table && isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$out = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( null !== $episode_id && ( $row['episode_id'] ?? $row['id'] ?? null ) !== $episode_id ) {
				continue;
			}
			if ( null !== $model_version && ( $row['model_version'] ?? null ) !== $model_version ) {
				continue;
			}
			unset( $row['touch_key'], $row['session_key'], $row['receipt_ref'] );
			$out[] = $row;
		}
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}
}

/**
 * Registra el crédito del chat para un pedido pagado en la web. Devuelve el resultado de la asignación.
 *
 * @param int    $order Pedido.
 * @param string $paid_utc Pago, UTC con microsegundos.
 * @return array{outcome:string,rows:int}
 */
function credit_bi09( int $order, string $paid_utc ): array {
	$episode = '11111111-1111-4111-8111-111111111111';
	$store   = new Bi09Store();
	$store->put(
		'episodes',
		array(
			'id'         => $episode,
			'thread_id'  => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
			'channel'    => 'whatsapp',
			'purpose'    => 'purchase',
			'started_at' => gmdate( 'Y-m-d H:i:s', time() - 7200 ) . '.000000',
			'expires_at' => '2099-01-01 00:00:00.000000',
		)
	);
	$touched = new DateTimeImmutable( '@' . ( time() - 3600 ), new DateTimeZone( 'UTC' ) );
	( new RecordReferral( $store ) )->record( $episode, 'whatsapp', '10987654321', 'ad', '120210000000001', null, $touched );
	$reader = new TouchReader( $store );
	$policy = new AttributionPolicy( array( '10987654321' ) );
	$link   = new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) );
	$assign = new AssignOrderCredit( $store, $policy, $link );
	$first  = $assign->assign(
		array(
			array(
				'order_id'   => $order,
				'paid_at'    => $paid_utc,
				'episode_id' => $episode,
			),
		)
	);
	$assign->assign(
		array(
			array(
				'order_id'   => $order,
				'paid_at'    => $paid_utc,
				'episode_id' => $episode,
			),
		)
	);
	return array(
		'outcome' => (string) array_key_first( $first['outcomes'] ),
		'rows'    => count( $store->rows['order_credit'] ?? array() ),
	);
}

/**
 * Pago ya verificado y todos los avisos que el sitio puede repetir.
 *
 * @param WC_Order $order Pedido.
 */
function notices_bi09( WC_Order $order ): void {
	$id = $order->get_id();
	do_action( 'bsc_wompi_payment_verified', $id );
	do_action( 'bsc_wompi_payment_verified', $id );
	do_action( 'woocommerce_payment_complete', $id );
	do_action( 'woocommerce_order_status_changed', $id, 'pending', 'processing' );
}

/**
 * Comprueba que no salió nada hacia ninguna parte.
 *
 * @param string $label Escenario.
 */
function silent_bi09( string $label ): void {
	check_bi09( array() === $GLOBALS['bi09']['http'], "{$label}: no debe salir ninguna petición" );
	check_bi09( array() === $GLOBALS['bi09']['jobs'], "{$label}: no debe quedar nada programado" );
}

/**
 * Los escenarios. Cada uno recibe el fixture y empieza con un mundo limpio.
 *
 * @return array<string,callable>
 */
function scenarios_bi09(): array {
	$both = array(
		'meta'      => true,
		'analytics' => true,
	);
	return array(
		// Pago con dos avisos y recargas de la página: una compra lógica, con la misma clave en navegador y servidor.
		'normal'               => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$spec    = $fx['orders']['web_wompi'];
			$order   = bi09_order( $spec );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, $both );
			check_bi09( is_array( $order->get_meta( BSC_META_PURCHASE_CONSENT ) ) && ! empty( $order->get_meta( BSC_META_PURCHASE_CONSENT )['key'] ), 'normal: el permiso de Meta queda guardado al pagar' );
			check_bi09( is_array( $order->get_meta( BSC_GA4_ORDER_CONTEXT ) ), 'normal: el contexto de GA4 queda guardado al pagar' );
			notices_bi09( $order );
			silent_bi09( 'normal: pedido pendiente' );

			bi09_pay( $order );
			notices_bi09( $order );
			check_bi09( 1 === jobs_bi09( 'bsc_meta_send_wompi_purchase' ), 'normal: dos avisos programan un solo envío a Meta' );
			check_bi09( 1 === jobs_bi09( 'bsc_ga4_deliver_order_event' ), 'normal: dos avisos programan un solo envío a GA4' );

			$private = bi09_thankyou( $order, $shopper, $both );
			check_bi09( array() === $private['meta'] && array() === $private['ga4'], 'normal: una URL con la llave del pedido no entrega la compra al navegador' );
			$first = bi09_return_to_store();
			$reload = bi09_thankyou( $order, $shopper, $both );
			check_bi09( array() === $reload['meta'] && array() === $reload['ga4'], 'normal: la confirmación sigue protegida al recargar' );
			$loads = array( $first, bi09_return_to_store() );
			check_bi09( 1 === jobs_bi09( 'bsc_meta_send_wompi_purchase' ) && 1 === jobs_bi09( 'bsc_ga4_deliver_order_event' ), 'normal: recargar la página no programa otro envío' );
			check_bi09( 1 === count( $loads[0]['meta'] ) && array() === $loads[1]['meta'], 'normal: el pedido emite el evento del Pixel solo en la primera carga' );
			check_bi09( array() === $loads[0]['ga4'] && array() === $loads[1]['ga4'], 'normal: con envío de servidor, el navegador no repite la compra de GA4' );
			check_bi09( array() === bi09_sent( 'meta' ) && array() === bi09_sent( 'ga4' ), 'normal: mostrar la página no envía por servidor' );

			bi09_drain();
			$meta = bi09_meta_events();
			$ga4  = bi09_sent( 'ga4' );
			check_bi09( 1 === count( $meta ), 'normal: Meta recibe una compra por servidor' );
			check_bi09( 1 === count( $ga4 ), 'normal: GA4 recibe una compra por servidor' );
			check_bi09( 'Purchase' === $meta[0]['event_name'], 'normal: el evento de Meta es Purchase' );

			$expect = expect_bi09( $spec );
			$custom = $meta[0]['custom_data'];
			check_bi09( 'COP' === $custom['currency'] && 'product' === $custom['content_type'], 'normal: moneda y tipo de contenido en Meta' );
			check_bi09( num_bi09( $custom['value'], $spec['total'] ), 'normal: el importe de Meta es el total del pedido' );
			check_bi09( $expect['content_ids'] === $custom['content_ids'] && $expect['contents'] === $custom['contents'], 'normal: contenido de Meta' );

			$event  = $ga4[0]['body']['events'][0];
			$params = $event['params'];
			check_bi09( 'purchase' === $event['name'] && 1 === count( $ga4[0]['body']['events'] ), 'normal: GA4 recibe un solo evento purchase' );
			check_bi09( $spec['number'] === $params['transaction_id'] && 'COP' === $params['currency'], 'normal: transacción y moneda de GA4' );
			check_bi09( num_bi09( $params['value'], $expect['lines'] ) && num_bi09( $params['shipping'], $spec['shipping'] ) && num_bi09( $params['tax'], $spec['tax'] ), 'normal: importes de GA4' );
			check_bi09( count( $expect['items'] ) === count( $params['items'] ), 'normal: líneas de GA4' );
			foreach ( $expect['items'] as $i => $line ) {
				$got = $params['items'][ $i ];
				check_bi09( $line['item_id'] === $got['item_id'] && $line['item_name'] === $got['item_name'] && num_bi09( $line['price'], $got['price'] ) && $line['quantity'] === $got['quantity'], 'normal: línea ' . $i . ' de GA4' );
			}
			check_bi09( num_bi09( $custom['value'], $params['value'] + $params['shipping'] + $params['tax'] ), 'normal: el total de Meta es productos más envío más impuestos de GA4' );
			check_bi09( $order->paid->getTimestamp() === $meta[0]['event_time'] && $order->paid->getTimestamp() * 1000000 === $ga4[0]['body']['timestamp_micros'], 'normal: fecha de pago en ambos' );
			check_bi09( 'DENIED' === $ga4[0]['body']['consent']['ad_user_data'] && 'DENIED' === $ga4[0]['body']['consent']['ad_personalization'], 'normal: GA4 recibe la publicidad como denegada' );
			check_bi09( $fx['shopper']['client_id'] === $ga4[0]['body']['client_id'], 'normal: GA4 usa el cliente guardado con el permiso' );

			// Navegador y servidor comparten clave, importe y contenido; una sesión muestra una sola vez.
			$one = browser_bi09( $loads, true );
			check_bi09( 1 === count( $one['fbq'] ) && 0 === count( $one['gtag'] ), 'normal: en una sesión el Pixel dispara una vez' );
			check_bi09( $one['fbq'][0]['event_id'] === $meta[0]['event_id'], 'normal: el navegador usa la misma clave que el servidor' );
			check_bi09( $one['fbq'][0]['pixel'] === $fx['pixel_id'], 'normal: Pixel conectado' );
			check_bi09( $one['fbq'][0]['data']['contents'] === $custom['contents'] && $one['fbq'][0]['data']['content_ids'] === $custom['content_ids'] && num_bi09( $one['fbq'][0]['data']['value'], $custom['value'] ) && $one['fbq'][0]['data']['currency'] === $custom['currency'], 'normal: mismo importe y contenido en navegador y servidor' );
			$again = browser_bi09( $loads, false );
			check_bi09( 1 === count( $again['fbq'] ) && $again['fbq'][0]['event_id'] === $meta[0]['event_id'], 'normal: cambiar de sesión no duplica la compra y se conserva la clave de CAPI' );

			// Campos que salen: solo los documentados y ningún dato personal.
			fields_bi09( $fx, 'meta_server', $meta[0] );
			fields_bi09( $fx, 'meta_browser', $one['fbq'][0] );
			fields_bi09( $fx, 'ga4_server', $ga4[0]['body'] );
			$after = $order->get_meta( BSC_META_PURCHASE_CONSENT );
			check_bi09( array( 'key' ) === array_keys( $after ), 'normal: tras el envío el pedido conserva solo la clave del permiso' );

			// Cobros: el libro de BI04 recibe el mismo importe en unidad menor. Un reembolso no es otra compra.
			$paid_utc = gmdate( 'Y-m-d H:i:s', $order->paid->getTimestamp() ) . '.000000';
			$payment  = MoneyMovement::make( 'payment', 'wompi', $order->transaction, $order->get_id(), (int) round( $custom['value'] * 100 ), 'COP', $paid_utc, $paid_utc );
			$refund   = MoneyMovement::make( 'refund', 'wompi', 'r1', $order->get_id(), 3000000, 'COP', $paid_utc, $paid_utc );
			$totals   = MoneyMovement::totals( array( $payment, $refund ) );
			check_bi09( 9200000 === $totals['COP']['payments'] && 3000000 === $totals['COP']['refunds'] && 6200000 === $totals['COP']['net'], 'normal: el cobro del libro coincide con el importe enviado y la devolución va aparte' );

			// Repetir avisos y cola después de entregar no envía nada más.
			notices_bi09( $order );
			bi09_thankyou( $order, $shopper, $both );
			bi09_drain();
			check_bi09( 1 === count( bi09_meta_events() ) && 1 === count( bi09_sent( 'ga4' ) ), 'normal: repetir avisos después de entregar no envía otra compra' );
			$late = bi09_thankyou( $order, $shopper, $both );
			check_bi09( array() === $late['ga4'], 'normal: GA4 no ofrece la compra otra vez al navegador tras la entrega' );
			check_bi09( array() === $GLOBALS['bi09']['blocked'], 'normal: ningún envío fue bloqueado por el permiso' );
		},
		// La clienta retira el permiso antes de que corra la cola.
		'retired'              => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$order   = bi09_order( $fx['orders']['web_wompi'] );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, $both );
			bi09_pay( $order );
			notices_bi09( $order );
			check_bi09( 1 === jobs_bi09( 'bsc_meta_send_wompi_purchase' ) && 1 === jobs_bi09( 'bsc_ga4_deliver_order_event' ), 'baja: hay envíos programados' );
			bi09_revoke( $shopper );
			bi09_drain();
			check_bi09( array() === $GLOBALS['bi09']['http'], 'baja: retirar el permiso antes de ejecutar bloquea los dos envíos' );
			$page = bi09_thankyou( $order, $shopper, array() );
			check_bi09( array() === $page['meta'] && array() === $page['ga4'], 'baja: la página no ofrece compras al navegador' );
		},
		// Pasarela equivocada, transacción que no coincide, sin constancia.
		'gateway'              => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$shopper = $fx['shopper'];
			$cod     = bi09_order( $fx['orders']['web_other_gateway'] );
			bi09_checkout( $cod, $shopper, $both );
			check_bi09( '' === $cod->get_meta( BSC_META_PURCHASE_CONSENT ), 'pasarela: otra pasarela no guarda permiso de Meta' );
			bi09_pay( $cod, true, false );
			notices_bi09( $cod );
			bi09_drain();
			silent_bi09( 'pasarela: contra entrega sin constancia' );
			check_bi09( array() === bi09_thankyou( $cod, $shopper, $both )['meta'], 'pasarela: la página no ofrece Purchase de otra pasarela' );

			bi09_reset( $fx );
			$cod = bi09_order( $fx['orders']['web_other_gateway'] );
			bi09_checkout( $cod, $shopper, $both );
			bi09_pay( $cod, true, true );
			notices_bi09( $cod );
			bi09_drain();
			check_bi09( 0 === count( bi09_sent( 'meta' ) ), 'pasarela: Meta solo recibe compras de Wompi' );
			check_bi09( 1 === count( bi09_sent( 'ga4' ) ), 'pasarela: un cobro contra entrega con constancia llega una vez a GA4' );
			bi09_drain();
			check_bi09( 1 === count( bi09_sent( 'ga4' ) ), 'pasarela: repetir la cola no envía otra vez' );

			// Aunque un permiso de Meta llegara a un pedido de otra pasarela (dato heredado o escrito a mano), no sale Purchase.
			bi09_reset( $fx );
			$stray = bi09_order( $fx['orders']['web_other_gateway'] );
			bi09_pay( $stray, true, true );
			$stray->update_meta_data( BSC_META_PURCHASE_CONSENT, array( 'key' => 'bsc_meta_consent_stray' ) );
			set_transient( 'bsc_meta_consent_stray', 'granted', 60 );
			notices_bi09( $stray );
			bi09_drain();
			check_bi09( 0 === count( bi09_sent( 'meta' ) ), 'pasarela: un permiso suelto en otra pasarela no produce Purchase' );

			bi09_reset( $fx );
			$wompi = bi09_order( $fx['orders']['web_wompi'] );
			bi09_checkout( $wompi, $shopper, $both );
			bi09_pay( $wompi, false, true );
			notices_bi09( $wompi );
			bi09_drain();
			silent_bi09( 'pasarela: transacción que no coincide con la aprobada' );
			$page = bi09_thankyou( $wompi, $shopper, $both );
			check_bi09( array() === $page['meta'] && array() === $page['ga4'], 'pasarela: la página no ofrece una compra sin transacción verificada' );
		},
		// Pedido sin pago verificado.
		'pending'              => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$order   = bi09_order( $fx['orders']['web_wompi'] );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, $both );
			notices_bi09( $order );
			$page = bi09_thankyou( $order, $shopper, $both );
			bi09_drain();
			silent_bi09( 'pendiente: pedido sin pago' );
			check_bi09( array() === $page['meta'] && array() === $page['ga4'], 'pendiente: la página no ofrece compras' );
			$order->state = 'on-hold';
			notices_bi09( $order );
			bi09_drain();
			silent_bi09( 'pendiente: en espera sin fecha de pago' );
		},
		// Compras con origen en el chat: el chat no emite otra compra.
		'chat'                 => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$shopper = $fx['shopper'];
			// Una asesora crea y cobra un pedido sin que la clienta pase por la tienda: no hay permiso ni compra.
			$staff = bi09_order( $fx['orders']['chat_created'] );
			bi09_pay( $staff );
			notices_bi09( $staff );
			bi09_drain();
			silent_bi09( 'chat: pedido creado por la asesora' );

			// Un pedido de la web que viene de un anuncio de WhatsApp: el crédito del chat no mueve el transporte.
			bi09_reset( $fx );
			$spec  = $fx['orders']['web_wompi'];
			$order = bi09_order( $spec );
			bi09_checkout( $order, $shopper, $both );
			bi09_pay( $order );
			notices_bi09( $order );
			bi09_drain();
			$before = count( $GLOBALS['bi09']['http'] );
			$paid   = gmdate( 'Y-m-d H:i:s', $order->paid->getTimestamp() ) . '.000000';
			$credit = credit_bi09( $order->get_id(), $paid );
			check_bi09( 'credited' === $credit['outcome'] && 1 === $credit['rows'], 'chat: el crédito del chat se asigna una sola vez' );
			bi09_drain();
			check_bi09( 2 === $before && $before === count( $GLOBALS['bi09']['http'] ), 'chat: contabilizar el crédito no envía ninguna compra' );
			check_bi09( 1 === count( bi09_meta_events() ) && 1 === count( bi09_sent( 'ga4' ) ), 'chat: una compra con crédito de chat sale una vez por plataforma' );
		},
		// Pedido del chat pagado en la página de pago de un pedido existente.
		'chat-link'            => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$shopper = $fx['shopper'];
			$spec    = $fx['orders']['chat_created'];
			$order   = bi09_order( $spec );
			bi09_cookies( $shopper, $both );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			do_action( 'woocommerce_receipt_wompi', $order->get_id() );
			bi09_pay( $order );
			notices_bi09( $order );
			bi09_drain();
			check_bi09( 1 === count( bi09_meta_events() ), 'enlace del chat: el pedido pagado en la página de pago llega una vez a Meta' );
			$paid = gmdate( 'Y-m-d H:i:s', $order->paid->getTimestamp() ) . '.000000';
			credit_bi09( $order->get_id(), $paid );
			notices_bi09( $order );
			bi09_drain();
			check_bi09( 1 === count( bi09_meta_events() ), 'enlace del chat: el crédito y los avisos repetidos no envían otra compra' );
			// Hallazgo fijado: GA4 solo cuenta pedidos nacidos en el pago de la web (`checkout` o `store-api`).
			check_bi09( 0 === count( bi09_sent( 'ga4' ) ), 'enlace del chat: GA4 no cuenta pedidos creados por el chat (comportamiento actual, ver evidencia)' );
		},
		// Reconstrucción histórica: ningún pago antiguo se reenvía.
		'historic'             => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$shopper = $fx['shopper'];
			$old     = bi09_order( $fx['orders']['old_paid'] );
			bi09_checkout( $old, $shopper, $both );
			bi09_pay( $old );
			notices_bi09( $old );
			$page = bi09_thankyou( $old, $shopper, $both );
			bi09_drain();
			silent_bi09( 'histórico: pago de hace cinco días' );
			check_bi09( array() === $page['meta'] && array() === $page['ga4'], 'histórico: la página no ofrece una compra antigua' );

			// Ventanas actuales: Meta 48 horas, GA4 72 horas. A las 60 horas solo GA4 puede entregar por primera vez.
			bi09_reset( $fx );
			$mid = bi09_order( $fx['orders']['mid_paid'] );
			bi09_checkout( $mid, $shopper, $both );
			bi09_pay( $mid );
			notices_bi09( $mid );
			bi09_drain();
			check_bi09( 0 === count( bi09_sent( 'meta' ) ), 'histórico: Meta no recibe un pago de hace 60 horas' );
			check_bi09( 1 === count( bi09_sent( 'ga4' ) ), 'histórico: GA4 recibe una vez un pago de hace 60 horas (ventana de 72 horas)' );
			notices_bi09( $mid );
			bi09_drain();
			check_bi09( 1 === count( bi09_sent( 'ga4' ) ), 'histórico: repetir el aviso no reenvía' );
		},
		// Fallos del proveedor: reintento con la misma clave y una sola compra aceptada.
		'retries'              => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$order   = bi09_order( $fx['orders']['web_wompi'] );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, $both );
			bi09_pay( $order );
			$GLOBALS['bi09']['status']['meta'] = array( 500, 200 );
			$GLOBALS['bi09']['status']['ga4']  = array( 503, 204 );
			notices_bi09( $order );
			bi09_drain();
			$meta = bi09_meta_events();
			$ga4  = bi09_sent( 'ga4' );
			check_bi09( 2 === count( $meta ) && $meta[0]['event_id'] === $meta[1]['event_id'], 'reintentos: Meta reintenta con la misma clave' );
			check_bi09( 2 === count( $ga4 ) && $ga4[0]['body'] === $ga4[1]['body'], 'reintentos: GA4 reintenta con el mismo cuerpo' );
			check_bi09( true === $order->get_meta( BSC_META_PURCHASE_SENT ) && 'accepted' === $order->get_meta( BSC_GA4_DELIVERED ), 'reintentos: solo la respuesta correcta marca la entrega' );
			notices_bi09( $order );
			bi09_drain();
			check_bi09( 2 === count( bi09_meta_events() ) && 2 === count( bi09_sent( 'ga4' ) ), 'reintentos: tras aceptar no se envía más' );
		},
		// Entorno de pruebas de Wompi: nunca produce conversiones.
		'sandbox'              => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			$GLOBALS['bi09']['env'] = 'test';
			$order                  = bi09_order( $fx['orders']['web_wompi'] );
			$shopper                = $fx['shopper'];
			bi09_checkout( $order, $shopper, $both );
			bi09_pay( $order );
			notices_bi09( $order );
			bi09_drain();
			silent_bi09( 'pruebas: entorno de Wompi de pruebas' );
		},
		// Sin permiso desde el pago.
		'no-consent'           => static function ( array $fx ): void {
			bi09_reset( $fx );
			$order   = bi09_order( $fx['orders']['web_wompi'] );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, array() );
			bi09_pay( $order );
			notices_bi09( $order );
			$page = bi09_thankyou( $order, $shopper, array() );
			bi09_drain();
			silent_bi09( 'sin permiso: pago sin consentimiento' );
			check_bi09( array() === $page['meta'] && array() === $page['ga4'], 'sin permiso: la página no ofrece compras' );
		},
		// Sin credencial de servidor de GA4: el navegador entrega una sola compra por sesión y nadie más.
		'ga4-browser-fallback' => static function ( array $fx ) use ( $both ): void {
			bi09_reset( $fx );
			putenv( 'BSC_GA4_API_SECRET' );
			$spec    = $fx['orders']['web_wompi'];
			$order   = bi09_order( $spec );
			$shopper = $fx['shopper'];
			bi09_checkout( $order, $shopper, array( 'analytics' => true ) );
			bi09_pay( $order );
			notices_bi09( $order );
			$loads = array( bi09_thankyou( $order, $shopper, array( 'analytics' => true ) ), bi09_thankyou( $order, $shopper, array( 'analytics' => true ) ) );
			bi09_drain();
			check_bi09( 0 === count( bi09_sent( 'ga4' ) ), 'GA4 en navegador: sin credencial no hay envío por servidor' );
			check_bi09( 1 === count( $loads[0]['ga4'] ) && 'purchase' === $loads[0]['ga4'][0]['event'], 'GA4 en navegador: la página lleva una compra' );
			$one = browser_bi09( $loads, true );
			check_bi09( 1 === count( $one['gtag'] ), 'GA4 en navegador: una sesión dispara una sola compra' );
			$ecommerce = $one['gtag'][0]['ecommerce'];
			check_bi09( $spec['number'] === $ecommerce['transaction_id'] && 'COP' === $ecommerce['currency'] && num_bi09( $ecommerce['value'], expect_bi09( $spec )['lines'] ), 'GA4 en navegador: transacción, moneda e importe' );
			check_bi09( '' !== $loads[0]['ga4'][0]['key'] && $loads[0]['ga4'][0]['key'] === $loads[1]['ga4'][0]['key'], 'GA4 en navegador: la clave de deduplicación no cambia entre cargas' );
			check_bi09( 0 === count( bi09_sent( 'meta' ) ), 'GA4 en navegador: sin permiso de Meta no sale nada a Meta' );
		},
	);
}

/**
 * Ejecuta todos los escenarios en un orden dado.
 *
 * @param array<string,mixed> $fx Fixture.
 * @param list<string>        $order Nombres.
 */
function run_bi09( array $fx, array $order ): void {
	$all = scenarios_bi09();
	foreach ( $order as $name ) {
		$all[ $name ]( $fx );
		$other = array_filter( $GLOBALS['bi09']['http'], static fn( array $call ): bool => 'other' === $call['kind'] );
		check_bi09( array() === $other, "{$name}: el circuito solo habla con Meta y GA4" );
	}
}

$raw = file_get_contents( __DIR__ . '/../fixtures/analytics/conversions.json' );
$fx  = is_string( $raw ) ? json_decode( $raw, true ) : null;
check_bi09( is_array( $fx ) && 1 === ( $fx['version'] ?? 0 ), 'el fixture se lee' );
$names = array_keys( scenarios_bi09() );
mt_srand( 9 );
$shuffled = $names;
usort( $shuffled, static fn(): int => mt_rand( -1, 1 ) );
run_bi09( $fx, $names );
run_bi09( $fx, array_reverse( $names ) );
run_bi09( $fx, $shuffled );
run_bi09( $fx, $names );

// Sin residuos: el mundo siguiente nace vacío y la red falsa no vio otros destinos.
bi09_reset( $fx );
check_bi09( array() === $GLOBALS['bi09']['http'] && array() === $GLOBALS['bi09']['jobs'] && array() === $GLOBALS['bi09']['orders'] && array() === $GLOBALS['bi09']['transients'], 'sin residuos tras la suite' );
echo "BI09 OK\n";

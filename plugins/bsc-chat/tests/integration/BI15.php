<?php
/**
 * BI15: ensayo de Pixel, CAPI, GA4 e inversión contra un capturador local.
 *
 * Las compras pasan por el circuito real del tema (mundo falso de BI09) y lo que saldría se entrega a `TestEvents`. La
 * inversión usa el lector, el CSV, el importador y el informe reales con almacén en memoria. Sin red ni datos reales.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\EmptyAdPeriod;
use BSC\Chat\Application\Analytics\ImportAdSpend;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\SyncCampaigns;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Infrastructure\Analytics\AdsCsv;
use BSC\Chat\Infrastructure\Analytics\MetaInsightsReader;
use BSC\Chat\Infrastructure\Analytics\TestEvents;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AdSpendStore;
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
function check_bi15( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI15 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Si la operación lanza la excepción indicada.
 *
 * @param string   $class Clase esperada.
 * @param callable $run Operación.
 */
function raises_bi15( string $class, callable $run ): bool {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error instanceof $class;
	}
	return false;
}

/** Gasto y hechos en memoria: reemplaza por cuenta, anuncio y día, como el almacén real. */
final class Bi15Store implements AdSpendStore, AnalyticsStore {
	private const TIME = array(
		'episodes'     => 'started_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);

	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	public function replace( array $rows, string $synced_at, callable $validate ): void {
		$validate( array_values( $this->rows['ad_day'] ?? array() ) );
		foreach ( $rows as $row ) {
			$this->put( 'ad_day', $row + array( 'synced_at' => $synced_at ) );
		}
	}

	public function put( string $table, array $fact ): void {
		$key = match ( $table ) {
			'ad_day'       => $fact['account_id'] . '|' . $fact['ad_id'] . '|' . $fact['local_day'],
			'order_credit' => $fact['order_id'] . '|' . $fact['model_version'],
			'movements'    => $fact['evidence_key'],
			'touches'      => $fact['touch_key'],
			default        => $fact['id'],
		};
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$time = self::TIME[ $table ];
		$out  = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ $time ] >= $from && $row[ $time ] < $until
				&& ( null === $episode_id || ( $row['episode_id'] ?? $row['id'] ?? null ) === $episode_id )
				&& ( null === $model_version || $row['model_version'] === $model_version ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	public function purge( string $now ): void {}
}

/** Entrega al capturador las peticiones que el circuito dejó en el transporte falso. */
function capture_bi15( TestEvents $events, int &$done ): void {
	foreach ( array_slice( $GLOBALS['bi09']['http'], $done ) as $call ) {
		$events->server( $call['url'], (string) json_encode( $call['body'] ) );
		++$done;
	}
}

/**
 * Entrega al capturador lo que la página ofreció al navegador.
 *
 * @param TestEvents          $events Capturador.
 * @param array<string,mixed> $page Resultado de la página.
 */
function page_bi15( TestEvents $events, array $page ): void {
	foreach ( array( TestEvents::META, TestEvents::GA4 ) as $destination ) {
		foreach ( $page[ $destination ] as $payload ) {
			$events->browser( $destination, $payload );
		}
	}
}

/** Los avisos que un webhook redespachado puede repetir. */
function webhook_bi15( int $order_id ): void {
	do_action( 'bsc_wompi_payment_verified', $order_id );
	do_action( 'woocommerce_payment_complete', $order_id );
	do_action( 'woocommerce_order_status_changed', $order_id, 'pending', 'processing' );
}

$fx = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/analytics/conversions.json' ), true );
check_bi15( is_array( $fx ), 'el fixture se lee' );
$consent = array(
	'meta'      => true,
	'analytics' => true,
);

// 1. Fallo del proveedor, reintento, recargas, webhook repetido e interrupción: una compra por destino.
bi09_reset( $fx );
$events = new TestEvents();
$done   = 0;
$order  = bi09_order( $fx['orders']['web_wompi'] );
$buyer  = $fx['shopper'];
bi09_checkout( $order, $buyer, $consent );
bi09_pay( $order );
$GLOBALS['bi09']['status']['meta'] = array( 500, 200 );
$GLOBALS['bi09']['status']['ga4']  = array( 503, 204 );
webhook_bi15( $order->get_id() );
webhook_bi15( $order->get_id() );
bi09_thankyou( $order, $buyer, $consent );
page_bi15( $events, bi09_return_to_store() );
page_bi15( $events, bi09_thankyou( $order, $buyer, $consent ) );
page_bi15( $events, bi09_return_to_store() );
bi09_drain();
capture_bi15( $events, $done );
$summary = $events->summary();
check_bi15( 3 === $summary['meta']['deliveries'] && 2 === $summary['ga4']['deliveries'], 'hubo un intento fallido, su reintento y el Pixel: ' . json_encode( $summary ) );
check_bi15( 1 === $summary['meta']['conversions'] && 1 === $summary['ga4']['conversions'], 'una conversión por destino' );

// El proceso muere antes de guardar la marca de entrega y el webhook se redespacha: misma identidad.
$order->delete_meta_data( BSC_META_PURCHASE_SENT );
$order->delete_meta_data( BSC_GA4_DELIVERED );
$order->delete_meta_data( '_meta_event_id' );
webhook_bi15( $order->get_id() );
bi09_drain();
capture_bi15( $events, $done );
$summary = $events->summary();
check_bi15( 4 === $summary['meta']['deliveries'] && 3 === $summary['ga4']['deliveries'], 'la interrupción vuelve a enviar: ' . json_encode( $summary ) );
check_bi15( 1 === $summary['meta']['conversions'] && 1 === $summary['ga4']['conversions'], 'event_id y transaction_id estables tras la interrupción' );
check_bi15( array() === $events->findings(), 'sin contacto ni llave de pedido: ' . json_encode( $events->findings() ) );
$sent = (string) json_encode( $GLOBALS['bi09']['http'] );
foreach ( $fx['personal_sentinels'] as $sentinel ) {
	// Con límites de dígito: el teléfono centinela no debe confundirse con un tramo de una marca de tiempo.
	check_bi15( 1 !== preg_match( '/(?<!\d)' . preg_quote( $sentinel, '/' ) . '(?!\d)/', $sent ), 'dato personal centinela en la salida' );
}

// 2. Sin permiso, o retirado antes de la cola, no se emite nada.
foreach ( array( 'sin permiso' => array(), 'retirado' => $consent ) as $label => $granted ) {
	bi09_reset( $fx );
	$events = new TestEvents();
	$done   = 0;
	$order  = bi09_order( $fx['orders']['web_wompi'] );
	bi09_checkout( $order, $buyer, $granted );
	bi09_pay( $order );
	webhook_bi15( $order->get_id() );
	if ( 'retirado' === $label ) {
		bi09_revoke( $buyer );
	} else {
		page_bi15( $events, bi09_thankyou( $order, $buyer, $granted ) );
		page_bi15( $events, bi09_return_to_store() );
	}
	bi09_drain();
	capture_bi15( $events, $done );
	$empty = array(
		'deliveries'  => 0,
		'conversions' => 0,
	);
	check_bi15( array( 'meta' => $empty, 'ga4' => $empty ) === $events->summary(), "{$label}: no se emite" );
}

// 3. El capturador sí detecta lo que debe rechazar.
$probe = new TestEvents();
$url   = 'https://graph.facebook.com/v23.0/1/events';
$probe->server(
	$url,
	(string) json_encode(
		array(
			'data' => array(
				array(
					'event_name'       => 'Purchase',
					'event_id'         => 'a',
					'event_source_url' => 'https://shop.example/pagar/?key=wc_order_x',
					'user_data'        => array( 'ph' => 'huella' ),
					'custom_data'      => array( 'extra' => 'nadie@example.invalid' ),
				),
				array(
					'event_name' => 'Purchase',
					'event_id'   => 'b',
				),
			),
		)
	)
);
check_bi15( 2 === $probe->summary()['meta']['conversions'], 'dos identidades son dos conversiones' );
check_bi15( array( 'meta.data.0.event_source_url', 'meta.data.0.user_data.ph', 'meta.data.0.custom_data.extra' ) === $probe->findings(), 'señala la ruta y no el valor: ' . json_encode( $probe->findings() ) );
$probe->server( 'https://www.google-analytics.com/mp/collect?api_secret=x', '{"events":[{"name":"refund","params":{"transaction_id":"1"}}]}' );
check_bi15( 0 === $probe->summary()['ga4']['conversions'], 'una devolución no es una conversión' );
check_bi15( raises_bi15( InvalidArgumentException::class, static fn() => $probe->server( 'https://otro.invalid/events', '{"data":[{}]}' ) ), 'destino desconocido rechazado' );
check_bi15( raises_bi15( InvalidArgumentException::class, static fn() => $probe->server( 'https://www.google-analytics.com/mp/collect', '{"events":[{"name":"purchase","params":{}}]}' ) ), 'compra sin transaction_id rechazada' );
check_bi15( 1 === $probe->summary()['ga4']['deliveries'], 'lo rechazado no se cuenta' );

// 4. Inversión: API y CSV repetidos cuentan una vez; moneda y zona se validan.
$store = new Bi15Store();
$spend = static fn( string $day ): array => array(
	'account_id'  => '123',
	'ad_id'       => '111',
	'adset_id'    => 'set1',
	'campaign_id' => 'camp1',
	'date_start'  => $day,
	'date_stop'   => $day,
	'impressions' => '100',
	'clicks'      => '4',
	'spend'       => '100.00',
);
$api   = static fn( string $url, array $params, string $token ): array => array(
	'status' => 200,
	'body'   => (string) json_encode( array( 'data' => array( $spend( '2026-12-16' ) ) ) ),
);
( new ImportAdSpend( new MetaInsightsReader( '123', 'v23.0', 'synthetic', 'America/Bogota', 'COP', $api ), $store ) )->import( '{"since":"2026-12-16","until":"2026-12-16"}', '2026-12-17 00:00:00.000000' );
$header = "account_id,ad_id,local_day,timezone_name,currency,adset_id,campaign_id,impressions,clicks,spend_minor\n";
$csv    = new ImportAdSpend( new AdsCsv(), $store );
$line   = '123,111,2026-12-16,America/Bogota,COP,set1,camp1,100,4,10000';
$csv->import( $header . $line, '2026-12-18 00:00:00.000000' );
$csv->import( $header . $line, '2026-12-18 00:00:00.000000' );
check_bi15( 1 === count( $store->rows['ad_day'] ) && 10000 === array_sum( array_column( $store->rows['ad_day'], 'spend_minor' ) ), 'el gasto repetido no duplica el denominador' );
$before = $store->rows['ad_day'];
foreach ( array( str_replace( 'COP', 'USD', $line ), str_replace( 'America/Bogota', 'UTC', $line ) ) as $changed ) {
	check_bi15( raises_bi15( InvalidArgumentException::class, static fn() => $csv->import( $header . $changed, '2026-12-19 00:00:00.000000' ) ) && $before === $store->rows['ad_day'], 'otra moneda o zona se rechaza sin cambios' );
}

// Dos pedidos con anuncio: uno con inversión y otro sin ella.
$orders = array();
foreach ( array( 1 => '111', 2 => '222' ) as $id => $ad ) {
	$episode = sprintf( '%08x-0000-4000-8000-%012x', $id, $id );
	$paid    = '2026-12-17 12:00:00.000000';
	$store->put(
		'episodes',
		array(
			'id'         => $episode,
			'channel'    => 'whatsapp',
			'purpose'    => 'purchase',
			'started_at' => '2026-12-16 08:00:00.000000',
		)
	);
	$store->put(
		'touches',
		array(
			'touch_key'   => hash( 'sha256', (string) $id ),
			'episode_id'  => $episode,
			'evidence'    => 'referral',
			'account_id'  => '123',
			'ad_id'       => $ad,
			'occurred_at' => '2026-12-16 09:00:00.000000',
			'expires_at'  => '2027-06-01 00:00:00.000000',
		)
	);
	$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "P{$id}", $id, 30000, 'COP', $paid, $paid ) );
	$orders[] = array(
		'order_id'   => $id,
		'paid_at'    => $paid,
		'episode_id' => $episode,
	);
}
$reader = new TouchReader( $store );
$policy = new AttributionPolicy( array( '123' ) );
$assign = new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
$assign->assign( $orders );
$report = $assign->report( '2026-12-15', '2026-12-18', '2026-12-28 00:00:00.000000' );
$ads    = array_column( $report['ads'], null, 'ad_id' );
check_bi15( 10000 === $ads['111']['spend_minor'] && 3000 === $ads['111']['roas_milli'], 'ROAS con el denominador una sola vez' );
check_bi15( null === $ads['222']['spend_minor'] && null === $ads['222']['roas_milli'] && 'no_data' === $ads['222']['roas_reason'], 'sin inversión es sin dato, nunca infinito' );
unset( $store->rows['ad_day'] );
$report = $assign->report( '2026-12-15', '2026-12-18', '2026-12-28 00:00:00.000000' );
check_bi15( null === $report['totals']['COP']['roas_milli'] && 2 === $report['totals']['COP']['ads_without_spend'], 'sin ninguna inversión tampoco hay ROAS total' );

// 5. Pausa larga de anuncios: los tramos viejos vacíos avanzan; un fallo o un tramo reciente vacío no.
$store  = new Bi15Store();
$status = 200;
$active = '2026-09-01';
$get    = static function ( string $url, array $params, string $token ) use ( &$status, &$active, $spend ): array {
	$since = json_decode( $params['time_range'], true )['since'];
	return array(
		'status' => $status,
		'body'   => (string) json_encode( array( 'data' => $since >= $active ? array( $spend( $since ) ) : array() ) ),
	);
};
$last = null;
$sync = new SyncCampaigns(
	new ImportAdSpend( new MetaInsightsReader( '123', 'v23.0', 'synthetic', 'America/Bogota', 'COP', $get ), $store ),
	static function () use ( &$last ): ?string {
		return $last;
	},
	static function ( string $day ) use ( &$last ): void {
		$last = $day;
	},
	'America/Bogota'
);
$now    = new DateTimeImmutable( '2026-12-01T12:00:00Z' );
$status = 500;
check_bi15( raises_bi15( RuntimeException::class, static fn() => $sync->sync( '2026-01-01', $now ) ) && null === $last, 'un fallo del proveedor no avanza' );
$status = 200;
check_bi15( 0 === $sync->sync( '2026-01-01', $now ) && '2026-03-31' === $last, 'un tramo viejo sin anuncios avanza' );
check_bi15( 0 === $sync->sync( '2026-01-01', $now ) && 0 === $sync->sync( '2026-01-01', $now ) && '2026-09-13' === $last, 'la pausa larga no atasca la cuenta' );
check_bi15( 1 === $sync->sync( '2026-01-01', $now ) && '2026-11-30' === $last, 'al volver los anuncios se importan' );
$active = '2027-01-01';
$later  = new DateTimeImmutable( '2026-12-02T12:00:00Z' );
check_bi15( raises_bi15( EmptyAdPeriod::class, static fn() => $sync->sync( '2026-01-01', $later ) ) && '2026-11-30' === $last, 'un tramo reciente vacío sigue siendo visible' );
$active = '2026-09-01';
check_bi15( 1 === $sync->sync( '2026-01-01', $later ) && '2026-12-01' === $last, 'el reintento completa' );

echo "BI15 OK\n";

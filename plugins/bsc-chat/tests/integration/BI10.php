<?php
/**
 * BI10: consultas de reportes y exportación agregada.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\RebuildWindow;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\ReportsController;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AnalyticsStore;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

// Los descriptores de `routes/` terminan con `exit` sin ABSPATH: sin esta línea la suite saldría en verde sin probar nada.
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );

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

// Espías de efectos externos: ningún reporte ni reproceso debe llamar a nada de esto.
$GLOBALS['bi10_effects'] = array();
foreach ( array( 'do_action', 'wp_remote_post', 'wp_remote_request', 'wp_remote_get', 'wp_mail', 'wp_schedule_single_event', 'wp_schedule_event' ) as $name ) {
	if ( ! function_exists( $name ) ) {
		eval( "function {$name}( ...\$args ) { \$GLOBALS['bi10_effects'][] = '{$name}'; return null; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	/** Referencia opaca de error. */
	function wp_generate_uuid4(): string {
		$b = bin2hex( random_bytes( 16 ) );
		return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	/** Doble mínimo de WP_Error. */
	final class WP_Error {
		/**
		 * Crea el error.
		 *
		 * @param string              $code Código.
		 * @param string              $message Mensaje.
		 * @param array<string,mixed> $data Datos.
		 */
		public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi10( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI10 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Estado HTTP que produciría una operación que debe fallar. Cero si no falló.
 *
 * @param callable $run Operación.
 */
function status_bi10( callable $run ): int {
	try {
		$run();
	} catch ( Throwable $error ) {
		$response = Errors::response( $error );
		return (int) $response->data['status'];
	}
	return 0;
}

/** Almacén en memoria con la semántica del real: ventanas por columna de tiempo, hechos inmutables y reemplazos. */
class Bi10Store implements AnalyticsStore {
	private const TIME = array(
		'episodes'     => 'started_at',
		'signals'      => 'occurred_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);
	private const KEYS = array(
		'episodes'     => array( 'id' ),
		'signals'      => array( 'event_key' ),
		'touches'      => array( 'touch_key' ),
		'order_credit' => array( 'order_id', 'model_version' ),
		'movements'    => array( 'evidence_key' ),
		'ad_day'       => array( 'account_id', 'ad_id', 'local_day' ),
	);
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	public function put( string $table, array $fact ): void {
		$key = implode( '|', array_map( static fn( string $f ) => (string) $fact[ $f ], self::KEYS[ $table ] ) );
		if ( ! in_array( $table, array( 'order_credit', 'ad_day', 'episodes' ), true ) && isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		if ( $from >= $until || ( 'order_credit' === $table ) !== ( null !== $model_version ) ) {
			throw new InvalidArgumentException( 'Invalid analytics filters.' );
		}
		$time = self::TIME[ $table ];
		$out  = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ $time ] < $from || $row[ $time ] >= $until ) {
				continue;
			}
			if ( null !== $episode_id && ( $row['episode_id'] ?? $row['id'] ?? null ) !== $episode_id ) {
				continue;
			}
			if ( null !== $model_version && $row['model_version'] !== $model_version ) {
				continue;
			}
			unset( $row['touch_key'], $row['session_key'], $row['receipt_ref'], $row['evidence_key'], $row['event_key'], $row['object_key'], $row['parent_key'], $row['media_key'], $row['subject_key'] );
			$out[] = $row;
		}
		usort( $out, static fn( array $a, array $b ): int => $a[ $time ] <=> $b[ $time ] );
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}

	/** Cuenta todas las filas, para probar que una consulta no escribe. */
	public function count_all(): int {
		$n = 0;
		foreach ( $this->rows as $table ) {
			$n += count( $table );
		}
		return $n;
	}
}

/** Reloj fijo. */
final class Bi10Clock implements Clock {
	public function __construct( public string $utc ) {}

	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( $this->utc, new DateTimeZone( 'UTC' ) );
	}
}

/** Descriptor propuesto para `routes/reports.php`. Es del coordinador: aquí solo se valida con las reglas reales. */
const ROUTES_BI10 = <<<'PHP'
<?php
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$range = array(
	'from'  => array(
		'type' => 'string',
		'min'  => 10,
		'max'  => 10,
	),
	'until' => array(
		'type' => 'string',
		'min'  => 10,
		'max'  => 10,
	),
);

return array(
	array(
		'operation'  => 'Reports_get',
		'method'     => 'GET',
		'path'       => '/reports/{kind}',
		'markers'    => array( 'kind' => '[a-z]{4,9}' ),
		'capability' => 'bsc_chat_monitor',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ReportsController',
			'method' => 'get',
		),
	),
	array(
		'operation'  => 'Reports_export',
		'method'     => 'GET',
		'path'       => '/reports/{kind}/export',
		'markers'    => array( 'kind' => '[a-z]{4,9}' ),
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'query'      => array( 'channel' ) + $range,
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ReportsController',
			'method' => 'export',
		),
	),
);
PHP;

const NOW_BI10   = '2026-12-20 15:00:00.000000';
const FROM_BI10  = '2026-12-07';
const UNTIL_BI10 = '2026-12-21';

/**
 * Identificador determinista.
 *
 * @param int $n Número.
 */
function uuid_bi10( int $n ): string {
	return sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
}

/**
 * Suma segundos a una fecha UTC.
 *
 * @param string $base Fecha `Y-m-d H:i:s.u`.
 * @param int    $seconds Segundos.
 */
function plus_bi10( string $base, int $seconds ): string {
	return ( new DateTimeImmutable( $base, new DateTimeZone( 'UTC' ) ) )->modify( ( $seconds >= 0 ? '+' : '' ) . $seconds . ' seconds' )->format( 'Y-m-d H:i:s.u' );
}

/**
 * Hora local de Bogotá (UTC-5 sin horario de verano) como UTC.
 *
 * @param string $local `Y-m-d H:i:s`.
 */
function utc_bi10( string $local ): string {
	return plus_bi10( $local . '.000000', 5 * 3600 );
}

/**
 * Reporte y asignación sobre un almacén.
 *
 * @param AnalyticsStore $store Almacén.
 * @param int            $k Tamaño mínimo de grupo.
 * @return array{0:BuildReport,1:AssignOrderCredit}
 */
function stack_bi10( AnalyticsStore $store, int $k = 5 ): array {
	$reader = new TouchReader( $store );
	$policy = new AttributionPolicy( array( '10987654321' ) );
	$assign = new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
	return array( new BuildReport( $store, $assign, $k ), $assign );
}

/**
 * Siembra un episodio.
 *
 * @param AnalyticsStore      $store Almacén.
 * @param int                 $n Número.
 * @param string              $channel Canal.
 * @param string              $purpose Propósito.
 * @param string              $start Inicio UTC.
 * @param array<string,mixed> $more Otros campos.
 */
function episode_bi10( AnalyticsStore $store, int $n, string $channel, string $purpose, string $start, array $more = array() ): void {
	$store->put(
		'episodes',
		array_merge(
			array(
				'id'         => uuid_bi10( $n ),
				'thread_id'  => uuid_bi10( 900000 + $n ),
				'channel'    => $channel,
				'purpose'    => $purpose,
				'started_at' => $start,
				'expires_at' => '2027-06-01 00:00:00.000000',
			),
			$more
		)
	);
}

/**
 * Siembra una señal.
 *
 * @param AnalyticsStore      $store Almacén.
 * @param string              $key Clave única.
 * @param string              $kind Hecho.
 * @param string              $channel Canal.
 * @param string              $at Instante UTC.
 * @param array<string,mixed> $more Otros campos.
 */
function signal_bi10( AnalyticsStore $store, string $key, string $kind, string $channel, string $at, array $more = array() ): void {
	$store->put(
		'signals',
		array_merge(
			array(
				'event_key'   => hash( 'sha256', $key ),
				'channel'     => $channel,
				'kind'        => $kind,
				'actor'       => 'system',
				'occurred_at' => $at,
				'received_at' => $at,
				'expires_at'  => '2027-06-01 00:00:00.000000',
			),
			$more
		)
	);
}

/**
 * Muestras de espera en segundos, por canal y propósito, de la ficha de servicio.
 *
 * @return array<string,list<int>>
 */
function delays_bi10(): array {
	return array(
		'whatsapp|purchase' => array( 30, 45, 60, 90, 120, 150, 200, 300, 600, 1800 ),
		'whatsapp|support'  => array( 10, 20, 30, 40, 50 ),
		'instagram|purchase' => array( 20, 40, 80, 160, 320, 640 ),
		'instagram|support' => array( 100, 200, 300, 400, 500 ),
	);
}

/**
 * Siembra el servicio: percentiles, pendientes, una muestra inválida, el canal web (fuera de alcance) y traspasos.
 *
 * @param AnalyticsStore $store Almacén.
 * @param int            $base Primer número de episodio.
 * @return int Siguiente número libre.
 */
function seed_service_bi10( AnalyticsStore $store, int $base = 1000 ): int {
	$n = $base;
	foreach ( delays_bi10() as $group => $list ) {
		list( $channel, $purpose ) = explode( '|', $group );
		foreach ( $list as $seconds ) {
			$start = plus_bi10( '2026-12-08 15:00:00.000000', ( $n - $base ) * 600 );
			$more  = array(
				'first_useful_at' => plus_bi10( $start, $seconds ),
				'first_bot_at'    => plus_bi10( $start, 5 ),
			);
			if ( 'whatsapp|purchase' === $group ) {
				$more['resolved_at'] = plus_bi10( $start, 3600 );
			}
			if ( 'whatsapp|support' === $group ) {
				$more['first_handoff_at'] = plus_bi10( $start, 60 );
				if ( $n - $base < 13 ) { // Tres con asesora, dos pendientes.
					$more['first_agent_at'] = plus_bi10( $start, 60 + $seconds * 10 );
				}
			}
			episode_bi10( $store, $n++, $channel, $purpose, $start, $more );
		}
	}
	// Dos sin respuesta útil todavía y una con respuesta anterior al inicio (muestra inválida).
	for ( $i = 0; $i < 2; $i++ ) {
		episode_bi10( $store, $n++, 'whatsapp', 'purchase', plus_bi10( '2026-12-09 12:00:00.000000', $i * 60 ) );
	}
	$start = '2026-12-09 13:00:00.000000';
	episode_bi10( $store, $n++, 'whatsapp', 'purchase', $start, array( 'first_useful_at' => plus_bi10( $start, -5 ) ) );
	// El canal web no entra en WhatsApp más Instagram.
	for ( $i = 0; $i < 5; $i++ ) {
		episode_bi10( $store, $n++, 'web', 'purchase', plus_bi10( '2026-12-10 12:00:00.000000', $i * 60 ), array( 'first_useful_at' => plus_bi10( '2026-12-10 12:00:01.000000', $i * 60 ) ) );
	}
	return $n;
}

/**
 * Siembra los comentarios.
 *
 * @param AnalyticsStore $store Almacén.
 */
function seed_comments_bi10( AnalyticsStore $store ): void {
	$plan = array(
		array( 'comment.created', 'whatsapp', 'price', 'rules', 3 ),
		array( 'comment.created', 'whatsapp', 'stock', 'rules', 1 ),
		array( 'comment.created', 'whatsapp', 'stock', 'human', 1 ),
		array( 'comment.created', 'whatsapp', null, null, 2 ),
		array( 'comment.created', 'instagram', 'price', 'rules', 2 ),
		array( 'comment.created', 'instagram', 'shipping', 'rules', 4 ),
		array( 'comment.created', 'facebook', 'price', 'rules', 9 ),
		array( 'comment.deleted', 'whatsapp', null, null, 3 ),
		array( 'comment.deleted', 'instagram', null, null, 5 ),
	);
	$i    = 0;
	foreach ( $plan as $row ) {
		for ( $j = 0; $j < $row[4]; $j++ ) {
			$more = array();
			if ( null !== $row[2] ) {
				$more['topic']        = $row[2];
				$more['label_source'] = $row[3];
			}
			signal_bi10( $store, 'c' . $i, $row[0], $row[1], plus_bi10( '2026-12-10 16:00:00.000000', 60 * $i++ ), $more );
		}
	}
	foreach ( array( 'agent' => 4, 'bot' => 1, 'customer' => 6, 'system' => 1 ) as $actor => $count ) {
		for ( $j = 0; $j < $count; $j++ ) {
			signal_bi10( $store, 'r' . $i, 'comment.replied', 'instagram', plus_bi10( '2026-12-11 16:00:00.000000', 60 * $i++ ), array( 'actor' => $actor ) );
		}
	}
}

/**
 * Siembra las líneas y la demanda por SKU.
 *
 * @param AnalyticsStore $store Almacén.
 * @param bool           $small Si añade un SKU con dos hechos.
 */
function seed_products_bi10( AnalyticsStore $store, bool $small = false ): void {
	$at = static fn( int $i ): string => plus_bi10( '2026-12-09 14:00:00.000000', 3600 * $i );
	$i  = 0;
	$ln = static function ( string $kind, array $sku, int $units, int $net, string $currency ) use ( $store, &$i, $at ): void {
		signal_bi10(
			$store,
			'l' . $i,
			$kind,
			'web',
			$at( $i++ ),
			array_merge(
				$sku,
				array(
					'units_delta'    => $units,
					'item_net_minor' => $net,
					'currency'       => $currency,
				)
			)
		);
	};
	$v101 = array(
		'product_id'   => 100,
		'variation_id' => 101,
	);
	for ( $j = 0; $j < 6; $j++ ) {
		$ln( 'line.paid', $v101, 1, 10000, 'COP' );
	}
	$ln( 'line.refunded', $v101, -1, -10000, 'COP' );
	$ln( 'line.paid', $v101, 1, 5000, 'USD' );
	for ( $j = 0; $j < 5; $j++ ) {
		$ln( 'line.paid', array( 'product_id' => 55 ), 2, 20000, 'COP' );
	}
	for ( $j = 0; $j < 8; $j++ ) {
		$ln( 'line.paid', array( 'product_id' => 77 ), 1, 3000, 'COP' );
	}
	if ( $small ) {
		$ln( 'line.paid', array( 'product_id' => 999 ), 1, 9000, 'COP' );
		$ln( 'line.paid', array( 'product_id' => 999 ), 1, 9000, 'COP' );
	}
	// Tres episodios preguntaron por la variación (uno dos veces) y dos no la encontraron.
	foreach ( array( 1, 2, 3, 3 ) as $e ) {
		signal_bi10( $store, 'a' . $i, 'product.asked', 'whatsapp', $at( $i++ ), array_merge( $v101, array( 'episode_id' => uuid_bi10( 7000 + $e ) ) ) );
	}
	foreach ( array( 4, 5 ) as $e ) {
		signal_bi10( $store, 'm' . $i, 'stock.missed', 'instagram', $at( $i++ ), array_merge( $v101, array( 'episode_id' => uuid_bi10( 7000 + $e ) ) ) );
	}
}

/**
 * Siembra horarios: cuatro inicios por día completo, extras en los bordes y pagos.
 *
 * @param AnalyticsStore $store Almacén.
 */
function seed_hours_bi10( AnalyticsStore $store ): void {
	$n = 5000;
	// Días completos del 7 al 19 de diciembre de Bogotá: cuatro inicios por día de WhatsApp.
	for ( $d = 7; $d <= 19; $d++ ) {
		foreach ( array( '10:30:00', '11:30:00', '14:00:00', '19:45:00' ) as $time ) {
			episode_bi10( $store, $n++, 'whatsapp', 'purchase', utc_bi10( sprintf( '2026-12-%02d %s', $d, $time ) ) );
		}
	}
	// Instagram, lunes a sábado, a las 21:15.
	for ( $d = 7; $d <= 12; $d++ ) {
		episode_bi10( $store, $n++, 'instagram', 'purchase', utc_bi10( sprintf( '2026-12-%02d 21:15:00', $d ) ) );
	}
	// Bordes: la medianoche exacta entra, el último segundo del día 19 entra, el último del día 6 no y el día 20 (parcial) no.
	episode_bi10( $store, $n++, 'whatsapp', 'purchase', '2026-12-07 05:00:00.000000' );
	episode_bi10( $store, $n++, 'whatsapp', 'purchase', '2026-12-07 04:59:59.999999' );
	episode_bi10( $store, $n++, 'whatsapp', 'purchase', utc_bi10( '2026-12-19 23:59:59' ) );
	episode_bi10( $store, $n++, 'whatsapp', 'purchase', utc_bi10( '2026-12-20 10:00:00' ) );
	// Pagos a las 15:00 de seis días, uno el día parcial y un reembolso, que no es un pago.
	for ( $d = 8; $d <= 13; $d++ ) {
		$at = utc_bi10( sprintf( '2026-12-%02d 15:00:00', $d ) );
		$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "H{$d}", 100 + $d, 50000, 'COP', $at, $at ) );
	}
	$at = utc_bi10( '2026-12-20 09:00:00' );
	$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', 'H20', 120, 50000, 'COP', $at, $at ) );
	$at = utc_bi10( '2026-12-14 15:00:00' );
	$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', 'R14', 108, 10000, 'COP', $at, $at ) );
}

/**
 * Siembra una venta con anuncio para la asignación de crédito.
 *
 * @param AnalyticsStore $store Almacén.
 * @param int            $order Pedido.
 * @param string         $ad Anuncio.
 * @param int            $amount Cobro.
 * @return array{order_id:int,paid_at:string,episode_id:string}
 */
function sale_bi10( AnalyticsStore $store, int $order, string $ad, int $amount ): array {
	$episode = 20000 + $order;
	episode_bi10( $store, $episode, 'whatsapp', 'purchase', '2026-12-08 14:00:00.000000' );
	$store->put(
		'touches',
		array(
			'touch_key'     => hash( 'sha256', "t{$order}" ),
			'episode_id'    => uuid_bi10( $episode ),
			'evidence'      => 'referral',
			'account_id'    => '10987654321',
			'ad_id'         => $ad,
			'campaign_code' => null,
			'occurred_at'   => '2026-12-08 15:00:00.000000',
			'expires_at'    => '2027-06-01 00:00:00.000000',
		)
	);
	$paid = '2026-12-09 15:00:00.000000';
	$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "K{$order}", $order, $amount, 'COP', $paid, $paid ) );
	return array(
		'order_id'   => $order,
		'paid_at'    => $paid,
		'episode_id' => uuid_bi10( $episode ),
	);
}

/**
 * Siembra el escenario de campañas. Devuelve los pedidos por asignar.
 *
 * @param AnalyticsStore $store Almacén.
 * @return list<array{order_id:int,paid_at:string,episode_id:string}>
 */
function seed_campaigns_bi10( AnalyticsStore $store ): array {
	$orders = array();
	$plan   = array(
		'111' => array( range( 1, 6 ), 20000000 ),
		'222' => array( range( 11, 12 ), 3000000 ),
		'333' => array( array(), 4000000 ),
		'444' => array( range( 21, 27 ), 10000000 ),
	);
	foreach ( $plan as $ad => $row ) {
		foreach ( $row[0] as $order ) {
			$orders[] = sale_bi10( $store, $order, (string) $ad, 10000000 );
		}
		$store->put(
			'ad_day',
			array(
				'account_id'    => '10987654321',
				'ad_id'         => (string) $ad,
				'local_day'     => '2026-12-08',
				'timezone_name' => 'America/Bogota',
				'currency'      => 'COP',
				'adset_id'      => 's' . $ad,
				'campaign_id'   => 'c' . $ad,
				'impressions'   => 1000,
				'clicks'        => 50,
				'spend_minor'   => $row[1],
				'synced_at'     => '2026-12-20 00:00:00.000000',
			)
		);
	}
	$at = '2026-12-12 15:00:00.000000';
	$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', 'KR1', 1, 2000000, 'COP', $at, $at ) );
	return $orders;
}

/**
 * Siembra todo el escenario en un almacén. Los pedidos quedan sin asignar.
 *
 * @param AnalyticsStore $store Almacén.
 * @return list<array{order_id:int,paid_at:string,episode_id:string}>
 */
function seed_all_bi10( AnalyticsStore $store ): array {
	seed_service_bi10( $store );
	seed_comments_bi10( $store );
	seed_products_bi10( $store );
	seed_hours_bi10( $store );
	return seed_campaigns_bi10( $store );
}

/**
 * Percentil por rango más cercano, calculado aparte del código probado.
 *
 * @param list<int> $samples Muestras.
 * @param int       $percent Percentil.
 */
function oracle_bi10( array $samples, int $percent ): int {
	sort( $samples );
	return $samples[ (int) ceil( $percent * count( $samples ) / 100 ) - 1 ];
}

/**
 * Busca una celda por clave.
 *
 * @param array<int,array<string,mixed>> $cells Celdas.
 * @param string                         $key Clave.
 * @return array<string,mixed>
 */
function cell_bi10( array $cells, string $key ): array {
	foreach ( $cells as $cell ) {
		if ( ( $cell['key'] ?? $cell['sku'] ?? $cell['ad_id'] ?? $cell['currency'] ?? $cell['campaign_id'] ?? null ) === $key ) {
			return $cell;
		}
	}
	check_bi10( false, "no existe la celda {$key}" );
	return array();
}

/**
 * Recorre un reporte: ninguna celda visible es pequeña y ninguna oculta deja cifras.
 *
 * @param mixed  $node Nodo.
 * @param int    $k Mínimo de grupo.
 * @param string $path Ruta.
 */
function walk_bi10( mixed $node, int $k, string $path = 'data' ): void {
	if ( ! is_array( $node ) ) {
		return;
	}
	if ( array_key_exists( 'suppressed', $node ) && array_key_exists( 'n', $node ) ) {
		if ( true === $node['suppressed'] ) {
			check_bi10( null === $node['n'], "{$path}: una celda oculta deja su conteo" );
			foreach ( array( 'p50_ms', 'p90_ms', 'samples', 'pending', 'invalid', 'per_day_milli' ) as $field ) {
				check_bi10( ! isset( $node[ $field ] ), "{$path}: una celda oculta deja {$field}" );
			}
		} else {
			check_bi10( ! is_int( $node['n'] ) || 0 === $node['n'] || $node['n'] >= $k, "{$path}: celda visible con {$node['n']} casos" );
		}
	}
	foreach ( $node as $key => $child ) {
		walk_bi10( $child, $k, $path . '.' . $key );
	}
}

/**
 * Comprueba que ningún texto del reporte pueda ser un dato personal.
 *
 * @param mixed  $node Nodo.
 * @param string $path Ruta.
 */
function clean_bi10( mixed $node, string $path = 'report' ): void {
	if ( is_array( $node ) ) {
		foreach ( $node as $key => $child ) {
			check_bi10( ! in_array( (string) $key, array( 'episode_id', 'thread_id', 'order_id', 'subject_key', 'object_key', 'touch_key', 'session_key', 'receipt_ref', 'text', 'body', 'name', 'phone', 'email', 'token', 'ctwa_clid' ), true ), "{$path}: clave prohibida {$key}" );
			clean_bi10( $child, $path . '.' . $key );
		}
		return;
	}
	if ( is_string( $node ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-/', $node ) ) {
		check_bi10( false, "{$path}: parece un identificador de episodio o hilo" );
	}
	check_bi10( ! is_string( $node ) || 1 !== preg_match( '/@|:\/\//', $node ), "{$path}: contiene un correo o una URL" );
}

// ===== Casos. Cada uno crea su propio almacén: no dependen del orden. =====
$cases = array();

$cases['service'] = static function (): void {
	$store = new Bi10Store();
	seed_service_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	$r               = $reports->build( 'service', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $r['data'], 5 );
	clean_bi10( $r );
	$m  = $r['data']['metrics']['first_useful'];
	$wa = cell_bi10( $m['by_channel'], 'whatsapp' );
	$ig = cell_bi10( $m['by_channel'], 'instagram' );
	// Universo: WhatsApp 15 + 3 sin respuesta útil o inválidas = 18; Instagram 11. El canal web (5) queda fuera.
	check_bi10( 18 === $wa['n'] && 11 === $ig['n'] && 29 === $m['total']['n'], 'WhatsApp más Instagram suman el total y web no cuenta: ' . json_encode( array( $wa['n'], $ig['n'], $m['total']['n'] ) ) );
	check_bi10( $wa['n'] + $ig['n'] === $m['total']['n'], 'la suma por canal coincide con el total' );
	check_bi10( 15 === $wa['samples'] && 2 === $wa['pending'] && 1 === $wa['invalid'], 'muestras, pendientes e inválidas de WhatsApp' );
	// Percentiles de las muestras de cada grupo, nunca el promedio de los percentiles de los canales.
	check_bi10( 60000 === $wa['p50_ms'] && 600000 === $wa['p90_ms'], 'percentiles de WhatsApp: ' . json_encode( array( $wa['p50_ms'], $wa['p90_ms'] ) ) );
	check_bi10( 200000 === $ig['p50_ms'] && 500000 === $ig['p90_ms'], 'percentiles de Instagram' );
	$all = array_merge( ...array_values( delays_bi10() ) );
	check_bi10( 100000 === $m['total']['p50_ms'] && 600000 === $m['total']['p90_ms'], 'el percentil del total sale de todas las muestras' );
	check_bi10( oracle_bi10( $all, 90 ) * 1000 === $m['total']['p90_ms'] && oracle_bi10( $all, 50 ) * 1000 === $m['total']['p50_ms'], 'coincide con el cálculo independiente' );
	check_bi10( intdiv( $wa['p50_ms'] + $ig['p50_ms'], 2 ) !== $m['total']['p50_ms'] && intdiv( $wa['p90_ms'] + $ig['p90_ms'], 2 ) !== $m['total']['p90_ms'], 'el escenario distingue promediar percentiles' );
	$purchase = cell_bi10( $m['by_purpose'], 'purchase' );
	check_bi10( 19 === $purchase['n'] && 16 === $purchase['samples'] && 120000 === $purchase['p50_ms'], 'por propósito: compra ' . json_encode( $purchase ) );
	// Traspaso: cinco de WhatsApp, tres con asesora; con menos de cinco muestras no hay percentil.
	$h = $r['data']['metrics']['handoff']['by_channel'];
	check_bi10( 5 === cell_bi10( $h, 'whatsapp' )['n'] && 2 === cell_bi10( $h, 'whatsapp' )['pending'] && 3 === cell_bi10( $h, 'whatsapp' )['samples'], 'traspasos de WhatsApp' );
	check_bi10( null === cell_bi10( $h, 'whatsapp' )['p90_ms'] && 'few_samples' === cell_bi10( $h, 'whatsapp' )['percentile_reason'], 'sin percentil con pocas muestras' );
	check_bi10( 0 === cell_bi10( $h, 'instagram' )['n'] && ! cell_bi10( $h, 'instagram' )['suppressed'], 'cero casos no se suprime' );
	check_bi10( 10 === $r['data']['metrics']['resolution']['total']['samples'], 'resolución: diez muestras' );
	// Frescura: el último inicio sembrado es el 10 de diciembre del canal web, que no cuenta; el de WhatsApp es el 9.
	check_bi10( true === $r['freshness']['stale'] && null !== $r['freshness']['newest_fact_at'] && $r['freshness']['lag_seconds'] > BuildReport::STALE_SECONDS, 'frescura vencida' );
	check_bi10( true === $r['period']['partial'] && 14 === $r['period']['days'], 'el último día es parcial' );

	// Grupos pequeños: Instagram con tres casos oculta también a WhatsApp, pero el total sigue.
	$small = new Bi10Store();
	for ( $i = 0; $i < 12; $i++ ) {
		episode_bi10( $small, $i + 1, 'whatsapp', 'purchase', plus_bi10( '2026-12-08 15:00:00.000000', $i * 60 ), array( 'first_useful_at' => plus_bi10( '2026-12-08 15:10:00.000000', $i * 60 ) ) );
	}
	for ( $i = 0; $i < 3; $i++ ) {
		episode_bi10( $small, 100 + $i, 'instagram', 'support', plus_bi10( '2026-12-08 16:00:00.000000', $i * 60 ), array( 'first_useful_at' => plus_bi10( '2026-12-08 16:10:00.000000', $i * 60 ) ) );
	}
	list( $rep ) = stack_bi10( $small );
	$s           = $rep->build( 'service', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $s['data'], 5 );
	$by = $s['data']['metrics']['first_useful']['by_channel'];
	check_bi10( 'small_group' === cell_bi10( $by, 'instagram' )['reason'] && 'complement' === cell_bi10( $by, 'whatsapp' )['reason'], 'se oculta el grupo pequeño y su complemento: ' . json_encode( $by ) );
	check_bi10( 15 === $s['data']['metrics']['first_useful']['total']['n'], 'el total sigue visible' );
	check_bi10( null === cell_bi10( $by, 'whatsapp' )['p90_ms'] && null === cell_bi10( $by, 'instagram' )['n'], 'las celdas ocultas no dejan cifras' );
	// Un total pequeño se oculta entero.
	$tiny = new Bi10Store();
	episode_bi10( $tiny, 1, 'whatsapp', 'purchase', '2026-12-08 15:00:00.000000', array( 'first_useful_at' => '2026-12-08 15:00:05.000000' ) );
	list( $rep ) = stack_bi10( $tiny );
	$t           = $rep->build( 'service', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	check_bi10( null === $t['data']['metrics']['first_useful']['total']['n'] && true === $t['data']['metrics']['first_useful']['total']['suppressed'], 'un total de un caso se oculta' );
	check_bi10( null === cell_bi10( $t['data']['metrics']['first_useful']['by_channel'], 'whatsapp' )['n'], 'y su único canal también' );
	// Filtro por canal.
	$only = $reports->build( 'service', FROM_BI10, UNTIL_BI10, array( 'instagram' ), NOW_BI10 );
	check_bi10( 11 === $only['data']['metrics']['first_useful']['total']['n'], 'filtrar por canal deja solo Instagram' );
};

$cases['hours'] = static function (): void {
	$store = new Bi10Store();
	seed_hours_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	$r               = $reports->build( 'hours', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $r['data'], 5 );
	clean_bi10( $r );
	$d = $r['data']['denominators'];
	check_bi10( 13 === $d['days'] && true === $d['partial_weeks'] && '2026-12-20 05:00:00.000000' === $d['complete_until'], 'trece días completos y semana parcial: ' . json_encode( $d ) );
	$weekdays = array();
	foreach ( $d['weekday_days'] as $row ) {
		$weekdays[ $row['key'] ] = $row['days'];
	}
	check_bi10( array(
		'd1' => 2,
		'd2' => 2,
		'd3' => 2,
		'd4' => 2,
		'd5' => 2,
		'd6' => 2,
		'd7' => 1,
	) === $weekdays, 'ocurrencias de cada día de la semana' );
	$s = $r['data']['starts'];
	// 52 de las franjas + 6 de Instagram + el borde de las 00:00 y las 23:59:59; quedan fuera el 6 a las 23:59:59.999999 y el día parcial.
	check_bi10( 60 === $s['total']['n'], 'inicios dentro de los días completos: ' . json_encode( $s['total'] ) );
	check_bi10( 54 === cell_bi10( $s['by_channel'], 'whatsapp' )['n'] && 6 === cell_bi10( $s['by_channel'], 'instagram' )['n'], 'por canal' );
	check_bi10( 60 === cell_bi10( $s['by_channel'], 'whatsapp' )['n'] + cell_bi10( $s['by_channel'], 'instagram' )['n'], 'WhatsApp más Instagram igual al total' );
	$h10 = cell_bi10( $s['by_hour'], 'h10' );
	check_bi10( 13 === $h10['n'] && 1000 === $h10['per_day_milli'], 'las 10 h: trece inicios en trece días' );
	check_bi10( true === cell_bi10( $s['by_hour'], 'h00' )['suppressed'] && true === cell_bi10( $s['by_hour'], 'h23' )['suppressed'], 'las horas con un caso se ocultan' );
	check_bi10( 6 === cell_bi10( $s['by_hour'], 'h21' )['n'], 'las 21 h son de Instagram' );
	// Lunes a sábado tienen dos ocurrencias; el domingo, una. El domingo (4 casos) es pequeño y oculta al menor de los demás.
	$sun = cell_bi10( $s['by_weekday'], 'd7' );
	check_bi10( true === $sun['suppressed'] && 'small_group' === $sun['reason'] && null === $sun['per_day_milli'], 'domingo oculto' );
	$hidden = array_values( array_filter( $s['by_weekday'], static fn( array $c ): bool => 'complement' === $c['reason'] ) );
	check_bi10( 1 === count( $hidden ), 'exactamente un complemento' );
	$mon = cell_bi10( $s['by_weekday'], 'd2' );
	check_bi10( 'complement' === $mon['reason'] && 2 === $mon['days'] && null === $mon['per_day_milli'], 'el martes (9) es el menor de los demás y conserva su denominador' );
	check_bi10( 10 === cell_bi10( $s['by_weekday'], 'd1' )['n'] && 5000 === cell_bi10( $s['by_weekday'], 'd1' )['per_day_milli'], 'lunes: 8 + 1 de Instagram + 1 de la medianoche, sobre dos lunes' );
	check_bi10( 9 === cell_bi10( $s['by_weekday'], 'd3' )['n'] && 4500 === cell_bi10( $s['by_weekday'], 'd3' )['per_day_milli'], 'miércoles' );
	// Un cobro a las 15 h por seis días; el del día parcial y el reembolso no cuentan.
	$p = $r['data']['payments'];
	check_bi10( 6 === $p['total']['n'] && 6 === cell_bi10( $p['by_hour'], 'h15' )['n'] && 462 === cell_bi10( $p['by_hour'], 'h15' )['per_day_milli'], 'pagos a las 15 h: ' . json_encode( $p['total'] ) );
	check_bi10( ! isset( $p['by_channel'] ), 'los pagos de la tienda no tienen canal de chat' );
	// El mismo reporte, en el último día del período completo, no cambia por la hora de consulta.
	$late = $reports->build( 'hours', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), '2026-12-20 23:00:00.000000' );
	check_bi10( $late['data'] === $r['data'], 'el reporte de horarios no cambia con la hora de consulta' );
	// Un período ya cerrado no es parcial y tiene un denominador distinto.
	$closed = $reports->build( 'hours', '2026-12-07', '2026-12-14', array( 'whatsapp', 'instagram' ), NOW_BI10 );
	check_bi10( false === $closed['period']['partial'] && false === $closed['data']['denominators']['partial_weeks'] && 7 === $closed['data']['denominators']['days'], 'una semana completa no es parcial' );
	// Un período solo del día parcial no tiene días completos: sin denominador, sin tasas.
	$today = $reports->build( 'hours', '2026-12-20', '2026-12-21', array( 'whatsapp', 'instagram' ), NOW_BI10 );
	check_bi10( 0 === $today['data']['denominators']['days'] && null === cell_bi10( $today['data']['starts']['by_hour'], 'h10' )['per_day_milli'], 'sin días completos no hay tasa' );
};

$cases['comments'] = static function (): void {
	$store = new Bi10Store();
	seed_comments_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	$r               = $reports->build( 'comments', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $r['data'], 5 );
	clean_bi10( $r );
	$c = $r['data']['created'];
	check_bi10( 13 === $c['total']['n'] && 7 === cell_bi10( $c['by_channel'], 'whatsapp' )['n'] && 6 === cell_bi10( $c['by_channel'], 'instagram' )['n'], 'comentarios iniciales por canal, sin Facebook' );
	check_bi10( 5 === cell_bi10( $c['by_topic'], 'price' )['n'], 'tema precio' );
	foreach ( array( 'stock', 'shipping', 'unclassified' ) as $topic ) {
		check_bi10( true === cell_bi10( $c['by_topic'], $topic )['suppressed'], "el tema {$topic} tiene menos de cinco" );
	}
	check_bi10( 10 === cell_bi10( $c['by_label'], 'rules' )['n'], 'etiquetas por regla' );
	// Respuestas: equipo (agente y bot) 5, público 6, otros 1. «Otros» es pequeño y oculta al menor de los demás.
	check_bi10( 6 === cell_bi10( $r['data']['replies'], 'public' )['n'] && true === cell_bi10( $r['data']['replies'], 'other' )['suppressed'] && 'complement' === cell_bi10( $r['data']['replies'], 'team' )['reason'], 'respuestas del equipo y del público: ' . json_encode( $r['data']['replies'] ) );
	$del = $r['data']['deleted'];
	check_bi10( 8 === $del['total']['n'] && true === cell_bi10( $del['by_channel'], 'whatsapp' )['suppressed'] && true === cell_bi10( $del['by_channel'], 'instagram' )['suppressed'], 'eliminados: el total no delata al canal pequeño' );
};

$cases['products'] = static function (): void {
	$store = new Bi10Store();
	seed_products_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	$r               = $reports->build( 'products', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $r['data'], 5 );
	clean_bi10( $r );
	$skus = $r['data']['skus'];
	$v    = cell_bi10( $skus, 'v101' );
	check_bi10( 7 === $v['sold_units'] && 1 === $v['refunded_units'] && 6 === $v['net_units'] && 3 === $v['asked'] && 2 === $v['missed'], 'SKU de variación: ' . json_encode( $v ) );
	check_bi10( array(
		array(
			'currency'  => 'COP',
			'net_minor' => 50000,
		),
		array(
			'currency'  => 'USD',
			'net_minor' => 5000,
		),
	) === $v['money'], 'las monedas no se suman' );
	check_bi10( 10 === cell_bi10( $skus, 'p55' )['net_units'] && 24000 === cell_bi10( $skus, 'p77' )['money'][0]['net_minor'], 'SKU de producto sin variación' );
	check_bi10( 26 === $r['data']['totals']['events'], 'eventos totales' );
	$cop = cell_bi10( $r['data']['totals']['money'], 'COP' );
	check_bi10( 174000 === $cop['net_minor'] && 23 === $cop['net_units'], 'totales en COP' );
	// Conciliación con el libro de BI04: las unidades y el neto por SKU coinciden con by_day_sku.
	$lines  = array_values( array_filter( $store->read( 'signals', '2026-12-01 00:00:00.000000', '2026-12-30 00:00:00.000000' ), static fn( array $row ): bool => in_array( $row['kind'], array( 'line.paid', 'line.refunded' ), true ) ) );
	$ledger = MoneyMovement::by_day_sku( $lines );
	foreach ( $ledger as $currency => $days ) {
		$units = array();
		$net   = array();
		foreach ( $days as $skus_of_day ) {
			foreach ( $skus_of_day as $sku => $row ) {
				$units[ $sku ] = ( $units[ $sku ] ?? 0 ) + $row['units'];
				$net[ $sku ]   = ( $net[ $sku ] ?? 0 ) + $row['net_minor'];
			}
		}
		foreach ( $net as $sku => $minor ) {
			$mine = null;
			foreach ( cell_bi10( $r['data']['skus'], (string) $sku )['money'] as $money ) {
				if ( $money['currency'] === $currency ) {
					$mine = $money['net_minor'];
				}
			}
			check_bi10( $minor === $mine, "{$sku} {$currency}: el neto del reporte coincide con el libro" );
		}
	}
	// La demanda sigue el canal pedido; las líneas son de la tienda.
	$ig = $reports->build( 'products', FROM_BI10, UNTIL_BI10, array( 'instagram' ), NOW_BI10 );
	check_bi10( 0 === cell_bi10( $ig['data']['skus'], 'v101' )['asked'] && 2 === cell_bi10( $ig['data']['skus'], 'v101' )['missed'] && 6 === cell_bi10( $ig['data']['skus'], 'v101' )['net_units'], 'filtrar por canal solo afecta a la demanda' );
	// Un SKU con dos hechos se oculta y arrastra al menor de los demás; el total sigue completo.
	$small = new Bi10Store();
	seed_products_bi10( $small, true );
	list( $rep ) = stack_bi10( $small );
	$s           = $rep->build( 'products', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $s['data'], 5 );
	$hidden = cell_bi10( $s['data']['skus'], 'p999' );
	check_bi10( true === $hidden['suppressed'] && null === $hidden['net_units'] && null === $hidden['money'], 'el SKU pequeño se oculta' );
	check_bi10( true === cell_bi10( $s['data']['skus'], 'p55' )['suppressed'] && null === cell_bi10( $s['data']['skus'], 'p55' )['money'], 'y el menor de los demás' );
	check_bi10( 28 === $s['data']['totals']['events'], 'el total incluye los ocultos' );
};

$cases['campaigns'] = static function (): void {
	$store  = new Bi10Store();
	$orders = seed_campaigns_bi10( $store );
	list( $reports, $assign ) = stack_bi10( $store );
	$assign->assign( $orders );
	$assign->assign( array_reverse( $orders ) );
	// Con un mínimo de dos todo es visible: las cifras coinciden con el retorno vinculado de BI08.
	list( $open ) = stack_bi10( $store, 2 );
	$r            = $open->build( 'campaigns', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	$direct       = $assign->report( FROM_BI10, UNTIL_BI10, NOW_BI10 );
	foreach ( $direct['ads'] as $row ) {
		$mine = cell_bi10( $r['data']['ads'], $row['ad_id'] );
		foreach ( array( 'spend_minor', 'orders', 'paid_minor', 'refunded_minor', 'net_minor', 'roas_milli', 'roas_reason', 'assists', 'first_source' ) as $field ) {
			check_bi10( $row[ $field ] === $mine[ $field ], "anuncio {$row['ad_id']}: {$field} coincide con BI08" );
		}
	}
	$a111 = cell_bi10( $r['data']['ads'], '111' );
	check_bi10( 6 === $a111['orders'] && 58000000 === $a111['net_minor'] && 2900 === $a111['roas_milli'], 'anuncio 111: seis pedidos, un reembolso y ROAS 2,9' );
	check_bi10( true === $r['data']['provisional'], 'siete días de gracia pendientes' );
	check_bi10( ! array_key_exists( 'cutoff', $r['data']['method'] ) && isset( $r['definitions']['linked_roas'] ), 'método sin hora de consulta y definiciones aparte' );
	// Con el mínimo normal: 222 (2 pedidos) se oculta y arrastra a 111 (el menor de los demás con pedidos).
	$k = $reports->build( 'campaigns', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
	walk_bi10( $k['data'], 5 );
	clean_bi10( $k );
	$h222 = cell_bi10( $k['data']['ads'], '222' );
	$h111 = cell_bi10( $k['data']['ads'], '111' );
	check_bi10( true === $h222['suppressed'] && true === $h111['suppressed'], 'anuncios 222 y su complemento 111 ocultos' );
	foreach ( array( $h222, $h111 ) as $row ) {
		foreach ( array( 'orders', 'paid_minor', 'refunded_minor', 'net_minor', 'roas_milli' ) as $field ) {
			check_bi10( null === $row[ $field ], "oculto: {$field} sin cifra" );
		}
		check_bi10( 'suppressed' === $row['roas_reason'], 'oculto: motivo' );
	}
	check_bi10( 20000000 === $h111['spend_minor'] && 3000000 === $h222['spend_minor'], 'el gasto no es personal y se conserva' );
	$a444 = cell_bi10( $k['data']['ads'], '444' );
	check_bi10( 7 === $a444['orders'] && 70000000 === $a444['net_minor'] && 7000 === $a444['roas_milli'], 'anuncio 444 visible' );
	check_bi10( 0 === cell_bi10( $k['data']['ads'], '333' )['orders'] && 0 === cell_bi10( $k['data']['ads'], '333' )['roas_milli'], 'inversión sin venta: cero pedidos y ROAS 0' );
	$cop = cell_bi10( $k['data']['totals'], 'COP' );
	check_bi10( 148000000 === $cop['linked_net_minor'], 'el total incluye los anuncios ocultos' );
	check_bi10( 15 === $cop['linked_orders'], 'pedidos vinculados totales' );
	// Sin anuncio, los cobros no entran al numerador.
	check_bi10( 0 === $k['data']['unattributed']['orders'], 'sin pedidos sin atribuir' );
	check_bi10( true === $k['freshness']['stale'] && '2026-12-20 00:00:00.000000' === $k['freshness']['newest_fact_at'], 'frescura: el gasto se sincronizó el día 20 a medianoche' );
	// El canal pedido no aplica a campañas: el anuncio lleva su propio destino.
	check_bi10( 15 === $reports->build( 'campaigns', FROM_BI10, UNTIL_BI10, array( 'instagram' ), NOW_BI10 )['data']['totals'][0]['linked_orders'], 'campañas ignora el filtro de canal (lo rechaza el controlador)' );
};

$cases['period'] = static function (): void {
	$store = new Bi10Store();
	list( $reports, $assign ) = stack_bi10( $store );
	$ch  = array( 'whatsapp', 'instagram' );
	$bad = static function ( callable $run ): bool {
		try {
			$run();
		} catch ( InvalidArgumentException ) {
			return true;
		}
		return false;
	};
	// Noventa y dos días es el máximo; noventa y tres se rechazan.
	$ok = $reports->build( 'service', '2026-09-19', '2026-12-20', $ch, NOW_BI10 );
	check_bi10( 92 === $ok['period']['days'], 'noventa y dos días caben' );
	check_bi10( $bad( fn() => $reports->build( 'service', '2026-09-18', '2026-12-20', $ch, NOW_BI10 ) ), 'noventa y tres días se rechazan' );
	check_bi10( $bad( fn() => $reports->build( 'service', '2026-12-10', '2026-12-10', $ch, NOW_BI10 ) ), 'período vacío' );
	check_bi10( $bad( fn() => $reports->build( 'service', '2026-12-11', '2026-12-10', $ch, NOW_BI10 ) ), 'período invertido' );
	check_bi10( $bad( fn() => $reports->build( 'service', '2026-12-10', '2026-12-23', $ch, NOW_BI10 ) ), 'período en el futuro' );
	check_bi10( $bad( fn() => $reports->build( 'service', '2026-02-30', '2026-03-05', $ch, NOW_BI10 ) ), 'fecha inexistente' );
	check_bi10( $bad( fn() => $reports->build( 'nope', FROM_BI10, UNTIL_BI10, $ch, NOW_BI10 ) ), 'tipo desconocido' );
	check_bi10( $bad( fn() => $reports->build( 'service', FROM_BI10, UNTIL_BI10, array(), NOW_BI10 ) ), 'sin canales' );
	check_bi10( $bad( fn() => $reports->build( 'service', FROM_BI10, UNTIL_BI10, array( 'web' ), NOW_BI10 ) ), 'canal fuera de alcance' );
	check_bi10( $bad( fn() => new BuildReport( $store, $assign, 1 ) ), 'un mínimo de uno no protege a nadie' );
	// Mañana en Bogotá es el límite: hoy a las 23:59 de Bogotá, el día siguiente aún cabe como parcial.
	check_bi10( $reports->build( 'service', '2026-12-20', '2026-12-21', $ch, NOW_BI10 )['period']['partial'], 'hoy es parcial' );
	// Corte de Bogotá: 2026-12-21 04:59:59.999999 UTC pertenece al día 20 y 05:00:00 ya es el 21.
	$cut = new Bi10Store();
	foreach ( array( '2026-12-21 04:00:00.000000', '2026-12-21 04:59:59.999999', '2026-12-21 05:00:00.000000', '2026-12-21 05:30:00.000000' ) as $i => $at ) {
		episode_bi10( $cut, $i + 1, 'whatsapp', 'purchase', $at );
	}
	list( $rep ) = stack_bi10( $cut, 2 );
	$d20         = $rep->build( 'service', '2026-12-20', '2026-12-21', $ch, '2026-12-21 06:00:00.000000' );
	$d21         = $rep->build( 'service', '2026-12-21', '2026-12-22', $ch, '2026-12-21 06:00:00.000000' );
	check_bi10( 2 === $d20['data']['metrics']['first_useful']['total']['n'] && 2 === $d21['data']['metrics']['first_useful']['total']['n'], 'corte de Bogotá a la medianoche local' );
};

$cases['controller'] = static function (): void {
	$store = new Bi10Store();
	seed_service_bi10( $store );
	seed_comments_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	$clock           = new Bi10Clock( NOW_BI10 );
	$grants          = array(
		7 => array(
			'bsc_chat_monitor|whatsapp'   => true,
			'bsc_chat_monitor|instagram'  => true,
			'bsc_chat_configure|whatsapp' => true,
			'bsc_chat_configure|instagram' => true,
		),
		8 => array(
			'bsc_chat_monitor|whatsapp'  => true,
			'bsc_chat_monitor|instagram' => true,
		),
		9 => array( 'bsc_chat_monitor|whatsapp' => true ),
	);
	$audits          = array();
	$audit_fail      = false;
	$controller      = new ReportsController(
		$reports,
		$clock,
		static fn( int $actor, string $capability, string $channel ): bool => isset( $grants[ $actor ][ $capability . '|' . $channel ] ),
		static function ( int $actor, string $kind, array $filters, int $rows ) use ( &$audits, &$audit_fail ): void {
			if ( $audit_fail ) {
				throw new RuntimeException( 'sin tabla de auditoría' );
			}
			$audits[] = array( $actor, $kind, $filters, $rows );
		},
		1,
		1
	);
	$q = array(
		'from'  => FROM_BI10,
		'until' => UNTIL_BI10,
	);
	check_bi10( 'whatsapp' === $controller->scope( 9, array(), array() )['channel'] && 1 === $controller->scope( 7, array(), array() )['account'], 'ámbito: el primer canal con acceso' );
	check_bi10( 403 === status_bi10( fn() => $controller->scope( 99, array(), array() ) ), 'sin acceso a ningún canal' );
	$r = $controller->get( 7, array( 'kind' => 'service' ), array(), $q );
	check_bi10( 'service' === $r['kind'] && 29 === $r['data']['metrics']['first_useful']['total']['n'], 'consulta autorizada' );
	check_bi10( 11 === $controller->get( 7, array( 'kind' => 'service' ), array(), $q + array( 'channel' => 'instagram' ) )['data']['metrics']['first_useful']['total']['n'], 'consulta de un canal' );
	// Equipo y canal.
	check_bi10( 403 === status_bi10( fn() => $controller->get( 9, array( 'kind' => 'service' ), array(), $q ) ), 'pedir los dos canales sin acceso a uno es 403, no un informe parcial' );
	check_bi10( 403 === status_bi10( fn() => $controller->get( 9, array( 'kind' => 'service' ), array(), $q + array( 'channel' => 'instagram' ) ) ), 'canal sin acceso' );
	check_bi10( 'service' === $controller->get( 9, array( 'kind' => 'service' ), array(), $q + array( 'channel' => 'whatsapp' ) )['kind'], 'el canal con acceso sí' );
	check_bi10( 403 === status_bi10( fn() => $controller->get( 99, array( 'kind' => 'service' ), array(), $q ) ), 'persona sin acceso' );
	// Validación.
	$bad_cases = array(
		'tipo desconocido'      => array( array( 'kind' => 'secrets' ), $q, 404 ),
		'sin tipo'              => array( array(), $q, 404 ),
		'campañas con canal'    => array( array( 'kind' => 'campaigns' ), $q + array( 'channel' => 'whatsapp' ), 400 ),
		'más de 92 días'        => array( array( 'kind' => 'service' ), array( 'from' => '2026-09-18', 'until' => '2026-12-20' ), 400 ),
		'futuro'                => array( array( 'kind' => 'service' ), array( 'from' => '2026-12-10', 'until' => '2026-12-23' ), 400 ),
		'invertido'             => array( array( 'kind' => 'service' ), array( 'from' => '2026-12-11', 'until' => '2026-12-10' ), 400 ),
		'formato'               => array( array( 'kind' => 'service' ), array( 'from' => '2026-1-1', 'until' => UNTIL_BI10 ), 400 ),
		'falta until'           => array( array( 'kind' => 'service' ), array( 'from' => FROM_BI10 ), 400 ),
		'parámetro extra'       => array( array( 'kind' => 'service' ), $q + array( 'limit' => '5' ), 400 ),
		'canal web'             => array( array( 'kind' => 'service' ), $q + array( 'channel' => 'web' ), 400 ),
		'fecha como arreglo'    => array( array( 'kind' => 'service' ), array( 'from' => array( FROM_BI10 ), 'until' => UNTIL_BI10 ), 400 ),
	);
	foreach ( $bad_cases as $name => $case ) {
		check_bi10( $case[2] === status_bi10( fn() => $controller->get( 7, $case[0], array(), $case[1] ) ), "{$name}: {$case[2]}" );
	}
	// Exportación: permiso propio, constancia antes de entregar y fallo cerrado.
	check_bi10( 403 === status_bi10( fn() => $controller->export( 8, array( 'kind' => 'comments' ), array(), $q ) ) && array() === $audits, 'leer no autoriza exportar y no deja constancia' );
	check_bi10( 403 === status_bi10( fn() => $controller->export( 9, array( 'kind' => 'comments' ), array(), $q ) ), 'sin acceso al canal no exporta' );
	$file = $controller->export( 7, array( 'kind' => 'comments' ), array(), $q );
	check_bi10( 1 === count( $audits ) && 7 === $audits[0][0] && 'comments' === $audits[0][1] && $audits[0][3] === $file['rows'] && array( 'whatsapp', 'instagram' ) === $audits[0][2]['channels'], 'constancia con persona, reporte, filtros y filas' );
	check_bi10( 'text/csv; charset=utf-8' === $file['content_type'] && str_starts_with( $file['csv'], "kind,from,until,path,value\r\n" ) && 'bsc-report-comments-2026-12-07-2026-12-21.csv' === $file['filename'], 'archivo CSV' );
	$audit_fail = true;
	check_bi10( 503 === status_bi10( fn() => $controller->export( 7, array( 'kind' => 'comments' ), array(), $q ) ), 'si la constancia falla, no hay archivo' );
	$audit_fail = false;
	check_bi10( 400 === status_bi10( fn() => $controller->export( 7, array( 'kind' => 'campaigns' ), array(), $q + array( 'channel' => 'whatsapp' ) ) ), 'la exportación valida igual' );
	check_bi10( array() === $GLOBALS['bi10_effects'], 'sin efectos externos: ' . json_encode( $GLOBALS['bi10_effects'] ) );
};

$cases['export'] = static function (): void {
	$store = new Bi10Store();
	seed_all_bi10( $store );
	list( $reports, $assign ) = stack_bi10( $store );
	$assign->assign( seed_campaigns_extra_bi10() );
	$ch = array( 'whatsapp', 'instagram' );
	foreach ( BuildReport::KINDS as $kind ) {
		$f     = $reports->export( $kind, FROM_BI10, UNTIL_BI10, $ch, NOW_BI10 );
		$lines = explode( "\r\n", rtrim( $f['csv'], "\r\n" ) );
		check_bi10( count( $lines ) - 1 === $f['rows'] && $f['rows'] > 5, "{$kind}: filas del CSV" );
		foreach ( $lines as $line ) {
			check_bi10( 1 === preg_match( '#^[A-Za-z0-9_.:/\x27-]*(,[A-Za-z0-9_.:/\x27-]*){4}$#D', $line ), "{$kind}: línea con caracteres fuera de la lista cerrada: {$line}" );
		}
		check_bi10( ! str_contains( $f['csv'], '@' ) && ! str_contains( $f['csv'], '://' ) && 1 !== preg_match( '/[0-9a-f]{8}-[0-9a-f]{4}-/', $f['csv'] ), "{$kind}: sin correos, URL ni identificadores" );
	}
	$f = $reports->export( 'comments', FROM_BI10, UNTIL_BI10, $ch, NOW_BI10 );
	check_bi10( str_contains( $f['csv'], 'comments,2026-12-07,2026-12-21,data.created.total.n,13' ), 'cifra del total' );
	check_bi10( str_contains( $f['csv'], 'data.created.by_topic.stock.n,' . "\r\n" ) || str_contains( $f['csv'], 'data.created.by_topic.stock.n,' ), 'celda oculta sin cifra' );
	check_bi10( ! str_contains( $f['csv'], 'data.created.by_topic.stock.n,2' ), 'la celda oculta no lleva su conteo' );
	// Cualquier texto que no sea de lista cerrada se rechaza antes de escribirse.
	$cell = new ReflectionMethod( BuildReport::class, 'cell' );
	foreach ( array( '+57 300 123 4567', 'maria@example.com', 'https://x.co/?t=abc', "a\nb", '=HYPERLINK(1)', 'María', str_repeat( 'a', 81 ) ) as $bad ) {
		$rejected = false;
		try {
			$cell->invoke( null, $bad );
		} catch ( InvalidArgumentException ) {
			$rejected = true;
		}
		check_bi10( $rejected, 'texto rechazado: ' . json_encode( $bad ) );
	}
	check_bi10( "'-ab" === $cell->invoke( null, '-ab' ) && '' === $cell->invoke( null, null ) && '1' === $cell->invoke( null, true ) && '-5' === $cell->invoke( null, -5 ), 'una celda no puede empezar una fórmula' );
	check_bi10( '2026-12-20T15:00:00Z' === $cell->invoke( null, '2026-12-20 15:00:00.000000' ), 'las fechas salen en ISO' );
};

$cases['rebuild'] = static function (): void {
	$store = new Bi10Store();
	$all   = seed_all_bi10( $store );
	list( $reports, $assign ) = stack_bi10( $store );
	$calls    = array();
	$rebuild  = new RebuildWindow(
		$reports,
		$assign,
		static function ( string $from, string $until, string $now, bool $apply ) use ( &$calls ): array {
			$calls[] = array( $from, $until, $now, $apply );
			return array( 'written' => 0 );
		},
		static fn( string $from, string $until ): array => $all
	);
	$before = $store->count_all();
	$dry    = $rebuild->rebuild( FROM_BI10, UNTIL_BI10, NOW_BI10, false );
	check_bi10( 1 === preg_match( '/^[0-9a-f]{64}$/D', $dry['digest'] ) && array() === $dry['steps'] && $before === $store->count_all() && array() === $calls, 'calcular no escribe ni concilia' );
	$later = $rebuild->rebuild( FROM_BI10, UNTIL_BI10, '2026-12-20 18:00:00.000000', false, $dry['digest'] );
	check_bi10( $later['digest'] === $dry['digest'] && false === $later['changed'], 'la huella no depende de la hora de consulta' );
	// La ventana aún abierta no se recalcula con escritura; la cerrada sí.
	check_bi10( raises_bi10( InvalidArgumentException::class, fn() => $rebuild->rebuild( FROM_BI10, UNTIL_BI10, NOW_BI10, true ) ), 'una ventana que no terminó no se escribe' );
	check_bi10( raises_bi10( InvalidArgumentException::class, fn() => $rebuild->rebuild( '2026-09-18', '2026-12-20', NOW_BI10, false ) ), 'más de 92 días se rechaza' );
	$closed = '2026-12-20';
	$done   = $rebuild->rebuild( FROM_BI10, $closed, NOW_BI10, true );
	check_bi10( 1 === count( $calls ) && array( '2026-12-07 05:00:00.000000', '2026-12-20 05:00:00.000000', NOW_BI10, true ) === $calls[0], 'concilia el período UTC una vez' );
	check_bi10( 15 === $done['steps']['assign']['orders'], 'asigna el crédito de los quince pedidos' );
	$credits = count( $store->rows['order_credit'] ?? array() );
	check_bi10( 15 === $credits, 'un crédito por pedido' );
	check_bi10( $rebuild->rebuild( FROM_BI10, UNTIL_BI10, NOW_BI10, false )['digest'] !== $dry['digest'], 'asignar el crédito cambia el reporte de campañas' );
	$again = $rebuild->rebuild( FROM_BI10, $closed, NOW_BI10, true, $done['digest'] );
	check_bi10( $again['digest'] === $done['digest'] && false === $again['changed'] && count( $store->rows['order_credit'] ) === $credits, 'repetir no suma dos veces' );
	// Un evento tardío cambia la huella: la caché se invalida.
	signal_bi10( $store, 'late', 'comment.created', 'whatsapp', '2026-12-10 16:30:00.000000', array(
		'topic'        => 'price',
		'label_source' => 'rules',
	) );
	check_bi10( true === $rebuild->rebuild( FROM_BI10, $closed, NOW_BI10, true, $done['digest'] )['changed'], 'un evento tardío cambia la huella' );
	check_bi10( array() === $GLOBALS['bi10_effects'], 'sin efectos externos' );
	// Sin cierres, solo calcula.
	$bare = new RebuildWindow( $reports );
	check_bi10( array() === $bare->rebuild( FROM_BI10, $closed, NOW_BI10, true )['steps'], 'sin pasos configurados no hace nada más' );
};

$cases['contract'] = static function (): void {
	$root = dirname( __DIR__, 4 );
	// El checkout de Windows puede traer CRLF: el contrato se compara con saltos normalizados.
	$yaml = str_replace( "\r\n", "\n", (string) file_get_contents( $root . '/docs/chat-bsc/reportes.openapi.yaml' ) );
	check_bi10( '' !== $yaml, 'existe el contrato OpenAPI' );
	foreach ( array( 'operationId: Reports_get', 'operationId: Reports_export', 'x-wp-capability: bsc_chat_monitor', 'x-wp-capability: bsc_chat_configure', '/reports/{kind}:', '/reports/{kind}/export:' ) as $needle ) {
		check_bi10( str_contains( $yaml, $needle ), "contrato: {$needle}" );
	}
	foreach ( BuildReport::KINDS as $kind ) {
		check_bi10( str_contains( $yaml, $kind ), "contrato: reporte {$kind}" );
	}
	foreach ( BuildReport::KINDS as $kind ) {
		check_bi10( 1 === preg_match( '/\n\s+' . $kind . ':\n\s+summary:/', $yaml ), "contrato: ejemplo de {$kind}" );
	}
	check_bi10( str_contains( $yaml, "\n              example:\n" ), 'contrato: ejemplo de la exportación' );
	// Un campo de la respuesta que el contrato no nombra es un campo no documentado.
	$store = new Bi10Store();
	seed_all_bi10( $store );
	list( $reports ) = stack_bi10( $store );
	foreach ( BuildReport::KINDS as $kind ) {
		$r = $reports->build( $kind, FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
		foreach ( array_keys( $r ) as $field ) {
			check_bi10( str_contains( $yaml, $field . ':' ), "contrato: campo de primer nivel {$field}" );
		}
	}
	// El descriptor propuesto para el coordinador (routes/reports.php, no es archivo de esta ficha) se valida con las reglas reales.
	$text = ROUTES_BI10;
	$dir = sys_get_temp_dir() . '/bi10-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir . '/routes', 0700, true );
	try {
		file_put_contents( $dir . '/routes/reports.php', $text );
		$found = Routes::discover( $dir, true );
		check_bi10( array() === $found['rejected'], 'el descriptor se acepta: ' . json_encode( $found['rejected'] ) );
		check_bi10( isset( $found['accepted']['Reports_get'], $found['accepted']['Reports_export'] ), 'las dos operaciones quedan registradas' );
		$get = $found['accepted']['Reports_get'] ?? array();
		$exp = $found['accepted']['Reports_export'] ?? array();
		check_bi10( 'bsc_chat_monitor' === ( $get['capability'] ?? '' ) && 'bsc_chat_configure' === ( $exp['capability'] ?? '' ), 'capacidades: leer y exportar' );
		check_bi10( ReportsController::class === ( $get['handler']['class'] ?? '' ) && 'get' === $get['handler']['method'] && 'export' === $exp['handler']['method'], 'manejadores' );
		check_bi10( 'GET' === $get['method'] && 'GET' === $exp['method'] && 200 === $get['status'], 'ambas son lecturas' );
		$custom = $get['custom_query'];
		$legacy = $get['legacy_query'];
		check_bi10( Routes::valid_query( 'Reports_get', array(
			'from'    => '2026-12-07',
			'until'   => '2026-12-21',
			'channel' => 'whatsapp',
		), $legacy, $custom ), 'consulta válida' );
		check_bi10( ! Routes::valid_query( 'Reports_get', array(
			'from'  => '2026-12-07',
			'until' => '2026-12-21',
			'limit' => '5',
		), $legacy, $custom ), 'parámetro ajeno rechazado' );
		check_bi10( ! Routes::valid_query( 'Reports_get', array(
			'from'  => '2026-12-07 00:00:00',
			'until' => '2026-12-21',
		), $legacy, $custom ), 'fecha de longitud ajena rechazada' );
		check_bi10( ! Routes::valid_query( 'Reports_get', array(
			'from'    => '2026-12-07',
			'until'   => '2026-12-21',
			'channel' => 'web',
		), $legacy, $custom ), 'canal web rechazado' );
		check_bi10( array( 'kind' => '[a-z]{4,9}' ) === $get['markers'], 'el marcador del tipo' );
		foreach ( BuildReport::KINDS as $kind ) {
			check_bi10( 1 === preg_match( '/^(?:' . $get['markers']['kind'] . ')$/D', $kind ), "el marcador admite {$kind}" );
		}
		check_bi10( 0 === preg_match( '/^(?:' . $get['markers']['kind'] . ')$/D', '../etc' ), 'el marcador no admite rutas' );
	} finally {
		@unlink( $dir . '/routes/reports.php' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		@rmdir( $dir . '/routes' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rmdir_rmdir
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rmdir_rmdir
	}
};

/**
 * Pedidos del escenario de campañas, ya sembrados en el almacén; solo para asignar su crédito.
 *
 * @return list<array{order_id:int,paid_at:string,episode_id:string}>
 */
function seed_campaigns_extra_bi10(): array {
	$orders = array();
	foreach ( array_merge( range( 1, 6 ), range( 11, 12 ), range( 21, 27 ) ) as $order ) {
		$orders[] = array(
			'order_id'   => $order,
			'paid_at'    => '2026-12-09 15:00:00.000000',
			'episode_id' => uuid_bi10( 20000 + $order ),
		);
	}
	return $orders;
}

/**
 * Ejecuta algo que debe lanzar la excepción indicada.
 *
 * @param string   $class Clase esperada.
 * @param callable $run Operación.
 */
function raises_bi10( string $class, callable $run ): bool {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error instanceof $class;
	}
	return false;
}

// Tres órdenes de ejecución: normal, inverso y mezclado. Ningún caso depende de otro.
$names  = array_keys( $cases );
$orders = array(
	$names,
	array_reverse( $names ),
	array( 'rebuild', 'period', 'controller', 'products', 'service', 'export', 'campaigns', 'contract', 'hours', 'comments' ),
);
check_bi10( count( $names ) === count( $orders[2] ) && array_diff( $names, $orders[2] ) === array(), 'el orden mezclado cubre todos los casos' );
foreach ( $orders as $order ) {
	foreach ( $order as $name ) {
		$GLOBALS['bi10_effects'] = array();
		$cases[ $name ]();
	}
}
echo "BI10 en memoria OK\n";

// ===== MySQL real con prefijo propio. Se omite solo sin base desechable autorizada. =====
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "BI10 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "BI10 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_bi10( $conn instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Bi10Db {
	public string $last_error = '';

	public function __construct( private mysqli $conn, public string $prefix ) {}

	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->conn->real_escape_string( $v ) . "'", $values ) );
	}

	public function query( string $sql ): bool {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}

	public function get_results( string $sql, string $format ): array {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( Bi10Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Bi10Db( $conn, $prefix );
$owned  = false;
$code   = 0;
try {
	check_bi10( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	$mem        = new Bi10Store();
	$mem_orders = seed_all_bi10( $mem );
	$real_ord   = seed_all_bi10( $real );
	list( $mem_reports, $mem_assign ) = stack_bi10( $mem );
	list( $real_reports, $real_assign ) = stack_bi10( $real );
	$mem_assign->assign( $mem_orders );
	$real_assign->assign( $real_ord );
	$real_assign->assign( array_reverse( $real_ord ) );
	foreach ( BuildReport::KINDS as $kind ) {
		$a = $mem_reports->build( $kind, FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
		$b = $real_reports->build( $kind, FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 );
		check_bi10( $a === $b, "MySQL: el reporte {$kind} coincide con el de memoria" );
		walk_bi10( $b['data'], 5 );
		clean_bi10( $b );
		check_bi10( $b === $real_reports->build( $kind, FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 ), "MySQL: {$kind} repetible" );
	}
	check_bi10( $mem_reports->export( 'products', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 ) === $real_reports->export( 'products', FROM_BI10, UNTIL_BI10, array( 'whatsapp', 'instagram' ), NOW_BI10 ), 'MySQL: la exportación coincide' );
	check_bi10( 15 === count( $real->read( 'order_credit', '2026-12-01 00:00:00.000000', '2026-12-31 00:00:00.000000', null, null, AttributionPolicy::MODEL ) ), 'MySQL: un crédito por pedido y modelo' );
	$one = new RebuildWindow( $real_reports, $real_assign, null, static fn(): array => $real_ord );
	$d1  = $one->rebuild( FROM_BI10, '2026-12-20', NOW_BI10, true )['digest'];
	$d2  = $one->rebuild( FROM_BI10, '2026-12-20', NOW_BI10, true )['digest'];
	check_bi10( $d1 === $d2 && $d1 === ( new RebuildWindow( $mem_reports ) )->rebuild( FROM_BI10, '2026-12-20', NOW_BI10, false )['digest'], 'MySQL: la huella es repetible y coincide con la de memoria' );
	check_bi10( array() === $GLOBALS['bi10_effects'], 'MySQL: sin efectos externos' );
	echo "BI10 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI10 MySQL falló: ' . $error->getMessage() . "\n" );
	$code = 1;
} finally {
	if ( $owned ) {
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
	}
	$conn->close();
}
if ( 0 === $code ) {
	echo "BI10 OK\n";
}
exit( $code );

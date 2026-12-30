<?php
/**
 * BI04: libro de cobros, devoluciones y líneas.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\ReconcilePayments;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Infrastructure\Analytics\WooOrderReader;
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

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi04( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI04 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Ejecuta algo que debe lanzar la excepción indicada.
 *
 * @param string   $class Clase esperada.
 * @param callable $run Operación.
 */
function raises_bi04( string $class, callable $run ): bool {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error instanceof $class;
	}
	return false;
}

// Efectos externos que la reconstrucción jamás debe provocar: Pixel, GA4, correo, mensajes.
$GLOBALS['bi04_outbound'] = 0;
foreach ( array( 'do_action', 'wp_remote_post', 'wp_remote_request', 'wp_mail', 'wp_schedule_single_event', 'as_enqueue_async_action' ) as $name ) {
	eval( "function {$name}( ...\$args ) { ++\$GLOBALS['bi04_outbound']; return null; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Espías de prueba.
}

/** Almacén en memoria con la semántica del real: hechos inmutables y conflicto ante la misma clave. */
class Bi04Store implements AnalyticsStore {
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();
	public bool $fail  = false;

	private const KEY  = array(
		'movements' => 'evidence_key',
		'signals'   => 'event_key',
	);
	private const TIME = array(
		'movements' => 'effective_at',
		'signals'   => 'occurred_at',
	);

	public function put( string $table, array $fact ): void {
		if ( $this->fail ) {
			throw new RuntimeException( 'Analytics write failed.' );
		}
		$key = $fact[ self::KEY[ $table ] ];
		if ( isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$out = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			$at = $row[ self::TIME[ $table ] ];
			if ( $at >= $from && $at < $until ) {
				unset( $row['evidence_key'], $row['event_key'] );
				$out[] = $row;
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( json_encode( $a ), json_encode( $b ) ) );
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}
}

/** Fecha de WooCommerce. */
final class Bi04Date {
	public function __construct( private int $ts ) {}

	public function getTimestamp(): int {
		return $this->ts;
	}
}

/** Línea de pedido o de devolución. */
final class Bi04Item {
	public function __construct( private array $d ) {}

	public function get_id(): int {
		return $this->d['id'];
	}

	public function get_product_id(): int {
		return $this->d['product'];
	}

	public function get_variation_id(): int {
		return $this->d['variation'] ?? 0;
	}

	public function get_quantity(): int {
		return $this->d['qty'];
	}

	public function get_total(): string {
		return (string) $this->d['total'];
	}

	public function get_meta( string $key, bool $single = true ): string {
		return '_refunded_item_id' === $key ? (string) ( $this->d['parent'] ?? 0 ) : '';
	}
}

/** Pedido falso: cualquier método fuera de la lista (datos personales, escritura) lanza. */
class WC_Order {
	public function __construct( public array $d ) {}

	public function __call( string $name, array $args ) {
		throw new RuntimeException( 'llamada prohibida: ' . $name );
	}

	public function read_meta_data( bool $force = false ): void {}

	public function get_id(): int {
		return $this->d['id'];
	}

	public function get_type(): string {
		return 'shop_order';
	}

	public function get_payment_method(): string {
		return $this->d['method'];
	}

	public function get_transaction_id(): string {
		return $this->d['tid'] ?? '';
	}

	public function get_meta( string $key, bool $single = true ): string {
		return (string) ( $this->d['meta'][ $key ] ?? '' );
	}

	public function get_total(): string {
		return (string) $this->d['total'];
	}

	public function get_currency(): string {
		return $this->d['currency'] ?? 'COP';
	}

	public function get_date_paid(): ?Bi04Date {
		return isset( $this->d['paid'] ) ? new Bi04Date( $this->d['paid'] ) : null;
	}

	public function is_paid(): bool {
		return in_array( $this->d['status'] ?? 'pending', array( 'processing', 'completed' ), true );
	}

	public function has_status( array|string $status ): bool {
		return in_array( $this->d['status'] ?? 'pending', (array) $status, true );
	}

	public function get_items( string $type = 'line_item' ): array {
		return array_map( static fn( array $i ): Bi04Item => new Bi04Item( $i ), $this->d['items'] ?? array() );
	}

	public function get_refunds(): array {
		return array_map( static fn( array $r ): WC_Order_Refund => new WC_Order_Refund( $r ), $this->d['refunds'] ?? array() );
	}
}

/** Devolución falsa. */
class WC_Order_Refund extends WC_Order {
	public function get_type(): string {
		return 'shop_order_refund';
	}

	public function get_parent_id(): int {
		return $this->d['parent'];
	}

	public function get_date_created(): ?Bi04Date {
		return isset( $this->d['at'] ) ? new Bi04Date( $this->d['at'] ) : null;
	}

	public function get_amount(): string {
		return (string) $this->d['amount'];
	}
}

/**
 * Registra los pedidos que verá `wc_get_orders`.
 *
 * @param list<array<string,mixed>> $orders Pedidos.
 */
function wc_world_bi04( array $orders ): void {
	$GLOBALS['bi04_wc'] = array(
		'orders' => $orders,
		'calls'  => array(),
	);
}

/**
 * Doble de `wc_get_orders` con filtro por rango y paginación.
 *
 * @param array<string,mixed> $args Argumentos.
 */
function wc_get_orders( array $args ): array {
	$GLOBALS['bi04_wc']['calls'][] = $args;
	$out                            = array();
	if ( 'shop_order' === $args['type'] ) {
		list( $a, $b ) = array_map( 'intval', explode( '...', $args['date_paid'] ) );
		foreach ( $GLOBALS['bi04_wc']['orders'] as $o ) {
			if ( isset( $o['paid'] ) && $o['paid'] >= $a && $o['paid'] <= $b ) {
				$out[] = new WC_Order( $o );
			}
		}
	} else {
		list( $a, $b ) = array_map( 'intval', explode( '...', $args['date_created'] ) );
		foreach ( $GLOBALS['bi04_wc']['orders'] as $o ) {
			foreach ( $o['refunds'] ?? array() as $r ) {
				if ( $r['at'] >= $a && $r['at'] <= $b ) {
					$out[] = new WC_Order_Refund( $r );
				}
			}
		}
	}
	return array_slice( $out, ( $args['paged'] - 1 ) * $args['limit'], $args['limit'] );
}

/**
 * Doble de `wc_get_order`.
 *
 * @param int $id Pedido.
 */
function wc_get_order( int $id ): ?WC_Order {
	foreach ( $GLOBALS['bi04_wc']['orders'] as $o ) {
		if ( $o['id'] === $id ) {
			return new WC_Order( $o );
		}
	}
	return null;
}

// Criterio de pago: sin la función del tema el lector no arranca; con ella se usa la regla real de la tienda.
check_bi04( raises_bi04( RuntimeException::class, fn() => new WooOrderReader() ), 'sin criterio de pago el lector no arranca' );
define( 'ABSPATH', __DIR__ );
function bsc_is_wompi_gateway_id( $gateway_id ): bool {
	return in_array( (string) $gateway_id, array( 'wompi', 'wompi_wwp' ), true );
}
require_once __DIR__ . '/../../../../inc/analytics/orders.php';

/**
 * Convierte un instante UTC de texto en segundos.
 *
 * @param string $utc Fecha UTC.
 */
function ts_bi04( string $utc ): int {
	return (int) ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->format( 'U' );
}

/**
 * Pedido normalizado del contrato de `ReconcilePayments`.
 *
 * @param int                 $id Pedido.
 * @param array<string,mixed> $over Sustituciones.
 * @return array<string,mixed>
 */
function order_bi04( int $id, array $over = array() ): array {
	return array_merge(
		array(
			'order_id'       => $id,
			'currency'       => 'COP',
			'total_minor'    => 10000000,
			'source'         => 'wompi',
			'paid'           => true,
			'paid_at'        => '2026-12-15 20:00:00.000000',
			'proof'          => 'W-' . $id,
			'approved_minor' => 10000000,
			'lines'          => array(
				array( 'item_id' => 1, 'product_id' => 10, 'variation_id' => 11, 'qty' => 2, 'net_minor' => 6000000 ),
				array( 'item_id' => 2, 'product_id' => 22, 'variation_id' => 0, 'qty' => 1, 'net_minor' => 3000000 ),
			),
			'refunds'        => array(),
		),
		$over
	);
}

/**
 * Devolución normalizada.
 *
 * @param int                 $id Devolución.
 * @param string              $at Instante UTC.
 * @param int                 $amount Importe.
 * @param array<int,array>    $lines Líneas devueltas.
 * @return array<string,mixed>
 */
function refund_bi04( int $id, string $at, int $amount, array $lines = array() ): array {
	return array(
		'refund_id'    => $id,
		'at'           => $at,
		'amount_minor' => $amount,
		'lines'        => $lines,
	);
}

/**
 * Lectores paginados de dos en dos, como lo haría el lector real con 100.
 *
 * @param array<int,array<string,mixed>> $paid Pedidos que devuelve el lector de pagos.
 * @param array<int,array<string,mixed>> $refunded Pedidos que devuelve el lector de devoluciones.
 * @return array{0:callable,1:callable}
 */
function readers_bi04( array $paid, array $refunded ): array {
	return array(
		static fn( string $f, string $u, int $p ): array => array_slice( array_values( $paid ), ( $p - 1 ) * 2, 2 ),
		static fn( string $f, string $u, int $p ): array => array_slice( array_values( $refunded ), ( $p - 1 ) * 2, 2 ),
	);
}

/**
 * Arma la operación.
 *
 * @param AnalyticsStore                 $store Almacén.
 * @param array<int,array<string,mixed>> $paid Pedidos pagados.
 * @param array<int,array<string,mixed>> $refunded Pedidos con devolución.
 */
function op_bi04( AnalyticsStore $store, array $paid, array $refunded = array() ): ReconcilePayments {
	list( $a, $b ) = readers_bi04( $paid, $refunded );
	return new ReconcilePayments( $store, $a, $b );
}

const FROM_BI04 = '2026-11-20 00:00:00.000000';
const NOW_BI04  = '2026-12-19 12:00:00.000000';

/**
 * Totales del libro por moneda desde el almacén.
 *
 * @param AnalyticsStore $store Almacén.
 * @return array<string,mixed>
 */
function money_bi04( AnalyticsStore $store ): array {
	return MoneyMovement::totals( $store->read( 'movements', FROM_BI04, NOW_BI04 ) );
}

// 1. Dos productos y dos avisos equivalen a una venta; devolución al día siguiente se resta por fecha y SKU.
$cases = array(
	'venta, avisos repetidos y devolución al día siguiente' => static function (): void {
		$store  = new Bi04Store();
		$sold   = order_bi04(
			1001,
			array(
				'refunds' => array(
					refund_bi04( 501, '2026-12-16 15:00:00.000000', 3000000, array( array( 'parent_item_id' => 1, 'product_id' => 10, 'variation_id' => 11, 'qty' => 1, 'net_minor' => 3000000 ) ) ),
					refund_bi04( 502, '2026-12-17 15:00:00.000000', 1000000 ),
				),
			)
		);
		$report = op_bi04( $store, array( $sold, $sold ), array( $sold, $sold ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( 1 === $report['sales'] && 1 === $report['orders'], 'dos avisos son una venta: ' . json_encode( $report ) );
		check_bi04( 3 === $report['notices'], 'los avisos repetidos se cuentan aparte' );
		check_bi04( 3 === $report['written']['movements'] && 3 === $report['written']['lines'], 'un cobro, dos devoluciones y tres líneas: ' . json_encode( $report['written'] ) );
		$money = money_bi04( $store );
		check_bi04( 10000000 === $money['COP']['payments'] && 4000000 === $money['COP']['refunds'] && 6000000 === $money['COP']['net'], 'cobro único y devoluciones restan: ' . json_encode( $money ) );
		check_bi04( 10000000 === $money['COP']['days']['2026-12-15']['payments'] && 3000000 === $money['COP']['days']['2026-12-16']['refunds'] && 1000000 === $money['COP']['days']['2026-12-17']['refunds'], 'cada importe va en su fecha de Bogotá' );
		$lines = MoneyMovement::by_day_sku( $store->read( 'signals', FROM_BI04, NOW_BI04 ) );
		check_bi04( array( 'units' => 2, 'net_minor' => 6000000 ) === $lines['COP']['2026-12-15']['v11'] && array( 'units' => 1, 'net_minor' => 3000000 ) === $lines['COP']['2026-12-15']['p22'], 'dos productos vendidos con su neto' );
		check_bi04( array( 'units' => -1, 'net_minor' => -3000000 ) === $lines['COP']['2026-12-16']['v11'] && ! isset( $lines['COP']['2026-12-16']['p22'] ), 'la devolución resta en su día y SKU' );
		check_bi04( 9000000 === $lines['COP']['2026-12-15']['v11']['net_minor'] + $lines['COP']['2026-12-15']['p22']['net_minor'] && 10000000 === $money['COP']['days']['2026-12-15']['payments'], 'el importe del pedido vive solo en el cobro; las líneas llevan su neto' );
		$kinds = array_column( $report['unassigned'], 'kind' );
		sort( $kinds );
		check_bi04( array( 'order_minus_lines', 'refund_without_lines' ) === $kinds, 'diferencias sin asignar visibles: ' . json_encode( $report['unassigned'] ) );
		foreach ( $store->read( 'signals', FROM_BI04, NOW_BI04 ) as $row ) {
			check_bi04( 'web' === $row['channel'] && ! array_key_exists( 'episode_id', $row ) && $row['expires_at'] > $row['occurred_at'], 'la línea no lleva episodio ni datos personales' );
		}
	},
	'reembolso previo a pago queda pendiente hasta conciliar' => static function (): void {
		$store  = new Bi04Store();
		$early  = order_bi04( 1002, array( 'paid_at' => '2026-12-18 10:00:00.000000', 'refunds' => array( refund_bi04( 600, '2026-12-18 09:00:00.000000', 500000 ) ) ) );
		$ghost  = order_bi04( 1003, array( 'paid' => false, 'paid_at' => null, 'proof' => null, 'lines' => array(), 'refunds' => array( refund_bi04( 601, '2026-12-18 09:00:00.000000', 100000 ) ) ) );
		$big    = order_bi04( 1004, array( 'paid_at' => '2026-12-14 10:00:00.000000', 'total_minor' => 1000000, 'approved_minor' => 1000000, 'lines' => array(), 'refunds' => array( refund_bi04( 602, '2026-12-14 11:00:00.000000', 1500000 ) ) ) );
		$report = op_bi04( $store, array( $early, $big ), array( $ghost ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		$why    = array_column( $report['pending'], 'reason', 'order_id' );
		check_bi04( array( 1002 => 'before_payment', 1003 => 'no_payment', 1004 => 'exceeds_payment' ) === $why, 'tres devoluciones pendientes: ' . json_encode( $report['pending'] ) );
		$money = money_bi04( $store );
		check_bi04( 0 === $money['COP']['refunds'] && 11000000 === $money['COP']['net'], 'lo pendiente no resta del neto' );
		check_bi04( 0 === count( array_filter( $store->read( 'signals', FROM_BI04, NOW_BI04 ), static fn( array $r ): bool => 'line.refunded' === $r['kind'] ) ), 'sin líneas devueltas mientras esté pendiente' );
		// Conciliación: el origen corrige la fecha de la devolución y el siguiente reproceso la asienta.
		$fixed = order_bi04( 1002, array( 'paid_at' => '2026-12-18 10:00:00.000000', 'refunds' => array( refund_bi04( 600, '2026-12-18 11:00:00.000000', 500000 ) ) ) );
		$again = op_bi04( $store, array( $fixed, $big ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( array( 1004 ) === array_column( $again['pending'], 'order_id' ), 'tras conciliar solo queda lo que sigue pendiente' );
		check_bi04( 500000 === money_bi04( $store )['COP']['refunds'], 'la devolución conciliada se asienta una vez' );
	},
	'monedas separadas, sin verificar, rechazadas y conflictos' => static function (): void {
		$store   = new Bi04Store();
		$usd     = order_bi04( 1010, array( 'currency' => 'USD', 'total_minor' => 5000, 'approved_minor' => 5000, 'lines' => array(), 'refunds' => array( refund_bi04( 700, '2026-12-16 10:00:00.000000', 1000 ) ) ) );
		$cop     = order_bi04( 1011, array( 'lines' => array() ) );
		$mxn     = order_bi04( 1012, array( 'currency' => 'MXN' ) );
		$cod     = order_bi04( 1013, array( 'source' => 'cod', 'proof' => null ) );
		$twin_a  = order_bi04( 1014, array( 'proof' => 'W-TWIN', 'lines' => array() ) );
		$twin_b  = order_bi04( 1015, array( 'proof' => 'W-TWIN', 'lines' => array() ) );
		$cents   = order_bi04( 1016, array( 'approved_minor' => 9999999 ) );
		$report  = op_bi04( $store, array( $usd, $cop, $mxn, $cod, $twin_a, $twin_b, $cents ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		$money   = money_bi04( $store );
		check_bi04( 5000 === $money['USD']['payments'] && 1000 === $money['USD']['refunds'] && 10000000 === $money['COP']['payments'] && array( 'COP', 'USD' ) === array_keys( $money ), 'cada moneda por separado: ' . json_encode( $money ) );
		check_bi04( array( array( 'order_id' => 1012, 'reason' => 'currency' ) ) === $report['rejected'], 'moneda no admitida queda rechazada y visible' );
		check_bi04( array( array( 'order_id' => 1013, 'reason' => 'no_external_proof' ) ) === $report['unverified'], 'cobro sin prueba externa queda sin verificar' );
		$reasons = array_column( $report['conflicts'], 'reason' );
		sort( $reasons );
		check_bi04( array( 'amount_mismatch', 'same_proof_different_fact' ) === $reasons, 'prueba repetida en dos pedidos y monto aprobado distinto son conflictos: ' . json_encode( $report['conflicts'] ) );
		check_bi04( 3 === count( $store->rows['movements'] ), 'ninguna versión conflictiva se asienta' );
		// Un hecho ya guardado con otro importe no se reescribe.
		$store2 = new Bi04Store();
		$store2->put( 'movements', MoneyMovement::make( 'payment', 'wompi', 'W-1020', 1020, 123456, 'COP', '2026-12-15 20:00:00.000000', '2026-12-15 20:00:00.000000' ) );
		$report = op_bi04( $store2, array( order_bi04( 1020, array( 'lines' => array() ) ) ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( array( 'stored_fact_differs' ) === array_column( $report['conflicts'], 'reason' ) && 123456 === money_bi04( $store2 )['COP']['payments'], 'un conflicto con lo guardado se informa sin reescribir' );
	},
	'período, tarde, idempotencia y orden' => static function (): void {
		$old    = order_bi04( 1030, array( 'paid_at' => '2026-11-01 10:00:00.000000', 'refunds' => array( refund_bi04( 800, '2026-12-05 10:00:00.000000', 2000000 ) ) ) );
		$store  = new Bi04Store();
		$window = array( '2026-12-01 00:00:00.000000', '2026-12-10 00:00:00.000000' );
		$run    = op_bi04( $store, array(), array( $old ) )->reconcile( $window[0], $window[1], NOW_BI04 );
		check_bi04( 0 === $run['sales'] && 1 === $run['written']['movements'] && 2000000 === -$store->read( 'movements', $window[0], $window[1] )[0]['amount_minor'], 'devolución tardía en el período; el cobro anterior no se reescribe: ' . json_encode( $run ) );
		check_bi04( array() === $run['pending'], 'el cobro anterior al período sí cuenta como prueba' );
		foreach ( array( array( NOW_BI04, FROM_BI04 ), array( FROM_BI04, '2026-12-19 12:00:00.000001' ), array( '2026-09-01 00:00:00.000000', '2026-09-02 00:00:00.000000' ), array( '2026-09-20 00:00:00.000000', '2026-12-19 00:00:00.000000' ) ) as $bad ) {
			check_bi04( raises_bi04( InvalidArgumentException::class, fn() => op_bi04( new Bi04Store(), array() )->reconcile( $bad[0], $bad[1], NOW_BI04 ) ), 'período inválido ' . json_encode( $bad ) );
		}
		$orders = array(
			order_bi04( 1040, array( 'refunds' => array( refund_bi04( 810, '2026-12-16 15:00:00.000000', 1000000 ) ) ) ),
			order_bi04( 1041, array( 'paid_at' => '2026-12-16 02:00:00.000000' ) ),
			order_bi04( 1042, array( 'paid_at' => '2026-12-17 02:00:00.000000', 'currency' => 'USD', 'total_minor' => 900, 'approved_minor' => 900, 'lines' => array() ) ),
		);
		$first  = new Bi04Store();
		$r1     = op_bi04( $first, $orders )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		$before = $first->rows;
		$r2     = op_bi04( $first, $orders )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( $before === $first->rows && $r1 === $r2, 'repetir no cambia el libro ni el informe' );
		$second = new Bi04Store();
		op_bi04( $second, array_reverse( $orders ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		ksort( $first->rows['movements'] );
		ksort( $second->rows['movements'] );
		ksort( $first->rows['signals'] );
		ksort( $second->rows['signals'] );
		check_bi04( $first->rows === $second->rows, 'el resultado no depende del orden de llegada' );
		$dry = new Bi04Store();
		$r3  = op_bi04( $dry, $orders )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04, false );
		check_bi04( array() === $dry->rows && $r3['written'] === $r1['written'], 'simular no escribe y cuenta lo mismo' );
		$cut = new ReconcilePayments( new Bi04Store(), static fn( string $f, string $u, int $p ): array => array( order_bi04( 2000 + $p ) ), static fn(): array => array(), 3 );
		$r4  = $cut->reconcile( FROM_BI04, NOW_BI04, NOW_BI04, false );
		check_bi04( false === $r4['complete'] && 3 === $r4['orders'], 'si se llega al tope de páginas el informe lo dice' );
		$broken       = new Bi04Store();
		$broken->fail = true;
		check_bi04( raises_bi04( RuntimeException::class, fn() => op_bi04( $broken, $orders )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 ) ), 'un fallo real del almacén se propaga' );
		$changed = order_bi04( 1040, array( 'total_minor' => 1 ) );
		$r5      = op_bi04( new Bi04Store(), array( $orders[0] ), array( $changed ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( array( 'order_changed_between_reads' ) === array_column( $r5['conflicts'], 'reason' ) && 0 === $r5['written']['movements'], 'un pedido que cambia entre lecturas no se asienta' );
		$lines_over = order_bi04( 1050, array( 'refunds' => array( refund_bi04( 820, '2026-12-16 15:00:00.000000', 1000000, array( array( 'parent_item_id' => 1, 'product_id' => 10, 'variation_id' => 11, 'qty' => 1, 'net_minor' => 3000000 ) ) ) ) ) );
		$s6         = new Bi04Store();
		$r6         = op_bi04( $s6, array( $lines_over ) )->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
		check_bi04( in_array( 'lines_exceed_refund', array_column( $r6['unassigned'], 'kind' ), true ) && 2 === $r6['written']['lines'], 'líneas que superan la devolución no se asientan' );
	},
	'conciliar con el fixture de BI01' => static function (): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/analytics/ledger.json' ), true );
		$facts   = array();
		$skipped = 0;
		$totals  = array();
		foreach ( $fixture['orders'] as $order ) {
			$totals[ (int) substr( $order['id'], 1 ) ] = array( 'total_minor' => $order['total'], 'currency' => 'COP' );
		}
		foreach ( $fixture['events'] as $event ) {
			try {
				$at      = ( new DateTimeImmutable( $event['at'], new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d H:i:s.u' );
				$facts[] = MoneyMovement::make( 'refund' === $event['kind'] ? 'refund' : 'payment', $event['method'], $event['id'], (int) substr( $event['order'], 1 ), $event['amount'], $fixture['currency'], $at, $at );
			} catch ( InvalidArgumentException $error ) {
				++$skipped;
			}
		}
		check_bi04( 1 === $skipped, 'la visita a gracias no es un movimiento' );
		$set = MoneyMovement::dedupe( $facts );
		check_bi04( 1 === $set['duplicates'] && array() === $set['conflicts'], 'el cobro Wompi repetido se descarta' );
		$held = MoneyMovement::hold( $set['unique'] );
		check_bi04( array() === $held['pending'], 'ninguna devolución del fixture espera' );
		$rows = array_map( static function ( array $f ): array {
			unset( $f['evidence_key'] );
			return $f;
		}, $held['ready'] );
		$sum  = MoneyMovement::totals( $rows )['COP'];
		$exp  = $fixture['expected'];
		$days = array_map( static fn( array $d ): int => $d['payments'], $sum['days'] );
		$ref  = array_filter( array_map( static fn( array $d ): int => $d['refunds'], $sum['days'] ) );
		$net  = array_map( static fn( array $d ): int => $d['net'], $sum['days'] );
		check_bi04( $exp['payments'] === $days, 'cobros por día de Bogotá: ' . json_encode( $days ) );
		check_bi04( $exp['refunds'] === $ref, 'devoluciones por día: ' . json_encode( $ref ) );
		check_bi04( $exp['net'] === $sum['net'] && $exp['netByDay'] === $net, 'neto total y diario' );
		$state = MoneyMovement::orders( $totals, $rows )['COP'];
		check_bi04( $exp['paidOrders'] === $state['paid_orders'] && $exp['deposit'] === $state['deposit_minor'] && $exp['remaining'] === $state['remaining_minor'] && 1 === $state['partial_orders'], 'abonos separados de ventas cobradas: ' . json_encode( $state ) );
	},
	'lector de WooCommerce: páginas, privacidad y criterio de pago' => static function (): void {
		$orders = array();
		for ( $i = 1; $i <= 205; $i++ ) {
			$orders[] = array(
				'id'     => $i,
				'method' => 'wompi',
				'tid'    => 'T' . $i,
				'meta'   => array( '_bsc_wompi_approved_id' => 'T' . $i, '_bsc_wompi_approved_cents' => '1000000' ),
				'total'  => '10000.00',
				'paid'   => ts_bi04( '2026-12-15 20:00:00' ),
				'status' => 'processing',
				'items'  => array( array( 'id' => $i * 10, 'product' => 5, 'variation' => 6, 'qty' => 2, 'total' => '9000.00' ) ),
			);
		}
		$orders[] = array( 'id' => 900, 'method' => 'cod', 'tid' => '', 'total' => '5000.00', 'paid' => ts_bi04( '2026-12-16 20:00:00' ), 'status' => 'processing', 'items' => array( array( 'id' => 1, 'product' => 5, 'qty' => 1, 'total' => '5000.00' ) ) );
		$orders[] = array( 'id' => 901, 'method' => 'cod', 'tid' => 'CODOK', 'total' => '5000.00', 'paid' => ts_bi04( '2026-12-16 21:00:00' ), 'status' => 'processing' );
		$orders[] = array( 'id' => 902, 'method' => 'wompi', 'tid' => 'X', 'meta' => array( '_bsc_wompi_approved_id' => 'Y' ), 'total' => '5000.00', 'paid' => ts_bi04( '2026-12-16 22:00:00' ), 'status' => 'processing' );
		$orders[] = array(
			'id'      => 950,
			'method'  => 'wompi',
			'tid'     => 'T950',
			'meta'    => array( '_bsc_wompi_approved_id' => 'T950' ),
			'total'   => '10000.00',
			'paid'    => ts_bi04( '2026-10-01 20:00:00' ),
			'status'  => 'processing',
			'items'   => array( array( 'id' => 77, 'product' => 8, 'variation' => 9, 'qty' => 2, 'total' => '9000.00' ) ),
			'refunds' => array(
				array( 'id' => 9001, 'parent' => 950, 'at' => ts_bi04( '2026-12-16 15:00:00' ), 'amount' => '-4500.00', 'items' => array( array( 'id' => 5, 'product' => 8, 'variation' => 9, 'qty' => -1, 'total' => '-4500.00', 'parent' => 77 ) ) ),
				array( 'id' => 9002, 'parent' => 950, 'at' => ts_bi04( '2026-12-16 16:00:00' ), 'amount' => '-100.00' ),
			),
		);
		wc_world_bi04( $orders );
		$reader = new WooOrderReader();
		$seen   = array();
		for ( $page = 1; $page <= 5; $page++ ) {
			$rows = $reader->paid_page( FROM_BI04, NOW_BI04, $page );
			array_push( $seen, ...$rows );
			check_bi04( ( 1 === $page || 2 === $page ? 100 : ( 3 === $page ? 8 : 0 ) ) === count( $rows ), "página {$page} de pagos: " . count( $rows ) );
		}
		check_bi04( raises_bi04( InvalidArgumentException::class, fn() => $reader->paid_page( FROM_BI04, NOW_BI04, 0 ) ), 'página cero' );
		$args = $GLOBALS['bi04_wc']['calls'][0];
		check_bi04( 'shop_order' === $args['type'] && 100 === $args['limit'] && ts_bi04( '2026-11-20 00:00:00' ) . '...' . ( ts_bi04( '2026-12-19 12:00:00' ) - 1 ) === $args['date_paid'], 'consulta paginada con fin exclusivo' );
		$by = array_column( $seen, null, 'order_id' );
		check_bi04( true === $by[1]['paid'] && 'T1' === $by[1]['proof'] && 1000000 === $by[1]['total_minor'] && 1000000 === $by[1]['approved_minor'] && 900000 === $by[1]['lines'][0]['net_minor'] && 5 === $by[1]['lines'][0]['product_id'] && 6 === $by[1]['lines'][0]['variation_id'] && '2026-12-15 20:00:00.000000' === $by[1]['paid_at'], 'pedido Wompi normalizado' );
		check_bi04( false === $by[900]['paid'] && array() === $by[900]['lines'] && null === $by[900]['paid_at'], 'COD sin transacción no cuenta como cobro' );
		check_bi04( true === $by[901]['paid'] && 'cod' === $by[901]['source'] && 'CODOK' === $by[901]['proof'], 'COD con transacción sí cuenta' );
		check_bi04( false === $by[902]['paid'], 'aprobación Wompi distinta de la transacción no cuenta' );
		$all = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			array_push( $all, ...$reader->refunded_page( '2026-12-16 00:00:00.000000', '2026-12-17 00:00:00.000000', $page ) );
		}
		check_bi04( array( 950 ) === array_column( $all, 'order_id' ), 'dos devoluciones del mismo pedido traen el pedido una vez' );
		$o = $all[0];
		check_bi04( 2 === count( $o['refunds'] ) && 450000 === $o['refunds'][0]['amount_minor'] && 77 === $o['refunds'][0]['lines'][0]['parent_item_id'] && 1 === $o['refunds'][0]['lines'][0]['qty'] && 450000 === $o['refunds'][0]['lines'][0]['net_minor'] && '2026-12-16 15:00:00.000000' === $o['refunds'][0]['at'], 'devolución con línea y sin signo' );
		check_bi04( array() === $o['refunds'][1]['lines'] && 10000 === $o['refunds'][1]['amount_minor'], 'devolución sin detalle de productos' );
		check_bi04( false === array_key_exists( 'billing', $o ) && array( 'order_id', 'currency', 'total_minor', 'source', 'paid', 'paid_at', 'proof', 'approved_minor', 'lines', 'refunds' ) === array_keys( $o ), 'solo campos del contrato, sin datos personales' );
		// El pedido pagado antes del período y la devolución en él se concilian de punta a punta con el lector real.
		$store = new Bi04Store();
		$op    = new ReconcilePayments( $store, $reader->paid_page( ... ), $reader->refunded_page( ... ) );
		$rep   = $op->reconcile( '2026-12-16 00:00:00.000000', '2026-12-17 00:00:00.000000', NOW_BI04 );
		$money = money_bi04( $store );
		check_bi04( 3 === $rep['written']['movements'] && 1 === $rep['written']['lines'] && 1 === $rep['sales'] && 500000 === $money['COP']['payments'] && 460000 === $money['COP']['refunds'], 'devoluciones tardías y COD con el lector real: ' . json_encode( $rep ) );
		check_bi04( in_array( 'refund_without_lines', array_column( $rep['unassigned'], 'kind' ), true ), 'la devolución sin detalle queda sin asignar' );
	},
);

$order = array_keys( $cases );
foreach ( array( $order, array_reverse( $order ), array( $order[2], $order[0], $order[4], $order[1], $order[3], $order[5] ) ) as $pass => $names ) {
	foreach ( $names as $name ) {
		$GLOBALS['bi04_wc'] = array( 'orders' => array(), 'calls' => array() );
		$cases[ $name ]();
	}
}
check_bi04( 0 === $GLOBALS['bi04_outbound'], 'la reconstrucción no envió Pixel, GA4, correo ni mensajes' );
echo "BI04 en memoria OK\n";

// MySQL real con prefijo propio. Se omite solo sin base desechable autorizada.
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "BI04 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "BI04 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_bi04( $conn instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Bi04Db {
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
class_alias( Bi04Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Bi04Db( $conn, $prefix );
$owned  = false;
$code   = 0;
try {
	check_bi04( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	$sold   = order_bi04(
		3001,
		array(
			'refunds' => array(
				refund_bi04( 901, '2026-12-16 15:00:00.000000', 3000000, array( array( 'parent_item_id' => 1, 'product_id' => 10, 'variation_id' => 11, 'qty' => 1, 'net_minor' => 3000000 ) ) ),
				refund_bi04( 902, '2026-12-15 19:00:00.000000', 100000 ),
			),
		)
	);
	$usd    = order_bi04( 3002, array( 'currency' => 'USD', 'total_minor' => 5000, 'approved_minor' => 5000, 'lines' => array() ) );
	$op     = op_bi04( $real, array( $sold, $sold, $usd ), array( $sold ) );
	$first  = $op->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
	$count  = static fn( string $table ): string => (string) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_{$table}`" );
	check_bi04( '3' === $count( 'movements' ) && '3' === $count( 'signals' ), 'MySQL: tres movimientos y tres líneas' );
	$second = $op->reconcile( FROM_BI04, NOW_BI04, NOW_BI04 );
	check_bi04( '3' === $count( 'movements' ) && '3' === $count( 'signals' ) && $first === $second, 'MySQL: repetir no duplica' );
	check_bi04( array( array( 'order_id' => 3001, 'kind' => 'refund', 'amount_minor' => -100000, 'currency' => 'COP', 'effective_at' => '2026-12-15 19:00:00.000000', 'reason' => 'before_payment' ) ) === $first['pending'], 'MySQL: la devolución anterior al cobro espera' );
	$money = $op->ledger( FROM_BI04, NOW_BI04 );
	check_bi04( 10000000 === $money['money']['COP']['payments'] && 3000000 === $money['money']['COP']['refunds'] && 5000 === $money['money']['USD']['payments'], 'MySQL: totales por moneda' );
	check_bi04( array( 'units' => -1, 'net_minor' => -3000000 ) === $money['lines']['COP']['2026-12-16']['v11'], 'MySQL: la devolución resta por fecha y SKU' );
	echo "BI04 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI04 MySQL falló: ' . $error->getMessage() . "\n" );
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
	echo "BI04 OK\n";
}
exit( $code );

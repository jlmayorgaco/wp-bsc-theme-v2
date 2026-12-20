<?php
/**
 * BI12: recompra, cohortes, objeciones y pruebas de guion.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\Reports\RetentionReport;
use BSC\Chat\Application\Analytics\CohortReport;
use BSC\Chat\Application\Analytics\ExperimentReport;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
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

// Espías de efectos externos: ningún informe debe llamar a nada de esto.
$GLOBALS['bi12_effects'] = array();
foreach ( array( 'do_action', 'wp_remote_post', 'wp_remote_request', 'wp_remote_get', 'wp_mail', 'wp_schedule_single_event', 'wp_schedule_event' ) as $name ) {
	if ( ! function_exists( $name ) ) {
		eval( "function {$name}( ...\$args ) { \$GLOBALS['bi12_effects'][] = '{$name}'; return null; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi12( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI12 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Si una operación lanza InvalidArgumentException.
 *
 * @param callable $run Operación.
 */
function rejects_bi12( callable $run ): bool {
	try {
		$run();
	} catch ( InvalidArgumentException ) {
		return true;
	}
	return false;
}

/** Almacén en memoria con la semántica del real: ventanas por columna de tiempo, hechos inmutables y sin claves ocultas. */
class Bi12Store implements AnalyticsStore {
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
	public int $reads  = 0;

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
		++$this->reads;
		$time = self::TIME[ $table ];
		$out  = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ $time ] < $from || $row[ $time ] >= $until ) {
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

	/** Cuenta todas las filas, para probar que un informe no escribe. */
	public function count_all(): int {
		$n = 0;
		foreach ( $this->rows as $table ) {
			$n += count( $table );
		}
		return $n;
	}
}

const NOW_BI12   = '2026-12-20 15:00:00.000000';
const BASE_BI12  = '2026-08-03 15:00:00.000000';
const FROM_BI12  = '2026-08-01';
const UNTIL_BI12 = '2026-08-15';
const EXP_FROM   = '2026-12-01';
const EXP_UNTIL  = '2026-12-21';

/**
 * Identificador determinista.
 *
 * @param int $n Número.
 */
function uuid_bi12( int $n ): string {
	return sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
}

/**
 * Suma segundos a una fecha UTC.
 *
 * @param string $base Fecha `Y-m-d H:i:s.u`.
 * @param int    $seconds Segundos.
 */
function plus_bi12( string $base, int $seconds ): string {
	return ( new DateTimeImmutable( $base, new DateTimeZone( 'UTC' ) ) )->modify( ( $seconds >= 0 ? '+' : '' ) . $seconds . ' seconds' )->format( 'Y-m-d H:i:s.u' );
}

/**
 * Siembra un episodio.
 *
 * @param AnalyticsStore      $store Almacén.
 * @param int                 $n Número de episodio.
 * @param string              $channel Canal.
 * @param string              $start Inicio UTC.
 * @param array<string,mixed> $more Otros campos.
 */
function episode_bi12( AnalyticsStore $store, int $n, string $channel, string $start, array $more = array() ): void {
	$store->put(
		'episodes',
		array_merge(
			array(
				'id'         => uuid_bi12( $n ),
				'thread_id'  => uuid_bi12( 900000 + $n ),
				'channel'    => $channel,
				'purpose'    => 'purchase',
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
function signal_bi12( AnalyticsStore $store, string $key, string $kind, string $channel, string $at, array $more = array() ): void {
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
 * Siembra un pago y, si se pide, su devolución total.
 *
 * @param AnalyticsStore $store Almacén.
 * @param int            $order Pedido.
 * @param int            $amount Importe en unidad menor.
 * @param string         $currency Moneda.
 * @param string         $at Instante del pago.
 * @param bool           $refund Si se devuelve completo una hora después.
 */
function pay_bi12( AnalyticsStore $store, int $order, int $amount, string $currency, string $at, bool $refund = false ): void {
	$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "P{$order}", $order, $amount, $currency, $at, $at ) );
	if ( $refund ) {
		$when = plus_bi12( $at, 3600 );
		$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', "R{$order}", $order, $amount, $currency, $when, $when ) );
	}
}

/**
 * Compradores del escenario de cohorte. Cada pedido dice su momento, su episodio (`first` o uno propio) y cómo se vincula.
 *
 * @return array<int,array<string,mixed>>
 */
function buyers_bi12(): array {
	$specs = array();
	$order = 1000;
	$add   = static function ( string $key, string $channel, string $first, array $later, bool $prior = false ) use ( &$specs, &$order ): void {
		$base   = count( $specs ) * 60;
		$orders = array();
		if ( $prior ) {
			$orders[] = array(
				'id'     => ++$order,
				'at'     => '2026-07-10 15:00:00.000000',
				'ep'     => $key . '-p',
				'via'    => 'signal',
				'cur'    => 'COP',
				'amt'    => 100000,
				'refund' => false,
			);
		}
		$orders[] = array(
			'id'     => ++$order,
			'at'     => plus_bi12( BASE_BI12, $base ),
			'ep'     => $key . '-f',
			'via'    => $first,
			'cur'    => 'whatsapp' === $channel ? 'COP' : 'USD',
			'amt'    => 'whatsapp' === $channel ? 100000 : 3000,
			'refund' => false,
		);
		foreach ( $later as $l ) {
			$orders[] = array(
				'id'     => ++$order,
				'at'     => plus_bi12( BASE_BI12, $base + $l[0] ),
				'ep'     => 'f' === $l[1] ? $key . '-f' : $key . '-' . $l[1],
				'via'    => $l[2] ?? $first,
				'cur'    => 'whatsapp' === $channel ? 'COP' : 'USD',
				'amt'    => 'whatsapp' === $channel ? 50000 : 2000,
				'refund' => $l[3] ?? false,
			);
		}
		$specs[] = array(
			'key'     => $key,
			'channel' => $channel,
			'orders'  => $orders,
		);
	};
	$d       = 86400;
	// WhatsApp (20): seis repiten a los 30 días, ocho a los 60, nueve a los 90.
	for ( $i = 1; $i <= 5; $i++ ) {
		$add( sprintf( 'wbuyer%03d', $i ), 'whatsapp', 'signal', array( array( 20 * $d, 'n' ) ) );
	}
	$add( 'wbuyer006', 'whatsapp', 'signal', array( array( 20 * $d, 'n' ), array( 20 * $d + 7200, 'n' ) ) ); // Dos pedidos de un episodio: una conversión.
	$add( 'wbuyer007', 'whatsapp', 'signal', array( array( 45 * $d, 'n' ) ) );
	$add( 'wbuyer008', 'whatsapp', 'signal', array( array( 45 * $d, 'n' ) ) );
	$add( 'wbuyer009', 'whatsapp', 'signal', array( array( 80 * $d, 'n' ) ) );
	$add( 'wbuyer010', 'whatsapp', 'credit', array( array( 3 * $d, 'f' ) ) ); // Segundo pedido del mismo episodio: no es recompra.
	$add( 'wbuyer011', 'whatsapp', 'signal', array( array( 10 * $d, 'n', 'signal', true ) ) ); // El segundo pedido se devolvió completo.
	$add( 'wbuyer012', 'whatsapp', 'signal', array( array( 95 * $d, 'n' ) ) ); // Fuera de la ventana de 90 días.
	for ( $i = 13; $i <= 20; $i++ ) {
		$add( sprintf( 'wbuyer%03d', $i ), 'whatsapp', 'signal', array() );
	}
	// Instagram (12): seis repiten a los 25 días.
	for ( $i = 1; $i <= 6; $i++ ) {
		$add( sprintf( 'ibuyer%03d', $i ), 'instagram', 'credit', array( array( 25 * $d, 'n' ) ) );
	}
	for ( $i = 7; $i <= 12; $i++ ) {
		$add( sprintf( 'ibuyer%03d', $i ), 'instagram', 'credit', array() );
	}
	// Ya había comprado antes del período: no es comprador nuevo.
	$add( 'pbuyer001', 'whatsapp', 'signal', array(), true );
	return $specs;
}

/**
 * Siembra el escenario de cohorte y devuelve los vínculos pedido a cliente.
 *
 * @param AnalyticsStore $store Almacén.
 * @param bool           $reverse Si invierte el orden de inserción.
 * @return array<int,?string>
 */
function seed_cohort_bi12( AnalyticsStore $store, bool $reverse = false ): array {
	$links  = array();
	$eps    = array();
	$serial = 0;
	$specs  = buyers_bi12();
	if ( $reverse ) {
		$specs = array_reverse( $specs );
	}
	foreach ( $specs as $spec ) {
		$orders = $spec['orders'];
		if ( $reverse ) {
			$orders = array_reverse( $orders );
		}
		foreach ( $orders as $o ) {
			if ( ! isset( $eps[ $o['ep'] ] ) ) {
				$eps[ $o['ep'] ] = 100 + count( $eps );
				episode_bi12( $store, $eps[ $o['ep'] ], $spec['channel'], plus_bi12( $o['at'], -600 ) );
			}
			$n = $eps[ $o['ep'] ];
			pay_bi12( $store, $o['id'], $o['amt'], $o['cur'], $o['at'], $o['refund'] );
			if ( 'signal' === $o['via'] ) {
				signal_bi12( $store, 'oc' . $o['id'], 'order.created', $spec['channel'], $o['at'], array(
					'episode_id' => uuid_bi12( $n ),
					'order_id'   => $o['id'],
				) );
			} else {
				$store->put( 'order_credit', array(
					'order_id'      => $o['id'],
					'model_version' => AttributionPolicy::MODEL,
					'episode_id'    => uuid_bi12( $n ),
					'touch_id'      => null,
					'evidence'      => 'direct',
					'assigned_at'   => $o['at'],
					'expires_at'    => '2027-06-01 00:00:00.000000',
				) );
			}
			$links[ $o['id'] ] = $spec['key'];
			++$serial;
		}
	}
	// Invitados: sin vínculo, no se unen entre sí aunque compren el mismo día.
	for ( $g = 1; $g <= 3; $g++ ) {
		$id = 5000 + $g;
		pay_bi12( $store, $id, 80000, 'COP', plus_bi12( '2026-08-04 15:00:00.000000', $g * 60 ) );
		$links[ $id ] = null;
	}
	// Vínculo con forma inválida: no vincula.
	pay_bi12( $store, 5100, 80000, 'COP', '2026-08-04 18:00:00.000000' );
	$links[5100] = 'bad key@x.co';
	// Un pedido con dos monedas no es fiable: se aparta.
	pay_bi12( $store, 5200, 90000, 'COP', '2026-08-04 19:00:00.000000' );
	$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', 'R5200', 5200, 1000, 'USD', '2026-08-04 20:00:00.000000', '2026-08-04 20:00:00.000000' ) );
	$links[5200] = 'mixedbuyer001';
	return $links;
}

/**
 * Cierre que devuelve los vínculos sembrados y registra lo que se le pidió.
 *
 * @param array<int,?string> $links Vínculos.
 * @param array<int,mixed>   $asked Registro de peticiones.
 */
function lookup_bi12( array $links, array &$asked ): Closure {
	return static function ( array $ids ) use ( $links, &$asked ): array {
		$asked[] = $ids;
		$out     = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = $links[ $id ] ?? null;
		}
		return $out;
	};
}

/**
 * Cálculo independiente de la cohorte, con bucles simples sobre la especificación.
 *
 * @param array<int,array<string,mixed>> $specs Compradores.
 * @return array<string,mixed>
 */
function oracle_bi12( array $specs ): array {
	$from = strtotime( '2026-08-01 05:00:00 UTC' );
	$to   = strtotime( '2026-08-15 05:00:00 UTC' );
	$now  = strtotime( NOW_BI12 . ' UTC' );
	$out  = array();
	foreach ( array( 30, 60, 90 ) as $days ) {
		foreach ( array( 'all', 'whatsapp', 'instagram' ) as $g ) {
			$out[ $days ][ $g ] = array(
				'n'    => 0,
				'rep'  => 0,
				'conv' => 0,
			);
		}
	}
	$out['net']       = array();
	$out['frequency'] = array();
	$out['buyers']    = 0;
	foreach ( $specs as $spec ) {
		$orders = array_values( array_filter( $spec['orders'], static fn( array $o ): bool => ! $o['refund'] ) );
		usort( $orders, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		$first = strtotime( $orders[0]['at'] . ' UTC' );
		if ( $first < $from || $first >= $to ) {
			continue;
		}
		++$out['buyers'];
		foreach ( array( 30, 60, 90 ) as $days ) {
			if ( $first + $days * 86400 > $now ) {
				continue;
			}
			$units = array();
			foreach ( array_slice( $orders, 1 ) as $o ) {
				$t = strtotime( $o['at'] . ' UTC' );
				if ( $o['ep'] !== $orders[0]['ep'] && $t > $first && $t <= $first + $days * 86400 ) {
					$units[ $o['ep'] ] = true;
				}
			}
			foreach ( array( 'all', $spec['channel'] ) as $g ) {
				++$out[ $days ][ $g ]['n'];
				$out[ $days ][ $g ]['rep']  += $units ? 1 : 0;
				$out[ $days ][ $g ]['conv'] += count( $units );
			}
		}
		$eps = array();
		$sum = array();
		foreach ( $orders as $o ) {
			$eps[ $o['ep'] ]                        = true;
			$sum[ $o['cur'] ] = ( $sum[ $o['cur'] ] ?? 0 ) + $o['amt'];
		}
		$out['frequency'][ count( $eps ) ] = 1 + ( $out['frequency'][ count( $eps ) ] ?? 0 );
		foreach ( $sum as $cur => $amount ) {
			$out['net'][ $cur ]['buyers'] = 1 + ( $out['net'][ $cur ]['buyers'] ?? 0 );
			$out['net'][ $cur ]['net']    = $amount + ( $out['net'][ $cur ]['net'] ?? 0 );
		}
	}
	return $out;
}

/**
 * Busca una celda por su clave.
 *
 * @param array<int,array<string,mixed>> $cells Celdas.
 * @param string                         $key Clave.
 * @return array<string,mixed>
 */
function cell_bi12( array $cells, string $key ): array {
	foreach ( $cells as $cell ) {
		if ( ( $cell['key'] ?? $cell['version'] ?? $cell['currency'] ?? $cell['topic'] ?? null ) === $key ) {
			return $cell;
		}
	}
	check_bi12( false, "celda {$key} ausente" );
	return array();
}

/**
 * Comprueba que un informe no lleva claves de comprador, episodios ni pedidos.
 *
 * @param mixed $node Informe.
 */
function clean_bi12( mixed $node ): void {
	$text = json_encode( $node, JSON_THROW_ON_ERROR );
	check_bi12( 1 !== preg_match( '/buyer\d{3}|[0-9a-f]{8}-0000-4000-8000|"order_id"|"episode_id"|"thread_id"|subject_key|@x\.co|diagnos/i', $text ), 'el informe lleva datos que identifican' );
}

/**
 * Cohorte con su almacén.
 *
 * @param AnalyticsStore     $store Almacén.
 * @param array<int,?string> $links Vínculos.
 * @param array<int,mixed>   $asked Registro.
 * @param int                $k Mínimo de grupo.
 */
function cohort_bi12( AnalyticsStore $store, array $links, array &$asked, int $k = 5 ): CohortReport {
	return new CohortReport( $store, lookup_bi12( $links, $asked ), $k );
}

// ===== Experimentos: episodios sembrados desde una especificación =====

/**
 * Plan de episodios de guion: cada fila es un episodio.
 *
 * @return array<int,array<string,mixed>>
 */
function plan_bi12(): array {
	$plan = array();
	$add  = static function ( ?string $version, string $channel, int $count, array $o = array() ) use ( &$plan ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$plan[] = array_merge(
				array(
					'version' => $version,
					'channel' => $channel,
					'missed'  => false,
					'orders'  => 0,
					'claim'   => false,
					'refund'  => false,
					'topic'   => null,
					'attend'  => null,
					'day'     => 2 + ( count( $plan ) % 8 ),
					'purpose' => 'purchase',
				),
				$o
			);
		}
	};
	foreach ( array(
		'v1' => array( 10, 5 ),
		'v2' => array( 5, 2 ),
	) as $v => $cfg ) {
		foreach ( array( 'whatsapp', 'instagram' ) as $ch ) {
			// 20 por canal: 5 sin existencias; convierten cfg[0] por canal (v1 10, v2 5): dentro y fuera de stock.
			$add( $v, $ch, 5, array( 'missed' => true ) );
			$add( $v, $ch, 15 );
		}
	}
	// Conversiones: se marcan sobre los episodios ya sembrados, de forma repartida.
	$seen = array(
		'v1' => 0,
		'v2' => 0,
	);
	foreach ( $plan as $i => $row ) {
		if ( isset( $seen[ $row['version'] ] ) ) {
			$cap = 'v1' === $row['version'] ? 20 : 10;
			if ( 0 === $i % 2 && $seen[ $row['version'] ] < $cap ) {
				$plan[ $i ]['orders'] = 1;
				++$seen[ $row['version'] ];
			}
		}
	}
	return $plan;
}

/**
 * Siembra el plan.
 *
 * @param AnalyticsStore                 $store Almacén.
 * @param array<int,array<string,mixed>> $plan Plan.
 */
function seed_plan_bi12( AnalyticsStore $store, array $plan ): void {
	foreach ( $plan as $i => $row ) {
		$n     = 5000 + $i;
		$start = plus_bi12( '2026-12-01 14:00:00.000000', ( (int) $row['day'] - 1 ) * 86400 + $i * 7 );
		$more  = array( 'purpose' => $row['purpose'] );
		if ( null !== $row['version'] ) {
			$more['playbook_version'] = $row['version'];
		}
		episode_bi12( $store, $n, $row['channel'], $start, $more );
		$at = plus_bi12( $start, 600 );
		if ( $row['missed'] ) {
			signal_bi12( $store, "m{$n}", 'stock.missed', $row['channel'], $at, array( 'episode_id' => uuid_bi12( $n ) ) );
		}
		if ( $row['claim'] ) {
			signal_bi12( $store, "c{$n}", 'claim.opened', $row['channel'], $at, array( 'episode_id' => uuid_bi12( $n ) ) );
		}
		if ( null !== $row['topic'] ) {
			signal_bi12( $store, "t{$n}", 'objection.tagged', $row['channel'], $at, array(
				'episode_id'   => uuid_bi12( $n ),
				'topic'        => $row['topic'],
				'label_source' => 'rules',
			) );
		}
		if ( null !== $row['attend'] ) {
			signal_bi12( $store, "w{$n}", 'workshop.attended', $row['channel'], plus_bi12( $start, 1200 ), array( 'episode_id' => uuid_bi12( $n ) ) );
		}
		for ( $j = 0; $j < $row['orders']; $j++ ) {
			$order = 700000 + $n * 10 + $j;
			$when  = plus_bi12( $start, 'before' === $row['attend'] ? 900 : 3600 + $j * 60 );
			signal_bi12( $store, "o{$order}", 'order.created', $row['channel'], $when, array(
				'episode_id' => uuid_bi12( $n ),
				'order_id'   => $order,
			) );
			pay_bi12( $store, $order, 100000, 'COP', $when, $row['refund'] && 0 === $j );
		}
	}
}

/**
 * Plan lineal de una versión con tamaño y conversión dados, repartido por canal y stock.
 *
 * @param string $version Versión.
 * @param int    $n Episodios.
 * @param int    $wa Cuántos de WhatsApp.
 * @param int    $conv Cuántos convierten.
 * @param int    $missed Cuántos sin existencias.
 * @return array<int,array<string,mixed>>
 */
function arm_bi12( string $version, int $n, int $wa, int $conv, int $missed = 0 ): array {
	$out = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$out[] = array(
			'version' => $version,
			'channel' => $i < $wa ? 'whatsapp' : 'instagram',
			'missed'  => $i % 4 === 0 && $i / 4 < $missed,
			'orders'  => ( $i * 7 ) % $n < $conv ? 1 : 0,
			'claim'   => false,
			'refund'  => false,
			'topic'   => null,
			'attend'  => null,
			'day'     => 2 + ( $i % 8 ),
			'purpose' => 'purchase',
		);
	}
	return $out;
}

/**
 * Informe de experimentos sobre un plan en un almacén nuevo.
 *
 * @param array<int,array<string,mixed>> $plan Plan.
 * @param int                            $k Mínimo de grupo.
 * @param int                            $arm Mínimo por brazo.
 * @return array<string,mixed>
 */
function run_plan_bi12( array $plan, int $k = 5, int $arm = 30 ): array {
	$store = new Bi12Store();
	seed_plan_bi12( $store, $plan );
	return ( new ExperimentReport( $store, $k, $arm ) )->build( EXP_FROM, EXP_UNTIL, NOW_BI12 );
}

$cases = array();

$cases['cohort'] = static function (): void {
	$store = new Bi12Store();
	$links = seed_cohort_bi12( $store );
	$asked = array();
	$data  = cohort_bi12( $store, $links, $asked )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	$o     = oracle_bi12( buyers_bi12() );

	check_bi12( 32 === $o['buyers'] && 32 === $data['cohort']['buyers'], 'treinta y dos compradores nuevos: ' . json_encode( $data['cohort']['buyers'] ) );
	check_bi12( 1 === count( $asked ) && array_is_list( $asked[0] ) && array() === array_filter( $asked[0], static fn( $v ): bool => ! is_int( $v ) ), 'el vínculo recibe una sola lista de pedidos enteros' );
	foreach ( $data['cohort']['windows'] as $window ) {
		$days = $window['days'];
		foreach ( array( 'whatsapp', 'instagram' ) as $channel ) {
			$cell = cell_bi12( $window['by_channel'], $channel );
			check_bi12( $o[ $days ][ $channel ]['n'] === $cell['n'], "ventana {$days} {$channel}: muestra" );
			check_bi12( $o[ $days ][ $channel ]['rep'] === $cell['repeaters'], "ventana {$days} {$channel}: recompra {$cell['repeaters']}" );
			check_bi12( $o[ $days ][ $channel ]['conv'] === $cell['conversions'], "ventana {$days} {$channel}: conversiones" );
			check_bi12( CohortReport::milli( $o[ $days ][ $channel ]['rep'], $o[ $days ][ $channel ]['n'] ) === $cell['rate_milli'], "ventana {$days} {$channel}: tasa" );
		}
		$total = $window['total'];
		check_bi12( $o[ $days ]['all']['n'] === $total['n'] && $o[ $days ]['all']['rep'] === $total['repeaters'], "ventana {$days}: total" );
		check_bi12( 0 === $window['immature'], "ventana {$days}: todos maduros" );
	}
	$w30 = $data['cohort']['windows'][0]['by_channel'];
	check_bi12( 6 === cell_bi12( $w30, 'whatsapp' )['repeaters'] && 6 === cell_bi12( $w30, 'whatsapp' )['conversions'], 'dos pedidos de un episodio son una conversión y el segundo pedido del primer episodio no cuenta' );
	check_bi12( 9 === cell_bi12( $data['cohort']['windows'][2]['by_channel'], 'whatsapp' )['repeaters'], 'a 90 días: la devolución completa y el pedido a 95 días no cuentan' );
	check_bi12( 15 === $data['cohort']['windows'][2]['total']['repeaters'], 'a 90 días repiten 15 en total' );
	$unattr = cell_bi12( $data['cohort']['windows'][0]['by_channel'], 'unattributed' );
	check_bi12( 0 === $unattr['n'], 'ningún comprador sin canal' );

	$cov = $data['coverage'];
	check_bi12( 38 === $cov['orders'] && 34 === $cov['linked_orders'] && 4 === $cov['unlinked_orders'], 'cobertura: pedidos vinculados y sin vínculo ' . json_encode( $cov ) );
	check_bi12( 895 === $cov['linked_milli'], 'cobertura en milésimas' );
	check_bi12( 1 === $cov['prior_buyers'], 'quien ya había comprado no es comprador nuevo' );
	check_bi12( 1 === $cov['invalid_links'], 'un vínculo con forma inválida se descarta' );
	check_bi12( 1 === $cov['refunded_orders'] && 1 === $cov['mixed_currency'], 'pedido devuelto y pedido con dos monedas apartados' );

	// Frecuencia y neto por moneda, sin sumar monedas.
	$freq = $data['cohort']['frequency'];
	check_bi12( $o['frequency'][1] === cell_bi12( $freq, 'one' )['n'] && $o['frequency'][2] === cell_bi12( $freq, 'two' )['n'], 'frecuencia por episodios distintos' );
	foreach ( array( 'COP', 'USD' ) as $cur ) {
		$cell = cell_bi12( $data['cohort']['net'], $cur );
		check_bi12( $o['net'][ $cur ]['buyers'] === $cell['buyers'] && $o['net'][ $cur ]['net'] === $cell['net_minor'], "neto {$cur}: " . json_encode( $cell ) );
		check_bi12( intdiv( $o['net'][ $cur ]['net'], $o['net'][ $cur ]['buyers'] ) === $cell['avg_net_minor'], "neto medio {$cur}" );
	}
	check_bi12( 2 === count( $data['cohort']['net'] ), 'dos monedas, dos filas' );
	// Recencia: días completos desde el último pedido neto positivo.
	$sum = 0;
	foreach ( $data['cohort']['recency'] as $cell ) {
		$sum += $cell['n'] ?? 0;
	}
	check_bi12( $sum <= 32 && 4 === count( $data['cohort']['recency'] ), 'recencia en cuatro tramos' );
	check_bi12( 1 === count( array_filter( $data['cohort']['recency'], static fn( array $c ): bool => 'd90_plus' === $c['key'] ) ), 'tramo de 90 días o más' );
	clean_bi12( $data );
};

$cases['maturity'] = static function (): void {
	$store = new Bi12Store();
	$links = array();
	$id    = 100;
	$add   = static function ( string $key, string $first, ?string $second ) use ( $store, &$links, &$id ): void {
		$id1 = ++$id;
		episode_bi12( $store, $id1, 'whatsapp', plus_bi12( $first, -60 ) );
		pay_bi12( $store, $id1, 100000, 'COP', $first );
		signal_bi12( $store, "o{$id1}", 'order.created', 'whatsapp', $first, array( 'episode_id' => uuid_bi12( $id1 ), 'order_id' => $id1 ) );
		$links[ $id1 ] = $key;
		if ( null !== $second ) {
			$id2 = ++$id;
			episode_bi12( $store, $id2, 'whatsapp', plus_bi12( $second, -60 ) );
			pay_bi12( $store, $id2, 50000, 'COP', $second );
			signal_bi12( $store, "o{$id2}", 'order.created', 'whatsapp', $second, array( 'episode_id' => uuid_bi12( $id2 ), 'order_id' => $id2 ) );
			$links[ $id2 ] = $key;
		}
	};
	// Primer pedido el 18 de noviembre: la ventana de 30 días ya se cumplió el 18 de diciembre.
	for ( $i = 1; $i <= 10; $i++ ) {
		$add( sprintf( 'mature%03d', $i ), '2026-11-18 12:00:00.000000', $i <= 5 ? '2026-11-28 12:00:00.000000' : null );
	}
	// Primer pedido el 25 de noviembre: a 30 días todavía faltan cinco.
	for ( $i = 1; $i <= 7; $i++ ) {
		$add( sprintf( 'recent%03d', $i ), '2026-11-25 12:00:00.000000', null );
	}
	// En el borde exacto: 30 días cumplidos justo en el instante de la consulta.
	$add( 'edge00001', '2026-11-20 15:00:00.000000', null );
	// Un microsegundo después: todavía inmaduro.
	$add( 'edge00002', '2026-11-20 15:00:00.000001', null );
	$asked = array();
	$data  = cohort_bi12( $store, $links, $asked )->build( '2026-11-15', '2026-12-01', NOW_BI12 );
	$w30   = $data['cohort']['windows'][0];
	check_bi12( 11 === $w30['total']['n'] && 5 === $w30['total']['repeaters'], 'a 30 días: once maduros y cinco repiten ' . json_encode( $w30 ) );
	check_bi12( 8 === $w30['immature'], 'a 30 días: ocho inmaduros fuera del denominador' );
	$w60 = $data['cohort']['windows'][1];
	check_bi12( 0 === $w60['total']['n'] && null === $w60['total']['rate_milli'] && 19 === $w60['immature'], 'a 60 días nadie ha madurado y no hay tasa' );
	check_bi12( 0 === $data['cohort']['windows'][2]['total']['n'], 'a 90 días nadie ha madurado' );
	clean_bi12( $data );
};

$cases['identity'] = static function (): void {
	$store = new Bi12Store();
	$links = array();
	// Cinco invitados compran el mismo día dos veces cada uno: sin vínculo no son un comprador.
	for ( $i = 1; $i <= 10; $i++ ) {
		pay_bi12( $store, 100 + $i, 100000, 'COP', plus_bi12( '2026-08-04 15:00:00.000000', $i * 60 ) );
		$links[ 100 + $i ] = null;
	}
	// Dos clientes distintos con pedidos en el mismo minuto no se mezclan.
	pay_bi12( $store, 201, 100000, 'COP', '2026-08-05 15:00:00.000000' );
	pay_bi12( $store, 202, 100000, 'COP', '2026-08-05 15:00:00.000000' );
	$links[201] = 'clienteuno1';
	$links[202] = 'clientedos2';
	$asked      = array();
	$data       = cohort_bi12( $store, $links, $asked )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	check_bi12( 2 === $data['coverage']['linked_orders'] && 10 === $data['coverage']['unlinked_orders'], 'diez pedidos sin vínculo quedan fuera' );
	check_bi12( null === $data['cohort']['buyers'] && true === $data['cohort']['suppressed'], 'dos compradores es un grupo pequeño' );
	check_bi12( null === $data['cohort']['windows'][0]['total']['repeaters'] && true === $data['cohort']['windows'][0]['total']['suppressed'], 'la recompra de un grupo pequeño no se muestra' );
	// Un vínculo que devuelve claves de más pedidos de los pedidos pedidos se descarta.
	$extra = new CohortReport( $store, static fn( array $ids ): array => array( 999999 => 'intruso001' ) + array_fill_keys( $ids, null ), 5 );
	check_bi12( 1 === $extra->build( FROM_BI12, UNTIL_BI12, NOW_BI12 )['coverage']['invalid_links'], 'un pedido que no se pidió no vincula' );
	clean_bi12( $data );
};

$cases['suppression'] = static function (): void {
	$store = new Bi12Store();
	$links = seed_cohort_bi12( $store );
	$asked = array();
	// Con un mínimo de 13, Instagram (12) es pequeño y WhatsApp (20) se oculta como complemento.
	$data = cohort_bi12( $store, $links, $asked, 13 )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	$by   = $data['cohort']['windows'][0]['by_channel'];
	$ig   = cell_bi12( $by, 'instagram' );
	$wa   = cell_bi12( $by, 'whatsapp' );
	check_bi12( true === $ig['suppressed'] && 'small_group' === $ig['reason'] && null === $ig['n'] && null === $ig['repeaters'] && null === $ig['rate_milli'], 'canal pequeño oculto sin cifras' );
	check_bi12( true === $wa['suppressed'] && 'complement' === $wa['reason'] && null === $wa['n'] && null === $wa['repeaters'], 'el complemento también se oculta' );
	check_bi12( 32 === $data['cohort']['windows'][0]['total']['n'], 'el total sigue visible' );
	// Recompra de pocos casos: con k = 5, tres de veinte no se publican aunque el grupo sea grande.
	$small = new Bi12Store();
	$sl    = array();
	for ( $i = 1; $i <= 20; $i++ ) {
		$a = 100 + $i * 2;
		episode_bi12( $small, $a, 'whatsapp', '2026-08-03 14:00:00.000000' );
		pay_bi12( $small, $a, 100000, 'COP', '2026-08-03 15:00:00.000000' );
		signal_bi12( $small, "o{$a}", 'order.created', 'whatsapp', '2026-08-03 15:00:00.000000', array( 'episode_id' => uuid_bi12( $a ), 'order_id' => $a ) );
		$sl[ $a ] = sprintf( 'cliente%03d', $i );
		if ( $i <= 3 ) {
			$b = $a + 1;
			episode_bi12( $small, $b, 'whatsapp', '2026-08-13 14:00:00.000000' );
			pay_bi12( $small, $b, 100000, 'COP', '2026-08-13 15:00:00.000000' );
			signal_bi12( $small, "o{$b}", 'order.created', 'whatsapp', '2026-08-13 15:00:00.000000', array( 'episode_id' => uuid_bi12( $b ), 'order_id' => $b ) );
			$sl[ $b ] = $sl[ $a ];
		}
	}
	$asked = array();
	$one   = cohort_bi12( $small, $sl, $asked )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 )['cohort']['windows'][0]['total'];
	check_bi12( 20 === $one['n'] && null === $one['repeaters'] && null === $one['rate_milli'] && 'small_split' === $one['reason'], 'tres recompras de veinte no se publican: ' . json_encode( $one ) );
	check_bi12( rejects_bi12( static fn() => new CohortReport( $small, static fn( array $i ): array => array(), 1 ) ), 'un mínimo de uno no protege a nadie' );
};

$cases['period'] = static function (): void {
	$store = new Bi12Store();
	$asked = array();
	$r     = cohort_bi12( $store, array(), $asked );
	foreach ( array(
		array( '2026-08-15', '2026-08-01' ),
		array( '2026-08-01', '2026-08-01' ),
		array( '2026-01-01', '2026-05-01' ),
		array( '2026-12-01', '2026-12-22' ),
		array( '2026-02-30', '2026-03-05' ),
	) as $p ) {
		check_bi12( rejects_bi12( static fn() => $r->build( $p[0], $p[1], NOW_BI12 ) ), "cohorte rechaza {$p[0]} a {$p[1]}" );
		check_bi12( rejects_bi12( static fn() => ( new ExperimentReport( $store ) )->build( $p[0], $p[1], NOW_BI12 ) ), "experimento rechaza {$p[0]} a {$p[1]}" );
	}
	$empty = $r->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	check_bi12( 0 === $empty['coverage']['orders'] && null === $empty['coverage']['linked_milli'] && 0 === $empty['cohort']['buyers'], 'sin datos: ceros y sin tasa inventada' );
	check_bi12( 0 === $empty['cohort']['windows'][0]['total']['n'], 'sin datos: sin muestra' );
};

$cases['assign'] = static function (): void {
	$versions = array( 'v1', 'v2' );
	check_bi12( ExperimentReport::assign( 'saludo', 'ep-1', $versions ) === ExperimentReport::assign( 'saludo', 'ep-1', $versions ), 'misma unidad, misma versión' );
	check_bi12( ExperimentReport::assign( 'saludo', 'ep-1', $versions ) === ExperimentReport::assign( 'saludo', 'ep-1', array( 'v2', 'v1' ) ), 'el orden de la lista no cambia el reparto' );
	$counts = array(
		'v1' => 0,
		'v2' => 0,
	);
	$moved  = 0;
	for ( $i = 0; $i < 4000; $i++ ) {
		$a = ExperimentReport::assign( 'saludo', uuid_bi12( $i ), $versions );
		++$counts[ $a ];
		if ( ExperimentReport::assign( 'precio', uuid_bi12( $i ), $versions ) !== $a ) {
			++$moved;
		}
	}
	check_bi12( $counts['v1'] > 1800 && $counts['v1'] < 2200, 'reparto cercano a la mitad: ' . json_encode( $counts ) );
	check_bi12( $moved > 1200 && $moved < 2800, 'dos experimentos reparten de forma independiente' );
	$three = array();
	for ( $i = 0; $i < 3000; $i++ ) {
		$v           = ExperimentReport::assign( 'saludo', uuid_bi12( $i ), array( 'a', 'b', 'c' ) );
		$three[ $v ] = 1 + ( $three[ $v ] ?? 0 );
	}
	check_bi12( 3 === count( $three ) && min( $three ) > 850, 'tres versiones se reparten: ' . json_encode( $three ) );
	foreach ( array(
		array( 'saludo', 'ep-1', array( 'v1' ) ),
		array( 'saludo', 'ep-1', array( 'v1', 'v1' ) ),
		array( 'saludo', 'ep-1', array( 'v1', 'unversioned' ) ),
		array( 'saludo', 'ep-1', array( 'v1', 'v 2' ) ),
		array( 'saludo', '', array( 'v1', 'v2' ) ),
		array( 'saludo', 'a b@x.co', array( 'v1', 'v2' ) ),
		array( '', 'ep-1', array( 'v1', 'v2' ) ),
		array( 'saludo', 'ep-1', array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i' ) ),
	) as $bad ) {
		check_bi12( rejects_bi12( static fn() => ExperimentReport::assign( $bad[0], $bad[1], $bad[2] ) ), 'asignación inválida rechazada: ' . json_encode( $bad ) );
	}
};

$cases['experiment'] = static function (): void {
	$plan = plan_bi12();
	// Dobles pedidos, quejas, devoluciones y objeciones sobre episodios convertidos de cada versión.
	$marked = array(
		'v1' => 0,
		'v2' => 0,
	);
	foreach ( $plan as $i => $row ) {
		if ( ! isset( $marked[ $row['version'] ] ) ) {
			continue;
		}
		if ( $row['orders'] && $marked[ $row['version'] ] < 2 && 'v1' === $row['version'] ) {
			$plan[ $i ]['orders'] = 2; // Dos pedidos de un episodio: una conversión.
		}
		if ( $row['orders'] && $marked[ $row['version'] ] < 5 ) {
			$plan[ $i ]['refund'] = true;
		}
		if ( $row['orders'] ) {
			++$marked[ $row['version'] ];
		}
	}
	$ones = 0;
	foreach ( $plan as $i => $row ) {
		if ( 'v1' === $row['version'] && 0 === $row['orders'] && $ones < 6 ) {
			$plan[ $i ]['claim'] = true;
			++$ones;
		}
		if ( in_array( $row['version'], array( 'v1', 'v2' ), true ) && $i % 3 === 0 ) {
			$plan[ $i ]['topic'] = 'price';
		}
	}
	// Sin versión, canal web, otro propósito e inmaduros: no entran en las tasas.
	for ( $i = 0; $i < 12; $i++ ) {
		$plan[] = array_merge( arm_bi12( 'x', 1, 1, $i < 6 ? 1 : 0 )[0], array( 'version' => null ) );
	}
	for ( $i = 0; $i < 4; $i++ ) {
		$plan[] = array_merge( arm_bi12( 'v1', 1, 1, 1 )[0], array( 'purpose' => 'support' ) );
	}
	for ( $i = 0; $i < 6; $i++ ) {
		$plan[] = array_merge( arm_bi12( 'v1', 1, 1, 0 )[0], array( 'day' => 18 ) );
	}
	$data = run_plan_bi12( $plan );
	$expect = static function ( string $version ) use ( $plan ): array {
		$mature = array_filter( $plan, static fn( array $r ): bool => $r['version'] === $version && 'purchase' === $r['purpose'] && $r['day'] < 14 );
		return array(
			'n'     => count( $mature ),
			'conv'  => count( array_filter( $mature, static fn( array $r ): bool => $r['orders'] > 0 ) ),
			'claim' => count( array_filter( $mature, static fn( array $r ): bool => $r['claim'] ) ),
			'ref'   => count( array_filter( $mature, static fn( array $r ): bool => $r['refund'] && $r['orders'] > 0 ) ),
		);
	};
	foreach ( array( 'v1', 'v2' ) as $v ) {
		$e    = $expect( $v );
		$card = cell_bi12( $data['versions'], $v );
		check_bi12( $e['n'] === $card['mature'] && $e['conv'] === $card['converted'], "{$v}: muestra {$card['mature']} y conversión {$card['converted']} (esperado {$e['n']} y {$e['conv']})" );
		check_bi12( CohortReport::milli( $e['conv'], $e['n'] ) === $card['conversion_milli'], "{$v}: tasa" );
		check_bi12( $e['claim'] === $card['complaints'] && $e['ref'] === $card['refunds'], "{$v}: quejas {$card['complaints']} y devoluciones {$card['refunds']}" );
	}
	check_bi12( 40 === cell_bi12( $data['versions'], 'v1' )['mature'] && 6 === cell_bi12( $data['versions'], 'v1' )['immature'], 'seis episodios de v1 inmaduros' );
	check_bi12( 20 === cell_bi12( $data['versions'], 'v1' )['converted'] && 10 === cell_bi12( $data['versions'], 'v2' )['converted'], 'dos pedidos de un episodio cuentan una conversión' );
	$cov = $data['coverage'];
	check_bi12( 12 === $cov['unversioned'] && ( 40 + 40 + 6 + 12 ) === $cov['episodes'], 'cobertura de versión: ' . json_encode( $cov ) );
	check_bi12( false === $cov['reservations']['available'], 'las reservas se declaran sin fuente' );
	// Comparable y con diferencia: gana v1, pero nunca como causa.
	$cmp = $data['comparison'];
	check_bi12( 'difference' === $cmp['status'] && 'v1' === $cmp['winner'] && false === $cmp['causal'] && 250 === $cmp['diff_milli'], 'v1 gana de forma descriptiva: ' . json_encode( $cmp ) );
	// Estratos: por canal y por stock hay muestras visibles y suman a la versión.
	foreach ( array( 'v1', 'v2' ) as $v ) {
		$sum = 0;
		foreach ( $data['strata'] as $s ) {
			if ( 'channel' === $s['dimension'] ) {
				$sum += cell_bi12( $s['versions'], $v )['n'];
			}
		}
		check_bi12( 40 === $sum, "{$v}: los canales suman la muestra" );
	}
	$stock = 0;
	foreach ( $data['strata'] as $s ) {
		if ( 'stock' === $s['dimension'] ) {
			$stock += cell_bi12( $s['versions'], 'v2' )['n'] ?? 0;
		}
	}
	check_bi12( 40 === $stock, 'v2: los estratos de stock suman la muestra' );
	// Objeciones por tema.
	$topic = cell_bi12( $data['objections'], 'price' );
	check_bi12( null !== cell_bi12( $topic['versions'], 'v1' )['episodes'], 'objeción de precio visible por versión' );
	clean_bi12( $data );
};

$cases['not_comparable'] = static function (): void {
	// Tamaños distintos: 60 contra 33 con tasas muy distintas. Sin ganador.
	$a = run_plan_bi12( array_merge( arm_bi12( 'v1', 60, 30, 45 ), arm_bi12( 'v2', 33, 16, 3 ) ) );
	check_bi12( 'not_comparable' === $a['comparison']['status'] && 'unequal_sizes' === $a['comparison']['reason'] && null === $a['comparison']['winner'] && false === $a['comparison']['causal'], 'tamaños desiguales: sin ganador ' . json_encode( $a['comparison'] ) );
	// Muestra corta: 25 contra 25.
	$b = run_plan_bi12( array_merge( arm_bi12( 'v1', 25, 12, 20 ), arm_bi12( 'v2', 25, 12, 2 ) ) );
	check_bi12( 'insufficient_sample' === $b['comparison']['status'] && null === $b['comparison']['winner'], 'muestra insuficiente: sin ganador' );
	// Composición distinta: v1 solo WhatsApp y v2 solo Instagram.
	$c = run_plan_bi12( array_merge( arm_bi12( 'v1', 40, 40, 30 ), arm_bi12( 'v2', 40, 0, 4 ) ) );
	check_bi12( 'not_comparable' === $c['comparison']['status'] && 'unbalanced_channel' === $c['comparison']['reason'] && null === $c['comparison']['winner'], 'canales desbalanceados: sin ganador ' . json_encode( $c['comparison'] ) );
	// Stock distinto: v1 con muchos episodios sin existencias y v2 con ninguno.
	$d = run_plan_bi12( array_merge( arm_bi12( 'v1', 40, 20, 30, 10 ), arm_bi12( 'v2', 40, 20, 4, 0 ) ) );
	check_bi12( 'not_comparable' === $d['comparison']['status'] && 'unbalanced_stock' === $d['comparison']['reason'] && null === $d['comparison']['winner'], 'stock desbalanceado: sin ganador ' . json_encode( $d['comparison'] ) );
	// Una sola versión.
	$e = run_plan_bi12( arm_bi12( 'v1', 40, 20, 30 ) );
	check_bi12( 'single_version' === $e['comparison']['status'] && null === $e['comparison']['winner'], 'una versión: nada que comparar' );
	// Misma tasa: sin diferencia.
	$f = run_plan_bi12( array_merge( arm_bi12( 'v1', 40, 20, 20 ), arm_bi12( 'v2', 40, 20, 20 ) ) );
	check_bi12( 'no_difference' === $f['comparison']['status'] && null === $f['comparison']['winner'], 'misma tasa: sin ganador ' . json_encode( $f['comparison'] ) );
	// Tasa distinta pero dentro del azar: 22 contra 18 de 40.
	$g = run_plan_bi12( array_merge( arm_bi12( 'v1', 40, 20, 22 ), arm_bi12( 'v2', 40, 20, 18 ) ) );
	check_bi12( 'no_difference' === $g['comparison']['status'] && null === $g['comparison']['winner'], 'diferencia pequeña: sin ganador ' . json_encode( $g['comparison'] ) );
	foreach ( array( $a, $b, $c, $d, $e, $f, $g ) as $r ) {
		check_bi12( false === $r['comparison']['causal'] && 'observational' === $r['comparison']['causal_reason'], 'nunca se declara efecto causal' );
	}
};

$cases['exp_suppression'] = static function (): void {
	$plan = array_merge( arm_bi12( 'v1', 40, 20, 20 ), arm_bi12( 'v2', 40, 20, 10 ), arm_bi12( 'v3', 3, 3, 1 ) );
	$data = run_plan_bi12( $plan );
	$v3   = cell_bi12( $data['versions'], 'v3' );
	check_bi12( true === $v3['suppressed'] && null === $v3['mature'] && null === $v3['converted'] && null === $v3['conversion_milli'], 'versión con tres episodios oculta' );
	$v1 = cell_bi12( $data['versions'], 'v1' );
	check_bi12( true === $v1['suppressed'] && 'complement' === $v1['reason'] && null === $v1['converted'], 'la menor visible se oculta como complemento' );
	check_bi12( null === $data['comparison']['winner'] || 'v2' === $data['comparison']['winner'] || 'v1' === $data['comparison']['winner'], 'la comparación no revela celdas ocultas' );
	foreach ( $data['strata'] as $s ) {
		if ( ( 'channel' === $s['dimension'] && 'whatsapp' === $s['value'] ) || ( 'stock' === $s['dimension'] && 'in_stock' === $s['value'] ) ) {
			$row = cell_bi12( $s['versions'], 'v3' );
			check_bi12( true === $row['suppressed'] && null === $row['converted'] && null === $row['n'], 'estrato de v3 oculto' );
		}
	}
};

$cases['labels'] = static function (): void {
	$store = new Bi12Store();
	for ( $i = 0; $i < 6; $i++ ) {
		episode_bi12( $store, 50 + $i, 'whatsapp', plus_bi12( '2026-12-03 14:00:00.000000', $i * 60 ), array( 'playbook_version' => 'v1' ) );
		signal_bi12( $store, "l{$i}", 'objection.tagged', 'whatsapp', plus_bi12( '2026-12-03 15:00:00.000000', $i * 60 ), array(
			'episode_id'   => uuid_bi12( 50 + $i ),
			'topic'        => 0 === $i ? 'diagnosis' : 'price',
			'label_source' => 'model',
		) );
	}
	// Versiones con forma de dato personal o de fórmula: se tratan como sin versión.
	episode_bi12( $store, 60, 'whatsapp', '2026-12-04 14:00:00.000000', array( 'playbook_version' => '+57 300 1234567' ) );
	episode_bi12( $store, 61, 'whatsapp', '2026-12-04 14:01:00.000000', array( 'playbook_version' => '=cmd' ) );
	$data = ( new ExperimentReport( $store ) )->build( EXP_FROM, EXP_UNTIL, NOW_BI12 );
	check_bi12( 1 === $data['coverage']['rejected_labels'], 'una etiqueta fuera de la lista se descarta y se cuenta' );
	check_bi12( 2 === $data['coverage']['unversioned'], 'versiones con forma de dato personal quedan sin versión' );
	$json = json_encode( $data, JSON_THROW_ON_ERROR );
	check_bi12( ! str_contains( $json, 'diagnosis' ) && ! str_contains( $json, '1234567' ) && ! str_contains( $json, '=cmd' ), 'no sale ninguna etiqueta clínica ni dato fuera de lista' );
	$report = new RetentionReport( new CohortReport( $store, static fn( array $i ): array => array(), 5 ), new ExperimentReport( $store ) );
	$csv    = $report->export( 'experiment', EXP_FROM, EXP_UNTIL, NOW_BI12 )['csv'];
	check_bi12( ! str_contains( $csv, 'diagnosis' ) && ! str_contains( $csv, '1234567' ), 'el CSV tampoco' );
};

$cases['workshop'] = static function (): void {
	$plan = array();
	for ( $i = 0; $i < 12; $i++ ) {
		$plan[] = array_merge( arm_bi12( 'v1', 1, 1, 0 )[0], array(
			'attend' => $i < 6 || $i >= 8 ? 'after' : 'before',
			'orders' => $i < 6 ? 1 : ( $i < 8 ? 1 : 0 ),
			'day'    => 3,
		) );
	}
	$data = run_plan_bi12( $plan );
	$w    = $data['workshop'];
	check_bi12( 12 === $w['attended'] && 6 === $w['ordered'] && 500 === $w['rate_milli'], 'taller: doce asistentes, seis piden después y dos pidieron antes: ' . json_encode( $w ) );
	$few = run_plan_bi12( array_slice( $plan, 0, 4 ) );
	check_bi12( null === $few['workshop']['attended'] && null === $few['workshop']['ordered'] && true === $few['workshop']['suppressed'], 'cuatro asistentes: oculto' );
};

$cases['retention'] = static function (): void {
	$store = new Bi12Store();
	$links = seed_cohort_bi12( $store );
	seed_plan_bi12( $store, plan_bi12() );
	$asked = array();
	$ret   = new RetentionReport( cohort_bi12( $store, $links, $asked ), new ExperimentReport( $store ) );
	$before = $store->count_all();
	$c      = $ret->prepare( 'cohort', FROM_BI12, UNTIL_BI12, NOW_BI12 );
	$e      = $ret->prepare( 'experiment', EXP_FROM, EXP_UNTIL, NOW_BI12 );
	check_bi12( 'cohort' === $c['kind'] && 'experiment' === $e['kind'] && isset( $c['policy']['causal'], $c['policy']['contact'] ), 'los dos informes y su política' );
	check_bi12( $c === $ret->prepare( 'cohort', FROM_BI12, UNTIL_BI12, NOW_BI12 ), 'informe repetible' );
	check_bi12( $before === $store->count_all(), 'un informe no escribe' );
	check_bi12( rejects_bi12( static fn() => $ret->prepare( 'campaigns', FROM_BI12, UNTIL_BI12, NOW_BI12 ) ), 'tipo desconocido' );
	check_bi12( rejects_bi12( static fn() => $ret->export( 'otro', FROM_BI12, UNTIL_BI12, NOW_BI12 ) ), 'exportar un tipo desconocido' );
	foreach ( array(
		array( 'cohort', FROM_BI12, UNTIL_BI12 ),
		array( 'experiment', EXP_FROM, EXP_UNTIL ),
	) as $p ) {
		$x = $ret->export( $p[0], $p[1], $p[2], NOW_BI12 );
		check_bi12( $x['rows'] > 20 && str_starts_with( $x['csv'], "kind,from,until,path,value\r\n" ), "{$p[0]}: exportación con filas" );
		check_bi12( 1 !== preg_match( '/buyer\d|[0-9a-f]{8}-0000|@|\s[a-z]+\s[a-z]+|definitions|note/i', str_replace( "\r\n", "\n", substr( $x['csv'], 27 ) ) ), "{$p[0]}: el CSV no lleva datos que identifican ni prosa" );
		check_bi12( $x === $ret->export( $p[0], $p[1], $p[2], NOW_BI12 ), "{$p[0]}: exportación repetible" );
		foreach ( explode( "\r\n", trim( $x['csv'] ) ) as $line ) {
			check_bi12( 4 === substr_count( $line, ',' ), "{$p[0]}: cinco columnas por fila" );
		}
	}
	// La lista cerrada del CSV es la última defensa: lo que no sea número, vacío o texto simple aborta la exportación.
	$cell = new ReflectionMethod( RetentionReport::class, 'cell' );
	foreach ( array( '+57 300 123 4567', 'ana@example.com', 'https://example.com/x', "a\nb", 'cañón', str_repeat( 'a', 81 ), 'a//b', 12.5, array( 'x' ), '=SUMA' ) as $bad ) {
		check_bi12( rejects_bi12( static fn() => $cell->invoke( null, $bad ) ), 'el CSV rechaza ' . json_encode( $bad ) );
	}
	check_bi12( "'-1a" === $cell->invoke( null, '-1a' ), 'una celda que empieza como fórmula lleva apóstrofo' );
	clean_bi12( array( $c, $e ) );
	check_bi12( array() === $GLOBALS['bi12_effects'], 'sin efectos externos' );
};

$cases['order'] = static function (): void {
	$a = new Bi12Store();
	$b = new Bi12Store();
	$la = seed_cohort_bi12( $a );
	$lb = seed_cohort_bi12( $b, true );
	$q  = array();
	check_bi12( cohort_bi12( $a, $la, $q )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 ) === cohort_bi12( $b, $lb, $q )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 ), 'el orden de llegada no cambia la cohorte' );
	$plan = plan_bi12();
	$x = run_plan_bi12( $plan );
	$y = run_plan_bi12( array_reverse( $plan ) );
	unset( $x['freshness'], $y['freshness'] ); // La frescura sí depende de las horas de los hechos.
	check_bi12( $x === $y, 'el orden de llegada no cambia el experimento' );
};

// Tres órdenes de ejecución: normal, inverso y mezclado. Ningún caso depende de otro.
$names  = array_keys( $cases );
$orders = array(
	$names,
	array_reverse( $names ),
	array( 'retention', 'labels', 'cohort', 'experiment', 'order', 'identity', 'workshop', 'period', 'not_comparable', 'maturity', 'assign', 'suppression', 'exp_suppression' ),
);
check_bi12( count( $names ) === count( $orders[2] ) && array_diff( $names, $orders[2] ) === array(), 'el orden mezclado cubre todos los casos' );
foreach ( $orders as $order ) {
	foreach ( $order as $name ) {
		$GLOBALS['bi12_effects'] = array();
		$cases[ $name ]();
	}
}
echo "BI12 en memoria OK\n";

// ===== MySQL real con prefijo propio. Se omite solo sin base desechable autorizada. =====
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "BI12 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "BI12 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_bi12( $conn instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Bi12Db {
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
class_alias( Bi12Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Bi12Db( $conn, $prefix );
$owned  = false;
$code   = 0;
try {
	check_bi12( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	$mem   = new Bi12Store();
	$lm    = seed_cohort_bi12( $mem );
	$lr    = seed_cohort_bi12( $real );
	seed_plan_bi12( $mem, plan_bi12() );
	seed_plan_bi12( $real, plan_bi12() );
	$q  = array();
	$a  = cohort_bi12( $mem, $lm, $q )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	$b  = cohort_bi12( $real, $lr, $q )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 );
	check_bi12( $a === $b, 'MySQL: la cohorte coincide con la de memoria' );
	check_bi12( 15 === $b['cohort']['windows'][2]['total']['repeaters'], 'MySQL: quince recompras a 90 días' );
	check_bi12( $b === cohort_bi12( $real, $lr, $q )->build( FROM_BI12, UNTIL_BI12, NOW_BI12 ), 'MySQL: cohorte repetible' );
	$ea = ( new ExperimentReport( $mem ) )->build( EXP_FROM, EXP_UNTIL, NOW_BI12 );
	$eb = ( new ExperimentReport( $real ) )->build( EXP_FROM, EXP_UNTIL, NOW_BI12 );
	check_bi12( $ea === $eb, 'MySQL: el experimento coincide con el de memoria' );
	check_bi12( 'difference' === $eb['comparison']['status'] && false === $eb['comparison']['causal'], 'MySQL: comparación descriptiva' );
	$ra = new RetentionReport( cohort_bi12( $mem, $lm, $q ), new ExperimentReport( $mem ) );
	$rb = new RetentionReport( cohort_bi12( $real, $lr, $q ), new ExperimentReport( $real ) );
	check_bi12( $ra->export( 'cohort', FROM_BI12, UNTIL_BI12, NOW_BI12 ) === $rb->export( 'cohort', FROM_BI12, UNTIL_BI12, NOW_BI12 ), 'MySQL: la exportación coincide' );
	check_bi12( array() === $GLOBALS['bi12_effects'], 'MySQL: sin efectos externos' );
	clean_bi12( array( $b, $eb ) );
	echo "BI12 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI12 MySQL falló: ' . $error->getMessage() . "\n" );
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
	echo "BI12 OK\n";
}
exit( $code );

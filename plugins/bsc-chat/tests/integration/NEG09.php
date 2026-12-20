<?php
/**
 * Demanda perdida y objeciones (NEG09).
 *
 * Comprueba con el reporte real de productos (BI10) y el de guiones (BI12) sobre un almacén en memoria que: varias consultas
 * por un producto agotado se agrupan con su cuenta (un chat que pregunta dos veces cuenta una); el orden es estable; un período
 * sin datos no es cero; un producto con pocos casos se oculta y el total pasa a ser un mínimo; las objeciones salen por tema de
 * lista cerrada, sin textos de clientes; una versión suprimida deja el tema sin total; las muestras pequeñas se indican; las
 * series no mezclan períodos; nada se escribe; y el descriptor de rutas pasa las reglas reales. Corre en orden directo, inverso
 * y otra vez directo, sin residuos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\BuildReport;
use BSC\Chat\Application\Analytics\ExperimentReport;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\LostDemand;
use BSC\Chat\Application\Analytics\ObjectionReport;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AnalyticsStore;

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

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	/** Referencia opaca de error. */
	function wp_generate_uuid4(): string {
		$b = bin2hex( random_bytes( 16 ) );
		return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-' . substr( $b, 12, 4 ) . '-' . substr( $b, 16, 4 ) . '-' . substr( $b, 20 );
	}
}

/** Almacén en memoria con la lectura de la interfaz. */
final class Neg09Store implements AnalyticsStore {
	private const TIME = array(
		'episodes'     => 'started_at',
		'signals'      => 'occurred_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();
	/** @var int */
	private int $serial = 0;

	public function put( string $table, array $fact ): void {
		$this->rows[ $table ][ (string) ++$this->serial ] = $fact;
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
			unset( $row['event_key'] );
			$out[] = $row;
		}
		usort( $out, static fn( array $a, array $b ): int => $a[ $time ] <=> $b[ $time ] );
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}

	/** Cuenta todas las filas. */
	public function count_all(): int {
		$n = 0;
		foreach ( $this->rows as $table ) {
			$n += count( $table );
		}
		return $n;
	}
}

const NOW_NEG09 = '2026-12-20 15:00:00.000000';

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 * @throws RuntimeException Si no se cumple.
 */
function check_neg09( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'NEG09: ' . $message );
	}
}

/**
 * Pide que algo falle con una excepción de argumento.
 *
 * @param callable $run Acción.
 */
function rejects_neg09( callable $run ): bool {
	try {
		$run();
	} catch ( InvalidArgumentException $e ) {
		return true;
	}
	return false;
}

/**
 * Identificador determinista.
 *
 * @param int $n Número.
 */
function uuid_neg09( int $n ): string {
	return sprintf( '%08x-0000-4000-8000-%012x', $n, $n );
}

/**
 * Un almacén con los reportes reales encima.
 *
 * @return array{0:Neg09Store,1:LostDemand,2:ObjectionReport}
 */
function stack_neg09(): array {
	$store  = new Neg09Store();
	$reader = new TouchReader( $store );
	$policy = new AttributionPolicy( array( '10987654321' ) );
	$assign = new AssignOrderCredit( $store, $policy, new LinkOrder( $store, $policy, $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) ) );
	$build  = new BuildReport( $store, $assign, 5 );
	$exp    = new ExperimentReport( $store, 5 );
	return array(
		$store,
		new LostDemand( static fn( string $from, string $until, array $channels, string $now ): array => $build->build( 'products', $from, $until, $channels, $now ) ),
		new ObjectionReport( static fn( string $from, string $until, string $now ): array => $exp->build( $from, $until, $now ) ),
	);
}

/**
 * Siembra una señal de chat sobre un producto.
 *
 * @param Neg09Store $store Almacén.
 * @param string     $kind `product.asked` o `stock.missed`.
 * @param string     $channel Canal.
 * @param int        $product Producto.
 * @param int        $episode Episodio.
 * @param string     $at Instante UTC.
 */
function ask_neg09( Neg09Store $store, string $kind, string $channel, int $product, int $episode, string $at ): void {
	$store->put(
		'signals',
		array(
			'channel'      => $channel,
			'kind'         => $kind,
			'actor'        => 'system',
			'occurred_at'  => $at,
			'received_at'  => $at,
			'expires_at'   => '2027-06-01 00:00:00.000000',
			'product_id'   => $product,
			'variation_id' => null,
			'episode_id'   => uuid_neg09( $episode ),
		)
	);
}

/**
 * Siembra la demanda de la semana del 9 al 11 de diciembre.
 *
 * Producto 100: seis chats no lo encontraron (uno lo pidió tres veces) y dos preguntaron. Producto 200: cinco chats. Productos
 * 300 y 301: dos chats cada uno (poca muestra, se ocultan). Producto 400: solo preguntas, nunca faltó.
 *
 * @param Neg09Store $store Almacén.
 */
function seed_demand_neg09( Neg09Store $store ): void {
	$day = '2026-12-09 15:00:00.000000';
	foreach ( array( 1, 2, 3, 4, 5, 6, 6, 6 ) as $e ) {
		ask_neg09( $store, 'stock.missed', $e % 2 ? 'whatsapp' : 'instagram', 100, 100 + $e, $day );
	}
	foreach ( array( 21, 22 ) as $e ) {
		ask_neg09( $store, 'product.asked', 'whatsapp', 100, $e, $day );
	}
	foreach ( array( 31, 32, 33, 34, 35 ) as $e ) {
		ask_neg09( $store, 'stock.missed', 'whatsapp', 200, $e, $day );
	}
	foreach ( array( 41, 42 ) as $e ) {
		ask_neg09( $store, 'stock.missed', 'whatsapp', 300, $e, $day );
	}
	foreach ( array( 43, 44 ) as $e ) {
		ask_neg09( $store, 'stock.missed', 'whatsapp', 301, $e, $day );
	}
	foreach ( array( 51, 52, 53, 54, 55, 56 ) as $e ) {
		ask_neg09( $store, 'product.asked', 'instagram', 400, $e, $day );
	}
}

/**
 * Siembra episodios de compra con objeciones: versión `v1` y `v2`.
 *
 * @param Neg09Store $store Almacén.
 */
function seed_objections_neg09( Neg09Store $store ): void {
	$start = '2026-12-02 15:00:00.000000';
	$n     = 0;
	// Precio: 10 de v1 (5 con pedido) y 7 de v2 (ninguno). Envío: 6 de v1 y 6 de v2. Stock: 6 de v1 y 2 de v2 (suprimido).
	$plan = array(
		'v1' => array(
			'price'    => 10,
			'shipping' => 6,
			'stock'    => 6,
		),
		'v2' => array(
			'price'    => 7,
			'shipping' => 6,
			'stock'    => 2,
		),
	);
	foreach ( $plan as $version => $topics ) {
		foreach ( $topics as $topic => $count ) {
			for ( $i = 0; $i < $count; $i++ ) {
				++$n;
				$store->put(
					'episodes',
					array(
						'id'               => uuid_neg09( 9000 + $n ),
						'thread_id'        => uuid_neg09( 9500 + $n ),
						'channel'          => 'whatsapp',
						'purpose'          => 'purchase',
						'started_at'       => $start,
						'expires_at'       => '2027-06-01 00:00:00.000000',
						'playbook_version' => $version,
					)
				);
				$signal = array(
					'channel'     => 'whatsapp',
					'kind'        => 'objection.tagged',
					'actor'       => 'system',
					'occurred_at' => '2026-12-02 16:00:00.000000',
					'received_at' => '2026-12-02 16:00:00.000000',
					'expires_at'  => '2027-06-01 00:00:00.000000',
					'episode_id'  => uuid_neg09( 9000 + $n ),
					'topic'       => $topic,
				);
				$store->put( 'signals', $signal );
				if ( 'price' === $topic && 'v1' === $version && $i < 5 ) {
					$store->put(
						'signals',
						array_merge(
							$signal,
							array(
								'kind'     => 'order.created',
								'order_id' => 5000 + $n,
								'topic'    => null,
							)
						)
					);
				}
			}
		}
	}
	// Una etiqueta fuera de la lista cerrada se descarta y se cuenta.
	$store->put(
		'signals',
		array(
			'channel'     => 'whatsapp',
			'kind'        => 'objection.tagged',
			'actor'       => 'system',
			'occurred_at' => '2026-12-02 17:00:00.000000',
			'received_at' => '2026-12-02 17:00:00.000000',
			'expires_at'  => '2027-06-01 00:00:00.000000',
			'episode_id'  => uuid_neg09( 9001 ),
			'topic'       => 'clinical',
		)
	);
}

/**
 * Busca un producto en la demanda.
 *
 * @param array<string,mixed> $report Reporte.
 * @param string              $sku Identificador.
 * @return ?array<string,mixed>
 */
function item_neg09( array $report, string $sku ): ?array {
	foreach ( $report['items'] as $item ) {
		if ( $sku === $item['sku'] ) {
			return $item;
		}
	}
	return null;
}

/**
 * Busca un tema.
 *
 * @param array<string,mixed> $report Reporte.
 * @param string              $topic Tema.
 * @return ?array<string,mixed>
 */
function topic_neg09( array $report, string $topic ): ?array {
	foreach ( $report['topics'] as $row ) {
		if ( $topic === $row['topic'] ) {
			return $row;
		}
	}
	return null;
}

$scenarios = array(
	'varias consultas por un producto agotado se agrupan con su cuenta' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( 'ok' === $r['status'], 'estado ok' );
		$a = item_neg09( $r, 'p100' );
		check_neg09( null !== $a && 6 === $a['missed'] && 2 === $a['asked'], 'p100: seis chats distintos aunque uno pidió tres veces: ' . json_encode( $a ) );
		$b = item_neg09( $r, 'p200' );
		check_neg09( null !== $b && 5 === $b['missed'], 'p200: cinco' );
		check_neg09( 11 === $r['total'], 'total visible 11, es ' . json_encode( $r['total'] ) );
		check_neg09( 545 === $a['share_milli'] && 455 === $b['share_milli'], 'participación en milésimas' );
	},
	'el orden es por faltantes y estable' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( array( 'p100', 'p200' ) === array_column( $r['items'], 'sku' ), 'p100 antes que p200' );
		$again = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( $r === $again, 'repetir da lo mismo' );
	},
	'un producto con pocos casos se oculta y el total pasa a ser un mínimo' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( null === item_neg09( $r, 'p300' ) && null === item_neg09( $r, 'p301' ), 'p300 y p301 (2 casos) no se nombran' );
		check_neg09( 2 === $r['hidden'] && true === $r['lower_bound'], 'hay ocultos y el total es un mínimo' );
		check_neg09( false === strpos( json_encode( $r ), '"p300"' ), 'p300 no aparece en ninguna parte' );
	},
	'un producto que solo se preguntó no cuenta como faltante' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( null === item_neg09( $r, 'p400' ), 'p400 nunca faltó' );
	},
	'el canal filtra y la suma de canales no supera el total' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$wa = $lost->build( '2026-12-07', '2026-12-14', 'whatsapp', NOW_NEG09 );
		$ig = $lost->build( '2026-12-07', '2026-12-14', 'instagram', NOW_NEG09 );
		check_neg09( array( 'whatsapp' ) === $wa['channels'] && array( 'instagram' ) === $ig['channels'], 'canales' );
		check_neg09( 'ok' === $wa['status'] && 5 === item_neg09( $wa, 'p200' )['missed'], 'WhatsApp ve p200' );
		check_neg09( null === item_neg09( $ig, 'p200' ), 'Instagram no ve p200' );
	},
	'un período sin datos no se dibuja como cero' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-11-01', '2026-11-08', null, NOW_NEG09 );
		check_neg09( 'no_data' === $r['status'] && null === $r['total'] && array() === $r['items'], 'sin datos: ' . json_encode( $r['total'] ) );
		check_neg09( false === $r['lower_bound'] && false === $r['small'], 'sin indicadores falsos' );
	},
	'con hechos y sin faltantes sí es un cero real' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		foreach ( array( 51, 52, 53, 54, 55, 56 ) as $e ) {
			ask_neg09( $store, 'product.asked', 'instagram', 400, $e, '2026-12-09 15:00:00.000000' );
		}
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( 'none_missed' === $r['status'] && 0 === $r['total'] && array() === $r['items'], 'cero real: ' . json_encode( $r ) );
	},
	'solo suprimidos no es cero ni lista vacía conocida' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		foreach ( array( 41, 42 ) as $e ) {
			ask_neg09( $store, 'stock.missed', 'whatsapp', 300, $e, '2026-12-09 15:00:00.000000' );
		}
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( 'suppressed' === $r['status'] && null === $r['total'] && $r['hidden'] >= 1, 'suprimido: ' . json_encode( $r ) );
	},
	'una muestra pequeña se indica' => static function (): void {
		[ $store, $lost ] = stack_neg09();
		seed_demand_neg09( $store );
		$r = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( true === $r['small'], 'menos de 30 casos es muestra pequeña' );
		for ( $e = 1000; $e < 1040; $e++ ) {
			ask_neg09( $store, 'stock.missed', 'whatsapp', 500, $e, '2026-12-10 15:00:00.000000' );
		}
		$big = $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 );
		check_neg09( false === $big['small'] && 'p500' === $big['items'][0]['sku'] && 40 === $big['items'][0]['missed'], 'con 40 chats ya no es pequeña' );
	},
	'la serie no mezcla períodos y el vacío sigue siendo vacío' => static function (): void {
		[ $store, $lost, $obj ] = stack_neg09();
		seed_demand_neg09( $store );
		$series = $lost->periods( '2026-11-30', '2026-12-14', 7, null, NOW_NEG09 );
		check_neg09( 2 === count( $series ), 'dos períodos' );
		check_neg09( 'no_data' === $series[0]['status'] && null === $series[0]['total'], 'el primero sin datos: ' . $series[0]['status'] );
		check_neg09( 'ok' === $series[1]['status'] && 11 === $series[1]['total'], 'el segundo con datos' );
		check_neg09( 2 === count( $obj->periods( '2026-11-30', '2026-12-14', 7, NOW_NEG09 ) ), 'serie de objeciones' );
		check_neg09( array( array( '2026-12-01', '2026-12-04' ), array( '2026-12-04', '2026-12-05' ) ) === LostDemand::windows( '2026-12-01', '2026-12-05', 3 ), 'el último período puede ser más corto' );
	},
	'rangos, canales y respuestas fuera de contrato se rechazan' => static function (): void {
		[ , $lost, $obj ] = stack_neg09();
		check_neg09( rejects_neg09( static fn() => $lost->build( '2026-12-07', '2026-12-14', 'web', NOW_NEG09 ) ), 'canal web' );
		check_neg09( rejects_neg09( static fn() => $lost->build( '2026-12-14', '2026-12-07', null, NOW_NEG09 ) ), 'rango invertido' );
		check_neg09( rejects_neg09( static fn() => $lost->build( '2026-12-07', '2027-02-01', null, NOW_NEG09 ) ), 'futuro' );
		check_neg09( rejects_neg09( static fn() => LostDemand::windows( '2026-01-01', '2026-12-01', 1 ) ), 'demasiados períodos' );
		check_neg09( rejects_neg09( static fn() => LostDemand::windows( '2026-02-30', '2026-03-05', 1 ) ), 'fecha imposible' );
		check_neg09( rejects_neg09( static fn() => LostDemand::windows( '2026-12-01', '2026-12-05', 0 ) ), 'cero días' );
		$bad = new LostDemand( static fn(): array => array( 'kind' => 'hours' ) );
		check_neg09( rejects_neg09( static fn() => $bad->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 ) ), 'otro tipo de reporte' );
		$bad2 = new ObjectionReport( static fn(): array => array() );
		check_neg09( rejects_neg09( static fn() => $bad2->build( '2026-12-07', '2026-12-14', NOW_NEG09 ) ), 'BI12 fuera de contrato' );
		unset( $obj );
	},
	'las objeciones salen por tema con los pedidos que siguieron' => static function (): void {
		[ $store, , $obj ] = stack_neg09();
		seed_objections_neg09( $store );
		$r     = $obj->build( '2026-12-01', '2026-12-08', NOW_NEG09 );
		$price = topic_neg09( $r, 'price' );
		check_neg09( 'ok' === $r['status'], 'ok: ' . json_encode( $r ) );
		check_neg09( null !== $price && 17 === $price['episodes'] && 5 === $price['converted'], 'precio: 17 y 5 con pedido: ' . json_encode( $price ) );
		check_neg09( 294 === $price['converted_milli'], 'conversión 294 milésimas' );
		$ship = topic_neg09( $r, 'shipping' );
		check_neg09( null !== $ship && 12 === $ship['episodes'], 'envío: 12' );
		check_neg09( 'price' === $r['topics'][0]['topic'], 'precio primero' );
		check_neg09( 1 === $r['rejected'], 'la etiqueta clínica se descartó y se cuenta' );
	},
	'una versión suprimida deja el tema sin total' => static function (): void {
		[ $store, , $obj ] = stack_neg09();
		seed_objections_neg09( $store );
		$r     = $obj->build( '2026-12-01', '2026-12-08', NOW_NEG09 );
		$stock = topic_neg09( $r, 'stock' );
		check_neg09( null !== $stock && null === $stock['episodes'] && null === $stock['converted'] && $stock['hidden_versions'] >= 1, 'stock sin total: ' . json_encode( $stock ) );
		check_neg09( null === topic_neg09( $r, 'clinical' ), 'no hay tema fuera de la lista' );
		check_neg09( 'stock' === end( $r['topics'] )['topic'], 'los ocultos van al final' );
	},
	'un período sin episodios no es cero y sin etiquetas es otra cosa' => static function (): void {
		[ $store, , $obj ] = stack_neg09();
		$empty = $obj->build( '2026-11-01', '2026-11-08', NOW_NEG09 );
		check_neg09( 'no_data' === $empty['status'] && 0 === $empty['episodes'] && array() === $empty['topics'], 'sin episodios: ' . json_encode( $empty ) );
		$store->put(
			'episodes',
			array(
				'id'         => uuid_neg09( 1 ),
				'thread_id'  => uuid_neg09( 2 ),
				'channel'    => 'whatsapp',
				'purpose'    => 'purchase',
				'started_at' => '2026-12-02 15:00:00.000000',
				'expires_at' => '2027-06-01 00:00:00.000000',
			)
		);
		$none = $obj->build( '2026-12-01', '2026-12-08', NOW_NEG09 );
		check_neg09( 'no_labels' === $none['status'] && 1 === $none['episodes'] && array() === $none['topics'], 'sin etiquetas: ' . json_encode( $none ) );
	},
	'una muestra pequeña de objeciones se indica' => static function (): void {
		[ $store, , $obj ] = stack_neg09();
		seed_objections_neg09( $store );
		$r = $obj->build( '2026-12-01', '2026-12-08', NOW_NEG09 );
		check_neg09( true === $r['small'], 'con 29 episodios visibles es muestra pequeña: ' . json_encode( $r['small'] ) );
	},
	'ninguna respuesta lleva texto ni identificadores de personas' => static function (): void {
		[ $store, $lost, $obj ] = stack_neg09();
		seed_demand_neg09( $store );
		seed_objections_neg09( $store );
		$text = json_encode( array( $lost->build( '2026-12-07', '2026-12-14', null, NOW_NEG09 ), $obj->build( '2026-12-01', '2026-12-08', NOW_NEG09 ) ) );
		foreach ( array( 'thread', 'episode_id', 'message', 'body', 'phone', 'name', 'email', uuid_neg09( 101 ) ) as $needle ) {
			check_neg09( false === stripos( (string) $text, $needle ), 'no debe aparecer «' . $needle . '»' );
		}
	},
	'consultar no escribe' => static function (): void {
		[ $store, $lost, $obj ] = stack_neg09();
		seed_demand_neg09( $store );
		seed_objections_neg09( $store );
		$before = $store->count_all();
		$lost->periods( '2026-11-30', '2026-12-14', 7, null, NOW_NEG09 );
		$obj->periods( '2026-11-30', '2026-12-14', 7, NOW_NEG09 );
		check_neg09( $before === $store->count_all(), 'el almacén no cambia' );
	},
	'el descriptor de rutas pasa las reglas reales y no tiene manejador' => static function (): void {
		$dir = sys_get_temp_dir() . '/neg09-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir . '/routes', 0700, true );
		try {
			copy( __DIR__ . '/../../routes/demand.php', $dir . '/routes/demand.php' );
			$found = Routes::discover( $dir, true );
			check_neg09( array() === $found['rejected'], 'se acepta: ' . json_encode( $found['rejected'] ) );
			foreach ( array( 'Demand_lost', 'Demand_objections' ) as $op ) {
				$route = $found['accepted'][ $op ] ?? null;
				check_neg09( null !== $route && 'GET' === $route['method'] && 'bsc_chat_monitor' === $route['capability'], $op . ' es lectura de monitor' );
			}
			$lost = $found['accepted']['Demand_lost'];
			$objs = $found['accepted']['Demand_objections'];
			$ok   = static fn( array $route, array $query ): bool => Routes::valid_query( (string) $route['operation'], $query, $route['legacy_query'], $route['custom_query'] );
			$good = array(
				'from'    => '2026-12-07',
				'until'   => '2026-12-14',
				'days'    => '7',
				'channel' => 'whatsapp',
			);
			check_neg09( $ok( $lost, $good ), 'consulta válida' );
			check_neg09( ! $ok( $lost, array_merge( $good, array( 'days' => '0' ) ) ), 'cero días no' );
			check_neg09( ! $ok( $lost, array_merge( $good, array( 'q' => 'texto' ) ) ), 'parámetros ajenos no' );
			check_neg09( ! $ok( $lost, array_merge( $good, array( 'channel' => 'web' ) ) ), 'canal web no' );
			check_neg09( ! $ok( $objs, $good ), 'objeciones no filtran por canal' );
			check_neg09( 'lost' === ( $lost['handler']['method'] ?? null ) && 'objections' === ( $objs['handler']['method'] ?? null ) && $lost['handler']['class'] === $objs['handler']['class'], 'OPS05 las conecta con un mismo manejador' );
		} finally {
			@unlink( $dir . '/routes/demand.php' );
			@rmdir( $dir . '/routes' );
			@rmdir( $dir );
		}
	},
);

$orders = array( array_keys( $scenarios ), array_reverse( array_keys( $scenarios ) ), array_keys( $scenarios ) );
foreach ( $orders as $names ) {
	foreach ( $names as $name ) {
		try {
			$scenarios[ $name ]();
		} catch ( Throwable $e ) {
			fwrite( STDERR, 'FALLA [' . $name . ']: ' . $e->getMessage() . PHP_EOL );
			exit( 1 );
		}
	}
}
echo 'NEG09 OK (' . count( $scenarios ) . ' escenarios, 3 pasadas)' . PHP_EOL;

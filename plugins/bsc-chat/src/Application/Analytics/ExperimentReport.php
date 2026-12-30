<?php
/**
 * Guía publicada por episodio: asignación estable, muestras, cobertura y comparación prudente.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Ports\AnalyticsStore;
use InvalidArgumentException;

/**
 * Compara versiones de la guía de la asesora por episodio. Solo lectura; no contacta a nadie ni reactiva contactos.
 *
 * - `assign` reparte las unidades (episodios) entre versiones con un hash estable: la misma unidad recibe siempre la misma versión
 *   y el orden de la lista no cambia el reparto.
 * - Solo cuentan los episodios de compra de WhatsApp e Instagram con ventana madura (siete días desde el inicio).
 * - Un episodio con dos pedidos es una conversión. Quejas, devoluciones y objeciones se cuentan por episodio distinto.
 * - Se muestran muestras y cobertura por versión, canal y stock. No hay ganador sin muestras y tamaños comparables ni con estratos
 *   desbalanceados, y nunca se declara efecto causal: el informe es observacional.
 * - Las etiquetas se limitan a temas comerciales de lista cerrada. Cualquier otra etiqueta se descarta y se cuenta.
 */
final class ExperimentReport {
	public const MIN_GROUP = 5;
	public const MIN_ARM   = 30;
	/** Tamaño relativo mínimo entre el brazo menor y el mayor, en milésimas. */
	public const MIN_RATIO = 700;
	/** Diferencia máxima, en milésimas, entre la composición de dos brazos dentro de un estrato. */
	public const MAX_IMBALANCE = 150;
	public const GRACE_DAYS    = 7;
	public const CHANNELS      = array( 'whatsapp', 'instagram' );
	public const TOPICS        = array( 'price', 'stock', 'shipping', 'payment', 'product', 'other' );
	public const NONE          = 'unversioned';

	private const VERSION = '/^[A-Za-z0-9_.-]{1,32}$/D';
	private const UNIT    = '/^[A-Za-z0-9_-]{1,64}$/D';
	private const DAY     = 86400000000;

	/**
	 * Recibe las dependencias.
	 *
	 * @param AnalyticsStore $store Almacén analítico (solo lectura).
	 * @param int            $min_group Tamaño mínimo de un grupo visible.
	 * @param int            $min_arm Episodios maduros mínimos por versión para comparar.
	 * @throws InvalidArgumentException Si los mínimos no protegen o no comparan.
	 */
	public function __construct( private readonly AnalyticsStore $store, private readonly int $min_group = self::MIN_GROUP, private readonly int $min_arm = self::MIN_ARM ) {
		if ( $min_group < 2 || $min_group > 1000 || $min_arm < $min_group ) {
			throw new InvalidArgumentException( 'Invalid minimums.' );
		}
	}

	/**
	 * Versión asignada a una unidad. Estable, sin estado y sin depender del orden de la lista.
	 *
	 * @param string            $experiment Nombre del experimento.
	 * @param string            $unit Unidad opaca (episodio o hilo).
	 * @param array<int,string> $versions Versiones en prueba, dos como mínimo y sin repetir.
	 * @throws InvalidArgumentException Si algún dato no es válido.
	 */
	public static function assign( string $experiment, string $unit, array $versions ): string {
		if ( 1 !== preg_match( self::VERSION, $experiment ) || 1 !== preg_match( self::UNIT, $unit ) || count( $versions ) < 2 || count( $versions ) > 8 ) {
			throw new InvalidArgumentException( 'Invalid assignment.' );
		}
		foreach ( $versions as $version ) {
			if ( ! is_string( $version ) || 1 !== preg_match( self::VERSION, $version ) || self::NONE === $version ) {
				throw new InvalidArgumentException( 'Invalid version.' );
			}
		}
		$sorted = array_values( array_unique( $versions ) );
		if ( count( $sorted ) !== count( $versions ) ) {
			throw new InvalidArgumentException( 'Repeated version.' );
		}
		sort( $sorted, SORT_STRING );
		return $sorted[ hexdec( substr( hash( 'sha256', 'bsc-exp|' . $experiment . '|' . $unit ), 0, 8 ) ) % count( $sorted ) ];
	}

	/**
	 * Informe de versiones del período.
	 *
	 * @param string $from_day Primer día de Bogotá.
	 * @param string $until_day Último día, exclusivo.
	 * @param string $now Instante actual, UTC.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el período no es válido.
	 */
	public function build( string $from_day, string $until_day, string $now ): array {
		$w     = CohortReport::window( $from_day, $until_day, $now );
		$end   = CohortReport::stamp( $w['now_us'] + self::DAY );
		$items = $this->episodes( $w, $end );
		$rows  = $items['rows'];

		$versions = array();
		foreach ( $rows as $row ) {
			$versions[ $row['version'] ] = true;
		}
		ksort( $versions );
		$named = array_values( array_diff( array_keys( $versions ), array( self::NONE ) ) );

		$groups = array();
		foreach ( array_keys( $versions ) as $version ) {
			$groups[ $version ] = array_values( array_filter( $rows, static fn( array $r ): bool => $r['version'] === $version ) );
		}
		$total  = count( $rows );
		$with   = $total - count( $groups[ self::NONE ] ?? array() );
		$mature = static fn( array $set ): array => array_values( array_filter( $set, static fn( array $r ): bool => $r['mature'] ) );
		$counts = array();
		foreach ( $groups as $version => $set ) {
			$counts[ $version ] = count( $mature( $set ) );
		}
		$why   = CohortReport::guard( $counts, $this->min_group );
		$cards = array();
		foreach ( $groups as $version => $set ) {
			$cards[] = $this->card( (string) $version, $set, $why[ $version ] );
		}

		return array(
			'versions'    => $cards,
			'strata'      => $this->strata( $groups ),
			'objections'  => $this->objections( $groups ),
			'workshop'    => $this->workshop( $rows ),
			'coverage'    => array(
				'episodes'        => $total,
				'with_version'    => $with,
				'unversioned'     => $total - $with,
				'versioned_milli' => CohortReport::milli( $with, $total ),
				'immature'        => $total - count( $mature( $rows ) ),
				'rejected_labels' => $items['rejected'],
				'reservations'    => array(
					'available' => false,
					'reason'    => 'no_signal_kind',
				),
			),
			'comparison'  => $this->compare( $named, $groups ),
			'definitions' => array(
				'universe'   => 'Episodios de compra de WhatsApp e Instagram que empiezan en el período. Solo los de ventana madura (siete días) entran en las tasas.',
				'conversion' => 'Episodio con al menos un pedido vinculado. Dos pedidos del mismo episodio cuentan una conversión.',
				'stock'      => 'Un episodio es «missed» si registró una consulta sin existencias; si no, «in_stock».',
				'complaint'  => 'Episodio con una queja abierta, contada una vez.',
				'refund'     => 'Episodio con un pedido que tiene devolución, contracargo o reverso.',
				'causal'     => 'El informe es observacional. No declara efecto causal.',
			),
			'freshness'   => array(
				'as_of'          => $now,
				'newest_fact_at' => $items['newest'],
				'lag_seconds'    => null === $items['newest'] ? null : max( 0, intdiv( $w['now_us'] - EpisodePolicy::micros( $items['newest'] ), 1000000 ) ),
			),
		);
	}

	/**
	 * Episodios de compra con sus hechos.
	 *
	 * @param array<string,mixed> $w Período.
	 * @param string              $end Fin UTC de lectura.
	 * @return array{rows:list<array<string,mixed>>,rejected:int,newest:?string}
	 */
	private function episodes( array $w, string $end ): array {
		$rows = array();
		foreach ( $this->store->read( 'episodes', $w['from'], $w['until'] ) as $row ) {
			if ( ! in_array( $row['channel'], self::CHANNELS, true ) || 'purchase' !== $row['purpose'] ) {
				continue;
			}
			$at      = EpisodePolicy::micros( (string) $row['started_at'] );
			$version = $row['playbook_version'] ?? null;
			if ( ! is_string( $version ) || 1 !== preg_match( self::VERSION, $version ) ) {
				$version = self::NONE;
			}
			$rows[ (string) $row['id'] ] = array(
				'version'  => $version,
				'channel'  => (string) $row['channel'],
				'stock'    => 'in_stock',
				'mature'   => $at + self::GRACE_DAYS * self::DAY <= $w['now_us'],
				'orders'   => array(),
				'claim'    => false,
				'refund'   => false,
				'topics'   => array(),
				'attended' => null,
				'ordered'  => array(),
				'started'  => (string) $row['started_at'],
			);
		}
		$newest   = null;
		$rejected = 0;
		foreach ( $this->store->read( 'signals', $w['from'], $end ) as $s ) {
			$id = (string) ( $s['episode_id'] ?? '' );
			if ( ! isset( $rows[ $id ] ) ) {
				continue;
			}
			$newest = max( (string) $newest, (string) $s['occurred_at'] );
			switch ( $s['kind'] ) {
				case 'stock.missed':
					$rows[ $id ]['stock'] = 'missed';
					break;
				case 'claim.opened':
					$rows[ $id ]['claim'] = true;
					break;
				case 'objection.tagged':
					if ( in_array( $s['topic'] ?? null, self::TOPICS, true ) ) {
						$rows[ $id ]['topics'][ (string) $s['topic'] ] = true;
					} else {
						++$rejected;
					}
					break;
				case 'workshop.attended':
					$at                      = (string) $s['occurred_at'];
					$rows[ $id ]['attended'] = null === $rows[ $id ]['attended'] ? $at : min( $rows[ $id ]['attended'], $at );
					break;
				case 'order.created':
					if ( null !== ( $s['order_id'] ?? null ) ) {
						$rows[ $id ]['orders'][ (int) $s['order_id'] ] = true;
						$rows[ $id ]['ordered'][]                      = (string) $s['occurred_at'];
					}
					break;
			}
		}
		$order_of = array();
		foreach ( $rows as $id => $row ) {
			foreach ( array_keys( $row['orders'] ) as $order ) {
				$order_of[ $order ][] = $id;
			}
		}
		foreach ( $this->store->read( 'movements', $w['from'], $end ) as $m ) {
			if ( in_array( $m['kind'], array( 'refund', 'chargeback', 'reversal' ), true ) ) {
				foreach ( $order_of[ (int) $m['order_id'] ] ?? array() as $id ) {
					$rows[ $id ]['refund'] = true;
				}
			}
		}
		foreach ( $rows as $id => $row ) {
			$rows[ $id ]['converted'] = (bool) $row['orders'];
			$after                    = null !== $row['attended'] && array() !== array_filter( $row['ordered'], static fn( string $t ): bool => $t > $row['attended'] );
			$rows[ $id ]['after']     = $after;
			unset( $rows[ $id ]['ordered'] );
		}
		return array(
			'rows'     => array_values( $rows ),
			'rejected' => $rejected,
			'newest'   => '' === (string) $newest ? null : $newest,
		);
	}

	/**
	 * Tarjeta de una versión: muestra, cobertura y tasas.
	 *
	 * @param string                    $version Versión.
	 * @param list<array<string,mixed>> $set Episodios de la versión.
	 * @param ?string                   $reason Motivo de supresión de la muestra.
	 * @return array<string,mixed>
	 */
	private function card( string $version, array $set, ?string $reason ): array {
		$ready = array_values( array_filter( $set, static fn( array $r ): bool => $r['mature'] ) );
		$n     = count( $ready );
		$conv  = count( array_filter( $ready, static fn( array $r ): bool => $r['converted'] ) );
		$claim = count( array_filter( $ready, static fn( array $r ): bool => $r['claim'] ) );
		$ref   = count( array_filter( $ready, static fn( array $r ): bool => $r['refund'] ) );
		$hide  = null !== $reason;
		$gate  = fn( int $v ): ?int => ( $hide || $this->odd( $v, $n ) ) ? null : $v;
		$rate  = fn( int $v ): ?int => ( $hide || $this->odd( $v, $n ) ) ? null : CohortReport::milli( $v, $n );
		return array(
			'version'          => $version,
			'episodes'         => $hide ? null : count( $set ),
			'mature'           => $hide ? null : $n,
			'immature'         => $hide ? null : count( $set ) - $n,
			'converted'        => $gate( $conv ),
			'conversion_milli' => $rate( $conv ),
			'complaints'       => $gate( $claim ),
			'complaint_milli'  => $rate( $claim ),
			'refunds'          => $gate( $ref ),
			'refund_milli'     => $rate( $ref ),
			'suppressed'       => $hide,
			'reason'           => $reason,
		);
	}

	/**
	 * Si un conteo parcial deja pocos casos de un lado u otro.
	 *
	 * @param int $part Parte.
	 * @param int $whole Total.
	 */
	private function odd( int $part, int $whole ): bool {
		return ( $part > 0 && $part < $this->min_group ) || ( $whole - $part > 0 && $whole - $part < $this->min_group );
	}

	/**
	 * Muestras y conversión por canal y por stock, dentro de cada versión.
	 *
	 * @param array<string,list<array<string,mixed>>> $groups Episodios por versión.
	 * @return list<array<string,mixed>>
	 */
	private function strata( array $groups ): array {
		$out = array();
		foreach ( array(
			'channel' => self::CHANNELS,
			'stock'   => array( 'in_stock', 'missed' ),
		) as $dimension => $values ) {
			foreach ( $values as $value ) {
				$counts = array();
				$cells  = array();
				foreach ( $groups as $version => $set ) {
					$ready              = array_values( array_filter( $set, static fn( array $r ): bool => $r['mature'] && $r[ $dimension ] === $value ) );
					$counts[ $version ] = count( $ready );
					$cells[ $version ]  = count( array_filter( $ready, static fn( array $r ): bool => $r['converted'] ) );
				}
				$why  = CohortReport::guard( $counts, $this->min_group );
				$rows = array();
				foreach ( $counts as $version => $n ) {
					$hide   = null !== $why[ $version ] || $this->odd( $cells[ $version ], $n );
					$rows[] = array(
						'version'          => (string) $version,
						'n'                => null !== $why[ $version ] ? null : $n,
						'converted'        => $hide ? null : $cells[ $version ],
						'conversion_milli' => $hide ? null : CohortReport::milli( $cells[ $version ], $n ),
						'suppressed'       => $hide,
					);
				}
				$out[] = array(
					'dimension' => $dimension,
					'value'     => $value,
					'versions'  => $rows,
				);
			}
		}
		return $out;
	}

	/**
	 * Objeciones etiquetadas por tema y versión, con cuántas terminaron en pedido.
	 *
	 * @param array<string,list<array<string,mixed>>> $groups Episodios por versión.
	 * @return list<array<string,mixed>>
	 */
	private function objections( array $groups ): array {
		$out = array();
		foreach ( self::TOPICS as $topic ) {
			$counts = array();
			$conv   = array();
			foreach ( $groups as $version => $set ) {
				$with               = array_values( array_filter( $set, static fn( array $r ): bool => $r['mature'] && isset( $r['topics'][ $topic ] ) ) );
				$counts[ $version ] = count( $with );
				$conv[ $version ]   = count( array_filter( $with, static fn( array $r ): bool => $r['converted'] ) );
			}
			if ( ! array_sum( $counts ) ) {
				continue;
			}
			$why  = CohortReport::guard( $counts, $this->min_group );
			$rows = array();
			foreach ( $counts as $version => $n ) {
				$hide   = null !== $why[ $version ] || $this->odd( $conv[ $version ], $n );
				$rows[] = array(
					'version'    => (string) $version,
					'episodes'   => null !== $why[ $version ] ? null : $n,
					'converted'  => $hide ? null : $conv[ $version ],
					'suppressed' => $hide,
				);
			}
			$out[] = array(
				'topic'    => $topic,
				'versions' => $rows,
			);
		}
		return $out;
	}

	/**
	 * Pedidos tras taller: episodios con asistencia y pedido posterior.
	 *
	 * @param list<array<string,mixed>> $rows Episodios.
	 * @return array<string,mixed>
	 */
	private function workshop( array $rows ): array {
		$att   = array_values( array_filter( $rows, static fn( array $r ): bool => null !== $r['attended'] && $r['mature'] ) );
		$n     = count( $att );
		$after = count( array_filter( $att, static fn( array $r ): bool => $r['after'] ) );
		$hide  = $this->odd( $after, $n ) || ( $n > 0 && $n < $this->min_group );
		return array(
			'attended'   => ( $n > 0 && $n < $this->min_group ) ? null : $n,
			'ordered'    => $hide ? null : $after,
			'rate_milli' => $hide ? null : CohortReport::milli( $after, $n ),
			'suppressed' => $hide,
		);
	}

	/**
	 * Comparación prudente entre versiones nombradas. Nunca causal.
	 *
	 * @param array<int,string>                       $named Versiones con nombre.
	 * @param array<string,list<array<string,mixed>>> $groups Episodios por versión.
	 * @return array<string,mixed>
	 */
	private function compare( array $named, array $groups ): array {
		$base = array(
			'winner'        => null,
			'causal'        => false,
			'causal_reason' => 'observational',
			'min_arm'       => $this->min_arm,
			'note'          => 'Diferencia descriptiva. No prueba que la guía cause el resultado.',
		);
		if ( count( $named ) < 2 ) {
			return array( 'status' => 'single_version' ) + $base;
		}
		$ready = array();
		foreach ( $named as $version ) {
			$ready[ $version ] = array_values( array_filter( $groups[ $version ], static fn( array $r ): bool => $r['mature'] ) );
		}
		$sizes = array_map( 'count', $ready );
		if ( min( $sizes ) < $this->min_arm ) {
			return array( 'status' => 'insufficient_sample' ) + $base;
		}
		if ( 1000 * min( $sizes ) < self::MIN_RATIO * max( $sizes ) ) {
			return array(
				'status' => 'not_comparable',
				'reason' => 'unequal_sizes',
			) + $base;
		}
		foreach ( array(
			'channel' => self::CHANNELS,
			'stock'   => array( 'in_stock', 'missed' ),
		) as $dimension => $values ) {
			foreach ( $values as $value ) {
				$shares = array();
				foreach ( $ready as $version => $set ) {
					$shares[] = (int) CohortReport::milli( count( array_filter( $set, static fn( array $r ): bool => $r[ $dimension ] === $value ) ), count( $set ) );
				}
				if ( max( $shares ) - min( $shares ) > self::MAX_IMBALANCE ) {
					return array(
						'status' => 'not_comparable',
						'reason' => 'unbalanced_' . $dimension,
					) + $base;
				}
			}
		}
		$rate = array();
		foreach ( $ready as $version => $set ) {
			$rate[ $version ] = array(
				count( array_filter( $set, static fn( array $r ): bool => $r['converted'] ) ),
				count( $set ),
			);
		}
		uasort( $rate, static fn( array $a, array $b ): int => ( $b[0] * $a[1] <=> $a[0] * $b[1] ) );
		$keys            = array_keys( $rate );
		list( $x1, $n1 ) = $rate[ $keys[0] ];
		list( $x2, $n2 ) = $rate[ $keys[1] ];
		$p1              = $x1 / $n1;
		$p2              = $x2 / $n2;
		$pool            = ( $x1 + $x2 ) / ( $n1 + $n2 );
		$se              = sqrt( $pool * ( 1 - $pool ) * ( 1 / $n1 + 1 / $n2 ) );
		$z               = $se > 0 ? ( $p1 - $p2 ) / $se : 0.0;
		return array(
			'status'     => $z >= 1.96 ? 'difference' : 'no_difference',
			'diff_milli' => (int) round( ( $p1 - $p2 ) * 1000 ),
			'z_milli'    => (int) round( $z * 1000 ),
		) + array( 'winner' => $z >= 1.96 ? $keys[0] : null ) + $base;
	}
}

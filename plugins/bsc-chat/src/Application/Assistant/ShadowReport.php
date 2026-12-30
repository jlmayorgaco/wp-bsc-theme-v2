<?php
/**
 * Informe del modo sombra por intención (IA19).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Ports\ShadowStore;
use InvalidArgumentException;

/**
 * Resume las comparaciones de un intervalo: por intención de la clienta, cuántas corridas se compararon, qué tanto
 * coincide el acto de la respuesta, la derivación, los importes y los productos, y cuánto más o menos escribe el
 * asistente. Solo suma contadores: no ve texto alguno.
 */
final class ShadowReport {
	/** Contadores que se suman tal cual entre estados. */
	private const SUMS = array( 'act_match', 'derived_match', 'assistant_derived', 'advisor_derived', 'price_same', 'price_different', 'product_same', 'product_different', 'assistant_len', 'advisor_len', 'cost_micro' );

	/**
	 * Recibe el registro de métricas.
	 *
	 * @param ShadowStore $store Registro.
	 */
	public function __construct( private readonly ShadowStore $store ) {}

	/**
	 * Resume el intervalo [desde, hasta).
	 *
	 * Cada línea trae `runs` (todas las corridas), `compared` (las que llegaron a compararse) y los contadores por
	 * estado `skipped`, `budget`, `failed` y `running` (reclamadas sin cerrar). Las tasas son nulas si no hay base.
	 *
	 * @param int $from Instante UNIX inicial.
	 * @param int $to Instante UNIX final, excluido.
	 * @return array{from:int,to:int,total:array<string,mixed>,intents:list<array<string,mixed>>}
	 * @throws InvalidArgumentException Con `invalid_range` si el intervalo está vacío.
	 */
	public function summarize( int $from, int $to ): array {
		if ( $from < 0 || $to <= $from ) {
			throw new InvalidArgumentException( 'invalid_range' );
		}
		$by    = array();
		$total = $this->blank( 'total' );
		foreach ( $this->store->summary( $from, $to ) as $row ) {
			$key          = '' === (string) ( $row['intent'] ?? '' ) ? 'unclassified' : (string) $row['intent'];
			$by[ $key ] ??= $this->blank( $key );
			foreach ( array( &$by[ $key ], &$total ) as &$line ) {
				$this->add( $line, $row );
			}
			unset( $line );
		}
		ksort( $by );
		return array(
			'from'    => $from,
			'to'      => $to,
			'total'   => $this->rates( $total ),
			'intents' => array_values( array_map( fn( array $line ): array => $this->rates( $line ), $by ) ),
		);
	}

	/**
	 * Línea en cero.
	 *
	 * @param string $intent Intención o `total`.
	 * @return array<string,mixed>
	 */
	private function blank( string $intent ): array {
		return array(
			'intent'   => $intent,
			'runs'     => 0,
			'compared' => 0,
			'skipped'  => 0,
			'budget'   => 0,
			'failed'   => 0,
			'running'  => 0,
		) + array_fill_keys( self::SUMS, 0 );
	}

	/**
	 * Suma una fila agrupada.
	 *
	 * @param array<string,mixed> $line Línea acumulada.
	 * @param array<string,mixed> $row Fila de una intención y un estado.
	 */
	private function add( array &$line, array $row ): void {
		$state         = (string) ( $row['state'] ?? '' );
		$line['runs'] += (int) $row['runs'];
		if ( 'done' === $state ) {
			$line['compared'] += (int) $row['runs'];
			foreach ( self::SUMS as $column ) {
				$line[ $column ] += (int) ( $row[ $column ] ?? 0 );
			}
		} elseif ( isset( $line[ $state ] ) && in_array( $state, array( 'skipped', 'budget', 'failed', 'running' ), true ) ) {
			$line[ $state ] += (int) $row['runs'];
		}
		if ( 'done' !== $state ) {
			$line['cost_micro'] += (int) ( $row['cost_micro'] ?? 0 );
		}
	}

	/**
	 * Agrega las tasas a una línea.
	 *
	 * @param array<string,mixed> $line Línea con sumas.
	 * @return array<string,mixed>
	 */
	private function rates( array $line ): array {
		$line['act_match_rate']     = self::ratio( (int) $line['act_match'], (int) $line['compared'] );
		$line['derived_match_rate'] = self::ratio( (int) $line['derived_match'], (int) $line['compared'] );
		$line['price_same_rate']    = self::ratio( (int) $line['price_same'], (int) $line['price_same'] + (int) $line['price_different'] );
		$line['product_same_rate']  = self::ratio( (int) $line['product_same'], (int) $line['product_same'] + (int) $line['product_different'] );
		$line['length_ratio']       = self::ratio( (int) $line['assistant_len'], (int) $line['advisor_len'] );
		return $line;
	}

	/**
	 * Cociente redondeado a tres decimales, o nulo sin base.
	 *
	 * @param int $part Numerador.
	 * @param int $whole Denominador.
	 */
	private static function ratio( int $part, int $whole ): ?float {
		return $whole > 0 ? round( $part / $whole, 3 ) : null;
	}
}

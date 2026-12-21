<?php
/**
 * Orden de uso de dos productos según su paso de rutina.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Knowledge;

/**
 * Decide cuál de dos productos va primero a partir del «paso de rutina» curado de cada uno (ADM04).
 *
 * Solo hay orden entre pasos con posición fija. Mismo paso es empate y se informa; la mascarilla no tiene posición
 * fija y no se ordena. Un producto de noche y otro de día no comparten rutina. Nunca se infiere de ingredientes.
 */
final class RoutineOrder {
	/** Posición de cada paso en la rutina, de menor a mayor. */
	public const RANK = array(
		'limpiador'        => 1,
		'tónico'           => 2,
		'sérum'            => 3,
		'contorno de ojos' => 4,
		'crema'            => 5,
		'protector solar'  => 6,
	);

	/**
	 * Compara dos productos.
	 *
	 * Resultados: `ordered` (con `first` y `second`), `tie` (mismo paso), `separate` (uno es solo de noche y el otro
	 * de día) o `unknown` (falta el paso o no tiene posición fija).
	 *
	 * @param array{product_id:int,routine_step:?string,warning_codes?:list<string>} $a Datos curados del primero.
	 * @param array{product_id:int,routine_step:?string,warning_codes?:list<string>} $b Datos curados del segundo.
	 * @return array{status:string,first:?int,second:?int,steps:array<int,string>}
	 */
	public function compare( array $a, array $b ): array {
		$step_a = $a['routine_step'] ?? null;
		$step_b = $b['routine_step'] ?? null;
		$empty  = array(
			'status' => 'unknown',
			'first'  => null,
			'second' => null,
			'steps'  => array(),
		);
		if ( ! is_string( $step_a ) || ! is_string( $step_b ) || ! isset( self::RANK[ $step_a ], self::RANK[ $step_b ] ) ) {
			return $empty;
		}
		$id_a  = $a['product_id'];
		$id_b  = $b['product_id'];
		$steps = array(
			$id_a => $step_a,
			$id_b => $step_b,
		);
		if ( ( self::is_night_only( $a ) && 'protector solar' === $step_b ) || ( self::is_night_only( $b ) && 'protector solar' === $step_a ) ) {
			return array_merge(
				$empty,
				array(
					'status' => 'separate',
					'steps'  => $steps,
				)
			);
		}
		$rank_a = self::RANK[ $step_a ];
		$rank_b = self::RANK[ $step_b ];
		if ( $rank_a === $rank_b ) {
			return array_merge(
				$empty,
				array(
					'status' => 'tie',
					'steps'  => $steps,
				)
			);
		}
		$a_first = $rank_a < $rank_b;
		return array(
			'status' => 'ordered',
			'first'  => $a_first ? $id_a : $id_b,
			'second' => $a_first ? $id_b : $id_a,
			'steps'  => $steps,
		);
	}

	/**
	 * Ordena varios productos por su paso de rutina, de menor a mayor posición.
	 *
	 * Solo se ordena si todos tienen paso con posición fija, no repiten producto y ninguno de noche coincide con un
	 * protector solar. En cualquier otro caso devuelve `unknown` y no se afirma ningún orden. El empate de paso se
	 * resuelve por identificador para que el resultado sea estable.
	 *
	 * @param list<array{product_id:int,routine_step:?string,warning_codes?:list<string>}> $items Datos curados.
	 * @return array{status:string,ids:list<int>,steps:array<int,string>} `ordered` o `unknown`.
	 */
	public function sequence( array $items ): array {
		$empty = array(
			'status' => 'unknown',
			'ids'    => array(),
			'steps'  => array(),
		);
		if ( array() === $items ) {
			return $empty;
		}
		$steps = array();
		$sun   = false;
		$night = false;
		foreach ( $items as $item ) {
			$id   = $item['product_id'] ?? null;
			$step = $item['routine_step'] ?? null;
			if ( ! is_int( $id ) || $id < 1 || isset( $steps[ $id ] ) || ! is_string( $step ) || ! isset( self::RANK[ $step ] ) ) {
				return $empty;
			}
			$steps[ $id ] = $step;
			$sun          = $sun || 'protector solar' === $step;
			$night        = $night || self::is_night_only( $item );
		}
		if ( $sun && $night ) {
			return $empty;
		}
		uksort(
			$steps,
			static fn( int $a, int $b ): int => array( self::RANK[ $steps[ $a ] ], $a ) <=> array( self::RANK[ $steps[ $b ] ], $b )
		);
		return array(
			'status' => 'ordered',
			'ids'    => array_keys( $steps ),
			'steps'  => $steps,
		);
	}

	/**
	 * Indica si la ficha pide usarlo solo de noche.
	 *
	 * @param array<string,mixed> $facts Datos curados.
	 */
	private static function is_night_only( array $facts ): bool {
		$codes = $facts['warning_codes'] ?? array();
		return is_array( $codes ) && in_array( 'night_only', $codes, true );
	}
}

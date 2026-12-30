<?php
/**
 * Valor en pesos de los Bubble Points.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Sales\FreeShippingGap;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Convierte puntos en centavos enteros con la misma regla que el sistema de puntos del tema.
 *
 * La regla vive en `plugins/bubble-points/includes/redeem.php`: `points_to_currency()` = `(int) round( puntos * 75000 / 1000 )`
 * pesos, es decir 1.000 puntos son $75.000. Aquí se reproduce como respaldo y, si el montaje inyecta esa función, manda
 * la del plugin: así un cambio de tasa en el tema no deja al chat diciendo otra cifra. Application no depende de
 * Infrastructure ni de WordPress (F03), por eso la función llega por el constructor.
 *
 * Todo importe sale en centavos enteros (1 peso = 100 centavos, como CAT03) y se escribe solo con aritmética entera.
 */
final readonly class PointsValue {
	/** Pesos que valen `RATE_POINTS` puntos (tasa de `points_to_currency()`). */
	private const RATE_PESOS = 75000;

	/** Puntos que valen `RATE_PESOS` pesos. */
	private const RATE_POINTS = 1000;

	/** Saldo máximo creíble. Más allá es un dato corrupto, no una clienta con mil millones de puntos. */
	public const MAX_POINTS = 1000000000;

	/**
	 * Regla delegada, ya convertida en cierre.
	 *
	 * @var (Closure(int):mixed)|null
	 */
	private ?Closure $to_pesos;

	/**
	 * Recibe la regla de conversión del sistema de puntos, si el montaje la tiene.
	 *
	 * @param Closure|string|null $to_pesos Función `fn( int $points ): int|float|string` con el valor en pesos: un cierre o el nombre de una función invocable como `'points_to_currency'`. Sin ella se usa la regla local.
	 * @throws InvalidArgumentException `invalid_rule` si se pasa algo que no es invocable.
	 */
	public function __construct( Closure|string|null $to_pesos = null ) {
		if ( null !== $to_pesos && ! is_callable( $to_pesos ) ) {
			throw new InvalidArgumentException( 'invalid_rule' );
		}
		$this->to_pesos = null === $to_pesos ? null : Closure::fromCallable( $to_pesos );
	}

	/**
	 * Valor de un saldo en centavos, o `null` si el saldo o la conversión no son confiables.
	 *
	 * @param int $points Puntos, de 0 a `MAX_POINTS`.
	 */
	public function cents( int $points ): ?int {
		if ( $points < 0 || $points > self::MAX_POINTS ) {
			return null;
		}
		if ( null === $this->to_pesos ) {
			return FreeShippingGap::to_cents( intdiv( $points * self::RATE_PESOS + intdiv( self::RATE_POINTS, 2 ), self::RATE_POINTS ) );
		}
		try {
			$pesos = ( $this->to_pesos )( $points );
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $pesos ) || is_float( $pesos ) || is_string( $pesos ) ? FreeShippingGap::to_cents( $pesos ) : null;
	}

	/**
	 * Escribe puntos con separador de miles: `1.470`.
	 *
	 * @param int $points Puntos.
	 */
	public static function format_points( int $points ): string {
		return (string) preg_replace( '/\B(?=(\d{3})+(?!\d))/', '.', (string) max( 0, $points ) );
	}

	/**
	 * Tramos de canje válidos, de menor a mayor, sin repetir puntos.
	 *
	 * Cada tramo del plugin es `array{points:int, price:int}`: los puntos que cuesta y el valor del cupón en pesos.
	 * Lo que no tenga esa forma, sea cero o negativo, o no quepa en centavos, se descarta sin avisar.
	 *
	 * @param mixed $raw Lista leída del sistema de puntos.
	 * @return list<array{points:int,cents:int}>
	 */
	public static function tiers( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$tiers = array();
		foreach ( $raw as $tier ) {
			if ( ! is_array( $tier ) || ! is_int( $tier['points'] ?? null ) || ! is_int( $tier['price'] ?? null )
				|| $tier['points'] < 1 || $tier['points'] > self::MAX_POINTS || $tier['price'] < 1 ) {
				continue;
			}
			$cents = FreeShippingGap::to_cents( $tier['price'] );
			if ( null !== $cents && $cents > 0 ) {
				$tiers[ $tier['points'] ] = array(
					'points' => $tier['points'],
					'cents'  => $cents,
				);
			}
		}
		ksort( $tiers );
		return array_values( $tiers );
	}

	/**
	 * El tramo más alto que el saldo alcanza, o `null` si no alcanza ninguno.
	 *
	 * @param int                               $balance Saldo en puntos.
	 * @param list<array{points:int,cents:int}> $tiers Tramos ya validados por `tiers()`.
	 * @return array{points:int,cents:int}|null
	 */
	public static function best_tier( int $balance, array $tiers ): ?array {
		$best = null;
		foreach ( $tiers as $tier ) {
			if ( $tier['points'] <= $balance ) {
				$best = $tier;
			}
		}
		return $best;
	}
}

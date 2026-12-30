<?php
/**
 * Regla del cupón de recuperación de carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use InvalidArgumentException;

/**
 * Qué se ofrece, a quién y cuánto puede costar, para el segundo recordatorio de un carrito. Dominio puro: no conoce WooCommerce.
 *
 * La regla es la única fuente del descuento: nadie lo cambia en una conversación (el asistente no negocia). Solo admite
 * cupones de descuento (`percent` o `fixed`); el resto de ofertas de campaña no tiene sentido aquí.
 *
 * Topes:
 *  - **Por cupón** (`max_discount`): lo máximo que puede costar un cupón en el peor caso ({@see Offer::commitment()}); la regla
 *    no se construye si lo supera.
 *  - **De presupuesto** (`budget`): compromiso total de cada periodo. Cuando se agota, ese periodo no emite más.
 *  - **Una vez por persona en el periodo** (`period_days`): el tiempo se divide en periodos consecutivos desde `starts_at`;
 *    cada periodo es una campaña de {@see Offer} (`<id>-p<n>`), así que el código de la persona cambia con el periodo. Además
 *    {@see self::cutoff()} marca hasta dónde mirar atrás para negar un segundo cupón aunque caiga en el periodo siguiente.
 *
 * Elegibilidad ({@see self::why_not()}): es el segundo mensaje, el primero ya salió hace al menos `min_gap_hours` y el carrito
 * sigue sin recuperarse. Los límites numéricos de aquí son los de la política comercial pendiente de decidir (ver la
 * evidencia de NEG08); `Offer` conserva las cotas duras.
 */
final readonly class RecoveryCouponRule {
	/** Mensaje del que cuelga el cupón. */
	public const SECOND_MESSAGE = 2;

	/** Periodo máximo, en días. */
	public const MAX_PERIOD_DAYS = 365;

	/** Vigencia máxima del cupón de recuperación, en días (más corta que la cota dura de `Offer`). */
	public const MAX_VALID_DAYS = 30;

	/** Espera máxima exigida entre el primer y el segundo mensaje, en horas. */
	public const MAX_GAP_HOURS = 168;

	/**
	 * Construye y valida la regla.
	 *
	 * @param string $id Identificador estable de la regla (6 a 32 letras, números y guiones).
	 * @param bool   $enabled Si la regla está encendida.
	 * @param string $kind `percent` o `fixed`.
	 * @param int    $value Porcentaje o pesos.
	 * @param int    $max_spend Carrito máximo en pesos (solo `percent`).
	 * @param int    $max_discount Tope de descuento por cupón, en pesos.
	 * @param int    $budget Presupuesto de compromiso por periodo, en pesos.
	 * @param int    $period_days Una vez por persona cada tantos días (7 a 365).
	 * @param int    $valid_days Vigencia del cupón desde que se emite (1 a 30).
	 * @param int    $min_gap_hours Horas mínimas entre el primer mensaje y el cupón (1 a 168).
	 * @param int    $starts_at Primer instante UTC de la regla.
	 * @param int    $ends_at Primer instante UTC en que la regla ya no emite.
	 * @throws InvalidArgumentException Con el motivo `invalid_rule:<campo>`.
	 */
	public function __construct(
		public string $id,
		public bool $enabled,
		public string $kind,
		public int $value,
		public int $max_spend,
		public int $max_discount,
		public int $budget,
		public int $period_days,
		public int $valid_days,
		public int $min_gap_hours,
		public int $starts_at,
		public int $ends_at
	) {
		$bad = static fn( string $field ): InvalidArgumentException => new InvalidArgumentException( 'invalid_rule:' . $field );
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{6,32}$/D', $id ) ) {
			throw $bad( 'id' );
		}
		if ( ! in_array( $kind, array( Offer::PERCENT, Offer::FIXED ), true ) ) {
			throw $bad( 'kind' );
		}
		if ( $starts_at < 1 || $ends_at <= $starts_at ) {
			throw $bad( 'window' );
		}
		if ( $period_days < 7 || $period_days > self::MAX_PERIOD_DAYS ) {
			throw $bad( 'period_days' );
		}
		if ( $valid_days < 1 || $valid_days > self::MAX_VALID_DAYS ) {
			throw $bad( 'valid_days' );
		}
		if ( $min_gap_hours < 1 || $min_gap_hours > self::MAX_GAP_HOURS ) {
			throw $bad( 'min_gap_hours' );
		}
		if ( $max_discount < 1 ) {
			throw $bad( 'max_discount' );
		}
		try {
			$probe = $this->offer_for( 0 );
		} catch ( InvalidArgumentException $e ) {
			$field = 1 === preg_match( '/^invalid_offer:([a-z_]+)$/D', $e->getMessage(), $found ) ? $found[1] : 'offer';
			throw $bad( $field ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- el campo sale de una expresión regular cerrada.
		}
		if ( $probe->commitment() > $max_discount ) {
			throw $bad( 'max_discount' );
		}
	}

	/**
	 * Oferta del periodo al que pertenece `$now`, o nulo si la regla está apagada o fuera de su ventana.
	 *
	 * @param int $now Segundos UTC.
	 */
	public function offer_at( int $now ): ?Offer {
		if ( ! $this->enabled || $now < $this->starts_at || $now >= $this->ends_at ) {
			return null;
		}
		return $this->offer_for( $this->period( $now ) );
	}

	/**
	 * Número de periodo (0, 1, 2…) de un instante.
	 *
	 * @param int $now Segundos UTC.
	 */
	public function period( int $now ): int {
		return max( 0, intdiv( $now - $this->starts_at, $this->period_days * 86400 ) );
	}

	/**
	 * Primer instante que ya no cuenta como «el periodo» al mirar atrás: una nota de emisión a ese instante o anterior ya no
	 * impide emitir otro cupón.
	 *
	 * @param int $now Segundos UTC.
	 */
	public function cutoff( int $now ): int {
		return $now - $this->period_days * 86400;
	}

	/**
	 * Por qué un candidato todavía no merece el cupón, o nulo si lo merece. No decide permisos ni topes: eso es de quien emite.
	 *
	 * @param array<string,mixed> $context `step`, `first_sent_at` (UTC o nulo) y `recovered` (booleano estricto).
	 * @param int                 $now Segundos UTC.
	 * @return string|null `not_second`, `first_missing`, `too_soon`, `recovered` o `error`.
	 */
	public function why_not( array $context, int $now ): ?string {
		$step  = $context['step'] ?? null;
		$first = $context['first_sent_at'] ?? null;
		$done  = $context['recovered'] ?? null;
		if ( ! is_int( $step ) || ! is_bool( $done ) ) {
			return 'error';
		}
		if ( self::SECOND_MESSAGE !== $step ) {
			return 'not_second';
		}
		if ( ! is_int( $first ) || $first < 1 ) {
			return 'first_missing';
		}
		if ( $first > $now || $now - $first < $this->min_gap_hours * 3600 ) {
			return 'too_soon';
		}
		return $done ? 'recovered' : null;
	}

	/**
	 * Frase del beneficio con el formato de la tienda.
	 *
	 * @return string Por ejemplo «15 % de descuento en compras de hasta $200.000» o «$20.000 de descuento».
	 */
	public function benefit(): string {
		return Offer::PERCENT === $this->kind
			? $this->value . ' % de descuento en compras de hasta ' . self::pesos( $this->max_spend )
			: self::pesos( $this->value ) . ' de descuento';
	}

	/**
	 * Pesos con punto de miles.
	 *
	 * @param int $amount Pesos.
	 */
	private static function pesos( int $amount ): string {
		return '$' . number_format( $amount, 0, ',', '.' );
	}

	/**
	 * Oferta de un periodo. Abre al empezar el periodo y cierra con la regla, para que el cupón emitido al final de un periodo
	 * conserve su vigencia completa.
	 *
	 * @param int $period Número de periodo.
	 * @throws InvalidArgumentException Si la oferta no cumple las cotas de {@see Offer}.
	 */
	private function offer_for( int $period ): Offer {
		$start = $this->starts_at + $period * $this->period_days * 86400;
		return new Offer(
			$this->id . '-p' . $period,
			$this->kind,
			$this->value,
			$this->budget,
			$start,
			$this->ends_at,
			$this->valid_days,
			Offer::PERCENT === $this->kind ? $this->max_spend : 0
		);
	}
}

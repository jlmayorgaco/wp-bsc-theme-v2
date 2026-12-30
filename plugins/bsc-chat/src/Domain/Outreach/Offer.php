<?php
/**
 * Oferta de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use InvalidArgumentException;

/**
 * Lo que una campaña le da a cada persona, con vigencia y tope de presupuesto. Dominio puro: no conoce WooCommerce.
 *
 * Tipos:
 *  - `percent`: descuento de `value` por ciento sobre un carrito de hasta `max_spend` pesos.
 *  - `fixed`: descuento de `value` pesos.
 *  - `free_shipping`: envío gratis; `value` es el costo de envío máximo que la tienda asume (pesos).
 *  - `gift`: el producto `product_id` sin costo; `value` es el costo máximo del regalo (pesos).
 *  - `double_points`: puntos dobles (`value` = 2). No es un cupón: el tema no tiene hoy dónde aplicarlo, así que
 *    {@see \BSC\Chat\Application\Outreach\IssueOffer} lo rechaza como `unsupported` sin efectos.
 *
 * Los cuatro primeros se emiten como cupón de WooCommerce de un solo uso por persona. El presupuesto se mide en
 * compromiso en el peor caso ({@see self::commitment()}), no en lo gastado: un cupón emitido compromete su valor máximo
 * aunque nunca se use. Así, agotar el presupuesto garantiza que nunca se promete más de lo autorizado.
 *
 * Los topes numéricos de esta clase son una cota dura de seguridad, no la política comercial: el tope real de descuento,
 * la vigencia y quién aprueba son decisiones de negocio pendientes (ver la evidencia de MKT12).
 */
final readonly class Offer {
	public const PERCENT       = 'percent';
	public const FIXED         = 'fixed';
	public const FREE_SHIPPING = 'free_shipping';
	public const GIFT          = 'gift';
	public const DOUBLE_POINTS = 'double_points';

	public const KINDS = array( self::PERCENT, self::FIXED, self::FREE_SHIPPING, self::GIFT, self::DOUBLE_POINTS );

	/** Descuento porcentual máximo que el dominio acepta. */
	public const MAX_PERCENT = 30;
	/** Compromiso máximo por persona, en pesos. */
	public const MAX_COMMITMENT = 200000;
	/** Carrito máximo para un cupón porcentual, en pesos. */
	public const MAX_SPEND = 5000000;
	/** Presupuesto máximo de una oferta, en pesos. */
	public const MAX_BUDGET = 100000000;
	/** Vigencia máxima del cupón desde que se emite, en días. */
	public const MAX_VALID_DAYS = 60;

	/**
	 * Construye y valida una oferta.
	 *
	 * @param string $campaign Identificador de la campaña (letras, números y guiones, 8 a 64).
	 * @param string $kind Tipo, uno de {@see self::KINDS}.
	 * @param int    $value Porcentaje, pesos o multiplicador según el tipo.
	 * @param int    $budget Presupuesto total de compromiso, en pesos.
	 * @param int    $starts_at Primer instante UTC en que se puede emitir.
	 * @param int    $ends_at Primer instante UTC en que ya no se emite ni se canjea.
	 * @param int    $valid_days Días de vigencia del cupón desde que se emite.
	 * @param int    $max_spend Carrito máximo en pesos (solo `percent`).
	 * @param int    $product_id Producto regalado (solo `gift`).
	 * @throws InvalidArgumentException Con el motivo `invalid_offer:<campo>`.
	 */
	public function __construct(
		public string $campaign,
		public string $kind,
		public int $value,
		public int $budget,
		public int $starts_at,
		public int $ends_at,
		public int $valid_days,
		public int $max_spend = 0,
		public int $product_id = 0
	) {
		$bad = static fn( string $field ): InvalidArgumentException => new InvalidArgumentException( 'invalid_offer:' . $field );
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $campaign ) ) {
			throw $bad( 'campaign' );
		}
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw $bad( 'kind' );
		}
		if ( $starts_at < 1 || $ends_at <= $starts_at ) {
			throw $bad( 'window' );
		}
		if ( $valid_days < 1 || $valid_days > self::MAX_VALID_DAYS ) {
			throw $bad( 'valid_days' );
		}
		$needs_spend   = self::PERCENT === $kind;
		$needs_product = self::GIFT === $kind;
		if ( $needs_spend ? ( $max_spend < 1 || $max_spend > self::MAX_SPEND ) : 0 !== $max_spend ) {
			throw $bad( 'max_spend' );
		}
		if ( $needs_product ? $product_id < 1 : 0 !== $product_id ) {
			throw $bad( 'product_id' );
		}
		if ( self::DOUBLE_POINTS === $kind ? 2 !== $value : $value < 1 ) {
			throw $bad( 'value' );
		}
		if ( self::PERCENT === $kind && $value > self::MAX_PERCENT ) {
			throw $bad( 'value' );
		}
		$commitment = $this->commitment();
		if ( $commitment > self::MAX_COMMITMENT ) {
			throw $bad( 'value' );
		}
		if ( $budget < 1 || $budget > self::MAX_BUDGET || ( $this->is_coupon() && $budget < $commitment ) ) {
			throw $bad( 'budget' );
		}
	}

	/** Si la oferta se emite como cupón de WooCommerce. */
	public function is_coupon(): bool {
		return self::DOUBLE_POINTS !== $this->kind;
	}

	/**
	 * Lo máximo que puede costar una emisión, en pesos. Es lo que se descuenta del presupuesto.
	 *
	 * @return int Pesos; 0 si la oferta no es un cupón.
	 */
	public function commitment(): int {
		return match ( $this->kind ) {
			self::PERCENT => intdiv( $this->value * $this->max_spend + 99, 100 ),
			self::FIXED, self::FREE_SHIPPING, self::GIFT => $this->value,
			default => 0,
		};
	}

	/**
	 * Si se puede emitir en ese instante.
	 *
	 * @param int $now Segundos UTC.
	 */
	public function open_at( int $now ): bool {
		return $now >= $this->starts_at && $now < $this->ends_at;
	}

	/**
	 * Vencimiento de un cupón emitido en `$now`: la vigencia, pero nunca después del cierre de la campaña.
	 *
	 * @param int $now Segundos UTC de la emisión.
	 */
	public function expires_at( int $now ): int {
		return min( $now + $this->valid_days * 86400, $this->ends_at );
	}

	/** Tipo de descuento de WooCommerce. */
	public function discount_type(): string {
		return self::PERCENT === $this->kind || self::GIFT === $this->kind ? 'percent' : 'fixed_cart';
	}

	/** Monto de WooCommerce como texto: por ciento (el regalo es 100 %), pesos o 0 para envío gratis. */
	public function amount(): string {
		return match ( $this->kind ) {
			self::PERCENT => (string) $this->value,
			self::GIFT => '100',
			self::FIXED => (string) $this->value,
			default => '0',
		};
	}
}

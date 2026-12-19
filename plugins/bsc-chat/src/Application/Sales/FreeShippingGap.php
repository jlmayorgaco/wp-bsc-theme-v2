<?php
/**
 * Cuánto falta para el envío gratis, con el subtotal real del carrito y el umbral real de la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Ports\ReplyComposer;
use Closure;
use Throwable;

/**
 * Calcula, sin modelo, cuántos centavos faltan para que el envío sea gratis y, si procede, lo dice con una plantilla.
 *
 * Es una función pública para otros casos de uso (por ejemplo, el aviso del widget de CX03): `missing_cents()` devuelve
 * un entero positivo o `null`. `null` significa «no digas nada» y cubre todo lo dudoso: umbral cero o ilegible, cupón
 * de envío gratis, subtotal ya alcanzado, faltante menor de `MIN_GAP_CENTS`, carrito sin líneas que se envíen, datos
 * ilegibles o cualquier fallo de lectura. Ante la duda se calla; nunca se estima.
 *
 * Contrato del umbral: `threshold_cents` es `null` solo cuando no se pudo leer la opción. Una opción sin guardar no es
 * `null`: el cableado la lee con el mismo valor por defecto que el checkout (`get_option( 'bsc_free_shipping_threshold', 300000 )`
 * o `bsc_get_free_shipping_progress_payload()`), para que el chat y el checkout nunca discrepen.
 *
 * La regla es la del tema (`bsc_cart_qualifies_for_free_shipping`): el umbral es inclusivo, se compara con el subtotal
 * de las líneas que se envían, después de descuentos y sin impuestos, y un cupón de envío gratis también califica.
 * El tema no mira zonas de envío, así que el chat tampoco. Las lecturas llegan como funciones para no depender de
 * Infrastructure ni de WooCommerce (F03).
 *
 * Los totales de línea llegan en pesos, en su unidad original, y se suman así (igual que el tema) antes de redondear
 * una sola vez a centavos: redondear línea por línea acumula error. Los importes que salen son enteros en centavos (el
 * formato de CAT03: 1 peso = 100 centavos). El texto no lleva ningún monto escrito: la plantilla recibe `{{gap}}` ya
 * formateado con aritmética entera. El texto final sale siempre de esta plantilla, nunca dentro de un turno redactado.
 */
final class FreeShippingGap {
	public const GAP = 'gap';

	public const NONE = 'none';

	/** Faltante mínimo que se avisa: menos de un peso es ruido de redondeo, no una invitación a comprar. */
	public const MIN_GAP_CENTS = 100;

	/** Dígitos enteros máximos de un importe en pesos al convertirlo (evita desbordar centavos). */
	private const MAX_WHOLE_DIGITS = 13;

	/**
	 * Recibe las lecturas y el compositor.
	 *
	 * @param Closure       $rules Reglas de envío del servidor: `array{threshold_cents:?int, free_shipping_coupon:bool}`. `threshold_cents`
	 *                             es el umbral efectivo del checkout en centavos (`to_cents`), `null` solo si no se pudo leer la opción;
	 *                             `free_shipping_coupon`, si el carrito tiene un cupón de envío gratis. Otras claves se ignoran.
	 * @param Closure       $cart Líneas del carrito: `list<array{net:int|float|string, ships:bool}>`. `net` es el total de la línea en pesos, en su
	 *                            unidad original, después de descuentos y antes de impuestos (`line_total` de WooCommerce); `ships`, si el producto necesita envío.
	 * @param ReplyComposer $copy Textos aprobados.
	 * @phpstan-param Closure():array<string,mixed> $rules
	 * @phpstan-param Closure():array<mixed> $cart
	 */
	public function __construct( private readonly Closure $rules, private readonly Closure $cart, private readonly ReplyComposer $copy ) {}

	/**
	 * Centavos que faltan para el envío gratis, o `null` si no hay nada que decir.
	 */
	public function missing_cents(): ?int {
		$result = $this->evaluate();
		return self::GAP === $result['status'] ? $result['gap_cents'] : null;
	}

	/**
	 * Evaluación completa, con el motivo estable de cada silencio.
	 *
	 * Motivos: `gap`, `reached`, `negligible`, `coupon`, `no_threshold`, `free_for_all`, `no_shippable` y `unavailable`.
	 *
	 * @return array{status:string,reason:string,gap_cents:int,threshold_cents:?int,subtotal_cents:int}
	 */
	public function evaluate(): array {
		try {
			$rules = ( $this->rules )();
			$lines = ( $this->cart )();
		} catch ( Throwable ) {
			return $this->none( 'unavailable' );
		}
		$coupon   = $rules['free_shipping_coupon'] ?? null;
		$option   = $rules['threshold_cents'] ?? null;
		$subtotal = self::shippable_subtotal( $lines );
		if ( ! is_bool( $coupon ) || null === $subtotal || ( null !== $option && ( ! is_int( $option ) || $option < 0 ) ) ) {
			return $this->none( 'unavailable' );
		}
		if ( $coupon ) {
			return $this->none( 'coupon', null, $subtotal['cents'] );
		}
		if ( null === $option ) {
			return $this->none( 'no_threshold', null, $subtotal['cents'] );
		}
		$threshold = $option;
		if ( 0 === $threshold ) {
			return $this->none( 'free_for_all', 0, $subtotal['cents'] );
		}
		if ( ! $subtotal['ships'] ) {
			return $this->none( 'no_shippable', $threshold, $subtotal['cents'] );
		}
		if ( $subtotal['cents'] >= $threshold ) {
			return $this->none( 'reached', $threshold, $subtotal['cents'] );
		}
		if ( $threshold - $subtotal['cents'] < self::MIN_GAP_CENTS ) {
			return $this->none( 'negligible', $threshold, $subtotal['cents'] );
		}
		return array(
			'status'          => self::GAP,
			'reason'          => 'gap',
			'gap_cents'       => $threshold - $subtotal['cents'],
			'threshold_cents' => $threshold,
			'subtotal_cents'  => $subtotal['cents'],
		);
	}

	/**
	 * Mensaje de la plantilla `free-shipping-gap`, o texto vacío si no hay nada que decir.
	 *
	 * @return array{status:string,reason:string,gap_cents:int,text:string}
	 */
	public function reply(): array {
		$result = $this->evaluate();
		$text   = '';
		if ( self::GAP === $result['status'] ) {
			try {
				$text = $this->copy->render( 'free-shipping-gap', array( 'gap' => self::format( $result['gap_cents'] ) ) );
			} catch ( Throwable ) {
				// Un fallo de plantilla nunca se rellena con texto inventado.
				return array(
					'status'    => self::NONE,
					'reason'    => 'unavailable',
					'gap_cents' => 0,
					'text'      => '',
				);
			}
		}
		return array(
			'status'    => $result['status'],
			'reason'    => $result['reason'],
			'gap_cents' => self::GAP === $result['status'] ? $result['gap_cents'] : 0,
			'text'      => $text,
		);
	}

	/**
	 * Convierte pesos (entero, decimal o texto decimal) a centavos enteros, con medio centavo hacia arriba.
	 *
	 * No usa multiplicación de coma flotante sobre el valor: lo pasa a texto decimal y redondea por dígitos, para que
	 * `249999.995` sea 25000000 y no 24999999. Devuelve `null` para negativos, no finitos, notación científica,
	 * texto con espacios o comas y valores que no caben.
	 *
	 * @param mixed $pesos Importe en pesos.
	 */
	public static function to_cents( mixed $pesos ): ?int {
		if ( is_int( $pesos ) ) {
			return $pesos >= 0 && $pesos <= intdiv( PHP_INT_MAX, 100 ) ? $pesos * 100 : null;
		}
		if ( is_float( $pesos ) ) {
			if ( ! is_finite( $pesos ) || $pesos < 0 ) {
				return null;
			}
			$pesos = sprintf( '%.6F', $pesos );
		}
		if ( ! is_string( $pesos ) || 1 !== preg_match( '/^(\d{1,' . self::MAX_WHOLE_DIGITS . '})(?:\.(\d{1,9}))?$/D', $pesos, $part ) ) {
			return null;
		}
		$decimals = str_pad( $part[2] ?? '', 3, '0' );
		$cents    = (int) $part[1] * 100 + (int) substr( $decimals, 0, 2 );
		return $cents + ( (int) $decimals[2] >= 5 ? 1 : 0 );
	}

	/**
	 * Escribe centavos como pesos colombianos con aritmética entera: `$55.000` o `$1.250,50`.
	 *
	 * @param int $cents Centavos.
	 */
	public static function format( int $cents ): string {
		$cents = max( 0, $cents );
		$whole = (string) preg_replace( '/\B(?=(\d{3})+(?!\d))/', '.', (string) intdiv( $cents, 100 ) );
		$rest  = $cents % 100;
		return '$' . $whole . ( 0 !== $rest ? ',' . str_pad( (string) $rest, 2, '0', STR_PAD_LEFT ) : '' );
	}

	/**
	 * Suma en pesos las líneas que se envían y redondea una sola vez; `null` si alguna es inválida o no cabe.
	 *
	 * @param mixed $lines Líneas del carrito.
	 * @return array{cents:int,ships:bool}|null
	 */
	private static function shippable_subtotal( mixed $lines ): ?array {
		if ( ! is_array( $lines ) || ! array_is_list( $lines ) ) {
			return null;
		}
		$total = 0.0;
		$ships = false;
		foreach ( $lines as $line ) {
			$net = is_array( $line ) ? ( $line['net'] ?? null ) : null;
			$one = is_array( $line ) ? ( $line['ships'] ?? null ) : null;
			// La misma validación del importe que `to_cents`: un valor que no convierte no se suma.
			if ( ! is_bool( $one ) || null === self::to_cents( $net ) ) {
				return null;
			}
			if ( $one ) {
				$total += (float) $net;
				$ships  = true;
			}
		}
		$cents = self::to_cents( $total );
		return null === $cents ? null : array(
			'cents' => $cents,
			'ships' => $ships,
		);
	}

	/**
	 * Resultado sin nada que decir.
	 *
	 * @param string   $reason Motivo estable.
	 * @param int|null $threshold Umbral conocido.
	 * @param int      $subtotal Subtotal elegible.
	 * @return array{status:string,reason:string,gap_cents:int,threshold_cents:?int,subtotal_cents:int}
	 */
	private function none( string $reason, ?int $threshold = null, int $subtotal = 0 ): array {
		return array(
			'status'          => self::NONE,
			'reason'          => $reason,
			'gap_cents'       => 0,
			'threshold_cents' => $threshold,
			'subtotal_cents'  => $subtotal,
		);
	}
}

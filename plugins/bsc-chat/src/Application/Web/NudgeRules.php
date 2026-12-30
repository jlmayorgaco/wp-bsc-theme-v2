<?php
/**
 * Reglas de las invitaciones proactivas del widget web.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Decide si el widget puede ofrecer ayuda sin que la visitante la pida, y con qué texto.
 *
 * Solo hay invitación ante una señal real: poco para el envío gratis, la vuelta a un carrito detenido o un rato
 * mirando una ficha de producto. Sin señal, con el canal apagado, en el pago o en la cuenta, no hay invitación. La
 * frecuencia (una por sesión), el enfriamiento, el teclado y el movimiento reducido son del navegador
 * (`widget-nudge.js`); aquí se decide únicamente lo que depende de la tienda.
 *
 * Los hechos los arma el servidor, nunca el navegador: el umbral y el subtotal vienen de las reglas de envío de la
 * tienda (`bsc_free_shipping_threshold` y el subtotal con descuentos de las líneas que se envían) ya en centavos. El
 * navegador solo declara qué señal observó. Esta clase no lee opciones, cookies ni WooCommerce: recibe los hechos y
 * devuelve una forma cerrada, así que se prueba sin tienda. El monto del texto sale de esos hechos y nada más; si
 * falta una cifra no hay invitación de envío gratis, no un texto aproximado.
 *
 * Sin estado: no recuerda a nadie ni guarda qué se mostró. Dos llamadas con los mismos hechos dan lo mismo.
 */
final class NudgeRules {
	/** Invitaciones posibles. */
	public const KINDS = array( 'free_shipping', 'cart_idle', 'product_dwell' );
	/** Señales que el navegador puede declarar. `settled`: pasó la espera de entrada y no hay otra observación. */
	public const SIGNALS = array( 'none', 'settled', 'dwell', 'cart_return' );
	/** Páginas donde nunca se invita. */
	public const BLOCKED_PAGES = array( 'checkout', 'account' );
	/** Páginas donde se puede invitar. */
	public const PAGES = array( 'product', 'category', 'cart', 'home', 'other' );
	/** Plantilla de textos del catálogo. */
	public const TEMPLATE = 'nudge-free-shipping';

	private const MAX_CENTS = 1000000000000;
	private const MAX_UNITS = 1000000;
	private const MAX_TEXT  = 220;
	private const MAX_LABEL = 40;
	private const FIELDS    = array( 'enabled', 'page', 'signal', 'units', 'threshold_cents', 'subtotal_cents', 'free_shipping_coupon' );

	/**
	 * Conecta el catálogo de textos.
	 *
	 * @param Closure $render      `fn(string $template, array $variables): string` compone la plantilla aprobada del servidor.
	 * @param int     $near_percent Porcentaje del umbral que cuenta como «falta poco» (1 a 100, inclusive).
	 * @phpstan-param Closure(string,array<string,string>):string $render
	 * @throws InvalidArgumentException Con `invalid_near` si el porcentaje no está entre 1 y 100.
	 */
	public function __construct( private readonly Closure $render, private readonly int $near_percent = 25 ) {
		if ( $near_percent < 1 || $near_percent > 100 ) {
			throw new InvalidArgumentException( 'invalid_near' );
		}
	}

	/**
	 * Decide la invitación para unos hechos.
	 *
	 * Hechos (todos obligatorios, ninguno convertido):
	 * - `enabled` (bool): canal web encendido.
	 * - `page` (string): `product`, `category`, `cart`, `home`, `other`, `checkout` o `account`.
	 * - `signal` (string): `none`, `settled`, `dwell` o `cart_return`.
	 * - `units` (int): unidades en el carrito de la tienda.
	 * - `threshold_cents` (?int): umbral de envío gratis en centavos, o null si la tienda no lo da.
	 * - `subtotal_cents` (?int): subtotal con descuentos de las líneas que se envían, en centavos, o null.
	 * - `free_shipping_coupon` (bool): hay un cupón de envío gratis.
	 *
	 * @param array<string,mixed> $facts Hechos del servidor.
	 * @return array{show:bool,reason:string,kind:?string,text:?string,action:?string,dismiss:?string}
	 */
	public function decide( array $facts ): array {
		if ( ! self::valid( $facts ) ) {
			return self::none( 'invalid_facts' );
		}
		if ( true !== $facts['enabled'] ) {
			return self::none( 'channel_off' );
		}
		if ( in_array( $facts['page'], self::BLOCKED_PAGES, true ) ) {
			return self::none( 'page_excluded' );
		}
		$signal = (string) $facts['signal'];
		if ( 'none' === $signal ) {
			return self::none( 'no_signal' );
		}
		if ( ( 'dwell' === $signal && 'product' !== $facts['page'] ) || ( 'cart_return' === $signal && 'cart' !== $facts['page'] ) ) {
			return self::none( 'signal_page' );
		}
		$gap = $this->gap( $facts );
		if ( is_int( $gap ) ) {
			return $this->offer( 'free_shipping', self::format( $gap ) );
		}
		if ( 'dwell' === $signal ) {
			return $this->offer( 'product_dwell', '' );
		}
		if ( 'cart_return' === $signal && $facts['units'] > 0 ) {
			return $this->offer( 'cart_idle', '' );
		}
		return self::none( 'cart_return' === $signal ? 'empty_cart' : $gap );
	}

	/**
	 * Lo que falta para el envío gratis, en centavos, o el motivo por el que no aplica.
	 *
	 * @param array<string,mixed> $facts Hechos válidos.
	 * @return int|string Centavos que faltan, o `qualified`, `amount_missing`, `empty_cart`, `not_near`.
	 */
	private function gap( array $facts ): int|string {
		if ( true === $facts['free_shipping_coupon'] ) {
			return 'qualified';
		}
		$threshold = $facts['threshold_cents'];
		$subtotal  = $facts['subtotal_cents'];
		if ( ! is_int( $threshold ) || ! is_int( $subtotal ) ) {
			return 'amount_missing';
		}
		if ( $threshold <= 0 || $subtotal >= $threshold ) {
			return 'qualified';
		}
		if ( $facts['units'] < 1 ) {
			return 'empty_cart';
		}
		$remaining = $threshold - $subtotal;
		return $remaining * 100 <= $threshold * $this->near_percent ? $remaining : 'not_near';
	}

	/**
	 * Compone la invitación con los textos del catálogo.
	 *
	 * @param string $kind   Invitación.
	 * @param string $amount Monto formateado (solo `free_shipping`); vacío en las demás.
	 * @return array{show:bool,reason:string,kind:?string,text:?string,action:?string,dismiss:?string}
	 */
	private function offer( string $kind, string $amount ): array {
		try {
			$composed = ( $this->render )( self::TEMPLATE, array( 'amount' => $amount ) );
		} catch ( Throwable $error ) {
			return self::none( 'copy_unavailable' );
		}
		$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $composed, -1, PREG_SPLIT_DELIM_CAPTURE );
		$found = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$found[ $parts[ $i ] ] = $parts[ $i + 1 ];
		}
		$text    = self::line( $found[ $kind ] ?? null, self::MAX_TEXT );
		$action  = self::line( $found['action'] ?? null, self::MAX_LABEL );
		$dismiss = self::line( $found['dismiss'] ?? null, self::MAX_LABEL );
		if ( null === $text || null === $action || null === $dismiss || ( '' !== $amount && ! str_contains( $text, $amount ) ) ) {
			return self::none( 'copy_unavailable' );
		}
		return array(
			'show'    => true,
			'reason'  => 'shown',
			'kind'    => $kind,
			'text'    => $text,
			'action'  => $action,
			'dismiss' => $dismiss,
		);
	}

	/**
	 * Texto de una línea (sin depender de mbstring: el largo se cuenta con PCRE), sin marcado ni marcadores sin resolver ni caracteres de control, o null.
	 *
	 * @param mixed $value Texto de una sección.
	 * @param int   $max   Largo máximo en caracteres.
	 */
	private static function line( mixed $value, int $max ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $clean || 1 !== preg_match( '//u', $clean ) || count( (array) preg_split( '//u', $clean, -1, PREG_SPLIT_NO_EMPTY ) ) > $max
			|| 1 === preg_match( '/[<>\p{C}\x{2028}\x{2029}]/u', $clean ) || str_contains( $clean, '{{' ) || str_contains( $clean, '}}' ) ) {
			return null;
		}
		return $clean;
	}

	/**
	 * Comprueba la forma y los tipos de los hechos, sin convertir nada.
	 *
	 * @param array<string,mixed> $facts Hechos.
	 */
	private static function valid( array $facts ): bool {
		$keys = array_keys( $facts );
		sort( $keys );
		$want = self::FIELDS;
		sort( $want );
		if ( $keys !== $want || ! is_bool( $facts['enabled'] ) || ! is_bool( $facts['free_shipping_coupon'] ) ) {
			return false;
		}
		if ( ! is_string( $facts['page'] ) || ! in_array( $facts['page'], array_merge( self::PAGES, self::BLOCKED_PAGES ), true )
			|| ! is_string( $facts['signal'] ) || ! in_array( $facts['signal'], self::SIGNALS, true ) ) {
			return false;
		}
		if ( ! is_int( $facts['units'] ) || $facts['units'] < 0 || $facts['units'] > self::MAX_UNITS ) {
			return false;
		}
		foreach ( array( 'threshold_cents', 'subtotal_cents' ) as $field ) {
			$amount = $facts[ $field ];
			if ( null !== $amount && ( ! is_int( $amount ) || $amount < 0 || $amount > self::MAX_CENTS ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Monto en pesos con el mismo formato de CAT03: miles con punto y fracción con coma.
	 *
	 * @param int $cents Centavos.
	 */
	private static function format( int $cents ): string {
		$text     = '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
		$fraction = $cents % 100;
		return 0 === $fraction ? $text : $text . ',' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Resultado sin invitación.
	 *
	 * @param string $reason Motivo.
	 * @return array{show:bool,reason:string,kind:?string,text:?string,action:?string,dismiss:?string}
	 */
	private static function none( string $reason ): array {
		return array(
			'show'    => false,
			'reason'  => $reason,
			'kind'    => null,
			'text'    => null,
			'action'  => null,
			'dismiss' => null,
		);
	}
}

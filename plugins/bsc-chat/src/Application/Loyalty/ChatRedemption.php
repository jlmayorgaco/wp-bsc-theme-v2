<?php
/**
 * VT11: canje de Bubble Points pedido desde la conversación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Sales\FreeShippingGap;
use Closure;
use Throwable;

/**
 * Propone y confirma el canje de un tramo de Bubble Points para la clienta verificada del hilo.
 *
 * Nada de lo que escribe la clienta o el modelo fija saldo, valor ni identidad: la clienta llega de `$customer`
 * (`LinkThreads::recognise`), el saldo de `$balance` y el valor de `$tiers` (`config/coupons.php`). Solo se canjea un
 * tramo existente; el chat no calcula equivalencias ni suma canjes. La propuesta lleva un identificador de solicitud
 * creado en el servidor: aceptar dos veces, reintentar o repetir el mensaje reutiliza ese identificador y el sistema
 * de puntos devuelve el mismo cupón sin un segundo débito. Si el saldo cambió desde la propuesta, no se canjea.
 *
 * Sin la bandera (`$enabled`) no se lee ningún dato de puntos. Sin WordPress ni Infrastructure (F03).
 */
final readonly class ChatRedemption {
	/** Segundos que vale una propuesta antes de pedir otra. */
	public const TTL = 900;

	public const VERIFY = 'Para usar tus Bubble Points necesito confirmar que eres la titular de la cuenta. Escribe tu correo de la tienda y te envío un enlace de verificación, o pide una asesora.';
	public const OFF    = 'Por ahora el canje de Bubble Points no está disponible en el chat. Puedes canjearlos en Mis Bubble Points de tu cuenta, o pedir una asesora.';
	public const FAILED = 'No pude completar el canje y no se descontaron puntos. Una asesora lo revisa contigo.';
	public const ONE    = 'Este pedido ya tiene un canje de Bubble Points. Los canjes no se acumulan en un mismo pedido.';

	/**
	 * Recibe las lecturas y la escritura del sistema de puntos como funciones.
	 *
	 * @param Closure $enabled `fn(): bool` bandera del canje en el chat. Falso por omisión.
	 * @param Closure $customer `fn(): ?int` clienta verificada del hilo. Cualquier otra cosa equivale a no verificada.
	 * @param Closure $balance `fn( int $customer ): int` saldo en el servidor.
	 * @param Closure $tiers `fn(): list<array{points:int,price:int}>` tramos de canje.
	 * @param Closure $redeem `fn( int $customer, int $points, string $request_id, int $expected ): array` canje idempotente:
	 *                        `{ok:true, code, cents, points, balance, replay}` o `{ok:false, error}`.
	 * @param Closure $request_id `fn(): string` identificador UUID nuevo.
	 */
	public function __construct(
		private Closure $enabled,
		private Closure $customer,
		private Closure $balance,
		private Closure $tiers,
		private Closure $redeem,
		private Closure $request_id
	) {}

	/**
	 * Puntos pedidos en «usar 1.000 puntos» o «canjear 1000 bubble points»; `null` si el texto no es un pedido de canje.
	 *
	 * @param string $text Texto de la clienta.
	 */
	public static function intent( string $text ): ?int {
		$plain = trim( mb_strtolower( $text ), " \t.,!¡" );
		if ( 1 !== preg_match( '/^(?:quiero )?(?:usar|usa|canjear|canjea|redimir)(?: mis)? (\d{1,3}(?:\.\d{3})+|\d{1,7}) (?:bubble )?puntos$/uD', $plain, $match ) ) {
			return null;
		}
		$points = (int) str_replace( '.', '', $match[1] );
		return $points > 0 ? $points : null;
	}

	/**
	 * Aceptación explícita de la propuesta.
	 *
	 * @param string $text Texto de la clienta.
	 */
	public static function accepted( string $text ): bool {
		return in_array( trim( mb_strtolower( $text ), " \t.,!¡" ), array( 'acepto canje', 'acepto el canje', 'si, acepto el canje', 'sí, acepto el canje' ), true );
	}

	/**
	 * Propuesta con saldo anterior, descuento y saldo previsto. No escribe nada.
	 *
	 * @param int $points Puntos pedidos.
	 * @param int $now Instante Unix.
	 * @return array{status:string,text:string,offer?:array<string,int|string>}
	 */
	public function propose( int $points, int $now ): array {
		if ( ! $this->on() ) {
			return self::reply( 'off', self::OFF );
		}
		$customer = $this->who();
		if ( null === $customer ) {
			return self::reply( 'verify', self::VERIFY );
		}
		try {
			$balance = ( $this->balance )( $customer );
			$tiers   = PointsValue::tiers( ( $this->tiers )() );
		} catch ( Throwable ) {
			return self::reply( 'failed', self::FAILED );
		}
		if ( ! is_int( $balance ) || array() === $tiers ) {
			return self::reply( 'failed', self::FAILED );
		}
		$balance = max( 0, $balance );
		$tier    = null;
		foreach ( $tiers as $candidate ) {
			if ( $candidate['points'] === $points ) {
				$tier = $candidate;
			}
		}
		if ( null === $tier ) {
			// El chat no inventa equivalencias: solo ofrece un tramo del programa.
			$best = PointsValue::best_tier( $balance, $tiers );
			return self::reply(
				'tiers',
				null === $best
					? sprintf( 'Los canjes son por tramos y el primero es de %s puntos por un cupón de %s. Tu saldo es de %s puntos.', PointsValue::format_points( $tiers[0]['points'] ), FreeShippingGap::format( $tiers[0]['cents'] ), PointsValue::format_points( $balance ) )
					: sprintf( 'Los canjes son por tramos. Con tu saldo de %s puntos puedes usar %s puntos por un cupón de %s. Escribe «usar %s puntos» si lo quieres.', PointsValue::format_points( $balance ), PointsValue::format_points( $best['points'] ), FreeShippingGap::format( $best['cents'] ), PointsValue::format_points( $best['points'] ) )
			);
		}
		if ( $balance < $tier['points'] ) {
			return self::reply( 'short', sprintf( 'Tu saldo es de %s puntos y ese canje necesita %s. Te faltan %s.', PointsValue::format_points( $balance ), PointsValue::format_points( $tier['points'] ), PointsValue::format_points( $tier['points'] - $balance ) ) );
		}
		try {
			$request = ( $this->request_id )();
		} catch ( Throwable ) {
			return self::reply( 'failed', self::FAILED );
		}
		if ( ! is_string( $request ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $request ) ) {
			return self::reply( 'failed', self::FAILED );
		}
		$after = $balance - $tier['points'];
		return array(
			'status' => 'review',
			'text'   => sprintf(
				"Saldo actual · %s Bubble Points\nCanje · %s puntos por un descuento de %s en este pedido\nSaldo previsto · %s Bubble Points\nLos puntos se descuentan al aceptar y el cupón vale una sola vez. Escribe «acepto canje» para confirmar.",
				PointsValue::format_points( $balance ),
				PointsValue::format_points( $tier['points'] ),
				FreeShippingGap::format( $tier['cents'] ),
				PointsValue::format_points( $after )
			),
			'offer'  => array(
				'c'      => $customer,
				'p'      => $tier['points'],
				'cents'  => $tier['cents'],
				'before' => $balance,
				'after'  => $after,
				'rid'    => $request,
				'at'     => $now,
			),
		);
	}

	/**
	 * Canjea la propuesta aceptada. Repetir con la misma propuesta devuelve el mismo cupón.
	 *
	 * @param array<string,mixed> $offer Propuesta guardada en el marcador del hilo.
	 * @param int                 $now Instante Unix.
	 * @return array{status:string,text:string,code?:string,cents?:int,balance?:int,replay?:bool}
	 */
	public function accept( array $offer, int $now ): array {
		if ( ! $this->on() ) {
			return self::reply( 'off', self::OFF );
		}
		$customer = $this->who();
		foreach ( array( 'c', 'p', 'cents', 'before', 'after', 'at' ) as $key ) {
			if ( ! is_int( $offer[ $key ] ?? null ) ) {
				return self::reply( 'failed', self::FAILED );
			}
		}
		// Otra cuenta, una sesión sin verificar o un marcador ajeno no canjean nada.
		if ( null === $customer || $customer !== $offer['c'] ) {
			return self::reply( 'verify', self::VERIFY );
		}
		if ( $now < $offer['at'] || $now - $offer['at'] > self::TTL ) {
			return self::reply( 'expired', 'Esa propuesta de canje venció. Escribe de nuevo «usar ' . PointsValue::format_points( $offer['p'] ) . ' puntos» para ver tu saldo actualizado.' );
		}
		try {
			$result = ( $this->redeem )( $customer, $offer['p'], (string) ( $offer['rid'] ?? '' ), $offer['before'] );
		} catch ( Throwable ) {
			return self::reply( 'failed', self::FAILED );
		}
		if ( ! is_array( $result ) ) {
			return self::reply( 'failed', self::FAILED );
		}
		if ( true !== ( $result['ok'] ?? null ) ) {
			return match ( $result['error'] ?? '' ) {
				'balance_changed' => self::reply( 'changed', 'Tu saldo cambió desde la propuesta y no se descontó nada. Escribe de nuevo «usar ' . PointsValue::format_points( $offer['p'] ) . ' puntos» para ver el saldo actualizado.' ),
				'insufficient_points' => self::reply( 'short', 'Tu saldo ya no alcanza para ese canje y no se descontó nada.' ),
				default => self::reply( 'failed', self::FAILED ),
			};
		}
		$code = $result['code'] ?? null;
		if ( ! is_string( $code ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{4,40}$/D', $code ) || ( $result['points'] ?? null ) !== $offer['p']
			|| ( $result['cents'] ?? null ) !== $offer['cents'] || ! is_int( $result['balance'] ?? null ) ) {
			return self::reply( 'failed', self::FAILED );
		}
		return array(
			'status'  => 'redeemed',
			'text'    => sprintf( 'Listo: canjeaste %s puntos. El descuento de %s queda en este pedido y tu saldo es de %s Bubble Points.', PointsValue::format_points( $offer['p'] ), FreeShippingGap::format( $offer['cents'] ), PointsValue::format_points( max( 0, $result['balance'] ) ) ),
			'code'    => $code,
			'cents'   => $offer['cents'],
			'balance' => $result['balance'],
			'replay'  => true === ( $result['replay'] ?? false ),
		);
	}

	/** Bandera del canje; ante un fallo, apagada. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Clienta verificada del hilo, o `null`. */
	private function who(): ?int {
		try {
			$customer = ( $this->customer )();
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $customer ) && $customer >= 1 ? $customer : null;
	}

	/**
	 * Respuesta sin canje.
	 *
	 * @param string $status Estado.
	 * @param string $text Texto para la clienta.
	 * @return array{status:string,text:string}
	 */
	private static function reply( string $status, string $text ): array {
		return array(
			'status' => $status,
			'text'   => $text,
		);
	}
}

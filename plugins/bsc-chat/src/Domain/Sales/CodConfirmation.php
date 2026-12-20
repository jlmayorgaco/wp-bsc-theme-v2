<?php
/**
 * Reglas de la confirmación de un pedido contraentrega.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

/**
 * Estados, plazos y lectura de la respuesta de la confirmación de contraentrega. Sin dependencias de infraestructura.
 *
 * Reglas:
 * - Un pedido contraentrega pasa por `asked` (se pidió confirmación), y termina en `confirmed` (listo para despacho) o en `review`
 *   (lo revisa una persona). Nunca existe un estado de cancelación: nada de esto cancela un pedido.
 * - `review` solo sale hacia `confirmed` por una asesora. Una respuesta tardía de la clienta no reabre ni confirma un pedido que ya
 *   está en revisión: la revisa una persona.
 * - Solo se lee una respuesta clara. Todo lo demás es null y nunca se toma por una confirmación.
 */
final class CodConfirmation {
	/** Se pidió confirmación y se espera la respuesta. */
	public const ASKED = 'asked';
	/** La clienta, o una asesora en su nombre, confirmó: el pedido queda listo para despacho. */
	public const CONFIRMED = 'confirmed';
	/** Una persona debe revisar el pedido antes de despacharlo. */
	public const REVIEW = 'review';

	/** Motivos de la revisión. */
	public const NO_REPLY    = 'no_reply';
	public const DECLINED    = 'declined';
	public const UNREACHABLE = 'unreachable';
	public const DISPATCHED  = 'dispatched';
	/** Confirmación tardía de la clienta sobre un pedido que ya está en revisión: sigue en revisión. */
	public const LATE = 'late_confirm';

	/** Origen de la decisión. */
	public const ORIGIN_CUSTOMER = 'customer_chat';
	public const ORIGIN_ADVISOR  = 'advisor';
	public const ORIGIN_SYSTEM   = 'system';

	/** Respuestas cerradas de la clienta. */
	public const REPLY_CONFIRM = 'confirm';
	public const REPLY_CHANGE  = 'change';

	/** Finalidad de contacto: mensaje de servicio sobre el envío, nunca comercial. */
	public const PURPOSE = 'shipping';

	/** Ids de método de pago de WooCommerce que se tratan como contraentrega. */
	public const METHODS = array( 'cod' );

	/** Plazo mínimo y máximo aceptado de la configuración, en horas. */
	public const MIN_HOURS = 1;
	public const MAX_HOURS = 168;

	/**
	 * Indica si un método de pago de WooCommerce es contraentrega. Comparación exacta, sin recortes ni mayúsculas.
	 *
	 * @param mixed $method Identificador del método de pago del pedido.
	 */
	public static function is_cod( mixed $method ): bool {
		return is_string( $method ) && in_array( $method, self::METHODS, true );
	}

	/**
	 * Plazo en segundos a partir de las horas configuradas, o null si no es un entero entre `MIN_HOURS` y `MAX_HOURS`.
	 *
	 * @param mixed $hours Horas de la configuración.
	 */
	public static function window( mixed $hours ): ?int {
		if ( ! is_int( $hours ) || $hours < self::MIN_HOURS || $hours > self::MAX_HOURS ) {
			return null;
		}
		return $hours * 3600;
	}

	/**
	 * Momento (Unix) desde el que la falta de respuesta pasa a revisión.
	 *
	 * @param int $asked_at Momento en que se pidió la confirmación.
	 * @param int $window Plazo en segundos (`window()`).
	 */
	public static function reply_by( int $asked_at, int $window ): int {
		return $asked_at + $window;
	}

	/**
	 * Momento (Unix) desde el que un pedido al que no se pudo escribir pasa a revisión.
	 *
	 * @param int $created_at Momento en que se hizo el pedido.
	 * @param int $window Plazo en segundos (`window()`).
	 */
	public static function ask_by( int $created_at, int $window ): int {
		return $created_at + $window;
	}

	/**
	 * Si el estado puede pasar de uno a otro. `null` es «sin fila».
	 *
	 * @param string|null $from Estado actual.
	 * @param string      $to Estado pedido.
	 * @param string      $origin Origen de la decisión.
	 */
	public static function can_move( ?string $from, string $to, string $origin ): bool {
		return match ( true ) {
			null === $from => in_array( $to, array( self::ASKED, self::REVIEW ), true )
				|| ( self::CONFIRMED === $to && self::ORIGIN_ADVISOR === $origin ),
			self::ASKED === $from => in_array( $to, array( self::CONFIRMED, self::REVIEW ), true ),
			self::CONFIRMED === $from => self::REVIEW === $to,
			self::REVIEW === $from => self::REVIEW === $to || ( self::CONFIRMED === $to && self::ORIGIN_ADVISOR === $origin ),
			default => false,
		};
	}

	/**
	 * Si el motivo de revisión es uno de los cerrados.
	 *
	 * @param mixed $reason Motivo.
	 */
	public static function valid_reason( mixed $reason ): bool {
		return is_string( $reason ) && in_array( $reason, array( self::NO_REPLY, self::DECLINED, self::UNREACHABLE, self::DISPATCHED, self::LATE ), true );
	}

	/**
	 * Interpreta lo que la clienta escribió sin pulsar un botón. Solo «1», «2» y expresiones claras. Pedir cancelar o no querer el
	 * pedido es `change`: pasa a una persona y nunca cancela nada.
	 *
	 * @param string $text Texto recibido.
	 * @return string|null `confirm`, `change` o null si no se entiende.
	 */
	public static function interpret( string $text ): ?string {
		$t = mb_strtolower( trim( $text ), 'UTF-8' );
		$t = strtr(
			$t,
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
		$t = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N} ]+/u', ' ', $t ) ) );
		if ( '' === $t || mb_strlen( $t, 'UTF-8' ) > 60 ) {
			return null;
		}
		if ( 1 === preg_match( '/^(1|si|ok|vale|confirmo|confirmado|si confirmo|lo confirmo|si lo confirmo|si lo quiero|si quiero mi pedido|confirmo mi pedido)$/D', $t ) ) {
			return self::REPLY_CONFIRM;
		}
		if ( 1 === preg_match( '/^(2|no|no confirmo|no lo quiero|ya no lo quiero|cancelar|cancela|cancelalo|quiero cancelar|necesito cambios|quiero un cambio|quiero cambiar algo|cambiar mi pedido)$/D', $t ) ) {
			return self::REPLY_CHANGE;
		}
		return null;
	}
}

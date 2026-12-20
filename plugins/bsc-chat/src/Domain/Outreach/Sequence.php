<?php
/**
 * Reglas de una secuencia de dos mensajes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use InvalidArgumentException;

/**
 * Un mensaje, una espera y, como máximo, un segundo intento: nunca más de dos. Función pura: no lee ni escribe nada.
 *
 * Hechos de la persona (contrato de entrada): `purchased_at` (último pago confirmado, UTC, o null), `replied_at` (último mensaje
 * de la persona, UTC, o null), `opted_out` (baja vigente) y `open_issue` (reclamo abierto). La secuencia se detiene si hay baja
 * o reclamo ahora, o si hubo compra o respuesta DESPUÉS del punto de referencia (el inicio de la secuencia para el primer
 * mensaje; el envío del primero para el segundo). Un hecho anterior al punto de referencia no cuenta: quien compró ayer puede
 * recibir un mensaje de «gracias por tu compra» hoy.
 */
final class Sequence {
	/** Máximo de mensajes por secuencia. */
	public const MAX_MESSAGES = 2;
	/** Espera mínima entre el primero y el segundo: 24 horas. */
	public const MIN_WAIT = 86400;
	/** Espera máxima: 14 días. */
	public const MAX_WAIT = 1209600;
	/** Espera por omisión: 3 días. */
	public const DEFAULT_WAIT = 259200;
	/** Motivos de parada. */
	public const REASONS = array( 'opted_out', 'open_issue', 'purchased', 'replied' );

	/**
	 * Configura la espera.
	 *
	 * @param int $wait Segundos entre el primero y el segundo mensaje.
	 * @throws InvalidArgumentException Si la espera está fuera de rango.
	 */
	public function __construct( private readonly int $wait = self::DEFAULT_WAIT ) {
		if ( $wait < self::MIN_WAIT || $wait > self::MAX_WAIT ) {
			throw new InvalidArgumentException( 'invalid_wait' );
		}
	}

	/**
	 * Instante (UTC) a partir del cual puede salir el segundo mensaje.
	 *
	 * @param int $first_sent_at Instante en que salió el primero.
	 */
	public function second_due( int $first_sent_at ): int {
		return $first_sent_at + $this->wait;
	}

	/**
	 * Indica si todavía cabe un mensaje más.
	 *
	 * @param int $sent Mensajes ya enviados (o ambiguos, que cuentan como enviados).
	 */
	public static function may_send( int $sent ): bool {
		return $sent >= 0 && $sent < self::MAX_MESSAGES;
	}

	/**
	 * Comprueba que los hechos cumplen el contrato.
	 *
	 * @param array<mixed> $facts Hechos.
	 */
	public static function valid( array $facts ): bool {
		foreach ( array( 'purchased_at', 'replied_at' ) as $key ) {
			if ( ! array_key_exists( $key, $facts ) || ( null !== $facts[ $key ] && ( ! is_int( $facts[ $key ] ) || $facts[ $key ] < 1 ) ) ) {
				return false;
			}
		}
		return is_bool( $facts['opted_out'] ?? null ) && is_bool( $facts['open_issue'] ?? null );
	}

	/**
	 * Motivo por el que la secuencia debe detenerse, o null si puede seguir.
	 *
	 * @param array<mixed> $facts Hechos válidos (ver {@see self::valid()}).
	 * @param int          $since Punto de referencia (UTC).
	 * @return string|null Uno de {@see self::REASONS}.
	 */
	public static function stop_reason( array $facts, int $since ): ?string {
		return match ( true ) {
			true === $facts['opted_out'] => 'opted_out',
			true === $facts['open_issue'] => 'open_issue',
			null !== $facts['purchased_at'] && $facts['purchased_at'] > $since => 'purchased',
			null !== $facts['replied_at'] && $facts['replied_at'] > $since => 'replied',
			default => null,
		};
	}
}

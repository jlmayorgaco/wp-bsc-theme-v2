<?php
/**
 * Vínculo entre dos hilos de una misma persona.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Enlace entre dos hilos. Solo guarda referencias: ni teléfono, ni correo, ni nombre, ni mensajes.
 *
 * El vínculo no fusiona nada: cada hilo conserva su identidad, su historial y su estado. Por eso no hay un campo para
 * dato personal y la única prueba admitida es una de las dos que comprueba el sistema: el código de un solo uso
 * canjeado desde WhatsApp, o la cuenta verificada. Un dato escrito en el chat no es una prueba.
 *
 * Los extremos se guardan en orden canónico (por identificador de hilo) para que el par `(a, b)` y el par `(b, a)`
 * sean el mismo vínculo y una clave única decida las repeticiones.
 */
final readonly class ThreadLink {
	/** Prueba: código de un solo uso canjeado desde el número de WhatsApp. */
	public const PROOF_CODE = 'code';

	/** Prueba: sesión iniciada con nonce frente a la identidad verificada de la cuenta. */
	public const PROOF_ACCOUNT = 'account';

	/**
	 * Valida el vínculo. Usar `between()`, que ordena los extremos.
	 *
	 * @param string                 $id Identificador del vínculo (32 hex).
	 * @param string                 $thread_a Primer hilo, el menor.
	 * @param string                 $channel_a Canal del primer hilo.
	 * @param string                 $thread_b Segundo hilo, el mayor.
	 * @param string                 $channel_b Canal del segundo hilo.
	 * @param string                 $proof Prueba del vínculo.
	 * @param int|null               $customer_id Cliente de la cuenta, solo con la prueba de cuenta. Nulo si el sistema lo retiró al revocar.
	 * @param DateTimeImmutable      $linked_at Instante del vínculo.
	 * @param DateTimeImmutable|null $revoked_at Instante en que se deshizo.
	 * @param int|null               $revoked_by Persona del equipo que lo deshizo, o cero si fue el sistema.
	 * @throws InvalidArgumentException Si algún dato no es válido.
	 */
	public function __construct(
		public string $id,
		public string $thread_a,
		public string $channel_a,
		public string $thread_b,
		public string $channel_b,
		public string $proof,
		public ?int $customer_id,
		public DateTimeImmutable $linked_at,
		public ?DateTimeImmutable $revoked_at = null,
		public ?int $revoked_by = null
	) {
		$channels = array( 'whatsapp', 'instagram', 'web' );
		$valid    = 1 === preg_match( '/^[0-9a-f]{32}$/D', $id )
			&& 1 === preg_match( '/^[A-Za-z0-9._-]{1,36}$/D', $thread_a )
			&& 1 === preg_match( '/^[A-Za-z0-9._-]{1,36}$/D', $thread_b )
			&& $thread_a < $thread_b
			&& in_array( $channel_a, $channels, true )
			&& in_array( $channel_b, $channels, true )
			&& in_array( $proof, array( self::PROOF_CODE, self::PROOF_ACCOUNT ), true )
			&& ( null === $customer_id || $customer_id >= 1 )
			&& ( self::PROOF_ACCOUNT !== $proof || null !== $customer_id || null !== $revoked_at )
			&& ( null === $revoked_at ) === ( null === $revoked_by )
			&& ( null === $revoked_by || $revoked_by >= 0 );
		if ( ! $valid ) {
			throw new InvalidArgumentException( 'invalid_thread_link' );
		}
	}

	/**
	 * Crea un vínculo con los extremos en orden canónico.
	 *
	 * @param string            $id Identificador (32 hex).
	 * @param string            $thread_x Un hilo.
	 * @param string            $channel_x Su canal.
	 * @param string            $thread_y El otro hilo.
	 * @param string            $channel_y Su canal.
	 * @param string            $proof Prueba.
	 * @param int|null          $customer_id Cliente de la cuenta.
	 * @param DateTimeImmutable $linked_at Instante.
	 * @throws InvalidArgumentException Si es el mismo hilo o algún dato no es válido.
	 */
	public static function between( string $id, string $thread_x, string $channel_x, string $thread_y, string $channel_y, string $proof, ?int $customer_id, DateTimeImmutable $linked_at ): self {
		if ( $thread_x === $thread_y ) {
			throw new InvalidArgumentException( 'invalid_thread_link' );
		}
		return $thread_x < $thread_y
			? new self( $id, $thread_x, $channel_x, $thread_y, $channel_y, $proof, $customer_id, $linked_at )
			: new self( $id, $thread_y, $channel_y, $thread_x, $channel_x, $proof, $customer_id, $linked_at );
	}

	/** Verdadero mientras nadie lo haya deshecho. */
	public function is_active(): bool {
		return null === $this->revoked_at;
	}

	/**
	 * Verdadero si el hilo es uno de los extremos.
	 *
	 * @param string $thread Hilo.
	 */
	public function involves( string $thread ): bool {
		return $thread === $this->thread_a || $thread === $this->thread_b;
	}

	/**
	 * El hilo del otro extremo, o nulo si el hilo no es de este vínculo.
	 *
	 * @param string $thread Hilo conocido.
	 */
	public function other( string $thread ): ?string {
		return match ( $thread ) {
			$this->thread_a => $this->thread_b,
			$this->thread_b => $this->thread_a,
			default         => null,
		};
	}

	/**
	 * Copia deshecha por una persona del equipo.
	 *
	 * @param int               $actor Persona que lo deshace.
	 * @param DateTimeImmutable $at Instante.
	 * @throws InvalidArgumentException Si ya estaba deshecho o falta la persona.
	 */
	public function revoked( int $actor, DateTimeImmutable $at ): self {
		if ( ! $this->is_active() ) {
			throw new InvalidArgumentException( 'link_already_revoked' );
		}
		if ( $actor < 1 ) {
			throw new InvalidArgumentException( 'invalid_thread_link' );
		}
		return new self( $this->id, $this->thread_a, $this->channel_a, $this->thread_b, $this->channel_b, $this->proof, $this->customer_id, $this->linked_at, $at, $actor );
	}
}

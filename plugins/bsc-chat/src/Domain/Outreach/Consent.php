<?php
/**
 * Permiso por identidad, canal y finalidad.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use DateTimeImmutable;
use InvalidArgumentException;

/** Decisión inmutable de una persona para una finalidad. */
final readonly class Consent {
	/**
	 * Construye una decisión registrada.
	 *
	 * @param string            $identity_id Identidad seudónima.
	 * @param string            $channel Canal de la identidad.
	 * @param string            $purpose Finalidad.
	 * @param int               $version Versión por finalidad.
	 * @param string            $state Decisión.
	 * @param string            $source Fuente registrada.
	 * @param string            $policy_version Versión del texto aceptado.
	 * @param DateTimeImmutable $recorded_at Fecha de registro.
	 * @throws InvalidArgumentException Si la decisión es inválida.
	 */
	public function __construct(
		public string $identity_id,
		public string $channel,
		public string $purpose,
		public int $version,
		public string $state,
		public string $source,
		public string $policy_version,
		public DateTimeImmutable $recorded_at
	) {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $identity_id )
			|| ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			|| ! in_array( $purpose, array( 'marketing', 'order_updates' ), true )
			|| ! in_array( $state, array( 'granted', 'withdrawn' ), true ) || $version < 1
			|| ! preg_match( '/^[a-z0-9_.-]{1,32}$/D', $source )
			|| ! preg_match( '/^[a-zA-Z0-9_.-]{1,48}$/D', $policy_version ) ) {
			throw new InvalidArgumentException( 'invalid_consent' );
		}
	}

	/**
	 * Comprueba una autorización vigente de la última decisión consultada.
	 *
	 * @param string $channel Canal requerido.
	 * @param string $purpose Finalidad requerida.
	 */
	public function allows( string $channel, string $purpose ): bool {
		return 'granted' === $this->state && $channel === $this->channel && $purpose === $this->purpose;
	}

	/**
	 * Proyección pública sin evidencia ni identidad.
	 *
	 * @return array{channel:string,purpose:string,state:string,recorded_at:string,source:string}
	 */
	public function public_data(): array {
		return array(
			'channel'     => $this->channel,
			'purpose'     => $this->purpose,
			'state'       => $this->state,
			'recorded_at' => $this->recorded_at->format( DATE_ATOM ),
			'source'      => $this->source,
		);
	}
}

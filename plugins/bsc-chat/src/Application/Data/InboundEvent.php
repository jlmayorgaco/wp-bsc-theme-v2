<?php
/**
 * Evento normalizado del canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/** Identificadores opacos y tiempo UTC de un hecho recibido. */
final readonly class InboundEvent {
	/**
	 * Instante normalizado a UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public DateTimeImmutable $occurred_at;

	/**
	 * Valida la identidad del hecho y convierte su fecha a UTC.
	 *
	 * @param string            $channel Canal del evento.
	 * @param string            $account Cuenta empresarial.
	 * @param string            $sender Remitente del canal.
	 * @param string            $event_id Identificador estable del evento.
	 * @param string            $message_id Identificador del mensaje.
	 * @param DateTimeImmutable $occurred_at Instante del evento.
	 * @throws InvalidArgumentException Si la identidad es inválida.
	 */
	public function __construct(
		public string $channel,
		public string $account,
		public string $sender,
		public string $event_id,
		public string $message_id,
		DateTimeImmutable $occurred_at
	) {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_channel' );
		}
		foreach ( array( $account, $sender ) as $id ) {
			if ( 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $id ) ) {
				throw new InvalidArgumentException( 'invalid_identifier' );
			}
		}
		foreach ( array( $event_id, $message_id ) as $id ) {
			if ( 1 !== preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,512}$#D', $id ) ) {
				throw new InvalidArgumentException( 'invalid_event_identifier' );
			}
		}
		$this->occurred_at = $occurred_at->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}

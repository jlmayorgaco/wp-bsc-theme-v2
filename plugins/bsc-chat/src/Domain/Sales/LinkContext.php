<?php
/**
 * Estado vigente para enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use DateTimeImmutable;

/** Instantánea leída bajo bloqueo de la conversación y el carrito. */
final readonly class LinkContext {
	/**
	 * Recibe los datos y dependencias de la operación.
	 *
	 * @param Conversation      $thread Conversación actual.
	 * @param Identity          $identity Destinatario actual.
	 * @param Cart              $cart Cotización activa.
	 * @param DateTimeImmutable $expires_at Vencimiento de la cotización.
	 */
	public function __construct(
		public Conversation $thread,
		public Identity $identity,
		public Cart $cart,
		public DateTimeImmutable $expires_at
	) {}

	/**
	 * Bind the link to the recipient, owner and revision without storing their values.
	 *
	 * @param int|null $thread_version Revision after appending the share message.
	 */
	public function binding( ?int $thread_version = null ): string {
		$parts = array(
			$this->thread->id,
			$this->thread->team_id,
			$this->thread->owner_id,
			$this->thread->generation,
			$thread_version ?? $this->thread->version,
			$this->identity->id,
			$this->identity->channel,
			$this->identity->account,
			$this->identity->subject,
			$this->cart->id,
			$this->cart->version,
		);
		// Cada campo ocupa exactamente una huella, incluso si su texto contiene separadores.
		return hash( 'sha256', implode( '', array_map( static fn( $value ): string => hash( 'sha256', (string) $value ), $parts ) ) );
	}
}

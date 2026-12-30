<?php
/**
 * Persistencia de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Sales\LinkContext;
use BSC\Chat\Domain\Sales\PreparedLink;
use BSC\Chat\Domain\Sales\SecureLink;

/** Todas las escrituras participan en la transacción del comando. */
interface Checkout {
	/**
	 * Bloquea el hilo, la identidad y la cotización actual.
	 *
	 * @param string $thread_id Identificador de la conversación.
	 */
	public function context( string $thread_id ): ?LinkContext;

	/**
	 * Guarda el secreto cifrado sin transmitirlo.
	 *
	 * @param LinkContext $context Contexto validado.
	 * @param SecureLink  $link Enlace de compra.
	 */
	public function prepare( LinkContext $context, SecureLink $link ): void;

	/**
	 * Bloquea los metadatos públicos de un enlace.
	 *
	 * @param string $id Referencia pública.
	 */
	public function link( string $id ): ?PreparedLink;

	/**
	 * Confirma el enlace y encola una sola salida.
	 *
	 * @param LinkContext  $context Contexto validado.
	 * @param PreparedLink $link Enlace de compra.
	 * @param Conversation $next Hilo tras el mensaje.
	 */
	public function enqueue( LinkContext $context, PreparedLink $link, Conversation $next ): void;

	/**
	 * Devuelve el recibo público sin credenciales.
	 *
	 * @param Conversation $thread Hilo actualizado.
	 * @return array<string,mixed>
	 */
	public function receipt( Conversation $thread ): array;

	/**
	 * Recupera el secreto únicamente para la entrega autorizada.
	 *
	 * @param string      $id Referencia pública.
	 * @param LinkContext $context Contexto validado.
	 */
	public function reveal( string $id, LinkContext $context ): string;
}

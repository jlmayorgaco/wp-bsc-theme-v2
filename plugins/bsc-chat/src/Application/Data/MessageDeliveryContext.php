<?php
/**
 * Datos vigentes para reservar una salida.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;

/** Instantánea protegida obtenida bajo bloqueo de la intención. */
final readonly class MessageDeliveryContext {
	/**
	 * Agrupa los hechos comprobados antes de iniciar el transporte.
	 *
	 * @param Conversation                                                                   $thread Hilo actual.
	 * @param Identity                                                                       $identity Identidad del destinatario.
	 * @param Message                                                                        $message Mensaje pendiente.
	 * @param int                                                                            $generation Generación de la intención.
	 * @param int|null                                                                       $owner_id Titular al crear la intención.
	 * @param bool                                                                           $paused Interruptor vigente del canal.
	 * @param string                                                                         $purpose Finalidad autorizada.
	 * @param array{channel:string,account:string,sender:string,purpose:string,granted:bool} $grant Permiso vigente.
	 * @param list<array{event:InboundEvent,kind:string,echo:bool,private:bool}>             $events Hechos vigentes.
	 * @param string|null                                                                    $courtesy_event Evento reservado para cortesía, si existe.
	 * @param string|null                                                                    $template Nombre de la plantilla aprobada.
	 */
	public function __construct(
		public Conversation $thread,
		public Identity $identity,
		public Message $message,
		public int $generation,
		public ?int $owner_id,
		public bool $paused,
		public string $purpose,
		public array $grant,
		public array $events,
		public ?string $courtesy_event = null,
		public ?string $template = null
	) {}
}

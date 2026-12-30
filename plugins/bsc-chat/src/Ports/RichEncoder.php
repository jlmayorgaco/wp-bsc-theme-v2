<?php
/**
 * Codificador de mensajes enriquecidos por canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Inbox\RichMessage;

/** CAN06: traduce un mensaje enriquecido a la carga de un canal respetando su matriz de capacidades. */
interface RichEncoder {
	/**
	 * Codifica para un canal.
	 *
	 * @param RichMessage              $message Mensaje validado.
	 * @param string                   $channel Canal.
	 * @param array<string,mixed>|null $capabilities Matriz de `ChannelCapabilities`.
	 * @return array{kind:string,messages:list<array<string,mixed>>,degraded?:list<array{format:string,to:string,reason:string,text:string}>}
	 * @throws \InvalidArgumentException Con `channel_blocked` o `channel_limit`.
	 */
	public function encode( RichMessage $message, string $channel, ?array $capabilities = null ): array;
}

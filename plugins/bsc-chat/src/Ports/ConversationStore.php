<?php
/**
 * Persistencia de conversaciones.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;

interface ConversationStore {
	/**
	 * Recupera o crea la identidad de esta cuenta y canal.
	 *
	 * @param Identity $identity Identidad del canal.
	 */
	public function identity( Identity $identity ): Identity;

	/**
	 * Localiza el único hilo de una identidad del equipo.
	 *
	 * @param string $identity_id Identidad.
	 * @param int    $team_id Equipo inicial.
	 */
	public function thread( string $identity_id, int $team_id ): Conversation;

	/**
	 * Consulta un hilo del equipo autorizado.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo autorizado.
	 */
	public function get( string $id, int $team_id ): ?Conversation;

	/**
	 * Actualiza el hilo y publica su cambio en la misma transacción.
	 *
	 * @param Conversation $thread Nueva revisión.
	 * @param int          $expected Versión anterior.
	 * @param int|null     $actor_id Agente.
	 */
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void;

	/**
	 * Registra el mensaje con la siguiente secuencia del hilo.
	 *
	 * @param string  $id Hilo.
	 * @param int     $team_id Equipo.
	 * @param Message $message Mensaje con siguiente secuencia.
	 * @param int     $expected Versión anterior.
	 */
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation;

	/**
	 * Lee los mensajes posteriores al cursor de un equipo.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $after Cursor.
	 * @return list<Message>
	 */
	public function messages( string $id, int $team_id, int $after ): array;

	/**
	 * Avanza la lectura de un agente sin retroceder.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $agent_id Agente.
	 * @param int    $sequence Posición leída.
	 */
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void;

	/**
	 * Consulta el cursor privado de lectura.
	 *
	 * @param string $id Hilo.
	 * @param int    $team_id Equipo.
	 * @param int    $agent_id Agente.
	 */
	public function read_position( string $id, int $team_id, int $agent_id ): int;
}

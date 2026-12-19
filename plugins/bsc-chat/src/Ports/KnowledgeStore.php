<?php
/**
 * Puerto de la base de conocimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Knowledge\Entry;

/** Persistencia de las entradas aprobadas y de las preguntas sin respuesta. Todo se acota por equipo. */
interface KnowledgeStore {
	/** Entradas máximas que un equipo puede guardar. */
	public const MAX_ENTRIES = 500;

	/**
	 * Guarda una entrada nueva, si el equipo no llegó a su tope.
	 *
	 * Debe ejecutarse dentro de la transacción de quien guarda: el contador del equipo queda bloqueado hasta
	 * confirmar, así dos altas simultáneas no pasan del tope.
	 *
	 * @param Entry $entry Entrada con id cero y versión uno.
	 * @return int Identificador asignado.
	 * @throws \BSC\Chat\Application\OperationRejected Con `limit_reached` si el equipo ya tiene `MAX_ENTRIES`.
	 * @throws \RuntimeException Si no se pudo guardar.
	 */
	public function insert( Entry $entry ): int;

	/**
	 * Borra un borrador si nadie lo cambió desde la versión leída.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 * @param int $version Versión que la persona leyó.
	 * @throws \BSC\Chat\Application\OperationRejected Con `not_found`, `not_draft` o `version_conflict`.
	 */
	public function delete_draft( int $team, int $id, int $version ): void;

	/**
	 * Suelta el enlace de los grupos que apuntaban a una entrada que ya no existe.
	 *
	 * @param int $team Equipo.
	 * @param int $entry_id Entrada borrada.
	 */
	public function unlink_gaps( int $team, int $entry_id ): void;

	/**
	 * Borra grupos viejos: resueltos y descartados no tocados desde `$before`, y abiertos de un solo golpe sin
	 * actividad desde `$before`. Es la única retención; el cron la invoca de forma explícita.
	 *
	 * @param int $before Segundos Unix UTC: lo anterior se borra.
	 * @param int $limit Máximo de filas por pasada.
	 * @return int Filas borradas.
	 */
	public function purge_gaps( int $before, int $limit ): int;

	/**
	 * Reemplaza una entrada si nadie la cambió desde la versión anterior.
	 *
	 * @param Entry $entry Entrada con la versión siguiente a la leída.
	 * @throws \BSC\Chat\Application\OperationRejected Con `version_conflict` si cambió, o `not_found` si no existe.
	 */
	public function update( Entry $entry ): void;

	/**
	 * Lee una entrada del equipo.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 */
	public function find( int $team, int $id ): ?Entry;

	/**
	 * Lista entradas por identificador ascendente.
	 *
	 * @param int         $team Equipo.
	 * @param string|null $topic Tema, o null para todos.
	 * @param string|null $stage `draft`, `published`, `live` (publicada y vigente) o `expired`; null para todas.
	 * @param int         $now Segundos Unix UTC.
	 * @param int         $after Último identificador ya visto.
	 * @param int         $limit Máximo de filas.
	 * @return list<Entry>
	 */
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array;

	/**
	 * Entradas publicadas y vigentes en un momento dado.
	 *
	 * @param int $team Equipo.
	 * @param int $now Segundos Unix UTC.
	 * @return list<Entry>
	 */
	public function live( int $team, int $now ): array;

	/**
	 * Cuenta una pregunta sin respuesta, agrupada por su clave. Una pregunta resuelta que vuelve se reabre.
	 *
	 * @param int    $team Equipo.
	 * @param string $key Clave del grupo (huella de las palabras).
	 * @param string $sample Texto ya redactado, sin datos personales.
	 * @param string $topic Tema probable o vacío.
	 * @param int    $now Segundos Unix UTC.
	 */
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void;

	/**
	 * Grupos de preguntas sin respuesta, de más a menos frecuentes.
	 *
	 * @param int    $team Equipo.
	 * @param string $state `open`, `resolved`, `dismissed` o `all`.
	 * @param int    $offset Posición inicial.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int}>
	 */
	public function gaps( int $team, string $state, int $offset, int $limit ): array;

	/**
	 * Un grupo de preguntas sin respuesta.
	 *
	 * @param int $team Equipo.
	 * @param int $id Identificador.
	 * @return array{id:int,sample:string,topic:string,hits:int,state:string,entry_id:int,first_seen:int,last_seen:int}|null
	 */
	public function gap( int $team, int $id ): ?array;

	/**
	 * Cambia el estado de un grupo.
	 *
	 * @param int    $team Equipo.
	 * @param int    $id Identificador.
	 * @param string $state `open`, `resolved` o `dismissed`.
	 * @param int    $entry_id Entrada que lo resolvió, o cero.
	 * @param int    $actor Persona que lo cambia.
	 * @param int    $now Segundos Unix UTC.
	 * @return bool Falso si el grupo no existe en el equipo.
	 */
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool;
}

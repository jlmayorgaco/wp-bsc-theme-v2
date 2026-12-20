<?php
/**
 * Almacenamiento aislado de una ejecución de ensayo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Guarda el mundo de ensayo de cada ejecución. Todo se indexa por `run_id`: dos ejecuciones con los mismos pedidos o canales
 * jamás comparten filas. La implementación no puede tocar tablas comerciales, opciones de la tienda ni el cron de producción.
 *
 * Registro de ejecución (`array{run_id:string,site:string,actor:int,seed:int,timezone:string,generation:int,version:int,
 * started_at:string,now:string,expires_at:string,secret:string}`): las horas van en UTC ISO 8601 (`Y-m-d\TH:i:s\Z`).
 * Evento (`array{event_id:string,hash:string,version:int,role:string,kind:string,at:string,data:array,result:?array,settled:bool}`).
 */
interface SimulationStore {
	/**
	 * Crea la ejecución si el `run_id` no existe.
	 *
	 * @param array<string,mixed> $run Registro completo.
	 * @return bool Falso si ya existía; no se modifica nada.
	 */
	public function create( array $run ): bool;

	/**
	 * Lee el registro vigente.
	 *
	 * @param string $run_id Identificador opaco.
	 * @return array<string,mixed>|null Nulo si no existe o ya se borró.
	 */
	public function find( string $run_id ): ?array;

	/**
	 * Reinicia el mundo: borra los eventos, pone la versión en cero, fija la hora y sube la generación, todo junto.
	 *
	 * @param string $run_id Identificador opaco.
	 * @param int    $from Generación que el llamador creía vigente.
	 * @param string $now Hora virtual inicial (UTC).
	 * @return int|null Nueva generación, o nulo si la ejecución no existe o la generación ya cambió.
	 */
	public function restart( string $run_id, int $from, string $now ): ?int;

	/**
	 * Añade un evento de forma atómica y con la clave `event_id` como deduplicación.
	 *
	 * Orden de decisión: generación distinta o ejecución borrada es `gone`; clave conocida con el mismo `hash` devuelve el
	 * original (`replayed`); clave conocida con otro `hash` es `conflict`; versión esperada distinta de la vigente es `stale`.
	 *
	 * @param string              $run_id Identificador opaco.
	 * @param int                 $generation Generación del llamador.
	 * @param int                 $expected_version Versión que el llamador vio.
	 * @param array<string,mixed> $event Evento con `event_id`, `hash`, `role`, `kind`, `at` y `data`.
	 * @param string|null         $now Nueva hora virtual, si el evento la mueve.
	 * @return array{status:string,event:?array<string,mixed>,version:int}
	 */
	public function append( string $run_id, int $generation, int $expected_version, array $event, ?string $now ): array;

	/**
	 * Guarda el resultado de un evento ya aceptado. Un evento sin resultado quedó interrumpido y no se repite solo.
	 *
	 * @param string              $run_id Identificador opaco.
	 * @param int                 $generation Generación del llamador.
	 * @param string              $event_id Clave del evento.
	 * @param array<string,mixed> $result Resultado público.
	 * @return bool Falso si la generación cambió o la ejecución ya no existe.
	 */
	public function settle( string $run_id, int $generation, string $event_id, array $result ): bool;

	/**
	 * Lista los eventos de la generación vigente con versión mayor que el cursor.
	 *
	 * @param string $run_id Identificador opaco.
	 * @param int    $after Cursor: última versión vista.
	 * @return list<array<string,mixed>>
	 */
	public function events( string $run_id, int $after ): array;

	/**
	 * Borra solo el mundo de esta ejecución.
	 *
	 * @param string $run_id Identificador opaco.
	 * @return bool Verdadero si existía.
	 */
	public function delete( string $run_id ): bool;

	/**
	 * Borra las ejecuciones caducadas de un sitio. No toca las de otros sitios ni las vigentes.
	 *
	 * @param string $site Sitio.
	 * @param string $now Hora real (UTC).
	 * @return int Cantidad borrada.
	 */
	public function sweep( string $site, string $now ): int;
}

<?php
/**
 * Persistencia de la agenda compartida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Las operaciones de escritura y lectura de evidencia comparten una transacción. */
interface FollowupStore {
	/**
	 * Ejecuta o se une a la transacción actual, con bloqueo de las filas pertinentes.
	 *
	 * @param callable $run Operación local.
	 */
	public function transaction( callable $run ): mixed;

	/**
	 * Busca un trabajo dentro del ámbito autorizado.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Identificador.
	 * @return array<string,mixed>|null Trabajo interno.
	 */
	public function find( array $scope, string $id ): ?array;

	/**
	 * Lista trabajos limitados al ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $query Filtros validados.
	 * @return array{items:list<array<string,mixed>>,next_cursor?:string} Página interna.
	 */
	public function jobs( array $scope, array $query ): array;

	/**
	 * Lee reglas vigentes del ámbito.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array<string,mixed> Reglas públicas.
	 */
	public function rules( array $scope ): array;

	/**
	 * Guarda una nueva versión de reglas bajo bloqueo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $rules Reglas nuevas.
	 */
	public function save_rules( array $scope, array $rules ): void;

	/**
	 * Persiste un trabajo con su clave única de comando y huella.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $job Trabajo completo.
	 */
	public function save_job( array $scope, array $job ): void;

	/**
	 * Recupera el trabajo creado con la clave de comando.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $key Clave estable.
	 * @return array<string,mixed>|null Trabajo interno.
	 */
	public function by_key( array $scope, string $key ): ?array;

	/**
	 * Lee evidencia actual y reserva de contacto entre canales bajo bloqueo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $job Trabajo interno.
	 * @return array<string,mixed> Evidencia de fuentes confiables.
	 */
	public function evidence( array $scope, array $job ): array;
}

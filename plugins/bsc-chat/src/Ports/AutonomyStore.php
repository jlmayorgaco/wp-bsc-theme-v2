<?php
/**
 * Contrato de persistencia de la autonomía por intención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Assistant\AutonomyLevel;
use DateTimeImmutable;

interface AutonomyStore {
	/**
	 * Nivel guardado, o null si nunca se cambió o la fila es inválida (equivale a sugerencia).
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 */
	public function level( string $intent, string $channel ): ?AutonomyLevel;

	/**
	 * Bloquea la fila de la intención y el canal hasta el fin de la transacción y devuelve su nivel.
	 * Crea la fila en sugerencia si falta. Un nivel inválido se lee como sugerencia.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $at Instante, para la fila inicial.
	 * @throws \BSC\Chat\Application\OperationRejected Si la intención o el canal no tienen formato válido.
	 */
	public function lock( string $intent, string $channel, DateTimeImmutable $at ): AutonomyLevel;

	/**
	 * Instante de la última bajada automática, si es el cambio más reciente de la intención y el canal.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 */
	public function last_auto_demotion( string $intent, string $channel ): ?DateTimeImmutable;

	/**
	 * Cambia el nivel solo si sigue siendo el esperado y deja el historial.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param AutonomyLevel     $from Nivel que el llamador leyó.
	 * @param AutonomyLevel     $to Nivel nuevo.
	 * @param int               $actor Persona responsable, 0 para el sistema.
	 * @param string            $reason Motivo corto del cambio.
	 * @param DateTimeImmutable $at Instante del cambio.
	 * @return bool True si cambió, false si otro cambio se adelantó (no es una excepción).
	 */
	public function set_level( string $intent, string $channel, AutonomyLevel $from, AutonomyLevel $to, int $actor, string $reason, DateTimeImmutable $at ): bool;

	/**
	 * Registra una sugerencia pendiente de decisión. Repetirla no cambia nada.
	 *
	 * @param string            $id Identificador estable de la sugerencia.
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $at Instante de la propuesta.
	 */
	public function track( string $id, string $intent, string $channel, DateTimeImmutable $at ): void;

	/**
	 * Fija el desenlace de una sugerencia pendiente. El primero gana.
	 *
	 * @param string            $id Identificador de la sugerencia.
	 * @param string            $outcome accepted, edited o discarded.
	 * @param DateTimeImmutable $at Instante de la decisión.
	 * @return array{intent:string,channel:string,applied:bool}|null Null si la sugerencia no existe.
	 */
	public function decide( string $id, string $outcome, DateTimeImmutable $at ): ?array;

	/**
	 * Cuenta desenlaces decididos desde un instante.
	 *
	 * @param string            $intent Valor de intención.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $since Inicio de la ventana.
	 * @return array{accepted:int,edited:int,discarded:int}
	 */
	public function stats( string $intent, string $channel, DateTimeImmutable $since ): array;

	/**
	 * Últimos desenlaces decididos, el más reciente primero.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @param int    $limit Máximo de filas.
	 * @return list<string>
	 */
	public function recent( string $intent, string $channel, int $limit ): array;
}

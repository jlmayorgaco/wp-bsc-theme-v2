<?php
/**
 * Barrido acotado de hechos operativos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use Closure;
use BSC\Chat\Application\OperationRejected;

/** Ejecuta recuperaciones idempotentes provistas por los propietarios de los datos. */
final readonly class Reconcile {
	/**
	 * Tareas de conciliación.
	 *
	 * @var array<string,Closure(int,int,string,int):bool>
	 */
	private array $tasks;

	/**
	 * Agrupa los tres barridos acotados por cuenta y canal.
	 *
	 * @param callable(int,int,string,int):bool $reservations Recupera reservas vencidas.
	 * @param callable(int,int,string,int):bool $payments Concilia pagos huérfanos.
	 * @param callable(int,int,string,int):bool $jobs Recupera trabajos sin reenviar resultados inciertos.
	 */
	public function __construct( callable $reservations, callable $payments, callable $jobs ) {
		$this->tasks = array(
			'reservations' => Closure::fromCallable( $reservations ),
			'payments'     => Closure::fromCallable( $payments ),
			'jobs'         => Closure::fromCallable( $jobs ),
		);
	}

	/**
	 * Ejecuta como máximo el límite por categoría. Cada tarea confirma si quedó conciliada.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 * @throws OperationRejected Si la operación no puede completarse en el ámbito indicado.
	 */
	public function run( int $account, int $team, string $channel, int $limit = 100 ): bool {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) || $limit < 1 || $limit > 1000 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$complete = true;
		foreach ( $this->tasks as $task ) {
			$complete = $task( $account, $team, $channel, $limit ) && $complete;
		}
		return $complete;
	}
}

<?php
/**
 * Ejecuta un trabajo bajo una reserva duradera.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Queue;

use BSC\Chat\Ports\JobQueue;
use RuntimeException;
use Throwable;

/** El manejador debe marcar el transporte antes de efectuar una llamada externa. */
final class Worker {
	/**
	 * Recibe la cola.
	 *
	 * @param JobQueue $queue Cola duradera.
	 */
	public function __construct( private readonly JobQueue $queue ) {}

	/**
	 * Ejecuta un manejador fuera de cualquier transacción.
	 *
	 * El callback de transporte debe invocarse inmediatamente antes de contactar
	 * al proveedor. Un rechazo inequívoco puede devolver retry.
	 *
	 * @param string   $job_id Identificador del trabajo.
	 * @param callable $handler Recibe el ID y un callback que autoriza el transporte.
	 * @phpstan-param callable(string,callable():void):string $handler
	 * @throws Throwable Si falla el almacenamiento.
	 */
	public function run( string $job_id, callable $handler ): void {
		$token = $this->queue->claim( $job_id );
		if ( null === $token ) {
			return;
		}
		$started = false;
		$begin   = function () use ( $job_id, $token, &$started ): void {
			if ( ! $this->queue->begin_transport( $job_id, $token ) ) {
				throw new RuntimeException( 'job_lease_lost' );
			}
			$started = true;
		};
		try {
			$outcome = $handler( $job_id, $begin );
		} catch ( Throwable $error ) {
			$this->queue->finish( $job_id, $token, $started ? 'uncertain' : 'retry' );
			return;
		}
		$this->queue->finish( $job_id, $token, $outcome );
	}
}

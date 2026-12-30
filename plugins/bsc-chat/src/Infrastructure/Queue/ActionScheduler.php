<?php
/**
 * Despierta trabajos persistidos después de confirmar su transacción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Queue;

use BSC\Chat\Infrastructure\Db\Outbox;
use RuntimeException;

/** El barrido permite recuperar un despertar perdido. */
final class ActionScheduler {
	/**
	 * Despierta un trabajo confirmado.
	 *
	 * @param string $job_id UUID persistido.
	 * @throws RuntimeException Si el planificador no está disponible o falla.
	 */
	public function enqueue( string $job_id ): void {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $job_id )
			|| ! function_exists( 'as_enqueue_async_action' ) ) {
			throw new RuntimeException( 'job_schedule_unavailable' );
		}
		$id = as_enqueue_async_action( 'bsc_chat_job', array( $job_id ), 'bsc-chat' );
		if ( ! $id ) {
			throw new RuntimeException( 'job_schedule_failed' );
		}
	}

	/**
	 * Recupera reservas y despierta pendientes ya confirmados.
	 *
	 * @param Outbox $outbox Almacén duradero.
	 * @throws RuntimeException Si falla el barrido o el agendamiento.
	 */
	public function sweep( Outbox $outbox ): void {
		$outbox->recover();
		foreach ( $outbox->due_ids() as $job_id ) {
			$this->enqueue( $job_id );
		}
	}
}

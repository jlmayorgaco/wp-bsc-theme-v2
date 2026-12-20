<?php
/**
 * Control de pausa por canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\OperationsStore;

/** Reanuda únicamente después de conciliar el ámbito. */
final readonly class PauseChannel {
	/**
	 * Exige una conciliación antes de habilitar salidas.
	 *
	 * @param OperationsStore $store Estado persistente.
	 * @param Reconcile       $reconcile Conciliación de incidencias.
	 */
	public function __construct( private OperationsStore $store, private Reconcile $reconcile ) {}

	/**
	 * Valida el comando antes de ejecutarlo.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $actor Usuario autenticado.
	 * @param int    $version Versión esperada.
	 * @param bool   $paused Pausa solicitada.
	 * @return array{id:string,state:string}
	 * @throws OperationRejected Si la operación no puede completarse en el ámbito indicado.
	 */
	public function handle( int $account, int $team, string $channel, int $actor, int $version, bool $paused ): array {
		HealthQueries::validate( $account, $team, $channel );
		if ( $actor < 1 || $version < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = $this->store->state( $account, $team, $channel );
		// Pausar es idempotente: si el canal ya está en pausa se cumple lo pedido, aunque la versión sea otra
		// (acuse perdido y reintento con otra clave). No escribe ni audita de nuevo, y nunca reanuda.
		// Una versión posterior a la vigente no la pudo leer nadie: se rechaza como conflicto.
		if ( $paused && $state['paused'] && $version <= $state['version'] ) {
			return array(
				'id'    => self::id(),
				'state' => 'completed',
			);
		}
		if ( $state['version'] !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
		// Web no tiene reservas, pagos ni trabajos de proveedor que conciliar: se reanuda por versión.
		if ( ! $paused && $state['paused'] && 'web' !== $channel ) {
			if ( ! $this->reconcile->run( $account, $team, $channel ) ) {
				throw new OperationRejected( 'conflict' );
			}
			$metrics = $this->store->metrics( $account, $team, $channel );
			if ( ! $metrics['connected'] || ! $metrics['inbound'] || $metrics['review'] ) {
				throw new OperationRejected( 'conflict' );
			}
		}
		$this->store->pause( $account, $team, $channel, $version, $paused, $actor );
		return array(
			'id'    => self::id(),
			'state' => 'completed',
		);
	}

	/** Identificador UUID v4 de la respuesta. */
	private static function id(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 15 ) | 64 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 63 ) | 128 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}
}

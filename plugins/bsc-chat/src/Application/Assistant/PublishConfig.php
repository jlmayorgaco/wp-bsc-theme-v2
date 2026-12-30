<?php
/**
 * Publica una versión mediante comparación de versión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;

/** Publica borradores mediante CAS. */
final readonly class PublishConfig {
	/**
	 * Recibe el almacén de versiones y, opcionalmente, la puerta de corpus.
	 *
	 * @param ConfigStore      $store Configuración por cuenta, equipo y canal.
	 * @param PublishGate|null $gate Puerta previa a publicar. Sin ella se publica como antes.
	 */
	public function __construct( private ConfigStore $store, private ?PublishGate $gate = null ) {}

	/**
	 * Indica si la composición montó la puerta. Producción debe exigir true.
	 *
	 * @return bool Verdadero con puerta.
	 */
	public function gated(): bool {
		return null !== $this->gate;
	}

	/** La vista previa es informativa. Al publicar se vuelve a comprobar la versión persistida. */
	public function preview( string $scope, array $draft, int $expected ): array {
		if ( null === $this->gate ) {
			return $draft;
		}
		try {
			$report = $this->gate->check( $scope, $draft['version'], $expected );
			$review = array(
				'total'  => $report['total'],
				'failed' => $report['critical_failed'],
				'fields' => PublicationChecks::blocked_fields( $draft ),
			);
		} catch ( \Throwable $error ) {
			$review = array( 'total' => 0, 'failed' => array( 'unavailable' ), 'fields' => array() );
		}
		return $draft + array( 'review' => $review );
	}

	/**
	 * Publica el borrador si la revisión activa sigue vigente.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param int    $actor Usuario con permiso de configuración.
	 * @param int    $draft Versión del borrador.
	 * @param int    $expected Versión publicada al abrir el borrador.
	 * @return array<string,mixed> Resultado público. Con puerta, incluye el informe del corpus.
	 * @throws OperationRejected Si las entradas no son válidas, la revisión cambió o el corpus bloquea (conflict).
	 */
	public function handle( string $scope, int $actor, int $draft, int $expected ): array {
		if ( min( $actor, $draft, $expected ) < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( null === $this->gate ) {
			return $this->store->publish( $scope, $actor, $draft, $expected );
		}
		$report = $this->gate->check( $scope, $draft, $expected );
		if ( ! $report['publishable'] ) {
			// El detalle queda en $gate->blocked_by(). El controlador solo traduce el 409.
			$this->gate->record( $scope, $report, 'blocked', $actor );
			throw new OperationRejected( 'conflict' );
		}
		$result = $this->store->publish( $scope, $actor, $draft, $expected );
		// Ya publicada, un fallo del registro no revierte ni lanza: se señala en el resultado.
		$recorded = $this->gate->record( $scope, $report, 'published', $actor );
		return $result + array(
			'corpus'          => $report,
			'corpus_recorded' => $recorded,
		);
	}
}

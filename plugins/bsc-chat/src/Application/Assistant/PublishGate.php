<?php
/**
 * Puerta que corre el corpus antes de publicar una versión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;
use Throwable;

/** Decide si un borrador puede publicarse según las barreras críticas del corpus. */
final class PublishGate {
	/**
	 * Casos críticos del último bloqueo, para que un ticket posterior los muestre.
	 *
	 * @var list<string>
	 */
	private array $blocked_by = array();

	/**
	 * Recibe el ejecutor, el almacén, el origen del corpus y el registro opcional.
	 *
	 * @param RunCorpus   $runner Ejecutor del corpus.
	 * @param ConfigStore $store Almacén de versiones, solo lectura.
	 * @param mixed       $corpus Callable (): array con los casos. En producción entrega el corpus empaquetado.
	 * @param mixed       $record Callable opcional (string $scope, array $entry): void que guarda el resultado.
	 */
	public function __construct(
		private readonly RunCorpus $runner,
		private readonly ConfigStore $store,
		private readonly mixed $corpus,
		private readonly mixed $record = null
	) {}

	/**
	 * Corre el corpus sobre el borrador, comparado con la versión vigente.
	 *
	 * @param string $scope Ámbito de cuenta, equipo y canal.
	 * @param int    $draft Versión del borrador.
	 * @param int    $expected Versión publicada al abrir el borrador.
	 * @return array<string,mixed> Informe con la clave publishable.
	 * @throws OperationRejected Si el borrador no existe o no está en borrador, o el corpus no es válido.
	 */
	public function check( string $scope, int $draft, int $expected ): array {
		$this->blocked_by = array();
		// El borrador se comprueba antes de gastar el corpus. Un borrador ausente da not_found.
		if ( 'draft' !== $this->store->get( $scope, $draft )['status'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$cases = ( $this->corpus )();
		if ( ! is_array( $cases ) ) {
			throw new OperationRejected( 'invalid_corpus' );
		}
		$report                = $this->runner->handle( $scope, $cases, $draft, $this->baseline( $scope, $draft, $expected ) );
		$report['publishable'] = array() === $report['critical_failed'];
		$this->blocked_by      = $report['critical_failed'];
		return $report;
	}

	/**
	 * Casos críticos que bloquearon el último check().
	 *
	 * @return list<string> Ids como cadenas.
	 */
	public function blocked_by(): array {
		return $this->blocked_by;
	}

	/**
	 * Registra el resultado con la versión evaluada. Un fallo del registro no se propaga.
	 *
	 * @param string              $scope Ámbito de cuenta, equipo y canal.
	 * @param array<string,mixed> $report Informe de check().
	 * @param string              $outcome «published» o «blocked».
	 * @return bool Verdadero si quedó registrado.
	 */
	public function record( string $scope, array $report, string $outcome ): bool {
		if ( null === $this->record ) {
			return true;
		}
		try {
			( $this->record )( $scope, array( 'outcome' => $outcome ) + $report );
			return true;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Resuelve la versión activa solo si existe y es distinta del borrador.
	 *
	 * @param string $scope Ámbito.
	 * @param int    $draft Borrador.
	 * @param int    $expected Versión esperada.
	 * @return ?int Versión activa o nulo.
	 */
	private function baseline( string $scope, int $draft, int $expected ): ?int {
		if ( $expected === $draft ) {
			return null;
		}
		try {
			return 'active' === $this->store->get( $scope, $expected )['status'] ? $expected : null;
		} catch ( OperationRejected $error ) {
			return null;
		}
	}
}

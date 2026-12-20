<?php
/**
 * Consultas operativas sin credenciales ni contenido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\OperationsStore;

/** Proyecta únicamente los campos públicos del contrato REST. */
final readonly class HealthQueries {
	/**
	 * Consulta el estado persistido sin enviar solicitudes al proveedor.
	 *
	 * @param OperationsStore $store Estado persistente.
	 */
	public function __construct( private OperationsStore $store ) {}

	/**
	 * Comprueba la cuenta, el equipo y el canal.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @throws OperationRejected Si la operación no puede completarse en el ámbito indicado.
	 */
	public static function validate( int $account, int $team, string $channel ): void {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
	}

	/**
	 * Resume la salud del canal sin datos de clientes.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param string $mode Modo de atención.
	 * @return array{queue_lag_seconds:int,failed_jobs:int,outbound_paused:bool,mode:string}
	 * @throws OperationRejected Si la operación no puede completarse en el ámbito indicado.
	 */
	public function status( int $account, int $team, string $channel, string $mode ): array {
		self::validate( $account, $team, $channel );
		if ( ! in_array( $mode, array( 'manual', 'suggest', 'auto' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state   = $this->store->state( $account, $team, $channel );
		$metrics = $this->store->metrics( $account, $team, $channel );
		return array(
			'queue_lag_seconds' => $metrics['queue_lag_seconds'],
			'failed_jobs'       => $metrics['failed_jobs'],
			'outbound_paused'   => $state['paused'],
			'mode'              => $mode,
		);
	}

	/**
	 * Proyecta los canales autorizados para el equipo.
	 *
	 * @param int   $account Cuenta autorizada.
	 * @param int   $team Equipo autorizado.
	 * @param array $channels Canales configurados para la cuenta.
	 * @phpstan-param list<string> $channels
	 * @return array{items:list<array{channel:string,connected:bool,inbound:bool,outbound:bool,checked_at:string,version:int}>}
	 */
	public function channels( int $account, int $team, array $channels ): array {
		$items = array();
		foreach ( array_unique( $channels ) as $channel ) {
			self::validate( $account, $team, $channel );
			$state   = $this->store->state( $account, $team, $channel );
			$metrics = $this->store->metrics( $account, $team, $channel );
			$items[] = array(
				'channel'    => $channel,
				'connected'  => $metrics['connected'],
				'inbound'    => $metrics['inbound'],
				'outbound'   => ! $state['paused'] && $metrics['connected'],
				'paused'     => $state['paused'],
				'checked_at' => $metrics['checked_at'],
				'version'    => $state['version'],
			);
		}
		return array( 'items' => $items );
	}
}

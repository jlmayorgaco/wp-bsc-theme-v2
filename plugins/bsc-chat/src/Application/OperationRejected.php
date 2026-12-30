<?php
/**
 * Fallo de negocio traducible por el adaptador de entrada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application;

use RuntimeException;

/** Mantiene los motivos de negocio independientes del protocolo de transporte. */
final class OperationRejected extends RuntimeException {
	/**
	 * Conserva únicamente el código interno del rechazo.
	 *
	 * @param string $reason Motivo de negocio.
	 */
	public function __construct( public readonly string $reason ) {
		parent::__construct( 'operation_rejected' );
	}
}

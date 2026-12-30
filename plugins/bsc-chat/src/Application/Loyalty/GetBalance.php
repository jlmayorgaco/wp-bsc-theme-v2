<?php
/**
 * Consultar puntos del titular verificado.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\LoyaltyReader;

/** Consulta de fidelización para atención autorizada. */
final readonly class GetBalance {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param LoyaltyReader $reader Lector de datos autorizados.
	 */
	public function __construct( private LoyaltyReader $reader ) {}

	/**
	 * Consulta los datos autorizados del titular.
	 *
	 * @param Actor  $actor Operador autenticado.
	 * @param string $thread Conversación autorizada.
	 * @return array{points:int,redeem_url:string,redeem_help:string}
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function execute( Actor $actor, string $thread ): array {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		return $this->reader->balance( $thread, $actor->team_id );
	}
}

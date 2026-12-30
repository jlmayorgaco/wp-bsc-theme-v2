<?php
/**
 * Consultar abonos de showroom.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\LoyaltyReader;

/** Consulta de un encargo vinculado al hilo. */
final readonly class GetDepositStatus {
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
	 * @param int    $order_id Número del pedido.
	 * @return array{order_id:int,initial_cents:int,balance_cents:int,currency:string,state:string,pickup:string}
	 * @throws OperationRejected Si no se puede completar la operación.
	 */
	public function execute( Actor $actor, string $thread, int $order_id ): array {
		if ( ! in_array( 'bsc_chat_read', $actor->capabilities, true ) || ! in_array( 'bsc_chat_orders', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		return $this->reader->deposit( $thread, $actor->team_id, $order_id );
	}
}

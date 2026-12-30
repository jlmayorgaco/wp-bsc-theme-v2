<?php
/**
 * Pagos por revisar: nota privada en el pedido y contador duradero.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Lo que la conciliación retiene (importe distinto, sin prueba, conflicto, devolución retenida) debe verse. Ninguna operación
 * lleva datos personales: solo el pedido y un motivo de una lista cerrada.
 */
interface PaymentReviews {
	/**
	 * Marca el pedido con un motivo. Idempotente: repetir el mismo motivo no añade otra nota.
	 *
	 * @param int    $order_id Pedido de la tienda.
	 * @param string $reason Motivo (`[a-z_]{1,48}`).
	 */
	public function record( int $order_id, string $reason ): void;

	/**
	 * Quita la marca cuando una conciliación posterior ya no encuentra nada retenido.
	 *
	 * @param int $order_id Pedido de la tienda.
	 */
	public function resolve( int $order_id ): void;

	/** Pedidos con la marca puesta. */
	public function count(): int;
}

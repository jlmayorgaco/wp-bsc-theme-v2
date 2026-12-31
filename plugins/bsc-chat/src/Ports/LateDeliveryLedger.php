<?php
/**
 * Alertas internas de envío retrasado (VT15).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use Closure;

/**
 * Lo que `DeliveryWatch` necesita además de `DeliveryLedger`: una fila por pedido y guía que dice que ya se avisó al equipo del
 * retraso, y la lista de pedidos que vale la pena revisar.
 *
 * Adaptador: `Infrastructure\Store\Delivery`.
 */
interface LateDeliveryLedger {
	/**
	 * Si ya hay alerta de retraso para el pedido y esa guía. Solo lectura.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres de la guía (`AskAboutDelivery::guide_key`).
	 */
	public function late_seen( int $order_id, string $key ): bool;

	/**
	 * Escribe la alerta del pedido y la guía dentro de la transacción en curso. Una sola por pedido y guía, también con dos procesos.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía.
	 * @return string `DeliveryLedger::FIRST` o `DeliveryLedger::SAME`.
	 */
	public function flag_late( int $order_id, string $key ): string;

	/**
	 * Pedidos del chat con pago verificado, sin revisión y sin recepción confirmada ni caso en la fila de la pregunta, que valen una
	 * lectura. `$due_of` recibe la lectura del pedido y decide. Más recientes primero, con límite de lecturas. Sin escrituras.
	 *
	 * @param int     $limit Máximo de pedidos (1 a 200).
	 * @param int     $days Antigüedad máxima de la fila, en días (1 a 60).
	 * @param Closure $due_of Recibe la lectura del pedido y devuelve si hay que revisarlo.
	 * @return list<int>
	 */
	public function late_candidates( int $limit, int $days, Closure $due_of ): array;
}

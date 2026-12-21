<?php
/**
 * Lectura del envío del checkout de la tienda, sin datos personales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Lo que el chat necesita saber del envío antes del pago: cuánto cuesta y si el destino cambió.
 * Nunca expone la dirección: solo una huella protegida del destino y la tarifa en centavos.
 * La tienda sigue siendo la autoridad de campos obligatorios, tarifas y totales.
 */
interface CheckoutData {
	/**
	 * Tarifa de envío vigente (con impuesto) y huella protegida del destino.
	 *
	 * @return array{cents:int,place:string}|null Null si la tienda no puede calcularla.
	 */
	public function shipping(): ?array;

	/**
	 * Última tarifa y destino ya vistos por esta sesión de compra.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 * @return array{cents:int,place:string}|null
	 */
	public function seen( string $session ): ?array;

	/**
	 * Guarda la tarifa y la huella del destino vistos por esta sesión.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 * @param int    $cents Tarifa de envío en centavos.
	 * @param string $place Huella protegida del destino.
	 */
	public function remember( string $session, int $cents, string $place ): void;

	/**
	 * Deja constancia, en el pedido pendiente de pago, de la tarifa que exige revisión. No guarda direcciones.
	 *
	 * @param int $order_id Pedido pendiente de pago.
	 * @param int $cents Tarifa de envío en centavos.
	 */
	public function hold( int $order_id, int $cents ): void;

	/**
	 * Indica si una persona autorizada liberó el pedido para esta tarifa exacta.
	 *
	 * @param int $order_id Pedido pendiente de pago.
	 * @param int $cents Tarifa de envío vigente en centavos.
	 */
	public function released( int $order_id, int $cents ): bool;
}

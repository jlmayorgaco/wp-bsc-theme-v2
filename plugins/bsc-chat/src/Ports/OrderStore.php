<?php
/**
 * Vínculo entre el checkout de la tienda y las reservas del chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\OrderLink;

/**
 * Las lecturas no escriben. Las escrituras de intento y vínculo son atómicas. Ninguna toca el inventario:
 * eso es de `BSC_Order_Stock`. Las marcas del pedido se graban solo por el CRUD de WooCommerce.
 */
interface OrderStore {
	public const WON   = 'won';
	public const SAME  = 'same';
	public const LOST  = 'lost';
	public const STALE = 'stale';

	public const READY = 'ready';
	public const MINE  = 'mine';
	public const BUSY  = 'busy';
	public const BOUND = 'bound';

	/**
	 * Enlace de compra que esta sesión aplicó, con su carrito, versión y líneas. Sin escrituras.
	 *
	 * @param string $session Huella de la sesión de tienda.
	 */
	public function intent( string $session ): ?OrderLink;

	/**
	 * Intención que sigue viva por un pedido pendiente de pago ya vinculado: el enlace se consumió al vincular, pero la
	 * sesión conoce el pedido (`order_awaiting_payment`) y sus marcas. Permite reemplazarlo si el carrito cambió. Sin escrituras.
	 *
	 * @param int    $order_id Pedido pendiente de pago de la sesión.
	 * @param string $session Huella de la sesión de tienda.
	 */
	public function pending_intent( int $order_id, string $session ): ?OrderLink;

	/**
	 * Situación del checkout del vínculo. Sin escrituras ni bloqueos.
	 * STALE: versión distinta, cancelado o vencido. BOUND: ya hay pedido. BUSY: otro intento en curso.
	 * MINE: el intento del propio vínculo. READY: se puede reservar.
	 *
	 * @param OrderLink $link Vínculo, con intento si ya se reservó.
	 */
	public function status( OrderLink $link ): string;

	/**
	 * Pedido ya vinculado a ese carrito y versión.
	 *
	 * @param OrderLink $link Vínculo.
	 */
	public function bound_order( OrderLink $link ): ?int;

	/**
	 * Pedido que lleva las marcas de ese carrito y versión, buscado por el CRUD de pedidos (HPOS). Solo devuelve el del
	 * intento indicado, el del dueño vigente del carrito o el ya vinculado: nunca el primero que aparezca.
	 *
	 * @param OrderLink $link Vínculo.
	 */
	public function marked_order( OrderLink $link ): ?int;

	/**
	 * Reserva el intento de checkout del carrito. WON: reservado ahora. SAME: el mismo intento ya lo tenía.
	 * LOST: otro intento vigente o pedido ya vinculado. STALE: versión distinta, cancelado o vencido.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function reserve( OrderLink $link ): string;

	/**
	 * Confirma la relación pedido-carrito del intento. BOUND: vinculado ahora. SAME: ya estaba vinculado a este pedido.
	 * LOST: el intento ya no es el vigente o el carrito tiene otro pedido.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 * @param int       $order_id Pedido guardado.
	 * @param string    $row_id Identificador de la fila nueva.
	 */
	public function bind( OrderLink $link, int $order_id, string $row_id ): string;

	/**
	 * Suspende los recordatorios pendientes del carrito cuando ya hay pedido vinculado.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function pending( OrderLink $link ): void;

	/**
	 * Libera únicamente el intento que corresponde a este vínculo y solo si aún no tiene pedido.
	 *
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function release( OrderLink $link ): void;

	/**
	 * Deshace el vínculo de un pedido cancelado o fallido: el carrito vuelve a cotizado, o vence si caducó o su hilo ya
	 * tiene otra cotización. Solo actúa si ese pedido es el vinculado.
	 *
	 * @param OrderLink $link Vínculo leído de las marcas.
	 * @param int       $order_id Pedido cerrado.
	 */
	public function undo( OrderLink $link, int $order_id ): bool;

	/**
	 * Devuelve a cotizado los carritos con un intento vencido y sin pedido. Libera solo esos intentos.
	 *
	 * @return int Carritos recuperados.
	 */
	public function recover_stale(): int;

	/**
	 * Indica si el pedido sigue admitiendo pago: pendiente o fallido y con `needs_payment()`. Solo así puede reutilizarse;
	 * nunca se reemplaza ni se cancela. Pagado, en proceso, en espera, completado o cancelado: no.
	 *
	 * @param int $order_id Pedido.
	 */
	public function payable( int $order_id ): bool;

	/**
	 * Graba las marcas privadas en el pedido sin guardarlo. El pedido lo guarda el checkout.
	 *
	 * @param object    $order Pedido de WooCommerce.
	 * @param OrderLink $link Vínculo con intento.
	 */
	public function stamp( object $order, OrderLink $link ): void;

	/**
	 * Lee las marcas del pedido. Null si no las tiene.
	 *
	 * @param object $order Pedido de WooCommerce.
	 * @param string $session Huella de la sesión de tienda actual.
	 */
	public function marks( object $order, string $session ): ?OrderLink;

	/**
	 * Quita las marcas de un pedido sin guardar.
	 *
	 * @param object $order Pedido de WooCommerce.
	 */
	public function unstamp( object $order ): void;
}

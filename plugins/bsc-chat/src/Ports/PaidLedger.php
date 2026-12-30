<?php
/**
 * Pedido pagado y su fila en el libro del chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Lo que `OnPaid` necesita del pedido de WooCommerce y de `bsc_chat_orders` y no tienen los puertos existentes.
 *
 * Adaptador: `Infrastructure\Store\WooPaid`.
 */
interface PaidLedger {
	/** La verificación quedó escrita ahora por esta llamada. */
	public const WON = 'won';
	/** La misma aprobación ya estaba verificada. */
	public const SAME = 'same';
	/** Había otra aprobación distinta verificada. */
	public const OTHER = 'other';
	/** No hay fila del pedido. */
	public const MISSING = 'missing';

	/**
	 * Relee el pedido de WooCommerce con el CRUD (nunca `post_meta`), sin escribir. Null si no existe.
	 *
	 * `paid_cents` es el monto que la pasarela aprobó para la transacción guardada, o null si el sitio no lo conserva.
	 * `cart_id`, `cart_version` y `thread_id` son las marcas privadas del pedido: vacías o cero si no las tiene.
	 *
	 * @param int $order_id Pedido.
	 * @return array{gateway:string,status:string,paid:bool,currency:string,total_cents:int,paid_cents:?int,transaction_id:string,approved_id:string,stock_review:bool,payment_review:bool,number:string,cart_id:string,cart_version:int,thread_id:string}|null
	 */
	public function order( int $order_id ): ?array;

	/**
	 * Instante Unix en que Wompi reportó `PENDING` para el pedido (PSE, Nequi, transferencia) y todavía no hay resultado; cero si no
	 * hay un cobro en curso. La pasarela borra la marca al llegar `APPROVED`, `DECLINED`, `VOIDED` o `ERROR`. Solo lectura.
	 *
	 * @param int $order_id Pedido.
	 */
	public function payment_in_progress( int $order_id ): int;

	/**
	 * Fila de `bsc_chat_orders` del pedido, con el equipo del hilo (cero si el hilo ya no existe). Solo lectura.
	 * `verified` es la huella hexadecimal de la aprobación verificada, o vacía.
	 *
	 * @param int $order_id Pedido.
	 * @return array{cart_id:string,cart_version:int,thread_id:string,team_id:int,verified:string,review:bool}|null
	 */
	public function row( int $order_id ): ?array;

	/**
	 * Escribe la huella de la aprobación solo si la fila aún no tiene ninguna (actualización condicional sobre la fila única
	 * del pedido), dentro de la transacción en curso. WON, SAME, OTHER o MISSING.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres.
	 */
	public function verify( int $order_id, string $key ): string;

	/**
	 * Marca el pedido para que una asesora lo revise: `requires_review` en la fila si existe y una nota en el pedido.
	 * Idempotente: repetir el mismo motivo no repite la nota.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo interno.
	 */
	public function review( int $order_id, string $reason ): void;

	/**
	 * Pedidos con fila sin verificar que vale la pena reintentar: `verified_payment_key IS NULL`, `requires_review=0`, fila de
	 * los últimos días y pedido que parece pagado con una transacción aprobada guardada. Los más recientes primero, con límite.
	 * Es solo un filtro barato para el barrido: `OnPaid::handle()` vuelve a validar todo. Sin escrituras.
	 *
	 * @param int $limit Máximo de pedidos.
	 * @param int $days Antigüedad máxima de la fila, en días.
	 * @return list<int> Pedidos.
	 */
	public function pending( int $limit, int $days ): array;
}

<?php
/**
 * Guía de despacho del pedido y marca de la última guía avisada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use Closure;

/**
 * Lo que `OnTracking` necesita del pedido de WooCommerce y de `bsc_chat_events` y no tienen los puertos existentes.
 *
 * Adaptador: `Infrastructure\Store\Tracking`.
 */
interface TrackingLedger {
	/** No había guía avisada antes. */
	public const FIRST = 'first';
	/** La última guía avisada era otra: esta es una corrección. */
	public const CHANGED = 'changed';
	/** La última guía avisada es esta misma. */
	public const SAME = 'same';

	/**
	 * Relee el pedido con el CRUD (nunca `post_meta`), sin escribir. Null si no existe.
	 *
	 * `kind`: `ship`, `pickup` (recogida o showroom) o `none` (sin línea de envío). `code` y `link` son lo guardado por Pedidos BSC,
	 * sin normalizar. `saved_at` es la marca Unix `_bsc_tracking_saved_at` o cero. `mail` indica que el correo del tema ya salió
	 * para esa misma guía. `thread_mark` es la marca privada `_bsc_chat_thread_id`.
	 *
	 * @param int $order_id Pedido.
	 * @return array{id:int,number:string,status:string,paid:bool,customer_id:int,kind:string,code:string,link:string,saved_at:int,mail:bool,case_open:bool,delivery_confirmed:bool,thread_mark:string}|null
	 */
	public function order( int $order_id ): ?array;

	/**
	 * Fila de `bsc_chat_orders` con el hilo, su equipo, su canal y el cliente de la identidad si está verificada. Solo lectura.
	 *
	 * @param int $order_id Pedido.
	 * @return array{thread_id:string,team_id:int,channel:string,review:bool,customer_id:?int}|null
	 */
	public function link( int $order_id ): ?array;

	/**
	 * Hilo de la identidad `account` verificada de un cliente (el más reciente). Solo lectura.
	 *
	 * @param int $customer_id Cliente de WooCommerce.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	public function account( int $customer_id ): ?array;

	/**
	 * Fija la última guía avisada del pedido dentro de la transacción en curso, con una escritura condicional por pedido.
	 * FIRST si no había ninguna, CHANGED si había otra distinta y SAME si ya era esta (también ante dos procesos a la vez).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres.
	 * @param string $thread_id Hilo que recibe el aviso.
	 */
	public function claim( int $order_id, string $key, string $thread_id ): string;

	/**
	 * Deja una huella terminal: este pedido, con esta guía, no se avisa ni se reintenta. Idempotente; el primer motivo gana.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $digest Resumen del código y el enlace guardados.
	 * @param string $reason Motivo corto (`a-z`).
	 */
	public function skip( int $order_id, string $digest, string $reason ): void;

	/**
	 * Pedidos con fila verificada del chat que valen un reintento: `key_of` devuelve la huella de la guía avisable o null; se
	 * descartan los que ya la tienen como última avisada o tienen huella terminal. Los más recientes primero, con límite de
	 * resultados y de lecturas de pedido por pasada. Sin escrituras.
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima de la fila, en días.
	 * @param Closure $key_of Recibe la lectura del pedido (`order()`) y devuelve su huella o null.
	 * @return list<int>
	 */
	public function pending( int $limit, int $days, Closure $key_of ): array;

	/**
	 * Nota interna del pedido. Secundaria: una falla no deshace el aviso.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota, sin el código completo.
	 */
	public function note( int $order_id, string $text ): void;

	/**
	 * Marca el pedido con una solicitud de cambio de dirección hecha por el chat: la bodega la ve y no despacha sin validarla.
	 * Guarda solo el instante y el número de la solicitud, nunca la dirección. Repetirla renueva el instante.
	 *
	 * @param int $order_id Pedido.
	 * @param int $at Instante Unix de la solicitud.
	 * @param int $request_id Solicitud del chat.
	 * @return bool True si el pedido existe y quedó marcado.
	 */
	public function mark_address_change( int $order_id, int $at, int $request_id ): bool;

	/**
	 * Quita la marca de cambio de dirección. Idempotente.
	 *
	 * @param int $order_id Pedido.
	 * @return bool True si el pedido existe y quedó sin marca.
	 */
	public function clear_address_change( int $order_id ): bool;

	/**
	 * La marca de cambio de dirección del pedido, o nulo si no la tiene.
	 *
	 * @param int $order_id Pedido.
	 * @return array{at:int,request:int}|null
	 */
	public function address_change( int $order_id ): ?array;

	/**
	 * Si el pedido tiene un caso de posventa abierto.
	 *
	 * @param int $order_id Pedido.
	 */
	public function case_open( int $order_id ): bool;
}

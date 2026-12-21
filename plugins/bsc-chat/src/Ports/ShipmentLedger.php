<?php
/**
 * Libro del despacho de un pedido: preparación, guía conciliada y revisión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use Closure;

/**
 * Lo que `PrepareShipment` necesita del almacenamiento. Todas las escrituras son condicionales e idempotentes.
 *
 * El estado del despacho solo avanza (`requested` → `issued` → `picked_up` → `in_transit` → `delivered`). Una guía queda fijada la
 * primera vez que se escribe: otra distinta no la reemplaza, devuelve `DIFFERENT`.
 */
interface ShipmentLedger {
	/** La fila se creó en esta llamada. */
	public const CREATED = 'created';
	/** La fila ya existía: otro intento o proceso la escribió. */
	public const EXISTS = 'exists';
	/** El estado avanzó en esta llamada. */
	public const ADVANCED = 'advanced';
	/** El evento es anterior o igual al estado guardado: no cambia nada. */
	public const STALE = 'stale';
	/** La guía del evento no es la guardada: no cambia nada. */
	public const DIFFERENT = 'different';
	/** No hay fila del pedido. */
	public const ABSENT = 'absent';

	/** Estados del despacho, en orden. */
	public const FLOW = array( 'requested', 'issued', 'picked_up', 'in_transit', 'delivered' );

	/**
	 * Hechos del pedido para decidir el despacho, solo lectura.
	 *
	 * @param int $order_id Pedido.
	 * @return array{id:int,status:string,kind:string,customer_id:int,thread_mark:string,method:string,paid:bool,cod_state:string,payment_review:bool,stock_review:bool,address_ok:bool,address_blocked:bool,case_open:bool,code:string,link:string,shipment:array<string,mixed>}|null
	 */
	public function ship_facts( int $order_id ): ?array;

	/**
	 * Hilo con titularidad comprobada (para dirigir las alertas del equipo), o null.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $facts Hechos del pedido.
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	public function owner( int $order_id, array $facts ): ?array;

	/**
	 * Fila del despacho.
	 *
	 * @param int $order_id Pedido.
	 * @return array{state:string,key:string}|null `key` es la huella de la guía fijada, o cadena vacía.
	 */
	public function ship_row( int $order_id ): ?array;

	/**
	 * Crea la solicitud de guía, una sola por pedido.
	 *
	 * @param int         $order_id Pedido.
	 * @param string|null $thread_id Hilo del pedido, si lo hay.
	 * @return string CREATED o EXISTS.
	 */
	public function ship_request( int $order_id, ?string $thread_id ): string;

	/**
	 * Avanza el estado con una escritura condicional y fija la guía si aún no había una.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $state Estado de `FLOW`.
	 * @param string $key Huella hexadecimal de 64 caracteres de la guía.
	 * @return string ADVANCED, EXISTS (mismo estado), STALE, DIFFERENT (otra guía) o ABSENT.
	 */
	public function ship_advance( int $order_id, string $state, string $key ): string;

	/**
	 * Registra un motivo de revisión, una sola vez por pedido y motivo.
	 *
	 * @param int         $order_id Pedido.
	 * @param string      $reason Motivo (`a-z0-9_`).
	 * @param string|null $thread_id Hilo del pedido, si lo hay.
	 * @return string CREATED o EXISTS.
	 */
	public function ship_review( int $order_id, string $reason, ?string $thread_id ): string;

	/**
	 * Marca el pedido con un caso abierto (la marca de `OnTracking::promotions_suspended()`).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo.
	 */
	public function mark_case( int $order_id, string $reason ): bool;

	/**
	 * Nota privada del pedido, sin datos personales.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota.
	 */
	public function note( int $order_id, string $text ): void;

	/**
	 * Pedidos del chat sin solicitud de despacho que valen una lectura.
	 *
	 * @param int     $limit Máximo de pedidos.
	 * @param int     $days Antigüedad máxima, en días.
	 * @param Closure $due_of Recibe los hechos del pedido y decide si toca preparar.
	 * @return list<int>
	 */
	public function ship_candidates( int $limit, int $days, Closure $due_of ): array;

	/**
	 * Pedidos con despacho abierto (aún no entregado) para conciliar.
	 *
	 * @param int $limit Máximo de pedidos.
	 * @return list<int>
	 */
	public function ship_open( int $limit ): array;
}

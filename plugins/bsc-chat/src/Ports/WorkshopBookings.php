<?php
/**
 * Reserva de taller por carrito y estado de sus cupos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Lo que la reserva de un taller necesita del módulo Talleres. La autoridad de cupos sigue allí: este puerto solo pide, lee y
 * deja marcas del chat; nunca escribe filas de reservas ni toca recordatorios.
 *
 * Adaptador: `Infrastructure\Store\WorkshopCheckout`.
 */
interface WorkshopBookings {
	/** El cupo entró al carrito. Un carrito no aparta cupos: solo el pedido lo hace. */
	public const CART = 'cart';
	/** Ya no caben las personas pedidas. */
	public const FULL = 'full';
	/** El taller o el horario ya no se ofrecen. */
	public const CLOSED = 'closed';
	/** Falló la tienda. */
	public const FAILED = 'failed';

	/** La reserva espera el pago. */
	public const PENDING = 'pending';
	/** Talleres confirmó el cupo. */
	public const CONFIRMED = 'confirmed';
	/** El cupo se liberó. */
	public const CANCELLED = 'cancelled';
	/** Talleres no tiene fila para esa línea. */
	public const MISSING = 'missing';

	/**
	 * Pide a Talleres añadir las plazas al carrito de la sesión de tienda y recuerda el hilo para el pedido.
	 *
	 * @param string $thread_id Hilo del chat.
	 * @param int    $team_id Equipo del hilo.
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @param int    $seats Personas.
	 * @return string CART, FULL, CLOSED o FAILED.
	 */
	public function add( string $thread_id, int $team_id, int $workshop_id, string $slot_key, int $seats ): string;

	/** La clienta ya aceptó los términos del taller en esta sesión (los acepta ella en el carrito). */
	public function terms_accepted(): bool;

	/** Política de cupos vigente de Talleres, tal cual está publicada. */
	public function policy(): string;

	/**
	 * Lee un pedido sin escribir. Solo describe las líneas de taller: los productos físicos se cuentan aparte y nunca entran en
	 * las líneas. Null si el pedido no existe.
	 *
	 * `paid` lo dice la regla de Talleres (`bsc_workshops_order_is_paid`). `state` de cada línea sale de la fila de Talleres de ese
	 * pedido, taller y horario: un cupo vigente exige que la fila cubra todas las personas de la línea. `hold_until` es cero si la
	 * reserva no vence.
	 *
	 * @param int $order_id Pedido.
	 * @return array{number:string,paid:bool,status:string,thread_id:string,team_id:int,physical:int,lines:list<array{workshop_id:int,slot_key:string,seats:int,title:string,label:string,start:int,state:string,hold_until:int}>}|null
	 */
	public function order( int $order_id ): ?array;

	/**
	 * Reclama una marca de aviso del pedido, serializada con la sincronización de Talleres. Solo una llamada obtiene verdadero
	 * para la misma clave.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella del aviso.
	 */
	public function claim_notice( int $order_id, string $key ): bool;

	/**
	 * Devuelve una marca reclamada cuando el aviso no pudo salir.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella del aviso.
	 */
	public function release_notice( int $order_id, string $key ): void;

	/**
	 * Marca el pedido para una asesora: nota única por motivo.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo interno.
	 */
	public function review( int $order_id, string $reason ): void;
}

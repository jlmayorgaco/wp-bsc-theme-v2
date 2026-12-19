<?php
/**
 * Seguimiento de la entrega de un pedido: pregunta, respuesta y caso.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use Closure;

/**
 * Lo que `AskAboutDelivery`, `RecordDeliveryReply` y `OpenIssue` necesitan del pedido de WooCommerce y de `bsc_chat_events`.
 *
 * Una fila por pedido guarda el ciclo de la pregunta (`asked`, `received`, `issue`) y otra por pedido y motivo guarda cada caso.
 * La marca de caso abierto del pedido es la misma que consulta `OnTracking::promotions_suspended()`: aquí no se duplica la regla.
 *
 * Adaptador: `Infrastructure\Store\Delivery`.
 */
interface DeliveryLedger {
	/** La pregunta de entrega salió y espera respuesta. */
	public const ASKED = 'asked';
	/** La clienta, o una asesora en su nombre, confirmó la recepción. */
	public const RECEIVED = 'received';
	/** Hay una novedad abierta: la revisión prevalece. */
	public const ISSUE = 'issue';

	/** La fila no existía y ahora la escribió esta llamada. */
	public const FIRST = 'first';
	/** La fila ya existía: la llamada no cambió nada. */
	public const SAME = 'same';
	/** Esta llamada movió la fila al estado pedido. */
	public const CHANGED = 'changed';
	/** La fila está en otro estado desde el que no se puede pasar al pedido. */
	public const CONFLICT = 'conflict';
	/** No hay fila del pedido. */
	public const MISSING = 'missing';

	/**
	 * Relee el pedido con el CRUD, sin escribir. Misma forma que `TrackingLedger::order()`. Null si no existe.
	 *
	 * @param int $order_id Pedido.
	 * @return array{id:int,number:string,status:string,paid:bool,customer_id:int,kind:string,code:string,link:string,saved_at:int,mail:bool,case_open:bool,delivery_confirmed:bool,thread_mark:string}|null
	 */
	public function order( int $order_id ): ?array;

	/**
	 * Hilo con titularidad comprobada sobre el pedido, o null. La fila del chat y la marca privada del pedido deben apuntar al mismo
	 * hilo, sin revisión de pago, y con el mismo cliente si ambos lo tienen; sin fila, una identidad `account` verificada del cliente
	 * del pedido. Un código, un correo o un teléfono no son prueba.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido (`order()`).
	 * @return array{thread_id:string,team_id:int,channel:string}|null
	 */
	public function owner( int $order_id, array $order ): ?array;

	/**
	 * Fila del ciclo de pregunta del pedido. Con `$lock` es una lectura con bloqueo, que ve lo último confirmado.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $lock Si bloquea la fila hasta el final de la transacción.
	 * @return array{state:string,thread_id:string,key:string}|null `key` es la huella de la guía que se tenía al preguntar.
	 */
	public function row( int $order_id, bool $lock = false ): ?array;

	/**
	 * Escribe la fila `asked` del pedido dentro de la transacción en curso. Una sola por pedido y de por vida.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella hexadecimal de 64 caracteres de la guía vigente.
	 * @param string $thread_id Hilo que recibe la pregunta.
	 * @return string FIRST o SAME (también ante dos procesos a la vez).
	 */
	public function ask( int $order_id, string $key, string $thread_id ): string;

	/**
	 * Mueve la fila a `received` (desde `asked`) o a `issue` (desde `asked` o `received`). Nunca de `issue` a `received`.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $state RECEIVED o ISSUE.
	 * @param int    $actor_id Asesora que lo registra, o cero si fue la clienta.
	 * @return string CHANGED, SAME, CONFLICT o MISSING.
	 */
	public function answer( int $order_id, string $state, int $actor_id ): string;

	/**
	 * Escribe el caso del pedido y el motivo dentro de la transacción en curso.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo (`a-z_`).
	 * @param string $thread_id Hilo del caso.
	 * @param int    $actor_id Responsable si ya hay una asesora, o cero.
	 * @return string FIRST o SAME.
	 */
	public function claim_case( int $order_id, string $reason, string $thread_id, int $actor_id ): string;

	/**
	 * Marca el pedido con un caso abierto (la marca que lee `OnTracking::promotions_suspended()`). Idempotente.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo (`a-z0-9_`).
	 * @return bool True si el pedido existe y quedó marcado.
	 */
	public function mark_case( int $order_id, string $reason ): bool;

	/**
	 * Guarda en el pedido la confirmación de recepción con su origen y fecha. No sobrescribe una confirmación anterior.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $origin Origen (`customer_chat` o `advisor`).
	 * @param int    $at Marca Unix de la confirmación.
	 * @return bool True si el pedido quedó con una confirmación.
	 */
	public function confirm( int $order_id, string $origin, int $at ): bool;

	/**
	 * Confirmación de recepción guardada en el pedido, o null si no hay.
	 *
	 * @param int $order_id Pedido.
	 * @return array{at:string,origin:string}|null `at` en ISO 8601 UTC; `origin` es `customer_chat` o `advisor`.
	 */
	public function confirmation( int $order_id ): ?array;

	/**
	 * Nota interna del pedido. Secundaria: una falla no deshace el registro.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Nota.
	 */
	public function note( int $order_id, string $text ): void;

	/**
	 * Pedidos con fila verificada del chat y sin fila de pregunta que valen una lectura. `due_of` decide si ya toca preguntar.
	 * Más recientes primero, con límite de resultados y de lecturas por pasada. Sin escrituras.
	 *
	 * @param int     $limit Máximo de pedidos (1 a 200).
	 * @param int     $days Antigüedad máxima de la fila, en días (1 a 60).
	 * @param Closure $due_of Recibe la lectura del pedido y devuelve si toca preguntar.
	 * @return list<int>
	 */
	public function candidates( int $limit, int $days, Closure $due_of ): array;
}

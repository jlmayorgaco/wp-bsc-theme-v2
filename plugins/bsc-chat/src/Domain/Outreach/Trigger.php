<?php
/**
 * Contrato de un disparador por comportamiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

/**
 * Un disparador mira los hechos ya normalizados de UNA persona y responde qué contactos corresponden, sin escribir ni leer nada.
 *
 * Una persona normalizada trae:
 *  - `thread_id` (UUID), `customer_id` (int positivo);
 *  - `purchases`: lista ascendente por `paid_at` de `{order_id:int,paid_at:int}` (solo compras con pago confirmado, SALE05);
 *  - `last_inbound_at`: último mensaje de la clienta (UTC) o null;
 *  - `asked`: última consulta o cotización `{id:string,at:int}` o null;
 *  - `points`: `{balance:int,expires_at:int}` o null;
 *  - `assigned`: el hilo está con una asesora; `open_issue`: hay un reclamo abierto.
 *
 * Cada acierto (`hit`) es un HECHO con identificador estable (`fact`): el mismo hecho produce siempre el mismo trabajo, así que
 * evaluarlo dos veces no agenda dos contactos. Un acierto con `live` en falso sigue devolviéndose (con su `reason`) para que el
 * evaluador pueda cancelar el trabajo ya agendado cuando el hecho dejó de valer (compró, ya no hay puntos, se cerró la ventana).
 */
interface Trigger {
	/** Pasados estos segundos desde su fecha, un hecho se da por vencido y ya no se contacta (7 días). */
	public const STALE = 604800;

	/** Identificador corto y estable del disparador. */
	public function kind(): string;

	/**
	 * Hechos de la persona para este disparador.
	 *
	 * @param array<string,mixed> $person Persona normalizada.
	 * @param int                 $now Instante UTC.
	 * @return list<array{fact:string,live:bool,due_at:int,reason:string}> `due_at` en UTC y dentro del horario permitido; `reason` vacío si `live`.
	 */
	public function hits( array $person, int $now ): array;
}

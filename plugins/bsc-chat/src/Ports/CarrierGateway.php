<?php
/**
 * Contrato de transportadora: consulta, emisión, cancelación y conciliación de guías.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/**
 * Lo que el chat necesita de una transportadora, con clave idempotente en cada operación que escribe.
 *
 * Ninguna implementación real existe todavía (Envía e Interrapidísimo están por confirmar). El adaptador de ensayo es
 * `Infrastructure\Store\CarrierSandbox`, que no usa red. El ingreso manual de la guía en Pedidos BSC sigue siendo la vía vigente.
 *
 * Reglas del contrato, que todo adaptador debe cumplir:
 *
 * 1. **Todas las operaciones devuelven la misma forma** (ver `@return`). Ninguna lanza por un fallo del proveedor: el fallo es un `status`.
 * 2. **Idempotencia.** La misma clave con el mismo envío devuelve `replayed` con la misma guía, sin emitir otra. La misma clave con
 *    otro envío (u otra guía al cancelar) devuelve `conflict` y no escribe.
 * 3. **Resultado incierto.** Si la llamada agotó el tiempo sin respuesta, el estado es `uncertain`. Mientras una emisión o una
 *    cancelación esté incierta, el pedido (o la guía) queda bloqueado: cualquier otra emisión o cancelación devuelve `blocked`, también
 *    con la misma clave. Solo `reconcile` lo libera. Nunca se reintenta a ciegas.
 * 4. **Una guía vigente por pedido.** Emitir de nuevo para un pedido con guía vigente devuelve `rejected` con motivo `duplicate_order`
 *    y la guía existente. Se puede volver a emitir tras cancelarla.
 * 5. **Cancelar solo antes de la recogida.** Con la guía ya recogida o más adelante, `not_cancellable`.
 * 6. **Sin datos personales en la respuesta.** Nombre, teléfono y dirección viajan hacia la transportadora y nunca vuelven en el resultado.
 * 7. **Una integración de ensayo no se presenta como activa.** `live()` es falso en el ensayo; solo un adaptador contra el servicio real
 *    y con contrato confirmado puede devolver verdadero.
 */
interface CarrierGateway {
	/** Guía emitida por esta llamada. */
	public const ISSUED = 'issued';
	/** Misma clave y mismo envío o guía: se devuelve el resultado anterior. */
	public const REPLAYED = 'replayed';
	/** Misma clave con otro contenido. No escribe. */
	public const CONFLICT = 'conflict';
	/** Hay una operación incierta sobre el pedido o la guía. No escribe hasta conciliar. */
	public const BLOCKED = 'blocked';
	/** La transportadora o el contrato lo rechazan por una causa cierta (`reason`). Reintentar igual no sirve. */
	public const REJECTED = 'rejected';
	/** Sin respuesta o con respuesta perdida: puede haberse aplicado o no. Solo `reconcile` lo resuelve. */
	public const UNCERTAIN = 'uncertain';
	/** Falla cierta antes de procesar nada: reintentar con la misma clave es seguro. */
	public const UNAVAILABLE = 'unavailable';
	/** La guía o la clave no existen. */
	public const NOT_FOUND = 'not_found';
	/** Consulta resuelta. */
	public const FOUND = 'found';
	/** Guía cancelada por esta llamada. */
	public const CANCELLED = 'cancelled';
	/** La guía ya estaba cancelada por otra clave. */
	public const ALREADY_CANCELLED = 'already_cancelled';
	/** La guía ya salió de la bodega. */
	public const NOT_CANCELLABLE = 'not_cancellable';

	/** Estado de la guía: emitida. */
	public const STATE_ISSUED = 'issued';
	/** Estado de la guía: recogida por la transportadora. */
	public const STATE_PICKED_UP = 'picked_up';
	/** Estado de la guía: en tránsito. */
	public const STATE_IN_TRANSIT = 'in_transit';
	/** Estado de la guía: entregada según la transportadora. No confirma la entrega (la confirma la clienta). */
	public const STATE_DELIVERED = 'delivered';
	/** Estado de la guía: cancelada. */
	public const STATE_CANCELLED = 'cancelled';

	/**
	 * Clave corta de la transportadora (`envia`, `interrapidisimo`, `sandbox`).
	 */
	public function key(): string;

	/**
	 * Verdadero solo si el adaptador habla con el servicio real. El ensayo devuelve siempre falso.
	 */
	public function live(): bool;

	/**
	 * Consulta una guía. Solo lectura: se puede repetir sin riesgo.
	 *
	 * @param string $guide Código de guía.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function query( string $guide ): array;

	/**
	 * Emite una guía.
	 *
	 * Envío: `order_id` (int > 0), `city_code` (DANE de 5 dígitos), `recipient_name`, `phone` (10 dígitos), `address`, `declared_value`
	 * (COP entero), `weight_grams`, `pieces`, `cod_amount` (COP entero, 0 si no es contraentrega). No se aceptan otros campos.
	 *
	 * @param string              $idempotency_key Clave del intento (`A-Za-z0-9:_-`, 8 a 64). Se reutiliza solo para repetir el mismo envío.
	 * @param array<string,mixed> $shipment Datos del envío.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function issue( string $idempotency_key, array $shipment ): array;

	/**
	 * Cancela una guía que aún no fue recogida.
	 *
	 * @param string $idempotency_key Clave del intento de cancelación.
	 * @param string $guide Código de guía.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function cancel( string $idempotency_key, string $guide ): array;

	/**
	 * Resuelve un intento incierto (emisión o cancelación) con su clave. Si se había aplicado devuelve el resultado real y libera el
	 * bloqueo; si no, devuelve `not_found` con motivo `not_processed`, libera el bloqueo y la clave queda disponible. Sobre un intento
	 * ya resuelto devuelve su resultado como `replayed`. Si el servicio no responde, `unavailable` y el bloqueo sigue.
	 *
	 * @param string $idempotency_key Clave del intento incierto.
	 * @return array{status:string,reason:string,carrier:string,guide:string,link:string,state:string}
	 */
	public function reconcile( string $idempotency_key ): array;
}

<?php
/**
 * Lectura del origen de una recuperación: cotización, carrito o pago.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Lo que `RecoverCart` necesita de la tienda y del libro del chat. Solo lecturas y una marca de «ya recordado». */
interface RecoverySource {
	/**
	 * Relee del servidor el estado actual del hilo. Nulo si no hay nada que recuperar.
	 *
	 * Claves: `cart` (la cotización guardada, `Domain\Sales\Cart`, o nulo), `wanted_at` (instante UTC que la clienta pidió para
	 * que se le recuerde la cotización, o cero), `abandoned_at` (última actividad del carrito o intento, o cero), `expires_at`
	 * (vigencia de la cotización, UTC), `order_id` (pedido ligado al carrito, o cero), `person` (clave seudónima de 64 hex),
	 * `aliases` (hasta cuatro claves equivalentes), `email`, `user_id`, `origin_at` (UTC, origen del motivo) y `origin_order_id`.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $thread_id Hilo.
	 * @return array<string,mixed>|null
	 */
	public function candidate( array $scope, string $thread_id ): ?array;

	/**
	 * Si ya se recordó ese motivo para esa versión de la cotización (un recordatorio por motivo).
	 *
	 * @param string $cart_id Cotización.
	 * @param int    $version Versión.
	 * @param string $kind `quote` o `cart`.
	 */
	public function reminded( string $cart_id, int $version, string $kind ): bool;

	/**
	 * Deja constancia de que salió, o pudo salir, el recordatorio de ese motivo. Idempotente.
	 *
	 * @param string $cart_id Cotización.
	 * @param int    $version Versión.
	 * @param string $kind `quote` o `cart`.
	 */
	public function mark_reminded( string $cart_id, int $version, string $kind ): void;

	/**
	 * Enlace HTTPS de la cotización para retomarla (SALE02/SALE03), o nulo si no se pudo preparar. Se pide solo cuando ya hay
	 * reserva de contacto, para no dejar enlaces vivos de envíos que no salen.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $thread_id Hilo.
	 * @param string                                     $cart_id Cotización.
	 * @param int                                        $version Versión.
	 */
	public function link( array $scope, string $thread_id, string $cart_id, int $version ): ?string;
}

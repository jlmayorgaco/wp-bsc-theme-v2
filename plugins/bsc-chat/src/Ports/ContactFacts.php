<?php
/**
 * Condiciones vigentes de una persona para un contacto comercial.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Lectura de evidencia hecha por el servidor justo antes de salir. Nunca la aporta el modelo ni el cliente. */
interface ContactFacts {
	/**
	 * Lee permiso, baja, compra posterior e incidencia de la persona.
	 *
	 * Claves obligatorias, todas booleanas estrictas: `authorized` (autorización efectiva para ese canal y motivo),
	 * `withdrawn` (baja vigente), `purchased` (hubo una compra DESPUÉS de `$subject['origin_at']`) e `issue_open`
	 * (incidencia abierta, p. ej. `OnTracking::promotions_suspended`). Una clave ausente o no booleana se trata como bloqueo.
	 *
	 * `$subject` trae lo que hace falta para decidir sin adivinar: `email` (normalizado, en minúsculas), `user_id` (cuenta de
	 * la tienda o 0), `origin_at` (instante UTC del origen del motivo: última actualización del carrito o compra del pedido
	 * de origen), `origin_order_id` (pedido de origen o 0) y `aliases` (claves de persona equivalentes). La persona se
	 * identifica primero por la cuenta y después por el correo de facturación: una invitada que se registra tiene otra clave
	 * `$person`, pero el correo y los alias permiten reconocerla.
	 *
	 * @param string              $purpose Motivo comercial: `cart`, `repurchase` o `inactive`.
	 * @param string              $person Clave seudónima de la persona (HMAC), sin correo ni teléfono.
	 * @param string              $channel Canal que quiere contactar.
	 * @param array<string,mixed> $subject Correo, cuenta, instante y pedido de origen y alias.
	 * @return array<string,mixed>
	 */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array;
}

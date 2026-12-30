<?php
/**
 * Registro de canje de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Sales\RedeemableLink;
use DateTimeImmutable;
use SensitiveParameter;

/** Solo la implementación SQL decide quién gana un canje; las lecturas no modifican nada. */
interface RedeemLinks {
	public const WON  = 'won';
	public const SAME = 'same';
	public const LOST = 'lost';

	/**
	 * Busca por digest sin bloquear ni cambiar estado. Devuelve null si no existe.
	 *
	 * @param string $token Secreto recibido del navegador.
	 */
	public function find( #[SensitiveParameter] string $token ): ?RedeemableLink;

	/**
	 * Transición atómica shared a claimed. La misma sesión puede recuperar un reclamo vencido.
	 *
	 * @param string            $id Enlace.
	 * @param string            $session Huella de la sesión de tienda.
	 * @param DateTimeImmutable $now Instante UTC.
	 * @return string WON, SAME o LOST.
	 */
	public function claim( string $id, string $session, DateTimeImmutable $now ): string;

	/**
	 * Marca el canje como aplicado. Solo la sesión que lo reclamó puede hacerlo.
	 *
	 * @param string            $id Enlace.
	 * @param string            $session Huella de sesión.
	 * @param DateTimeImmutable $now Instante UTC.
	 */
	public function complete( string $id, string $session, DateTimeImmutable $now ): void;

	/**
	 * Devuelve el enlace a shared tras un fallo, solo si seguía reclamado por esa sesión.
	 *
	 * @param string $id Enlace.
	 * @param string $session Huella de sesión.
	 */
	public function release( string $id, string $session ): void;
}

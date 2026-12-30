<?php
/**
 * Fuente de autorización actual.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Consulta de permisos y pertenencia para cada operación. */
interface TeamAccess {
	/**
	 * Verifica que la sesión de la persona siga vigente.
	 *
	 * @param int $user_id ID de usuario.
	 */
	public function session_active( int $user_id ): bool;

	/**
	 * Consulta la membresía en el ámbito completo.
	 *
	 * @param int    $user_id ID de usuario.
	 * @param int    $account Cuenta del canal.
	 * @param int    $team Equipo responsable.
	 * @param string $channel Canal de origen.
	 */
	public function member( int $user_id, int $account, int $team, string $channel ): bool;

	/**
	 * Comprueba el permiso actual en WordPress.
	 *
	 * @param int    $user_id ID de usuario.
	 * @param string $capability Permiso exigido.
	 */
	public function capable( int $user_id, string $capability ): bool;
}

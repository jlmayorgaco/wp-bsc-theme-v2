<?php
/**
 * Autorización por ámbito y adaptador de sesión WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Ports\TeamAccess;
use Closure;

/** Aplica autorización por sesión, equipo, cuenta, canal y responsable. */
final class TeamPolicy {
	/**
	 * Inyecta la fuente de autorización vigente.
	 *
	 * @param TeamAccess $access Acceso a permisos y sesiones.
	 */
	public function __construct( private readonly TeamAccess $access ) {}

	/**
	 * Usa permisos y sesiones del WordPress activo.
	 *
	 * @param callable(int,int,int,string):bool $membership Consulta de pertenencia del lado del servidor.
	 */
	public static function wordpress( callable $membership ): self {
		return new self(
			new class( $membership ) implements TeamAccess {
				/**
				 * Resolutor de pertenencia de confianza.
				 *
				 * @var Closure(int,int,int,string):bool
				 */
				private Closure $membership;

				/**
				 * Recibe el resolutor de membresía.
				 *
				 * @param callable(int,int,int,string):bool $membership Consulta de pertenencia del lado del servidor.
				 */
				public function __construct( callable $membership ) {
					$this->membership = Closure::fromCallable( $membership );
				}

				/**
				 * Verifica que la sesión de la persona siga vigente.
				 *
				 * @param int $user_id ID de usuario.
				 */
				public function session_active( int $user_id ): bool {
					if ( ! function_exists( 'get_current_user_id' ) || ! function_exists( 'wp_get_session_token' ) ||
						! class_exists( 'WP_Session_Tokens' ) || $user_id < 1 || get_current_user_id() !== $user_id ) {
						return false;
					}
					$token = wp_get_session_token();
					return '' !== $token && \WP_Session_Tokens::get_instance( $user_id )->verify( $token );
				}

				/**
				 * Consulta la membresía en el ámbito completo.
				 *
				 * @param int    $user_id ID de usuario.
				 * @param int    $account Cuenta del canal.
				 * @param int    $team Equipo responsable.
				 * @param string $channel Canal de origen.
				 */
				public function member( int $user_id, int $account, int $team, string $channel ): bool {
					return true === ( $this->membership )( $user_id, $account, $team, $channel );
				}

				/**
				 * Comprueba el permiso actual en WordPress.
				 *
				 * @param int    $user_id ID de usuario.
				 * @param string $capability Permiso exigido.
				 */
				public function capable( int $user_id, string $capability ): bool {
					return Capabilities::known( $capability ) && function_exists( 'user_can' ) && user_can( $user_id, $capability );
				}
			}
		);
	}

	/**
	 * Si la persona tiene la capacidad, sin mirar ningún objeto (SEC05: el permiso se decide antes de buscar el objeto).
	 *
	 * @param int    $user Usuario.
	 * @param string $capability Permiso exigido.
	 */
	public function holds( int $user, string $capability ): bool {
		return $user > 0 && Capabilities::known( $capability ) && $this->access->capable( $user, $capability );
	}

	/**
	 * Evalúa el ámbito y responsable del objeto leído desde el servidor.
	 *
	 * @param int      $user Usuario activo.
	 * @param string   $capability Permiso exigido.
	 * @param int      $account Cuenta del canal.
	 * @param int      $team Equipo responsable.
	 * @param string   $channel Canal de origen.
	 * @param int|null $assignee Responsable vigente, si existe.
	 */
	public function allows( int $user, string $capability, int $account, int $team, string $channel, ?int $assignee ): bool {
		if ( $user < 1 || $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ||
			( null !== $assignee && $assignee < 1 ) || ! Capabilities::known( $capability ) ||
			! $this->access->session_active( $user ) ||
			! $this->access->member( $user, $account, $team, $channel ) ||
			! $this->access->capable( $user, $capability ) ) {
			return false;
		}
		if ( 'bsc_chat_read' === $capability && null !== $assignee && $user !== $assignee ) {
			return $this->access->capable( $user, 'bsc_chat_assign' );
		}
		if ( in_array( $capability, array( 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders' ), true ) ) {
			return $user === $assignee;
		}
		return true;
	}

	/**
	 * Permite tomar un chat disponible antes de tener permiso para responder.
	 *
	 * @param int      $user Usuario activo.
	 * @param int      $account Cuenta de la conversación.
	 * @param int      $team Equipo responsable.
	 * @param string   $channel Canal de origen.
	 * @param string   $state Estado leído del repositorio.
	 * @param int|null $assignee Responsable vigente.
	 */
	public function can_take( int $user, int $account, int $team, string $channel, string $state, ?int $assignee ): bool {
		return null === $assignee && in_array( $state, array( 'waiting', 'bot' ), true ) &&
			$this->allows( $user, 'bsc_chat_read', $account, $team, $channel, null ) &&
			$this->access->capable( $user, 'bsc_chat_reply' );
	}

	/**
	 * Comprueba al supervisor y a la persona que recibe el chat.
	 *
	 * @param int    $user Usuario activo.
	 * @param int    $target Nuevo responsable.
	 * @param int    $account Cuenta del canal.
	 * @param int    $team Equipo responsable.
	 * @param string $channel Canal de origen.
	 */
	public function can_assign( int $user, int $target, int $account, int $team, string $channel ): bool {
		return $target > 0 &&
			$this->allows( $user, 'bsc_chat_assign', $account, $team, $channel, null ) &&
			$this->access->member( $target, $account, $team, $channel ) &&
			$this->access->capable( $target, 'bsc_chat_read' ) &&
			$this->access->capable( $target, 'bsc_chat_reply' );
	}
}

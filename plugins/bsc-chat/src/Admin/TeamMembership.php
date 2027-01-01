<?php
/**
 * Pertenencia explícita de cada persona al equipo de Chat BSC (OPS10, QA07-H03).
 *
 * La pertenencia es una opción de usuario de WordPress por sitio. Sin asignación no hay equipo: tener permisos del chat
 * no basta. La transición desde el equipo único implícito ocurre una sola vez, en la instalación explícita.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use Closure;

/** Lee, siembra y edita la asignación persona a equipo. */
final class TeamMembership {
	/** Opción de usuario con el equipo asignado. */
	public const OPTION = 'bsc_chat_team_id';

	/** Opción del sitio que marca la transición ya hecha: la siembra no se repite ni revive una baja. */
	public const SEEDED = 'bsc_chat_team_seeded';

	/** Nombre del nonce del formulario de perfil. */
	private const NONCE = 'bsc_chat_team_nonce';

	/**
	 * Equipo al que se asigna desde el perfil.
	 *
	 * @var int
	 */
	private static int $team = 0;

	/**
	 * Aviso de que una persona dejó el equipo: (usuario) => void.
	 *
	 * @var Closure|null
	 */
	private static ?Closure $removed = null;

	/**
	 * Si el valor guardado asigna a ese equipo. Vacío, ausente u otro equipo no asignan.
	 *
	 * @param mixed $assigned Valor de la opción de usuario.
	 * @param int   $team Equipo consultado.
	 */
	public static function belongs( mixed $assigned, int $team ): bool {
		return $team > 0 && ( $assigned === $team || $assigned === (string) $team );
	}

	/**
	 * Transición única: asigna al equipo operativo a quien hoy ya tiene permiso de lectura y no tiene asignación.
	 * Respeta las asignaciones existentes. Sin nadie con permiso no marca nada, para que una instalación posterior lo haga.
	 *
	 * @param int $team Equipo operativo.
	 * @return int Personas asignadas en esta llamada.
	 */
	public static function seed( int $team ): int {
		foreach ( array( 'get_users', 'get_user_option', 'update_user_option', 'get_option', 'update_option' ) as $needed ) {
			if ( ! function_exists( $needed ) ) {
				return 0;
			}
		}
		if ( $team < 1 || '1' === get_option( self::SEEDED ) ) {
			return 0;
		}
		$holders = get_users(
			array(
				'capability' => 'bsc_chat_read',
				'fields'     => 'ID',
			)
		);
		$done    = 0;
		foreach ( $holders as $id ) {
			if ( false === get_user_option( self::OPTION, (int) $id ) ) {
				update_user_option( (int) $id, self::OPTION, $team );
				++$done;
			}
		}
		if ( array() !== $holders ) {
			update_option( self::SEEDED, '1', false );
		}
		return $done;
	}

	/**
	 * Si la pertenencia ya se exige pero la transición única aún no se hizo: nadie figura en el equipo todavía, así que
	 * esa ausencia no prueba una baja.
	 */
	public static function pending(): bool {
		return function_exists( 'get_user_option' ) && function_exists( 'get_option' ) && '1' !== get_option( self::SEEDED );
	}

	/**
	 * Asigna o retira a una persona. Retirar solo cambia la asignación de ese equipo, nunca la de otro.
	 *
	 * La baja se guarda como `0` en la clave del sitio, no se borra: `get_user_option` usa la clave sin prefijo como
	 * respaldo, y borrar solo la del sitio dejaría dentro a quien se dio de alta por esa vía.
	 *
	 * @param int  $user Persona.
	 * @param int  $team Equipo.
	 * @param bool $member Si debe pertenecer.
	 * @return bool Verdadero si salió del equipo en esta llamada.
	 */
	public static function assign( int $user, int $team, bool $member ): bool {
		if ( $user < 1 || $team < 1 ) {
			return false;
		}
		if ( $member ) {
			update_user_option( $user, self::OPTION, $team );
			return false;
		}
		if ( ! self::belongs( get_user_option( self::OPTION, $user ), $team ) ) {
			return false;
		}
		update_user_option( $user, self::OPTION, 0 );
		return true;
	}

	/**
	 * Añade la casilla de pertenencia al perfil de usuario.
	 *
	 * @param int     $team Equipo operativo.
	 * @param Closure $removed Se llama al retirar a alguien: (usuario) => void.
	 */
	public static function register( int $team, Closure $removed ): void {
		self::$team    = $team;
		self::$removed = $removed;
		add_action( 'show_user_profile', array( self::class, 'render' ), 10, 1 );
		add_action( 'edit_user_profile', array( self::class, 'render' ), 10, 1 );
		add_action( 'personal_options_update', array( self::class, 'save' ), 10, 1 );
		add_action( 'edit_user_profile_update', array( self::class, 'save' ), 10, 1 );
	}

	/**
	 * Dibuja la casilla. Solo para quien administra el sitio.
	 *
	 * @param object $user Usuario del perfil.
	 */
	public static function render( object $user ): void {
		$id = (int) ( $user->ID ?? 0 );
		if ( $id < 1 || self::$team < 1 || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$member = self::belongs( get_user_option( self::OPTION, $id ), self::$team );
		wp_nonce_field( self::NONCE . '_' . $id, self::NONCE );
		?>
		<h2>Chat BSC</h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">Equipo de atención</th>
				<td>
					<label for="bsc-chat-team-member">
						<input type="checkbox" id="bsc-chat-team-member" name="bsc_chat_team_member" value="1" <?php echo $member ? 'checked' : ''; ?>>
						Pertenece al equipo de Chat BSC
					</label>
					<p class="description">Sin esta marca la persona no ve conversaciones ni recibe chats o avisos, aunque tenga permisos.</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Guarda la casilla con permiso de administración y nonce válido.
	 *
	 * @param int $user Usuario del perfil.
	 */
	public static function save( int $user ): void {
		if ( self::$team < 1 || ! current_user_can( 'manage_options' ) || ! isset( $_POST[ self::NONCE ] ) || ! is_string( $_POST[ self::NONCE ] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE . '_' . $user ) ) {
			return;
		}
		if ( self::assign( $user, self::$team, isset( $_POST['bsc_chat_team_member'] ) ) && null !== self::$removed ) {
			( self::$removed )( $user );
		}
	}
}

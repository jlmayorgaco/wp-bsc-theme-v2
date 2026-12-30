<?php
/**
 * Pruebas de autorización aisladas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Ports\TeamAccess;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Ports/TeamAccess.php';
require_once $root . '/src/Admin/Capabilities.php';
require_once $root . '/src/Admin/TeamPolicy.php';

function check_f04( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Dobles de las funciones de sesión y roles de WordPress.
function get_current_user_id(): int {
	return 7;
}
function wp_get_session_token(): string {
	return 'synthetic';
}
final class WP_Session_Tokens {
	public static bool $valid = true;
	public static function get_instance( int $id ): self {
		return new self();
	}
	public function verify( string $token ): bool {
		return self::$valid && 'synthetic' === $token;
	}
}
function user_can( int $id, string $cap ): bool {
	return 7 === $id && 'bsc_chat_read' === $cap;
}
function get_role( string $name ): ?object {
	return 'explicit' === $name ? $GLOBALS['f04_role'] : null;
}

try {
	$access = new class implements TeamAccess {
		public bool $active = true;
		public function session_active( int $user_id ): bool {
			return $this->active && 7 === $user_id;
		}
		public function member( int $user_id, int $account, int $team, string $channel ): bool {
			return in_array( $user_id, array( 7, 8 ), true ) && 1 === $account && 2 === $team && 'whatsapp' === $channel;
		}
		public function capable( int $user_id, string $capability ): bool {
			return 7 === $user_id && in_array( $capability, array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign' ), true ) || 8 === $user_id && in_array( $capability, array( 'bsc_chat_read', 'bsc_chat_reply' ), true );
		}
	};
	$policy = new TeamPolicy( $access );
	check_f04( $policy->allows( 7, 'bsc_chat_read', 1, 2, 'whatsapp', null ), 'Cola del equipo' );
	check_f04( $policy->allows( 7, 'bsc_chat_reply', 1, 2, 'whatsapp', 7 ), 'Respuesta asignada' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_reply', 1, 2, 'whatsapp', 8 ), 'Respuesta ajena' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_read', 3, 2, 'whatsapp', 7 ), 'Cuenta ajena' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_read', 1, 3, 'whatsapp', 7 ), 'Equipo ajeno' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_read', 1, 2, 'instagram', 7 ), 'Canal ajeno' );
	check_f04( ! $policy->allows( 7, 'unknown', 1, 2, 'whatsapp', 7 ), 'Capacidad desconocida' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_privacy', 1, 2, 'whatsapp', 7 ), 'Privacidad separada' );
	check_f04( $policy->can_assign( 7, 8, 1, 2, 'whatsapp' ), 'Reasignación válida' );
	check_f04( ! $policy->can_assign( 7, 9, 1, 2, 'whatsapp' ), 'Destino ajeno' );
	check_f04( $policy->can_take( 7, 1, 2, 'whatsapp', 'waiting', null ), 'Puede tomar la espera' );
	check_f04( ! $policy->allows( 7, 'bsc_chat_reply', 1, 2, 'whatsapp', null ), 'Antes de tomar no se puede responder' );
	check_f04( ! $policy->can_take( 7, 1, 2, 'whatsapp', 'human', 8 ), 'No se puede tomar el hilo de otra persona' );
	check_f04( ! $policy->can_take( 7, 1, 2, 'whatsapp', 'resolved', null ), 'No se puede tomar un caso cerrado' );
	check_f04( ! $policy->can_take( 7, 1, 9, 'whatsapp', 'waiting', null ), 'Otra cola' );
	$access->active = false;
	check_f04( ! $policy->allows( 7, 'bsc_chat_read', 1, 2, 'whatsapp', 7 ), 'Sesión revocada' );
	$wp = TeamPolicy::wordpress( static fn( int $user, int $account, int $team, string $channel ): bool => true );
	check_f04( $wp->allows( 7, 'bsc_chat_read', 1, 2, 'whatsapp', null ) &&
		! $wp->allows( 8, 'bsc_chat_read', 1, 2, 'whatsapp', null ), 'Identidad de sesión' );
	check_f04( ! $wp->allows( 7, 'bsc_chat_read', 1, 2, 'unknown', null ), 'Canal desconocido' );
	WP_Session_Tokens::$valid = false;
	check_f04( ! $wp->allows( 7, 'bsc_chat_read', 1, 2, 'whatsapp', null ), 'Token retirado en servidor' );
	check_f04( 11 === count( Capabilities::ALL ) && count( array_unique( Capabilities::ALL ) ) === 11, 'Capacidades únicas' );
	$GLOBALS['f04_role'] = new class {
		public array $caps = array( 'read' => true );
		public int $writes = 0;
		public function has_cap( string $cap ): bool {
			return isset( $this->caps[ $cap ] );
		}
		public function add_cap( string $cap, bool $value ): void {
			$this->caps[ $cap ] = $value;
			++$this->writes;
		}
	};
	$migrate = require $root . '/migrations/002_capabilities.php';
	$migrate( array() );
	check_f04( 0 === $GLOBALS['f04_role']->writes, 'Sin concesiones implícitas' );
	$migrate( array( 'explicit' => array( 'bsc_chat_read' ) ) );
	$migrate( array( 'explicit' => array( 'bsc_chat_read' ) ) );
	check_f04( 1 === $GLOBALS['f04_role']->writes, 'Migración idempotente' );
	try {
		$migrate( array( 'explicit' => array( 'manage_options' ) ) );
		throw new RuntimeException( 'Capacidad externa aceptada' );
	} catch ( InvalidArgumentException $error ) {
		check_f04( 1 === $GLOBALS['f04_role']->writes, 'Escritura inválida' );
	}
	echo "F04 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}

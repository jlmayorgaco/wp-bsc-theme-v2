<?php
/**
 * SUP01: la pausa por canal es idempotente, el éxito parcial es observable y nunca se reanuda a ciegas.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\OpsController;
use BSC\Chat\Http\Routes;
use BSC\Chat\Ports\OperationsStore;
use BSC\Chat\Ports\TeamAccess;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
$src = dirname( __DIR__, 2 ) . '/src/';
spl_autoload_register(
	static function ( string $class ) use ( $src ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			require_once $src . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);

function sup01_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'sup01_assertion_failed: ' . $what );
	}
}

function sup01_rejects( callable $call, string $reason, string $what ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		sup01_check( $reason === $error->reason, $what . ' (' . $error->reason . ')' );
		return;
	}
	throw new RuntimeException( 'sup01_should_reject: ' . $what );
}

/** Almacén en memoria que cuenta escrituras y puede fallar en un canal. */
final class Sup01Store implements OperationsStore {
	public array $states = array();
	public array $writes = array();
	public array $fail = array();

	public function state( int $account, int $team, string $channel ): array {
		return $this->states[ $channel ] ?? array( 'version' => 1, 'paused' => false, 'checked_at' => '2026-01-01T00:00:00Z' );
	}

	public function metrics( int $account, int $team, string $channel ): array {
		return array( 'queue_lag_seconds' => 0, 'failed_jobs' => 0, 'review' => false, 'connected' => true, 'inbound' => true, 'checked_at' => '2026-01-01T00:00:00Z' );
	}

	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
		if ( in_array( $channel, $this->fail, true ) ) {
			throw new RuntimeException( 'ops_write_failed' );
		}
		if ( $version !== $this->state( $account, $team, $channel )['version'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->states[ $channel ] = array( 'version' => $version + 1, 'paused' => $paused, 'checked_at' => '2026-01-01T00:00:00Z' );
		$this->writes[]           = array( $channel, $version, $paused );
		return $version + 1;
	}
}

$store     = new Sup01Store();
$reconcile = new Reconcile( static fn(): bool => true, static fn(): bool => true, static fn(): bool => true );
$pause     = new PauseChannel( $store, $reconcile );
$access    = new class implements TeamAccess {
	public bool $configure = true;
	public function session_active( int $user_id ): bool { return true; }
	public function member( int $user_id, int $account, int $team, string $channel ): bool { return 7 === $user_id; }
	public function capable( int $user_id, string $capability ): bool { return $this->configure && 'bsc_chat_configure' === $capability; }
};
$routes = ( new ReflectionClass( Routes::class ) )->newInstanceWithoutConstructor();
( new OpsController( new HealthQueries( $store ), $pause, 1, 2, 'whatsapp', 'manual', array( 'whatsapp', 'instagram' ) ) )->bind( $routes );
$bindings = ( new ReflectionProperty( Routes::class, 'bindings' ) )->getValue( $routes );
$send     = static function ( string $channel, int $version, bool $paused ) use ( $bindings ): array {
	$body = array( 'channel' => $channel, 'version' => $version, 'paused' => $paused );
	$bindings['Ops_pause']['scope']( 7, array(), $body );
	return $bindings['Ops_pause']['handle']( 7, array(), $body );
};

// 1. Respuesta indeterminada: el servidor aplicó la pausa y el acuse se perdió. El reintento (otra clave, otra versión
//    leída) no escribe de nuevo ni audita dos veces, y la comprobación posterior ve el estado real.
$send( 'whatsapp', 1, true );
sup01_check( 1 === count( $store->writes ) && $store->state( 1, 2, 'whatsapp' )['paused'], 'primera pausa aplicada' );
$again = $send( 'whatsapp', 1, true );
sup01_check( 'completed' === $again['state'] && 1 === count( $store->writes ), 'el reintento de pausar no escribe dos veces' );
sup01_rejects( fn() => $send( 'whatsapp', 9, true ), 'conflict', 'una versión posterior a la vigente nadie la pudo leer' );
sup01_check( 1 === count( $store->writes ), 'el conflicto no escribe' );
sup01_check( 2 === $store->state( 1, 2, 'whatsapp' )['version'], 'la versión no avanza sin escritura' );

// 2. Nunca reanuda a ciegas: con versión vieja el servidor rechaza y no cambia nada.
sup01_rejects( fn() => $send( 'whatsapp', 1, false ), 'conflict', 'reanudar con versión vieja' );
sup01_check( $store->state( 1, 2, 'whatsapp' )['paused'] && 1 === count( $store->writes ), 'el rechazo no reanuda' );
// Pausar un canal activo con versión vieja tampoco se acepta a ciegas.
sup01_rejects( fn() => $send( 'instagram', 4, true ), 'conflict', 'pausar activo con versión vieja' );
sup01_check( ! $store->state( 1, 2, 'instagram' )['paused'], 'el conflicto no pausa' );

// 3. Éxito parcial: un canal sí y otro no. Lo aplicado se mantiene y cada canal es consultable por separado.
$store->fail = array( 'instagram' );
try {
	$send( 'instagram', 1, true );
	throw new RuntimeException( 'sup01_should_fail_write' );
} catch ( RuntimeException $error ) {
	sup01_check( 'ops_write_failed' === $error->getMessage(), 'el canal que falla informa fallo' );
}
sup01_check( $store->state( 1, 2, 'whatsapp' )['paused'] && ! $store->state( 1, 2, 'instagram' )['paused'], 'éxito parcial: whatsapp en pausa, instagram activo' );
$store->fail = array();
$send( 'instagram', 1, true );
sup01_check( $store->state( 1, 2, 'instagram' )['paused'] && 2 === count( $store->writes ), 'el reintento posterior completa solo lo pendiente' );

// 4. Alcance: Web no se pausa por aquí (ni se puede pedir) y un canal ajeno responde prohibido.
foreach ( array( 'web', 'telegram' ) as $other ) {
	try {
		$send( $other, 1, true );
		throw new RuntimeException( 'sup01_should_forbid_' . $other );
	} catch ( Errors $error ) {
		sup01_check( true, 'canal fuera del alcance' );
	}
}
sup01_check( 2 === count( $store->writes ), 'Web no escribe' );

// 5. Cambio de rol: el permiso se comprueba en cada solicitud, no al abrir el diálogo.
$policy = new TeamPolicy( $access );
sup01_check( $policy->allows( 7, 'bsc_chat_configure', 1, 2, 'whatsapp', null ), 'rol inicial con permiso' );
$access->configure = false;
sup01_check( ! $policy->allows( 7, 'bsc_chat_configure', 1, 2, 'whatsapp', null ), 'rol retirado sin permiso en la siguiente solicitud' );
sup01_check( 2 === count( $store->writes ), 'sin escrituras tras retirar el rol' );

echo "SUP01 OK\n";

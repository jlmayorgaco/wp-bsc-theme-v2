<?php
/**
 * SUP02: el interruptor declara su alcance exacto; Web es un destino aparte que la pausa de Meta no cubre.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\ControlSummary;
use BSC\Chat\Application\Operations\HealthQueries;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Http\ChannelsController;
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

function sup02_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'sup02_assertion_failed: ' . $what );
	}
}

/** Almacén en memoria con una escritura registrada por canal. */
final class Sup02Store implements OperationsStore {
	public array $states = array();
	public array $writes = array();
	public array $unreadable = array();

	public function state( int $account, int $team, string $channel ): array {
		if ( in_array( $channel, $this->unreadable, true ) ) {
			throw new RuntimeException( 'ops_read_failed' );
		}
		return $this->states[ $channel ] ?? array( 'version' => 1, 'paused' => false, 'checked_at' => '2026-01-01T00:00:00Z' );
	}

	public function metrics( int $account, int $team, string $channel ): array {
		return array( 'queue_lag_seconds' => 0, 'failed_jobs' => 0, 'review' => false, 'connected' => true, 'inbound' => true, 'checked_at' => '2026-01-01T00:00:00Z' );
	}

	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
		$this->states[ $channel ] = array( 'version' => $version + 1, 'paused' => $paused, 'checked_at' => '2026-01-01T00:00:00Z' );
		$this->writes[]           = array( $channel, $paused, $actor );
		return $version + 1;
	}
}

$store  = new Sup02Store();
$health = new HealthQueries( $store );
$access = new class implements TeamAccess {
	public function session_active( int $user_id ): bool { return true; }
	public function member( int $user_id, int $account, int $team, string $channel ): bool { return true; }
	public function capable( int $user_id, string $capability ): bool { return true; }
};
$routes = ( new ReflectionClass( Routes::class ) )->newInstanceWithoutConstructor();
( new ChannelsController( $health, 1, 2, array( 'whatsapp', 'instagram' ), new TeamPolicy( $access ) ) )->bind( $routes );
$all_channels = array( 'whatsapp', 'instagram', 'web' );
$reconcile = new Reconcile( static fn(): bool => true, static fn(): bool => true, static fn(): bool => true );
( new OpsController( $health, new PauseChannel( $store, $reconcile ), 1, 2, 'whatsapp', 'manual', $all_channels ) )->bind( $routes );
$summary = new ControlSummary( $store, static fn(): array => array( 'waiting' => 0, 'oldest_seconds' => null, 'with_agent' => 0 ), static fn(): array => array( 'spent_micro' => 0, 'cap_micro' => 100 ) );
$bindings = ( new ReflectionProperty( Routes::class, 'bindings' ) )->getValue( $routes );

$channels = static fn(): array => $bindings['Channels_status']['handle']( 7, array(), array() );
$control  = static fn(): array => $summary->summarize( 1, 2, $all_channels, 'supervised', true );
$entry    = static fn( array $read, string $channel ): array => array_values( array_filter( $read['channels'], static fn( array $c ): bool => $channel === $c['channel'] ) )[0];
$pause    = static function ( string $channel, int $version, bool $paused ) use ( $bindings ): array {
	$body = array( 'channel' => $channel, 'version' => $version, 'paused' => $paused );
	$bindings['Ops_pause']['scope']( 7, array(), $body );
	return $bindings['Ops_pause']['handle']( 7, array(), $body );
};

// 1. Sin pausas: la lista efectiva nombra los dos canales de Meta y Web, y Web es pausable y arranca activo.
$listed = $channels();
sup02_check( array( 'whatsapp', 'instagram' ) === array_column( $listed['items'], 'channel' ), 'items de Meta intactos' );
sup02_check( array( 'channel' => 'web', 'pausable' => true, 'paused' => false, 'version' => 1 ) === $listed['web'], 'Web declarado, activo y pausable' );
sup02_check( array( false, false, false ) === array_column( $control()['channels'], 'paused' ), 'el resumen trae los tres destinos activos' );

// 2. Web en pausa con WhatsApp activo: cada destino conserva su estado. Pausar uno no toca a los otros.
$pause( 'web', 1, true );
$read = $control();
sup02_check( true === $entry( $read, 'web' )['paused'] && 'paused' === $entry( $read, 'web' )['state'], 'Web en pausa' );
sup02_check( false === $entry( $read, 'whatsapp' )['paused'] && false === $entry( $read, 'instagram' )['paused'], 'Meta sigue activo con Web en pausa' );
sup02_check( 1 === count( $store->writes ) && 'web' === $store->writes[0][0] && true === $store->writes[0][1] && 7 === $store->writes[0][2], 'una escritura con canal, alcance y actor' );
// Idempotente: reintentar la pausa con la versión anterior no escribe ni cambia la versión.
$again = $pause( 'web', 1, true );
sup02_check( 'completed' === $again['state'] && 1 === count( $store->writes ) && 2 === $entry( $control(), 'web' )['version'], 'pausar Web de nuevo es idempotente' );
// Reanudar con una versión que nadie leyó se rechaza.
try {
	$pause( 'web', 9, false );
	throw new RuntimeException( 'sup02_should_conflict' );
} catch ( OperationRejected $error ) {
	sup02_check( 'conflict' === $error->reason, 'versión no leída: conflicto' );
}
sup02_check( 1 === count( $store->writes ), 'el conflicto no escribe' );
// Pausar WhatsApp después no cambia a Web.
$pause( 'whatsapp', 1, true );
$read = $control();
sup02_check( true === $entry( $read, 'whatsapp' )['paused'] && true === $entry( $read, 'web' )['paused'] && false === $entry( $read, 'instagram' )['paused'], 'cada pausa es independiente' );
// Reanudar Web no concilia ni toca Meta.
$pause( 'web', 2, false );
$read = $control();
sup02_check( false === $entry( $read, 'web' )['paused'] && true === $entry( $read, 'whatsapp' )['paused'], 'Web se reanuda sin tocar WhatsApp' );

// 3. Estado desconocido: si Web no se puede leer no se da por activo ni se ofrece reanudar a ciegas, y Meta se sigue leyendo.
$store->unreadable = array( 'web' );
$read    = $control();
$unknown = $entry( $read, 'web' );
sup02_check( 'unknown' === $unknown['state'] && null === $unknown['paused'] && false === $unknown['outbound'] && 0 === $unknown['version'], 'Web sin leer queda desconocido' );
sup02_check( true === $entry( $read, 'whatsapp' )['paused'], 'Meta se lee aunque Web no' );
sup02_check( null === $channels()['web']['paused'] && 0 === $channels()['web']['version'], 'GET /channels: Web sin leer no es «activo»' );
$store->unreadable = array();

// 4. Un canal ajeno responde prohibido y no escribe.
$before = count( $store->writes );
try {
	$pause( 'telegram', 1, true );
	throw new RuntimeException( 'sup02_should_forbid_telegram' );
} catch ( Errors | OperationRejected ) {
	sup02_check( true, 'canal fuera del alcance' );
}
sup02_check( $before === count( $store->writes ), 'un canal ajeno no escribe' );

echo "SUP02 OK\n";

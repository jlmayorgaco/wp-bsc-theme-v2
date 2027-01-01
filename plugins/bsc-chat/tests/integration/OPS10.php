<?php
/**
 * OPS10 · Pertenencia explícita, turno, festivos, espera hábil y aviso de espera.
 *
 * Autónoma: sin WordPress, sin base y sin red. Usa las clases reales del módulo; solo se sustituyen las funciones de
 * WordPress, el almacén de hilos y el reloj.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Admin\InstallCommand;
use BSC\Chat\Admin\TeamMembership;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\AutoAssign;
use BSC\Chat\Application\Operations\NotifyTeam;
use BSC\Chat\Application\Outreach\SeasonCalendar;
use BSC\Chat\Domain\Inbox\BusinessHours;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Shift;
use BSC\Chat\Infrastructure\Db\NotifyStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Module;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			require_once dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';

// ------------------------------------------------------------------ Dobles de WordPress
$GLOBALS['ops10_caps']    = array();
$GLOBALS['ops10_meta']    = array();
$GLOBALS['ops10_options'] = array();
$GLOBALS['ops10_user']    = 0;

function user_can( int $user, string $capability ): bool {
	return in_array( $capability, $GLOBALS['ops10_caps'][ $user ] ?? array(), true );
}
// Como WordPress: se escribe y se borra la clave con prefijo del sitio; la clave sin prefijo solo es respaldo de lectura.
function get_user_option( string $option, int $user ): mixed {
	$meta = $GLOBALS['ops10_meta'][ $user ] ?? array();
	return $meta[ 'wp_' . $option ] ?? $meta[ $option ] ?? false;
}
function update_user_option( int $user, string $option, mixed $value ): bool {
	$GLOBALS['ops10_meta'][ $user ][ 'wp_' . $option ] = (string) $value;
	return true;
}
function delete_user_option( int $user, string $option ): bool {
	unset( $GLOBALS['ops10_meta'][ $user ][ 'wp_' . $option ] );
	return true;
}
function current_user_can( string $capability ): bool {
	return user_can( $GLOBALS['ops10_user'], $capability );
}
function get_transient( string $name ): mixed {
	// Solo el diagnóstico de esquema al día; así el aviso y la salud no necesitan base.
	return 'bsc_chat_schema_notice' === $name
		? array( 'tag' => Schema::cache_tag(), 'ready' => true, 'pending' => array(), 'missing' => array() )
		: false;
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_url( string $url ): string {
	return $url;
}
/** Conexión falsa: solo las consultas de suscripciones de aviso. */
class wpdb {
	public string $prefix = 'wp_';
	/** @var list<int> Una fila por dispositivo. */
	public array $devices = array();
	public function prepare( string $sql, mixed ...$args ): string {
		return (string) json_encode( array( $sql, $args ) );
	}
	public function query( string $query ): int {
		list( $sql, $args ) = json_decode( $query, true );
		if ( ! str_starts_with( $sql, 'DELETE' ) || ! str_contains( $sql, 'notify_subs' ) ) {
			throw new RuntimeException( 'consulta no prevista' );
		}
		$before        = count( $this->devices );
		$this->devices = array_values( array_filter( $this->devices, static fn( int $user ): bool => $user !== $args[0] ) );
		return $before - count( $this->devices );
	}
	public function get_results( string $query, string $output = '' ): array {
		if ( ! str_contains( $query, 'SELECT DISTINCT user_id' ) ) {
			throw new RuntimeException( 'consulta no prevista' );
		}
		return array_map( static fn( int $user ): array => array( 'user_id' => (string) $user ), array_values( array_unique( $this->devices ) ) );
	}
}
function ops10_notice(): string {
	$previous              = $GLOBALS['ops10_user'];
	$GLOBALS['ops10_user'] = 1;
	ob_start();
	InstallCommand::notice();
	$GLOBALS['ops10_user'] = $previous;
	return (string) ob_get_clean();
}
function get_option( string $name, mixed $default = false ): mixed {
	return $GLOBALS['ops10_options'][ $name ] ?? $default;
}
function update_option( string $name, mixed $value ): bool {
	$GLOBALS['ops10_options'][ $name ] = $value;
	return true;
}
function get_users( array $args ): array {
	$found = array();
	foreach ( $GLOBALS['ops10_caps'] as $id => $caps ) {
		if ( in_array( $args['capability'], $caps, true ) ) {
			$found[] = 'ID' === ( $args['fields'] ?? '' ) ? (string) $id : (object) array( 'ID' => $id, 'display_name' => 'Usuaria ' . $id );
		}
	}
	return $found;
}
function get_current_user_id(): int {
	return $GLOBALS['ops10_user'];
}
function wp_get_session_token(): string {
	return 'sesion-sintetica';
}
final class WP_Session_Tokens {
	public static function get_instance( int $user ): self {
		return new self();
	}
	public function verify( string $token ): bool {
		return 'sesion-sintetica' === $token;
	}
}

function ops10_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
function ops10_module( string $method, mixed ...$args ): mixed {
	return ( new ReflectionMethod( Module::class, $method ) )->invoke( null, ...$args );
}

// ------------------------------------------------------------------ Pertenencia explícita (QA07-H03)
$advisor = array( 'bsc_chat_read', 'bsc_chat_reply' );
$GLOBALS['ops10_caps'] = array(
	1  => array( 'manage_options' ),
	11 => $advisor,
	13 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign' ),
	15 => $advisor,
	20 => $advisor,
);
$GLOBALS['ops10_meta'][15]['bsc_chat_team_id'] = '2';

// Antes de la transición nadie tiene asignación: nadie hereda el equipo 1.
foreach ( array( 11, 13, 15, 20 ) as $user ) {
	ops10_check( false === ops10_module( 'member', $user, 1, 1, 'whatsapp' ), "sin pertenencia no hay equipo: $user" );
}
ops10_check( array() === ops10_module( 'agents' ), 'sin pertenencia no hay candidatas' );

// Sin siembra: el administrador y la salud del sitio lo dicen, y ningún dispositivo se borra por no tener equipo.
$db = new wpdb();
( new ReflectionProperty( Module::class, 'services' ) )->setValue( null, array( 'notify_store' => new NotifyStore( $db ) ) );
$db->devices = array( 11, 13, 15, 20, 40 );
putenv( 'BSC_CHAT_ENABLED=1' );
$notice = ops10_notice();
ops10_check( str_contains( $notice, 'asignación inicial del equipo' ) && str_contains( $notice, 'Aplicar migración' ), 'el aviso explica la bandeja cerrada y ofrece el botón' );
$site = InstallCommand::site_health();
ops10_check( 'critical' === $site['status'] && str_contains( $site['description'], 'asignación inicial del equipo' ), 'salud del sitio en estado crítico' );
ops10_check( 0 === Module::forget_revoked_accounts() && 0 === Module::forget_if_revoked( 11 ), 'antes de sembrar no hay bajas por equipo' );
ops10_check( array( 11, 13, 15, 20, 40 ) === $db->devices, 'los dispositivos se conservan' );

// La transición asigna solo a quien no tenía asignación y respeta el equipo B.
ops10_check( 3 === TeamMembership::seed( 1 ), 'la transición asigna a 11, 13 y 20' );
ops10_check( '2' === get_user_option( 'bsc_chat_team_id', 15 ), 'la asignación del equipo B se conserva' );
ops10_check( true === TeamMembership::assign( 20, 1, false ), 'retirar a una persona' );
ops10_check( 0 === TeamMembership::seed( 1 ) && '0' === get_user_option( 'bsc_chat_team_id', 20 ), 'repetir la instalación no revive una baja' );
ops10_check( false === TeamMembership::assign( 15, 1, false ) && '2' === get_user_option( 'bsc_chat_team_id', 15 ), 'guardar el perfil no borra otro equipo' );

// Con la siembra hecha desaparece la señal y se borran solo los dispositivos de quien perdió el acceso.
ops10_check( ! str_contains( ops10_notice(), 'asignación inicial del equipo' ), 'el aviso se retira' );
ops10_check( ! str_contains( InstallCommand::site_health()['description'], 'asignación inicial del equipo' ), 'la salud deja de señalarlo' );
ops10_check( 3 === Module::forget_revoked_accounts() && array( 11, 13 ) === $db->devices, 'salen el equipo B, la baja y quien no tiene permiso' );
putenv( 'BSC_CHAT_ENABLED' );

// Alta con la clave sin prefijo (`wp user meta update`): la baja desde el perfil retira el acceso igual.
$GLOBALS['ops10_caps'][30]                     = $advisor;
$GLOBALS['ops10_meta'][30]['bsc_chat_team_id'] = '1';
$db->devices[]                                 = 30;
ops10_check( true === ops10_module( 'member', 30, 1, 1, 'whatsapp' ), 'la clave sin prefijo da de alta' );
ops10_check( true === TeamMembership::assign( 30, 1, false ), 'baja desde el perfil' );
ops10_check( false === ops10_module( 'member', 30, 1, 1, 'whatsapp' ), 'la baja prevalece sobre la clave sin prefijo' );
ops10_check( ! in_array( 30, array_column( ops10_module( 'agents' ), 'id' ), true ), 'no figura como candidata' );
ops10_check( 1 === Module::forget_if_revoked( 30 ) && array( 11, 13 ) === $db->devices, 'y sus dispositivos se borran' );
unset( $GLOBALS['ops10_options'][ TeamMembership::SEEDED ] );
ops10_check( 0 === TeamMembership::seed( 1 ) && false === ops10_module( 'member', 30, 1, 1, 'whatsapp' ), 'ni repitiendo la siembra vuelve a entrar' );
unset( $GLOBALS['ops10_caps'][30] );

ops10_check( array( 11, 13 ) === array_column( ops10_module( 'agents' ), 'id' ), 'solo el equipo A figura como candidata' );
$policy = ops10_module( 'policy' );
$GLOBALS['ops10_user'] = 13;
ops10_check( $policy->can_assign( 13, 11, 1, 1, 'whatsapp' ), 'asignar a su equipo' );
ops10_check( ! $policy->can_assign( 13, 15, 1, 1, 'whatsapp' ), 'no recibe hilos el equipo B' );
ops10_check( ! $policy->can_assign( 13, 20, 1, 1, 'whatsapp' ), 'no recibe hilos quien no pertenece' );
foreach ( array( 15, 20 ) as $user ) {
	$GLOBALS['ops10_user'] = $user;
	ops10_check( ! $policy->allows( $user, 'bsc_chat_read', 1, 1, 'whatsapp', null ), "sin listado ajeno: $user" );
}

// ------------------------------------------------------------------ Espera hábil y total
$calendar = SeasonCalendar::from_file( dirname( __DIR__, 2 ) . '/config/calendario-co.php' );
$holiday  = static fn( DateTimeImmutable $at ): bool => $calendar->is_holiday( $at );
$week     = array( '1 09:00-18:00', '2 09:00-18:00', '3 09:00-18:00', '4 09:00-18:00', '5 09:00-18:00' );
$shifts   = array( Shift::from_strings( 11, 'America/Bogota', $week ), Shift::from_strings( 13, 'America/Bogota', $week ) );
// Viernes 9 de enero de 2026 17:30; lunes 12 es festivo (Reyes); primer turno hábil el martes 13.
$friday  = new DateTimeImmutable( '2026-01-09 17:30:00 America/Bogota' );
$tuesday = new DateTimeImmutable( '2026-01-13 09:10:00 America/Bogota' );
$hours   = new BusinessHours( $shifts, $holiday );
ops10_check( 2400 === $hours->seconds( $friday->getTimestamp(), $tuesday->getTimestamp() ), 'espera hábil: 30 min del viernes y 10 del martes' );
ops10_check( 315600 === $tuesday->getTimestamp() - $friday->getTimestamp(), 'espera total de reloj' );
ops10_check( 34800 === ( new BusinessHours( $shifts ) )->seconds( $friday->getTimestamp(), $tuesday->getTimestamp() ), 'sin calendario el lunes contaría' );
ops10_check( null === ( new BusinessHours( array() ) )->seconds( 0, 60 ), 'sin horario no hay cifra' );
ops10_check( null === ( new BusinessHours( array( Shift::from_strings( 11, 'UTC', $week, false ) ) ) )->seconds( 0, 60 ), 'quien no está disponible no define horario' );

// ------------------------------------------------------------------ Reparto, concurrencia y ausencia de equipo
final class Ops10Threads implements ConversationStore {
	public array $rows = array();
	public ?Closure $after_get = null;
	public function identity( Identity $identity ): Identity {
		throw new LogicException();
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException();
	}
	public function get( string $id, int $team_id ): ?Conversation {
		$found = $this->rows[ $id ] ?? null;
		if ( null !== $this->after_get ) {
			$hook            = $this->after_get;
			$this->after_get = null;
			$hook();
		}
		return $found;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		if ( $this->rows[ $thread->id ]->version !== $expected ) {
			throw new DomainException( 'stale_thread' );
		}
		$this->rows[ $thread->id ] = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException();
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array();
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}
final class Ops10Work implements UnitOfWork {
	public function run( callable $operation ): mixed {
		return $operation();
	}
	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

$id      = '00000000-0000-4000-8000-000000000001';
$threads = new Ops10Threads();
$clock   = new FixedClock( $tuesday );
$state   = (object) array(
	'shifts' => $shifts,
	'alerts' => array(),
	'notes'  => 0,
	'stale'  => false,
);
$waiting = static function () use ( $threads, $state, $id, $friday ): array {
	$thread = $threads->rows[ $id ];
	return $state->stale || ( ConversationState::Waiting === $thread->state && null === $thread->owner_id )
		? array( array( 'id' => $id, 'since' => $friday->getTimestamp(), 'channel' => 'whatsapp' ) )
		: array();
};
$service = static fn( ?Closure $closed = null ): AutoAssign => new AutoAssign(
	$clock,
	$threads,
	new Ops10Work(),
	static fn( int $team ): array => $state->shifts,
	static fn( int $team ): array => array( 'auto_assign' => true, 'max_wait' => 600 ),
	$waiting,
	static fn( int $team ): array => array(),
	static fn( int $agent, int $team, string $channel ): bool => true,
	static function ( string $thread, int $team, int $since, int $now ) use ( $state ): bool {
		if ( isset( $state->alerts[ $thread . $since ] ) ) {
			return false;
		}
		$state->alerts[ $thread . $since ] = true;
		return true;
	},
	static function ( int $team, string $thread, int $waited ) use ( $state ): void {
		++$state->notes;
	},
	static function (): void {},
	static function (): void {},
	static fn( int $team ): array => array( array( 'user_id' => 11, 'name' => 'A' ), array( 'user_id' => 13, 'name' => 'S' ) ),
	$holiday,
	$closed
);
$reset = static function () use ( $threads, $state, $id, $friday ): void {
	$threads->rows[ $id ] = ( new Conversation( $id, 'identidad-sintetica', 1 ) )->request_human( 'needs_human', $friday );
	$state->alerts        = array();
	$state->notes         = 0;
	$state->stale         = false;
};

$reset();
$view = $service()->roster( new Actor( 13, 1, array( 'bsc_chat_assign' ) ) );
ops10_check( 315600 === $view['review']['oldest_seconds'] && 2400 === $view['review']['oldest_business_seconds'], 'el equipo ve espera total y hábil' );

// Dos pasadas concurrentes: la segunda gana entre la lectura y el guardado de la primera. Queda un solo dueño.
$reset();
$second             = null;
$threads->after_get = static function () use ( $service, &$second ): void {
	$second = $service()->distribute( 1 );
};
$first = $service()->distribute( 1 );
ops10_check( 1 === count( $second['assigned'] ) && array() === $first['assigned'], 'una sola asignación gana' );
ops10_check( 11 === $threads->rows[ $id ]->owner_id && 0 === $state->notes, 'un dueño y ningún aviso tras la toma' );

// Sin equipo disponible: pendiente, sin respuesta del bot y un solo aviso en varias pasadas.
$reset();
$state->shifts = array();
$service()->distribute( 1 );
$service()->distribute( 1 );
$held = $threads->rows[ $id ];
ops10_check( ConversationState::Waiting === $held->state && null === $held->owner_id, 'queda pendiente sin dueño' );
$fresh = new Conversation( $id, 'identidad-sintetica', 1 );
ops10_check( $fresh->accepts_bot_reply( $fresh->generation, $fresh->version ), 'control: fuera del traspaso el bot sí responde' );
ops10_check( ! $held->accepts_bot_reply( $held->generation, $held->version ), 'tras el traspaso se rechaza al bot aun con generación y versión vigentes' );
ops10_check( 1 === $state->notes, 'sin avisos duplicados' );

// La lista se leyó antes de que alguien tomara el chat: no se avisa.
$reset();
$threads->rows[ $id ] = $threads->rows[ $id ]->take( 13 );
$state->stale         = true;
$service()->distribute( 1 );
ops10_check( 0 === $state->notes && array() === $state->alerts, 'tomar cancela el aviso pendiente' );

// Festivo: con la tienda cerrada nadie está en turno; sin activar esa decisión se respeta el horario semanal.
$state->shifts = $shifts;
$clock->set( new DateTimeImmutable( '2026-01-12 10:00:00 America/Bogota' ) );
$reset();
ops10_check( array() === $service( $holiday )->distribute( 1 )['assigned'], 'festivo cerrado no reparte' );
ops10_check( 1 === count( $service()->distribute( 1 )['assigned'] ), 'sin cierre activado se reparte' );

// ------------------------------------------------------------------ Aviso de supervisión sin destinatarias
$notify = static fn( array $users, bool $enabled ): array => ( new NotifyTeam(
	static fn(): array => $users,
	static fn(): array => array( 'enabled' => $enabled, 'push' => true, 'mail' => false ),
	static fn(): bool => true,
	static function (): void {},
	static fn(): bool => true,
	static fn(): bool => false
) )->notify( 1, 1, 'whatsapp', 'hilo@1', 'waiting' );
ops10_check( NotifyTeam::reached_nobody( $notify( array(), true ) ), 'sin supervisora se reintenta' );
ops10_check( ! NotifyTeam::reached_nobody( $notify( array( 13 ), false ) ), 'silenciado no se reintenta' );
ops10_check( ! NotifyTeam::reached_nobody( $notify( array( 13 ), true ) ), 'entregado no se reintenta' );

echo "OPS10 ok\n";

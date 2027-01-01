<?php
/**
 * CNX06 · Avisos privados, resumen diario y retiro de dispositivos.
 *
 * Autónoma: sin WordPress, sin base y sin red. Usa las clases reales del módulo (incluido el reclamo atómico de
 * NotifyStore); solo se sustituyen las funciones de WordPress, la conexión, el reloj y los transportes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace {
	if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
		exit( 1 );
	}
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );

	/** Conexión falsa: solo entiende las consultas de reclamos y suscripciones que usa esta suite. */
	class wpdb {
		public string $prefix = 'wp_';
		public string $dbname = 'sintetica';
		/** @var list<int> Una fila por dispositivo. */
		public array $devices = array();
		/** @var array<string,int> */
		public array $claims = array();
		public bool $broken = false;

		public function prepare( string $sql, mixed ...$args ): string {
			return (string) json_encode( array( $sql, $args ) );
		}

		public function query( string $query ): int|false {
			list( $sql, $args ) = json_decode( $query, true );
			if ( $this->broken ) {
				return false;
			}
			if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
				if ( isset( $this->claims[ $args[0] ] ) ) {
					return 0;
				}
				$this->claims[ $args[0] ] = $args[1];
				return 1;
			}
			if ( str_starts_with( $sql, 'UPDATE' ) ) {
				if ( ( $this->claims[ $args[1] ] ?? PHP_INT_MAX ) > $args[2] ) {
					return 0;
				}
				$this->claims[ $args[1] ] = $args[0];
				return 1;
			}
			if ( str_contains( $sql, 'notify_claims` WHERE claim_key' ) ) {
				if ( ( $this->claims[ $args[0] ] ?? null ) !== $args[1] ) {
					return 0;
				}
				unset( $this->claims[ $args[0] ] );
				return 1;
			}
			if ( str_starts_with( $sql, 'DELETE' ) && str_contains( $sql, 'notify_subs' ) ) {
				$before        = count( $this->devices );
				$this->devices = array_values( array_filter( $this->devices, static fn( int $user ): bool => $user !== $args[0] ) );
				return $before - count( $this->devices );
			}
			throw new RuntimeException( 'consulta no prevista' );
		}

		public function get_results( string $query, string $output = '' ): array {
			if ( ! str_contains( $query, 'SELECT DISTINCT user_id' ) ) {
				throw new RuntimeException( 'consulta no prevista' );
			}
			return array_map( static fn( int $user ): array => array( 'user_id' => (string) $user ), array_values( array_unique( $this->devices ) ) );
		}
	}

	$GLOBALS['cnx06_caps']  = array();
	$GLOBALS['cnx06_team']  = array();
	$GLOBALS['cnx06_hooks'] = array();

	function user_can( int $user, string $capability ): bool {
		return in_array( $capability, $GLOBALS['cnx06_caps'][ $user ] ?? array(), true );
	}
	function get_user_option( string $option, int $user ): mixed {
		return $GLOBALS['cnx06_team'][ $user ] ?? false;
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['cnx06_hooks'][] = $hook;
		return true;
	}
	function admin_url( string $path = '' ): string {
		return 'https://example.invalid/wp-admin/' . $path;
	}
}

namespace {
	use BSC\Chat\Admin\Manifest;
	use BSC\Chat\Application\Inbox\AutoAssign;
	use BSC\Chat\Application\Operations\DailyDigest;
	use BSC\Chat\Application\Operations\NotifyTeam;
	use BSC\Chat\Domain\Inbox\Conversation;
	use BSC\Chat\Domain\Inbox\Identity;
	use BSC\Chat\Domain\Inbox\Message;
	use BSC\Chat\Infrastructure\Db\NotifyStore;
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

	function cnx06_check( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( $message );
		}
	}

	$db    = new wpdb();
	$store = new NotifyStore( $db );
	$clock = new FixedClock( new DateTimeImmutable( '2027-01-01 03:00:00 UTC' ) );
	$claim = static fn( string $key ): bool => $store->claim( $key, 172800, $clock->now()->getTimestamp() );
	$free  = static function ( string $key ) use ( $store ): void {
		$store->release( $key );
	};

	// ------------------------------------------------------------------ Aviso: sin datos personales, reintento y respaldo
	$sent    = (object) array(
		'push'     => array(),
		'mail'     => array(),
		'push_ok'  => false,
		'mail_ok'  => false,
	);
	$notify  = new NotifyTeam(
		static fn(): array => array( 13 ),
		static fn(): array => array( 'enabled' => true, 'push' => true, 'mail' => true ),
		$claim,
		$free,
		static function ( int $user, array $payload ) use ( $sent ): bool {
			if ( $sent->push_ok ) {
				$sent->push[] = $payload;
			}
			return $sent->push_ok;
		},
		static function ( int $user, string $subject, string $body ) use ( $sent ): bool {
			if ( $sent->mail_ok ) {
				$sent->mail[] = $subject . ' ' . $body;
			}
			return $sent->mail_ok;
		}
	);
	$thread  = '00000000-0000-4000-8000-000000000001';
	$failed  = $notify->notify( 1, 1, 'web', $thread, 'waiting' );
	cnx06_check( 1 === $failed['failed'] && array() === $db->claims && NotifyTeam::reached_nobody( $failed ), 'si no sale nada, se libera el reclamo' );
	$sent->mail_ok = true;
	$by_mail       = $notify->notify( 1, 1, 'web', $thread, 'waiting' );
	cnx06_check( 1 === $by_mail['mail'] && 1 === count( $sent->mail ), 'sin push llega el respaldo por correo' );
	$again = $notify->notify( 1, 1, 'web', $thread, 'waiting' );
	cnx06_check( 1 === $again['duplicate'] && 1 === count( $sent->mail ), 'el mismo hilo y motivo no se repite' );
	$sent->push_ok = true;
	$other         = '00000000-0000-4000-8000-000000000002';
	cnx06_check( 1 === $notify->notify( 1, 1, 'whatsapp', $other, 'waiting' )['push'], 'aviso push simulado' );
	$payload = (string) json_encode( $sent->push[0] );
	cnx06_check( array( 'channel', 'reason', 'title', 'body', 'tag' ) === array_keys( $sent->push[0] ), 'carga cerrada' );
	cnx06_check( ! str_contains( $payload . $sent->mail[0], $thread ) && ! str_contains( $payload, $other ), 'el aviso no lleva el hilo' );

	// ------------------------------------------------------------------ Caso sin dueña: un aviso; al tomarlo, ninguno
	$threads = new class() implements ConversationStore {
		public ?Conversation $row = null;
		public function identity( Identity $identity ): Identity {
			throw new LogicException();
		}
		public function thread( string $identity_id, int $team_id ): Conversation {
			throw new LogicException();
		}
		public function get( string $id, int $team_id ): ?Conversation {
			return $this->row;
		}
		public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
			$this->row = $thread;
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
	};
	$work = new class() implements UnitOfWork {
		public function run( callable $operation ): mixed {
			return $operation();
		}
		public function run_or_join( callable $operation ): mixed {
			return $operation();
		}
	};
	$since  = $clock->now()->modify( '-20 minutes' );
	$marked = (object) array( 'keys' => array() );
	$assign = new AutoAssign(
		$clock,
		$threads,
		$work,
		static fn(): array => array(),
		static fn(): array => array( 'auto_assign' => true, 'max_wait' => 600 ),
		static fn(): array => array( array( 'id' => $thread, 'since' => $since->getTimestamp(), 'channel' => 'whatsapp' ) ),
		static fn(): array => array(),
		static fn(): bool => true,
		static function ( string $id, int $team, int $from ) use ( $marked ): bool {
			$new                          = ! isset( $marked->keys[ $id . $from ] );
			$marked->keys[ $id . $from ] = true;
			return $new;
		},
		static function ( int $team, string $id ) use ( $notify ): void {
			$notify->notify( 1, $team, 'whatsapp', $id . '@' . $team, 'waiting' );
		},
		static function (): void {},
		static function (): void {},
		static fn(): array => array()
	);
	$threads->row = ( new Conversation( $thread, 'identidad-sintetica', 1 ) )->request_human( 'needs_human', $since );
	$before       = count( $sent->push );
	$assign->distribute( 1 );
	$assign->distribute( 1 );
	cnx06_check( $before + 1 === count( $sent->push ), 'supera el umbral: un solo aviso simulado' );
	$marked->keys = array();
	$db->claims   = array();
	$threads->row = $threads->row->take( 13 );
	$assign->distribute( 1 );
	cnx06_check( $before + 1 === count( $sent->push ), 'tomado: no se avisa' );

	// ------------------------------------------------------------------ Resumen diario único en hora de tienda
	$ranges = array();
	$mails  = array();
	$digest = new DailyDigest(
		$clock,
		static fn(): array => array( 13 ),
		static fn(): array => array( 'enabled' => true, 'push' => false, 'mail' => true ),
		static function ( int $account, int $team, string $from, string $to ) use ( &$ranges ): array {
			$ranges[] = array( $from, $to );
			return array( 'chats' => 2, 'waiting_episodes' => 1, 'orders' => 0, 'sales_minor' => 0, 'currency' => 'COP', 'unanswered' => 1 );
		},
		$claim,
		$free,
		static function ( int $user, string $subject ) use ( &$mails ): bool {
			$mails[] = $subject;
			return true;
		}
	);
	// 03:00 UTC del 1 de enero todavía es 31 de diciembre en Bogotá: se resume el 30.
	cnx06_check( 1 === $digest->send( 1, 1 )['sent'] && 1 === $digest->send( 1, 1 )['duplicate'], 'una vez por día' );
	cnx06_check( array( '2026-12-30 05:00:00', '2026-12-31 05:00:00' ) === $ranges[0], 'rango del día de la tienda en UTC' );
	$clock->set( new DateTimeImmutable( '2027-01-01 05:10:00 UTC' ) );
	cnx06_check( 1 === $digest->send( 1, 1 )['sent'], 'al cambiar el día de la tienda sale el siguiente' );
	cnx06_check( array( 'Resumen de chats · 2026-12-30', 'Resumen de chats · 2026-12-31' ) === $mails, 'asuntos por día' );

	// ------------------------------------------------------------------ Revocar borra los dispositivos
	( new ReflectionProperty( Module::class, 'services' ) )->setValue( null, array( 'notify_store' => $store ) );
	foreach ( array( 11, 13, 15, 20 ) as $user ) {
		$GLOBALS['cnx06_caps'][ $user ] = array( 'bsc_chat_read' );
		$GLOBALS['cnx06_team'][ $user ] = '1';
	}
	$db->devices                  = array( 11, 11, 13, 15, 20 );
	$GLOBALS['cnx06_caps'][13]    = array();
	$GLOBALS['cnx06_team'][15]    = '2';
	cnx06_check( 2 === Module::forget_revoked_accounts() && array( 11, 11, 20 ) === $db->devices, 'se borran los de quien perdió permiso o equipo' );
	cnx06_check( 0 === Module::forget_if_revoked( 11 ), 'quien conserva acceso conserva sus dispositivos' );
	$GLOBALS['cnx06_caps'][11] = array();
	$db->broken                = true;
	cnx06_check( 0 === Module::forget_if_revoked( 11 ) && 'notify_unavailable' === Module::failure() && 3 === count( $db->devices ), 'un fallo queda contenido' );
	$db->broken = false;
	cnx06_check( 2 === Module::forget_if_revoked( 11 ) && array( 20 ) === $db->devices, 'el siguiente intento los borra' );
	$GLOBALS['cnx06_caps'][20] = array();
	Module::forget_after_role_change( 20, 'subscriber', array() );
	cnx06_check( array( 20 ) === $db->devices, 'una cuenta nueva no dispara borrado' );
	Module::forget_after_role_change( 20, 'subscriber', array( 'shop_manager' ) );
	cnx06_check( array() === $db->devices, 'el cambio de rol borra de inmediato' );

	// ------------------------------------------------------------------ Worker limitado al módulo
	$mode = new ReflectionProperty( Module::class, 'mode' );
	$mode->setValue( null, 'off' );
	Module::schedule();
	cnx06_check( array() === $GLOBALS['cnx06_hooks'], 'apagado no engancha nada' );
	$mode->setValue( null, 'simulation' );
	Module::schedule();
	Module::schedule();
	$hooks = $GLOBALS['cnx06_hooks'];
	foreach ( array( 'remove_user_role', 'set_user_role', 'wp_ajax_bsc_chat_worker', 'wp_ajax_bsc_chat_manifest' ) as $hook ) {
		cnx06_check( 1 === count( array_keys( $hooks, $hook, true ) ), 'un solo gancho ' . $hook );
	}
	cnx06_check( array() === array_filter( $hooks, static fn( string $hook ): bool => str_contains( $hook, 'nopriv' ) || in_array( $hook, array( 'wp_head', 'wp_footer', 'wp_enqueue_scripts' ), true ) ), 'nada sin sesión ni en la tienda' );
	$device = Manifest::device_config();
	cnx06_check( 'https://example.invalid/wp-admin/admin.php?page=bsc-chat' === $device['scope'], 'el alcance es solo la aplicación' );
	cnx06_check( 'https://example.invalid/wp-admin/admin-ajax.php?action=bsc_chat_worker' === $device['workerUrl'], 'el worker se sirve desde wp-admin' );

	echo "CNX06 ok\n";
}

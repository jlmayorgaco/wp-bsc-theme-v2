<?php
/**
 * MSG02: ordenar ráfagas y conservar la versión que se respondió.
 *
 * Dos partes. La primera prueba `ConversationTurn` (orden, duplicados, espera con reloj inyectado, baja). La segunda recorre `Module` de
 * extremo a extremo en un proceso aparte con MySQL desechable: eventos reales cifrados, trabajos, `ProcessEvent`, `TurnStore` y
 * `ProcessTurn`, con transporte y asistente simulados. Sin red ni credenciales ni datos reales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\ConversationTurn;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Module;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

/*
 * Modo hijo: recorre `Module` con ganchos reales, base desechable y transporte simulado. Lo lanza la parte principal.
 */
if ( '1' === getenv( 'BSC_MSG02_MODULE' ) ) {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['hooks']       = array();
	$GLOBALS['routes']      = array();
	$GLOBALS['queue']       = array();
	$GLOBALS['scheduled']   = array();
	$GLOBALS['as_pending']  = array();
	$GLOBALS['options']     = array();
	$GLOBALS['user']        = 7;
	$GLOBALS['caps']        = array( 7 => array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_configure', 'bsc_chat_monitor' ) );
	function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
		$GLOBALS['hooks'][ $hook ][] = array( $callback, $args );
		return true;
	}
	function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
		return add_action( $hook, $callback, $priority, $args );
	}
	function msg02m_do( string $hook, mixed ...$args ): void {
		foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
			call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
		}
	}
	function wp_generate_uuid4(): string {
		$b = bin2hex( random_bytes( 16 ) );
		return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-4' . substr( $b, 13, 3 ) . '-a' . substr( $b, 17, 3 ) . '-' . substr( $b, 20, 12 );
	}
	function get_current_user_id(): int {
		return $GLOBALS['user'];
	}
	function wp_validate_auth_cookie( string $cookie, string $scheme ): int {
		return $GLOBALS['user'];
	}
	function wp_verify_nonce( string $nonce, string $action ): bool {
		return 'valid' === $nonce && 'wp_rest' === $action;
	}
	function wp_get_session_token(): string {
		return 'token';
	}
	final class WP_Session_Tokens {
		public static function get_instance( int $user ): self {
			return new self();
		}
		public function verify( string $token ): bool {
			return 'token' === $token;
		}
	}
	function user_can( int $user, string $capability ): bool {
		return in_array( $capability, $GLOBALS['caps'][ $user ] ?? array(), true );
	}
	function current_user_can( string $capability ): bool {
		return user_can( $GLOBALS['user'], $capability );
	}
	function get_users( array $args ): array {
		return array( (object) array( 'ID' => 7, 'display_name' => 'Ana' ) );
	}
	function register_rest_route( string $namespace, string $route, array $args ): void {
		$GLOBALS['routes'][ $args['methods'] . ' ' . $route ] = $args;
	}
	function add_submenu_page( string $parent, string $title, string $label, string $capability, string $slug, callable $callback ): string {
		return 'hook_' . $slug;
	}
	function get_current_screen(): object {
		return (object) array( 'id' => '' );
	}
	function get_stylesheet_directory_uri(): string {
		return 'https://theme.test';
	}
	function wp_enqueue_style( string $handle, string $src = '', array $deps = array(), string $version = '' ): void {}
	function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string $version = '', bool $footer = false ): void {}
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
		$key = $hook . '|' . $args[0] . '|' . $group;
		if ( $unique && isset( $GLOBALS['as_pending'][ $key ] ) ) {
			return 0;
		}
		$GLOBALS['as_pending'][ $key ] = true;
		$GLOBALS['queue'][]            = $args[0];
		return 1;
	}
	function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}
	function get_option( string $name, mixed $default = false ): mixed {
		return $GLOBALS['options'][ $name ] ?? $default;
	}
	function update_option( string $name, mixed $value ): bool {
		$GLOBALS['options'][ $name ] = $value;
		return true;
	}
	function delete_option( string $name ): bool {
		unset( $GLOBALS['options'][ $name ] );
		return true;
	}
	function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
		return isset( $GLOBALS['scheduled'][ $hook ] );
	}
	function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
		$GLOBALS['scheduled'][ $hook ] = $interval;
		return 1;
	}
	/** Ninguna prueba puede salir a la red. */
	function wp_remote_post(): never {
		throw new RuntimeException( 'network_forbidden' );
	}
	function wp_remote_request(): never {
		throw new RuntimeException( 'network_forbidden' );
	}
	final class WooCommerce {}
	final class WP_Error {
		public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	}
	final class WP_REST_Response {
		public function __construct( public mixed $data, public int $status, public array $headers = array() ) {}
	}
	final class WP_REST_Request {
		public function __construct( private string $method, private string $route, private array $params, private array $body, private array $query, private string $nonce, private string $key ) {}
		public function get_method(): string {
			return $this->method;
		}
		public function get_header( string $name ): string {
			return match ( strtolower( $name ) ) {
				'x-wp-nonce' => $this->nonce,
				'idempotency-key' => $this->key,
				'content-type' => 'application/json',
				default => '',
			};
		}
		public function get_url_params(): array {
			return $this->params;
		}
		public function get_body(): string {
			return 'GET' === $this->method ? '' : (string) json_encode( $this->body );
		}
		public function get_query_params(): array {
			return $this->query;
		}
		public function get_route(): string {
			return $this->route;
		}
	}
	final class Msg02ModDb {
		public string $last_error = '';
		public string $options;
		public string $charset    = 'utf8mb4';
		public string $collate    = 'utf8mb4_unicode_ci';
		public function __construct( public mysqli $connection, public string $prefix ) {
			$this->options = $prefix . 'options';
		}
		public function suppress_errors( bool $value = true ): bool {
			return false;
		}
		public function prepare( string $sql, string|int ...$args ): string {
			$i = 0;
			return (string) preg_replace_callback(
				'/%[sd]/',
				function ( array $m ) use ( &$i, $args ): string {
					$v = $args[ $i++ ];
					return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
				},
				$sql
			);
		}
		public function query( string $sql ): int|bool {
			$r                = $this->connection->query( $sql );
			$this->last_error = $this->connection->error;
			return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
		}
		public function get_results( string $sql, string $format = ARRAY_A ): array {
			$r                = $this->connection->query( $sql );
			$this->last_error = $this->connection->error;
			return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
		}
		public function get_col( string $sql ): array {
			return array_column( $this->get_results( $sql ), 'id' );
		}
		public function get_row( string $sql, string $format = ARRAY_A ): ?array {
			return $this->get_results( $sql )[0] ?? null;
		}
		public function get_var( string $sql ): ?string {
			$row = $this->get_row( $sql );
			return null === $row ? null : (string) reset( $row );
		}
	}
	class_alias( Msg02ModDb::class, 'wpdb' );

	function msg02m_check( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( 'MSG02: ' . $message );
		}
	}
	function msg02m_count( string $table, string $where = '1=1' ): int {
		$db = $GLOBALS['wpdb'];
		return (int) $db->get_var( "SELECT COUNT(*) FROM `{$db->prefix}bsc_chat_{$table}` WHERE {$where}" );
	}
	function msg02m_drain(): void {
		for ( $round = 0; $round < 10; $round++ ) {
			$guard = 0;
			while ( $GLOBALS['queue'] && $guard++ < 200 ) {
				$id = array_shift( $GLOBALS['queue'] );
				unset( $GLOBALS['as_pending'][ 'bsc_chat_job|' . $id . '|bsc-chat' ] );
				msg02m_do( 'bsc_chat_job', $id );
			}
			if ( 0 === msg02m_count( 'jobs', "state='pending' AND kind IN ('meta_ingest_whatsapp','meta_ingest_instagram','assistant.turn','message.send')" ) ) {
				return;
			}
			usleep( 300000 );
			msg02m_do( 'bsc_chat_watchdog' );
		}
	}
	function msg02m_call( string $method, string $path, array $body = array() ): WP_REST_Response|WP_Error {
		$binding = $GLOBALS['routes'][ $method . ' ' . $path ] ?? null;
		msg02m_check( null !== $binding, 'ruta no registrada ' . $method . ' ' . $path );
		$request = new WP_REST_Request( $method, '/bsc-chat/v1' . $path, array(), $body, array(), 'valid', wp_generate_uuid4() );
		$allowed = $binding['permission_callback']( $request );
		return true === $allowed ? $binding['callback']( $request ) : $allowed;
	}
	function msg02m_event( string $account, string $event_id, string $text, string $sender ): ChannelEvent {
		return new ChannelEvent( new InboundEvent( 'whatsapp', $account, $sender, $event_id, 'm-' . $event_id, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), 'message.text', $text, true );
	}

	/** Entrega las salidas pendientes sin esperar su hora real: el reloj del módulo es el manual. */
	function msg02m_drain_sends( Msg02ModDb $db, string $prefix ): void {
		$db->query( "UPDATE `{$prefix}bsc_chat_jobs` SET due_at='2000-01-01 00:00:00' WHERE state='pending' AND kind='message.send'" );
		foreach ( $db->get_col( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE state='pending' AND kind='message.send' ORDER BY created_at,id" ) as $job ) {
			msg02m_do( 'bsc_chat_job', $job );
		}
	}

	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		fwrite( STDERR, "MSG02/Module requiere MySQL desechable autorizado.\n" );
		exit( 1 );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	if ( ! $connection instanceof mysqli ) {
		exit( 1 );
	}
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$exit   = 0;
	foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WHATSAPP_ACCOUNT', 'BSC_CHAT_INSTAGRAM_ACCOUNT' ) as $variable ) {
		putenv( $variable );
	}
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
	try {
		msg02m_check( true === $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ), 'options' );
		$db              = new Msg02ModDb( $connection, $prefix );
		$GLOBALS['wpdb'] = $db;
		require dirname( __DIR__, 2 ) . '/index.php';
		/** Transporte que solo anota lo que recibe. */
		final class Msg02ModTransport implements BSC\Chat\Ports\ChannelAdapter {
			/** @var list<array{string,string,string}> */
			public array $sent = array();
			public function normalize( array $data ): InboundEvent {
				throw new LogicException( 'unused' );
			}
			public function send( string $account, string $sender, string $body ): BSC\Chat\Application\Data\DeliveryResult {
				$this->sent[] = array( $account, $sender, $body );
				return new BSC\Chat\Application\Data\DeliveryResult( Delivery::Sent, 'fake-' . count( $this->sent ) );
			}
		}
		/** Reloj manual: la espera se prueba moviéndolo, sin dormir. */
		final class Msg02Clock implements Clock {
			public function __construct( public DateTimeImmutable $at ) {}
			public function now(): DateTimeImmutable {
				return $this->at;
			}
			public function move( string $by ): void {
				$this->at = $this->at->modify( $by );
			}
		}
		Module::install();
		putenv( 'BSC_CHAT_ENABLED=1' );
		putenv( 'BSC_CHAT_SIMULATE=1' );
		// En simulación la espera de fábrica es cero. Aquí se fija como en un canal real.
		putenv( 'BSC_CHAT_TURN_WAIT=3' );
		putenv( 'BSC_CHAT_TURN_CAP=10' );
		msg02m_do( 'after_setup_theme' );
		msg02m_check( 'simulation' === Module::mode(), 'modo simulación' );
		msg02m_do( 'rest_api_init' );
		$t0    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$clock = new Msg02Clock( $t0 );
		Module::override( 'clock', $clock );
		$transport = new Msg02ModTransport();
		Module::override( 'transport', $transport );
		Module::override(
			'catalog',
			array(
				'messages/es_CO/greeting.md'       => array( 'text' => '¡Hola! Soy el asistente de BSC. ¿Qué buscas hoy?' ),
				'messages/es_CO/bot-disclosure.md' => array( "text" => "## intro\nHola, soy el asistente automático de BSC.\n\n## identity\nSoy el asistente automático de BSC, no una persona.\n\n## handoff\nSoy el asistente automático de BSC. Te paso con una asesora del equipo." ),
				'messages/es_CO/wait-estimate.md'  => array( 'text' => "## no_time\nNo tengo datos suficientes para darte un tiempo de espera." ),
			)
		);
		$account         = 'bsc-simulacion-wa';
		$GLOBALS['user'] = 7;
		$status          = msg02m_call( 'POST', '/pause', array( 'version' => 1, 'channel' => 'whatsapp', 'paused' => false ) );
		msg02m_check( $status instanceof WP_REST_Response && 200 === $status->status, 'habilitar las salidas' );

		$invoke = static fn( string $method, mixed ...$args ): mixed => ( new ReflectionMethod( Module::class, $method ) )->invoke( null, ...$args );
		$turns  = $invoke( 'turns' );
		$chat   = $invoke( 'chat' );
		$known  = array();
		$ev     = static function ( string $sender, string $id, string $text, int $ms, string $kind = 'message.text' ) use ( $account, $t0 ): ChannelEvent {
			$at = $t0->modify( ( $ms < 0 ? '-' : '+' ) . abs( $ms ) . ' milliseconds' );
			return new ChannelEvent( new InboundEvent( 'whatsapp', $account, $sender, $id, 'm-' . $id, $at ), $kind, 'message.text' === $kind ? $text : null, 'message.text' === $kind );
		};
		// Recibe y procesa el ingreso al instante: el trabajo de ingreso no es lo que se prueba aquí.
		$say = static function ( ChannelEvent $event ) use ( $db, $prefix ): void {
			Module::receive( array( $event ) );
			$db->query( "UPDATE `{$prefix}bsc_chat_jobs` SET due_at='2000-01-01 00:00:00' WHERE state='pending' AND kind LIKE 'meta_ingest_%'" );
			foreach ( $db->get_col( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE state='pending' AND kind LIKE 'meta_ingest_%' ORDER BY created_at,id" ) as $job ) {
				msg02m_do( 'bsc_chat_job', $job );
			}
		};
		$thread = static function () use ( $db, $prefix, &$known ): string {
			foreach ( $db->get_col( "SELECT id FROM `{$prefix}bsc_chat_threads` ORDER BY id" ) as $id ) {
				if ( ! in_array( $id, $known, true ) ) {
					$known[] = $id;
					return $id;
				}
			}
			throw new RuntimeException( 'MSG02: no apareció un hilo nuevo' );
		};
		$jobs    = static fn( string $id, string $state = 'pending' ): array => $db->get_col( "SELECT id FROM `{$prefix}bsc_chat_jobs` WHERE thread_id='{$id}' AND kind='assistant.turn' AND state='{$state}' ORDER BY created_at,id" );
		$due     = static function ( string $id ) use ( $db, $prefix ): string {
			return (string) $db->get_var( "SELECT due_at FROM `{$prefix}bsc_chat_jobs` WHERE thread_id='{$id}' AND kind='assistant.turn' AND state='pending' ORDER BY created_at DESC LIMIT 1" );
		};
		$run     = static function ( string $id ) use ( $jobs ): void {
			foreach ( $jobs( $id ) as $job ) {
				msg02m_do( 'bsc_chat_job', $job );
			}
		};
		$outputs = static fn( string $id ): int => msg02m_count( 'messages', "thread_id='{$id}' AND author IN ('bot','system')" );
		$marks   = static fn( string $id ): array => array_map( static fn( array $row ): string => (string) $row['result_ref'], $db->get_results( "SELECT result_ref FROM `{$prefix}bsc_chat_events` WHERE thread_id='{$id}' AND kind='message.text' ORDER BY received_at,id" ) );
		$bodies  = static fn( string $id ): array => array_map( static fn( array $row ): string => $row['author'] . '/' . $row['delivery'], $db->get_results( "SELECT author,delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id='{$id}' ORDER BY sequence_no" ) );

		// La hora de recepción la guarda la base con el reloj real: cada caso parte del reloj real para que la espera y el tope sean coherentes.
		$reset = static function () use ( $clock ): void {
			$clock->at = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		};
		$all_marked = static fn( array $marks, string $token ): bool => array() !== $marks && array() === array_filter( $marks, static fn( string $mark ): bool => $mark !== $token );

		$reset();
		// 1. Ráfaga de tres mensajes en menos de 2 s: una espera, un turno y una sola salida que cubre los tres.
		$say( $ev( 'cliente-1', 'e1', 'hola', 0 ) );
		$a = $thread();
		$say( $ev( 'cliente-1', 'e2', 'una pregunta', 600 ) );
		$say( $ev( 'cliente-1', 'e3', 'eres un bot?', 1500 ) );
		msg02m_check( 1 === count( $jobs( $a ) ) && 2 === count( $jobs( $a, 'cancelled' ) ), '1: un solo turno vigente y dos superados: ' . json_encode( array( $jobs( $a ), $jobs( $a, 'cancelled' ) ) ) );
		msg02m_check( $clock->at->modify( '+3 seconds' )->format( 'Y-m-d H:i:s.u' ) === $due( $a ), '1: el turno vence con la espera sobre el reloj inyectado: ' . $due( $a ) );
		$burst = $turns->burst( $a );
		msg02m_check( "hola\nuna pregunta\neres un bot?" === $burst['text'] && 3 === count( $burst['ids'] ) && ! $burst['interrupted'], '1: la ráfaga se une en orden: ' . json_encode( $burst ) );
		$run( $a );
		msg02m_check( 0 === $outputs( $a ) && array( '', '', '' ) === $marks( $a ), '1: antes de vencer no sale nada' );
		$clock->move( '+3 seconds' );
		$run( $a );
		$token = $marks( $a )[0];
		msg02m_check( 1 === $outputs( $a ) && '' !== $token && $all_marked( $marks( $a ), $token ), '1: una sola salida cubre los tres mensajes: ' . json_encode( array( $outputs( $a ), $marks( $a ) ) ) );
		msg02m_check( array( 'customer/received', 'customer/received', 'customer/received', 'system/internal' ) === $bodies( $a ), '1: el hilo conserva cada mensaje y una sugerencia: ' . json_encode( $bodies( $a ) ) );
		msg02m_check( null === $turns->burst( $a ), '1: nada queda sin responder' );
		$run( $a );
		msg02m_check( 1 === $outputs( $a ), '1: repetir el trabajo no responde otra vez' );

		$reset();
		// 2. Fuera de orden, misma hora y reintento del webhook: cada mensaje una vez, en el orden en que se escribieron.
		$say( $ev( 'cliente-2', 'f1', 'del tónico', 2000 ) );
		$b = $thread();
		$say( $ev( 'cliente-2', 'f2', 'quiero dos', 1000 ) );
		$say( $ev( 'cliente-2', 'f2', 'quiero dos', 1000 ) );
		$say( $ev( 'cliente-2', 'f3', 'mejor una', 2000 ) );
		$say( $ev( 'cliente-2', 'f0', 'mensaje viejo', -600000 ) );
		msg02m_check( 4 === msg02m_count( 'messages', "thread_id='{$b}' AND author='customer'" ), '2: cada mensaje una vez, el reintento no se duplica (3 + el viejo): ' . msg02m_count( 'messages', "thread_id='{$b}' AND author='customer'" ) );
		msg02m_check( 1 === count( $jobs( $b ) ), '2: un solo turno vigente' );
		$burst = $turns->burst( $b );
		msg02m_check( "quiero dos\ndel tónico\nmejor una" === $burst['text'], '2: orden por hora escrita y, con la misma hora, por llegada: ' . json_encode( $burst['text'] ) );
		msg02m_check( 1 === count( array_filter( $marks( $b ), static fn( string $mark ): bool => 'stale' === $mark ) ), '2: un mensaje fuera de la ventana no entra en el turno: ' . json_encode( $marks( $b ) ) );
		$clock->move( '+3 seconds' );

		$reset();
		// 3. Baja durante la espera: ninguna salida; lo que llegue después forma un turno nuevo.
		$say( $ev( 'cliente-3', 'g1', 'quiero dos', 0 ) );
		$c = $thread();
		$say( $ev( 'cliente-3', 'g2', 'BAJA', 500 ) );
		$clock->move( '+3 seconds' );
		$run( $c );
		msg02m_check( 0 === $outputs( $c ) && array( 'skipped', 'skipped' ) === $marks( $c ), '3: la baja invalida la salida: ' . json_encode( array( $outputs( $c ), $marks( $c ) ) ) );
		$say( $ev( 'cliente-3', 'g3', 'eres un bot?', 5000 ) );
		$burst = $turns->burst( $c );
		msg02m_check( 'eres un bot?' === $burst['text'] && 1 === count( $burst['ids'] ), '3: lo anterior a la baja no reaparece: ' . json_encode( $burst ) );

		$reset();
		// 4. Toma humana durante la espera: la salida se invalida y no reaparece cuando el hilo vuelva al bot.
		$say( $ev( 'cliente-4', 'h1', 'eres un bot?', 0 ) );
		$d      = $thread();
		$before = $chat->get( $d, 1 );
		$chat->save( $before->take( 7 ), $before->version );
		$clock->move( '+3 seconds' );
		$run( $d );
		msg02m_check( 0 === $outputs( $d ) && array( 'skipped' ) === $marks( $d ), '4: la toma humana invalida la salida: ' . json_encode( array( $outputs( $d ), $marks( $d ) ) ) );
		msg02m_check( 7 === $chat->get( $d, 1 )?->owner_id, '4: el hilo sigue con la asesora' );

		$reset();
		// 5. Llega otro mensaje mientras se genera: la salida con la versión vieja se descarta y una sola respuesta cubre ambos.
		$say( $ev( 'cliente-5', 'i1', 'hola', 0 ) );
		$e = $thread();
		$say( $ev( 'cliente-5', 'i2', 'una pregunta', 400 ) );
		$clock->move( '+3 seconds' );
		$burst  = $turns->burst( $e );
		$seen   = $chat->get( $e, 1 );
		$say( $ev( 'cliente-5', 'i3', 'eres un bot?', 900 ) );
		$cover  = new ReflectionProperty( Module::class, 'turn_cover' );
		$cover->setValue( null, array( 'thread' => $e, 'ids' => $burst['ids'], 'token' => 'worker-viejo' ) );
		$result = $invoke( 'process_turn' )->handle( $e, 1, $seen->generation, $seen->version, $burst['text'] );
		$cover->setValue( null, null );
		msg02m_check( 'discarded' === $result && 0 === $outputs( $e ) && array( '', '', '' ) === $marks( $e ), '5: la salida con la versión vieja se descarta sin cubrir nada: ' . json_encode( array( $result, $outputs( $e ), $marks( $e ) ) ) );
		$clock->move( '+3 seconds' );
		$run( $e );
		msg02m_check( 1 === $outputs( $e ) && $all_marked( $marks( $e ), $marks( $e )[0] ) && '' !== $marks( $e )[0], '5: una sola respuesta a la versión consolidada: ' . json_encode( array( $outputs( $e ), $marks( $e ) ) ) );

		$reset();
		// 6. Dos trabajadores y una caída tras persistir: ni una segunda respuesta ni un segundo marcado.
		$say( $ev( 'cliente-6', 'j1', 'hola', 0 ) );
		$f = $thread();
		$say( $ev( 'cliente-6', 'j2', 'eres un bot?', 300 ) );
		$clock->move( '+3 seconds' );
		$burst = $turns->burst( $f );
		$seen  = $chat->get( $f, 1 );
		$cover->setValue( null, array( 'thread' => $f, 'ids' => $burst['ids'], 'token' => 'worker-a' ) );
		$first = $invoke( 'process_turn' )->handle( $f, 1, $seen->generation, $seen->version, $burst['text'] );
		// El trabajador B leyó lo mismo antes de que A confirmara: con la versión vieja no puede publicar.
		$second = $invoke( 'process_turn' )->handle( $f, 1, $seen->generation, $seen->version, $burst['text'] );
		$cover->setValue( null, null );
		msg02m_check( 'suggested' === $first && 'discarded' === $second && 1 === $outputs( $f ), '6: solo el primer trabajador publica: ' . json_encode( array( $first, $second, $outputs( $f ) ) ) );
		// A cae antes de cerrar su trabajo: el trabajo sigue pendiente y la recuperación lo reintenta.
		msg02m_check( 1 === count( $jobs( $f ) ), '6: el trabajo de A quedó sin cerrar' );
		$run( $f );
		msg02m_check( 1 === $outputs( $f ) && array( 'worker-a', 'worker-a' ) === $marks( $f ), '6: la recuperación no duplica la respuesta ni el marcado: ' . json_encode( array( $outputs( $f ), $marks( $f ) ) ) );
		// El marcado atómico rechaza a quien llega tarde, aun con la versión correcta.
		try {
			$invoke( 'work' )->run( static fn() => $turns->cover( $f, $burst['ids'], 'worker-b' ) );
			msg02m_check( false, '6: un segundo marcado debía fallar' );
		} catch ( RuntimeException $error ) {
			msg02m_check( 'turn_already_covered' === $error->getMessage(), '6: error del segundo marcado: ' . $error->getMessage() );
		}

		$reset();
		// 7. Otra conversación avanza sin esperar a la que sigue en espera.
		$say( $ev( 'cliente-7', 'k1', 'eres un bot?', 0 ) );
		$g = $thread();
		$clock->move( '+2 seconds' );
		$say( $ev( 'cliente-8', 'l1', 'eres un bot?', 0 ) );
		$h = $thread();
		$clock->move( '+1 seconds' );
		$run( $g );
		$run( $h );
		msg02m_check( 1 === $outputs( $g ) && 0 === $outputs( $h ) && 1 === count( $jobs( $h ) ), '7: la conversación vencida responde y la otra sigue esperando: ' . json_encode( array( $outputs( $g ), $outputs( $h ) ) ) );
		$clock->move( '+2 seconds' );
		$run( $h );
		msg02m_check( 1 === $outputs( $h ), '7: la otra responde cuando vence' );

		$reset();
		// 8. Un eco, un estado de entrega y una nota jamás abren un turno de clienta.
		$turn_jobs = msg02m_count( 'jobs', "kind='assistant.turn'" );
		$messages  = msg02m_count( 'messages' );
		$say( $ev( 'cliente-1', 'echo1', '', 0, 'message.echo' ) );
		$say( $ev( 'cliente-1', 'read1', '', 0, 'status.read' ) );
		msg02m_check( $turn_jobs === msg02m_count( 'jobs', "kind='assistant.turn'" ) && $messages === msg02m_count( 'messages' ), '8: un eco o un estado no abren turno ni mensajes' );

		// 9. Con el canal en automático la salida es del bot: una sola entrega a la ráfaga, y un mensaje tardío abre un turno nuevo que cubre solo ese mensaje.
		$reset();
		$levels = new BSC\Chat\Infrastructure\Db\AutonomyStore( $db, new BSC\Chat\Infrastructure\Db\UnitOfWork( $db ) );
		msg02m_check( true === $levels->set_level( 'greeting', 'whatsapp', BSC\Chat\Domain\Assistant\AutonomyLevel::Suggest, BSC\Chat\Domain\Assistant\AutonomyLevel::Template, 7, 'MSG02', new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ), '9: nivel automático para el saludo' );
		$say( $ev( 'cliente-9', 'm1', 'hola', 0 ) );
		$i = $thread();
		$say( $ev( 'cliente-9', 'm2', 'eres un bot?', 500 ) );
		$clock->move( '+3 seconds' );
		$run( $i );
		msg02m_drain_sends( $db, $prefix );
		msg02m_check( 1 === count( $transport->sent ) && 'cliente-9' === $transport->sent[0][1], '9: una sola entrega a la ráfaga: ' . json_encode( $transport->sent ) );
		msg02m_check( 'bot' === $db->get_var( "SELECT author FROM `{$prefix}bsc_chat_messages` WHERE thread_id='{$i}' AND author<>'customer' LIMIT 1" ), '9: la salida es del bot' );
		$reset();
		$say( $ev( 'cliente-9', 'm3', 'eres un bot?', 200 ) );
		$burst = $turns->burst( $i );
		msg02m_check( 1 === count( $jobs( $i ) ) && 'eres un bot?' === $burst['text'] && 1 === count( $burst['ids'] ), '9: el mensaje tardío abre un turno que cubre solo ese mensaje: ' . json_encode( array( $jobs( $i ), $burst ) ) );
		$clock->move( '+3 seconds' );
		$run( $i );
		msg02m_drain_sends( $db, $prefix );
		msg02m_check( 2 === count( $transport->sent ), '9: el mensaje tardío recibe su propia respuesta: ' . json_encode( $transport->sent ) );
		// 10. Riesgo al principio de una ráfaga larga: el hilo pasa a una persona y nada de lo anterior vuelve en un turno posterior.
		$reset();
		$say( $ev( 'cliente-10', 'r0', 'estoy embarazada, puedo usar retinol?', 0 ) );
		$j = $thread();
		for ( $n = 1; $n < 15; $n++ ) {
			$say( $ev( 'cliente-10', 'r' . $n, 'quiero saber más ' . $n, $n * 100 ) );
		}
		msg02m_check( 15 === count( $marks( $j ) ) && array() === array_filter( $marks( $j ), static fn( string $mark ): bool => 'skipped' !== $mark ), '10: con el hilo fuera del bot, nada queda sin marcar: ' . json_encode( $marks( $j ) ) );
		$was = $chat->get( $j, 1 );
		msg02m_check( 'waiting' === $was->state->value, '10: el riesgo deja el hilo en espera: ' . $was->state->value );
		$taken = $was->take( 7 );
		$chat->save( $taken, $was->version );
		$done = $taken->resolve( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
		$chat->save( $done, $taken->version );
		$say( $ev( 'cliente-10', 'r-nuevo', 'quiero un tonico', 600000 ) );
		$burst = $turns->burst( $j );
		msg02m_check( 'quiero un tonico' === $burst['text'] && 1 === count( $burst['ids'] ), '10: el turno nuevo cubre solo lo posterior a la resolución: ' . json_encode( $burst ) );

		// 11. Riesgo en una línea que no llegó al texto del modelo: la ruta forzada deriva a una persona sin responder.
		$reset();
		$say( $ev( 'cliente-11', 'z0', 'hola', 0 ) );
		$k    = $thread();
		$seen = $chat->get( $k, 1 );
		$out  = $invoke( 'process_turn' )->handle( $k, 1, $seen->generation, $seen->version, 'quiero un tonico', 'text', true );
		msg02m_check( 'handoff' === $out && 'waiting' === $chat->get( $k, 1 )->state->value && 0 === $outputs( $k ), '11: el riesgo forzado deriva y no responde: ' . $out );
		echo "MSG02/Module OK\n";
	} catch ( Throwable $error ) {
		fwrite( STDERR, 'MSG02/Module falló: ' . get_class( $error ) . ' ' . $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
		$exit = 1;
	} finally {
		$result = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
	exit( $exit );
}

function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

function msg02_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'MSG02: ' . $message );
	}
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

// Parte principal: reglas puras del orden, la espera y la baja.
$utc  = new DateTimeZone( 'UTC' );
$base = new DateTimeImmutable( '2026-12-20T10:00:00.000000', $utc );
$line = static fn( string $id, string $text, int $ms, int $arrival ): array => array( 'id' => $id, 'text' => $text, 'at' => $base->modify( ( $ms < 0 ? '-' : '+' ) . abs( $ms ) . ' milliseconds' ), 'arrival' => $arrival );
// Orden por hora escrita, desempate por llegada, repetidos una vez.
$fold = ConversationTurn::fold( array( $line( 'c', 'mejor una', 2000, 0 ), $line( 'a', 'quiero dos', 1000, 1 ), $line( 'b', 'del tónico', 1000, 2 ), $line( 'a', 'quiero dos', 1000, 3 ) ) );
msg02_check( "quiero dos\ndel tónico\nmejor una" === $fold['text'] && array( 'a', 'b', 'c' ) === $fold['ids'] && 'b' === $fold['last'] && ! $fold['interrupted'], 'fold: orden y repetidos: ' . json_encode( $fold ) );
// La misma entrada en otro orden de llegada da el mismo texto cuando las horas difieren.
$swap = ConversationTurn::fold( array( $line( 'a', 'quiero dos', 1000, 2 ), $line( 'c', 'mejor una', 2000, 1 ), $line( 'b', 'del tónico', 1500, 0 ) ) );
msg02_check( "quiero dos\ndel tónico\nmejor una" === $swap['text'], 'fold: invertir la llegada no cambia el orden escrito' );
// Una baja interrumpe lo que llegó hasta ella; lo posterior es un turno nuevo.
$stop = ConversationTurn::fold( array( $line( 'a', 'quiero dos', 0, 0 ), $line( 'b', 'BAJA', 100, 1 ) ) );
msg02_check( $stop['interrupted'] && array() === $stop['ids'] && array( 'a', 'b' ) === $stop['skipped'] && '' === $stop['text'], 'fold: la baja interrumpe el turno' );
$after = ConversationTurn::fold( array( $line( 'a', 'BAJA', 0, 0 ), $line( 'b', 'hola', 100, 1 ) ) );
msg02_check( ! $after['interrupted'] && 'hola' === $after['text'] && array( 'a' ) === $after['skipped'], 'fold: lo posterior a la baja forma otro turno' );
// Un texto muy largo conserva las líneas más recientes y avisa de lo omitido.
$many = array();
for ( $i = 0; $i < 20; $i++ ) {
	$many[] = $line( 'm' . $i, 'línea ' . $i, $i * 10, $i );
}
$cut = ConversationTurn::fold( $many );
msg02_check( ConversationTurn::MAX_LINES === count( explode( "\n", $cut['text'] ) ) && str_ends_with( $cut['text'], 'línea 19' ) && 8 === $cut['dropped'] && 20 === count( $cut['ids'] ), 'fold: tope de líneas: ' . json_encode( $cut['dropped'] ) );
// El riesgo en una línea que no cabe en el texto del modelo se conserva.
$long = array( $line( 'p0', 'hola', 0, 0 ), $line( 'p1', 'estoy embarazada, puedo usar retinol?', 10, 1 ) );
for ( $i = 2; $i < 15; $i++ ) {
	$long[] = $line( 'p' . $i, 'quiero saber más ' . $i, $i * 10, $i );
}
$deep = ConversationTurn::fold( $long );
msg02_check( $deep['risky'] && ! str_contains( $deep['text'], 'embarazada' ) && 3 === $deep['dropped'], 'fold: riesgo en una línea descartada: ' . json_encode( array( $deep['risky'], $deep['dropped'] ) ) );
msg02_check( ! ConversationTurn::fold( array( $line( 'a', 'quiero dos', 0, 0 ) ) )['risky'], 'fold: sin riesgo' );
// Espera con reloj inyectado, con tope desde el primero sin responder.
msg02_check( $base->modify( '+3 seconds' ) == ConversationTurn::due( $base, null, 3, 15 ), 'due: espera desde ahora' );
msg02_check( $base->modify( '+15 seconds' ) == ConversationTurn::due( $base->modify( '+14 seconds' ), $base, 3, 15 ), 'due: el tope desde el primer mensaje gana' );
msg02_check( $base->modify( '+60 seconds' ) == ConversationTurn::due( $base->modify( '+60 seconds' ), $base->modify( '-300 seconds' ), 3, 15 ), 'due: nunca antes de ahora' );
msg02_check( $base == ConversationTurn::due( $base, null, 0, 0 ), 'due: sin espera responde ya' );
// Ventana de los mensajes fuera de orden.
msg02_check( ConversationTurn::is_late( $base, $base->modify( '-30 seconds' ), null ) && ! ConversationTurn::is_late( $base, $base->modify( '-600 seconds' ), null ) && ! ConversationTurn::is_late( $base, $base->modify( '-30 seconds' ), $base->modify( '-10 seconds' ) ), 'is_late: ventana y resolución' );

$process = proc_open( array( PHP_BINARY, '-d', 'allow_url_fopen=0', __FILE__ ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, __DIR__, array_merge( getenv(), array( 'BSC_MSG02_MODULE' => '1' ) ) );
msg02_check( is_resource( $process ), 'no se pudo lanzar el recorrido de Module' );
$out  = (string) stream_get_contents( $pipes[1] );
$err  = (string) stream_get_contents( $pipes[2] );
$code = proc_close( $process );
msg02_check( 0 === $code && str_contains( $out, 'MSG02/Module OK' ), 'Module: ' . trim( $err . ' ' . $out ) );
echo "MSG02 OK\n";

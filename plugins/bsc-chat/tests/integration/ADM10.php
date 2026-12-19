<?php
/**
 * Vínculo entre Pedidos BSC y el chat (ADM10) contra MySQL desechable.
 *
 * Usa tablas reales, cifrado real, `ChatStore`, `SendReply`, `RequestGuard` y `TeamPolicy` reales. WordPress y
 * WooCommerce son dobles. Cada escenario parte de tablas vacías y no depende de otro: corren en orden, en orden
 * inverso y otra vez en orden, y al final no queda ninguna tabla ni fila.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\OrderLink;
use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Inbox\SendReply;
use BSC\Chat\Application\Inbox\StartFromOrder;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ReplyQueue;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\TeamAccess;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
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
require_once dirname( __DIR__ ) . '/Fakes/FixedClock.php';
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

// ------------------------------------------------------------------ Dobles de WordPress
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( string $url ): string {
	return preg_match( '#^(https?://|mailto:)#', $url ) ? htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) : '';
}
function esc_textarea( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function admin_url( string $path = '' ): string {
	return 'https://sitio.test/wp-admin/' . $path;
}
$GLOBALS['wp_caps'] = array();
function get_current_user_id(): int {
	return 7;
}
function user_can( int $user, string $capability ): bool {
	return 7 === $user && in_array( $capability, $GLOBALS['wp_caps'], true );
}
function wc_get_order( int $id ): mixed {
	return false;
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-4' . substr( $b, 13, 3 ) . '-a' . substr( $b, 17, 3 ) . '-' . substr( $b, 20, 12 );
}
function wp_json_encode( mixed $value, int $flags = 0 ): string {
	return json_encode( $value, $flags | JSON_THROW_ON_ERROR );
}

/** Adaptador CLI de una conexión real, con la forma de wpdb que usan los almacenes. */
class ADM10Connection {
	public string $last_error = '';

	/** @var list<string> Consultas recibidas. */
	public array $log = array();

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}

	/** @param bool $suppress Silenciar errores. */
	public function suppress_errors( bool $suppress = true ): bool {
		return false;
	}
}
class_alias( ADM10Connection::class, 'wpdb' );

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function adm10_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ADM10: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function adm10_uuid(): string {
	return wp_generate_uuid4();
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM10 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $link instanceof mysqli ) {
	fwrite( STDERR, "ADM10 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new ADM10Connection( $link, $prefix );
$tables = array( 'identities', 'threads', 'messages', 'consents', 'orders', 'events', 'jobs', 'changes' );
$exit   = 0;
$root   = dirname( __DIR__, 2 );
$p      = $prefix . 'bsc_chat_';

try {
	adm10_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$ddl = require $root . '/migrations/001_tables.php';
	foreach ( $tables as $table ) {
		adm10_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
	}

	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $db );
	$audit  = new AuditStore( $db, $work );
	$chat   = new ChatStore( $db, $work, $crypto, $audit );
	$queue  = new ReplyQueue( $db, $work );
	$clock  = new FixedClock( new DateTimeImmutable( '2026-12-10 12:00:00', new DateTimeZone( 'UTC' ) ) );

	// Estado de los dobles, reiniciado en cada escenario.
	$caps    = array();
	$members = array();
	$orders  = array();
	$inbox   = 'https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox';
	$actor   = 7;
	$gates   = array();
	$gate    = static function ( string $thread, string $channel ) use ( &$gates ): string {
		if ( ( $gates['throw'] ?? false ) ) {
			throw new RuntimeException( 'gate_down' );
		}
		return (string) ( $gates[ $channel ] ?? '' );
	};
	$access  = new class( $caps, $members, $actor ) implements TeamAccess {
		/** @param list<string> $caps @param list<string> $members */
		public function __construct( public array &$caps, public array &$members, public int &$actor ) {}
		public function session_active( int $user_id ): bool {
			return $user_id === $this->actor;
		}
		public function member( int $user_id, int $account, int $team, string $channel ): bool {
			return 1 === $account && 1 === $team && in_array( $channel, $this->members, true );
		}
		public function capable( int $user_id, string $capability ): bool {
			return in_array( $capability, $this->caps, true );
		}
	};
	$policy = new TeamPolicy( $access );
	$guard  = new RequestGuard( $policy, $db, $work, $crypto );
	$once   = static fn( int $by, string $route, string $key, array $body, callable $authorize, callable $command ): array => $guard->command( $by, $route, 'POST', $key, $body, $authorize, $command );
	$window = new WindowStatus(
		new ChannelPolicy(
			$clock,
			array(
				'whatsapp'  => array( 'window' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ),
				'instagram' => array( 'window' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ),
			)
		),
		$clock
	);
	$reply  = new SendReply( $chat, $work, $policy->allows( ... ), static function ( $thread ) use ( $queue ): void {
		$queue->enqueue( $thread );
	} );
	$start  = new StartFromOrder( $chat, $work, $reply, $window, OrderLink::locator( $db ), $policy->allows( ... ), $gate );

	/** Construye el vínculo con el estado actual de los dobles. */
	$make = static function ( bool $enabled = true, ?int $as = null, bool $with_once = true, ?string $base = null ) use ( &$caps, &$orders, &$inbox, &$actor, $db, $start, $once ): OrderLink {
		return new OrderLink(
			$db,
			$as ?? $actor,
			$start,
			static fn( string $capability ): bool => in_array( $capability, $caps, true ),
			static fn( int $order ): ?array => $orders[ $order ] ?? null,
			static fn(): string => $base ?? $inbox,
			static fn( string $action ): string => 'nonce-' . $action,
			static fn( string $nonce, string $action ): bool => 'nonce-' . $action === $nonce,
			adm10_uuid( ... ),
			$with_once ? $once : null,
			$enabled
		);
	};

	$clean = static function () use ( $db, $p, $tables, &$caps, &$members, &$orders, &$inbox, &$gates, $access ): void {
		$gates = array();
		foreach ( $tables as $table ) {
			$db->query( "DELETE FROM `{$p}{$table}`" );
		}
		$caps       = array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign' );
		$members    = array( 'whatsapp', 'instagram', 'web' );
		$orders     = array();
		$inbox      = 'https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox';
		$access->caps    = &$caps;
		$access->members = &$members;
	};

	/**
	 * Hilo con su identidad. `inbound` es el último mensaje de la clienta.
	 *
	 * @return array{thread:string,identity:string}
	 */
	$thread = static function ( string $channel = 'whatsapp', string $state = 'human', ?int $owner = 7, ?string $inbound = '2026-12-10 10:00:00', int $team = 1 ) use ( $db, $p, $crypto ): array {
		$identity = adm10_uuid();
		$id       = adm10_uuid();
		$key      = bin2hex( $crypto->fingerprint( 'cuenta-' . $channel, 'account:' . $channel ) );
		$owner_s  = 'human' === $state && null !== $owner ? (string) $owner : 'NULL';
		$extra    = array(
			'waiting'  => ",waiting_since='2026-12-10 09:00:00',reason='handoff'",
			'resolved' => ",resolved_at='2026-12-10 09:30:00'",
		)[ $state ] ?? '';
		$in       = null === $inbound ? 'NULL' : "'{$inbound}'";
		adm10_check( 1 === $db->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX(SHA2('s{$identity}',256)),'x',NULL,NULL,UTC_TIMESTAMP(6))" ), 'identidad: ' . $db->last_error );
		adm10_check( 1 === $db->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,owner_id,last_inbound_at,last_activity_at) VALUES ('{$id}','{$identity}',{$team},'{$state}',{$owner_s},{$in},'2026-12-10 10:00:00')" ) && ( '' === $extra || 1 === $db->query( "UPDATE `{$p}threads` SET id=id{$extra} WHERE id='{$id}'" ) ), 'hilo: ' . $db->last_error );
		return array( 'thread' => $id, 'identity' => $identity );
	};

	/** Enlaza un pedido con un hilo, como lo deja SALE04, y registra sus datos en el doble de WooCommerce. */
	$bind = static function ( int $order, ?array $who, string $number = '', string $email = 'clienta@example.com' ) use ( $db, $p, &$orders ): void {
		$orders[ $order ] = array( 'number' => '' === $number ? (string) $order : $number, 'email' => $email );
		if ( null === $who ) {
			return;
		}
		$id   = adm10_uuid();
		$cart = adm10_uuid();
		adm10_check( 1 === $db->query( "INSERT INTO `{$p}orders` (id,thread_id,cart_id,cart_version,order_id,updated_at) VALUES ('{$id}','{$who['thread']}','{$cart}',1,{$order},UTC_TIMESTAMP(6))" ), 'vínculo: ' . $db->last_error );
	};

	/** Registra una decisión de permiso. */
	$consent = static function ( array $who, string $purpose, int $version, string $decision ) use ( $db, $p ): void {
		$id = adm10_uuid();
		adm10_check( 1 === $db->query( "INSERT INTO `{$p}consents` (id,identity_id,purpose,version,decision,source,policy_version,created_at) VALUES ('{$id}','{$who['identity']}','{$purpose}',{$version},'{$decision}','chat','v1','2026-11-01 10:00:00')" ), 'permiso: ' . $db->last_error );
	};

	/** Cuenta filas de una tabla. */
	$count = static fn( string $table, string $where = '1=1' ): int => (int) $db->get_var( "SELECT COUNT(*) FROM `{$p}{$table}` WHERE {$where}" );

	/** Lee la versión actual del hilo. */
	$version = static fn( array $who ): int => (int) $db->get_var( "SELECT version FROM `{$p}threads` WHERE id='{$who['thread']}'" );

	/** Cuerpo de un envío válido. */
	$post = static fn( int $order, int $version, string $text = 'Hola, tu pedido va en camino.', ?string $key = null, string $nonce = 'nonce-bsc_chat_order_write_%d' ): array => array(
		'order'    => (string) $order,
		'version'  => (string) $version,
		'key'      => $key ?? adm10_uuid(),
		'text'     => $text,
		'_wpnonce' => sprintf( $nonce, $order ),
	);

	/** Texto sin etiquetas del resultado. */
	$text = static fn( array $out ): string => preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $out['html'] ), ENT_QUOTES, 'UTF-8' ) );

	$scenarios = array();

	// --------------------------------------------------------------- Pedido del chat con hilo: enlace, envío y mensaje
	$scenarios['chat_con_hilo'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $count, $version, $db, $p ): void {
		$clean();
		$who = $thread();
		$bind( 5001, $who, '5001', 'ana@example.com' );
		$out  = $make()->view( 5001 );
		$html = $out['html'];
		adm10_check( 200 === $out['status'], 'estado 200: ' . $out['status'] );
		adm10_check( str_contains( $html, 'href="https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox&amp;thread=' . $who['thread'] . '"' ), 'enlace a la conversación del pedido' );
		adm10_check( str_contains( $html, 'method="post"' ) && str_contains( $html, 'name="_wpnonce" value="nonce-bsc_chat_order_write_5001"' ), 'formulario POST con nonce' );
		adm10_check( str_contains( $html, 'name="version" value="1"' ) && 1 === preg_match( '/name="key" value="[0-9a-f-]{36}"/', $html ), 'versión del hilo y clave de idempotencia' );
		adm10_check( ! str_contains( $html, ' disabled' ) && str_contains( $html, 'Escribir a la clienta' ), 'botón habilitado' );
		adm10_check( str_contains( $text( $out ), 'WhatsApp' ), 'canal del hilo' );
		adm10_check( ! str_contains( $html, 'name="thread' ), 'el formulario no confía en un hilo enviado por el navegador' );

		$sent = $make()->handle_post( $post( 5001, 1 ) );
		adm10_check( 'sent' === $sent['code'] && 200 === $sent['status'], 'envío aceptado: ' . json_encode( $sent ) );
		adm10_check( 1 === $count( 'messages', "thread_id='{$who['thread']}' AND author='agent' AND actor_id=7 AND delivery='pending' AND kind='text'" ), 'mensaje del agente en el hilo del pedido' );
		adm10_check( 1 === $count( 'jobs', "thread_id='{$who['thread']}' AND kind='message.send' AND state='pending'" ), 'intención de envío en cola, sin transporte' );
		adm10_check( 2 === $version( $who ), 'la versión del hilo avanza' );
		adm10_check( str_contains( $text( $make()->view( 5001, 'sent' ) ), 'El mensaje quedó en la cola de envío' ), 'aviso de envío' );
	};

	// --------------------------------------------------------------- Pedido sin chat
	$scenarios['sin_chat'] = static function () use ( $clean, $make, $thread, $bind, $post, $count ): void {
		$clean();
		$other = $thread();
		$bind( 5002, null );
		$bind( 5003, null );
		$out = $make()->view( 5002 );
		adm10_check( 204 === $out['status'] && '' === $out['html'], 'sin vínculo no hay panel ni enlace: ' . $out['status'] );
		ob_start();
		$make()->output( 5002 );
		adm10_check( '' === ob_get_clean(), 'nada impreso' );
		$sent = $make()->handle_post( $post( 5002, 1 ) );
		adm10_check( 'unavailable' === $sent['code'] && 0 === $count( 'messages' ) && 0 === $count( 'jobs' ), 'no se puede escribir sin hilo y no se crea nada' );
		adm10_check( 404 === $make()->view( 9999 )['status'], 'un pedido que no existe: 404' );
		adm10_check( 1 === $count( 'threads' ) && $other['thread'] !== '', 'el hilo ajeno queda intacto' );
	};

	// --------------------------------------------------------------- Fuera de la ventana y sin plantilla
	$scenarios['fuera_de_ventana'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $count, $db, $p ): void {
		$clean();
		foreach ( array( 'whatsapp', 'instagram' ) as $i => $channel ) {
			$who   = $thread( $channel, 'human', 7, '2026-12-09 11:59:00' );
			$order = 5010 + $i;
			$bind( $order, $who, (string) $order, 'ana@example.com' );
			$out  = $make()->view( $order );
			$html = $out['html'];
			adm10_check( 200 === $out['status'], 'el vínculo se ve: ' . $channel );
			adm10_check( str_contains( $html, 'thread=' . $who['thread'] ), 'sigue enlazando a la conversación: ' . $channel );
			adm10_check( 1 === preg_match( '/<button[^>]*\bdisabled\b[^>]*>\s*Escribir a la clienta/', $html ), 'botón deshabilitado: ' . $channel );
			adm10_check( ! str_contains( $html, '<form' ) && ! str_contains( $html, '<textarea' ), 'sin formulario cuando no se puede escribir: ' . $channel );
			adm10_check( str_contains( $text( $out ), 'ventana de 24 horas' ), 'dice el motivo: ' . $text( $out ) );
			adm10_check( str_contains( $html, 'href="mailto:ana@example.com"' ), 'ofrece el correo del pedido' );
			$sent = $make()->handle_post( $post( $order, 1 ) );
			adm10_check( 'window_closed' === $sent['code'] && 403 === $sent['status'], 'el servidor también lo rechaza: ' . $sent['code'] );
		}
		adm10_check( 0 === $count( 'messages' ) && 0 === $count( 'jobs' ), 'nada se escribió' );
		// Sin ningún mensaje de la clienta tampoco hay ventana.
		$none = $thread( 'whatsapp', 'human', 7, null );
		$bind( 5012, $none );
		adm10_check( 'window_closed' === $make()->handle_post( $post( 5012, 1 ) )['code'], 'sin mensaje entrante no hay ventana' );
		// Sin correo en el pedido lo dice.
		$bind( 5013, $thread( 'whatsapp', 'human', 7, '2026-12-01 10:00:00' ), '5013', '' );
		$out = $make()->view( 5013 );
		adm10_check( ! str_contains( $out['html'], 'mailto:' ) && str_contains( $text( $out ), 'no tiene correo' ), 'pedido sin correo' );
		// El canal web no tiene ventana de Meta.
		$web = $thread( 'web', 'human', 7, '2026-11-01 10:00:00' );
		$bind( 5014, $web );
		adm10_check( 'sent' === $make()->handle_post( $post( 5014, 1 ) )['code'], 'el canal web escribe sin ventana' );
		// Justo dentro de la ventana todavía se escribe.
		$edge = $thread( 'whatsapp', 'human', 7, '2026-12-09 12:00:01' );
		$bind( 5015, $edge );
		adm10_check( 'sent' === $make()->handle_post( $post( 5015, 1 ) )['code'], 'dentro de las 24 horas se escribe' );
	};

	// --------------------------------------------------------------- Sin autorización
	$scenarios['sin_autorizacion'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $consent, $count ): void {
		$clean();
		$who = $thread();
		$bind( 5020, $who, '5020', 'ana@example.com' );
		$consent( $who, 'order_updates', 1, 'granted' );
		$consent( $who, 'order_updates', 2, 'withdrawn' );
		$out = $make()->view( 5020 );
		adm10_check( 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ) && str_contains( $text( $out ), 'retiró su autorización' ), 'la baja deshabilita con motivo: ' . $text( $out ) );
		adm10_check( str_contains( $out['html'], 'mailto:ana@example.com' ), 'ofrece el correo' );
		adm10_check( 'opted_out' === $make()->handle_post( $post( 5020, 1 ) )['code'] && 0 === $count( 'messages' ), 'el servidor la respeta' );
		$consent( $who, 'order_updates', 3, 'granted' );
		adm10_check( 'sent' === $make()->handle_post( $post( 5020, 1 ) )['code'], 'una autorización posterior vuelve a permitir' );
		// La baja de promociones no afecta a los avisos del pedido.
		$other = $thread();
		$bind( 5021, $other );
		$consent( $other, 'marketing', 1, 'withdrawn' );
		adm10_check( 'sent' === $make()->handle_post( $post( 5021, 1 ) )['code'], 'una baja de promociones no bloquea el aviso de pedido' );
	};

	// --------------------------------------------------------------- Estado del hilo y responsable
	$scenarios['estado_y_dueno'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $count, &$caps ): void {
		$clean();
		$cases = array(
			array( 'resolved', null, 'resuelta' ),
			array( 'waiting', null, 'asesora' ),
			array( 'bot', null, 'asesora' ),
			array( 'human', 8, 'otra asesora' ),
		);
		foreach ( $cases as $i => $case ) {
			$who   = $thread( 'whatsapp', $case[0], $case[1] );
			$order = 5030 + $i;
			$bind( $order, $who, (string) $order );
			$out = $make()->view( $order );
			adm10_check( 200 === $out['status'] && str_contains( $out['html'], 'thread=' . $who['thread'] ), 'st=' . $out['status'] . ' con permiso de reparto el vínculo se ve: ' . $case[0] . '/' . (string) $case[1] );
			adm10_check( 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ) && ! str_contains( $out['html'], '<form' ), 'botón deshabilitado: ' . $case[0] );
			adm10_check( str_contains( $text( $out ), $case[2] ), 'motivo (' . $case[2] . '): ' . $text( $out ) );
			adm10_check( 403 === $make()->handle_post( $post( $order, 1 ) )['status'], 'el servidor rechaza: ' . $case[0] . '/' . (string) $case[1] );
		}
		adm10_check( 0 === $count( 'messages' ) && 0 === $count( 'jobs' ), 'nada se escribió' );
		// Sin permiso de reparto el hilo de otra persona no se ve en absoluto.
		$caps  = array( 'bsc_chat_read', 'bsc_chat_reply' );
		$other = $thread( 'whatsapp', 'human', 8 );
		$bind( 5040, $other );
		$out = $make()->view( 5040 );
		adm10_check( 204 === $out['status'] && '' === $out['html'], 'el hilo de otra asesora no se muestra sin reparto' );
		adm10_check( 403 === $make()->handle_post( $post( 5040, 1 ) )['status'], 'ni se puede escribir' );
	};

	// --------------------------------------------------------------- Permisos
	$scenarios['permisos'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $count, &$caps ): void {
		$clean();
		$who = $thread();
		$bind( 5050, $who, '5050', 'ana@example.com' );
		foreach ( array( array(), array( 'bsc_chat_reply' ), array( 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_orders' ) ) as $set ) {
			$caps = $set;
			$tab  = $make();
			$out  = $tab->view( 5050 );
			adm10_check( 403 === $out['status'] && '' === $out['html'], 'sin bsc_chat_read: 403 y nada de HTML (' . implode( ',', $set ) . ')' );
			ob_start();
			$tab->output( 5050 );
			adm10_check( '' === ob_get_clean(), 'sin permiso no se imprime nada' );
			adm10_check( 403 === $tab->handle_post( $post( 5050, 1 ) )['status'], 'sin permiso no se envía' );
		}
		$caps = array( 'bsc_chat_read' );
		$out  = $make()->view( 5050 );
		adm10_check( 200 === $out['status'] && str_contains( $out['html'], 'thread=' . $who['thread'] ), 'con lectura se ve el vínculo' );
		adm10_check( 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ) && str_contains( $text( $out ), 'permiso' ), 'sin bsc_chat_reply el botón se deshabilita con motivo: ' . $text( $out ) );
		adm10_check( 403 === $make()->handle_post( $post( 5050, 1 ) )['status'], 'sin reply el servidor rechaza' );
		adm10_check( 403 === $make( true, 0 )->view( 5050 )['status'], 'sin persona autenticada, 403' );
		adm10_check( 403 === $make( true, 99 )->handle_post( $post( 5050, 1 ) )['status'], 'sesión que no es la vigente, 403' );
		adm10_check( 0 === $count( 'messages' ), 'nada se escribió' );
	};

	// --------------------------------------------------------------- Canal ajeno
	$scenarios['canal_ajeno'] = static function () use ( $clean, $make, $thread, $bind, $post, $count, &$members ): void {
		$clean();
		$wa = $thread( 'whatsapp' );
		$ig = $thread( 'instagram' );
		$bind( 5060, $wa );
		$bind( 5061, $ig );
		$members = array( 'instagram' );
		$out     = $make()->view( 5060 );
		adm10_check( 204 === $out['status'] && '' === $out['html'], 'canal sin pertenencia: no se muestra' );
		adm10_check( 403 === $make()->handle_post( $post( 5060, 1 ) )['status'], 'canal sin pertenencia: no se escribe' );
		adm10_check( array() === $make()->orders_of_thread( $wa['thread'] ), 'tampoco se expone el pedido desde ese hilo' );
		adm10_check( 200 === $make()->view( 5061 )['status'], 'el canal propio sí se ve' );
		$members = array();
		adm10_check( 204 === $make()->view( 5061 )['status'], 'sin ningún canal no se ve nada' );
		adm10_check( 0 === $count( 'messages' ), 'nada se escribió' );
	};

	// --------------------------------------------------------------- Otro equipo
	$scenarios['otro_equipo'] = static function () use ( $clean, $make, $thread, $bind, $post, $count ): void {
		$clean();
		$who = $thread( 'whatsapp', 'human', 7, '2026-12-10 10:00:00', 2 );
		$bind( 5070, $who );
		adm10_check( 204 === $make()->view( 5070 )['status'], 'un hilo de otro equipo no se enlaza' );
		adm10_check( 'unavailable' === $make()->handle_post( $post( 5070, 1 ) )['code'] && 0 === $count( 'messages' ), 'ni se escribe' );
	};

	// --------------------------------------------------------------- Mismo envío repetido
	$scenarios['repetido'] = static function () use ( $clean, $make, $thread, $bind, $post, $count, $version ): void {
		$clean();
		$who = $thread();
		$bind( 5080, $who );
		$key   = adm10_uuid();
		$first = $make()->handle_post( $post( 5080, 1, 'Hola', $key ) );
		adm10_check( 'sent' === $first['code'], 'primer envío' );
		$again = $make()->handle_post( $post( 5080, 1, 'Hola', $key ) );
		adm10_check( 'sent' === $again['code'], 'la repetición devuelve el mismo resultado: ' . $again['code'] );
		adm10_check( 1 === $count( 'messages', "thread_id='{$who['thread']}'" ) && 1 === $count( 'jobs' ), 'un solo mensaje y un solo trabajo' );
		adm10_check( 2 === $version( $who ), 'la versión avanzó una sola vez' );
		// La misma clave con otro texto o con otra versión no es la misma petición.
		$changed = $make()->handle_post( $post( 5080, 1, 'Otro texto', $key ) );
		adm10_check( 'conflict' === $changed['code'] && 409 === $changed['status'], 'misma clave con otro texto: conflicto ' . $changed['code'] );
		adm10_check( 1 === $count( 'messages' ), 'el conflicto no escribe' );
		// Dos pulsaciones con claves distintas y la misma versión: gana una sola.
		$race = $make()->handle_post( $post( 5080, 1, 'Hola', adm10_uuid() ) );
		adm10_check( 'stale' === $race['code'] && 1 === $count( 'messages' ), 'otra clave con la versión vieja: ' . $race['code'] );
	};

	// --------------------------------------------------------------- Versión distinta
	$scenarios['version'] = static function () use ( $clean, $make, $thread, $bind, $post, $count, $version, $db, $p ): void {
		$clean();
		$who = $thread();
		$bind( 5090, $who );
		adm10_check( 'stale' === $make()->handle_post( $post( 5090, 5 ) )['code'], 'versión futura' );
		adm10_check( 'stale' === $make()->handle_post( $post( 5090, 0 ) )['code'] || 'invalid' === $make()->handle_post( $post( 5090, 0 ) )['code'], 'versión cero' );
		// Alguien cambió el hilo después de que se pintó el formulario.
		$db->query( "UPDATE `{$p}threads` SET version=version+1 WHERE id='{$who['thread']}'" );
		$stale = $make()->handle_post( $post( 5090, 1 ) );
		adm10_check( 'stale' === $stale['code'] && 409 === $stale['status'], 'versión vieja: ' . $stale['code'] );
		adm10_check( 0 === $count( 'messages' ) && 0 === $count( 'jobs' ) && 2 === $version( $who ), 'nada cambió' );
		adm10_check( 'sent' === $make()->handle_post( $post( 5090, 2 ) )['code'], 'con la versión vigente sí' );
	};

	// --------------------------------------------------------------- Petición inválida, nonce y texto
	$scenarios['peticion'] = static function () use ( $clean, $make, $thread, $bind, $post, $count ): void {
		$clean();
		$who = $thread();
		$bind( 5100, $who );
		$bad = $post( 5100, 1 );
		$bad['_wpnonce'] = 'otro';
		adm10_check( 'nonce' === $make()->handle_post( $bad )['code'] && 403 === $make()->handle_post( $bad )['status'], 'nonce inválido' );
		$ok = $post( 5100, 1 );
		unset( $ok['_wpnonce'] );
		adm10_check( 'nonce' === $make()->handle_post( $ok )['code'], 'sin nonce' );
		$cross = $post( 5100, 1 );
		$cross['_wpnonce'] = 'nonce-bsc_chat_order_write_5101';
		adm10_check( 'nonce' === $make()->handle_post( $cross )['code'], 'el nonce de otro pedido no sirve' );
		foreach ( array( 'order', 'version', 'key', 'text' ) as $field ) {
			$req = $post( 5100, 1 );
			unset( $req[ $field ] );
			$r = $make()->handle_post( $req );
			adm10_check( 'invalid' === $r['code'] && 400 === $r['status'], 'falta ' . $field . ': ' . $r['code'] );
		}
		$req        = $post( 5100, 1 );
		$req['key'] = 'no-es-uuid';
		adm10_check( 'invalid' === $make()->handle_post( $req )['code'], 'clave que no es UUID' );
		$req          = $post( 5100, 1 );
		$req['order'] = '5100abc';
		adm10_check( 'invalid' === $make()->handle_post( $req )['code'], 'pedido no numérico' );
		foreach ( array( '', '   ', '<b>hola</b>', '<script>alert(1)</script>', str_repeat( 'a', 2001 ), "a\0b", "\xff" ) as $bad_text ) {
			$r = $make()->handle_post( $post( 5100, 1, $bad_text ) );
			adm10_check( in_array( $r['code'], array( 'invalid_text', 'invalid' ), true ) && 400 === $r['status'], 'texto inválido rechazado: ' . json_encode( $r ) );
		}
		adm10_check( 0 === $count( 'messages' ) && 0 === $count( 'jobs' ), 'ninguna petición inválida escribió' );
		$no_once = $make( true, null, false )->handle_post( $post( 5100, 1 ) );
		adm10_check( 'unavailable' === $no_once['code'] && 0 === $count( 'messages' ), 'sin guardia de idempotencia falla cerrado' );
	};

	// --------------------------------------------------------------- Del hilo a sus pedidos
	$scenarios['hilo_a_pedidos'] = static function () use ( $clean, $make, $thread, $bind, &$caps ): void {
		$clean();
		$who = $thread();
		$bind( 5110, $who, '5110' );
		$bind( 5111, $who, '5111' );
		$bind( 5112, null );
		$list = $make()->orders_of_thread( $who['thread'] );
		adm10_check( array( 5110, 5111 ) === array_column( $list, 'order' ), 'los dos pedidos del hilo' );
		adm10_check( 'https://sitio.test/wp-admin/admin.php?page=bsc-orders&bsc_chat_order=5110' === $list[0]['url'], 'dirección del pedido: ' . $list[0]['url'] );
		adm10_check( array() === $make()->orders_of_thread( adm10_uuid() ) && array() === $make()->orders_of_thread( 'no-uuid' ), 'hilo desconocido o inválido' );
		$caps = array( 'bsc_chat_reply' );
		adm10_check( array() === $make()->orders_of_thread( $who['thread'] ), 'sin lectura no se exponen pedidos' );
		adm10_check( array() === $make( false )->orders_of_thread( $who['thread'] ), 'apagado, tampoco' );
	};

	// --------------------------------------------------------------- Canal web con sesión caducada y pausa del Centro de control
	$scenarios['canal_estado'] = static function () use ( $clean, $make, $thread, $bind, $post, $text, $count, &$gates ): void {
		$clean();
		$web = $thread( 'web', 'human', 7, '2026-11-01 10:00:00' );
		$bind( 5140, $web, '5140', 'ana@example.com' );
		$gates = array( 'web' => 'web_closed' );
		$out   = $make()->view( 5140 );
		adm10_check( 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ) && ! str_contains( $out['html'], '<form' ), 'web caducada: botón deshabilitado' );
		adm10_check( str_contains( $text( $out ), 'La clienta cerró el chat web; escríbele al correo' ) && str_contains( $out['html'], 'mailto:ana@example.com' ), 'web caducada: motivo y correo: ' . $text( $out ) );
		adm10_check( 'web_closed' === $make()->handle_post( $post( 5140, 1 ) )['code'] && 0 === $count( 'messages' ), 'el servidor también lo rechaza' );
		$gates = array();
		adm10_check( 'sent' === $make()->handle_post( $post( 5140, 1 ) )['code'], 'con la sesión viva se escribe' );
		$wa = $thread();
		$bind( 5141, $wa, '5141', 'ana@example.com' );
		$gates = array( 'whatsapp' => 'paused' );
		$out   = $make()->view( 5141 );
		adm10_check( str_contains( $text( $out ), 'en pausa' ) && 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ) && str_contains( $out['html'], 'mailto:' ), 'pausa: deshabilitado con su motivo y el correo: ' . $text( $out ) );
		adm10_check( 'paused' === $make()->handle_post( $post( 5141, 1 ) )['code'], 'pausa: el servidor rechaza' );
		$gates = array( 'throw' => true );
		$out   = $make()->view( 5141 );
		adm10_check( str_contains( $text( $out ), 'No se pudo comprobar' ) && 1 === preg_match( '/<button[^>]*\bdisabled\b/', $out['html'] ), 'si no se puede comprobar, falla cerrado' );
		adm10_check( 'check_failed' === $make()->handle_post( $post( 5141, 1 ) )['code'] && 1 === $count( 'messages' ), 'y no escribe' );
	};

	// --------------------------------------------------------------- Compuerta real: sesión web y pausa por funciones inyectadas
	$scenarios['compuerta'] = static function () use ( $clean, $db, $p, $crypto, $thread ): void {
		$clean();
		$who = $thread( 'web' );
		$sid = bin2hex( random_bytes( 16 ) );
		$db->query( "UPDATE `{$p}identities` SET profile_cipher='" . $db->connection->real_escape_string( $crypto->encrypt( json_encode( array( 'web', $sid ) ), 'identity:' . $who['identity'] ) ) . "' WHERE id='{$who['identity']}'" );
		$seen  = array();
		$alive = true;
		$gate  = OrderLink::gate( $db, $crypto, static function ( string $s ) use ( &$seen, &$alive ): bool {
			$seen[] = $s;
			return $alive;
		}, static fn( string $channel ): bool => 'whatsapp' === $channel );
		adm10_check( '' === $gate( $who['thread'], 'web' ) && array( $sid ) === $seen, 'sesión viva: libre, y se consulta la sesión de la identidad' );
		$alive = false;
		adm10_check( 'web_closed' === $gate( $who['thread'], 'web' ), 'sesión caducada: web_closed' );
		adm10_check( 'paused' === $gate( $who['thread'], 'whatsapp' ) && '' === $gate( $who['thread'], 'instagram' ), 'la pausa es por canal y solo WhatsApp e Instagram' );
		$alive = true;
		$db->query( "UPDATE `{$p}identities` SET profile_cipher='corrupto' WHERE id='{$who['identity']}'" );
		$failed = false;
		try {
			$gate( $who['thread'], 'web' );
		} catch ( Throwable ) {
			$failed = true;
		}
		adm10_check( $failed, 'una identidad ilegible no se da por viva' );
	};

	// --------------------------------------------------------------- Módulo apagado
	$scenarios['apagado'] = static function () use ( $clean, $make, $thread, $bind, $post, $count ): void {
		$clean();
		$who = $thread();
		$bind( 5120, $who );
		$off = $make( false );
		$out = $off->view( 5120 );
		adm10_check( 404 === $out['status'] && '' === $out['html'], 'apagado: 404 vacío' );
		ob_start();
		$off->output( 5120 );
		adm10_check( '' === ob_get_clean(), 'apagado: nada impreso' );
		adm10_check( 404 === $off->handle_post( $post( 5120, 1 ) )['status'] && 0 === $count( 'messages' ), 'apagado: no se escribe' );
		adm10_check( ! OrderLink::available(), 'available() es falso con el módulo apagado' );
		ob_start();
		OrderLink::print_for( 5120 );
		adm10_check( '' === ob_get_clean(), 'print_for no imprime nada con el módulo apagado' );
	};

	// --------------------------------------------------------------- Escapado
	$scenarios['xss'] = static function () use ( $clean, $make, $thread, $bind, $post, $db, $p ): void {
		$clean();
		$who = $thread();
		$evil = '"><script>alert(1)</script><img src=x onerror=alert(2)>';
		$bind( 5130, $who, $evil, 'a"><svg onload=alert(3)>@example.com' );
		$out = $make( true, null, true, 'https://sitio.test/wp-admin/admin.php?page=x"><script>alert(4)</script>' )->view( 5130 );
		adm10_check( 200 === $out['status'], 'con datos hostiles se pinta' );
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><body>' . $out['html'] . '</body>' );
		adm10_check( 0 === $dom->getElementsByTagName( 'script' )->length && 0 === $dom->getElementsByTagName( 'svg' )->length && 0 === $dom->getElementsByTagName( 'img' )->length, 'no hay elementos inyectados' );
		foreach ( ( new DOMXPath( $dom ) )->query( '//@*' ) as $attribute ) {
			adm10_check( ! str_starts_with( strtolower( $attribute->nodeName ), 'on' ), 'sin atributos on*: ' . $attribute->nodeName );
		}
		adm10_check( str_contains( html_entity_decode( strip_tags( $out['html'] ), ENT_QUOTES, 'UTF-8' ), '<script>alert(1)</script>' ), 'el texto hostil se conserva escapado' );
		adm10_check( ! str_contains( $out['html'], 'mailto:a' ), 'un correo inválido no se vuelve enlace' );
		// El resultado de la URL solo admite códigos conocidos.
		$notice = $make()->view( 5130, '<script>alert(5)</script>' );
		adm10_check( ! str_contains( $notice['html'], '<script>alert(5)' ), 'el código de resultado se descarta si no es conocido' );
	};

	// --------------------------------------------------------------- Archivos y tema
	$scenarios['archivos'] = static function () use ( $root ): void {
		$theme = dirname( $root, 2 );
		foreach ( array( $root . '/src/Admin/OrderLink.php', $root . '/src/Application/Inbox/StartFromOrder.php', $theme . '/admin/bsc-orders-page.php', __FILE__ ) as $file ) {
			adm10_check( is_file( $file ), 'existe ' . basename( $file ) );
			adm10_check( ! str_contains( (string) file_get_contents( $file ), "\r" ), 'finales LF: ' . basename( $file ) );
		}
		$page = (string) file_get_contents( $theme . '/admin/bsc-orders-page.php' );
		adm10_check( substr_count( $page, "class_exists( '\\BSC\\Chat\\Admin\\OrderLink' )" ) >= 2, 'el tema llama al vínculo detrás de class_exists' );
		adm10_check( 1 === substr_count( $page, 'OrderLink::print_for(' ) && 1 === substr_count( $page, 'OrderLink::handle_request(' ), 'una llamada por punto' );
		$link = (string) file_get_contents( $root . '/src/Admin/OrderLink.php' );
		adm10_check( ! str_contains( $link, '$_POST' ) && ! str_contains( $link, '$_GET' ) && ! str_contains( $link, '$_REQUEST' ), 'la clase no lee superglobales: llegan por parámetro' );
	};

	// --------------------------------------------------------------- Ejecución: orden, inverso y otra vez en orden
	$run = static function ( array $names ) use ( $scenarios ): void {
		foreach ( $names as $key ) {
			$scenarios[ $key ]();
		}
	};
	$names = array_keys( $scenarios );
	$run( $names );
	$run( array_reverse( $names ) );
	$run( $names );

	// ----------------------------------------------------------------- Paridad con Module
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $name, mixed $default = false ): mixed {
			return $GLOBALS['options'][ $name ] ?? $default;
		}
		function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
			$GLOBALS['options'][ $name ] = $value;
			return true;
		}
	}
	$master = base64_encode( random_bytes( 48 ) );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $master );
	$GLOBALS['wpdb'] = $db;
	$reset = static function (): void {
		( new ReflectionProperty( \BSC\Chat\Module::class, 'services' ) )->setValue( null, array() );
	};
	$reset();
	$theirs = \BSC\Chat\Module::encryption();
	adm10_check( $theirs instanceof Encryption, 'Module::encryption() se construye' );
	$real = ( new ReflectionMethod( OrderLink::class, 'wordpress' ) )->invoke( null );
	adm10_check( $real instanceof OrderLink, 'el vínculo real se construye con la clave maestra' );
	adm10_check( str_contains( (string) file_get_contents( $root . '/src/Admin/OrderLink.php' ), 'Module::encryption()' ) && ! str_contains( (string) file_get_contents( $root . '/src/Admin/OrderLink.php' ), 'hash_hkdf' ), 'OrderLink usa Module::encryption() y no deriva la clave por su cuenta' );
	// Testigo de la clave A con la clave B: no hay vínculo, no se muestra el chat y no se escribe nada.
	$GLOBALS['options']['bsc_chat_key_witness'] = \BSC\Chat\Infrastructure\Security\Secrets::witness( $master );
	$other = base64_encode( random_bytes( 48 ) );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $other );
	$reset();
	adm10_check( null === \BSC\Chat\Module::encryption(), 'con una clave que no coincide con el testigo no hay cifrado' );
	adm10_check( null === ( new ReflectionMethod( OrderLink::class, 'wordpress' ) )->invoke( null ), 'Pedidos BSC no construye el vínculo: ni chat ni envío' );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $master );
	$reset();
	adm10_check( \BSC\Chat\Module::encryption() instanceof Encryption, 'con la clave del testigo vuelve' );
	unset( $GLOBALS['options']['bsc_chat_key_witness'] );
	$reset();
	putenv( 'BSC_CHAT_ENCRYPTION_KEY' );
	foreach ( array( 'TEAM' => array( OrderLink::TEAM, StartFromOrder::TEAM ), 'ACCOUNT' => array( StartFromOrder::ACCOUNT ) ) as $constant => $values ) {
		foreach ( $values as $value ) {
			adm10_check( ( new ReflectionClassConstant( \BSC\Chat\Module::class, $constant ) )->getValue() === $value, $constant . ' coincide con Module' );
		}
	}
	$module_src = (string) file_get_contents( $root . '/src/Module.php' );
	adm10_check( 1 === preg_match_all( "/'window_seconds'\\s*=>\\s*(\\d+)/", $module_src, $windows ) && array( (string) OrderLink::WINDOW_SECONDS ) === array_unique( $windows[1] ), 'la ventana es la de Module::deliver()' );
	$policy_window = ( new ReflectionMethod( OrderLink::class, 'wordpress' ) );
	adm10_check( str_contains( (string) file_get_contents( $root . '/src/Admin/OrderLink.php' ), "'window_seconds' => self::WINDOW_SECONDS" ), 'la política real usa la constante' );
	$member = ( new ReflectionMethod( OrderLink::class, 'membership' ) )->invoke( null );
	$rule   = new ReflectionMethod( \BSC\Chat\Module::class, 'member' );
	adm10_check( $member instanceof Closure, 'hay función de pertenencia' );
	foreach ( array( array(), array( 'bsc_chat_read' ) ) as $set ) {
		$GLOBALS['wp_caps'] = $set;
		foreach ( array( 7, 8 ) as $who_id ) {
			foreach ( array( 1, 2 ) as $account ) {
				foreach ( array( 1, 2 ) as $team ) {
					foreach ( array( 'whatsapp', 'instagram', 'web', 'sms' ) as $channel ) {
						adm10_check( $member( $who_id, $account, $team, $channel ) === $rule->invoke( null, $who_id, $account, $team, $channel ), "member delega en Module::member ($who_id,$account,$team,$channel," . count( $set ) . ')' );
					}
				}
			}
		}
	}
	$GLOBALS['wp_caps'] = array( 'bsc_chat_read' );
	adm10_check( true === $member( 7, 1, 1, 'whatsapp' ), 'con lectura pertenece' );
	$GLOBALS['wp_caps'] = array();
	adm10_check( false === $member( 7, 1, 1, 'whatsapp' ), 'sin lectura no pertenece' );
	foreach ( array( 'web_session_alive', 'ops' ) as $method ) {
		adm10_check( ( new ReflectionMethod( \BSC\Chat\Module::class, $method ) )->isStatic(), 'Module::' . $method . '() existe para delegar' );
	}
	echo "ADM10 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . ' en ' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	foreach ( array_reverse( $tables ) as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$p}{$table}`" );
	}
	$left = $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	if ( '0' !== $left ) {
		fwrite( STDERR, "ADM10: quedaron tablas.\n" );
		$exit = 1;
	}
	mysqli_close( $link );
}
exit( $exit );

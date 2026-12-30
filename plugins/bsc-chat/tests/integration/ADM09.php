<?php
/**
 * Pestaña de chat en la ficha de Clientes BSC (ADM09) contra MySQL desechable.
 *
 * Usa cifrado real, la tabla de perfiles de piel real y dobles de WordPress para permisos, nombres, puntos y recompra.
 * Cada escenario parte de tablas vacías y no depende de otro: corren en orden, en orden inverso y otra vez en orden,
 * y al final no queda ninguna tabla ni fila.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\CustomerTab;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\SkinProfileStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Domain\Loyalty\SkinProfile;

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
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

// ------------------------------------------------------------------ Dobles de WordPress
$GLOBALS['enqueued'] = array();
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( string $url ): string {
	return preg_match( '#^https?://#', $url ) ? htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) : '';
}
function admin_url( string $path = '' ): string {
	return 'https://sitio.test/wp-admin/' . $path;
}
function wp_enqueue_script( string $handle, string $src = '', array $deps = array(), string|bool|null $ver = false, bool $footer = false ): void {
	$GLOBALS['enqueued'][] = $handle;
}
$GLOBALS['wp_caps'] = array();
function get_current_user_id(): int {
	return 7;
}
function current_user_can( string $capability ): bool {
	return in_array( $capability, $GLOBALS['wp_caps'], true );
}
function user_can( int $user, string $capability ): bool {
	return 7 === $user && in_array( $capability, $GLOBALS['wp_caps'], true );
}
function get_stylesheet_directory_uri(): string {
	return 'https://sitio.test/wp-content/themes/bsc';
}

/** Adaptador CLI de una conexión real, con la forma de wpdb que usan los almacenes. */
class ADM09Connection {
	public string $last_error = '';

	/** @var list<string> Consultas recibidas, para comprobar qué se leyó. */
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
		$this->log[] = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[] = $sql;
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
}
class_alias( ADM09Connection::class, 'wpdb' );

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function adm09_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'ADM09: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function adm09_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "ADM09 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $link instanceof mysqli ) {
	fwrite( STDERR, "ADM09 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new ADM09Connection( $link, $prefix );
$tables = array( 'identities', 'threads', 'messages', 'consents', 'skin_profile', 'changes' );
$exit   = 0;
$root   = dirname( __DIR__, 2 );
$p      = $prefix . 'bsc_chat_';

try {
	adm09_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$known = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/004_preferences.php' ) + ( require $root . '/migrations/005_restock.php' );
	$found = Schema::discover_migrations( $root, $known );
	$ddl   = ( require $root . '/migrations/001_tables.php' ) + array( 'skin_profile' => $found['templates']['skin_profile'] );
	foreach ( $tables as $table ) {
		adm09_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
	}

	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work   = new UnitOfWork( $db );
	$store  = new SkinProfileStore( $db, $work, $crypto );

	// Estado de los dobles, reiniciado en cada escenario.
	$caps    = array();
	$names   = array();
	$points  = array();
	$repurch = array();
	$inbox   = 'https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox';
	$actor   = 7;
	$members = array( 'whatsapp', 'instagram', 'web' );
	$audit_f = false;
	$audits  = new AuditStore( $db, $work );

	/** Construye la pestaña con el estado actual de los dobles. */
	$make = static function ( bool $enabled = true, ?int $as = null, bool $with_member = true ) use ( &$caps, &$names, &$points, &$repurch, &$inbox, &$actor, &$members, &$audit_f, $db, $store, $work, $audits ): CustomerTab {
		return new CustomerTab(
			$db,
			$store,
			$as ?? $actor,
			static fn( string $capability ): bool => in_array( $capability, $caps, true ),
			static fn( int $customer ): string => $names[ $customer ] ?? 'Clienta ' . $customer,
			static fn( int $customer ): ?int => array_key_exists( $customer, $points ) ? $points[ $customer ] : null,
			static fn( int $customer ): ?array => $repurch[ $customer ] ?? null,
			static fn(): string => $inbox,
			$enabled,
			null,
			$with_member ? static fn( string $channel ): bool => in_array( $channel, $members, true ) : null,
			static function ( int $by, int $customer, string $reason ) use ( &$audit_f, $work, $audits ): void {
				if ( $audit_f ) {
					throw new RuntimeException( 'audit_down' );
				}
				$work->run_or_join( static fn() => $audits->append( new Change( 1, 'customer_chat', 1, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), null, null, $by, $reason ) ) );
			}
		);
	};

	$clean = static function () use ( $db, $p, $tables, &$caps, &$names, &$points, &$repurch, &$inbox, &$members, &$audit_f ): void {
		foreach ( $tables as $table ) {
			$db->query( "DELETE FROM `{$p}{$table}`" );
		}
		$caps    = array( 'bsc_chat_read', 'bsc_chat_notes', 'bsc_chat_assign', 'bsc_chat_privacy' );
		$members = array( 'whatsapp', 'instagram', 'web' );
		$audit_f = false;
		$names   = array();
		$points  = array();
		$repurch = array();
		$inbox   = 'https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox';
		$GLOBALS['enqueued'] = array();
	};

	/**
	 * Alta de una identidad con su hilo. `verified` pone cuenta y fecha; `customer` null deja la identidad sin cuenta.
	 *
	 * @return array{thread:string,identity:string,team:int,channel:string,account:string,customer:int}
	 */
	$enroll = static function ( ?int $customer, string $channel, string $account, bool $verified, int $team = 1, ?int $owner = null, string $state = 'human', string $at = '2026-12-10 15:30:00' ) use ( $db, $p, $crypto ): array {
		$identity = adm09_uuid();
		$thread   = adm09_uuid();
		$key      = bin2hex( $crypto->fingerprint( $account, 'account:' . $channel ) );
		$cust     = null === $customer ? 'NULL' : (string) $customer;
		$when     = $verified ? 'UTC_TIMESTAMP(6)' : 'NULL';
		$owner_s  = null === $owner ? 'NULL' : (string) $owner;
		adm09_check( 1 === $db->query( "INSERT INTO `{$p}identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$identity}','{$channel}',UNHEX('{$key}'),UNHEX(SHA2('s{$identity}',256)),'x',{$cust},{$when},UTC_TIMESTAMP(6))" ), 'identidad: ' . $db->last_error );
		adm09_check( 1 === $db->query( "INSERT INTO `{$p}threads` (id,identity_id,team_id,state,owner_id,last_activity_at) VALUES ('{$thread}','{$identity}',{$team},'{$state}',{$owner_s},'{$at}')" ), 'hilo: ' . $db->last_error );
		return array( 'thread' => $thread, 'identity' => $identity, 'team' => $team, 'channel' => $channel, 'account' => $account, 'customer' => (int) $customer );
	};

	/** Añade un mensaje (o una nota privada) a un hilo. */
	$say = static function ( string $thread, int $seq, string $kind = 'text', string $delivery = 'sent', string $author = 'customer' ) use ( $db, $p ): void {
		$id = adm09_uuid();
		adm09_check( 1 === $db->query( "INSERT INTO `{$p}messages` (id,thread_id,sequence_no,author,kind,body_cipher,delivery,created_at) VALUES ('{$id}','{$thread}',{$seq},'{$author}','{$kind}','x','{$delivery}',UTC_TIMESTAMP(6))" ), 'mensaje: ' . $db->last_error );
	};

	/** Registra una decisión de permiso. */
	$consent = static function ( array $who, string $purpose, int $version, string $decision ) use ( $db, $p ): void {
		$id = adm09_uuid();
		adm09_check( 1 === $db->query( "INSERT INTO `{$p}consents` (id,identity_id,purpose,version,decision,source,policy_version,created_at) VALUES ('{$id}','{$who['identity']}','{$purpose}',{$version},'{$decision}','chat','v1','2026-11-01 10:00:00')" ), 'permiso: ' . $db->last_error );
	};

	/** Guarda un perfil de piel de una clienta con su ámbito. */
	$profile = static function ( array $who, array $input ) use ( $store ): void {
		adm09_check( 1 === $store->save( $who, 0, SkinProfile::from_input( $input ), 'v1' ), 'perfil guardado' );
	};

	/** Texto sin etiquetas del resultado, para comprobar lo que lee la persona. */
	$text = static fn( array $out ): string => html_entity_decode( strip_tags( $out['html'] ), ENT_QUOTES, 'UTF-8' );

	$scenarios = array();

	// --------------------------------------------------------------- Clienta verificada con hilos
	$scenarios['verificada'] = static function () use ( $clean, $make, $enroll, $say, $consent, $profile, &$names, &$points, &$repurch, $text ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true, 1, null, 'waiting', '2026-12-10 15:30:00' );
		$ig = $enroll( 42, 'instagram', 'cuenta-ig', true, 1, 7, 'human', '2026-12-12 09:00:00' );
		$say( $wa['thread'], 1 );
		$say( $wa['thread'], 2 );
		$say( $wa['thread'], 3, 'note', 'internal', 'agent' );
		$say( $ig['thread'], 1 );
		$consent( $wa, 'marketing', 1, 'granted' );
		$consent( $wa, 'marketing', 2, 'withdrawn' );
		$consent( $wa, 'order_updates', 1, 'granted' );
		$consent( $ig, 'order_updates', 1, 'granted' );
		$profile( $wa, array( 'skin' => 'mixta', 'concerns' => array( 'manchas', 'hidratación' ), 'avoid' => array( 'retinol' ), 'budget' => 150000 ) );
		$names[42]   = 'Ana Pérez';
		$points[42]  = 1470;
		$repurch[42] = array( 'date' => '2027-01-15', 'product' => 'Sérum de vitamina C' );

		$out = $make()->view( 42 );
		adm09_check( 200 === $out['status'], 'estado 200: ' . $out['status'] );
		$html = $out['html'];
		$read = $text( $out );
		adm09_check( str_contains( $html, 'data-bsc-customer-chat' ) && str_contains( $read, 'Chat de Ana Pérez' ), 'encabezado con el nombre' );
		foreach ( array( $wa, $ig ) as $who ) {
			adm09_check( str_contains( $html, 'href="https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox&amp;thread=' . $who['thread'] . '"' ), 'enlace a la bandeja del hilo ' . $who['channel'] );
		}
		adm09_check( str_contains( $read, 'WhatsApp' ) && str_contains( $read, 'Instagram' ), 'canales' );
		adm09_check( str_contains( $read, '10/12/2026 10:30' ) && str_contains( $read, '12/12/2026 04:00' ), 'última actividad en hora de Bogotá' );
		adm09_check( strpos( $html, $ig['thread'] ) < strpos( $html, $wa['thread'] ), 'el hilo más reciente va primero' );
		adm09_check( str_contains( $read, 'Mixta' ) && str_contains( $read, 'Hidratación' ) && str_contains( $read, 'Manchas' ) && str_contains( $read, 'Retinol' ) && str_contains( $read, '150.000' ), 'perfil de piel' );
		$flat = preg_replace( '/\s+/u', ' ', $read );
		adm09_check( 1 === preg_match( '/WhatsApp Promociones Retirada 01\/11\/2026/u', $flat ) && 1 === preg_match( '/WhatsApp Avisos de pedido Autorizada/u', $flat ), 'la baja de promociones y el aviso de pedido por WhatsApp constan: ' . $flat );
		adm09_check( 1 === preg_match( '/Instagram Promociones Sin registro/u', $flat ) && 1 === preg_match( '/Instagram Avisos de pedido Autorizada/u', $flat ), 'Instagram por separado' );
		adm09_check( str_contains( $read, '1.470' ) && str_contains( $read, '$110.250' ), 'puntos y su valor en pesos: ' . $read );
		adm09_check( str_contains( $read, '15/01/2027' ) && str_contains( $read, 'Sérum de vitamina C' ), 'recompra estimada' );
		adm09_check( str_contains( $read, '2 mensajes' ) && str_contains( $read, '1 nota privada' ), 'conteos de mensajes y de notas con permiso: ' . $read );
	};

	// --------------------------------------------------------------- Sin permiso de lectura
	$scenarios['sin_permiso'] = static function () use ( $clean, $make, $enroll, $profile, &$caps, &$points ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$profile( $wa, array( 'skin' => 'seca' ) );
		$points[42] = 99;
		foreach ( array( array(), array( 'bsc_chat_notes' ), array( 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_configure' ) ) as $set ) {
			$caps = $set;
			$tab  = $make();
			$out  = $tab->view( 42 );
			adm09_check( 403 === $out['status'] && '' === $out['html'], 'sin bsc_chat_read: 403 y nada de HTML (' . implode( ',', $set ) . ')' );
			ob_start();
			$tab->output( 42 );
			adm09_check( '' === ob_get_clean(), 'sin permiso no se imprime nada' );
			adm09_check( ! $tab->visible( 42 ), 'sin permiso la pestaña no aparece' );
		}
		$caps = array( 'bsc_chat_read' );
		adm09_check( $make()->visible( 42 ) && 200 === $make()->view( 42 )['status'], 'con lectura aparece' );
		adm09_check( 403 === $make( true, 0 )->view( 42 )['status'], 'sin persona autenticada, 403' );
		adm09_check( 403 === $make()->view( 0 )['status'] || 404 === $make()->view( 0 )['status'], 'cuenta inválida no se consulta' );
	};

	// --------------------------------------------------------------- Clienta sin verificar
	$scenarios['sin_verificar'] = static function () use ( $clean, $make, $enroll, $say, $profile, $text, &$points, &$repurch ): void {
		$clean();
		$unv = $enroll( 43, 'whatsapp', 'cuenta-wa', false );
		$say( $unv['thread'], 1 );
		$points[43]  = 500;
		$repurch[43] = array( 'date' => '2027-02-01', 'product' => 'Crema' );
		$out         = $make()->view( 43 );
		adm09_check( 200 === $out['status'], 'la pestaña responde para una cuenta sin chat verificado' );
		adm09_check( ! str_contains( $out['html'], $unv['thread'] ) && ! str_contains( $out['html'], 'page=bsc-chat-inbox' ), 'ningún hilo ni enlace' );
		adm09_check( str_contains( $text( $out ), 'no tiene un chat verificado' ), 'lo dice: ' . $text( $out ) );
		adm09_check( ! str_contains( $out['html'], '500' ) && ! str_contains( $out['html'], 'Crema' ), 'ni puntos ni recompra sin verificar' );
		$none = $make()->view( 999 );
		adm09_check( 200 === $none['status'] && ! str_contains( $none['html'], 'bsc-chat-inbox' ), 'una cuenta sin identidades tampoco muestra hilos' );
	};

	// --------------------------------------------------------------- Vínculo por código o cuenta sin fecha: no identifica
	$scenarios['solo_codigo'] = static function () use ( $clean, $make, $enroll, $say, $text, $db, $p ): void {
		$clean();
		// Un hilo vinculado por código a la clienta, pero la identidad no tiene cuenta ni verificación.
		$code = $enroll( null, 'whatsapp', 'cuenta-wa', false );
		$say( $code['thread'], 1 );
		// Identidad con cuenta puesta y sin fecha de verificación.
		$half = $enroll( 42, 'instagram', 'cuenta-ig', false );
		// Identidad con verificación en el futuro: aún no vale.
		$future = $enroll( 42, 'web', 'sitio', false );
		adm09_check( 1 === $db->query( "UPDATE `{$p}identities` SET verified_at=DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 1 DAY) WHERE id='{$future['identity']}'" ), 'verificación futura' );
		$out = $make()->view( 42 );
		foreach ( array( $code, $half, $future ) as $who ) {
			adm09_check( ! str_contains( $out['html'], $who['thread'] ), 'hilo no identificado oculto: ' . $who['channel'] );
		}
		adm09_check( str_contains( $text( $out ), 'no tiene un chat verificado' ), 'se muestra como sin verificar' );
	};

	// --------------------------------------------------------------- Una identidad verificada no arrastra a las que no lo están
	$scenarios['mezcla'] = static function () use ( $clean, $make, $enroll, $say, $consent, $text ): void {
		$clean();
		$ok   = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$half = $enroll( 42, 'instagram', 'cuenta-ig', false );
		$code = $enroll( null, 'web', 'sitio', false );
		$say( $half['thread'], 1 );
		$say( $code['thread'], 1 );
		$consent( $half, 'marketing', 1, 'granted' );
		$out  = $make()->view( 42 );
		$flat = preg_replace( '/\s+/u', ' ', $text( $out ) );
		adm09_check( str_contains( $out['html'], $ok['thread'] ) && ! str_contains( $out['html'], $half['thread'] ) && ! str_contains( $out['html'], $code['thread'] ), 'solo el hilo con identidad verificada' );
		adm09_check( ! str_contains( $flat, 'Instagram' ) && ! str_contains( $flat, 'Web ' ), 'ni sus canales ni sus permisos: ' . $flat );
	};

	// --------------------------------------------------------------- Notas privadas y propietario del hilo
	$scenarios['notas'] = static function () use ( $clean, $make, $enroll, $say, $text, &$caps, &$actor ): void {
		$clean();
		$mine   = $enroll( 42, 'whatsapp', 'cuenta-wa', true, 1, 7, 'human', '2026-12-11 10:00:00' );
		$theirs = $enroll( 42, 'instagram', 'cuenta-ig', true, 1, 8, 'human', '2026-12-12 10:00:00' );
		$free   = $enroll( 42, 'web', 'sitio', true, 1, null, 'bot', '2026-12-09 10:00:00' );
		foreach ( array( $mine, $theirs, $free ) as $who ) {
			$say( $who['thread'], 1 );
			$say( $who['thread'], 2, 'note', 'internal', 'agent' );
			$say( $who['thread'], 3, 'note', 'internal', 'agent' );
		}
		// Con permiso de notas y de reparto: todos los hilos y el conteo de notas.
		$caps = array( 'bsc_chat_read', 'bsc_chat_notes', 'bsc_chat_assign' );
		$out  = $make()->view( 42 );
		adm09_check( str_contains( $out['html'], $theirs['thread'] ) && str_contains( $text( $out ), '2 notas privadas' ), 'supervisora ve el hilo ajeno y las notas' );
		// Sin permiso de notas: ni el conteo ni la palabra «nota», y el contenido del mensaje 1 sigue contando solo mensajes públicos.
		$caps = array( 'bsc_chat_read', 'bsc_chat_assign' );
		$out  = $make()->view( 42 );
		adm09_check( 3 === preg_match_all( '/1 mensaje\b/u', $text( $out ) ), 'cada hilo cuenta un solo mensaje público: ' . $text( $out ) );
		adm09_check( ! str_contains( mb_strtolower( $text( $out ) ), 'nota' ), 'sin permiso de notas no aparece ni el conteo: ' . $text( $out ) );
		// Lectura sin reparto: solo sus hilos y los libres. El de otra persona no aparece.
		$caps = array( 'bsc_chat_read' );
		$out  = $make()->view( 42 );
		adm09_check( ! str_contains( $out['html'], $theirs['thread'] ) && str_contains( $out['html'], $mine['thread'] ) && str_contains( $out['html'], $free['thread'] ), 'sin bsc_chat_assign no ve el hilo de otra persona' );
		// Otra persona de lectura ve el hilo que antes era ajeno.
		$other = $make( true, 8 )->view( 42 );
		adm09_check( str_contains( $other['html'], $theirs['thread'] ) && ! str_contains( $other['html'], $mine['thread'] ), 'cada persona ve los suyos' );
	};

	// --------------------------------------------------------------- Módulo apagado
	$scenarios['apagado'] = static function () use ( $clean, $make, $enroll, $profile, &$points ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$profile( $wa, array( 'skin' => 'seca' ) );
		$points[42] = 10;
		$tab        = $make( false );
		$out        = $tab->view( 42 );
		adm09_check( 404 === $out['status'] && '' === $out['html'], 'apagado: nada de HTML' );
		adm09_check( ! $tab->visible( 42 ), 'apagado: la pestaña no existe' );
		ob_start();
		$tab->output( 42 );
		adm09_check( '' === ob_get_clean(), 'apagado: no se imprime nada' );
		// El gancho estático del tema, con el módulo en su estado por defecto (apagado).
		ob_start();
		CustomerTab::print_for( 42 );
		adm09_check( '' === ob_get_clean(), 'apagado: print_for no imprime' );
		CustomerTab::enqueue();
		adm09_check( array() === $GLOBALS['enqueued'], 'apagado: no se encola ningún script' );
		adm09_check( ! CustomerTab::available(), 'apagado: no disponible' );
	};

	// --------------------------------------------------------------- Datos de otra clienta
	$scenarios['otra_clienta'] = static function () use ( $clean, $make, $enroll, $say, $consent, $profile, &$names, &$points, &$repurch, $text ): void {
		$clean();
		$a = $enroll( 42, 'whatsapp', 'cuenta-wa-a', true );
		$b = $enroll( 44, 'whatsapp', 'cuenta-wa-b', true );
		$c = $enroll( 42, 'instagram', 'cuenta-ig-otro-equipo', true, 2 );
		$say( $a['thread'], 1 );
		$say( $b['thread'], 1 );
		$profile( $b, array( 'skin' => 'grasa', 'concerns' => array( 'acné' ), 'avoid' => array( 'alcohol' ), 'budget' => 777000 ) );
		$consent( $b, 'marketing', 1, 'granted' );
		$names[44]   = 'Beatriz Secreta';
		$points[44]  = 98765;
		$repurch[44] = array( 'date' => '2027-03-03', 'product' => 'Producto de Beatriz' );
		$names[42]   = 'Ana';
		$points[42]  = 12;
		$out         = $make()->view( 42 );
		$read        = $text( $out );
		adm09_check( ! str_contains( $out['html'], $b['thread'] ) && ! str_contains( $out['html'], $c['thread'] ), 'hilos ajenos y de otro equipo fuera' );
		foreach ( array( 'Beatriz', 'Grasa', 'Acné', 'Alcohol', '777.000', '98.765', 'Producto de Beatriz', '03/03/2027' ) as $secret ) {
			adm09_check( ! str_contains( $read, $secret ), 'dato de otra clienta visible: ' . $secret );
		}
		adm09_check( str_contains( $read, 'Sin perfil de piel autorizado' ), 'su propio perfil vacío se dice: ' . $read );
		adm09_check( str_contains( $read, 'Sin registro' ) && str_contains( $read, '12 puntos' ), 'sus permisos y puntos, no los de otra' );
		$mine = $make()->view( 44 );
		adm09_check( str_contains( $mine['html'], $b['thread'] ) && ! str_contains( $mine['html'], $a['thread'] ), 'y la otra ve solo lo suyo' );
	};

	// --------------------------------------------------------------- XSS en nombres
	$scenarios['xss'] = static function () use ( $clean, $make, $enroll, &$names, &$points, &$repurch, &$inbox ): void {
		$clean();
		$enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$names[42]   = '<script>alert(1)</script>"><img src=x onerror=alert(2)>';
		$points[42]  = 5;
		$repurch[42] = array( 'date' => '2027-01-15', 'product' => '<img src=x onerror=alert(3)>\'"<svg onload=alert(4)>' );
		$inbox       = 'https://sitio.test/wp-admin/admin.php?page=bsc-chat-inbox&x="><script>alert(5)</script>';
		$html        = $make()->view( 42 )['html'];
		adm09_check( '' !== $html, 'se pinta' );
		adm09_check( 0 === preg_match( '/<(script|img|svg)\b/i', $html ), 'ninguna etiqueta inyectada' );
		adm09_check( str_contains( $html, '&lt;script&gt;' ) && str_contains( $html, '&lt;img' ), 'el texto se escapa y se conserva' );
		// Se analiza como lo haría el navegador: ni elementos peligrosos ni atributos de evento.
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>' );
		foreach ( ( new DOMXPath( $dom ) )->query( '//*' ) as $node ) {
			adm09_check( ! in_array( $node->nodeName, array( 'script', 'img', 'svg', 'iframe' ), true ), 'elemento inyectado: ' . $node->nodeName );
			foreach ( $node->attributes as $attribute ) {
				adm09_check( ! str_starts_with( strtolower( $attribute->nodeName ), 'on' ), 'atributo de evento: ' . $attribute->nodeName );
			}
		}
	};

	// --------------------------------------------------------------- Recompra, puntos y perfil sin datos o rotos
	$scenarios['sin_datos'] = static function () use ( $clean, $make, $enroll, $profile, $text, $db, $p, &$points, &$repurch ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$out = $make()->view( 42 );
		$read = $text( $out );
		adm09_check( str_contains( $read, 'Sin datos suficientes para estimar la próxima recompra' ), 'sin datos de recompra lo dice: ' . $read );
		adm09_check( 0 === preg_match( '#\d{2}/\d{2}/\d{4}#', preg_replace( '#\d{2}/\d{2}/\d{4} \d{2}:\d{2}#', '', $read ) ), 'no inventa una fecha' );
		adm09_check( str_contains( $read, 'Puntos no disponibles' ), 'puntos ausentes se dicen, no se muestran como cero: ' . $read );
		adm09_check( str_contains( $read, 'Sin conversaciones' ) === false, 'tiene un hilo' );
		// Fecha basura de la fuente: se trata como sin datos.
		$repurch[42] = array( 'date' => '31/02/2027', 'product' => 'X' );
		adm09_check( str_contains( $text( $make()->view( 42 ) ), 'Sin datos suficientes' ), 'fecha inválida es sin datos' );
		$points[42] = 0;
		adm09_check( str_contains( $text( $make()->view( 42 ) ), '0 puntos' ), 'cero puntos reales se muestra como cero' );
		// Perfil retirado.
		$profile( $wa, array( 'skin' => 'seca' ) );
		adm09_check( str_contains( $text( $make()->view( 42 ) ), 'Seca' ), 'perfil vigente' );
		$store = new SkinProfileStore( $db, new UnitOfWork( $db ), new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) ) );
		$store->withdraw( $wa );
		$read = $text( $make()->view( 42 ) );
		adm09_check( ! str_contains( $read, 'Seca' ) && str_contains( $read, 'Sin perfil de piel autorizado' ), 'perfil retirado no se muestra' );
		// Perfil ilegible: no rompe la ficha ni filtra el motivo.
		$db->query( "UPDATE `{$p}skin_profile` SET state='granted',profile_cipher='v1.deadbeef',revision=revision+1" );
		$broken = $make()->view( 42 );
		adm09_check( 200 === $broken['status'] && str_contains( $text( $broken ), 'No se pudo leer el perfil de piel' ) && str_contains( $broken['html'], 'bsc-chat-inbox' ), 'perfil ilegible: aviso y el resto sigue' );
		adm09_check( ! str_contains( $broken['html'], 'deadbeef' ) && ! str_contains( $broken['html'], 'decryption' ), 'sin detalles técnicos' );
	};

	// --------------------------------------------------------------- Sin conversaciones y límite de la lista
	$scenarios['lista'] = static function () use ( $clean, $make, $enroll, $text, $db, $p ): void {
		$clean();
		$enroll( 42, 'whatsapp', 'cuenta-wa', true );
		// Sin hilos: una identidad verificada sin hilo.
		$db->query( "DELETE FROM `{$p}threads`" );
		$read = $text( $make()->view( 42 ) );
		adm09_check( str_contains( $read, 'Sin conversaciones' ), 'sin hilos lo dice: ' . $read );
		// Más hilos que el tope: la lista se corta y lo avisa.
		for ( $i = 0; $i < CustomerTab::MAX_THREADS + 3; ++$i ) {
			$enroll( 42, 'whatsapp', 'cuenta-wa-' . $i, true );
		}
		$out = $make()->view( 42 );
		adm09_check( CustomerTab::MAX_THREADS === substr_count( $out['html'], 'page=bsc-chat-inbox&amp;thread=' ), 'tope de hilos' );
		adm09_check( str_contains( $text( $out ), 'Se muestran las últimas' ), 'avisa del recorte' );
		$sql = array_values( array_filter( $db->log, static fn( string $q ): bool => str_contains( $q, "FROM `{$p}threads` t" ) ) );
		adm09_check( array() !== $sql && str_contains( (string) end( $sql ), 'LIMIT ' . ( CustomerTab::MAX_THREADS + 1 ) ), 'el tope va en SQL' );
	};


	// --------------------------------------------------------------- Ronda 2: permiso de privacidad
	$scenarios['privacidad'] = static function () use ( $clean, $make, $enroll, $consent, $profile, $text, $db, $p, &$caps ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$consent( $wa, 'marketing', 1, 'granted' );
		$profile( $wa, array( 'skin' => 'mixta', 'budget' => 150000 ) );
		$caps       = array( 'bsc_chat_read', 'bsc_chat_notes', 'bsc_chat_assign' );
		$db->log    = array();
		$out        = $make()->view( 42 );
		$read       = $text( $out );
		adm09_check( 200 === $out['status'] && str_contains( $read, 'Datos de privacidad: se requiere permiso de privacidad' ), 'rótulo sin permiso: ' . $read );
		adm09_check( str_contains( $out['html'], $wa['thread'] ), 'las conversaciones siguen visibles' );
		adm09_check( ! str_contains( $read, 'Mixta' ) && ! str_contains( $read, '150.000' ) && ! str_contains( $read, 'Promociones' ) && ! str_contains( $read, 'Autorizada' ), 'ni perfil ni autorizaciones' );
		$touched = array_filter( $db->log, static fn( string $q ): bool => str_contains( $q, "{$p}skin_profile" ) || str_contains( $q, "{$p}consents" ) );
		adm09_check( array() === $touched, 'no se consulta ni se descifra nada de privacidad' );
		adm09_check( '0' === $db->get_var( "SELECT COUNT(*) FROM `{$p}changes`" ), 'sin mostrar nada no se audita' );
		$caps    = array( 'bsc_chat_read', 'bsc_chat_privacy' );
		$db->log = array();
		$with    = $text( $make()->view( 42 ) );
		$last = array_values( array_filter( $db->log, static fn( string $q ): bool => str_contains( $q, "FROM `{$p}consents` c" ) ) );
		adm09_check( 1 === count( $last ) && str_contains( $last[0], 'SELECT MAX(x.version)' ), 'solo la última versión de cada permiso, en SQL' );
		adm09_check( str_contains( $with, 'Mixta' ) && str_contains( $with, 'Promociones' ) && ! str_contains( $with, 'se requiere permiso de privacidad' ), 'con permiso aparece todo' );
	};

	// --------------------------------------------------------------- Ronda 2: pertenencia por cuenta de canal
	$scenarios['canales'] = static function () use ( $clean, $make, $enroll, $consent, $text, &$members ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$ig = $enroll( 42, 'instagram', 'cuenta-ig', true );
		$consent( $wa, 'marketing', 1, 'granted' );
		$consent( $ig, 'marketing', 1, 'withdrawn' );
		$members = array( 'whatsapp' );
		$out     = $make()->view( 42 );
		$flat    = preg_replace( '/\s+/u', ' ', $text( $out ) );
		adm09_check( str_contains( $out['html'], $wa['thread'] ) && ! str_contains( $out['html'], $ig['thread'] ), 'solo el hilo del canal propio' );
		adm09_check( str_contains( $flat, 'WhatsApp Promociones Autorizada' ) && ! str_contains( $flat, 'Instagram' ), 'solo las autorizaciones del canal propio: ' . $flat );
		$members = array();
		$none    = $make()->view( 42 );
		adm09_check( ! str_contains( $none['html'], $wa['thread'] ) && ! str_contains( $none['html'], $ig['thread'] ) && str_contains( $text( $none ), 'Sin conversaciones visibles' ), 'sin canales, sin hilos' );
		$closed = $make( true, null, false )->view( 42 );
		adm09_check( ! str_contains( $closed['html'], $wa['thread'] ) && ! str_contains( $closed['html'], 'Promociones' ), 'sin función de pertenencia falla cerrado' );
	};

	// --------------------------------------------------------------- Ronda 2: auditoría de la lectura
	$scenarios['auditoria'] = static function () use ( $clean, $make, $enroll, $profile, $consent, $text, $db, $p, &$caps, &$audit_f ): void {
		$clean();
		$wa = $enroll( 42, 'whatsapp', 'cuenta-wa', true );
		$unv = $enroll( 43, 'whatsapp', 'cuenta-wa-2', false );
		$profile( $wa, array( 'skin' => 'mixta' ) );
		$consent( $wa, 'marketing', 1, 'granted' );
		$rows = static fn(): array => $db->get_results( "SELECT * FROM `{$p}changes`" );
		$make()->view( 42 );
		$one = $rows();
		adm09_check( 1 === count( $one ) && 'customer_chat' === $one[0]['entity'] && '7' === $one[0]['actor_id'] && 'c42.skin.consents' === $one[0]['reason'] && '1' === $one[0]['team_id'] && null === $one[0]['thread_id'], 'una entrada con actor, cliente y secciones: ' . json_encode( $one ) );
		adm09_check( ! str_contains( json_encode( $one ), 'mixta' ) && ! str_contains( json_encode( $one ), 'Promociones' ), 'sin contenido' );
		$make()->view( 43 );
		$make( false )->view( 42 );
		$caps = array();
		$make()->view( 42 );
		$caps = array( 'bsc_chat_read' );
		$make()->view( 42 );
		adm09_check( 1 === count( $rows() ), 'no se audita si no se mostró nada (sin verificar, apagado, sin lectura, sin privacidad)' );
		// Si la auditoría falla, el contenido no se muestra.
		$caps       = array( 'bsc_chat_read', 'bsc_chat_privacy' );
		$audit_f    = true;
		$db->log    = array();
		$out        = $make()->view( 42 );
		$read       = $text( $out );
		adm09_check( ! str_contains( $read, 'Mixta' ) && ! str_contains( $read, 'Promociones' ) && str_contains( $read, 'No se pudo registrar el acceso' ), 'sin auditoría no se muestra: ' . $read );
		adm09_check( array() === array_filter( $db->log, static fn( string $q ): bool => str_contains( $q, "{$p}skin_profile" ) || str_contains( $q, "{$p}consents" ) ), 'ni se lee' );
		adm09_check( str_contains( $out['html'], $wa['thread'] ), 'las conversaciones siguen' );
	};

	// Orden directo, inverso y otra vez directo.
	foreach ( array( array_keys( $scenarios ), array_reverse( array_keys( $scenarios ) ), array_keys( $scenarios ) ) as $order ) {
		foreach ( $order as $label ) {
			try {
				$scenarios[ $label ]();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $label . ' → ' . $error->getMessage(), 0, $error );
			}
		}
	}


	// ----------------------------------------------------------------- Derivación de claves: la de Module::encryption()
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
	$crypt_of = static function ( object $tab ): Encryption {
		$skin = ( new ReflectionProperty( CustomerTab::class, 'skin' ) )->getValue( $tab );
		$enc  = ( new ReflectionProperty( SkinProfileStore::class, 'crypto' ) )->getValue( $skin );
		return $enc;
	};
	$mine = ( new ReflectionMethod( CustomerTab::class, 'wordpress' ) )->invoke( null );
	adm09_check( $mine instanceof CustomerTab, 'la pestaña real se construye con la clave maestra' );
	$reset = static function (): void {
		( new ReflectionProperty( \BSC\Chat\Module::class, 'services' ) )->setValue( null, array() );
	};
	$reset();
	$theirs = \BSC\Chat\Module::encryption();
	adm09_check( $theirs instanceof Encryption, 'Module::encryption() se construye' );
	$mine_crypto = $crypt_of( $mine );
	adm09_check( $mine_crypto->fingerprint( 'cuenta', 'account:whatsapp' ) === $theirs->fingerprint( 'cuenta', 'account:whatsapp' ), 'huella idéntica' );
	adm09_check( $theirs->decrypt( $mine_crypto->encrypt( 'dato', 'skin:1:1' ), 'skin:1:1' ) === 'dato' && $mine_crypto->decrypt( $theirs->encrypt( 'dato', 'skin:1:1' ), 'skin:1:1' ) === 'dato', 'cifrado intercambiable' );
	adm09_check( str_contains( (string) file_get_contents( $root . '/src/Admin/CustomerTab.php' ), 'Module::encryption()' ) && ! str_contains( (string) file_get_contents( $root . '/src/Admin/CustomerTab.php' ), 'hash_hkdf' ), 'CustomerTab usa Module::encryption() y no deriva la clave por su cuenta' );
	// Testigo de la clave A con la clave B: la pestaña no aparece y no se escribe nada.
	$GLOBALS['options']['bsc_chat_key_witness'] = \BSC\Chat\Infrastructure\Security\Secrets::witness( $master );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
	$reset();
	adm09_check( null === ( new ReflectionMethod( CustomerTab::class, 'wordpress' ) )->invoke( null ), 'con una clave que no coincide no hay pestaña' );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . $master );
	$reset();
	unset( $GLOBALS['options']['bsc_chat_key_witness'] );
	// La pertenencia real es la de Module::member(): lectura del chat en el equipo y cuenta del módulo.
	$GLOBALS['wp_caps'] = array( 'bsc_chat_read' );
	$member = ( new ReflectionProperty( CustomerTab::class, 'member' ) )->getValue( $mine );
	adm09_check( $member instanceof Closure, 'hay función de pertenencia' );
	adm09_check( true === $member( 'whatsapp' ), 'whatsapp pertenece con lectura' );
	adm09_check( false === $member( 'sms' ), 'canal desconocido no pertenece' );
	$GLOBALS['wp_caps'] = array();
	adm09_check( false === $member( 'whatsapp' ), 'sin lectura no pertenece' );
	putenv( 'BSC_CHAT_ENCRYPTION_KEY' );

	// ----------------------------------------------------------------- Archivos: JS sin HTML interpretado, LF y la entrada del tema
	$js = (string) file_get_contents( $root . '/assets/js/customer-tab.js' );
	adm09_check( '' !== $js && str_contains( $js, 'textContent' ), 'el JS existe y usa textContent' );
	foreach ( array( 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', 'setAttribute(\'on', 'fetch(', 'XMLHttpRequest' ) as $banned ) {
		adm09_check( ! str_contains( $js, $banned ), 'JS sin ' . $banned );
	}
	$theme = dirname( $root, 2 ) . '/admin/bsc-customers-page.php';
	foreach ( array( $root . '/src/Admin/CustomerTab.php', $root . '/assets/js/customer-tab.js', $theme, __FILE__ ) as $file ) {
		adm09_check( ! str_contains( (string) file_get_contents( $file ), "\r" ), 'LF: ' . basename( $file ) );
	}
	$page = (string) file_get_contents( $theme );
	adm09_check( 1 === preg_match_all( '/CustomerTab::print_for/', $page ) && 1 === preg_match_all( '/CustomerTab::enqueue/', $page ), 'el tema llama a la pestaña una vez en cada punto' );
	adm09_check( str_contains( $page, "class_exists( '\\BSC\\Chat\\Admin\\CustomerTab'" ), 'el tema guarda la llamada con class_exists' );
	echo "ADM09 OK pestaña de chat en Clientes: verificada, permisos, sin verificar, código, notas, apagado, aislamiento, XSS y repetición.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, get_class( $error ) . ': ' . $error->getMessage() . "\n" );
	$exit = 1;
} finally {
	foreach ( array_reverse( $tables ) as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
	}
	if ( '0' !== $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ) ) {
		fwrite( STDERR, "ADM09 dejó residuos.\n" );
		$exit = 1;
	}
}
exit( $exit );

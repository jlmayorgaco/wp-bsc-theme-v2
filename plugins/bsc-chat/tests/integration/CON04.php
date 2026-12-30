<?php
/**
 * Posventa conectada (CON04): migración 018, almacén de solicitudes de dirección contra MySQL desechable y cableado del módulo.
 *
 * Datos sintéticos, sin red. Lo que depende del sitio (aviso de pago, guía, pregunta de entrega, respuesta «1» y estado del
 * pedido de la clienta verificada) se prueba de extremo a extremo con el guion `docs/chat-bsc/evidencia/CON04-capturas/con04-demo.cjs`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Db\Schema;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Store\AddressRequests;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

/** Conexión real con la forma de wpdb que usa el almacén. */
class Con04Db {
	public string $last_error = '';
	public int $insert_id     = 0;

	/** @param mysqli $connection Conexión. @param string $prefix Prefijo exclusivo. */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param bool $on Silenciar. */
	public function suppress_errors( bool $on = true ): bool {
		return false;
	}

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
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		$this->insert_id  = (int) $this->connection->insert_id;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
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
class_alias( Con04Db::class, 'wpdb' );

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function con04_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CON04: ' . $message );
	}
}

/** Genera un UUID v4 en minúsculas. */
function con04_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

// --------------------------------------------------------------------------------------------- sin base de datos

$root  = dirname( __DIR__, 2 );
$known = ( require $root . '/migrations/001_tables.php' ) + ( require $root . '/migrations/004_preferences.php' ) + ( require $root . '/migrations/005_restock.php' );
$found = Schema::discover_migrations( $root, $known );
con04_check( ! isset( $found['rejected']['018_postsale.php'] ), 'la migración 018 es aceptada: ' . ( $found['rejected']['018_postsale.php'] ?? '' ) );
foreach ( array( 'address_requests', 'thread_links', 'link_attempts', 'special_orders' ) as $table ) {
	con04_check( isset( $found['templates'][ $table ] ), 'la migración define ' . $table );
}
con04_check( str_contains( $found['templates']['address_requests'], 'UNIQUE KEY one_per_order' ), 'una sola solicitud por pedido' );

$source = (string) file_get_contents( $root . '/src/Module.php' );
// Apagado por defecto: sin la bandera, o con el módulo apagado, no se cuelga ningún gancho ni se hace ningún barrido.
con04_check( 1 === preg_match( '/function connect_postsale\(\): void \{\s*if \( ! function_exists\( \'add_action\' \) \|\| ! self::postsale_on\(\) \) \{\s*return;/s', $source ), 'sin la bandera no se registran los ganchos del tema' );
con04_check( 1 === preg_match( '/function postsale_on\(\): bool \{\s*if \( \'off\' === self::\$mode \) \{\s*return false;/s', $source ), 'con el módulo apagado la posventa está apagada' );
con04_check( str_contains( $source, "'bsc_wompi_payment_verified', array( self::class, 'on_payment_verified' ), 20, 1" ), 'el aviso de pago cuelga del gancho de Wompi con prioridad 20' );
con04_check( str_contains( $source, "'bsc_order_tracking_saved', array( self::class, 'on_tracking_saved' ), 10, 2" ), 'el aviso de guía cuelga de bsc_order_tracking_saved' );
con04_check( str_contains( $source, "'bsc_address_change_validated', array( self::class, 'on_address_validated' ), 10, 2" ), 'la validación de bodega cuelga de su gancho' );
con04_check( str_contains( $source, 'self::on_paid()->sweep( 50 )' ) && str_contains( $source, 'self::on_tracking()->sweep()' ) && str_contains( $source, 'self::ask_delivery()->sweep()' ) && str_contains( $source, 'reconcile_stale( 900 )' ), 'periodic() barre pagos, guías, entregas y reservas' );
con04_check( 1 === preg_match( '/if \( self::postsale_on\(\) \) \{\s*self::on_paid\(\)->sweep\( 50 \);/s', $source ), 'los barridos solo corren con la bandera encendida' );
con04_check( 1 === preg_match( '/self::change_address\(\)->purge\(\);\s*self::link_threads\(\)->purge\(\);/s', $source ), 'la retención corre aunque la bandera esté apagada' );
con04_check( str_contains( $source, "'address_requests' => array( 'cipher' )" ) && str_contains( $source, "'special_orders'   => array( 'cipher' )" ), 'las columnas cifradas nuevas están declaradas' );
// CNX03: el turno posventa pasa por after_sales_turn (lista de espera de talleres, sin bandera); la entrega sigue detrás de la bandera.
con04_check( 1 === preg_match( '/function after_sales_turn\(.*?return self::postsale_on\(\) \? self::postsale_turn\( \$thread, \$text \) : null;/s', $source ) && 1 === preg_match( '/static fn\( Conversation \$thread, string \$text \): \?string => self::after_sales_turn\( \$thread, \$text \)/s', $source ) && 1 === preg_match( '/function postsale_turn\(.*?\$done = self::delivery_reply\( \$thread, \$text \);/s', $source ), 'sin la bandera ProcessTurn no recibe el paso de entrega (MVP01: pasa por postsale_turn, que llama primero a delivery_reply)' );
con04_check( 2 === substr_count( $source, 'static fn(): ?int => self::turn_customer()' ), 'la clienta del turno sale de LinkThreads::recognise en pedidos y puntos' );
con04_check( 1 === preg_match( '/function turn_customer\(\): \?int \{\s*if \( null === self::\$turn_thread \|\| ! self::postsale_on\(\) \) \{\s*return null;/s', $source ), 'sin la bandera toda visitante sigue sin verificar' );
con04_check( str_contains( $source, 'self::$turn_thread = $row[\'thread_id\']' ), 'handle_job fija el hilo del turno' );

// ProcessTurn: el paso de la posventa va después de la asesora y antes de la venta, y nunca con un turno inyectado.
$turn      = (string) file_get_contents( $root . '/src/Application/Assistant/ProcessTurn.php' );
$escape_at = (int) strpos( $turn, '$done = $this->escape(' );
$after_at  = (int) strpos( $turn, '( $this->after_sales )(' );
$sell_at   = (int) strpos( $turn, '$done = $this->sell(' );
con04_check( $escape_at > 0 && $after_at > $escape_at && $sell_at > $after_at, 'la respuesta de entrega se resuelve después de EscapeHatch y antes de la venta' );
con04_check( 1 === preg_match( '/null !== \$this->after_sales && ! \$injected/', $turn ), 'un texto inyectado nunca contesta una entrega' );

// El tema solo suma el monto aprobado, para que el chat lo compare con el total del pedido.
$theme = (string) file_get_contents( dirname( $root, 2 ) . '/inc/payments/wompi-security.php' );
con04_check( str_contains( $theme, "'_bsc_wompi_approved_cents'" ), 'el tema guarda el monto aprobado junto a la transacción' );

// Lo que escribe el tema con update_post_meta se lee también si HPOS no lo sincroniza.
$tracking = (string) file_get_contents( $root . '/src/Infrastructure/Store/Tracking.php' );
con04_check( str_contains( $tracking, 'get_post_meta' ) && str_contains( $tracking, "theme_meta( \$order, '_bsc_tracking_code' )" ), 'la guía se lee de las dos tablas de marcas' );

// --------------------------------------------------------------------------------------------- con base de datos

$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "CON04 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "CON04 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Con04Db( $conn, $prefix );
$exit   = 0;
$tables = array( 'address_requests', 'thread_links', 'link_attempts', 'special_orders' );

try {
	foreach ( $tables as $table ) {
		con04_check( true === $db->query( strtr( $found['templates'][ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
	}
	$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$store  = new AddressRequests( $db, new UnitOfWork( $db ), $crypto );
	$thread = con04_uuid();
	$other  = con04_uuid();
	$now    = new DateTimeImmutable( '2026-01-01 12:00:00', new DateTimeZone( 'UTC' ) );
	$later  = $now->modify( '+30 days' );

	$first = $store->save( 501, $thread, 7, 'Calle 1 # 2-3, Bogotá', $now, $later );
	con04_check( 'created' === $first['outcome'] && $first['id'] > 0, 'la primera solicitud se crea' );
	$raw = (string) $db->get_var( "SELECT cipher FROM `{$prefix}bsc_chat_address_requests` WHERE id={$first['id']}" );
	con04_check( '' !== $raw && ! str_contains( $raw, 'Calle 1' ), 'la dirección no queda en claro en la base' );
	$repeat = $store->save( 501, $thread, 7, 'Calle 1 # 2-3, Bogotá', $now, $later );
	con04_check( 'duplicate' === $repeat['outcome'] && $repeat['id'] === $first['id'], 'repetir la misma dirección no duplica' );
	$changed = $store->save( 501, $thread, 7, 'Carrera 9 # 8-7, Cali', $now, $later );
	con04_check( 'updated' === $changed['outcome'] && $changed['id'] === $first['id'], 'otra dirección del mismo pedido actualiza la solicitud' );
	$threw = false;
	try {
		$store->save( 501, $other, 8, 'Calle 99', $now, $later );
	} catch ( RuntimeException $error ) {
		$threw = 'address_store_conflict' === $error->getMessage();
	}
	con04_check( $threw, 'el pedido de otra clienta se rechaza' );
	con04_check( 1 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_address_requests`" ), 'siempre queda una sola fila por pedido' );

	$list = $store->for_thread( $thread, 10, $now->getTimestamp() );
	con04_check( 1 === count( $list ) && 'Carrera 9 # 8-7, Cali' === $list[0]['address'] && 501 === $list[0]['order_id'], 'la solicitud vigente se lee descifrada' );
	con04_check( array() === $store->for_thread( $other, 10, $now->getTimestamp() ), 'otro hilo no ve la solicitud' );
	con04_check( array() === $store->for_thread( $thread, 10, $later->getTimestamp() + 1 ), 'vencida deja de ser vigente' );
	con04_check( $thread === $store->thread_of( $first['id'] ) && null === $store->thread_of( 999999 ), 'el hilo de la solicitud se resuelve' );

	$export = $store->export( 7 );
	con04_check( 1 === count( $export ) && 'Carrera 9 # 8-7, Cali' === $export[0]['address'] && array() === $store->export( 8 ), 'la exportación de la clienta trae solo lo suyo' );

	con04_check( 0 === $store->resolve( $first['id'], $other ), 'otro hilo no resuelve la solicitud' );
	con04_check( 501 === $store->resolve( $first['id'], $thread ) && 0 === $store->resolve( $first['id'], $thread ), 'bodega la resuelve una sola vez' );

	// Retención: lo vencido se borra y devuelve el pedido para quitar su marca; lo vigente se queda.
	$store->save( 601, $thread, 7, 'Calle 6', $now, $now->modify( '+1 day' ) );
	$store->save( 602, $thread, 7, 'Calle 7', $now, $later );
	con04_check( array() === $store->purge( $now->getTimestamp(), 50 ), 'antes del vencimiento no se borra nada' );
	con04_check( array( 601 ) === $store->purge( $now->modify( '+2 days' )->getTimestamp(), 50 ), 'vencida se borra y devuelve su pedido' );
	con04_check( 1 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_address_requests`" ), 'la vigente se conserva' );
	con04_check( 1 === $store->erase( 7 ) && 0 === $store->erase( 7 ) && 0 === $store->erase( 0 ), 'el borrado de la clienta es completo e idempotente' );

	echo "CON04 OK: migración 018, almacén de solicitudes de dirección, cableado apagado por defecto y orden del turno.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'CON04 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	foreach ( $tables as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
	}
	$conn->close();
}
exit( $exit );

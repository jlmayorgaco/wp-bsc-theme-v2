<?php
/**
 * Conexión desde el arranque real (QA12): canje de puntos (VT11), vigilancia del envío (VT15) y registro compartido de
 * recuperación (SEG01).
 *
 * El módulo se carga como en producción (`index.php`, `Module::register()`, `after_setup_theme`) sobre MySQL desechable, en
 * simulación, con WordPress, WooCommerce y el tema como dobles y sin red. Cada escenario corre en un proceso propio porque el
 * arranque registra sus ganchos una sola vez por proceso:
 * - `off`: posventa encendida y las tres banderas nuevas apagadas. Sirve de referencia: ningún gancho, lectura ni aviso nuevo.
 * - `on`: las tres banderas encendidas en el proceso. Cada capacidad queda colgada y un recorrido mínimo por el gancho o el cron
 *   real llega a su pieza.
 * - `cut`: control. Banderas encendidas pero sin el plugin de puntos, sin el tema y sin plazo de transportadora: el cableado
 *   se corta y las comprobaciones de alcance del escenario `on` fallan, lo que demuestra que la validación detecta un cableado roto.
 * Datos sintéticos (`qa12-*`, `@example.invalid`). Cada proceso borra sus tablas al terminar, aunque falle.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

// ------------------------------------------------------------------ Proceso padre: compara los tres escenarios
if ( ! in_array( $argv[1] ?? '', array( 'off', 'on', 'cut' ), true ) ) {
	$runs = array();
	foreach ( array( 'off', 'on', 'cut' ) as $scenario ) {
		$process = proc_open( array( PHP_BINARY, '-d', 'allow_url_fopen=0', __FILE__, $scenario ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, __DIR__ );
		if ( ! is_resource( $process ) ) {
			fwrite( STDERR, "QA12: no se pudo iniciar el escenario {$scenario}.\n" );
			exit( 1 );
		}
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );
		$last = json_decode( (string) strrchr( "\n" . trim( $out ), "\n" ), true );
		if ( 0 !== $code || ! is_array( $last ) ) {
			fwrite( STDERR, "QA12: el escenario {$scenario} terminó con {$code}.\n" . $out . $err );
			exit( 1 );
		}
		echo implode( "\n", array_slice( explode( "\n", trim( $out ) ), 0, -1 ) ), "\n";
		$runs[ $scenario ] = $last;
	}
	$fails = 0;
	$check = static function ( bool $ok, string $label ) use ( &$fails ): void {
		echo ( $ok ? 'PASS' : 'FAIL' ), ' · padre · ', $label, "\n";
		$fails += $ok ? 0 : 1;
	};
	$added = array_values( array_diff( $runs['on']['hooks'], $runs['off']['hooks'] ) );
	$check( array( 'bsc_recovery_followups_cancelled 10/2 Module::on_recovery_cancelled' ) === $added, 'encender las tres banderas añade exactamente un gancho autorizado: ' . json_encode( $added ) );
	$check( array() === array_values( array_diff( $runs['off']['hooks'], $runs['on']['hooks'] ) ), 'encenderlas no retira ningún gancho' );
	$check( $runs['off']['hooks'] === $runs['cut']['hooks'], 'sin el tema, encender la coordinación no cuelga nada' );
	$expected = array(
		'on'  => array( true, true, true, true, true ),
		'off' => array( false, false, false, false, false ),
		'cut' => array( false, false, false, false, false ),
	);
	foreach ( $expected as $scenario => $values ) {
		$seen = array( $runs[ $scenario ]['points'], $runs[ $scenario ]['late_note'], $runs[ $scenario ]['late_row'], $runs[ $scenario ]['cancelled'], $runs[ $scenario ]['withdrawn'] );
		$check( $values === $seen, "alcance por capacidad en «{$scenario}» (canje, nota, fila, cancelación, baja): " . json_encode( $seen ) );
	}
	$check( 0 === $runs['off']['watch_reads'] && 0 === $runs['cut']['watch_reads'], 'apagada, la vigilancia del envío no lee nada' );
	$check( $runs['on']['watch_reads'] > 0, 'encendida, el barrido del cron consulta las alertas de retraso' );
	$check( null === $runs['off']['failure'] && null === $runs['on']['failure'], 'ningún paso del arranque ni del cron quedó contenido: ' . json_encode( array( $runs['off']['failure'], $runs['on']['failure'] ) ) );
	echo 0 === $fails ? "QA12 OK\n" : "QA12: {$fails} comprobaciones fallaron.\n";
	exit( 0 === $fails ? 0 : 1 );
}

// ------------------------------------------------------------------ Proceso hijo: un arranque real
$scenario = $argv[1];
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Application\Loyalty\ChatRedemption;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Module;

$GLOBALS['hooks']      = array();
$GLOBALS['options']    = array();
$GLOBALS['transients'] = array();
$GLOBALS['orders']     = array();
$GLOBALS['withdrawn']  = array();
$GLOBALS['mail']       = 0;

function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['hooks'][ $hook ][] = array( $callback, $args, $priority );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): bool {
	return add_action( $hook, $callback, $priority, $args );
}
function do_action( string $hook, mixed ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
	}
}
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $entry ) {
		$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $args ), 0, $entry[1] ) );
	}
	return $value;
}
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}
function wp_generate_uuid4(): string {
	$b = bin2hex( random_bytes( 16 ) );
	return substr( $b, 0, 8 ) . '-' . substr( $b, 8, 4 ) . '-4' . substr( $b, 13, 3 ) . '-a' . substr( $b, 17, 3 ) . '-' . substr( $b, 20, 12 );
}
function get_current_user_id(): int {
	return 0;
}
function user_can( int $user, string $capability ): bool {
	return false;
}
function current_user_can( string $capability ): bool {
	return false;
}
function get_users( array $args ): array {
	return array();
}
function get_userdata( int $id ): object|false {
	return 501 === $id ? (object) array(
		'ID'         => 501,
		'user_email' => 'QA12-Clienta@example.invalid',
	) : false;
}
function get_option( string $name, mixed $default = false ): mixed {
	return $GLOBALS['options'][ $name ] ?? $default;
}
function add_option( string $name, mixed $value = '', string $deprecated = '', mixed $autoload = null ): bool {
	if ( isset( $GLOBALS['options'][ $name ] ) ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['options'][ $name ] );
	return true;
}
function get_transient( string $name ): mixed {
	return $GLOBALS['transients'][ $name ] ?? false;
}
function set_transient( string $name, mixed $value, int $ttl = 0 ): bool {
	$GLOBALS['transients'][ $name ] = $value;
	return true;
}
function delete_transient( string $name ): bool {
	unset( $GLOBALS['transients'][ $name ] );
	return true;
}
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	return 1;
}
function as_schedule_single_action( int $when, string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
	return 1;
}
function as_has_scheduled_action( string $hook, ?array $args = null, string $group = '' ): bool {
	return true;
}
function as_schedule_recurring_action( int $when, int $interval, string $hook, array $args = array(), string $group = '' ): int {
	return 1;
}
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {}
/** Ninguna prueba sale a la red ni envía correo. */
function wp_remote_post(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_remote_request(): never {
	throw new RuntimeException( 'network_forbidden' );
}
function wp_mail(): bool {
	++$GLOBALS['mail'];
	return true;
}
function wp_salt( string $scheme = 'auth' ): string {
	return 'qa12-sal-sintetica-' . $scheme;
}
function wc_get_order( int $id ): ?object {
	return $GLOBALS['orders'][ $id ] ?? null;
}
final class WooCommerce {}

// Funciones del tema y del plugin de puntos. El escenario `cut` corta el cableado: no existen.
if ( 'cut' !== $scenario ) {
	function bsc_recovery_coordination_enabled(): bool {
		return 'yes' === get_option( 'bsc_recovery_coordination_enabled', 'no' );
	}
	function bsc_marketing_reminder_person_key( string $email, int $user = 0 ): string {
		return hash( 'sha256', 'qa12|' . strtolower( $email ) . '|' . $user );
	}
	function bsc_bp_get_balance( int $user ): int {
		return 0;
	}
	/** El canje nunca se ejecuta en esta suite: solo se comprueba que el caso de uso quede compuesto. */
	function bsc_bp_redeem_for_request(): never {
		throw new RuntimeException( 'redeem_forbidden' );
	}
}

/** Línea de envío del pedido. */
final class Qa12Shipping {
	public function get_method_id(): string {
		return 'flat_rate';
	}
}
/** Pedido de WooCommerce: solo lo que lee el módulo. */
final class Qa12Order {
	/** @param int $id Pedido. @param array<string,string> $meta Metadatos. */
	public function __construct( public int $id, public array $meta ) {}
	public function get_order_number(): string {
		return (string) $this->id;
	}
	public function get_status(): string {
		return 'shipped';
	}
	public function get_customer_id(): int {
		return 0;
	}
	public function get_date_paid(): ?object {
		return new DateTimeImmutable( '-12 days' );
	}
	public function get_shipping_methods(): array {
		return array( new Qa12Shipping() );
	}
	public function get_meta( string $key, bool $single = true ): mixed {
		return $this->meta[ $key ] ?? '';
	}
	public function read_meta_data( bool $force = false ): void {}
}

/** Conexión real con la forma mínima de wpdb. Registra las consultas. */
final class Qa12Db {
	public string $last_error = '';
	public string $options;
	public string $charset = 'utf8mb4';
	public string $collate = 'utf8mb4_unicode_ci';
	/** @var list<string> */
	public array $log = array();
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
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r;
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$this->log[]      = $sql;
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): string => (string) reset( $row ), $this->get_results( $sql ) );
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Qa12Db::class, 'wpdb' );

$fails = 0;
function qa12_check( bool $ok, string $label ): void {
	global $fails, $scenario;
	echo ( $ok ? 'PASS' : 'FAIL' ), ' · ', $scenario, ' · ', $label, "\n";
	$fails += $ok ? 0 : 1;
}
/** Llama a un método privado del módulo para preparar datos o leer un resultado; los recorridos van por los ganchos. */
function qa12_private( string $method, mixed ...$args ): mixed {
	$reflection = new ReflectionMethod( Module::class, $method );
	$reflection->setAccessible( true );
	return $reflection->invoke( null, ...$args );
}
/** Ganchos registrados, con prioridad, argumentos y destino legible. */
function qa12_hooks(): array {
	$out = array();
	foreach ( $GLOBALS['hooks'] as $hook => $entries ) {
		foreach ( $entries as $entry ) {
			$target = $entry[0] instanceof Closure ? 'closure' : ( is_array( $entry[0] ) ? substr( strrchr( '\\' . ( is_object( $entry[0][0] ) ? get_class( $entry[0][0] ) : $entry[0][0] ), '\\' ), 1 ) . '::' . $entry[0][1] : (string) $entry[0] );
			$out[]  = $hook . ' ' . $entry[2] . '/' . $entry[1] . ' ' . $target;
		}
	}
	sort( $out );
	return $out;
}

// ------------------------------------------------------------------ Base desechable
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	fwrite( STDERR, "QA12 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$connection = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $connection instanceof mysqli ) {
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
foreach ( array( 'BSC_CHAT_ENABLED', 'BSC_CHAT_SIMULATE', 'BSC_CHAT_SUPERVISE', 'BSC_CHAT_DEEPSEEK_ENABLED', 'BSC_CHAT_META_ENABLED', 'BSC_CHAT_WEB_ENABLED', 'BSC_CHAT_POINTS_REDEEM', 'BSC_CHAT_POSTSALE' ) as $variable ) {
	putenv( $variable );
}
putenv( 'BSC_CHAT_ENCRYPTION_KEY=' . base64_encode( random_bytes( 48 ) ) );
$result = array();
$code   = 0;

try {
	if ( $name !== $connection->query( 'SELECT DATABASE()' )->fetch_row()[0]
		|| true !== $connection->query( "CREATE TABLE {$prefix}options (option_id BIGINT AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes') ENGINE=InnoDB" ) ) {
		throw new RuntimeException( 'base inesperada' );
	}
	$db              = new Qa12Db( $connection, $prefix );
	$GLOBALS['wpdb'] = $db;

	// ---------------------------------------------------------- Arranque como en producción
	require dirname( __DIR__, 2 ) . '/index.php';
	Module::install();
	putenv( 'BSC_CHAT_ENABLED=1' );
	putenv( 'BSC_CHAT_SIMULATE=1' );
	putenv( 'BSC_CHAT_POSTSALE=1' );
	// En `cut` falta el plazo de la transportadora: la vigilancia queda encendida pero sin la entrada que necesita.
	if ( 'cut' !== $scenario ) {
		update_option( 'bsc_chat_delivery_transit_days', array( 'servientrega' => 3 ) );
	}
	if ( 'off' !== $scenario ) {
		putenv( 'BSC_CHAT_POINTS_REDEEM=1' );
		update_option( 'bsc_chat_delivery_watch_on', '1' );
		update_option( 'bsc_recovery_coordination_enabled', 'yes' );
	}
	do_action( 'after_setup_theme' );
	qa12_check( 'simulation' === Module::mode(), 'el módulo arranca en simulación' );
	$result['hooks'] = qa12_hooks();
	// El oyente del tema se cuelga después de leer la lista: solo observa lo que el chat anuncia.
	add_action(
		'bsc_contact_withdrawn',
		static function ( mixed $identity, mixed $channel ): void {
			$GLOBALS['withdrawn'][] = array( $identity, $channel );
		},
		10,
		2
	);

	// ---------------------------------------------------------- Mundo sintético: hilo verificado y pedido despachado
	$chat     = qa12_private( 'chat' );
	$identity = $chat->identity( new Identity( 'whatsapp', 'bsc-simulacion-wa', 'qa12-' . bin2hex( random_bytes( 6 ) ) ) );
	$thread   = $chat->thread( $identity->id, 1 );
	$thread   = $chat->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, ¿cómo va mi pedido?', Delivery::Received ), $thread->version );
	$connection->query( "UPDATE `{$prefix}bsc_chat_identities` SET customer_id=501, verified_at=UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE WHERE id='" . $connection->real_escape_string( $identity->id ) . "'" );
	$order_id                      = random_int( 1000000, 900000000 );
	$GLOBALS['orders'][ $order_id ] = new Qa12Order(
		$order_id,
		array(
			'_bsc_tracking_code'     => '700012345678',
			'_bsc_tracking_link'     => 'https://www.servientrega.com/rastreo?guia=700012345678',
			'_bsc_tracking_saved_at' => (string) ( time() - 10 * 86400 ),
			'_bsc_chat_thread_id'    => $thread->id,
		)
	);
	if ( true !== $connection->query( "INSERT INTO `{$prefix}bsc_chat_orders` (id,thread_id,cart_id,cart_version,order_id,verified_payment_key,requires_review,updated_at) VALUES ('" . wp_generate_uuid4() . "','{$thread->id}','" . wp_generate_uuid4() . "',1,{$order_id},UNHEX(SHA2('qa12{$order_id}',256)),0,UTC_TIMESTAMP(6))" ) ) {
		throw new RuntimeException( 'pedido sintético: ' . $connection->error );
	}

	// ---------------------------------------------------------- VT11: el canje se compone en la revisión del pedido
	$result['points'] = qa12_private( 'points_redemption', $thread->id ) instanceof ChatRedemption;

	// ---------------------------------------------------------- VT15: el cron periódico real llega a DeliveryWatch
	$mark = count( $db->log );
	do_action( 'bsc_chat_watchdog' );
	do_action( 'bsc_chat_watchdog' );
	$result['watch_reads'] = count( array_filter( array_slice( $db->log, $mark ), static fn( string $sql ): bool => str_contains( $sql, 'order.delivery.late' ) ) );
	$notes = array_filter( $chat->messages( $thread->id, 1, 0 ), static fn( Message $m ): bool => Delivery::Internal === $m->delivery && str_starts_with( $m->body, 'Retraso de entrega' ) );
	$result['late_note']   = 1 === count( $notes );
	$result['late_row']    = 1 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_events` WHERE kind='order.delivery.late'" );
	qa12_check( 0 === $GLOBALS['mail'], 'el aviso al equipo no envía correo real' );
	if ( 'on' === $scenario ) {
		qa12_check( $result['late_note'], 'la nota interna de retraso aparece una vez tras dos barridos' );
		qa12_check( $result['late_row'], 'una sola fila de alerta por pedido y guía' );
		qa12_check( ! str_contains( implode( ' ', array_map( static fn( Message $m ): string => $m->body, $notes ) ), '700012345678' ), 'la nota no lleva la guía' );
	}

	// ---------------------------------------------------------- SEG01: el registro compartido cancela la agenda del chat
	$store = qa12_private( 'followup_store' );
	$scope = array(
		'account' => 1,
		'team'    => 1,
		'channel' => 'whatsapp',
	);
	$job   = ( new ScheduleFollowup( $store, qa12_private( 'clock' ), new ContactPolicy( 1 ), true ) )->handle(
		$scope,
		array(
			'id'        => wp_generate_uuid4(),
			'thread_id' => $thread->id,
			'purpose'   => 'cart',
			'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', time() + 86400 ),
		),
		'qa12-' . bin2hex( random_bytes( 6 ) )
	);
	$other = hash( 'sha256', 'otra-persona' );
	do_action( 'bsc_recovery_followups_cancelled', array( $other ), 'paid', 1 );
	qa12_check( 'scheduled' === $store->find( $scope, $job['id'] )['status'], 'el pago de otra persona no cancela el seguimiento' );
	$person = hash( 'sha256', 'qa12|qa12-clienta@example.invalid|501' );
	do_action( 'bsc_recovery_followups_cancelled', array( $person ), 'paid', 1 );
	do_action( 'bsc_recovery_followups_cancelled', array( $person ), 'paid', 1 );
	$after               = $store->find( $scope, $job['id'] );
	$result['cancelled'] = 'cancelled' === $after['status'] && 'recovery_cancelled' === $after['reason'];
	if ( 'on' === $scenario ) {
		qa12_check( $result['cancelled'], 'el pago de la clienta cancela su seguimiento de recuperación, también repetido' );
	}

	// ---------------------------------------------------------- SEG01: la baja del chat se anuncia al tema
	qa12_private( 'withdraw', $chat->get( $thread->id, 1 ), 'bsc-simulacion-wa', 'whatsapp', 'marketing' );
	qa12_check( array() === $GLOBALS['withdrawn'], 'la baja no se anuncia dentro de la petición' );
	do_action( 'shutdown' );
	do_action( 'shutdown' );
	$result['withdrawn'] = array( array( array( 'user_id' => 501, 'email' => 'qa12-clienta@example.invalid' ), 'whatsapp' ) ) === $GLOBALS['withdrawn'];
	if ( 'on' === $scenario ) {
		qa12_check( $result['withdrawn'], 'al terminar, `bsc_contact_withdrawn` sale una vez con la cuenta verificada del hilo' );
	}
	$result['failure'] = Module::failure();
	if ( 'off' === $scenario ) {
		qa12_check( ! $result['points'] && ! $result['late_note'] && ! $result['cancelled'] && ! $result['withdrawn'], 'apagadas, ninguna capacidad nueva actúa' );
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'QA12 ' . $scenario . ' FALLÓ: ' . $error->getMessage() . ' @' . basename( $error->getFile() ) . ':' . $error->getLine() . "\n" );
	$code = 1;
} finally {
	// Sin residuos: solo se borran las tablas de este prefijo.
	if ( 1 === preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		$tables = $connection->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $tables instanceof mysqli_result ? $tables->fetch_all( MYSQLI_NUM ) : array() as $table ) {
			$connection->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
		$left = $connection->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		qa12_check( $left instanceof mysqli_result && 0 === (int) $left->fetch_row()[0], 'no quedan tablas de la prueba' );
	}
}
echo json_encode( $result ), "\n";
exit( $code > 0 || $fails > 0 ? 1 : 0 );

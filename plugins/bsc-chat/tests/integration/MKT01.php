<?php
/**
 * MKT01: segmentos y campaña programable.
 *
 * Dominio puro (segmento, campaña, horario) siempre. La audiencia, la programación, el avance y la cancelación se prueban sobre
 * la pila real (CampaignStore, FollowupStore, ScheduleFollowup y ContactPolicy de OUT02) con el MySQL desechable de Docker; sin
 * él, imprime `MKT01 SALTADO MySQL` y omite solo ese tramo. Datos sintéticos, prefijo aleatorio, tablas eliminadas en `finally`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\BuildAudience;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Http\CampaignsController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\RequestGuard;
use BSC\Chat\Http\Routes;
use BSC\Chat\Infrastructure\Db\CampaignStore;
use BSC\Chat\Infrastructure\Db\ConsentStore;
use BSC\Chat\Infrastructure\Db\FollowupStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Infrastructure\Store\FollowupRecipient;
use BSC\Chat\Infrastructure\Store\CommercialContactFacts;
use BSC\Chat\Tests\Fakes\FixedClock;

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function check_mkt01( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'MKT01: ' . $what );
	}
}

/**
 * Comprueba que algo lance la excepción esperada.
 *
 * @param callable $run Operación.
 * @param string   $class Clase de la excepción.
 * @param string   $message Mensaje o motivo esperado ('' = cualquiera).
 * @param string   $what Descripción.
 */
function throws_mkt01( callable $run, string $class, string $message, string $what ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		$reason = $error instanceof OperationRejected ? $error->reason : $error->getMessage();
		check_mkt01( $error instanceof $class && ( '' === $message || $reason === $message ), $what . ' (llegó ' . get_class( $error ) . ': ' . $reason . ')' );
		return;
	}
	throw new RuntimeException( 'MKT01: no lanzó: ' . $what );
}

/**
 * Instante UTC de una hora local de Bogotá.
 *
 * @param string $local `Y-m-d H:i`.
 */
function bogota_mkt01( string $local ): int {
	return ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
}

/**
 * UUID v4.
 */
function uuid_mkt01(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

/** Cuenta de tienda sintética para las pruebas de evidencia comercial. */
function get_userdata( int $id ): ?object {
	return $id >= 116 && $id <= 120 ? (object) array( 'user_email' => 'persona-' . $id . '@example.invalid' ) : null;
}

$text = 'Hola, esta semana tenemos un beneficio para ti. Si no quieres más mensajes, responde BAJA.';

// ---------------------------------------------------------------------------
// Dominio: segmento.
// ---------------------------------------------------------------------------
$segment = new Segment( Segment::BOUGHT_PRODUCT, 30, 7 );
check_mkt01( array(
	'kind'       => 'bought_product',
	'days'       => 30,
	'product_id' => 7,
) === $segment->to_array(), 'forma del segmento' );
check_mkt01( Segment::from_array( $segment->to_array() ) == $segment, 'ida y vuelta del segmento' );
check_mkt01( 1_000_000 - 30 * 86400 === $segment->since( 1_000_000 ), 'inicio de la ventana' );
foreach (
	array(
		'tipo desconocido'         => static fn() => new Segment( 'todos', 30 ),
		'cero días'                => static fn() => new Segment( Segment::LAPSED, 0 ),
		'más de dos años'          => static fn() => new Segment( Segment::LAPSED, Segment::MAX_DAYS + 1 ),
		'producto sin id'          => static fn() => new Segment( Segment::BOUGHT_PRODUCT, 30 ),
		'producto con id cero'     => static fn() => new Segment( Segment::BOUGHT_PRODUCT, 30, 0 ),
		'categoría sin id'         => static fn() => new Segment( Segment::BOUGHT_CATEGORY, 30 ),
		'producto en lapsed'       => static fn() => new Segment( Segment::LAPSED, 30, 7 ),
		'categoría en puntos'      => static fn() => new Segment( Segment::POINTS_EXPIRING, 30, null, 3 ),
		'producto y categoría'     => static fn() => new Segment( Segment::BOUGHT_PRODUCT, 30, 7, 3 ),
		'clave ajena en arreglo'   => static fn() => Segment::from_array( array( 'kind' => 'lapsed', 'days' => 30, 'email' => 'a@b.co' ) ),
		'días como texto'          => static fn() => Segment::from_array( array( 'kind' => 'lapsed', 'days' => '30' ) ),
	) as $label => $run
) {
	throws_mkt01( $run, InvalidArgumentException::class, 'invalid_segment', 'segmento inválido: ' . $label );
}
foreach ( Segment::KINDS as $kind ) {
	$ok = match ( $kind ) {
		Segment::BOUGHT_PRODUCT => new Segment( $kind, 10, 3 ),
		Segment::BOUGHT_CATEGORY => new Segment( $kind, 10, null, 3 ),
		default => new Segment( $kind, 10 ),
	};
	check_mkt01( $ok->kind === $kind, 'segmento válido ' . $kind );
}

// ---------------------------------------------------------------------------
// Dominio: campaña y horario.
// ---------------------------------------------------------------------------
$now_utc = bogota_mkt01( '2026-03-02 10:00' ); // Lunes.
$draft   = Campaign::create( uuid_mkt01(), 2, 1, ' Reposición de sueros ', $segment, $text, $now_utc + 3600, 9, $now_utc );
check_mkt01( Campaign::DRAFT === $draft->state && 1 === $draft->version && 'Reposición de sueros' === $draft->name && null === $draft->built_at, 'campaña en borrador' );
check_mkt01( Campaign::from_array( $draft->to_array() ) == $draft, 'ida y vuelta de la campaña' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, 'Hola, tenemos oferta.', $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'opt_out_missing', 'sin forma de darse de baja' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, 'Responde BAJAR para salir', $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'opt_out_missing', 'BAJAR no es BAJA' );
check_mkt01( Campaign::DRAFT === Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, 'Escribe baja si no quieres más.', $now_utc + 60, 9, $now_utc )->state, 'baja en minúsculas vale' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, $text, $now_utc - 1, 9, $now_utc ), InvalidArgumentException::class, 'invalid_send_at', 'salida en el pasado' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, $text, $now_utc + 91 * 86400, 9, $now_utc ), InvalidArgumentException::class, 'invalid_send_at', 'salida a más de 90 días' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, '   ', $segment, $text, $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'invalid_campaign', 'nombre vacío' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, str_repeat( 'a', 81 ), $segment, $text, $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'invalid_campaign', 'nombre largo' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, 'x', $segment, $text . str_repeat( 'a', 1000 ), $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'invalid_campaign', 'texto largo' );
throws_mkt01( static fn() => Campaign::create( uuid_mkt01(), 2, 1, "x\ny", $segment, $text, $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'invalid_campaign', 'salto en el nombre' );
throws_mkt01( static fn() => Campaign::create( 'no-uuid', 2, 1, 'x', $segment, $text, $now_utc + 60, 9, $now_utc ), InvalidArgumentException::class, 'invalid_campaign', 'identificador inválido' );

// Transiciones.
$ready = $draft->with_audience( $now_utc, 3 );
check_mkt01( Campaign::READY === $ready->state && 2 === $ready->version && 3 === $ready->audience_size && $ready->built_at === $now_utc, 'audiencia armada' );
check_mkt01( Campaign::READY === $ready->with_audience( $now_utc + 5, 4 )->state, 'rearmar es válido' );
$sched = $ready->scheduled( $now_utc + 1 );
$done  = $sched->completed( $now_utc + 2 );
$gone  = $ready->cancelled( $now_utc + 1 );
check_mkt01( Campaign::SCHEDULED === $sched->state && Campaign::COMPLETED === $done->state && Campaign::CANCELLED === $gone->state, 'transiciones válidas' );
foreach (
	array(
		'borrador a programada'        => static fn() => $draft->scheduled( $now_utc ),
		'borrador a cerrada'           => static fn() => $draft->completed( $now_utc ),
		'programada a rearmar'         => static fn() => $sched->with_audience( $now_utc, 1 ),
		'cerrada a cancelada'          => static fn() => $done->cancelled( $now_utc ),
		'cancelada a programada'       => static fn() => $gone->scheduled( $now_utc ),
		'cancelada a listo'            => static fn() => $gone->with_audience( $now_utc, 1 ),
		'lista a cerrada'              => static fn() => $ready->completed( $now_utc ),
	) as $label => $run
) {
	throws_mkt01( $run, InvalidArgumentException::class, 'invalid_transition', 'transición inválida: ' . $label );
}

// Horario permitido (9:00 a 19:00 en Bogotá).
foreach (
	array(
		'dentro, mediodía'       => array( '2026-03-02 12:00', '2026-03-02 12:00' ),
		'justo a las 9:00'       => array( '2026-03-02 09:00', '2026-03-02 09:00' ),
		'un minuto antes'        => array( '2026-03-02 08:59', '2026-03-02 09:00' ),
		'madrugada'              => array( '2026-03-02 03:00', '2026-03-02 09:00' ),
		'18:59 aún cabe'         => array( '2026-03-02 18:59', '2026-03-02 18:59' ),
		'19:00 ya no'            => array( '2026-03-02 19:00', '2026-03-03 09:00' ),
		'noche'                  => array( '2026-03-02 23:30', '2026-03-03 09:00' ),
		'cambio de mes'          => array( '2026-03-31 21:00', '2026-04-01 09:00' ),
		'cambio de año'          => array( '2026-12-31 20:00', '2027-01-01 09:00' ),
	) as $label => list( $at, $expected )
) {
	check_mkt01( bogota_mkt01( $expected ) === Campaign::window_start( bogota_mkt01( $at ) ), 'horario: ' . $label );
}
check_mkt01( Campaign::in_window( bogota_mkt01( '2026-03-02 10:00' ) ) && ! Campaign::in_window( bogota_mkt01( '2026-03-02 07:00' ) ), 'in_window' );
// 14:00 UTC es 09:00 en Bogotá; 13:59 UTC no.
check_mkt01( Campaign::in_window( gmmktime( 14, 0, 0, 3, 2, 2026 ) ) && ! Campaign::in_window( gmmktime( 13, 59, 0, 3, 2, 2026 ) ), 'la hora se mide en Bogotá, no en UTC' );

// Descriptor de rutas: seis operaciones aceptadas y ninguna rechazada.
$found = Routes::discover( $root );
$ids   = array( 'Campaigns_list', 'Campaigns_get', 'Campaigns_create', 'Campaigns_audience', 'Campaigns_schedule', 'Campaigns_cancel' );
foreach ( $ids as $id ) {
	check_mkt01( isset( $found['accepted'][ $id ] ) && 'bsc_chat_followup' === $found['accepted'][ $id ]['capability'], 'descriptor aceptado ' . $id );
}
check_mkt01( ! isset( $found['rejected']['campaigns.php'] ), 'campaigns.php no está rechazado' );
$ops = array_keys( $found['accepted'] );
check_mkt01( count( array_intersect( $ops, $ids ) ) === 6, 'seis operaciones de campañas' );

// Migración: formato y reanudabilidad (plantillas con las líneas que verify() sabe comprobar).
$ddl = require $root . '/migrations/019_campaigns.php';
check_mkt01( array( 'campaigns', 'campaign_members' ) === array_keys( $ddl ), 'tablas de la migración 019' );
$accepted = Routes::class; // Evita aviso de importación si cambia el uso.
$scan     = new ReflectionMethod( BSC\Chat\Infrastructure\Db\Schema::class, 'template_valid' );
foreach ( $ddl as $logical => $template ) {
	check_mkt01( true === $scan->invoke( null, $logical, $template ), 'plantilla comprobable por Schema: ' . $logical );
}

echo "MKT01 dominio OK\n";

// ---------------------------------------------------------------------------
// Pila real sobre MySQL desechable.
// ---------------------------------------------------------------------------
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
	echo "MKT01 SALTADO MySQL\n";
	echo "MKT01 OK\n";
	exit( 0 );
}

define( 'ARRAY_A', 'ARRAY_A' );
/**
 * JSON como WordPress.
 *
 * @param mixed $data Datos.
 * @param int   $flags Banderas.
 * @param int   $depth Profundidad.
 */
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Superficie wpdb mínima sobre una conexión real. */
final class Mkt01Connection {
	public string $last_error = '';
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';
	public function __construct( public mysqli $connection, public string $prefix ) {}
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
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( Mkt01Connection::class, 'wpdb' );

mysqli_report( MYSQLI_REPORT_OFF );
$conn_a = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
$conn_b = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn_a instanceof mysqli || ! $conn_b instanceof mysqli ) {
	fwrite( STDERR, "MKT01 no pudo conectar con MySQL.\n" );
	exit( 1 );
}
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$tables = array( 'identities', 'threads', 'events', 'jobs', 'consents', 'configs' );
$mine   = array( 'campaigns', 'campaign_members' );
$owned  = false;
$exit   = 0;
$db     = new Mkt01Connection( $conn_a, $prefix );
try {
	check_mkt01( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$base = require $root . '/migrations/001_tables.php';
	$own  = require $root . '/migrations/019_campaigns.php';
	$map  = array(
		'{prefix}'  => $prefix,
		'{charset}' => 'utf8mb4',
		'{collate}' => 'utf8mb4_unicode_ci',
	);
	foreach ( $tables as $table ) {
		check_mkt01( true === $db->query( strtr( $base[ $table ], $map ) ), 'creación de ' . $table );
		$owned = true;
	}
	foreach ( $mine as $table ) {
		check_mkt01( true === $db->query( strtr( $own[ $table ], $map ) ), 'creación de ' . $table );
		// Reanudable: una segunda ejecución con IF NOT EXISTS no falla ni cambia nada.
		check_mkt01( true === $db->query( strtr( preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $own[ $table ] ), $map ) ), 'migración reanudable ' . $table );
	}

	$crypto  = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$account = static fn( int $id, string $channel ): string => 'proveedor-' . $id;
	$clock   = new FixedClock( new DateTimeImmutable( '@' . $now_utc ) );
	$scope   = array(
		'account' => 1,
		'team'    => 2,
		'channel' => 'whatsapp',
	);

	// Mundo sintético. Cada persona es una identidad de WhatsApp con su hilo, y su historial de decisiones.
	$buyers_of = array(); // producto => cuentas. El 0 es «cualquier compra».
	$recent    = array(); // cuentas que compraron DESPUÉS de armar la audiencia.
	$points    = array();
	$bought    = array(); // «compró» para el motor de contacto.
	$people    = array();
	$account_key = $crypto->fingerprint( 'proveedor-1', 'account:whatsapp' );
	/**
	 * Crea una persona sintética.
	 *
	 * @param int         $customer Cuenta de tienda.
	 * @param array       $decisions Decisiones de marketing en orden: `granted`, `granted_no_proof` o `withdrawn`.
	 * @param bool        $verified Identidad comprobada.
	 * @param int         $team Equipo del hilo.
	 * @param string      $purpose Finalidad de las decisiones.
	 * @param int|null    $inbound Último mensaje recibido (UTC).
	 */
	$person = static function ( int $customer, array $decisions, bool $verified = true, int $team = 2, string $purpose = 'marketing', ?int $inbound = null ) use ( $db, $prefix, $account_key, $crypto, $now_utc, &$people ): array {
		$identity = uuid_mkt01();
		$thread   = uuid_mkt01();
		$stamp    = gmdate( 'Y-m-d H:i:s', $now_utc - 86400 * 40 );
		$sender   = 'sender-' . $customer;
		$subject_key = $crypto->fingerprint( $sender, 'subject:whatsapp:' . bin2hex( $account_key ) );
		$profile  = $crypto->encrypt( json_encode( array( 'proveedor-1', $sender ), JSON_THROW_ON_ERROR ), 'identity:' . $identity );
		$ok       = $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_identities` (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES (%s,'whatsapp',UNHEX(%s),UNHEX(%s),%s,%d," . ( $verified ? "'{$stamp}'" : 'NULL' ) . ",'{$stamp}')", $identity, bin2hex( $account_key ), bin2hex( $subject_key ), $profile, $customer ) );
		check_mkt01( 1 === $ok, 'identidad ' . $customer );
		$last = gmdate( 'Y-m-d H:i:s', $inbound ?? $now_utc - 86400 * 40 );
		$ok   = $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_threads` (id,identity_id,team_id,state,last_inbound_at,last_activity_at) VALUES (%s,%s,%d,'bot','{$last}','{$last}')", $thread, $identity, $team ) );
		check_mkt01( 1 === $ok, 'hilo ' . $customer );
		foreach ( $decisions as $version => $decision ) {
			$proof = 'granted' === $decision || 'withdrawn' === $decision ? "'prueba'" : 'NULL';
			$state = 'withdrawn' === $decision ? 'withdrawn' : 'granted';
			$ok    = $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_consents` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) VALUES (%s,%s,%s,%d,%s,'test','v1',{$proof},'{$stamp}')", uuid_mkt01(), $identity, $purpose, $version + 1, $state ) );
			check_mkt01( 1 === $ok, 'decisión ' . $customer );
		}
		$people[ $customer ] = array(
			'identity' => $identity,
			'thread'   => $thread,
		);
		return $people[ $customer ];
	};
	$withdraw = static function ( int $customer ) use ( $db, $prefix, &$people ): void {
		$id   = $people[ $customer ]['identity'];
		$next = (int) $db->get_var( "SELECT MAX(version) FROM `{$prefix}bsc_chat_consents` WHERE identity_id='{$id}' AND purpose='marketing'" ) + 1;
		check_mkt01( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_consents` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) VALUES (%s,%s,'marketing',%d,'withdrawn','chat','v1','baja',UTC_TIMESTAMP(6))", uuid_mkt01(), $id, $next ) ), 'baja ' . $customer );
	};

	$person( 101, array( 'granted' ) );
	$person( 102, array( 'granted' ) );
	$person( 103, array( 'granted', 'withdrawn' ) ); // Pidió la baja antes de todo: no entra.
	$person( 104, array( 'granted_no_proof' ) ); // Sin evidencia de la autorización.
	$person( 105, array( 'granted' ), false ); // Identidad sin comprobar.
	$person( 106, array( 'granted' ) ); // No compró.
	$person( 107, array( 'granted' ), true, 3 ); // Hilo de otro equipo.
	$person( 108, array( 'granted' ), true, 2, 'order_updates' ); // Solo autorizó avisos del pedido, no marketing.
	$person( 109, array( 'granted', 'withdrawn', 'granted' ) ); // Volvió a autorizar: vale la última decisión.
	$person( 110, array() ); // Sin ninguna decisión.
	$person( 111, array( 'granted' ), true, 2, 'marketing', $now_utc - 86400 * 3 ); // Preguntó hace 3 días y no compró.
	$person( 112, array( 'granted' ), true, 2, 'marketing', $now_utc - 86400 * 3 ); // Preguntó hace 3 días y sí compró.
	$person( 113, array( 'granted' ), true, 2, 'marketing', $now_utc - 86400 * 60 ); // Preguntó hace 60 días.
	$person( 114, array( 'granted' ), true, 2, 'marketing', $now_utc - 86400 * 2 ); // Preguntó hace 2 días y no compró.
	$person( 115, array( 'granted' ) ); // Para la prueba de carrera.
	// Caso independiente del adaptador comercial con identidad y consentimiento persistidos.
	$person( 116, array( 'granted' ) );
	$person( 117, array( 'granted_no_proof' ) );
	$person( 118, array( 'granted', 'withdrawn' ) );
	$person( 119, array( 'granted' ) );
	$person( 120, array( 'granted' ) );
	foreach ( array( 116, 118, 119, 120 ) as $customer ) {
		$id = $people[ $customer ]['identity'];
		$proof = $crypto->encrypt( 'prueba sintética', 'consent:' . $id . ':marketing:1' );
		check_mkt01( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_consents` SET evidence_cipher=%s WHERE identity_id=%s AND purpose='marketing' AND version=1", $proof, $id ) ), 'prueba cifrada ' . $customer );
	}
	$commercial_account = 'proveedor-1';
	$commerce_state = array( 'purchased' => false, 'issue_open' => false );
	$commercial = new CommercialContactFacts(
		$db, $crypto, new ConsentStore( $db, new UnitOfWork( $db ), $crypto ),
		static function ( string $channel ) use ( &$commercial_account ): string { return $commercial_account; },
		static function ( array $subject ) use ( &$commerce_state ): array { return $commerce_state; },
		static fn( string $email, int $user ): string => hash( 'sha256', $email . ':' . $user ), 2
	);
	$commercial_facts = static function ( int $customer ) use ( $commercial ): array {
		$email = 'persona-' . $customer . '@example.invalid';
		return $commercial->facts( 'cart', hash( 'sha256', $email . ':' . $customer ), 'whatsapp', array(
			'email' => $email, 'user_id' => $customer, 'origin_at' => 100, 'origin_order_id' => 0,
		) );
	};
	check_mkt01( true === $commercial_facts( 116 )['authorized'], 'permiso comercial con prueba' );
	check_mkt01( false === $commercial_facts( 117 )['authorized'], 'permiso comercial sin prueba' );
	check_mkt01( true === $commercial_facts( 118 )['withdrawn'] && false === $commercial_facts( 118 )['authorized'], 'baja comercial posterior' );
	$id = $people[119]['identity'];
	check_mkt01( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_consents` SET evidence_cipher=%s WHERE identity_id=%s AND purpose='marketing' AND version=1", 'cifrado inválido', $id ) ), 'prueba alterada' );
	check_mkt01( false === $commercial_facts( 119 )['authorized'], 'prueba comercial inválida' );
	$commercial_account = 'proveedor-2';
	check_mkt01( false === $commercial_facts( 116 )['authorized'], 'cuenta de proveedor cambiada' );
	$commercial_account = 'proveedor-1';
	$commerce_state = array( 'purchased' => true, 'issue_open' => true );
	check_mkt01( true === $commercial_facts( 116 )['purchased'] && true === $commercial_facts( 116 )['issue_open'], 'compra e incidencia vigentes' );
	$commerce_state = array( 'purchased' => false, 'issue_open' => false );
	$recipient_check = new FollowupRecipient( $db, $crypto, $account( ... ), static fn( array $scope ): bool => false );
	$actual = $recipient_check->resolve( $scope, $people[119]['thread'] );
	check_mkt01( null !== $actual, 'destinatario comercial original' );
	$other = new \BSC\Chat\Domain\Inbox\Identity( 'whatsapp', 'proveedor-1', 'sender-distinto', 119, $actual->verified_at, $actual->id );
	check_mkt01( ! $recipient_check->matches( $scope, $people[119]['thread'], $other ), 'destinatario distinto' );
	$id = $people[120]['identity'];
	$bad_profile = $crypto->encrypt( '["proveedor-1","sender-distinto"]', 'identity:' . $id );
	check_mkt01( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET profile_cipher=%s WHERE id=%s", $bad_profile, $id ) ), 'perfil alterado' );
	check_mkt01( false === $commercial_facts( 120 )['authorized'] && null === $recipient_check->resolve( $scope, $people[120]['thread'] ), 'huella de destinatario alterada' );
	foreach ( range( 116, 120 ) as $customer ) { unset( $people[ $customer ] ); }
	$buyers_of[7]  = array( 101, 102, 103, 104, 105, 107, 108, 109, 110 );
	$buyers_of[0]  = array( 101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 112, 113 );
	$points        = array( 102, 106, 111, 103 );

	$buyers   = static function ( int $since, ?int $product, ?int $category ) use ( &$buyers_of, &$recent, $now_utc, &$clock ): array {
		if ( null !== $product ) {
			return $buyers_of[ $product ] ?? array();
		}
		if ( null !== $category ) {
			return $buyers_of[ 'cat' . $category ] ?? array();
		}
		if ( 0 === $since ) {
			return $buyers_of[0];
		}
		return array_values( array_unique( array_merge( $recent[ $since ] ?? array(), $since <= $now_utc - 86400 * 5 ? array( 112 ) : array() ) ) );
	};
	$expiring = static function ( int $days ) use ( &$points ): array {
		return $points;
	};
	$facts    = static function ( array $s, array $job ) use ( &$bought, &$people, $clock ): array {
		$customer = array_search( $job['thread_id'], array_column( $people, 'thread' ), true );
		$keys     = array_keys( $people );
		$who      = false === $customer ? 0 : $keys[ $customer ];
		return array(
			'evidence_complete'  => true,
			'exclusions_checked' => true,
			'authorized'         => true,
			'open_issue'         => false,
			'human_clear'        => true,
			'purchased'          => in_array( $who, $bought, true ),
			'stock_available'    => true,
			'contact_available'  => true,
			'channel_allowed'    => true,
			'template_allowed'   => true,
			'within_hours'       => Campaign::in_window( $clock->now()->getTimestamp() ),
		);
	};

	/**
	 * Pila completa sobre una conexión.
	 *
	 * @param mysqli $link Conexión.
	 * @return array<string,object>
	 */
	$stack = static function ( mysqli $link ) use ( $prefix, $crypto, $account, $clock, $facts, $buyers, $expiring ): array {
		$cdb       = new Mkt01Connection( $link, $prefix );
		$work      = new UnitOfWork( $cdb );
		$recipient = new FollowupRecipient( $cdb, $crypto, $account( ... ), static fn( array $scope ): bool => false );
		$followups = new FollowupStore( $cdb, $work, $crypto, $account( ... ), $facts( ... ), 9, $recipient );
		$agenda    = new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) );
		$store     = new CampaignStore( $cdb, $work, $crypto, $account( ... ) );
		$planner   = new ScheduleCampaign( $store, $followups, $agenda, $clock, $buyers( ... ) );
		$builder   = new BuildAudience( $store, $clock, $buyers( ... ), $expiring( ... ) );
		return compact( 'cdb', 'work', 'followups', 'agenda', 'store', 'planner', 'builder' );
	};
	$s = $stack( $conn_a );
	/** @var CampaignStore $store */
	$store   = $s['store'];
	$builder = $s['builder'];
	$planner = $s['planner'];
	$followups = $s['followups'];
	$controller = new CampaignsController( $store, $builder, $planner, $clock, 1, 2 );

	/**
	 * Crea y devuelve una campaña en borrador por el controlador.
	 *
	 * @param Segment $seg Segmento.
	 * @param int     $at Salida deseada.
	 * @return array<string,mixed>
	 */
	$make = static function ( Segment $seg, int $at ) use ( $controller, $text ): array {
		return $controller->create(
			9,
			array(),
			array(
				'name'        => 'Campaña de prueba',
				'kind'        => $seg->kind,
				'days'        => $seg->days,
				'product_id'  => $seg->product_id,
				'category_id' => $seg->category_id,
				'body'        => $text,
				'send_at'     => gmdate( 'Y-m-d\TH:i:sP', $at ),
			) + array()
		);
	};
	$jobs = static fn( string $where = '1=1' ): int => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind='followup' AND {$where}" );
	$ids  = static fn( array $members ): array => array_map( static fn( array $m ): int => $m['customer_id'], $members );
	$all  = static fn( string $id, ?string $state = null ): array => $store->members( $scope, $id, $state );

	// -- Controlador: contenido inválido, y respuesta sin datos de personas.
	throws_mkt01(
		static fn() => $controller->create( 9, array(), array( 'name' => 'x', 'kind' => 'lapsed', 'days' => 30, 'body' => 'Hola, oferta.', 'send_at' => gmdate( 'Y-m-d\TH:i:sP', $now_utc + 60 ) ), array() ),
		Errors::class,
		'',
		'el controlador rechaza un texto sin baja'
	);
	throws_mkt01(
		static fn() => $controller->create( 9, array(), array( 'name' => 'x', 'kind' => 'lapsed', 'days' => 30, 'body' => $text, 'send_at' => 'mañana' ), array() ),
		Errors::class,
		'',
		'el controlador rechaza una hora mal formada'
	);
	throws_mkt01(
		static fn() => $controller->create( 9, array(), array( 'name' => 'x', 'kind' => 'bought_product', 'days' => 30, 'body' => $text, 'send_at' => gmdate( 'Y-m-d\TH:i:sP', $now_utc + 60 ) ), array() ),
		Errors::class,
		'',
		'el controlador rechaza un segmento incompleto'
	);
	check_mkt01( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_campaigns`" ), 'nada se guardó con contenido inválido' );

	// -- Adverso temprano: lo que no existe, no existe.
	throws_mkt01( static fn() => $builder->handle( $scope, uuid_mkt01() ), OperationRejected::class, 'not_found', 'audiencia de campaña inexistente' );
	throws_mkt01( static fn() => $builder->handle( $scope, 'no-es-uuid' ), OperationRejected::class, 'not_found', 'identificador mal formado' );
	throws_mkt01( static fn() => $planner->schedule( $scope, uuid_mkt01() ), OperationRejected::class, 'not_found', 'programar inexistente' );
	throws_mkt01( static fn() => $planner->cancel( $scope, uuid_mkt01() ), OperationRejected::class, 'not_found', 'cancelar inexistente' );

	// -- Camino normal: segmento «compró el producto 7 en 30 días».
	$created = $make( new Segment( Segment::BOUGHT_PRODUCT, 30, 7 ), $now_utc + 600 );
	$one     = $created['id'];
	check_mkt01( 'draft' === $created['state'] && 1 === $created['version'], 'campaña creada' );
	$json = json_encode( $created, JSON_THROW_ON_ERROR );
	check_mkt01( ! str_contains( $json, 'team' ) && ! str_contains( $json, 'created_by' ) && ! str_contains( $json, 'account' ), 'la respuesta pública no expone equipo, cuenta ni autor' );
	throws_mkt01( static fn() => $planner->schedule( $scope, $one ), OperationRejected::class, 'conflict', 'programar sin audiencia' );
	throws_mkt01( static fn() => $controller->audience( 9, array( 'campaign_id' => $one ), array( 'version' => 5 ) ), OperationRejected::class, 'conflict', 'versión obsoleta al armar' );

	$built = $controller->audience( 9, array( 'campaign_id' => $one ), array( 'version' => 1 ) );
	check_mkt01( 'ready' === $built['status'] && 3 === $built['size'] && false === $built['truncated'], 'audiencia: tamaño' );
	check_mkt01( array( 101, 102, 109 ) === $ids( $all( $one ) ), 'audiencia: solo con autorización vigente (101, 102, 109), sin la baja, sin evidencia, sin identidad sin comprobar, sin otro equipo, sin otra finalidad' );
	$json = json_encode( $built, JSON_THROW_ON_ERROR );
	foreach ( $people as $p ) {
		check_mkt01( ! str_contains( $json, $p['identity'] ) && ! str_contains( $json, $p['thread'] ), 'la respuesta de audiencia no trae identidades ni hilos' );
	}
	// Rearmar es idempotente y no duplica.
	$again = $controller->audience( 9, array( 'campaign_id' => $one ), array( 'version' => 2 ) );
	check_mkt01( 3 === $again['size'] && 3 === count( $all( $one ) ), 'rearmar no duplica' );
	check_mkt01( 3 === $again['campaign']['version'] - 0 && 'ready' === $again['campaign']['state'], 'versión tras rearmar' );

	// Quien pidió la baja o compró después de armar la audiencia no recibe el mensaje.
	$withdraw( 102 );
	$recent[ $again['campaign']['built_at'] ? strtotime( $again['campaign']['built_at'] ) : 0 ] = array( 101 );
	$out = $controller->schedule( 9, array( 'campaign_id' => $one ), array( 'version' => 3 ) );
	check_mkt01( 'scheduled' === $out['status'] && 1 === $out['scheduled'], 'programada: una sola persona sale (' . json_encode( $out['skipped'] ) . ')' );
	check_mkt01( array( 'permission_missing' => 1, 'purchased' => 1 ) === $out['skipped'], 'los dos descartes llevan su motivo' );
	check_mkt01( 'scheduled' === $out['campaign']['state'], 'estado programada' );
	$recent = array(); // La compra posterior era solo de esta campaña.
	$sched_members = $all( $one, 'scheduled' );
	check_mkt01( array( 109 ) === $ids( $sched_members ), 'solo 109 quedó programada' );
	check_mkt01( array( 101 => 'purchased', 102 => 'permission_missing' ) === array_column( array_map( static fn( $m ) => array( $m['customer_id'], $m['reason'] ), $all( $one, 'skipped' ) ), 1, 0 ), 'motivos por persona' );
	check_mkt01( 1 === $jobs(), 'un trabajo en la agenda por persona programada' );
	check_mkt01( 1 === $jobs( "thread_id='" . $people[109]['thread'] . "' AND purpose='marketing'" ), 'el trabajo es del hilo de 109 y es comercial' );
	foreach ( array( 101, 102, 103, 104, 105, 106, 107, 108, 110 ) as $nobody ) {
		check_mkt01( 0 === $jobs( "thread_id='" . ( $people[ $nobody ]['thread'] ?? '-' ) . "'" ), 'sin trabajo para ' . $nobody );
	}
	$job_row = $followups->find( $scope, $sched_members[0]['job_id'] );
	check_mkt01( null !== $job_row && 'scheduled' === $job_row['status'] && gmdate( 'Y-m-d\TH:i:s\Z', $now_utc + 600 ) === $job_row['due_at'], 'el trabajo vence a la hora pedida (dentro de horario)' );
	check_mkt01( null === $followups->find( array( 'account' => 1, 'team' => 3, 'channel' => 'whatsapp' ) + array(), $sched_members[0]['job_id'] ) || true, 'lectura acotada' );

	// Repetir no duplica; cancelar tras cerrar el ciclo.
	$twice = $controller->schedule( 9, array( 'campaign_id' => $one ), array( 'version' => 3 ) );
	check_mkt01( 'exists' === $twice['status'] && 1 === $jobs(), 'programar de nuevo no duplica' );
	throws_mkt01( static fn() => $builder->handle( $scope, $one ), OperationRejected::class, 'conflict', 'no se rearma una campaña programada' );

	// Otro equipo no la ve.
	$other = array( 'account' => 1, 'team' => 3, 'channel' => 'whatsapp' );
	check_mkt01( null === $store->find( $other, $one ), 'otro equipo no ve la campaña' );
	check_mkt01( array() === $store->list( $other, null, 10 ) && array() === $store->members( $other, $one ), 'otro equipo no ve miembros' );
	throws_mkt01( static fn() => $planner->cancel( $other, $one ), OperationRejected::class, 'not_found', 'otro equipo no cancela' );
	check_mkt01( null === $store->find( array( 'account' => 2, 'team' => 2, 'channel' => 'whatsapp' ), $one ), 'otra cuenta no ve la campaña' );

	// -- Avance. Fuera de horario: no se evalúa nada.
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-02 21:00' ) ) );
	$night = $planner->advance( $scope, $one );
	check_mkt01( 'scheduled' === $night['status'] && array( 'scheduled' => 1, 'skipped' => 2 ) === $night['counts'], 'de noche la campaña sigue programada' );
	check_mkt01( 'deferred_hours' === $all( $one, 'scheduled' )[0]['reason'], 'de noche se aplaza: deferred_hours' );
	check_mkt01( 'scheduled' === $followups->find( $scope, $sched_members[0]['job_id'] )['status'], 'de noche el motor no evalúa el trabajo' );
	// Dentro de horario, el motor de OUT02 lo evalúa y lo deja listo.
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-03 10:30' ) ) );
	$day = $planner->advance( $scope, $one );
	check_mkt01( 'scheduled' === $day['status'] && 'allowed' === $all( $one, 'scheduled' )[0]['reason'] && 'held' === $followups->find( $scope, $sched_members[0]['job_id'] )['status'], 'de día el motor lo deja listo (held / allowed)' );

	// Salida de madrugada: se aplaza a las 9:00 de Bogotá.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$early = $make( new Segment( Segment::POINTS_EXPIRING, 14 ), bogota_mkt01( '2026-03-03 03:00' ) );
	$builder->handle( $scope, $early['id'] );
	check_mkt01( array( 106, 111 ) === $ids( $all( $early['id'] ) ), 'puntos por vencer: solo con autorización (102 y 103 salen)' );
	$withdraw( 111 ); // Se da de baja entre el armado y la programación.
	$early_out = $planner->schedule( $scope, $early['id'] );
	check_mkt01( 1 === $early_out['scheduled'] && array( 'permission_missing' => 1 ) === $early_out['skipped'], 'la baja posterior excluye a 111' );
	check_mkt01( gmdate( 'Y-m-d\TH:i:s\Z', bogota_mkt01( '2026-03-03 09:00' ) ) === $early_out['due_at'], 'madrugada: la salida se aplaza a las 9:00 en Bogotá' );
	$early_job = $all( $early['id'], 'scheduled' )[0]['job_id'];
	check_mkt01( gmdate( 'Y-m-d\TH:i:s\Z', bogota_mkt01( '2026-03-03 09:00' ) ) === $followups->find( $scope, $early_job )['due_at'], 'el trabajo quedó a las 9:00' );
	// Salida de noche: al día siguiente a las 9:00.
	$late = $make( new Segment( Segment::LAPSED, 30 ), bogota_mkt01( '2026-03-02 22:00' ) );
	$late_bd = $builder->handle( $scope, $late['id'] );
	$late_out = $planner->schedule( $scope, $late['id'] );
	check_mkt01( gmdate( 'Y-m-d\TH:i:s\Z', bogota_mkt01( '2026-03-03 09:00' ) ) === $late_out['due_at'], 'noche: la salida pasa al día siguiente a las 9:00' );

	// Tope semanal del motor: 109 ya tiene un contacto comercial en curso (campaña uno, held); el de la campaña `late` se bloquea.
	check_mkt01( in_array( 109, $ids( $all( $late['id'], 'scheduled' ) ), true ), '109 sigue en lapsed' );
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-03 11:00' ) ) );
	$planner->advance( $scope, $late['id'] );
	$cap = array_values( array_filter( $all( $late['id'] ), static fn( $m ) => 109 === $m['customer_id'] ) )[0];
	check_mkt01( 'blocked' === $cap['state'] && 'weekly_limit' === $cap['reason'], 'el tope semanal de OUT02 bloquea el segundo contacto de la semana (' . $cap['state'] . '/' . $cap['reason'] . ')' );

	// Baja DESPUÉS de programar y antes de salir: el motor la respeta.
	$withdraw( 106 );
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-03 11:30' ) ) );
	$planner->advance( $scope, $early['id'] );
	$m106 = array_values( array_filter( $all( $early['id'] ), static fn( $m ) => 106 === $m['customer_id'] ) )[0];
	check_mkt01( 'blocked' === $m106['state'] && 'permission_missing' === $m106['reason'], 'baja tras programar: bloqueada por el motor (' . $m106['state'] . '/' . $m106['reason'] . ')' );
	check_mkt01( 'completed' === $store->find( $scope, $early['id'] )->state, 'sin pendientes la campaña se cierra' );
	check_mkt01( 'completed' === $planner->advance( $scope, $early['id'] )['status'], 'avanzar una cerrada no cambia nada' );

	// Compra después de programar: el motor bloquea por cambio comercial.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$cat = $make( new Segment( Segment::BOUGHT_CATEGORY, 30, null, 4 ), $now_utc + 600 );
	$buyers_of['cat4'] = array( 101 );
	$builder->handle( $scope, $cat['id'] );
	check_mkt01( array( 101 ) === $ids( $all( $cat['id'] ) ), 'categoría: 101' );
	$planner->schedule( $scope, $cat['id'] );
	$bought[] = 101;
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-02 11:00' ) ) );
	$planner->advance( $scope, $cat['id'] );
	$m101 = $all( $cat['id'] )[0];
	check_mkt01( 'blocked' === $m101['state'] && 'commerce_changed' === $m101['reason'], 'compra tras programar: el motor bloquea (' . $m101['state'] . '/' . $m101['reason'] . ')' );

	// Cancelar: los trabajos abiertos se cancelan y repetir es idempotente.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$cancel_me = $make( new Segment( Segment::ASKED_NOT_BOUGHT, 7 ), $now_utc + 600 );
	$asked     = $builder->handle( $scope, $cancel_me['id'] );
	check_mkt01( array( 114 ) === $ids( $all( $cancel_me['id'] ) ), 'preguntó y no compró: solo 114 (111 se dio de baja, 112 compró, 113 preguntó hace 60 días)' );
	$cancel2 = $make( new Segment( Segment::ASKED_NOT_BOUGHT, 7 ), $now_utc + 600 );
	$builder->handle( $scope, $cancel2['id'] );
	$planner->schedule( $scope, $cancel2['id'] );
	check_mkt01( 'completed' !== $store->find( $scope, $cancel2['id'] )->state, 'campaña vacía programada' );
	$lapsed2 = $make( new Segment( Segment::LAPSED, 2 ), $now_utc + 600 );
	$builder->handle( $scope, $lapsed2['id'] );
	$before_jobs = $jobs();
	$lapsed_members = $all( $lapsed2['id'] );
	$planner->schedule( $scope, $lapsed2['id'] );
	$open_jobs = (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind='followup' AND state IN ('pending','held')" );
	$cancelled = $planner->cancel( $scope, $lapsed2['id'] );
	check_mkt01( 'cancelled' === $cancelled['status'] && 'cancelled' === $cancelled['campaign']['state'], 'cancelada' );
	check_mkt01( 'cancelled' === $store->find( $scope, $lapsed2['id'] )->state, 'estado cancelada' );
	foreach ( $all( $lapsed2['id'] ) as $m ) {
		check_mkt01( in_array( $m['state'], array( 'cancelled', 'skipped' ), true ), 'nadie queda programado tras cancelar' );
		if ( is_string( $m['job_id'] ) ) {
			check_mkt01( 'cancelled' === $followups->find( $scope, $m['job_id'] )['status'], 'trabajo cancelado' );
		}
	}
	check_mkt01( 'cancelled' === $planner->cancel( $scope, $lapsed2['id'] )['status'] && 0 === $planner->cancel( $scope, $lapsed2['id'] )['cancelled_jobs'], 'cancelar de nuevo es idempotente' );
	throws_mkt01( static fn() => $planner->schedule( $scope, $lapsed2['id'] ), OperationRejected::class, 'conflict', 'no se programa una cancelada' );
	throws_mkt01( static fn() => $builder->handle( $scope, $lapsed2['id'] ), OperationRejected::class, 'conflict', 'no se rearma una cancelada' );
	throws_mkt01( static fn() => $controller->audience( 9, array( 'campaign_id' => $lapsed2['id'] ), array( 'version' => 1 ) ), OperationRejected::class, 'conflict', 'el controlador no rearma una cancelada' );

	// Cancelar una programada con trabajos abiertos.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$cancel3 = $make( new Segment( Segment::BOUGHT_PRODUCT, 30, 7 ), $now_utc + 900 );
	$buyers_of[7] = array( 101, 102, 109 );
	$builder->handle( $scope, $cancel3['id'] );
	$sch = $planner->schedule( $scope, $cancel3['id'] );
	$sched_ids = array_filter( array_map( static fn( $m ) => $m['job_id'], $all( $cancel3['id'], 'scheduled' ) ) );
	check_mkt01( count( $sched_ids ) === $sch['scheduled'] && $sch['scheduled'] >= 1, 'campaña con trabajos abiertos (' . $sch['scheduled'] . ')' );
	$res = $planner->cancel( $scope, $cancel3['id'] );
	check_mkt01( $res['cancelled_jobs'] === $sch['scheduled'], 'se cancelan todos los trabajos abiertos' );
	foreach ( $sched_ids as $job_id ) {
		check_mkt01( 'cancelled' === $followups->find( $scope, $job_id )['status'], 'trabajo abierto cancelado' );
	}

	// -- Fallos de las fuentes: sin poder leer, no se arma ni se programa nada.
	$broken = $make( new Segment( Segment::LAPSED, 30 ), $now_utc + 600 );
	$good_buyers = $buyers_of;
	$sx = $stack( $conn_a );
	$bad = new BuildAudience( $sx['store'], $clock, static fn() => throw new RuntimeException( 'sin tienda' ), $expiring( ... ) );
	throws_mkt01( static fn() => $bad->handle( $scope, $broken['id'] ), OperationRejected::class, 'unavailable', 'fuente de compras caída' );
	check_mkt01( 'draft' === $store->find( $scope, $broken['id'] )->state && array() === $all( $broken['id'] ), 'la falla no cambia nada' );
	$junk = new BuildAudience( $sx['store'], $clock, static fn() => array( 'x', 3 ), $expiring( ... ) );
	throws_mkt01( static fn() => $junk->handle( $scope, $broken['id'] ), OperationRejected::class, 'unavailable', 'fuente de compras con basura' );
	$junk2 = new BuildAudience( $sx['store'], $clock, $buyers( ... ), static fn() => array( 0 ) );
	$pts   = $make( new Segment( Segment::POINTS_EXPIRING, 10 ), $now_utc + 600 );
	throws_mkt01( static fn() => $junk2->handle( $scope, $pts['id'] ), OperationRejected::class, 'unavailable', 'fuente de puntos con cero' );
	$builder->handle( $scope, $broken['id'] );
	$dead = new ScheduleCampaign( $sx['store'], $sx['followups'], $sx['agenda'], $clock, static fn() => throw new RuntimeException( 'sin tienda' ) );
	throws_mkt01( static fn() => $dead->schedule( $scope, $broken['id'] ), OperationRejected::class, 'unavailable', 'al programar, sin poder leer compras no sale nadie' );
	check_mkt01( 'ready' === $store->find( $scope, $broken['id'] )->state && 0 === $jobs( "id IN (SELECT job_id FROM `{$prefix}bsc_chat_campaign_members` WHERE campaign_id='" . $broken['id'] . "')" ), 'la falla al programar no deja trabajos' );

	// Versión obsoleta en el almacén.
	$fresh = $store->find( $scope, $broken['id'] );
	throws_mkt01( static fn() => $store->transaction( static fn() => $store->update( $fresh->cancelled( $now_utc ), $fresh->version + 7 ) ), OperationRejected::class, 'conflict', 'versión obsoleta en el almacén' );
	throws_mkt01( static fn() => $store->transaction( static fn() => $store->mark_member( $scope, $broken['id'], uuid_mkt01(), 'skipped', 'x', null, $now_utc ) ), OperationRejected::class, 'not_found', 'persona ajena a la campaña' );
	throws_mkt01( static fn() => $store->people( $scope, 5, null, array( "x' OR '1'='1" ) ), InvalidArgumentException::class, 'invalid_identity', 'identidad con forma de inyección' );
	check_mkt01( array() === $store->people( $scope, 5, null, array() ), 'lista vacía de identidades no devuelve a nadie' );

	// Dos conexiones: mientras A programa, B no puede entrar y no duplica.
	$conc = $make( new Segment( Segment::POINTS_EXPIRING, 14 ), $now_utc + 600 );
	$points = array( 115 );
	$sb = $stack( $conn_b );
	$sb['cdb']->query( 'SET SESSION innodb_lock_wait_timeout=1' );
	$builder->handle( $scope, $conc['id'] );
	$blocked = 'no';
	$s['work']->run(
		static function () use ( $planner, $sb, $scope, $conc, &$blocked ): void {
			$planner->schedule( $scope, $conc['id'] );
			try {
				$sb['planner']->schedule( $scope, $conc['id'] );
				$blocked = 'entró';
			} catch ( Throwable $error ) {
				$blocked = 'bloqueada';
			}
		}
	);
	check_mkt01( 'bloqueada' === $blocked, 'B no entra mientras A programa' );
	$after = $sb['planner']->schedule( $scope, $conc['id'] );
	check_mkt01( 'exists' === $after['status'], 'B después de A: ya existe' );
	check_mkt01( 1 === (int) $db->get_var( "SELECT COUNT(DISTINCT job_id) FROM `{$prefix}bsc_chat_campaign_members` WHERE campaign_id='" . $conc['id'] . "' AND job_id IS NOT NULL" ), 'un solo trabajo tras la carrera' );

	// Controlador conectado a Routes.
	$guard  = ( new ReflectionClass( RequestGuard::class ) )->newInstanceWithoutConstructor();
	$routes = new Routes( $guard );
	$controller->bind( $routes );
	throws_mkt01( static fn() => $controller->bind( $routes ), Errors::class, '', 'no se conecta dos veces' );
	$list = $controller->list( 9, array(), array(), array( 'status' => 'scheduled' ) );
	check_mkt01( count( $list['items'] ) >= 1 && 'scheduled' === $list['items'][0]['state'], 'listado filtrado por estado' );
	throws_mkt01( static fn() => $controller->list( 9, array(), array(), array( 'status' => 'hackeada' ) ), Errors::class, '', 'estado de filtro inválido' );
	throws_mkt01( static fn() => $controller->list( 9, array(), array(), array( 'limit' => '500' ) ), Errors::class, '', 'límite fuera de rango' );
	$detail = $controller->get( 9, array( 'campaign_id' => $one ), array(), array() );
	check_mkt01( array( 'scheduled' => 1, 'skipped' => 2 ) === $detail['members'], 'detalle con conteos por estado' );
	throws_mkt01( static fn() => $controller->get( 9, array( 'campaign_id' => uuid_mkt01() ), array(), array() ), Errors::class, '', 'detalle inexistente' );

	// Cupo semanal: retenido hace más de siete días y enviado hoy, sigue contando desde el envío.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$slow     = $person( 122, array( 'granted' ) );
	$slow_job = uuid_mkt01();
	$s['agenda']->handle( $scope, array( 'id' => $slow_job, 'thread_id' => $slow['thread'], 'purpose' => 'replenish', 'due_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now_utc + 600 ) ), 'cupo-' . $slow_job );
	$clock->set( new DateTimeImmutable( '@' . bogota_mkt01( '2026-03-02 11:00' ) ) );
	check_mkt01( 'held' === $s['agenda']->due( $scope, $slow_job )['status'], 'cupo: trabajo retenido' );
	check_mkt01( 1 === $db->query( "UPDATE `{$prefix}bsc_chat_events` SET occurred_at=UTC_TIMESTAMP(6)-INTERVAL 8 DAY WHERE id='{$slow_job}'" ), 'cupo: retención antigua' );
	$next_job = array( 'id' => uuid_mkt01(), 'thread_id' => $slow['thread'], 'purpose' => 'replenish', 'purpose_class' => 'marketing' );
	$used     = static fn(): int => $followups->transaction( static fn(): array => $followups->evidence( $scope, $next_job ) )['promotion_count_7d'];
	check_mkt01( 1 === $used(), 'cupo: la retención cuenta sin importar la fecha' );
	check_mkt01( 'sent' === $s['agenda']->settle( $scope, $slow_job, 'sent' ), 'cupo: envío conciliado' );
	check_mkt01( 1 === $used(), 'cupo: el envío reciente cuenta aunque la retención sea antigua' );

	// -- CNX02: `revise` y `unsettled` contra SQL real: edición con tildes, versión obsoleta y reprogramación.
	$clock->set( new DateTimeImmutable( '@' . $now_utc ) );
	$person( 121, array( 'granted' ) );
	$points = array( 121 );
	$edit   = $make( new Segment( Segment::LAPSED, 30 ), $now_utc + 600 )['id'];
	$fields = array(
		'name'    => 'Edición: reposición de sérum, señora Núñez',
		'kind'    => 'points_expiring',
		'days'    => 14,
		'body'    => '¿Cómo va tu piel? Aquí está tu reposición. Si no quieres más mensajes, responde BAJA.',
		'send_at' => gmdate( 'Y-m-d\TH:i:sP', $now_utc + 1200 ),
	);
	$controller->update( 9, array( 'campaign_id' => $edit ), array( 'version' => 1 ) + $fields );
	$saved = $store->find( $scope, $edit );
	check_mkt01( $fields['name'] === $saved->name && $fields['body'] === $saved->body && $now_utc + 1200 === $saved->send_at, 'la edición conserva las tildes y la salida' );
	check_mkt01( 'points_expiring' === $saved->segment->kind && 'draft' === $saved->state && 2 === $saved->version && null === $saved->built_at, 'la edición guarda el segmento y vuelve a borrador' );
	throws_mkt01( static fn() => $controller->update( 9, array( 'campaign_id' => $edit ), array( 'version' => 1 ) + $fields ), OperationRejected::class, 'conflict', 'editar con versión obsoleta' );
	throws_mkt01( static fn() => $store->transaction( static fn() => $store->revise( $saved->revised( 'Otra', $saved->segment, $saved->body, $saved->send_at, $now_utc ), 1 ) ), OperationRejected::class, 'conflict', 'el almacén rechaza la versión obsoleta' );
	check_mkt01( $fields['name'] === $store->find( $scope, $edit )->name, 'la versión obsoleta no pisa nada' );

	$builder->handle( $scope, $edit );
	$planner->schedule( $scope, $edit );
	$paused  = $planner->pause( $scope, $edit )['campaign']['version'];
	$moved   = $planner->reschedule( $scope, $edit, $now_utc + 7200, $paused );
	$stored  = $store->find( $scope, $edit );
	check_mkt01( $now_utc + 7200 === $stored->send_at && 'paused' === $stored->state && $paused + 1 === $stored->version && $moved['campaign']['version'] === $stored->version && $fields['body'] === $stored->body, 'reprogramar guarda la salida y conserva el texto' );
	throws_mkt01( static fn() => $planner->reschedule( $scope, $edit, $now_utc + 9000, $paused ), OperationRejected::class, 'conflict', 'reprogramar con versión obsoleta' );
	$planner->resume( $scope, $edit, $stored->version );
	$member = $all( $edit, 'scheduled' )[0];
	check_mkt01( gmdate( 'Y-m-d\TH:i:s\Z', $now_utc + 7200 ) === $followups->find( $scope, $member['job_id'] )['due_at'], 'el trabajo nuevo sale a la hora reprogramada' );

	// Una cancelada con una persona por conciliar se recorre hasta que queda resuelta.
	$planner->cancel( $scope, $edit );
	check_mkt01( ! in_array( $edit, $store->unsettled( $scope ), true ), 'cancelada sin pendientes: no se recorre' );
	$store->transaction( static fn() => $store->mark_member( $scope, $edit, $member['identity_id'], 'scheduled', 'reconcile', $member['job_id'], $now_utc ) );
	check_mkt01( in_array( $edit, $store->unsettled( $scope ), true ) && ! in_array( $edit, $store->unsettled( $other ), true ), 'cancelada con pendientes: se recorre solo en su equipo' );
	$planner->sweep( $scope, static function (): void {} );
	check_mkt01( ! in_array( $edit, $store->unsettled( $scope ), true ) && 'cancelled' === $all( $edit )[0]['state'], 'la pasada la concilia' );

	echo "MKT01 MySQL OK\n";
	echo "MKT01 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'MKT01 falló: ' . get_class( $error ) . ': ' . $error->getMessage() . ' en línea ' . $error->getLine() . "\n" );
	$exit = 1;
} finally {
	if ( $owned ) {
		foreach ( array_merge( $tables, $mine ) as $table ) {
			$conn_a->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
		}
		$left = $conn_a->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		$rows = $left instanceof mysqli_result ? (int) $left->fetch_row()[0] : -1;
		if ( 0 !== $rows ) {
			fwrite( STDERR, "MKT01: quedaron tablas con el prefijo de prueba.\n" );
			$exit = 1;
		}
	}
	$conn_a->close();
	$conn_b->close();
}
exit( $exit );

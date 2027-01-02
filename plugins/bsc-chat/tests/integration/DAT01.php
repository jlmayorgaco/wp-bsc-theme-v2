<?php
/**
 * Exportar, borrar por finalidad y retirar vínculos (DAT01).
 *
 * En memoria: cada finalidad (venta, seguimiento comercial, analítica) registra su exportador y su borrador en las herramientas de
 * privacidad, antes del borrador completo de atención; sin permiso nada responde; correo, finalidad y página inválidos se rechazan.
 *
 * Con el MySQL desechable de Docker (prefijo aleatorio, tablas eliminadas al final) y personas sintéticas:
 * - una identidad sin verificar no exporta ni se borra;
 * - cada finalidad exporta solo lo suyo y nada de otra persona;
 * - seguimiento comercial: queda una baja mínima sin evidencia, la campaña y los avisos se cancelan, la audiencia ya no la incluye,
 *   y un borrado interrumpido dos veces no deja nada a medias ni restaura campañas;
 * - venta: se borran carritos sin pedido, solicitudes y encargos sin anticipo; el pedido, su carrito y el encargo con anticipo se
 *   conservan (obligación contable), este último anonimizado;
 * - analítica: se cortan los vínculos personales y los cobros siguen;
 * - retirar el vínculo deja la identidad sin cuenta sin borrar pedidos ni mensajes, y volver a escribir no lo recrea;
 * - la secuencia completa de WordPress (finalidades y después atención) deja la baja en pie cuando la persona vuelve a escribir;
 * - los eventos sin conversación y la bandeja de una pestaña web antigua tampoco conservan contenido;
 * - un evento ilegible no impide el borrado y se informa; un fallo de lectura no da la baja por aplicada; un registro mal
 *   configurado no detiene la recepción;
 * - el registro de bajas externo: restaurar una copia bloquea exportar hasta reaplicar, un hecho anterior reinyectado no vuelve,
 *   reaplicar dos veces da lo mismo, lo posterior a la baja se conserva y un registro perdido o dañado cierra las lecturas.
 *
 * Sin MySQL imprime `DAT01 SALTADO MySQL` y solo corre lo de memoria.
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
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/support/dat01-short-write.php';
// Raíz web ficticia: el registro de bajas de la prueba queda fuera de ella.
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/dat01-raiz/' );
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );

use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Infrastructure\Db\EventStore;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Admin\PrivacyPurposes;
use BSC\Chat\Application\Analytics\EraseSubject;
use BSC\Chat\Application\Operations\PrivacyJobs;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Infrastructure\Analytics\AnalyticsErasureStore;
use BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\CampaignStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\ErasureRegister;
use BSC\Chat\Infrastructure\Db\PrivacyStore;
use BSC\Chat\Infrastructure\Db\PurposeStore;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\PurposeStore as PurposePort;

/** Doble de WordPress. */
function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}

/** Permiso simulado de privacidad. */
function current_user_can( string $capability ): bool {
	return 'manage_privacy_options' === $capability && ! empty( $GLOBALS['dat01_allowed'] );
}

/** Solo conoce a las personas sintéticas de esta prueba. */
function get_user_by( string $field, string $value ): object|false {
	$id = $GLOBALS['dat01_people'][ $value ] ?? 0;
	return 'email' === $field && $id > 0 ? (object) array( 'ID' => $id ) : false;
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function dat01_check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'DAT01: ' . $what );
	}
}

/** UUID v4 aleatorio. */
function dat01_uuid(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}

/**
 * Comprueba que algo lance el mensaje esperado.
 *
 * @param callable $run Operación.
 * @param string   $message Mensaje.
 * @param string   $what Descripción.
 */
function dat01_throws( callable $run, string $message, string $what ): void {
	try {
		$run();
	} catch ( Throwable $error ) {
		dat01_check( $message === $error->getMessage(), $what . ' (llegó ' . $error->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( 'DAT01: no lanzó: ' . $what );
}

/**
 * Filas que vienen de una identidad de canal. Las solicitudes de dirección y los encargos son de la cuenta (WordPress ya
 * confirmó el correo) y se exportan aunque no quede una identidad verificada.
 *
 * @param list<array<string,mixed>> $data Elementos exportados.
 * @return list<array<string,mixed>>
 */
function dat01_identity_rows( array $data ): array {
	return array_values( array_filter( $data, static fn( array $item ): bool => ! preg_match( '/^bsc-chat-venta-(address|special)-/', (string) $item['item_id'] ) ) );
}

/** Superficie mínima de `wpdb` sobre MySQL real. */
class wpdb { // phpcs:ignore Generic.Classes.OpeningBraceSameLine,PEAR.Classes.ClassDeclaration -- Doble de prueba.
	public string $last_error = '';
	public string $charset    = 'utf8mb4';
	public string $collate    = 'utf8mb4_unicode_ci';

	public function __construct( public ?mysqli $connection = null, public string $prefix = 'wp_' ) {}

	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ] ?? '';
				return '%d' === $m[0] ? (string) (int) $v : "'" . ( null === $this->connection ? addslashes( (string) $v ) : $this->connection->real_escape_string( (string) $v ) ) . "'";
			},
			$sql
		);
	}

	public function query( string $sql ): int|bool {
		if ( null === $this->connection ) {
			return 1;
		}
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^\s*(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	public function get_results( string $sql, string $format = ARRAY_A ): array {
		if ( null === $this->connection ) {
			return array();
		}
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}

	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? ( null === reset( $r[0] ) ? null : (string) reset( $r[0] ) ) : null;
	}

	public function get_col( string $sql ): array {
		return array_map( static fn( array $row ): mixed => reset( $row ), $this->get_results( $sql ) );
	}
}

/** La misma conexión, con una lectura que falla a propósito. */
final class Dat01FailingDb extends wpdb {
	public string $needle = '';
	public int $from      = 1;
	private int $seen     = 0;

	public function get_results( string $sql, string $format = ARRAY_A ): array {
		if ( '' !== $this->needle && str_contains( $sql, $this->needle ) && ++$this->seen >= $this->from ) {
			$this->last_error = 'lectura simulada';
			return array();
		}
		return parent::get_results( $sql, $format );
	}
}

/** Almacén en memoria que anota las llamadas. */
final class Dat01Memory implements PurposePort {
	/** @var list<string> */
	public array $calls = array();
	public function export( string $email, string $purpose, int $offset, int $limit ): array {
		$this->calls[] = "export:{$purpose}:{$offset}:{$limit}";
		return array_slice( array_map( static fn( int $i ): array => array( 'id' => (string) $i, 'label' => 'Dato', 'value' => 'Ficticio ' . $i ), range( 0, 59 ) ), $offset, $limit );
	}
	public function erase( string $email, string $purpose, int $offset, int $limit ): array {
		$this->calls[] = "erase:{$purpose}:{$offset}:{$limit}";
		return array( 'identities' => 0 === $offset ? $limit : 3, 'changed' => 2, 'retained' => 'venta' === $purpose ? 1 : 0 );
	}
	public function unlink( string $email, int $limit ): int {
		$this->calls[] = "unlink:{$limit}";
		return 1;
	}
}

$failed = 0;
$run    = static function ( array $cases, string $label ) use ( &$failed ): void {
	foreach ( $cases as $name => $case ) {
		try {
			$case();
			echo "PASS {$label}: {$name}\n";
		} catch ( Throwable $error ) {
			++$failed;
			echo "FAIL {$label}: {$name}: " . $error->getMessage() . "\n";
		}
	}
};

$memory = array(
	'cada finalidad registra exportador y borrador, antes del borrador completo de atención' => static function (): void {
		$purposes  = new PrivacyPurposes( new PrivacyJobs( new Dat01Memory() ) );
		$exporters = $purposes->exporters( array( 'otro' => array() ) );
		$keys      = array( 'otro', 'bsc-chat-venta', 'bsc-chat-seguimiento', 'bsc-chat-analitica' );
		dat01_check( $keys === array_keys( $exporters ), 'claves de exportadores: ' . implode( ',', array_keys( $exporters ) ) );
		dat01_check( 'BSC Chat · Seguimiento comercial' === $exporters['bsc-chat-seguimiento']['exporter_friendly_name'] && is_callable( $exporters['bsc-chat-venta']['callback'] ), 'nombre y callback' );
		$store    = new class() implements BSC\Chat\Ports\PrivacyStore {
			public function export( string $email, int $offset, int $limit ): array {
				return array();
			}
			public function erase( string $email, int $limit ): int {
				return 0;
			}
			public function prune( string $before, int $limit ): int {
				return 0;
			}
		};
		// Orden de Module::privacy_erasers: primero las finalidades, después la atención, que deja la identidad sin cuenta.
		$erasers = ( new PrivacyEraser( new Retention( $store ) ) )->filter( $purposes->erasers( array() ) );
		dat01_check( array( 'bsc-chat-venta', 'bsc-chat-seguimiento', 'bsc-chat-analitica', 'bsc-chat' ) === array_keys( $erasers ), 'orden de borradores: ' . implode( ',', array_keys( $erasers ) ) );
		dat01_check( 'BSC Chat · Analítica' === $erasers['bsc-chat-analitica']['eraser_friendly_name'], 'nombre del borrador' );
		$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
		$at     = strpos( $module, '->erasers( $erasers )' );
		$full   = strpos( $module, 'new PrivacyEraser( self::retention()' );
		dat01_check( false !== $at && false !== $full && $at < $full && str_contains( $module, '->exporters( $exporters )' ), 'el módulo registra las finalidades y las pone antes del borrador completo' );
	},
	'sin permiso no responde; correo, finalidad y página inválidos se rechazan' => static function (): void {
		$memory   = new Dat01Memory();
		$purposes = new PrivacyPurposes( new PrivacyJobs( $memory ) );
		$GLOBALS['dat01_allowed'] = false;
		dat01_throws( static fn() => $purposes->export( 'venta', 'a@example.invalid', 1 ), 'privacy_forbidden', 'exportar sin permiso' );
		dat01_throws( static fn() => $purposes->erase( 'analitica', 'a@example.invalid', 1 ), 'privacy_forbidden', 'borrar sin permiso' );
		dat01_check( array() === $memory->calls, 'sin permiso no llega al almacén' );
		$GLOBALS['dat01_allowed'] = true;
		$jobs = new PrivacyJobs( $memory );
		dat01_throws( static fn() => $jobs->export( 'no-es-correo', 'venta', 1 ), 'invalid_email', 'correo inválido' );
		dat01_throws( static fn() => $jobs->erase( 'a@example.invalid', 'atencion', 1 ), 'invalid_purpose', 'la atención no es una finalidad de este coordinador' );
		dat01_throws( static fn() => $jobs->export( 'a@example.invalid', 'venta', 0 ), 'invalid_page', 'página cero' );
		dat01_check( array() === $memory->calls, 'lo inválido no llega al almacén' );
	},
	'páginas, lotes y mensajes de conservación' => static function (): void {
		$memory   = new Dat01Memory();
		$purposes = new PrivacyPurposes( new PrivacyJobs( $memory ) );
		$GLOBALS['dat01_allowed'] = true;
		$one = $purposes->export( 'seguimiento', 'a@example.invalid', 1 );
		$two = $purposes->export( 'seguimiento', 'a@example.invalid', 2 );
		dat01_check( 50 === count( $one['data'] ) && ! $one['done'] && 10 === count( $two['data'] ) && $two['done'], 'dos páginas' );
		dat01_check( 'bsc-chat-seguimiento' === $one['data'][0]['group_id'] && 'bsc-chat-seguimiento-0' === $one['data'][0]['item_id'], 'grupo e identificador por finalidad' );
		dat01_check( array() === array_intersect( array_column( $one['data'], 'item_id' ), array_column( $two['data'], 'item_id' ) ), 'sin repetidos entre páginas' );
		$first = $purposes->erase( 'venta', 'a@example.invalid', 1 );
		$last  = $purposes->erase( 'venta', 'a@example.invalid', 2 );
		dat01_check( ! $first['done'] && $last['done'] && $first['items_removed'] && $first['items_retained'], 'borrado por lotes' );
		dat01_check( array( PrivacyJobs::RETAINED['venta'] ) === $first['messages'] && str_contains( $first['messages'][0], 'obligación contable' ), 'explica lo conservado' );
		dat01_check( in_array( 'erase:venta:50:50', $memory->calls, true ), 'la segunda página sigue después del primer lote' );
		dat01_check( 1 === ( new PrivacyJobs( $memory ) )->unlink( 'a@example.invalid' ) && in_array( 'unlink:50', $memory->calls, true ), 'retiro de vínculos por lotes' );
	},
	'el almacén no tiene sentencias sobre pedidos de WooCommerce ni borra el enlace pedido-chat' => static function (): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Infrastructure/Db/PurposeStore.php' );
		dat01_check( ! preg_match( '/wc_orders|wc_order|posts`|postmeta|woocommerce_order/i', $source ), 'sin tablas de WooCommerce' );
		dat01_check( ! preg_match( '/(DELETE\s+(\w+\s+)?FROM|UPDATE)\s+`\{\$p\}orders`/', $source ), 'sin escrituras sobre orders' );
	},
);
$run( $memory, 'memoria' );
if ( $failed > 0 ) {
	echo "DAT01 FALLÓ en memoria ({$failed})\n";
	exit( 1 );
}

// ===== MySQL desechable con prefijo propio. Se omite solo sin base desechable autorizada. =====
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "DAT01 SALTADO MySQL: falta base desechable autorizada.\n";
	echo "DAT01 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
dat01_check( $link instanceof mysqli, 'conexión MySQL' );
$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new wpdb( $link, $prefix );
$exit   = 0;
$books  = array();
$map    = array(
	'{prefix}'  => $prefix,
	'{charset}' => 'utf8mb4',
	'{collate}' => 'utf8mb4_unicode_ci',
);
try {
	dat01_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	foreach ( glob( $root . '/migrations/*.php' ) ?: array() as $file ) {
		if ( preg_match( '/\/00[23]_/', $file ) ) {
			continue;
		}
		foreach ( require $file as $name => $ddl ) {
			if ( is_string( $ddl ) ) {
				dat01_check( true === $db->query( strtr( $ddl, $map ) ), 'creación de ' . $name . ' (' . $db->last_error . ')' );
			}
		}
	}
	$analytics = new MySqlAnalyticsStore( $db );
	$analytics->migrate();

	$crypto    = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$work      = new UnitOfWork( $db );
	$chat      = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
	$campaigns = new CampaignStore( $db, $work, $crypto, static fn( int $account, string $channel ): string => 'proveedor-' . $account );
	$scope     = array( 'account' => 1, 'team' => 2, 'channel' => 'whatsapp' );
	$unlinker  = static fn( array $threads ): int => (int) array_sum( ( new EraseSubject( new AnalyticsErasureStore( $db ), $analytics ) )->unlink( $threads ) );
	$release   = static fn( string $identity ): int => $campaigns->release_identity( $identity, time() );
	$jobs      = new PrivacyJobs( new PurposeStore( $db, $work, $release, $unlinker ) );
	$purposes  = new PrivacyPurposes( $jobs );
	$p         = $prefix . 'bsc_chat_';
	$GLOBALS['dat01_allowed'] = true;
	$GLOBALS['dat01_people']  = array();
	/** @var array<int,list<string>> Identidades creadas por esta prueba, por cuenta. */
	$fixtures = array();

	$q = static function ( string $sql ) use ( $db ): void {
		dat01_check( false !== $db->query( $sql ) && '' === $db->last_error, 'semilla: ' . $db->last_error );
	};
	$count = static fn( string $sql ): int => (int) $db->get_var( $sql );

	/**
	 * Persona sintética con WhatsApp verificado, Instagram vinculado y datos de cada finalidad.
	 *
	 * @param bool $verified Identidad verificada.
	 * @return array<string,mixed>
	 */
	$person = static function ( bool $verified = true ) use ( $chat, $q, $p, $analytics, $db, $prefix, &$fixtures ): array {
		$customer = random_int( 1000000, 9000000 );
		$email    = 'dat01-' . $customer . '@example.invalid';
		$GLOBALS['dat01_people'][ $email ] = $customer;
		$subject  = '57300' . random_int( 1000000, 9999999 );
		$wa       = $chat->identity( new Identity( 'whatsapp', 'proveedor-1', $subject ) );
		$ig       = $chat->identity( new Identity( 'instagram', 'proveedor-1', 'ig' . $subject ) );
		$fixtures[ $customer ] = array( $wa->id, $ig->id );
		$stamp    = $verified ? 'UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE' : 'NULL';
		$q( "UPDATE `{$p}identities` SET customer_id={$customer},verified_at={$stamp} WHERE id IN ('{$wa->id}','{$ig->id}')" );
		$t  = $chat->thread( $wa->id, 2 )->id;
		$t2 = $chat->thread( $ig->id, 2 )->id;
		$q( "INSERT INTO `{$p}messages` (id,thread_id,sequence_no,author,kind,body_cipher,delivery,created_at) VALUES ('" . dat01_uuid() . "','{$t}',1,'customer','text','x','received',UTC_TIMESTAMP(6))" );
		// Seguimiento comercial: permiso con evidencia, campaña pendiente, aviso de reposición y seguimiento programado.
		$q( "INSERT INTO `{$p}consents` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) VALUES ('" . dat01_uuid() . "','{$wa->id}','marketing',1,'granted','whatsapp','v1','evidencia',UTC_TIMESTAMP(6))" );
		$q( "INSERT INTO `{$p}consents` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) VALUES ('" . dat01_uuid() . "','{$wa->id}','order_updates',1,'granted','whatsapp','v1','evidencia',UTC_TIMESTAMP(6))" );
		$campaign = dat01_uuid();
		$q( "INSERT INTO `{$p}campaign_members` (id,campaign_id,identity_id,thread_id,customer_id,state,job_id,updated_at) VALUES ('" . dat01_uuid() . "','{$campaign}','{$wa->id}','{$t}',{$customer},'scheduled','" . dat01_uuid() . "'," . time() . ')' );
		$q( "INSERT INTO `{$p}restock` (account_id,team_id,channel,id,identity_id,product_id,payload) VALUES (1,2,'whatsapp','" . dat01_uuid() . "','{$wa->id}',77,'x')" );
		$job = dat01_uuid();
		$q( "INSERT INTO `{$p}events` (id,dedupe_key,kind,thread_id,payload_cipher,state,received_at) VALUES ('{$job}',UNHEX(SHA2('{$job}',256)),'outreach.plan','{$t}','plan','stored',UTC_TIMESTAMP(6))" );
		$q( "INSERT INTO `{$p}jobs` (id,dedupe_key,thread_id,kind,purpose,ref_id,state,due_at,created_at) VALUES ('{$job}',UNHEX(SHA2('j{$job}',256)),'{$t}','followup','marketing','{$job}','pending',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6))" );
		$reply = dat01_uuid();
		$q( "INSERT INTO `{$p}jobs` (id,dedupe_key,thread_id,kind,purpose,ref_id,state,due_at,created_at) VALUES ('{$reply}',UNHEX(SHA2('j{$reply}',256)),'{$t}','followup','order_updates','{$reply}','pending',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6))" );
		// Venta: un carrito con pedido, uno sin pedido, un enlace de pago, una solicitud de dirección y dos encargos.
		$order = random_int( 100000, 900000 );
		$paid  = dat01_uuid();
		$open  = dat01_uuid();
		foreach ( array( $paid => 'ordered', $open => 'open' ) as $cart => $state ) {
			$q( "INSERT INTO `{$p}carts` (id,thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) VALUES ('{$cart}','{$t}',1,'{$state}','COP',5000000,UNHEX(SHA2('{$cart}',256)),UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6))" );
			$q( "INSERT INTO `{$p}lines` (cart_id,position_no,product_id,quantity,unit_cents,total_cents) VALUES ('{$cart}',1,77,1,5000000,5000000)" );
		}
		$q( "INSERT INTO `{$p}orders` (id,thread_id,cart_id,cart_version,order_id,updated_at) VALUES ('" . dat01_uuid() . "','{$t}','{$paid}',1,{$order},UTC_TIMESTAMP(6))" );
		$q( "INSERT INTO `{$p}links` (id,thread_id,cart_id,cart_version,purpose,token_digest,secret_cipher,session_key,state,expires_at) VALUES ('" . dat01_uuid() . "','{$t}','{$open}',1,'checkout',UNHEX(SHA2('" . dat01_uuid() . "',256)),'secreto',UNHEX(SHA2('s',256)),'active',UTC_TIMESTAMP(6)+INTERVAL 1 DAY)" );
		$q( "INSERT INTO `{$p}links` (id,thread_id,purpose,token_digest,secret_cipher,session_key,state,expires_at) VALUES ('" . dat01_uuid() . "','{$t}','wa_identity',UNHEX(SHA2('" . dat01_uuid() . "',256)),'secreto',UNHEX(SHA2('w',256)),'active',UTC_TIMESTAMP(6)+INTERVAL 15 MINUTE)" );
		$q( "INSERT INTO `{$p}address_requests` (order_fp,order_id,thread_id,customer_id,address_fp,cipher,created_at,expires_at) VALUES (UNHEX(SHA2('a{$order}',256)),{$order},'{$t}',{$customer},UNHEX(SHA2('d',256)),'direccion'," . time() . ',' . ( time() + 86400 ) . ')' );
		foreach ( array( 0, 2000000 ) as $n => $deposit ) {
			$q( "INSERT INTO `{$p}special_orders` (thread_id,order_fp,customer_id,phone_fp,cipher,product_ref,quantity,deposit_cents,consent_version,created_at,expires_at) VALUES ('{$t}',UNHEX(SHA2('s{$n}{$order}',256)),{$customer},UNHEX(SHA2('tel',256)),'encargo',77,1,{$deposit},'v1'," . time() . ',' . ( time() + 86400 ) . ')' );
		}
		// Vínculo entre canales de la misma titular.
		$q( "INSERT INTO `{$p}thread_links` (id,thread_a,channel_a,thread_b,channel_b,proof,customer_id,linked_at) VALUES ('" . bin2hex( random_bytes( 16 ) ) . "','{$t}','whatsapp','{$t2}','instagram','account',{$customer}," . time() . ')' );
		// Analítica: un episodio con vínculo personal y un cobro.
		$episode = dat01_uuid();
		$at      = gmdate( 'Y-m-d H:i:s', time() - 3600 ) . '.000000';
		$analytics->put( 'episodes', array( 'id' => $episode, 'thread_id' => $t, 'channel' => 'whatsapp', 'purpose' => 'purchase', 'started_at' => $at, 'outcome' => 'resolved', 'expires_at' => '2030-01-01 00:00:00.000000' ) );
		$db->query( "UPDATE `{$prefix}bsc_bi_episodes` SET subject_key=UNHEX(SHA2('persona{$customer}',256)) WHERE id='{$episode}'" );
		$analytics->put( 'movements', array( 'evidence_key' => hash( 'sha256', 'cobro' . $order ), 'order_id' => $order, 'kind' => 'payment', 'amount_minor' => 5000000, 'currency' => 'COP', 'effective_at' => $at, 'received_at' => $at ) );
		return array( 'customer' => $customer, 'email' => $email, 'wa' => $wa->id, 'ig' => $ig->id, 'thread' => $t, 'thread2' => $t2, 'subject' => $subject, 'order' => $order, 'paid' => $paid, 'open' => $open, 'episode' => $episode, 'job' => $job, 'reply' => $reply );
	};

	// Antes de borrar: el correo y sus identidades deben ser de esta prueba.
	$mine = static function ( array $who ) use ( $db, $p, &$fixtures ): void {
		dat01_check( str_ends_with( $who['email'], '@example.invalid' ) && isset( $fixtures[ $who['customer'] ] ), 'correo sintético' );
		$ids = $db->get_col( "SELECT id FROM `{$p}identities` WHERE customer_id={$who['customer']}" );
		dat01_check( array() === array_diff( $ids, $fixtures[ $who['customer'] ] ), 'las identidades de la cuenta son fixtures de esta prueba' );
	};

	/** Huella de la otra persona: no debe cambiar. */
	$print = static fn( array $who ): string => hash(
		'sha256',
		json_encode(
			array(
				$db->get_results( "SELECT id,customer_id,verified_at FROM `{$p}identities` WHERE id IN ('{$who['wa']}','{$who['ig']}') ORDER BY id" ),
				$db->get_results( "SELECT version,decision,evidence_cipher FROM `{$p}consents` WHERE identity_id='{$who['wa']}' ORDER BY purpose,version" ),
				$db->get_results( "SELECT state,customer_id FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}'" ),
				$db->get_results( "SELECT id,state FROM `{$p}carts` WHERE thread_id='{$who['thread']}' ORDER BY id" ),
				$db->get_results( "SELECT state,secret_cipher FROM `{$p}links` WHERE thread_id='{$who['thread']}' ORDER BY id" ),
				$db->get_results( "SELECT state FROM `{$p}jobs` WHERE thread_id='{$who['thread']}' ORDER BY id" ),
				$db->get_results( "SELECT HEX(phone_fp),cipher FROM `{$p}special_orders` WHERE thread_id='{$who['thread']}' ORDER BY id" ),
				$db->get_results( "SELECT thread_id,HEX(subject_key) FROM `{$prefix}bsc_bi_episodes` WHERE id='{$who['episode']}'" ),
				$db->get_results( "SELECT revoked_at,customer_id FROM `{$p}thread_links` WHERE thread_a='{$who['thread']}'" ),
			)
		)
	);

	// Ingreso real: recepción durable, reserva idempotente y proceso del mensaje, sin turno del asistente.
	$events  = new EventStore( $db, $work, $crypto );
	$process = new ProcessEvent( $chat, $work, static fn(): int => 2, $events->claim( ... ), $events->fresh( ... ), static function (): void {}, static function (): void {}, static function (): void {}, static function (): void {}, static fn(): bool => false );
	$message = static function ( string $subject, string $ref, string $text, ?int $at = null, string $kind = 'message.text' ): ChannelEvent {
		return new ChannelEvent( new InboundEvent( 'whatsapp', 'proveedor-1', $subject, $ref, $ref, new DateTimeImmutable( '@' . ( $at ?? time() ) ) ), $kind, 'message.text' === $kind ? $text : null, 'message.text' === $kind );
	};
	$receive = static fn( ChannelEvent $item ): string => $events->record( 'whatsapp', 'proveedor-1', $item->event->event_id, $item->kind, EventCodec::encode( $item ), 'meta_ingest_whatsapp' );
	$handle  = static function ( string $id ) use ( $events, $process ): void {
		foreach ( $events->batches( array( $id ) ) as $batch ) {
			$process->handle( $batch );
		}
	};
	$full    = static fn( mixed $register = null ): PrivacyStore => new PrivacyStore( $db, $work, $crypto, null, null, null, ...( null === $register ? array() : array( $register ) ) );

	$real = array(
		'los eventos sin conversación (pendientes y acuses) se limpian y no recrean el mensaje' => static function () use ( $person, $full, $mine, $db, $p, $count, $message, $receive, $handle ): void {
			$who     = $person();
			$other   = $person();
			$pending = $receive( $message( $who['subject'], 'pend-' . $who['customer'], 'Texto ficticio pendiente', time() - 5 ) );
			$status  = $receive( $message( $who['subject'], 'ack-' . $who['customer'], '', time() - 5, 'status.delivered' ) );
			$handle( $status );
			$foreign = $receive( $message( $other['subject'], 'pend-' . $other['customer'], 'Texto ficticio ajeno', time() - 5 ) );
			dat01_check( 3 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id IN ('{$pending}','{$status}','{$foreign}') AND thread_id IS NULL AND payload_cipher IS NOT NULL" ), 'semilla: tres eventos sin conversación' );
			$mine( $who );
			$full()->erase( $who['email'], 50 );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id IN ('{$pending}','{$status}') AND payload_cipher IS NOT NULL" ), 'quedó contenido en eventos sin conversación' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id='{$foreign}' AND state='pending' AND payload_cipher IS NOT NULL" ), 'el evento de otra persona no cambia' );
			$handle( $pending );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ), 'el evento pendiente recreó el mensaje' );
		},
		'el borrado completo vacía la bandeja de una sesión web antigua' => static function () use ( $person, $full, $mine, $q, $p, $count, $chat ): void {
			$who = $person();
			$sid = bin2hex( random_bytes( 16 ) );
			$web = $chat->identity( new Identity( 'web', 'bsc-web', $sid ) );
			$chat->thread( $web->id, 2 );
			$q( "UPDATE `{$p}identities` SET customer_id={$who['customer']},verified_at=UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE WHERE id='{$web->id}'" );
			$q( "INSERT INTO `{$p}web_sessions` (sid,gen,prev_until,rotated_at,created_at,expires_at,revoked,out_seq) VALUES ('{$sid}',1,0," . time() . ',' . time() . ',' . ( time() + 3600 ) . ',0,1)' );
			$q( "INSERT INTO `{$p}web_outbox` (sid,seq,body_cipher,created_at) VALUES ('{$sid}',1,'respuesta'," . ( time() - 5 ) . ')' );
			$GLOBALS['dat01_web'][ $who['customer'] ] = $web->id;
			$full()->erase( $who['email'], 50 );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}web_outbox` WHERE sid='{$sid}'" ), 'la pestaña antigua todavía lee la respuesta' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}web_sessions` WHERE sid='{$sid}' AND revoked=1" ), 'la sesión antigua sigue activa' );
		},
		'una identidad sin verificar no exporta ni se borra por finalidad' => static function () use ( $person, $purposes, $print, $mine, $count, $p ): void {
			$who    = $person( false );
			$before = $print( $who );
			foreach ( array_keys( PrivacyJobs::PURPOSES ) as $purpose ) {
				dat01_check( array() === dat01_identity_rows( $purposes->export( $purpose, $who['email'], 1 )['data'] ), 'sin exportación: ' . $purpose );
			}
			$mine( $who );
			foreach ( array( 'seguimiento', 'analitica' ) as $purpose ) {
				$done = $purposes->erase( $purpose, $who['email'], 1 );
				dat01_check( $done['done'] && ! $done['items_removed'], 'sin borrado: ' . $purpose );
			}
			dat01_check( $before === $print( $who ), 'la identidad sin verificar no cambia' );
			// Venta: lo de las identidades sin verificar (carritos, enlaces de pago) tampoco cambia.
			$purposes->erase( 'venta', $who['email'], 1 );
			dat01_check( 2 === $count( "SELECT COUNT(*) FROM `{$p}carts` WHERE thread_id='{$who['thread']}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}links` WHERE thread_id='{$who['thread']}' AND purpose='checkout' AND state='active'" ), 'venta: carritos y enlace de pago siguen' );
		},
		'cada finalidad exporta solo lo suyo y nada de otra persona' => static function () use ( $person, $purposes ): void {
			$who   = $person();
			$other = $person();
			$sale  = $purposes->export( 'venta', $who['email'], 1 );
			$labels = array_count_values( array_map( static fn( array $i ): string => $i['data'][0]['name'], $sale['data'] ) );
			dat01_check( $sale['done'] && 1 === ( $labels['Pedido creado desde el chat'] ?? 0 ) && 2 === ( $labels['Carrito del chat'] ?? 0 ) && 1 === ( $labels['Solicitud de cambio de dirección'] ?? 0 ) && 2 === ( $labels['Encargo'] ?? 0 ), 'venta: ' . json_encode( $labels ) );
			dat01_check( str_contains( json_encode( $sale ), '#' . $who['order'] ) && ! str_contains( json_encode( $sale ), '#' . $other['order'] ), 'venta: su pedido y no el de otra persona' );
			$follow = $purposes->export( 'seguimiento', $who['email'], 1 );
			$labels = array_count_values( array_map( static fn( array $i ): string => $i['data'][0]['name'], $follow['data'] ) );
			dat01_check( 1 === ( $labels['Permiso de mensajes comerciales'] ?? 0 ) && 1 === ( $labels['Campaña'] ?? 0 ) && 1 === ( $labels['Aviso de reposición'] ?? 0 ) && 1 === ( $labels['Seguimiento comercial programado'] ?? 0 ), 'seguimiento: ' . json_encode( $labels ) );
			dat01_check( ! str_contains( json_encode( $follow ), 'evidencia' ), 'la evidencia cifrada no sale en claro ni como texto' );
			$stats = $purposes->export( 'analitica', $who['email'], 1 );
			dat01_check( 1 === count( $stats['data'] ) && 'bsc-chat-analitica-episode-' . $who['episode'] === $stats['data'][0]['item_id'], 'analítica: su episodio' );
		},
		'seguimiento comercial: baja mínima, campañas fuera y la audiencia ya no la incluye' => static function () use ( $person, $purposes, $print, $mine, $db, $p, $count, $campaigns, $scope ): void {
			$who    = $person();
			$other  = $person();
			$kept   = $print( $other );
			$people = static fn(): array => array_column( $campaigns->people( $scope, 500, null, array( $who['wa'], $other['wa'] ) ), 'identity_id' );
			dat01_check( array( $who['wa'], $other['wa'] ) === array_values( array_intersect( array( $who['wa'], $other['wa'] ), $people() ) ), 'antes: las dos en la audiencia' );
			$mine( $who );
			$done = $purposes->erase( 'seguimiento', $who['email'], 1 );
			dat01_check( $done['done'] && $done['items_removed'] && $done['items_retained'] && str_contains( $done['messages'][0], 'supresión mínima' ), 'respuesta: ' . json_encode( $done ) );
			$latest = $db->get_row( "SELECT version,decision,evidence_cipher,source FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing' ORDER BY version DESC LIMIT 1" );
			dat01_check( '2' === $latest['version'] && 'withdrawn' === $latest['decision'] && null === $latest['evidence_cipher'] && 'privacy_erasure' === $latest['source'], 'baja mínima sin evidencia' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing' AND evidence_cipher IS NOT NULL" ), 'sin evidencia de marketing' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='order_updates' AND evidence_cipher IS NOT NULL" ), 'los avisos de pedido (venta) no cambian' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state='cancelled' AND customer_id=0" ), 'campaña cancelada y sin cuenta' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}restock` WHERE identity_id='{$who['wa']}'" ), 'sin avisos de reposición' );
			dat01_check( 'cancelled' === $db->get_var( "SELECT state FROM `{$p}jobs` WHERE id='{$who['job']}'" ) && null === $db->get_var( "SELECT payload_cipher FROM `{$p}events` WHERE id='{$who['job']}'" ), 'seguimiento cancelado y sin plan' );
			dat01_check( 'pending' === $db->get_var( "SELECT state FROM `{$p}jobs` WHERE id='{$who['reply']}'" ), 'el aviso de pedido sigue' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE order_id={$who['order']}" ), 'la atención y el pedido siguen' );
			dat01_check( array( $other['wa'] ) === array_values( $people() ), 'la audiencia ya no la incluye y sí a la otra persona' );
			dat01_check( $kept === $print( $other ), 'otra persona no cambia' );
			$again = $purposes->erase( 'seguimiento', $who['email'], 1 );
			dat01_check( ! $again['items_removed'] && 2 === $count( "SELECT COUNT(*) FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing'" ), 'repetir no cambia nada ni duplica la baja' );
		},
		'un borrado interrumpido dos veces no deja nada a medias y al reanudar no restaura campañas' => static function () use ( $person, $print, $mine, $db, $work, $p, $count, $unlinker, $campaigns ): void {
			$who    = $person();
			$before = $print( $who );
			$fails  = 0;
			$flaky  = static function ( string $identity ) use ( &$fails, $campaigns ): int {
				$n = $campaigns->release_identity( $identity, time() );
				if ( $fails < 2 ) {
					++$fails;
					throw new RuntimeException( 'corte simulado' );
				}
				return $n;
			};
			$jobs = new PrivacyJobs( new PurposeStore( $db, $work, $flaky, $unlinker ) );
			$mine( $who );
			for ( $i = 0; $i < 2; ++$i ) {
				dat01_throws( static fn() => $jobs->erase( $who['email'], 'seguimiento', 1 ), 'corte simulado', 'interrupción ' . ( $i + 1 ) );
				dat01_check( $before === $print( $who ), 'interrupción ' . ( $i + 1 ) . ': se revirtió entera' );
			}
			$done = $jobs->erase( $who['email'], 'seguimiento', 1 );
			dat01_check( $done['changed'] > 0, 'la reanudación termina' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state='cancelled'" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}restock` WHERE identity_id='{$who['wa']}'" ), 'campaña cancelada, reposición fuera' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing' AND decision='withdrawn'" ), 'una sola baja' );
			// Repetir el borrado ya procesado tampoco reactiva la campaña ni el seguimiento.
			$jobs->erase( $who['email'], 'seguimiento', 1 );
			dat01_check( 'cancelled' === $db->get_var( "SELECT state FROM `{$p}jobs` WHERE id='{$who['job']}'" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state IN ('pending','scheduled')" ), 'nada se restaura' );
			$trace = $db->get_var( "SELECT last_reason FROM `{$p}jobs` WHERE id='{$who['job']}'" );
			dat01_check( 'privacy_erasure' === $trace, 'trazable por el ID opaco del trabajo' );
		},
		'venta: borra carritos sin pedido y conserva pedidos y anticipos (obligación contable)' => static function () use ( $person, $purposes, $print, $mine, $db, $p, $count ): void {
			$who   = $person();
			$other = $person();
			$kept  = $print( $other );
			$mine( $who );
			$done = $purposes->erase( 'venta', $who['email'], 1 );
			dat01_check( $done['done'] && $done['items_removed'] && $done['items_retained'] && str_contains( $done['messages'][0], 'obligación contable' ), 'respuesta: ' . json_encode( $done ) );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE order_id={$who['order']}" ), 'el enlace pedido-chat sigue' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}carts` WHERE id='{$who['paid']}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}lines` WHERE cart_id='{$who['paid']}'" ), 'el carrito pagado y sus líneas siguen' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}carts` WHERE id='{$who['open']}'" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}lines` WHERE cart_id='{$who['open']}'" ), 'el carrito sin pedido se borró' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}links` WHERE thread_id='{$who['thread']}' AND purpose='checkout' AND (state='active' OR secret_cipher IS NOT NULL)" ), 'el enlace de pago dejó de servir' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}address_requests` WHERE customer_id={$who['customer']}" ), 'sin solicitudes de dirección' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}special_orders` WHERE thread_id='{$who['thread']}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}special_orders` WHERE thread_id='{$who['thread']}' AND deposit_cents>0 AND cipher='' AND phone_fp IS NULL AND customer_id IS NULL" ), 'el encargo con anticipo queda anonimizado' );
			dat01_check( 'active' === $db->get_var( "SELECT state FROM `{$p}links` WHERE thread_id='{$who['thread']}' AND purpose='wa_identity'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state='scheduled'" ), 'otras finalidades no cambian' );
			dat01_check( $kept === $print( $other ), 'otra persona no cambia' );
			$again = $purposes->erase( 'venta', $who['email'], 1 );
			dat01_check( ! $again['items_removed'], 'repetir no cambia nada' );
		},
		'analítica: corta el vínculo personal y conserva el cobro' => static function () use ( $person, $purposes, $print, $mine, $db, $prefix, $count ): void {
			$who   = $person();
			$other = $person();
			$kept  = $print( $other );
			$mine( $who );
			$done = $purposes->erase( 'analitica', $who['email'], 1 );
			dat01_check( $done['done'] && $done['items_removed'], 'respuesta: ' . json_encode( $done ) );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes` WHERE thread_id='{$who['thread']}' OR (id='{$who['episode']}' AND subject_key IS NOT NULL)" ), 'sin vínculo personal' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_episodes` WHERE id='{$who['episode']}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$prefix}bsc_bi_movements` WHERE order_id={$who['order']}" ), 'el episodio anónimo y el cobro siguen' );
			dat01_check( array() === $purposes->export( 'analitica', $who['email'], 1 )['data'], 'ya no exporta episodios' );
			dat01_check( $kept === $print( $other ), 'otra persona no cambia' );
		},
		'retirar el vínculo no borra pedidos ni mensajes y volver a escribir no lo recrea' => static function () use ( $person, $jobs, $purposes, $print, $mine, $db, $work, $crypto, $chat, $p, $count, $campaigns, $scope ): void {
			$who   = $person();
			$other = $person();
			$kept  = $print( $other );
			$mine( $who );
			dat01_check( 2 === $jobs->unlink( $who['email'] ), 'dos identidades desvinculadas' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$who['customer']} OR (id IN ('{$who['wa']}','{$who['ig']}') AND verified_at IS NOT NULL)" ), 'sin cuenta ni verificación' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}links` WHERE thread_id='{$who['thread']}' AND purpose='wa_identity' AND (state='active' OR secret_cipher IS NOT NULL OR session_key IS NOT NULL)" ), 'el desafío de verificación dejó de servir' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}thread_links` WHERE thread_a='{$who['thread']}' AND revoked_at IS NOT NULL AND customer_id IS NULL" ), 'el vínculo entre canales se retiró' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE order_id={$who['order']}" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ), 'pedido y mensajes siguen' );
			dat01_check( $kept === $print( $other ), 'otra persona no cambia' );
			// La persona vuelve a escribir por el mismo número: misma identidad, sin cuenta.
			$back = $chat->identity( new Identity( 'whatsapp', 'proveedor-1', $who['subject'] ) );
			dat01_check( $who['wa'] === $back->id && null === $back->customer_id && null === $back->verified_at, 'volver a escribir no recrea el vínculo' );
			$db->query( "INSERT INTO `{$p}messages` (id,thread_id,sequence_no,author,kind,body_cipher,delivery,created_at) VALUES ('" . dat01_uuid() . "','{$who['thread']}',2,'customer','text','x','received',UTC_TIMESTAMP(6))" );
			dat01_check( $who['thread'] === $chat->thread( $back->id, 2 )->id && 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$who['customer']}" ), 'un mensaje nuevo tampoco' );
			foreach ( array_keys( PrivacyJobs::PURPOSES ) as $purpose ) {
				dat01_check( array() === dat01_identity_rows( $purposes->export( $purpose, $who['email'], 1 )['data'] ), 'la cuenta ya no exporta lo del chat: ' . $purpose );
			}
			dat01_check( array() === ( new PrivacyStore( $db, $work, $crypto ) )->export( $who['email'], 0, 50 ), 'ni la atención' );
			dat01_check( ! in_array( $who['wa'], array_column( $campaigns->people( $scope, 500, null, array( $who['wa'] ) ), 'identity_id' ), true ), 'ni entra en campañas' );
			dat01_check( 0 === $jobs->unlink( $who['email'] ), 'repetir no cambia nada' );
		},
		'secuencia completa de WordPress: la baja sobrevive cuando la persona vuelve a escribir' => static function () use ( $person, $purposes, $mine, $db, $work, $crypto, $chat, $p, $count, $campaigns, $scope, $release, $unlinker ): void {
			$who = $person();
			$mine( $who );
			$full    = new PrivacyStore( $db, $work, $crypto, null, null, static function ( string $identity, array $threads ) use ( $release, $unlinker ): void {
				$release( $identity );
				$unlinker( $threads );
			} );
			$erasers = ( new PrivacyEraser( new Retention( $full ) ) )->filter( $purposes->erasers( array() ) );
			foreach ( $erasers as $key => $eraser ) {
				$page = 1;
				do {
					$out = ( $eraser['callback'] )( $who['email'], $page++ );
				} while ( ! $out['done'] && $page < 10 );
				dat01_check( $out['done'], 'termina: ' . $key );
			}
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}carts` WHERE id='{$who['open']}'" ), 'mensajes y carrito sin pedido fuera' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE order_id={$who['order']}" ), 'el pedido se conserva' );
			dat01_check( 'withdrawn' === $db->get_var( "SELECT decision FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing' ORDER BY version DESC LIMIT 1" ), 'la baja mínima sigue tras el borrado completo' );
			$back = $chat->identity( new Identity( 'whatsapp', 'proveedor-1', $who['subject'] ) );
			dat01_check( $who['wa'] === $back->id && null === $back->customer_id, 'vuelve a escribir: misma huella, sin cuenta' );
			dat01_check( 'withdrawn' === $db->get_var( "SELECT decision FROM `{$p}consents` WHERE identity_id='{$back->id}' AND purpose='marketing' ORDER BY version DESC LIMIT 1" ), 'y la baja no se pierde' );
			// Aunque alguien volviera a verificar la cuenta sin un permiso nuevo, la audiencia la excluye.
			$db->query( "UPDATE `{$p}identities` SET customer_id={$who['customer']},verified_at=UTC_TIMESTAMP(6) WHERE id='{$back->id}'" );
			dat01_check( array() === $campaigns->people( $scope, 500, null, array( $back->id ) ), 'sin permiso nuevo no vuelve a campañas' );
		},
	);

	// ===== Registro de bajas externo y restauración de copia. =====
	$book = static function () use ( &$books, $q, $p ): ErasureRegister {
		// Cada caso es un sitio con su propio registro: sin marcas de casos anteriores.
		$q( "DELETE FROM `{$p}events` WHERE kind='privacy.erasure'" );
		$path = sys_get_temp_dir() . '/dat01-bajas-' . bin2hex( random_bytes( 8 ) ) . '.jsonl';
		$books[] = $path;
		return new ErasureRegister( $path );
	};
	$path_of = static function () use ( &$books ): string {
		return (string) end( $books );
	};
	$tables = static fn(): array => array_values( array_filter( $db->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix' ORDER BY TABLE_NAME" ), static fn( string $t ): bool => ! str_starts_with( $t, $prefix . 'bk_' ) ) );
	$backup = static function () use ( $tables, $q, $prefix ): void {
		foreach ( $tables() as $table ) {
			$copy = $prefix . 'bk_' . substr( $table, strlen( $prefix ) );
			$q( "DROP TABLE IF EXISTS `{$copy}`" );
			$q( "CREATE TABLE `{$copy}` LIKE `{$table}`" );
			$q( "INSERT INTO `{$copy}` SELECT * FROM `{$table}`" );
		}
	};
	$restore = static function () use ( $tables, $q, $prefix ): void {
		foreach ( $tables() as $table ) {
			$q( "DELETE FROM `{$table}`" );
			$q( "INSERT INTO `{$table}` SELECT * FROM `" . $prefix . 'bk_' . substr( $table, strlen( $prefix ) ) . '`' );
		}
	};
	$state = static function () use ( $tables, $db ): string {
		$out = '';
		foreach ( $tables() as $table ) {
			$out .= $table . ':' . ( $db->get_results( "CHECKSUM TABLE `{$table}`" )[0]['Checksum'] ?? '?' ) . ';';
		}
		return $out;
	};
	// Servicios con registro, compuestos como en el módulo.
	$wired = static function ( ErasureRegister $register, ?Closure $cut = null ) use ( $db, $work, $crypto, $release, $unlinker, $chat ): array {
		$full     = new PrivacyStore( $db, $work, $crypto, null, null, $cut ?? static function ( string $identity, array $threads ) use ( $release, $unlinker ): void {
			$release( $identity );
			$unlinker( $threads );
		}, $register );
		$purposes = new PurposeStore( $db, $work, $release, $unlinker, $register );
		return array( $full, $purposes, new EventStore( $db, $work, $crypto, $register ) );
	};
	// La operadora reaplica con las herramientas de privacidad y una dirección sin cuenta (igual que ops/reapply-erasures.php).
	$replay = static function ( PrivacyStore $full, PurposeStore $purposes ): void {
		$erasers = ( new PrivacyEraser( new Retention( $full ) ) )->filter( ( new PrivacyPurposes( new PrivacyJobs( $purposes ) ) )->erasers( array() ) );
		foreach ( $erasers as $eraser ) {
			( $eraser['callback'] )( 'reaplicar-bajas@example.invalid', 1 );
		}
	};
	$reader = static function ( EventStore $store ) use ( $chat, $work ): Closure {
		$process = new ProcessEvent( $chat, $work, static fn(): int => 2, $store->claim( ... ), $store->fresh( ... ), static function (): void {}, static function (): void {}, static function (): void {}, static function (): void {}, static fn(): bool => false );
		return static function ( ChannelEvent $item ) use ( $store, $process ): string {
			$id = $store->record( 'whatsapp', 'proveedor-1', $item->event->event_id, $item->kind, EventCodec::encode( $item ), 'meta_ingest_whatsapp' );
			foreach ( $store->batches( array( $id ) ) as $batch ) {
				$process->handle( $batch );
			}
			return $id;
		};
	};
	$bodies = static fn( array $who ): array => $chat->messages( $who['thread'], 2, 0 );
	$fresh_person = static function () use ( $person, $q, $p ): array {
		$who = $person();
		// La semilla escribe un mensaje ficticio sin cifrar; aquí se necesita leer los reales.
		$q( "DELETE FROM `{$p}messages` WHERE thread_id IN ('{$who['thread']}','{$who['thread2']}')" );
		return $who;
	};

	$real += array(
		'la baja se anota fuera de la base antes de borrar; un corte bloquea exportar y reaplicar conserva lo posterior' => static function () use ( $fresh_person, $book, $path_of, $wired, $reader, $message, $bodies, $mine, $db, $q, $p, $count, $campaigns, $scope ): void {
			$who      = $fresh_person();
			$register = $book();
			list( $broken ) = $wired( $register, static function (): void {
				throw new RuntimeException( 'corte simulado' );
			} );
			list( $full, $purposes, $events ) = $wired( $register );
			$write = $reader( $events );
			$write( $message( $who['subject'], 'viejo-' . $who['customer'], 'Texto antiguo ficticio', time() - 10 ) );
			$mine( $who );
			dat01_throws( static fn() => $broken->erase( $who['email'], 50 ), 'corte simulado', 'corte a mitad' );
			dat01_check( 1 === count( $bodies( $who ) ), 'el corte revierte el borrado' );
			$entry = $register->entries();
			dat01_check( 1 === count( $entry ) && 'completo' === $entry[0]['scope'] && 2 === count( $entry[0]['subjects'] ), 'la baja quedó anotada antes de borrar' );
			$raw = (string) file_get_contents( $path_of() );
			dat01_check( ! str_contains( $raw, $who['email'] ) && ! str_contains( $raw, $who['subject'] ) && ! str_contains( $raw, 'Texto' ) && ! str_contains( $raw, 'example.invalid' ), 'el registro no guarda correo, teléfono ni texto' );
			dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_restore_pending', 'exportar la atención bloqueado' );
			dat01_throws( static fn() => $purposes->export( $who['email'], 'venta', 0, 50 ), 'privacy_restore_pending', 'exportar por finalidad bloqueado' );
			// Después de la baja: un mensaje y una verificación nuevos.
			$write( $message( $who['subject'], 'nuevo-' . $who['customer'], 'Texto posterior ficticio', time() + 2 ) );
			$q( "UPDATE `{$p}identities` SET customer_id={$who['customer']},verified_at=UTC_TIMESTAMP(6) WHERE id='{$who['wa']}'" );
			dat01_check( 1 === $full->reapply(), 'una baja pendiente' );
			$left = $bodies( $who );
			dat01_check( 1 === count( $left ) && 'Texto posterior ficticio' === $left[0]->body, 'solo queda el mensaje posterior' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE id='{$who['wa']}' AND customer_id={$who['customer']} AND verified_at IS NOT NULL" ), 'la verificación posterior se conserva' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE id='{$who['ig']}' AND customer_id IS NOT NULL" ), 'la identidad no reverificada queda sin cuenta' );
			dat01_check( 0 === $full->reapply(), 'reaplicar otra vez no hace nada' );
			$full->export( $who['email'], 0, 50 );
		},
		'copia restaurada anterior al evento: exportar bloqueado, el hecho reinyectado no vuelve y reaplicar dos veces da lo mismo' => static function () use ( $fresh_person, $book, $wired, $reader, $replay, $backup, $restore, $state, $message, $bodies, $mine, $db, $p, $count, $chat, $q ): void {
			$who = $fresh_person();
			$sid = bin2hex( random_bytes( 16 ) );
			$web = $chat->identity( new Identity( 'web', 'bsc-web', $sid ) );
			$chat->thread( $web->id, 2 );
			$q( "UPDATE `{$p}identities` SET customer_id={$who['customer']},verified_at=UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE WHERE id='{$web->id}'" );
			$q( "INSERT INTO `{$p}web_sessions` (sid,gen,prev_until,rotated_at,created_at,expires_at,revoked,out_seq) VALUES ('{$sid}',1,0," . time() . ',' . time() . ',' . ( time() + 3600 ) . ',0,1)' );
			$q( "INSERT INTO `{$p}web_outbox` (sid,seq,body_cipher,created_at) VALUES ('{$sid}',1,'respuesta'," . ( time() - 20 ) . ')' );
			$GLOBALS['dat01_web'] = $web->id;
			$register = $book();
			list( $full, $purposes, $events ) = $wired( $register );
			$write = $reader( $events );
			$backup(); // Copia ANTERIOR al evento.
			$old = $message( $who['subject'], 'antes-' . $who['customer'], 'Texto que debe desaparecer', time() - 10 );
			$write( $old );
			dat01_check( 1 === count( $bodies( $who ) ), 'semilla: el evento se procesó' );
			$backup_after = $state();
			$mine_ids = array( $who['wa'], $who['ig'], $web->id );
			$full->erase( $who['email'], 50 );
			dat01_check( 0 === count( $bodies( $who ) ), 'borrado' );
			$restore();
			dat01_check( $backup_after !== $state(), 'la copia es otra' );
			dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_restore_pending', 'la copia restaurada no exporta' );
			dat01_throws( static fn() => $purposes->export( $who['email'], 'analitica', 0, 50 ), 'privacy_restore_pending', 'ni por finalidad' );
			// El proveedor reintenta el mismo evento antes de reaplicar.
			$id = $write( $old );
			dat01_check( 0 === count( $bodies( $who ) ), 'el hecho anterior a la baja recreó el mensaje' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id='{$id}' AND state='processed' AND payload_cipher IS NULL AND thread_id IS NULL" ), 'se da por procesado sin contenido' );
			$replay( $full, $purposes );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE id IN ('" . implode( "','", $mine_ids ) . "') AND customer_id IS NOT NULL" ), 'sin vínculos' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}web_outbox` WHERE sid='{$sid}'" ) && 1 === $count( "SELECT COUNT(*) FROM `{$p}web_sessions` WHERE sid='{$sid}' AND revoked=1" ), 'la pestaña antigua no recupera nada' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state IN ('pending','scheduled')" ), 'no restaura campañas' );
			dat01_check( array() === $full->export( $who['email'], 0, 50 ), 'ya exporta, sin nada' );
			$once = $state();
			$replay( $full, $purposes );
			dat01_check( $once === $state(), 'reaplicar dos veces da lo mismo' );
		},
		'copia anterior a la identidad: el evento reinyectado no crea identidad ni mensaje y lo posterior sí entra' => static function () use ( $book, $wired, $reader, $backup, $restore, $message, $fresh_person, $mine, $p, $count, $chat, $crypto ): void {
			$subject  = '57300' . random_int( 1000000, 9999999 );
			$register = $book();
			list( $full, , $events ) = $wired( $register );
			$write = $reader( $events );
			$backup(); // Antes de que la persona exista.
			$who = $fresh_person();
			$old = $message( $who['subject'], 'primero-' . $who['customer'], 'Primer texto ficticio', time() - 10 );
			$write( $old );
			$mine( $who );
			$full->erase( $who['email'], 50 );
			$restore();
			$known = static fn(): int => $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE id IN ('{$who['wa']}','{$who['ig']}')" );
			dat01_check( 0 === $known(), 'la copia no tiene la identidad' );
			$before = $count( "SELECT COUNT(*) FROM `{$p}identities`" );
			$write( $old );
			dat01_check( $before === $count( "SELECT COUNT(*) FROM `{$p}identities`" ), 'el reintento creó una identidad' );
			$write( $message( $who['subject'], 'despues-' . $who['customer'], 'Vuelvo a escribir', time() + 2 ) );
			dat01_check( $before + 1 === $count( "SELECT COUNT(*) FROM `{$p}identities`" ), 'un mensaje posterior sí entra' );
			dat01_check( 1 === $full->reapply(), 'reaplicar la baja' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id INNER JOIN `{$p}identities` i ON i.id=t.identity_id WHERE i.subject_key=UNHEX('" . bin2hex( $crypto->fingerprint( $who['subject'], 'subject:whatsapp:' . bin2hex( $crypto->fingerprint( 'proveedor-1', 'account:whatsapp' ) ) ) ) . "')" ), 'y reaplicar no lo borra' );
		},
		'copia restaurada: las bajas por finalidad y el retiro de vínculos se repiten' => static function () use ( $fresh_person, $book, $wired, $replay, $backup, $restore, $state, $mine, $db, $p, $count ): void {
			$who      = $fresh_person();
			$other    = $fresh_person();
			$register = $book();
			list( $full, $purposes ) = $wired( $register );
			$backup();
			$mine( $who );
			$jobs = new PrivacyJobs( $purposes );
			$jobs->erase( $who['email'], 'seguimiento', 1 );
			$jobs->erase( $who['email'], 'venta', 1 );
			$jobs->erase( $who['email'], 'analitica', 1 );
			$mine( $other );
			$jobs->unlink( $other['email'] );
			dat01_check( array( 'seguimiento', 'venta', 'analitica', 'vinculo' ) === array_column( $register->entries(), 'scope' ), 'cada operación anotada con su finalidad' );
			$restore();
			dat01_throws( static fn() => $jobs->export( $who['email'], 'seguimiento', 1 ), 'privacy_restore_pending', 'exportar bloqueado' );
			$replay( $full, $purposes );
			dat01_check( 'withdrawn' === $db->get_var( "SELECT decision FROM `{$p}consents` WHERE identity_id='{$who['wa']}' AND purpose='marketing' ORDER BY version DESC LIMIT 1" ), 'la baja comercial vuelve' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}campaign_members` WHERE identity_id='{$who['wa']}' AND state IN ('pending','scheduled')" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}carts` WHERE id='{$who['open']}'" ), 'sin campaña ni carrito abierto' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}orders` WHERE order_id={$who['order']}" ), 'el pedido se conserva' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$other['customer']}" ), 'el retiro de vínculos vuelve' );
			$once = $state();
			$replay( $full, $purposes );
			dat01_check( $once === $state(), 'reaplicar dos veces da lo mismo' );
		},
		'quien vuelve tras la baja conserva lo que no tiene fecha (reposición y rutina) al reaplicar; quien no vuelve lo pierde' => static function () use ( $fresh_person, $book, $wired, $reader, $message, $mine, $db, $work, $q, $p, $count, $release, $unlinker ): void {
			$undated = static fn( array $who ): array => array(
				$count( "SELECT COUNT(*) FROM `{$p}restock` WHERE identity_id='{$who['wa']}'" ),
				$count( "SELECT COUNT(*) FROM `{$p}prefs` WHERE identity_id='{$who['wa']}'" ),
			);
			$routine = static function ( array $who ) use ( $q, $p ): void {
				$q( "INSERT INTO `{$p}prefs` (identity_id,customer_id,profile_cipher,revision) VALUES ('{$who['wa']}',{$who['customer']},'rutina',1)" );
			};
			// Baja completa interrumpida: anotada y sin aplicar. La persona vuelve por una de las dos vías, o no vuelve.
			$register = $book();
			list( $broken ) = $wired( $register, static function (): void {
				throw new RuntimeException( 'corte simulado' );
			} );
			list( $full, , $events ) = $wired( $register );
			$write  = $reader( $events );
			$people = array();
			foreach ( array( 'escribe', 'verifica', 'ausente' ) as $way ) {
				$who = $fresh_person();
				$routine( $who );
				$mine( $who );
				dat01_check( array( 1, 1 ) === $undated( $who ), 'semilla: reposición y rutina' );
				dat01_throws( static fn() => $broken->erase( $who['email'], 50 ), 'corte simulado', 'baja anotada y sin aplicar: ' . $way );
				$people[ $way ] = $who;
			}
			$write( $message( $people['escribe']['subject'], 'vuelve-' . $people['escribe']['customer'], 'Vuelvo a escribir', time() + 2 ) );
			$q( "UPDATE `{$p}identities` SET verified_at=UTC_TIMESTAMP(6) + INTERVAL 2 SECOND WHERE id='{$people['verifica']['wa']}'" );
			dat01_check( 3 === $full->reapply(), 'tres bajas pendientes' );
			dat01_check( array( 1, 1 ) === $undated( $people['escribe'] ), 'quien volvió a escribir conserva reposición y rutina: ' . json_encode( $undated( $people['escribe'] ) ) );
			dat01_check( array( 1, 1 ) === $undated( $people['verifica'] ), 'quien volvió a verificarse conserva reposición y rutina: ' . json_encode( $undated( $people['verifica'] ) ) );
			dat01_check( array( 0, 0 ) === $undated( $people['ausente'] ), 'quien no volvió las pierde: ' . json_encode( $undated( $people['ausente'] ) ) );

			// Lo mismo con la baja de seguimiento comercial, que solo toca la reposición.
			$register = $book();
			list( , $purposes, $events ) = $wired( $register );
			$cut    = new PurposeStore( $db, $work, static function (): int {
				throw new RuntimeException( 'corte simulado' );
			}, $unlinker, $register );
			$write  = $reader( $events );
			$people = array();
			foreach ( array( 'escribe', 'ausente' ) as $way ) {
				$who = $fresh_person();
				$mine( $who );
				dat01_throws( static fn() => ( new PrivacyJobs( $cut ) )->erase( $who['email'], 'seguimiento', 1 ), 'corte simulado', 'seguimiento anotado y sin aplicar: ' . $way );
				$people[ $way ] = $who;
			}
			$write( $message( $people['escribe']['subject'], 'vuelve-s-' . $people['escribe']['customer'], 'Vuelvo a escribir', time() + 2 ) );
			dat01_check( 2 === $purposes->reapply(), 'dos bajas de seguimiento pendientes' );
			dat01_check( 1 === $undated( $people['escribe'] )[0], 'quien volvió conserva el aviso de reposición' );
			dat01_check( 0 === $undated( $people['ausente'] )[0], 'quien no volvió lo pierde' );
		},
		'adjuntos: la referencia y el pie de una foto no reaparecen al restaurar, reintentar y reaplicar' => static function () use ( $fresh_person, $book, $wired, $reader, $replay, $backup, $restore, $mine, $db, $p, $count, $crypto ): void {
			$who      = $fresh_person();
			$register = $book();
			list( $full, $purposes, $events ) = $wired( $register );
			$write = $reader( $events );
			$photo = static function ( string $tag, string $media ) use ( $who ): ChannelEvent {
				return new ChannelEvent( new InboundEvent( 'whatsapp', 'proveedor-1', $who['subject'], $tag . $who['customer'], $tag . $who['customer'], new DateTimeImmutable( '@' . ( time() - 10 ) ) ), 'message.image', 'Pie de foto ficticio ' . $media, false, true, array( 'image_ref' => $media, 'image_mime' => 'image/jpeg' ) );
			};
			/** Cuántos eventos guardan todavía, descifrados, la referencia o el pie de alguna de las fotos. */
			$holding = static function () use ( $db, $p, $crypto ): int {
				$found = 0;
				foreach ( $db->get_results( "SELECT HEX(dedupe_key) AS k,payload_cipher FROM `{$p}events` WHERE payload_cipher IS NOT NULL" ) as $row ) {
					try {
						$plain = $crypto->decrypt( $row['payload_cipher'], 'event:' . strtolower( $row['k'] ) );
					} catch ( Throwable ) {
						continue;
					}
					$found += str_contains( $plain, '900100200' ) || str_contains( $plain, '900100300' ) ? 1 : 0;
				}
				return $found;
			};
			$done = $photo( 'foto-', '900100200' );
			$write( $done );
			// Una segunda foto queda recibida y sin procesar: todavía no tiene conversación.
			$waiting = $events->record( 'whatsapp', 'proveedor-1', 'espera-' . $who['customer'], 'message.image', EventCodec::encode( $photo( 'espera-', '900100300' ) ), 'meta_ingest_whatsapp' );
			dat01_check( 2 === $holding() && '' !== $waiting, 'semilla: dos fotos con su referencia guardada' );
			$backup();
			$mine( $who );
			$full->erase( $who['email'], 50 );
			dat01_check( 0 === $holding(), 'el borrado quita las dos referencias' );
			$restore();
			dat01_check( 2 === $holding(), 'la copia las trae de vuelta' );
			$replay( $full, $purposes );
			dat01_check( 0 === $holding(), 'reaplicar las vuelve a quitar' );
			$write( $done );
			dat01_check( 0 === $holding() && 0 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ), 'el reintento de la foto no recrea adjunto ni mensaje' );
		},
		'registro perdido, dañado o sin permiso de escritura: no se exporta ni se borra a ciegas' => static function () use ( $fresh_person, $book, $path_of, $wired, $mine, $db, $p, $count, $work, $crypto ): void {
			$who      = $fresh_person();
			$register = $book();
			list( $full ) = $wired( $register );
			$mine( $who );
			$lost = new PrivacyStore( $db, $work, $crypto, null, null, null, new ErasureRegister( sys_get_temp_dir() . '/dat01-sin-carpeta/' . bin2hex( random_bytes( 4 ) ) . '/bajas.jsonl' ) );
			dat01_throws( static fn() => $lost->erase( $who['email'], 50 ), 'privacy_register_unwritable', 'sin poder anotar no se borra' );
			dat01_check( 2 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$who['customer']}" ), 'nada cambió' );
			dat01_throws( static fn() => new ErasureRegister( 'bajas.jsonl' ), 'privacy_register_path', 'ruta relativa' );
			dat01_throws( static fn() => new ErasureRegister( ABSPATH . 'bajas.jsonl' ), 'privacy_register_path', 'dentro de la raíz web' );
			$full->erase( $who['email'], 50 );
			$path = $path_of();
			$good = (string) file_get_contents( $path );
			$add = static fn( ErasureRegister $book ): string => $book->append( 'venta', '2026-01-01 00:00:00.000000', 1, array() );
			$other = $fresh_person();
			$mine( $other );
			$kept = static fn(): int => $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$other['customer']}" );
			foreach ( array( 'línea cortada' => $good . '{"ref":"incompleta', 'archivo vacío' => '' ) as $case => $broken ) {
				file_put_contents( $path, $broken );
				dat01_check( ( '' === $broken ? 0 : 1 ) === count( $register->entries() ), $case . ': la recepción lee las líneas completas' );
				dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_register_corrupt', $case . ': no se exporta' );
				dat01_throws( static fn() => $add( $register ), 'privacy_register_corrupt', $case . ': no se anota encima' );
				dat01_throws( static fn() => $full->erase( $other['email'], 50 ), 'privacy_register_corrupt', $case . ': no se borra' );
				dat01_check( $broken === file_get_contents( $path ) && 2 === $kept(), $case . ': ni el archivo ni los datos cambian' );
			}
			// Escritura propia que falla a la mitad (disco lleno): el archivo vuelve a como estaba y el reintento entra.
			$new  = new ErasureRegister( $path . '.nuevo' );
			file_put_contents( $path, $good );
			$GLOBALS['dat01_short_write'] = true;
			try {
				dat01_throws( static fn() => $add( $register ), 'privacy_register_unwritable', 'escritura a medias' );
				dat01_throws( static fn() => $add( $new ), 'privacy_register_unwritable', 'primera escritura a medias' );
			} finally {
				unset( $GLOBALS['dat01_short_write'] );
			}
			clearstatcache();
			dat01_check( $good === file_get_contents( $path ), 'no queda fragmento' );
			dat01_check( ! file_exists( $path . '.nuevo' ), 'el primer uso fallido no deja un archivo vacío' );
			$add( $register );
			$add( $new );
			dat01_check( 2 === count( $register->entries() ) && 1 === count( $new->entries() ), 'el reintento anota' );
			unlink( $path . '.nuevo' );
			unlink( $path );
			dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_register_missing', 'registro perdido' );
			file_put_contents( $path, "no es json\n" . $good );
			dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_register_corrupt', 'registro dañado' );
		},
		'un evento ajeno ilegible no impide el borrado: queda igual y se informa cuántos hay sin revisar' => static function () use ( $person, $full, $mine, $db, $work, $p, $count, $message, $receive ): void {
			$who   = $person();
			$other = $person();
			$own   = $receive( $message( $who['subject'], 'propio-' . $who['customer'], 'Texto ficticio propio', time() - 5 ) );
			// Mismo secreto de huellas, pero cifrado con una versión de clave que este sitio ya no tiene.
			$lost   = new EventStore( $db, $work, new Encryption( 'v0', array( 'v0' => str_repeat( 'f', 32 ) ), str_repeat( 'h', 32 ) ) );
			$item   = $message( $other['subject'], 'ilegible-' . $other['customer'], 'Texto ficticio ajeno', time() - 5 );
			$locked = $lost->record( 'whatsapp', 'proveedor-1', $item->event->event_id, $item->kind, EventCodec::encode( $item ), 'meta_ingest_whatsapp' );
			// Y uno que se descifra pero no se puede interpretar.
			$garbled = ( new EventStore( $db, $work, new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) ) ) )->record( 'whatsapp', 'proveedor-1', 'roto-' . $other['customer'], 'message.text', 'no es json', 'meta_ingest_whatsapp' );
			$print   = static fn(): string => json_encode( array( $db->get_results( "SELECT id,state,MD5(payload_cipher) AS body FROM `{$p}events` WHERE id IN ('{$locked}','{$garbled}') ORDER BY id" ), $db->get_results( "SELECT state,version FROM `{$p}jobs` WHERE ref_id IN ('{$locked}','{$garbled}') ORDER BY ref_id" ) ) );
			$before  = $print();
			$mine( $who );
			$out = ( new PrivacyEraser( new Retention( $full() ) ) )->erase( $who['email'], 1 );
			dat01_check( $out['done'] && $out['items_removed'], 'el borrado termina' );
			dat01_check( 0 === $count( "SELECT COUNT(*) FROM `{$p}messages` WHERE thread_id='{$who['thread']}'" ) && 0 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$who['customer']}" ), 'la titular queda borrada' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id='{$own}' AND payload_cipher IS NULL" ), 'su evento legible se limpia' );
			dat01_check( $before === $print(), 'los eventos ilegibles no cambian' );
			dat01_check( 2 === count( $out['messages'] ) && str_contains( $out['messages'][1], 'Sin revisar: 2' ) && ! str_contains( $out['messages'][1], $other['subject'] ), 'se informa el conteo sin datos personales: ' . json_encode( $out['messages'] ) );
			$db->query( "DELETE FROM `{$p}jobs` WHERE ref_id IN ('{$locked}','{$garbled}')" );
			$db->query( "DELETE FROM `{$p}events` WHERE id IN ('{$locked}','{$garbled}')" );
		},
		'un fallo de lectura detiene la baja y no la marca como aplicada' => static function () use ( $fresh_person, $book, $q, $link, $prefix, $crypto, $chat, $p, $count ): void {
			$who = $fresh_person();
			$sid = bin2hex( random_bytes( 16 ) );
			$web = $chat->identity( new Identity( 'web', 'bsc-web', $sid ) );
			$q( "UPDATE `{$p}identities` SET customer_id={$who['customer']},verified_at=UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE WHERE id='{$web->id}'" );
			$q( "INSERT INTO `{$p}web_sessions` (sid,gen,prev_until,rotated_at,created_at,expires_at,revoked,out_seq) VALUES ('{$sid}',1,0," . time() . ',' . time() . ',' . ( time() + 3600 ) . ',0,1)' );
			$register = $book();
			$skin = new class() implements BSC\Chat\Ports\SkinProfileStore {
				public function read( array $scope ): ?array {
					return null;
				}
				public function save( array $scope, int $revision, BSC\Chat\Domain\Loyalty\SkinProfile $profile, string $policy ): ?int {
					return null;
				}
				public function withdraw( array $scope ): ?int {
					return null;
				}
				public function export_customer( int $customer ): ?array {
					return null;
				}
				public function erase_customer( int $customer ): int {
					return 0;
				}
			};
			// La base falla al leer lo que contiene `$needle`, a partir de la lectura `$from`.
			$broken = static function ( string $needle, int $from ) use ( $link, $prefix, $crypto, $register, $skin ): PrivacyStore {
				$failing         = new Dat01FailingDb( $link, $prefix );
				$failing->needle = $needle;
				$failing->from   = $from;
				return new PrivacyStore( $failing, new UnitOfWork( $failing ), $crypto, $skin, null, null, $register );
			};
			$applied = static fn(): int => $count( "SELECT COUNT(*) FROM `{$p}events` WHERE kind='privacy.erasure'" );
			// Las tres primeras lecturas de huellas anotan la baja; la cuarta es la del canal al borrar la primera identidad.
			dat01_throws( static fn() => $broken( 'SELECT channel,HEX(account_key)', 4 )->erase( $who['email'], 50 ), 'privacy_read_failed', 'canal ilegible' );
			dat01_check( 0 === $applied() && 1 === $count( "SELECT COUNT(*) FROM `{$p}web_sessions` WHERE sid='{$sid}' AND revoked=0" ), 'la baja queda pendiente y nada a medias' );
			dat01_throws( static fn() => $broken( 'FROM `' . $p . 'skin_profile`', 1 )->reapply(), 'privacy_read_failed', 'perfil de piel ilegible' );
			dat01_check( 0 === $applied(), 'sigue pendiente' );
		},
		// Debe ser el último caso: la constante vale para todo el proceso.
		'un registro con ruta inválida no detiene la recepción; el proceso y la privacidad fallan a la vista' => static function () use ( $person, $db, $work, $crypto, $chat, $p, $count, $message, $mine ): void {
			$who = $person();
			define( 'BSC_CHAT_ERASURE_REGISTER', 'ruta-relativa.jsonl' );
			$events = new EventStore( $db, $work, $crypto );
			$item   = $message( $who['subject'], 'ruta-' . $who['customer'], 'Texto ficticio en espera', time() - 5 );
			$id     = $events->record( 'whatsapp', 'proveedor-1', $item->event->event_id, $item->kind, EventCodec::encode( $item ), 'meta_ingest_whatsapp' );
			$process = new ProcessEvent( $chat, $work, static fn(): int => 2, $events->claim( ... ), $events->fresh( ... ), static function (): void {}, static function (): void {}, static function (): void {}, static function (): void {}, static fn(): bool => false );
			dat01_throws( static function () use ( $events, $process, $id ): void {
				foreach ( $events->batches( array( $id ) ) as $batch ) {
					$process->handle( $batch );
				}
			}, 'privacy_register_path', 'procesar' );
			dat01_check( 1 === $count( "SELECT COUNT(*) FROM `{$p}events` WHERE id='{$id}' AND state='pending' AND payload_cipher IS NOT NULL" ), 'el mensaje sigue guardado y pendiente' );
			$mine( $who );
			// Los almacenes se construyen (las herramientas se registran en WordPress) y fallan al usarse, sin borrar nada.
			$full     = new PrivacyStore( $db, $work, $crypto );
			$purposes = new PurposeStore( $db, $work );
			dat01_throws( static fn() => $full->erase( $who['email'], 50 ), 'privacy_register_path', 'borrar atención' );
			dat01_throws( static fn() => $purposes->erase( $who['email'], 'venta', 0, 50 ), 'privacy_register_path', 'borrar venta' );
			dat01_throws( static fn() => $full->export( $who['email'], 0, 50 ), 'privacy_register_path', 'exportar' );
			dat01_check( 2 === $count( "SELECT COUNT(*) FROM `{$p}identities` WHERE customer_id={$who['customer']}" ), 'nada cambió' );
		},
	);
	$run( $real, 'mysql' );
	if ( $failed > 0 ) {
		$exit = 1;
	}
} catch ( Throwable $error ) {
	echo 'DAT01 FALLÓ: ' . $error->getMessage() . "\n";
	$exit = 1;
} finally {
	$tables = $db->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	foreach ( $tables as $table ) {
		$db->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
	foreach ( $books as $path ) {
		is_file( $path ) && unlink( $path );
	}
	$left = (string) $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" );
	if ( '0' !== $left ) {
		echo "DAT01: quedaron {$left} tablas con el prefijo {$prefix}\n";
		$exit = 1;
	}
}
if ( 0 === $exit ) {
	echo "DAT01 MySQL OK\nDAT01 OK\n";
} else {
	echo "DAT01 FALLÓ ({$failed})\n";
}
exit( $exit );

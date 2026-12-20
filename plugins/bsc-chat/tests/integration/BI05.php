<?php
/**
 * BI05: origen de compra por anuncio, sesión y episodio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\RecordReferral;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Infrastructure\Meta\ReferralCodec;
use BSC\Chat\Ports\AnalyticsStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi05( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI05 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/**
 * Ejecuta algo que debe lanzar la excepción indicada.
 *
 * @param string   $class Clase esperada.
 * @param callable $run Operación.
 */
function raises_bi05( string $class, callable $run ): bool {
	try {
		$run();
	} catch ( Throwable $error ) {
		return $error instanceof $class;
	}
	return false;
}

/** Almacén en memoria con la semántica del real: toques inmutables y crédito reemplazable. */
class Bi05Store implements AnalyticsStore {
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();
	public int $writes = 0;

	public function put( string $table, array $fact ): void {
		$key = 'order_credit' === $table ? $fact['order_id'] . ':' . $fact['model_version'] : (string) ( $fact['touch_key'] ?? $fact['id'] ?? '' );
		if ( 'order_credit' !== $table && isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		++$this->writes;
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$out = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( null !== $episode_id && ( $row['episode_id'] ?? $row['id'] ?? null ) !== $episode_id ) {
				continue;
			}
			if ( null !== $model_version && ( $row['model_version'] ?? null ) !== $model_version ) {
				continue;
			}
			unset( $row['touch_key'], $row['session_key'], $row['receipt_ref'] );
			$out[] = $row;
		}
		return $out;
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}
}

/**
 * Arma la operación sobre un almacén.
 *
 * @param AnalyticsStore $store Almacén.
 * @param list<string>   $accounts Cuentas permitidas.
 */
function link_bi05( AnalyticsStore $store, array $accounts = array( '10987654321', 'ig_acc-1' ) ): LinkOrder {
	$reader = new TouchReader( $store );
	return new LinkOrder( $store, new AttributionPolicy( $accounts ), $reader->for_episode( ... ), $reader->episode( ... ), $reader->credits( ... ) );
}

/**
 * Hecho de toque con los campos del almacén.
 *
 * @param array<string,mixed> $over Sustituciones.
 * @return array<string,mixed>
 */
function touch_bi05( string $episode, string $at, array $over = array() ): array {
	$base = array(
		'touch_key'     => hash( 'sha256', $episode . $at . json_encode( $over ) ),
		'episode_id'    => $episode,
		'evidence'      => 'referral',
		'account_id'    => '10987654321',
		'ad_id'         => '111',
		'campaign_code' => null,
		'occurred_at'   => $at,
		'expires_at'    => '2027-03-01 00:00:00.000000',
	);
	return array_merge( $base, $over );
}

$e1   = '11111111-1111-4111-8111-111111111111';
$e2   = '22222222-2222-4222-8222-222222222222';
$e3   = '33333333-3333-4333-8333-333333333333';
$paid = '2026-12-10 12:00:00.000000';

/**
 * Siembra un episodio comercial.
 *
 * @param Bi05Store $store Almacén.
 * @param string    $id Episodio.
 * @param string    $purpose Propósito.
 */
function episode_bi05( AnalyticsStore $store, string $id, string $purpose = 'purchase' ): void {
	$store->put(
		'episodes',
		array(
			'id'         => $id,
			'thread_id'  => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
			'channel'    => 'whatsapp',
			'purpose'    => $purpose,
			'started_at' => '2026-12-09 10:00:00.000000',
			'expires_at' => '2027-03-01 00:00:00.000000',
		)
	);
}

$credit = static function ( AnalyticsStore $store, int $order ): ?array {
	foreach ( $store->read( 'order_credit', '1000-01-01 00:00:00.000000', '9999-12-31 23:59:59.999999', null, null, AttributionPolicy::MODEL ) as $row ) {
		if ( (int) $row['order_id'] === $order ) {
			return $row;
		}
	}
	return null;
};

// 1. WhatsApp con referencia verificable y sin ctwa_clid conserva el anuncio. Parte del flujo real de MKT03.
$wa_ad = array(
	'source_type' => 'ad',
	'source_id'   => '120210000000001',
	'source_url'  => 'https://fb.me/abc?email=ana@example.com',
	'headline'    => 'Sérum para Ana',
);
$origin = ReferralCodec::decode( $wa_ad );
$store  = new Bi05Store();
episode_bi05( $store, $e1 );
$at = new DateTimeImmutable( '2026-12-09 10:00:00.500000', new DateTimeZone( 'UTC' ) );
check_bi05( true === ( new RecordReferral( $store ) )->record( $e1, 'whatsapp', '10987654321', $origin['source_type'], $origin['ad_id'], $origin['campaign_id'], $at ), 'MKT03 registra el toque' );
$link = link_bi05( $store );
$res  = $link->link( 5001, $paid, $e1 );
check_bi05( 'credited' === $res['outcome'] && '120210000000001' === $res['ad'], 'WhatsApp sin ctwa_clid conserva el anuncio' );
$row = $credit( $store, 5001 );
check_bi05( 'referral' === $row['evidence'] && $e1 === $row['episode_id'] && $paid === $row['assigned_at'] && '2027-03-10 12:00:00.000000' === $row['expires_at'], 'crédito de referencia con fecha de pago' );
check_bi05( array( 'order_id', 'model_version', 'episode_id', 'touch_id', 'evidence', 'assigned_at', 'expires_at' ) === array_keys( $row ), 'solo campos de order_credit' );
check_bi05( ! str_contains( json_encode( $store->rows ), 'example.com' ) && ! str_contains( json_encode( $store->rows ), 'Ana' ), 'sin datos personales almacenados' );

// 2. Idempotencia: repetir no cambia la fila.
$before = $store->rows['order_credit'];
$link->link( 5001, $paid, $e1 );
check_bi05( $before === $store->rows['order_credit'] && 1 === count( $store->rows['order_credit'] ), 'repetir es idempotente' );

// 3. Instagram asociado al carrito (episodio) mantiene la fuente permitida.
episode_bi05( $store, $e2 );
$ig = ReferralCodec::decode( array( 'ad_id' => '222', 'campaign_id' => '9' ) );
( new RecordReferral( $store ) )->record( $e2, 'instagram', 'ig_acc-1', $ig['source_type'], $ig['ad_id'], $ig['campaign_id'], $at );
$res = $link->link( 5002, $paid, $e2 );
check_bi05( 'credited' === $res['outcome'] && '222' === $res['ad'] && 'referral' === $credit( $store, 5002 )['evidence'], 'Instagram con anuncio permitido' );

// 4. Último contacto gana, asistencias sin crédito, desempate estable.
$multi = new Bi05Store();
episode_bi05( $multi, $e3 );
$multi->put( 'touches', touch_bi05( $e3, '2026-12-08 10:00:00.000000', array( 'ad_id' => '300' ) ) );
$multi->put( 'touches', touch_bi05( $e3, '2026-12-09 10:00:00.000000', array( 'ad_id' => '500' ) ) );
$multi->put( 'touches', touch_bi05( $e3, '2026-12-09 10:00:00.000000', array( 'ad_id' => '400', 'account_id' => 'ig_acc-1' ) ) );
$res = link_bi05( $multi )->link( 5003, $paid, $e3 );
check_bi05( '400' === $res['ad'] && array( '300', '500' ) === $res['assists'], 'último contacto, empate por clave estable, asistencias' );
$policy = new AttributionPolicy( array( '10987654321', 'ig_acc-1' ) );
$all    = $policy->assign( array( 'order_id' => 1, 'paid_at' => $paid, 'episode_id' => $e3 ), array( 'id' => $e3, 'purpose' => 'purchase' ), $multi->read( 'touches', 'a', 'b' ) );
check_bi05( '300' === $all['first_ad'], 'primera fuente conservada' );

// 5. Clic de sesión con UTM y QR ligado al episodio.
$session = str_repeat( 'ab', 32 );
$click   = $policy->click( $e3, $session, array( 'utm_source' => 'Instagram', 'utm_campaign' => 'Navidad', 'utm_content' => 'https://x.co/?email=a@b.co', 'email' => 'ana@example.com' ), null, '600', '2026-12-09 11:00:00.000000' );
check_bi05( 'navidad' === $click['campaign_code'] && 'session' === $click['evidence'] && '600' === $click['ad_id'] && array_keys( $click ) === array( 'touch_key', 'episode_id', 'session_key', 'evidence', 'account_id', 'ad_id', 'campaign_code', 'occurred_at', 'expires_at' ), 'UTM normalizado' );
check_bi05( array( 'utm_source' => 'instagram', 'utm_campaign' => 'navidad' ) === AttributionPolicy::utm( array( 'utm_source' => 'Instagram', 'utm_campaign' => 'Navidad', 'utm_content' => 'https://x.co/?email=a@b.co', 'email' => 'ana@example.com', 'ctwa_clid' => 'Af1' ) ), 'URL, correo y clics fuera de UTM' );
$qr = $policy->click( $e3, $session, array(), 'Vitrina-1', null, '2026-12-09 11:00:00.000000' );
check_bi05( 'qr-vitrina-1' === $qr['campaign_code'] && null === $qr['ad_id'], 'QR sin anuncio queda con código' );
check_bi05( null === $policy->click( $e3, $session, array( 'utm_content' => 'texto libre' ), null, null, $paid ), 'sin etiqueta admisible no hay toque' );
check_bi05( null === $policy->click( 'no-uuid', $session, array( 'utm_campaign' => 'x' ), null, null, $paid ), 'episodio inválido en clic' );
$multi->put( 'touches', $click );
$res = link_bi05( $multi )->link( 5004, $paid, $e3 );
check_bi05( '600' === $res['ad'] && 'session' === $credit( $multi, 5004 )['evidence'], 'clic de sesión con anuncio declarado gana por ser el último' );
// Solo etiqueta de campaña (QR) sin anuncio: sin atribuir.
$qr_only = new Bi05Store();
episode_bi05( $qr_only, $e1 );
$qr_only->put( 'touches', $policy->click( $e1, $session, array(), 'mesa', null, '2026-12-09 11:00:00.000000' ) );
$res = link_bi05( $qr_only )->link( 5005, $paid, $e1 );
check_bi05( 'unattributed' === $res['outcome'] && 'unknown' === $credit( $qr_only, 5005 )['evidence'] && null === $credit( $qr_only, 5005 )['touch_id'], 'etiqueta ambigua se marca sin atribuir' );

// 6. Adversos de vínculo y vigencia.
$adv = static function ( array $touch, string $expected, string $label, string $purpose = 'purchase', array $accounts = array( '10987654321', 'ig_acc-1' ) ) use ( $e1, $paid ): void {
	$store = new Bi05Store();
	episode_bi05( $store, $e1, $purpose );
	if ( $touch ) {
		$store->put( 'touches', $touch );
	}
	$res = link_bi05( $store, $accounts )->link( 9, $paid, $e1 );
	check_bi05( $expected === $res['outcome'] && ( 'credited' === $expected || null === $res['ad'] ), $label . ' => ' . $res['outcome'] );
	$row = $store->read( 'order_credit', '1000-01-01 00:00:00.000000', '9999-12-31 23:59:59.999999', null, null, AttributionPolicy::MODEL )[0] ?? null;
	check_bi05( 'credited' === $expected || ( null !== $row && 'unknown' === $row['evidence'] && null === $row['touch_id'] ), $label . ': marcado unknown' );
};
$adv( array(), 'lost', 'sin toques es origen perdido' );
$adv( touch_bi05( $e2, '2026-12-09 10:00:00.000000' ), 'lost', 'toque de otro episodio no vincula' );
$adv( touch_bi05( $e1, '2026-12-02 11:59:59.000000' ), 'unattributed', 'fuera de la ventana de 7 días' );
$adv( touch_bi05( $e1, '2026-12-03 12:00:00.000000' ), 'credited', 'justo en el borde de 7 días' );
$adv( touch_bi05( $e1, '2026-12-10 12:00:00.000001' ), 'unattributed', 'toque posterior al pago' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'expires_at' => '2026-12-10 12:00:00.000000' ) ), 'unattributed', 'toque vencido al pagar' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'account_id' => '555' ) ), 'unattributed', 'cuenta no autorizada' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'evidence' => 'session', 'account_id' => '555' ) ), 'unattributed', 'clic de sesión con cuenta ajena' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'evidence' => 'session', 'account_id' => null ) ), 'credited', 'clic de sesión con anuncio declarado' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'account_id' => null ) ), 'unattributed', 'referencia sin cuenta' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000' ), 'unattributed', 'sin cuentas autorizadas', 'purchase', array() );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000' ), 'unattributed', 'propósito de soporte', 'support' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'ad_id' => null, 'campaign_code' => 'navidad' ) ), 'unattributed', 'campaña sin anuncio' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'evidence' => 'direct' ) ), 'unattributed', 'visita directa' );
$adv( touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'ad_id' => '0' ) ), 'unattributed', 'anuncio inválido' );

// La regla no confía en el lector: un toque ajeno en la lista tampoco vincula.
$mixed = $policy->assign( array( 'order_id' => 1, 'paid_at' => $paid, 'episode_id' => $e1 ), array( 'id' => $e1, 'purpose' => 'purchase' ), array( touch_bi05( $e2, '2026-12-09 10:00:00.000000' ) ) );
check_bi05( 'lost' === $mixed['outcome'] && null === $mixed['ad'], 'toque de otro episodio en la lista no vincula' );

// Episodio ausente (purgado o inexistente).
$empty = new Bi05Store();
$empty->put( 'touches', touch_bi05( $e1, '2026-12-09 10:00:00.000000' ) );
check_bi05( 'lost' === link_bi05( $empty )->link( 7, $paid, $e1 )['outcome'], 'sin episodio no se atribuye' );

// No vincular por nombre, IP, teléfono o comentario.
$bad_orders = array(
	'nombre'     => array( 'name' => 'Ana' ),
	'ip'         => array( 'ip' => '10.0.0.1' ),
	'teléfono'   => array( 'phone' => '3001234567' ),
	'comentario' => array( 'comment' => 'quiero el sérum' ),
);
foreach ( $bad_orders as $name => $extra ) {
	check_bi05( raises_bi05( InvalidArgumentException::class, fn() => $policy->assign( array_merge( array( 'order_id' => 1, 'paid_at' => $paid, 'episode_id' => $e1 ), $extra ), array( 'id' => $e1, 'purpose' => 'purchase' ), array() ) ), "pedido con {$name} se rechaza" );
}
check_bi05( raises_bi05( InvalidArgumentException::class, fn() => $policy->assign( array( 'order_id' => 1, 'paid_at' => $paid ), null, array() ) ), 'pedido sin episodio' );
check_bi05( raises_bi05( InvalidArgumentException::class, fn() => link_bi05( new Bi05Store() )->link( 0, $paid, $e1 ) ), 'pedido 0' );
check_bi05( raises_bi05( InvalidArgumentException::class, fn() => link_bi05( new Bi05Store() )->link( 1, '2026-02-31 00:00:00.000000', $e1 ) ), 'fecha de pago imposible' );
check_bi05( raises_bi05( InvalidArgumentException::class, fn() => link_bi05( new Bi05Store() )->link( 1, $paid, 'texto' ) ), 'episodio sin formato' );

// Proyecciones: sin URL ni campos sensibles.
check_bi05( array( 'account_id' => '1', 'ad_id' => '2', 'campaign_code' => null, 'evidence' => 'referral', 'occurred_at' => $paid ) === $policy->project( array( 'account_id' => '1', 'ad_id' => '2', 'evidence' => 'referral', 'occurred_at' => $paid, 'session_key' => 'x' ) ), 'proyección con lista cerrada' );
foreach ( array( array( 'ctwa_clid' => 'Af' ), array( 'source_url' => 'x' ), array( 'ad_id' => 'https://fb.me/x' ), array( 'campaign_code' => 'a@b.co' ), array( 'campaign_code' => 'dos palabras' ) ) as $leak ) {
	check_bi05( raises_bi05( InvalidArgumentException::class, fn() => $policy->project( $leak ) ), 'proyección rechaza ' . json_encode( $leak ) );
}

// Origen perdido no degrada un crédito con anuncio (el toque se purgó).
$kept = new Bi05Store();
episode_bi05( $kept, $e1 );
$kept->put( 'touches', touch_bi05( $e1, '2026-12-09 10:00:00.000000' ) );
$lk = link_bi05( $kept );
$lk->link( 8, $paid, $e1 );
$kept->rows['touches'] = array();
$res = $lk->link( 8, $paid, $e1 );
check_bi05( 'kept' === $res['outcome'] && '111' === ( $kept->rows['order_credit']['8:' . AttributionPolicy::MODEL]['evidence'] === 'referral' ? '111' : '' ), 'un origen perdido no degrada el crédito' );
// Pero un crédito unknown sí puede mejorar al aparecer un toque.
$up = new Bi05Store();
episode_bi05( $up, $e1 );
$lu = link_bi05( $up );
$lu->link( 9, $paid, $e1 );
$up->put( 'touches', touch_bi05( $e1, '2026-12-09 10:00:00.000000' ) );
check_bi05( 'credited' === $lu->link( 9, $paid, $e1 )['outcome'] && 'referral' === $credit( $up, 9 )['evidence'], 'un toque tardío mejora un unknown' );

// Un fallo real del almacén se propaga.
$failing = new class() extends Bi05Store {
	public function put( string $table, array $fact ): void {
		if ( 'order_credit' === $table ) {
			throw new RuntimeException( 'Analytics write failed.' );
		}
		parent::put( $table, $fact );
	}
};
episode_bi05( $failing, $e1 );
check_bi05( raises_bi05( RuntimeException::class, fn() => link_bi05( $failing )->link( 3, $paid, $e1 ) ), 'fallo del almacén se propaga' );

// Orden y reproducción: mismo resultado con otro orden de siembra.
$a = new Bi05Store();
$b = new Bi05Store();
episode_bi05( $a, $e3 );
episode_bi05( $b, $e3 );
$t1 = touch_bi05( $e3, '2026-12-09 10:00:00.000000', array( 'ad_id' => '500' ) );
$t2 = touch_bi05( $e3, '2026-12-09 10:00:00.000000', array( 'ad_id' => '400' ) );
$a->put( 'touches', $t1 );
$a->put( 'touches', $t2 );
$b->put( 'touches', $t2 );
$b->put( 'touches', $t1 );
check_bi05( link_bi05( $a )->link( 1, $paid, $e3 ) === link_bi05( $b )->link( 1, $paid, $e3 ), 'independiente del orden de llegada' );

// Embudo: clic, conversación y compra se cuentan por separado; un pedido no se multiplica.
$touches = array(
	array( 'episode_id' => $e1, 'evidence' => 'session', 'account_id' => null, 'ad_id' => '111' ),
	array( 'episode_id' => $e2, 'evidence' => 'session', 'account_id' => null, 'ad_id' => '111' ),
	array( 'episode_id' => $e2, 'evidence' => 'referral', 'account_id' => null, 'ad_id' => '111' ),
	array( 'episode_id' => null, 'evidence' => 'session', 'account_id' => null, 'ad_id' => '111' ),
	array( 'episode_id' => $e3, 'evidence' => 'referral', 'account_id' => null, 'ad_id' => '111' ),
	array( 'episode_id' => $e3, 'evidence' => 'referral', 'account_id' => null, 'ad_id' => '0' ),
);
$funnel = $policy->funnel( $touches, array( array( 'order_id' => 1, 'ad_id' => '111' ), array( 'order_id' => 1, 'ad_id' => '111' ), array( 'order_id' => 2, 'ad_id' => '111' ) ) );
check_bi05( array( ':111' => array( 'clicks' => 3, 'conversations' => 3, 'orders' => 2 ) ) === $funnel, 'embudo separa clic, conversación y pedido: ' . json_encode( $funnel ) );

echo "BI05 en memoria OK\n";

// MySQL real con prefijo propio. Se omite solo sin base desechable autorizada.
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "BI05 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "BI05 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_bi05( $conn instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Bi05Db {
	public string $last_error = '';

	public function __construct( private mysqli $conn, public string $prefix ) {}

	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->conn->real_escape_string( $v ) . "'", $values ) );
	}

	public function query( string $sql ): bool {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}

	public function get_results( string $sql, string $format ): array {
		$result           = $this->conn->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( ! $result instanceof mysqli_result ) {
			return array();
		}
		$rows = $result->fetch_all( MYSQLI_ASSOC );
		$result->free();
		return $rows;
	}

	public function get_var( string $sql ): ?string {
		$rows  = $this->get_results( $sql, ARRAY_A );
		$value = isset( $rows[0] ) ? reset( $rows[0] ) : null;
		return null === $value ? null : (string) $value;
	}
}
class_alias( Bi05Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Bi05Db( $conn, $prefix );
$owned  = false;
$code   = 0;
try {
	check_bi05( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	episode_bi05( $real, $e1 );
	$real->put( 'touches', touch_bi05( $e1, '2026-12-08 10:00:00.000000', array( 'ad_id' => '300' ) ) );
	$real->put( 'touches', touch_bi05( $e1, '2026-12-09 10:00:00.000000', array( 'ad_id' => '400' ) ) );
	$real->put( 'touches', $policy->click( $e1, $session, array( 'utm_campaign' => 'navidad' ), null, null, '2026-12-09 11:00:00.000000' ) );
	$op  = link_bi05( $real );
	$res = $op->link( 6001, $paid, $e1 );
	check_bi05( 'credited' === $res['outcome'] && '400' === $res['ad'] && array( '300' ) === $res['assists'], 'MySQL: crédito al último anuncio' );
	$op->link( 6001, $paid, $e1 );
	$rows = $real->read( 'order_credit', '2026-12-10 00:00:00.000000', '2026-12-11 00:00:00.000000', $e1, null, AttributionPolicy::MODEL );
	check_bi05( 1 === count( $rows ) && 'referral' === $rows[0]['evidence'] && $paid === $rows[0]['assigned_at'], 'MySQL: un crédito por pedido y modelo' );
	check_bi05( 'lost' === link_bi05( $real )->link( 6002, $paid, $e2 )['outcome'], 'MySQL: episodio ausente es origen perdido' );
	$rows = ( new TouchReader( $real ) )->for_episode( $e1 );
	check_bi05( 3 === count( $rows ) && ! isset( $rows[0]['session_key'], $rows[0]['touch_key'] ), 'MySQL: el lector no expone huellas' );
	echo "BI05 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'BI05 MySQL falló: ' . $error->getMessage() . "\n" );
	$code = 1;
} finally {
	if ( $owned ) {
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
	}
	$conn->close();
}
if ( 0 === $code ) {
	echo "BI05 OK\n";
}
exit( $code );

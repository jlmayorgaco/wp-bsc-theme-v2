<?php
/**
 * Pruebas aisladas del origen del chat por anuncio, con datos sintéticos y almacén en memoria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\RecordReferral;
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
function check_mkt03( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "MKT03 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/** Almacén en memoria con la misma semántica de conflicto que el real. */
class Mkt03Store implements AnalyticsStore {
	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	public function put( string $table, array $fact ): void {
		$key = (string) ( $fact['touch_key'] ?? '' );
		if ( isset( $this->rows[ $table ][ $key ] ) && $this->rows[ $table ][ $key ] !== $fact ) {
			throw new RuntimeException( 'Conflicting analytics fact.' );
		}
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		return array_values( array_filter( $this->rows[ $table ] ?? array(), static fn( array $r ): bool => null === $episode_id || ( $r["episode_id"] ?? null ) === $episode_id ) );
	}

	public function purge( string $now ): void {
		$this->rows = array();
	}
}

$episode = '11111111-1111-4111-8111-111111111111';
$at      = new DateTimeImmutable( '2026-12-01 10:00:00.250000', new DateTimeZone( 'UTC' ) );

// Fixtures sintéticos con la forma pública de Meta (a confirmar en QA02).
$wa_ad = array(
	'source_type' => 'ad',
	'source_id'   => '120210000000001',
	'source_url'  => 'https://fb.me/abc?utm_source=x&email=ana@example.com',
	'ctwa_clid'   => 'AfSecretClickId123',
	'headline'    => 'Sérum 2x1 para Ana',
	'body'        => 'Escríbenos ya',
	'media_type'  => 'image',
);

// Normal: WhatsApp con anuncio.
$parsed = ReferralCodec::decode( $wa_ad );
check_mkt03( array( 'source_type' => 'ad', 'ad_id' => '120210000000001', 'campaign_id' => null ) === $parsed, 'decodifica anuncio de WhatsApp' );
$flat = json_encode( $parsed, JSON_UNESCAPED_UNICODE );
foreach ( array( 'Sérum', 'AfSecret', 'example.com', 'utm_source', 'Escríbenos' ) as $leak ) {
	check_mkt03( ! str_contains( (string) $flat, $leak ), "no filtra {$leak}" );
}
// Normal: Instagram con ad_id y campaña.
$ig = ReferralCodec::decode( array( 'ad_id' => '120210000000002', 'campaign_id' => '120200000000009', 'source' => 'ADS', 'type' => 'OPEN_THREAD', 'ref' => 'texto libre' ) );
check_mkt03( 'ad' === $ig['source_type'] && '120210000000002' === $ig['ad_id'] && '120200000000009' === $ig['campaign_id'], 'decodifica anuncio de Instagram con campaña' );
// Desde metadatos del adaptador.
check_mkt03( '120210000000002' === ReferralCodec::from_metadata( array( 'ad_id' => '120210000000002' ) )['ad_id'], 'metadatos de Instagram' );
check_mkt03( null === ReferralCodec::from_metadata( array( 'source_id' => '120210000000001' ) ), 'sin tipo no se atribuye' );
check_mkt03( '120210000000001' === ReferralCodec::from_metadata( array( 'source_id' => '120210000000001', 'source_type' => 'ad' ) )['ad_id'], 'metadatos con tipo' );

// Adversos del códec: nunca lanzan, siempre null.
$bad = array(
	'null'            => null,
	'cadena'          => 'ad',
	'entero'          => 7,
	'vacío'           => array(),
	'post orgánico'   => array( 'source_type' => 'post', 'source_id' => '120210000000003' ),
	'tipo no cadena'  => array( 'source_type' => array( 'ad' ), 'source_id' => '1' ),
	'id no cadena'    => array( 'source_type' => 'ad', 'source_id' => array( '1' ) ),
	'id entero'       => array( 'source_type' => 'ad', 'source_id' => 120210000000001 ),
	'id con texto'    => array( 'source_type' => 'ad', 'source_id' => '1; DROP TABLE x' ),
	'id enorme'       => array( 'source_type' => 'ad', 'source_id' => str_repeat( '9', 100000 ) ),
	'id vacío'        => array( 'source_type' => 'ad', 'source_id' => '' ),
	'id de ceros'     => array( 'source_type' => 'ad', 'source_id' => '000' ),
	'sin id'          => array( 'source_type' => 'ad', 'headline' => 'x' ),
	'objeto enorme'   => array_merge( array( 'source_type' => 'ad', 'source_id' => '1' ), array_fill_keys( array_map( 'strval', range( 1, 500 ) ), 'x' ) ),
	'id con saltos'   => array( 'source_type' => 'ad', 'source_id' => "123\n456" ),
);
foreach ( $bad as $name => $value ) {
	check_mkt03( null === ReferralCodec::decode( $value ), "ignora {$name}" );
}
// Campaña inválida se descarta pero el anuncio válido se conserva.
$partial = ReferralCodec::decode( array( 'source_type' => 'ad', 'source_id' => '55', 'campaign_id' => str_repeat( '1', 80 ) ) );
check_mkt03( null !== $partial && null === $partial['campaign_id'], 'campaña inválida se descarta, anuncio se conserva' );

/**
 * Hace de adaptador: decodifica con el códec y entrega primitivos a la operación.
 *
 * @param RecordReferral    $record Operación.
 * @param string            $episode Episodio.
 * @param string            $channel Canal.
 * @param string            $account Cuenta.
 * @param mixed             $referral Referencia cruda.
 * @param DateTimeImmutable $at Instante.
 */
function adapt_mkt03( RecordReferral $record, string $episode, string $channel, string $account, mixed $referral, DateTimeImmutable $at ): bool {
	$origin = ReferralCodec::decode( $referral );
	return null !== $origin && $record->record( $episode, $channel, $account, $origin['source_type'], $origin['ad_id'], $origin['campaign_id'], $at );
}

// Normal: el episodio queda atribuido al anuncio.
$store  = new Mkt03Store();
$record = new RecordReferral( $store );
check_mkt03( true === adapt_mkt03( $record, $episode, 'whatsapp', '10987654321', $wa_ad, $at ), 'registra' );
$rows = array_values( $store->rows['touches'] );
check_mkt03( 1 === count( $rows ), 'un toque' );
$row = $rows[0];
check_mkt03( $episode === $row['episode_id'] && 'referral' === $row['evidence'] && '120210000000001' === $row['ad_id'] && '10987654321' === $row['account_id'], 'episodio atribuido al anuncio' );
check_mkt03( 1 === preg_match( '/^[a-f0-9]{64}$/D', $row['touch_key'] ) && '2026-12-01 10:00:00.250000' === $row['occurred_at'] && '2027-03-01 10:00:00.250000' === $row['expires_at'], 'clave, fecha y vencimiento' );
check_mkt03( ! str_contains( json_encode( $row ), 'AfSecret' ) && ! str_contains( json_encode( $row ), 'example.com' ) && ! str_contains( json_encode( $row ), 'Ana' ), 'fila sin datos personales' );
check_mkt03( array( 'touch_key', 'episode_id', 'evidence', 'account_id', 'ad_id', 'campaign_code', 'occurred_at', 'expires_at' ) === array_keys( $row ), 'solo campos de la tabla' );

// Idempotencia: misma hora, otra hora y otra cuenta son no-op; gana el primer registro.
check_mkt03( true === adapt_mkt03( $record, $episode, 'whatsapp', '10987654321', $wa_ad, $at ), 'repetición aceptada' );
check_mkt03( true === adapt_mkt03( $record, $episode, 'whatsapp', '10987654321', $wa_ad, $at->modify( '+7 seconds' ) ), 'reentrega con otra hora sin lanzar' );
check_mkt03( true === adapt_mkt03( $record, $episode, 'whatsapp', '55555', $wa_ad, $at ), 'reentrega con otra cuenta sin lanzar' );
check_mkt03( 1 === count( $store->rows['touches'] ) && $row === array_values( $store->rows['touches'] )[0], 'gana el primer registro' );
adapt_mkt03( $record, $episode, 'whatsapp', '10987654321', array( 'source_type' => 'ad', 'source_id' => '777' ), $at );
check_mkt03( 2 === count( $store->rows['touches'] ), 'segundo anuncio, segundo toque' );
$s2 = new Mkt03Store();
adapt_mkt03( new RecordReferral( $s2 ), $episode, 'instagram', 'ig_acc-1', array( 'ad_id' => '5', 'campaign_id' => '9' ), $at );
check_mkt03( '9' === array_values( $s2->rows['touches'] )[0]['campaign_code'], 'campaña guardada' );

// Adversos del adaptador: no escribe y no lanza.
$empty = new Mkt03Store();
$noop  = new RecordReferral( $empty );
foreach ( $bad as $name => $value ) {
	check_mkt03( false === adapt_mkt03( $noop, $episode, 'whatsapp', '1', $value, $at ), "no registra {$name}" );
}
// Adversos de la operación con primitivos: se revalida sin confiar en el llamador.
check_mkt03( false === $noop->record( 'no-es-uuid', 'whatsapp', '1', 'ad', '5', null, $at ), 'episodio inválido' );
check_mkt03( false === $noop->record( $episode, 'web', '1', 'ad', '5', null, $at ), 'canal sin anuncios de mensajería' );
check_mkt03( false === $noop->record( $episode, 'whatsapp', '1', 'post', '5', null, $at ), 'tipo distinto de anuncio' );
check_mkt03( false === $noop->record( $episode, 'whatsapp', '1', 'ad', '000', null, $at ), 'id de ceros' );
check_mkt03( false === $noop->record( $episode, 'whatsapp', '1', 'ad', "5'; --", null, $at ), 'id con texto' );
check_mkt03( false === $noop->record( $episode, 'whatsapp', '1', 'ad', str_repeat( '9', 30 ), null, $at ), 'id enorme' );
check_mkt03( array() === $empty->rows, 'nada escrito con entradas malas' );
check_mkt03( true === $noop->record( $episode, 'whatsapp', '1', 'ad', '5', 'texto libre', $at ) && null === array_values( $empty->rows['touches'] )[0]['campaign_code'], 'campaña inválida descartada' );
$odd = new Mkt03Store();
check_mkt03( true === ( new RecordReferral( $odd ) )->record( $episode, 'whatsapp', 'cuenta con espacios!', 'ad', '5', null, $at ) && null === array_values( $odd->rows['touches'] )[0]['account_id'], 'cuenta rara sin guardar' );
// Un fallo real del almacén sí se propaga.
$failing = new class() extends Mkt03Store {
	public function put( string $table, array $fact ): void {
		throw new RuntimeException( 'Analytics write failed.' );
	}
};
$raised = false;
try {
	( new RecordReferral( $failing ) )->record( $episode, 'whatsapp', '1', 'ad', '5', null, $at );
} catch ( RuntimeException $e ) {
	$raised = true;
}
check_mkt03( $raised, 'fallo real del almacén se propaga' );

// Almacén MySQL real, con prefijo propio y limpieza. Se omite solo sin base desechable autorizada.
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$dbn  = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$usr  = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pwd  = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint ) || (int) $endpoint[1] > 65535
	|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $dbn ) || '' === $usr || 'root' === strtolower( $usr ) || false === $pwd || '' === $pwd || ! extension_loaded( 'mysqli' ) ) {
	echo "MKT03 MySQL OMITIDO: falta base desechable autorizada.\n";
	echo "MKT03 OK\n";
	exit( 0 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$link = mysqli_connect( '127.0.0.1', $usr, $pwd, $dbn, (int) $endpoint[1] );
check_mkt03( $link instanceof mysqli, 'conexión MySQL' );
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Superficie mínima de wpdb sobre la conexión desechable. */
final class Mkt03Db {
	public string $last_error = '';

	public function __construct( private mysqli $link, public string $prefix ) {}

	public function prepare( string $sql, string ...$values ): string {
		return sprintf( $sql, ...array_map( fn( string $v ): string => "'" . $this->link->real_escape_string( $v ) . "'", $values ) );
	}

	public function query( string $sql ): bool {
		$result           = $this->link->query( $sql );
		$this->last_error = false === $result ? 'query failed' : '';
		if ( $result instanceof mysqli_result ) {
			$result->free();
		}
		return false !== $result;
	}

	public function get_results( string $sql, string $format ): array {
		$result           = $this->link->query( $sql );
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
class_alias( Mkt03Db::class, 'wpdb' );

$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
$db     = new Mkt03Db( $link, $prefix );
$owned  = false;
$code   = 0;
try {
	check_mkt03( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('$prefix'))='$prefix'" ), 'prefijo ocupado' );
	$owned = true;
	$real  = new BSC\Chat\Infrastructure\Analytics\MySqlAnalyticsStore( $db );
	$real->migrate();
	$op = new RecordReferral( $real );
	check_mkt03( true === adapt_mkt03( $op, $episode, 'whatsapp', '10987654321', $wa_ad, $at ), 'MySQL: registra' );
	check_mkt03( true === adapt_mkt03( $op, $episode, 'whatsapp', '10987654321', $wa_ad, $at ), 'MySQL: repetición exacta' );
	check_mkt03( true === adapt_mkt03( $op, $episode, 'whatsapp', '55555', $wa_ad, $at->modify( '+9 seconds' ) ), 'MySQL: reentrega con otra hora y cuenta sin lanzar' );
	adapt_mkt03( $op, $episode, 'whatsapp', '10987654321', array( 'source_type' => 'ad', 'source_id' => '777', 'campaign_id' => '42' ), $at );
	$stored = $real->read( 'touches', '2026-12-01 00:00:00.000000', '2026-12-02 00:00:00.000000', $episode );
	check_mkt03( 2 === count( $stored ), 'MySQL: dos toques' );
	check_mkt03( '120210000000001' === $stored[0]['ad_id'] && 'referral' === $stored[0]['evidence'] && '10987654321' === $stored[0]['account_id'] && '2026-12-01 10:00:00.250000' === $stored[0]['occurred_at'], 'MySQL: gana el primer registro' );
	check_mkt03( '42' === $stored[1]['campaign_code'], 'MySQL: campaña' );
	echo "MKT03 MySQL OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'MKT03 MySQL falló: ' . $error->getMessage() . "\n" );
	$code = 1;
} finally {
	if ( $owned ) {
		foreach ( array_keys( require __DIR__ . '/../../migrations/003_analytics.php' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}bsc_bi_{$table}`" );
		}
	}
	$link->close();
}
if ( 0 === $code ) {
	echo "MKT03 OK\n";
}
exit( $code );

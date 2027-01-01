<?php
/** Verificación de WhatsApp sobre tablas MySQL desechables, sin WordPress ni correo. */
declare(strict_types=1);

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Db\WhatsAppIdentityStore;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Domain\Inbox\Identity;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
define( 'ARRAY_A', 'ARRAY_A' );
spl_autoload_register( static function ( string $name ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $name, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
	}
} );
function wp_generate_uuid4(): string {
	$b = random_bytes( 16 );
	$b[6] = chr( ( ord( $b[6] ) & 15 ) | 64 );
	$b[8] = chr( ( ord( $b[8] ) & 63 ) | 128 );
	$h = bin2hex( $b );
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20 );
}
final class Wa09Db {
	public string $last_error = '';
	public function __construct( private mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback( '/%[sd]/', function ( array $m ) use ( &$i, $args ): string {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
		}, $sql );
	}
	public function query( string $sql ): int|bool {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		if ( $r instanceof mysqli_result ) {
			$r->free();
			return true;
		}
		return true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r;
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		$r = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? ( $r->fetch_assoc() ?: null ) : null;
	}
	public function get_var( string $sql ): ?string {
		$row = $this->get_row( $sql );
		return null === $row ? null : (string) reset( $row );
	}
}
class_alias( Wa09Db::class, 'wpdb' );
function wa09_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || (int) $port[1] > 65535 || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
	fwrite( STDERR, "WA09 requiere MySQL desechable autorizado.\n" );
	exit( 1 );
}
mysqli_report( MYSQLI_REPORT_OFF );
$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
if ( ! $conn instanceof mysqli ) {
	fwrite( STDERR, "WA09 no pudo conectar.\n" );
	exit( 1 );
}
$prefix = 'wa09' . bin2hex( random_bytes( 5 ) ) . '_';
$owned = array();
$exit = 0;
try {
	wa09_check( '0' === (string) $conn->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" )->fetch_row()[0], 'prefijo ocupado' );
	$ddl = require __DIR__ . '/../../migrations/001_tables.php';
	foreach ( array( 'identities', 'threads', 'links' ) as $table ) {
		wa09_check( true === $conn->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'crear ' . $table );
		$owned[] = $table;
	}
	// Desvincular también retira los vínculos entre canales (CRM04).
	$postsale = require __DIR__ . '/../../migrations/018_postsale.php';
	wa09_check( true === $conn->query( strtr( $postsale['thread_links'], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'crear thread_links' );
	$owned[] = 'thread_links';
	$db = new Wa09Db( $conn, $prefix );
	$work = new UnitOfWork( $db );
	$crypto = new Encryption( 'test', array( 'test' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
	$enabled = true;
	$store = new WhatsAppIdentityStore( $db, $work, str_repeat( 'k', 32 ), 1, $crypto, static function ( string $thread ) use ( &$enabled ): bool { return $enabled; } );
	$audits = array();
	$verify = $store->verifier( static function ( string $thread, int $account ) use ( &$audits ): void { $audits[] = array( $thread, $account ); } );
	$fixture = static function () use ( $db, $crypto, $prefix ): array {
		$id = wp_generate_uuid4();
		$thread = wp_generate_uuid4();
		$profile = $crypto->encrypt( json_encode( array( 'business', '+573001234567' ), JSON_THROW_ON_ERROR ), 'identity:' . $id );
		wa09_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_identities` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES (%s,'whatsapp',UNHEX(%s),UNHEX(%s),%s,UTC_TIMESTAMP())", $id, hash( 'sha256', 'business' ), hash( 'sha256', $id ), $profile ) ), 'identidad' );
		wa09_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_threads` (id,identity_id,team_id,state,last_activity_at) VALUES (%s,%s,1,'bot',UTC_TIMESTAMP())", $thread, $id ) ), 'hilo' );
		return array( $thread, $id );
	};
	[ $thread, $id ] = $fixture();
	wa09_check( null === $store->issue( $thread, 2, 'cliente@example.org' ), 'versión incorrecta' );
	$first = $store->issue( $thread, 1, 'cliente@example.org' )['token'];
	wa09_check( array( 'email' => 'cliente@example.org', 'last' => '4567' ) === $store->preview( $first ), 'vista privada' );
	$second = $store->issue( $thread, 1, 'cliente@example.org' )['token'];
	wa09_check( null === $store->preview( $first ) && ! $verify->confirm( $first, 5, 'cliente@example.org', true ), 'anterior revocado' );
	wa09_check( ! $verify->confirm( $second, 5, 'otro@example.org', true ), 'correo distinto' );
	wa09_check( $verify->confirm( $second, 5, 'cliente@example.org', true ), 'canje' );
	wa09_check( ! $verify->confirm( $second, 5, 'cliente@example.org', true ) && null === $store->preview( $second ), 'repetición' );
	wa09_check( '5' === $db->get_var( $db->prepare( "SELECT customer_id FROM `{$prefix}bsc_chat_identities` WHERE id=%s", $id ) ) && array( array( $thread, 5 ) ) === $audits, 'identidad y auditoría' );
	wa09_check( null === $store->issue( $thread, 1, 'cliente@example.org' ), 'ya vinculado' );
	[ $t2, $id2 ] = $fixture();
	$token = $store->issue( $t2, 1, 'segundo@example.org' )['token'];
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET customer_id=9,verified_at=UTC_TIMESTAMP() WHERE id=%s", $id2 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'segundo@example.org', true ), 'vínculo previo' );
	[ $t3, $id3 ] = $fixture();
	$token = $store->issue( $t3, 1, 'tercero@example.org' )['token'];
	$db->query( $db->prepare( "DELETE FROM `{$prefix}bsc_chat_identities` WHERE id=%s", $id3 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'tercero@example.org', true ), 'baja' );
	[ $t4, $id4 ] = $fixture();
	$token = $store->issue( $t4, 1, 'cuarto@example.org' )['token'];
	$replacement = wp_generate_uuid4();
	$profile = $crypto->encrypt( json_encode( array( 'business', '+573009999999' ), JSON_THROW_ON_ERROR ), 'identity:' . $replacement );
	$db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_identities` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES (%s,'whatsapp',UNHEX(%s),UNHEX(%s),%s,UTC_TIMESTAMP())", $replacement, hash( 'sha256', 'business' ), hash( 'sha256', $replacement ), $profile ) );
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_threads` SET identity_id=%s WHERE id=%s", $replacement, $t4 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'cuarto@example.org', true ), 'identidad sustituida' );
	[ $t6, $id6 ] = $fixture();
	$token = $store->issue( $t6, 1, 'perfil@example.org' )['token'];
	$changed_profile = $crypto->encrypt( json_encode( array( 'business', '+573008888888' ), JSON_THROW_ON_ERROR ), 'identity:' . $id6 );
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET profile_cipher=%s WHERE id=%s", $changed_profile, $id6 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'perfil@example.org', true ), 'perfil alterado' );
	[ $t7 ] = $fixture();
	wa09_check( null !== $store->issue( $t7, 1, 'limite-global@example.org' ), 'primer destinatario' );
	[ $t8 ] = $fixture();
	wa09_check( null !== $store->issue( $t8, 1, 'limite-global@example.org' ), 'segundo destinatario' );
	[ $t9 ] = $fixture();
	wa09_check( null !== $store->issue( $t9, 1, 'limite-global@example.org' ), 'tercer destinatario' );
	[ $t10 ] = $fixture();
	wa09_check( null === $store->issue( $t10, 1, 'limite-global@example.org' ), 'límite por correo entre hilos' );
	[ $t5, $id5 ] = $fixture();
	$tokens = array();
	for ( $i = 0; $i < 3; ++$i ) {
		$tokens[] = $store->issue( $t5, 1, 'limite@example.org' )['token'];
	}
	wa09_check( null === $store->issue( $t5, 1, 'limite@example.org' ), 'límite conserva revocados' );
	wa09_check( null !== $store->preview( $tokens[2] ), 'límite conserva último enlace' );
	$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	$old = $now->modify( '-24 hours' );
	foreach ( array( 'whatsapp', 'instagram', 'web' ) as $channel ) {
		$identity = new Identity( $channel, 'business', 'subject', 5, $old );
		wa09_check( ( 'whatsapp' !== $channel ) === $identity->is_verified_at( $now ), 'TTL por canal ' . $channel );
		wa09_check( ! $identity->is_verified_at( $old->modify( '-1 second' ) ), 'fecha futura ' . $channel );
	}
	foreach ( array( 'instagram', 'web' ) as $channel ) {
		[ $foreign_thread, $foreign_id ] = $fixture();
		$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET channel=%s,customer_id=77,verified_at=UTC_TIMESTAMP() WHERE id=%s", $channel, $foreign_id ) );
		wa09_check( ! $store->unlink( $foreign_thread, 1 ) && null === $store->issue( $foreign_thread, 1, 'ajeno@example.org' ), 'canal ajeno ' . $channel );
		wa09_check( '77' === $db->get_var( $db->prepare( "SELECT customer_id FROM `{$prefix}bsc_chat_identities` WHERE id=%s", $foreign_id ) ), 'cuenta intacta ' . $channel );
	}
	[ $t11, $id11 ] = $fixture();
	$token = $store->issue( $t11, 1, 'caduca@example.org' )['token'];
	wa09_check( $verify->confirm( $token, 31, 'caduca@example.org', true ), 'vínculo inicial' );
	wa09_check( null === $store->issue( $t11, 1, 'otro@example.org' ), 'autorización vigente' );
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET verified_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR WHERE id=%s", $id11 ) );
	$renewed = $store->issue( $t11, 1, 'otro@example.org' )['token'];
	wa09_check( null === $db->get_row( $db->prepare( "SELECT customer_id FROM `{$prefix}bsc_chat_identities` WHERE id=%s AND customer_id IS NOT NULL", $id11 ) ), 'retira vínculo vencido' );
	wa09_check( ! $verify->confirm( $token, 31, 'caduca@example.org', true ), 'enlace anterior denegado' );
	$enabled = false;
	wa09_check( null === $store->preview( $renewed ) && ! $verify->confirm( $renewed, 32, 'otro@example.org', true ), 'canal deshabilitado' );
	$enabled = true;
	wa09_check( $verify->confirm( $renewed, 32, 'otro@example.org', true ), 'revalidación independiente' );
	wa09_check( ! $store->unlink( $t11, 2 ) && $store->unlink( $t11, 1 ), 'desvinculación valida versión' );
	wa09_check( $store->unlink( $t11, 1 ), 'repetir revocación no cambia el resultado' );
	wa09_check( '0' === $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_identities` WHERE id=%s AND customer_id IS NOT NULL", $id11 ) ), 'sin acceso tras desvincular' );
	// CRM04: desvincular retira los vínculos por código (sin cuenta) y con cuenta, y no toca los de otra identidad.
	$pair = static function ( ?int $customer ) use ( $fixture, $db, $prefix ): array {
		[ $mine, $mine_id ] = $fixture();
		[ $web, $web_id ] = $fixture();
		wa09_check( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET channel='web' WHERE id=%s", $web_id ) ), 'extremo web' );
		$ends = array( $mine => 'whatsapp', $web => 'web' );
		ksort( $ends, SORT_STRING );
		[ $a, $b ] = array_keys( $ends );
		$link = bin2hex( random_bytes( 16 ) );
		$account = null === $customer ? 'NULL' : (string) $customer;
		wa09_check( 1 === $db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_thread_links` (id,thread_a,channel_a,thread_b,channel_b,proof,customer_id,linked_at) VALUES (%s,%s,%s,%s,%s,%s,{$account},UNIX_TIMESTAMP())", $link, $a, $ends[ $a ], $b, $ends[ $b ], null === $customer ? 'code' : 'account' ) ), 'vínculo' );
		if ( null !== $customer ) {
			wa09_check( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_identities` SET customer_id=%d,verified_at=UTC_TIMESTAMP() WHERE id=%s", $customer, $mine_id ) ), 'cuenta del hilo' );
		}
		return array( $mine, $link );
	};
	$links_where = static fn( string $link, string $condition ): string => (string) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_thread_links` WHERE id=%s AND {$condition}", $link ) );
	[ $by_code, $code_link ] = $pair( null );
	[ $by_account, $account_link ] = $pair( 88 );
	[ , $other_link ] = $pair( 99 );
	foreach ( array( 'por código sin cuenta' => array( $by_code, $code_link ), 'con cuenta' => array( $by_account, $account_link ) ) as $label => $case ) {
		wa09_check( $store->unlink( $case[0], 1 ), 'desvincular ' . $label );
		wa09_check( '1' === $links_where( $case[1], 'revoked_at IS NOT NULL AND customer_id IS NULL' ), 'vínculo retirado ' . $label );
		// Fecha centinela: dos llamadas en el mismo segundo no distinguirían si se conserva.
		wa09_check( 1 === $db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_thread_links` SET revoked_at=1000 WHERE id=%s", $case[1] ) ), 'fecha centinela ' . $label );
		wa09_check( $store->unlink( $case[0], 1 ), 'repetir ' . $label );
		wa09_check( '1' === $links_where( $case[1], 'revoked_at=1000 AND customer_id IS NULL' ), 'repetir conserva la fecha ' . $label );
	}
	wa09_check( '1' === $links_where( $other_link, 'revoked_at IS NULL AND customer_id=99' ), 'vínculo de otra identidad intacto' );
	[ $t12, $id12 ] = $fixture();
	$token = $store->issue( $t12, 1, 'generacion@example.org' )['token'];
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_threads` SET generation=2 WHERE id=%s", $t12 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'generacion@example.org', true ), 'generación alterada' );
	$legacy = wp_generate_uuid4();
	$db->query( $db->prepare( "INSERT INTO `{$prefix}bsc_chat_links` (id,thread_id,purpose,token_digest,state,expires_at) VALUES (%s,%s,'identity',UNHEX(%s),'active',UTC_TIMESTAMP()+INTERVAL 15 MINUTE)", $legacy, $t12, hash( 'sha256', $legacy ) ) );
	wa09_check( $store->unlink( $t12, 1 ) && ! $verify->confirm( $token, 5, 'generacion@example.org', true ), 'desvincular revoca desafío' );
	wa09_check( 'revoked' === $db->get_var( $db->prepare( "SELECT state FROM `{$prefix}bsc_chat_links` WHERE id=%s", $legacy ) ), 'revoca también desafíos anteriores de identidad' );
	[ $t13, $id13 ] = $fixture();
	$token = $store->issue( $t13, 1, 'humano@example.org' )['token'];
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_threads` SET state='human' WHERE id=%s", $t13 ) );
	wa09_check( null === $store->preview( $token ) && ! $verify->confirm( $token, 5, 'humano@example.org', true ), 'hilo fuera de bot' );
	$db->query( $db->prepare( "UPDATE `{$prefix}bsc_chat_links` SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE thread_id=%s AND purpose='wa_identity'", $t13 ) );
	wa09_check( $store->purge() >= 1, 'purga' );
	wa09_check( 0 === $store->purge(), 'purga idempotente' );
	wa09_check( '0' === $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_links` WHERE thread_id=%s AND (secret_cipher IS NOT NULL OR session_key IS NOT NULL)", $t13 ) ), 'purga secretos y huellas' );
	echo "WA09 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'WA09 falló: ' . $error->getMessage() . ' (' . basename( $error->getFile() ) . ':' . $error->getLine() . ")\n" );
	$exit = 1;
} finally {
	foreach ( $owned as $table ) {
		$conn->query( "DROP TABLE IF EXISTS `{$prefix}bsc_chat_{$table}`" );
	}
	$conn->close();
}
exit( $exit );

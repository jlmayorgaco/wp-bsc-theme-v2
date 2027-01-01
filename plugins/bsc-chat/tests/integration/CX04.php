<?php
/**
 * Continuidad entre canales (CX04).
 *
 * Primero las reglas puras del vínculo. Después, con la base desechable, el camino completo: el código de un solo
 * uso de WEB04 canjeado desde WhatsApp, la sesión iniciada frente a una identidad verificada, el tope de canjes
 * fallidos por remitente, desvincular, borrar y la carrera entre dos conexiones. Datos sintéticos y sin red. Cada caso
 * parte de tablas vacías: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Inbox\LinkThreads;
use BSC\Chat\Application\Web\ContinueOnWhatsApp;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\ThreadLink;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function c4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Instante UTC.
 *
 * @param string $text Fecha y hora UTC.
 */
function c4_at( string $text ): DateTimeImmutable {
	return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
}

/**
 * Comprueba que una llamada lanza una excepción con ese mensaje.
 *
 * @param callable $call Llamada.
 * @param string   $message Mensaje esperado.
 * @param string   $label Diagnóstico.
 */
function c4_throws( callable $call, string $message, string $label ): void {
	try {
		$call();
	} catch ( InvalidArgumentException $error ) {
		c4_check( $message === $error->getMessage(), $label . ': mensaje «' . $error->getMessage() . '».' );
		return;
	}
	throw new RuntimeException( $label . ': no lanzó.' );
}

/** Catálogo mínimo de `web-offline` con las secciones que lee `ContinueOnWhatsApp`. */
final class C4Copy implements ReplyComposer {
	/**
	 * Compone el texto.
	 *
	 * @param string                $template Clave.
	 * @param array<string, string> $variables Valores.
	 */
	public function render( string $template, array $variables = array() ): string {
		return "## whatsapp_offer\nSeguir por WhatsApp\n## whatsapp_text_plain\nHola\n## whatsapp_text\nHola, vengo de la web. Referencia: "
			. ( $variables['code'] ?? '' ) . "\n## no_number\nSin número\n## session_expired\nVencida\n## rate_limited\nLímite\n## unavailable\nNo disponible\n";
	}
}

// ------------------------------------------------------------------ reglas puras

/** El vínculo: orden canónico, pruebas y límites. */
function c4_domain(): void {
	$one = ThreadLink::between( str_repeat( 'a', 32 ), 'zz-2', 'web', 'aa-1', 'whatsapp', ThreadLink::PROOF_CODE, null, c4_at( '2026-12-21T10:00:00' ) );
	c4_check( 'aa-1' === $one->thread_a && 'whatsapp' === $one->channel_a && 'zz-2' === $one->thread_b && 'web' === $one->channel_b, 'Orden canónico por hilo.' );
	c4_check( 'zz-2' === $one->other( 'aa-1' ) && 'aa-1' === $one->other( 'zz-2' ) && null === $one->other( 'xx' ), 'El otro extremo.' );
	c4_check( $one->is_active() && $one->involves( 'aa-1' ) && ! $one->involves( 'xx' ), 'Activo y extremos.' );
	$same = ThreadLink::between( str_repeat( 'b', 32 ), 'aa-1', 'whatsapp', 'zz-2', 'web', ThreadLink::PROOF_ACCOUNT, 7, c4_at( '2026-12-21T10:00:00' ) );
	c4_check( 'aa-1' === $same->thread_a && 7 === $same->customer_id, 'Mismo orden sin importar los argumentos.' );
	$now     = c4_at( '2026-12-21T10:00:00' );
	$invalid = array(
		'mismo hilo'        => array( str_repeat( 'a', 32 ), 'x', 'web', 'x', 'web', ThreadLink::PROOF_CODE, null ),
		'canal desconocido' => array( str_repeat( 'a', 32 ), 'x', 'sms', 'y', 'web', ThreadLink::PROOF_CODE, null ),
		'prueba de texto'   => array( str_repeat( 'a', 32 ), 'x', 'web', 'y', 'web', 'typed_email', null ),
		'cliente cero'      => array( str_repeat( 'a', 32 ), 'x', 'web', 'y', 'web', ThreadLink::PROOF_ACCOUNT, 0 ),
		'cuenta sin cliente' => array( str_repeat( 'a', 32 ), 'x', 'web', 'y', 'web', ThreadLink::PROOF_ACCOUNT, null ),
		'id corto'          => array( 'abc', 'x', 'web', 'y', 'web', ThreadLink::PROOF_CODE, null ),
		'hilo vacío'        => array( str_repeat( 'a', 32 ), '', 'web', 'y', 'web', ThreadLink::PROOF_CODE, null ),
	);
	foreach ( $invalid as $label => $args ) {
		c4_throws( static fn() => ThreadLink::between( $args[0], $args[1], $args[2], $args[3], $args[4], $args[5], $args[6], $now ), 'invalid_thread_link', $label );
	}
	$revoked = $one->revoked( 5, c4_at( '2026-12-21T11:00:00' ) );
	c4_check( ! $revoked->is_active() && 5 === $revoked->revoked_by && $one->is_active(), 'Revocar devuelve otro valor.' );
	c4_throws( static fn() => $revoked->revoked( 6, c4_at( '2026-12-21T12:00:00' ) ), 'link_already_revoked', 'revocar dos veces' );
	c4_throws( static fn() => $one->revoked( 0, $now ), 'invalid_thread_link', 'revocar sin actor' );

	// Revocación del sistema (desvinculación o retirada de la identidad): la lee el almacén real, sin cliente y con cero.
	$store   = ( new ReflectionClass( \BSC\Chat\Infrastructure\Store\ThreadLinks::class ) )->newInstanceWithoutConstructor();
	$hydrate = new ReflectionMethod( $store, 'hydrate' );
	$row     = array(
		'id'          => str_repeat( 'c', 32 ),
		'thread_a'    => 'aa-1',
		'channel_a'   => 'whatsapp',
		'thread_b'    => 'zz-2',
		'channel_b'   => 'web',
		'proof'       => ThreadLink::PROOF_ACCOUNT,
		'customer_id' => null,
		'linked_at'   => (string) $now->getTimestamp(),
		'revoked_at'  => (string) ( $now->getTimestamp() + 60 ),
		'revoked_by'  => '0',
	);
	$system  = $hydrate->invoke( $store, $row );
	c4_check( ! $system->is_active() && 0 === $system->revoked_by && null === $system->customer_id, 'Lee la revocación del sistema.' );
	c4_throws( static fn() => $hydrate->invoke( $store, array( 'revoked_at' => null, 'revoked_by' => null ) + $row ), 'invalid_thread_link', 'activo por cuenta sin cliente' );
	echo "CX04 dominio: vínculo.\n";
}

// ------------------------------------------------------------------ doble de la base

/** Almacén de vínculos del ensayo: el contrato que la infraestructura debe cumplir. */
final class C4Store {
	/**
	 * @param mysqli     $db Conexión aislada.
	 * @param string     $prefix Prefijo exclusivo.
	 * @param Encryption $crypto Cifrado, para la huella del remitente.
	 */
	public function __construct( private mysqli $db, private string $prefix, private Encryption $crypto ) {}

	/** Operaciones como las espera `LinkThreads`. @return array<string,callable> */
	public function ops(): array {
		return array(
			'link'      => $this->link( ... ),
			'active'    => $this->active( ... ),
			'find'      => $this->find( ... ),
			'revoke'    => $this->revoke( ... ),
			'erase'     => $this->erase( ... ),
			'reserve'   => $this->reserve( ... ),
			'settle'    => $this->settle( ... ),
			'purge'     => $this->purge( ... ),
		);
	}

	/** @param string $name Tabla lógica. */
	private function t( string $name ): string {
		return '`' . $this->prefix . 'bsc_chat_' . $name . '`';
	}

	/** @param string|int|null $value Valor. */
	private function q( string|int|null $value ): string {
		return null === $value ? 'NULL' : ( is_int( $value ) ? (string) $value : "'" . $this->db->real_escape_string( $value ) . "'" );
	}

	/** @param array<string,mixed> $row Fila. */
	private function hydrate( array $row ): ThreadLink {
		$link = ThreadLink::between(
			(string) $row['id'],
			(string) $row['thread_a'],
			(string) $row['channel_a'],
			(string) $row['thread_b'],
			(string) $row['channel_b'],
			(string) $row['proof'],
			null === $row['customer_id'] ? null : (int) $row['customer_id'],
			new DateTimeImmutable( '@' . $row['linked_at'] )
		);
		return null === $row['revoked_at'] ? $link : $link->revoked( (int) $row['revoked_by'], new DateTimeImmutable( '@' . $row['revoked_at'] ) );
	}

	/** Inserta; la clave única del par decide la repetición, también entre conexiones. */
	public function link( ThreadLink $link ): string {
		$sql = 'INSERT INTO ' . $this->t( 'thread_links' ) . ' (id,thread_a,channel_a,thread_b,channel_b,proof,customer_id,linked_at) VALUES ('
			. $this->q( $link->id ) . ',' . $this->q( $link->thread_a ) . ',' . $this->q( $link->channel_a ) . ',' . $this->q( $link->thread_b ) . ','
			. $this->q( $link->channel_b ) . ',' . $this->q( $link->proof ) . ',' . $this->q( $link->customer_id ) . ',' . $link->linked_at->getTimestamp() . ')';
		if ( true === $this->db->query( $sql ) ) {
			return 'created';
		}
		if ( 1062 !== $this->db->errno ) {
			throw new RuntimeException( 'No se pudo vincular: ' . $this->db->error );
		}
		$r = $this->db->query( 'SELECT revoked_at FROM ' . $this->t( 'thread_links' ) . ' WHERE thread_a=' . $this->q( $link->thread_a ) . ' AND thread_b=' . $this->q( $link->thread_b ) );
		return $r instanceof mysqli_result && null !== $r->fetch_row()[0] ? 'revoked' : 'exists';
	}

	/** @param string $thread Hilo. @return list<ThreadLink> */
	public function active( string $thread ): array {
		$r = $this->db->query( 'SELECT * FROM ' . $this->t( 'thread_links' ) . ' WHERE revoked_at IS NULL AND (thread_a=' . $this->q( $thread ) . ' OR thread_b=' . $this->q( $thread ) . ') ORDER BY linked_at, id LIMIT 50' );
		return $r instanceof mysqli_result ? array_map( $this->hydrate( ... ), $r->fetch_all( MYSQLI_ASSOC ) ) : array();
	}

	/** @param string $id Vínculo. */
	public function find( string $id ): ?ThreadLink {
		$r   = $this->db->query( 'SELECT * FROM ' . $this->t( 'thread_links' ) . ' WHERE id=' . $this->q( $id ) );
		$row = $r instanceof mysqli_result ? $r->fetch_assoc() : null;
		return is_array( $row ) ? $this->hydrate( $row ) : null;
	}

	/** Una sola sentencia: gana quien lo revoca primero. */
	public function revoke( string $id, int $actor, DateTimeImmutable $now ): bool {
		$this->db->query( 'UPDATE ' . $this->t( 'thread_links' ) . ' SET revoked_at=' . $now->getTimestamp() . ',revoked_by=' . $actor . ' WHERE id=' . $this->q( $id ) . ' AND revoked_at IS NULL' );
		return 1 === $this->db->affected_rows;
	}

	/** @param string $thread Hilo. */
	public function erase( string $thread ): int {
		$this->db->query( 'DELETE FROM ' . $this->t( 'thread_links' ) . ' WHERE thread_a=' . $this->q( $thread ) . ' OR thread_b=' . $this->q( $thread ) );
		return $this->db->affected_rows;
	}

	/** Inserta primero y cuenta después: dos conexiones a la vez nunca pasan del tope. */
	public function reserve( string $sender, DateTimeImmutable $now, int $window, int $max ): ?string {
		$fp = bin2hex( $this->crypto->fingerprint( $sender, 'link_attempt:sender' ) );
		$this->db->query( 'INSERT INTO ' . $this->t( 'link_attempts' ) . ' (sender_fp,at) VALUES (UNHEX(' . $this->q( $fp ) . '),' . $now->getTimestamp() . ')' );
		$id = $this->db->insert_id;
		$r  = $this->db->query( 'SELECT COUNT(*) FROM ' . $this->t( 'link_attempts' ) . ' WHERE sender_fp=UNHEX(' . $this->q( $fp ) . ') AND at>' . ( $now->getTimestamp() - $window ) );
		if ( ! $r instanceof mysqli_result || (int) $r->fetch_row()[0] > $max ) {
			$this->db->query( 'DELETE FROM ' . $this->t( 'link_attempts' ) . ' WHERE id=' . $id );
			return null;
		}
		return (string) $id;
	}

	/** @param string $attempt Intento. @param bool $ok Si vinculó. */
	public function settle( string $attempt, bool $ok ): void {
		if ( $ok ) {
			$this->db->query( 'DELETE FROM ' . $this->t( 'link_attempts' ) . ' WHERE id=' . (int) $attempt );
		}
	}

	/** @param DateTimeImmutable $now Ahora. @param int $window Ventana. @param int $limit Lote. */
	public function purge( DateTimeImmutable $now, int $window, int $limit ): int {
		$this->db->query( 'DELETE FROM ' . $this->t( 'link_attempts' ) . ' WHERE at<=' . ( $now->getTimestamp() - $window ) . ' LIMIT ' . $limit );
		return $this->db->affected_rows;
	}
}

/** Almacén de códigos del ensayo, con el contrato de WEB04: solo la huella, canje atómico. */
final class C4CodeVault {
	/** @param mysqli $db Conexión. @param string $prefix Prefijo. @param Encryption $crypto Cifrado. */
	public function __construct( private mysqli $db, private string $prefix, private Encryption $crypto ) {}

	/** @return array<string,callable> */
	public function ops(): array {
		$table = '`' . $this->prefix . 'bsc_chat_web_handoff`';
		$fp    = fn( string $code ): string => bin2hex( $this->crypto->fingerprint( $code, 'web_handoff:code' ) );
		return array(
			'issue'         => function ( string $sid, string $code, DateTimeImmutable $expires ) use ( $table, $fp ): void {
				$this->db->query( "DELETE FROM {$table} WHERE sid='{$sid}'" );
				$this->db->query( "INSERT INTO {$table} (code_fp,sid,expires_at,used_at) VALUES (UNHEX('{$fp( $code )}'),'{$sid}'," . $expires->getTimestamp() . ',NULL)' );
			},
			'redeem'        => function ( string $code, DateTimeImmutable $now ) use ( $table, $fp ): ?string {
				$this->db->query( "UPDATE {$table} SET used_at=" . $now->getTimestamp() . " WHERE code_fp=UNHEX('{$fp( $code )}') AND used_at IS NULL AND expires_at>" . $now->getTimestamp() );
				if ( 1 !== $this->db->affected_rows ) {
					return null;
				}
				$r = $this->db->query( "SELECT sid FROM {$table} WHERE code_fp=UNHEX('{$fp( $code )}')" );
				return $r instanceof mysqli_result ? (string) $r->fetch_row()[0] : null;
			},
			'erase_session' => function ( string $sid ) use ( $table ): int {
				$this->db->query( "DELETE FROM {$table} WHERE sid='{$sid}'" );
				return $this->db->affected_rows;
			},
			'purge'         => fn( DateTimeImmutable $now, int $limit ): int => 0,
		);
	}
}

/**
 * Camino completo sobre MySQL desechable.
 */
function c4_database(): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
		echo "CX04 SALTADO MySQL: sin la configuración de base desechable.\n";
		return;
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link  = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	$other = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	c4_check( $link instanceof mysqli && $other instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	$prefix  = 'c' . bin2hex( random_bytes( 5 ) ) . '_';
	$created = array();
	try {
		$tables = array(
			'thread_links'  => "CREATE TABLE {$prefix}bsc_chat_thread_links (
  id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_a CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel_a VARCHAR(12) CHARACTER SET ascii NOT NULL,
  thread_b CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel_b VARCHAR(12) CHARACTER SET ascii NOT NULL,
  proof VARCHAR(12) CHARACTER SET ascii NOT NULL,
  customer_id BIGINT UNSIGNED NULL,
  linked_at BIGINT UNSIGNED NOT NULL,
  revoked_at BIGINT UNSIGNED NULL,
  revoked_by BIGINT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_pair (thread_a,thread_b),
  KEY by_b (thread_b),
  KEY by_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'link_attempts' => "CREATE TABLE {$prefix}bsc_chat_link_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sender_fp BINARY(32) NOT NULL,
  at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY by_sender (sender_fp,at),
  KEY by_time (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'web_handoff'   => "CREATE TABLE {$prefix}bsc_chat_web_handoff (
  code_fp BINARY(32) NOT NULL,
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  used_at BIGINT UNSIGNED NULL,
  PRIMARY KEY (code_fp),
  KEY by_session (sid),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		);
		foreach ( $tables as $table => $sql ) {
			c4_check( true === $link->query( $sql ), "Instalar {$table}: " . $link->error );
			$created[ $table ] = $prefix . 'bsc_chat_' . $table;
		}

		$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$clock  = new FixedClock( c4_at( '2026-12-21T15:00:00' ) );
		$store  = new C4Store( $link, $prefix, $crypto );
		$store2 = new C4Store( $other, $prefix, $crypto );
		$state  = (object) array(
			'n'        => 0,
			'sessions' => array(),
			'idents'   => array(),
			'web'      => array(),
			'phones'   => array(),
			'unphoned' => array(),
			'last_number' => null,
			'customers' => array(),
			'audit'    => array(),
			'audit_ok' => true,
		);
		$copy   = new C4Copy();
		$wa     = new ContinueOnWhatsApp(
			$clock,
			$copy,
			( new C4CodeVault( $link, $prefix, $crypto ) )->ops(),
			static fn(): bool => true,
			static fn(): string => '+57 300 987 6543',
			static fn( string $sid ): bool => true,
			static fn( string $sid ): bool => true
		);
		$build  = static fn( C4Store $s, ContinueOnWhatsApp $codes ): LinkThreads => new LinkThreads(
			$clock,
			$codes,
			$s->ops(),
			static fn( string $sid ): ?string => $state->sessions[ $sid ] ?? null,
			static fn( string $thread ): ?Identity => $state->idents[ $thread ] ?? null,
			static fn( string $thread ): ?array => $state->web[ $thread ] ?? null,
			static fn( int $customer ): array => $state->customers[ $customer ] ?? array(),
			static fn( string $thread ): ?string => $state->phones[ $thread ] ?? null,
			static function ( string $action, int $actor, string $ref ) use ( $state ): void {
				if ( ! $state->audit_ok ) {
					throw new RuntimeException( 'auditoría caída' );
				}
				$state->audit[] = array( $action, $actor, $ref );
			}
		);
		$svc    = $build( $store, $wa );
		$wa2    = new ContinueOnWhatsApp(
			$clock,
			$copy,
			( new C4CodeVault( $other, $prefix, $crypto ) )->ops(),
			static fn(): bool => true,
			static fn(): string => '+57 300 987 6543',
			static fn( string $sid ): bool => true,
			static fn( string $sid ): bool => true
		);
		$svc2   = $build( $store2, $wa2 );

		// Fábricas de hilos sintéticos.
		$uuid = static function () use ( $state ): string {
			return sprintf( '00000000-0000-4000-8000-%012d', ++$state->n );
		};
		$web  = static function ( ?int $customer = null, bool $signed_in = false ) use ( $state, $uuid ): array {
			$sid                         = bin2hex( random_bytes( 16 ) );
			$thread                      = $uuid();
			$state->sessions[ $sid ]     = $thread;
			$state->idents[ $thread ]    = new Identity( 'web', 'site', $sid );
			if ( null === $state->last_number ) {
				$state->unphoned[] = $thread;
			} else {
				$state->phones[ $thread ] = $state->last_number; // El último remitente creado es quien escribe.
			}
			$state->web[ $thread ]       = array( 'customer_signed_in' => $signed_in, 'customer_id' => $signed_in ? $customer : null );
			return array( $sid, $thread );
		};
		$wapp = static function ( string $number, ?int $customer = null, string $verified = '2026-12-21T14:59:00' ) use ( $state, $uuid ): array {
			$thread                   = $uuid();
			$identity                 = new Identity( 'whatsapp', 'acct', $number, $customer, null === $customer ? null : c4_at( $verified ) );
			$state->last_number = '+' . preg_replace( '/\D/', '', $number );
			// CAN04: el código ya no une sin un teléfono guardado. La visitante dejó el número del primer remitente que aparece después de su hilo.
			foreach ( $state->unphoned as $waiting ) {
				$state->phones[ $waiting ] ??= '+' . preg_replace( '/\D/', '', $number );
			}
			$state->unphoned = array();
			$state->idents[ $thread ] = $identity;
			if ( null !== $customer ) {
				$state->customers[ $customer ][] = array( 'id' => $thread, 'channel' => 'whatsapp' );
			}
			return array( $identity, $thread );
		};
		$code = static function ( ContinueOnWhatsApp $codes, string $sid ): string {
			$r = $codes->link( $sid, true );
			c4_check( 'ok' === $r['status'] && null !== $r['url'], 'Emitir el código.' );
			parse_str( (string) parse_url( (string) $r['url'], PHP_URL_QUERY ), $query );
			c4_check( 1 === preg_match( '/Referencia: ([A-Z0-9]{8})/', (string) $query['text'], $m ), 'El código viaja en el texto.' );
			return $m[1];
		};
		$rows = static function ( string $table ) use ( $link, $created ): int {
			$r = $link->query( "SELECT COUNT(*) FROM `{$created[ $table ]}`" );
			return $r instanceof mysqli_result ? (int) $r->fetch_row()[0] : -1;
		};
		$reset = static function () use ( $link, $created, $state, $clock ): void {
			foreach ( $created as $table ) {
				$link->query( "DELETE FROM `{$table}`" );
			}
			$state->n         = 0;
			$state->sessions  = array();
			$state->idents    = array();
			$state->web       = array();
			$state->phones    = array();
			$state->unphoned = array();
			$state->last_number = null;
			$state->customers = array();
			$state->audit     = array();
			$state->audit_ok  = true;
			$clock->set( c4_at( '2026-12-21T15:00:00' ) );
		};
		$ids = static fn( array $view ): array => array_column( $view['threads'], 'id' );

		$cases = array(
			'web a WhatsApp con el código: la asesora ve los dos hilos'    => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state, $ids ): void {
				list( $sid, $web_thread ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$text   = 'Hola, vengo de la web. Referencia: ' . $code( $wa, $sid );
				$result = $svc->from_whatsapp( $wa_thread, $sender, $text );
				c4_check( 'linked' === $result['status'] && '' === $result['reason'] && 32 === strlen( (string) $result['link_id'] ), 'Vincula: ' . json_encode( $result ) );
				foreach ( array( $web_thread, $wa_thread ) as $from ) {
					$view = $svc->view( $from );
					c4_check( array( $from ) === array_slice( $ids( $view ), 0, 1 ) && 2 === count( $view['threads'] ), 'Ve los dos hilos desde cada extremo.' );
					c4_check( 1 === count( $view['links'] ) && 'code' === $view['links'][0]['proof'], 'Una prueba, la del código.' );
				}
				$channels = array_column( $svc->view( $wa_thread )['threads'], 'channel' );
				sort( $channels );
				c4_check( array( 'web', 'whatsapp' ) === $channels, 'Cada hilo conserva su canal.' );
				c4_check( $svc->same_person( $web_thread, $wa_thread ) && $svc->same_person( $wa_thread, $web_thread ), 'Misma persona en ambos sentidos.' );
				c4_check( 1 === $rows( 'thread_links' ) && array( array( 'link_code', 0, $result['link_id'] ) ) === $state->audit, 'Una fila y una auditoría con el vínculo.' );
				$again = $svc->from_whatsapp( $wa_thread, $sender, $text );
				c4_check( 'rejected' === $again['status'] && 'invalid' === $again['reason'] && 1 === $rows( 'thread_links' ), 'El mismo mensaje reenviado no vuelve a vincular.' );
			},
			'la vinculación solo enlaza: no copia datos'                     => static function () use ( $svc, $wa, $web, $wapp, $code, $link, $created, $state ): void {
				list( $sid, $web_thread ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				$cols = $link->query( "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$created['thread_links']}'" );
				$names = $cols instanceof mysqli_result ? array_column( $cols->fetch_all( MYSQLI_ASSOC ), 'COLUMN_NAME' ) : array();
				sort( $names );
				c4_check( array( 'channel_a', 'channel_b', 'customer_id', 'id', 'linked_at', 'proof', 'revoked_at', 'revoked_by', 'thread_a', 'thread_b' ) === $names, 'La tabla solo guarda referencias: ' . implode( ',', $names ) );
				c4_check( null === $state->idents[ $web_thread ]->customer_id && null === $state->idents[ $wa_thread ]->customer_id, 'Ninguna identidad ganó cliente.' );
			},
			'código caducado'                                                => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $clock ): void {
				list( $sid ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$text = $code( $wa, $sid );
				$clock->set( $clock->now()->modify( '+3601 seconds' ) );
				$result = $svc->from_whatsapp( $wa_thread, $sender, $text );
				c4_check( 'rejected' === $result['status'] && 'invalid' === $result['reason'] && 0 === $rows( 'thread_links' ), 'Vencido no vincula.' );
			},
			'código reutilizado desde otro número'                           => static function () use ( $svc, $wa, $web, $wapp, $code, $rows ): void {
				list( $sid, $web_thread ) = $web();
				list( $first, $first_thread ) = $wapp( '573001234567' );
				list( $second, $second_thread ) = $wapp( '573009990000' );
				$text = $code( $wa, $sid );
				c4_check( 'linked' === $svc->from_whatsapp( $first_thread, $first, $text )['status'], 'La primera vincula.' );
				$result = $svc->from_whatsapp( $second_thread, $second, $text );
				c4_check( 'rejected' === $result['status'] && 'invalid' === $result['reason'], 'La segunda se rechaza.' );
				c4_check( 1 === $rows( 'thread_links' ) && ! $svc->same_person( $web_thread, $second_thread ), 'El segundo número no queda vinculado.' );
			},
			'código canjeado desde otro número: queda gastado'               => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state ): void {
				list( $sid, $web_thread ) = $web();
				$state->phones[ $web_thread ] = '+573001112222'; // El número que dejó en la web.
				list( $stranger, $stranger_thread ) = $wapp( '573009998888' );
				list( $owner, $owner_thread ) = $wapp( '573001112222' );
				$text   = $code( $wa, $sid );
				$result = $svc->from_whatsapp( $stranger_thread, $stranger, $text );
				c4_check( 'rejected' === $result['status'] && 'invalid' === $result['reason'] && 0 === $rows( 'thread_links' ), 'Otro número no vincula.' );
				$late = $svc->from_whatsapp( $owner_thread, $owner, $text );
				c4_check( 'rejected' === $late['status'] && 0 === $rows( 'thread_links' ), 'Gastado: ni la titular lo recupera.' );
				$fresh = $svc->from_whatsapp( $owner_thread, $owner, $code( $wa, $sid ) );
				c4_check( 'linked' === $fresh['status'] && 1 === $rows( 'thread_links' ), 'Con un código nuevo, la titular sí vincula.' );
			},
			'cliente verificada distinta: el código no vincula'              => static function () use ( $svc, $wa, $web, $wapp, $code, $rows ): void {
				list( $sid ) = $web( 8, true );
				list( $sender, $wa_thread ) = $wapp( '573001234567', 7 );
				$result = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'rejected' === $result['status'] && 'mismatch' === $result['reason'] && 0 === $rows( 'thread_links' ), 'Dos clientas distintas no se enlazan.' );
			},
			'fuerza bruta: tope de canjes fallidos por remitente'            => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $link, $created, $clock, $state ): void {
				list( $sid, $own_thread ) = $web();
				$state->phones[ $own_thread ] = '+573005550000'; // La dueña del código es «other».
				list( $attacker, $attacker_thread ) = $wapp( '573001234567' );
				list( $other, $other_thread ) = $wapp( '573005550000' );
				$real = $code( $wa, $sid );
				for ( $i = 1; $i <= 5; ++$i ) {
					$guess = $svc->from_whatsapp( $attacker_thread, $attacker, 'hola ' . str_repeat( chr( 65 + $i ), 7 ) . '2' );
					c4_check( 'rejected' === $guess['status'] && 'invalid' === $guess['reason'], "Intento {$i} fallido." );
				}
				$blocked = $svc->from_whatsapp( $attacker_thread, $attacker, $real );
				c4_check( 'rejected' === $blocked['status'] && 'rate_limited' === $blocked['reason'] && 0 === $rows( 'thread_links' ), 'El sexto intento se corta, aunque sea el bueno.' );
				$r = $link->query( "SELECT used_at FROM `{$created['web_handoff']}`" );
				c4_check( $r instanceof mysqli_result && null === $r->fetch_row()[0], 'Cortado antes de canjear: el código no se gastó.' );
				c4_check( 5 === $rows( 'link_attempts' ), 'Los intentos cortados no alargan el castigo.' );
				$free = $svc->from_whatsapp( $other_thread, $other, $real );
				c4_check( 'linked' === $free['status'], 'Otro remitente no se ve afectado.' );
				$clock->set( $clock->now()->modify( '+3601 seconds' ) );
				list( $sid2, $later_thread ) = $web();
				$state->phones[ $later_thread ] = '+573001234567';
				$later = $svc->from_whatsapp( $attacker_thread, $attacker, $code( $wa, $sid2 ) );
				c4_check( 'linked' === $later['status'], 'Pasada la ventana, el remitente vuelve a poder.' );
				c4_check( 0 === $rows( 'link_attempts' ) - 5, 'El intento exitoso no deja huella nueva.' );
			},
			'mensajes sin forma de código no cuentan'                        => static function () use ( $svc, $wa, $web, $wapp, $code, $rows ): void {
				list( $sid ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				foreach ( array( 'hola', 'quiero un protector solar', 'mi correo es ana@example.com', '300 123 4567', 'ABCDEFG', 'ABCDEFGHJ2' ) as $text ) {
					$r = $svc->from_whatsapp( $wa_thread, $sender, $text );
					c4_check( 'none' === $r['status'], 'Sin código: «' . $text . '».' );
				}
				c4_check( 0 === $rows( 'link_attempts' ), 'Ni un intento registrado.' );
				$ok = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'linked' === $ok['status'], 'Y el código bueno sigue valiendo.' );
			},
			'clienta con sesión iniciada frente al número verificado'        => static function () use ( $svc, $web, $wapp, $rows, $state ): void {
				list( , $web_thread ) = $web( 7, true );
				list( , $wa_thread ) = $wapp( '573001234567', 7 );
				$result = $svc->by_account( $web_thread, $wa_thread );
				c4_check( 'linked' === $result['status'] && 1 === $rows( 'thread_links' ), 'Vincula por cuenta: ' . json_encode( $result ) );
				c4_check( 'account' === $svc->view( $wa_thread )['links'][0]['proof'], 'La prueba es la cuenta.' );
				c4_check( 'link_account' === $state->audit[0][0], 'Auditado.' );
				$again = $svc->by_account( $wa_thread, $web_thread );
				c4_check( 'rejected' === $again['status'] && 'already' === $again['reason'] && 1 === $rows( 'thread_links' ), 'Repetir, en el otro orden, no duplica.' );
			},
			'por cuenta: sin sesión, otra clienta o verificación futura'     => static function () use ( $svc, $web, $wapp, $rows, $state ): void {
				list( , $guest ) = $web( 7, false );
				list( , $stale ) = $web( 7, true );
				$state->web[ $stale ]['customer_signed_in'] = false; // Un customer_id sin la marca del nonce no cuenta.
				list( , $signed_in ) = $web( 7, true );
				list( , $other_customer ) = $web( 8, true );
				list( , $verified ) = $wapp( '573001234567', 7 );
				list( , $future ) = $wapp( '573001234568', 7, '2027-01-01T00:00:00' );
				list( , $expired ) = $wapp( '573001234570', 7, '2026-12-20T15:00:00' );
				c4_check( null === $svc->recognise( $expired ), 'Un vínculo con 24 horas no da acceso a la cuenta.' );
				list( , $unverified ) = $wapp( '573001234569' );
				$cases = array(
					'invitada'       => array( $guest, $verified, 'unverified' ),
					'id sin marca de nonce' => array( $stale, $verified, 'unverified' ),
					'otra clienta'   => array( $other_customer, $verified, 'mismatch' ),
					'verifica futura' => array( $signed_in, $future, 'unverified' ),
					'verificación vencida' => array( $signed_in, $expired, 'unverified' ),
					'sin verificar'  => array( $signed_in, $unverified, 'unverified' ),
					'hilo inexistente' => array( $signed_in, '00000000-0000-4000-8000-999999999999', 'unverified' ),
					'mismo hilo'     => array( $verified, $verified, 'same_thread' ),
				);
				foreach ( $cases as $label => $case ) {
					$r = $svc->by_account( $case[0], $case[1] );
					c4_check( 'rejected' === $r['status'] && $case[2] === $r['reason'], $label . ': ' . json_encode( $r ) );
				}
				c4_check( 0 === $rows( 'thread_links' ), 'Ninguna quedó guardada.' );
			},
			'dato escrito en el chat sin verificar: se rechaza'              => static function () use ( $svc, $web, $wapp, $rows, $state ): void {
				list( , $web_thread ) = $web( 7, true );
				list( $sender, $wa_thread ) = $wapp( '573001234567' ); // Sin verificar.
				foreach ( array( 'soy Ana Pérez', 'mi correo es ana@example.com', 'mi cuenta: 7', 'mi teléfono es 573001234567', 'Referencia: AAAAAAA2' ) as $text ) {
					$r = $svc->from_whatsapp( $wa_thread, $sender, $text );
					c4_check( in_array( $r['status'], array( 'none', 'rejected' ), true ) && 'linked' !== $r['status'], 'Texto «' . $text . '» no vincula.' );
				}
				$r = $svc->by_account( $web_thread, $wa_thread );
				c4_check( 'rejected' === $r['status'] && 'unverified' === $r['reason'], 'Aunque el cliente coincida por texto, la identidad no está comprobada.' );
				c4_check( 0 === $rows( 'thread_links' ) && array() === $state->audit, 'Sin filas ni auditoría.' );
				$r = $svc->recognise_returning( $wa_thread );
				c4_check( 0 === $r['linked'] && null === $r['customer_id'], 'Sin identidad comprobada no hay reconocimiento.' );
			},
			'clienta verificada que vuelve es reconocida en cualquier canal' => static function () use ( $svc, $web, $wapp, $rows, $state ): void {
				list( , $old_wa ) = $wapp( '573001234567', 7 );
				$ig_thread                 = sprintf( '00000000-0000-4000-8000-%012d', 700 );
				$state->idents[ $ig_thread ] = new Identity( 'instagram', 'acct', 'ig-subject', 7, c4_at( '2026-12-01T00:00:00' ) );
				$state->customers[7][]     = array( 'id' => $ig_thread, 'channel' => 'instagram' );
				c4_check( 7 === $svc->recognise( $old_wa ) && 7 === $svc->recognise( $ig_thread ), 'Verificada: se reconoce en cada canal.' );
				list( , $back ) = $web( 7, true );
				c4_check( 7 === $svc->recognise( $back ), 'La sesión iniciada con nonce también reconoce.' );
				$result = $svc->recognise_returning( $back );
				c4_check( 2 === $result['linked'] && 7 === $result['customer_id'] && 2 === $rows( 'thread_links' ), 'Se enlaza con sus hilos verificados: ' . json_encode( $result ) );
				$view = $svc->view( $back );
				c4_check( 3 === count( $view['threads'] ), 'La asesora ve los tres hilos como una persona.' );
				$again = $svc->recognise_returning( $back );
				c4_check( 0 === $again['linked'] && 2 === $rows( 'thread_links' ), 'Repetir no duplica.' );
				list( , $guest ) = $web( 7, false );
				c4_check( null === $svc->recognise( $guest ) && 0 === $svc->recognise_returning( $guest )['linked'], 'Una invitada que dice ser la clienta no es reconocida.' );
				$stranger = $wapp( '573001234599' )[1];
				c4_check( null === $svc->recognise( $stranger ), 'Sin cliente verificado no hay reconocimiento.' );
			},
			'desvincular: la asesora lo deshace y queda auditado'            => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state ): void {
				list( $sid, $web_thread ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$linked = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_throws( static fn() => $svc->unlink( 0, (string) $linked['link_id'] ), 'actor_required', 'sin actor' );
				c4_check( $svc->same_person( $web_thread, $wa_thread ), 'Sin actor nada cambió.' );
				c4_check( 'not_found' === $svc->unlink( 5, str_repeat( 'f', 32 ) ) && 'not_found' === $svc->unlink( 5, 'no-es-un-id' ), 'Vínculo inexistente.' );
				c4_check( 'unlinked' === $svc->unlink( 5, (string) $linked['link_id'] ), 'Desvincula.' );
				c4_check( 1 === count( $svc->view( $wa_thread )['threads'] ) && ! $svc->same_person( $web_thread, $wa_thread ), 'Ya no son la misma persona.' );
				c4_check( 'not_found' === $svc->unlink( 5, (string) $linked['link_id'] ), 'Deshacer dos veces no repite.' );
				c4_check( 1 === $rows( 'thread_links' ), 'La fila queda revocada, no borrada.' );
				c4_check( array( 'unlink', 5, $linked['link_id'] ) === $state->audit[1], 'Auditado con la asesora y el vínculo.' );
				$again = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'rejected' === $again['status'] && 'revoked' === $again['reason'], 'Un código no revive un vínculo que la asesora deshizo.' );
				list( , $signed ) = $web( 7, true );
				list( , $verified_wa ) = $wapp( '573001234500', 7 );
				$acct = $svc->by_account( $signed, $verified_wa );
				c4_check( 'linked' === $acct['status'], 'Por cuenta vincula.' );
				$svc->unlink( 5, (string) $acct['link_id'] );
				$acct2 = $svc->by_account( $signed, $verified_wa );
				c4_check( 'rejected' === $acct2['status'] && 'revoked' === $acct2['reason'], 'Ni la cuenta lo revive.' );
				c4_check( 0 === $svc->recognise_returning( $signed )['linked'], 'El reconocimiento tampoco.' );
			},
			'auditoría caída: no se vincula ni se desvincula'                => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state ): void {
				list( $sid, $web_thread ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$state->audit_ok = false;
				$r               = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'rejected' === $r['status'] && 'unavailable' === $r['reason'] && 0 === $rows( 'thread_links' ), 'Sin auditoría no se vincula.' );
				$state->audit_ok = true;
				$ok              = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'linked' === $ok['status'], 'Con auditoría, sí.' );
				$state->audit_ok = false;
				c4_check( 'unavailable' === $svc->unlink( 5, (string) $ok['link_id'] ), 'Sin auditoría no se desvincula.' );
				$state->audit_ok = true;
				c4_check( $svc->same_person( $web_thread, $wa_thread ), 'Sigue vinculado.' );
			},
			'borrado: OPS02 elimina los vínculos del hilo'                   => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state ): void {
				list( $sid, $web_thread ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				list( $sid2, $web2 ) = $web();
				$svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				$svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid2 ) );
				c4_check( 2 === $rows( 'thread_links' ), 'Dos vínculos al mismo hilo de WhatsApp.' );
				c4_throws( static fn() => $svc->erase_thread( 0, $web_thread ), 'actor_required', 'borrar sin actor' );
				c4_check( 2 === $rows( 'thread_links' ), 'Sin actor no se borra nada.' );
				$count = $svc->erase_thread( 9, $web_thread );
				c4_check( 1 === $count && 1 === $rows( 'thread_links' ), 'Borra solo los de ese hilo.' );
				c4_check( array( 'erase', 9, 'thread:' . substr( hash( 'sha256', $web_thread ), 0, 16 ) ) === end( $state->audit ), 'Auditado con una referencia opaca, no con el hilo.' );
				c4_check( 1 === count( $svc->view( $web_thread )['threads'] ) && $svc->same_person( $wa_thread, $web2 ), 'El otro vínculo sigue.' );
				$before = count( $state->audit );
				c4_check( 0 === $svc->erase_thread( 9, 'no-existe' ) && $before + 1 === count( $state->audit ), 'Borrar lo inexistente devuelve 0 y también se audita.' );
				$state->audit_ok = false;
				try {
					$svc->erase_thread( 9, $wa_thread );
					throw new RuntimeException( 'Sin auditoría debía lanzar.' );
				} catch ( RuntimeException $error ) {
					c4_check( 'auditoría caída' === $error->getMessage() && 1 === $rows( 'thread_links' ), 'Se audita la intención antes de borrar: si falla, no se borra nada.' );
				}
				$state->audit_ok = true;
				$svc->erase_thread( 9, $wa_thread );
				c4_check( 0 === $rows( 'thread_links' ), 'Borrar el hilo de WhatsApp limpia el resto.' );
				$relink = $svc->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'linked' === $relink['status'], 'Tras borrar, una persona puede vincular otra vez.' );
			},
			'carrera: dos conexiones por el mismo par'                       => static function () use ( $svc, $svc2, $wa, $wa2, $web, $wapp, $code, $rows, $state ): void {
				list( , $web_thread ) = $web( 7, true );
				list( , $wa_thread ) = $wapp( '573001234567', 7 );
				$first  = $svc2->by_account( $web_thread, $wa_thread );
				$second = $svc->by_account( $wa_thread, $web_thread );
				c4_check( 'linked' === $first['status'] && 'rejected' === $second['status'] && 'already' === $second['reason'], 'Decide la clave única: ' . json_encode( array( $first, $second ) ) );
				c4_check( 1 === $rows( 'thread_links' ), 'Una sola fila.' );
				list( $sid, $own_thread ) = $web();
				$state->phones[ $own_thread ] = '+573001230001';
				list( $s1, $t1 ) = $wapp( '573001230001' );
				list( $s2, $t2 ) = $wapp( '573001230002' );
				$text = $code( $wa, $sid );
				$a    = $svc2->from_whatsapp( $t1, $s1, $text );
				$b    = $svc->from_whatsapp( $t2, $s2, $text );
				c4_check( 'linked' === $a['status'] && 'rejected' === $b['status'] && 'invalid' === $b['reason'], 'Un código, un solo canje entre conexiones.' );
				c4_check( 2 === $rows( 'thread_links' ), 'Solo el primer canje vinculó.' );
			},
			'carrera: el tope de intentos entre conexiones'                  => static function () use ( $store, $store2, $clock ): void {
				$reserve = $store->ops()['reserve'];
				$other   = $store2->ops()['reserve'];
				$got     = array();
				for ( $i = 0; $i < 3; ++$i ) {
					$got[] = $reserve( 'acct:5731', $clock->now(), 3600, 3 );
					$got[] = $other( 'acct:5731', $clock->now(), 3600, 3 );
				}
				$taken = array_filter( $got, static fn( ?string $id ): bool => null !== $id );
				c4_check( 3 === count( $taken ), 'Con seis intentos alternados entre dos conexiones pasan exactamente tres.' );
			},
			'la asesora ve a toda la persona: cadena de hilos'               => static function () use ( $svc, $web, $wapp, $rows, $ids ): void {
				list( , $web_a ) = $web( 7, true );
				list( , $web_b ) = $web( 7, true );
				list( , $wa_thread ) = $wapp( '573001234567', 7 );
				c4_check( 'linked' === $svc->by_account( $web_a, $wa_thread )['status'] && 'linked' === $svc->by_account( $web_b, $wa_thread )['status'], 'Dos vínculos.' );
				$view = $svc->view( $web_a );
				c4_check( 3 === count( $view['threads'] ) && 2 === count( $view['links'] ) && $web_a === $ids( $view )[0], 'Desde un extremo se llega al tercero.' );
				c4_check( $svc->same_person( $web_a, $web_b ), 'Misma persona por transitividad.' );
				c4_check( 2 === $rows( 'thread_links' ), 'Filas.' );
				$svc->unlink( 4, $view['links'][0]['id'] );
				$cut = $svc->view( $web_a );
				c4_check( count( $cut['threads'] ) < 3, 'Al deshacer uno, el tercero sale de la vista según la cadena que quede.' );
				$none = $svc->view( '00000000-0000-4000-8000-000000009999' );
				c4_check( array() === $none['links'] && 1 === count( $none['threads'] ), 'Un hilo sin vínculos se ve solo.' );
			},
			'dos clientas distintas no se unen por un tercero'               => static function () use ( $svc, $wa, $web, $wapp, $code, $rows, $state ): void {
				list( $sid1, $web1 ) = $web( 11, true );
				list( $sid2, $web2 ) = $web( 22, true );
				list( $third, $third_thread ) = $wapp( '573007770000' );
				$first  = $svc->from_whatsapp( $third_thread, $third, $code( $wa, $sid1 ) );
				$audits = count( $state->audit );
				$second = $svc->from_whatsapp( $third_thread, $third, $code( $wa, $sid2 ) );
				c4_check( 'linked' === $first['status'], 'El primer canje une un hilo sin cliente.' );
				c4_check( 'rejected' === $second['status'] && 'mismatch' === $second['reason'], 'El segundo canje junta dos clientas: ' . json_encode( $second ) );
				c4_check( ! $svc->same_person( $web1, $web2 ) && 1 === $rows( 'thread_links' ) && $audits === count( $state->audit ), 'Sin vínculo y sin auditoría de más.' );
				c4_check( null === $svc->recognise( $third_thread ), 'El tercero no es reconocido como clienta alguna.' );
				c4_check( 11 === $svc->recognise( $web1 ) && 22 === $svc->recognise( $web2 ), 'Cada clienta sigue reconocida.' );
				$by_account = $svc->by_account( $web1, $web2 );
				c4_check( 'mismatch' === $by_account['reason'], 'Por cuenta tampoco.' );
			},
			'un vínculo por código no autoriza datos privados'                => static function () use ( $svc, $wa, $web, $wapp, $code, $state ): void {
				list( $sid, $web_thread ) = $web( 11, true );
				list( $third, $third_thread ) = $wapp( '573008880000' );
				c4_check( 'linked' === $svc->from_whatsapp( $third_thread, $third, $code( $wa, $sid ) )['status'], 'Continuidad de conversación.' );
				c4_check( $svc->same_person( $web_thread, $third_thread ), 'La asesora ve los dos hilos.' );
				c4_check( null === $svc->recognise( $third_thread ), 'Pero el tercero no queda reconocido como la clienta.' );
				// Se verifica después como otra clienta: no se une a un grupo que ya tiene una.
				$state->idents[ $third_thread ] = new Identity( 'whatsapp', 'acct', '573008880000', 33, c4_at( '2026-12-21T14:59:00' ) );
				list( , $other ) = $wapp( '573008880001', 33 );
				$result = $svc->recognise_returning( $third_thread );
				c4_check( 0 === $result['linked'] && 33 === $result['customer_id'], 'No se une una segunda clienta: ' . json_encode( $result ) );
				c4_check( null === $svc->recognise( $third_thread ), 'Un grupo con dos clientas no reconoce a ninguna.' );
				c4_check( ! $svc->same_person( $third_thread, $other ), 'Y no se vincula con la segunda.' );
			},
			'cada candidato probado cuenta como un intento'                   => static function () use ( $svc, $wa, $web, $wapp, $code, $rows ): void {
				list( $sid ) = $web();
				list( $sender, $thread ) = $wapp( '573001234567' );
				$real = $code( $wa, $sid );
				$r    = $svc->from_whatsapp( $thread, $sender, 'AAAAAAA2 BBBBBBB2 CCCCCCC2 DDDDDDD2' );
				c4_check( 'invalid' === $r['reason'] && 3 === $rows( 'link_attempts' ), 'Un mensaje prueba como máximo tres y cuenta tres.' );
				$r = $svc->from_whatsapp( $thread, $sender, 'EEEEEEE2 FFFFFFF2' );
				c4_check( 'invalid' === $r['reason'] && 5 === $rows( 'link_attempts' ), 'El tope no se pasa: quedan en 5.' );
				$blocked = $svc->from_whatsapp( $thread, $sender, $real );
				c4_check( 'rate_limited' === $blocked['reason'] && 5 === $rows( 'link_attempts' ), 'Sexta conjetura cortada y sin dejar filas de más.' );
			},
			'con un candidato bueno entre falsos solo se perdona el bueno'    => static function () use ( $svc, $wa, $web, $wapp, $code, $rows ): void {
				list( $sid ) = $web();
				list( $sender, $thread ) = $wapp( '573001234567' );
				$r = $svc->from_whatsapp( $thread, $sender, 'AAAAAAA2 BBBBBBB2 ' . $code( $wa, $sid ) );
				c4_check( 'linked' === $r['status'] && 2 === $rows( 'link_attempts' ), 'Las dos conjeturas falsas siguen contando.' );
			},
			'el tope usa el número canónico, no el formato'                   => static function () use ( $svc, $wapp, $rows ): void {
				$total = 0;
				foreach ( array( '573001112233', '+573001112233', '57 300 111 2233', '573001112233 ' ) as $i => $format ) {
					list( $sender, $thread ) = $wapp( $format );
					$r = $svc->from_whatsapp( $thread, $sender, 'HHHHHH' . chr( 65 + $i ) . '2' );
					if ( 'invalid' === $r['reason'] ) {
						++$total;
					}
				}
				c4_check( 4 === $total, 'Cuatro conjeturas pasan.' );
				list( $sender, $thread ) = $wapp( '+57 (300) 111-2233' );
				c4_check( 'invalid' === $svc->from_whatsapp( $thread, $sender, 'JJJJJJJ2' )['reason'], 'Quinta pasa.' );
				c4_check( 'rate_limited' === $svc->from_whatsapp( $thread, $sender, 'KKKKKKK2' )['reason'] && 5 === $rows( 'link_attempts' ), 'La sexta, con otro formato del mismo número, se corta.' );
			},
			'la vista no deja vínculos con un extremo fuera'                  => static function () use ( $svc, $web ): void {
				$chain = array();
				for ( $i = 0; $i < 25; ++$i ) {
					$chain[] = $web( 44, true )[1];
				}
				for ( $i = 0; $i < 24; ++$i ) {
					$svc->by_account( $chain[ $i ], $chain[ $i + 1 ] );
				}
				$svc->by_account( $chain[24], $chain[0] );
				$view  = $svc->view( $chain[12] );
				$shown = array_column( $view['threads'], 'id' );
				c4_check( count( $shown ) <= 20, 'Tope de hilos.' );
				foreach ( $view['links'] as $item ) {
					c4_check( 2 === count( $item['threads'] ) && array() === array_diff( $item['threads'], $shown ), 'Cada vínculo mostrado tiene sus dos extremos en la vista.' );
				}
			},
			'purga de intentos viejos'                                       => static function () use ( $svc, $wa, $web, $wapp, $rows, $clock ): void {
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$svc->from_whatsapp( $wa_thread, $sender, 'ABCDEFG2' );
				c4_check( 1 === $rows( 'link_attempts' ) && 0 === $svc->purge(), 'Reciente: no se purga.' );
				$clock->set( $clock->now()->modify( '+3601 seconds' ) );
				c4_check( 1 === $svc->purge() && 0 === $rows( 'link_attempts' ), 'Vencido: se purga.' );
			},
			'contrato: falta una operación del almacén'                      => static function () use ( $build, $store, $wa ): void {
				$ops = $store->ops();
				unset( $ops['reserve'] );
				c4_throws(
					static fn() => new LinkThreads( new FixedClock( c4_at( '2026-12-21T15:00:00' ) ), $wa, $ops, static fn() => null, static fn() => null, static fn() => null, static fn() => array(), static fn() => null, static fn() => null ),
					'invalid_store',
					'almacén incompleto'
				);
			},
			'el almacén que falla no vincula por error'                      => static function () use ( $web, $wapp, $wa, $code, $store, $clock, $state, $rows ): void {
				list( $sid ) = $web();
				list( $sender, $wa_thread ) = $wapp( '573001234567' );
				$ops         = $store->ops();
				$ops['link'] = static function ( ThreadLink $link ): string {
					throw new RuntimeException( 'base caída' );
				};
				$broken = new LinkThreads(
					$clock,
					$wa,
					$ops,
					static fn( string $sid ): ?string => $state->sessions[ $sid ] ?? null,
					static fn( string $thread ): ?Identity => $state->idents[ $thread ] ?? null,
					static fn( string $thread ): ?array => $state->web[ $thread ] ?? null,
					static fn( int $customer ): array => array(),
					static fn( string $thread ): ?string => $state->phones[ $thread ] ?? null,
					static function ( string $action, int $actor, string $ref ): void {}
				);
				$r = $broken->from_whatsapp( $wa_thread, $sender, $code( $wa, $sid ) );
				c4_check( 'rejected' === $r['status'] && 'unavailable' === $r['reason'] && 0 === $rows( 'thread_links' ), 'Falla cerrada.' );
			},
		);

		$run = 0;
		foreach ( array( $cases, array_reverse( $cases, true ) ) as $round => $list ) {
			foreach ( $list as $label => $case ) {
				$reset();
				try {
					$case();
				} catch ( Throwable $error ) {
					throw new RuntimeException( ( 0 === $round ? '' : '[orden inverso] ' ) . $label . ': ' . $error->getMessage(), 0, $error );
				}
				++$run;
			}
		}
		echo "CX04 base: {$run} casos en ambos órdenes.\n";
	} finally {
		foreach ( $created as $table ) {
			$link->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$left = $link->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		c4_check( $left instanceof mysqli_result && '0' === (string) $left->fetch_row()[0], 'Sin residuos en la base.' );
	}
}

c4_domain();
c4_database();
echo "CX04 OK\n";

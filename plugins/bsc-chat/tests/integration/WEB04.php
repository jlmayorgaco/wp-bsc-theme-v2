<?php
/**
 * Fuera de horario y continuidad a WhatsApp (WEB04).
 *
 * Primero las reglas puras (teléfono colombiano, textos y marcadores). Después, con la base desechable, el camino
 * completo sobre los almacenes reales de hilos: dejar el contacto crea una espera con motivo, sin autorización no se
 * guarda nada, el enlace de WhatsApp no lleva datos personales y el código de un solo uso se canjea una vez.
 * Datos sintéticos y sin red. Cada caso parte de tablas vacías: la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\BusinessHours;
use BSC\Chat\Application\Assistant\ColombianHolidays;
use BSC\Chat\Application\Web\ContinueOnWhatsApp;
use BSC\Chat\Application\Web\LeaveContact;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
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
function w4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Instante UTC.
 *
 * @param string $text Fecha y hora UTC.
 */
function w4_at( string $text ): DateTimeImmutable {
	return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
}

/**
 * Horario de lunes a viernes, de 8:00 a 18:00 en Bogotá.
 */
function w4_hours(): BusinessHours {
	$day = array( array( '08:00', '18:00' ) );
	return BusinessHours::from_array( array( 'weekly' => array( 'mon' => $day, 'tue' => $day, 'wed' => $day, 'thu' => $day, 'fri' => $day ) ) );
}

/**
 * Sustituto del catálogo compilado con las reglas de MarkdownReplies: clave conocida, marcadores permitidos,
 * ninguno sin valor y texto plano. Lee el `.md` fuente, así que no depende de `generated/copy.php`.
 */
final class W4Copy implements ReplyComposer {
	/** Marcadores que hay que registrar en `tools/build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS`. */
	public const MARKERS = array( 'web-offline' => array( 'code' ) );

	/** Veces que se compuso un texto. */
	public int $calls = 0;

	/** Sección que el catálogo no trae, para probar un catálogo incompleto. */
	public ?string $drop = null;

	/**
	 * Compone un texto.
	 *
	 * @param string                $template Clave.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Con los mismos códigos que el catálogo real.
	 */
	public function render( string $template, array $variables = array() ): string {
		++$this->calls;
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $template . '.md' );
		if ( null !== $this->drop ) {
			$text = (string) preg_replace( '/^## ' . $this->drop . '\R.*?(?=^## |\z)/ms', '', $text );
		}
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) || 1 !== preg_match( '//u', $text ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $marker ) use ( $values ): string {
				if ( ! array_key_exists( $marker[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$text
		);
		return trim( strtr( $text, $values ) );
	}
}

/**
 * Secciones `## nombre` del catálogo.
 *
 * @param W4Copy $copy Catálogo.
 * @return array<string,string>
 */
function w4_sections( W4Copy $copy ): array {
	$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $copy->render( 'web-offline', array( 'code' => '{{code}}' ) ), -1, PREG_SPLIT_DELIM_CAPTURE );
	$out   = array();
	for ( $i = 1, $n = count( $parts ); $i + 1 < $n; $i += 2 ) {
		$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
	}
	return $out;
}

// ------------------------------------------------------------------ reglas puras

/** Teléfonos: lo que se acepta y su forma normal, y lo que se rechaza. */
function w4_phones(): void {
	$valid = array(
		'300 123 4567'        => '+573001234567',
		'3001234567'          => '+573001234567',
		'300-123-4567'        => '+573001234567',
		'+57 300 123 4567'    => '+573001234567',
		'+573001234567'       => '+573001234567',
		'573001234567'        => '+573001234567',
		'0057 300 123 4567'   => '+573001234567',
		' 315.123.4567 '      => '+573151234567',
		'350 123 4567'        => '+573501234567',
		'(601) 234-5678'      => '+576012345678',
		'+57 604 234 5678'    => '+576042345678',
	);
	foreach ( $valid as $raw => $normal ) {
		w4_check( LeaveContact::normalize_phone( (string) $raw ) === $normal, "Teléfono válido «{$raw}»." );
	}
	$invalid = array(
		'',
		'   ',
		'abc',
		'12345',
		'300123456',                  // Falta un dígito.
		'30012345678',                // Sobra un dígito.
		'3333333333',                 // Diez dígitos iguales.
		'0000000000',
		'100 123 4567',               // No empieza por 3 ni por 60.
		'360 123 4567',               // Prefijo móvil inexistente.
		'600 123 4567',               // Fijo sin ciudad.
		'+1 305 555 1234',            // Estados Unidos.
		'+34 612 345 678',            // España.
		'+52 55 1234 5678',           // México.
		'+58 412 123 4567',           // Venezuela.
		'+57 +300 123 4567',
		'300 123 4567 ext 2',
		'300 123 4567; DROP TABLE x',
		'<b>3001234567</b>',
		"3001234567\n3001234568",
		'+5730012345678901234567890123',
		'00 300 123 4567',
		'57 57 300 123 4567',
	);
	foreach ( $invalid as $raw ) {
		w4_check( null === LeaveContact::normalize_phone( $raw ), 'Teléfono inválido o extranjero: «' . addcslashes( $raw, "\n" ) . '».' );
	}
}

/** Textos: secciones, marcadores y promesas que no se pueden hacer. */
function w4_copy( W4Copy $copy ): void {
	$sections = w4_sections( $copy );
	$needed   = array(
		'closed',
		'offer',
		'consent',
		'saved',
		'duplicate',
		'withdrawn',
		'withdraw_none',
		'consent_required',
		'consent_stale',
		'unverified',
		'taken_notice',
		'invalid_phone',
		'invalid_data',
		'not_offline',
		'rate_limited',
		'session_expired',
		'unavailable',
		'busy',
		'whatsapp_offer',
		'whatsapp_text_plain',
		'whatsapp_text',
		'no_number',
	);
	foreach ( $needed as $name ) {
		w4_check( isset( $sections[ $name ] ) && '' !== $sections[ $name ], "Falta la sección {$name}." );
	}
	w4_check( array() === array_diff( array_keys( $sections ), $needed ), 'Secciones que el código no usa: ' . implode( ',', array_diff( array_keys( $sections ), $needed ) ) );
	w4_check( 1 === preg_match_all( '/\{\{([a-z_]+)\}\}/', (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/web-offline.md' ), $found ) && array( 'code' ) === $found[1], 'Solo existe el marcador code, en una sola sección.' );
	w4_check( str_contains( $sections['whatsapp_text'], '{{code}}' ) && ! str_contains( $sections['whatsapp_text_plain'], '{{code}}' ), 'El código solo está en whatsapp_text.' );
	// La autorización dice la finalidad, que no hay publicidad y la retención que el código aplica.
	w4_check( str_contains( $sections['consent'], 'publicidad' ) && str_contains( $sections['consent'], (string) LeaveContact::RETENTION_DAYS . ' días' ), 'La autorización menciona publicidad y retención.' );
	w4_check( 30 === LeaveContact::RETENTION_DAYS, 'Retención de 30 días.' );
	// Ningún texto promete una hora ni pide el número por el chat.
	foreach ( $sections as $name => $text ) {
		w4_check( 1 !== preg_match( '/\d{1,2}:\d{2}|\bgratis\b|\boferta\b|\bdescuento\b/iu', $text ), "La sección {$name} no promete hora ni vende." );
	}
}

/**
 * Registra qué operaciones del almacén se invocan.
 *
 * @param array<string,callable> $ops Operaciones.
 * @param object                 $state Estado de la prueba con `calls`.
 * @return array<string,Closure>
 */
function w4_spy( array $ops, object $state ): array {
	$out = array();
	foreach ( $ops as $name => $op ) {
		$out[ $name ] = static function ( mixed ...$args ) use ( $state, $name, $op ): mixed {
			$state->calls[] = $name;
			return $op( ...$args );
		};
	}
	return $out;
}

/** Festivos de Colombia: los fijos, los trasladados al lunes y los de Semana Santa. */
function w4_holidays(): void {
	$yes = array( '2026-01-01', '2026-01-12', '2026-04-02', '2026-04-03', '2026-05-01', '2026-12-08', '2026-12-25', '2027-01-01' );
	$no  = array( '2026-01-06', '2026-04-04', '2026-12-24', '2026-12-26', '2026-12-18' );
	foreach ( $yes as $day ) {
		w4_check( ColombianHolidays::is_holiday( new DateTimeImmutable( $day . ' 10:00', new DateTimeZone( 'America/Bogota' ) ) ), "Festivo {$day}." );
	}
	foreach ( $no as $day ) {
		w4_check( ! ColombianHolidays::is_holiday( new DateTimeImmutable( $day . ' 10:00', new DateTimeZone( 'America/Bogota' ) ) ), "No festivo {$day}." );
	}
	// Acepta cualquier zona: se evalúa el día de Bogotá (2026-12-26 03:00 UTC es el 25 por la noche en Bogotá).
	w4_check( ColombianHolidays::is_holiday( new DateTimeImmutable( '2026-12-26 03:00', new DateTimeZone( 'UTC' ) ) ), 'El día se mide en Bogotá.' );
}

// ------------------------------------------------------------------ dobles con la base real

/** Adaptador CLI de la conexión real, con la parte de wpdb que usan los almacenes. */
final class W4Connection {
	public string $last_error = '';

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
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = 'ARRAY_A' ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = 'ARRAY_A' ): ?array {
		$rows = $this->get_results( $sql, $format );
		return $rows[0] ?? null;
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}

/**
 * Almacén de contactos del ensayo: el contrato que la capa de infraestructura debe cumplir. Cifra el teléfono y el
 * nombre, busca por huella con clave y deja que las claves únicas decidan la repetición, también entre conexiones.
 */
final class W4ContactVault {
	/** @param W4Connection $db Conexión. @param Encryption $crypto Cifrado. */
	public function __construct( private W4Connection $db, private Encryption $crypto ) {}

	/** Las operaciones como las espera `LeaveContact`. @return array<string,callable> */
	public function ops(): array {
		return array(
			'save'       => $this->save( ... ),
			'for_thread' => $this->for_thread( ... ),
			'withdraw'   => $this->withdraw( ... ),
			'export'     => $this->export( ... ),
			'erase'      => $this->erase( ... ),
			'purge'      => $this->purge( ... ),
		);
	}

	/** Tabla. */
	private function table(): string {
		return $this->db->prefix . 'bsc_chat_web_contacts';
	}

	/** @param string $phone Teléfono normal. */
	private function fingerprint( string $phone ): string {
		return bin2hex( $this->crypto->fingerprint( $phone, 'web_contact:phone' ) );
	}

	/**
	 * Cifra con el identificador de la fila como contexto. La fila se inserta vacía para conocer el id y se
	 * completa en la misma operación. Solo la clave duplicada se trata como resultado; cualquier otro error se lanza.
	 */
	public function save( string $sid, string $thread_id, string $phone, ?string $name, string $preference, string $consent_version, string $consent_hash, DateTimeImmutable $at, DateTimeImmutable $expires ): string {
		$fp      = $this->fingerprint( $phone );
		$payload = (string) json_encode( array( 'phone' => $phone, 'name' => $name ) );
		$mine    = $this->db->get_row( $this->db->prepare( "SELECT id,HEX(phone_fp) AS fp FROM `{$this->table()}` WHERE sid=%s FOR UPDATE", $sid ) );
		if ( null !== $mine ) {
			if ( strtolower( (string) $mine['fp'] ) === $fp ) {
				return 'unchanged';
			}
			$sql = $this->db->prepare(
				"UPDATE `{$this->table()}` SET thread_id=%s,phone_fp=UNHEX(%s),contact_cipher=%s,preference=%s,consent_version=%s,consent_hash=%s,created_at=%d,expires_at=%d WHERE id=%d",
				$thread_id,
				$fp,
				$this->crypto->encrypt( $payload, 'web_contact:' . $mine['id'] ),
				$preference,
				$consent_version,
				$consent_hash,
				$at->getTimestamp(),
				$expires->getTimestamp(),
				(int) $mine['id']
			);
			return $this->outcome( $this->db->query( $sql ), 'updated' );
		}
		$sql = $this->db->prepare(
			"INSERT INTO `{$this->table()}` (sid,thread_id,phone_fp,contact_cipher,preference,purpose,verified,consent_version,consent_hash,created_at,expires_at) VALUES (%s,%s,UNHEX(%s),'',%s,'service_callback',0,%s,%s,%d,%d)",
			$sid,
			$thread_id,
			$fp,
			$preference,
			$consent_version,
			$consent_hash,
			$at->getTimestamp(),
			$expires->getTimestamp()
		);
		$done = $this->outcome( $this->db->query( $sql ), 'created' );
		if ( 'created' !== $done ) {
			return $done;
		}
		$id = (int) $this->db->connection->insert_id;
		$this->db->query( $this->db->prepare( "UPDATE `{$this->table()}` SET contact_cipher=%s WHERE id=%d", $this->crypto->encrypt( $payload, 'web_contact:' . $id ), $id ) );
		return 'created';
	}

	/**
	 * Traduce el resultado de una escritura: la clave duplicada del teléfono es `taken`; lo demás que falle se lanza.
	 *
	 * @param int|bool $result Resultado de la consulta.
	 * @param string   $ok Valor si salió bien.
	 * @throws RuntimeException Si falló por otra causa.
	 */
	private function outcome( int|bool $result, string $ok ): string {
		if ( false !== $result ) {
			return $ok;
		}
		if ( 1062 === $this->db->connection->errno && str_contains( $this->db->connection->error, 'one_per_phone' ) ) {
			return 'taken';
		}
		throw new RuntimeException( 'contact_store_failed: ' . $this->db->connection->error );
	}

	public function for_thread( string $thread_id ): ?array {
		$row = $this->db->get_row( $this->db->prepare( "SELECT id,contact_cipher,preference,created_at FROM `{$this->table()}` WHERE thread_id=%s ORDER BY id DESC LIMIT 1", $thread_id ) );
		if ( null === $row ) {
			return null;
		}
		$data = json_decode( $this->crypto->decrypt( (string) $row['contact_cipher'], 'web_contact:' . $row['id'] ), true );
		return array(
			'phone'      => (string) $data['phone'],
			'name'       => $data['name'],
			'preference' => (string) $row['preference'],
			'left_at'    => gmdate( 'c', (int) $row['created_at'] ),
		);
	}

	public function withdraw( string $sid ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) );
	}

	public function export( string $phone, int $limit ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,contact_cipher,preference,purpose,consent_version,created_at,expires_at FROM `{$this->table()}` WHERE phone_fp=UNHEX(%s) ORDER BY id LIMIT %d", $this->fingerprint( $phone ), $limit ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$data  = json_decode( $this->crypto->decrypt( (string) $row['contact_cipher'], 'web_contact:' . $row['id'] ), true );
			$out[] = array(
				'id'    => 'web-contact-' . $row['id'],
				'label' => 'Contacto dejado fuera de horario',
				'value' => 'Teléfono: ' . $data['phone'] . '; nombre: ' . ( $data['name'] ?? 'no indicado' ) . '; preferencia: ' . $row['preference'] . '; verificado: no; finalidad: ' . $row['purpose'] . '; autorización: ' . $row['consent_version'] . '; publicidad: no; se borra el ' . gmdate( 'Y-m-d', (int) $row['expires_at'] ),
			);
		}
		return $out;
	}

	public function erase( string $phone, int $limit ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE phone_fp=UNHEX(%s) LIMIT %d", $this->fingerprint( $phone ), $limit ) );
	}

	public function purge( DateTimeImmutable $now, int $limit ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE expires_at<=%d LIMIT %d", $now->getTimestamp(), $limit ) );
	}
}

/** Almacén de códigos de un solo uso del ensayo: solo guarda la huella del código, nunca el código. */
final class W4CodeVault {
	/** @param W4Connection $db Conexión. @param Encryption $crypto Cifrado. */
	public function __construct( private W4Connection $db, private Encryption $crypto ) {}

	/** Las operaciones como las espera `ContinueOnWhatsApp`. @return array<string,callable> */
	public function ops(): array {
		return array(
			'issue'         => $this->issue( ... ),
			'redeem'        => $this->redeem( ... ),
			'erase_session' => $this->erase_session( ... ),
			'purge'         => $this->purge( ... ),
		);
	}

	/** Tabla. */
	private function table(): string {
		return $this->db->prefix . 'bsc_chat_web_handoff';
	}

	/** @param string $code Código. */
	private function fingerprint( string $code ): string {
		return bin2hex( $this->crypto->fingerprint( $code, 'web_handoff:code' ) );
	}

	public function issue( string $sid, string $code, DateTimeImmutable $expires ): void {
		$this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) );
		$this->db->query( $this->db->prepare( "INSERT INTO `{$this->table()}` (code_fp,sid,expires_at,used_at) VALUES (UNHEX(%s),%s,%d,NULL)", $this->fingerprint( $code ), $sid, $expires->getTimestamp() ) );
	}

	public function redeem( string $code, DateTimeImmutable $now ): ?string {
		$fp  = $this->fingerprint( $code );
		$won = $this->db->query( $this->db->prepare( "UPDATE `{$this->table()}` SET used_at=%d WHERE code_fp=UNHEX(%s) AND used_at IS NULL AND expires_at>%d", $now->getTimestamp(), $fp, $now->getTimestamp() ) );
		if ( 1 !== $won ) {
			return null;
		}
		return $this->db->get_var( $this->db->prepare( "SELECT sid FROM `{$this->table()}` WHERE code_fp=UNHEX(%s)", $fp ) );
	}

	public function erase_session( string $sid ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) );
	}

	public function purge( DateTimeImmutable $now, int $limit ): int {
		return (int) $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE expires_at<=%d OR used_at IS NOT NULL LIMIT %d", $now->getTimestamp(), $limit ) );
	}
}

/**
 * Camino completo sobre MySQL desechable.
 */
function w4_database( W4Copy $copy ): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
		echo "WEB04 SALTADO MySQL: sin la configuración de base desechable.\n";
		return;
	}
	define( 'ARRAY_A', 'ARRAY_A' );
	class_alias( W4Connection::class, 'wpdb' );
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
			return json_encode( $data, $flags, $depth );
		}
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	w4_check( $link instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	$other = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	w4_check( $other instanceof mysqli, 'Segunda conexión.' );
	$prefix  = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db      = new W4Connection( $link, $prefix );
	$db2     = new W4Connection( $other, $prefix );
	$created = array();
	try {
		$templates = require dirname( __DIR__, 2 ) . '/migrations/001_tables.php';
		foreach ( array( 'identities', 'threads', 'messages', 'reads', 'changes' ) as $table ) {
			$sql = str_replace( array( '{prefix}', '{charset}', '{collate}' ), array( $prefix, 'utf8mb4', 'utf8mb4_unicode_520_ci' ), $templates[ $table ] );
			w4_check( true === $link->query( $sql ), "Instalar {$table}: " . $link->error );
			$created[ $table ] = $prefix . 'bsc_chat_' . $table;
		}
		// Tablas propuestas para el contacto y el código. La migración real la escribe el coordinador al conectar.
		$own = array(
			'web_contacts' => "CREATE TABLE {$prefix}bsc_chat_web_contacts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  thread_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  phone_fp BINARY(32) NOT NULL,
  contact_cipher MEDIUMBLOB NOT NULL,
  preference VARCHAR(12) CHARACTER SET ascii NOT NULL,
  purpose VARCHAR(24) CHARACTER SET ascii NOT NULL,
  verified TINYINT UNSIGNED NOT NULL DEFAULT 0,
  consent_version VARCHAR(48) CHARACTER SET ascii NOT NULL,
  consent_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY one_per_session (sid),
  UNIQUE KEY one_per_phone (phone_fp),
  KEY by_thread (thread_id),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			'web_handoff'  => "CREATE TABLE {$prefix}bsc_chat_web_handoff (
  code_fp BINARY(32) NOT NULL,
  sid CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  used_at BIGINT UNSIGNED NULL,
  PRIMARY KEY (code_fp),
  KEY by_session (sid),
  KEY by_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		);
		foreach ( $own as $table => $sql ) {
			w4_check( true === $link->query( $sql ), "Instalar {$table}: " . $link->error );
			$created[ $table ] = $prefix . 'bsc_chat_' . $table;
		}

		$work   = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
		$audit  = new BSC\Chat\Infrastructure\Db\AuditStore( $db, $work );
		$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$chat   = new BSC\Chat\Infrastructure\Db\ChatStore( $db, $work, $crypto, $audit );
		$clock  = new FixedClock( w4_at( '2026-12-21T23:30:00' ) ); // Lunes 18:30 en Bogotá: cerrado.
		$vault  = new W4ContactVault( $db, $crypto );
		$codes  = new W4CodeVault( $db, $crypto );
		$state  = (object) array(
			'enabled'  => true,
			'hours'    => true,
			'alive'    => true,
			'limit'    => 3,
			'hits'     => array(),
			'rate_err' => false,
			'notices'  => array(),
			'notify'   => true,
			'audit'    => array(),
			'notes'    => array(),
			'calls'    => array(),
			'number'   => '+57 300 987 6543',
			'opening'  => 'Ahora estamos fuera de horario. Una asesora te responderá mañana a las 8:00 a. m.',
		);
		$open_at = w4_at( '2026-12-21T15:00:00' ); // Lunes 10:00 en Bogotá: abierto.
		$closed  = w4_at( '2026-12-21T23:30:00' );

		$leave = new LeaveContact(
			$chat,
			$work,
			$clock,
			$copy,
			w4_spy( $vault->ops(), $state ),
			static fn(): bool => $state->enabled,
			static fn(): ?BusinessHours => $state->hours ? w4_hours() : null,
			static fn( string $sid ): bool => $state->alive,
			static function ( string $sid ) use ( $state ): bool {
				if ( $state->rate_err ) {
					throw new RuntimeException( 'contador caído' );
				}
				$state->hits[ $sid ] = ( $state->hits[ $sid ] ?? 0 ) + 1;
				return $state->hits[ $sid ] <= $state->limit;
			},
			static function ( Conversation $thread, string $note ) use ( $state ): void {
				if ( ! $state->notify ) {
					throw new RuntimeException( 'aviso caído' );
				}
				$state->notices[] = $thread->id;
				$state->notes[]   = $note;
			},
			static fn(): string => $state->opening,
			static function ( string $action, int $actor, int $count ) use ( $state ): void {
				$state->audit[] = array( $action, $actor, $count );
			}
		);
		$wa = new ContinueOnWhatsApp(
			$clock,
			$copy,
			$codes->ops(),
			static fn(): bool => $state->enabled,
			static fn(): ?string => $state->number,
			static fn( string $sid ): bool => $state->alive,
			static function ( string $sid ) use ( $state ): bool {
				$state->hits[ 'wa' . $sid ] = ( $state->hits[ 'wa' . $sid ] ?? 0 ) + 1;
				return $state->hits[ 'wa' . $sid ] <= $state->limit;
			}
		);

		$count   = static function ( string $table ) use ( $link, $created ): int {
			$r = $link->query( "SELECT COUNT(*) FROM `{$created[ $table ]}`" );
			return $r instanceof mysqli_result ? (int) $r->fetch_row()[0] : -1;
		};
		$reset   = static function () use ( $link, $created, $state, $clock, $copy, $closed ): void {
			foreach ( array( 'web_contacts', 'web_handoff', 'messages', 'reads', 'changes', 'threads', 'identities' ) as $table ) {
				w4_check( true === $link->query( "DELETE FROM `{$created[ $table ]}`" ), 'Vaciar ' . $table . ': ' . $link->error );
			}
			$state->enabled  = true;
			$state->hours    = true;
			$state->alive    = true;
			$state->limit    = 1000;
			$state->hits     = array();
			$state->rate_err = false;
			$state->notices  = array();
			$state->notify   = true;
			$state->audit    = array();
			$state->notes    = array();
			$state->calls    = array();
			$copy->drop      = null;
			$state->number   = '+57 300 987 6543';
			$clock->set( $closed );
			$copy->calls     = 0;
		};
		$sid     = static fn( int $n ): string => sprintf( '%032x', $n );
		$chash   = hash( 'sha256', w4_sections( $copy )['consent'] );
		$input   = static fn( array $over = array() ): array => array_merge(
			array(
				'phone'           => '300 123 4567',
				'name'            => 'María Pérez',
				'preference'      => 'whatsapp',
				'consent'         => true,
				'consent_version' => LeaveContact::CONSENT_VERSION,
				'consent_hash'    => $chash,
			),
			$over
		);
		$thread_row = static function ( string $session ) use ( $link, $created ): ?array {
			$identity = $link->query( "SELECT id FROM `{$created['identities']}`" );
			$ids      = $identity instanceof mysqli_result ? array_column( $identity->fetch_all( MYSQLI_ASSOC ), 'id' ) : array();
			$r        = $link->query( "SELECT t.id,t.state,t.reason FROM `{$created['threads']}` t" );
			$rows     = $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
			return 1 === count( $rows ) && 1 === count( $ids ) ? $rows[0] : null;
		};
		$sections = w4_sections( $copy );
		$says     = static fn( array $result, string $section ): bool => $result['message'] === $sections[ $section ];
		$nothing  = static fn(): bool => 0 === $count( 'web_contacts' ) && 0 === $count( 'identities' ) && 0 === $count( 'threads' ) && 0 === $count( 'messages' ) && 0 === $count( 'web_handoff' );

		$cases = array(
			'camino normal: el contacto crea una espera con motivo y la asesora lo lee' => static function () use ( $leave, $state, $reset, $sid, $input, $thread_row, $says, $count, $link, $created, $crypto, $clock, $copy ): void {
				$reset();
				$offer = $leave->offer();
				w4_check( true === $offer['offline'] && str_contains( $offer['text'], 'fuera de horario' ) && str_contains( $offer['text'], 'mañana' ), 'La oferta dice que está fuera de horario y cuándo vuelve.' );
				w4_check( $offer['consent_version'] === LeaveContact::CONSENT_VERSION && str_contains( $offer['consent'], 'publicidad' ) && hash( 'sha256', $offer['consent'] ) === $offer['consent_hash'], 'La oferta trae el texto, la versión y la huella de la autorización.' );
				$r = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'saved' === $r['status'] && '' === $r['reason'] && str_contains( $r['message'], 'guardamos tu contacto' ), 'Guardado: ' . json_encode( $r ) );
				$row = $thread_row( $sid( 1 ) );
				w4_check( null !== $row && 'waiting' === $row['state'] && LeaveContact::REASON === $row['reason'] && 'offline_contact' === $row['reason'], 'Espera con motivo.' );
				w4_check( array( $row['id'] ) === $state->notices && array( w4_sections( $copy )['unverified'] ) === $state->notes, 'Un aviso al equipo, rotulado como no verificado.' );
				$contact = $leave->contact_for_thread( $row['id'], 1 );
				w4_check( null !== $contact && '+573001234567' === $contact['phone'] && 'María Pérez' === $contact['name'] && 'whatsapp' === $contact['preference'], 'La asesora lee el contacto.' );
				w4_check( false === $contact['verified'] && $contact['notice'] === w4_sections( $copy )['unverified'] && str_contains( $contact['notice'], 'no verificado' ), 'El número se rotula como no verificado.' );
				w4_check( null === $leave->contact_for_thread( $row['id'], 2 ), 'Otro equipo no lo lee.' );
				w4_check( null === $leave->contact_for_thread( str_repeat( '0', 8 ) . '-0000-4000-9000-000000000000', 1 ), 'Hilo inexistente.' );
				$stored = $link->query( "SELECT * FROM `{$created['web_contacts']}`" )->fetch_assoc();
				w4_check( ! str_contains( (string) $stored['contact_cipher'], '3001234567' ) && ! str_contains( (string) $stored['contact_cipher'], 'María' ), 'El contacto se guarda cifrado.' );
				w4_check( 'service_callback' === $stored['purpose'] && LeaveContact::CONSENT_VERSION === $stored['consent_version'] && hash( 'sha256', $offer['consent'] ) === $stored['consent_hash'], 'Finalidad de servicio y autorización registrada con el texto mostrado.' );
				w4_check( (int) $stored['expires_at'] === $clock->now()->getTimestamp() + 30 * 86400, 'Retención de 30 días.' );
				w4_check( ! str_contains( $stored['sid'] . $stored['purpose'], 'marketing' ) && '0' === (string) $stored['verified'], 'Sin permiso de publicidad y sin verificar.' );
				$context_ok = $crypto->decrypt( (string) $stored['contact_cipher'], 'web_contact:' . $stored['id'] );
				$wrong      = false;
				try {
					$crypto->decrypt( (string) $stored['contact_cipher'], 'web_contact' );
				} catch ( RuntimeException $error ) {
					$wrong = true;
				}
				w4_check( str_contains( $context_ok, '+573001234567' ) && $wrong, 'El cifrado está atado al identificador de la fila.' );
				$export = $leave->export( '300 123 4567', 7 );
				w4_check( 1 === count( $export ) && str_contains( $export[0]['value'], 'publicidad: no' ) && str_contains( $export[0]['value'], 'verificado: no' ), 'La exportación declara que no hay publicidad ni verificación.' );
				w4_check( array( array( 'web_contact.export', 7, 1 ) ) === $state->audit, 'La exportación queda auditada sin datos.' );
			},
			'sin autorización no se guarda nada' => static function () use ( $leave, $reset, $sid, $input, $says, $nothing, $state ): void {
				$reset();
				foreach ( array( array( 'consent' => false ), array( 'consent' => 'true' ), array( 'consent' => 1 ), array( 'consent' => null ), array( 'consent' => 'on' ), array( 'consent' => array( true ) ) ) as $over ) {
					$r = $leave->handle( $sid( 1 ), 1, $input( $over ) );
					w4_check( 'rejected' === $r['status'] && 'consent_required' === $r['reason'] && $says( $r, 'consent_required' ), 'Sin autorización estricta: ' . json_encode( $over ) );
				}
				$bare = $input();
				unset( $bare['consent'] );
				w4_check( 'consent_required' === $leave->handle( $sid( 1 ), 1, $bare )['reason'], 'Sin el campo de autorización.' );
				w4_check( 'consent_required' === $leave->handle( $sid( 1 ), 1, $input( array( 'consent' => false, 'phone' => 'no es un teléfono' ) ) )['reason'], 'La autorización se comprueba antes que el resto.' );
				w4_check( $nothing() && array() === $state->notices, 'Ni identidad, ni hilo, ni contacto, ni aviso.' );
			},
			'autorización con huella o versión que ya no es la vigente' => static function () use ( $leave, $reset, $sid, $input, $says, $nothing, $chash, $copy, $sections ): void {
				$reset();
				foreach ( array( array( 'consent_version' => 'web-offline-0' ), array( 'consent_hash' => str_repeat( 'a', 64 ) ), array( 'consent_hash' => 'deadbeef' ), array( 'consent_hash' => '' ), array( 'consent_hash' => array( $chash ) ), array( 'consent_hash' => null ), array( 'consent_hash' => strtoupper( $chash ) ) ) as $over ) {
					$r = $leave->handle( $sid( 1 ), 1, $input( $over ) );
					w4_check( 'rejected' === $r['status'] && 'consent_stale' === $r['reason'] && $says( $r, 'consent_stale' ), 'Autorización vieja: ' . json_encode( $over ) );
					w4_check( ( $r['consent'] ?? null ) === $sections['consent'] && ( $r['consent_hash'] ?? null ) === $chash, 'Devuelve el texto y la huella vigentes.' );
				}
				foreach ( array( 'consent_version', 'consent_hash' ) as $field ) {
					$bare = $input();
					unset( $bare[ $field ] );
					w4_check( 'consent_stale' === $leave->handle( $sid( 1 ), 1, $bare )['reason'], 'Sin ' . $field . '.' );
				}
				w4_check( $nothing(), 'No se guarda nada.' );
				// Catálogo sin el texto de autorización: se rechaza, no se guarda con un texto vacío.
				$copy->drop = 'consent';
				$r          = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'rejected' === $r['status'] && 'unavailable' === $r['reason'] && $nothing(), 'Sin la sección consent no se guarda.' );
				w4_check( false === $leave->offer()['offline'], 'Sin la sección consent no hay oferta.' );
				$copy->drop = null;
				w4_check( 'saved' === $leave->handle( $sid( 1 ), 1, $input() )['status'], 'Con el texto vigente se guarda.' );
			},
			'teléfono inválido, extranjero o datos mal formados' => static function () use ( $leave, $reset, $sid, $input, $says, $nothing ): void {
				$reset();
				foreach ( array( '12345', '+1 305 555 1234', '+34 612 345 678', '3333333333', '', 'abc', '300 123 4567 ext 2' ) as $phone ) {
					$r = $leave->handle( $sid( 1 ), 1, $input( array( 'phone' => $phone ) ) );
					w4_check( 'rejected' === $r['status'] && 'invalid_phone' === $r['reason'] && $says( $r, 'invalid_phone' ), 'Teléfono «' . $phone . '».' );
				}
				w4_check( 'invalid_phone' === $leave->handle( $sid( 1 ), 1, $input( array( 'phone' => 3001234567 ) ) )['reason'], 'Un entero no es texto.' );
				foreach ( array( array( 'name' => '<script>alert(1)</script>' ), array( 'name' => str_repeat( 'a', 61 ) ), array( 'name' => '12345' ), array( 'preference' => 'email' ), array( 'preference' => '' ), array( 'name' => array( 'x' ) ) ) as $over ) {
					$r = $leave->handle( $sid( 1 ), 1, $input( $over ) );
					w4_check( 'invalid_data' === $r['reason'] && $says( $r, 'invalid_data' ), 'Datos mal formados: ' . json_encode( $over ) );
				}
				w4_check( $nothing(), 'No se guarda nada.' );
				$r = $leave->handle( $sid( 1 ), 1, $input( array( 'name' => null ) ) );
				w4_check( 'saved' === $r['status'], 'El nombre es opcional.' );
			},
			'repetición: una espera, un aviso, y el teléfono ajeno no se revela' => static function () use ( $leave, $reset, $sid, $input, $says, $count, $state, $link, $created, $thread_row, $copy ): void {
				$reset();
				$first = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'saved' === $first['status'], 'Primero.' );
				$again = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'duplicate' === $again['status'] && $says( $again, 'duplicate' ), 'Misma sesión y mismo número: «ya lo dejaste».' );
				// Otro número desde la misma sesión: actualiza la fila, sin segunda espera ni segundo aviso.
				$changed = $leave->handle( $sid( 1 ), 1, $input( array( 'phone' => '310 555 1234', 'preference' => 'call' ) ) );
				w4_check( 'saved' === $changed['status'], 'La misma sesión puede corregir su número.' );
				w4_check( 1 === $count( 'web_contacts' ) && 1 === count( $state->notices ), 'Una fila y un aviso.' );
				$contact = $leave->contact_for_thread( $state->notices[0], 1 );
				w4_check( '+573105551234' === $contact['phone'] && 'call' === $contact['preference'], 'La fila quedó con el número nuevo.' );
				// Otra sesión con un teléfono ya registrado: la misma respuesta de éxito, sin fila, sin aviso, sin pista.
				$changes = $count( 'changes' );
				$fresh   = $leave->handle( $sid( 9 ), 1, $input( array( 'phone' => '+57 310 555 1234' ) ) );
				w4_check( $fresh === $first && 'saved' === $fresh['status'] && '' === $fresh['reason'], 'Misma respuesta que un éxito: ' . json_encode( $fresh ) );
				w4_check( 1 === $count( 'web_contacts' ), 'No se crea otra fila de contacto.' );
				w4_check( 2 === count( $state->notices ) && w4_sections( $copy )['taken_notice'] === $state->notes[1] && str_contains( $state->notes[1], 'ya estaba registrado desde otra sesión' ), 'El equipo recibe su aviso, rotulado.' );
				$other_thread = $state->notices[1];
				w4_check( $other_thread !== $state->notices[0] && null === $leave->contact_for_thread( $other_thread, 1 ), 'Es otro hilo y no lleva contacto.' );
				w4_check( '+573105551234' === $leave->contact_for_thread( $state->notices[0], 1 )['phone'] && 'call' === $leave->contact_for_thread( $state->notices[0], 1 )['preference'], 'La fila ajena no cambió.' );
				$stranger = $link->query( "SELECT state,reason FROM `{$created['threads']}` WHERE id='{$other_thread}'" )->fetch_assoc();
				w4_check( 'waiting' === $stranger['state'] && 'offline_contact' === $stranger['reason'], 'La visitante que no guardó fila queda en espera con motivo: la asesora la atiende por el chat.' );
			},
			'created y taken son indistinguibles para la visitante y escriben lo mismo' => static function () use ( $leave, $reset, $sid, $input, $count, $state, $link, $created ): void {
				$reset();
				$shape = static function ( string $session ) use ( $link, $created ): array {
					$rows = $link->query( "SELECT t.state,t.reason,t.version,t.generation FROM `{$created['threads']}` t JOIN `{$created['identities']}` i ON i.id=t.identity_id" );
					return array_map( static fn( array $row ): array => $row, $rows->fetch_all( MYSQLI_ASSOC ) );
				};
				$t0 = array( $count( 'changes' ), $count( 'messages' ), $count( 'identities' ), $count( 'threads' ) );
				$a  = $leave->handle( $sid( 1 ), 1, $input() );
				$t1 = array( $count( 'changes' ), $count( 'messages' ), $count( 'identities' ), $count( 'threads' ) );
				$b  = $leave->handle( $sid( 2 ), 1, $input() );
				$t2 = array( $count( 'changes' ), $count( 'messages' ), $count( 'identities' ), $count( 'threads' ) );
				w4_check( $a === $b, 'Misma respuesta.' );
				w4_check( array_map( static fn( int $x, int $y ): int => $y - $x, $t0, $t1 ) === array_map( static fn( int $x, int $y ): int => $y - $x, $t1, $t2 ), 'Mismas escrituras de hilo, mensajes e identidad.' );
				$rows = $shape( '' );
				w4_check( 2 === count( $rows ) && $rows[0] === $rows[1] && 'waiting' === $rows[0]['state'] && 'offline_contact' === $rows[0]['reason'], 'Mismo estado de hilo: ' . json_encode( $rows ) );
				w4_check( 2 === count( $state->notices ) && 1 === $count( 'web_contacts' ), 'Un aviso cada uno y una sola fila.' );
			},
			'repetición entre conexiones: gana la clave única y no se revela' => static function () use ( $leave, $reset, $sid, $input, $count, $state, $db2, $crypto, $clock, $thread_row ): void {
				$reset();
				$rival = new W4ContactVault( $db2, $crypto );
				w4_check( 'created' === $rival->save( $sid( 9 ), '00000000-0000-4000-9000-000000000009', '+573001234567', null, 'call', LeaveContact::CONSENT_VERSION, str_repeat( 'a', 64 ), $clock->now(), $clock->now()->modify( '+30 days' ) ), 'La otra conexión guarda primero.' );
				$r = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'saved' === $r['status'] && '' === $r['reason'], 'La segunda recibe la respuesta genérica.' );
				$row = $thread_row( $sid( 1 ) );
				w4_check( 1 === $count( 'web_contacts' ) && 1 === count( $state->notices ) && null !== $row && 'waiting' === $row['state'] && 'offline_contact' === $row['reason'], 'Sin segunda fila, pero con espera y aviso, como un éxito.' );
				// Un fallo del almacén que no sea la clave duplicada no se confunde con «ya existe».
				$state->calls = array();
				$db2->connection->query( 'SELECT 1' );
				$bad = new W4ContactVault( new W4Connection( $db2->connection, 'noexiste_' ), $crypto );
				$threw = false;
				try {
					$bad->save( $sid( 5 ), '00000000-0000-4000-9000-000000000005', '+573105551234', null, 'call', LeaveContact::CONSENT_VERSION, str_repeat( 'a', 64 ), $clock->now(), $clock->now() );
				} catch ( Throwable $error ) {
					$threw = true;
				}
				w4_check( $threw, 'Otro error del almacén se lanza.' );
			},
			'límite de tasa' => static function () use ( $leave, $reset, $sid, $input, $says, $count, $state ): void {
				$reset();
				$state->limit = 3;
				foreach ( array( 'abc', '12', '+1 305 555 1234' ) as $phone ) {
					w4_check( 'invalid_phone' === $leave->handle( $sid( 1 ), 1, $input( array( 'phone' => $phone ) ) )['reason'], 'Los intentos fallidos también cuentan.' );
				}
				$r = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'rejected' === $r['status'] && 'rate_limited' === $r['reason'] && $says( $r, 'rate_limited' ), 'El cuarto intento se frena aunque sea válido.' );
				w4_check( 0 === $count( 'web_contacts' ), 'Nada guardado.' );
				w4_check( 'saved' === $leave->handle( $sid( 2 ), 1, $input() )['status'], 'Otra sesión no se ve afectada.' );
				$reset();
				$state->rate_err = true;
				w4_check( 'rate_limited' === $leave->handle( $sid( 1 ), 1, $input() )['reason'] && 0 === $count( 'web_contacts' ), 'Si el contador falla, se niega.' );
			},
			'dentro de horario no aplica' => static function () use ( $leave, $reset, $sid, $input, $says, $nothing, $clock, $state, $open_at ): void {
				$reset();
				$clock->set( $open_at );
				$r = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'rejected' === $r['status'] && 'not_offline' === $r['reason'] && $says( $r, 'not_offline' ), 'Abierto: no se deja contacto.' );
				w4_check( $nothing(), 'No se guarda nada.' );
				$offer = $leave->offer();
				w4_check( false === $offer['offline'] && '' === $offer['text'] && '' === $offer['consent'], 'Abierto: la oferta no aparece.' );
				$reset();
				// Festivo: el 25 de diciembre de 2026, a las 10:00 de Bogotá, es viernes y es festivo.
				$clock->set( w4_at( '2026-12-25T15:00:00' ) );
				w4_check( true === $leave->offer()['offline'], 'Un festivo cuenta como cerrado.' );
				w4_check( 'saved' === $leave->handle( $sid( 1 ), 1, $input() )['status'], 'En festivo se puede dejar el contacto.' );
				$reset();
				$clock->set( w4_at( '2026-12-18T15:00:00' ) );
				w4_check( false === $leave->offer()['offline'], 'El viernes anterior a las 10:00 está abierto.' );
				$reset();
				$state->hours = false;
				w4_check( 'not_offline' === $leave->handle( $sid( 1 ), 1, $input() )['reason'] && $nothing(), 'Sin horario configurado no se afirma que esté cerrado.' );
				w4_check( false === $leave->offer()['offline'], 'Sin horario no hay oferta.' );
			},
			'sesión vencida o mal formada' => static function () use ( $leave, $reset, $sid, $input, $says, $nothing, $state ): void {
				$reset();
				$state->alive = false;
				$r            = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'no_session' === $r['reason'] && $says( $r, 'session_expired' ), 'Sesión vencida.' );
				$state->alive = true;
				foreach ( array( '', 'xyz', strtoupper( $sid( 255 ) ), $sid( 1 ) . '0', "' OR 1=1 --" ) as $bad ) {
					w4_check( 'no_session' === $leave->handle( $bad, 1, $input() )['reason'], 'Sesión mal formada.' );
				}
				w4_check( $nothing(), 'No se guarda nada.' );
			},
			'canal apagado: nada se lee, nada se escribe, ningún texto' => static function () use ( $leave, $wa, $reset, $sid, $input, $nothing, $state, $copy ): void {
				$reset();
				$state->enabled = false;
				$r              = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'rejected' === $r['status'] && 'disabled' === $r['reason'] && '' === $r['message'], 'Contacto apagado.' );
				$offer = $leave->offer();
				w4_check( false === $offer['offline'] && '' === $offer['text'], 'Oferta apagada.' );
				$w = $wa->link( $sid( 1 ), true );
				w4_check( 'rejected' === $w['status'] && 'disabled' === $w['reason'] && null === $w['url'] && '' === $w['message'], 'WhatsApp apagado.' );
				$g = $leave->withdraw( $sid( 1 ) );
				w4_check( 'rejected' === $g['status'] && 'disabled' === $g['reason'], 'Retirar apagado.' );
				w4_check( $nothing() && 0 === $copy->calls && array() === $state->hits, 'Ni filas, ni textos, ni contadores.' );
			},
			'el hilo ya estaba en espera por otra causa: se conserva el motivo' => static function () use ( $leave, $chat, $reset, $sid, $input, $clock, $state, $count, $link, $created ): void {
				$reset();
				$identity = $chat->identity( new Identity( 'web', 'bsc-web', $sid( 1 ) ) );
				$thread   = $chat->thread( $identity->id, 1 );
				$chat->save( $thread->request_human( 'customer_request', $clock->now() ), $thread->version );
				$r = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'saved' === $r['status'], 'Se guarda el contacto.' );
				$row = $link->query( "SELECT state,reason FROM `{$created['threads']}`" )->fetch_assoc();
				w4_check( 'waiting' === $row['state'] && 'customer_request' === $row['reason'], 'El motivo original no se pisa.' );
				w4_check( 1 === $count( 'identities' ) && 1 === $count( 'threads' ) && array() === $state->notices, 'Ni hilo ni aviso duplicados.' );
			},
			'si el aviso falla, nada queda a medias' => static function () use ( $leave, $reset, $sid, $input, $says, $count, $state, $link, $created ): void {
				$reset();
				$state->notify = false;
				$r             = $leave->handle( $sid( 1 ), 1, $input() );
				w4_check( 'rejected' === $r['status'] && 'busy' === $r['reason'] && $says( $r, 'busy' ), 'Falla visible y sin detalle.' );
				w4_check( 0 === $count( 'web_contacts' ), 'Sin contacto huérfano.' );
				$row = $link->query( "SELECT state FROM `{$created['threads']}`" )->fetch_assoc();
				w4_check( null === $row || 'bot' === $row['state'], 'El hilo no cambió de estado.' );
				$state->notify = true;
				w4_check( 'saved' === $leave->handle( $sid( 1 ), 1, $input() )['status'], 'Reintentar funciona.' );
			},
			'retirar, exportar, borrar y retención' => static function () use ( $leave, $wa, $reset, $sid, $input, $says, $count, $clock, $state ): void {
				$reset();
				w4_check( 'saved' === $leave->handle( $sid( 1 ), 1, $input() )['status'], 'Guardar.' );
				w4_check( 'saved' === $leave->handle( $sid( 2 ), 1, $input( array( 'phone' => '315 111 2233', 'name' => null ) ) )['status'], 'Guardar otra.' );
				// Sin una persona del equipo que haya verificado a la titular no se exporta ni se borra, ni se toca el almacén.
				$state->calls = array();
				foreach ( array( 0, -1 ) as $actor ) {
					foreach ( array( 'export', 'erase' ) as $operation ) {
						$threw = false;
						try {
							$leave->$operation( '300 123 4567', $actor );
						} catch ( InvalidArgumentException $error ) {
							$threw = 'actor_required' === $error->getMessage();
						}
						w4_check( $threw, "{$operation} sin actor ({$actor}) se rechaza." );
					}
				}
				w4_check( array() === $state->calls && array() === $state->audit && 2 === $count( 'web_contacts' ), 'Sin actor no se toca el almacén ni se audita.' );
				// Exportación: por teléfono, con la misma forma que OPS02, sin tocar a nadie más.
				$export = $leave->export( '+57 300 123 4567', 11 );
				w4_check( 1 === count( $export ) && array( 'id', 'label', 'value' ) === array_keys( $export[0] ) && str_contains( $export[0]['value'], '+573001234567' ) && ! str_contains( $export[0]['value'], '315' ), 'Exporta solo lo de ese número.' );
				w4_check( array() === $leave->export( 'no es un número', 11 ) && array() === $leave->export( '+1 305 555 1234', 11 ), 'Un número inválido no exporta nada.' );
				// Retirar desde la propia sesión.
				$g = $leave->withdraw( $sid( 1 ) );
				w4_check( 'withdrawn' === $g['status'] && $says( $g, 'withdrawn' ), 'Retirar.' );
				$none = $leave->withdraw( $sid( 1 ) );
				w4_check( 'rejected' === $none['status'] && $says( $none, 'withdraw_none' ), 'Retirar dos veces.' );
				w4_check( 1 === $count( 'web_contacts' ) && array() === $leave->export( '300 123 4567', 11 ), 'Solo queda el otro.' );
				w4_check( 'saved' === $leave->handle( $sid( 1 ), 1, $input() )['status'], 'Tras retirar se puede dejar de nuevo.' );
				// Borrado por teléfono (OPS02): también con el canal apagado, porque los datos siguen ahí.
				$state->audit   = array();
				$state->enabled = false;
				w4_check( 1 === $leave->erase( '3001234567', 11 ) && 0 === $leave->erase( '3001234567', 11 ) && array() === $leave->export( '3001234567', 11 ), 'Borrado idempotente.' );
				w4_check( 0 === $leave->erase( 'abc', 11 ), 'Teléfono inválido: no borra.' );
				w4_check( array( 'web_contact.erase', 11, 1 ) === $state->audit[0] && array( 'web_contact.erase', 11, 0 ) === $state->audit[1] && 4 === count( $state->audit ), 'Cada operación queda auditada, con actor y cantidad y sin el teléfono.' );
				$state->enabled = true;
				// Retención: a los 30 días se purga lo vencido.
				$clock->set( $clock->now()->modify( '+29 days' ) );
				w4_check( 0 === $leave->purge() && 1 === $count( 'web_contacts' ), 'A los 29 días sigue.' );
				$clock->set( $clock->now()->modify( '+2 days' ) );
				w4_check( 1 === $leave->purge() && 0 === $count( 'web_contacts' ), 'A los 31 días se borra.' );
				w4_check( 0 === $wa->purge(), 'Sin códigos que purgar.' );
			},
			'WhatsApp: el enlace no lleva datos personales' => static function () use ( $leave, $wa, $reset, $sid, $input, $thread_row, $state, $sections ): void {
				$reset();
				$leave->handle( $sid( 1 ), 1, $input( array( 'name' => 'María Pérez', 'phone' => '310 555 1234' ) ) );
				$row = $thread_row( $sid( 1 ) );
				foreach ( array( false, true ) as $with_code ) {
					$r = $wa->link( $sid( 1 ), $with_code );
					w4_check( 'ok' === $r['status'] && '' === $r['reason'] && is_string( $r['url'] ), 'Enlace ' . ( $with_code ? 'con código' : 'sin código' ) . '.' );
					w4_check( 1 === preg_match( '#^https://wa\.me/573009876543\?text=[A-Za-z0-9%._~-]+$#D', $r['url'] ), 'Forma exacta: número oficial y texto, sin otros parámetros.' );
					$text = rawurldecode( substr( $r['url'], strpos( $r['url'], '?text=' ) + 6 ) );
					foreach ( array( $sid( 1 ), $row['id'], '3105551234', '310 555 1234', '+573105551234', 'María', 'Pérez', 'bsc-web' ) as $secret ) {
						w4_check( ! str_contains( $r['url'], $secret ) && ! str_contains( $r['url'], rawurlencode( $secret ) ) && ! str_contains( $text, $secret ), 'El enlace no contiene «' . $secret . '».' );
					}
					w4_check( $r['message'] === $sections['whatsapp_offer'], 'Texto del botón.' );
					if ( ! $with_code ) {
						w4_check( $text === $sections['whatsapp_text_plain'] && null === $r['expires_in'], 'Texto prellenado sin código ni vencimiento.' );
					} else {
						w4_check( 1 === preg_match( '/ referencia es [ABCDEFGHJKMNPQRSTUVWXYZ2-9]{8}\.$/u', $text ) && 1 === preg_match( '/^Hola, vengo del chat de la tienda de Bubble Skin Care y quiero seguir mi conversación\./u', $text ), 'El texto lleva el código de ocho caracteres.' );
						w4_check( is_int( $r['expires_in'] ) && $r['expires_in'] > 0 && $r['expires_in'] <= 3600, 'Vence en una hora o menos.' );
					}
				}
				// Dentro de horario también se puede seguir por WhatsApp: no depende del horario.
				$state->hours = true;
				w4_check( 'ok' === $wa->link( $sid( 1 ) )['status'], 'No depende del horario.' );
			},
			'WhatsApp: código de un solo uso, reutilizado, caducado o ajeno' => static function () use ( $wa, $reset, $sid, $clock, $count, $link, $created ): void {
				$reset();
				$mint = static function ( int $n ) use ( $wa, $sid ): string {
					preg_match( '/([ABCDEFGHJKMNPQRSTUVWXYZ2-9]{8})\.$/', rawurldecode( (string) $wa->link( $sid( $n ), true )['url'] ), $m );
					return $m[1] ?? '';
				};
				$code = $mint( 1 );
				w4_check( 8 === strlen( $code ) && 1 === preg_match( '/[2-9]/', $code ) && 1 === preg_match( '/[A-Z]/', $code ), 'Ocho caracteres, con letra y con dígito.' );
				$stored = $link->query( "SELECT HEX(code_fp) AS fp,sid FROM `{$created['web_handoff']}`" )->fetch_assoc();
				w4_check( 64 === strlen( $stored['fp'] ) && ! str_contains( $stored['fp'] . $stored['sid'], $code ), 'Se guarda la huella, no el código.' );
				w4_check( null === $wa->redeem( 'hola, quiero seguir' ) && null === $wa->redeem( 'ZZZZZZZ9' ) && null === $wa->redeem( '' ), 'Sin código o código ajeno.' );
				w4_check( $sid( 1 ) === $wa->redeem( 'Hola, mi código de referencia es ' . $code . '.' ), 'Primer canje: devuelve la sesión.' );
				w4_check( null === $wa->redeem( 'Hola, mi código de referencia es ' . $code . '.' ) && null === $wa->redeem( $code ), 'Reutilizado: nada.' );
				$second = $mint( 2 );
				w4_check( $sid( 2 ) === $wa->redeem( 'mi código es ' . strtolower( $second ) . ' gracias' ), 'En minúsculas y con texto alrededor.' );
				// Un código nuevo de la misma sesión invalida el anterior.
				$old = $mint( 3 );
				$new = $mint( 3 );
				w4_check( $old !== $new && null === $wa->redeem( $old ) && $sid( 3 ) === $wa->redeem( $new ), 'El código nuevo reemplaza al anterior.' );
				// Caduca.
				$late = $mint( 4 );
				$clock->set( $clock->now()->modify( '+61 minutes' ) );
				w4_check( null === $wa->redeem( $late ), 'Caducado: nada.' );
				w4_check( $wa->purge() >= 1 && 0 === $count( 'web_handoff' ), 'La purga borra lo usado y lo vencido.' );
				// Un mensaje con muchos candidatos no sirve para probar códigos a ciegas.
				$clock->set( $clock->now()->modify( '-61 minutes' ) );
				$real  = $mint( 5 );
				$noise = implode( ' ', array( 'AAAAAAA2', 'BBBBBBB3', 'CCCCCCC4', 'DDDDDDD5', 'EEEEEEE6', 'FFFFFFF7' ) ) . ' ' . $real;
				w4_check( null === $wa->redeem( $noise ), 'Solo se prueban los primeros candidatos.' );
				w4_check( $sid( 5 ) === $wa->redeem( $real ), 'El código real sigue vivo.' );
			},
			'WhatsApp: número oficial no configurado o inválido' => static function () use ( $wa, $reset, $sid, $state, $says, $sections, $count, $copy ): void {
				$reset();
				foreach ( array( null, '', '   ', '12345', 'abc', '+1 305 555 1234', '+57 601 234 5678', '3001234567; x', '+57 300 123 4567 ' . str_repeat( '9', 40 ) ) as $number ) {
					$state->number = $number;
					$r             = $wa->link( $sid( 1 ), true );
					w4_check( 'rejected' === $r['status'] && 'no_number' === $r['reason'] && null === $r['url'] && $r['message'] === $sections['no_number'], 'Número «' . (string) $number . '».' );
				}
				w4_check( 0 === $count( 'web_handoff' ), 'Sin número no se emite código.' );
				$state->number = '3009876543';
				w4_check( 'ok' === $wa->link( $sid( 1 ) )['status'], 'Un celular colombiano sin prefijo vale.' );
			},
			'WhatsApp: sesión vencida y límite' => static function () use ( $wa, $reset, $sid, $state, $count, $sections ): void {
				$reset();
				$state->limit = 3;
				$state->alive = false;
				$r            = $wa->link( $sid( 1 ), true );
				w4_check( 'rejected' === $r['status'] && 'no_session' === $r['reason'] && $r['message'] === $sections['session_expired'] && null === $r['url'], 'Sesión vencida.' );
				w4_check( 'no_session' === $wa->link( 'xyz' )['reason'], 'Sesión mal formada.' );
				$state->alive = true;
				w4_check( 0 === $count( 'web_handoff' ), 'Nada emitido.' );
				foreach ( array( 1, 2, 3 ) as $_ ) {
					w4_check( 'ok' === $wa->link( $sid( 1 ), true )['status'], 'Dentro del límite.' );
				}
				$r = $wa->link( $sid( 1 ), true );
				w4_check( 'rate_limited' === $r['reason'] && $r['message'] === $sections['rate_limited'] && null === $r['url'], 'Cuarto intento frenado.' );
				w4_check( 1 === $count( 'web_handoff' ), 'Un solo código vivo por sesión.' );
			},
			'borrar los códigos de una sesión' => static function () use ( $wa, $reset, $sid, $count ): void {
				$reset();
				$wa->link( $sid( 1 ), true );
				$wa->link( $sid( 2 ), true );
				w4_check( 2 === $count( 'web_handoff' ), 'Dos códigos.' );
				w4_check( 1 === $wa->erase_session( $sid( 1 ) ) && 0 === $wa->erase_session( $sid( 1 ) ) && 1 === $count( 'web_handoff' ), 'Borra solo el de esa sesión.' );
			},
		);

		$run = 0;
		foreach ( array( $cases, array_reverse( $cases, true ) ) as $round => $list ) {
			foreach ( $list as $label => $case ) {
				try {
					$case();
				} catch ( Throwable $error ) {
					throw new RuntimeException( ( 0 === $round ? '' : '[orden inverso] ' ) . $label . ': ' . $error->getMessage(), 0, $error );
				}
				++$run;
			}
		}
		echo "WEB04 base: {$run} casos en ambos órdenes.\n";
	} finally {
		foreach ( $created as $table ) {
			$link->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		$left = $link->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		w4_check( $left instanceof mysqli_result && '0' === (string) $left->fetch_row()[0], 'Sin residuos en la base.' );
	}
}

$w4_copy = new W4Copy();
w4_phones();
w4_copy( $w4_copy );
w4_holidays();
echo "WEB04 reglas: teléfonos y textos.\n";
w4_database( $w4_copy );
echo "WEB04 OK\n";

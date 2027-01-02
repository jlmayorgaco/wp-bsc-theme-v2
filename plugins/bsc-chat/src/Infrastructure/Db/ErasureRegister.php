<?php
/**
 * Registro de bajas externo a la base de datos (DAT01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Archivo de solo adición con una línea JSON por baja: identificador opaco, fecha UTC, finalidad, número de cuenta y huellas
 * con clave de las identidades de canal. No guarda correo, teléfono ni texto.
 *
 * Vive fuera de la base para sobrevivir a la restauración de una copia. Dentro de la base, cada baja aplicada deja una marca en
 * `bsc_chat_events` (`privacy.erasure`, sin contenido). La marca viaja con la copia: si el registro tiene una baja sin marca, la
 * base es anterior a esa baja (o la operación se interrumpió) y no se exporta nada hasta reaplicarla.
 *
 * Se activa con la constante `BSC_CHAT_ERASURE_REGISTER` (ruta absoluta, fuera de la raíz web y fuera del respaldo de la base).
 * Sin la constante, el comportamiento es el anterior.
 */
final class ErasureRegister {
	public const CONSTANT = 'BSC_CHAT_ERASURE_REGISTER';
	public const KIND     = 'privacy.erasure';
	public const SCOPES   = array( 'completo', 'venta', 'seguimiento', 'analitica', 'vinculo' );

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	private const DATE = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D';

	/** @var list<array{ref:string,at:string,scope:string,customer:int,subjects:list<array{identity:string,channel:string,account:string,subject:string}>}> */
	private array $cache = array();

	/** Tamaño y fecha del archivo leído. */
	private string $stamp = '';

	/**
	 * Recibe la ruta del registro.
	 *
	 * @param string $path Ruta absoluta de un archivo en una carpeta existente.
	 * @throws InvalidArgumentException Si la ruta es relativa o está dentro de la raíz web.
	 */
	public function __construct( private readonly string $path ) {
		$plain = str_replace( '\\', '/', $path );
		$root  = defined( 'ABSPATH' ) ? rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/' : '';
		if ( 1 !== preg_match( '#^(/|[A-Za-z]:/)#', $plain ) || str_contains( $plain, '/../' ) || ( '' !== $root && 0 === stripos( $plain, $root ) ) ) {
			throw new InvalidArgumentException( 'privacy_register_path' );
		}
	}

	/** El registro configurado por el sitio, o null si no se activó. */
	public static function configured(): ?self {
		$path = defined( self::CONSTANT ) ? constant( self::CONSTANT ) : '';
		return is_string( $path ) && '' !== $path ? new self( $path ) : null;
	}

	/**
	 * Anota una baja antes de borrar. Si no se puede escribir, lanza y no se borra nada.
	 *
	 * @param string                                                                      $scope Finalidad.
	 * @param string                                                                      $at Fecha UTC de la base.
	 * @param int                                                                         $customer Cuenta de la titular.
	 * @param list<array{identity:string,channel:string,account:string,subject:string}> $subjects Identidades afectadas.
	 * @return string Identificador opaco de la baja.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function append( string $scope, string $at, int $customer, array $subjects ): string {
		$hex   = bin2hex( random_bytes( 16 ) );
		$ref   = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20 );
		$entry = self::valid(
			array(
				'ref'      => $ref,
				'at'       => $at,
				'scope'    => $scope,
				'customer' => $customer,
				'subjects' => $subjects,
			)
		);
		$line  = json_encode( $entry, JSON_THROW_ON_ERROR ) . "\n";
		$file  = is_dir( dirname( $this->path ) ) ? fopen( $this->path, 'c+b' ) : false;
		if ( false === $file ) {
			throw new RuntimeException( 'privacy_register_unwritable' );
		}
		try {
			if ( ! flock( $file, LOCK_EX ) ) {
				throw new RuntimeException( 'privacy_register_unwritable' );
			}
			// Una escritura cortada no llegó a borrar nada: se descarta la línea incompleta para no corromper la siguiente.
			$all  = (string) stream_get_contents( $file, -1, 0 );
			$last = strrpos( $all, "\n" );
			$keep = false === $last ? 0 : $last + 1;
			if ( ( $keep !== strlen( $all ) && ! ftruncate( $file, $keep ) ) || 0 !== fseek( $file, $keep )
				|| strlen( $line ) !== fwrite( $file, $line ) || ! fflush( $file ) || ! fsync( $file ) ) {
				throw new RuntimeException( 'privacy_register_unwritable' );
			}
		} finally {
			flock( $file, LOCK_UN );
			fclose( $file );
		}
		$this->stamp = '';
		return $ref;
	}

	/**
	 * Todas las bajas, en orden de anotación.
	 *
	 * @return list<array{ref:string,at:string,scope:string,customer:int,subjects:list<array{identity:string,channel:string,account:string,subject:string}>}>
	 * @throws RuntimeException Si el archivo no se puede leer o está dañado.
	 */
	public function entries(): array {
		clearstatcache( true, $this->path );
		if ( ! file_exists( $this->path ) ) {
			return array();
		}
		$stamp = filesize( $this->path ) . ':' . filemtime( $this->path );
		if ( $stamp === $this->stamp ) {
			return $this->cache;
		}
		$file = fopen( $this->path, 'rb' );
		if ( false === $file || ! flock( $file, LOCK_SH ) ) {
			throw new RuntimeException( 'privacy_register_unreadable' );
		}
		$all = stream_get_contents( $file );
		flock( $file, LOCK_UN );
		fclose( $file );
		if ( false === $all ) {
			throw new RuntimeException( 'privacy_register_unreadable' );
		}
		$lines = explode( "\n", $all );
		array_pop( $lines ); // Lo que sigue al último salto de línea: vacío o una escritura incompleta.
		$out = array();
		foreach ( $lines as $line ) {
			$data  = json_decode( $line, true );
			$out[] = self::valid( is_array( $data ) ? $data : array() );
		}
		$this->stamp = $stamp;
		$this->cache = $out;
		return $out;
	}

	/**
	 * Fecha de la última baja completa de una identidad de canal. Un hecho anterior no se vuelve a guardar.
	 *
	 * @param string $channel Canal.
	 * @param string $account Huella hexadecimal de la cuenta.
	 * @param string $subject Huella hexadecimal de la persona.
	 */
	public function erased_until( string $channel, string $account, string $subject ): ?string {
		$until = null;
		foreach ( $this->entries() as $entry ) {
			if ( 'completo' !== $entry['scope'] ) {
				continue;
			}
			foreach ( $entry['subjects'] as $known ) {
				if ( $known['channel'] === $channel && $known['account'] === $account && $known['subject'] === $subject && ( null === $until || $entry['at'] > $until ) ) {
					$until = $entry['at'];
				}
			}
		}
		return $until;
	}

	/**
	 * Bajas anotadas que esta base no tiene aplicadas.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @return list<array{ref:string,at:string,scope:string,customer:int,subjects:list<array{identity:string,channel:string,account:string,subject:string}>}>
	 * @throws RuntimeException Si la base tiene bajas que el registro perdió, o falla la lectura.
	 */
	public function pending( wpdb $db ): array {
		$entries = $this->entries();
		$marked  = $db->get_col( "SELECT id FROM `{$db->prefix}bsc_chat_events` WHERE kind='" . self::KIND . "'" );
		if ( ! is_array( $marked ) || '' !== (string) $db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		if ( array() !== array_diff( $marked, array_column( $entries, 'ref' ) ) ) {
			throw new RuntimeException( 'privacy_register_missing' );
		}
		return array_values( array_filter( $entries, static fn( array $entry ): bool => ! in_array( $entry['ref'], $marked, true ) ) );
	}

	/**
	 * Bloquea una lectura mientras haya bajas sin aplicar.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @throws RuntimeException `privacy_restore_pending`.
	 */
	public function assert_applied( wpdb $db ): void {
		if ( array() !== $this->pending( $db ) ) {
			throw new RuntimeException( 'privacy_restore_pending' );
		}
	}

	/**
	 * Marca una baja como aplicada dentro de la misma transacción que borra.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param UnitOfWork $work Transacción en curso.
	 * @param string     $ref Identificador opaco de la baja.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public static function mark( wpdb $db, UnitOfWork $work, string $ref ): void {
		$sql = $db->prepare(
			"INSERT INTO `{$db->prefix}bsc_chat_events` (id,dedupe_key,kind,state,received_at) SELECT %s,UNHEX(%s),%s,'processed',UTC_TIMESTAMP(6) FROM DUAL WHERE CONNECTION_ID()=" . (int) $work->connection_id() . ' ON DUPLICATE KEY UPDATE kind=kind',
			$ref,
			hash( 'sha256', 'bsc-chat-erasure:' . $ref ),
			self::KIND
		);
		if ( false === $db->query( $sql ) ) {
			throw new RuntimeException( 'privacy_write_failed' );
		}
	}

	/**
	 * Hora de la base, la misma que fecha las filas que se borran.
	 *
	 * @param wpdb $db Conexión del sitio.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public static function now( wpdb $db ): string {
		$now = $db->get_var( 'SELECT CAST(UTC_TIMESTAMP(6) AS CHAR)' );
		if ( ! is_string( $now ) || 1 !== preg_match( self::DATE, $now ) ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return $now;
	}

	/**
	 * Huellas de unas identidades, para anotarlas.
	 *
	 * @param wpdb         $db Conexión del sitio.
	 * @param list<string> $ids Identidades.
	 * @return list<array{identity:string,channel:string,account:string,subject:string}>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public static function subjects( wpdb $db, array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$row = $db->get_row( $db->prepare( "SELECT channel,HEX(account_key) AS account,HEX(subject_key) AS subject FROM `{$db->prefix}bsc_chat_identities` WHERE id=%s", $id ), ARRAY_A );
			if ( ! is_array( $row ) || '' !== (string) $db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			$out[] = array(
				'identity' => (string) $id,
				'channel'  => (string) $row['channel'],
				'account'  => strtolower( (string) $row['account'] ),
				'subject'  => strtolower( (string) $row['subject'] ),
			);
		}
		return $out;
	}

	/**
	 * Identidades de esta base que corresponden a las huellas anotadas, aunque la copia las tenga con otro identificador.
	 *
	 * @param wpdb                                                                        $db Conexión del sitio.
	 * @param list<array{identity:string,channel:string,account:string,subject:string}> $subjects Huellas.
	 * @return list<string> Identificadores bloqueados para escribir.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public static function identities( wpdb $db, array $subjects ): array {
		$ids = array();
		foreach ( $subjects as $known ) {
			$id = $db->get_var( $db->prepare( "SELECT id FROM `{$db->prefix}bsc_chat_identities` WHERE channel=%s AND account_key=UNHEX(%s) AND subject_key=UNHEX(%s) FOR UPDATE", $known['channel'], $known['account'], $known['subject'] ) );
			if ( '' !== (string) $db->last_error ) {
				throw new RuntimeException( 'privacy_read_failed' );
			}
			if ( null !== $id ) {
				$ids[] = (string) $id;
			}
		}
		return $ids;
	}

	/**
	 * Si la persona volvió a verificarse o tiene mensajes posteriores a la baja. Eso se conserva.
	 *
	 * @param wpdb   $db Conexión del sitio.
	 * @param string $identity Identidad.
	 * @param string $at Fecha de la baja.
	 * @return array{verified:bool,active:bool}
	 * @throws RuntimeException Si falla la lectura.
	 */
	public static function since( wpdb $db, string $identity, string $at ): array {
		$p   = $db->prefix . 'bsc_chat_';
		$row = $db->get_row(
			$db->prepare(
				"SELECT IFNULL(i.verified_at>%s,0) AS verified, EXISTS (SELECT 1 FROM `{$p}messages` m INNER JOIN `{$p}threads` t ON t.id=m.thread_id WHERE t.identity_id=i.id AND m.created_at>%s) AS written FROM `{$p}identities` i WHERE i.id=%s",
				$at,
				$at,
				$identity
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || '' !== (string) $db->last_error ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return array(
			'verified' => (bool) (int) $row['verified'],
			'active'   => (bool) (int) $row['verified'] || (bool) (int) $row['written'],
		);
	}

	/**
	 * Exige el formato exacto de una línea.
	 *
	 * @param array<string,mixed> $data Línea decodificada.
	 * @return array{ref:string,at:string,scope:string,customer:int,subjects:list<array{identity:string,channel:string,account:string,subject:string}>}
	 * @throws RuntimeException Si está dañada.
	 */
	private static function valid( array $data ): array {
		$ok = is_string( $data['ref'] ?? null ) && 1 === preg_match( self::UUID, $data['ref'] )
			&& is_string( $data['at'] ?? null ) && 1 === preg_match( self::DATE, $data['at'] )
			&& in_array( $data['scope'] ?? null, self::SCOPES, true )
			&& is_int( $data['customer'] ?? null ) && $data['customer'] >= 0
			&& is_array( $data['subjects'] ?? null );
		foreach ( $ok ? $data['subjects'] : array() as $known ) {
			$ok = $ok && is_array( $known ) && 1 === preg_match( self::UUID, (string) ( $known['identity'] ?? '' ) )
				&& 1 === preg_match( '/^[a-z0-9_-]{1,12}$/D', (string) ( $known['channel'] ?? '' ) )
				&& 1 === preg_match( '/^[0-9a-f]{64}$/D', (string) ( $known['account'] ?? '' ) )
				&& 1 === preg_match( '/^[0-9a-f]{64}$/D', (string) ( $known['subject'] ?? '' ) );
		}
		if ( ! $ok ) {
			throw new RuntimeException( 'privacy_register_corrupt' );
		}
		return array(
			'ref'      => $data['ref'],
			'at'       => $data['at'],
			'scope'    => $data['scope'],
			'customer' => $data['customer'],
			'subjects' => array_values( $data['subjects'] ),
		);
	}
}

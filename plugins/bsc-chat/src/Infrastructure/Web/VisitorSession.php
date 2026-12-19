<?php
/**
 * Sesión firmada de la visitante del chat web y contadores de tasa.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\Clock;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/**
 * Emite, verifica y rota la sesión anónima de una visitante.
 *
 * La sesión es una cadena `bsc1.<sid>.<generación>.<caducidad>.<firma>`. El `sid` son 128 bits aleatorios
 * (no derivan de nada de la visitante) y la firma es un HMAC con la clave de huellas del módulo sobre la
 * cuenta, el `sid`, la generación y la caducidad, así que ni se adivina ni se transfiere a otro sitio.
 *
 * Además de la firma, el servidor guarda una fila por sesión: permite revocar, rotar y limitar la vida
 * total. La rotación es un compare-and-swap sobre la generación: aunque dos peticiones coincidan, una sola
 * avanza y ambas terminan con la misma sesión vigente. La generación anterior sigue valiendo un instante
 * (`GRACE`) para no romper peticiones en vuelo y después muere aunque su caducidad no haya llegado.
 *
 * Toda comparación de firmas es en tiempo constante. Un fallo de cualquier clase (forma, firma, caducidad,
 * generación, revocación) devuelve lo mismo, null, para que quien llama no pueda distinguirlos.
 */
final class VisitorSession {
	/** Segundos que vale una sesión sin rotar. */
	public const TOKEN_TTL = 86400;
	/** Segundos desde la última emisión tras los cuales una petición válida recibe una sesión nueva. */
	public const ROTATE_AFTER = 3600;
	/** Segundos que la generación anterior sigue valiendo tras una rotación. */
	public const GRACE = 120;
	/** Vida máxima de una sesión aunque se rote sin parar. */
	public const LIFETIME = 604800;
	/** Segundos que se conserva una sesión caducada (y su bandeja) antes de purgarla. */
	public const RETENTION = 2592000;

	private const TOKEN = '/^bsc1\.([0-9a-f]{32})\.([1-9][0-9]{0,9})\.([1-9][0-9]{0,10})\.([0-9a-f]{64})$/D';

	/**
	 * Tabla de sesiones.
	 *
	 * @var string
	 */
	private readonly string $sessions;

	/**
	 * Tabla de respuestas pendientes de lectura.
	 *
	 * @var string
	 */
	private readonly string $outbox;

	/**
	 * Tabla de contadores de tasa.
	 *
	 * @var string
	 */
	private readonly string $rate;

	/**
	 * Conecta la tabla de sesiones y de contadores.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Huellas con clave separada del cifrado.
	 * @param Clock      $clock Reloj UTC.
	 * @param string     $account Cuenta del canal, parte de lo que se firma.
	 * @throws InvalidArgumentException Si el prefijo o la cuenta no son válidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly Encryption $crypto, private readonly Clock $clock, private readonly string $account = 'bsc-web' ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,46}$/D', $db->prefix ) || ! preg_match( '/^[a-zA-Z0-9_.:-]{1,64}$/D', $account ) ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$this->sessions = $db->prefix . 'bsc_chat_web_sessions';
		$this->outbox   = $db->prefix . 'bsc_chat_web_outbox';
		$this->rate     = $db->prefix . 'bsc_chat_web_rate';
	}

	/**
	 * Crea una sesión anónima nueva.
	 *
	 * @return array{token:string,expires_in:int}
	 * @throws RuntimeException Si no se puede guardar.
	 */
	public function open(): array {
		$now = $this->now();
		$sid = bin2hex( random_bytes( 16 ) );
		$sql = $this->db->prepare(
			"INSERT INTO `{$this->sessions}` (sid,gen,prev_until,rotated_at,created_at,expires_at,revoked,out_seq) VALUES (%s,1,0,%d,%d,%d,0,0)",
			$sid,
			$now,
			$now,
			$now + self::LIFETIME
		);
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'web_session_unavailable' );
		}
		return array(
			'token'      => $this->mint( $sid, 1, min( $now + self::TOKEN_TTL, $now + self::LIFETIME ) ),
			'expires_in' => self::TOKEN_TTL,
		);
	}

	/**
	 * Verifica una sesión sin tocar nada.
	 *
	 * @param string $token Cadena presentada por la visitante.
	 * @return string|null Identificador de la sesión, o null por cualquier motivo.
	 */
	public function peek( #[SensitiveParameter] string $token ): ?string {
		$found = $this->resolve( $token );
		return null === $found ? null : $found['sid'];
	}

	/**
	 * Verifica la sesión y, si toca, la rota.
	 *
	 * @param string $token Cadena presentada por la visitante.
	 * @return array{sid:string,token:string|null}|null Sesión nueva en `token` si hubo rotación.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function touch( #[SensitiveParameter] string $token ): ?array {
		$found = $this->resolve( $token );
		if ( null === $found ) {
			return null;
		}
		$row = $found['row'];
		if ( $found['gen'] !== $row['gen'] || $this->now() - $row['rotated_at'] < self::ROTATE_AFTER ) {
			return array(
				'sid'   => $found['sid'],
				'token' => null,
			);
		}
		$now = $this->now();
		$sql = $this->db->prepare(
			"UPDATE `{$this->sessions}` SET gen=gen+1,prev_until=%d,rotated_at=%d WHERE sid=%s AND gen=%d AND revoked=0 AND expires_at>%d",
			$now + self::GRACE,
			$now,
			$found['sid'],
			$row['gen'],
			$now
		);
		$won = $this->db->query( $sql );
		if ( false === $won ) {
			throw new RuntimeException( 'web_session_unavailable' );
		}
		// Si otra petición rotó primero, se entrega la generación que ya quedó vigente.
		$current = $this->row( $found['sid'] );
		if ( null === $current || 0 !== $current['revoked'] || $current['expires_at'] <= $now ) {
			return null;
		}
		return array(
			'sid'   => $found['sid'],
			'token' => $this->mint( $found['sid'], $current['gen'], min( $current['rotated_at'] + self::TOKEN_TTL, $current['expires_at'] ) ),
		);
	}

	/**
	 * Revoca una sesión. No borra su historial.
	 *
	 * @param string $sid Identificador de la sesión.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function revoke( string $sid ): void {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || false === $this->db->query( $this->db->prepare( "UPDATE `{$this->sessions}` SET revoked=1 WHERE sid=%s", $sid ) ) ) {
			throw new RuntimeException( 'web_session_unavailable' );
		}
	}

	/**
	 * Consume una unidad de una cubeta de ventana fija. Falla cerrado.
	 *
	 * El sujeto (una IP o un `sid`) se guarda solo como huella con clave. La suma y la decisión son una sola
	 * sentencia atómica: dos conexiones simultáneas nunca superan el límite.
	 *
	 * @param string $bucket Nombre de la cubeta (`ip`, `send`...).
	 * @param string $subject Sujeto que se limita.
	 * @param int    $limit Máximo de operaciones por ventana.
	 * @param int    $window Segundos de la ventana.
	 * @return bool Verdadero si aún cabe.
	 * @throws InvalidArgumentException Si los parámetros no son válidos.
	 * @throws RuntimeException Si el contador no responde: quien llama debe negar.
	 */
	public function hit( string $bucket, #[SensitiveParameter] string $subject, int $limit, int $window ): bool {
		if ( 1 !== preg_match( '/^[a-z]{1,16}$/D', $bucket ) || '' === $subject || $limit < 1 || $window < 1 ) {
			throw new InvalidArgumentException( 'invalid_rate_configuration' );
		}
		$now = $this->now();
		$key = bin2hex( $this->crypto->fingerprint( $bucket . '|' . $subject, 'web_rate:' . $this->account ) );
		$sql = $this->db->prepare(
			"INSERT INTO `{$this->rate}` (bucket,window_start,hits) VALUES (UNHEX(%s),%d,LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE hits=LAST_INSERT_ID(IF(window_start<=%d,1,hits+1)),window_start=IF(window_start<=%d,%d,window_start)",
			$key,
			$now,
			$now - $window,
			$now - $window,
			$now
		);
		if ( false === $this->db->query( $sql ) ) {
			throw new RuntimeException( 'web_rate_unavailable' );
		}
		$hits = $this->db->get_var( 'SELECT LAST_INSERT_ID()' );
		if ( ! is_string( $hits ) || ! ctype_digit( $hits ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'web_rate_unavailable' );
		}
		return (int) $hits <= $limit;
	}

	/**
	 * Comprueba forma, firma, caducidad, generación y estado, en ese orden.
	 *
	 * @param string $token Cadena presentada.
	 * @return array{sid:string,gen:int,row:array{gen:int,prev_until:int,rotated_at:int,expires_at:int,revoked:int}}|null
	 * @throws RuntimeException Si el almacén falla.
	 */
	private function resolve( #[SensitiveParameter] string $token ): ?array {
		if ( strlen( $token ) > 200 || 1 !== preg_match( self::TOKEN, $token, $part ) ) {
			return null;
		}
		$sid = $part[1];
		$gen = (int) $part[2];
		$exp = (int) $part[3];
		// La firma se compara siempre antes de leer la base: sin ella no hay consulta.
		if ( ! hash_equals( $this->mac( $sid, $gen, $exp ), $part[4] ) ) {
			return null;
		}
		$now = $this->now();
		$row = $this->row( $sid );
		if ( $exp <= $now || null === $row || 0 !== $row['revoked'] || $row['expires_at'] <= $now ) {
			return null;
		}
		$current = $gen === $row['gen'];
		$grace   = $gen === $row['gen'] - 1 && $now <= $row['prev_until'];
		return $current || $grace ? compact( 'sid', 'gen', 'row' ) : null;
	}

	/**
	 * Lee la fila de una sesión.
	 *
	 * @param string $sid Identificador ya validado.
	 * @return array{gen:int,prev_until:int,rotated_at:int,expires_at:int,revoked:int}|null
	 * @throws RuntimeException Si el almacén falla.
	 */
	private function row( string $sid ): ?array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT gen,prev_until,rotated_at,expires_at,revoked FROM `{$this->sessions}` WHERE sid=%s", $sid ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'web_session_unavailable' );
		}
		if ( ! isset( $rows[0] ) ) {
			return null;
		}
		return array(
			'gen'        => (int) $rows[0]['gen'],
			'prev_until' => (int) $rows[0]['prev_until'],
			'rotated_at' => (int) $rows[0]['rotated_at'],
			'expires_at' => (int) $rows[0]['expires_at'],
			'revoked'    => (int) $rows[0]['revoked'],
		);
	}

	/**
	 * Firma una generación.
	 *
	 * @param string $sid Identificador.
	 * @param int    $gen Generación.
	 * @param int    $exp Caducidad.
	 */
	private function mint( string $sid, int $gen, int $exp ): string {
		return 'bsc1.' . $sid . '.' . $gen . '.' . $exp . '.' . $this->mac( $sid, $gen, $exp );
	}

	/**
	 * Firma con la cuenta incluida: una sesión de otro sitio o de otra cuenta no valida.
	 *
	 * @param string $sid Identificador.
	 * @param int    $gen Generación.
	 * @param int    $exp Caducidad.
	 */
	private function mac( string $sid, int $gen, int $exp ): string {
		return bin2hex( $this->crypto->fingerprint( $this->account . '|' . $sid . '|' . $gen . '|' . $exp, 'web_session' ) );
	}

	/**
	 * Aplica la retención: borra las sesiones caducadas hace más de `RETENTION` segundos con su bandeja de
	 * respuestas, y los contadores de ventanas cerradas hace más de un día.
	 *
	 * Pensado para cron (el watchdog lo invoca desde la integración); no depende de que alguien abra una sesión.
	 * Cada llamada procesa como máximo `$batch` sesiones, así que una pasada nunca retiene el almacén mucho
	 * tiempo; repetir hasta que `sessions` sea 0. Es idempotente y segura ante ejecuciones simultáneas.
	 *
	 * @param int $batch Sesiones por pasada, de 1 a 10000.
	 * @return array{sessions:int,replies:int,counters:int} Filas borradas.
	 * @throws InvalidArgumentException Si el lote no es válido.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function purge( int $batch = 500 ): array {
		if ( $batch < 1 || $batch > 10000 ) {
			throw new InvalidArgumentException( 'invalid_batch' );
		}
		$now  = $this->now();
		$rows = $this->db->get_results( $this->db->prepare( "SELECT sid FROM `{$this->sessions}` WHERE expires_at<=%d ORDER BY expires_at LIMIT {$batch}", $now - self::RETENTION ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'web_purge_unavailable' );
		}
		$sids    = array_map( static fn( array $row ): string => (string) $row['sid'], $rows );
		$replies = 0;
		$deleted = 0;
		if ( array() !== $sids ) {
			$list    = implode( ',', array_fill( 0, count( $sids ), '%s' ) );
			$replies = $this->db->query( $this->db->prepare( "DELETE FROM `{$this->outbox}` WHERE sid IN ({$list})", ...$sids ) );
			$deleted = false === $replies ? false : $this->db->query( $this->db->prepare( "DELETE FROM `{$this->sessions}` WHERE sid IN ({$list}) AND expires_at<=%d", ...array_merge( $sids, array( $now - self::RETENTION ) ) ) );
		}
		$counters = $this->db->query( $this->db->prepare( "DELETE FROM `{$this->rate}` WHERE window_start<%d", $now - 86400 ) );
		if ( false === $replies || false === $deleted || false === $counters ) {
			throw new RuntimeException( 'web_purge_unavailable' );
		}
		return array(
			'sessions' => (int) $deleted,
			'replies'  => (int) $replies,
			'counters' => (int) $counters,
		);
	}

	/** Segundos Unix del reloj. */
	private function now(): int {
		return (int) $this->clock->now()->format( 'U' );
	}
}

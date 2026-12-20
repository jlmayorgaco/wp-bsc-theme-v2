<?php
/**
 * Persistencia de los avisos al equipo: preferencias, suscripciones push y reclamos con caducidad.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\Notify\WebPush;
use BSC\Chat\Infrastructure\Security\Encryption;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/**
 * Consultas preparadas sobre las tablas de la migración 012.
 *
 * El reclamo cumple el contrato de ADM12: atómico, con caducidad y liberable. Se toma con
 * `INSERT IGNORE` (gana quien inserta la fila) y, si la fila existe, con una actualización condicional a que ya
 * haya caducado: la fila bloqueada por una conexión hace que la otra reevalúe la condición con el valor confirmado
 * y pierda. No lee y luego escribe.
 */
final class NotifyStore {
	/** Dispositivos que puede registrar una persona. */
	public const MAX_SUBSCRIPTIONS = 10;

	/** Reclamos propios que la instancia recuerda para poder liberarlos. */
	private const MAX_HELD = 64;

	/** Caducidad más larga de un reclamo, en segundos (30 días). */
	private const MAX_TTL = 2592000;

	/**
	 * Prefijo de las tablas del módulo.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Caducidad de cada reclamo tomado por esta instancia, para liberar solo el propio.
	 *
	 * @var array<string,int>
	 */
	private array $held = array();

	/**
	 * Si la tabla ya tiene la columna `secret` (migración 023). Solo se recuerda el sí.
	 *
	 * @var bool
	 */
	private bool $sealed_column = false;

	/**
	 * Usa la conexión del sitio.
	 *
	 * @param wpdb            $db Conexión del sitio.
	 * @param Encryption|null $crypto Cifrado de las suscripciones push (SEC05). Sin él no se guarda ninguna suscripción.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly ?Encryption $crypto = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_notify_connection' );
		}
		$this->prefix = $db->prefix . 'bsc_chat_';
	}

	/**
	 * Preferencias de una persona. Sin fila guardada, los avisos están activos.
	 *
	 * @param int $user Persona del equipo.
	 * @return array{enabled:bool,push:bool,mail:bool}
	 */
	public function preferences( int $user ): array {
		$table = $this->prefix . 'notify_prefs';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT enabled,push,mail FROM `{$table}` WHERE user_id=%d", $user ), ARRAY_A );
		if ( 1 !== count( $rows ) ) {
			return array(
				'enabled' => true,
				'push'    => true,
				'mail'    => true,
			);
		}
		return array(
			'enabled' => '1' === (string) $rows[0]['enabled'],
			'push'    => '1' === (string) $rows[0]['push'],
			'mail'    => '1' === (string) $rows[0]['mail'],
		);
	}

	/**
	 * Guarda las preferencias de una persona, reemplazando las anteriores.
	 *
	 * @param int  $user Persona del equipo.
	 * @param bool $enabled Si recibe avisos.
	 * @param bool $push Si admite push.
	 * @param bool $mail Si admite correo.
	 * @param int  $now Segundos Unix.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function save_preferences( int $user, bool $enabled, bool $push, bool $mail, int $now ): void {
		$table = $this->prefix . 'notify_prefs';
		$this->write(
			$this->db->prepare(
				"INSERT INTO `{$table}` (user_id,enabled,push,mail,updated_at) VALUES (%d,%d,%d,%d,%d) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled), push=VALUES(push), mail=VALUES(mail), updated_at=VALUES(updated_at)",
				$user,
				$enabled ? 1 : 0,
				$push ? 1 : 0,
				$mail ? 1 : 0,
				$now
			)
		);
	}

	/**
	 * Registra o actualiza el dispositivo de una persona.
	 *
	 * @param int    $user Persona del equipo.
	 * @param string $endpoint Dirección de push https.
	 * @param string $client_key Clave pública del navegador (base64url).
	 * @param string $auth Secreto de autenticación del navegador (base64url).
	 * @param int    $now Segundos Unix.
	 * @return bool Falso si la persona ya alcanzó el máximo de dispositivos.
	 * @throws InvalidArgumentException Si algún dato no tiene el formato permitido.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function subscribe( int $user, string $endpoint, #[\SensitiveParameter] string $client_key, #[\SensitiveParameter] string $auth, int $now ): bool {
		// La misma lista cerrada de servicios que usa WebPush al enviar: una suscripción nunca apunta a la red interna.
		if ( $user < 1 || strlen( $endpoint ) > 1000 || 1 !== preg_match( '#^https://[\x21-\x7E]+$#D', $endpoint ) || ! WebPush::allowed( $endpoint )
			|| 1 !== preg_match( '/^[A-Za-z0-9_=+\/.-]{1,200}$/D', $client_key ) || 1 !== preg_match( '/^[A-Za-z0-9_=+\/.-]{1,100}$/D', $auth ) ) {
			throw new InvalidArgumentException( 'invalid_subscription' );
		}
		$table = $this->prefix . 'notify_subs';
		if ( null === $this->crypto ) {
			throw new RuntimeException( 'notify_encryption_unavailable' );
		}
		if ( ! $this->has_secret_column() ) {
			// Nunca en claro: sin la migración 023 no se registran dispositivos nuevos.
			throw new RuntimeException( 'notify_schema_pending' );
		}
		$hash = bin2hex( hash( 'sha256', $endpoint, true ) );
		// El tope por persona se comprueba y se escribe bajo un bloqueo con nombre propio de la persona: dos altas simultáneas no lo superan.
		$name = self::lock_name( $this->prefix, (string) ( $this->db->dbname ?? '' ), $user );
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			throw new RuntimeException( 'notify_lock_timeout' );
		}
		try {
			$known = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE user_id=%d AND endpoint_hash=UNHEX(%s)", $user, $hash ) );
			if ( 0 === $known && $this->subscriptions( $user ) >= self::MAX_SUBSCRIPTIONS ) {
				return false;
			}
			// SEC05: el extremo y las claves se guardan juntos en un solo sobre cifrado y atado a la persona. Las columnas en claro quedan vacías.
			$sealed = $this->seal( $user, $endpoint, $client_key, $auth );
			$this->write(
				$this->db->prepare(
					"INSERT INTO `{$table}` (user_id,endpoint_hash,endpoint,client_key,auth_key,secret,created_at) VALUES (%d,UNHEX(%s),'','','',%s,%d) ON DUPLICATE KEY UPDATE endpoint='', client_key='', auth_key='', secret=VALUES(secret)",
					$user,
					$hash,
					$sealed,
					$now
				)
			);
		} finally {
			$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		return true;
	}

	/**
	 * Nombre del bloqueo de suscripciones de una persona: hash con la base de datos y el prefijo, de 60 caracteres como máximo
	 * (MySQL admite 64) y distinto entre sitios que comparten servidor.
	 *
	 * @param string $prefix Prefijo de las tablas del módulo.
	 * @param string $database Base de datos de la conexión.
	 * @param int    $user Persona.
	 */
	public static function lock_name( string $prefix, string $database, int $user ): string {
		return 'bsc_' . substr( hash( 'sha256', $database . ':' . $prefix . ':subs:' . $user ), 0, 56 );
	}

	/**
	 * Retira un dispositivo de la persona. Nadie retira el de otra.
	 *
	 * @param int    $user Persona del equipo.
	 * @param string $endpoint Dirección de push.
	 * @return bool Verdadero si existía.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function unsubscribe( int $user, string $endpoint ): bool {
		$table = $this->prefix . 'notify_subs';
		return 1 === $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE user_id=%d AND endpoint_hash=UNHEX(%s)", $user, bin2hex( hash( 'sha256', $endpoint, true ) ) ) );
	}

	/**
	 * Direcciones de push de una persona, descifradas solo para enviar.
	 *
	 * Un sobre que no se puede abrir (clave distinta o dato alterado) se omite: no hay aviso a una dirección dudosa. Una fila
	 * anterior a SEC05 con el extremo en claro se devuelve y se cifra en el acto; si no se puede cifrar, sigue como estaba.
	 *
	 * @param int $user Persona del equipo.
	 * @return list<string>
	 */
	public function endpoints( int $user ): array {
		$table = $this->prefix . 'notify_subs';
		if ( ! $this->has_secret_column() ) {
			$rows = $this->db->get_results( $this->db->prepare( "SELECT endpoint FROM `{$table}` WHERE user_id=%d AND endpoint<>'' ORDER BY created_at,endpoint_hash", $user ), ARRAY_A );
			return array_values( array_map( static fn( array $row ): string => (string) $row['endpoint'], $rows ) );
		}
		$rows = $this->db->get_results( $this->db->prepare( "SELECT HEX(endpoint_hash) AS hash, endpoint, secret FROM `{$table}` WHERE user_id=%d ORDER BY created_at,endpoint_hash", $user ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$secret = (string) ( $row['secret'] ?? '' );
			if ( '' !== $secret ) {
				$plain = $this->open( $user, $secret );
				if ( null !== $plain ) {
					$out[] = $plain['endpoint'];
				}
			} elseif ( '' !== (string) $row['endpoint'] ) {
				$out[] = (string) $row['endpoint'];
				$this->protect_row( $user, (string) $row['hash'] );
			}
		}
		return $out;
	}

	/**
	 * Cifra las suscripciones guardadas en claro antes de SEC05. Es reanudable: cada fila se cifra y se limpia en una sola
	 * escritura condicionada a que siga en claro, así que repetirlo no cambia nada ya protegido.
	 *
	 * @param int $limit Filas por llamada.
	 * @return int Filas protegidas en esta llamada.
	 */
	public function protect_legacy( int $limit = 200 ): int {
		if ( null === $this->crypto || ! $this->has_secret_column() ) {
			return 0;
		}
		$table = $this->prefix . 'notify_subs';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT user_id, HEX(endpoint_hash) AS hash FROM `{$table}` WHERE secret IS NULL AND endpoint<>'' ORDER BY user_id,endpoint_hash LIMIT %d", max( 1, min( 1000, $limit ) ) ), ARRAY_A );
		$done  = 0;
		foreach ( $rows as $row ) {
			$done += $this->protect_row( (int) $row['user_id'], (string) $row['hash'] ) ? 1 : 0;
		}
		return $done;
	}

	/**
	 * Personas con algún dispositivo registrado.
	 *
	 * @return list<int>
	 */
	public function subscribers(): array {
		$table = $this->prefix . 'notify_subs';
		$rows  = $this->db->get_results( "SELECT DISTINCT user_id FROM `{$table}` ORDER BY user_id LIMIT 5000", ARRAY_A );
		return array_values( array_map( static fn( array $row ): int => (int) $row['user_id'], $rows ) );
	}

	/**
	 * Borra todas las suscripciones de una persona (baja de la cuenta o retiro de sus permisos).
	 *
	 * @param int $user Persona del equipo.
	 * @return int Dispositivos borrados.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function delete_user( int $user ): int {
		if ( $user < 1 ) {
			return 0;
		}
		$table = $this->prefix . 'notify_subs';
		return $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE user_id=%d", $user ) );
	}

	/**
	 * Cifra una fila en claro. Falla en silencio: la fila sigue funcionando y se reintenta en el siguiente mantenimiento.
	 *
	 * @param int    $user Persona.
	 * @param string $hash Huella del extremo en hexadecimal.
	 */
	private function protect_row( int $user, string $hash ): bool {
		if ( null === $this->crypto || 1 !== preg_match( '/^[0-9A-Fa-f]{64}$/D', $hash ) ) {
			return false;
		}
		$table = $this->prefix . 'notify_subs';
		try {
			$row = $this->db->get_row( $this->db->prepare( "SELECT endpoint, client_key, auth_key FROM `{$table}` WHERE user_id=%d AND endpoint_hash=UNHEX(%s) AND secret IS NULL AND endpoint<>''", $user, $hash ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				return false;
			}
			$sealed = $this->seal( $user, (string) $row['endpoint'], (string) $row['client_key'], (string) $row['auth_key'] );
			return 1 === $this->write( $this->db->prepare( "UPDATE `{$table}` SET secret=%s, endpoint='', client_key='', auth_key='' WHERE user_id=%d AND endpoint_hash=UNHEX(%s) AND secret IS NULL", $sealed, $user, $hash ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Sobre cifrado con el extremo y las dos claves, atado a la persona.
	 *
	 * @param int    $user Persona.
	 * @param string $endpoint Dirección de push.
	 * @param string $client_key Clave pública del navegador.
	 * @param string $auth Secreto de autenticación.
	 * @throws RuntimeException Si no hay cifrado.
	 */
	private function seal( int $user, string $endpoint, #[\SensitiveParameter] string $client_key, #[\SensitiveParameter] string $auth ): string {
		if ( null === $this->crypto ) {
			throw new RuntimeException( 'notify_encryption_unavailable' );
		}
		return $this->crypto->encrypt( (string) json_encode( array( 'e' => $endpoint, 'k' => $client_key, 'a' => $auth ), JSON_THROW_ON_ERROR ), 'notify:' . $user );
	}

	/**
	 * Abre un sobre. Nulo si no se puede abrir o no tiene la forma esperada.
	 *
	 * @param int    $user Persona.
	 * @param string $sealed Sobre guardado.
	 * @return array{endpoint:string,client_key:string,auth:string}|null
	 */
	private function open( int $user, string $sealed ): ?array {
		if ( null === $this->crypto ) {
			return null;
		}
		try {
			$data = json_decode( $this->crypto->decrypt( $sealed, 'notify:' . $user ), true, 8, JSON_THROW_ON_ERROR );
		} catch ( Throwable ) {
			return null;
		}
		return is_array( $data ) && is_string( $data['e'] ?? null ) && is_string( $data['k'] ?? null ) && is_string( $data['a'] ?? null )
			? array( 'endpoint' => $data['e'], 'client_key' => $data['k'], 'auth' => $data['a'] )
			: null;
	}

	/** Si la tabla ya tiene la columna del sobre cifrado (migración 023). */
	private function has_secret_column(): bool {
		if ( ! $this->sealed_column ) {
			$table                = $this->prefix . 'notify_subs';
			$this->sealed_column = null !== $this->db->get_var( $this->db->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'secret' ) );
		}
		return $this->sealed_column;
	}

	/**
	 * Cantidad de dispositivos de una persona.
	 *
	 * @param int $user Persona del equipo.
	 */
	public function subscriptions( int $user ): int {
		$table = $this->prefix . 'notify_subs';
		return (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE user_id=%d", $user ) );
	}

	/**
	 * Reclama una clave de forma atómica. Solo una conexión la obtiene; vuelve a estar libre al caducar o al liberarse.
	 *
	 * @param string $key Clave de 1 a 80 caracteres `a-z 0-9 : _ -`.
	 * @param int    $ttl Segundos de vigencia.
	 * @param int    $now Segundos Unix.
	 * @return bool Verdadero si esta llamada obtuvo el reclamo.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function claim( string $key, int $ttl, int $now ): bool {
		if ( 1 !== preg_match( '/^[a-z0-9:_-]{1,80}$/D', $key ) || $ttl < 1 || $ttl > self::MAX_TTL || $now < 1 ) {
			return false;
		}
		$table = $this->prefix . 'notify_claims';
		if ( 1 === $this->write( $this->db->prepare( "INSERT IGNORE INTO `{$table}` (claim_key,expires_at) VALUES (%s,%d)", $key, $now + $ttl ) ) ) {
			$this->remember( $key, $now + $ttl );
			return true;
		}
		// La fila existe: solo se toma si ya caducó. La condición se evalúa con la fila bloqueada, no con una lectura previa.
		if ( 1 === $this->write( $this->db->prepare( "UPDATE `{$table}` SET expires_at=%d WHERE claim_key=%s AND expires_at<=%d", $now + $ttl, $key, $now ) ) ) {
			$this->remember( $key, $now + $ttl );
			return true;
		}
		return false;
	}

	/**
	 * Recuerda la caducidad de un reclamo propio. La memoria es acotada: al llegar al máximo se olvida el más antiguo
	 * (liberar un reclamo olvidado no hace nada y el reclamo caduca solo).
	 *
	 * @param string $key Clave.
	 * @param int    $expires Caducidad.
	 */
	private function remember( string $key, int $expires ): void {
		unset( $this->held[ $key ] );
		$this->held[ $key ] = $expires;
		if ( count( $this->held ) > self::MAX_HELD ) {
			array_shift( $this->held );
		}
	}

	/**
	 * Si hay un reclamo vigente con esa clave, sin tomarlo.
	 *
	 * @param string $key Clave.
	 * @param int    $now Segundos Unix.
	 */
	public function holds( string $key, int $now ): bool {
		$table = $this->prefix . 'notify_claims';
		return null !== $this->db->get_var( $this->db->prepare( "SELECT claim_key FROM `{$table}` WHERE claim_key=%s AND expires_at>%d", $key, $now ) );
	}

	/**
	 * Libera un reclamo propio cuando nadie recibió el aviso, para permitir el reintento.
	 *
	 * Solo borra la fila si sigue siendo la que esta instancia reclamó (misma caducidad): si el reclamo caducó y otra
	 * conexión ya lo tomó, la liberación tardía no toca el suyo. Una clave que esta instancia no reclamó no se borra.
	 *
	 * @param string $key Clave reclamada.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function release( string $key ): void {
		if ( ! isset( $this->held[ $key ] ) ) {
			return;
		}
		$expires = $this->held[ $key ];
		unset( $this->held[ $key ] );
		$table = $this->prefix . 'notify_claims';
		$this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE claim_key=%s AND expires_at=%d", $key, $expires ) );
	}

	/**
	 * Borra los reclamos caducados.
	 *
	 * @param int $now Segundos Unix.
	 * @return int Reclamos borrados.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function purge( int $now ): int {
		$table = $this->prefix . 'notify_claims';
		return $this->write( $this->db->prepare( "DELETE FROM `{$table}` WHERE expires_at<=%d", $now ) );
	}

	/**
	 * Cifras de chat del resumen diario para el rango `[desde, hasta)` en UTC. Solo números.
	 *
	 * Las esperas cuentan los chats cuya espera actual empezó en el rango: la espera anterior de un chat se sobrescribe.
	 *
	 * @param int    $team Equipo.
	 * @param string $from Inicio `Y-m-d H:i:s` UTC.
	 * @param string $to Fin exclusivo `Y-m-d H:i:s` UTC.
	 * @return array{chats:int,waiting_episodes:int,unanswered:int}
	 * @throws InvalidArgumentException Si las fechas no tienen el formato.
	 */
	public function chat_figures( int $team, string $from, string $to ): array {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $from ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $to ) ) {
			throw new InvalidArgumentException( 'invalid_range' );
		}
		$threads = $this->prefix . 'threads';
		$row     = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(last_inbound_at>=%s AND last_inbound_at<%s) AS chats, SUM(waiting_since>=%s AND waiting_since<%s) AS episodes, SUM(state='waiting') AS unanswered FROM `{$threads}` WHERE team_id=%d",
				$from,
				$to,
				$from,
				$to,
				$team
			),
			ARRAY_A
		);
		return array(
			'chats'            => (int) ( $row['chats'] ?? 0 ),
			'waiting_episodes' => (int) ( $row['episodes'] ?? 0 ),
			'unanswered'       => (int) ( $row['unanswered'] ?? 0 ),
		);
	}

	/**
	 * Pedidos de WooCommerce originados en un chat y actualizados en el rango `[desde, hasta)` en UTC.
	 *
	 * @param string $from Inicio `Y-m-d H:i:s` UTC.
	 * @param string $to Fin exclusivo `Y-m-d H:i:s` UTC.
	 * @return list<int>
	 * @throws InvalidArgumentException Si las fechas no tienen el formato.
	 */
	public function chat_orders( string $from, string $to ): array {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $from ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $to ) ) {
			throw new InvalidArgumentException( 'invalid_range' );
		}
		$orders = $this->prefix . 'orders';
		$rows   = $this->db->get_results( $this->db->prepare( "SELECT order_id FROM `{$orders}` WHERE updated_at>=%s AND updated_at<%s ORDER BY order_id LIMIT 5000", $from, $to ), ARRAY_A );
		return array_values( array_map( static fn( array $row ): int => (int) $row['order_id'], $rows ) );
	}

	/**
	 * Ejecuta una escritura y falla si la base la rechaza.
	 *
	 * @param string $sql Consulta preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si la escritura falla.
	 */
	private function write( string $sql ): int {
		try {
			$result = $this->db->query( $sql );
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'notify_write_failed', 0, $error );
		}
		if ( false === $result ) {
			throw new RuntimeException( 'notify_write_failed' );
		}
		return (int) $result;
	}
}

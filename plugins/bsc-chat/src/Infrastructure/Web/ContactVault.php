<?php
/**
 * Almacén de contactos dejados fuera de horario (WEB04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Infrastructure\Security\Encryption;
use DateTimeImmutable;
use RuntimeException;
use wpdb;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cumple el contrato de `LeaveContact`: cifra el teléfono y el nombre con el identificador de la fila como contexto, busca por
 * huella con clave y deja que las claves únicas (`one_per_session`, `one_per_phone`) decidan la repetición, también entre dos conexiones.
 * Solo la clave duplicada del teléfono es el resultado `taken`; cualquier otro error del almacén se lanza.
 */
final class ContactVault {
	/**
	 * Conecta el almacén.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Cifrado del módulo.
	 */
	public function __construct( private readonly wpdb $db, private readonly Encryption $crypto ) {}

	/**
	 * Las operaciones como las espera `LeaveContact`.
	 *
	 * @return array<string,callable>
	 */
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

	/** Tabla de los códigos de traspaso (CAN04): se borra y exporta junto con los contactos de la misma sesión. */
	private function handoff(): string {
		return $this->db->prefix . 'bsc_chat_web_handoff';
	}

	/**
	 * Huella con clave del teléfono, en hexadecimal.
	 *
	 * @param string $phone Teléfono normalizado.
	 */
	private function fingerprint( #[\SensitiveParameter] string $phone ): string {
		return bin2hex( $this->crypto->fingerprint( $phone, 'web_contact:phone' ) );
	}

	/**
	 * Guarda el contacto de una sesión.
	 *
	 * @param string            $sid Sesión.
	 * @param string            $thread_id Hilo.
	 * @param string            $phone Teléfono `+57…`.
	 * @param string|null       $name Nombre.
	 * @param string            $preference Preferencia de contacto.
	 * @param string            $consent_version Versión de la autorización.
	 * @param string            $consent_hash Huella del texto autorizado.
	 * @param DateTimeImmutable $at Cuándo.
	 * @param DateTimeImmutable $expires Retención.
	 * @return string `created`, `updated`, `unchanged` o `taken`.
	 * @throws RuntimeException Si el almacén falla por otra causa.
	 */
	public function save( string $sid, string $thread_id, #[\SensitiveParameter] string $phone, #[\SensitiveParameter] ?string $name, string $preference, string $consent_version, string $consent_hash, DateTimeImmutable $at, DateTimeImmutable $expires ): string {
		$fp      = $this->fingerprint( $phone );
		$payload = (string) wp_json_encode(
			array(
				'phone' => $phone,
				'name'  => $name,
			)
		);
		$mine    = $this->db->get_row( $this->db->prepare( "SELECT id,HEX(phone_fp) AS fp,preference,consent_version,consent_hash,expires_at FROM `{$this->table()}` WHERE sid=%s FOR UPDATE", $sid ), ARRAY_A );
		if ( is_array( $mine ) ) {
			if ( strtolower( (string) $mine['fp'] ) === $fp && $preference === $mine['preference']
				&& $consent_version === $mine['consent_version'] && $consent_hash === $mine['consent_hash']
				&& (int) $mine['expires_at'] > $at->getTimestamp() ) {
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
		$sql  = $this->db->prepare(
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
		$id = (int) $this->db->insert_id;
		if ( $id < 1 || 1 !== $this->db->query( $this->db->prepare( "UPDATE `{$this->table()}` SET contact_cipher=%s WHERE id=%d", $this->crypto->encrypt( $payload, 'web_contact:' . $id ), $id ) ) ) {
			throw new RuntimeException( 'contact_write_failed' );
		}
		return 'created';
	}

	/**
	 * Traduce el resultado de una escritura.
	 *
	 * @param int|bool $result Resultado de `wpdb::query`.
	 * @param string   $ok Valor si salió bien.
	 * @throws RuntimeException Si falló por otra causa que la clave duplicada del teléfono.
	 */
	private function outcome( int|bool $result, string $ok ): string {
		if ( false !== $result ) {
			return $ok;
		}
		if ( str_contains( (string) $this->db->last_error, 'Duplicate entry' ) && str_contains( (string) $this->db->last_error, 'one_per_phone' ) ) {
			return 'taken';
		}
		throw new RuntimeException( 'contact_store_failed' );
	}

	/**
	 * Contacto más reciente de un hilo.
	 *
	 * @param string $thread_id Hilo.
	 * @return array{phone:string,name:?string,preference:string,left_at:string}|null
	 */
	public function for_thread( string $thread_id ): ?array {
		$row = $this->db->get_row( $this->db->prepare( "SELECT id,contact_cipher,preference,created_at FROM `{$this->table()}` WHERE thread_id=%s AND expires_at>UNIX_TIMESTAMP() ORDER BY id DESC LIMIT 1", $thread_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$data = json_decode( $this->crypto->decrypt( (string) $row['contact_cipher'], 'web_contact:' . $row['id'] ), true );
		if ( ! is_array( $data ) || ! is_string( $data['phone'] ?? null ) ) {
			return null;
		}
		return array(
			'phone'      => $data['phone'],
			'name'       => is_string( $data['name'] ?? null ) ? $data['name'] : null,
			'preference' => (string) $row['preference'],
			'left_at'    => gmdate( 'c', (int) $row['created_at'] ),
		);
	}

	/**
	 * Borra los contactos de una sesión.
	 *
	 * @param string $sid Sesión.
	 */
	public function withdraw( string $sid ): int {
		$this->count( $this->db->query( $this->db->prepare( "DELETE FROM `{$this->handoff()}` WHERE sid=%s", $sid ) ) );
		return $this->count( $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) ) );
	}

	/**
	 * Exportación con la forma de OPS02.
	 *
	 * @param string $phone Teléfono normalizado.
	 * @param int    $limit Máximo de filas.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	public function export( #[\SensitiveParameter] string $phone, int $limit ): array {
		$rows = $this->db->get_results( $this->db->prepare( "SELECT id,contact_cipher,preference,purpose,consent_version,created_at,expires_at FROM `{$this->table()}` WHERE phone_fp=UNHEX(%s) ORDER BY id LIMIT %d", $this->fingerprint( $phone ), $limit ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data  = json_decode( $this->crypto->decrypt( (string) $row['contact_cipher'], 'web_contact:' . $row['id'] ), true );
			$out[] = array(
				'id'    => 'web-contact-' . $row['id'],
				'label' => 'Contacto dejado fuera de horario',
				'value' => 'Teléfono: ' . ( is_array( $data ) ? (string) ( $data['phone'] ?? '' ) : '' ) . '; nombre: ' . ( is_array( $data ) && is_string( $data['name'] ?? null ) ? $data['name'] : 'no indicado' ) . '; preferencia: ' . $row['preference'] . '; verificado: no; finalidad: ' . $row['purpose'] . '; autorización: ' . $row['consent_version'] . '; publicidad: no; se borra el ' . gmdate( 'Y-m-d', (int) $row['expires_at'] ),
			);
		}
		// CAN04: el resumen de continuidad (asunto y bolsa) de las sesiones de ese teléfono, mientras no haya vencido o se haya entregado.
		$handoffs = $this->db->get_results( $this->db->prepare( "SELECT HEX(h.code_fp) AS fp,h.summary_cipher,h.expires_at,h.used_at FROM `{$this->handoff()}` h JOIN `{$this->table()}` c ON c.sid=h.sid WHERE c.phone_fp=UNHEX(%s) ORDER BY h.expires_at LIMIT %d", $this->fingerprint( $phone ), $limit ), ARRAY_A );
		foreach ( is_array( $handoffs ) ? $handoffs : array() as $row ) {
			$summary = null;
			if ( is_string( $row['summary_cipher'] ?? null ) && '' !== $row['summary_cipher'] ) {
				$summary = json_decode( $this->crypto->decrypt( (string) $row['summary_cipher'], 'web_handoff:' . strtolower( (string) $row['fp'] ) ), true );
			}
			$lines = array();
			foreach ( is_array( $summary ) && is_array( $summary['items'] ?? null ) ? $summary['items'] : array() as $item ) {
				$lines[] = (int) ( $item['qty'] ?? 0 ) . ' × ' . (string) ( $item['label'] ?? '' ) . ' (#' . (int) ( $item['id'] ?? 0 ) . ')';
			}
			$out[] = array(
				'id'    => 'web-handoff-' . strtolower( substr( (string) $row['fp'], 0, 12 ) ),
				'label' => 'Resumen para continuar en WhatsApp',
				'value' => 'Asunto: ' . ( is_array( $summary ) && is_string( $summary['subject'] ?? null ) ? $summary['subject'] : 'no indicado' ) . '; bolsa: ' . ( array() === $lines ? 'vacía' : implode( '; ', $lines ) ) . '; ' . ( null === $row['used_at'] ? 'sin usar' : 'usado' ) . '; se borra el ' . gmdate( 'Y-m-d', (int) $row['expires_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Borra los contactos de un teléfono.
	 *
	 * @param string $phone Teléfono normalizado.
	 * @param int    $limit Máximo de filas.
	 */
	public function erase( #[\SensitiveParameter] string $phone, int $limit ): int {
		// Primero el resumen y los códigos de esas sesiones; después, los contactos que los enlazan.
		$this->count( $this->db->query( $this->db->prepare( "DELETE h FROM `{$this->handoff()}` h JOIN `{$this->table()}` c ON c.sid=h.sid WHERE c.phone_fp=UNHEX(%s)", $this->fingerprint( $phone ) ) ) );
		return $this->count( $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE phone_fp=UNHEX(%s) LIMIT %d", $this->fingerprint( $phone ), $limit ) ) );
	}

	/**
	 * Borra lo vencido.
	 *
	 * @param DateTimeImmutable $now Ahora.
	 * @param int               $limit Tamaño del lote.
	 */
	public function purge( DateTimeImmutable $now, int $limit ): int {
		return $this->count( $this->db->query( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE expires_at<=%d LIMIT %d", $now->getTimestamp(), $limit ) ) );
	}

	/**
	 * Filas afectadas, o error si la sentencia falló.
	 *
	 * @param int|bool $result Resultado de `wpdb::query`.
	 * @throws RuntimeException Si falló.
	 */
	private function count( int|bool $result ): int {
		if ( false === $result ) {
			throw new RuntimeException( 'contact_store_failed' );
		}
		return (int) $result;
	}
}

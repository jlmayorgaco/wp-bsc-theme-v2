<?php
/**
 * Almacén de códigos de traspaso a WhatsApp y de su resumen.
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
 * Implementa el contrato de `ContinueOnWhatsApp`: solo guarda la huella con clave del código (nunca el código), un código nuevo
 * reemplaza al anterior de la sesión, canjear es una sola sentencia atómica y el resumen se guarda cifrado aparte y se entrega una
 * sola vez. Cualquier error del almacén se lanza: quien llama lo trata como fallo y no entrega nada.
 */
final class HandoffVault {
	/**
	 * Conecta el almacén.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Cifrado del módulo.
	 */
	public function __construct( private readonly wpdb $db, private readonly Encryption $crypto ) {}

	/**
	 * Las operaciones como las espera `ContinueOnWhatsApp`.
	 *
	 * @return array<string,callable>
	 */
	public function ops(): array {
		return array(
			'issue'         => $this->issue( ... ),
			'redeem'        => $this->redeem( ... ),
			'erase_session' => $this->erase_session( ... ),
			'purge'         => $this->purge( ... ),
			'keep'          => $this->keep( ... ),
			'take'          => $this->take( ... ),
		);
	}

	/** Tabla. */
	private function table(): string {
		return $this->db->prefix . 'bsc_chat_web_handoff';
	}

	/**
	 * Huella con clave del código, en hexadecimal.
	 *
	 * @param string $code Código.
	 */
	private function fingerprint( #[\SensitiveParameter] string $code ): string {
		return bin2hex( $this->crypto->fingerprint( $code, 'web_handoff:code' ) );
	}

	/**
	 * Guarda la huella del código y borra el anterior de la sesión.
	 *
	 * @param string            $sid Sesión.
	 * @param string            $code Código.
	 * @param DateTimeImmutable $expires Vencimiento.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function issue( string $sid, #[\SensitiveParameter] string $code, DateTimeImmutable $expires ): void {
		$this->run( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) );
		$this->run( $this->db->prepare( "INSERT INTO `{$this->table()}` (code_fp,sid,expires_at,used_at) VALUES (UNHEX(%s),%s,%d,NULL)", $this->fingerprint( $code ), $sid, $expires->getTimestamp() ) );
	}

	/**
	 * Gasta el código y devuelve la sesión, o nulo si no existe, ya se usó o venció.
	 *
	 * @param string            $code Código.
	 * @param DateTimeImmutable $now Ahora.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function redeem( #[\SensitiveParameter] string $code, DateTimeImmutable $now ): ?string {
		$fp  = $this->fingerprint( $code );
		$won = $this->run( $this->db->prepare( "UPDATE `{$this->table()}` SET used_at=%d WHERE code_fp=UNHEX(%s) AND used_at IS NULL AND expires_at>%d", $now->getTimestamp(), $fp, $now->getTimestamp() ) );
		if ( 1 !== $won ) {
			return null;
		}
		$sid = $this->db->get_var( $this->db->prepare( "SELECT sid FROM `{$this->table()}` WHERE code_fp=UNHEX(%s)", $fp ) );
		return is_string( $sid ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $sid ) ? $sid : null;
	}

	/**
	 * Borra los códigos y resúmenes de una sesión.
	 *
	 * @param string $sid Sesión.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function erase_session( string $sid ): int {
		return $this->run( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE sid=%s", $sid ) );
	}

	/**
	 * Borra lo usado o vencido.
	 *
	 * @param DateTimeImmutable $now Ahora.
	 * @param int               $limit Tamaño del lote.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function purge( DateTimeImmutable $now, int $limit ): int {
		return $this->run( $this->db->prepare( "DELETE FROM `{$this->table()}` WHERE expires_at<=%d OR used_at IS NOT NULL LIMIT %d", $now->getTimestamp(), $limit ) );
	}

	/**
	 * Guarda, cifrado, el resumen del código vigente de la sesión; con texto vacío lo borra.
	 *
	 * @param string            $sid Sesión.
	 * @param string            $json Resumen en JSON.
	 * @param DateTimeImmutable $expires Vencimiento (el del código).
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function keep( string $sid, #[\SensitiveParameter] string $json, DateTimeImmutable $expires ): void {
		$row = $this->db->get_row( $this->db->prepare( "SELECT HEX(code_fp) AS fp FROM `{$this->table()}` WHERE sid=%s AND used_at IS NULL AND expires_at>=%d ORDER BY expires_at DESC LIMIT 1", $sid, $expires->getTimestamp() ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'handoff_missing_code' );
		}
		if ( '' === $json ) {
			$this->run( $this->db->prepare( "UPDATE `{$this->table()}` SET summary_cipher=NULL WHERE code_fp=UNHEX(%s)", (string) $row['fp'] ) );
			return;
		}
		$this->run( $this->db->prepare( "UPDATE `{$this->table()}` SET summary_cipher=%s WHERE code_fp=UNHEX(%s)", $this->crypto->encrypt( $json, 'web_handoff:' . strtolower( (string) $row['fp'] ) ), (string) $row['fp'] ) );
	}

	/**
	 * Entrega el resumen del código ya canjeado de la sesión, una sola vez y solo si no venció.
	 *
	 * @param string            $sid Sesión.
	 * @param DateTimeImmutable $now Ahora.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function take( string $sid, DateTimeImmutable $now ): ?string {
		$row = $this->db->get_row( $this->db->prepare( "SELECT HEX(code_fp) AS fp, summary_cipher FROM `{$this->table()}` WHERE sid=%s AND used_at IS NOT NULL AND expires_at>%d AND summary_cipher IS NOT NULL ORDER BY used_at DESC LIMIT 1", $sid, $now->getTimestamp() ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		// Quien gana la sentencia lo entrega: dos conexiones a la vez no lo reciben las dos.
		if ( 1 !== $this->run( $this->db->prepare( "UPDATE `{$this->table()}` SET summary_cipher=NULL WHERE code_fp=UNHEX(%s) AND summary_cipher IS NOT NULL", (string) $row['fp'] ) ) ) {
			return null;
		}
		return $this->crypto->decrypt( (string) $row['summary_cipher'], 'web_handoff:' . strtolower( (string) $row['fp'] ) );
	}

	/**
	 * Guarda, cifrada, la respuesta del intento con su clave de idempotencia, en la fila del código vigente de la sesión.
	 *
	 * @param string $sid Sesión.
	 * @param string $key Clave del intento (UUID).
	 * @param string $json Respuesta (enlace y vencimiento).
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function remember( string $sid, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $json ): void {
		$row = $this->db->get_row( $this->db->prepare( "SELECT HEX(code_fp) AS fp FROM `{$this->table()}` WHERE sid=%s AND used_at IS NULL ORDER BY expires_at DESC LIMIT 1", $sid ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'handoff_missing_code' );
		}
		$this->run( $this->db->prepare( "UPDATE `{$this->table()}` SET key_fp=UNHEX(%s),replay_cipher=%s WHERE code_fp=UNHEX(%s)", bin2hex( $this->crypto->fingerprint( $sid . '|' . $key, 'web_handoff:key' ) ), $this->crypto->encrypt( $json, 'web_handoff:replay:' . strtolower( (string) $row['fp'] ) ), (string) $row['fp'] ) );
	}

	/**
	 * Respuesta guardada para esa clave, si el código sigue vigente y sin canjear.
	 *
	 * @param string            $sid Sesión.
	 * @param string            $key Clave del intento.
	 * @param DateTimeImmutable $now Ahora.
	 * @throws RuntimeException Si el almacén falla.
	 */
	public function recall( string $sid, #[\SensitiveParameter] string $key, DateTimeImmutable $now ): ?string {
		$row = $this->db->get_row( $this->db->prepare( "SELECT HEX(code_fp) AS fp, replay_cipher FROM `{$this->table()}` WHERE sid=%s AND key_fp=UNHEX(%s) AND used_at IS NULL AND expires_at>%d AND replay_cipher IS NOT NULL LIMIT 1", $sid, bin2hex( $this->crypto->fingerprint( $sid . '|' . $key, 'web_handoff:key' ) ), $now->getTimestamp() ), ARRAY_A );
		return is_array( $row ) ? $this->crypto->decrypt( (string) $row['replay_cipher'], 'web_handoff:replay:' . strtolower( (string) $row['fp'] ) ) : null;
	}

	/**
	 * Ejecuta una sentencia y lanza si falla.
	 *
	 * @param string $sql Sentencia ya preparada.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si el almacén falla.
	 */
	private function run( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result || '' !== (string) $this->db->last_error ) {
			throw new RuntimeException( 'handoff_store_failed' );
		}
		return (int) $result;
	}
}

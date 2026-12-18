<?php
/**
 * Transactional private verification storage.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\VerificationStore as VerificationStorePort;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/** Store challenges in links and update the channel identity under a lock. */
final readonly class VerificationStore implements VerificationStorePort {
	/**
	 * The destination resolver must return only an independently verified private
	 * email for this thread. Enqueue and audit must write locally using the same
	 * transaction. The delivery worker must erase secret_cipher after delivery.
	 *
	 * @param wpdb       $db Shared connection.
	 * @param UnitOfWork $work Shared transaction.
	 * @param Encryption $crypto Authenticated encryption.
	 * @param string     $key Email fingerprint key shared with VerifyCustomer.
	 * @param Closure    $destination Resolve verified email, or null.
	 * @param Closure    $enqueue Record a delivery job by link ID.
	 * @param Closure    $audit Record a link audit without private content.
	 * @phpstan-param Closure(string):?string $destination
	 * @phpstan-param Closure(string,string):void $enqueue Link ID, thread ID.
	 * @phpstan-param Closure(string,int):void $audit Thread ID, account ID.
	 * @throws InvalidArgumentException Si la conexión o clave son inválidas.
	 */
	public function __construct(
		private wpdb $db,
		private UnitOfWork $work,
		private Encryption $crypto,
		#[SensitiveParameter] private string $key,
		private Closure $destination,
		private Closure $enqueue,
		private Closure $audit
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) || strlen( $key ) < 32 ) {
			throw new InvalidArgumentException( 'invalid_verification_configuration' );
		}
	}

	/**
	 * Prepara un enlace sin revelar si hubo destinatario.
	 *
	 * @param string $thread Hilo verificado por el servidor.
	 * @param int    $version Versión esperada.
	 * @param string $digest Huella del código.
	 * @param int    $expires Vencimiento UTC.
	 * @param string $token Código temporal privado.
	 */
	public function issue( string $thread, int $version, string $digest, int $expires, #[SensitiveParameter] string $token ): string {
		return $this->work->run_or_join(
			function () use ( $thread, $version, $digest, $expires, $token ): string {
				$p   = $this->db->prefix;
				$row = $this->db->get_row( $this->db->prepare( "SELECT version FROM `{$p}bsc_chat_threads` WHERE id=%s FOR UPDATE", $thread ), ARRAY_A );
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'verification_read_failed' );
				}
				if ( ! is_array( $row ) || (int) $row['version'] !== $version ) {
					throw new OperationRejected( 'conflict' );
				}
				$id      = wp_generate_uuid4();
				$revoked = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}bsc_chat_links` SET state='revoked',secret_cipher=NULL,session_key=NULL WHERE thread_id=%s AND purpose='identity' AND state='active' AND CONNECTION_ID()=%d",
						$thread,
						(int) $this->work->connection_id()
					)
				);
				if ( false === $revoked ) {
					throw new RuntimeException( 'verification_revoke_failed' );
				}
				$email = ( $this->destination )( $thread );
				if ( null === $email || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
					return $id;
				}
				$email  = strtolower( trim( $email ) );
				$fp     = hash_hmac( 'sha256', $email, $this->key );
				$cipher = $this->crypto->encrypt( $email . "\n" . $token, 'identity-delivery:' . $id );
				$sql    = $this->db->prepare(
					"INSERT INTO `{$p}bsc_chat_links` (id,thread_id,purpose,token_digest,secret_cipher,session_key,state,expires_at) SELECT %s,%s,'identity',UNHEX(%s),%s,UNHEX(%s),'active',%s WHERE CONNECTION_ID()=%d",
					$id,
					$thread,
					$digest,
					$cipher,
					$fp,
					gmdate( 'Y-m-d H:i:s', $expires ),
					(int) $this->work->connection_id()
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'verification_write_failed' );
				}
				( $this->enqueue )( $id, $thread );
				return $id;
			}
		);
	}

	/**
	 * Vincula y consume en la misma transacción.
	 *
	 * @param string $digest Huella del código.
	 * @param string $fingerprint Huella protegida del correo autenticado.
	 * @param int    $account Cuenta de la sesión de WordPress.
	 * @param int    $now Instante UTC.
	 */
	public function consume( string $digest, string $fingerprint, int $account, int $now ): bool {
		if ( $account < 1 || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ) {
			return false;
		}
		return $this->work->run_or_join(
			function () use ( $digest, $fingerprint, $account, $now ): bool {
				$p     = $this->db->prefix;
				$stamp = gmdate( 'Y-m-d H:i:s', $now );
				$row   = $this->db->get_row(
					$this->db->prepare(
						"SELECT id,thread_id FROM `{$p}bsc_chat_links` WHERE token_digest=UNHEX(%s) AND session_key=UNHEX(%s) AND purpose='identity' AND state='active' AND expires_at>%s FOR UPDATE",
						$digest,
						$fingerprint,
						$stamp
					),
					ARRAY_A
				);
				if ( '' !== $this->db->last_error ) {
					throw new RuntimeException( 'verification_read_failed' );
				}
				if ( ! is_array( $row ) ) {
					return false;
				}
				$changed = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}bsc_chat_identities` i JOIN `{$p}bsc_chat_threads` t ON t.identity_id=i.id SET i.customer_id=%d,i.verified_at=%s WHERE t.id=%s AND (i.customer_id IS NULL OR i.customer_id=%d) AND CONNECTION_ID()=%d",
						$account,
						$stamp,
						$row['thread_id'],
						$account,
						(int) $this->work->connection_id()
					)
				);
				if ( false === $changed ) {
					throw new RuntimeException( 'verification_write_failed' );
				}
				if ( 1 !== $changed ) {
					return false;
				}
				$used = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}bsc_chat_links` SET state='used',used_at=%s,secret_cipher=NULL WHERE id=%s AND state='active' AND CONNECTION_ID()=%d",
						$stamp,
						$row['id'],
						(int) $this->work->connection_id()
					)
				);
				if ( 1 !== $used ) {
					throw new RuntimeException( 'verification_write_failed' );
				}
				( $this->audit )( $row['thread_id'], $account );
				return true;
			}
		);
	}
}

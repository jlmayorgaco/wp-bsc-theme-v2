<?php
/** Almacén de desafíos privados para WhatsApp. @package BSC\Chat */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\Sales\VerifyCustomer;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Infrastructure\Security\Encryption;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;
use wpdb;

/** El desafío de WhatsApp solo se consume en su propia página y en el hilo autorizado. */
final readonly class WhatsAppIdentityStore {
	public function __construct( private wpdb $db, private UnitOfWork $work, private string $key, private int $team, private Encryption $crypto, private ?Closure $eligible = null ) {
		if ( ! $work->uses_connection( $db ) || strlen( $key ) < 32 || $team < 1 ) {
			throw new RuntimeException( 'invalid_verification_configuration' );
		}
	}

	/** El canal debe seguir habilitado para lectura automática en el momento de uso. */
	private function eligible( string $thread ): bool {
		try {
			return null !== $this->eligible && true === ( $this->eligible )( $thread );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Revoca la autorización y los desafíos del remitente sin modificar pedidos. */
	public function unlink( string $thread, int $version ): bool {
		if ( ! CommandInput::uuid( $thread ) || $version < 1 ) {
			return false;
		}
		return $this->work->run( function () use ( $thread, $version ): bool {
			$this->work->lock( 'wa-identity-thread:' . $thread );
			$p = $this->db->prefix;
			$row = $this->db->get_row( $this->db->prepare(
				"SELECT t.version,i.id AS identity_id,i.customer_id FROM `{$p}bsc_chat_threads` t JOIN `{$p}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.channel='whatsapp' FOR UPDATE",
				$thread, $this->team
			), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'verification_read_failed' );
			}
			if ( ! is_array( $row ) || (int) $row['version'] !== $version ) {
				return false;
			}
			$conn = (int) $this->work->connection_id();
			if ( null !== $row['customer_id'] ) {
				$changed = $this->db->query( $this->db->prepare(
					"UPDATE `{$p}bsc_chat_identities` SET customer_id=NULL,verified_at=NULL WHERE id=%s AND customer_id=%d AND CONNECTION_ID()=%d",
					$row['identity_id'], (int) $row['customer_id'], $conn
				) );
				if ( 1 !== $changed ) {
					throw new RuntimeException( 'verification_write_failed' );
				}
			}
			// Siempre: los vínculos por código nacen sin cuenta y una verificación vencida deja la identidad sin ella.
			$this->revoke_thread_links( $row['identity_id'], $conn );
			$this->revoke_challenges( $row['identity_id'], $conn );
			return true;
		} );
	}

	/** Igual que el borrado de privacidad: los vínculos entre canales de esta identidad se retiran y pierden la cuenta. */
	private function revoke_thread_links( string $identity, int $conn ): void {
		$p = $this->db->prefix;
		$revoked = $this->db->query( $this->db->prepare(
			"UPDATE `{$p}bsc_chat_thread_links` l JOIN `{$p}bsc_chat_threads` t ON t.id IN (l.thread_a,l.thread_b) SET l.revoked_at=IFNULL(l.revoked_at,UNIX_TIMESTAMP()),l.revoked_by=IFNULL(l.revoked_by,0),l.customer_id=NULL WHERE t.identity_id=%s AND CONNECTION_ID()=%d",
			$identity, $conn
		) );
		if ( false === $revoked ) {
			throw new RuntimeException( 'verification_write_failed' );
		}
	}

	private function revoke_challenges( string $identity, int $conn ): void {
		$p = $this->db->prefix;
		$revoked = $this->db->query( $this->db->prepare(
			"UPDATE `{$p}bsc_chat_links` l JOIN `{$p}bsc_chat_threads` t ON t.id=l.thread_id SET l.state='revoked',l.secret_cipher=NULL WHERE l.purpose IN ('wa_identity','identity') AND l.state='active' AND t.identity_id=%s AND CONNECTION_ID()=%d",
			$identity, $conn
		) );
		if ( false === $revoked ) {
			throw new RuntimeException( 'verification_write_failed' );
		}
	}

	/** Limpia hasta 100 desafíos vencidos y 100 huellas fuera de la ventana de abuso. */
	public function purge(): int {
		return $this->work->run( function (): int {
			$p = $this->db->prefix;
			$conn = (int) $this->work->connection_id();
			$expired = $this->db->query( $this->db->prepare(
				"UPDATE `{$p}bsc_chat_links` SET state='expired',secret_cipher=NULL WHERE purpose='wa_identity' AND state='active' AND expires_at<=UTC_TIMESTAMP() AND thread_id IN (SELECT id FROM `{$p}bsc_chat_threads` WHERE team_id=%d) AND CONNECTION_ID()=%d LIMIT 100",
				$this->team, $conn
			) );
			$cleared = $this->db->query( $this->db->prepare(
				"UPDATE `{$p}bsc_chat_links` SET session_key=NULL,secret_cipher=NULL WHERE purpose='wa_identity' AND state IN ('expired','used','revoked') AND expires_at<=UTC_TIMESTAMP()-INTERVAL 45 MINUTE AND (session_key IS NOT NULL OR secret_cipher IS NOT NULL) AND thread_id IN (SELECT id FROM `{$p}bsc_chat_threads` WHERE team_id=%d) AND CONNECTION_ID()=%d LIMIT 100",
				$this->team, $conn
			) );
			if ( false === $expired || false === $cleared ) {
				throw new RuntimeException( 'verification_purge_failed' );
			}
			return (int) $expired + (int) $cleared;
		} );
	}

	/** Reutiliza el verificador de correo con un canje propio para esta finalidad. */
	public function verifier( Closure $audit ): VerifyCustomer {
		$unused = static function (): never { throw new RuntimeException( 'unsupported' ); };
		return new VerifyCustomer( $this->key, time(...), $unused, fn( string $digest, string $fp, int $account, int $now ): bool => $this->consume( $digest, $fp, $account, $now, $audit ) );
	}

	/** @return array{email:string,last:string}|null Vista privada para el titular del enlace. */
	public function preview( string $token ): ?array {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return null;
		}
		$p = $this->db->prefix;
		$row = $this->db->get_row( $this->db->prepare(
			"SELECT l.id,l.thread_id,l.secret_cipher,t.generation,i.id AS identity_id,i.profile_cipher FROM `{$p}bsc_chat_links` l JOIN `{$p}bsc_chat_threads` t ON t.id=l.thread_id JOIN `{$p}bsc_chat_identities` i ON i.id=t.identity_id WHERE l.token_digest=UNHEX(%s) AND l.purpose='wa_identity' AND l.state='active' AND l.expires_at>UTC_TIMESTAMP() AND t.team_id=%d AND t.state='bot' AND t.reason IS NULL AND i.channel='whatsapp' AND i.customer_id IS NULL AND l.secret_cipher IS NOT NULL",
			hash( 'sha256', $token ), $this->team
		), ARRAY_A );
		if ( ! is_array( $row ) || ! $this->eligible( $row['thread_id'] ) ) {
			return null;
		}
		try {
			$payload = json_decode( $this->crypto->decrypt( (string) $row['secret_cipher'], 'wa-identity:' . $row['id'] ), true, 8, JSON_THROW_ON_ERROR );
			$email = (string) ( $payload['email'] ?? '' );
			if ( ( $payload['identity'] ?? null ) !== $row['identity_id'] || (int) ( $payload['generation'] ?? 0 ) !== (int) $row['generation'] || ! hash_equals( (string) ( $payload['profile'] ?? '' ), hash( 'sha256', (string) $row['profile_cipher'] ) ) ) {
				return null;
			}
			$profile = json_decode( $this->crypto->decrypt( (string) $row['profile_cipher'], 'identity:' . $row['identity_id'] ), true, 8, JSON_THROW_ON_ERROR );
			$digits = preg_replace( '/\D/', '', (string) ( $profile[1] ?? '' ) );
			if ( ! filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $digits ) < 7 ) {
				return null;
			}
			return array( 'email' => $email, 'last' => substr( $digits, -4 ) );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	private function consume( string $digest, string $fp, int $account, int $now, Closure $audit ): bool {
		if ( $account < 1 || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $fp ) ) {
			return false;
		}
		return $this->work->run_or_join( function () use ( $digest, $fp, $account, $now, $audit ): bool {
			$p = $this->db->prefix;
			$row = $this->db->get_row( $this->db->prepare(
				"SELECT l.id,l.thread_id,l.secret_cipher,t.generation,i.id AS identity_id,i.profile_cipher FROM `{$p}bsc_chat_links` l JOIN `{$p}bsc_chat_threads` t ON t.id=l.thread_id JOIN `{$p}bsc_chat_identities` i ON i.id=t.identity_id WHERE l.token_digest=UNHEX(%s) AND l.session_key=UNHEX(%s) AND l.purpose='wa_identity' AND l.state='active' AND l.expires_at>%s AND t.team_id=%d AND t.state='bot' AND t.reason IS NULL AND i.channel='whatsapp' AND i.customer_id IS NULL AND l.secret_cipher IS NOT NULL FOR UPDATE",
				$digest, $fp, gmdate( 'Y-m-d H:i:s', $now ), $this->team
			), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'verification_read_failed' );
			}
			if ( ! is_array( $row ) || ! $this->eligible( $row['thread_id'] ) ) {
				return false;
			}
			try {
				$payload = json_decode( $this->crypto->decrypt( (string) $row['secret_cipher'], 'wa-identity:' . $row['id'] ), true, 8, JSON_THROW_ON_ERROR );
			} catch ( Throwable $error ) {
				return false;
			}
			if ( ( $payload['identity'] ?? null ) !== $row['identity_id'] || (int) ( $payload['generation'] ?? 0 ) !== (int) $row['generation'] || ! hash_equals( (string) ( $payload['profile'] ?? '' ), hash( 'sha256', (string) $row['profile_cipher'] ) ) || ! hash_equals( $fp, hash_hmac( 'sha256', (string) ( $payload['email'] ?? '' ), $this->key ) ) ) {
				return false;
			}
			$stamp = gmdate( 'Y-m-d H:i:s', $now );
			$conn = (int) $this->work->connection_id();
			$changed = $this->db->query( $this->db->prepare(
				"UPDATE `{$p}bsc_chat_identities` SET customer_id=%d,verified_at=%s WHERE id=%s AND customer_id IS NULL AND CONNECTION_ID()=%d",
				$account, $stamp, $row['identity_id'], $conn
			) );
			$used = $this->db->query( $this->db->prepare(
				"UPDATE `{$p}bsc_chat_links` SET state='used',used_at=%s,secret_cipher=NULL WHERE id=%s AND state='active' AND CONNECTION_ID()=%d",
				$stamp, $row['id'], $conn
			) );
			if ( 1 !== $changed || 1 !== $used ) {
				throw new RuntimeException( 'verification_write_failed' );
			}
			$audit( $row['thread_id'], $account );
			return true;
		} );
	}

	/** @return array{token:string,email:string}|null Datos privados para el transporte inmediato. */
	public function issue( string $thread, int $version, string $email ): ?array {
		$email = strtolower( trim( $email ) );
		if ( ! CommandInput::uuid( $thread ) || $version < 1 || strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return null;
		}
		$fp = hash_hmac( 'sha256', $email, $this->key );
		// El transporte se invoca después del commit. No unir a una transacción externa.
		return $this->work->run( function () use ( $thread, $version, $email, $fp ): ?array {
			// Serializa también solicitudes del mismo correo desde distintos hilos.
			$this->work->lock( 'wa-identity-email:' . $fp );
			$this->work->lock( 'wa-identity-thread:' . $thread );
			$p = $this->db->prefix;
			$row = $this->db->get_row( $this->db->prepare(
				"SELECT t.version,t.generation,i.id AS identity_id,i.customer_id,i.verified_at,i.profile_cipher FROM `{$p}bsc_chat_threads` t JOIN `{$p}bsc_chat_identities` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND t.state='bot' AND t.reason IS NULL AND i.channel='whatsapp' FOR UPDATE",
				$thread, $this->team
			), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'verification_read_failed' );
			}
			if ( ! is_array( $row ) || (int) $row['version'] !== $version || ! $this->eligible( $thread ) ) {
				return null;
			}
			$now = time();
			if ( null !== $row['customer_id'] ) {
				// Solo una autorización comprobablemente vencida puede retirarse aquí.
				try {
					$verified = null === $row['verified_at'] ? null : new DateTimeImmutable( (string) $row['verified_at'], new DateTimeZone( 'UTC' ) );
				} catch ( Throwable $error ) {
					return null;
				}
				if ( null === $verified || $verified->getTimestamp() > $now || $now - $verified->getTimestamp() < Identity::WHATSAPP_READ_TTL ) {
					return null;
				}
			}
			// expires_at equivale a emisión + 15 minutos para estos desafíos.
			$since = gmdate( 'Y-m-d H:i:s', $now - 3600 + 900 );
			foreach ( array(
				$this->db->prepare( "SELECT COUNT(*) FROM `{$p}bsc_chat_links` l JOIN `{$p}bsc_chat_threads` t ON t.id=l.thread_id WHERE l.purpose='wa_identity' AND t.identity_id=%s AND l.expires_at>%s", $row['identity_id'], $since ),
				$this->db->prepare( "SELECT COUNT(*) FROM `{$p}bsc_chat_links` WHERE purpose='wa_identity' AND session_key=UNHEX(%s) AND expires_at>%s", $fp, $since ),
			) as $sql ) {
				$count = $this->db->get_var( $sql );
				if ( null === $count || '' !== $this->db->last_error ) {
					throw new RuntimeException( 'verification_read_failed' );
				}
				if ( (int) $count >= 3 ) {
					return null;
				}
			}
			if ( null !== $row['customer_id'] ) {
				$cleared = $this->db->query( $this->db->prepare(
					"UPDATE `{$p}bsc_chat_identities` SET customer_id=NULL,verified_at=NULL WHERE id=%s AND customer_id=%d AND CONNECTION_ID()=%d",
					$row['identity_id'], (int) $row['customer_id'], (int) $this->work->connection_id()
				) );
				if ( 1 !== $cleared ) {
					throw new RuntimeException( 'verification_write_failed' );
				}
			}
			// Conserva las filas y sus huellas para contar intentos durante una hora.
			$this->revoke_challenges( $row['identity_id'], (int) $this->work->connection_id() );
			$token = bin2hex( random_bytes( 32 ) );
			$id = wp_generate_uuid4();
			$cipher = $this->crypto->encrypt( json_encode( array( 'email' => $email, 'identity' => $row['identity_id'], 'generation' => (int) $row['generation'], 'profile' => hash( 'sha256', (string) $row['profile_cipher'] ) ), JSON_THROW_ON_ERROR ), 'wa-identity:' . $id );
			$sql = $this->db->prepare(
				"INSERT INTO `{$p}bsc_chat_links` (id,thread_id,purpose,token_digest,session_key,secret_cipher,state,expires_at) SELECT %s,%s,'wa_identity',UNHEX(%s),UNHEX(%s),%s,'active',%s WHERE CONNECTION_ID()=%d",
				$id, $thread, hash( 'sha256', $token ), $fp, $cipher, gmdate( 'Y-m-d H:i:s', $now + 900 ), (int) $this->work->connection_id()
			);
			if ( 1 !== $this->db->query( $sql ) ) {
				throw new RuntimeException( 'verification_write_failed' );
			}
			return array( 'token' => $token, 'email' => $email );
		} );
	}
}

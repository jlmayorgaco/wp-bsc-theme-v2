<?php
/**
 * Resuelve el destinatario de seguimiento desde la identidad cifrada del hilo.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Infrastructure\Security\Encryption;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use wpdb;

/** Una intención solo puede dirigirse a la identidad exacta de su hilo y cuenta. */
final class FollowupRecipient {
	/**
	 * @param wpdb $db Conexión del sitio.
	 * @param Encryption $crypto Cifrado y huellas de identidad.
	 * @param Closure $account fn(int $account,string $channel): ?string Cuenta del proveedor autorizada.
	 * @param Closure $paused fn(array $scope): bool Interruptor vigente del canal.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Encryption $crypto,
		private readonly Closure $account,
		private readonly Closure $paused
	) {}

	/**
	 * Lee la identidad efectiva. Un fallo, pausa o dato incompleto bloquea la salida.
	 *
	 * @param array<string,mixed> $scope Cuenta interna, equipo y canal.
	 * @param string $thread Hilo del trabajo.
	 */
	public function resolve( array $scope, string $thread ): ?Identity {
		try {
			$channel = $scope['channel'] ?? null;
			if ( ! is_int( $scope['account'] ?? null ) || $scope['account'] < 1
				|| ! is_int( $scope['team'] ?? null ) || $scope['team'] < 1
				|| ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
				|| '' === $thread || 1 !== preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $this->db->prefix )
				|| false !== ( $this->paused )( $scope ) ) {
				return null;
			}
			$account = ( $this->account )( $scope['account'], $channel );
			if ( ! is_string( $account ) || '' === $account ) {
				return null;
			}
			$key = bin2hex( $this->crypto->fingerprint( $account, 'account:' . $channel ) );
			$p = $this->db->prefix . 'bsc_chat_';
			$row = $this->db->get_row( $this->db->prepare(
				"SELECT i.id,i.channel,i.account_key,i.subject_key,i.profile_cipher,i.customer_id,i.verified_at FROM {$p}threads t JOIN {$p}identities i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s) LIMIT 1",
				$thread, $scope['team'], $channel, $key
			), ARRAY_A );
			if ( '' !== $this->db->last_error || ! is_array( $row ) || empty( $row['profile_cipher'] ) ) {
				return null;
			}
			$profile = json_decode( $this->crypto->decrypt( $row['profile_cipher'], 'identity:' . $row['id'] ), true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $profile ) || ! is_string( $profile[0] ?? null ) || ! is_string( $profile[1] ?? null )
				|| $account !== $profile[0] || $channel !== $row['channel']
				|| ! hash_equals( $key, bin2hex( $row['account_key'] ) )
				|| ! hash_equals( $row['subject_key'], $this->crypto->fingerprint( $profile[1], 'subject:' . $channel . ':' . $key ) ) ) {
				return null;
			}
			$verified = null;
			$customer = null;
			if ( null !== $row['verified_at'] && (int) $row['customer_id'] > 0 ) {
				$verified = new DateTimeImmutable( $row['verified_at'], new DateTimeZone( 'UTC' ) );
				if ( $verified > new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) ) {
					return null;
				}
				$customer = (int) $row['customer_id'];
			}
			return new Identity( $channel, $account, $profile[1], $customer, $verified, $row['id'] );
		} catch ( Throwable ) {
			return null;
		}
	}

	/** Comprueba el destino que el transporte pretende utilizar. */
	public function matches( array $scope, string $thread, Identity $destination ): bool {
		$actual = $this->resolve( $scope, $thread );
		return null !== $actual && $actual->id === $destination->id
			&& $actual->channel === $destination->channel && $actual->account === $destination->account
			&& $actual->customer_id === $destination->customer_id && $actual->verified_at == $destination->verified_at
			&& hash_equals( $actual->subject, $destination->subject );
	}
}

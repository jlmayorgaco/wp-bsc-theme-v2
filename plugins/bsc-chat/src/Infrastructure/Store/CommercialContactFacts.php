<?php
/**
 * Evidencia comercial de identidad, consentimiento y pedidos.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContactFacts;
use Closure;
use RuntimeException;
use Throwable;
use wpdb;

/** Solo cuentas verificadas en el canal y la cuenta del proveedor configurados. */
final class CommercialContactFacts implements ContactFacts {
	/**
	 * @param wpdb $db Conexión del sitio.
	 * @param Encryption $crypto Huellas de cuenta.
	 * @param ConsentStore $consents Historial del servidor.
	 * @param Closure $account fn(string $channel): ?string Cuenta del proveedor.
	 * @param Closure $commerce fn(array $subject): array Evidencia vigente de compras e incidencias.
	 * @param Closure $person_key fn(string $email,int $user): string Clave del tema.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly Encryption $crypto,
		private readonly ConsentStore $consents,
		private readonly Closure $account,
		private readonly Closure $commerce,
		private readonly Closure $person_key,
		private readonly int $team
	) {
		if ( $team < 1 || 1 !== preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new RuntimeException( 'invalid_database' );
		}
	}

	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		$closed = array( 'authorized' => false, 'withdrawn' => true, 'purchased' => false, 'issue_open' => true );
		$user = $subject['user_id'] ?? 0;
		$email = $subject['email'] ?? '';
		// `birthday` (PlanBirthday) exige el mismo permiso de marketing y las mismas comprobaciones que los demás.
		if ( ! in_array( $purpose, array( 'cart', 'repurchase', 'inactive', 'birthday' ), true )
			|| ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			|| ! is_int( $user ) || $user < 1 || ! is_string( $email ) || '' === $email
			|| ! is_int( $subject['origin_at'] ?? null ) || $subject['origin_at'] < 1
			|| 1 !== preg_match( '/^[0-9a-f]{64}$/D', $person ) ) {
			return $closed;
		}
		$data = get_userdata( $user );
		if ( ! is_object( $data ) || strtolower( trim( (string) $data->user_email ) ) !== $email
			|| ! hash_equals( $person, (string) ( $this->person_key )( $email, $user ) ) ) {
			return $closed;
		}
		$account = ( $this->account )( $channel );
		if ( ! is_string( $account ) || '' === $account ) {
			return $closed;
		}
		$key = bin2hex( $this->crypto->fingerprint( $account, 'account:' . $channel ) );
		$p = $this->db->prefix . 'bsc_chat_';
		$rows = $this->db->get_results( $this->db->prepare(
			"SELECT i.id AS identity_id,i.profile_cipher,i.subject_key,t.id AS thread_id,t.team_id,t.state FROM {$p}identities i JOIN {$p}threads t ON t.identity_id=i.id WHERE i.customer_id=%d AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6) AND i.channel=%s AND i.account_key=UNHEX(%s) AND t.team_id=%d LIMIT 2",
			$user, $channel, $key, $this->team
		), ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'commercial_identity_read_failed' );
		}
		if ( 1 !== count( $rows ) ) {
			return $closed;
		}
		$row = $rows[0];
		try {
			$profile = json_decode( $this->crypto->decrypt( (string) $row['profile_cipher'], 'identity:' . $row['identity_id'] ), true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $profile ) || ( $profile[0] ?? null ) !== $account || ! is_string( $profile[1] ?? null ) || '' === $profile[1]
				|| ! is_string( $row['subject_key'] ?? null )
				|| ! hash_equals( $row['subject_key'], $this->crypto->fingerprint( $profile[1], 'subject:' . $channel . ':' . $key ) ) ) {
				return $closed;
			}
		} catch ( Throwable ) {
			return $closed;
		}
		$scope = array( 'thread_id' => $row['thread_id'], 'identity_id' => $row['identity_id'], 'team' => (int) $row['team_id'], 'channel' => $channel, 'account' => $account );
		$consent = $this->consents->transaction( fn() => $this->consents->latest( $scope, 'marketing' ) );
		if ( null !== $consent && ( $consent->identity_id !== $scope['identity_id'] || $consent->channel !== $channel || 'marketing' !== $consent->purpose ) ) {
			return $closed;
		}
		$proof = false;
		if ( null !== $consent && 'granted' === $consent->state ) {
			$cipher = $this->db->get_var( $this->db->prepare(
				"SELECT evidence_cipher FROM {$p}consents WHERE identity_id=%s AND purpose='marketing' AND version=%d AND decision='granted' LIMIT 1",
				$scope['identity_id'], $consent->version
			) );
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'commercial_consent_read_failed' );
			}
			try {
				$proof = is_string( $cipher ) && '' !== trim( $this->crypto->decrypt( $cipher, 'consent:' . $scope['identity_id'] . ':marketing:' . $consent->version ) );
			} catch ( Throwable ) {
				$proof = false;
			}
		}
		$commerce = ( $this->commerce )( $subject );
		if ( ! is_bool( $commerce['purchased'] ?? null ) || ! is_bool( $commerce['issue_open'] ?? null ) ) {
			throw new RuntimeException( 'commercial_facts_incomplete' );
		}
		return array(
			'authorized' => true === $proof && null !== $consent && $consent->allows( $channel, 'marketing' ) && in_array( $row['state'], array( 'bot', 'resolved' ), true ),
			'withdrawn' => null !== $consent && 'withdrawn' === $consent->state,
			'purchased' => $commerce['purchased'],
			'issue_open' => $commerce['issue_open'],
		) + self::recovery( $purpose, $person, $subject );
	}

	/**
	 * Evidencia del registro de recuperaciones del tema (SEG01): el pedido ya recuperado por otro canal o una recuperación
	 * abierta que impide la recompra. Sin el tema, o con la coordinación apagada, no añade nada.
	 *
	 * @param string              $purpose Motivo.
	 * @param string              $person Persona.
	 * @param array<string,mixed> $subject Sujeto.
	 * @return array<string,bool>
	 * @throws RuntimeException Si el registro responde algo inválido.
	 */
	private static function recovery( string $purpose, string $person, array $subject ): array {
		if ( ! function_exists( 'bsc_recovery_contact_facts' ) ) {
			return array();
		}
		$aliases = is_array( $subject['aliases'] ?? null ) ? $subject['aliases'] : array();
		$order   = is_int( $subject['origin_order_id'] ?? null ) ? $subject['origin_order_id'] : 0;
		$facts   = bsc_recovery_contact_facts( $purpose, array_merge( array( $person ), $aliases ), $order );
		if ( ! is_array( $facts ) ) {
			throw new RuntimeException( 'recovery_facts_invalid' );
		}
		$out = array();
		foreach ( array( 'object_sent', 'object_busy', 'recovery_open' ) as $key ) {
			if ( array_key_exists( $key, $facts ) ) {
				if ( ! is_bool( $facts[ $key ] ) ) {
					throw new RuntimeException( 'recovery_facts_invalid' );
				}
				$out[ $key ] = $facts[ $key ];
			}
		}
		return $out;
	}
}

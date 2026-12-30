<?php
/**
 * Revalida destinatario y baja de una salida comercial real.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ConsentStore;
use Throwable;
use wpdb;

/** Se invoca dentro de la reserva de MessageDeliveryStore antes del transporte. */
final class CommercialDeliveryGuard {
	public function __construct(
		private readonly wpdb $db,
		private readonly FollowupRecipient $recipients,
		private readonly ConsentStore $consents,
		private readonly int $account,
		private readonly Encryption $crypto
	) {}

	/** Autoriza únicamente una salida comercial con permiso vigente del destinatario exacto. */
	public function allows( MessageDeliveryContext $context ): bool {
		try {
			$i = $context->identity;
			$t = $context->thread;
			if ( $this->account < 1 || 'marketing' !== $context->purpose || null === $i->id
				|| $t->identity_id !== $i->id || null === $i->customer_id || null === $i->verified_at
				|| 1 !== preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $this->db->prefix ) ) {
				return false;
			}
			$scope = array( 'account' => $this->account, 'team' => $t->team_id, 'channel' => $i->channel );
			if ( ! $this->recipients->matches( $scope, $t->id, $i ) ) {
				return false;
			}
			$consent_scope = array( 'thread_id' => $t->id, 'identity_id' => $i->id, 'account' => $i->account, 'channel' => $i->channel, 'team' => $t->team_id );
			$consent = $this->consents->transaction( fn() => $this->consents->latest( $consent_scope, 'marketing' ) );
			if ( null === $consent || $consent->identity_id !== $i->id || ! $consent->allows( $i->channel, 'marketing' ) ) {
				return false;
			}
			$table = $this->db->prefix . 'bsc_chat_consents';
			$proof = $this->db->get_var( $this->db->prepare(
				"SELECT evidence_cipher FROM {$table} WHERE identity_id=%s AND purpose='marketing' AND version=%d AND decision='granted' LIMIT 1",
				$i->id, $consent->version
			) );
			return '' === $this->db->last_error && is_string( $proof )
				&& '' !== trim( $this->crypto->decrypt( $proof, 'consent:' . $i->id . ':marketing:' . $consent->version ) );
		} catch ( Throwable ) {
			return false;
		}
	}
}

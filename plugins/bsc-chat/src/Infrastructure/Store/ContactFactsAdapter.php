<?php
/** Compone hechos locales de contacto para la agenda. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use Closure;
use Throwable;

final readonly class ContactFactsAdapter {
	/**
	 * Los lectores resuelven el origen y las condiciones del canal desde fuentes
	 * del servidor. Cada lectura incluye checked_at y su ámbito completo.
	 */
	public function __construct(
		private ContactFacts $contacts,
		private Closure $subject,
		private Closure $channel,
		private Clock $clock,
		private int $ttl = 60
	) {
		if ( $ttl < 1 ) { throw new \InvalidArgumentException( 'invalid_facts_ttl' ); }
	}

	/** Una lectura incompleta, ajena o vencida impide el contacto. */
	public function for_job( array $scope, array $job ): array {
		$now = $this->clock->now()->getTimestamp();
		$closed = array( 'evidence_complete' => false, 'expires_at' => $now );
		if ( ! is_int( $scope['account'] ?? null ) || $scope['account'] < 1
			|| ! is_int( $scope['team'] ?? null ) || $scope['team'] < 1
			|| ! in_array( $scope['channel'] ?? null, array( 'whatsapp', 'instagram' ), true )
			|| ! is_string( $job['thread_id'] ?? null ) || ! is_string( $job['purpose'] ?? null ) ) { return $closed; }
		try {
			$origin = ( $this->subject )( $scope, $job );
			$gate = ( $this->channel )( $scope, $job );
			foreach ( array( $origin, $gate ) as $snapshot ) {
				if ( ! is_array( $snapshot ) || ( $snapshot['scope'] ?? null ) !== $scope
					|| ( $snapshot['thread_id'] ?? null ) !== $job['thread_id']
					|| ( $snapshot['purpose'] ?? null ) !== $job['purpose']
					|| ! is_int( $snapshot['checked_at'] ?? null ) || $snapshot['checked_at'] < 1
					|| $snapshot['checked_at'] > $now || $now - $snapshot['checked_at'] >= $this->ttl ) { return $closed; }
			}
			$person = $origin['person'] ?? null;
			$subject = $origin['subject'] ?? null;
			$purpose = $origin['contact_purpose'] ?? null;
			$allowed = match ( $job['purpose'] ) {
				'cart' => array( 'cart' ),
				'replenish' => array( 'repurchase', 'inactive' ),
				'seat_notice' => array( 'seat_notice' ),
				default => array(),
			};
			if ( ! is_string( $person ) || '' === $person || ! is_array( $subject ) || ! in_array( $purpose, $allowed, true )
				|| ! is_int( $subject['origin_at'] ?? null ) || $subject['origin_at'] < 1 || $subject['origin_at'] > $now ) { return $closed; }
			$contact = $this->contacts->facts( $purpose, $person, $scope['channel'], $subject );
			foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $key ) {
				if ( ! is_bool( $contact[ $key ] ?? null ) ) { return $closed; }
			}
			$facts = array_intersect_key( $gate, array_flip( array(
				'evidence_complete', 'exclusions_checked', 'human_clear', 'stock_available',
				'contact_available', 'channel_allowed', 'template_allowed', 'within_hours',
				'person_linked', 'promotion_count_7d', 'explicit_request',
			) ) );
			return $facts + array(
				'authorized' => $contact['authorized'], 'consent_current' => $contact['authorized'],
				'withdrawn' => $contact['withdrawn'], 'purchased' => $contact['purchased'],
				'open_issue' => $contact['issue_open'], 'expires_at' => min( $origin['checked_at'], $gate['checked_at'] ) + $this->ttl,
			);
		} catch ( Throwable ) {
			return $closed;
		}
	}
}

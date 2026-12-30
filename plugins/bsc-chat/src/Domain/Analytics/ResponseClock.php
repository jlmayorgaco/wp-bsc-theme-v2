<?php
/**
 * Attention timing from an ordered episode.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Analytics;

/** Distingue la espera del cliente, la del equipo y los traspasos pendientes. */
final class ResponseClock {
	/**
	 * Calcula los tiempos del episodio sin contar acuses.
	 *
	 * @param array<int,array<string,mixed>> $events Ordered, eligible episode facts.
	 * @return array<string,mixed>
	 */
	public function measure( array $events ): array {
		$start          = EpisodePolicy::micros( $events[0]['occurred_at'] );
		$first          = null;
		$bot            = null;
		$resolved       = null;
		$customer_ready = null;
		$last_party     = null;
		$turns          = 0;
		$customer       = array();
		$handoffs       = array();
		$pending        = array();
		$answered       = array();
		foreach ( $events as $event ) {
			$at   = EpisodePolicy::micros( $event['occurred_at'] );
			$kind = $event['kind'];
			if ( 'message.in' === $kind || 'reply.useful' === $kind ) {
				$party = 'message.in' === $kind ? 'customer' : $event['actor'];
				if ( $party !== $last_party ) {
					++$turns;
					$last_party = $party;
					if ( 'customer' === $party && null !== $customer_ready ) {
						$customer[]     = max( 0, $at - $customer_ready ) / 1000000.0;
						$customer_ready = null;
					}
				}
				if ( 'reply.useful' === $kind ) {
					$first ??= max( 0, $at - $start ) / 1000000.0;
					if ( 'bot' === $party ) {
						$bot ??= max( 0, $at - $start ) / 1000000.0;
					}
					$customer_ready = $at;
				}
			} elseif ( 'handoff.requested' === $kind ) {
				$pending[ $event['ref'] ] ??= $at;
			} elseif ( 'handoff.answered' === $kind && isset( $pending[ $event['ref'] ] ) && ! isset( $answered[ $event['ref'] ] ) ) {
				$handoffs[]                = max( 0, $at - $pending[ $event['ref'] ] ) / 1000000.0;
				$answered[ $event['ref'] ] = true;
			} elseif ( 'thread.resolved' === $kind ) {
				$resolved = max( 0, $at - $start ) / 1000000.0;
			}
		}
		return array(
			'turns'                => $turns,
			'first_useful_seconds' => $first,
			'bot_seconds'          => $bot,
			'handoff_seconds'      => $handoffs,
			'pending_handoffs'     => count( array_diff_key( $pending, $answered ) ),
			'customer_seconds'     => $customer,
			'resolution_seconds'   => $resolved,
		);
	}
}

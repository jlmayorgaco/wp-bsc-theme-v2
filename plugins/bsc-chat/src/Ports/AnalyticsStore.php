<?php
/**
 * Storage contract for pseudonymous analytics.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

interface AnalyticsStore {
	/**
	 * Store a validated fact or replace a daily advertising snapshot.
	 *
	 * @param string              $table Logical table name.
	 * @param array<string,mixed> $fact Closed set of fields.
	 * @throws \InvalidArgumentException For invalid input.
	 * @throws \RuntimeException For storage failures or conflicting facts.
	 */
	public function put( string $table, array $fact ): void;

	/**
	 * Read records in a half-open UTC period, with optional episode and variation filters.
	 *
	 * @param string      $table Logical table name.
	 * @param string      $from Inclusive start.
	 * @param string      $until Exclusive end.
	 * @param string|null $episode_id Optional episode identifier.
	 * @param int|null    $variation_id Optional product variation.
	 * @param string|null $model_version Required for credit reads.
	 * @return array<int,array<string,mixed>>
	 * @throws \InvalidArgumentException For invalid filters.
	 * @throws \RuntimeException For storage failures.
	 */
	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array;

	/**
	 * Delete expired analytical links and facts, preserving the commercial ledger.
	 *
	 * @param string $now UTC cutoff.
	 * @throws \InvalidArgumentException For an invalid cutoff.
	 * @throws \RuntimeException For storage failures.
	 */
	public function purge( string $now ): void;
}

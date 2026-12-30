<?php
/**
 * UTC clock contract.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use DateTimeImmutable;

/** Supplies a UTC instant independently of the WordPress site timezone. */
interface Clock {
	/** Read the current time. */
	public function now(): DateTimeImmutable;
}

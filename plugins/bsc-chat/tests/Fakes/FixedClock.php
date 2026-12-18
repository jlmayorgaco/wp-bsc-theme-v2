<?php
/**
 * Controllable clock for isolated tests.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Tests\Fakes;

use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use DateTimeZone;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

final class FixedClock implements Clock {
	private DateTimeImmutable $instant;

	public function __construct( DateTimeImmutable $instant ) {
		$this->set( $instant );
	}

	public function now(): DateTimeImmutable {
		return $this->instant;
	}

	public function set( DateTimeImmutable $instant ): void {
		$this->instant = $instant->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}

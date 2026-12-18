<?php
/**
 * Bootstrap for standalone CLI suites. No WordPress bootstrap is loaded.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Tests;

use RuntimeException;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

require_once __DIR__ . '/../src/Ports/Clock.php';
require_once __DIR__ . '/Fakes/FixedClock.php';

/**
 * A transport double that never performs I/O or retains request data.
 */
final class RejectingTransport {
	public function request( string $url, array $options = array() ): never {
		throw new RuntimeException( 'Network access is disabled in isolated tests.' );
	}
}

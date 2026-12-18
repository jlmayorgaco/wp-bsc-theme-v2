<?php
/**
 * Run one standalone suite in a fresh PHP process.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

$id = $argv[1] ?? '';
if ( count( $argv ) !== 2 || ! preg_match( '/^[A-Z]+[0-9]{2}$/D', $id ) ) {
	fwrite( STDERR, "Usage: php run.php ID\n" );
	exit( 1 );
}

$matches = array();
foreach ( array( 'unit', 'integration' ) as $directory ) {
	$file = __DIR__ . '/' . $directory . '/' . $id . '.php';
	if ( is_file( $file ) && ! is_link( $file ) && realpath( $file ) === __DIR__ . DIRECTORY_SEPARATOR . $directory . DIRECTORY_SEPARATOR . $id . '.php' ) {
		$matches[] = $file;
	}
}

if ( count( $matches ) !== 1 ) {
	fwrite( STDERR, "Suite not found or ambiguous.\n" );
	exit( 1 );
}

// Suites own their bootstrap so they also run directly.
$process = proc_open(
	array( PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', $matches[0] ),
	array( 0 => STDIN, 1 => STDOUT, 2 => STDERR ),
	$pipes,
	__DIR__
);
if ( ! is_resource( $process ) ) {
	fwrite( STDERR, "Unable to start suite.\n" );
	exit( 1 );
}
exit( 0 === proc_close( $process ) ? 0 : 1 );

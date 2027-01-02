<?php
/** One lab process: either `wp ... bsc-dw <op> [--flags]` or a paged history load. */
declare(strict_types=1);

use BSC\Warehouse\{Command, Costs, Database, Loader};

require __DIR__ . '/lab.php';
$mode = $argv[1] ?? '';
if ( 'wp' === $mode ) {
	$words = array_slice( $argv, (int) array_search( 'bsc-dw', $argv, true ) + 1 );
	$args = $flags = [];
	foreach ( $words as $word ) {
		if ( str_starts_with( $word, '--' ) ) {
			[ $name, $value ] = array_pad( explode( '=', substr( $word, 2 ), 2 ), 2, true );
			$flags[ $name ] = $value;
		} else {
			$args[] = $word;
		}
	}
	Command::run( $args, $flags );
	exit( 0 );
}
if ( 'history' === $mode ) {
	require __DIR__ . '/history-data.php';
	$db = Database::connect( 'WRITER' );
	[ $page, $get ] = dw_history_source( (bool) getenv( 'DW_LAB_PAUSE' ) );
	$result = ( new Loader( $db, new Costs( $db, [] ) ) )->load( DW_HISTORY_FROM, DW_HISTORY_UNTIL, $page, $get, true, DW_HISTORY_PAGE );
	echo json_encode( $result ), "\n";
	exit( 0 );
}
exit( 2 );

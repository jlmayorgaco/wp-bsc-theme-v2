<?php
/**
 * Harness for the labs that run `bsc-dw` in real PHP processes against disposable MySQL.
 * Synthetic orders and in-file options stand in for WordPress; Command, Loader and MySQL are the real ones.
 */
declare(strict_types=1);

use BSC\Warehouse\{Database, Inputs, Schema};

if ( 'cli' !== PHP_SAPI || '127.0.0.1' !== getenv( 'BSC_DW_HOST' ) || !preg_match( '/^bsc_dw_(test|lab_[a-z_]+)$/D', (string) getenv( 'BSC_DW_DB' ) )
	|| !is_dir( (string) getenv( 'BSC_DW_LAB_TEMP' ) ) ) {
	throw new RuntimeException( 'Solo laboratorio' );
}
// The fixtures assert their own contract on include; that output belongs to the load suite.
ob_start();
require_once __DIR__ . '/orders.php';
ob_end_clean();

const DAY_IN_SECONDS = 86400;

// Operator switches of the disposable lab; child processes inherit them.
putenv( 'BSC_DW_ENABLED=1' );
putenv( 'BSC_DW_OPERATOR=1' );

function dw_lab_file( string $name ): string {
	return getenv( 'BSC_DW_LAB_TEMP' ) . DIRECTORY_SEPARATOR . $name;
}

function dw_lab_json( string $name, array $default = [] ): array {
	$file = dw_lab_file( $name );
	return is_file( $file ) ? json_decode( file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR ) : $default;
}

function dw_lab_save( string $name, array $value ): void {
	file_put_contents( dw_lab_file( $name ), json_encode( $value, JSON_THROW_ON_ERROR ) );
}

// --- WordPress stand-ins. Options persist per scope, like the erasure register outside the warehouse.
function current_user_can( $cap ) { return in_array( $cap, [ 'manage_options', 'manage_woocommerce', 'edit_others_shop_orders' ], true ); }
function get_option( $key, $default = false ) { return dw_lab_json( 'options-' . getenv( 'BSC_DW_LAB_SCOPE' ) . '.json' )[ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
	$file = 'options-' . getenv( 'BSC_DW_LAB_SCOPE' ) . '.json';
	dw_lab_save( $file, [ $key => $value ] + dw_lab_json( $file ) );
	return true;
}
function wp_timezone_string() { return 'America/Bogota'; }
function get_woocommerce_currency() { return 'COP'; }
function bsc_business_load() {}

/** Orders of the scope: id, modification stamp in UTC and payment time. */
function wc_get_order( $id ) {
	foreach ( dw_lab_json( 'orders-' . getenv( 'BSC_DW_LAB_SCOPE' ) . '.json' ) as $spec ) {
		if ( $spec['id'] === (int) $id ) {
			$order = new WC_Order( $spec['id'] );
			$order->date = $spec['paid'];
			return $order;
		}
	}
	return null;
}

final class BSC_Business_Store {
	private static int $pages = 0;
	public static function changes( string $stamp, int $id, string $until, int $limit ): array {
		if ( 2 === ++self::$pages && getenv( 'DW_LAB_PAUSE' ) ) {
			dw_lab_pause();
		}
		$rows = [];
		foreach ( dw_lab_json( 'orders-' . getenv( 'BSC_DW_LAB_SCOPE' ) . '.json' ) as $spec ) {
			if ( $spec['stamp'] < $until && ( $spec['stamp'] > $stamp || ( $spec['stamp'] === $stamp && $spec['id'] > $id ) ) ) {
				$rows[] = [ 'source_id' => $spec['id'], 'order_id' => $spec['id'], 'stamp' => $spec['stamp'] ];
			}
		}
		usort( $rows, static fn( $a, $b ) => [ $a['stamp'], $a['source_id'] ] <=> [ $b['stamp'], $b['source_id'] ] );
		return array_slice( $rows, 0, $limit );
	}
}

/** WP_CLI outcomes become the process exit code, as the cron monitor sees them. */
final class WP_CLI {
	public static function line( string $text ): void { echo $text, "\n"; }
	public static function error( string $text ): void {
		echo 'Error: ', $text, "\n";
		exit( 1 );
	}
	public static function halt( int $code ): void { exit( $code ); }
}

// --- Databases.
function dw_lab_db( string $name, bool $migrate = false ): Database {
	putenv( "BSC_DW_DB=bsc_dw_lab_$name" );
	putenv( "BSC_DW_LAB_SCOPE=$name" );
	if ( $migrate ) {
		Schema::migrate( Database::connect( 'MIGRATOR' ) );
	}
	return Database::connect( 'WRITER' );
}

function dw_lab_input( Database $db, string $kind, array $rows ): void {
	$fp = fopen( 'php://memory', 'r+' );
	fwrite( $fp, Inputs::HEADERS[ $kind ] . "\n" . implode( "\n", $rows ) . "\n" );
	rewind( $fp );
	Inputs::import( $db, $kind, $fp, true );
	fclose( $fp );
}

// --- Processes.
function dw_lab_php(): array {
	$command = [ PHP_BINARY ];
	if ( 'Windows' === PHP_OS_FAMILY ) {
		$command = array_merge( $command, [ '-n', '-d', 'extension_dir=' . ini_get( 'extension_dir' ),
			'-d', 'extension=pdo_mysql', '-d', 'extension=mbstring', '-d', 'allow_url_fopen=0' ] );
	}
	return $command;
}

function dw_lab_start( array $command, string $stdin = '', array $env = [] ): array {
	static $n = 0;
	$out = dw_lab_file( 'out-' . getmypid() . '-' . ( ++$n ) . '.log' );
	// Windows names are case-insensitive: drop the inherited "Path" before adding an override "PATH".
	$inherited = array_filter( getenv(), static fn( $name ) => !array_key_exists( strtoupper( $name ), $env ), ARRAY_FILTER_USE_KEY );
	$process = proc_open( $command, [ [ 'pipe', 'r' ], [ 'file', $out, 'w' ], [ 'file', $out . '.err', 'w' ] ], $pipes,
		null, $env ? $env + $inherited : null, [ 'bypass_shell' => true ] );
	if ( !is_resource( $process ) ) {
		throw new RuntimeException( 'No se pudo iniciar el proceso' );
	}
	fwrite( $pipes[0], $stdin );
	fclose( $pipes[0] );
	return [ $process, $out ];
}

/** @return array{0:int,1:string} exit code and output. */
function dw_lab_finish( array $running, int $seconds = 60 ): array {
	[ $process, $out ] = $running;
	$until = microtime( true ) + $seconds;
	do {
		$status = proc_get_status( $process );
		if ( !$status['running'] ) {
			proc_close( $process );
			return [ $status['exitcode'], file_get_contents( $out ) . file_get_contents( $out . '.err' ) ];
		}
		usleep( 20000 );
	} while ( microtime( true ) < $until );
	proc_terminate( $process, 9 );
	throw new RuntimeException( 'El proceso no terminó' );
}

/** `wp bsc-dw ...` in its own process, through Command::run. */
function dw_lab_command( array $args ): array {
	return array_merge( dw_lab_php(), [ __DIR__ . '/worker.php', 'wp', 'bsc-dw' ], $args );
}

function dw_lab_cli( array $args, string $stdin = '' ): array {
	[ $code, $text ] = dw_lab_finish( dw_lab_start( dw_lab_command( $args ), $stdin ) );
	$json = null;
	foreach ( explode( "\n", $text ) as $line ) {
		$decoded = json_decode( trim( $line ), true );
		if ( is_array( $decoded ) ) {
			$json = $decoded;
		}
	}
	return [ 'exit' => $code, 'json' => $json, 'text' => $text ];
}

function dw_lab_until( callable $ready, int $seconds = 20 ): void {
	$until = microtime( true ) + $seconds;
	while ( !$ready() ) {
		if ( microtime( true ) > $until ) {
			throw new RuntimeException( 'Espera vencida en el laboratorio' );
		}
		usleep( 20000 );
	}
}

/** Called inside a worker: announce the point reached and wait for the parent. */
function dw_lab_pause(): void {
	file_put_contents( dw_lab_file( 'paused' ), (string) getmypid() );
	dw_lab_until( static fn() => is_file( dw_lab_file( 'go' ) ) );
}

/**
 * Start a worker, let it run until its statement containing $waiting queues behind a row lock held here, and hand over.
 * $whileBlocked receives the running worker; the lock is released afterwards.
 */
function dw_lab_hold( Database $db, array $command, string $lockSql, string $waiting, bool $pause, callable $whileBlocked ): void {
	@unlink( dw_lab_file( 'paused' ) );
	@unlink( dw_lab_file( 'go' ) );
	if ( !$pause ) {
		$db->pdo->beginTransaction();
		$db->query( $lockSql )->fetchAll();
	}
	$running = dw_lab_start( $command, '', $pause ? [ 'DW_LAB_PAUSE' => '1' ] : [] );
	try {
		if ( $pause ) {
			dw_lab_until( static fn() => is_file( dw_lab_file( 'paused' ) ) );
			$db->pdo->beginTransaction();
			$db->query( $lockSql )->fetchAll();
			file_put_contents( dw_lab_file( 'go' ), '1' );
		}
		// Own threads are visible without the PROCESS privilege.
		dw_lab_until( static fn() => (bool) $db->query( 'SELECT 1 FROM information_schema.processlist
			WHERE ID<>CONNECTION_ID() AND INFO LIKE ?', [ "%$waiting%" ] )->fetchColumn(), 4 );
		$whileBlocked( $running );
	} finally {
		if ( $db->pdo->inTransaction() ) {
			$db->pdo->rollBack();
		}
	}
}

/** Kill the process (no shutdown handlers, no catch) and wait until MySQL drops its session. */
function dw_lab_kill( Database $db, array $running ): void {
	proc_terminate( $running[0], 9 );
	dw_lab_until( static fn() => !proc_get_status( $running[0] )['running'] );
	proc_close( $running[0] );
	if ( $db->pdo->inTransaction() ) {
		$db->pdo->rollBack();
	}
	dw_lab_until( static fn() => !$db->busy() );
}

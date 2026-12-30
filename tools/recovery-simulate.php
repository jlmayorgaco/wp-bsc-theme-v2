<?php
/** Run an offline recovery policy check against an anonymized JSON fixture. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/inc/recovery-simulation.php';

function bsc_recovery_cli_usage(): void {
	fwrite( STDERR, "Usage:\n  php tools/recovery-simulate.php --example\n  php tools/recovery-simulate.php --input FILE [--now UNIX_TIME]\n  php tools/recovery-simulate.php --initial FILE --latest FILE [--now UNIX_TIME]\n" );
}

/** Load a JSON object containing list-valued carts and orders; reject unsafe shapes. */
function bsc_recovery_cli_load( string $path ): ?array {
	if ( ! is_file( $path ) || ! is_readable( $path ) ) {
		fwrite( STDERR, "Input file is missing or unreadable.\n" );
		return null;
	}
	$contents = file_get_contents( $path );
	$data = is_string( $contents ) ? json_decode( $contents, true ) : null;
	if ( ! is_array( $data ) || ! isset( $data['carts'], $data['orders'] ) || ! is_array( $data['carts'] ) || ! is_array( $data['orders'] ) || ! array_is_list( $data['carts'] ) || ! array_is_list( $data['orders'] ) ) {
		fwrite( STDERR, "Input must be a JSON object with list-valued carts and orders.\n" );
		return null;
	}
	return $data;
}

/** Strip candidate-level details so CLI output cannot expose contacts or identifiers. */
function bsc_recovery_cli_report( array $data, int $now ): array {
	$report = bsc_recovery_simulate( $data['carts'], $data['orders'], $now );
	unset( $report['decisions'] );
	return $report;
}

$args = $argv;
array_shift( $args );
$options = array();
for ( $index = 0, $count = count( $args ); $index < $count; ++$index ) {
	$key = $args[ $index ];
	if ( '--example' === $key ) {
		$options['example'] = true;
		continue;
	}
	if ( ! in_array( $key, array( '--input', '--initial', '--latest', '--now' ), true ) || ! isset( $args[ $index + 1 ] ) ) {
		bsc_recovery_cli_usage();
		exit( 2 );
	}
	$options[ substr( $key, 2 ) ] = $args[ ++$index ];
}

if ( isset( $options['example'] ) && ! array_intersect( array_keys( $options ), array( 'initial', 'latest', 'input' ) ) ) {
	$initial = array(
		'carts' => array(
			array( 'id' => 'synthetic-cart-a', 'customer_id' => 101, 'consent' => true, 'email_valid' => true, 'valid' => true, 'idle_hours' => 12 ),
			// La misma persona por WhatsApp y quien ya tiene un pedido pendiente: ninguno suma otro contacto.
			array( 'id' => 'synthetic-cart-a-wa', 'customer_id' => 101, 'channel' => 'whatsapp', 'phone' => '3000000101', 'consent' => array( 'whatsapp' => true ), 'phone_valid' => true, 'valid' => true, 'idle_hours' => 12 ),
			array( 'id' => 'synthetic-cart-b-wa', 'customer_id' => 202, 'channel' => 'whatsapp', 'phone' => '3000000202', 'consent' => array( 'whatsapp' => true ), 'phone_valid' => true, 'valid' => true, 'idle_hours' => 12 ),
		),
		'orders' => array( array( 'id' => 'synthetic-order-a', 'customer_id' => 202, 'status' => 'pending', 'needs_payment' => true, 'consent' => true, 'email_valid' => true, 'valid' => true, 'fingerprint' => 'synthetic-items-a' ) ),
	);
	$latest = array(
		'carts' => array( array( 'id' => 'synthetic-cart-a', 'customer_id' => 101, 'consent' => true, 'unsubscribed' => true, 'email_valid' => true, 'valid' => true, 'idle_hours' => 12 ) ),
		'orders' => array( array( 'id' => 'synthetic-order-a', 'customer_id' => 202, 'status' => 'processing', 'payment_approved' => true, 'needs_payment' => true, 'consent' => true, 'email_valid' => true, 'valid' => true, 'fingerprint' => 'synthetic-items-a' ) ),
	);
} elseif ( isset( $options['input'] ) && ! isset( $options['initial'] ) && ! isset( $options['latest'] ) && ! isset( $options['example'] ) ) {
	$initial = bsc_recovery_cli_load( (string) $options['input'] );
	$latest = null;
} elseif ( isset( $options['initial'], $options['latest'] ) && ! isset( $options['input'] ) && ! isset( $options['example'] ) ) {
	$initial = bsc_recovery_cli_load( (string) $options['initial'] );
	$latest = bsc_recovery_cli_load( (string) $options['latest'] );
} else {
	bsc_recovery_cli_usage();
	exit( 2 );
}

if ( ! is_array( $initial ) || ( isset( $options['latest'] ) && ! is_array( $latest ) ) ) {
	exit( 2 );
}
if ( isset( $options['now'] ) && ( ! preg_match( '/^[1-9][0-9]*$/D', $options['now'] ) || (string) (int) $options['now'] !== $options['now'] ) ) {
	fwrite( STDERR, "--now must be a positive Unix timestamp.\n" );
	exit( 2 );
}
$now = isset( $options['now'] ) ? (int) $options['now'] : time();
$output = array(
	'mode' => 'simulation',
	'contacts_sent' => 0,
	'initial' => bsc_recovery_cli_report( $initial, $now ),
);
if ( is_array( $latest ) ) {
	$latest_report = bsc_recovery_cli_report( $latest, $now );
	$initial_eligible = array();
	$latest_decisions = array();
	foreach ( bsc_recovery_simulate( $initial['carts'], $initial['orders'], $now )['decisions'] as $decision ) {
		if ( 'eligible' === $decision['decision'] ) {
			$initial_eligible[ $decision['type'] . ':' . $decision['id'] ] = true;
		}
	}
	foreach ( bsc_recovery_simulate( $latest['carts'], $latest['orders'], $now )['decisions'] as $decision ) {
		$latest_decisions[ $decision['type'] . ':' . $decision['id'] ] = $decision['decision'];
	}
	$recheck_excluded = array();
	foreach ( $initial_eligible as $key => $_ ) {
		$reason = $latest_decisions[ $key ] ?? 'missing_from_latest';
		if ( 'eligible' !== $reason ) {
			$recheck_excluded[ $reason ] = ( $recheck_excluded[ $reason ] ?? 0 ) + 1;
		}
	}
	$output['latest'] = $latest_report;
	$output['recheck_excluded'] = $recheck_excluded;
}
echo json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;

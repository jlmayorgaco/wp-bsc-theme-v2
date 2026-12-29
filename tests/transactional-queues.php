<?php
/** php -n tests/transactional-queues.php. No WordPress bootstrap, cron changes or outbound calls. */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function admin_url( $uri ): string { return $uri; }
function wp_timezone(): DateTimeZone { return new DateTimeZone( 'America/Bogota' ); }
function _get_cron_array(): array { return $GLOBALS['cron']; }
function wp_mail( ...$args ): bool { throw new RuntimeException( 'No dispatch in queue tests' ); }
function wc_get_order( $id ) { return $GLOBALS['fixture']; }
function sanitize_key( $key ): string { return $key; }
function current_time( $type ): string { return '2026-01-01 00:00:00'; }
function is_wp_error( $result ): bool { return false; }
class BSC_DB_Lock {
	public static function run( $key, $callback ): bool { return false; } // Simulate worker lock contention.
}
class WC_Order {
	public array $meta = array();
	public array $notes = array();
	public function update_meta_data( $key, $value ): void { $this->meta[ $key ] = $value; }
	public function save_meta_data(): void {}
	public function add_order_note( $note ): void { $this->notes[] = $note; }
}
function as_has_scheduled_action( ...$args ): bool {
	if ( 'throw' === $GLOBALS['scheduler'] ) {
		throw new RuntimeException( 'Storage unavailable' );
	}
	return 'existing' === $GLOBALS['scheduler'];
}
function as_enqueue_async_action( $hook, $args, $group, $unique ): int {
	$GLOBALS['queued'][] = array( 'async', $hook, $args, $group, $unique );
	return 'accept' === $GLOBALS['scheduler'] ? 1 : 0;
}
function as_schedule_single_action( $time, $hook, $args, $group, $unique ): int {
	$GLOBALS['queued'][] = array( 'retry', $hook, $args, $group, $unique, $time );
	return 'accept' === $GLOBALS['scheduler'] ? 1 : 0;
}
function wp_next_scheduled( ...$args ) {
	if ( 'throw' === $GLOBALS['fallback'] ) {
		throw new RuntimeException( 'Cron unavailable' );
	}
	return 'existing' === $GLOBALS['fallback'] ? time() : false;
}
function wp_schedule_single_event( $time, $hook, $args ) {
	$GLOBALS['queued'][] = array( 'cron', $hook, $args, $time );
	return 'accept' === $GLOBALS['fallback'] ? true : new stdClass();
}
class ActionScheduler {
	public static bool $online = true;
	public static array $actions = array();
	public static function is_initialized(): bool { return self::$online; }
	public static function store(): self { return new self(); }
	public function query_actions( array $query, string $type ) {
		if ( 'count' !== $type || isset( $query['args'] ) ) {
			throw new LogicException( 'Monitoring must use aggregate counts only' );
		}
		$key = 'pending' === $query['status'] ? 'date' : 'modified';
		$cutoff = $query[ $key ]->getTimestamp();
		$count = 0;
		foreach ( self::$actions as [ $hook, $status, $timestamp ] ) {
			if ( $query['hook'] === $hook && $query['status'] === $status
				&& ( '>=' === $query[ $key . '_compare' ] ? $timestamp >= $cutoff : $timestamp <= $cutoff ) ) {
				++$count;
			}
		}
		return (string) $count;
	}
}
require dirname( __DIR__ ) . '/emails/bsc-emails.php';
require dirname( __DIR__ ) . '/admin/bsc-monitoring-page.php';

function bsc_queue_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}
$scheduler = 'accept';
$fallback = 'accept';
$queued = array();
$args = array( 77, 'processing', array(), 0 );
bsc_queue_check( bsc_queue_order_email( 77, 'processing' ) && array( 'async', 'bsc_order_email_job', $args, 'bsc-email', true ) === $queued[0], 'First attempt uses the unique asynchronous job' );
bsc_queue_check( ! bsc_queue_order_email( 77, 'failed' ), 'Failed notifications remain a WooCommerce responsibility' );
$args[3] = 1;
$now = time();
bsc_queue_check( bsc_schedule_order_email_job( $args, 60 ) && 'retry' === $queued[1][0] && $args === $queued[1][2] && $queued[1][5] >= $now + 60, 'Retry preserves its payload and backoff' );
$scheduler = 'existing';
bsc_queue_check( bsc_schedule_order_email_job( $args, 60 ) && 2 === count( $queued ), 'An existing retry does not spill into WP-Cron' );
$scheduler = 'throw';
bsc_queue_check( bsc_schedule_order_email_job( $args, 240 ) && 'cron' === $queued[2][0] && $queued[2][3] >= $now + 240, 'A scheduler exception keeps the retry delayed on WP-Cron' );
$scheduler = 'accept';
$fallback = 'existing';
bsc_queue_check( bsc_schedule_order_email_job( $args ) && 3 === count( $queued ), 'An existing fallback is reused after scheduler recovery' );
$fallback = 'throw';
bsc_queue_check( bsc_schedule_order_email_job( $args ) && 'async' === $queued[3][0], 'A cron lookup exception still allows Action Scheduler' );
$scheduler = 'throw';
bsc_queue_check( ! bsc_schedule_order_email_job( $args ), 'Two unavailable services return failure without aborting the payment hook' );
$scheduler = 'reject';
$fallback = 'reject';
bsc_queue_check( ! bsc_schedule_order_email_job( $args ), 'An error object is not a successful schedule' );
$fixture = new WC_Order();
bsc_queue_check( ! bsc_queue_order_email( 77, 'processing' ) && 'queue_unavailable' === $fixture->meta['_bsc_email_failed_processing']['error'] && 1 === count( $fixture->notes ), 'An unavailable queue is recorded on the affected order' );
$scheduler = 'accept';
$queued = array();
foreach ( array( 60, 120, 240, 480 ) as $attempt => $delay ) {
	$started = time();
	bsc_order_email_job( 77, 'processing', array(), $attempt );
	$retry = $queued[ $attempt ];
	bsc_queue_check( $attempt + 1 === $retry[2][3] && $retry[5] >= $started + $delay && $retry[5] <= time() + $delay, 'Worker schedules retry after ' . $delay . ' seconds' );
}
$exhausted = false;
try {
	bsc_order_email_job( 77, 'processing', array(), 4 );
} catch ( RuntimeException $error ) {
	$exhausted = str_contains( $error->getMessage(), 'exhausted retries' );
}
bsc_queue_check( $exhausted && 5 === $fixture->meta['_bsc_email_failed_processing']['attempts'] && 4 === count( $queued ) && 2 === count( $fixture->notes ), 'The fifth failed attempt stops, marks the order and signals the scheduler' );

$heartbeat = array( 'action_scheduler_run_queue' => array( 'with-context' => array( 'args' => array( 'WP Cron' ) ) ) );
$cron = array( $now + 60 => $heartbeat );
$healthy = bsc_monitoring_queue_checks();
bsc_queue_check( array( 'ok', 'ok', 'ok', 'ok' ) === array_column( $healthy, 'status' ), 'The contextual scheduler event is recognized' );
$cron = array(
	$now - 1200 => array( 'bsc_order_email_job' => array( array(), array() ), 'bsc_meta_send_wompi_purchase' => array( array() ) ),
	$now - 400 => $heartbeat + array( 'bsc_wompi_retry_transaction' => array( array() ) ),
	$now + 60 => array( 'bsc_wompi_retry_transaction' => array( array() ) ),
);
$alerts = bsc_monitoring_queue_checks();
bsc_queue_check( array( 'warning', 'critical', 'critical', 'critical' ) === array_column( $alerts, 'status' ), 'A late runner and overdue WP-Cron fallback jobs are visible' );
bsc_queue_check( str_starts_with( $alerts[2]['value'], '2 vencidas' ) && str_starts_with( $alerts[1]['value'], '1 vencida ·' ), 'All overdue jobs count, future retries do not' );
$cron = array( $now + 60 => $heartbeat );
ActionScheduler::$actions = array(
	array( 'bsc_wompi_retry_transaction', 'in-progress', $now - 330 ),
	array( 'bsc_order_email_job', 'pending', $now - 1000 ),
	array( 'woocommerce_send_queued_transactional_email', 'failed', $now - 7200 ),
	array( 'bsc_meta_send_wompi_purchase', 'failed', $now - 86405 ),
	array( 'bsc_ga4_deliver_order_event', 'pending', $now - 60 ),
	array( 'another_hook', 'failed', $now ),
);
$alerts = bsc_monitoring_queue_checks();
bsc_queue_check( 'critical' === $alerts[1]['status'] && 'critical' === $alerts[2]['status'] && 'ok' === $alerts[3]['status'], 'Stuck payments and emails trigger alerts independently from analytics' );
bsc_queue_check( '1 vencida · 1 fallida en 24 h' === $alerts[2]['value'], 'WooCommerce and BSC email queues are aggregated' );
ActionScheduler::$actions = array();
bsc_queue_check( $healthy === bsc_monitoring_queue_checks(), 'Runner and queue alerts clear after recovery' );
ActionScheduler::$online = false;
$cron = array();
bsc_queue_check( array_fill( 0, 4, 'warning' ) === array_column( bsc_monitoring_queue_checks(), 'status' ), 'Missing queue data never reports healthy' );
$recent = ( new DateTimeImmutable( '@' . ( $now - 60 ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
$stale  = ( new DateTimeImmutable( '@' . ( $now - 90000 ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
$rows = array(
	array( 'status' => 'failed', 'sent_at' => $recent ),
	array( 'status' => 'sent', 'sent_at' => $recent ),
	array( 'status' => 'failed', 'sent_at' => $stale ),
	array( 'status' => 'failed' ),
);
bsc_queue_check( 1 === bsc_monitoring_count_email_failures( $rows ), 'Delivery failures use local time and the last 24 hours only' );

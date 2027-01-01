<?php
/** php -n tests/form-leads-queue.php. Synthetic data, in-memory database, no WordPress and no mail. */
if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$options  = array( 'admin_email' => 'admin@example.invalid' );
$cron     = array();
$mails    = array();
$mail_ok  = true;
$locked_option   = '';
$cache_deletions = array();

function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function apply_filters( $hook, $value ) { return $value; }
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ): bool {
	if ( $name === $GLOBALS['locked_option'] ) {
		return false;
	}
	if ( array_key_exists( $name, $GLOBALS['options'] ) && $GLOBALS['options'][ $name ] === $value ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function wp_cache_delete( ...$args ): void { $GLOBALS['cache_deletions'][] = $args[0]; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_unslash( $value ) { return $value; }
function wp_hash( $value ): string { return hash( 'sha256', $value ); }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( (string) $value ); }
function sanitize_textarea_field( $value ): string { return trim( (string) $value ); }
function sanitize_email( $value ): string { return trim( (string) $value ); }
function is_email( $value ): bool { return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', (string) $value ); }
function current_time( $type ) { return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' ); }
function get_current_user_id(): int { return 0; }
function wp_generate_uuid4(): string { return sprintf( '00000000-0000-4000-8000-%012d', random_int( 1, 999999999 ) ); }
function check_ajax_referer( ...$args ): void {}
function wp_mail( $to, $subject, $body, $headers = array() ): bool {
	$GLOBALS['mails'][] = $subject;
	return $GLOBALS['mail_ok'];
}
class Reply extends RuntimeException {
	public array $data;
	public bool $ok;
	public function __construct( bool $ok, array $data ) {
		parent::__construct( 'reply' );
		$this->ok   = $ok;
		$this->data = $data;
	}
}
function wp_send_json_success( $data = array() ): void { throw new Reply( true, $data ); }
function wp_send_json_error( $data = array(), $code = 200 ): void { throw new Reply( false, $data ); }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['cron'] as $event ) {
		if ( $event[1] === $hook && $event[2] === $args ) {
			return $event[0];
		}
	}
	return false;
}
function wp_schedule_single_event( $time, $hook, $args ): bool {
	$GLOBALS['cron'][] = array( $time, $hook, $args );
	return true;
}
class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

class Fake_WPDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = array();
	public int $next = 1;
	public int $writes_left = PHP_INT_MAX;
	public bool $read_fails = false;
	private array $snapshot = array();

	public function prepare( $query, ...$args ): array { return array( $query, $args ); }
	public function esc_like( $value ): string { return $value; }
	public function get_charset_collate(): string { return ''; }
	public function get_var( $query ) {
		return str_starts_with( $query[0], 'SHOW TABLES' ) ? $query[1][0] : 1;
	}
	public function query( $sql ): bool {
		if ( 'START TRANSACTION' === $sql ) {
			$this->snapshot = $this->rows;
		} elseif ( 'ROLLBACK' === $sql ) {
			$this->rows = $this->snapshot;
		}
		return true;
	}
	public function get_results( $query ): array {
		$this->last_error = $this->read_fails ? 'read failed' : '';
		if ( $this->read_fails ) {
			return array();
		}
		$found = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $row['store'] === $query[1][0] ) {
				$found[] = (object) array( 'id' => $id, 'payload' => $row['payload'] );
			}
		}
		return $found;
	}
	public function insert( $table, array $data ) {
		if ( $this->writes_left-- <= 0 ) {
			return false;
		}
		$this->rows[ $this->next++ ] = $data;
		return 1;
	}
	public function update( $table, array $data, array $where ) {
		$this->rows[ $where['id'] ] = $data + $this->rows[ $where['id'] ];
		return 1;
	}
	public function delete( $table, array $where ) {
		foreach ( $this->rows as $id => $row ) {
			$match = isset( $where['id'] ) ? $id === $where['id'] : $row['store'] === $where['store'];
			if ( $match ) {
				unset( $this->rows[ $id ] );
			}
		}
		return 1;
	}
}
$wpdb = new Fake_WPDB();

$root = dirname( __DIR__ );
require $root . '/includes/class-bsc-db-lock.php';
require $root . '/inc/privacy-data.php';
require $root . '/inc/contact-store.php';
require $root . '/inc/newsletter-store.php';
require $root . '/inc/ajax/contact-actions.php';

function check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FAIL ' . $label );
	}
	echo 'PASS ' . $label . PHP_EOL;
}
function submit( array $post ): Reply {
	$_POST = $post;
	try {
		bsc_contact_form_submit();
	} catch ( Reply $reply ) {
		return $reply;
	}
	throw new RuntimeException( 'No reply' );
}

// Migration: forward, repeated, interrupted and back.
$list = 'bsc_newsletter_subscribers';
$date = gmdate( 'Y-m-d H:i:s' );
$seed = array(
	array( 'email' => 'a@example.invalid', 'date' => $date, 'extra' => 'se conserva ñ' ),
	'b@example.invalid',
	array( 'email' => 'c@example.invalid', 'date' => $date ),
);
$options[ $list ] = $seed;

$wpdb->writes_left = 1;
$result = bsc_leads_migrate( $list );
check( is_wp_error( $result ) && ! bsc_leads_use_table( $list ) && $options[ $list ] === $seed && ! $wpdb->rows, 'An interrupted migration changes nothing' );
$wpdb->writes_left = PHP_INT_MAX;
$result = bsc_leads_migrate( $list );
check( true === $result['changed'] && 3 === $result['rows'] && bsc_leads_rows( $list ) === $seed, 'Migration copies every row untouched' );
$subscribers   = bsc_newsletter_get_subscribers();
$subscribers[] = array( 'email' => 'd@example.invalid', 'date' => $date );
check( bsc_newsletter_save_subscribers( $subscribers ) && 4 === count( bsc_leads_rows( $list ) ), 'A sign-up after migrating is stored in the table' );
$again = bsc_leads_migrate( $list );
check( false === $again['changed'] && 4 === $again['rows'], 'Repeating the migration never overwrites newer rows' );

$subscribers = array_values( array_filter( bsc_newsletter_get_subscribers(), static fn( $row ) => 'a@example.invalid' !== $row['email'] ) );
bsc_newsletter_save_subscribers( $subscribers );
check( 3 === count( bsc_leads_rows( $list ) ) && ! str_contains( json_encode( $options[ $list ] ), 'a@example.invalid' ), 'A deleted person also leaves the frozen copy' );

$back = bsc_leads_rollback( $list );
check( true === $back['changed'] && ! bsc_leads_use_table( $list ) && 3 === count( $options[ $list ] ) && ! $wpdb->rows, 'Rollback restores newer rows and empties the table' );
check( false === bsc_leads_rollback( $list )['changed'] && 3 === count( $options[ $list ] ), 'Repeating the rollback is harmless' );

bsc_leads_migrate( $list );
$many = array();
for ( $i = 0; $i < 1005; $i++ ) {
	$many[] = array( 'email' => "n{$i}@example.invalid", 'date' => $date );
}
check( bsc_newsletter_save_subscribers( $many ) && 1005 === count( bsc_leads_rows( $list ) ), 'The table does not trim at 1000 rows' );
check( is_wp_error( bsc_leads_rollback( $list ) ) && bsc_leads_use_table( $list ), 'Rollback refuses to exceed the option cap without force' );
check( 1005 === bsc_leads_rollback( $list, true )['rows'], 'A forced rollback keeps every row' );
check( in_array( 'notoptions', $cache_deletions, true ), 'The data lock forgets options cached as missing' );

// Two applications from one person: deleting one must remove only that one from the frozen copy.
$creators             = 'bsc_creator_applications';
$application          = array( 'email' => 'dos@example.invalid', 'date' => $date );
$options[ $creators ] = array(
	array( 'id' => 'uno', 'mensaje' => 'Primera solicitud', 'status' => 'contacted' ) + $application,
	array( 'id' => 'dos', 'mensaje' => 'Segunda solicitud', 'status' => 'new' ) + $application,
);
bsc_leads_migrate( $creators );
$saved = bsc_leads_save( $creators, bsc_privacy_delete_indexed_row( bsc_leads_rows( $creators ), 0 ) );
$copy  = json_encode( $options[ $creators ] );
check( $saved && ! str_contains( $copy, 'Primera solicitud' ) && str_contains( $copy, 'Segunda solicitud' ), 'The frozen copy is cleaned per record, not per person' );
bsc_leads_rollback( $creators );

// A failed cleanup of the copy leaves the table untouched, so repeating the erasure completes it.
$options[ $list ] = array(
	array( 'email' => 'borrar@example.invalid', 'date' => $date ),
	array( 'email' => 'queda@example.invalid', 'date' => $date ),
);
bsc_leads_migrate( $list );
$before        = $wpdb->rows;
$locked_option = $list;
$erased        = bsc_privacy_form_erase( 'bsc-theme-newsletter', 'borrar@example.invalid' );
$locked_option = '';
check( $erased['items_retained'] && ! $erased['items_removed'] && $before === $wpdb->rows, 'A failed copy cleanup does not change the table' );
$erased = bsc_privacy_form_erase( 'bsc-theme-newsletter', 'borrar@example.invalid' );
$both   = json_encode( array( $options[ $list ], bsc_leads_rows( $list ) ) );
check( $erased['items_removed'] && ! str_contains( $both, 'borrar@' ) && str_contains( $both, 'queda@' ), 'Repeating the erasure removes the record from both places' );
bsc_leads_rollback( $list );

// Contact: invalid, valid and repeated.
$form = array( 'bsc_name' => 'Prueba', 'bsc_email' => 'qa@example.invalid', 'bsc_message' => 'Mensaje sintético de prueba.' );
check( ! submit( array( 'bsc_message' => 'corto' ) + $form )->ok && ! bsc_contact_get_messages(), 'Invalid input stores nothing' );
$first = submit( $form );
check( $first->ok && 1 === count( bsc_contact_get_messages() ) && bsc_contact_get_messages()[0]['mail_sent'] && 1 === count( $mails ), 'A valid request is stored and notified once' );
$second = submit( $form );
check( $second->ok && $second->data['ref'] === $first->data['ref'] && 1 === count( bsc_contact_get_messages() ) && 1 === count( $mails ), 'A repeated request returns the same receipt without a new notice' );

// Retry queue.
$mail_ok = false;
submit( array( 'bsc_message' => 'Otro mensaje con el aviso apagado.' ) + $form );
check( ! $cron, 'Retries are off by default' );
$options['bsc_form_mail_retry_enabled'] = true;
$id = submit( array( 'bsc_message' => 'Mensaje cuyo aviso falla.' ) + $form )->data['ref'];
check( 1 === count( $cron ) && array( 'contact', $id, 1 ) === $cron[0][2], 'A failed notice queues only the form, id and attempt' );
bsc_form_mail_schedule( 'contact', $id );
check( 1 === count( $cron ), 'The same retry is not queued twice' );
bsc_form_mail_retry_job( 'contact', $id, 1 );
check( 2 === count( $cron ) && 2 === $cron[1][2][2], 'A failed retry queues the next attempt' );

$log = tempnam( sys_get_temp_dir(), 'bsc' );
ini_set( 'error_log', $log );
$failed = false;
try {
	bsc_form_mail_retry_job( 'contact', $id, 3 );
} catch ( RuntimeException $error ) {
	$failed = true;
}
$logged = (string) file_get_contents( $log );
unlink( $log );
check( $failed && 2 === count( $cron ), 'The last attempt stops and marks the task as failed' );
check( str_contains( $logged, $id ) && ! str_contains( $logged, '@' ), 'The failure log carries no personal data' );

$mail_ok = true;
$sent    = count( $mails );
bsc_form_mail_retry_job( 'contact', $id, 2 );
bsc_form_mail_retry_job( 'contact', $id, 2 );
check( $sent + 1 === count( $mails ), 'A recovered notice is sent exactly once' );

// A failed read must never turn into an empty save (keep last: the flag lasts for the request).
bsc_leads_migrate( $list );
$before           = $wpdb->rows;
$wpdb->read_fails = true;
bsc_leads_rows( $list );
$wpdb->read_fails = false;
check( ! bsc_leads_save( $list, array() ) && $before === $wpdb->rows, 'A failed read blocks the following write' );
check( is_wp_error( bsc_privacy_form_export( 'bsc-theme-newsletter', 'queda@example.invalid' ) ), 'A failed read is not exported as complete' );

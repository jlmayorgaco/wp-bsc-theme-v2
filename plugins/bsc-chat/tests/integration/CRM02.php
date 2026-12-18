<?php
/**
 * Pruebas sintéticas de lectura de puntos y abonos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Loyalty\GetBalance;
use BSC\Chat\Application\Sales\GetDepositStatus;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Store\LoyaltyReader;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );

function crm02_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

function crm02_reject( callable $call, string $reason ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		crm02_check( $reason === $error->reason, 'Motivo inesperado' );
		return;
	}
	throw new RuntimeException( 'Se esperaba rechazo' );
}

class Crm02Database {
	public string $prefix = 'test_';
	public string $last_error = '';
	public int $team = 4;
	public bool $verified = true;
	public bool $linked = true;
	public function prepare( string $sql, mixed ...$args ): array {
		return array( $sql, $args );
	}
	public function get_row( array $query ): ?object {
		crm02_check( str_contains( $query[0], 'i.verified_at<=UTC_TIMESTAMP(6)' ), 'Falta fecha verificada' );
		return $this->verified && 4 === $this->team && 4 === $query[1][1] ? (object) array( 'customer_id' => 42 ) : null;
	}
	public function get_var( array $query ): ?int {
		return $this->linked && 9 === $query[1][1] ? 9 : null;
	}
}
class_alias( Crm02Database::class, 'wpdb' );

class Crm02Order {
	public int $owner = 42;
	public function get_customer_id(): int { return $this->owner; }
	public function get_currency(): string { return 'COP'; }
	public function get_status(): string { return 'abono-pendiente'; }
	public function get_meta( string $key ): mixed {
		return match ( $key ) {
			'_bsc_is_showroom_sale' => '1',
			'_bsc_showroom_initial_paid_at' => 100,
			'_bsc_showroom_initial_paid' => '300.00',
			'_bsc_showroom_final_payment' => array(),
			default => '',
		};
	}
	public function get_total(): string { return '1000.00'; }
}
class_alias( Crm02Order::class, 'WC_Order' );

define( 'ABSPATH', __DIR__ );
function add_action( ...$args ): void {}
function wc_get_price_decimals(): int { return 2; }
function wc_format_decimal( float $amount, int $decimals ): string { return number_format( $amount, $decimals, '.', '' ); }
function bsc_bp_get_balance( int $id ): int {
	crm02_check( 42 === $id, 'Titular incorrecto' );
	return 850;
}
function wc_get_account_endpoint_url( string $endpoint ): string { return '/mi-cuenta/' . $endpoint . '/'; }
function wc_get_order( int $id ): WC_Order|false { return $GLOBALS['crm02_order']; }

require_once __DIR__ . '/../../../../includes/class-bsc-showroom-deposits.php';

for ( $round = 0; $round < 2; ++$round ) {
	$db = new Crm02Database();
	$GLOBALS['crm02_order'] = new Crm02Order();
	$reader = new LoyaltyReader( $db );
	$balance = new GetBalance( $reader );
	$deposit = new GetDepositStatus( $reader );
	$actor = new Actor( 7, 4, array( 'bsc_chat_read', 'bsc_chat_orders' ) );
	$thread = '00000000-0000-4000-8000-000000000001';
	crm02_check( 850 === $balance->execute( $actor, $thread )['points'], 'Puntos' );
	crm02_reject( static fn() => $deposit->execute( new Actor( 7, 4, array( 'bsc_chat_read' ) ), $thread, 9 ), 'forbidden' );
	$result = $deposit->execute( $actor, $thread, 9 );
	$confirmed = new GetDepositStatus( new LoyaltyReader( $db, static fn( int $order, int $customer ): bool => 9 === $order && 42 === $customer ) );
	crm02_check( 'confirmed' === $confirmed->execute( $actor, $thread, 9 )['pickup'], 'Confirmación interna' );
	crm02_check( 30000 === $result['initial_cents'] && 70000 === $result['balance_cents'] && 'unconfirmed' === $result['pickup'], 'Importes y recogida' );
	crm02_reject( static fn() => $balance->execute( new Actor( 7, 5, array( 'bsc_chat_read' ) ), $thread ), 'not_found' );
	crm02_reject( static fn() => $balance->execute( new Actor( 7, 4, array() ), $thread ), 'forbidden' );
	$db->verified = false;
	crm02_reject( static fn() => $balance->execute( $actor, $thread ), 'not_found' );
	$db->verified = true;
	$db->linked = false;
	crm02_reject( static fn() => $deposit->execute( $actor, $thread, 9 ), 'not_found' );
	$db->linked = true;
	$GLOBALS['crm02_order']->owner = 99;
	crm02_reject( static fn() => $deposit->execute( $actor, $thread, 9 ), 'not_found' );
}
echo "CRM02 OK (2 rondas)\n";

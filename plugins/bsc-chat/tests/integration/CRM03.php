<?php
declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Loyalty\GiftSelection;
use BSC\Chat\Application\Loyalty\Referral;
use BSC\Chat\Application\Loyalty\SegmentEligibility;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );
function crm03_check( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CRM03 assertion failed' );
	}
}
function crm03_reject( Closure $operation ): void {
	try {
		$operation();
	} catch ( OperationRejected $expected ) {
		return;
	}
	throw new RuntimeException( 'Expected rejection' );
}

for ( $round = 0; $round < 2; ++$round ) {
	$catalog = new class implements Catalog {
		public bool $available = true;
		public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
			return in_array( $product_id, array( 1, 2 ), true )
				? new ProductOffer( $product_id, null, null, 'store', $this->available, new Money( 100, 'COP' ), 'Gift', 'https://example.test/product/' . $product_id )
				: null;
		}
	};
	$actor = new Actor( 1, 2, array( 'bsc_chat_read' ) );
	$unauthorized = new Actor( 1, 2, array() );
	$now = 1000;
	$clock = static function () use ( &$now ): int { return $now; };
	$records = array();
	$keys = array();
	$save = static function ( int $team, string $thread, string $key, string $fingerprint, array $record ) use ( &$records, &$keys ): string {
		$scope = $team . ':' . $thread . ':' . $key;
		if ( isset( $keys[ $scope ] ) ) {
			$token = $keys[ $scope ];
			if ( $records[ $token ]['fingerprint'] !== $fingerprint ) {
				throw new OperationRejected( 'conflict' );
			}
			return $token;
		}
		$token = bin2hex( random_bytes( 32 ) );
		$records[ $token ] = array( 'fingerprint' => $fingerprint, 'record' => $record );
		$keys[ $scope ] = $token;
		return $token;
	};
	$gift = new GiftSelection( $catalog, static fn( Actor $a, string $thread, string $purpose ): bool => 2 === $a->team_id && 'thread' === $thread, static fn( ProductOffer $offer, int $date ): bool => true, $save, static function ( string $token ) use ( &$records ): ?array { return $records[ $token ]['record'] ?? null; }, $clock );
	$token = $gift->create( $actor, 'thread', 'command', array( 1, 2 ), 150, 2000 );
	crm03_check( $token === $gift->create( $actor, 'thread', 'command', array( 1, 2 ), 150, 2000 ) );
	$public = $gift->open( $token );
	crm03_check( count( $public ) === 2 && ! isset( $public[0]['thread'] ) );
	crm03_reject( static fn() => $gift->create( $actor, 'other', 'command', array( 1 ), 150, 2000 ) );
	crm03_reject( static fn() => $gift->create( $unauthorized, 'thread', 'command', array( 1 ), 150, 2000 ) );
	crm03_reject( static fn() => $gift->create( $actor, 'thread', 'other', array( 1, 1 ), 150, 2000 ) );
	crm03_reject( static fn() => $gift->create( $actor, 'thread', 'command', array( 1 ), 150, 2000 ) );
	crm03_reject( static fn() => $gift->create( $actor, 'thread', 'other', array( 3 ), 150, 2000 ) );
	crm03_reject( static fn() => $gift->create( $actor, 'thread', 'other', array( 1 ), 99, 2000 ) );
	crm03_reject( static fn() => $gift->create( $actor, 'thread', 'other', array( 1 ), 150, 999 ) );
	$catalog->available = false;
	crm03_reject( static fn() => $gift->open( $token ) );
	$catalog->available = true;
	$now = 2000;
	crm03_reject( static fn() => $gift->open( $token ) );
	$now = 1000;
	crm03_reject( static fn() => $gift->open( 'bad' ) );

	$referral = new Referral( static fn( Actor $a, string $thread, string $purpose ): bool => 'thread' === $thread, static fn( string $evidence ): ?string => 'verified' === $evidence ? str_repeat( 'a', 64 ) : null, $save );
	crm03_reject( static fn() => $referral->record( $actor, 'thread', 'event', 'unverified' ) );
	crm03_reject( static fn() => $referral->record( $unauthorized, 'thread', 'event', 'verified' ) );
	$ref = $referral->record( $actor, 'thread', 'event', 'verified' );
	crm03_check( $ref === $referral->record( $actor, 'thread', 'event', 'verified' ) );

	$segment = new SegmentEligibility( static fn( Actor $a, string $thread, string $purpose ): bool => 'thread' === $thread, static fn( string $thread, int $team ): array => array( 'points' => 100, 'approved' => true, 'expires' => 2000, 'threshold' => 80, 'benefit' => 'vip' ), $clock );
	crm03_check( 'vip' === $segment->benefit( $actor, 'thread' ) );
	crm03_reject( static fn() => $segment->benefit( $actor, 'other' ) );
	$inactive = new SegmentEligibility( static fn(): bool => true, static fn(): array => array( 'points' => 100, 'approved' => false, 'expires' => 2000, 'threshold' => 80, 'benefit' => 'vip' ), $clock );
	crm03_check( null === $inactive->benefit( $actor, 'thread' ) );
	$now = 2000;
	crm03_check( null === $segment->benefit( $actor, 'thread' ) );
}
echo "CRM03 OK synthetic normal and adverse paths.\n";

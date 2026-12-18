<?php
/**
 * Workshop quote contract tests.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Workshops\QuoteSeats;
use BSC\Chat\Ports\Workshops;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

require_once __DIR__ . '/../../src/Domain/Sales/Money.php';
require_once __DIR__ . '/../../src/Ports/Workshops.php';
require_once __DIR__ . '/../../src/Application/Workshops/QuoteSeats.php';
require_once __DIR__ . '/../../src/Infrastructure/Store/WorkshopCatalog.php';

/**
 * Return synthetic published workshops.
 *
 * @param string[] $statuses Requested statuses.
 * @return list<object{ID:int,post_status:string}>
 */
function bsc_workshops_posts( array $statuses ): array {
	return array( (object) array( 'ID' => 1, 'post_status' => 'publish' ), (object) array( 'ID' => 2, 'post_status' => 'publish' ) );
}
function bsc_workshops_is_demo( int $id ): bool {
	return 2 === $id;
}
/**
 * Return synthetic session settings.
 *
 * @param int $id Workshop identifier.
 * @return array{price:int,slots:array<string,array{label:string,start:int,capacity:int,open:bool}>}
 */
function bsc_workshops_settings( int $id ): array {
	return array( 'price' => $GLOBALS['tal_price'], 'slots' => array(
		'future' => array( 'label' => 'Sábado', 'start' => time() + 3600, 'capacity' => 3, 'open' => true ),
		'past' => array( 'label' => 'Ayer', 'start' => time() - 10, 'capacity' => 3, 'open' => true ),
		'closed' => array( 'label' => 'Cerrado', 'start' => 0, 'capacity' => 3, 'open' => false ),
		'last' => array( 'label' => 'Último', 'start' => 0, 'capacity' => 1, 'open' => true ),
	) );
}
/**
 * Return the current synthetic counts.
 *
 * @param int $id Workshop identifier.
 * @return array<string,int>
 */
function bsc_workshops_counts( int $id ): array {
	return $GLOBALS['tal_counts'];
}
/**
 * Apply the workshop module's availability rule.
 *
 * @param array{label:string,start:int,capacity:int,open:bool} $slot Session settings.
 * @param int $used Occupied seats.
 */
function bsc_workshops_available( array $slot, int $used ): int {
	return empty( $slot['open'] ) || ( $slot['start'] && $slot['start'] <= time() ) ? 0 : max( 0, $slot['capacity'] - $used );
}
function bsc_workshops_unit_price( int $price, int $seats ): int {
	return $seats >= 2 ? (int) round( $price * 0.9 ) : $price;
}
function bsc_tal01_check( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
}

$GLOBALS['tal_counts'] = array();
$GLOBALS['tal_price'] = 69900;
$catalog = new BSC\Chat\Infrastructure\Store\WorkshopCatalog();
$quotes = new QuoteSeats( $catalog );
$offer = $quotes->quote( 1, 'future', 2 );
bsc_tal01_check( null !== $offer && 6291000 === $offer['unit_price']->cents && 12582000 === $offer['total']->cents, 'group price' );
foreach ( array( array( 2, 'future', 2 ), array( 1, 'past', 2 ), array( 1, 'closed', 2 ), array( 1, 'last', 2 ), array( 1, 'future', 0 ) ) as $request ) {
	bsc_tal01_check( null === $quotes->quote( ...$request ), 'unavailable offer' );
}
// Two readers can see the same seats. A later read must observe the module's updated counts.
bsc_tal01_check( null !== $quotes->quote( 1, 'future', 2 ), 'second reader' );
$GLOBALS['tal_counts'] = array( 'future' => 2 );
bsc_tal01_check( null === $quotes->quote( 1, 'future', 2 ), 'revalidate after competing reservation' );
$GLOBALS['tal_counts'] = array();
$GLOBALS['tal_price'] = 0;
bsc_tal01_check( null === $quotes->quote( 1, 'future', 2 ), 'missing price' );
$GLOBALS['tal_price'] = 69900;
$single = $quotes->quote( 1, 'future', 1 );
bsc_tal01_check( null !== $single && 6990000 === $single['total']->cents, 'single seat price' );
bsc_tal01_check( array() === $catalog->offers( 1000 ), 'group limit' );
echo "TAL01 OK\n";

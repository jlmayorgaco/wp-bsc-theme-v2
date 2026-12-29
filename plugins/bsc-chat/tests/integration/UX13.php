<?php
/** UX13 · Frontera de búsqueda sin WordPress, red ni base de datos. */
declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Sales\SalesQueries;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\SearchController;
use BSC\Chat\Ports\CartStore;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
function ux13_check( bool $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( 'UX13: ' . $label ); }
}
$verified = true;
$team = 42;
$reads = 0;
$inbox = new InboxQueries(
	static function ( int $requested_team, int $user, ?string $id ) use ( &$verified, &$team ): array {
		return array( array(
			'thread' => new Conversation( 'thread-a', 'identity-a', $team ),
			'channel' => 'web', 'display_name' => 'Clienta demo', 'last_at' => '2026-12-20T12:00:00Z',
			'unread' => 0, 'verified' => $verified,
		) );
	},
	static fn(): array => array(), static fn(): array => array(), static fn(): array => array(), str_repeat( 'a', 32 )
);
$store = new class() implements CartStore {
	public array $ids = array( 123 );
	public function current( string $thread_id ): ?Cart { return null; }
	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {}
	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart { throw new LogicException(); }
	public function order_ids( string $thread_id, int $offset, int $limit ): array { return 'thread-a' === $thread_id ? array_slice( $this->ids, $offset, $limit ) : array(); }
};
$sales = new SalesQueries( $store, static fn(): array => array(), static function ( int $id ) use ( &$reads ): array {
	++$reads;
	return array( 'number' => (string) $id, 'state' => 'processing', 'payment' => 'paid', 'total_cents' => 10000, 'shipping' => 'pending' );
} );
$controller = new SearchController( $inbox, $sales, static fn(): Actor => new Actor( 7, 42, array() ), static fn(): array => array() );
$actor = new Actor( 7, 42, array( 'bsc_chat_read', 'bsc_chat_orders' ) );
ux13_check( 1 === count( $controller->order( $actor, 'thread-a', '123' )['items'] ), 'coincidencia exacta' );
ux13_check( array() === $controller->order( $actor, 'thread-a', '12' )['items'], 'sin coincidencias parciales' );
$before = $reads;
$verified = false;
try { $controller->order( $actor, 'thread-a', '123' ); throw new RuntimeException( 'Identidad sin verificar aceptada' ); }
catch ( Errors $error ) {}
ux13_check( $before === $reads, 'sin lectura financiera sin verificar' );
$verified = true;
$team = 43;
try { $controller->order( $actor, 'thread-a', '123' ); throw new RuntimeException( 'Equipo ajeno aceptado' ); }
catch ( DomainException $error ) {}
$team = 42;
try { $controller->order( new Actor( 7, 42, array( 'bsc_chat_read' ) ), 'thread-a', '123' ); throw new RuntimeException( 'Permiso ausente aceptado' ); }
catch ( Errors $error ) {}
try { $controller->order( $actor, 'thread-a', '123x' ); throw new RuntimeException( 'Número inválido aceptado' ); }
catch ( Errors $error ) {}
ux13_check( $before === $reads, 'sin lectura financiera sin permiso o equipo' );
$store->ids = array( 123, 123 );
ux13_check( array() === $controller->order( $actor, 'thread-a', '123' )['items'], 'número duplicado ambiguo' );
$store->ids = range( 100, 120 );
$before = $reads;
ux13_check( array() === $controller->order( $actor, 'thread-a', '123' )['items'], 'página incompleta falla cerrado' );
ux13_check( 20 === $reads - $before, 'lecturas financieras acotadas' );
echo "UX13 OK\n";

<?php
/** Contrato de cuotas multimedia con libro y admisión falsos. */
declare(strict_types=1);
if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) { exit( 1 ); }
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
use BSC\Chat\Application\Assistant\Admission;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Infrastructure\AI\MediaUsageStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UsageStore;
function check_media_budget( bool $ok ): void { if ( ! $ok ) { throw new RuntimeException( 'IA92: contrato incumplido' ); } }
$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '2026-12-21T12:00:00Z' ); }
};
$requests = array(); $released = array(); $spent = 0; $monthly = 0;
$reserve = static function ( array $q ) use ( &$requests, &$spent, &$monthly ): array {
	check_media_budget( true === $q['budget_only'] && 'global' === $q['scopes'][0]['scope'] && 'all' === $q['scopes'][0]['key'] );
	if ( isset( $requests[ $q['op'] ] ) || $spent + $q['amount'] > 100 || $monthly + $q['amount'] > 150 ) { return array( 'ok' => false ); }
	$requests[ $q['op'] ] = $q['amount']; $spent += $q['amount']; $monthly += $q['amount'];
	return array( 'ok' => true );
};
$release = static function ( string $thread, string $op ) use ( &$released ): void { $released[] = array( $thread, $op ); };
$admission = new Admission( $clock, new GuardBudget( 100, 100, 10, 1, 1, 3, new DateTimeZone( 'UTC' ) ), $reserve, $release, array( 'global' => array( 'daily' => 100, 'monthly' => 150 ) ) );
$inner = new class implements UsageStore {
	public array $reserves = array(); public array $settles = array(); public bool $fail = false;
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		$this->reserves[] = array( $thread, $request, $failures ); return ! $this->fail;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$this->settles[] = array( $thread, $request, $cost, $failed );
	}
};
$media = new MediaUsageStore( $inner, $admission );
check_media_budget( $media->reserve( 'a', 'image', '2026-12-21', 40, 100, 100, 3 ) );
check_media_budget( ! $media->reserve( 'a', 'image', '2026-12-21', 40, 100, 100, 3 ) );
$media->settle( 'other', 'image', 0, null, null, 0, 'model', 'v1', false );
check_media_budget( array() === $inner->settles && array() === $released );
$media->settle( 'a', 'image', null, null, null, 1, 'model', 'v1', true );
check_media_budget( 1 === count( $inner->settles ) && 1 === count( $released ) && true === $inner->settles[0][3] );
$media->settle( 'a', 'image', 0, null, null, 0, 'model', 'v1', false );
check_media_budget( 1 === count( $released ) );
$voice = new MediaUsageStore( $inner, $admission, true );
check_media_budget( $voice->reserve( 'b', 'voice', '2026-12-21', 50, 100, 100, 3 ) );
check_media_budget( PHP_INT_MAX === $inner->reserves[1][2] );
$voice->settle( 'b', 'voice', null, null, null, 1, 'model', 'v1', true );
check_media_budget( null === $inner->settles[1][2] && false === $inner->settles[1][3] );
check_media_budget( ! $media->reserve( 'c', 'more', '2026-12-21', 20, 100, 100, 3 ) );
$spent = 0; // El tope mensual sigue aplicándose al cambiar de día.
check_media_budget( ! $media->reserve( 'c', 'next-day', '2026-12-22', 70, 100, 100, 3 ) );
$inner->fail = true;
check_media_budget( ! $media->reserve( 'c', 'broken', '2026-12-22', 10, 100, 100, 3 ) );
check_media_budget( 3 === count( $released ) );
echo "IA92 OK\n";

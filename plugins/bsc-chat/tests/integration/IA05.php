<?php
/**
 * Prueba local de presupuesto y clasificación sin transporte externo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Infrastructure\AI\MeteredClassifier;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UsageStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
foreach ( array(
	'Domain/Assistant/Intent', 'Domain/Assistant/SafeContext', 'Domain/Assistant/AssistantPolicy',
	'Ports/Clock', 'Ports/IntentClassifier', 'Ports/UsageStore', 'Application/Assistant/GuardBudget',
	'Infrastructure/AI/LocalRules', 'Infrastructure/AI/MeteredClassifier',
) as $file ) {
	require_once __DIR__ . '/../../src/' . $file . '.php';
}

/** Reloj controlado para probar el cambio de fecha. */
final class IA05Clock implements Clock {
	public function __construct( public DateTimeImmutable $instant ) {}
	public function now(): DateTimeImmutable {
		return $this->instant;
	}
}

/** Proveedor sintético con contador y fallo configurable. */
final class IA05Provider implements IntentClassifier {
	public int $calls = 0;
	public bool $fail = false;
	public function classify( SafeContext $context ): Intent {
		++$this->calls;
		if ( $this->fail ) {
			throw new RuntimeException( 'synthetic_failure' );
		}
		return Intent::Explore;
	}
}

/** Modelo secuencial del contrato. La carrera real requiere MySQL. */
final class IA05Store implements UsageStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		$key = $thread . ':' . $request;
		if ( isset( $this->rows[ $key ] ) ) {
			return false;
		}
		$total = $local = $bad = 0;
		foreach ( $this->rows as $row ) {
			if ( $period !== $row['period'] ) {
				continue;
			}
			$total += $row['amount'];
			$local += $thread === $row['thread'] ? $row['amount'] : 0;
			$bad += $row['failed'] ? 1 : 0;
		}
		if ( $bad >= $failures || $amount > $daily - $total || $amount > $limit - $local ) {
			return false;
		}
		$this->rows[ $key ] = compact( 'thread', 'period', 'amount' ) + array( 'failed' => false );
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$key = $thread . ':' . $request;
		$this->rows[ $key ]['amount'] = $failed ? $this->rows[ $key ]['amount'] : ( $cost ?? $this->rows[ $key ]['amount'] );
		$this->rows[ $key ]['failed'] = $failed;
		$this->rows[ $key ]['metrics'] = compact( 'input', 'output', 'latency', 'model', 'version' );
	}
}

/** @throws RuntimeException Si falla una comprobación. */
function ia05_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$clock = new IA05Clock( new DateTimeImmutable( '2026-12-18T04:59:59Z' ) );
$budget = new GuardBudget( 100, 100, 100, 1000000, 1000000, 2, new DateTimeZone( 'America/Bogota' ) );
$store = new IA05Store();
$provider = new IA05Provider();
$usage = static fn(): array => array( 'prompt_tokens' => 20, 'completion_tokens' => 10 );
$make = static fn( string $request, ?GuardBudget $limits = null ): MeteredClassifier => new MeteredClassifier(
	$provider, $store, $clock, $limits ?? $budget, 'thread1', $request, 'deepseek-flash', 'v1', $usage
);
$context = new SafeContext( 'Busco una rutina para comenzar' );
ia05_check( Intent::Greet === $make( 'hello' )->classify( new SafeContext( 'Hola' ) ), 'local greeting' );
ia05_check( Intent::Stock === $make( 'stock' )->classify( new SafeContext( '¿Tienen disponibilidad?' ) ), 'local stock' );
ia05_check( 0 === $provider->calls && array() === $store->rows, 'local cost' );
ia05_check( Intent::Explore === $make( 'one' )->classify( $context ), 'normal' );
ia05_check( 30 === $store->rows['thread1:one']['amount'], 'cost' );
ia05_check( '2026-12-17' === $store->rows['thread1:one']['period'], 'business date' );
ia05_check( Intent::Human === $make( 'one' )->classify( $context ) && 1 === $provider->calls, 'duplicate' );
ia05_check( Intent::Human === $make( 'two' )->classify( $context ) && 1 === $provider->calls, 'insufficient balance' );
$clock->instant = new DateTimeImmutable( '2026-12-18T05:00:00Z' );
$provider->fail = true;
ia05_check( Intent::Human === $make( 'fail1' )->classify( $context ), 'failure' );
ia05_check( 100 === $store->rows['thread1:fail1']['amount'], 'uncertain charge' );
ia05_check( Intent::Human === $make( 'fail2' )->classify( $context ) && 2 === $provider->calls, 'no retry after uncertain charge' );
$disabled = new GuardBudget( 0, 100, 100, 1, 1, 2, new DateTimeZone( 'UTC' ) );
ia05_check( Intent::Human === $make( 'disabled', $disabled )->classify( $context ) && 2 === $provider->calls, 'missing cap' );
$clock->instant = new DateTimeImmutable( '2026-12-19T05:00:00Z' );
$pause_budget = new GuardBudget( 1000, 1000, 100, 1000000, 1000000, 2, new DateTimeZone( 'America/Bogota' ) );
$make( 'bad1', $pause_budget )->classify( $context );
$make( 'bad2', $pause_budget )->classify( $context );
ia05_check( Intent::Human === $make( 'paused', $pause_budget )->classify( $context ) && 4 === $provider->calls, 'repeated failure pause' );
echo "IA05 OK\n";

<?php
/**
 * Pruebas aisladas de privacidad y conservación.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Admin\PrivacyExporter;
use BSC\Chat\Application\Operations\Retention;
use BSC\Chat\Ports\PrivacyStore;

if ( PHP_SAPI !== 'cli' || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 403 );
	exit( 1 );
}

$src = dirname( __DIR__, 2 ) . '/src';
require_once $src . '/Ports/PrivacyStore.php';
require_once $src . '/Application/Operations/Retention.php';
require_once $src . '/Admin/PrivacyExporter.php';
require_once $src . '/Admin/PrivacyEraser.php';

/** Permiso simulado del operador. */
function current_user_can( string $capability ): bool {
	return 'manage_privacy_options' === $capability && ! empty( $GLOBALS['privacy_allowed'] );
}

/** Captura filtros sin cargar WordPress. */
function add_filter( string $hook, callable $callback ): void {
	$GLOBALS['privacy_hooks'][ $hook ] = $callback;
}

/** Verifica resultados sin depender de assert habilitado. */
function ops02_check( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'ops02_assertion_failed' );
	}
}

/** Doble con identidad verificada y una identidad ajena del mismo correo. */
final class Ops02Store implements PrivacyStore {
	/** @var array<int,array{id:string,label:string,value:string}> */
	public array $rows = array();
	/** @var array<string,string> */
	public array $consents = array( 'verified' => 'withdrawn', 'other' => 'granted' );
	/** @var list<int> */
	public array $orders = array( 42 );
	/** @var list<string> */
	public array $identities = array( 'verified', 'other' );

	public function __construct() {
		for ( $i = 0; $i < 75; ++$i ) {
			$this->rows[] = array( 'id' => (string) $i, 'label' => 'Mensaje', 'value' => 'Dato ficticio ' . $i );
		}
	}

	public function export( string $email, int $offset, int $limit ): array {
		return 'titular@example.test' === $email ? array_slice( $this->rows, $offset, $limit ) : array();
	}

	public function erase( string $email, int $limit ): int {
		if ( 'titular@example.test' !== $email || ! in_array( 'verified', $this->identities, true ) ) {
			return 0;
		}
		$this->rows = array();
		$this->identities = array( 'other' );
		return 1;
	}

	public function prune( string $before, int $limit ): int {
		$count = min( $limit, count( $this->rows ) );
		$this->rows = array_slice( $this->rows, $count );
		return $count;
	}
}

$store = new Ops02Store();
$retention = new Retention( $store );
$exporter = new PrivacyExporter( $retention );
$eraser = new PrivacyEraser( $retention );
$exporter->register();
$eraser->register();
ops02_check( isset( $GLOBALS['privacy_hooks']['wp_privacy_personal_data_exporters'], $GLOBALS['privacy_hooks']['wp_privacy_personal_data_erasers'] ) );
ops02_check( isset( $exporter->filter( array() )['bsc-chat'], $eraser->filter( array() )['bsc-chat'] ) );

$GLOBALS['privacy_allowed'] = false;
foreach ( array( array( $exporter, 'export' ), array( $eraser, 'erase' ) ) as $callback ) {
	try {
		$callback( 'titular@example.test', 1 );
		throw new LogicException( 'authorization_missing' );
	} catch ( RuntimeException $error ) {
		ops02_check( 'privacy_forbidden' === $error->getMessage() );
	}
}
$GLOBALS['privacy_allowed'] = true;
$first = $exporter->export( 'titular@example.test', 1 );
$second = $exporter->export( 'titular@example.test', 2 );
ops02_check( ! $first['done'] && $second['done'] );
ops02_check( 50 === count( $first['data'] ) && 25 === count( $second['data'] ) );
ops02_check( array() === array_intersect( array_column( $first['data'], 'item_id' ), array_column( $second['data'], 'item_id' ) ) );
ops02_check( array() === $exporter->export( 'otro@example.test' )['data'] );
try {
	$retention->run( '2026-01-01 00:00:00', 10, false );
	throw new LogicException( 'authorization_missing' );
} catch ( InvalidArgumentException $error ) {
	ops02_check( 'invalid_retention_request' === $error->getMessage() );
}
ops02_check( 5 === $retention->run( '2026-01-01 00:00:00', 5, true ) );
ops02_check( $eraser->erase( 'titular@example.test' )['items_removed'] );
ops02_check( ! $eraser->erase( 'titular@example.test', 2 )['items_removed'] );
ops02_check( array( 'other' ) === $store->identities && 'withdrawn' === $store->consents['verified'] && array( 42 ) === $store->orders );
echo "OPS02 OK privacidad aislada\n";

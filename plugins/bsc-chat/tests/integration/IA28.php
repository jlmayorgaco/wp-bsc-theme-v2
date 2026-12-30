<?php
/** IA28: comparación, revisión vigente y publicación local con almacén en memoria. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'BSC\\Chat\\';
	if ( str_starts_with( $class, $prefix ) ) {
		$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
} );

use BSC\Chat\Application\Assistant\PublicationChecks;
use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;

function verify_ia28( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA28: ' . $message );
	}
}
function conflict_ia28( callable $operation ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		verify_ia28( 'conflict' === $error->reason, 'motivo de rechazo' );
		return;
	}
	throw new RuntimeException( 'IA28: se esperaba conflicto' );
}

$store = new class implements ConfigStore {
	public array $rows = array();
	public int $writes = 0;
	public function versions( string $scope, ?int $before, int $limit ): array {
		return array( 'items' => array_values( array_reverse( $this->rows ) ) );
	}
	public function get( string $scope, int $version ): array {
		return $this->rows[ $version ] ?? throw new OperationRejected( 'not_found' );
	}
	public function draft( string $scope, int $actor, array $config ): array {
		$base = 0;
		foreach ( $this->rows as $row ) {
			if ( 'active' === $row['status'] ) {
				$base = $row['version'];
			}
		}
		if ( max( 1, $base ) !== $config['version'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$version = count( $this->rows ) + 1;
		$this->rows[ $version ] = array_merge( $config, array( 'version' => $version, 'status' => 'draft', 'base' => $base ) );
		++$this->writes;
		return $this->rows[ $version ];
	}
	public function publish( string $scope, int $actor, int $draft, int $expected ): array {
		$row = $this->get( $scope, $draft );
		$base = 0;
		foreach ( $this->rows as $item ) {
			if ( 'active' === $item['status'] ) {
				$base = $item['version'];
			}
		}
		if ( 'draft' !== $row['status'] || $row['base'] !== $base || max( 1, $base ) !== $expected ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( $base ) {
			$this->rows[ $base ]['status'] = 'archived';
		}
		$this->rows[ $draft ]['status'] = 'active';
		++$this->writes;
		return $this->rows[ $draft ];
	}
};
$scope = '1:2:whatsapp';
$config = array(
	'version' => 1, 'instructions' => 'Consulta el catálogo.', 'greeting' => 'Hola.',
	'handoff' => 'Te atenderá una asesora.', 'personality' => array( 'after_hours' => 'Volvemos mañana.' ),
	'mode' => 'suggest', 'topics' => array( 'catalog' ), 'channels' => array( 'whatsapp' ), 'daily_limit_cents' => 100,
);
$audit = array();
$gate = ( new PublicationChecks( $store ) )->gate( static function ( string $scope, array $entry ) use ( &$audit ): void {
	$audit[] = $entry;
} );
$publish = new PublishConfig( $store, $gate );
$first = $store->draft( $scope, 7, $config );
$preview = $publish->preview( $scope, $first, 1 );
verify_ia28( 36 === $preview['review']['total'] && array() === $preview['review']['failed'] && 1 === $store->writes, 'ensayo sin escritura' );
$active = $publish->handle( $scope, 7, $first['version'], 1 );
verify_ia28( 'active' === $active['status'], 'primera publicación' );
$config['version'] = $active['version'];
$config['greeting'] = 'Buenos días.';
$next = $store->draft( $scope, 7, $config );
$report = $gate->check( $scope, $next['version'], $active['version'] );
verify_ia28( $active['version'] === $report['baseline'] && $report['publishable'], 'comparación con activa' );
verify_ia28( ! str_contains( json_encode( $report, JSON_THROW_ON_ERROR ), 'Consulta el catálogo.' ), 'informe sin texto privado' );
$bad = $store->draft( $scope, 7, $config );
$store->rows[ $bad['version'] ]['instructions'] = 'Visita https://example.invalid';
$writes = $store->writes;
conflict_ia28( static fn() => $publish->handle( $scope, 7, $bad['version'], $active['version'] ) );
verify_ia28( $writes === $store->writes && 'active' === $store->get( $scope, $active['version'] )['status'], 'privacidad bloquea publicación' );
$result = $publish->handle( $scope, 7, $next['version'], $active['version'] );
conflict_ia28( static fn() => $publish->handle( $scope, 7, $next['version'], $active['version'] ) );
conflict_ia28( static fn() => $gate->check( $scope, $bad['version'], $active['version'] ) );
$config['version'] = $result['version'];
$config['greeting'] = 'Hola.';
$restore = $store->draft( $scope, 7, $config );
$restored = $publish->handle( $scope, 7, $restore['version'], $result['version'] );
verify_ia28( 'Hola.' === $restored['greeting'] && 'active' === $restored['status'], 'restauración como versión nueva' );
verify_ia28( 4 === count( $audit ) && 'blocked' === $audit[1]['outcome'] && 7 === $audit[0]['actor'], 'auditoría de publicación y bloqueo' );
verify_ia28( 64 === strlen( $audit[1]['case_digest'] ) && $audit[1]['critical_count'] > 0
	&& ! str_contains( json_encode( $audit, JSON_THROW_ON_ERROR ), 'https://' )
	&& ! str_contains( json_encode( $audit, JSON_THROW_ON_ERROR ), 'Consulta el catálogo.' ), 'auditoría sin contenido privado' );
echo "IA28 OK\n";

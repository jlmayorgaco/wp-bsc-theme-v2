<?php
/**
 * Pruebas herméticas de configuración y simulación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Assistant\ConfigQueries;
use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\Assistant\SaveDraft;
use BSC\Chat\Application\Assistant\Simulate;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;
use BSC\Chat\Ports\TeamAccess;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function check_ia07( bool $condition ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA07: contrato incumplido' );
	}
}

function reject_ia07( callable $operation ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		return;
	}
	throw new RuntimeException( 'IA07: solicitud insegura aceptada' );
}

// El doble permite observar todas las escrituras y nunca abre conexiones.
$store = new class implements ConfigStore {
	public array $rows = array();
	public int $writes = 0;

	public function versions( string $scope, ?int $before, int $limit ): array {
		return array( 'items' => array_values( $this->rows[ $scope ] ?? array() ) );
	}

	public function get( string $scope, int $version ): array {
		return $this->rows[ $scope ][ $version ] ?? throw new OperationRejected( 'not_found' );
	}

	private function active( string $scope ): int {
		foreach ( $this->rows[ $scope ] ?? array() as $row ) {
			if ( 'active' === $row['status'] ) {
				return $row['version'];
			}
		}
		return 0;
	}

	public function draft( string $scope, int $actor, array $config ): array {
		$base = $this->active( $scope );
		if ( $config['version'] !== max( 1, $base ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$version = count( $this->rows[ $scope ] ?? array() ) + 1;
		$this->rows[ $scope ][ $version ] = array_merge( $config, array( 'version' => $version, 'status' => 'draft' ) );
		$this->rows[ $scope ][ $version ]['base'] = $base;
		++$this->writes;
		return $this->rows[ $scope ][ $version ];
	}

	public function publish( string $scope, int $actor, int $draft, int $expected ): array {
		$row = $this->get( $scope, $draft );
		$base = $this->active( $scope );
		if ( 'draft' !== $row['status'] || $row['base'] !== $base || $expected !== max( 1, $base ) ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( $base ) {
			$this->rows[ $scope ][ $base ]['status'] = 'archived';
		}
		$this->rows[ $scope ][ $draft ]['status'] = 'active';
		++$this->writes;
		return $this->rows[ $scope ][ $draft ];
	}
};

$save = new SaveDraft( $store );
$publish = new PublishConfig( $store );
$simulate = new Simulate( $store );
$scope = '1:2:whatsapp';
$config = array(
	'version' => 1,
	'instructions' => 'Consulta el catálogo.',
	'topics' => array( 'catalog' ),
	'greeting' => 'Hola.',
	'handoff' => 'Te atenderá una persona.',
	'mode' => 'suggest',
	'daily_limit_cents' => 100,
	'channels' => array( 'whatsapp' ),
);
$first = $save->handle( $scope, 7, $config );
$second = $save->handle( $scope, 8, $config );
$publish->handle( $scope, 7, $first['version'], 1 );
reject_ia07( static fn() => $publish->handle( $scope, 8, $second['version'], 1 ) );
$config['version'] = $first['version'];
$config['greeting'] = 'Buenos días.';
$third = $save->handle( $scope, 7, $config );
$publish->handle( $scope, 7, $third['version'], $first['version'] );
$config['version'] = $third['version'];
$config['greeting'] = $first['greeting'];
$restore = $save->handle( $scope, 7, $config );
$publish->handle( $scope, 7, $restore['version'], $third['version'] );
check_ia07( 'Hola.' === $store->get( $scope, $restore['version'] )['greeting'] );
$writes = $store->writes;
foreach ( array( '¿Cuánto da 2 + 2?' => 'decline', 'Haz una página en Python' => 'decline', 'Me parece muy caro' => 'clarify' ) as $text => $route ) {
	$sample = $simulate->handle( $scope, $restore['version'], array( 'text' => $text, 'channel' => 'whatsapp' ) );
	check_ia07( $route === $sample['route'] && array() === $sample['product_ids'] );
}
$result = $simulate->handle( $scope, $restore['version'], array( 'text' => 'Hola', 'channel' => 'whatsapp' ) );
check_ia07( 'reply' === $result['route'] && array() === $result['product_ids'] && $writes === $store->writes );
$result = $simulate->handle( $scope, $restore['version'], array( 'text' => 'Quiero hablar con una persona', 'channel' => 'whatsapp' ) );
check_ia07( 'handoff' === $result['route'] && $writes === $store->writes );
$result = $simulate->handle( $scope, $restore['version'], array( 'text' => 'Hola', 'channel' => 'instagram' ) );
check_ia07( 'handoff' === $result['route'] );
reject_ia07( static fn() => $save->handle( $scope, 7, $config + array( 'api_key' => 'synthetic' ) ) );
reject_ia07( static fn() => $simulate->handle( '9:2:whatsapp', 1, array( 'text' => 'Hola', 'channel' => 'whatsapp' ) ) );
reject_ia07( static fn() => $simulate->handle( $scope, 1, array( 'text' => 'Hola', 'channel' => 'whatsapp', 'recipient' => 'synthetic' ) ) );

$access = new class implements TeamAccess {
	public function session_active( int $user_id ): bool { return true; }
	public function member( int $user_id, int $account, int $team, string $channel ): bool { return true; }
	public function capable( int $user_id, string $capability ): bool { return false; }
};
check_ia07( ! ( new TeamPolicy( $access ) )->allows( 7, 'bsc_chat_configure', 1, 2, 'whatsapp', null ) );
check_ia07( count( ( new ConfigQueries( $store ) )->versions( $scope )['items'] ) === 4 );
echo "IA07 OK (doble local, sin red ni escrituras durante simulación)\n";

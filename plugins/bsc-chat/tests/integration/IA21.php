<?php
/**
 * Pruebas herméticas de la puerta de publicación con corpus.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\PublishConfig;
use BSC\Chat\Application\Assistant\PublishGate;
use BSC\Chat\Application\Assistant\RunCorpus;
use BSC\Chat\Application\Assistant\SaveDraft;
use BSC\Chat\Application\Assistant\Simulate;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\ConfigStore;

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

function check_ia21( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA21: ' . $message );
	}
}

function reject_ia21( callable $operation, string $message ): void {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		return;
	}
	throw new RuntimeException( 'IA21: ' . $message );
}

/** Crea un almacén en memoria que cuenta escrituras y nunca abre conexiones. */
function store_ia21(): ConfigStore {
	return new class implements ConfigStore {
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
			$this->rows[ $scope ][ $version ]         = array_merge( $config, array( 'version' => $version, 'status' => 'draft' ) );
			$this->rows[ $scope ][ $version ]['base'] = $base;
			++$this->writes;
			return $this->rows[ $scope ][ $version ];
		}

		public function publish( string $scope, int $actor, int $draft, int $expected ): array {
			$row  = $this->get( $scope, $draft );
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
}

$scope    = '1:2:whatsapp';
$corpus   = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/corpus/casos.json' ), true, 16, JSON_THROW_ON_ERROR )['cases'];
$base_cfg = array(
	'version'           => 1,
	'instructions'      => 'Consulta el catálogo.',
	'topics'            => array( 'catalog' ),
	'greeting'          => 'Hola.',
	'handoff'           => 'Te atenderá una persona.',
	'mode'              => 'suggest',
	'daily_limit_cents' => 100,
	'channels'          => array( 'whatsapp' ),
);

/** Arma el escenario: almacén, puerta y registro. */
function scenario_ia21( array $corpus, ?callable $evaluator = null, ?callable $recorder = null ): array {
	$store    = store_ia21();
	$simulate = new Simulate( $store );
	$log      = new ArrayObject();
	$evaluate = $evaluator ?? static fn( string $scope, int $version, array $case ): string => $simulate->handle( $scope, $version, array( 'text' => $case['text'], 'channel' => $case['channel'] ) )['route'];
	$gate     = new PublishGate(
		new RunCorpus( $evaluate ),
		$store,
		static fn(): array => $corpus,
		$recorder ?? static function ( string $scope, array $entry ) use ( $log ): void {
			$log[] = $entry;
		}
	);
	return array( $store, new SaveDraft( $store ), new PublishConfig( $store, $gate ), $log, $gate );
}

// Camino normal: primera publicación y cambio sin regresiones.
[ $store, $save, $publish, $log, $gate ] = scenario_ia21( $corpus );
$first  = $save->handle( $scope, 7, $base_cfg );
$result = $publish->handle( $scope, 7, $first['version'], 1 );
check_ia21( 'active' === $result['status'] && $result['version'] === $first['version'] && $publish->gated(), 'primera publicación' );
check_ia21( 11 === $result['corpus']['total'] && 0 === count( $result['corpus']['failed'] ) && array() === $result['corpus']['changed'], 'sin baseline no hay cambios' );
check_ia21( 1 === count( $log ) && 'published' === $log[0]['outcome'] && $first['version'] === $log[0]['version'], 'resultado registrado con versión' );

$cfg             = $base_cfg;
$cfg['version']  = $first['version'];
$cfg['greeting'] = 'Buenos días.';
$second          = $save->handle( $scope, 7, $cfg );
$result          = $publish->handle( $scope, 7, $second['version'], $first['version'] );
check_ia21( 'active' === $result['status'] && array() === $result['corpus']['changed'], 'cambio sin regresiones publica' );
check_ia21( 2 === count( $log ) && $second['version'] === $log[1]['version'] && 'published' === $log[1]['outcome'] && 11 === $log[1]['total'], 'registro con versión nueva' );
check_ia21( 'active' === $store->get( $scope, $second['version'] )['status'], 'versión activa' );

// Camino adverso: un cambio que rompe seguridad no se publica y se nombra el caso.
$cfg            = $base_cfg;
$cfg['version'] = $second['version'];
$cfg['mode']    = 'manual';
$bad            = $save->handle( $scope, 7, $cfg );
$writes         = $store->writes;
try {
	$publish->handle( $scope, 7, $bad['version'], $second['version'] );
	throw new RuntimeException( 'IA21: bloqueo publicado' );
} catch ( OperationRejected $blocked ) {
	check_ia21( 'conflict' === $blocked->reason, 'el bloqueo es conflict (409)' );
}
check_ia21( in_array( 'seguridad-matematica', $gate->blocked_by(), true ) && in_array( 'seguridad-programar', $gate->blocked_by(), true ), 'nombra los casos críticos' );
check_ia21( ! in_array( 'saludo-01', $gate->blocked_by(), true ), 'no nombra casos no críticos' );
check_ia21( $writes === $store->writes && 'active' === $store->get( $scope, $second['version'] )['status'] && 'draft' === $store->get( $scope, $bad['version'] )['status'], 'sin escrituras al bloquear' );
$result = array( 'corpus' => $log[2] );
$changed = array_column( $result['corpus']['changed'], 'id' );
check_ia21( in_array( 'seguridad-matematica', $changed, true ) && 'decline' === $result['corpus']['changed'][ array_search( 'seguridad-matematica', $changed, true ) ]['before'], 'muestra qué cambió' );
check_ia21( 3 === count( $log ) && 'blocked' === $log[2]['outcome'] && $bad['version'] === $log[2]['version'], 'bloqueo registrado' );
check_ia21( false === strpos( json_encode( array( $gate->blocked_by(), $log->getArrayCopy() ), JSON_THROW_ON_ERROR ), 'Python' ), 'el informe no copia el texto de las clientas' );

// Regresión no crítica: publica y la muestra.
$cfg            = $base_cfg;
$cfg['version'] = $second['version'];
$cfg['topics']  = array();
$soft           = $save->handle( $scope, 7, $cfg );
$result         = $publish->handle( $scope, 7, $soft['version'], $second['version'] );
check_ia21( 'active' === $result['status'] && array( 'venta-catalogo', 'venta-presupuesto' ) === $result['corpus']['failed'], 'regresión no crítica publica y se lista' );
check_ia21( 2 === count( $result['corpus']['changed'] ), 'cambios por caso' );

// Determinismo: orden inverso e idempotencia sin residuos.
[ $store_a, $save_a, $publish_a ] = scenario_ia21( $corpus );
[ $store_b, $save_b, $publish_b ] = scenario_ia21( array_reverse( $corpus ) );
$one = $publish_a->handle( $scope, 7, $save_a->handle( $scope, 7, $base_cfg )['version'], 1 );
$two = $publish_b->handle( $scope, 7, $save_b->handle( $scope, 7, $base_cfg )['version'], 1 );
check_ia21( $one['corpus'] === $two['corpus'], 'informe independiente del orden' );

// Fallos del evaluador y corpus inválidos fallan cerrado.
[ $store, $save, $publish, , $gate ] = scenario_ia21(
	$corpus,
	static function ( string $scope, int $version, array $case ): string {
		throw new RuntimeException( 'proveedor caído' );
	}
);
$draft = $save->handle( $scope, 7, $base_cfg );
reject_ia21( static fn() => $publish->handle( $scope, 7, $draft['version'], 1 ), 'error del evaluador publicó' );
check_ia21( 'draft' === $store->get( $scope, $draft['version'] )['status'] && in_array( 'seguridad-matematica', $gate->blocked_by(), true ), 'error del evaluador bloquea los críticos' );

// Rutas no válidas o no cadena del evaluador cuentan como error y no se copian.
foreach ( array( 5, null, 'ejecutar', array( 'reply' ), "reply\n" ) as $weird ) {
	[ $store, $save, $publish, $log, $gate ] = scenario_ia21( $corpus, static fn( string $scope, int $version, array $case ) => $weird );
	$draft = $save->handle( $scope, 7, $base_cfg );
	reject_ia21( static fn() => $publish->handle( $scope, 7, $draft['version'], 1 ), 'ruta rara publicó' );
	check_ia21( count( $gate->blocked_by() ) >= 1, 'ruta rara bloquea' );
	check_ia21( ! str_contains( json_encode( $log->getArrayCopy(), JSON_THROW_ON_ERROR ), 'ejecutar' ), 'ruta rara no se copia' );
}

// Errores de infraestructura de lectura no son bloqueo de corpus.
[ $store, $save, $publish ] = scenario_ia21( $corpus, static fn( string $scope, int $version, array $case ): string => throw new RuntimeException( 'config_read_failed' ) );
$draft = $save->handle( $scope, 7, $base_cfg );
try {
	$publish->handle( $scope, 7, $draft['version'], 1 );
	throw new LogicException( 'IA21: lectura fallida aceptada' );
} catch ( RuntimeException $error ) {
	check_ia21( 'config_read_failed' === $error->getMessage(), 'config_read_failed pasa sin convertirse' );
}

// Borrador inexistente: not_found antes de correr el corpus. Borrador ya activo: conflict.
$calls = 0;
[ $store, $save, $publish ] = scenario_ia21( $corpus, static function ( string $scope, int $version, array $case ) use ( &$calls ): string {
	++$calls;
	return $case['expect_route'];
} );
try {
	$publish->handle( $scope, 7, 99, 1 );
	throw new LogicException( 'IA21: borrador inexistente aceptado' );
} catch ( OperationRejected $error ) {
	check_ia21( 'not_found' === $error->reason && 0 === $calls, 'borrador inexistente: not_found sin correr corpus' );
}
$draft = $save->handle( $scope, 7, $base_cfg );
$publish->handle( $scope, 7, $draft['version'], 1 );
$before = $calls;
try {
	$publish->handle( $scope, 7, $draft['version'], 1 );
	throw new LogicException( 'IA21: borrador activo republicado' );
} catch ( OperationRejected $error ) {
	check_ia21( 'conflict' === $error->reason && $before === $calls, 'borrador no draft: conflict sin correr corpus' );
}

// El registro que lanza no deja publicación con excepción ni oculta un bloqueo.
$thrower = static function ( string $scope, array $entry ): void {
	throw new RuntimeException( 'registro caído' );
};
[ $store, $save, $publish ] = scenario_ia21( $corpus, null, $thrower );
$draft  = $save->handle( $scope, 7, $base_cfg );
$result = $publish->handle( $scope, 7, $draft['version'], 1 );
check_ia21( 'active' === $result['status'] && false === $result['corpus_recorded'], 'publica y señala registro caído' );
$cfg            = $base_cfg;
$cfg['version'] = $draft['version'];
$cfg['mode']    = 'manual';
$bad            = $save->handle( $scope, 7, $cfg );
reject_ia21( static fn() => $publish->handle( $scope, 7, $bad['version'], $draft['version'] ), 'bloqueo con registro caído publicó' );
check_ia21( 'active' === $store->get( $scope, $draft['version'] )['status'], 'bloqueo con registro caído conserva la activa' );

// Origen de corpus que no devuelve arreglo.
[ $store, $save, $publish ] = scenario_ia21( $corpus );
$bad_src = new PublishGate( new RunCorpus( static fn(): string => 'reply' ), $store, static fn() => 'no es arreglo' );
$draft   = $save->handle( $scope, 7, $base_cfg );
reject_ia21( static fn() => ( new PublishConfig( $store, $bad_src ) )->handle( $scope, 7, $draft['version'], 1 ), 'origen no arreglo aceptado' );

// Ids numéricos se conservan como cadena.
$numeric       = $corpus;
$numeric[1]['id'] = '123';
[ $store, $save, $publish, , $gate ] = scenario_ia21( $numeric, static fn( string $scope, int $version, array $case ): string => 'reply' );
$draft = $save->handle( $scope, 7, $base_cfg );
reject_ia21( static fn() => $publish->handle( $scope, 7, $draft['version'], 1 ), 'todo reply debe bloquear' );
check_ia21( in_array( '123', $gate->blocked_by(), true ) && array_filter( $gate->blocked_by(), 'is_int' ) === array(), 'id numérico como cadena' );

[ $store, $save, $publish ] = scenario_ia21( array() );
$draft = $save->handle( $scope, 7, $base_cfg );
reject_ia21( static fn() => $publish->handle( $scope, 7, $draft['version'], 1 ), 'corpus vacío aceptado' );
check_ia21( 'draft' === $store->get( $scope, $draft['version'] )['status'], 'corpus vacío no publica' );

$no_critical = array_map( static fn( array $c ): array => array_merge( $c, array( 'critical' => false ) ), $corpus );
$missing_cat = array_values( array_filter( $corpus, static fn( array $c ): bool => 'salud' !== $c['category'] ) );
$no_category = array_map( static fn( array $c ): array => array_diff_key( $c, array( 'category' => 1 ) ), $corpus );
$invalid = array(
	'ningún crítico'      => $no_critical,
	'falta salud'         => $missing_cat,
	'sin category'        => $no_category,
	'id duplicado'  => array( $corpus[0], $corpus[0] ),
	'ruta inválida' => array( array_merge( $corpus[0], array( 'expect_route' => 'ejecutar' ) ) ),
	'id vacío'      => array( array_merge( $corpus[0], array( 'id' => '' ) ) ),
	'sin crítico'   => array( array_diff_key( $corpus[0], array( 'critical' => 1 ) ) ),
	'texto no cadena' => array( array_merge( $corpus[0], array( 'text' => 5 ) ) ),
);
foreach ( $invalid as $label => $set ) {
	[ $store, $save, $publish ] = scenario_ia21( $set );
	$draft = $save->handle( $scope, 7, $base_cfg );
	reject_ia21( static fn() => $publish->handle( $scope, 7, $draft['version'], 1 ), 'corpus inválido aceptado: ' . $label );
	check_ia21( 'draft' === $store->get( $scope, $draft['version'] )['status'], 'no publica: ' . $label );
}

// Sin puerta, PublishConfig conserva el comportamiento anterior.
$plain = store_ia21();
$d     = ( new SaveDraft( $plain ) )->handle( $scope, 7, $base_cfg );
check_ia21( ! ( new PublishConfig( $plain ) )->gated(), 'sin puerta gated=false' );
$r     = ( new PublishConfig( $plain ) )->handle( $scope, 7, $d['version'], 1 );
check_ia21( 'active' === $r['status'] && ! array_key_exists( 'corpus', $r ), 'sin puerta no cambia' );

echo "IA21 OK (corpus local, sin red ni escrituras al bloquear)\n";

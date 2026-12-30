<?php
/**
 * Pruebas autónomas de contratos y dependencias.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Data\Job;
use BSC\Chat\Ports\AuditStore;
use BSC\Chat\Ports\UnitOfWork;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	http_response_code( 404 );
	exit;
}

$root = dirname( __DIR__, 2 );
foreach ( array( 'Application/Data/Actor', 'Application/Data/Job', 'Application/Data/Change', 'Ports/AuditStore', 'Ports/UnitOfWork' ) as $file ) {
	require_once $root . '/src/' . $file . '.php';
}

function check_f03( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function rejects_f03( callable $operation ): void {
	try {
		$operation();
	} catch ( InvalidArgumentException $error ) {
		return;
	}
	throw new RuntimeException( 'Se esperaba InvalidArgumentException' );
}

try {
	$inspect = require $root . '/tests/architecture/edges.php';
	foreach ( array( 'Domain', 'Application', 'Ports' ) as $layer ) {
		$directory = $root . '/src/' . $layer;
		if ( ! is_dir( $directory ) ) {
			continue;
		}
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$errors = $inspect( file_get_contents( $file->getPathname() ), $layer );
				check_f03( array() === $errors, $file->getPathname() . ': ' . implode( ', ', $errors ) );
			}
		}
	}
	check_f03( array() !== $inspect( '<?php use BSC\Chat\Infrastructure\Db; ', 'Application' ), 'Import exterior permitido' );
	check_f03( array() !== $inspect( '<?php new \wpdb();', 'Domain' ), 'wpdb permitido' );
	check_f03( array() !== $inspect( '<?php new \WC_Order();', 'Domain' ), 'WC_Order permitido' );
	check_f03( array() === $inspect( '<?php /* use BSC\Chat\Infrastructure\Db; */ $s = "wpdb WC_Order";', 'Domain' ), 'Falso positivo en texto' );

	check_f03( array() !== $inspect( '<?php get_option("x");', 'Domain' ), 'get_option permitido' );
	check_f03( array() !== $inspect( '<?php wp_remote_get("x");', 'Domain' ), 'wp_ permitido' );
	check_f03( array() === $inspect( '<?php strlen("x"); \count(array());', 'Domain' ), 'Función nativa rechazada' );

	check_f03( array() !== $inspect( '<?php use BSC\Chat\Infrastructure\AI\DeepSeekClassifier as Provider;', 'Ports' ), 'Alias exterior permitido' );
	check_f03( array() !== $inspect( '<?php use BSC\Chat\Application\Data\Actor;', 'Domain' ), 'Dependencia circular permitida' );
	check_f03( array() === $inspect( '<?php use BSC\Chat\Domain\Inbox\{Message, Delivery};', 'Application' ), 'Importación agrupada del dominio rechazada' );
	check_f03( array() !== $inspect( '<?php use BSC\Chat\{Domain\Inbox\Message, Infrastructure\Db\EventStore};', 'Application' ), 'Importación agrupada exterior permitida' );

	check_f03( array() !== $inspect( '<?php use BSC\Chat\Application\Sales\Checkout;', 'Ports' ), 'Un puerto depende de un caso de uso' );
	check_f03( array() === $inspect( '<?php use BSC\Chat\Application\Data\Change;', 'Ports' ), 'Un puerto debe poder usar datos de aplicación' );
	check_f03( array() !== $inspect( '<?php new \WooCommerce();', 'Application' ), 'WooCommerce permitido' );

	$now = new DateTimeImmutable( '2026-01-01T00:00:00Z' );
	$actor = new Actor( 1, 2, array( 'read' ) );
	$job = new Job( 'job', 'dedupe', 'process', 'ref', $now, 'thread', null, 3, 7 );
	check_f03( 3 === $job->generation && 7 === $job->version, 'Versión y generación' );
	rejects_f03( static fn() => new Job( '', 'key', 'process', 'ref', $now ) );
	rejects_f03( static fn() => new Change( 0, 'thread', 1, $now ) );
	rejects_f03( static fn() => new Actor( 1, 0, array() ) );

	$store = new class implements AuditStore {
		/** @var list<Change> */
		public array $changes = array();
		public function append( Change $change ): void {
			$this->changes[] = $change;
		}
	};
	$uow = new class( $store ) implements UnitOfWork {
		public function __construct( private object $store ) {}
		public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}
	public function run( callable $operation ): mixed {
			$before = $this->store->changes;
			try {
				return $operation();
			} catch ( Throwable $error ) {
				$this->store->changes = $before;
				throw $error;
			}
		}
	};
	$useCase = static function ( bool $fail ) use ( $uow, $store, $actor, $now ): int {
		return $uow->run(
			static function () use ( $fail, $store, $actor, $now ): int {
				$store->append( new Change( $actor->team_id, 'thread', 1, $now, 'thread', 'thread', $actor->id ) );
				if ( $fail ) {
					throw new DomainException( 'synthetic_failure' );
				}
				return 1;
			}
		);
	};
	check_f03( 1 === $useCase( false ) && 1 === count( $store->changes ), 'Confirmación' );
	try {
		$useCase( true );
		throw new RuntimeException( 'Falta error de operación' );
	} catch ( DomainException $error ) {
		check_f03( 1 === count( $store->changes ), 'Reversión' );
	}
	echo "F03 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}

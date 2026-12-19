<?php
/**
 * Apartado de showroom: reglas de aplicación y carrera real sobre MySQL desechable.
 *
 * Parte A: reglas con un almacén en memoria. Parte B: ShowroomStock contra MySQL real,
 * con dobles de BSC_Stock y BSC_DB_Lock que replican su UPDATE condicional, GET_LOCK y
 * transacciones, y procesos hijo con conexiones propias para la carrera.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Sales\ReserveForPickup;
use BSC\Chat\Infrastructure\Store\ShowroomStock;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			require_once __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';
require_once __DIR__ . '/../../src/Application/Sales/ReserveForPickup.php';

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function neg10_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Espera un rechazo de negocio con un motivo exacto.
 *
 * @param callable $call Operación.
 * @param string   $reason Motivo esperado.
 */
function neg10_reject( callable $call, string $reason ): void {
	try {
		$call();
	} catch ( OperationRejected $error ) {
		neg10_check( $reason === $error->reason, "Motivo inesperado: {$error->reason}, se esperaba {$reason}" );
		return;
	}
	throw new RuntimeException( "Se esperaba rechazo {$reason}" );
}

/** Almacén en memoria con la misma semántica atómica que el real. */
final class Neg10MemoryLedger {
	public int $showroom = 0;
	public int $online   = 7;
	public int $calls    = 0;
	public bool $listed  = true;
	public bool $limit   = false;
	/** @var array<string,array{customer:int,product:int,variant:string,qty:int,expires:int,state:string}> */
	public array $rows = array();
	/** @var array<string,int> Hilo a clienta verificada. */
	public array $verified = array(
		'00000000-0000-4000-8000-000000000001' => 42,
		'00000000-0000-4000-8000-000000000003' => 43,
	);
	private int $seq = 0;

	public function verified_customer( string $thread, int $team ): ?int {
		++$this->calls;
		return 4 === $team ? ( $this->verified[ $thread ] ?? null ) : null;
	}

	public function showroom_units( int $product_id, string $variant_key ): ?int {
		++$this->calls;
		return $this->listed ? $this->showroom : null;
	}

	/** @return int Apartados activos. */
	public function active_count(): int {
		return count( array_filter( $this->rows, static fn( array $r ): bool => 'active' === $r['state'] ) );
	}

	public function active_for( int $customer, int $product, string $variant ): ?array {
		++$this->calls;
		foreach ( $this->rows as $id => $row ) {
			if ( 'active' === $row['state'] && $row['customer'] === $customer && $row['product'] === $product && $row['variant'] === $variant ) {
				return array( 'id' => $id, 'expires_at' => $row['expires'], 'quantity' => $row['qty'] );
			}
		}
		return null;
	}

	public function reserve( int $customer, int $product_id, string $variant_key, int $quantity, int $now, int $expires_at ): array {
		++$this->calls;
		$none = array( 'id' => '', 'expires_at' => 0, 'quantity' => 0 );
		$mine = $this->active_for( $customer, $product_id, $variant_key );
		if ( null !== $mine ) {
			return array( 'state' => 'already_reserved' ) + $mine;
		}
		if ( $this->limit ) {
			return array( 'state' => 'limit' ) + $none;
		}
		if ( ! $this->listed || $this->showroom < $quantity ) {
			return array( 'state' => 'sold_out' ) + $none;
		}
		$this->showroom -= $quantity;
		$id              = sprintf( '00000000-0000-4000-8000-%012d', ++$this->seq );
		$this->rows[ $id ] = array( 'customer' => $customer, 'product' => $product_id, 'variant' => $variant_key, 'qty' => $quantity, 'expires' => $expires_at, 'state' => 'active' );
		return array( 'state' => 'reserved', 'id' => $id, 'expires_at' => $expires_at, 'quantity' => $quantity );
	}

	public function release_due( int $now, int $limit ): int {
		++$this->calls;
		$count = 0;
		foreach ( $this->rows as $id => $row ) {
			if ( 'active' === $row['state'] && $row['expires'] <= $now && $count < $limit ) {
				$this->showroom += $row['qty'];
				$this->rows[ $id ]['state'] = 'released';
				++$count;
			}
		}
		return $count;
	}

	public function close( string $id, string $mode, int $now, ?int $customer ): string {
		++$this->calls;
		if ( ! isset( $this->rows[ $id ] ) || ( null !== $customer && $this->rows[ $id ]['customer'] !== $customer ) ) {
			return 'not_found';
		}
		if ( 'active' !== $this->rows[ $id ]['state'] ) {
			return $mode === $this->rows[ $id ]['state'] ? $mode : 'not_active';
		}
		$this->rows[ $id ]['state'] = $mode;
		if ( 'cancelled' === $mode ) {
			$this->showroom += $this->rows[ $id ]['qty'];
		}
		return $mode;
	}
}

/** Parte A: reglas de aplicación. */
function neg10_rules(): void {
	$thread = '00000000-0000-4000-8000-000000000001';
	$base   = new DateTimeImmutable( '2026-06-01T15:00:00Z' );
	for ( $round = 0; $round < 2; ++$round ) {
		$ledger  = new Neg10MemoryLedger();
		$ledger->showroom = 1;
		$clock   = new FixedClock( $base );
		$enabled = true;
		$use     = new ReserveForPickup( $clock, static function () use ( &$enabled ): bool { return $enabled; }, $ledger->verified_customer( ... ), $ledger->showroom_units( ... ), $ledger->reserve( ... ), $ledger->release_due( ... ), $ledger->active_for( ... ), $ledger->close( ... ) );
		$until   = $base->modify( '+3 hours' );

		neg10_check( array( 'state' => 'in_showroom', 'units' => 1 ) === $use->availability( 9 ), 'Existencia visible' );
		$done = $use->reserve( $thread, 4, 9, null, 1, $until );
		neg10_check( 'reserved' === $done['state'] && $until->getTimestamp() === $done['expires_at'] && 1 === $done['quantity'] && 0 === $ledger->showroom, 'Apartado normal descuenta showroom' );
		// Hallazgo 2: quien ya tiene la última unidad la sigue viendo apartada, no «envío».
		$mine = $use->availability( 9, null, $thread, 4 );
		neg10_check( 'reserved' === $mine['state'] && $done['reservation_id'] === $mine['reservation_id'] && $until->getTimestamp() === $mine['expires_at'], 'La dueña ve su apartado' );
		neg10_check( 'offer_shipping' === $use->availability( 9, null, '00000000-0000-4000-8000-000000000003', 4 )['state'], 'Otra clienta ve envío' );
		neg10_check( 7 === $ledger->online, 'No toca la tienda en línea' );

		// Repetición idempotente de la última unidad: devuelve el original, con el mismo vencimiento, sin descontar.
		$again = $use->reserve( $thread, 4, 9, null, 1, $until->modify( '+1 hour' ) );
		neg10_check( 'reserved' === $again['state'] && $done['reservation_id'] === $again['reservation_id'] && $done['expires_at'] === $again['expires_at'] && 0 === $ledger->showroom && 1 === $ledger->active_count(), 'Repetición devuelve el apartado original' );
		// Otra variante del mismo producto es otro apartado.
		$ledger->showroom = 5;
		neg10_check( 'reserved' === $use->reserve( $thread, 4, 9, 'azul-m', 2, $until )['state'] && 3 === $ledger->showroom, 'Variante distinta' );
		// Límite por clienta.
		$ledger->limit = true;
		neg10_reject( static fn() => $use->reserve( $thread, 4, 15, null, 1, $until ), 'limit_exceeded' );
		$ledger->limit = false;

		// Sin existencia: se ofrece el envío y no se escribe.
		$ledger->showroom = 0;
		$writes           = count( $ledger->rows );
		neg10_check( 'offer_shipping' === $use->reserve( $thread, 4, 11, null, 1, $until )['state'] && $writes === count( $ledger->rows ), 'Sin existencia ofrece envío' );
		neg10_check( array( 'state' => 'offer_shipping', 'units' => 0 ) === $use->availability( 11 ), 'Disponibilidad sin existencia' );
		$ledger->showroom = 1;
		neg10_check( 'offer_shipping' === $use->reserve( $thread, 4, 12, null, 2, $until )['state'] && 1 === $ledger->showroom, 'Pedir más de lo que hay no deja negativo' );
		$ledger->listed = false;
		neg10_check( 'offer_shipping' === $use->availability( 9 )['state'], 'Producto fuera del showroom' );
		$ledger->listed = true;

		// Entradas adversas.
		neg10_reject( static fn() => $use->reserve( $thread, 4, 13, null, 3, $until ), 'limit_exceeded' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 13, null, 0, $until ), 'invalid_request' );
		neg10_reject( static fn() => $use->reserve( 'no-uuid', 4, 13, null, 1, $until ), 'invalid_request' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 0, null, 1, $until ), 'invalid_request' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 13, "x'; DROP", 1, $until ), 'invalid_request' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 13, null, 1, $base ), 'invalid_request' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 13, null, 1, $base->modify( '+49 hours' ) ), 'invalid_request' );
		neg10_check( 'reserved' === $use->reserve( $thread, 4, 13, null, 1, $base->modify( '+48 hours' ) )['state'], 'Tope exacto de 48 horas' );

		// Identidad: otro equipo o hilo sin verificar no aparta y no consulta stock.
		$ledger->showroom = 3;
		$before           = count( $ledger->rows );
		neg10_reject( static fn() => $use->reserve( $thread, 5, 14, null, 1, $until ), 'identity_required' );
		neg10_reject( static fn() => $use->reserve( '00000000-0000-4000-8000-000000000002', 4, 14, null, 1, $until ), 'identity_required' );
		neg10_check( 3 === $ledger->showroom && $before === count( $ledger->rows ), 'Sin identidad no hay apartado' );

		// Vencimiento: libera en el instante exacto y es idempotente.
		$ledger->rows     = array();
		$ledger->showroom = 1;
		$use->reserve( $thread, 4, 20, null, 1, $until );
		neg10_check( 0 === $ledger->showroom, 'Apartada' );
		$clock->set( $until->modify( '-1 second' ) );
		neg10_check( 0 === $use->expire() && 0 === $ledger->showroom, 'Antes de la hora no libera' );
		$clock->set( $until );
		neg10_check( 1 === $use->expire() && 1 === $ledger->showroom, 'Vencido libera la unidad' );
		neg10_check( 0 === $use->expire() && 1 === $ledger->showroom, 'Liberar de nuevo no suma otra unidad' );
		neg10_check( 'reserved' === $use->reserve( $thread, 4, 20, null, 1, $until->modify( '+1 hour' ) )['state'], 'Tras vencer se puede apartar otra vez' );

		// Hallazgo 3: recoger no devuelve stock; cancelar lo devuelve una vez; ambos idempotentes.
		$clock->set( $base );
		$ledger->rows     = array();
		$ledger->showroom = 2;
		$first            = $use->reserve( $thread, 4, 30, null, 1, $until );
		$second           = $use->reserve( $thread, 4, 31, null, 1, $until );
		neg10_check( 0 === $ledger->showroom, 'Dos apartados' );
		neg10_check( 'collected' === $use->collect( $first['reservation_id'] ) && 'collected' === $use->collect( $first['reservation_id'] ) && 0 === $ledger->showroom, 'Recoger no devuelve stock y se repite sin efecto' );
		$clock->set( $until );
		neg10_check( 1 === $use->expire() && 1 === $ledger->showroom, 'El vencimiento solo libera el no recogido' );
		neg10_reject( static fn() => $use->collect( $second['reservation_id'] ), 'not_active' );
		neg10_reject( static fn() => $use->cancel( $thread, 4, $first['reservation_id'] ), 'not_active' );
		$clock->set( $base );
		$third = $use->reserve( $thread, 4, 32, null, 1, $until );
		neg10_reject( static fn() => $use->cancel( '00000000-0000-4000-8000-000000000003', 4, $third['reservation_id'] ), 'not_found' );
		neg10_reject( static fn() => $use->cancel( $thread, 5, $third['reservation_id'] ), 'identity_required' );
		neg10_reject( static fn() => $use->cancel( $thread, 4, 'no-uuid' ), 'invalid_request' );
		neg10_reject( static fn() => $use->collect( '00000000-0000-4000-8000-0000000000ff' ), 'not_found' );
		$stock = $ledger->showroom;
		neg10_check( 'cancelled' === $use->cancel( $thread, 4, $third['reservation_id'] ) && $stock + 1 === $ledger->showroom, 'Cancelar libera la unidad' );
		neg10_check( 'cancelled' === $use->cancel( $thread, 4, $third['reservation_id'] ) && $stock + 1 === $ledger->showroom, 'Cancelar dos veces libera una sola' );
		neg10_reject( static fn() => $use->collect( $third['reservation_id'] ), 'not_active' );

		// Módulo apagado: ninguna lectura ni escritura llega al almacén.
		$enabled = false;
		$calls   = $ledger->calls;
		neg10_reject( static fn() => $use->availability( 9 ), 'unavailable' );
		neg10_reject( static fn() => $use->reserve( $thread, 4, 9, null, 1, $until ), 'unavailable' );
		neg10_reject( static fn() => $use->expire(), 'unavailable' );
		neg10_reject( static fn() => $use->collect( $first['reservation_id'] ), 'unavailable' );
		neg10_reject( static fn() => $use->cancel( $thread, 4, $first['reservation_id'] ), 'unavailable' );
		neg10_check( $calls === $ledger->calls, 'Módulo apagado no toca el almacén' );
	}
}

/** Doble de WP_Error con lo que usa BSC_Stock. */
class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
}
/** Detecta WP_Error. */
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
/** Estado de publicación sintético. */
function get_post_status( int $id ): string|false { return $id < 900 ? 'publish' : false; }

/** Superficie de wpdb respaldada por MySQL real. Registra las escrituras. */
final class Neg10Db {
	public string $last_error = '';
	/** @var list<string> */
	public array $writes = array();
	public function __construct( public mysqli $c, public string $prefix ) {}
	public function prepare( string $sql, mixed ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->c->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}
	public function query( string $sql ): int|bool {
		$r                = $this->c->query( $sql );
		$this->last_error = $this->c->error;
		if ( false === $r ) {
			return false;
		}
		if ( preg_match( '/^(INSERT|UPDATE|DELETE)\b/i', $sql ) ) {
			$this->writes[] = $sql;
			return $this->c->affected_rows;
		}
		return true;
	}
	/** @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->c->query( $sql );
		$this->last_error = $this->c->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = 'OBJECT' ): array|object|null {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? ( ARRAY_A === $format ? $rows[0] : (object) $rows[0] ) : null;
	}
	public function get_var( string $sql ): ?string {
		$rows = $this->get_results( $sql );
		return isset( $rows[0] ) ? (string) reset( $rows[0] ) : null;
	}
}
class_alias( Neg10Db::class, 'wpdb' );

/** Replica BSC_DB_Lock + BSC_Stock: GET_LOCK por producto, transacción con savepoints y UPDATE condicional. */
final class BSC_Stock {
	private static int $depth = 0;
	private static array $held = array();

	private static function db(): Neg10Db { return $GLOBALS['wpdb']; }
	private static function key( string $type, string $variant = '' ): string { return ( '' === $variant ? '' : "v:{$variant}:" ) . '_stock_' . $type; }
	private static function read( int $id, string $key ): int {
		$db = self::db();
		return (int) $db->get_var( $db->prepare( "SELECT meta_value FROM `{$db->prefix}pm` WHERE post_id=%d AND meta_key=%s", $id, $key ) );
	}
	public static function has_dual_stock( int $id ): bool { return true; }
	/** Como el real: con matriz suma las variantes y no mira el meta del padre. */
	public static function get_stock( int $id ): array {
		if ( bsc_product_has_saved_variant_matrix( $id ) ) {
			$db  = self::db();
			$sum = (int) $db->get_var( $db->prepare( "SELECT COALESCE(SUM(CAST(meta_value AS SIGNED)),0) FROM `{$db->prefix}pm` WHERE post_id=%d AND meta_key LIKE 'v:%%:_stock_tienda'", $id ) );
			return array( 'bodega' => 0, 'tienda' => $sum, 'envio_tipo' => 'bodega' );
		}
		return array( 'bodega' => self::read( $id, '_stock_bodega' ), 'tienda' => self::read( $id, '_stock_tienda' ), 'envio_tipo' => 'bodega' );
	}
	public static function get_variant_stock( int $id, string $variant ): array {
		return array( 'bodega' => 0, 'tienda' => self::read( $id, self::key( 'tienda', $variant ) ) );
	}
	public static function with_product_lock( int $id, callable $callback ) {
		$db   = self::db();
		$name = 'neg10:' . $db->prefix . $id;
		if ( ! isset( self::$held[ $name ] ) ) {
			if ( '1' !== $db->get_var( $db->prepare( 'SELECT GET_LOCK(%s, 10)', $name ) ) ) {
				return new WP_Error( 'bsc_lock_timeout' );
			}
			self::$held[ $name ] = 0;
		}
		++self::$held[ $name ];
		try {
			$depth = self::$depth++;
			$sp    = 'sp' . $depth;
			$db->query( $depth ? "SAVEPOINT {$sp}" : 'START TRANSACTION' );
			try {
				$result = $callback();
				if ( $result instanceof WP_Error ) {
					$db->query( $depth ? "ROLLBACK TO SAVEPOINT {$sp}" : 'ROLLBACK' );
					return $result;
				}
				$db->query( $depth ? "RELEASE SAVEPOINT {$sp}" : 'COMMIT' );
				return $result;
			} catch ( Throwable $e ) {
				$db->query( $depth ? "ROLLBACK TO SAVEPOINT {$sp}" : 'ROLLBACK' );
				throw $e;
			} finally {
				--self::$depth;
			}
		} finally {
			if ( 0 === --self::$held[ $name ] ) {
				unset( self::$held[ $name ] );
				$db->get_var( $db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
	}
	public static function adjust_strict( int $id, string $type, int $delta, string $reason = '' ) {
		return self::with_product_lock( $id, static fn() => self::adjust( $id, self::key( $type ), $delta ) );
	}
	public static function adjust_variant_stock_strict( int $id, string $variant, string $type, int $delta, string $reason = '' ) {
		return self::with_product_lock( $id, static fn() => self::adjust( $id, self::key( $type, $variant ), $delta ) );
	}
	private static function adjust( int $id, string $key, int $delta ) {
		$db = self::db();
		if ( 0 === (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$db->prefix}pm` WHERE post_id=%d AND meta_key=%s", $id, $key ) ) && str_starts_with( $key, 'v:' ) ) {
			return new WP_Error( 'bsc_variant_stock_missing' );
		}
		if ( $delta > 0 && self::read( $id, '_boom' ) > 0 ) {
			return new WP_Error( 'bsc_boom' );
		}
		$n  = $delta < 0
			? $db->query( $db->prepare( "UPDATE `{$db->prefix}pm` SET meta_value = CAST(meta_value AS SIGNED) + %d WHERE post_id = %d AND meta_key = %s AND CAST(meta_value AS SIGNED) >= %d", $delta, $id, $key, abs( $delta ) ) )
			: $db->query( $db->prepare( "UPDATE `{$db->prefix}pm` SET meta_value = CAST(meta_value AS SIGNED) + %d WHERE post_id = %d AND meta_key = %s", $delta, $id, $key ) );
		return 1 === $n ? self::read( $id, $key ) : new WP_Error( 'bsc_stock_shortage' );
	}
}

/** Producto con matriz de variantes: la marca el meta `_matrix`. */
function bsc_product_has_saved_variant_matrix( int $id ): bool {
	$db = $GLOBALS['wpdb'];
	return 1 === (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$db->prefix}pm` WHERE post_id=%d AND meta_key='_matrix'", $id ) );
}

/**
 * Abre una conexión a la base desechable autorizada.
 *
 * @param string $prefix Prefijo exclusivo.
 */
function neg10_connect( string $prefix ): Neg10Db {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass
		|| ! preg_match( '/^t[0-9a-f]{10}_$/D', $prefix ) ) {
		fwrite( STDERR, "NEG10 requiere la configuración MySQL desechable autorizada.\n" );
		exit( 1 );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$c = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	if ( ! $c instanceof mysqli ) {
		fwrite( STDERR, "NEG10 no pudo conectar.\n" );
		exit( 1 );
	}
	$c->query( "SET time_zone = '+00:00'" );
	return new Neg10Db( $c, $prefix );
}

/**
 * Fija el stock sintético de un producto.
 *
 * @param Neg10Db $db Conexión.
 * @param int     $id Producto.
 * @param array<string,int> $meta Claves y valores.
 */
function neg10_seed( Neg10Db $db, int $id, array $meta ): void {
	foreach ( $meta as $key => $value ) {
		$db->query( $db->prepare( "REPLACE INTO `{$db->prefix}pm` (post_id,meta_key,meta_value) VALUES (%d,%s,%d)", $id, $key, $value ) );
	}
}

/**
 * Lanza hijos con conexión propia, los sincroniza y recoge sus resultados.
 *
 * @param string       $prefix Prefijo.
 * @param list<string> $args Argumentos de cada hijo, separados por coma.
 * @return list<string> Salida de cada hijo.
 */
function neg10_race( string $prefix, array $args ): array {
	$procs = array();
	foreach ( $args as $arg ) {
		// El error del hijo va a un archivo: leer una tubería de error bloquea en Windows.
		$log = (string) tempnam( sys_get_temp_dir(), 'neg10c' );
		$p   = proc_open( array( PHP_BINARY, __FILE__, '--child', $prefix, ...explode( ',', $arg ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $log, 'w' ) ), $pipes );
		$ready = is_resource( $p ) ? fgets( $pipes[1] ) : false;
		if ( "READY\n" !== $ready ) {
			$detail = trim( (string) file_get_contents( $log ) );
			unlink( $log );
			throw new RuntimeException( 'Hijo no preparado: ' . ( '' === $detail ? 'sin salida de error' : $detail ) );
		}
		$procs[] = array( $p, $pipes, $log );
	}
	foreach ( $procs as [ , $pipes ] ) {
		fwrite( $pipes[0], "GO\n" );
		fflush( $pipes[0] );
	}
	$out = array();
	foreach ( $procs as [ $p, $pipes, $log ] ) {
		$out[] = trim( (string) fgets( $pipes[1] ) );
		foreach ( $pipes as $pipe ) {
			fclose( $pipe );
		}
		$code   = proc_close( $p );
		$errors = trim( (string) file_get_contents( $log ) );
		unlink( $log );
		neg10_check( 0 === $code, 'Hijo con error: ' . $errors );
	}
	return $out;
}

/** Parte B: ShowroomStock sobre MySQL. */
function neg10_database( string $prefix ): void {
	$db                 = neg10_connect( $prefix );
	$GLOBALS['wpdb']    = $db;
	$tables             = require __DIR__ . '/../../migrations/001_tables.php';
	$replace            = array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' );
	neg10_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Prefijo ocupado' );
	try {
		foreach ( array( 'identities', 'threads' ) as $table ) {
			neg10_check( true === $db->query( strtr( $tables[ $table ], $replace ) ), 'Tabla del chat' );
		}
		// El DDL sale de la migración real, no de una copia en la prueba.
		$pickup_ddl = require __DIR__ . '/../../migrations/009_pickups.php';
		neg10_check( true === $db->query( strtr( $pickup_ddl['pickups'], $replace ) ), 'Tabla de apartados' );
		neg10_check( true === $db->query( "CREATE TABLE {$prefix}pm (post_id BIGINT NOT NULL, meta_key VARCHAR(80) NOT NULL, meta_value VARCHAR(40) NOT NULL, PRIMARY KEY (post_id,meta_key)) ENGINE=InnoDB" ), 'Tabla de stock' );
		$pickups = "{$prefix}bsc_chat_pickups";
		$store   = new ShowroomStock( $db );
		$now     = 1_800_000_000;
		$active  = static fn( int $product ): int => (int) $db->get_var( "SELECT COUNT(*) FROM `{$pickups}` WHERE product_id={$product} AND active=1" );
		$tienda  = static fn( int $product ): int => BSC_Stock::get_stock( $product )['tienda'];
		$bodega  = static fn( int $product ): int => BSC_Stock::get_stock( $product )['bodega'];

		// Identidad: solo verificada, del equipo, con fecha no futura.
		$thread = '00000000-0000-4000-8000-0000000000a1';
		foreach ( array( 'ok' => array( 7, "'2026-01-01 00:00:00'" ), 'no' => array( 0, 'NULL' ), 'fut' => array( 8, "'2999-01-01 00:00:00'" ) ) as $name => [ $customer, $verified ] ) {
			$identity = '00000000-0000-4000-8000-0000000001' . ( 'ok' === $name ? '01' : ( 'no' === $name ? '02' : '03' ) );
			$cust     = 0 === $customer ? 'NULL' : (string) $customer;
			$id       = 'ok' === $name ? $thread : ( 'no' === $name ? '00000000-0000-4000-8000-0000000000a2' : '00000000-0000-4000-8000-0000000000a3' );
			neg10_check( 1 === $db->query( "INSERT INTO {$prefix}bsc_chat_identities (id,channel,account_key,subject_key,profile_cipher,customer_id,verified_at,created_at) VALUES ('{$identity}','wa',UNHEX(SHA2('a{$name}',256)),UNHEX(SHA2('s{$name}',256)),'x',{$cust},{$verified},NOW(6))" ), 'Identidad' );
			neg10_check( 1 === $db->query( "INSERT INTO {$prefix}bsc_chat_threads (id,identity_id,team_id,state,last_activity_at) VALUES ('{$id}','{$identity}',4,'open',NOW(6))" ), 'Hilo' );
		}
		neg10_check( 7 === $store->verified_customer( $thread, 4 ), 'Identidad verificada' );
		neg10_check( null === $store->verified_customer( $thread, 5 ), 'Otro equipo' );
		neg10_check( null === $store->verified_customer( '00000000-0000-4000-8000-0000000000a2', 4 ), 'Sin verificar' );
		neg10_check( null === $store->verified_customer( '00000000-0000-4000-8000-0000000000a3', 4 ), 'Verificación futura' );
		neg10_check( null === $store->verified_customer( "x' OR '1'='1", 4 ), 'Hilo inválido' );

		// Normal: descuenta solo la tienda (showroom); la bodega (en línea) no se escribe.
		neg10_seed( $db, 1, array( '_stock_tienda' => 3, '_stock_bodega' => 9 ) );
		neg10_check( 3 === $store->showroom_units( 1, '' ) && null === $store->showroom_units( 999, '' ), 'Lectura de showroom y producto no publicado' );
		$db->writes = array();
		$first      = $store->reserve( 7, 1, '', 2, $now, $now + 600 );
		neg10_check( 'reserved' === $first['state'] && 1 === $tienda( 1 ) && 9 === $bodega( 1 ) && 1 === $active( 1 ), 'Apartado descuenta tienda' );
		neg10_check( array() === array_filter( $db->writes, static fn( string $q ): bool => str_contains( $q, 'bodega' ) ), 'Ninguna escritura toca la bodega' );
		// Duplicado de la misma clienta y producto.
		$dup = $store->reserve( 7, 1, '', 1, $now + 5, $now + 900 );
		neg10_check( 'already_reserved' === $dup['state'] && $first['id'] === $dup['id'] && $now + 600 === $dup['expires_at'] && 2 === $dup['quantity'] && 1 === $tienda( 1 ) && 1 === $active( 1 ), 'Repetición devuelve el original sin descontar' );
		// Adverso: más que el stock. No negativo y sin registro huérfano.
		neg10_check( 'sold_out' === $store->reserve( 8, 1, '', 2, $now, $now + 600 )['state'] && 1 === $tienda( 1 ) && 1 === $active( 1 ), 'Pedir más que el stock revierte el registro' );
		neg10_seed( $db, 2, array( '_stock_tienda' => 0, '_stock_bodega' => 5 ) );
		neg10_check( 'sold_out' === $store->reserve( 7, 2, '', 1, $now, $now + 600 )['state'] && 0 === $tienda( 2 ) && 5 === $bodega( 2 ), 'Sin showroom no apartó con bodega' );
		// Hallazgo 4: con matriz de variantes se exige variante y se descuenta la variante, no el padre.
		neg10_seed( $db, 3, array( '_matrix' => 1, '_stock_tienda' => 99, 'v:azul-m:_stock_tienda' => 1, 'v:rojo-s:_stock_tienda' => 4 ) );
		neg10_reject( static fn() => $store->showroom_units( 3, '' ), 'invalid_request' );
		neg10_reject( static fn() => $store->reserve( 7, 3, '', 1, $now, $now + 600 ), 'invalid_request' );
		neg10_check( 0 === $active( 3 ) && 1 === BSC_Stock::get_variant_stock( 3, 'azul-m' )['tienda'] && 5 === $tienda( 3 ), 'Sin variante no escribe y el padre se ignora' );
		neg10_check( null === $store->showroom_units( 1, 'azul-m' ), 'Variante en producto sin matriz' );
		neg10_check( 1 === $store->showroom_units( 3, 'azul-m' ) && 'reserved' === $store->reserve( 7, 3, 'azul-m', 1, $now, $now + 600 )['state'] && 0 === $store->showroom_units( 3, 'azul-m' ), 'Variante' );
		neg10_check( 4 === $store->showroom_units( 3, 'rojo-s' ) && 4 === $tienda( 3 ) && '99' === $db->get_var( "SELECT meta_value FROM `{$db->prefix}pm` WHERE post_id=3 AND meta_key='_stock_tienda'" ), 'El meta del padre no se toca' );

		// Vencimiento e idempotencia.
		neg10_check( 0 === $store->release_due( $now + 599, 10 ) && 1 === $tienda( 1 ), 'Aún no vence' );
		neg10_check( 2 === $store->release_due( $now + 600, 10 ) && 1 === $store->showroom_units( 3, 'azul-m' ), 'Vencidos devueltos, variante incluida' );
		neg10_check( 3 === $tienda( 1 ) && 0 === $active( 1 ) && '1' === $db->get_var( "SELECT COUNT(*) FROM `{$pickups}` WHERE state='released' AND product_id=1" ), 'Vencido libera' );
		neg10_check( 0 === $store->release_due( $now + 9999, 10 ) && 3 === $tienda( 1 ), 'Liberar de nuevo no suma' );
		// Hallazgo 5: enfriamiento tras un vencimiento sin recoger.
		neg10_check( 'limit' === $store->reserve( 7, 1, '', 1, $now + 700, $now + 1300 )['state'] && 3 === $tienda( 1 ), 'Enfriamiento tras vencer sin recoger' );
		$after = $now + 600 + 86400;
		neg10_check( 'reserved' === $store->reserve( 7, 1, '', 1, $after, $after + 600 )['state'], 'Pasado el enfriamiento se puede apartar otra vez' );
		// Límite de apartados activos por clienta (3 por defecto).
		foreach ( array( 20, 21, 22, 23 ) as $product ) {
			neg10_seed( $db, $product, array( '_stock_tienda' => 5 ) );
		}
		$states = array();
		foreach ( array( 20, 21, 22, 23 ) as $product ) {
			$states[] = $store->reserve( 9, $product, '', 1, $now, $now + 600 )['state'];
		}
		neg10_check( array( 'reserved', 'reserved', 'reserved', 'limit' ) === $states && 5 === $tienda( 23 ), 'Tope de tres apartados activos: ' . implode( ',', $states ) );
		$held = $store->active_pickup( 9, 20, '' );
		neg10_check( null !== $held && 'cancelled' === $store->close( $held['id'], 'cancelled', $now + 10, 9 ) && 'reserved' === $store->reserve( 9, 23, '', 1, $now + 10, $now + 600 )['state'], 'Cancelar libera un cupo sin enfriamiento' );

		// Hallazgo 3: recoger, cancelar, idempotencia y dueño.
		neg10_seed( $db, 40, array( '_stock_tienda' => 2 ) );
		$pick = $store->reserve( 60, 40, '', 1, $now, $now + 600 );
		neg10_check( 'not_found' === $store->close( $pick['id'], 'cancelled', $now + 1, 61 ), 'Otra clienta no cierra' );
		neg10_check( 'collected' === $store->close( $pick['id'], 'collected', $now + 1, null ) && 'collected' === $store->close( $pick['id'], 'collected', $now + 2, null ) && 1 === $tienda( 40 ), 'Recoger no devuelve stock y es idempotente' );
		$store->release_due( $now + 9999, 50 );
		neg10_check( 'not_active' === $store->close( $pick['id'], 'cancelled', $now + 3, 60 ) && 1 === $tienda( 40 ) && 'collected' === $db->get_var( "SELECT state FROM `{$pickups}` WHERE id='{$pick['id']}'" ), 'Recogido no se cancela ni se libera por vencimiento' );
		neg10_check( 'not_found' === $store->close( '00000000-0000-4000-8000-0000000000ff', 'collected', $now, null ), 'Apartado inexistente' );
		neg10_check( 'reserved' === $store->reserve( 60, 40, '', 1, $now + 5, $now + 700 )['state'] && 0 === $tienda( 40 ), 'Tras recoger se puede apartar otra unidad' );
		// Cancelar antes de vencer no enfría; tras vencer sin barrer sí.
		neg10_seed( $db, 41, array( '_stock_tienda' => 1 ) );
		neg10_seed( $db, 42, array( '_stock_tienda' => 1 ) );
		$early = $store->reserve( 62, 41, '', 1, $now, $now + 600 );
		neg10_check( 'cancelled' === $store->close( $early['id'], 'cancelled', $now + 10, 62 ) && 'cancelled' === $store->close( $early['id'], 'cancelled', $now + 11, 62 ) && 1 === $tienda( 41 ), 'Cancelar libera una sola vez' );
		neg10_check( 'reserved' === $store->reserve( 62, 42, '', 1, $now + 20, $now + 600 )['state'], 'Cancelar a tiempo no enfría' );
		neg10_seed( $db, 43, array( '_stock_tienda' => 1 ) );
		neg10_seed( $db, 44, array( '_stock_tienda' => 1 ) );
		$late = $store->reserve( 63, 43, '', 1, $now, $now + 60 );
		neg10_check( 'cancelled' === $store->close( $late['id'], 'cancelled', $now + 100, 63 ) && 1 === $tienda( 43 ) && 'limit' === $store->reserve( 63, 44, '', 1, $now + 100, $now + 700 )['state'], 'Cancelar vencido cuenta como vencimiento' );

		// Carrera 1: la última unidad, cuatro clientas a la vez.
		neg10_seed( $db, 10, array( '_stock_tienda' => 1, '_stock_bodega' => 4 ) );
		$out = neg10_race( $prefix, array( 'reserve,10,21,1', 'reserve,10,22,1', 'reserve,10,23,1', 'reserve,10,24,1' ) );
		neg10_check( 1 === count( array_keys( $out, 'reserved', true ) ) && 3 === count( array_keys( $out, 'sold_out', true ) ), 'Solo una gana la última unidad: ' . implode( ',', $out ) );
		neg10_check( 0 === $tienda( 10 ) && 4 === $bodega( 10 ) && 1 === $active( 10 ), 'Stock en cero, nunca negativo, bodega intacta' );
		// Carrera 2: la misma clienta pulsa tres veces.
		neg10_seed( $db, 11, array( '_stock_tienda' => 5 ) );
		$out = neg10_race( $prefix, array( 'reserve,11,31,1', 'reserve,11,31,1', 'reserve,11,31,1' ) );
		neg10_check( 1 === count( array_keys( $out, 'reserved', true ) ) && 2 === count( array_keys( $out, 'already_reserved', true ) ) && 4 === $tienda( 11 ) && 1 === $active( 11 ), 'Doble clic: un solo apartado: ' . implode( ',', $out ) );
		// Carrera 4 (hallazgo 1): clientas y productos distintos a la vez no deben interbloquearse.
		for ( $round = 0; $round < 10; ++$round ) {
			$args = array();
			for ( $i = 0; $i < 6; ++$i ) {
				$product = 100 + $round * 6 + $i;
				neg10_seed( $db, $product, array( '_stock_tienda' => 1 ) );
				$args[] = 'reserve,' . $product . ',' . ( 500 + $round * 6 + $i ) . ',1';
			}
			$out = neg10_race( $prefix, $args );
			neg10_check( array( 'reserved' ) === array_values( array_unique( $out ) ), 'Productos distintos sin interbloqueo: ' . implode( ',', $out ) );
		}
		// Hallazgo 6: una liberación que falla no frena las siguientes.
		$log = tempnam( sys_get_temp_dir(), 'neg10' );
		ini_set( 'error_log', (string) $log );
		neg10_seed( $db, 50, array( '_matrix' => 1, 'v:gone:_stock_tienda' => 1 ) );
		neg10_seed( $db, 51, array( '_stock_tienda' => 1 ) );
		neg10_seed( $db, 52, array( '_stock_tienda' => 1 ) );
		$gone  = $store->reserve( 70, 50, 'gone', 1, $now, $now + 10 );
		$plain = $store->reserve( 71, 51, '', 1, $now, $now + 20 );
		$boom  = $store->reserve( 72, 52, '', 1, $now, $now + 5 );
		$db->query( "DELETE FROM `{$db->prefix}pm` WHERE post_id=50 AND meta_key='v:gone:_stock_tienda'" );
		neg10_seed( $db, 52, array( '_boom' => 1 ) );
		$state = static fn( string $id ): string => (string) $db->get_var( "SELECT CONCAT(state,':',attempts) FROM `{$pickups}` WHERE id='{$id}'" );
		neg10_check( 0 === $store->release_due( $now + 30, 1 ) && 'active:1' === $state( $boom['id'] ), 'Fallo transitorio cuenta un intento: ' . $state( $boom['id'] ) );
		neg10_check( 0 === $store->release_due( $now + 30, 1 ) && 'failed:1' === $state( $gone['id'] ), 'Variante borrada falla de una vez: ' . $state( $gone['id'] ) );
		neg10_check( 1 === $store->release_due( $now + 30, 1 ) && 1 === $tienda( 51 ) && 'released:0' === $state( $plain['id'] ), 'El que falla no frena al siguiente: ' . $state( $plain['id'] ) );
		$store->release_due( $now + 30, 1 );
		$store->release_due( $now + 30, 1 );
		neg10_check( 'failed:3' === $state( $boom['id'] ) && 0 === $active( 52 ), 'Tras tres intentos queda failed: ' . $state( $boom['id'] ) );
		$text = str_replace( "\r", '', (string) file_get_contents( (string) $log ) );
		$ok   = preg_match_all( '/^\[[^\]]+\] bsc-chat showroom: apartado [0-9a-f-]{36} sin liberar \([a-z0-9_]+\)$/m', $text );
		neg10_check( 4 === $ok && 4 === substr_count( $text, "\n" ) && str_contains( $text, $gone['id'] ) && str_contains( $text, 'bsc_variant_stock_missing' ), 'El registro lleva solo ID y motivo: ' . $text );
		ini_set( 'error_log', '' );
		unlink( (string) $log );
		// Un apartado `failed` no cuenta como vencimiento ni bloquea a la clienta.
		neg10_check( 'reserved' === $store->reserve( 70, 51, '', 1, $now + 100, $now + 700 )['state'], 'Fallido no estorba' );

		// Carrera 3: dos barridos de vencimiento a la vez devuelven la unidad una sola vez.
		neg10_seed( $db, 12, array( '_stock_tienda' => 2 ) );
		neg10_check( 'reserved' === $store->reserve( 77, 12, '', 2, $now, $now + 60 )['state'] && 0 === $tienda( 12 ), 'Preparar vencido' );
		$out = neg10_race( $prefix, array( 'release,' . ( $now + 60 ), 'release,' . ( $now + 60 ), 'release,' . ( $now + 60 ) ) );
		neg10_check( 2 === $tienda( 12 ) && 1 === array_sum( array_map( 'intval', $out ) ) && 0 === $active( 12 ), 'Barridos simultáneos liberan una vez: ' . implode( ',', $out ) );
		// Carreras 5 y 6 (hallazgo 3): cancelar o recoger frente a un barrido de vencimiento.
		neg10_seed( $db, 81, array( '_stock_tienda' => 1 ) );
		$race = $store->reserve( 81, 81, '', 1, $now, $now + 60 );
		$out  = neg10_race( $prefix, array( 'release,' . ( $now + 60 ), 'close,' . $race['id'] . ',cancelled,' . ( $now + 60 ), 'release,' . ( $now + 60 ), 'close,' . $race['id'] . ',cancelled,' . ( $now + 60 ) ) );
		neg10_check( 1 === $tienda( 81 ) && 0 === $active( 81 ), 'Cancelar y vencer a la vez devuelve la unidad una vez: ' . implode( ',', $out ) );
		neg10_seed( $db, 82, array( '_stock_tienda' => 1 ) );
		$race = $store->reserve( 82, 82, '', 1, $now, $now + 60 );
		$out  = neg10_race( $prefix, array( 'release,' . ( $now + 60 ), 'close,' . $race['id'] . ',collected,' . ( $now + 60 ) ) );
		$won  = in_array( 'collected', $out, true );
		neg10_check( 0 === $active( 82 ) && ( $won ? 0 === $tienda( 82 ) && '0' === $out[0] : 1 === $tienda( 82 ) && 'not_active' === $out[1] ), 'Recoger frente a vencer: gana uno solo: ' . implode( ',', $out ) );
	} finally {
		foreach ( array( 'pm', 'bsc_chat_pickups', 'bsc_chat_threads', 'bsc_chat_identities' ) as $table ) {
			$db->query( "DROP TABLE IF EXISTS `{$prefix}{$table}`" );
		}
	}
	neg10_check( '0' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" ), 'Residuos' );
}

if ( isset( $argv[1] ) && '--child' === $argv[1] ) {
	$prefix          = (string) ( $argv[2] ?? '' );
	$GLOBALS['wpdb'] = neg10_connect( $prefix );
	$store           = new ShowroomStock( $GLOBALS['wpdb'] );
	fwrite( STDOUT, "READY\n" );
	fflush( STDOUT );
	fgets( STDIN );
	$now = 1_800_000_000;
	if ( 'reserve' === ( $argv[3] ?? '' ) ) {
		fwrite( STDOUT, $store->reserve( (int) $argv[5], (int) $argv[4], '', (int) $argv[6], $now, $now + 600 )['state'] . "\n" );
	} elseif ( 'close' === ( $argv[3] ?? '' ) ) {
		fwrite( STDOUT, $store->close( (string) $argv[4], (string) $argv[5], (int) $argv[6], null ) . "\n" );
	} else {
		fwrite( STDOUT, $store->release_due( (int) $argv[4], 10 ) . "\n" );
	}
	exit( 0 );
}

neg10_rules();
neg10_database( 't' . bin2hex( random_bytes( 5 ) ) . '_' );
echo "NEG10 OK reglas, identidad, carrera real y vencimiento idempotente superados.\n";

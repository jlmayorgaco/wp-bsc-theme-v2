<?php
/**
 * MKT05: aviso a quien preguntó por un producto.
 *
 * Datos sintéticos y dobles en memoria (agenda, almacén, catálogo, reloj): sin MySQL, red ni archivos. Cada escenario arma su
 * entorno, así que el orden no importa: se ejecutan en orden normal y en inverso. Al final la prueba se prueba a sí misma: copia
 * los archivos de producción a un directorio temporal, les inyecta fallos uno a uno y comprueba que esta misma suite (en un
 * proceso hijo) los detecta; el directorio se borra siempre.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root      = dirname( __DIR__, 2 );
$mutant    = getenv( 'MKT05_SRC' );
$mutant    = is_string( $mutant ) && '' !== $mutant ? $mutant : null;
$prod_list = array(
	'Application/Outreach/InterestList.php',
	'Application/Outreach/NotifyInterested.php',
);
spl_autoload_register(
	static function ( string $name ) use ( $root, $mutant, $prod_list ): void {
		$prefix = 'BSC\\Chat\\';
		if ( ! str_starts_with( $name, $prefix ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		$base     = null !== $mutant && in_array( $relative, $prod_list, true ) ? $mutant : $root . '/src';
		if ( is_file( $base . '/' . $relative ) ) {
			require_once $base . '/' . $relative;
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';
defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\InterestList;
use BSC\Chat\Application\Outreach\NotifyInterested;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\RestockStore;
use BSC\Chat\Tests\Fakes\FixedClock;

/** Agenda y almacén de intereses en memoria con reversión; una sola transacción compartida y anidable. */
final class Mkt05Store implements FollowupStore, RestockStore {
	/** @var array<string,array<string,mixed>> */
	public array $jobs = array();
	/** @var array<string,array<string,mixed>> */
	public array $watch = array();
	/** @var array<string,mixed> */
	public array $facts = array();
	/** @var int */
	private int $depth = 0;

	public function transaction( callable $run ): mixed {
		$jobs  = $this->jobs;
		$watch = $this->watch;
		++$this->depth;
		try {
			return $run();
		} catch ( Throwable $error ) {
			if ( 1 === $this->depth ) {
				$this->jobs  = $jobs;
				$this->watch = $watch;
			}
			throw $error;
		} finally {
			--$this->depth;
		}
	}

	private static function key( array $scope ): string {
		return $scope['account'] . ':' . $scope['team'] . ':' . $scope['channel'] . ':';
	}

	public function find( array $scope, string $id ): ?array {
		return $this->jobs[ self::key( $scope ) . $id ] ?? $this->watch[ self::key( $scope ) . $id ] ?? null;
	}

	public function jobs( array $scope, array $query ): array {
		$items = array();
		foreach ( $this->jobs as $key => $row ) {
			if ( str_starts_with( $key, self::key( $scope ) ) && ( ! isset( $query['status'] ) || $query['status'] === $row['status'] ) ) {
				$items[] = $row;
			}
		}
		return array( 'items' => $items );
	}

	public function rules( array $scope ): array {
		unset( $scope );
		return array(
			'version'      => 1,
			'cart_enabled' => true,
		);
	}

	public function save_rules( array $scope, array $rules ): void {
		unset( $scope, $rules );
	}

	public function save_job( array $scope, array $job ): void {
		$this->jobs[ self::key( $scope ) . $job['id'] ] = $job;
	}

	public function by_key( array $scope, string $key ): ?array {
		foreach ( $this->jobs( $scope, array() )['items'] as $job ) {
			if ( $key === $job['command_key'] ) {
				return $job;
			}
		}
		return null;
	}

	public function evidence( array $scope, array $job ): array {
		unset( $scope, $job );
		return $this->facts;
	}

	public function save( array $scope, array $watch ): void {
		// El almacén real exige estas columnas y que el identificador sea una cadena.
		if ( ! is_string( $watch['id'] ) || ! is_string( $watch['identity_id'] ) || ! is_int( $watch['product_id'] ) ) {
			throw new RuntimeException( 'fila incompatible con RestockStore' );
		}
		$this->watch[ self::key( $scope ) . $watch['id'] ] = $watch;
	}
}

/** Catálogo con disponibilidad por producto. */
final class Mkt05Catalog implements Catalog {
	/** @var array<int,bool> */
	public array $available = array();

	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		unset( $variation_id, $variant_key );
		if ( ! isset( $this->available[ $product_id ] ) ) {
			return null;
		}
		return new ProductOffer( $product_id, null, null, 'bodega', $this->available[ $product_id ], new Money( 50000, 'COP' ), 'Sérum de prueba', 'https://example.com/producto/' . $product_id );
	}
}

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $what Descripción.
 */
function check_mkt05( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'MKT05: ' . $what );
	}
}

/**
 * UUID sintético.
 *
 * @param int $n Número.
 */
function uuid_mkt05( int $n ): string {
	return sprintf( '00000000-0000-4000-8000-%012d', $n );
}

/**
 * Entorno limpio.
 *
 * @param int $days Vigencia.
 * @return array<string,mixed>
 */
function env_mkt05( int $days = 14 ): array {
	$store   = new Mkt05Store();
	$catalog = new Mkt05Catalog();
	$clock   = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
	$agenda  = new ScheduleFollowup( $store, $clock, new ContactPolicy() );
	$perm    = new ArrayObject(
		array(
			'verify'     => true,
			'authorized' => true,
		)
	);
	$list    = new InterestList( $store, $catalog, $clock, static fn( array $s, array $w, string $e ): bool => $perm['verify'] && 'consent-ok' === $e, $days );
	$notify  = new NotifyInterested( $store, $catalog, $clock, $agenda, $list, static fn(): bool => $perm['authorized'] );
	$store->facts = array(
		'evidence_complete'  => true,
		'exclusions_checked' => true,
		'authorized'         => true,
		'consent_current'    => true,
		'withdrawn'          => false,
		'open_issue'         => false,
		'human_clear'        => true,
		'purchased'          => false,
		'stock_available'    => true,
		'contact_available'  => true,
		'channel_allowed'    => true,
		'template_allowed'   => true,
		'within_hours'       => true,
		'person_linked'      => true,
		'promotion_count_7d' => 0,
	);
	$catalog->available = array( 10 => false );
	return array(
		'store'   => $store,
		'catalog' => $catalog,
		'clock'   => $clock,
		'perm'    => $perm,
		'list'    => $list,
		'notify'  => $notify,
		'scope'   => array(
			'account' => 1,
			'team'    => 1,
			'channel' => 'whatsapp',
		),
	);
}

/**
 * Pide el aviso de una persona.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $n Persona.
 * @param int                 $product Producto.
 * @param string              $evidence Constancia.
 * @return array<string,mixed>
 */
function ask_mkt05( array $env, int $n, int $product = 10, string $evidence = 'consent-ok' ): array {
	return $env['list']->register(
		$env['scope'],
		array(
			'identity_id' => uuid_mkt05( 100 + $n ),
			'thread_id'   => uuid_mkt05( 200 + $n ),
			'product_id'  => $product,
		),
		$evidence
	);
}

/**
 * Código de rechazo de una operación.
 *
 * @param callable $run Operación.
 */
function reason_mkt05( callable $run ): string {
	try {
		$run();
	} catch ( OperationRejected $e ) {
		return $e->reason;
	}
	return 'none';
}

/**
 * Avanza el reloj.
 *
 * @param array<string,mixed> $env Entorno.
 * @param int                 $seconds Segundos.
 */
function advance_mkt05( array $env, int $seconds ): void {
	$env['clock']->set( $env['clock']->now()->modify( '+' . $seconds . ' seconds' ) );
}

$scenarios = array(
	'camino normal: tres personas, un aviso cada una, una sola vez' => static function (): void {
		$env = env_mkt05();
		$ids = array();
		foreach ( array( 1, 2, 3 ) as $n ) {
			$row     = ask_mkt05( $env, $n );
			$ids[]   = $row['id'];
			$again   = ask_mkt05( $env, $n );
			check_mkt05( $again === $row, 'pedirlo dos veces devuelve la misma fila' );
			check_mkt05( 'active' === $row['status'] && $row['expires_at'] === $env['clock']->now()->getTimestamp() + 14 * 86400, 'caduca a los días configurados' );
		}
		check_mkt05( 3 === count( array_unique( $ids ) ), 'una fila por persona' );
		check_mkt05( array() === $env['store']->jobs( $env['scope'], array() )['items'], 'sin producto publicado no se agenda nada' );
		$none = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 0 === $none['scheduled'], 'producto aún sin existencias: no se agenda' );
		$env['catalog']->available[10] = true;
		$done                          = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 3 === $done['scheduled'], 'al publicarse, las tres reciben su aviso' );
		check_mkt05( 3 === count( $env['store']->jobs( $env['scope'], array() )['items'] ), 'tres trabajos en la agenda' );
		$again = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 0 === $again['scheduled'] && 3 === $again['existing'], 'publicar otra vez no agenda de nuevo' );
		foreach ( $ids as $id ) {
			$out = $env['notify']->before_send( $env['scope'], $id );
			check_mkt05( null !== $out && 'https://example.com/producto/10' === $out['url'], 'sale con el enlace del producto' );
			check_mkt05( null === $env['notify']->before_send( $env['scope'], $id ), 'el aviso no se repite' );
		}
		$repeat = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 0 === $repeat['scheduled'], 'tras avisar, publicar otra vez no reagenda' );
		check_mkt05( 'available_now' === reason_mkt05( static fn() => ask_mkt05( $env, 1 ) ), 'con el producto ya disponible no se registra' );
		$env['catalog']->available[10] = false;
		$row                           = ask_mkt05( $env, 1 );
		check_mkt05( 'notified' === $row['status'] && 1 === $row['gen'], 'quien ya fue avisada no se registra otra vez aunque se agote de nuevo' );
		check_mkt05( 3 === count( $env['store']->jobs( $env['scope'], array() )['items'] ), 'sigue habiendo tres trabajos' );
	},
	'sin autorización no se registra nada' => static function (): void {
		$env = env_mkt05();
		$env['perm']['verify'] = false;
		check_mkt05( 'permission_missing' === reason_mkt05( static fn() => ask_mkt05( $env, 1 ) ), 'permiso negado se rechaza' );
		check_mkt05( array() === $env['store']->watch, 'no queda ni fila ni índice' );
		$env['perm']['verify'] = true;
		check_mkt05( 'permission_missing' === reason_mkt05( static fn() => ask_mkt05( $env, 1, 10, 'otra-constancia' ) ), 'constancia que no valida' );
		check_mkt05( 'invalid_request' === reason_mkt05( static fn() => ask_mkt05( $env, 1, 10, '   ' ) ), 'constancia vacía' );
		check_mkt05( array() === $env['store']->watch, 'sigue vacío' );
	},
	'datos inválidos y producto ya disponible' => static function (): void {
		$env = env_mkt05();
		$ok  = array(
			'identity_id' => uuid_mkt05( 1 ),
			'thread_id'   => uuid_mkt05( 2 ),
			'product_id'  => 10,
		);
		foreach ( array(
			array( 'product_id' => 0 ),
			array( 'product_id' => '10' ),
			array( 'identity_id' => 'no-uuid' ),
			array( 'thread_id' => null ),
		) as $bad ) {
			check_mkt05( 'invalid_request' === reason_mkt05( static fn() => $env['list']->register( $env['scope'], $bad + $ok, 'consent-ok' ) ), 'solicitud inválida: ' . json_encode( $bad ) );
		}
		$instagram = $env['scope'];
		$instagram['channel'] = 'instagram';
		check_mkt05( 'invalid_request' === reason_mkt05( static fn() => $env['list']->register( $instagram, $ok, 'consent-ok' ) ), 'solo WhatsApp' );
		$env['catalog']->available[11] = true;
		check_mkt05( 'available_now' === reason_mkt05( static fn() => ask_mkt05( $env, 1, 11 ) ), 'si ya hay existencias no hay nada que esperar' );
		check_mkt05( array() === $env['store']->watch, 'nada guardado' );
		$threw = false;
		try {
			new InterestList( $env['store'], $env['catalog'], $env['clock'], static fn(): bool => true, 0 );
		} catch ( InvalidArgumentException ) {
			$threw = true;
		}
		check_mkt05( $threw, 'vigencia 0 no vale' );
	},
	'caduca a los días configurados y se puede volver a pedir' => static function (): void {
		$env = env_mkt05( 7 );
		$row = ask_mkt05( $env, 1 );
		advance_mkt05( $env, 7 * 86400 - 1 );
		check_mkt05( 'active' === ask_mkt05( $env, 1 )['status'] && ask_mkt05( $env, 1 ) === $row, 'un segundo antes sigue vigente' );
		advance_mkt05( $env, 1 );
		$env['catalog']->available[10] = true;
		$res                           = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 1 === $res['expired'] && 0 === $res['scheduled'], 'vencida: no se avisa' );
		check_mkt05( array() === $env['store']->jobs( $env['scope'], array() )['items'], 'sin trabajo' );
		$env['catalog']->available[10] = false;
		$new                           = ask_mkt05( $env, 1 );
		check_mkt05( 'active' === $new['status'] && 2 === $new['gen'] && $new['expires_at'] > $env['clock']->now()->getTimestamp(), 'pedirlo de nuevo reabre con vigencia nueva' );
		$index = array_values( array_filter( $env['store']->watch, static fn( $r ) => 'interest_index' === $r['kind'] ) );
		check_mkt05( 1 === count( $index ) && 1 === count( $index[0]['members'] ), 'sin duplicados en el índice' );
	},
	'vigencia vencida entre agendar y enviar' => static function (): void {
		$env = env_mkt05( 7 );
		$row = ask_mkt05( $env, 1 );
		$env['catalog']->available[10] = true;
		$env['notify']->published( $env['scope'], 10 );
		advance_mkt05( $env, 8 * 86400 );
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $row['id'] ), 'vencida no sale' );
		check_mkt05( 'expired' === $env['store']->find( $env['scope'], $row['id'] )['status'], 'queda cerrada por vigencia' );
		$job = array_values( $env['store']->jobs( $env['scope'], array() )['items'] )[0];
		check_mkt05( 'cancelled' === $job['status'], 'el trabajo se cancela' );
	},
	'retiro del permiso antes de agendar y antes de enviar' => static function (): void {
		$env = env_mkt05();
		$a   = ask_mkt05( $env, 1 );
		$env['catalog']->available[10] = true;
		$env['perm']['authorized']     = false;
		$res                           = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 1 === $res['withdrawn'] && array() === $env['store']->jobs( $env['scope'], array() )['items'], 'sin permiso no se agenda' );
		check_mkt05( 'withdrawal' === $env['store']->find( $env['scope'], $a['id'] )['status'], 'queda cerrada' );
		$env['perm']['authorized']     = true;
		$env['catalog']->available[10] = false;
		$b                             = ask_mkt05( $env, 2 );
		$env['catalog']->available[10] = true;
		$env['notify']->published( $env['scope'], 10 );
		$env['perm']['authorized'] = false;
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $b['id'] ), 'retirado tras agendar: no sale' );
		$jobs = $env['store']->jobs( $env['scope'], array( 'status' => 'cancelled' ) )['items'];
		check_mkt05( 1 === count( $jobs ) && 'permission_missing' === $jobs[0]['reason'], 'el trabajo se cancela por permiso' );
	},
	'la política de contacto manda al vencer' => static function (): void {
		$env = env_mkt05();
		$a   = ask_mkt05( $env, 1 );
		$b   = ask_mkt05( $env, 2 );
		$env['catalog']->available[10] = true;
		$env['notify']->published( $env['scope'], 10 );
		$env['store']->facts['promotion_count_7d'] = 1;
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $a['id'] ), 'tope semanal: no sale' );
		check_mkt05( 'blocked' === $env['store']->find( $env['scope'], $a['id'] )['status'], 'el bloqueo de la agenda es definitivo y la fila no queda colgada' );
		$env['store']->facts['promotion_count_7d'] = 0;
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $a['id'] ), 'bloqueada no sale aunque se libere el tope' );
		check_mkt05( 0 === $env['notify']->published( $env['scope'], 10 )['scheduled'], 'y publicar otra vez no la reagenda' );
		$env['store']->facts['withdrawn'] = true;
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $b['id'] ), 'baja registrada: no sale' );
		check_mkt05( 'withdrawal' === $env['store']->find( $env['scope'], $b['id'] )['status'], 'queda cerrada' );
	},
	'el producto vuelve a agotarse antes de enviar' => static function (): void {
		$env = env_mkt05();
		$a   = ask_mkt05( $env, 1 );
		$env['catalog']->available[10] = true;
		$env['notify']->published( $env['scope'], 10 );
		$env['catalog']->available[10] = false;
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $a['id'] ), 'sin existencias no sale' );
		check_mkt05( 'scheduled' === $env['store']->find( $env['scope'], $a['id'] )['status'], 'queda pendiente' );
		$env['catalog']->available[10] = true;
		check_mkt05( null !== $env['notify']->before_send( $env['scope'], $a['id'] ), 'cuando vuelve, sale una vez' );
	},
	'compra o retiro cierran y cancelan; reingreso no choca con el trabajo viejo' => static function (): void {
		$env = env_mkt05();
		$a   = ask_mkt05( $env, 1 );
		$env['catalog']->available[10] = true;
		$env['notify']->published( $env['scope'], 10 );
		$env['notify']->close( $env['scope'], $a['id'], 'purchase' );
		check_mkt05( null === $env['notify']->before_send( $env['scope'], $a['id'] ), 'comprado: no sale' );
		$jobs = $env['store']->jobs( $env['scope'], array( 'status' => 'cancelled' ) )['items'];
		check_mkt05( 1 === count( $jobs ) && 'commerce_changed' === $jobs[0]['reason'], 'trabajo cancelado por compra' );
		$env['catalog']->available[10] = false;
		$row                           = ask_mkt05( $env, 1 );
		check_mkt05( 2 === $row['gen'], 'reingreso con generación nueva' );
		$env['catalog']->available[10] = true;
		$res                           = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 1 === $res['scheduled'] && 0 === $res['errors'], 'nuevo trabajo sin conflicto' );
		check_mkt05( null !== $env['notify']->before_send( $env['scope'], $a['id'] ), 'y el aviso sale' );
		$threw = false;
		try {
			$env['notify']->close( $env['scope'], $a['id'], 'otro' );
		} catch ( InvalidArgumentException ) {
			$threw = true;
		}
		check_mkt05( $threw, 'motivo de cierre desconocido' );
		$env['notify']->close( $env['scope'], $a['id'], 'withdrawal' );
		check_mkt05( 'notified' === $env['store']->find( $env['scope'], $a['id'] )['status'], 'lo ya avisado no se reabre' );
	},
	'aislamiento por equipo y por producto' => static function (): void {
		$env = env_mkt05();
		ask_mkt05( $env, 1 );
		$env['catalog']->available[20] = false;
		ask_mkt05( $env, 1, 20 );
		check_mkt05( 2 === count( array_filter( $env['store']->watch, static fn( $r ) => 'interest' === $r['kind'] ) ), 'misma persona, dos productos, dos filas' );
		$other         = $env['scope'];
		$other['team'] = 2;
		$env['catalog']->available[10] = true;
		$res                           = $env['notify']->published( $other, 10 );
		check_mkt05( 0 === $res['scheduled'], 'otro equipo no ve la lista' );
		$res = $env['notify']->published( $env['scope'], 10 );
		check_mkt05( 1 === $res['scheduled'], 'solo el producto publicado se agenda' );
		check_mkt05( 1 === count( $env['store']->jobs( $env['scope'], array() )['items'] ), 'el otro producto no tiene aviso' );
	},
);

/**
 * Ejecuta los escenarios en un orden.
 *
 * @param array<string,callable> $all Escenarios.
 * @param list<string>           $order Nombres.
 */
function suite_mkt05( array $all, array $order ): void {
	foreach ( $order as $name ) {
		try {
			$all[ $name ]();
		} catch ( Throwable $error ) {
			throw new RuntimeException( $name . ': ' . $error->getMessage(), 0, $error );
		}
	}
}

$names = array_keys( $scenarios );
suite_mkt05( $scenarios, $names );
suite_mkt05( $scenarios, array_reverse( $names ) ); // Sin dependencia del orden.

if ( null !== $mutant ) {
	echo "MKT05 OK (mutante)\n";
	exit( 0 );
}

// La prueba se prueba: cada fallo inyectado debe romper esta suite en un proceso hijo.
$mutations = array(
	'el permiso negado se ignora al registrar' => array( 'Application/Outreach/InterestList.php', 'true !== ( $this->verify )( $scope, $watch, $evidence )', 'false' ),
	'quien ya fue avisada se vuelve a registrar' => array( 'Application/Outreach/InterestList.php', '\'notified\' === $row[\'status\'] ||', 'false ||' ),
	'la vigencia se ignora (999 días)'          => array( 'Application/Outreach/InterestList.php', '$now + $this->days * 86400', '$now + 999 * 86400' ),
	'se registra aunque ya haya existencias'    => array( 'Application/Outreach/InterestList.php', 'if ( null !== $offer && $offer->available ) {', 'if ( false ) {' ),
	'el reingreso no cambia de generación'      => array( 'Application/Outreach/InterestList.php', '(int) $row[\'gen\'] + 1', '1' ),
	'se agenda sin existencias'                 => array( 'Application/Outreach/NotifyInterested.php', 'if ( null === $this->offer( $product_id ) ) {', 'if ( false ) {' ),
	'el aviso no queda marcado como enviado'    => array( 'Application/Outreach/NotifyInterested.php', '$row[\'status\'] = \'notified\';', '$row[\'status\'] = \'scheduled\';' ),
	'se ignora la vigencia al enviar'           => array( 'Application/Outreach/NotifyInterested.php', 'if ( $row[\'expires_at\'] <= $this->clock->now()->getTimestamp() ) {', 'if ( false ) {' ),
	'se ignora el permiso al enviar'            => array( 'Application/Outreach/NotifyInterested.php', "if ( true !== ( \$this->authorized )( \$scope, \$row ) ) {\n\t\t\t\t\t\$this->close( \$scope, \$id, 'withdrawal' );", "if ( false ) {\n\t\t\t\t\t\$this->close( \$scope, \$id, 'withdrawal' );" ),
	'un bloqueo de la agenda deja la fila colgada' => array( 'Application/Outreach/NotifyInterested.php', "if ( 'blocked' === \$job['status'] ) {", 'if ( false ) {' ),
);
$tmp       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mkt05-' . bin2hex( random_bytes( 6 ) );
$missed    = array();
try {
	foreach ( $mutations as $label => $mutation ) {
		list( $file, $search, $replace ) = $mutation;
		foreach ( $prod_list as $copy ) {
			$target = $tmp . '/' . $copy;
			if ( ! is_dir( dirname( $target ) ) ) {
				mkdir( dirname( $target ), 0700, true );
			}
			$code = (string) file_get_contents( $root . '/src/' . $copy );
			if ( $copy === $file ) {
				check_mkt05( 1 === substr_count( $code, $search ), 'la mutación «' . $label . '» no encuentra su objetivo una sola vez' );
				$code = str_replace( $search, $replace, $code );
			}
			file_put_contents( $target, $code );
		}
		$process = proc_open(
			array( PHP_BINARY, '-d', 'allow_url_fopen=0', __FILE__ ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			array( 'MKT05_SRC' => $tmp ) + getenv()
		);
		check_mkt05( is_resource( $process ), 'no se pudo lanzar el proceso hijo' );
		fclose( $pipes[0] );
		stream_get_contents( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		if ( 0 === proc_close( $process ) ) {
			$missed[] = $label;
		}
	}
} finally {
	foreach ( $prod_list as $copy ) {
		if ( is_file( $tmp . '/' . $copy ) ) {
			unlink( $tmp . '/' . $copy );
		}
	}
	foreach ( array( '/Application/Outreach', '/Application', '' ) as $dir ) {
		if ( is_dir( $tmp . $dir ) ) {
			rmdir( $tmp . $dir );
		}
	}
}
check_mkt05( array() === $missed, 'fallos inyectados que la suite NO detectó: ' . implode( '; ', $missed ) );
check_mkt05( ! file_exists( $tmp ), 'quedaron residuos en ' . $tmp );
echo 'MKT05 OK (' . count( $names ) . ' escenarios en dos órdenes, ' . count( $mutations ) . " fallos inyectados detectados)\n";

<?php
/**
 * BI14: una sola atribución con ingreso neto, permiso, eventos tardíos, interrupción y espera humana.
 *
 * Usa las clases reales con un almacén en memoria. No abre red ni usa WordPress o MySQL. Datos inventados.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Analytics\AssignOrderCredit;
use BSC\Chat\Application\Analytics\LinkOrder;
use BSC\Chat\Application\Analytics\ProjectInteraction;
use BSC\Chat\Domain\Analytics\AttributionPolicy;
use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Domain\Analytics\ResponseClock;
use BSC\Chat\Infrastructure\Analytics\TouchReader;
use BSC\Chat\Ports\AnalyticsStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/**
 * Falla con un mensaje claro.
 *
 * @param bool   $ok Condición.
 * @param string $message Descripción.
 */
function check_bi14( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "BI14 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/** Almacén en memoria con ventanas por columna de tiempo y un fallo programable para simular una interrupción. */
final class Bi14Store implements AnalyticsStore {
	private const TIME = array(
		'episodes'     => 'started_at',
		'touches'      => 'occurred_at',
		'order_credit' => 'assigned_at',
		'movements'    => 'effective_at',
		'ad_day'       => 'local_day',
	);
	private const KEYS = array(
		'episodes'     => array( 'id' ),
		'touches'      => array( 'touch_key' ),
		'order_credit' => array( 'order_id', 'model_version' ),
		'movements'    => array( 'evidence_key' ),
		'ad_day'       => array( 'account_id', 'ad_id', 'local_day' ),
	);

	/** @var array<string,array<string,array<string,mixed>>> */
	public array $rows = array();

	/** Escrituras de crédito que quedan antes de fallar; null no falla. */
	public ?int $credits_left = null;

	public function put( string $table, array $fact ): void {
		if ( 'order_credit' === $table && null !== $this->credits_left && 0 === $this->credits_left-- ) {
			throw new RuntimeException( 'interrupted' );
		}
		$key                          = implode( '|', array_map( static fn( string $f ) => (string) $fact[ $f ], self::KEYS[ $table ] ) );
		$this->rows[ $table ][ $key ] = $fact;
	}

	public function read( string $table, string $from, string $until, ?string $episode_id = null, ?int $variation_id = null, ?string $model_version = null ): array {
		$time = self::TIME[ $table ];
		$out  = array();
		foreach ( $this->rows[ $table ] ?? array() as $row ) {
			if ( $row[ $time ] < $from || $row[ $time ] >= $until
				|| ( null !== $episode_id && ( $row['episode_id'] ?? $row['id'] ?? null ) !== $episode_id )
				|| ( null !== $model_version && $row['model_version'] !== $model_version ) ) {
				continue;
			}
			unset( $row['touch_key'], $row['evidence_key'] );
			$out[] = $row;
		}
		usort( $out, static fn( array $a, array $b ): int => $a[ $time ] <=> $b[ $time ] );
		return $out;
	}

	public function purge( string $now ): void {}
}

/**
 * Episodio sintético.
 *
 * @param int $order Pedido.
 */
function episode_bi14( int $order ): string {
	return sprintf( '%08x-0000-4000-8000-%012x', $order, $order );
}

/**
 * Siembra episodio y cobro de un pedido.
 *
 * @param Bi14Store $store Almacén.
 * @param int       $order Pedido.
 * @param int       $amount Cobro en unidad menor.
 * @return array{order_id:int,paid_at:string,episode_id:string}
 */
function sale_bi14( Bi14Store $store, int $order, int $amount ): array {
	$paid = '2026-12-17 12:00:00.000000';
	$store->put(
		'episodes',
		array(
			'id'         => episode_bi14( $order ),
			'thread_id'  => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
			'channel'    => 'whatsapp',
			'purpose'    => 'purchase',
			'started_at' => '2026-12-16 08:00:00.000000',
		)
	);
	$store->put( 'movements', MoneyMovement::make( 'payment', 'wompi', "P{$order}", $order, $amount, 'COP', $paid, $paid ) );
	return array(
		'order_id'   => $order,
		'paid_at'    => $paid,
		'episode_id' => episode_bi14( $order ),
	);
}

/**
 * Siembra un toque de anuncio.
 *
 * @param Bi14Store $store Almacén.
 * @param int       $order Pedido.
 * @param string    $ad Anuncio.
 * @param string    $at Hora del contacto, UTC.
 */
function touch_bi14( Bi14Store $store, int $order, string $ad, string $at ): void {
	$store->put(
		'touches',
		array(
			'touch_key'     => hash( 'sha256', "{$order}-{$ad}" ),
			'episode_id'    => episode_bi14( $order ),
			'evidence'      => 'referral',
			'account_id'    => '10987654321',
			'ad_id'         => $ad,
			'campaign_code' => null,
			'occurred_at'   => $at,
			'expires_at'    => '2027-06-01 00:00:00.000000',
		)
	);
}

/**
 * Siembra gasto de un anuncio en su campaña.
 *
 * @param Bi14Store $store Almacén.
 * @param string    $ad Anuncio.
 * @param string    $campaign Campaña.
 * @param int       $minor Gasto.
 */
function spend_bi14( Bi14Store $store, string $ad, string $campaign, int $minor ): void {
	$store->put(
		'ad_day',
		array(
			'account_id'    => '10987654321',
			'ad_id'         => $ad,
			'local_day'     => '2026-12-16',
			'timezone_name' => 'America/Bogota',
			'currency'      => 'COP',
			'campaign_id'   => $campaign,
			'spend_minor'   => $minor,
			'synced_at'     => '2026-12-20 00:00:00.000000',
		)
	);
}

/**
 * Casos de uso reales sobre el almacén.
 *
 * @param Bi14Store     $store Almacén.
 * @param callable|null $allowed Compuerta de permiso.
 * @param int           $reads Lecturas de toques, por referencia.
 * @return array{0:LinkOrder,1:AssignOrderCredit}
 */
function cases_bi14( Bi14Store $store, ?callable $allowed = null, int &$reads = 0 ): array {
	$reader  = new TouchReader( $store );
	$policy  = new AttributionPolicy( array( '10987654321' ) );
	$touches = static function ( string $episode ) use ( $reader, &$reads ): array {
		++$reads;
		return $reader->for_episode( $episode );
	};
	$link    = new LinkOrder( $store, $policy, $touches, $reader->episode( ... ), $reader->credits( ... ), $allowed );
	return array( $link, new AssignOrderCredit( $store, $policy, $link ) );
}

/**
 * Informe del período de prueba.
 *
 * @param AssignOrderCredit $assign Caso de uso.
 */
function report_bi14( AssignOrderCredit $assign ): array {
	return $assign->report( '2026-12-15', '2026-12-18', '2026-12-28 00:00:00.000000' );
}

/**
 * Fila de un anuncio o campaña.
 *
 * @param list<array<string,mixed>> $rows Filas.
 * @param string                    $field Campo.
 * @param string                    $value Valor.
 * @return array<string,mixed>
 */
function row_bi14( array $rows, string $field, string $value ): array {
	foreach ( $rows as $row ) {
		if ( $row[ $field ] === $value ) {
			return $row;
		}
	}
	check_bi14( false, "falta la fila {$value}" );
}

// 1. Dos campañas, una devolución parcial: ingreso neto y una sola atribución con su regla.
$store = new Bi14Store();
$order = sale_bi14( $store, 1, 10000000 );
touch_bi14( $store, 1, '111', '2026-12-16 09:00:00.000000' );
touch_bi14( $store, 1, '222', '2026-12-16 15:00:00.000000' );
spend_bi14( $store, '111', 'camp-a', 1000000 );
spend_bi14( $store, '222', 'camp-b', 2000000 );
$store->put( 'movements', MoneyMovement::make( 'refund', 'wompi', 'R1', 1, 3000000, 'COP', '2026-12-19 12:00:00.000000', '2026-12-19 12:00:00.000000' ) );
[ $link, $assign ] = cases_bi14( $store );
$first             = $link->link( 1, $order['paid_at'], $order['episode_id'] );
check_bi14( 'credited' === $first['outcome'] && 'last_verifiable_ad' === $first['reason'] && '222' === $first['ad'] && array( '111' ) === $first['assists'], 'gana el último contacto y el otro queda como asistencia' );
$assign->assign( array( $order, $order ) );
$report = report_bi14( $assign );
check_bi14( 1 === count( $store->rows['order_credit'] ), 'una sola atribución por pedido' );
check_bi14( 7000000 === row_bi14( $report['ads'], 'ad_id', '222' )['net_minor'] && 0 === row_bi14( $report['ads'], 'ad_id', '111' )['net_minor'], 'la devolución se descuenta una vez del ganador' );
check_bi14( 7000000 === array_sum( array_column( $report['campaigns']['rows'], 'net_minor' ) ) && 7000000 === row_bi14( $report['campaigns']['rows'], 'campaign_id', 'camp-b' )['net_minor'], 'el neto de dos campañas no se duplica' );
check_bi14( AttributionPolicy::MODEL === $report['method']['model'] && 7 === $report['method']['window_days'], 'la regla queda visible' );

// 2. Permiso: retirado vale de inmediato en el informe, y al reasignar se suelta el anuncio sin leer toques.
$permission        = true;
$reads             = 0;
$gate              = static function ( int $order_id, string $episode ) use ( &$permission ) {
	return $permission;
};
[ $link, $assign ] = cases_bi14( $store, $gate, $reads );
check_bi14( 'credited' === $link->link( 1, $order['paid_at'], $order['episode_id'] )['outcome'], 'con permiso se enlaza' );
$permission = false;
$withdrawn  = report_bi14( $assign );
check_bi14( array( 'no_permission' => 1 ) === $withdrawn['unattributed']['reasons'] && 0 === array_sum( array_column( $withdrawn['ads'], 'orders' ) ), 'retirado: el informe deja de enlazar antes de reasignar' );
check_bi14( 7000000 === $withdrawn['unattributed']['net_by_currency']['COP'], 'retirado: la venta sigue contada como ingreso neto' );
$reads   = 0;
$blocked = $link->link( 1, $order['paid_at'], $order['episode_id'] );
$credit  = $store->rows['order_credit'][ '1|' . AttributionPolicy::MODEL ];
check_bi14( 'unattributed' === $blocked['outcome'] && 'no_permission' === $blocked['reason'] && null === $blocked['ad'], 'retirado: sin anuncio' );
check_bi14( 0 === $reads && 'unknown' === $credit['evidence'] && null === $credit['touch_id'], 'retirado: no lee toques y suelta el crédito anterior' );
$permission = 1;
check_bi14( 'no_permission' === $link->link( 1, $order['paid_at'], $order['episode_id'] )['reason'], 'solo un true explícito permite' );
$permission = true;
check_bi14( 'credited' === $link->link( 1, $order['paid_at'], $order['episode_id'] )['outcome'], 'con permiso renovado se recompone' );
$before       = $store->rows['order_credit'];
[ $broken ]   = cases_bi14( $store, static fn() => throw new RuntimeException( 'consent_unavailable' ) );
$error_raised = false;
try {
	$broken->link( 1, $order['paid_at'], $order['episode_id'] );
} catch ( RuntimeException $error ) {
	$error_raised = 'consent_unavailable' === $error->getMessage();
}
check_bi14( $error_raised && $before === $store->rows['order_credit'], 'si el permiso no se puede consultar no se escribe nada' );

// 3. Evento tardío: el toque llega después de asignar y el agregado se recompone sin identificadores de persona.
$late              = new Bi14Store();
$order             = sale_bi14( $late, 2, 5000000 );
[ , $assign ]      = cases_bi14( $late );
$assign->assign( array( $order ) );
check_bi14( array( 'unknown_origin' => 1 ) === report_bi14( $assign )['unattributed']['reasons'], 'sin toque el origen es desconocido' );
touch_bi14( $late, 2, '333', '2026-12-16 10:00:00.000000' );
$assign->assign( array( $order ) );
$report = report_bi14( $assign );
check_bi14( 0 === $report['unattributed']['orders'] && 5000000 === row_bi14( $report['ads'], 'ad_id', '333' )['net_minor'], 'el toque tardío recompone el agregado' );
$assign->assign( array( $order ) );
check_bi14( $report === report_bi14( $assign ) && 1 === count( $late->rows['order_credit'] ), 'repetir no duplica' );
$json = (string) json_encode( $report );
check_bi14( ! str_contains( $json, $order['episode_id'] ) && ! str_contains( $json, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' ), 'el agregado no lleva episodio, hilo ni persona' );

// 4. Interrupción a mitad de lote: repetir llega al mismo resultado que un estado limpio.
$run = static function ( bool $interrupt ): array {
	$store  = new Bi14Store();
	$orders = array( sale_bi14( $store, 3, 1000000 ), sale_bi14( $store, 4, 2000000 ) );
	touch_bi14( $store, 3, '111', '2026-12-16 09:00:00.000000' );
	touch_bi14( $store, 4, '222', '2026-12-16 09:00:00.000000' );
	[ , $assign ] = cases_bi14( $store );
	if ( $interrupt ) {
		$store->credits_left = 1;
		try {
			$assign->assign( $orders );
			check_bi14( false, 'la interrupción debía propagarse' );
		} catch ( RuntimeException $expected ) {
			check_bi14( 1 === count( $store->rows['order_credit'] ), 'quedó a medias' );
		}
		$store->credits_left = null;
	}
	$assign->assign( $orders );
	return array( $store->rows['order_credit'], report_bi14( $assign ) );
};
check_bi14( $run( false ) === $run( true ), 'tras la interrupción el resultado es idéntico al limpio' );

// 5. Bot y asesora separados: una respuesta anterior de asesora no cierra la espera posterior al traspaso.
$at    = static fn( int $seconds ): string => gmdate( 'Y-m-d H:i:s', 1700000000 + $seconds ) . '.000000';
$event = static fn( int $seconds, string $kind, string $actor, ?string $ref = null ): array => array(
	'event_key'   => hash( 'sha256', $kind . $actor . $seconds ),
	'thread_id'   => '11111111-1111-4111-8111-111111111111',
	'channel'     => 'whatsapp',
	'purpose'     => 'purchase',
	'occurred_at' => $at( $seconds ),
	'received_at' => $at( $seconds ),
	'kind'        => $kind,
	'actor'       => $actor,
	'quality'     => 'useful',
	'ref'         => $ref,
);
$projector = new ProjectInteraction( new EpisodePolicy(), new ResponseClock() );
$history   = array(
	$event( 0, 'message.in', 'customer' ),
	$event( 5, 'reply.useful', 'bot' ),
	$event( 10, 'reply.useful', 'agent' ),
	$event( 20, 'handoff.requested', 'system', hash( 'sha256', 'h' ) ),
	$event( 25, 'reply.useful', 'bot' ),
);
$pending = $projector->project( $history )[0]['episode'];
check_bi14( $at( 5 ) === $pending['first_bot_at'] && $at( 20 ) === $pending['first_handoff_at'] && null === $pending['first_agent_at'], 'la espera humana sigue pendiente' );
$history[] = $event( 320, 'reply.useful', 'agent' );
$answered  = $projector->project( $history )[0]['episode'];
check_bi14( $at( 320 ) === $answered['first_agent_at'] && $at( 5 ) === $answered['first_useful_at'], 'la espera humana va del traspaso a la respuesta de asesora' );
$direct = $projector->project( array( $event( 0, 'message.in', 'customer' ), $event( 8, 'reply.useful', 'agent' ) ) )[0]['episode'];
check_bi14( $at( 8 ) === $direct['first_agent_at'] && null === $direct['first_handoff_at'], 'sin traspaso se conserva la primera respuesta de asesora' );

echo "BI14 OK\n";

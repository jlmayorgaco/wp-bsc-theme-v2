<?php
/**
 * Pruebas del árbitro de envíos, el tope, el grupo de control y los resultados, con datos sintéticos y sin base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Outreach\ArbitrateSend;
use BSC\Chat\Application\Outreach\CampaignResults;
use BSC\Chat\Application\Outreach\ReserveContact;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\FrequencyCap;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ContactReservations;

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
function check_mkt10( bool $ok, string $message ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "MKT10 FALLA: {$message}\n" );
		exit( 1 );
	}
}

/** Reservas en memoria con la semántica del puerto. */
class Mkt10Reservations implements ContactReservations {
	/** @var array<string,array{person:string,state:string,token:string}> */
	public array $rows = array();

	public function claim( string $key, string $channel, string $token, string $person ): string {
		if ( isset( $this->rows[ $key ] ) ) {
			return match ( $this->rows[ $key ]['state'] ) {
				'sent'      => self::SENT,
				'reconcile' => self::RECONCILE,
				default     => self::HELD,
			};
		}
		$this->rows[ $key ] = array(
			'person' => $person,
			'state'  => 'held',
			'token'  => $token,
		);
		return self::WON;
	}

	public function recent( array $persons, string $except_key, int $days ): bool {
		foreach ( $this->rows as $key => $row ) {
			if ( $key !== $except_key && in_array( $row['person'], $persons, true ) && 'released' !== $row['state'] ) {
				return true;
			}
		}
		return false;
	}

	public function settle( string $key, string $token, string $state ): bool {
		if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['token'] !== $token ) {
			return false;
		}
		$this->rows[ $key ]['state'] = $state;
		return true;
	}

	public function expire_stale( int $seconds ): int {
		return 0;
	}
}

/** Evidencia sin bloqueos. */
class Mkt10Facts implements ContactFacts {
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		return array(
			'authorized' => true,
			'withdrawn'  => false,
			'purchased'  => false,
			'issue_open' => false,
		);
	}
}

/**
 * Candidato sintético.
 *
 * @param string              $ref Referencia.
 * @param string              $source Origen.
 * @param string              $person Persona.
 * @param int                 $due Vencimiento UTC.
 * @param array<string,mixed> $extra Campos que se sobrescriben.
 * @return array<string,mixed>
 */
function mkt10_candidate( string $ref, string $source, string $person, int $due, array $extra = array() ): array {
	return array_merge(
		array(
			'ref'    => $ref,
			'source' => $source,
			'class'  => 'marketing',
			'person' => $person,
			'due_at' => $due,
		) + ( 'campaign' === $source ? array( 'campaign' => 'camp-' . $ref ) : array() ),
		$extra
	);
}

/**
 * Instante UTC a partir de una hora de Bogotá.
 *
 * @param string $local Fecha y hora local.
 */
function mkt10_bogota( string $local ): int {
	return ( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) )->getTimestamp();
}

/**
 * Corre toda la suite. Se ejecuta dos veces con distinto orden para comprobar que no hay estado oculto.
 *
 * @param bool $shuffle Si se invierte el orden de las entradas.
 * @return string Huella de los resultados.
 */
function mkt10_run( bool $shuffle ): string {
	$out     = array();
	$secret  = 'sintetico-secreto-0123456789';
	$cap     = new FrequencyCap();
	$none    = new ControlGroup( $secret, 0 );
	$arb     = new ArbitrateSend( $cap, $none );
	$person  = hash( 'sha256', 'persona-1' );
	$now     = mkt10_bogota( '2026-12-15 11:00:00' );
	$order   = static fn( array $list ): array => $shuffle ? array_reverse( $list ) : $list;

	// 1. Dos campañas el mismo día: sale solo la de mayor prioridad, sin importar el orden de entrada.
	$a = mkt10_candidate( 'a', 'campaign', $person, $now, array( 'rank' => 2 ) );
	$b = mkt10_candidate( 'b', 'campaign', $person, $now + 60, array( 'rank' => 5 ) );
	$r = $arb->plan( $order( array( $a, $b ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['b']['outcome'] && ArbitrateSend::SKIP === $r['a']['outcome'], 'gana la campaña de mayor prioridad' );
	check_mkt10( 'outranked' === $r['a']['reason'] && 'b' === $r['a']['winner'], 'la perdedora sabe quién ganó' );
	$sent = array_filter( $r, static fn( array $d ): bool => ArbitrateSend::SEND === $d['outcome'] );
	check_mkt10( 1 === count( $sent ), 'exactamente un envío por persona y día' );
	$out[] = json_encode( $r );

	// 1b. Empate de prioridad: vence antes; si también empata, la referencia menor.
	$r = $arb->plan( $order( array( mkt10_candidate( 'x', 'campaign', $person, $now + 10 ), mkt10_candidate( 'y', 'campaign', $person, $now ) ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['y']['outcome'] && ArbitrateSend::SKIP === $r['x']['outcome'], 'empate: vence antes' );
	$r = $arb->plan( $order( array( mkt10_candidate( 'n', 'campaign', $person, $now ), mkt10_candidate( 'm', 'campaign', $person, $now ) ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['m']['outcome'] && ArbitrateSend::SKIP === $r['n']['outcome'], 'empate total: referencia menor' );
	$out[] = json_encode( $r );

	// 2. Una automatización de carrito gana a una campaña; otro día no compiten; otra persona no compite.
	$r = $arb->plan( $order( array( mkt10_candidate( 'camp', 'campaign', $person, $now, array( 'rank' => 9 ) ), mkt10_candidate( 'cart1', 'cart', $person, $now + 300 ) ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['cart1']['outcome'] && ArbitrateSend::SKIP === $r['camp']['outcome'], 'la automatización de carrito gana a la campaña' );
	$r = $arb->plan( array( mkt10_candidate( 'c1', 'campaign', $person, $now ), mkt10_candidate( 'c2', 'campaign', $person, $now + 86400 * 2, array( 'rank' => 9 ) ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['c1']['outcome'], 'otro día no compite' );
	$other = hash( 'sha256', 'persona-2' );
	$r     = $arb->plan( array( mkt10_candidate( 'p1', 'campaign', $person, $now ), mkt10_candidate( 'p2', 'campaign', $other, $now, array( 'rank' => 9 ) ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['p1']['outcome'] && ArbitrateSend::SEND === $r['p2']['outcome'], 'cada persona recibe la suya' );

	// 3. Servicio: pasa con el tope agotado y en silencio; no cuenta; no quita el turno a la promoción.
	$night = mkt10_bogota( '2026-12-15 23:30:00' );
	$full  = array( $person => array( $now - 3600 ) );
	$svc   = mkt10_candidate( 's', 'cart', $person, $night, array( 'class' => 'service' ) );
	$r     = $arb->plan( array( $svc ), $full, $night );
	check_mkt10( ArbitrateSend::SERVICE === $r['s']['outcome'], 'servicio sale con tope agotado y de noche' );
	$r = $arb->plan( array( mkt10_candidate( 'sv', 'cart', $person, $now, array( 'class' => 'service', 'rank' => 9 ) ), mkt10_candidate( 'pr', 'campaign', $person, $now ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['pr']['outcome'], 'un mensaje de servicio no quita el turno a la promoción' );
	check_mkt10( 0 === $cap->recent( array(), $now ), 'sin historia no hay cuenta' );

	// 4. Tope semanal móvil, con frontera exacta y datos corruptos.
	$week = 7 * 86400;
	$one  = array( mkt10_candidate( 'w', 'campaign', $person, $now ) );
	check_mkt10( 'weekly_limit' === $arb->plan( $one, array( $person => array( $now - $week + 1 ) ), $now )['w']['reason'], 'dentro de siete días: tope' );
	check_mkt10( ArbitrateSend::SEND === $arb->plan( $one, array( $person => array( $now - $week ) ), $now )['w']['outcome'], 'a los siete días exactos ya cabe' );
	check_mkt10( 'weekly_limit' === $arb->plan( $one, array( $person => array( $now + 5 ) ), $now )['w']['reason'], 'una marca futura cuenta' );
	foreach ( array( array( 'ayer' ), array( 0 ), array( -5 ), array( 1.5 ), array( null ) ) as $bad ) {
		check_mkt10( ArbitrateSend::ERROR === $arb->plan( $one, array( $person => $bad ), $now )['w']['outcome'], 'historia corrupta bloquea' );
	}
	$two = new ArbitrateSend( new FrequencyCap( 2 ), $none );
	check_mkt10( ArbitrateSend::SEND === $two->plan( $one, array( $person => array( $now - 100 ) ), $now )['w']['outcome'], 'con tope 2, una previa cabe' );
	check_mkt10( ArbitrateSend::SKIP === $two->plan( $one, array( $person => array( $now - 100, $now - 200 ) ), $now )['w']['outcome'], 'con tope 2, dos previas no' );

	// 5. Horas de silencio (America/Bogota, 9:00 a 19:00).
	$cases = array(
		'2026-12-15 03:00:00' => array( 'defer', '2026-12-15 09:00:00' ),
		'2026-12-15 08:59:59' => array( 'defer', '2026-12-15 09:00:00' ),
		'2026-12-15 09:00:00' => array( 'send', null ),
		'2026-12-15 18:59:59' => array( 'send', null ),
		'2026-12-15 19:00:00' => array( 'defer', '2026-12-16 09:00:00' ),
		'2026-12-31 22:00:00' => array( 'defer', '2027-01-01 09:00:00' ),
	);
	foreach ( $cases as $local => $expect ) {
		$at = mkt10_bogota( $local );
		$d  = $arb->plan( array( mkt10_candidate( 'q', 'campaign', $person, $at ) ), array(), $at )['q'];
		check_mkt10( $expect[0] === $d['outcome'], "silencio {$local}" );
		check_mkt10( null === $expect[1] || mkt10_bogota( $expect[1] ) === $d['retry_at'], "reintento {$local}" );
	}

	// 6. Exclusiones: una persona excluida no gana ni quita el turno.
	$r = $arb->plan( $order( array( mkt10_candidate( 'ex', 'cart', $person, $now, array( 'excluded' => 'withdrawn' ) ), mkt10_candidate( 'ok', 'campaign', $person, $now ) ) ), array(), $now );
	check_mkt10( 'excluded:withdrawn' === $r['ex']['reason'] && ArbitrateSend::SEND === $r['ok']['outcome'], 'el excluido no gana ni bloquea' );

	// 7. Candidatos mal formados: nunca salen.
	foreach ( array(
		array( 'source' => 'campaign' ),
		mkt10_candidate( 'z', 'otro', $person, $now ),
		mkt10_candidate( 'z', 'campaign', $person, 0 ),
		mkt10_candidate( 'z', 'campaign', $person, $now, array( 'class' => 'otra' ) ),
		mkt10_candidate( 'z', 'campaign', $person, $now, array( 'rank' => 10 ) ),
		mkt10_candidate( 'z', 'campaign', $person, $now, array( 'campaign' => '' ) ),
		mkt10_candidate( 'z', 'campaign', '', $now ),
	) as $bad ) {
		check_mkt10( ArbitrateSend::ERROR === $arb->decide( $bad, array(), array(), $now )['outcome'], 'candidato inválido es error' );
	}
	check_mkt10( ArbitrateSend::ERROR === $arb->decide( $a, array( mkt10_candidate( 'o', 'campaign', $other, $now ) ), array(), $now )['outcome'], 'rival de otra persona es error' );

	// 8. Grupo de control: estable, reproducible, proporcional, independiente por campaña y del secreto.
	$people = array();
	for ( $i = 0; $i < 4000; $i++ ) {
		$people[] = hash( 'sha256', 'sint-' . $i );
	}
	$ctl   = new ControlGroup( $secret, 1000 );
	$split = $ctl->split( 'camp-1', $order( $people ) );
	check_mkt10( $split === $ctl->split( 'camp-1', array_reverse( $people ) ), 'el reparto no depende del orden' );
	check_mkt10( $split === ( new ControlGroup( $secret, 1000 ) )->split( 'camp-1', $people ), 'el reparto se reproduce' );
	check_mkt10( count( $split['control'] ) + count( $split['treatment'] ) === 4000, 'todos quedan en un grupo' );
	check_mkt10( array() === array_intersect( $split['control'], $split['treatment'] ), 'los grupos no se cruzan' );
	check_mkt10( abs( count( $split['control'] ) - 400 ) <= 60, 'proporción cercana al 10 %' );
	$sub = $ctl->split( 'camp-1', array_slice( $people, 0, 500 ) );
	check_mkt10( array() === array_diff( $sub['control'], $split['control'] ), 'una persona conserva su grupo si cambia la audiencia' );
	check_mkt10( $split['control'] !== $ctl->split( 'camp-2', $people )['control'], 'otra campaña reparte distinto' );
	check_mkt10( $split['control'] !== ( new ControlGroup( 'otro-secreto-0123456789', 1000 ) )->split( 'camp-1', $people )['control'], 'otro secreto reparte distinto' );
	check_mkt10( array() === $none->split( 'camp-1', $people )['control'], 'proporción 0 no aparta a nadie' );
	foreach ( array( array( 'corto', 100 ), array( $secret, -1 ), array( $secret, 5001 ) ) as $bad ) {
		try {
			new ControlGroup( $bad[0], $bad[1] );
			check_mkt10( false, 'configuración inválida debe fallar' );
		} catch ( InvalidArgumentException $e ) {
			check_mkt10( 'invalid_control_group' === $e->getMessage(), 'mensaje de configuración inválida' );
		}
	}

	// 9. Control en el árbitro: quien cae en control no recibe, ni siquiera la campaña de menor prioridad; las automatizaciones no se frenan.
	$member   = $split['control'][0];
	$treated  = $split['treatment'][0];
	$arb_ctl  = new ArbitrateSend( $cap, $ctl );
	$mk       = static fn( string $p ): array => array(
		array_merge( mkt10_candidate( 'top', 'campaign', $p, $now, array( 'rank' => 9 ) ), array( 'campaign' => 'camp-1' ) ),
		array_merge( mkt10_candidate( 'low', 'campaign', $p, $now ), array( 'campaign' => 'camp-low' ) ),
	);
	$r = $arb_ctl->plan( $order( $mk( $member ) ), array(), $now );
	check_mkt10( ArbitrateSend::CONTROL === $r['top']['outcome'], 'miembro de control no recibe' );
	check_mkt10( ArbitrateSend::SKIP === $r['low']['outcome'], 'tampoco recibe la de menor prioridad ese día' );
	$r = $arb_ctl->plan( $order( $mk( $treated ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['top']['outcome'], 'miembro tratado recibe' );
	$r = $arb_ctl->plan( array( mkt10_candidate( 'auto', 'cart', $member, $now ) ), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $r['auto']['outcome'], 'el control de campaña no frena automatizaciones' );
	$out[] = json_encode( $arb_ctl->plan( $mk( $member ), array(), $now ) );

	// 10. Resultados: las compras del control cuentan en la comparación.
	$res      = new CampaignResults();
	$audience = array_slice( $people, 0, 1000 );
	$groups   = $ctl->split( 'camp-1', $audience );
	$start    = $now;
	$purch    = array();
	foreach ( $groups['treatment'] as $i => $p ) {
		if ( 0 === $i % 2 ) {
			$purch[] = array( 'person' => $p, 'order' => 'T' . $i, 'amount' => 100000, 'at' => $start + 3600 );
		}
	}
	foreach ( $groups['control'] as $i => $p ) {
		if ( 0 === $i % 10 ) {
			$purch[] = array( 'person' => $p, 'order' => 'C' . $i, 'amount' => 80000, 'at' => $start + 7200 );
		}
	}
	$expected_c = (int) ceil( count( $groups['control'] ) / 10 );
	$noise      = array(
		array( 'person' => $groups['treatment'][1], 'order' => 'T0', 'amount' => 5, 'at' => $start + 10 ), // Pedido repetido.
		array( 'person' => $groups['treatment'][1], 'order' => 'W1', 'amount' => 5, 'at' => $start - 1 ), // Antes de la ventana.
		array( 'person' => $groups['treatment'][1], 'order' => 'W2', 'amount' => 5, 'at' => $start + 30 * 86400 ), // Después.
		array( 'person' => 'ajeno', 'order' => 'X1', 'amount' => 5, 'at' => $start + 10 ), // Fuera de la audiencia.
		array( 'person' => $groups['treatment'][1], 'order' => 'N1', 'amount' => -5, 'at' => $start + 10 ), // Importe negativo.
		array( 'person' => $groups['treatment'][1], 'order' => 'F1', 'amount' => 1.5, 'at' => $start + 10 ), // Importe decimal.
	);
	$sent_set = $groups['treatment'];
	$result   = $res->compute( 'camp-1', $audience, $order( array_merge( $purch, $noise ) ), $sent_set, $start, 30, $ctl );
	$ctl_res  = $result['groups']['control'];
	$trt_res  = $result['groups']['treatment'];
	check_mkt10( $ctl_res['buyers'] === $expected_c && $ctl_res['revenue'] === $expected_c * 80000, 'las compras del control cuentan' );
	check_mkt10( $trt_res['buyers'] === (int) ceil( count( $groups['treatment'] ) / 2 ), 'compradores tratados' );
	check_mkt10( $trt_res['sent'] === count( $groups['treatment'] ) && 0 === $ctl_res['sent'], 'envíos solo al tratado' );
	check_mkt10( array( 'invalid' => 2, 'outside' => 1, 'window' => 2, 'repeated' => 1 ) === $result['ignored'], 'compras descartadas con su motivo' );
	check_mkt10( false === $result['contaminated'] && true === $result['significant'] && 'ok' === $result['reason'], 'comparación válida y significativa' );
	check_mkt10( $result['lift']['conversion_points'] > 0.3 && $result['lift']['revenue_per_person'] > 0, 'el tratado supera al control' );
	check_mkt10( $result === $res->compute( 'camp-1', array_reverse( $audience ), array_reverse( array_merge( $purch, $noise ) ), $sent_set, $start, 30, $ctl ), 'resultado reproducible y sin depender del orden' );
	$out[] = json_encode( $result );

	// 10b. Contaminación: si alguien del control recibió el mensaje, no se declara nada.
	$dirty = $res->compute( 'camp-1', $audience, $purch, array_merge( $sent_set, array( $groups['control'][0] ) ), $start, 30, $ctl );
	check_mkt10( true === $dirty['contaminated'] && null === $dirty['significant'] && 'control_contaminated' === $dirty['reason'], 'control contaminado se marca' );
	// 10c. Muestra pequeña: sin significancia.
	$small = $res->compute( 'camp-1', array_slice( $audience, 0, 40 ), $purch, array(), $start, 30, $ctl );
	check_mkt10( null === $small['significant'] && 'sample_too_small' === $small['reason'], 'muestra pequeña no es concluyente' );
	// 10d. Sin compras: conversión cero y sin varianza.
	$empty = $res->compute( 'camp-1', $audience, array(), array(), $start, 30, $ctl );
	check_mkt10( 0.0 === $empty['lift']['conversion_points'] && null === $empty['z'], 'sin compras no hay diferencia' );
	foreach ( array( array( array(), 30 ), array( $audience, 0 ), array( $audience, 91 ) ) as $bad ) {
		try {
			$res->compute( 'camp-1', $bad[0], array(), array(), $start, $bad[1], $ctl );
			check_mkt10( false, 'solicitud inválida debe fallar' );
		} catch ( InvalidArgumentException $e ) {
			check_mkt10( 'invalid_results_request' === $e->getMessage(), 'mensaje de solicitud inválida' );
		}
	}

	// 11. Composición con ContactPolicy y ReserveContact reales: el árbitro y la reserva coinciden en el tope.
	$store   = new Mkt10Reservations();
	$reserve = new ReserveContact( $store, new Mkt10Facts() );
	$hash    = hash( 'sha256', 'persona-compuesta' );
	$ref1    = 'repurchase:' . $hash . ':2026-W51';
	$ref2    = 'inactive:' . $hash . ':2026-W51';
	$subject = array( 'origin_at' => $now - 86400 );
	$d1      = $arb->decide( mkt10_candidate( $ref1, 'repurchase', $hash, $now ), array(), array(), $now );
	check_mkt10( ArbitrateSend::SEND === $d1['outcome'], 'recompra sale' );
	check_mkt10( ReserveContact::RESERVED === $reserve->reserve( $ref1, 'whatsapp', $subject ), 'la reserva acepta lo que el árbitro dejó salir' );
	check_mkt10( 'sent' === $reserve->finish( $ref1, 'whatsapp', 'sent' ), 'cierre del envío' );
	$history = array( $now );
	$later   = $now + 3600;
	$d2      = $arb->decide( mkt10_candidate( $ref2, 'inactive', $hash, $later ), array(), $history, $later );
	check_mkt10( 'weekly_limit' === $d2['reason'], 'el árbitro frena la segunda promoción de la semana' );
	check_mkt10( ReserveContact::WEEKLY_LIMIT === $reserve->reserve( $ref2, 'whatsapp', $subject ), 'la reserva coincide con el árbitro' );
	$policy = new ContactPolicy( 1 );
	$job    = array(
		'purpose'       => 'cart',
		'purpose_class' => 'marketing',
		'channel'       => 'whatsapp',
	);
	$facts  = array(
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
		'promotion_count_7d' => $cap->recent( $history, $later ),
	);
	check_mkt10( 'weekly_limit' === $policy->decide( $job, $facts, array( 'version' => 1, 'cart_enabled' => true ), $later ), 'ContactPolicy coincide con la cuenta del tope' );
	$facts['promotion_count_7d'] = $cap->recent( array(), $later );
	check_mkt10( 'allowed' === $policy->decide( $job, $facts, array( 'version' => 1, 'cart_enabled' => true ), $later ), 'sin historia, ContactPolicy deja pasar' );
	$out[] = json_encode( array( $d1, $d2 ) );

	return hash( 'sha256', implode( '|', $out ) );
}

$first  = mkt10_run( false );
$second = mkt10_run( true );
check_mkt10( $first === $second, 'las decisiones no dependen del orden de entrada ni de una ejecución previa' );
check_mkt10( $first === mkt10_run( false ), 'la suite se repite sin residuos' );
echo "MKT10 OK\n";

<?php
/** MKT15: temporada, segundo paso, paradas por respuesta o compra, reprogramación y reintentos. Reloj fijo; nada se envía. */
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/support/Lote12Doubles.php';

use BSC\Chat\Application\Outreach\AdvanceSequence;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\Sequence;

$clock     = new L12Clock( l12_at( '2026-11-23 10:00' ) );
$store     = new L12Campaigns();
$followups = new L12Followups();
$agenda    = new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) );

// Secuencia de dos pasos.
$states   = array();
$signals  = array();
$quiet    = array( 'purchased_at' => null, 'replied_at' => null, 'opted_out' => false, 'open_issue' => false );
$sequence = new AdvanceSequence(
	$followups,
	$clock,
	$agenda,
	new Sequence(),
	static function ( array $scope, string $thread ) use ( &$signals, $quiet ): array { return $signals[ $thread ] ?? $quiet; },
	static function ( array $scope, string $id ) use ( &$states ): ?array { return $states[ $id ] ?? null; },
	static function ( array $scope, array $row ) use ( &$states ): void { $states[ $row['id'] ] = $row; }
);
$open     = static function ( int $n ) use ( $sequence, $clock ): array {
	$request = array( 'id' => l12_uuid( 10 + $n ), 'thread_id' => l12_uuid( 20 + $n ), 'purpose' => 'replenish', 'due_at' => gmdate( 'Y-m-d\TH:i:s\Z', $clock->time ) );
	$sequence->start( L12_SCOPE, $request );
	return $request;
};

// Primer envío simulado y respuesta: el segundo queda cancelado.
$one = $open( 1 );
$sequence->start( L12_SCOPE, $one );
l12_check( 1 === count( $followups->jobs ), 'abrir dos veces deja un trabajo' );
l12_check( 'send' === $sequence->before_send( L12_SCOPE, $one['id'] )['status'], 'sale el primer paso' );
l12_check( 'in_flight' === $sequence->before_send( L12_SCOPE, $one['id'] )['status'], 'con un envío abierto no sale otro' );
l12_check( 'recorded' === $sequence->finished( L12_SCOPE, $one['id'], 'sent' ), 'primer envío registrado' );
$second = $followups->jobs[ AdvanceSequence::job_id( $one['id'], 2 ) ];
l12_check( 'scheduled' === $second['status'] && strtotime( $second['due_at'] ) === $clock->time + Sequence::DEFAULT_WAIT, 'el segundo espera tres días' );
$clock->time                  += 3600;
$signals[ $one['thread_id'] ]  = array( 'replied_at' => $clock->time ) + $quiet;
$sequence->stop( L12_SCOPE, $one['id'], 'replied' );
l12_check( array() === $followups->live( $one['thread_id'] ), 'la respuesta cancela el segundo paso' );
$clock->time += Sequence::DEFAULT_WAIT;
$after        = $sequence->before_send( L12_SCOPE, $one['id'] );
l12_check( 'stopped' === $after['status'] && 'replied' === $after['reason'], 'no despierta después' );

// Reintento tras fallo claro, con la baja posterior por delante.
$two  = $open( 2 );
$sequence->before_send( L12_SCOPE, $two['id'] );
l12_check( 'released' === $sequence->finished( L12_SCOPE, $two['id'], 'failed' ), 'fallo claro libera el paso' );
$jobs = count( $followups->jobs );
l12_check( 'send' === $sequence->before_send( L12_SCOPE, $two['id'] )['status'] && count( $followups->jobs ) === $jobs, 'el reintento usa el mismo trabajo' );
$sequence->finished( L12_SCOPE, $two['id'], 'failed' );
$signals[ $two['thread_id'] ] = array( 'opted_out' => true ) + $quiet;
l12_check( 'opted_out' === $sequence->before_send( L12_SCOPE, $two['id'] )['reason'], 'la baja posterior detiene el reintento' );

// Tope global y compra.
$three = $open( 3 );
$followups->facts[ $three['thread_id'] ] = array( 'promotion_count_7d' => 1 );
l12_check( 'stopped' === $sequence->before_send( L12_SCOPE, $three['id'] )['status'] && array() === $followups->live( $three['thread_id'] ), 'el tope global detiene la secuencia' );
$four                          = $open( 4 );
$clock->time                  += 60;
$signals[ $four['thread_id'] ] = array( 'purchased_at' => $clock->time ) + $quiet;
l12_check( 'purchased' === $sequence->before_send( L12_SCOPE, $four['id'] )['reason'], 'la compra excluye' );

// Campaña de temporada: hora local, motivo visible, respuesta, reprogramación y fechas vencidas.
$clock->time = l12_at( '2026-11-26 12:00' );
$followups   = new L12Followups();
for ( $customer = 1; $customer <= 3; ++$customer ) {
	$store->person( $customer );
}
$planner  = new ScheduleCampaign( $store, $followups, new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) ), $clock, static fn(): array => array() );
$season   = $store->ready( 1, l12_at( '2026-11-26 22:00' ), $clock->time );
$result   = $planner->schedule( L12_SCOPE, $season->id );
l12_check( $result['due_at'] === gmdate( 'Y-m-d\TH:i:s\Z', l12_at( '2026-11-27 09:00' ) ), 'fuera de horario pasa a las 9:00 de Bogotá' );
$one_id   = l12_uuid( 1001 );
$thread   = $store->directory[ $one_id ]['thread_id'];
$store->directory[ $one_id ]['asked_at'] = $clock->time + 60;
$planner->advance( L12_SCOPE, $season->id );
l12_check( 'replied' === $store->member( $season->id, $one_id )['reason'] && array() === $followups->live( $thread ), 'quien respondió queda excluido antes de vencer' );

$planner->pause( L12_SCOPE, $season->id );
$planner->reschedule( L12_SCOPE, $season->id, l12_at( '2026-11-28 09:00' ) );
$planner->resume( L12_SCOPE, $season->id );
$planner->resume( L12_SCOPE, $season->id );
foreach ( array( 1002, 1003 ) as $n ) {
	$live = $followups->live( $store->directory[ l12_uuid( $n ) ]['thread_id'] );
	l12_check( 1 === count( $live ) && $live[0]['due_at'] === gmdate( 'Y-m-d\TH:i:s\Z', l12_at( '2026-11-28 09:00' ) ), 'reprogramar deja un trabajo vigente' );
}
$clock->time = l12_at( '2026-11-28 20:00' );
$planner->advance( L12_SCOPE, $season->id );
l12_check( 'deferred_hours' === $store->member( $season->id, l12_uuid( 1002 ) )['reason'], 'el motivo del bloqueo queda visible' );
$clock->time = l12_at( '2026-12-05 10:00' );
$planner->advance( L12_SCOPE, $season->id );
l12_check( 'expired_window' === $store->member( $season->id, l12_uuid( 1002 ) )['reason'], 'un trabajo atrasado no despierta' );
l12_check( 'completed' === $store->find( L12_SCOPE, $season->id )->state, 'sin pendientes la campaña cierra' );

$archived = $store->find( L12_SCOPE, $season->id )->archived( $clock->time );
$store->update( $archived, $archived->version - 1 );
$before = $followups->jobs;
l12_check( 'archived' === $planner->advance( L12_SCOPE, $season->id )['status'] && $before === $followups->jobs, 'archivada no despierta' );

$late = $store->ready( 2, $clock->time + 60, $clock->time );
$clock->time += ScheduleCampaign::STALE_AFTER + 3600;
l12_rejects( static fn() => $planner->schedule( L12_SCOPE, $late->id ), 'send_at_past', 'una fecha pasada no se programa' );

echo "MKT15 OK\n";

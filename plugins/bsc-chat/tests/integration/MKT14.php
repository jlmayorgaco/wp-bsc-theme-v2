<?php
/** MKT14: control estable, un solo canal, permiso y tope antes de cada paso. Datos sintéticos; nada se envía. */
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/support/Lote12Doubles.php';

use BSC\Chat\Application\Outreach\ChooseChannel;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Outreach\ControlGroup;

const MKT14_SECRET = 'secreto-sintetico-mkt14';

$clock     = new L12Clock( l12_at( '2026-03-02 10:00' ) );
$store     = new L12Campaigns();
$followups = new L12Followups();
$capped    = array();
for ( $customer = 1; $customer <= 60; ++$customer ) {
	$store->person( $customer );
}
$campaign = $store->ready( 1, $clock->time + 3600, $clock->time );

// Un proceso nuevo reconstruye los casos de uso sobre el mismo estado guardado.
$boot = static function ( int $basis_points ) use ( $store, $followups, $clock, &$capped ): ScheduleCampaign {
	return new ScheduleCampaign(
		$store,
		$followups,
		new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) ),
		$clock,
		static fn(): array => array(),
		0 === $basis_points ? null : new ControlGroup( MKT14_SECRET, $basis_points ),
		null,
		static function ( array $member ) use ( &$capped ): string {
			return isset( $capped[ $member['customer_id'] ] ) ? 'weekly_limit' : '';
		}
	);
};

// Quién cae en control sale del reparto real, no de una lista escrita en la prueba.
$rule     = new ControlGroup( MKT14_SECRET, 2000 );
$expected = array_values( array_filter( range( 1, 60 ), static fn( int $c ): bool => $rule->holds_out( $campaign->id, ControlGroup::customer_key( $c ) ) ) );
l12_check( count( $expected ) > 0 && count( $expected ) < 60, 'el fixture del 20 % deja control y tratamiento' );
$treated = array_values( array_diff( range( 1, 60 ), $expected ) );
l12_check( count( $treated ) >= 5, 'hay suficientes personas tratadas para los casos' );

$planner = $boot( 2000 );
$preview = $planner->preview( L12_SCOPE, $campaign->id );
l12_check( $preview['control'] === count( $expected ) && $preview['recipients'] === count( $treated ) && array() === $followups->jobs, 'la vista previa cuenta el control sin escribir' );

$result = $planner->schedule( L12_SCOPE, $campaign->id );
l12_check( ( $result['skipped']['control_group'] ?? 0 ) === count( $expected ) && count( $followups->jobs ) === count( $treated ), 'el control no recibe trabajo' );

// Reinicio con otra proporción: la pertenencia guardada manda y repetir no duplica.
$planner = $boot( 0 );
foreach ( $expected as $customer ) {
	l12_check( $planner->held_out( L12_SCOPE, $campaign->id, $customer ), 'el control sobrevive al reinicio' );
}
l12_check( ! $planner->held_out( L12_SCOPE, $campaign->id, $treated[0] ), 'una persona tratada no figura como control' );
l12_check( 'exists' === $planner->schedule( L12_SCOPE, $campaign->id )['status'] && count( $followups->jobs ) === count( $treated ), 'repetir no crea trabajos' );

// Ningún canal: la compuerta de ChooseChannel consulta la pertenencia antes de WhatsApp y antes del correo.
$rows     = array();
$rejected = array();
$claims   = 0;
$ledger   = array(
	'claim'    => static function ( string $key, string $channel, string $token ) use ( &$rows, &$claims ): string {
		if ( isset( $rows[ $key ] ) && 'released' !== $rows[ $key ]['state'] ) {
			return $rows[ $key ]['state'];
		}
		++$claims;
		$rows[ $key ] = array( 'channel' => $channel, 'token' => $token, 'state' => 'held' );
		return 'won';
	},
	'current'  => static function ( string $key ) use ( &$rows ): ?array { return $rows[ $key ] ?? null; },
	'settle'   => static function ( string $key, string $token, string $state ) use ( &$rows ): bool {
		if ( ( $rows[ $key ]['token'] ?? null ) !== $token ) { return false; }
		$rows[ $key ]['state'] = $state;
		return true;
	},
	'rejected' => static function ( string $key ) use ( &$rejected ): array { return $rejected[ $key ] ?? array(); },
	'reject'   => static function ( string $key, string $channel ) use ( &$rejected ): void { $rejected[ $key ][] = $channel; },
);
$people   = array();
foreach ( range( 1, 60 ) as $customer ) {
	$people[ hash( 'sha256', 'persona-sintetica-' . $customer ) ] = $customer;
}
$keys     = array_flip( $people );
$channel  = array( 'whatsapp_sendable' => true, 'email_authorized' => true );
$facts    = static function () use ( &$channel ): array {
	return array( 'withdrawn' => false, 'issue_open' => false, 'whatsapp_authorized' => true, 'whatsapp_sendable' => $channel['whatsapp_sendable'], 'email_authorized' => $channel['email_authorized'], 'email_present' => true );
};
$chooser  = static function () use ( $ledger, $facts, $boot, $people, $campaign ): ChooseChannel {
	$planner = $boot( 0 );
	return new ChooseChannel( $ledger, \Closure::fromCallable( $facts ), null, static fn( string $id, string $person ): string => $planner->held_out( L12_SCOPE, $campaign->id, $people[ $person ] ) ? 'control_group' : '' );
};
foreach ( array( true, false ) as $sendable ) {
	$channel['whatsapp_sendable'] = $sendable;
	$choice                       = $chooser()->choose( $campaign->id, $keys[ $expected[0] ] );
	l12_check( 'none' === $choice['status'] && 'control_group' === $choice['reason'] && '' === $choice['channel'], 'control: ningún canal, tampoco correo de respaldo' );
}
l12_check( 0 === $claims, 'el control no reserva nada' );
$channel['whatsapp_sendable'] = true;

// WhatsApp incierto: queda para conciliar y no lanza correo, ni después de reiniciar.
$first = $chooser();
l12_check( 'whatsapp' === $first->choose( $campaign->id, $keys[ $treated[0] ] )['channel'], 'la persona tratada sale por WhatsApp' );
l12_check( 'reconcile' === $first->finish( $campaign->id, $keys[ $treated[0] ], 'ambiguous' ), 'ambiguo se concilia' );
$channel['whatsapp_sendable'] = false;
$again                        = $chooser()->choose( $campaign->id, $keys[ $treated[0] ] );
l12_check( 'reconcile' === $again['status'] && 'whatsapp' === $again['channel'], 'incierto no cambia de canal' );
$channel['whatsapp_sendable'] = true;

// Fallo definitivo: el correo exige su propio permiso.
$failing = $chooser();
$failing->choose( $campaign->id, $keys[ $treated[1] ] );
l12_check( 'released' === $failing->finish( $campaign->id, $keys[ $treated[1] ], 'failed' ), 'el fallo claro libera' );
$channel['email_authorized'] = false;
$denied                      = $chooser()->choose( $campaign->id, $keys[ $treated[1] ] );
l12_check( 'none' === $denied['status'] && 'channel_blocked' === $denied['reason'], 'sin permiso de correo no hay respaldo' );
$channel['email_authorized'] = true;
l12_check( 'email' === $chooser()->choose( $campaign->id, $keys[ $treated[1] ] )['channel'], 'con permiso propio sí' );

// Interrupción con la reserva tomada: el proceso siguiente no envía.
$chooser()->choose( $campaign->id, $keys[ $treated[2] ] );
l12_check( 'busy' === $chooser()->choose( $campaign->id, $keys[ $treated[2] ] )['status'], 'reserva abierta no se repite' );

// Antes de cada paso se vuelven a leer consentimiento, supresión y tope.
$thread  = static fn( int $customer ): string => $store->directory[ l12_uuid( 1000 + $customer ) ]['thread_id'];
$withdrawn = $treated[2];
$capper    = $treated[3];
$followups->facts[ $thread( $withdrawn ) ] = array( 'withdrawn' => true );
$capped[ $capper ]                         = true;
$clock->time += 3600;
$planner      = $boot( 0 );
$planner->advance( L12_SCOPE, $campaign->id );
l12_check( 'permission_missing' === $store->member( $campaign->id, l12_uuid( 1000 + $withdrawn ) )['reason'], 'la baja posterior bloquea' );
l12_check( 'weekly_limit' === $store->member( $campaign->id, l12_uuid( 1000 + $capper ) )['reason'], 'el tope compartido bloquea' );
l12_check( array() === $followups->live( $thread( $capper ) ), 'el tope no deja trabajo vivo' );
l12_check( 'allowed' === $store->member( $campaign->id, l12_uuid( 1000 + $treated[4] ) )['reason'], 'el resto sigue permitido' );
foreach ( $expected as $customer ) {
	l12_check( 'skipped' === $store->member( $campaign->id, l12_uuid( 1000 + $customer ) )['state'] && array() === $followups->live( $thread( $customer ) ), 'el control sigue sin trabajo tras avanzar' );
}
$jobs = count( $followups->jobs );
$planner->advance( L12_SCOPE, $campaign->id );
l12_check( count( $followups->jobs ) === $jobs, 'avanzar dos veces no duplica' );

// Un control que no se puede leer no deja pasar nada.
$broken = new ChooseChannel( $ledger, \Closure::fromCallable( $facts ), null, static function (): string { throw new RuntimeException( 'sin almacén' ); } );
l12_check( 'error' === $broken->choose( $campaign->id, $keys[ $treated[4] ] )['status'], 'compuerta caída bloquea' );

echo "MKT14 OK\n";

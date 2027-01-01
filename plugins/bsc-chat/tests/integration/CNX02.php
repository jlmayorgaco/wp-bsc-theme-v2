<?php
/**
 * CNX02: ciclo de campaña por versión, compuertas del servidor y prueba local. Controlador, programador y compuertas de
 * `Module` reales; configuración sintética por variables de entorno. Nada se envía.
 */
declare(strict_types=1);
require_once dirname( __DIR__ ) . '/support/Lote12Doubles.php';

// Única función de WordPress que usa la compuerta de aprobación.
$GLOBALS['cnx02_options'] = array();
function get_option( string $name, mixed $fallback = false ): mixed { return $GLOBALS['cnx02_options'][ $name ] ?? $fallback; }

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\BuildAudience;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Outreach\CampaignLimits;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Http\CampaignsController;
use BSC\Chat\Http\Errors;
use BSC\Chat\Infrastructure\Meta\TemplateRegistry;
use BSC\Chat\Module;

/** Código público del rechazo, venga del controlador o del caso de uso. */
function cnx02_rejects( callable $run, string $code, string $what ): void {
	try {
		$run();
	} catch ( Errors $error ) {
		l12_check( ( new ReflectionProperty( $error, 'code_name' ) )->getValue( $error ) === $code, $what );
		return;
	} catch ( OperationRejected $rejected ) {
		l12_check( $rejected->reason === $code, $what . ' (llegó ' . $rejected->reason . ')' );
		return;
	}
	l12_check( false, $what . ' (no rechazó)' );
}

$env = static function ( array $values ): void {
	foreach ( array( 'CONTROL_BP', 'BUDGET_COP', 'UNIT_COST_COP', 'MAX_RECIPIENTS' ) as $name ) {
		putenv( 'BSC_CHAT_CAMPAIGN_' . $name . ( isset( $values[ $name ] ) ? '=' . $values[ $name ] : '' ) );
	}
};
$env( array() );

$clock     = new L12Clock( l12_at( '2026-03-02 10:00' ) );
$store     = new L12Campaigns();
$followups = new L12Followups();
$bought    = array();
for ( $customer = 1; $customer <= 4; ++$customer ) {
	$store->person( $customer );
	$bought[ $customer ] = $clock->time - 90 * 86400;
}
$buyers   = static function ( int $since ) use ( &$bought ): array {
	return array_keys( array_filter( $bought, static fn( int $at ): bool => $at >= $since ) );
};
$approval = ( new ReflectionMethod( Module::class, 'campaign_approval' ) )->getClosure();
$planner  = new ScheduleCampaign( $store, $followups, new ScheduleFollowup( $followups, $clock, new ContactPolicy( 1 ) ), $clock, $buyers, null, $approval );
$sink     = array();
// El depósito vive fuera de la fábrica: una función flecha copiaría `$sink` y la comprobación miraría otro arreglo.
$deposit  = static function ( array $scope, string $text ) use ( &$sink ): bool {
	$sink[] = $text;
	return true;
};
$control  = static fn( ?CampaignLimits $limits ): CampaignsController => new CampaignsController(
	$store,
	new BuildAudience( $store, $clock, $buyers, static fn(): array => array() ),
	$planner,
	$clock,
	1,
	2,
	null,
	$limits,
	$deposit
);
$api      = $control( null );

$text   = 'Hola. Tenemos novedades. Responde BAJA para no recibir más.';
$fields = array( 'name' => 'Regreso sintético', 'kind' => 'lapsed', 'days' => 60, 'body' => $text, 'send_at' => gmdate( 'c', $clock->time + 7200 ) );

cnx02_rejects( static fn() => $api->create( 7, array(), array( 'body' => 'Hola [[nombre]]. BAJA' ) + $fields ), 'invalid_request', 'una variable sin rellenar no se guarda' );
$created = $api->create( 7, array(), $fields );
$id      = array( 'campaign_id' => $created['id'] );
l12_check( 'draft' === $created['state'] && 1 === $created['version'], 'borrador versión 1' );

// Editar exige la versión vigente y devuelve a borrador sin audiencia.
$api->audience( 7, $id, array( 'version' => 1 ) );
$edited = $api->update( 7, $id, array( 'version' => 2, 'name' => 'Regreso editado' ) + $fields );
l12_check( 'draft' === $edited['state'] && 0 === $edited['audience_size'] && null === $edited['built_at'] && 3 === $edited['version'], 'editar pierde la audiencia' );
cnx02_rejects( static fn() => $api->update( 7, $id, array( 'version' => 2 ) + $fields ), 'conflict', 'editar con versión vieja' );
$api->audience( 7, $id, array( 'version' => 3 ) );
cnx02_rejects( static fn() => $api->schedule( 7, $id, array( 'version' => 3 ) ), 'conflict', 'programar con versión vieja' );

// Compuertas del servidor, en orden: presupuesto, tope, plantilla, texto aprobado.
$members = static fn(): array => array_column( $store->members( L12_SCOPE, $id['campaign_id'] ), 'state' );
$blocked = static function ( string $code ) use ( $api, $id, $followups, $members ): void {
	l12_check( $api->preview( 7, $id, array() )['blocked'] === $code, 'la vista previa explica ' . $code );
	cnx02_rejects( static fn() => $api->schedule( 7, $id, array( 'version' => 4 ) ), 'conflict', 'programar bloqueado por ' . $code );
	l12_check( array() === $followups->jobs && array_fill( 0, 4, 'pending' ) === $members(), 'bloqueo sin efectos: ' . $code );
};
$blocked( 'budget_missing' );
$env( array( 'BUDGET_COP' => '100000', 'UNIT_COST_COP' => '500' ) );
$blocked( 'limit_missing' );
$env( array( 'BUDGET_COP' => '100000', 'UNIT_COST_COP' => '500', 'MAX_RECIPIENTS' => '3' ) );
$blocked( 'limit_exceeded' );
$env( array( 'BUDGET_COP' => '1000', 'UNIT_COST_COP' => '500', 'MAX_RECIPIENTS' => '10' ) );
$blocked( 'budget_exceeded' );
$env( array( 'BUDGET_COP' => '100000', 'UNIT_COST_COP' => '500', 'MAX_RECIPIENTS' => '10' ) );
$blocked( 'template_missing' );

$registry = new TemplateRegistry( array(), static function ( array $rows ): void { $GLOBALS['cnx02_options']['bsc_chat_template_registry'] = $rows; } );
$template = array( 'name' => 'regreso_sintetico', 'category' => 'MARKETING', 'language' => 'es', 'draft_id' => 'borrador-1', 'text' => $text, 'variables' => array() );
$registry->reserve( $template, $clock->time );
$registry->link_campaign( $id['campaign_id'], 'regreso_sintetico' );
$registry->submitted( 'regreso_sintetico', 'meta-sintetico-1', 'PENDING', null, $clock->time );
$blocked( 'template_not_approved' );
$registry->apply_meta_status( 'regreso_sintetico', 'meta-sintetico-1', 'APPROVED', null, null, $clock->time + 1 );
$other = new TemplateRegistry( array( 'regreso_sintetico' => array( 'text' => 'Otro texto. BAJA' ) + $registry->get( 'regreso_sintetico' ) ) );
l12_check( 'template_changed' === $other->gate_campaign( $id['campaign_id'], $text )['code'], 'texto distinto al aprobado bloquea' );
$env( array( 'CONTROL_BP' => '9000', 'BUDGET_COP' => '100000', 'UNIT_COST_COP' => '500', 'MAX_RECIPIENTS' => '10' ) );
$blocked( 'control_invalid' );
$env( array( 'BUDGET_COP' => '100000', 'UNIT_COST_COP' => '500', 'MAX_RECIPIENTS' => '10' ) );

// Vista previa con costo y exclusiones, sin escribir.
$store->directory[ l12_uuid( 1004 ) ]['marketing'] = false;
$preview = $control( CampaignLimits::from_strings( '100000', '500', '10' ) )->preview( 7, $id, array() );
l12_check( 4 === $preview['audience'] && 3 === $preview['recipients'] && 1 === $preview['excluded']['permission_missing'], 'la audiencia descuenta a quien retiró el permiso' );
l12_check( 1500 === $preview['estimated_cost'] && 100000 === $preview['budget'] && '' === $preview['blocked'] && array() === $followups->jobs, 'costo visible y nada escrito' );

// Prueba: solo al depósito local.
$captured = $api->test( 7, $id, array( 'version' => 4 ) );
l12_check( 'local_sink' === $captured['destination'] && array( $text ) === $sink && array() === $followups->jobs, 'la prueba no crea envíos' );

$scheduled = $api->schedule( 7, $id, array( 'version' => 4 ) );
l12_check( 3 === $scheduled['scheduled'] && 3 === count( $followups->jobs ), 'un trabajo por persona' );
$version = $scheduled['campaign']['version'];
cnx02_rejects( static fn() => $api->update( 7, $id, array( 'version' => $version ) + $fields ), 'conflict', 'programada no se edita' );
cnx02_rejects( static fn() => $api->lifecycle( 7, $id, array( 'version' => $version, 'action' => 'archive' ) ), 'conflict', 'programada no se archiva' );

// Pausar con un envío en curso: cancela lo pendiente y deja lo incierto para conciliar.
$flying                                 = array_key_first( $followups->jobs );
$followups->jobs[ $flying ]['status']   = 'uncertain';
$paused                                 = $api->lifecycle( 7, $id, array( 'version' => $version, 'action' => 'pause' ) );
l12_check( 2 === $paused['cancelled_jobs'] && 1 === $paused['in_flight'] && 'paused' === $paused['campaign']['state'], 'pausa concilia lo que está en curso' );
l12_check( 0 === $api->lifecycle( 7, $id, array( 'version' => $version, 'action' => 'pause' ) )['cancelled_jobs'], 'pausar dos veces no cambia nada' );
$clock->time += 7200;
$planner->advance( L12_SCOPE, $id['campaign_id'] );
l12_check( 'uncertain' === $followups->jobs[ $flying ]['status'] && 3 === count( $followups->jobs ), 'en pausa nada despierta' );

// Duplicar: borrador nuevo sin audiencia, envíos ni aprobación.
$paused_version = $store->find( L12_SCOPE, $id['campaign_id'] )->version;
$copy           = $api->lifecycle( 7, $id, array( 'version' => $paused_version, 'action' => 'duplicate' ) )['campaign'];
l12_check( $copy['id'] !== $id['campaign_id'] && 'draft' === $copy['state'] && 0 === $copy['audience_size'] && array() === $store->members( L12_SCOPE, $copy['id'] ), 'la copia no trae audiencia ni envíos' );
$api->audience( 7, array( 'campaign_id' => $copy['id'] ), array( 'version' => 1 ) );
l12_check( 'template_missing' === $api->preview( 7, array( 'campaign_id' => $copy['id'] ), array() )['blocked'], 'la copia no hereda la aprobación' );

// Reprogramar y reanudar: un trabajo nuevo por persona pendiente; lo incierto no se repite.
cnx02_rejects( static fn() => $api->lifecycle( 7, $id, array( 'version' => $paused_version, 'action' => 'reschedule' ) ), 'invalid_request', 'reprogramar sin hora' );
cnx02_rejects( static fn() => $api->lifecycle( 7, $id, array( 'version' => $paused_version, 'action' => 'reschedule', 'send_at' => gmdate( 'c', $clock->time - 60 ) ) ), 'invalid_request', 'hora pasada' );
$moved = $api->lifecycle( 7, $id, array( 'version' => $paused_version, 'action' => 'reschedule', 'send_at' => gmdate( 'c', $clock->time + 3600 ) ) );
$api->lifecycle( 7, $id, array( 'version' => $moved['campaign']['version'], 'action' => 'resume' ) );
$live = array_filter( $followups->jobs, static fn( array $job ): bool => in_array( $job['status'], array( 'scheduled', 'held' ), true ) );
l12_check( 2 === count( $live ) && 2 === count( array_unique( array_column( $live, 'thread_id' ) ) ), 'un solo trabajo vigente por persona' );

// Cancelar respeta lo incierto, y mientras quede abierto no se archiva.
$current = $store->find( L12_SCOPE, $id['campaign_id'] )->version;
$api->cancel( 7, $id, array( 'version' => $current ) );
l12_check( 'uncertain' === $followups->jobs[ $flying ]['status'], 'cancelar no borra lo incierto' );
$closed = $store->find( L12_SCOPE, $id['campaign_id'] )->version;
cnx02_rejects( static fn() => $api->lifecycle( 7, $id, array( 'version' => $closed, 'action' => 'archive' ) ), 'conflict', 'con un envío por conciliar no se archiva' );

// La pasada periódica concilia una cancelada cuando llega el resultado, sin crear trabajos.
$waiting = static fn(): array => array_values( array_filter( $store->members( L12_SCOPE, $id['campaign_id'] ), static fn( array $member ): bool => $member['job_id'] === $flying ) )[0];
$errors  = 0;
$failed  = static function () use ( &$errors ): void { ++$errors; };
$planner->sweep( L12_SCOPE, $failed );
l12_check( 'scheduled' === $waiting()['state'] && 'reconcile' === $waiting()['reason'], 'sin resultado sigue por conciliar' );
$jobs                                 = count( $followups->jobs );
$followups->jobs[ $flying ]['status'] = 'sent';
$planner->sweep( L12_SCOPE, $failed );
l12_check( 'sent' === $waiting()['state'] && count( $followups->jobs ) === $jobs && 0 === $errors, 'la cancelada se concilia sin trabajos nuevos' );
l12_check( array() === $store->unsettled( L12_SCOPE ), 'nada queda por conciliar' );

// Conciliada, se archiva; repetirlo es idempotente y después nada se prueba.
$archived = $api->lifecycle( 7, $id, array( 'version' => $closed, 'action' => 'archive' ) );
l12_check( 'archived' === $archived['status'] && 'archived' === $api->lifecycle( 7, $id, array( 'version' => $closed, 'action' => 'archive' ) )['status'], 'archivar dos veces' );
cnx02_rejects( static fn() => $api->test( 7, $id, array( 'version' => $archived['campaign']['version'] ) ), 'conflict', 'archivada no se prueba' );
cnx02_rejects( static fn() => $api->lifecycle( 7, $id, array( 'version' => $archived['campaign']['version'], 'action' => 'resume' ) ), 'conflict', 'archivada no despierta' );
l12_check( 1 === count( $sink ), 'ningún otro texto salió' );

$env( array() );
echo "CNX02 OK\n";

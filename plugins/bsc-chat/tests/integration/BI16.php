<?php
/**
 * BI16: encuesta de satisfacción al cierre y ensayo de guion con grupo de control.
 *
 * Puertos en memoria, reloj fijo, semilla fija y datos sintéticos. Sin red, sin WordPress y sin base de datos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			require_once $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\AfterSales\Survey;
use BSC\Chat\Application\Analytics\ScriptExperiment;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Rating;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

$passed = 0;
function check_bi16( bool $condition, string $what ): void {
	global $passed;
	if ( ! $condition ) {
		throw new RuntimeException( 'BI16: ' . $what );
	}
	++$passed;
}

function throws_bi16( callable $operation, string $class, string $message, string $what ): void {
	try {
		$operation();
	} catch ( Throwable $error ) {
		check_bi16( $error instanceof $class && $message === $error->getMessage(), $what . ' (' . get_class( $error ) . ': ' . $error->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( 'BI16: sin excepción en ' . $what );
}

/** Estado en memoria: reservas, respuestas, cola y parada del ensayo. */
final class Bi16World implements UnitOfWork {
	/** @var array<string,string> */
	public array $asked = array();
	/** @var array<string,int> */
	public array $answers = array();
	/** @var list<array{thread:string,text:string}> */
	public array $queue = array();
	public bool $enabled = false;
	public bool $fail_enqueue = false;
	/** @var array<string,mixed> */
	public array $facts = array();
	public ?string $halted = null;
	public int $halts = 0;
	public int $reads = 0;

	public function run_or_join( callable $operation ): mixed {
		return $this->run( $operation );
	}
	public function run( callable $operation ): mixed {
		$before = array( $this->asked, $this->answers, $this->queue );
		try {
			return $operation();
		} catch ( Throwable $error ) {
			list( $this->asked, $this->answers, $this->queue ) = $before;
			throw $error;
		}
	}
}

/** Textos aprobados leídos de las fuentes Markdown. */
final class Bi16Copy implements ReplyComposer {
	public function __construct( private ?string $override = null ) {}
	public function render( string $template, array $variables = array() ): string {
		if ( null !== $this->override ) {
			return $this->override;
		}
		if ( 1 !== preg_match( '/^[a-z-]+$/D', $template ) ) {
			throw new InvalidArgumentException( 'template' );
		}
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $template . '.md' );
	}
}

$clock  = new FixedClock( new DateTimeImmutable( '2026-03-10T12:00:00Z' ) );
$rule   = array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() );
$policy = new ChannelPolicy( $clock, array( 'whatsapp' => array( 'a' => $rule ), 'instagram' => array( 'a' => $rule ) ) );
$world  = new Bi16World();
$base   = array(
	'channel'        => 'whatsapp',
	'account'        => 'a',
	'sender'         => 's',
	'last_inbound'   => $clock->now()->modify( '-1 hour' ),
	'permission'     => true,
	'opted_out'      => false,
	'open_complaint' => false,
	'human_active'   => false,
);
$world->facts = $base;
$survey       = new Survey(
	$world,
	new WindowStatus( $policy, $clock ),
	$clock,
	static fn(): bool => $world->enabled,
	static function ( Conversation $t ) use ( $world ): array {
		++$world->reads;
		return $world->facts;
	},
	static function ( Conversation $t, DateTimeImmutable $at ) use ( $world ): bool {
		if ( isset( $world->asked[ $t->id ] ) ) {
			return false;
		}
		$world->asked[ $t->id ] = $at->format( 'c' );
		return true;
	},
	static function ( Conversation $t, string $text ) use ( $world ): void {
		if ( $world->fail_enqueue ) {
			throw new RuntimeException( 'enqueue_failed' );
		}
		$world->queue[] = array(
			'thread' => $t->id,
			'text'   => $text,
		);
	},
	static function ( Conversation $t, Rating $r, DateTimeImmutable $at ) use ( $world ): string {
		if ( ! isset( $world->asked[ $t->id ] ) ) {
			return 'not_asked';
		}
		if ( isset( $world->answers[ $t->id ] ) ) {
			return 'duplicate';
		}
		$world->answers[ $t->id ] = $r->score;
		return 'recorded';
	}
);
$copy = new Bi16Copy();
$now  = $clock->now();

/** Hilo atendido por una asesora y cerrado con las transiciones reales del dominio. */
$closed = static fn( string $id ): Conversation => ( new Conversation( $id, 'identity-' . $id, 1, ConversationState::Human, 2 ) )->resolve( $now );

// ---------------------------------------------------------------- Encuesta
// Texto aprobado: una sola pregunta, sin incentivos.
$question = Survey::question( $copy );
check_bi16( 1 === substr_count( $question, '?' ) && str_contains( $question, '1' ) && str_contains( $question, '5' ), 'pregunta aprobada de rating.md' );
throws_bi16( static fn() => Survey::question( new Bi16Copy( '¿Te gustó? ¿Nos recomiendas?' ) ), DomainException::class, 'invalid_survey_text', 'dos preguntas' );
throws_bi16( static fn() => Survey::question( new Bi16Copy( '¿Cómo te fue? Califica y gana un cupón.' ) ), DomainException::class, 'invalid_survey_text', 'incentivo' );
throws_bi16( static fn() => Survey::question( new Bi16Copy( '' ) ), DomainException::class, 'invalid_survey_text', 'vacía' );

// Apagada por defecto: no lee hechos ni reserva.
$t1 = $closed( 't1' );
check_bi16( 'off' === $survey->ask( $t1, $copy ) && 0 === $world->reads && array() === $world->asked && array() === $world->queue, 'apagada por defecto' );
check_bi16( 'off' === $survey->answer( $t1, 'rating:5' ) && array() === $world->answers, 'respuesta apagada' );
$world->enabled = true;

// Solo con la conversación cerrada.
check_bi16( 'not_closed' === $survey->ask( new Conversation( 'open', 'identity-open', 1 ), $copy ), 'hilo con el bot' );
check_bi16( 'not_closed' === $survey->ask( new Conversation( 'human', 'identity-human', 1, ConversationState::Human, 2 ), $copy ), 'asesora atendiendo el hilo' );
check_bi16( 'not_closed' === $survey->ask( ( new Conversation( 'wait', 'identity-wait', 1 ) )->request_human( 'question', $now ), $copy ), 'en espera de asesora' );
check_bi16( array() === $world->asked, 'nada reservado sin cierre' );

// Bloqueos: asesora atendiendo a la persona en otro hilo, reclamo, baja, permiso y ventana.
foreach ( array(
	'human_attending' => array( 'human_active' => true ),
	'open_complaint'  => array( 'open_complaint' => true ),
	'opted_out'       => array( 'opted_out' => true ),
	'no_permission'   => array( 'permission' => false ),
	'outside_window'  => array( 'last_inbound' => $now->modify( '-25 hours' ) ),
) as $reason => $change ) {
	$world->facts = $change + $base;
	check_bi16( $reason === $survey->ask( $t1, $copy ) && array() === $world->asked, 'bloqueo ' . $reason );
}
$world->facts = array( 'channel' => 'instagram', 'last_inbound' => null ) + $base;
check_bi16( 'outside_window' === $survey->ask( $t1, $copy ), 'instagram sin mensaje reciente' );
$world->facts = array( 'last_inbound' => $now->modify( '-23 hours -59 minutes' ) ) + $base;
check_bi16( null === $survey->blocked( $t1 ), 'whatsapp dentro de la ventana' );
$world->facts = array( 'human_active' => 'no' ) + $base;
throws_bi16( static fn() => $survey->ask( $t1, $copy ), UnexpectedValueException::class, 'invalid_survey_facts', 'hechos incompletos' );

// Un fallo al registrar el envío revierte la reserva.
$world->facts        = $base;
$world->fail_enqueue = true;
throws_bi16( static fn() => $survey->ask( $t1, $copy ), RuntimeException::class, 'enqueue_failed', 'fallo de cola' );
check_bi16( array() === $world->asked && array() === $world->queue, 'reserva revertida' );
$world->fail_enqueue = false;

// Normal: una sola vez por conversación.
check_bi16( Survey::ASKED === $survey->ask( $t1, $copy ) && 1 === count( $world->queue ) && $question === $world->queue[0]['text'], 'encuesta registrada' );
check_bi16( 'already_asked' === $survey->ask( $t1, $copy ) && 1 === count( $world->queue ), 'segunda llamada' );

// Reabrir y volver a cerrar no repite la encuesta.
$again = $t1->reopen()->request_human( 'question', $now )->take( 3 );
check_bi16( 'not_closed' === $survey->ask( $again, $copy ), 'reabierta y atendida' );
$again = $again->resolve( $now->modify( '+2 hours' ) );
check_bi16( 't1' === $again->id && 'already_asked' === $survey->ask( $again, $copy ) && 1 === count( $world->queue ), 'reabrir no repite encuesta' );
$web          = $closed( 'web' );
$world->facts = array( 'channel' => 'web', 'last_inbound' => null ) + $base;
check_bi16( Survey::ASKED === $survey->ask( $web, $copy ) && 2 === count( $world->queue ), 'web con sesión: otra conversación, su propia encuesta' );

// Respuestas: solo la primera y solo si se preguntó.
check_bi16( 'not_asked' === $survey->answer( $closed( 't9' ), 'rating:5' ), 'sin pregunta' );
check_bi16( 'recorded' === $survey->answer( $again, 'rating:4' ) && 4 === $world->answers['t1'], 'respuesta registrada' );
check_bi16( 'duplicate' === $survey->answer( $t1, 'rating:1' ) && 4 === $world->answers['t1'], 'segunda respuesta ignorada' );
throws_bi16( static fn() => $survey->answer( $t1, 'rating:9' ), InvalidArgumentException::class, 'invalid_rating', 'carga inválida' );

// Agregado: muestra mínima, celdas pequeñas y etiquetas no seudónimas rechazadas.
$rows = array();
foreach ( array( 5 => 12, 4 => 6, 3 => 2 ) as $score => $count ) {
	for ( $i = 0; $i < $count; ++$i ) {
		$rows[] = array(
			'score' => $score,
			'group' => 'whatsapp',
		);
	}
}
foreach ( array( 5, 4, 2 ) as $score ) {
	$rows[] = array(
		'score' => $score,
		'group' => 'instagram',
	);
}
$rows[] = array(
	'score' => 5,
	'group' => 'ana@example.test',
);
$rows[] = array(
	'score' => 7,
	'group' => 'whatsapp',
);
$sum = Survey::summary( $rows );
check_bi16( 2 === $sum['rejected'] && 2 === count( $sum['groups'] ), 'filas inválidas rechazadas y contadas' );
check_bi16( 'instagram' === $sum['groups'][0]['group'] && 'insufficient_sample' === $sum['groups'][0]['status'] && null === $sum['groups'][0]['n'], 'grupo con muestra insuficiente' );
$wa = $sum['groups'][1];
check_bi16( 20 === $wa['n'] && 'ok' === $wa['status'] && 4500 === $wa['mean_milli'], 'media del grupo' );
check_bi16( null === $wa['distribution'] && null === $wa['csat_milli'] && null === $wa['csat_ci'], 'dos personas insatisfechas: celdas ocultas' );
for ( $i = 0; $i < 3; ++$i ) {
	$rows[] = array(
		'score' => 2,
		'group' => 'whatsapp',
	);
}
$wa = Survey::summary( $rows )['groups'][1];
check_bi16( 23 === $wa['n'] && 783 === $wa['csat_milli'] && $wa['csat_ci']['low_milli'] < 783 && $wa['csat_ci']['high_milli'] > 783, 'satisfacción con intervalo' );
check_bi16( null === $wa['distribution'], 'celda de tres respuestas oculta' );
check_bi16( ! str_contains( (string) json_encode( Survey::summary( $rows ) ), '@' ), 'sin datos personales en el resumen' );
throws_bi16( static fn() => Survey::summary( $rows, 2 ), InvalidArgumentException::class, 'invalid_min_sample', 'muestra mínima que no protege' );

// ---------------------------------------------------------------- Ensayo de guion
$secret = 'bi16-synthetic-secret-0123456789';
$plan   = array(
	'name'         => 'cierre-v2',
	'versions'     => array( 'guion-b' ),
	'control_bp'   => 5000,
	'min_per_arm'  => 30,
	'horizon_days' => 14,
	'started_at'   => '2026-03-01T00:00:00Z',
	'primary'      => 'resolution',
);
$state  = new Bi16World();
$make   = static fn( array $p = array() ): ScriptExperiment => new ScriptExperiment(
	$secret,
	$p + $plan,
	$clock,
	static fn(): bool => $state->enabled,
	static fn(): bool => null !== $state->halted,
	static function ( string $reason ) use ( $state ): void {
		++$state->halts;
		$state->halted ??= $reason;
	}
);

// Plan validado y fijado antes de iniciar.
foreach ( array(
	array( 'versions' => array() ),
	array( 'versions' => array( 'control' ) ),
	array( 'versions' => array( 'b', 'b' ) ),
	array( 'versions' => array( 'B mayúscula' ) ),
	array( 'control_bp' => 0 ),
	array( 'control_bp' => 6000 ),
	array( 'min_per_arm' => 10 ),
	array( 'horizon_days' => 3 ),
	array( 'horizon_days' => 120 ),
	array( 'primary' => 'clicks' ),
	array( 'started_at' => '2026-03-01' ),
	array( 'name' => '' ),
) as $bad ) {
	throws_bi16( static fn() => $make( $bad ), InvalidArgumentException::class, isset( $bad['versions'] ) && array() !== $bad['versions'] ? 'invalid_plan_version' : 'invalid_plan', 'plan inválido ' . json_encode( $bad ) );
}
throws_bi16( static fn() => new ScriptExperiment( 'corto', $plan, $clock, static fn(): bool => true, static fn(): bool => false, static function (): void {} ), InvalidArgumentException::class, 'invalid_control_group', 'secreto corto' );
$exp = $make();
check_bi16( $exp->plan_id === $make( array( 'versions' => array( 'guion-b' ) ) )->plan_id && $exp->plan_id !== $make( array( 'min_per_arm' => 40 ) )->plan_id, 'plan_id cambia solo con el plan' );
check_bi16( $make( array( 'versions' => array( 'x', 'y' ) ) )->plan_id === $make( array( 'versions' => array( 'y', 'x' ) ) )->plan_id, 'orden de versiones irrelevante' );
check_bi16( ! str_contains( (string) json_encode( $exp->plan() ), $secret ) && 'safety_complaint' === $exp->plan()['stop_on'], 'plan público sin secreto y con regla de parada' );

// Claves seudónimas: nunca teléfono ni correo.
foreach ( array( '573001234567', 'ana@example.test', 'corta', '+57 300 123 4567', str_repeat( '1', 20 ) ) as $bad ) {
	throws_bi16( static fn() => $exp->assign( $bad ), InvalidArgumentException::class, 'invalid_person_key', 'clave no seudónima ' . $bad );
}

// Apagado por defecto: nadie entra al ensayo.
$people = array();
for ( $i = 0; $i < 400; ++$i ) {
	$people[] = 'p' . substr( hash( 'sha256', 'bi16-seed|' . $i ), 0, 24 );
}
check_bi16( array( 'arm' => null, 'control' => false, 'reason' => 'off' ) === $exp->assign( $people[0] ), 'apagado por defecto' );
$state->enabled = true;

// Asignación estable: misma persona, mismo brazo, aunque cambie la instancia, el orden o la conversación.
$first = array();
foreach ( $people as $p ) {
	$first[ $p ] = $exp->assign( $p )['arm'];
}
$other = $make();
$same  = true;
foreach ( array_reverse( $people ) as $p ) {
	$same = $same && $first[ $p ] === $other->assign( $p )['arm'];
}
check_bi16( $same, 'misma persona conserva variante' );
$control = count( array_filter( $first, static fn( ?string $a ): bool => ScriptExperiment::CONTROL === $a ) );
check_bi16( $control > 160 && $control < 240 && 400 === $control + count( array_filter( $first, static fn( ?string $a ): bool => 'guion-b' === $a ) ), 'reparto cerca del 50 % de control' );
$ten = $make(
	array(
		'name'       => 'cierre-v3',
		'versions'   => array( 'guion-b', 'guion-c' ),
		'control_bp' => 1000,
	)
);
$arms = array_count_values( array_map( static fn( string $p ): string => (string) $ten->assign( $p )['arm'], $people ) );
check_bi16( isset( $arms['control'], $arms['guion-b'], $arms['guion-c'] ) && $arms['control'] < 70 && 400 === array_sum( $arms ), 'tres brazos con 10 % de control' );

// El grupo de control no recibe la intervención: el módulo usa el guion vigente.
$script_for = static function ( ScriptExperiment $e, string $person ): string {
	$a = $e->assign( $person );
	return null === $a['arm'] || $a['control'] ? 'vigente' : $a['arm'];
};
$leak = false;
foreach ( $people as $p ) {
	$a    = $exp->assign( $p );
	$leak = $leak || ( $a['control'] && 'vigente' !== $script_for( $exp, $p ) ) || ( ! $a['control'] && 'guion-b' !== $script_for( $exp, $p ) );
}
check_bi16( ! $leak, 'control sin intervención; variante con su guion' );

// Fuera del horizonte o antes de iniciar no se reparte.
$clock->set( new DateTimeImmutable( '2026-02-28T23:59:59Z' ) );
check_bi16( 'not_started' === $exp->assign( $people[0] )['reason'], 'antes de iniciar' );
$clock->set( new DateTimeImmutable( '2026-03-15T00:00:00Z' ) );
check_bi16( 'ended' === $exp->assign( $people[0] )['reason'], 'horizonte cumplido' );
$clock->set( new DateTimeImmutable( '2026-03-10T12:00:00Z' ) );

/** Resultados sintéticos de un brazo. */
$outcomes = static function ( string $arm, int $n, int $resolved, int $handoff, int $rated, int $happy, int $sold ): array {
	$out = array();
	for ( $i = 0; $i < $n; ++$i ) {
		$out[] = array(
			'arm'        => $arm,
			'resolved'   => $i < $resolved,
			'handed_off' => $i < $handoff,
			'rating'     => $i < $rated ? ( $i < $happy ? 5 : 2 ) : null,
			'sold'       => $i < $sold,
		);
	}
	return $out;
};

// Datos insuficientes: inconcluso, sin veredicto y nunca se promueve.
$small = $exp->evaluate( $exp->plan_id, array_merge( $outcomes( 'control', 12, 6, 6, 6, 3, 6 ), $outcomes( 'guion-b', 12, 9, 3, 6, 6, 6 ) ) );
check_bi16( 'insufficient_sample' === $small['status'] && false === $small['promote'] && 'human_review' === $small['decision'], 'muestra insuficiente' );
check_bi16( array() === array_filter( $small['comparisons'], static fn( array $c ): bool => 'insufficient_sample' !== $c['verdict'] || null !== $c['diff_milli'] ), 'sin diferencias con muestra pequeña' );
throws_bi16( static fn() => $exp->evaluate( $make( array( 'horizon_days' => 21 ) )->plan_id, array() ), InvalidArgumentException::class, 'plan_changed', 'plan cambiado tras iniciar' );

// Muestra suficiente antes del horizonte: en curso y sin mirar diferencias.
$big     = array_merge( $outcomes( 'control', 200, 100, 80, 100, 60, 40 ), $outcomes( 'guion-b', 200, 150, 40, 100, 80, 44 ) );
$running = $exp->evaluate( $exp->plan_id, $big );
check_bi16( 'running' === $running['status'] && array() === array_filter( $running['comparisons'], static fn( array $c ): bool => 'pending' !== $c['verdict'] || null !== $c['ci'] ), 'en curso sin veredictos' );
check_bi16( 500 === $running['arms'][0]['metrics']['resolution']['rate_milli'] && null !== $running['arms'][0]['metrics']['resolution']['ci'], 'tasas por brazo con intervalo' );

// Tras el horizonte: veredicto por métrica con intervalo.
$clock->set( new DateTimeImmutable( '2026-03-16T00:00:00Z' ) );
$done = $exp->evaluate( $exp->plan_id, array_merge( $big, array( array( 'arm' => 'guion-z', 'resolved' => true, 'handed_off' => false, 'rating' => null, 'sold' => false ), array( 'arm' => 'control', 'resolved' => 'si', 'handed_off' => false, 'rating' => null, 'sold' => false ) ) ) );
$by   = array();
foreach ( $done['comparisons'] as $c ) {
	$by[ $c['metric'] ] = $c;
}
check_bi16( 'difference' === $done['status'] && 2 === $done['rejected'], 'diferencia en la métrica principal' );
check_bi16( 'favorable' === $by['resolution']['verdict'] && 250 === $by['resolution']['diff_milli'] && $by['resolution']['ci']['low_milli'] > 0, 'resolución favorable con intervalo' );
check_bi16( 'favorable' === $by['handoff']['verdict'] && $by['handoff']['diff_milli'] < 0, 'menos traspasos es favorable' );
check_bi16( 'favorable' === $by['satisfaction']['verdict'] && 200 === $by['satisfaction']['diff_milli'], 'satisfacción' );
check_bi16( 'inconclusive' === $by['sale']['verdict'] && $by['sale']['ci']['low_milli'] < 0 && $by['sale']['ci']['high_milli'] > 0, 'venta inconclusa' );
check_bi16( false === $done['promote'] && 'human_review' === $done['decision'], 'nunca se promueve automáticamente' );
$flat = $exp->evaluate( $exp->plan_id, array_merge( $outcomes( 'control', 200, 100, 80, 100, 60, 40 ), $outcomes( 'guion-b', 200, 104, 80, 100, 60, 40 ) ) );
check_bi16( 'inconclusive' === $flat['status'], 'diferencia pequeña: inconcluso' );
$thin = $exp->evaluate( $exp->plan_id, array_merge( $outcomes( 'control', 200, 198, 80, 100, 60, 40 ), $outcomes( 'guion-b', 200, 199, 80, 100, 60, 40 ) ) );
check_bi16( 'insufficient_sample' === $thin['status'] && true === $thin['arms'][0]['metrics']['resolution']['suppressed'], 'celda pequeña suprimida' );
check_bi16( ! preg_match( '/p[0-9a-f]{24}/', (string) json_encode( $done ) ), 'informe sin claves de persona' );

// Una queja de seguridad detiene el ensayo para todas, sin promover nada.
$alarm   = $big;
$alarm[] = array(
	'arm'        => 'guion-b',
	'resolved'   => false,
	'handed_off' => true,
	'rating'     => 1,
	'sold'       => false,
	'safety'     => true,
);
$stop = $exp->evaluate( $exp->plan_id, $alarm );
check_bi16( 'stopped_safety' === $stop['status'] && false === $stop['promote'] && 'safety_complaint' === $state->halted, 'queja de seguridad detiene la prueba' );
check_bi16( array() === array_filter( $stop['comparisons'], static fn( array $c ): bool => in_array( $c['verdict'], array( 'favorable', 'unfavorable' ), true ) ), 'sin veredicto tras la parada' );
$clock->set( new DateTimeImmutable( '2026-03-10T12:00:00Z' ) );
check_bi16( 'halted' === $exp->assign( $people[0] )['reason'] && null === $exp->assign( $people[1] )['arm'], 'nadie recibe variantes tras la parada' );
$exp->report_safety_complaint();
check_bi16( 'safety_complaint' === $state->halted && 2 === $state->halts, 'parada idempotente' );
check_bi16( 'stopped_safety' === $exp->evaluate( $exp->plan_id, $big )['status'], 'sigue detenida aunque no haya nueva queja' );

// Intervalos de Wilson.
check_bi16( null === ScriptExperiment::wilson( 0, 0 ) && array( 'low_milli' => 0, 'high_milli' => 161 ) === ScriptExperiment::wilson( 0, 20 ), 'wilson en cero' );
check_bi16( array( 'low_milli' => 404, 'high_milli' => 596 ) === ScriptExperiment::wilson( 50, 100 ), 'wilson a la mitad' );
throws_bi16( static fn() => ScriptExperiment::wilson( 5, 4 ), InvalidArgumentException::class, 'invalid_counts', 'wilson inválido' );

// Cero solicitudes externas y dependencias permitidas por capa.
$edges = require $root . '/tests/architecture/edges.php';
foreach ( array( 'src/Application/AfterSales/Survey.php', 'src/Application/Analytics/ScriptExperiment.php' ) as $file ) {
	$source = (string) file_get_contents( $root . '/' . $file );
	check_bi16( array() === $edges( $source, 'Application' ), 'capas ' . $file );
	check_bi16( 0 === preg_match( '/wp_remote|curl_|file_get_contents|fsockopen|stream_socket|graph\.facebook|api\.anthropic|openai/i', $source ), 'sin red ' . $file );
}

echo "BI16 OK ({$passed} comprobaciones)\n";

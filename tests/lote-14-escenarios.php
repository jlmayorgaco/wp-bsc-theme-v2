<?php
/**
 * Lote 14 (BOT-03/BOT-04): traspaso, caída, conciliación e interruptores sobre las clases reales del chat.
 *
 * Reales: Transfer, Conversation, TeamPolicy, DeliverMessage, Delivery::apply_receipt, PauseChannel, Reconcile,
 * AutonomyPolicy y, en WhatsApp e Instagram, Infrastructure\Meta\ChannelPolicy (permiso y ventana de 24 h).
 * Dobles: los almacenes en memoria (con ellos los hechos de permiso, evento entrante y pausa), la sesión y pertenencia del
 * equipo, la unidad de trabajo, el transporte, las tres tareas de conciliación, la política de salida de la web (solo
 * respeta `granted`) y la autorización de entrega del módulo, que aquí siempre permite. Sus reglas (consentimiento
 * comercial, consulta en PDF, permiso y pertenencia de la asesora al enviar) NO se ensayan. No abre red ni base.
 * La reserva SQL de la entrega y las carreras entre conexiones tampoco: las cubren CAN03 y OPS09.
 *
 * Uso: php tests/lote-14-escenarios.php <semilla>   Imprime una línea JSON. Salida 0 si todo se cumple.
 */

declare(strict_types=1);

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\PauseChannel;
use BSC\Chat\Application\Operations\Reconcile;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy as PoliticaMeta;
use BSC\Chat\Ports\AutonomyStore;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\ChannelPolicy;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\MessageDeliveryStore;
use BSC\Chat\Ports\OperationsStore;
use BSC\Chat\Ports\TeamAccess;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || defined( 'ABSPATH' ) ) {
	exit( 1 );
}
$l14_semilla = $argv[1] ?? '';
if ( 2 !== count( $argv ) || 1 !== preg_match( '/^[0-9]{1,9}$/D', $l14_semilla ) ) {
	fwrite( STDERR, "Uso: php tests/lote-14-escenarios.php <semilla>\n" );
	exit( 1 );
}

$l14_src = dirname( __DIR__ ) . '/plugins/bsc-chat/src/';
spl_autoload_register(
	static function ( string $class ) use ( $l14_src ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			$file = $l14_src . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require dirname( __DIR__ ) . '/plugins/bsc-chat/tests/Fakes/FixedClock.php';

final class L14Transaccion implements UnitOfWork {
	public function run( callable $operation ): mixed {
		return $operation();
	}

	public function run_or_join( callable $operation ): mixed {
		return $operation();
	}
}

final class L14Hilos implements ConversationStore {
	public function __construct( public Conversation $hilo ) {}

	public function get( string $id, int $team_id ): ?Conversation {
		return $this->hilo->id === $id && $this->hilo->team_id === $team_id ? $this->hilo : null;
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->hilo->assert_version( $expected );
		$this->hilo = $thread;
	}

	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'sin_uso' );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'sin_uso' );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException( 'sin_uso' );
	}

	public function messages( string $id, int $team_id, int $after ): array {
		throw new LogicException( 'sin_uso' );
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		throw new LogicException( 'sin_uso' );
	}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		throw new LogicException( 'sin_uso' );
	}
}

/** Solo guarda estado. Quién puede salir lo decide el `DeliverMessage` real. */
final class L14Entregas implements MessageDeliveryStore {
	/** @var array<string,array{mensaje:Message,generacion:int,titular:?int}> */
	public array $trabajos = array();

	/** Permiso de salida vigente de la persona. */
	public bool $permiso = true;

	/** Segundos transcurridos desde su último mensaje entrante. */
	public int $antiguedad = 60;

	public function __construct( private L14Hilos $hilos, private L14Operacion $operacion, private string $canal, private FixedClock $reloj ) {}

	public function encolar( string $job, string $autor, ?int $titular = null ): void {
		$hilo                   = $this->hilos->hilo;
		$this->hilos->hilo      = $hilo->next_message();
		$this->trabajos[ $job ] = array(
			'mensaje'    => new Message( $this->hilos->hilo->sequence_no, $autor, 'text', 'Respuesta sintética de ensayo.', Delivery::Pending, $titular ),
			'generacion' => $hilo->generation,
			'titular'    => $titular,
		);
	}

	public function estado( string $job ): Delivery {
		return $this->trabajos[ $job ]['mensaje']->delivery;
	}

	public function marcar( string $job, Delivery $estado ): void {
		$m                                 = $this->trabajos[ $job ]['mensaje'];
		$this->trabajos[ $job ]['mensaje'] = new Message( $m->sequence_no, $m->author, $m->kind, $m->body, $estado, $m->actor_id );
	}

	public function inciertos(): int {
		return count( array_filter( array_keys( $this->trabajos ), fn( string $job ): bool => Delivery::Uncertain === $this->estado( $job ) ) );
	}

	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext {
		$trabajo = $this->trabajos[ $job_id ];
		$cuenta  = 'sintetica-' . $this->canal;
		$context = new MessageDeliveryContext(
			$this->hilos->hilo,
			new Identity( $this->canal, $cuenta, 'sintetico-remitente' ),
			$trabajo['mensaje'],
			$trabajo['generacion'],
			$trabajo['titular'],
			$this->operacion->paused,
			'service',
			array( 'channel' => $this->canal, 'account' => $cuenta, 'sender' => 'sintetico-remitente', 'purpose' => 'service', 'granted' => $this->permiso ),
			array(
				array(
					'event'   => new InboundEvent( $this->canal, $cuenta, 'sintetico-remitente', 'ev-sintetico', 'msg-sintetico', $this->reloj->now()->modify( '-' . $this->antiguedad . ' seconds' ) ),
					'kind'    => 'message.text',
					'echo'    => false,
					'private' => true,
				),
			)
		);
		return $authorize( $context ) ? $context : null;
	}

	public function record( string $job_id, DeliveryResult $result, DateTimeImmutable $at ): void {
		$this->marcar( $job_id, $result->delivery );
	}
}

final class L14Transporte implements ChannelAdapter {
	public int $llamadas = 0;

	/** @var 'ok'|'caida'|'reintentar' */
	public string $modo = 'ok';

	public function normalize( array $data ): InboundEvent {
		throw new LogicException( 'sin_uso' );
	}

	public function send( string $account, string $sender, string $body ): DeliveryResult {
		++$this->llamadas;
		if ( 'caida' === $this->modo ) {
			throw new RuntimeException( 'caida_simulada' );
		}
		return 'reintentar' === $this->modo
			? new DeliveryResult( Delivery::Pending )
			: new DeliveryResult( Delivery::Sent, 'sintetico-' . $this->llamadas );
	}
}

final class L14Operacion implements OperationsStore {
	public bool $paused  = false;
	public int $version  = 1;
	public int $escritos = 0;

	public function state( int $account, int $team, string $channel ): array {
		return array( 'version' => $this->version, 'paused' => $this->paused, 'checked_at' => '2027-01-01T00:00:00Z' );
	}

	public function metrics( int $account, int $team, string $channel ): array {
		return array( 'queue_lag_seconds' => 0, 'failed_jobs' => 0, 'review' => false, 'connected' => true, 'inbound' => true, 'checked_at' => '2027-01-01T00:00:00Z' );
	}

	public function pause( int $account, int $team, string $channel, int $version, bool $paused, int $actor ): int {
		$this->paused = $paused;
		++$this->escritos;
		return ++$this->version;
	}
}

final class L14Autonomia implements AutonomyStore {
	/** @var array<string,AutonomyLevel> */
	public array $niveles = array();

	/** @var list<string> */
	public array $recientes = array();

	public function level( string $intent, string $channel ): ?AutonomyLevel {
		return $this->niveles[ $intent . '|' . $channel ] ?? null;
	}

	public function lock( string $intent, string $channel, DateTimeImmutable $at ): AutonomyLevel {
		return $this->level( $intent, $channel ) ?? AutonomyLevel::Suggest;
	}

	public function last_auto_demotion( string $intent, string $channel ): ?DateTimeImmutable {
		return null;
	}

	public function set_level( string $intent, string $channel, AutonomyLevel $from, AutonomyLevel $to, int $actor, string $reason, DateTimeImmutable $at ): bool {
		$this->niveles[ $intent . '|' . $channel ] = $to;
		return true;
	}

	public function track( string $id, string $intent, string $channel, DateTimeImmutable $at ): void {}

	public function decide( string $id, string $outcome, DateTimeImmutable $at ): ?array {
		return null;
	}

	public function stats( string $intent, string $channel, DateTimeImmutable $since ): array {
		return array( 'accepted' => 0, 'edited' => 0, 'discarded' => 0 );
	}

	public function recent( string $intent, string $channel, int $limit ): array {
		return array_slice( $this->recientes, 0, $limit );
	}
}

/** La web no tiene política de Meta: doble que respeta el permiso (sesión viva), como en CAN03. */
final class L14PoliticaWeb implements ChannelPolicy {
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		return array( 'allowed' => true === ( $grant['granted'] ?? null ), 'reason' => 'web_session', 'version' => 'web1', 'suggest_review' => false );
	}

	public function window_seconds( string $channel, string $account ): ?int {
		return null;
	}
}

/** Motivo del rechazo, o cadena vacía si la operación se permitió. */
function l14_rechazo( callable $operacion ): string {
	try {
		$operacion();
	} catch ( OperationRejected $error ) {
		return $error->reason;
	} catch ( DomainException $error ) {
		return $error->getMessage();
	}
	return '';
}

/**
 * Un canal con hilo, cola, transporte y pausa propios.
 *
 * @return array{L14Hilos,L14Entregas,L14Transporte,L14Operacion,DeliverMessage,Transfer,int,FixedClock}
 */
function l14_mundo( string $canal ): array {
	$asesora   = 100 + mt_rand( 1, 800 );
	$reloj     = new FixedClock( new DateTimeImmutable( '2027-01-01T15:00:00Z' ) );
	$hilos     = new L14Hilos( new Conversation( 'hilo-' . $canal . '-' . mt_rand( 1000, 9999 ), 'identidad-' . $canal, 7, ConversationState::Bot, null, 3, 2, 4 ) );
	$operacion = new L14Operacion();
	$entregas  = new L14Entregas( $hilos, $operacion, $canal, $reloj );
	$red       = new L14Transporte();
	$politica  = 'web' === $canal
		? new L14PoliticaWeb()
		: new PoliticaMeta( $reloj, array( $canal => array( 'sintetica-' . $canal => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );
	$equipo    = new TeamPolicy(
		new class( $asesora ) implements TeamAccess {
			public function __construct( private int $asesora ) {}

			public function session_active( int $user_id ): bool {
				return true;
			}

			public function member( int $user_id, int $account, int $team, string $channel ): bool {
				return in_array( $user_id, array( $this->asesora, $this->asesora + 1 ), true ) && 7 === $team;
			}

			public function capable( int $user_id, string $capability ): bool {
				return 'bsc_chat_assign' !== $capability;
			}
		}
	);
	$entrega   = new DeliverMessage( $entregas, $politica, $reloj, static fn(): bool => true, static fn(): ChannelAdapter => $red );
	$traspaso  = new Transfer( $hilos, new L14Transaccion(), $equipo->allows( ... ), $equipo->can_take( ... ), $equipo->can_assign( ... ), $reloj, static function (): void {} );
	return array( $hilos, $entregas, $red, $operacion, $entrega, $traspaso, $asesora, $reloj );
}

function l14_enviar( DeliverMessage $entrega, string $job ): string {
	return $entrega->handle( $job, static function (): void {} );
}

/** @var array<string,callable(string):bool> $l14_casos */
$l14_casos = array(
	// Control positivo: sin él, los ceros de envío de los demás casos no probarían nada.
	'envio_base'             => static function ( string $canal ): bool {
		[ , $cola, $red, , $entrega ] = l14_mundo( $canal );
		$cola->encolar( 'j1', 'bot' );
		return 'done' === l14_enviar( $entrega, 'j1' ) && 1 === $red->llamadas && Delivery::Sent === $cola->estado( 'j1' );
	},
	'sin_permiso_no_sale'    => static function ( string $canal ): bool {
		[ , $cola, $red, , $entrega ] = l14_mundo( $canal );
		$cola->permiso = false;
		$cola->encolar( 'j1', 'bot' );
		l14_enviar( $entrega, 'j1' );
		return 0 === $red->llamadas;
	},
	'toma_detiene_bot'       => static function ( string $canal ): bool {
		[ $hilos, $cola, $red, , $entrega, $traspaso, $asesora ] = l14_mundo( $canal );
		$cola->encolar( 'j1', 'bot' );
		$antes = $hilos->hilo;
		$traspaso->take( new Actor( $asesora, 7, array( 'bsc_chat_reply' ) ), $antes->id, $antes->version, 1, $canal );
		l14_enviar( $entrega, 'j1' );
		return 0 === $red->llamadas && $hilos->hilo->owned_by( $asesora )
			&& ! $hilos->hilo->accepts_bot_reply( $antes->generation, $antes->version );
	},
	'asesora_responde'       => static function ( string $canal ): bool {
		[ $hilos, $cola, $red, , $entrega, $traspaso, $asesora ] = l14_mundo( $canal );
		$traspaso->take( new Actor( $asesora, 7, array( 'bsc_chat_reply' ) ), $hilos->hilo->id, $hilos->hilo->version, 1, $canal );
		$cola->encolar( 'j2', 'agent', $asesora );
		l14_enviar( $entrega, 'j2' );
		return 1 === $red->llamadas && Delivery::Sent === $cola->estado( 'j2' );
	},
	'toma_ajena_y_doble'     => static function ( string $canal ): bool {
		[ $hilos, , , , , $traspaso, $asesora ] = l14_mundo( $canal );
		$hilo   = $hilos->hilo;
		$ajena  = l14_rechazo( static fn() => $traspaso->take( new Actor( $asesora + 500, 7, array( 'bsc_chat_reply' ) ), $hilo->id, $hilo->version, 1, $canal ) );
		$intacto = $hilos->hilo === $hilo;
		$traspaso->take( new Actor( $asesora, 7, array( 'bsc_chat_reply' ) ), $hilo->id, $hilo->version, 1, $canal );
		$segunda = l14_rechazo( static fn() => $traspaso->take( new Actor( $asesora + 1, 7, array( 'bsc_chat_reply' ) ), $hilo->id, $hilo->version, 1, $canal ) );
		return 'forbidden' === $ajena && $intacto && in_array( $segunda, array( 'stale_thread', 'thread_already_owned' ), true ) && $hilos->hilo->owned_by( $asesora );
	},
	'reintento_seguro'       => static function ( string $canal ): bool {
		[ , $cola, $red, , $entrega ] = l14_mundo( $canal );
		$cola->encolar( 'j1', 'bot' );
		$red->modo = 'reintentar';
		$primero   = l14_enviar( $entrega, 'j1' );
		$red->modo = 'ok';
		return 'retry' === $primero && 'done' === l14_enviar( $entrega, 'j1' ) && 2 === $red->llamadas && Delivery::Sent === $cola->estado( 'j1' );
	},
	'caida_sin_reenvio'      => static function ( string $canal ): bool {
		[ , $cola, $red, , $entrega ] = l14_mundo( $canal );
		$cola->encolar( 'j1', 'bot' );
		$red->modo = 'caida';
		$primero   = l14_enviar( $entrega, 'j1' );
		$red->modo = 'ok';
		l14_enviar( $entrega, 'j1' );
		return 'uncertain' === $primero && 1 === $red->llamadas && Delivery::Uncertain === $cola->estado( 'j1' );
	},
	'pausa_detiene_y_vuelve' => static function ( string $canal ): bool {
		[ , $cola, $red, $operacion, $entrega ] = l14_mundo( $canal );
		$pausa = new PauseChannel( $operacion, new Reconcile( static fn(): bool => true, static fn(): bool => true, static fn(): bool => true ) );
		$cola->encolar( 'j1', 'bot' );
		$pausa->handle( 1, 7, $canal, 9, 1, true );
		$pausa->handle( 1, 7, $canal, 9, 1, true ); // Acuse perdido: repetir no escribe otra vez.
		l14_enviar( $entrega, 'j1' );
		$detenido = 0 === $red->llamadas && 1 === $operacion->escritos;
		$pausa->handle( 1, 7, $canal, 9, $operacion->version, false );
		$cola->encolar( 'j2', 'bot' );
		l14_enviar( $entrega, 'j2' );
		return $detenido && 1 === $red->llamadas;
	},
);

// Solo Meta: ventana de 24 h y trabajos de proveedor. La web reanuda por versión y no hay acuse que conciliar.
$l14_proveedor = array(
	// A las 24 h exactas la ventana ya está cerrada; un segundo antes sigue abierta.
	'ventana_cerrada_no_sale'  => static function ( string $canal ): bool {
		[ , $cola, $red, , $entrega ] = l14_mundo( $canal );
		$cola->antiguedad = 86400;
		$cola->encolar( 'j1', 'bot' );
		l14_enviar( $entrega, 'j1' );

		[ , $abierta, $red_abierta, , $entrega_abierta ] = l14_mundo( $canal );
		$abierta->antiguedad = 86399;
		$abierta->encolar( 'j1', 'bot' );
		l14_enviar( $entrega_abierta, 'j1' );
		return 0 === $red->llamadas && 1 === $red_abierta->llamadas;
	},
	'reanudar_exige_conciliar' => static function ( string $canal ): bool {
		[ , $cola, $red, $operacion, $entrega ] = l14_mundo( $canal );
		$pendientes = static fn(): bool => 0 === $cola->inciertos();
		$pausa      = new PauseChannel( $operacion, new Reconcile( static fn(): bool => true, static fn(): bool => true, $pendientes ) );
		$cola->encolar( 'j1', 'bot' );
		$red->modo = 'caida';
		l14_enviar( $entrega, 'j1' );
		$pausa->handle( 1, 7, $canal, 9, 1, true );
		$bloqueo = l14_rechazo( static fn() => $pausa->handle( 1, 7, $canal, 9, $operacion->version, false ) );
		$seguia  = $operacion->paused;
		// Llega el acuse del proveedor: se aplica la regla de dominio, sin reenviar.
		$cola->marcar( 'j1', Delivery::apply_receipt( $cola->estado( 'j1' ), Delivery::Delivered ) );
		$pausa->handle( 1, 7, $canal, 9, $operacion->version, false );
		return 'conflict' === $bloqueo && $seguia && ! $operacion->paused && 1 === $red->llamadas && Delivery::Delivered === $cola->estado( 'j1' );
	},
	'acuse_no_retrocede'       => static fn( string $canal ): bool => Delivery::Delivered === Delivery::apply_receipt( Delivery::Delivered, Delivery::Uncertain )
		&& Delivery::Failed === Delivery::apply_receipt( Delivery::Uncertain, Delivery::Failed ),
);

/** Interruptor por intención y canal. El piloto «encendido» solo existe en este almacén en memoria. */
function l14_capacidad( string $canal ): array {
	$almacen  = new L14Autonomia();
	$politica = new AutonomyPolicy( $almacen, new FixedClock( new DateTimeImmutable( '2027-01-01T15:00:00Z' ) ), 20, 80, 5, 30, null, 5, new L14Transaccion() );
	$nivel    = static fn( string $intent ): AutonomyLevel => $politica->level( $intent, $canal );

	$defecto = true;
	foreach ( AutonomyPolicy::ALLOWED as $intent ) {
		$defecto = $defecto && AutonomyLevel::Suggest === $nivel( $intent );
	}
	$bloqueada = l14_rechazo( static fn() => $politica->change( 'buy', $canal, AutonomyLevel::Template, 9 ) );
	$muestra   = l14_rechazo( static fn() => $politica->change( 'stock', $canal, AutonomyLevel::Template, 9 ) );
	$sin_subir = AutonomyLevel::Suggest === $nivel( 'stock' );

	$almacen->niveles = array( 'stock|' . $canal => AutonomyLevel::Template, 'greeting|' . $canal => AutonomyLevel::Template );
	$politica->change( 'stock', $canal, AutonomyLevel::Suggest, 9 );
	$politica->change( 'stock', $canal, AutonomyLevel::Suggest, 9 );
	$apagada = AutonomyLevel::Suggest === $nivel( 'stock' ) && AutonomyLevel::Template === $nivel( 'greeting' );

	$almacen->recientes = array_fill( 0, 5, 'discarded' );
	$motivo             = $politica->review( 'greeting', $canal );

	return array(
		'defecto_sugerencia'      => $defecto,
		'intencion_bloqueada'     => 'locked_intent' === $bloqueada && AutonomyLevel::Suggest === $nivel( 'buy' ),
		'sin_muestra_no_sube'     => 'insufficient_sample' === $muestra && $sin_subir,
		'apagar_solo_una'         => $apagada,
		'bajada_por_descartes'    => 'discard_streak' === $motivo && AutonomyLevel::Suggest === $nivel( 'greeting' ),
	);
}

mt_srand( (int) $l14_semilla );
$l14_canales = array( 'web', 'whatsapp', 'instagram' );
usort( $l14_canales, static fn( string $a, string $b ): int => strcmp( hash( 'sha256', $l14_semilla . $a ), hash( 'sha256', $l14_semilla . $b ) ) );

$l14_resultado = array();
foreach ( $l14_canales as $l14_canal ) {
	foreach ( 'web' === $l14_canal ? $l14_casos : $l14_casos + $l14_proveedor as $l14_id => $l14_caso ) {
		try {
			$l14_resultado[ $l14_canal ][ $l14_id ] = true === $l14_caso( $l14_canal );
		} catch ( Throwable $error ) {
			$l14_resultado[ $l14_canal ][ $l14_id ] = false;
			fwrite( STDERR, $l14_canal . ' ' . $l14_id . ': ' . get_class( $error ) . "\n" );
		}
	}
	try {
		$l14_resultado[ $l14_canal ] += l14_capacidad( $l14_canal );
	} catch ( Throwable $error ) {
		$l14_resultado[ $l14_canal ]['capacidad'] = false;
		fwrite( STDERR, $l14_canal . ' capacidad: ' . get_class( $error ) . "\n" );
	}
}

$l14_bien = true;
foreach ( $l14_resultado as $l14_checks ) {
	$l14_bien = $l14_bien && ! in_array( false, $l14_checks, true );
}
echo json_encode( array( 'semilla' => (int) $l14_semilla, 'canales' => $l14_resultado ), JSON_THROW_ON_ERROR ) . PHP_EOL;
exit( $l14_bien ? 0 : 1 );

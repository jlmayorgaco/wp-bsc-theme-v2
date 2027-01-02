<?php
/**
 * SIM06: ensayo de caídas de proveedor y traspaso a una persona.
 *
 * Camino real del turno (`ProcessTurn` → `ComposeReply` → herramientas de lectura → guardia) y de la entrega
 * (`DeliverMessage` → `Meta\Transport`), con dobles en memoria y reloj fijo. Para cada proveedor que se cae (modelo de IA,
 * almacén/WooCommerce lento o caído, WhatsApp/Meta y transportadora) comprueba que el chat no inventa respuestas ni precios,
 * avisa con la plantilla aprobada, conserva la conversación, deja el hilo a una asesora con su resumen, no duplica al
 * recuperarse y anota el incidente sin datos personales. Wompi se ensaya en PAGO01 (el pago solo lo acredita el evento
 * verificado; «ya pagué» no paga) y la emisión de guías con caída en ENV01.
 *
 * Secciones 8 a 13: traspaso a una persona. Toma concurrente (`Transfer`), dos pestañas (simulador con `PracticeSession`),
 * fuera de horario (`EscapeHatch` y `BusinessHours`), ventana vencida (`Meta\ChannelPolicy`), eco (`ProcessEvent`, `HaltOnNativeReply` y
 * `Delivery`) y costo (`ComposeReply` y `GuardBudget`). La concurrencia aquí es de versiones, en memoria; la carrera con dos
 * conexiones MySQL está en CAN03; la conciliación del eco y la parada con base y módulo reales, en CAN01 y CAN02.
 *
 * Sin WordPress, sin base de datos y sin red: todo transporte es un cierre guionado que cuenta sus llamadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Actions\CheckStock;
use BSC\Chat\Application\Assistant\ActionRegistry;
use BSC\Chat\Application\Assistant\BusinessHours;
use BSC\Chat\Application\Assistant\ComposeReply;
use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Assistant\Tools\CatalogTool;
use BSC\Chat\Application\Assistant\Tools\KnowledgeTool;
use BSC\Chat\Application\Assistant\Tools\ShippingTool;
use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Data\MessageDeliveryContext;
use BSC\Chat\Application\Inbox\DeliverMessage;
use BSC\Chat\Application\Inbox\HaltOnNativeReply;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\Inbox\ThreadSummary;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\ProviderIncident;
use BSC\Chat\Application\Simulation\PracticeSession;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\NativeEcho;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\AI\HistoryContext;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy as MetaPolicy;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Simulation\MetaSandbox;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Infrastructure\Store\CarrierSandbox;
use BSC\Chat\Ports\ChannelPolicy;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\KnowledgeStore;
use BSC\Chat\Ports\MessageDeliveryStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\UsageStore;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../bootstrap.php';

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}

// Texto y contacto sintéticos de la clienta: ninguno puede aparecer en un incidente.
const SIM06_TEXT  = '¿Tienen espuma calmante disponible?';
const SIM06_PHONE = '573005550123';
const SIM06_TEAM  = 2;

$sim06_pass = 0;
$sim06_fail = 0;
function sim06_check( bool $ok, string $label ): void {
	global $sim06_pass, $sim06_fail;
	if ( $ok ) {
		++$sim06_pass;
		echo "PASS {$label}\n";
	} else {
		++$sim06_fail;
		echo "FAIL {$label}\n";
	}
}

/** Plantillas reales de `messages/es_CO`. */
final class SIM06Copy implements ReplyComposer {
	public function render( string $template, array $variables = array() ): string {
		$file = __DIR__ . '/../../messages/es_CO/' . $template . '.md';
		if ( 1 !== preg_match( '/^[a-z-]{1,40}$/D', $template ) || ! is_file( $file ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( $file );
		foreach ( $variables as $name => $value ) {
			$text = str_replace( '{{' . $name . '}}', (string) $value, $text );
		}
		return trim( $text );
	}
}

/** Historial en memoria con versión condicional. */
final class SIM06Threads implements ConversationStore {
	/** @var list<Message> */
	public array $messages = array();
	public function __construct( public Conversation $thread ) {}
	public function identity( Identity $identity ): Identity {
		return new Identity( $identity->channel, $identity->account, $identity->subject, null, null, $this->thread->identity_id );
	}
	public function thread( string $identity_id, int $team_id ): Conversation { return $this->thread; }
	public function get( string $id, int $team_id ): ?Conversation { return $id === $this->thread->id && $team_id === $this->thread->team_id ? $this->thread : null; }
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->messages[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array_values( array_filter( $this->messages, static fn( Message $m ): bool => $m->sequence_no > $after ) );
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {}
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
	/** @return list<Message> */
	public function by( string $author ): array {
		return array_values( array_filter( $this->messages, static fn( Message $m ): bool => $author === $m->author ) );
	}
}

final class SIM06Work implements UnitOfWork {
	public function run( callable $operation ): mixed { return $operation(); }
	public function run_or_join( callable $operation ): mixed { return $operation(); }
}

/** Reservas de uso en memoria. */
final class SIM06Usage implements UsageStore {
	/** @var list<array<string,mixed>> */
	public array $settled = array();
	/** @var list<string> Solicitudes que pidieron cupo. */
	public array $reserved = array();
	public bool $allow = true;
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		$this->reserved[] = $request;
		return $this->allow;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$this->settled[] = compact( 'cost', 'model', 'failed' );
	}
}

/** Redactor guionado: cada paso es una respuesta o una excepción. Cuenta las llamadas. */
final class SIM06Writer implements ReplyWriter {
	public int $calls = 0;
	/** @param list<array<string,mixed>|Throwable> $script */
	public function __construct( public array $script ) {}
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
		++$this->calls;
		$step = array_shift( $this->script ) ?? new RuntimeException( 'writer_invalid' );
		if ( $step instanceof Throwable ) {
			throw $step;
		}
		return $step;
	}
	public function usage(): ?array {
		return array( 'prompt_tokens' => 100, 'completion_tokens' => 20 );
	}
}

final class SIM06Knowledge implements KnowledgeStore {
	public function insert( Entry $entry ): int { throw new LogicException(); }
	public function delete_draft( int $team, int $id, int $version ): void { throw new LogicException(); }
	public function unlink_gaps( int $team, int $entry_id ): void { throw new LogicException(); }
	public function purge_gaps( int $before, int $limit ): int { throw new LogicException(); }
	public function update( Entry $entry ): void { throw new LogicException(); }
	public function find( int $team, int $id ): ?Entry { throw new LogicException(); }
	public function entries( int $team, ?string $topic, ?string $stage, int $now, int $after, int $limit ): array { throw new LogicException(); }
	public function live( int $team, int $now ): array { return array(); }
	public function record_gap( int $team, string $key, string $sample, string $topic, int $now ): void {}
	public function gaps( int $team, string $state, int $offset, int $limit ): array { throw new LogicException(); }
	public function gap( int $team, int $id ): ?array { throw new LogicException(); }
	public function close_gap( int $team, int $id, string $state, int $entry_id, int $actor, int $now ): bool { throw new LogicException(); }
}

/**
 * Mundo de un turno: hilo con el mensaje de la clienta, redactor, catálogo y registro de incidentes.
 *
 * @param SIM06Writer $writer Redactor guionado.
 * @param Closure     $search Búsqueda del catálogo (puede lanzar o adelantar el reloj).
 * @param Closure     $classifier Fábrica del clasificador por hilo e intento.
 * @return array<string,mixed>
 */
function sim06_world( SIM06Writer $writer, Closure $search, Closure $classifier, string $channel, FixedClock $clock ): array {
	$copy      = new SIM06Copy();
	$threads   = new SIM06Threads( new Conversation( 'sim06-thread-' . $channel, 'sim06-identity', SIM06_TEAM ) );
	$threads->append( $threads->thread->id, SIM06_TEAM, new Message( 1, 'customer', 'text', SIM06_TEXT, Delivery::Received ), $threads->thread->version );
	$incidents = array();
	$recorder  = new ProviderIncident(
		static function ( array $incident ) use ( &$incidents ): void {
			$incidents[] = $incident;
		},
		$clock
	);
	$policy    = array(
		'source'      => 'https://example.invalid/envios',
		'reviewed_by' => 'equipo',
		'reviewed_at' => '2026-01-01',
		'starts_on'   => '2026-01-01',
		'ends_on'     => '2026-12-31',
		'text'        => 'Enviamos a todo el país con transportadora aliada.',
	);
	$registry  = new ToolRegistry(
		new CatalogTool( new CheckStock( $search, $copy ) ),
		new KnowledgeTool( new FindAnswer( new SIM06Knowledge(), $clock, new HistoryContext() ), 1, 0.6 ),
		new ShippingTool( new ExplainShipping( $copy, $policy, new DateTimeImmutable( '2026-03-02' ) ), $copy )
	);
	$usage     = new SIM06Usage();
	$compose   = new ComposeReply(
		$writer,
		$registry,
		static fn( string $text, array $results, string $context ): array => ( new GroundingGuard() )->check( $text, $results, $context ),
		$copy,
		$usage,
		$clock,
		new GuardBudget( 5000000, 1000000, 10000, 270000, 1100000, 3, new DateTimeZone( 'America/Bogota' ) ),
		new HistoryContext(),
		'modelo-ensayo',
		'reply-1',
		incidents: $recorder
	);
	$counts    = (object) array( 'enqueued' => 0, 'notified' => 0 );
	$context   = new class() implements ContextBuilder {
		public function build( string $text ): SafeContext {
			return new SafeContext( $text );
		}
	};
	$turn      = new ProcessTurn(
		$threads,
		new SIM06Work(),
		$clock,
		$context,
		new ActionRegistry(),
		static fn(): ?Intent => null,
		$classifier,
		static fn(): bool => true,
		static function () use ( $counts ): void {
			++$counts->enqueued;
		},
		static function () use ( $counts ): void {
			++$counts->notified;
		},
		static fn() => null,
		true,
		static fn(): string => $channel,
		compose: $compose
	);
	return array(
		'threads'   => $threads,
		'turn'      => $turn,
		'usage'     => $usage,
		'counts'    => $counts,
		'incidents' => &$incidents,
		'copy'      => $copy,
	);
}

function sim06_offer(): ProductOffer {
	return new ProductOffer( 1, null, null, 'stock-1', true, new Money( 15000000, 'COP' ), 'Espuma Calmante', 'https://example.invalid/p/1' );
}

function sim06_classifier( ?Intent $intent, ?Throwable $failure = null ): Closure {
	return static function () use ( $intent, $failure ): ?IntentClassifier {
		if ( null === $intent && null === $failure ) {
			return null;
		}
		return new class( $intent, $failure ) implements IntentClassifier {
			public int $calls = 0;
			public function __construct( private ?Intent $intent, private ?Throwable $failure ) {}
			public function classify( SafeContext $context ): Intent {
				if ( null !== $this->failure ) {
					throw $this->failure;
				}
				return $this->intent ?? Intent::Human;
			}
		};
	};
}

/** Un turno del bot con el hilo vigente. */
function sim06_handle( array $w ): string {
	$t = $w['threads']->thread;
	return $w['turn']->handle( $t->id, SIM06_TEAM, $t->generation, $t->version, SIM06_TEXT );
}

/** Ningún texto hacia la clienta trae una cifra, un signo de pesos ni un nombre de producto que no venga de una herramienta. */
function sim06_no_invented( array $w ): bool {
	foreach ( $w['threads']->messages as $message ) {
		if ( 'customer' === $message->author ) {
			continue;
		}
		if ( 1 === preg_match( '/\$|\d|COP|espuma/iu', $message->body ) ) {
			return false;
		}
	}
	return true;
}

/** Ningún incidente lleva el texto, el teléfono, el identificador del hilo ni el mensaje técnico de la excepción. */
function sim06_clean_incidents( array $incidents, string $thread, string $secret = '' ): bool {
	$json = (string) json_encode( $incidents, JSON_UNESCAPED_UNICODE );
	foreach ( $incidents as $incident ) {
		if ( array( 'provider', 'reason', 'thread_ref', 'at' ) !== array_keys( $incident ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $incident['thread_ref'] ) ) {
			return false;
		}
	}
	return ! str_contains( $json, 'espuma' ) && ! str_contains( $json, SIM06_PHONE ) && ! str_contains( $json, $thread )
		&& ( '' === $secret || ! str_contains( $json, $secret ) );
}

$clock   = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
$handoff = ( new SIM06Copy() )->render( 'handoff' );
$catalog = static fn( string $query ): array => str_contains( strtolower( $query ), 'espuma' ) ? array( sim06_offer() ) : array();
$healthy = static fn(): array => array( array( 'kind' => 'tool', 'tool' => 'catalog', 'args' => array( 'query' => 'espuma calmante' ) ), array( 'kind' => 'reply', 'text' => '[[name:t1p1]] está disponible y cuesta [[price:t1p1]].' ) );

// 1. Modelo de IA caído al redactar, en cada canal: plantilla de traspaso, sin precio, hilo a una asesora con su resumen.
foreach ( array( 'web', 'whatsapp', 'instagram' ) as $channel ) {
	foreach ( array( 'writer_timeout' => new RuntimeException( 'writer_timeout' ), 'writer_unavailable' => new RuntimeException( 'cURL error 7: host llm.example.invalid ' . SIM06_PHONE ) ) as $code => $failure ) {
		$writer = new SIM06Writer( array( $failure ) );
		$w      = sim06_world( $writer, $catalog, sim06_classifier( Intent::Stock ), $channel, $clock );
		$label  = "IA caída ({$code}) en {$channel}";
		$out    = sim06_handle( $w );
		$bots   = $w['threads']->by( 'bot' );
		sim06_check( 'handoff' === $out && ConversationState::Waiting === $w['threads']->thread->state, "{$label}: el hilo pasa a una asesora ({$out})" );
		sim06_check( 1 === count( $bots ) && $handoff === $bots[0]->body && Delivery::Pending === $bots[0]->delivery, "{$label}: avisa con la plantilla aprobada de traspaso" );
		sim06_check( sim06_no_invented( $w ), "{$label}: ningún precio ni producto inventado" );
		sim06_check( SIM06_TEXT === $w['threads']->by( 'customer' )[0]->body && 1 === count( $w['threads']->by( 'customer' ) ), "{$label}: la conversación de la clienta se conserva" );
		sim06_check( 1 === $w['counts']->notified && 1 === $w['counts']->enqueued, "{$label}: un aviso al equipo y una sola salida" );
		$summary = ( new ThreadSummary() )->build( $w['threads']->thread, $w['threads']->messages );
		sim06_check( SIM06_TEXT === $summary['requested'] && 'El asistente no pudo resolver la consulta.' === $summary['waiting'], "{$label}: la asesora recibe lo que pidió y por qué espera" );
		sim06_check( 1 === count( $w['incidents'] ) && 'ai' === $w['incidents'][0]['provider'] && $code === $w['incidents'][0]['reason'], "{$label}: incidente anotado con proveedor y código" );
		sim06_check( sim06_clean_incidents( $w['incidents'], $w['threads']->thread->id, 'cURL' ), "{$label}: incidente sin texto, teléfono, hilo ni detalle técnico" );
		sim06_check( array( true ) === array_column( $w['usage']->settled, 'failed' ), "{$label}: el uso del modelo queda conciliado como fallido" );
		// Reentrega del mismo evento (reintento del webhook o del trabajador) con la revisión vieja: sin segunda salida ni aviso.
		$replay = $w['turn']->handle( $w['threads']->thread->id, SIM06_TEAM, 1, 2, SIM06_TEXT );
		sim06_check( 'discarded' === $replay && 1 === count( $w['threads']->by( 'bot' ) ) && 1 === $w['counts']->notified && 1 === $w['counts']->enqueued && 1 === count( $w['incidents'] ) && 1 === $writer->calls, "{$label}: repetir el evento no duplica nada" );
	}
}

// 2. Clasificador caído o sin proveedor: no hay texto inventado; el hilo pasa a una asesora con el motivo.
foreach ( array( 'clasificador lanza' => sim06_classifier( null, new RuntimeException( 'classifier_unavailable' ) ), 'sin proveedor' => sim06_classifier( null ) ) as $label => $classifier ) {
	$writer = new SIM06Writer( array() );
	$w      = sim06_world( $writer, $catalog, $classifier, 'whatsapp', $clock );
	$out    = sim06_handle( $w );
	sim06_check( 'handoff' === $out && 'action_or_classification_unavailable' === $w['threads']->thread->reason, "IA caída ({$label}): traspaso con motivo" );
	sim06_check( array() === $w['threads']->by( 'bot' ) && 0 === $writer->calls && 0 === $w['counts']->enqueued && 1 === $w['counts']->notified, "IA caída ({$label}): nada sale a la clienta sin modelo y el equipo queda avisado" );
	sim06_check( 1 === count( $w['threads']->by( 'customer' ) ), "IA caída ({$label}): la conversación se conserva" );
}

// 3. Almacén caído o lento: la consulta del catálogo falla y no se inventa el precio; un catálogo lento que responde usa su precio real.
$down = static function (): array {
	throw new RuntimeException( 'Lock wait timeout exceeded; ' . SIM06_PHONE );
};
$w   = sim06_world( new SIM06Writer( $healthy() ), $down, sim06_classifier( Intent::Stock ), 'whatsapp', $clock );
$out = sim06_handle( $w );
sim06_check( 'handoff' === $out && array( $handoff ) === array_map( static fn( Message $m ): string => $m->body, $w['threads']->by( 'bot' ) ), 'Almacén caído: traspaso con la plantilla, sin respuesta del modelo' );
sim06_check( sim06_no_invented( $w ), 'Almacén caído: ningún precio inventado' );
sim06_check( 1 === count( $w['incidents'] ) && 'store' === $w['incidents'][0]['provider'] && 'tool_error' === $w['incidents'][0]['reason'] && sim06_clean_incidents( $w['incidents'], $w['threads']->thread->id, 'Lock wait' ), 'Almacén caído: incidente de la tienda sin datos personales ni error técnico' );

$slow_clock = new FixedClock( new DateTimeImmutable( '2026-03-02 15:00:00', new DateTimeZone( 'UTC' ) ) );
$slow       = static function ( string $query ) use ( $catalog, $slow_clock ): array {
	$slow_clock->set( $slow_clock->now()->modify( '+25 seconds' ) );
	return $catalog( $query );
};
$w     = sim06_world( new SIM06Writer( $healthy() ), $slow, sim06_classifier( Intent::Stock ), 'web', $slow_clock );
$out   = sim06_handle( $w );
$bots  = $w['threads']->by( 'bot' );
sim06_check( 'pending' === $out && 1 === count( $bots ) && str_contains( $bots[0]->body, '150.000' ) && str_contains( $bots[0]->body, 'Espuma Calmante' ) && array() === $w['incidents'], 'Almacén lento que responde: precio y nombre del catálogo, sin incidente' );

// 4. Recuperación: la asesora devuelve el hilo al bot y, con el modelo de vuelta, responde una vez con el precio real.
$writer = new SIM06Writer( array_merge( array( new RuntimeException( 'writer_busy' ) ), $healthy() ) );
$w      = sim06_world( $writer, $catalog, sim06_classifier( Intent::Stock ), 'whatsapp', $clock );
sim06_handle( $w );
$w['threads']->thread = $w['threads']->thread->take( 7 )->resume()->receive_event();
$w['threads']->append( $w['threads']->thread->id, SIM06_TEAM, new Message( $w['threads']->thread->sequence_no + 1, 'customer', 'text', SIM06_TEXT, Delivery::Received ), $w['threads']->thread->version );
$out  = sim06_handle( $w );
$bots = $w['threads']->by( 'bot' );
sim06_check( 'pending' === $out && 2 === count( $bots ) && $handoff === $bots[0]->body && str_contains( $bots[1]->body, '150.000' ), 'Recuperación del modelo: un aviso durante la caída y una respuesta con el precio real después' );
sim06_check( 2 === count( $w['threads']->by( 'customer' ) ) && 1 === count( $w['incidents'] ) && 'writer_busy' === $w['incidents'][0]['reason'], 'Recuperación del modelo: historial completo y un solo incidente' );
$again = $w['turn']->handle( $w['threads']->thread->id, SIM06_TEAM, $w['threads']->thread->generation, $w['threads']->thread->version - 1, SIM06_TEXT );
sim06_check( 'discarded' === $again && 2 === count( $w['threads']->by( 'bot' ) ), 'Recuperación del modelo: el turno repetido no vuelve a responder' );

// 5. WhatsApp/Meta caído: la entrega queda incierta o pendiente y al recuperarse sale una sola vez.
final class SIM06Deliveries implements MessageDeliveryStore {
	/** @var list<DeliveryResult> */
	public array $records = array();
	public function __construct( public Conversation $thread, public Identity $identity, public Message $message, public array $events = array() ) {}
	public function start( string $job_id, callable $authorize ): ?MessageDeliveryContext {
		$context = new MessageDeliveryContext(
			$this->thread,
			$this->identity,
			$this->message,
			$this->thread->generation,
			$this->thread->owner_id,
			false,
			'service',
			array( 'channel' => 'whatsapp', 'account' => 'sim-account', 'sender' => SIM06_PHONE, 'purpose' => 'service', 'granted' => true ),
			$this->events
		);
		return $authorize( $context ) ? $context : null;
	}
	public function record( string $job_id, DeliveryResult $result, DateTimeImmutable $at ): void {
		$this->records[] = $result;
		$m               = $this->message;
		// Como el almacén real: el resultado se guarda sin cuerpo y solo un pendiente sigue elegible para reintento.
		$this->message = new Message( $m->sequence_no, $m->author, $m->kind, $m->body, $result->delivery );
	}
}
$policy = new class() implements ChannelPolicy {
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		return array( 'allowed' => true, 'reason' => 'service_window', 'version' => null, 'suggest_review' => false );
	}
	public function window_seconds( string $channel, string $account ): ?int {
		return 86400;
	}
};
/**
 * @param list<mixed> $script Respuestas o excepciones del proveedor, en orden.
 * @return array{deliver:DeliverMessage,store:SIM06Deliveries,calls:object}
 */
function sim06_delivery( array $script, ChannelPolicy $policy, FixedClock $clock ): array {
	$calls  = (object) array( 'n' => 0, 'bodies' => array() );
	$thread = new Conversation( 'sim06-meta', 'sim06-identity', SIM06_TEAM, ConversationState::Bot, null, 3, 1, 2 );
	$store  = new SIM06Deliveries( $thread, new Identity( 'whatsapp', 'sim-account', SIM06_PHONE ), new Message( 2, 'bot', 'text', $GLOBALS['handoff'], Delivery::Pending ) );
	$request = static function ( string $url, string $token, array $payload ) use ( &$script, $calls ): array {
		++$calls->n;
		$calls->bodies[] = $payload['text']['body'] ?? '';
		$step = array_shift( $script ) ?? new RuntimeException( 'unscripted' );
		if ( $step instanceof Throwable ) {
			throw $step;
		}
		return $step;
	};
	$transport = new Transport( 'whatsapp', 'v22.0', array( 'sim-account' => array( 'destination' => '570000000000', 'token' => 'sim-token' ) ), $clock, $request );
	$deliver   = new DeliverMessage( $store, $policy, $clock, static fn(): bool => true, static fn(): Transport => $transport );
	return array( 'deliver' => $deliver, 'store' => $store, 'calls' => $calls );
}
$ok    = array( 'status' => 200, 'body' => array( 'message_id' => 'wamid.sim06' ) );
$cases = array(
	'tiempo agotado' => array( array( new RuntimeException( 'cURL error 28' ) ), 'uncertain', Delivery::Uncertain ),
	'503'            => array( array( array( 'status' => 503, 'body' => array() ) ), 'uncertain', Delivery::Uncertain ),
	'token vencido'  => array( array( array( 'status' => 401, 'body' => array( 'error' => array( 'code' => 190 ) ) ) ), 'failed', Delivery::Failed ),
);
foreach ( $cases as $label => [ $script, $expected, $state ] ) {
	$d     = sim06_delivery( $script, $policy, $clock );
	$first = $d['deliver']->handle( 'job-1', static fn() => null );
	sim06_check( $expected === $first && $state === $d['store']->message->delivery && 1 === $d['calls']->n, "Meta caído ({$label}): queda {$expected} tras un intento" );
	$retry = $d['deliver']->handle( 'job-1', static fn() => null );
	sim06_check( 'done' === $retry && 1 === $d['calls']->n, "Meta caído ({$label}): el reintento no repite un envío que quizá salió" );
	sim06_check( $GLOBALS['handoff'] === $d['store']->message->body && array() === array_filter( $d['store']->records, static fn( DeliveryResult $r ): bool => null !== $r->remote_id ), "Meta caído ({$label}): el mensaje se conserva y el resultado no lleva cuerpo" );
}
$d = sim06_delivery( array( array( 'status' => 429, 'body' => array( 'error' => array( 'code' => 130429 ) ) ), $ok ), $policy, $clock );
sim06_check( 'retry' === $d['deliver']->handle( 'job-2', static fn() => null ) && Delivery::Pending === $d['store']->message->delivery, 'Meta con límite de tasa: queda pendiente para reintento' );
sim06_check( 'done' === $d['deliver']->handle( 'job-2', static fn() => null ) && Delivery::Sent === $d['store']->message->delivery, 'Meta recuperado: el reintento entrega' );
sim06_check( 'done' === $d['deliver']->handle( 'job-2', static fn() => null ) && 2 === $d['calls']->n && 1 === count( array_unique( $d['calls']->bodies ) ), 'Meta recuperado: un tercer intento no reenvía; el texto fue el mismo' );

// 6. Transportadora caída: sin guía ni enlace inventados; al volver responde la guía real del ensayo.
$carrier = new CarrierSandbox();
$issued  = $carrier->issue( 'SIM06-' . str_repeat( 'a', 32 ), array( 'order_id' => 1001, 'city_code' => '11001', 'recipient_name' => 'Cliente Ensayo', 'phone' => substr( SIM06_PHONE, 2 ), 'address' => 'Calle Ficticia 1', 'declared_value' => 150000, 'weight_grams' => 300, 'pieces' => 1, 'cod_amount' => 0 ) );
$carrier->inject( 'query', 'down' );
$down_q  = $carrier->query( (string) $issued['guide'] );
$back_q  = $carrier->query( (string) $issued['guide'] );
sim06_check( '' !== $issued['guide'] && 'carrier_down' === $down_q['reason'] && '' === $down_q['guide'] && '' === $down_q['link'] && '' === $down_q['state'], 'Transportadora caída: sin guía, enlace ni estado inventados' );
sim06_check( $issued['guide'] === $back_q['guide'] && '' !== $back_q['state'] && false === $carrier->live(), 'Transportadora recuperada: la misma guía de ensayo, nunca una integración activa' );

// 7. El registro de incidentes contiene sus propios fallos y descarta proveedores o códigos fuera de lista.
$broken = new ProviderIncident( static function (): void { throw new RuntimeException( 'disk full' ); }, $clock );
$kept   = array();
$open   = new ProviderIncident( static function ( array $i ) use ( &$kept ): void { $kept[] = $i; }, $clock );
sim06_check( false === $broken->record( 'ai', 'writer_timeout', 'x' ), 'Incidente: un destino roto no rompe el turno' );
sim06_check( false === $open->record( 'deepseek', 'writer_timeout', 'x' ) && true === $open->record( 'meta', 'Error: ' . SIM06_PHONE, 'x' ) && 'unknown' === $kept[0]['reason'] && '2026-03-02T15:00:00Z' === $kept[0]['at'], 'Incidente: proveedor fuera de lista descartado y código libre reducido a unknown' );

/** Código de la excepción de una operación, o vacío si terminó. */
function sim06_error( callable $operation ): string {
	try {
		$operation();
	} catch ( OperationRejected $error ) {
		return $error->reason;
	} catch ( DomainException $error ) {
		return $error->getMessage();
	}
	return '';
}

/** Entrega de un mensaje del hilo dado, con un proveedor que siempre acepta. */
function sim06_send( Conversation $thread, Message $message, ChannelPolicy $policy, FixedClock $clock, array $events = array() ): array {
	$calls     = (object) array( 'n' => 0 );
	$store     = new SIM06Deliveries( $thread, new Identity( 'whatsapp', 'sim-account', SIM06_PHONE ), $message, $events );
	$transport = new Transport(
		'whatsapp',
		'v22.0',
		array( 'sim-account' => array( 'destination' => '570000000000', 'token' => 'sim-token' ) ),
		$clock,
		static function () use ( $calls ): array {
			++$calls->n;
			return array( 'status' => 200, 'body' => array( 'message_id' => 'wamid.sim06.' . $calls->n ) );
		}
	);
	$deliver   = new DeliverMessage( $store, $policy, $clock, static fn(): bool => true, static fn(): Transport => $transport );
	$first     = $deliver->handle( 'job-send', static fn() => null );
	$again     = $deliver->handle( 'job-send', static fn() => null );
	return array( 'first' => $first, 'again' => $again, 'calls' => $calls->n, 'delivery' => $store->message->delivery );
}

// 8. Toma concurrente: dos asesoras ven la misma versión del hilo en espera. Gana una; solo ella puede sacar un mensaje.
$threads = new SIM06Threads( ( new Conversation( 'sim06-take', 'sim06-identity', SIM06_TEAM, ConversationState::Bot, null, 1, 1, 1 ) )->request_human( 'customer_request', $clock->now() ) );
$notices = (object) array( 'n' => 0 );
$yes     = static fn(): bool => true;
$move    = new Transfer( $threads, new SIM06Work(), $yes, $yes, static fn(): bool => false, $clock, static function () use ( $notices ): void { ++$notices->n; } );
$seen    = $threads->thread->version;
$take    = static fn( int $agent ): string => sim06_error( static fn() => $move->take( new Actor( $agent, SIM06_TEAM, array() ), 'sim06-take', $seen, 1, 'whatsapp' ) );
$first   = $take( 7 );
$second  = $take( 8 );
$repeat  = $take( 7 );
sim06_check( '' === $first && 'stale_thread' === $second && 7 === $threads->thread->owner_id && ConversationState::Human === $threads->thread->state, "Toma concurrente: un solo dueño; la segunda asesora recibe stale_thread ({$first}|{$second})" );
sim06_check( 'stale_thread' === $repeat && $seen + 1 === $threads->thread->version && 0 === $notices->n, 'Toma concurrente: repetir la toma no cambia versión; tomar no genera avisos' );
$owned = $threads->thread;
$seq   = $owned->sequence_no;
$late  = sim06_send( $owned, new Message( $seq, 'bot', 'text', $handoff, Delivery::Pending ), $policy, $clock );
$other = sim06_send( $owned, new Message( $seq, 'agent', 'text', 'Soy la otra asesora', Delivery::Pending, 8 ), $policy, $clock );
$mine  = sim06_send( $owned, new Message( $seq, 'agent', 'text', 'Soy tu asesora', Delivery::Pending, 7 ), $policy, $clock );
sim06_check( 0 === $late['calls'] && 0 === $other['calls'], 'Toma concurrente: ni el bot pendiente ni la otra asesora llegan al proveedor' );
sim06_check( 1 === $mine['calls'] && Delivery::Sent === $mine['delivery'] && 'done' === $mine['again'], 'Toma concurrente: una sola salida de la dueña; repetir el trabajo no reenvía' );

// 9. Dos pestañas en el simulador: misma versión, un efecto; el doble clic con el mismo evento no duplica.
$sim_now = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
$run     = Run::start( World::memory_store(), World::factory(), $sim_now, 'site-1', 7, 42, 'America/Bogota', new DateTimeImmutable( '2026-12-20T14:00:00Z' ) );
$sends   = (object) array( 'n' => 0 );
$spy     = static function ( string ...$args ) use ( $sends ): array {
	++$sends->n;
	return MetaSandbox::exchange( ...$args );
};
$version = static fn(): int => $run->describe()['version'];
$command = static function ( string $role, string $action, string $event, int $expected, array $extra = array() ) use ( $run, $spy ): array {
	return PracticeSession::command( $run, array( 'channel' => 'whatsapp', 'role' => $role, 'action' => $action, 'event_id' => $event, 'expected_version' => $expected ) + $extra, $spy );
};
$view    = static fn(): array => PracticeSession::read( $run, array( 'channel' => 'whatsapp', 'role' => 'supervisor' ) )['result'];
$command( 'customer', 'human', 'sim06-human', $version() );
$seen    = $version();
$command( 'agent', 'take', 'sim06-take-a', $seen );
$tab_b   = sim06_error( static fn() => $command( 'agent', 'take', 'sim06-take-b', $seen ) );
sim06_check( 'conflict' === $tab_b && 'agent' === $view()['owner'], "Dos pestañas: la segunda toma con la versión vieja responde conflicto ({$tab_b})" );
$seen    = $version();
$before  = count( $view()['messages'] );
$sent    = $sends->n;
$command( 'agent', 'reply', 'sim06-reply', $seen );
$one     = array( count( $view()['messages'] ), $sends->n );
$double  = $command( 'agent', 'reply', 'sim06-reply', $seen );
$stale   = sim06_error( static fn() => $command( 'agent', 'reply', 'sim06-reply-b', $seen ) );
sim06_check( $before + 1 === $one[0] && $sent + 1 === $one[1] && $one === array( count( $view()['messages'] ), $sends->n ) && 'conflict' === $stale, 'Dos pestañas: una sola respuesta y una sola salida; repetir el evento o usar la versión vieja no duplica' );
$command( 'supervisor', 'meta_timeout', 'sim06-timeout', $version() );
$lost    = $view();
$count   = $sends->n;
$command( 'supervisor', 'meta_timeout', 'sim06-timeout', $version() - 1 );
sim06_check( 'uncertain' === ( $lost['transport']['status'] ?? '' ) && str_contains( implode( ' ', $lost['effects'] ), 'Se desconoce si llegó' ) && $count === $sends->n, 'Resultado incierto visible en el simulador; repetir el mismo evento no vuelve a enviar' );

// 10. Fuera de horario y festivo: la clienta que pide una persona sabe cuándo vuelven, sin minutos inventados.
$hours  = BusinessHours::from_array( array( 'weekly' => array_fill_keys( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ), array( array( '09:00', '18:00' ) ) ) ) );
$queue  = array( 'ahead' => 0, 'on_duty' => 2, 'pace_seconds' => 300 );
$moment = static fn( string $local ): FixedClock => new FixedClock( new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) ) );
foreach ( array(
	'domingo'        => array( '2026-03-08 10:00:00', 'fuera de horario. Una asesora te responderá mañana a las 9:00' ),
	'noche'          => array( '2026-03-03 22:00:00', 'fuera de horario. Una asesora te responderá mañana a las 9:00' ),
	'festivo lunes'  => array( '2026-03-23 10:00:00', 'fuera de horario. Una asesora te responderá mañana a las 9:00' ),
	'dentro'         => array( '2026-03-03 10:00:00', 'Hay alguien del equipo en turno' ),
) as $label => [ $local, $expected ] ) {
	$threads = new SIM06Threads( new Conversation( 'sim06-hours', 'sim06-identity', SIM06_TEAM ) );
	$sent    = (object) array( 'enqueued' => 0, 'notified' => 0 );
	$hatch   = new EscapeHatch(
		$threads,
		new SIM06Work(),
		$moment( $local ),
		new SIM06Copy(),
		static fn(): array => $queue,
		static fn(): BusinessHours => $hours,
		static function () use ( $sent ): void { ++$sent->enqueued; },
		static function () use ( $sent ): void { ++$sent->notified; }
	);
	$t     = $threads->thread;
	$out   = $hatch->handle( $t->id, SIM06_TEAM, $t->generation, $t->version, 'Quiero hablar con una asesora' );
	$reply = (string) $out['reply'];
	sim06_check( 'handoff' === $out['action'] && ConversationState::Waiting === $threads->thread->state && str_contains( $reply, $expected ) && ! str_contains( $reply, 'minutos' ), "Horario ({$label}): traspaso y mensaje coherente con el horario" );
	$again = $hatch->handle( $t->id, SIM06_TEAM, $t->generation, $t->version, 'Quiero hablar con una asesora' );
	sim06_check( 'duplicate' === $again['action'] && 1 === count( $threads->by( 'bot' ) ) && 1 === $sent->enqueued && 1 === $sent->notified, "Horario ({$label}): pedirlo dos veces no duplica mensaje, salida ni aviso" );
}

// 11. Ventana vencida con la política real de Meta: 0 llamadas al proveedor y motivo legible para la asesora.
$meta  = new MetaPolicy( $clock, array( 'whatsapp' => array( 'sim-account' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array() ) ) ) );
$fact  = static fn( int $ago, bool $echo = false ): array => array(
	'event' => new InboundEvent( 'whatsapp', 'sim-account', SIM06_PHONE, 'e' . $ago, 'm' . $ago, $clock->now()->modify( "-{$ago} seconds" ) ),
	'kind'  => 'message.text',
	'echo'  => $echo,
	'private' => true,
);
$bot    = new Conversation( 'sim06-window', 'sim06-identity', SIM06_TEAM, ConversationState::Bot, null, 3, 1, 2 );
$answer = new Message( 2, 'bot', 'text', $handoff, Delivery::Pending );
$inside = sim06_send( $bot, $answer, $meta, $clock, array( $fact( 86399 ) ) );
$edge   = sim06_send( $bot, $answer, $meta, $clock, array( $fact( 86400 ) ) );
$echoed = sim06_send( $bot, $answer, $meta, $clock, array( $fact( 90000 ), $fact( 60, true ) ) );
sim06_check( 1 === $inside['calls'] && Delivery::Sent === $inside['delivery'], 'Ventana: un segundo antes de las 24 h sale una vez' );
sim06_check( 0 === $edge['calls'] && Delivery::Sent !== $edge['delivery'] && 0 === $echoed['calls'], 'Ventana vencida: 0 llamadas; un eco propio no la reabre' );
$matrix = $meta->capabilities( 'whatsapp', 'sim-account', 'closed', array( 'granted' => true ) );
sim06_check( true === $matrix['review'] && 'window_closed' === $matrix['reason'] && str_contains( (string) $matrix['formats']['text']['text'], '24 horas está cerrada' ), 'Ventana vencida: queda para una persona con el motivo en español' );

// 12. Eco e inversión de acuses: el eco propio no hace nada; una respuesta desde la aplicación nativa detiene al bot.
$threads = new SIM06Threads( new Conversation( 'sim06-echo', 'sim06-identity', SIM06_TEAM ) );
$seen    = array();
$log     = (object) array( 'receipts' => 0, 'reviews' => 0, 'turns' => array(), 'halted' => 0, 'known' => true, 'open' => array() );
$native  = new HaltOnNativeReply(
	$threads,
	static fn(): Conversation => $threads->thread,
	static fn(): array => array( 'known' => $log->known, 'open' => $log->open, 'card' => false ),
	$clock,
	static function () use ( $log ): void { ++$log->halted; }
);
$process = new ProcessEvent(
	$threads,
	new SIM06Work(),
	static fn(): int => SIM06_TEAM,
	static function ( array $batch ) use ( &$seen ): array {
		$fresh = array();
		foreach ( $batch as $item ) {
			if ( ! isset( $seen[ $item->event->event_id ] ) ) {
				$seen[ $item->event->event_id ] = true;
				$fresh[] = $item;
			}
		}
		return $fresh;
	},
	static fn(): bool => true,
	static function (): void {},
	static function ( ChannelEvent $item ) use ( $native, $log ): void { $native->handle( $item, static function () use ( $log ): void { ++$log->receipts; } ); },
	static function () use ( $log ): void { ++$log->reviews; },
	static function ( Conversation $thread, array $items ) use ( $log ): void { $log->turns[] = count( $items ); },
	static fn(): bool => true
);
$event = static fn( string $id, string $kind, ?string $text = null ): ChannelEvent => new ChannelEvent( new InboundEvent( 'instagram', 'sim-account', 'sim-sender', $id, $id, $clock->now() ), $kind, $text, 'message.text' === $kind, false, 'message.echo' === $kind && null !== $text ? array( 'echo_text' => $text ) : array() );
$echo  = $event( 'mid.echo', 'message.echo', 'Respuesta del bot' );
// Ningún adaptador puede presentar un eco como una pregunta nueva de la clienta.
$forged = '';
try {
	new ChannelEvent( new InboundEvent( 'instagram', 'sim-account', 'sim-sender', 'mid.forged', 'mid.forged', $clock->now() ), 'message.echo', 'Otra', true );
} catch ( InvalidArgumentException $error ) {
	$forged = $error->getMessage();
}
sim06_check( 'invalid_channel_event' === $forged, 'Eco: no puede construirse como entrada que abra turno' );
$process->handle( array( $echo ) );
$process->handle( array( $echo ) );
sim06_check( 1 === $log->receipts && array() === $threads->messages && array() === $log->turns && 0 === $log->reviews && 1 === $threads->thread->version && 0 === $log->halted, 'Eco propio: se concilia una vez, sin mensaje, turno, aviso ni parada; repetido no hace nada' );
$text = $event( 'mid.text', 'message.text', 'Gracias' );
$process->handle( array( $event( 'mid.echo2', 'message.echo', 'Otra' ), $text ) );
$process->handle( array( $text ) );
sim06_check( array( 1 ) === $log->turns && 1 === count( $threads->by( 'customer' ) ), 'Eco propio en ráfaga: el turno solo lleva el mensaje de la clienta, una vez' );
$log->known = false;
$app        = $event( 'mid.app', 'message.echo', 'Te ayudo yo' );
$version    = $threads->thread->version;
$process->handle( array( $app ) );
$stopped = $threads->thread;
$process->handle( array( $app ) );
$process->handle( array( $event( 'mid.text2', 'message.text', 'Listo' ) ) );
sim06_check( ConversationState::Waiting === $stopped->state && NativeEcho::NATIVE === $stopped->reason && $version + 1 === $stopped->version && 1 === $log->halted && array( 1 ) === $log->turns, 'Eco de la app nativa: el hilo pasa a espera una vez y el mensaje siguiente no abre turno' );
sim06_check( 'Alguien respondió desde la aplicación del canal. El asistente se detuvo.' === ( new ThreadSummary() )->build( $stopped, array() )['waiting'], 'Eco de la app nativa: la asesora lee por qué espera' );
$once = $threads->thread;
$process->handle( array( $event( 'mid.app2', 'message.echo', 'Sigo' ) ) );
sim06_check( $once === $threads->thread && 1 === $log->halted, 'Eco de la app nativa: una segunda respuesta no repite la parada' );

// 12b. Reglas: solo no detiene lo demostrablemente propio.
$send = static fn( string $body, string $delivery, string $kind = 'text', string $author = 'bot' ): array => compact( 'author', 'kind', 'body', 'delivery' );
$card = "Sérum calmante\n\n$65.000 https://bsc.test/producto/serum";
foreach ( array(
	'ID conocido'                          => array( null, true, 'x', null, array() ),
	'plantilla que explica un enlace'      => array( null, false, null, 'template', array(), true ),
	'plantilla sin envío que la explique'  => array( NativeEcho::UNVERIFIED, false, null, 'template', array() ),
	'plantilla con un texto sin enlace'    => array( NativeEcho::UNVERIFIED, false, null, 'template', array( $send( 'Hola', 'in_flight' ) ) ),
	'mismo texto saliendo'                 => array( null, false, ' Hola ', null, array( $send( 'Hola', 'in_flight' ) ) ),
	'primer fragmento de la tarjeta'       => array( null, false, 'Sérum calmante $65.000', null, array( $send( $card, 'in_flight' ) ) ),
	'sin envíos pendientes'                => array( NativeEcho::NATIVE, false, 'Hola', null, array() ),
	'otro texto saliendo'                  => array( NativeEcho::NATIVE, false, 'Yo sigo', null, array( $send( 'Hola', 'in_flight' ) ) ),
	'foto desde la app'                    => array( NativeEcho::NATIVE, false, null, null, array() ),
	'texto de un envío ya incierto'        => array( NativeEcho::UNVERIFIED, false, 'Hola', null, array( $send( 'Hola', 'uncertain' ) ) ),
	'enlace saliendo, texto no comparable' => array( NativeEcho::UNVERIFIED, false, 'Paga aquí https://pago.test/a', null, array( $send( 'pedido-7', 'in_flight', 'link' ) ) ),
	'enlace incierto y foto'               => array( NativeEcho::UNVERIFIED, false, null, null, array( $send( 'pedido-7', 'uncertain', 'link' ) ) ),
	'la URL sola no confunde'              => array( NativeEcho::NATIVE, false, 'https://otra.test', null, array( $send( 'https://bsc.test/p', 'in_flight' ) ) ),
) as $label => $case ) {
	[ $expected, $known, $said, $attachment, $open ] = $case;
	sim06_check( $expected === NativeEcho::reason( $known, $said, $attachment, $open, $case[5] ?? false ), 'Regla del eco: ' . $label );
}

// 12c. Estados: espera conserva motivo y reloj, propietaria no cambia y resuelto sigue resuelto.
$now     = $clock->now();
$later   = $now->modify( '+60 seconds' );
$waiting = new Conversation( 'sim06-state', 'sim06-identity', SIM06_TEAM, ConversationState::Waiting, null, 4, 2, 1, 'bsc_consult', $now );
$halted  = $waiting->halt( NativeEcho::NATIVE, $later, $later );
sim06_check( 'bsc_consult' === $halted->reason && $halted->waiting_since === $waiting->waiting_since && 3 === $halted->generation, 'En espera: conserva el motivo y el reloj, y anula lo pendiente' );
$owned = new Conversation( 'sim06-state', 'sim06-identity', SIM06_TEAM, ConversationState::Human, 7, 4, 2, 1 );
sim06_check( $owned === $owned->halt( NativeEcho::NATIVE, $later, $later ), 'Con propietaria: no cambia' );
$resolved = new Conversation( 'sim06-state', 'sim06-identity', SIM06_TEAM, ConversationState::Resolved, null, 4, 2, 1, null, null, $now );
$marked   = $resolved->halt( NativeEcho::NATIVE, $later, $later );
sim06_check( $resolved === $resolved->halt( NativeEcho::NATIVE, $now, $later ), 'Resuelto: una respuesta anterior a la resolución no lo marca' );
sim06_check( ConversationState::Resolved === $marked->state && NativeEcho::NATIVE === $marked->reason && $marked === $marked->halt( NativeEcho::NATIVE, $later, $later ), 'Resuelto: sigue resuelto, marcado una sola vez' );
sim06_check( ConversationState::Waiting === $marked->reopen( $later )->state && ConversationState::Bot === $resolved->reopen( $later )->state, 'Resuelto y marcado: la siguiente entrada va a una persona; sin marca, al bot' );

$receipt = static fn( string $now, string $next ): string => Delivery::apply_receipt( Delivery::from( $now ), Delivery::from( $next ) )->value;
sim06_check( array( 'delivered', 'delivered', 'read', 'delivered', 'failed' ) === array( $receipt( 'uncertain', 'delivered' ), $receipt( 'delivered', 'uncertain' ), $receipt( 'read', 'accepted' ), $receipt( 'delivered', 'failed' ), $receipt( 'failed', 'uncertain' ) ), 'Acuses invertidos o tardíos: lo incierto se resuelve y lo confirmado no retrocede' );

// 13. Costo: una reserva por llamada al modelo, repetir el evento no cobra otra vez y sin cupo no hay llamada ni precio.
$writer = new SIM06Writer( $healthy() );
$w      = sim06_world( $writer, $catalog, sim06_classifier( Intent::Stock ), 'whatsapp', $clock );
$out    = sim06_handle( $w );
$usage  = $w['usage'];
sim06_check( 'pending' === $out && 2 === $writer->calls && 2 === count( $usage->reserved ) && 2 === count( array_unique( $usage->reserved ) ) && array( 49, 49 ) === array_column( $usage->settled, 'cost' ), 'Costo: dos llamadas, dos reservas distintas y el costo conciliado de cada una' );
$replay = $w['turn']->handle( $w['threads']->thread->id, SIM06_TEAM, 1, 2, SIM06_TEXT );
sim06_check( 'discarded' === $replay && 2 === $writer->calls && 2 === count( $usage->reserved ), 'Costo: el evento repetido no reserva ni llama de nuevo' );
$writer                = new SIM06Writer( $healthy() );
$w                     = sim06_world( $writer, $catalog, sim06_classifier( Intent::Stock ), 'whatsapp', $clock );
$w['usage']->allow     = false;
$out                   = sim06_handle( $w );
$bots                  = $w['threads']->by( 'bot' );
sim06_check( 'handoff' === $out && 0 === $writer->calls && array() === $w['usage']->settled && 1 === count( $bots ) && $handoff === $bots[0]->body && ConversationState::Waiting === $w['threads']->thread->state && 1 === $w['counts']->notified, 'Sin cupo: 0 llamadas al modelo, plantilla de traspaso y una persona avisada' );
sim06_check( sim06_no_invented( $w ), 'Sin cupo: ningún precio ni producto inventado' );

// 14. Cero llamadas reales: no hay cliente HTTP de WordPress ni de PHP en este proceso.
sim06_check( ! function_exists( 'wp_remote_request' ) && ! function_exists( 'wp_remote_post' ) && ! function_exists( 'wp_mail' ), 'Sin red: ningún cliente HTTP ni de correo de WordPress cargado' );

echo "SIM06: {$sim06_pass} pasaron, {$sim06_fail} fallaron\n";
if ( $sim06_fail > 0 ) {
	exit( 1 );
}
echo "SIM06 OK\n";

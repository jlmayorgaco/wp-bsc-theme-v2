<?php
/**
 * Reseña y referida tras la entrega (MKT04).
 *
 * `AskReview`, `OfferReferral`, `RequestReview` y `OfferGuide` reales, con `ArbitrateSend`, `FrequencyCap`, `ControlGroup` y
 * `RichMessage` reales. El libro de entregas, las conversaciones, la evidencia, el almacén de estados, el plan, el programa de
 * referidas y los enlaces son dobles en memoria que cumplen los puertos. Los textos salen de `messages/es_CO/care.md` y
 * `messages/es_CO/review-ask.md` con una réplica del compositor (la plantilla nueva aún no está en el catálogo generado). Datos
 * sintéticos, sin red, sin base de datos y sin archivos escritos. Cada escenario crea su propio mundo: la lista corre directa e invertida.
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
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once $root . '/tests/Fakes/FixedClock.php';

use BSC\Chat\Application\AfterSales\OfferGuide;
use BSC\Chat\Application\AfterSales\RequestReview;
use BSC\Chat\Application\Outreach\ArbitrateSend;
use BSC\Chat\Application\Outreach\AskReview;
use BSC\Chat\Application\Outreach\OfferReferral;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\FrequencyCap;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

const M4_CONFIRMED = '2026-06-10T14:00:00Z';
const M4_THREAD    = 'th-mkt04-0001';
const M4_CODE      = 'BELLA-AB12';
const M4_BENEFIT   = 'Quien la use recibe un beneficio en su primera compra.';

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function m4_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'MKT04: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function m4_same( mixed $actual, mixed $expected, string $what ): void {
	m4_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

/**
 * @param array<string,mixed> $result Resultado.
 * @param string              $status Estado esperado.
 * @param string              $reason Motivo esperado.
 * @param string              $what Qué se comprueba.
 */
function m4_stop( array $result, string $status, string $reason, string $what ): void {
	m4_check( ( $result['status'] ?? null ) === $status && ( $result['reason'] ?? null ) === $reason, $what . ' (recibió ' . ( $result['status'] ?? '?' ) . '/' . ( $result['reason'] ?? '?' ) . ', esperaba ' . $status . '/' . $reason . ')' );
	m4_check( ! isset( $result['text'] ) && ! isset( $result['message'] ), $what . ': una parada no trae texto para la clienta.' );
}

/** Réplica del compositor (el catálogo generado aún no trae `review-ask`). */
class M4Copy implements ReplyComposer {
	public const MARKERS = array(
		'care'       => array( 'order', 'product', 'step', 'usage', 'url' ),
		'review-ask' => array( 'order', 'product', 'code', 'benefit' ),
	);

	/** @param string $root Raíz del módulo. */
	public function __construct( private string $root ) {}

	/**
	 * @param string                $template Plantilla.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Si algo no está autorizado.
	 */
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = (string) file_get_contents( $this->root . '/messages/es_CO/' . $template . '.md' );
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || ! is_string( $value ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		foreach ( $found[1] as $name ) {
			if ( ! isset( $values[ '{{' . $name . '}}' ] ) ) {
				throw new InvalidArgumentException( 'missing_placeholder' );
			}
		}
		return trim( strtr( $text, $values ) );
	}
}

/** Libro de entregas en memoria. */
class M4Ledger implements DeliveryLedger {
	/** @var array<string,mixed>|null */
	public ?array $order = null;
	public bool $unowned = false;
	/** @var array{at:string,origin:string}|null */
	public ?array $confirmed = array(
		'at'     => M4_CONFIRMED,
		'origin' => 'customer_chat',
	);
	public int $reads    = 0;
	/** @var callable|null */
	public $on_read = null;
	/** @var list<string> */
	public array $cases = array();

	public function order( int $order_id ): ?array {
		++$this->reads;
		if ( is_callable( $this->on_read ) ) {
			( $this->on_read )( $this->reads );
		}
		return $this->order;
	}

	public function owner( int $order_id, array $order ): ?array {
		return $this->unowned ? null : array(
			'thread_id' => M4_THREAD,
			'team_id'   => 1,
			'channel'   => 'whatsapp',
		);
	}

	public function row( int $order_id, bool $lock = false ): ?array {
		return null;
	}

	public function ask( int $order_id, string $key, string $thread_id ): string {
		throw new LogicException( 'MKT04 no escribe la fila de la pregunta de entrega.' );
	}

	public function answer( int $order_id, string $state, int $actor_id ): string {
		throw new LogicException( 'MKT04 no mueve la entrega.' );
	}

	public function claim_case( int $order_id, string $reason, string $thread_id, int $actor_id ): string {
		throw new LogicException( 'MKT04 no abre casos de entrega.' );
	}

	public function mark_case( int $order_id, string $reason ): bool {
		$this->cases[] = $reason;
		if ( null !== $this->order ) {
			$this->order['case_open'] = true;
		}
		return true;
	}

	public function confirm( int $order_id, string $origin, int $at ): bool {
		throw new LogicException( 'MKT04 no confirma entregas.' );
	}

	public function confirmation( int $order_id ): ?array {
		return $this->confirmed;
	}

	public function note( int $order_id, string $text ): void {
		throw new LogicException( 'MKT04 no escribe notas del pedido.' );
	}

	public function candidates( int $limit, int $days, Closure $due_of ): array {
		return array();
	}
}

/** Conversaciones en memoria: solo se lee el estado. */
class M4Threads implements ConversationStore {
	public ConversationState $state = ConversationState::Bot;
	public int $reads               = 0;

	public function identity( Identity $identity ): Identity {
		throw new LogicException( 'identity' );
	}

	public function thread( string $identity_id, int $team_id ): Conversation {
		throw new LogicException( 'thread' );
	}

	public function get( string $id, int $team_id ): ?Conversation {
		++$this->reads;
		return new Conversation( $id, 'identity', $team_id, $this->state, ConversationState::Human === $this->state ? 7 : null );
	}

	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		throw new LogicException( 'MKT04 no guarda hilos.' );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException( 'MKT04 no escribe mensajes: lo hace quien entrega.' );
	}

	public function messages( string $id, int $team_id, int $after ): array {
		return array();
	}

	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		throw new LogicException( 'mark_read' );
	}

	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Evidencia de contacto configurable. */
class M4Facts implements ContactFacts {
	/** @var array<string,mixed> */
	public array $answer = array(
		'authorized' => true,
		'withdrawn'  => false,
		'purchased'  => false,
		'issue_open' => false,
	);
	public bool $down = false;
	/** @var list<string> */
	public array $purposes = array();

	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		$this->purposes[] = $purpose;
		if ( $this->down ) {
			throw new RuntimeException( 'facts_down' );
		}
		return $this->answer;
	}
}


/** Todo el mundo de una prueba: pedido, fichas, estados, plan, programa y cierres. */
class M4World {
	public M4Ledger $ledger;
	public M4Threads $threads;
	public M4Facts $facts;
	public M4Copy $copy;
	public FixedClock $clock;
	public bool $enabled    = true;
	public ?int $days       = 3;
	public bool $link_ok    = true;
	public bool $contact_ok = true;
	public ?ReplyComposer $ask_copy = null;
	/** @var array<string,string>|null */
	public ?array $program = array(
		'code'    => M4_CODE,
		'benefit' => M4_BENEFIT,
	);
	/** @var array<int,mixed> */
	public array $history = array();
	/** @var list<array<string,mixed>> */
	public array $rivals = array();
	/** @var list<array<string,mixed>> */
	public array $lines = array();
	/** @var array<int,array<string,array{state:string,thread_id:string}>> */
	public array $care = array();
	/** @var array<int,array<string,mixed>> */
	public array $plans     = array();
	public int $plan_writes = 0;
	/** @var list<string> */
	public array $moves = array();
	/** @var list<array{int,string,string}> */
	public array $kept              = array();
	public ?OfferGuide $guide       = null;
	public ?RequestReview $review   = null;
	public ?AskReview $ask          = null;
	public ?OfferReferral $referral = null;

	/** @param string $root Raíz del módulo. */
	public function __construct( string $root ) {
		$this->ledger        = new M4Ledger();
		$this->threads       = new M4Threads();
		$this->facts         = new M4Facts();
		$this->copy          = new M4Copy( $root );
		$this->clock         = new FixedClock( new DateTimeImmutable( M4_CONFIRMED ) );
		$this->ledger->order = array(
			'id'                 => 1234,
			'number'             => '1234',
			'status'             => 'completed',
			'paid'               => true,
			'customer_id'        => 55,
			'kind'               => 'ship',
			'code'               => 'AB12345',
			'link'               => 'https://example.com/guia',
			'saved_at'           => 1,
			'mail'               => false,
			'case_open'          => false,
			'delivery_confirmed' => true,
			'thread_mark'        => M4_THREAD,
		);
		$this->lines         = array(
			array(
				'product_id' => 11,
				'name'       => 'Sérum de niacinamida',
				'returned'   => false,
			),
			array(
				'product_id' => 12,
				'name'       => 'Crema hidratante',
				'returned'   => false,
			),
		);
		$this->at( '+3 days +1 hour' );
		$this->build();
	}

	/** @param string $modifier Desplazamiento desde la confirmación. */
	public function at( string $modifier ): void {
		$this->clock->set( ( new DateTimeImmutable( M4_CONFIRMED ) )->modify( $modifier ) );
	}

	/**
	 * Instante de la confirmación más un desplazamiento.
	 *
	 * @param string $modifier Desplazamiento.
	 */
	public function ts( string $modifier ): int {
		return ( new DateTimeImmutable( M4_CONFIRMED ) )->modify( $modifier )->getTimestamp();
	}

	/** Arma las cuatro clases con los mismos cierres. */
	public function build(): void {
		$read          = fn( int $id ): array => $this->care[ $id ] ?? array();
		$move          = function ( int $id, string $step, ?string $from, ?string $to, string $thread ): bool {
			$now = $this->care[ $id ][ $step ]['state'] ?? null;
			if ( $now !== $from ) {
				return false;
			}
			$this->moves[] = $step . ':' . ( $from ?? '-' ) . '>' . ( $to ?? '-' );
			if ( null === $to ) {
				unset( $this->care[ $id ][ $step ] );
			} else {
				$this->care[ $id ][ $step ] = array(
					'state'     => $to,
					'thread_id' => $thread,
				);
			}
			return true;
		};
		$sheet         = fn( int $product ): ?array => array(
			'routine_step' => 'sérum',
			'warnings'     => array(),
			'complete'     => true,
			'missing'      => array(),
		);
		$this->guide   = new OfferGuide(
			$this->ledger,
			$this->threads,
			$this->copy,
			$this->clock,
			$this->facts,
			fn(): bool => $this->enabled,
			fn(): bool => true,
			fn( int $id, array $order, array $owner, int $at ): array => array(
				'email'           => 'persona@example.com',
				'user_id'         => 55,
				'origin_at'       => $at,
				'origin_order_id' => $id,
				'aliases'         => array(),
				'person'          => hash( 'sha256', 'persona-55' ),
			),
			fn( int $id ): array => $this->lines,
			$sheet,
			$read,
			$move,
			fn( string $thread, int $team ): string => 'opened'
		);
		$contact       = function ( int $id ): ?array {
			if ( ! $this->contact_ok ) {
				throw new RuntimeException( 'contact_down' );
			}
			return array(
				'person'  => hash( 'sha256', 'persona-55' ),
				'rivals'  => $this->rivals,
				'history' => $this->history,
			);
		};
		$arbiter       = new ArbitrateSend( new FrequencyCap(), new ControlGroup( 'sintetico-secreto-0123456789', 0 ) );
		$this->review  = new RequestReview(
			$this->guide,
			$this->clock,
			$read,
			$move,
			fn(): ?int => $this->days,
			fn( int $id, array $order ): ?string => $this->ask?->review_url( $id, $order ),
			function ( int $id, string $thread, string $text ): bool {
				$this->kept[] = array( $id, $thread, $text );
				return true;
			}
		);
		$this->ask     = new AskReview(
			$this->guide,
			$this->review,
			$this->ask_copy ?? $this->copy,
			$arbiter,
			$this->clock,
			$read,
			fn(): ?int => $this->days,
			fn( int $id ): ?array => $this->plans[ $id ] ?? null,
			function ( int $id, string $thread, int $due, int $product ): bool {
				if ( isset( $this->plans[ $id ] ) ) {
					return false;
				}
				++$this->plan_writes;
				$this->plans[ $id ] = array(
					'state'      => 'planned',
					'due_at'     => $due,
					'product_id' => $product,
					'thread_id'  => $thread,
				);
				return true;
			},
			function ( int $id, string $reason ): void {
				if ( isset( $this->plans[ $id ] ) ) {
					$this->plans[ $id ]['state']  = 'cancelled';
					$this->plans[ $id ]['reason'] = $reason;
				}
			},
			fn( int $product, int $id ): ?string => $this->link_ok ? 'https://tienda.example.com/producto/' . $product . '/resena?pedido=' . $id : null,
			$contact
		);
		$this->referral = new OfferReferral(
			$this->guide,
			$this->copy,
			$arbiter,
			$this->clock,
			$read,
			$move,
			fn( int $id, array $order ): ?array => $this->program,
			$contact
		);
	}

	/**
	 * Pasos con su estado, para comparar.
	 *
	 * @return array<string,string>
	 */
	public function states(): array {
		$out = array();
		foreach ( $this->care[1234] ?? array() as $step => $row ) {
			$out[ $step ] = $row['state'];
		}
		ksort( $out );
		return $out;
	}
}

/** Mundo nuevo y vacío para un escenario. */
function m4_world(): M4World {
	global $root;
	return new M4World( $root );
}

/**
 * Cuenta los enlaces de un texto.
 *
 * @param string $text Texto.
 */
function m4_links( string $text ): int {
	return (int) preg_match_all( '#https?://#i', $text );
}

/**
 * Agenda y envía la solicitud, y la cierra como enviada.
 *
 * @param M4World $w Mundo.
 * @return array<string,mixed>
 */
function m4_ask_sent( M4World $w ): array {
	m4_same( $w->ask->plan( 1234 )['status'] ?? null, 'scheduled', 'Se agenda' );
	$w->at( '+3 days +1 hour' );
	$r = $w->ask->before_send( 1234 );
	m4_same( $r['status'] ?? null, 'send', 'La solicitud sale (' . ( $r['reason'] ?? '' ) . ')' );
	m4_same( $w->ask->finished( $r, 'sent' ), 'sent', 'Se cierra como enviada' );
	return $r;
}

/**
 * Responde con una elección y le añade, si corresponde, el código.
 *
 * @param M4World             $w Mundo.
 * @param array<string,mixed> $ask Solicitud enviada.
 * @param string              $choice `public`, `private` o `no`.
 * @return array<string,mixed>
 */
function m4_choose( M4World $w, array $ask, string $choice ): array {
	$reply = $w->review->reply( 1234, $ask['message']->wire_id( $choice ), M4_THREAD );
	return $w->referral->attach( 1234, $reply );
}

// ---------------------------------------------------------------- escenarios

/** Reglas puras: producto elegido y validación del programa. */
function m4_domain(): void {
	m4_same(
		AskReview::pick_product(
			array(
				array(
					'product_id' => 5,
					'name'       => 'Uno',
					'returned'   => true,
				),
				array(
					'product_id' => 6,
					'name'       => ' Dos ',
					'returned'   => false,
				),
			)
		),
		array(
			'product_id' => 6,
			'name'       => 'Dos',
		),
		'Se salta la devuelta y se recorta el nombre'
	);
	$bad_lines = array(
		'no es lista'        => 'x',
		'sin id'             => array( array( 'name' => 'A' ) ),
		'id cero'            => array(
			array(
				'product_id' => 0,
				'name'       => 'A',
			),
		),
		'id texto'           => array(
			array(
				'product_id' => '7',
				'name'       => 'A',
			),
		),
		'nombre vacío'       => array(
			array(
				'product_id' => 7,
				'name'       => '  ',
			),
		),
		'nombre con marcado' => array(
			array(
				'product_id' => 7,
				'name'       => 'A <b>',
			),
		),
		'nombre largo'       => array(
			array(
				'product_id' => 7,
				'name'       => str_repeat( 'a', 121 ),
			),
		),
		'vacía'              => array(),
	);
	foreach ( $bad_lines as $what => $lines ) {
		m4_same( AskReview::pick_product( $lines ), null, 'Sin producto: ' . $what );
	}
	$ok = array(
		'code'    => 'AB-12',
		'benefit' => '',
	);
	m4_same( OfferReferral::valid_program( $ok ), $ok, 'Un código sin beneficio vale' );
	$bad_programs = array(
		'minúscula'     => array(
			'code'    => 'ab-12',
			'benefit' => '',
		),
		'corto'         => array(
			'code'    => 'AB1',
			'benefit' => '',
		),
		'largo'         => array(
			'code'    => str_repeat( 'A', 25 ),
			'benefit' => '',
		),
		'símbolos'      => array(
			'code'    => 'AB 12',
			'benefit' => '',
		),
		'sin beneficio' => array( 'code' => 'AB-12' ),
		'no texto'      => array(
			'code'    => 'AB-12',
			'benefit' => 5,
		),
		'nulo'          => null,
	);
	foreach ( $bad_programs as $what => $program ) {
		m4_same( OfferReferral::valid_program( $program ), null, 'Programa inválido: ' . $what );
	}
	$bad_benefits = array( 'Deja una reseña y recibes un beneficio.', 'Gana puntos con tu opinión.', 'Si dejas cinco estrellas hay premio.', 'Participas en un sorteo.', 'A cambio de tu comentario.', 'Visita https://x.example.com', 'Escríbenos a ayuda@example.com', 'Solo si tu calificación es positiva.', 'Es obligatorio compartirlo.', str_repeat( 'a', 161 ) );
	foreach ( $bad_benefits as $benefit ) {
		m4_same(
			OfferReferral::valid_program(
				array(
					'code'    => 'AB-12',
					'benefit' => $benefit,
				)
			),
			null,
			'Beneficio condicionado o inválido: ' . $benefit
		);
	}
}

/** Camino normal: entrega confirmada, agenda, envío, reseña ligada al producto y código una sola vez. */
function m4_normal(): void {
	$w    = m4_world();
	$plan = $w->ask->plan( 1234 );
	m4_same( $plan['status'], 'scheduled', 'Una entrega confirmada agenda la solicitud' );
	m4_same( $plan['product_id'], 11, 'Ligada a la primera referencia vigente' );
	m4_same( $plan['due_at'], $w->ts( '+3 days' ), 'Para tres días después de la confirmación' );
	m4_same( $w->plans[1234]['product_id'], 11, 'El plan guarda el producto' );
	m4_same( $w->ask->plan( 1234 )['status'], 'exists', 'Agendar otra vez no crea otro plan' );
	m4_same( $w->plan_writes, 1, 'Una sola escritura del plan' );
	m4_same( $w->states(), array(), 'Agendar no marca la solicitud ni escribe a la clienta' );
	$w->at( '+2 days' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'not_due', 'Antes de tiempo no sale' );
	m4_same( $w->states(), array(), 'Y no escribe nada' );
	$w->at( '+3 days +1 hour' );
	$ask = $w->ask->before_send( 1234 );
	m4_same( $ask['status'], 'send', 'Pasado el plazo sale (' . ( $ask['reason'] ?? '' ) . ')' );
	m4_same( $ask['product_id'], 11, 'La solicitud trae el producto' );
	m4_check( str_contains( $ask['text'], 'Sérum de niacinamida' ) && str_contains( $ask['text'], '#1234' ), 'El texto nombra el producto y el pedido' );
	m4_check( ! str_contains( $ask['text'], 'Crema hidratante' ), 'Solo el producto ligado' );
	m4_same( m4_links( $ask['text'] ), 0, 'Pedir la reseña no lleva enlace todavía' );
	m4_same( array_column( $ask['message']->replies, 'title' ), array( 'Dejar reseña', 'Opinar en privado', 'No, gracias' ), 'Las tres opciones de POS03' );
	m4_check( str_contains( $ask['text'], 'voluntario' ) && ! str_contains( $ask['text'], 'código' ), 'Voluntaria y sin código en la solicitud' );
	m4_same( $w->states(), array( 'review' => 'reserved' ), 'Reservada antes de entregar' );
	m4_same( $w->ask->finished( $ask, 'sent' ), 'sent', 'Cierra enviada' );
	m4_same( $w->states(), array( 'review' => 'asked' ), 'Pedida una vez' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'already_asked', 'Un contacto por pedido' );
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'already_asked', 'Y no se vuelve a agendar' );
	$reply = $w->review->reply( 1234, $ask['message']->wire_id( 'public' ), M4_THREAD );
	m4_check( str_contains( $reply['text'], '/producto/11/resena?pedido=1234' ), 'El enlace es el de evaluación del producto ligado' );
	m4_same( m4_links( $reply['text'] ), 1, 'Un solo acceso' );
	$foreign = array( 'step' => 'guide' ) + $reply;
	m4_same( $w->referral->attach( 1234, $foreign ), $foreign, 'Una respuesta que no es de la reseña no lleva código' );
	$full = $w->referral->attach( 1234, $reply );
	m4_check( str_contains( $full['text'], M4_CODE ) && str_contains( $full['text'], M4_BENEFIT ), 'La respuesta lleva el código y la frase aprobada' );
	m4_same( substr_count( $full['text'], M4_CODE ), 1, 'El código sale una vez' );
	m4_check( str_starts_with( $full['text'], $reply['text'] ), 'La respuesta de POS03 queda intacta' );
	m4_same( m4_links( $full['text'] ), 1, 'El código no añade enlaces' );
	m4_same(
		$w->states(),
		array(
			'referral' => 'reserved',
			'review'   => 'linked',
		),
		'Código reservado y enlace dado'
	);
	m4_same( $w->referral->attach( 1234, $reply ), $reply, 'Reservado: nadie más lo añade' );
	m4_same( $w->review->finished( $full, 'sent' ), 'sent', 'Reseña entregada' );
	m4_same( $w->referral->finished( $full, 'sent' ), 'sent', 'Código entregado' );
	m4_same(
		$w->states(),
		array(
			'referral' => 'sent',
			'review'   => 'linked',
		),
		'Ambos consumidos'
	);
	m4_same( $w->referral->finished( $full, 'sent' ), 'not_held', 'Cerrar dos veces no hace nada' );
	m4_stop( $w->review->reply( 1234, $ask['message']->wire_id( 'public' ), M4_THREAD ), 'skip', 'not_asked', 'Pulsar otra vez no da otro enlace ni otro código' );
	m4_same( $w->referral->attach( 1234, $reply ), $reply, 'Ni un código nuevo' );
	m4_same( $w->plans[1234]['product_id'], 11, 'La reseña sigue ligada al producto' );
}

/** Opinión privada: el código sale al agradecer, no mientras se pide el texto, y no depende de lo escrito. */
function m4_private(): void {
	$w     = m4_world();
	$ask   = m4_ask_sent( $w );
	$first = $w->review->reply( 1234, $ask['message']->wire_id( 'private' ), M4_THREAD );
	m4_same( $w->referral->attach( 1234, $first ), $first, 'Mientras escribe su opinión no se ofrece el código' );
	m4_same( $w->review->finished( $first, 'sent' ), 'sent', 'Entregado' );
	$thanks = $w->review->private_text( 1234, 'No me gustó, el envase llegó roto.', M4_THREAD );
	m4_same( $thanks['status'], 'send', 'Agradece la opinión' );
	$full = $w->referral->attach( 1234, $thanks );
	m4_check( str_contains( $full['text'], M4_CODE ), 'Se ofrece igual con una opinión negativa' );
	m4_same( $w->referral->finished( $full, 'sent' ), 'sent', 'Entregado' );
	m4_same(
		$w->states(),
		array(
			'referral' => 'sent',
			'review'   => 'done',
		),
		'Estados finales'
	);
	m4_same( count( $w->kept ), 1, 'La opinión se guardó una vez' );
	// Otro mundo con una opinión elogiosa: la misma oferta.
	$v    = m4_world();
	$ask2 = m4_ask_sent( $v );
	$v->review->reply( 1234, $ask2['message']->wire_id( 'private' ), M4_THREAD );
	$praise = $v->referral->attach( 1234, $v->review->private_text( 1234, 'Me encantó, lo repito.', M4_THREAD ) );
	m4_same( substr( $praise['text'], (int) strpos( $praise['text'], "\n\n" ) ), substr( $full['text'], (int) strpos( $full['text'], "\n\n" ) ), 'La oferta es idéntica sea cual sea la opinión' );
}

/** Con reclamo, devolución, baja o incidencia no se agenda; con un reclamo posterior no sale. */
function m4_claims(): void {
	$both = array(
		'guide'  => 'cancelled',
		'review' => 'cancelled',
	);
	$w    = m4_world();
	$w->ledger->order['case_open'] = true;
	m4_stop( $w->ask->plan( 1234 ), 'cancel', 'case_open', 'Con reclamo abierto no se agenda' );
	m4_same( $w->plans, array(), 'Y no queda plan' );
	m4_same( $w->plan_writes, 0, 'Ni escritura del plan' );
	m4_same( $w->states(), $both, 'Se cancela el seguimiento del pedido' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'not_planned', 'Sin plan no sale' );

	$w = m4_world();
	$w->facts->answer['issue_open'] = true;
	m4_stop( $w->ask->plan( 1234 ), 'cancel', 'case_open', 'Con incidencia abierta en la evidencia no se agenda' );
	m4_same( $w->plans, array(), 'Sin plan' );

	$w = m4_world();
	$w->lines[0]['returned'] = true;
	m4_stop( $w->ask->plan( 1234 ), 'cancel', 'returned', 'Con una devolución no se agenda' );
	m4_same( $w->plans, array(), 'Sin plan por devolución' );

	$w = m4_world();
	$w->facts->answer['withdrawn'] = true;
	m4_stop( $w->ask->plan( 1234 ), 'cancel', 'withdrawn', 'Con baja no se agenda' );

	$w = m4_world();
	$w->facts->answer['authorized'] = false;
	m4_stop( $w->ask->plan( 1234 ), 'blocked', 'no_authorization', 'Sin permiso no se agenda' );
	m4_same( $w->plans, array(), 'Sin plan sin permiso' );

	$w                    = m4_world();
	$w->ledger->confirmed = null;
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'unconfirmed', 'Sin entrega confirmada no se agenda' );
	$w                          = m4_world();
	$w->ledger->order['status'] = 'refunded';
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'inactive', 'Un pedido reembolsado no se agenda' );
	$w                        = m4_world();
	$w->ledger->order['kind'] = 'pickup';
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'excluded', 'Una recogida no se agenda' );

	// Agendada y luego llega un reclamo: no sale, el plan queda cancelado y no hay enlace ni código.
	$w = m4_world();
	m4_same( $w->ask->plan( 1234 )['status'], 'scheduled', 'Agendada' );
	$w->ledger->order['case_open'] = true;
	m4_stop( $w->ask->before_send( 1234 ), 'cancel', 'case_open', 'Un reclamo posterior frena el envío' );
	m4_same( $w->plans[1234]['state'], 'cancelled', 'El plan queda cancelado' );
	m4_same( $w->states(), $both, 'Y todo el seguimiento' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'plan_cancelled', 'No se reintenta' );
	m4_stop( $w->ask->plan( 1234 ), 'cancel', 'case_open', 'Ni se agenda de nuevo' );

	// Reclamo avisado por quien conecta el módulo.
	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->ask->withdraw( 1234, M4_THREAD, 'case_open' );
	m4_same( $w->plans[1234]['state'], 'cancelled', 'withdraw() cancela el plan' );
	m4_same( $w->states(), $both, 'Y el seguimiento' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'plan_cancelled', 'No sale' );

	// Un reclamo entre la respuesta y el código: la respuesta sale, el código no.
	$w                             = m4_world();
	$ask                           = m4_ask_sent( $w );
	$rep                           = $w->review->reply( 1234, $ask['message']->wire_id( 'public' ), M4_THREAD );
	$w->ledger->order['case_open'] = true;
	m4_same( $w->referral->attach( 1234, $rep ), $rep, 'Con un reclamo abierto no se ofrece el código' );
	m4_same( $w->states(), array( 'review' => 'linked' ), 'Y no queda reservado' );
	$w->ledger->order['case_open']  = false;
	$w->facts->answer['issue_open'] = true;
	m4_same( $w->referral->attach( 1234, $rep ), $rep, 'Ni con una incidencia' );
	$w->facts->answer['issue_open'] = false;
	$w->facts->down                 = true;
	m4_same( $w->referral->attach( 1234, $rep ), $rep, 'Ni con la evidencia caída' );
}

/** Agenda: datos que faltan o están mal. */
function m4_schedule(): void {
	$w = m4_world();
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'not_planned', 'Sin plan no sale' );
	foreach ( array(
		'sin días'  => null,
		'cero'      => 0,
		'más de 60' => 61,
		'negativo'  => -3,
	) as $what => $days ) {
		$w       = m4_world();
		$w->days = $days;
		m4_stop( $w->ask->plan( 1234 ), 'skip', 'no_schedule', 'Días inválidos: ' . $what );
		m4_same( $w->plans, array(), 'Sin plan: ' . $what );
	}
	$w          = m4_world();
	$w->enabled = false;
	m4_same( $w->ask->plan( 1234 )['status'], 'off', 'Apagado no agenda' );
	$w          = m4_world();
	$w->link_ok = false;
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'no_link', 'Sin enlace de evaluación no se promete la reseña' );
	m4_same( $w->plans, array(), 'Sin plan sin enlace' );
	$w        = m4_world();
	$w->lines = array(
		array(
			'product_id' => 11,
			'name'       => '',
			'returned'   => false,
		),
	);
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'no_product', 'Sin producto identificable no se agenda' );
	$w = m4_world();
	$w->at( '+95 days' );
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'expired', 'Demasiado tarde no se agenda' );
	// Un plan guardado y un pedido cuya primera línea ya no es la ligada.
	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->lines = array(
		array(
			'product_id' => 12,
			'name'       => 'Crema hidratante',
			'returned'   => false,
		),
	);
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'product_changed', 'Si el producto ligado ya no es el de la primera línea no sale con otro' );
	m4_same( $w->states(), array(), 'Y la reserva se libera' );
	// El enlace deja de existir tras agendar.
	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->link_ok = false;
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'no_link', 'Sin enlace al enviar tampoco sale' );
	m4_same( $w->states(), array(), 'Sin reserva' );
}

/** Árbitro de MKT10: silencio, tope semanal, rival y evidencia de contacto caída. */
function m4_arbiter(): void {
	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->at( '+4 days -6 hours' );
	$r = $w->ask->before_send( 1234 );
	m4_stop( $r, 'skip', 'deferred', 'De madrugada espera' );
	m4_same( $r['retry_at'] ?? null, $w->ts( '+4 days' ), 'Reintenta cuando abre (09:00 de Bogotá)' );
	m4_same( $w->states(), array(), 'Esperar no marca nada' );
	$w->at( '+4 days' );
	m4_same( $w->ask->before_send( 1234 )['status'], 'send', 'Abierto sale' );

	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->history = array( $w->ts( '+1 day' ) );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'arbiter:weekly_limit', 'Con otra promoción esta semana espera' );
	m4_same( $w->states(), array(), 'Sin marcas' );
	$w->history = array( $w->ts( '+3 days +1 hour' ) - 8 * 86400 );
	m4_same( $w->ask->before_send( 1234 )['status'], 'send', 'Una promoción de hace ocho días ya no cuenta' );

	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->rivals = array(
		array(
			'ref'    => 'cart-77',
			'source' => 'cart',
			'class'  => 'marketing',
			'person' => hash( 'sha256', 'persona-55' ),
			'due_at' => $w->ts( '+3 days +1 hour' ),
		),
	);
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'arbiter:outranked', 'Un carrito el mismo día va primero' );
	m4_same( $w->states(), array(), 'Sin marcas por perder el turno' );

	$w = m4_world();
	$w->ask->plan( 1234 );
	$w->contact_ok = false;
	m4_stop( $w->ask->before_send( 1234 ), 'error', 'no_contact', 'Sin datos de contacto cierra' );
	m4_same( $w->states(), array(), 'Y no reserva' );
}

/** Rechazo, falta de programa, programa mal formado y árbitro en el código. */
function m4_referral_adverse(): void {
	$w   = m4_world();
	$ask = m4_ask_sent( $w );
	$no  = $w->review->reply( 1234, $ask['message']->wire_id( 'no' ), M4_THREAD );
	m4_same( $w->referral->attach( 1234, $no ), $no, 'Quien rechaza no recibe código' );
	m4_same(
		$w->states(),
		array(
			'guide'  => 'cancelled',
			'review' => 'declined',
		),
		'Rechazo registrado, sin código reservado'
	);
	m4_stop( $w->ask->plan( 1234 ), 'skip', 'already_asked', 'Y no se agenda otra' );

	$w          = m4_world();
	$ask        = m4_ask_sent( $w );
	$w->program = null;
	$reply      = m4_choose( $w, $ask, 'public' );
	m4_check( ! str_contains( $reply['text'], 'código' ) && ! isset( $reply['referral'] ), 'Sin programa vigente se oculta el incentivo' );
	m4_check( str_contains( $reply['text'], '/producto/11/' ), 'La reseña igual sale' );
	m4_same( $w->states(), array( 'review' => 'linked' ), 'Sin estado de referida' );

	foreach ( array( 'Si dejas una reseña recibes un premio.', 'Gana puntos con tu opinión.', 'Participas en un sorteo.', 'Solo con cinco estrellas.' ) as $benefit ) {
		$w          = m4_world();
		$ask        = m4_ask_sent( $w );
		$w->program = array(
			'code'    => M4_CODE,
			'benefit' => $benefit,
		);
		$reply      = m4_choose( $w, $ask, 'public' );
		m4_check( ! isset( $reply['referral'] ) && ! str_contains( $reply['text'], M4_CODE ), 'Un beneficio condicionado no se ofrece: ' . $benefit );
		m4_same( $w->states(), array( 'review' => 'linked' ), 'Sin estado de referida: ' . $benefit );
	}
	$w          = m4_world();
	$ask        = m4_ask_sent( $w );
	$w->program = array(
		'code'    => 'mal código',
		'benefit' => '',
	);
	m4_check( ! isset( m4_choose( $w, $ask, 'public' )['referral'] ), 'Un código mal formado no se ofrece' );

	// Tope semanal: la reseña sale, el código no.
	$w          = m4_world();
	$ask        = m4_ask_sent( $w );
	$w->history = array( $w->ts( '+2 days' ) );
	$reply      = m4_choose( $w, $ask, 'public' );
	m4_check( ! isset( $reply['referral'] ) && str_contains( $reply['text'], '/producto/11/' ), 'Con el tope semanal agotado sale la reseña sin código' );
	m4_same( $w->states(), array( 'review' => 'linked' ), 'Sin código reservado' );
	// Contacto caído.
	$w             = m4_world();
	$ask           = m4_ask_sent( $w );
	$w->contact_ok = false;
	m4_check( ! isset( m4_choose( $w, $ask, 'public' )['referral'] ), 'Sin datos de contacto no se ofrece' );
	// Respuestas ajenas.
	$w     = m4_world();
	$ask   = m4_ask_sent( $w );
	$rep   = $w->review->reply( 1234, $ask['message']->wire_id( 'public' ), M4_THREAD );
	$other = array( 'order_id' => 99 ) + $rep;
	m4_same( $w->referral->attach( 1234, $other ), $other, 'Una respuesta de otro pedido no se toca' );
	$other = array( 'thread_id' => 'otro' ) + $rep;
	m4_same( $w->referral->attach( 1234, $other ), $other, 'Ni la de otro hilo' );
	m4_same( $w->states(), array( 'review' => 'linked' ), 'Sin escrituras' );
	// Antes de que la clienta elija no hay código.
	$w   = m4_world();
	$ask = m4_ask_sent( $w );
	m4_same( $w->referral->attach( 1234, $ask ), $ask, 'La solicitud no lleva código' );
	m4_same( $w->states(), array( 'review' => 'asked' ), 'Solo la solicitud' );
}

/** Conciliación: fallo, aborto, ambiguo y token ajeno. */
function m4_race(): void {
	$w     = m4_world();
	$ask   = m4_ask_sent( $w );
	$reply = m4_choose( $w, $ask, 'public' );
	m4_same( $w->referral->finished( $reply, 'failed' ), 'released', 'Un fallo libera el código' );
	m4_same( $w->states(), array( 'review' => 'linked' ), 'Sin reserva' );
	m4_same( $w->referral->finished( $reply, 'failed' ), 'not_held', 'Y no se libera dos veces' );

	$w     = m4_world();
	$ask   = m4_ask_sent( $w );
	$reply = m4_choose( $w, $ask, 'public' );
	m4_same( $w->referral->finished( $reply, 'ambiguous' ), 'reconcile', 'Ambiguo concilia' );
	m4_same(
		$w->states(),
		array(
			'referral' => 'reserved',
			'review'   => 'linked',
		),
		'Y nadie reenvía'
	);
	m4_same( $w->referral->finished( $reply, 'sent' ), 'not_held', 'Una persona lo cierra, no el proceso' );

	$w                        = m4_world();
	$ask                      = m4_ask_sent( $w );
	$reply                    = m4_choose( $w, $ask, 'public' );
	$forged                   = $reply;
	$forged['referral_token'] = 'ajeno';
	m4_same( $w->referral->finished( $forged, 'sent' ), 'not_held', 'Un token forjado no cierra nada' );
	m4_same(
		$w->states(),
		array(
			'referral' => 'reserved',
			'review'   => 'linked',
		),
		'La reserva sigue'
	);
	m4_same( $w->referral->finished( array( 'order_id' => 1234 ), 'sent' ), 'none', 'Sin código no hay nada que cerrar' );

	// Otro proceso ya reservó el código: este no lo añade.
	$w                         = m4_world();
	$ask                       = m4_ask_sent( $w );
	$rep                       = $w->review->reply( 1234, $ask['message']->wire_id( 'public' ), M4_THREAD );
	$w->care[1234]['referral'] = array(
		'state'     => 'reserved',
		'thread_id' => M4_THREAD,
	);
	m4_same( $w->referral->attach( 1234, $rep ), $rep, 'Si otro proceso lo reservó, este no lo añade' );

	// La solicitud: un fallo libera y se puede reintentar; lo ambiguo bloquea.
	$w = m4_world();
	$w->ask->plan( 1234 );
	$r = $w->ask->before_send( 1234 );
	m4_same( $w->ask->finished( $r, 'failed' ), 'released', 'Fallo libera la solicitud' );
	m4_same( $w->states(), array(), 'Sin estado' );
	$r2 = $w->ask->before_send( 1234 );
	m4_same( $r2['status'], 'send', 'Se puede reintentar' );
	m4_same( $w->ask->finished( $r2, 'ambiguous' ), 'reconcile', 'Ambiguo concilia' );
	m4_stop( $w->ask->before_send( 1234 ), 'skip', 'in_progress', 'Y nadie reenvía' );
	m4_same( $w->ask->finished( $r, 'sent' ), 'not_held', 'Una reserva ya liberada no cierra' );
}

/**
 * La plantilla nueva.
 *
 * @param string $root Raíz del módulo.
 */
function m4_template( string $root ): void {
	$file = $root . '/messages/es_CO/review-ask.md';
	$text = (string) file_get_contents( $file );
	m4_check( '' !== $text && ! str_contains( $text, "\r" ) && str_ends_with( $text, "\n" ), 'LF y termina en salto de línea' );
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*$/m', $text, $names );
	m4_same( $names[1], array( 'ask', 'referral' ), 'Dos secciones' );
	preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $markers );
	m4_same( array_values( array_unique( $markers[1] ) ), array( 'order', 'product', 'code', 'benefit' ), 'Cuatro marcadores' );
	m4_same( M4Copy::MARKERS['review-ask'], array( 'order', 'product', 'code', 'benefit' ), 'Los de la réplica son los de la plantilla' );
	$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	$ask   = trim( (string) $parts[2] );
	$ref   = trim( (string) $parts[4] );
	m4_check( str_contains( $ask, '{{product}}' ) && str_contains( $ask, '{{order}}' ) && str_contains( $ask, 'voluntario' ), 'La solicitud nombra producto y pedido y es voluntaria' );
	m4_check( str_contains( $ref, '{{code}}' ) && str_contains( $ref, '{{benefit}}' ), 'La oferta trae código y beneficio' );
	$words = '/(cup[oó]n|descuento|puntos|regalo|sorteo|premio|gratis|gana|a cambio|urgente|[uú]ltima|ay[uú]danos|no te pierdas|solo hoy|obligatori|estrellas|positiv)/iu';
	foreach ( array(
		'ask'      => $ask,
		'referral' => $ref,
	) as $name => $body ) {
		m4_same( preg_match( $words, $body ), 0, 'Sin incentivo ni presión en ' . $name );
		m4_check( ! str_contains( $body, '?' ) && ! str_contains( $body, '¿' ), 'Sin preguntas en ' . $name );
		m4_same( m4_links( $body ), 0, 'Sin enlaces fijos en ' . $name );
		m4_check( 1 !== preg_match( '/\d/', $body ), 'Sin cifras en ' . $name );
	}
	m4_same( preg_match( '/(rese[ñn]a|opini[oó]n|calific)/iu', $ref ), 0, 'La oferta no menciona la reseña: no depende de ella' );
	m4_same( preg_match( '/(c[oó]digo|referid|compart)/iu', $ask ), 0, 'La solicitud no menciona el código' );
	m4_same( preg_match( '/(n[uú]mero|correo|tel[eé]fono|contacto|amig|nombre de)/iu', $ref ), 0, 'No se piden datos de terceros' );
	$copy = new M4Copy( $root );
	$out  = $copy->render(
		'review-ask',
		array(
			'order'   => '#1234',
			'product' => 'Crema',
			'code'    => M4_CODE,
			'benefit' => '',
		)
	);
	m4_check( str_contains( $out, M4_CODE ) && str_contains( $out, '#1234' ) && str_contains( $out, 'Crema' ), 'Cada marcador llega' );
	foreach ( array(
		'faltante' => array( 'order' => '#1' ),
		'ajeno'    => array(
			'order'   => '#1',
			'product' => 'a',
			'code'    => 'b',
			'benefit' => '',
			'extra'   => 'x',
		),
	) as $what => $vars ) {
		$threw = false;
		try {
			$copy->render( 'review-ask', $vars );
		} catch ( InvalidArgumentException ) {
			$threw = true;
		}
		m4_check( $threw, 'Un marcador ' . $what . ' no compone' );
	}
	// Sin plantilla registrada no sale nada ni queda una reserva.
	$w    = m4_world();
	$bare = new class() implements ReplyComposer {
		/**
		 * @param string                $template Plantilla.
		 * @param array<string, string> $variables Valores.
		 * @throws InvalidArgumentException Siempre.
		 */
		public function render( string $template, array $variables = array() ): string {
			throw new InvalidArgumentException( 'unknown_template' );
		}
	};
	$w->ask_copy = $bare;
	$w->build();
	$w->ask->plan( 1234 );
	m4_stop( $w->ask->before_send( 1234 ), 'error', 'copy_failed', 'Sin texto no sale' );
	m4_same( $w->states(), array(), 'Y no queda reserva' );
}

/**
 * Lo que las clases no hacen.
 *
 * @param string $root Raíz del módulo.
 */
function m4_contract( string $root ): void {
	$ask = (string) file_get_contents( $root . '/src/Application/Outreach/AskReview.php' );
	$ref = (string) file_get_contents( $root . '/src/Application/Outreach/OfferReferral.php' );
	foreach ( array(
		'AskReview'     => $ask,
		'OfferReferral' => $ref,
	) as $name => $source ) {
		foreach ( array( '$wpdb', 'wc_get_', 'WC_', 'wp_insert_comment', 'wp_mail', 'file_put_contents', 'fopen(', 'curl_', 'wp_remote_', 'update_option', 'update_post_meta', 'use BSC\\Chat\\Infrastructure' ) as $needle ) {
			m4_check( ! str_contains( $source, $needle ), $name . ' no usa ' . $needle );
		}
		m4_check( str_contains( $source, 'declare(strict_types=1);' ), $name . ' es estricta' );
	}
	$params = array_map( static fn( ReflectionParameter $p ): string => $p->getName(), ( new ReflectionMethod( OfferReferral::class, 'attach' ) )->getParameters() );
	m4_same( $params, array( 'order_id', 'reply' ), 'El código no recibe texto, puntaje ni contenido de la reseña' );
	foreach ( array( 'rating', 'score', 'stars', 'sentiment' ) as $needle ) {
		m4_check( ! str_contains( strtolower( $ref ), $needle ), 'OfferReferral no lee ' . $needle );
	}
	m4_check( ! str_contains( $ref, 'mark_case' ) && ! str_contains( $ask, 'mark_case' ), 'No abre casos ni toca el pedido' );
	m4_check( ! str_contains( $ref, '->private_text(' ) && ! str_contains( $ref, '->reply_text(' ) && ! str_contains( $ref, '->reply(' ), 'OfferReferral no lee lo que escribe la clienta' );
}

/** Sin residuos ni dependencia del orden: cada mundo nace vacío. */
function m4_residue(): void {
	$w = m4_world();
	m4_ask_sent( $w );
	$w2 = m4_world();
	m4_same( $w2->care, array(), 'Cada mundo trae sus estados vacíos' );
	m4_same( $w2->plans, array(), 'Y sin plan' );
	m4_same( $w2->moves, array(), 'Ni escrituras previas' );
	m4_same( $w2->kept, array(), 'Ni notas' );
	m4_same( $w2->history, array(), 'Ni historia de promociones' );
	m4_same( $w2->facts->purposes, array(), 'Ni lecturas' );
}

// ------------------------------------------------------------------ ejecución

$scenarios = array(
	'domain'   => 'm4_domain',
	'normal'   => 'm4_normal',
	'private'  => 'm4_private',
	'claims'   => 'm4_claims',
	'schedule' => 'm4_schedule',
	'arbiter'  => 'm4_arbiter',
	'referral' => 'm4_referral_adverse',
	'race'     => 'm4_race',
	'template' => static fn() => m4_template( $GLOBALS['root'] ),
	'contract' => static fn() => m4_contract( $GLOBALS['root'] ),
	'residue'  => 'm4_residue',
);

$failed = array();
foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $pass => $list ) {
	foreach ( $list as $name => $run ) {
		try {
			$run();
		} catch ( Throwable $error ) {
			$failed[] = ( 0 === $pass ? 'directa' : 'invertida' ) . ' ' . $name . ': ' . $error->getMessage();
		}
	}
	echo 'MKT04 lista ' . ( 0 === $pass ? 'directa' : 'invertida' ) . " terminada.\n";
}
echo "MKT04: la plantilla usa la réplica M4Copy hasta que se registre 'review-ask' en MarkdownReplies::MARKERS.\n";
if ( array() !== $failed ) {
	fwrite( STDERR, implode( "\n", $failed ) . "\n" );
	exit( 1 );
}
echo "MKT04 ok\n";

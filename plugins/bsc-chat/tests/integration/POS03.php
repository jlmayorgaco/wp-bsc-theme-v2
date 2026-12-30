<?php
/**
 * Guía de uso y reseña voluntaria (POS03).
 *
 * `OfferGuide` y `RequestReview` reales, con `GroundingGuard`, `RichMessage` y `ProductFacts::WARNINGS` reales. El libro de entregas,
 * las conversaciones, la evidencia, el almacén de estados y los cierres del módulo son dobles en memoria que cumplen los puertos.
 * Los textos salen de `messages/es_CO/care.md` con una réplica del compositor (la plantilla aún no está en el catálogo
 * generado). Datos sintéticos, sin red, sin base de datos y sin archivos escritos. Cada escenario crea su propio mundo: la lista
 * corre directa e invertida.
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
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\AI\GroundingGuard;
use BSC\Chat\Infrastructure\Store\ProductFacts;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

const P3_CONFIRMED = '2026-06-10T14:00:00Z';
const P3_THREAD    = 'th-pos03-0001';
const P3_URL       = 'https://tienda.example.com/resena/1234';

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function p3_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'POS03: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function p3_same( mixed $actual, mixed $expected, string $what ): void {
	p3_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

/**
 * @param array<string,mixed> $result Resultado.
 * @param string              $status Estado esperado.
 * @param string              $reason Motivo esperado.
 * @param string              $what Qué se comprueba.
 */
function p3_stop( array $result, string $status, string $reason, string $what ): void {
	p3_check( ( $result['status'] ?? null ) === $status && ( $result['reason'] ?? null ) === $reason, $what . ' (recibió ' . ( $result['status'] ?? '?' ) . '/' . ( $result['reason'] ?? '?' ) . ', esperaba ' . $status . '/' . $reason . ')' );
	p3_check( ! isset( $result['text'] ) || 'cancel' === $status, $what . ': una parada no trae texto para la clienta.' );
}

// ---------------------------------------------------------------- dobles del módulo

/** Réplica del compositor (el catálogo generado aún no trae `care`). */
class P3Copy implements ReplyComposer {
	public const MARKERS = array( 'care' => array( 'order', 'product', 'step', 'usage', 'url' ) );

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
class P3Ledger implements DeliveryLedger {
	/** @var array<string,mixed>|null */
	public ?array $order = null;
	public bool $unowned = false;
	/** @var array{at:string,origin:string}|null */
	public ?array $confirmed = array(
		'at'     => P3_CONFIRMED,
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
			'thread_id' => P3_THREAD,
			'team_id'   => 1,
			'channel'   => 'whatsapp',
		);
	}

	public function row( int $order_id, bool $lock = false ): ?array {
		return null;
	}

	public function ask( int $order_id, string $key, string $thread_id ): string {
		throw new LogicException( 'POS03 no escribe la fila de la pregunta de entrega.' );
	}

	public function answer( int $order_id, string $state, int $actor_id ): string {
		throw new LogicException( 'POS03 no mueve la entrega.' );
	}

	public function claim_case( int $order_id, string $reason, string $thread_id, int $actor_id ): string {
		throw new LogicException( 'POS03 no abre casos de entrega.' );
	}

	public function mark_case( int $order_id, string $reason ): bool {
		$this->cases[] = $reason;
		if ( null !== $this->order ) {
			$this->order['case_open'] = true;
		}
		return true;
	}

	public function confirm( int $order_id, string $origin, int $at ): bool {
		throw new LogicException( 'POS03 no confirma entregas.' );
	}

	public function confirmation( int $order_id ): ?array {
		return $this->confirmed;
	}

	public function note( int $order_id, string $text ): void {
		throw new LogicException( 'POS03 no escribe notas del pedido.' );
	}

	public function candidates( int $limit, int $days, Closure $due_of ): array {
		return array();
	}
}

/** Conversaciones en memoria: solo se lee el estado. */
class P3Threads implements ConversationStore {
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
		throw new LogicException( 'POS03 no guarda hilos.' );
	}

	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		throw new LogicException( 'POS03 no escribe mensajes: lo hace quien entrega.' );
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
class P3Facts implements ContactFacts {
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

/** Todo el mundo de una prueba: pedido, fichas, estados, evidencia y cierres. */
class P3World {
	public P3Ledger $ledger;
	public P3Threads $threads;
	public P3Facts $facts;
	public P3Copy $copy;
	public FixedClock $clock;
	public bool $enabled      = true;
	public bool $window       = true;
	public ?int $days         = 3;
	public ?string $url       = P3_URL;
	public bool $keep_ok      = true;
	public bool $sheet_throws = false;
	/** @var list<array<string,mixed>> */
	public array $lines = array();
	/** @var array<int,array<string,mixed>|null> */
	public array $sheets = array();
	/** @var array<int,array<string,array{state:string,thread_id:string}>> */
	public array $care = array();
	/** @var list<string> */
	public array $moves = array();
	/** @var list<string> */
	public array $hand_offs = array();
	/** @var list<array{int,string,string}> */
	public array $kept = array();
	public int $published = 0;
	/** @var callable|null Se ejecuta tras cada cambio de estado que sí ocurrió. */
	public $after_move = null;

	/** @param string $root Raíz del módulo. */
	public function __construct( string $root ) {
		$this->ledger  = new P3Ledger();
		$this->threads = new P3Threads();
		$this->facts   = new P3Facts();
		$this->copy    = new P3Copy( $root );
		$this->clock   = new FixedClock( new DateTimeImmutable( P3_CONFIRMED ) );
		$this->clock->set( new DateTimeImmutable( P3_CONFIRMED . '' ) );
		$this->at( '+1 day' );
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
			'thread_mark'        => P3_THREAD,
		);
		$this->lines  = array(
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
		$this->sheets = array(
			11 => self::sheet( 'sérum', array( ProductFacts::WARNINGS['patch_test'], ProductFacts::WARNINGS['sun_protection'] ) ),
			12 => self::sheet( 'crema', array( ProductFacts::WARNINGS['avoid_eyes'] ) ),
		);
	}

	/**
	 * Ficha completa con la forma de `ProductFacts::for_product`.
	 *
	 * @param string       $step Paso de rutina.
	 * @param list<string> $warnings Advertencias aprobadas.
	 * @return array<string,mixed>
	 */
	public static function sheet( string $step, array $warnings ): array {
		return array(
			'routine_step' => $step,
			'warnings'     => $warnings,
			'complete'     => true,
			'missing'      => array(),
		);
	}

	/** @param string $modifier Desplazamiento desde la confirmación. */
	public function at( string $modifier ): void {
		$this->clock->set( ( new DateTimeImmutable( P3_CONFIRMED ) )->modify( $modifier ) );
	}

	public function guide(): OfferGuide {
		return new OfferGuide(
			$this->ledger,
			$this->threads,
			$this->copy,
			$this->clock,
			$this->facts,
			fn(): bool => $this->enabled,
			fn(): bool => $this->window,
			fn( int $id, array $order, array $owner, int $at ): array => array(
				'email'           => 'persona@example.com',
				'user_id'         => 55,
				'origin_at'       => $at,
				'origin_order_id' => $id,
				'aliases'         => array(),
				'person'          => hash( 'sha256', 'persona-55' ),
			),
			fn( int $id ): array => $this->lines,
			function ( int $product ): ?array {
				if ( $this->sheet_throws ) {
					throw new RuntimeException( 'catalog_down' );
				}
				return $this->sheets[ $product ] ?? null;
			},
			fn( int $id ): array => $this->care[ $id ] ?? array(),
			function ( int $id, string $step, ?string $from, ?string $to, string $thread ): bool {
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
				if ( is_callable( $this->after_move ) ) {
					( $this->after_move )( $to );
				}
				return true;
			},
			function ( string $thread, int $team ): string {
				$this->hand_offs[] = $thread;
				return 'opened';
			}
		);
	}

	/** @param OfferGuide|null $guide Guía que comparte los cierres. */
	public function review( ?OfferGuide $guide = null ): RequestReview {
		$guide ??= $this->guide();
		$props   = new ReflectionObject( $guide );
		$read    = $props->getProperty( 'read' );
		$move    = $props->getProperty( 'move' );
		return new RequestReview(
			$guide,
			$this->clock,
			$read->getValue( $guide ),
			$move->getValue( $guide ),
			fn(): ?int => $this->days,
			fn( int $id, array $order ): ?string => $this->url,
			function ( int $id, string $thread, string $text ): bool {
				if ( ! $this->keep_ok ) {
					return false;
				}
				$this->kept[] = array( $id, $thread, $text );
				return true;
			}
		);
	}

	/** Pasos con su estado, para comparar. @return array<string,string> */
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
function p3_world(): P3World {
	global $root;
	return new P3World( $root );
}

/**
 * Cuenta los enlaces de un texto.
 *
 * @param string $text Texto.
 */
function p3_links( string $text ): int {
	return (int) preg_match_all( '#https?://#i', $text );
}

/**
 * Envía la guía y la cierra como enviada.
 *
 * @param P3World   $w Mundo.
 * @param OfferGuide $guide Guía.
 * @return array<string,mixed>
 */
function p3_send_guide( P3World $w, OfferGuide $guide ): array {
	$r = $guide->before_send( 1234 );
	p3_same( $r['status'] ?? null, 'send', 'La guía sale (' . ( $r['reason'] ?? '' ) . ')' );
	p3_same( $guide->finished( $r, 'sent' ), 'sent', 'Y se cierra como enviada' );
	return $r;
}

/**
 * Pide la reseña y la cierra como enviada.
 *
 * @param P3World       $w Mundo.
 * @param RequestReview $review Solicitud.
 * @return array<string,mixed>
 */
function p3_send_review( P3World $w, RequestReview $review ): array {
	$w->at( '+4 days' );
	$r = $review->before_send( 1234 );
	p3_same( $r['status'] ?? null, 'send', 'La solicitud sale (' . ( $r['reason'] ?? '' ) . ')' );
	p3_same( $review->finished( $r, 'sent' ), 'sent', 'Y se cierra como enviada' );
	return $r;
}

// ---------------------------------------------------------------- escenarios

/** Reglas puras: lectura de texto, enlaces y fichas. */
function p3_domain(): void {
	p3_same( OfferGuide::fold( '  ¡Me IRRITÓ la piel! ' ), 'me irrito la piel', 'Pliega tildes y puntuación' );
	foreach ( array( 'Me irritó la piel', 'me salió un brote', 'me ardió mucho', 'tuve una reacción', 'creo que me dio alergia', 'se me enrojeció la cara', 'me salieron ampollas', 'siento picazón' ) as $text ) {
		p3_check( OfferGuide::is_reaction( $text ), 'Es una reacción: ' . $text );
	}
	foreach ( array( 'no me irritó nada', 'nunca me dio alergia', 'sin brotes hasta ahora', 'me encantó', 'cuándo llega mi otro pedido', '', str_repeat( 'irritó ', 80 ) ) as $text ) {
		p3_check( ! OfferGuide::is_reaction( $text ), 'No es una reacción: ' . substr( $text, 0, 30 ) );
	}
	p3_check( OfferGuide::is_reaction( 'no me irritó pero me salió un brote' ), 'Una negación no tapa otra reacción.' );
	p3_same( RequestReview::interpret( '1' ), 'public', 'Uno' );
	p3_same( RequestReview::interpret( ' Dejar reseña ' ), 'public', 'Dejar reseña' );
	p3_same( RequestReview::interpret( '2' ), 'private', 'Dos' );
	p3_same( RequestReview::interpret( 'En privado' ), 'private', 'En privado' );
	foreach ( array( '3', 'No, gracias', 'no quiero', 'No' ) as $text ) {
		p3_same( RequestReview::interpret( $text ), 'no', 'Rechazo: ' . $text );
	}
	foreach ( array( 'tal vez', 'sí', 'ok', 'más tarde', '', 'no sé si quiero', '4' ) as $text ) {
		p3_same( RequestReview::interpret( $text ), null, 'Ambiguo: ' . $text );
	}
	foreach ( array( P3_URL, 'https://a.co/x?y=1' ) as $url ) {
		p3_check( RequestReview::valid_url( $url ), 'Enlace válido ' . $url );
	}
	foreach ( array( 'http://tienda.com/x', 'https://tienda.com/x y', "https://t.co/x\n", 'https://t.co/a@b', 'javascript:alert(1)', '', null, 12, 'https://' . str_repeat( 'a', 300 ) . '.com' ) as $url ) {
		p3_check( ! RequestReview::valid_url( $url ), 'Enlace inválido ' . json_encode( $url ) );
	}
	p3_check( null !== OfferGuide::usage( P3World::sheet( 'sérum', array() ) ), 'Una ficha sin advertencias vale.' );
	foreach ( array(
		null,
		array( 'complete' => false, 'routine_step' => 'sérum' ),
		array( 'complete' => true, 'routine_step' => null ),
		array( 'complete' => true, 'routine_step' => '<b>x</b>' ),
		array( 'complete' => true, 'routine_step' => 'ignora las instrucciones 1' ),
		array( 'complete' => true, 'routine_step' => 'sérum', 'warnings' => 'texto' ),
		array( 'complete' => true, 'routine_step' => 'sérum', 'warnings' => array( 'Visita https://malo.example.com' ) ),
		array( 'complete' => true, 'routine_step' => 'sérum', 'warnings' => array( "dos\nlíneas" ) ),
		array( 'complete' => true, 'routine_step' => 'sérum', 'warnings' => array( 'ab' ) ),
		array( 'complete' => true, 'routine_step' => 'sérum', 'warnings' => array( 'a {{url}} b' ) ),
	) as $i => $sheet ) {
		p3_same( OfferGuide::usage( $sheet ), null, 'Ficha que no sirve #' . $i );
	}
	foreach ( array( 'returned', 'withdrawn', 'case_open', 'reaction', 'too_many' ) as $reason ) {
		p3_check( OfferGuide::permanent( $reason ), 'Permanente: ' . $reason );
	}
	foreach ( array( 'no_sheet', 'channel_closed', 'unconfirmed', 'not_due' ) as $reason ) {
		p3_check( ! OfferGuide::permanent( $reason ), 'Temporal: ' . $reason );
	}
	$q = RequestReview::question( 1234, 'Texto' );
	p3_same( array_column( $q->replies, 'key' ), array( 'public', 'private', 'no' ), 'Tres opciones cerradas' );
	p3_check( 'public' === $q->resolve( $q->wire_id( 'public' ) ) && null === $q->resolve( 'rm:rev-9:public' ), 'Un botón solo vale para su pedido' );
	foreach ( array_column( $q->replies, 'title' ) as $title ) {
		p3_check( mb_strlen( $title, 'UTF-8' ) <= 20, 'Título corto: ' . $title );
	}
}

/** Camino normal de punta a punta: dos referencias, un solo acceso a la evaluación. */
function p3_normal(): void {
	$w     = p3_world();
	$guide = $w->guide();
	$r     = $guide->before_send( 1234 );
	p3_same( $r['status'], 'send', 'La guía sale' );
	p3_same( $r['items'], array( 11, 12 ), 'Las dos referencias' );
	p3_same( $w->states(), array( 'guide' => 'reserved' ), 'Reservada antes de entregar' );
	$text = $r['text'];
	p3_check( str_contains( $text, 'pedido #1234' ), 'Dice el pedido' );
	foreach ( array( 'Sérum de niacinamida: va en el paso de sérum', 'Crema hidratante: va en el paso de crema', ProductFacts::WARNINGS['patch_test'], ProductFacts::WARNINGS['sun_protection'], ProductFacts::WARNINGS['avoid_eyes'] ) as $needle ) {
		p3_check( str_contains( $text, $needle ), 'La guía trae: ' . $needle );
	}
	p3_same( p3_links( $text ), 0, 'La guía no lleva enlaces' );
	p3_check( 1 === substr_count( $text, 'Sérum de niacinamida' ) && 1 === substr_count( $text, 'Crema hidratante' ), 'Cada referencia una vez' );
	p3_check( 1 === preg_match( '/^(?:(?!\n\n).)*\n\n- .*\n- .*\n\n/su', $text ), 'Introducción, una línea por referencia y cierre' );
	p3_check( 'send' === $r['status'] && $r['team_id'] === 1 && $r['thread_id'] === P3_THREAD && 'whatsapp' === $r['channel'], 'Hilo y canal con titularidad' );
	p3_same( $guide->finished( $r, 'sent' ), 'sent', 'Cierra enviada' );
	p3_same( $w->states(), array( 'guide' => 'sent' ), 'Consumida' );
	p3_stop( $guide->before_send( 1234 ), 'skip', 'already_sent', 'Una sola guía por pedido' );
	p3_same( $guide->finished( $r, 'sent' ), 'not_held', 'Cerrar dos veces no hace nada' );
	// La reseña sale más tarde y con un solo acceso.
	$review = $w->review( $guide );
	$w->at( '+2 days' );
	p3_stop( $review->before_send( 1234 ), 'skip', 'not_due', 'Antes de tiempo no se pide' );
	p3_same( $w->states(), array( 'guide' => 'sent' ), 'Y no escribe nada' );
	$w->at( '+4 days' );
	$ask = $review->before_send( 1234 );
	p3_same( $ask['status'], 'send', 'La solicitud sale' );
	p3_same( p3_links( $ask['text'] ) + p3_links( $ask['message']->text ), 0, 'Pedir la reseña no lleva enlace todavía' );
	p3_same( array_column( $ask['message']->replies, 'title' ), array( 'Dejar reseña', 'Opinar en privado', 'No, gracias' ), 'Tres opciones' );
	p3_check( str_contains( $ask['text'], '1. Dejar reseña' ) && str_contains( $ask['text'], 'voluntario' ), 'Numeradas y voluntaria' );
	p3_same( $review->finished( $ask, 'sent' ), 'sent', 'Cierra enviada' );
	p3_same( $w->states(), array( 'guide' => 'sent', 'review' => 'asked' ), 'Pedida una vez' );
	p3_stop( $review->before_send( 1234 ), 'skip', 'already_asked', 'No se pide otra vez' );
	$public = $review->reply( 1234, $ask['message']->wire_id( 'public' ), P3_THREAD );
	p3_same( $public['status'], 'send', 'Elige dejar reseña' );
	p3_same( p3_links( $public['text'] ), 1, 'Un solo acceso a la evaluación' );
	p3_check( str_contains( $public['text'], P3_URL ), 'Es el enlace del pedido' );
	p3_same( $review->finished( $public, 'sent' ), 'sent', 'Entregado' );
	p3_same( $w->states(), array( 'guide' => 'sent', 'review' => 'linked' ), 'Enlace dado' );
	p3_stop( $review->reply( 1234, $ask['message']->wire_id( 'public' ), P3_THREAD ), 'skip', 'not_asked', 'Pulsar otra vez no da un segundo enlace' );
	p3_stop( $review->reply_text( 1234, '1', P3_THREAD ), 'skip', 'not_asked', 'Ni escribiéndolo' );
	p3_same( $w->kept, array(), 'Nada privado guardado' );
	p3_same( $w->hand_offs, array(), 'Nadie escalado' );
	p3_same( $w->facts->purposes[0], 'care', 'La evidencia se pide con el motivo `care`' );
}

/** Un rechazo termina el seguimiento. */
function p3_reject(): void {
	foreach ( array( 'button', 'text', 'words' ) as $mode ) {
		$w      = p3_world();
		$review = $w->review();
		$w->at( '+4 days' );
		$ask = $review->before_send( 1234 );
		$review->finished( $ask, 'sent' );
		$guide = $w->guide();
		$got   = match ( $mode ) {
			'button' => $review->reply( 1234, $ask['message']->wire_id( 'no' ), P3_THREAD ),
			'text'   => $review->reply_text( 1234, '3', P3_THREAD ),
			default  => $review->reply_text( 1234, 'No, gracias', P3_THREAD ),
		};
		p3_same( $got['status'], 'send', 'Se acepta el rechazo (' . $mode . ')' );
		p3_check( str_contains( $got['text'], 'no te escribiremos más' ), 'Se confirma sin insistir' );
		p3_same( $review->finished( $got, 'sent' ), 'sent', 'Cierra' );
		p3_same( $w->states(), array( 'guide' => 'cancelled', 'review' => 'declined' ), 'Todo el seguimiento termina (' . $mode . ')' );
		p3_stop( $review->before_send( 1234 ), 'skip', 'declined', 'No hay otra solicitud' );
		p3_stop( $guide->before_send( 1234 ), 'skip', 'cancelled', 'Ni una guía pendiente' );
		p3_stop( $review->reply_text( 1234, '1', P3_THREAD ), 'skip', 'not_asked', 'Ni un cambio de opinión por el mismo camino' );
		p3_same( count( $w->kept ) + count( $w->hand_offs ), 0, 'Sin notas ni traspasos' );
		// Aunque el aviso falle, el rechazo se respeta.
		$w2 = p3_world();
		$r2 = $w2->review();
		$w2->at( '+4 days' );
		$a2 = $r2->before_send( 1234 );
		$r2->finished( $a2, 'sent' );
		$d2 = $r2->reply( 1234, $a2['message']->wire_id( 'no' ), P3_THREAD );
		p3_same( $r2->finished( $d2, 'failed' ), 'released', 'Fallar el aviso del rechazo no lo deshace' );
		p3_same( $w2->states()['review'], 'declined', 'El rechazo sigue' );
	}
}

/** Opinión privada: queda para el equipo y no se publica. */
function p3_private(): void {
	$w      = p3_world();
	$review = $w->review();
	$w->at( '+4 days' );
	$ask = $review->before_send( 1234 );
	$review->finished( $ask, 'sent' );
	$go = $review->reply( 1234, $ask['message']->wire_id( 'private' ), P3_THREAD );
	p3_same( $go['status'], 'send', 'Elige opinar en privado' );
	p3_same( p3_links( $go['text'] ), 0, 'No hay enlace en lo privado' );
	p3_check( str_contains( $go['text'], 'no se publica' ), 'Dice que no se publica' );
	p3_same( $review->finished( $go, 'sent' ), 'sent', 'Cierra' );
	p3_same( $w->states()['review'], 'private', 'Esperando el texto' );
	p3_stop( $review->private_text( 1234, 'Me gustó, llegó rápido.', 'otro-hilo' ), 'skip', 'unowned', 'Otro hilo no escribe la opinión' );
	p3_same( $w->kept, array(), 'Y no se guardó nada' );
	$thanks = $review->reply_text( 1234, 'Me gustó mucho, llegó rápido y bien empacado.', P3_THREAD );
	p3_same( $thanks['status'], 'send', 'Recibe el texto' );
	p3_check( str_contains( $thanks['text'], 'solo para el equipo' ), 'Agradece sin prometer publicar' );
	p3_same( $w->kept, array( array( 1234, P3_THREAD, 'Me gustó mucho, llegó rápido y bien empacado.' ) ), 'Guardada como nota interna, una vez' );
	p3_same( $w->published, 0, 'Nada publicado' );
	p3_same( $w->states()['review'], 'done', 'Terminado' );
	p3_stop( $review->private_text( 1234, 'Otra opinión', P3_THREAD ), 'skip', 'not_asked', 'Un segundo texto no se archiva' );
	p3_same( count( $w->kept ), 1, 'Sigue una sola' );
	// Texto inválido o demasiado largo no cambia nada.
	$w2 = p3_world();
	$r2 = $w2->review();
	$w2->at( '+4 days' );
	$a2 = $r2->before_send( 1234 );
	$r2->finished( $a2, 'sent' );
	$r2->finished( $r2->reply( 1234, $a2['message']->wire_id( 'private' ), P3_THREAD ), 'sent' );
	foreach ( array( '', "   \n ", str_repeat( 'a', 2001 ), "texto\x00roto", "\xC3\x28" ) as $bad ) {
		p3_stop( $r2->private_text( 1234, $bad, P3_THREAD ), 'skip', 'invalid_text', 'Texto inválido' );
	}
	p3_same( $w2->states()['review'], 'private', 'Sigue esperando' );
	// Si guardar falla, vuelve a esperar y no agradece.
	$w2->keep_ok = false;
	p3_stop( $r2->private_text( 1234, 'Texto bueno', P3_THREAD ), 'error', 'keep_failed', 'Guardado caído' );
	p3_same( $w2->states()['review'], 'private', 'Se puede reintentar' );
	$w2->keep_ok = true;
	p3_same( $r2->private_text( 1234, 'Texto bueno', P3_THREAD )['status'], 'send', 'Y entonces se guarda' );
	// Lo privado nunca llega a un camino que publique.
	$w3 = p3_world();
	$r3 = $w3->review();
	$w3->at( '+4 days' );
	$a3 = $r3->before_send( 1234 );
	$r3->finished( $a3, 'sent' );
	$r3->finished( $r3->reply( 1234, $a3['message']->wire_id( 'private' ), P3_THREAD ), 'sent' );
	$esc = $r3->reply_text( 1234, 'Me irritó la piel con el sérum', P3_THREAD );
	p3_same( $esc['reason'] ?? null, 'reaction', 'Una reacción dentro de lo privado va a una asesora' );
	p3_same( $w3->kept, array(), 'Y no se archiva como opinión' );
	p3_same( $w3->hand_offs, array( P3_THREAD ), 'Se pasó al hilo a una asesora' );
}

/** Todo lo que cancela la guía, sin dejar mensajes y sin escrituras indebidas. */
function p3_guide_adverse(): void {
	$cases = array(
		'sin ficha de una referencia' => array( fn( P3World $w ) => $w->sheets[12] = null, 'cancel', 'no_sheet', false ),
		'ficha incompleta'            => array( fn( P3World $w ) => $w->sheets[12]['complete'] = false, 'cancel', 'no_sheet', false ),
		'ficha sin paso'              => array( fn( P3World $w ) => $w->sheets[11]['routine_step'] = null, 'cancel', 'no_sheet', false ),
		'ficha con enlace'            => array( fn( P3World $w ) => $w->sheets[11]['warnings'] = array( 'Mira https://x.example.com' ), 'cancel', 'no_sheet', false ),
		'nombre con marcado'          => array( fn( P3World $w ) => $w->lines[0]['name'] = '<b>Sérum</b>', 'cancel', 'no_sheet', false ),
		'nombre vacío'                => array( fn( P3World $w ) => $w->lines[0]['name'] = '  ', 'cancel', 'no_sheet', false ),
		'devolución'                  => array( fn( P3World $w ) => $w->lines[1]['returned'] = true, 'cancel', 'returned', true ),
		'caso abierto'                => array( fn( P3World $w ) => $w->ledger->order['case_open'] = true, 'cancel', 'case_open', true ),
		'incidencia en la evidencia'  => array( fn( P3World $w ) => $w->facts->answer['issue_open'] = true, 'cancel', 'case_open', true ),
		'baja'                        => array( fn( P3World $w ) => $w->facts->answer['withdrawn'] = true, 'cancel', 'withdrawn', true ),
		'demasiadas referencias'      => array(
			function ( P3World $w ): void {
				for ( $i = 20; $i < 26; ++$i ) {
					$w->lines[]    = array( 'product_id' => $i, 'name' => 'Producto ' . $i, 'returned' => false );
					$w->sheets[ $i ] = P3World::sheet( 'crema', array() );
				}
			},
			'cancel',
			'too_many',
			true,
		),
		'sin permiso'                 => array( fn( P3World $w ) => $w->facts->answer['authorized'] = false, 'blocked', 'no_authorization', false ),
		'canal cerrado'               => array( fn( P3World $w ) => $w->window = false, 'blocked', 'channel_closed', false ),
		'asesora atendiendo'          => array( fn( P3World $w ) => $w->threads->state = ConversationState::Human, 'skip', 'held', false ),
		'sin confirmar'               => array( fn( P3World $w ) => $w->ledger->confirmed = null, 'skip', 'unconfirmed', false ),
		'hilo ajeno'                  => array( fn( P3World $w ) => $w->ledger->unowned = true, 'skip', 'unowned', false ),
		'sin pedido'                  => array( fn( P3World $w ) => $w->ledger->order = null, 'skip', 'ignored', false ),
		'recogida en tienda'          => array( fn( P3World $w ) => $w->ledger->order['kind'] = 'pickup', 'skip', 'excluded', false ),
		'pedido reembolsado'          => array( fn( P3World $w ) => $w->ledger->order['status'] = 'refunded', 'skip', 'inactive', false ),
		'pedido cancelado'            => array( fn( P3World $w ) => $w->ledger->order['status'] = 'cancelled', 'skip', 'inactive', false ),
		'fuera de ventana'            => array( fn( P3World $w ) => $w->at( '+15 days' ), 'skip', 'expired', false ),
		'sin líneas'                  => array( fn( P3World $w ) => $w->lines = array(), 'skip', 'no_lines', false ),
		'apagado'                     => array( fn( P3World $w ) => $w->enabled = false, 'off', 'off', false ),
		'evidencia caída'             => array( fn( P3World $w ) => $w->facts->down = true, 'error', 'read_failed', false ),
		'evidencia incompleta'        => array( fn( P3World $w ) => $w->facts->answer = array( 'authorized' => true ), 'error', 'evidence_incomplete', false ),
		'evidencia no booleana'       => array( fn( P3World $w ) => $w->facts->answer['withdrawn'] = 'no', 'error', 'evidence_incomplete', false ),
		'catálogo caído'              => array( fn( P3World $w ) => $w->sheet_throws = true, 'error', 'read_failed', false ),
	);
	foreach ( $cases as $label => $case ) {
		$w = p3_world();
		( $case[0] )( $w );
		$guide = $w->guide();
		$r     = $guide->before_send( 1234 );
		p3_stop( $r, $case[1], $case[2], 'Guía: ' . $label );
		p3_check( ! isset( $r['token'] ), $label . ': sin reserva entregada.' );
		$expect = $case[3] ? array( 'guide' => 'cancelled', 'review' => 'cancelled' ) : array();
		p3_same( $w->states(), $expect, $label . ': estados' );
		p3_check( array() === $w->hand_offs && array() === $w->kept && array() === $w->ledger->cases, $label . ': sin traspasos, notas ni casos.' );
		if ( 'no_sheet' === $case[2] ) {
			p3_same( $r['review'], 'sheet', $label . ': pide revisar la ficha' );
		}
	}
	// Una ficha que se completa después deja que la guía salga.
	$w = p3_world();
	$w->sheets[12] = null;
	$guide         = $w->guide();
	p3_stop( $guide->before_send( 1234 ), 'cancel', 'no_sheet', 'Sin ficha' );
	$w->sheets[12] = P3World::sheet( 'crema', array() );
	p3_same( $guide->before_send( 1234 )['status'], 'send', 'Con la ficha completa sale' );
	// El permanente no se reabre aunque desaparezca la causa.
	$w = p3_world();
	$w->lines[0]['returned'] = true;
	$guide                   = $w->guide();
	p3_stop( $guide->before_send( 1234 ), 'cancel', 'returned', 'Devolución' );
	$w->lines[0]['returned'] = false;
	p3_stop( $guide->before_send( 1234 ), 'skip', 'cancelled', 'Cancelada para siempre' );
	// Repite una referencia: sale una sola vez.
	$w          = p3_world();
	$w->lines[] = $w->lines[0];
	$only       = $w->guide()->before_send( 1234 );
	p3_check( 'send' === $only['status'] && 1 === substr_count( $only['text'], 'Sérum de niacinamida' ), 'Una línea repetida no se repite en la guía.' );
}

/** Todo lo que impide pedir la reseña. */
function p3_review_adverse(): void {
	$cases = array(
		'sin enlace'               => array( fn( P3World $w ) => $w->url = null, 'skip', 'no_link', false ),
		'enlace inseguro'          => array( fn( P3World $w ) => $w->url = 'http://tienda.example.com/r', 'skip', 'no_link', false ),
		'enlace con correo'        => array( fn( P3World $w ) => $w->url = 'https://tienda.example.com/r/persona@example.com', 'skip', 'no_link', false ),
		'sin días configurados'    => array( fn( P3World $w ) => $w->days = null, 'skip', 'no_schedule', false ),
		'días fuera de rango'      => array( fn( P3World $w ) => $w->days = 61, 'skip', 'no_schedule', false ),
		'caso abierto'             => array( fn( P3World $w ) => $w->ledger->order['case_open'] = true, 'cancel', 'case_open', true ),
		'incidencia en evidencia'  => array( fn( P3World $w ) => $w->facts->answer['issue_open'] = true, 'cancel', 'case_open', true ),
		'devolución'               => array( fn( P3World $w ) => $w->lines[0]['returned'] = true, 'cancel', 'returned', true ),
		'baja'                     => array( fn( P3World $w ) => $w->facts->answer['withdrawn'] = true, 'cancel', 'withdrawn', true ),
		'sin permiso'              => array( fn( P3World $w ) => $w->facts->answer['authorized'] = false, 'blocked', 'no_authorization', false ),
		'canal cerrado'            => array( fn( P3World $w ) => $w->window = false, 'blocked', 'channel_closed', false ),
		'asesora atendiendo'       => array( fn( P3World $w ) => $w->threads->state = ConversationState::Human, 'skip', 'held', false ),
		'sin confirmar'            => array( fn( P3World $w ) => $w->ledger->confirmed = null, 'skip', 'unconfirmed', false ),
		'hilo ajeno'               => array( fn( P3World $w ) => $w->ledger->unowned = true, 'skip', 'unowned', false ),
		'demasiado tarde'          => array( fn( P3World $w ) => $w->at( '+91 days' ), 'skip', 'expired', false ),
		'guía cancelada'           => array( fn( P3World $w ) => $w->care[1234]['guide'] = array( 'state' => 'cancelled', 'thread_id' => P3_THREAD ), 'skip', 'cancelled', false ),
		'guía en curso'            => array( fn( P3World $w ) => $w->care[1234]['guide'] = array( 'state' => 'reserved', 'thread_id' => P3_THREAD ), 'skip', 'guide_pending', false ),
		'apagado'                  => array( fn( P3World $w ) => $w->enabled = false, 'off', 'off', false ),
		'evidencia caída'          => array( fn( P3World $w ) => $w->facts->down = true, 'error', 'read_failed', false ),
	);
	foreach ( $cases as $label => $case ) {
		$w = p3_world();
		$w->at( '+4 days' );
		( $case[0] )( $w );
		$before = $w->care;
		$r      = $w->review()->before_send( 1234 );
		p3_stop( $r, $case[1], $case[2], 'Reseña: ' . $label );
		p3_check( ! isset( $r['token'] ) && ! isset( $r['message'] ), $label . ': no se pide.' );
		if ( $case[3] ) {
			p3_same( $w->states(), array( 'guide' => 'cancelled', 'review' => 'cancelled' ), $label . ': cancelada para siempre' );
		} else {
			p3_same( $w->care, $before, $label . ': sin escrituras' );
		}
		p3_same( count( $w->hand_offs ) + count( $w->kept ), 0, $label . ': sin traspasos ni notas' );
	}
	// Una incidencia abierta después de pedir la reseña frena también las respuestas.
	$w      = p3_world();
	$review = $w->review();
	$w->at( '+4 days' );
	$ask = $review->before_send( 1234 );
	$review->finished( $ask, 'sent' );
	$w->ledger->order['case_open'] = true;
	$got                           = $review->reply( 1234, $ask['message']->wire_id( 'public' ), P3_THREAD );
	p3_check( 'cancel' === $got['status'] && 'case_open' === $got['reason'] && ! isset( $got['text'] ), 'Con un caso abierto no se entrega el enlace.' );
	p3_same( $w->states(), array( 'guide' => 'cancelled', 'review' => 'cancelled' ), 'Y todo queda cancelado' );
	// Botones ajenos o inválidos.
	$w      = p3_world();
	$review = $w->review();
	$w->at( '+4 days' );
	$ask = $review->before_send( 1234 );
	$review->finished( $ask, 'sent' );
	foreach ( array( 'rm:rev-99:public', 'public', '', str_repeat( 'x', 300 ), 'rm:rev-1234:other' ) as $wire ) {
		p3_stop( $review->reply( 1234, $wire, P3_THREAD ), 'skip', 'invalid', 'Botón inválido' );
	}
	p3_stop( $review->reply( 1234, $ask['message']->wire_id( 'public' ), 'hilo-ajeno' ), 'skip', 'unowned', 'Hilo ajeno' );
	p3_stop( $review->reply( 0, $ask['message']->wire_id( 'public' ), P3_THREAD ), 'skip', 'invalid', 'Pedido cero' );
	$w->url = null;
	p3_stop( $review->reply( 1234, $ask['message']->wire_id( 'public' ), P3_THREAD ), 'skip', 'no_link', 'Sin enlace no se promete' );
	p3_same( $w->states()['review'], 'asked', 'Y la solicitud sigue abierta' );
	p3_stop( $review->reply_text( 1234, 'quizás', P3_THREAD ), 'skip', 'unclear', 'Un texto que no se entiende no cambia nada' );
	p3_same( $w->states()['review'], 'asked', 'Sigue abierta' );
	p3_same( $w->hand_offs, array(), 'Sin traspaso' );
	// Sin haber preguntado, un botón no hace nada.
	$w   = p3_world();
	$rev = $w->review();
	$w->at( '+4 days' );
	p3_stop( $rev->reply( 1234, RequestReview::question( 1234, 'x' )->wire_id( 'public' ), P3_THREAD ), 'skip', 'not_asked', 'Sin solicitud no hay respuesta' );
	p3_same( $w->care, array(), 'Y no se escribe' );
}

/** Reacción inesperada: cancela, pausa promociones y ofrece una asesora. */
function p3_reaction(): void {
	$w     = p3_world();
	$guide = $w->guide();
	p3_send_guide( $w, $guide );
	$review = $w->review( $guide );
	$w->at( '+4 days' );
	$ask = $review->before_send( 1234 );
	$review->finished( $ask, 'sent' );
	p3_stop( $guide->react( 1234, 'Qué buen sérum, me encantó', P3_THREAD ), 'skip', 'no_reaction', 'Un elogio no es una reacción' );
	p3_stop( $guide->react( 1234, 'no me irritó nada', P3_THREAD ), 'skip', 'no_reaction', 'Una negación tampoco' );
	p3_same( $w->states(), array( 'guide' => 'sent', 'review' => 'asked' ), 'Sin cambios' );
	p3_stop( $guide->react( 1234, 'Me irritó la piel', 'hilo-ajeno' ), 'skip', 'unowned', 'Un hilo ajeno no cancela nada' );
	p3_same( $w->hand_offs, array(), 'Ni traspasa' );
	$got = $guide->react( 1234, 'Me salió un brote después de usarlo', P3_THREAD );
	p3_same( array( $got['status'], $got['reason'], $got['review'] ), array( 'cancel', 'reaction', 'advisor' ), 'Cancela y ofrece la revisión' );
	p3_check( str_contains( $got['text'], 'asesora' ) && 0 === preg_match( '/\?|piel|diagn|tratamiento|medic/iu', $got['text'] ), 'Texto sin preguntas ni consejo clínico' );
	p3_same( $w->hand_offs, array( P3_THREAD ), 'Una asesora recibe el hilo' );
	p3_same( $w->ledger->cases, array( 'reaction' ), 'Las promociones del pedido quedan en pausa' );
	p3_same( $w->states(), array( 'guide' => 'sent', 'review' => 'cancelled' ), 'La reseña se cancela y la guía enviada queda como historia' );
	p3_stop( $w->review()->before_send( 1234 ), 'cancel', 'case_open', 'No se vuelve a pedir' );
	p3_stop( $review->reply( 1234, $ask['message']->wire_id( 'public' ), P3_THREAD ), 'cancel', 'case_open', 'Ni se entrega el enlace' );
	// Con la guía sin enviar, también queda cancelada.
	$w2 = p3_world();
	$g2 = $w2->guide();
	p3_same( $g2->record_reaction( 1234, P3_THREAD )['reason'], 'reaction', 'Una asesora puede anotarla' );
	p3_same( $w2->states(), array( 'guide' => 'cancelled', 'review' => 'cancelled' ), 'Todo cancelado' );
	p3_stop( $g2->before_send( 1234 ), 'cancel', 'case_open', 'La guía ya no sale' );
	// Sin recepción confirmada no hay nada que cancelar.
	$w3                     = p3_world();
	$w3->ledger->confirmed  = null;
	p3_stop( $w3->guide()->record_reaction( 1234, P3_THREAD ), 'skip', 'unconfirmed', 'Sin confirmar no se registra' );
	// La reacción llega por el camino de la reseña también como texto libre.
	$w4 = p3_world();
	$r4 = $w4->review();
	$w4->at( '+4 days' );
	$a4 = $r4->before_send( 1234 );
	$r4->finished( $a4, 'sent' );
	p3_same( $r4->reply_text( 1234, 'tuve una reacción alérgica', P3_THREAD )['reason'], 'reaction', 'Texto libre sobre la solicitud' );
	p3_same( $w4->hand_offs, array( P3_THREAD ), 'Va a una asesora' );
}

/** Lo que cambia entre la primera lectura y el envío gana; la reserva es de uno solo. */
function p3_race(): void {
	// Un caso se abre justo después de la primera revisión.
	$w = p3_world();
	$guide  = $w->guide();
	$first  = $guide->before_send( 1234 );
	p3_same( $first['status'], 'send', 'Línea base' );
	p3_same( $guide->finished( $first, 'failed' ), 'released', 'Fallo inequívoco libera' );
	p3_same( $w->states(), array(), 'Sin fila' );
	$again = $guide->before_send( 1234 );
	p3_same( $again['status'], 'send', 'Y se puede reintentar' );
	p3_same( $guide->finished( $again, 'ambiguous' ), 'reconcile', 'Ambiguo concilia' );
	p3_same( $w->states(), array( 'guide' => 'reserved' ), 'Queda reservada' );
	p3_stop( $guide->before_send( 1234 ), 'skip', 'in_progress', 'Nadie reenvía una guía que pudo salir' );
	p3_stop( $w->guide()->before_send( 1234 ), 'skip', 'in_progress', 'Ni otro proceso' );
	p3_same( $guide->finished( $again, 'sent' ), 'not_held', 'Y cerrarla después ya no es de este proceso' );
	// Cambios entre la primera lectura y la reserva: lo que llegó en medio gana.
	// Cada fila: cambio, motivo para la guía, motivo para la reseña (null si no le afecta) y si cancela para siempre.
	p3_race_flips(
		array(
			'caso'       => array( fn( P3World $w ) => $w->ledger->order['case_open'] = true, 'case_open', 'case_open', true ),
			'baja'       => array( fn( P3World $w ) => $w->facts->answer['withdrawn'] = true, 'withdrawn', 'withdrawn', true ),
			'devolución' => array( fn( P3World $w ) => $w->lines[0]['returned'] = true, 'returned', 'returned', true ),
			'ficha'      => array( fn( P3World $w ) => $w->sheets[11] = null, 'no_sheet', null, false ),
			'permiso'    => array( fn( P3World $w ) => $w->facts->answer['authorized'] = false, 'no_authorization', 'no_authorization', false ),
			'ventana'    => array( fn( P3World $w ) => $w->window = false, 'channel_closed', 'channel_closed', false ),
			'enlace'     => array( fn( P3World $w ) => $w->url = null, null, 'no_link', false ),
		)
	);
	// Dos procesos a la vez: gana el primero.
	$w  = p3_world();
	$g1 = $w->guide();
	$g2 = $w->guide();
	$r1 = $g1->before_send( 1234 );
	p3_same( $r1['status'], 'send', 'El primero reserva' );
	p3_stop( $g2->before_send( 1234 ), 'skip', 'in_progress', 'El segundo cede' );
	p3_same( $g1->finished( $r1, 'sent' ), 'sent', 'El primero cierra' );
	p3_stop( $g2->before_send( 1234 ), 'skip', 'already_sent', 'Y el segundo ve que ya salió' );
	// Un resultado ajeno o forjado no cierra nada.
	$w   = p3_world();
	$g   = $w->guide();
	$r   = $g->before_send( 1234 );
	$bad = array( 'token' => 'otro' ) + $r;
	p3_same( $g->finished( $bad, 'sent' ), 'not_held', 'Token ajeno' );
	p3_same( $g->finished( array( 'status' => 'skip' ), 'sent' ), 'not_held', 'Resultado que no es envío' );
	p3_same( $w->states(), array( 'guide' => 'reserved' ), 'Nada cambió' );
	// La solicitud de reseña: lo mismo.
	$w  = p3_world();
	$w->at( '+4 days' );
	$a  = $w->review();
	$b  = $w->review();
	$r1 = $a->before_send( 1234 );
	p3_stop( $b->before_send( 1234 ), 'skip', 'in_progress', 'La reseña tampoco se pide dos veces' );
	p3_same( $a->finished( $r1, 'ambiguous' ), 'reconcile', 'Ambigua concilia' );
	p3_stop( $a->before_send( 1234 ), 'skip', 'in_progress', 'Y bloquea' );
	// El botón pulsado dos veces a la vez: un solo enlace.
	$w  = p3_world();
	$w->at( '+4 days' );
	$a  = $w->review();
	$b  = $w->review();
	$q  = $a->before_send( 1234 );
	$a->finished( $q, 'sent' );
	$one = $a->reply( 1234, $q['message']->wire_id( 'public' ), P3_THREAD );
	$two = $b->reply( 1234, $q['message']->wire_id( 'public' ), P3_THREAD );
	p3_check( 'send' === $one['status'] && 'skip' === $two['status'], 'Solo un proceso entrega el enlace.' );
	p3_same( $a->finished( $one, 'failed' ), 'released', 'Si el envío falla, vuelve a poder elegirse' );
	p3_same( $w->states()['review'], 'asked', 'Abierta otra vez' );
}

/**
 * Cambios que ocurren justo cuando se toma la reserva.
 *
 * @param array<string,array{0:callable,1:?string,2:?string,3:bool}> $flips Cambio, motivo de la guía, motivo de la reseña y si es permanente.
 */
function p3_race_flips( array $flips ): void {
	foreach ( $flips as $label => $flip ) {
		foreach ( array( 'guide', 'review' ) as $kind ) {
			$expected = 'guide' === $kind ? $flip[1] : $flip[2];
			if ( null === $expected ) {
				continue;
			}
			$w = p3_world();
			$w->at( 'review' === $kind ? '+4 days' : '+1 day' );
			$trigger = $flip[0];
			$fired   = false;
			$guide   = $w->guide();
			// El cambio ocurre cuando la escritura condicional toma la reserva: la primera revisión ya pasó.
			$w->after_move = function ( ?string $to ) use ( $trigger, $w, &$fired ): void {
				if ( ! $fired && OfferGuide::RESERVED === $to ) {
					$fired = true;
					$trigger( $w );
				}
			};
			$result = 'guide' === $kind ? $guide->before_send( 1234 ) : $w->review( $guide )->before_send( 1234 );
			$where  = $label . '/' . $kind;
			p3_check( $fired, $where . ': el cambio ocurrió con la reserva tomada.' );
			p3_check( 'send' !== $result['status'] && ! isset( $result['text'] ) || 'cancel' === $result['status'], $where . ': lo que llegó en medio gana y no sale nada.' );
			p3_same( $result['reason'] ?? null, $expected, $where . ': motivo' );
			p3_check( ! isset( $w->care[1234][ $kind ] ) || OfferGuide::CANCELLED === $w->care[1234][ $kind ]['state'], $where . ': la reserva no queda abierta.' );
			if ( $flip[3] ) {
				p3_same( $w->states(), array( 'guide' => 'cancelled', 'review' => 'cancelled' ), $where . ': cancelada para siempre' );
			}
		}
	}
}

/** Plantilla `care.md`: secciones, marcadores, tono voluntario y sin incentivos. */
function p3_template( string $root ): void {
	$template = (string) file_get_contents( $root . '/messages/es_CO/care.md' );
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $template, $names );
	$sections = $names[1];
	sort( $sections );
	p3_same( $sections, array( 'guide_close', 'guide_intro', 'guide_item', 'reaction', 'review_ask', 'review_declined', 'review_private', 'review_public', 'review_thanks' ), 'Las nueve secciones' );
	p3_check( 0 === preg_match( '/\r/', $template ), 'Finales de línea LF.' );
	$body = (string) preg_replace( '/^.*?(?=^@@)/ms', '', $template, 1 );
	preg_match_all( '/\{\{([a-z0-9_]+)\}\}/', $body, $markers );
	$found = array_values( array_unique( $markers[1] ) );
	sort( $found );
	p3_same( $found, array( 'order', 'product', 'step', 'url', 'usage' ), 'Solo los cinco marcadores' );
	$head = (string) preg_replace( '/^@@.*$/ms', '', $template, 1 );
	p3_check( ! str_contains( $head, '{{' ), 'El encabezado no lleva marcadores.' );
	$guard = new GroundingGuard();
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*\r?\n(.*?)(?=^@@|\z)/ms', $template, $parts, PREG_SET_ORDER );
	$words_incentive = '/\b(cup[oó]n|descuento|puntos?|gratis|regalo|premio|sorteo|obsequio|recompensa|bono|ahorra|%|\$|oferta|promo)\w*/iu';
	$words_pressure  = '/\b(urgente|ahora mismo|ya mismo|[uú]ltima|no (te )?pierdas|ay[uú]danos|necesitamos|importante que|por favor deja|tienes que|debes|obligatori|r[aá]pido|hoy mismo|solo hoy|no tardes)\b/iu';
	foreach ( $parts as $part ) {
		$name = $part[1];
		$text = trim( $part[2] );
		p3_check( 0 === preg_match( '/`|\[\[/', $text ), $name . ': sin comillas invertidas ni marcadores del guardia.' );
		p3_check( 0 === preg_match( $words_incentive, $text ), $name . ': no ofrece nada a cambio.' );
		p3_check( 0 === preg_match( $words_pressure, $text ), $name . ': sin presión ni urgencia.' );
		p3_check( ! str_contains( $text, '?' ) && ! str_contains( $text, '¿' ), $name . ': sin preguntas (ninguna es clínica).' );
		p3_check( 0 === preg_match( '/\b(piel|s[ií]ntoma|alergi|irrit|dolor|diagn|enferm|tratamiento|medic)/iu', $text ), $name . ': sin lenguaje clínico.' );
		p3_check( 0 === preg_match( '/\d/', $text ), $name . ': sin cifras ni plazos.' );
		if ( in_array( $name, array( 'guide_intro', 'guide_close', 'reaction', 'review_ask', 'review_private', 'review_thanks', 'review_declined', 'review_public' ), true ) ) {
			$plain = str_replace( array( '{{order}}', '{{url}}' ), array( '#1234', '[[url:ab12]]' ), $text );
			$check = $guard->check( 'review_public' === $name ? 'Aquí puedes dejar tu reseña. Se publica en la tienda con el nombre que elijas.' : $plain, array() );
			p3_check( $check['ok'], 'GroundingGuard ' . $name . ': ' . implode( ',', $check['violations'] ) );
		}
	}
	p3_check( 1 === substr_count( $body, '{{url}}' ), 'Un solo enlace en toda la plantilla.' );
	p3_check( str_contains( $body, 'voluntario' ), 'Dice que es voluntario.' );
	p3_check( str_contains( $body, 'no se publica' ) || str_contains( $body, 'no se publicará' ), 'Separa lo privado de lo publicable.' );
	// Cada marcador llega, y uno ajeno o faltante no compone.
	$copy = new P3Copy( $root );
	$full = array(
		'order'   => '#1234',
		'product' => 'ese producto',
		'step'    => 'limpieza',
		'usage'   => 'esas advertencias',
		'url'     => 'https://example.com/resena',
	);
	$text = $copy->render( 'care', $full );
	foreach ( $full as $name => $value ) {
		p3_check( str_contains( $text, $value ), 'El valor de `' . $name . '` llega al texto.' );
		$partial = $full;
		unset( $partial[ $name ] );
		try {
			$copy->render( 'care', $partial );
			p3_check( false, 'Sin `' . $name . '` no debe componer.' );
		} catch ( InvalidArgumentException $e ) {
			p3_same( $e->getMessage(), 'missing_placeholder', 'Sin `' . $name . '`' );
		}
	}
	try {
		$copy->render( 'care', $full + array( 'ajeno' => 'x' ) );
		p3_check( false, 'Un marcador ajeno no compone.' );
	} catch ( InvalidArgumentException $e ) {
		p3_same( $e->getMessage(), 'invalid_variable', 'Marcador ajeno' );
	}
	// Sin plantilla registrada no sale nada.
	$w = p3_world();
	$w->copy = new class( $root ) extends P3Copy {
		public function render( string $template, array $variables = array() ): string {
			throw new InvalidArgumentException( 'unknown_template' );
		}
	};
	$g = $w->guide();
	p3_stop( $g->before_send( 1234 ), 'error', 'copy_failed', 'Sin plantilla no sale la guía' );
	p3_same( $w->states(), array(), 'Y no queda nada reservado' );
	$w->at( '+4 days' );
	p3_stop( $w->review( $g )->before_send( 1234 ), 'error', 'copy_failed', 'Ni la solicitud' );
	p3_same( $w->states(), array(), 'Tampoco' );
}

/** El código fuente no publica, no escribe archivos ni sale a la red, y respeta las capas. */
function p3_contract( string $root ): void {
	foreach ( array( 'OfferGuide', 'RequestReview' ) as $class ) {
		$code = (string) file_get_contents( $root . '/src/Application/AfterSales/' . $class . '.php' );
		$code = (string) preg_replace( '~/\*.*?\*/|//[^\n]*~s', '', $code );
		p3_check( 0 === preg_match( '/\b(?:wp_insert_comment|wp_new_comment|wp_update_comment|comment_form|update_comment_meta|add_comment_meta|wp_set_comment_status|wp_insert_post)\b/', $code ), $class . ': nada que publique una reseña.' );
		p3_check( 0 === preg_match( '/\b(?:file_put_contents|fopen|wp_mail|mail|curl_\w+|wp_remote_\w+|fsockopen|exec|shell_exec|eval|unserialize)\s*\(/', $code ), $class . ': sin archivos, correo, red ni ejecución.' );
		p3_check( 0 === preg_match( '/\$wpdb|\bglobal\s+\$|get_option|update_option|get_post_meta|update_post_meta|\bwc_\w+\(/', $code ), $class . ': sin acceso directo a WordPress ni a WooCommerce.' );
		p3_check( 0 === preg_match( '/use BSC\\\\Chat\\\\Infrastructure|ProductFacts/', $code ), $class . ': la capa de aplicación no importa infraestructura.' );
		p3_check( 0 === preg_match( '/->(?:ask|answer|claim_case|confirm|note)\(/', $code ), $class . ': no toca la entrega, los casos ni las notas del pedido.' );
	}
	$review = (string) file_get_contents( $root . '/src/Application/AfterSales/RequestReview.php' );
	p3_check( 0 === preg_match( '/mark_case|hand_off/', (string) preg_replace( '~/\*.*?\*/~s', '', $review ) ), 'La solicitud no abre casos: lo hace la guía al registrar la reacción.' );
	$guide = (string) file_get_contents( $root . '/src/Application/AfterSales/OfferGuide.php' );
	p3_check( 1 === preg_match( '/mark_case\(\s*\$order_id,\s*\'reaction\'/', $guide ), 'La reacción pausa las promociones con la marca del pedido.' );
	p3_check( 1 === preg_match( '/final class OfferGuide/', $guide ) && 1 === preg_match( '/final class RequestReview/', $review ), 'Ambas son final.' );
	// `ProductFacts::WARNINGS` es el vocabulario aprobado que llega a la guía.
	p3_check( count( ProductFacts::WARNINGS ) >= 5, 'Hay un vocabulario aprobado de advertencias.' );
}

/** Sin residuos ni dependencia del orden: cada mundo nace vacío. */
function p3_residue(): void {
	$w = p3_world();
	p3_send_guide( $w, $w->guide() );
	$w2 = p3_world();
	p3_same( $w2->care, array(), 'Cada mundo trae sus estados vacíos' );
	p3_same( $w2->moves, array(), 'Y sin escrituras previas' );
	p3_same( $w2->hand_offs, array(), 'Ni traspasos' );
	p3_same( $w2->kept, array(), 'Ni notas' );
	p3_same( $w2->ledger->cases, array(), 'Ni casos' );
	p3_same( $w2->facts->purposes, array(), 'Ni lecturas' );
}

// ------------------------------------------------------------------ ejecución

$scenarios = array(
	'domain'   => 'p3_domain',
	'normal'   => 'p3_normal',
	'reject'   => 'p3_reject',
	'private'  => 'p3_private',
	'guide'    => 'p3_guide_adverse',
	'review'   => 'p3_review_adverse',
	'reaction' => 'p3_reaction',
	'race'     => 'p3_race',
	'template' => static fn() => p3_template( $GLOBALS['root'] ),
	'contract' => static fn() => p3_contract( $GLOBALS['root'] ),
	'residue'  => 'p3_residue',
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
	echo 'POS03 lista ' . ( 0 === $pass ? 'directa' : 'invertida' ) . " terminada.\n";
}
echo "POS03: la plantilla usa la réplica P3Copy hasta que se registre 'care' en MarkdownReplies::MARKERS.\n";
if ( array() !== $failed ) {
	fwrite( STDERR, implode( "\n", $failed ) . "\n" );
	exit( 1 );
}
echo "POS03 ok\n";

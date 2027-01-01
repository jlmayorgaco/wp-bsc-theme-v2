<?php
/**
 * Dobles de puertos para IA33 y VT12: hilo, reloj, gasto, descarga y lector en memoria.
 *
 * Solo sustituyen puertos. La revisión, el permiso, la vista y la retirada que se ejercitan son los reales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\HandleMedia;
use BSC\Chat\Application\Assistant\MediaReview;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\ProcessEvent;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ImageSource;
use BSC\Chat\Ports\MediaAnalyzer;
use BSC\Chat\Ports\TranscriptionFailure;
use BSC\Chat\Ports\UnitOfWork;
use BSC\Chat\Ports\UsageStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** Firma PNG sintética: sirve para el límite de formato y no representa una imagen real. */
const L9_PNG = "\x89PNG\r\n\x1A\nsynthetic";

final class L9Clock implements Clock {
	public DateTimeImmutable $at;
	public function __construct() {
		$this->at = new DateTimeImmutable( '2027-01-01T12:00:00Z' );
	}
	public function now(): DateTimeImmutable {
		return $this->at;
	}
	public function advance( int $seconds ): void {
		$this->at = $this->at->modify( '+' . $seconds . ' seconds' );
	}
}

final class L9Store implements ConversationStore {
	public Conversation $thread;
	/** @var list<Message> */
	public array $rows = array();
	public function __construct() {
		$this->thread = new Conversation( 'thread', 'identity', 1 );
	}
	public function identity( Identity $identity ): Identity {
		return new Identity( $identity->channel, $identity->account, $identity->subject, id: 'identity' );
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->thread;
	}
	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->rows[] = $message;
		$this->thread = $this->thread->next_message();
		return $this->thread;
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return array_values( array_filter( $this->rows, static fn( Message $row ): bool => $row->sequence_no > $after ) );
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		throw new LogicException( 'unused' );
	}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return 0;
	}
}

/** Como la transacción real: `run` no admite anidarse y `run_or_join` se une. No revierte escrituras. */
final class L9Work implements UnitOfWork {
	private int $depth = 0;
	/** Transacciones que faltan hasta cortar una antes de que escriba. Cero: ninguna. */
	public int $fail_in = 0;
	public function run( callable $operation ): mixed {
		if ( $this->depth > 0 ) {
			throw new RuntimeException( 'nested_transaction' );
		}
		if ( $this->fail_in > 0 && 0 === --$this->fail_in ) {
			throw new RuntimeException( 'synthetic interruption' );
		}
		++$this->depth;
		try {
			return $operation();
		} finally {
			--$this->depth;
		}
	}
	public function run_or_join( callable $operation ): mixed {
		return $this->depth > 0 ? $operation() : $this->run( $operation );
	}
}

final class L9Usage implements UsageStore {
	/** @var list<string> */
	public array $reserved = array();
	public bool $full = false;
	/** @var list<array{?int,bool}> Costo conciliado y si quedó incierto. */
	public array $settled = array();
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		if ( $this->full || in_array( $request, $this->reserved, true ) ) {
			return false;
		}
		$this->reserved[] = $request;
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$this->settled[] = array( $cost, $failed );
	}
}

final class L9Images implements ImageSource {
	/** @var list<array{string,string}> */
	public array $calls = array();
	public ImageClip|TranscriptionFailure|null $result = null;
	/** Lo que pasa en otro proceso mientras dura la descarga. */
	public ?Closure $during = null;
	public function fetch_image( string $channel, string $ref ): ImageClip|TranscriptionFailure {
		$this->calls[] = array( $channel, $ref );
		if ( null !== $this->during ) {
			( $this->during )();
		}
		return $this->result ?? new ImageClip( L9_PNG, 'image/png' );
	}
}

final class L9Analyzer implements MediaAnalyzer {
	public int $calls = 0;
	public array|TranscriptionFailure $result = array( 'text' => '', 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95, 'health_risk' => false );
	/** Lo que pasa en otro proceso mientras el lector trabaja. */
	public ?Closure $during = null;
	public function analyze( ImageClip $clip ): array|TranscriptionFailure {
		++$this->calls;
		if ( null !== $this->during ) {
			( $this->during )();
		}
		return $this->result;
	}
}

/** Un hilo sintético con la revisión real encima. */
final class L9World {
	public L9Store $store;
	public L9Clock $clock;
	public L9Usage $usage;
	public L9Images $images;
	public L9Analyzer $analyzer;
	public L9Work $work;
	/** @var list<string> */
	public array $purged = array();
	/** @var array<string,array{ref:string,channel:string,seconds:null}> */
	public array $sources = array();
	public int $queued = 0;
	public int $notified = 0;
	public int $turns = 0;
	/** Indica si hay lectura de fotos conectada: sin ella el ingreso no encola. */
	public bool $vision = true;
	/** @var list<array{event:string,channel:string,ref:string,generation:int,version:int}> Trabajos de revisión encolados. */
	public array $jobs = array();
	private string $ingest = '';

	public function __construct() {
		$this->work     = new L9Work();
		$this->store    = new L9Store();
		$this->clock    = new L9Clock();
		$this->usage    = new L9Usage();
		$this->images   = new L9Images();
		$this->analyzer = new L9Analyzer();
	}

	/** @param list<string> $channels Canales con lectura de fotos. */
	public function review( array $channels = array( 'whatsapp' ), int $max_bytes = 4194304, bool $automatic = true ): MediaReview {
		$reply   = static function ( string $key, array $variables = array() ): string {
			$text = trim( (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $key . '.md' ) );
			foreach ( $variables as $name => $value ) {
				$text = str_replace( '{{' . $name . '}}', $value, $text );
			}
			return $text;
		};
		$on      = static fn( Conversation $thread ): bool => true;
		$enqueue = function ( Conversation $thread ): void {
			++$this->queued;
		};
		$notify  = function ( Conversation $thread ): void {
			++$this->notified;
		};
		$plain   = new HandleMedia( $this->store, $this->work, $this->clock, $reply, $on, static function ( Conversation $thread, string $event ): void {}, $notify, $automatic );
		return new MediaReview(
			$this->store,
			$this->work,
			$this->clock,
			$plain,
			null,
			$reply,
			$on,
			$enqueue,
			$notify,
			static fn( string $name ): bool => 'image' === $name,
			static fn( string $channel, string $thread, string $operation ): bool => true,
			static fn( string $text, array $names ): bool => true,
			static fn( string $name ): ?string => in_array( $name, array( 'Crema solar 30', 'Crema solar 50' ), true ) ? $name : null,
			fn( string $event ): ?array => $this->sources[ $event ] ?? null,
			$automatic,
			$this->images,
			$this->analyzer,
			$this->usage,
			GuardBudget::explicit( '5000000', new DateTimeZone( 'America/Bogota' ) ),
			max_image_bytes: $max_bytes,
			image_channels: $channels,
			purge: function ( string $event ): void {
				$this->purged[] = $event;
				unset( $this->sources[ $event ] );
			}
		);
	}

	/** El ingreso real (`ProcessEvent`) con la retirada, la regla de encolado y el traspaso reales que usa `Module`. */
	public function ingress( MediaReview $review ): ProcessEvent {
		$deny     = static fn(): bool => false;
		$transfer = new Transfer(
			$this->store,
			$this->work,
			$deny,
			$deny,
			$deny,
			$this->clock,
			function ( Conversation $thread ): void {
				++$this->notified;
			}
		);
		return new ProcessEvent(
			$this->store,
			$this->work,
			static fn( string $channel, string $account ): int => 1,
			static fn( array $batch ): array => $batch,
			static fn( Conversation $thread, ChannelEvent $item ): bool => true,
			static function ( Conversation $thread, Identity $identity, string $scope = 'all' ): void {},
			static function ( ChannelEvent $item ): void {},
			// La cola es el único doble: una foto encolable queda como trabajo; lo demás pasa a una persona.
			function ( Conversation $thread, ChannelEvent $item ) use ( $transfer ): void {
				$channel = $item->event->channel;
				if ( 'message.image' === $item->kind && $this->vision && MediaReview::queues( $channel, $thread ) ) {
					$this->jobs[] = array( 'event' => $this->ingest, 'channel' => $channel, 'ref' => (string) $item->metadata[ MediaReview::IMAGE_REF ], 'generation' => $thread->generation, 'version' => $thread->version );
					return;
				}
				$transfer->request_from_turn( $thread, 'needs_review' );
			},
			function ( Conversation $thread, array $items ): void {
				++$this->turns;
			},
			static fn( string $channel, string $account ): bool => true,
			MediaReview::intake( static fn(): MediaReview => $review )
		);
	}

	/** Llega un texto de la clienta por el ingreso. */
	public function receives( ProcessEvent $ingress, string $text ): void {
		$id = 'l9-' . count( $this->store->rows );
		$ingress->handle( array( new ChannelEvent( new InboundEvent( 'whatsapp', 'account', 'cliente', $id, 'm-' . $id, $this->clock->now() ), 'message.text', $text, true ) ) );
	}

	/** Llega una foto por el ingreso, ya clasificada como `message.image`. */
	public function sends_photo( ProcessEvent $ingress, string $event, string $ref, string $channel = 'instagram' ): void {
		$this->ingest            = $event;
		$this->sources[ $event ] = array( 'ref' => $ref, 'channel' => $channel, 'seconds' => null );
		$ingress->handle( array( new ChannelEvent( new InboundEvent( $channel, 'account', 'cliente', $event, 'm-' . $event, $this->clock->now() ), 'message.image', null, false, true, array( MediaReview::IMAGE_REF => $ref ) ) ) );
	}

	/**
	 * Corre los trabajos encolados, como el de `assistant.media`.
	 *
	 * @return list<string>
	 */
	public function run_jobs( MediaReview $review ): array {
		return array_map(
			static fn( array $job ): string => $review->receive( 'thread', 1, $job['generation'], $job['version'], BSC\Chat\Domain\Inbox\MediaKind::Image, $job['event'], $job['channel'], $job['ref'] ),
			$this->jobs
		);
	}

	public function says( string $text ): void {
		$this->store->append( 'thread', 1, new Message( $this->store->thread->sequence_no + 1, 'customer', 'text', $text, Delivery::Received ), $this->store->thread->version );
	}

	/** Llega una foto por el canal y la clienta contesta a la petición de permiso. */
	public function photo( MediaReview $review, string $event, string $answer, string $channel = 'whatsapp', string $ref = '1234567' ): ?string {
		$this->sources[ $event ] = array( 'ref' => $ref, 'channel' => $channel, 'seconds' => null );
		$asked                   = $review->receive( 'thread', 1, $this->store->thread->generation, $this->store->thread->version, BSC\Chat\Domain\Inbox\MediaKind::Image, $event, $channel, $ref );
		if ( 'consent' !== $asked ) {
			return $asked;
		}
		$this->says( $answer );
		return $review->answer( 'thread', 1, $this->store->thread->generation, $answer );
	}

	public function transcript(): string {
		return implode( "\n", array_map( static fn( Message $row ): string => $row->author . ': ' . $row->body, $this->store->rows ) );
	}
}

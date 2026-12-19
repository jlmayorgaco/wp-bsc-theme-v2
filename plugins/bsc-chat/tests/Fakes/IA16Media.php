<?php
/**
 * Mensajes que no son texto: voz, foto, sticker, ubicación, documento y reacción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\HandleMedia;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;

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

/** Almacén en memoria con control de versión. */
final class IA16Store implements ConversationStore {
	public Conversation $thread;
	/** @var list<Message> */
	public array $rows = array();
	public int $writes = 0;
	public function __construct() {
		$this->thread = new Conversation( 'thread', 'identity', 1 );
	}
	public function identity( Identity $identity ): Identity { throw new LogicException(); }
	public function thread( string $identity_id, int $team_id ): Conversation { return $this->thread; }
	public function get( string $id, int $team_id ): ?Conversation {
		return 'thread' === $id && 1 === $team_id ? $this->thread : null;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->thread->assert_version( $expected );
		++$this->writes;
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		++$this->writes;
		$this->rows[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	/** @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array { return $this->rows; }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void { throw new LogicException(); }
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
}

/** Transacción trivial. */
final class IA16Work implements UnitOfWork {
	public function run( callable $operation ): mixed { return $operation(); }
	public function run_or_join( callable $operation ): mixed { return $operation(); }
}

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $message Condición verificada.
 * @throws RuntimeException Si falla.
 */
function ia16_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'IA16: ' . $message );
	}
}

/**
 * Lee la fuente aprobada de un texto.
 *
 * @param string $key Clave del texto.
 */
function ia16_source( string $key ): string {
	$text = file_get_contents( __DIR__ . '/../../messages/es_CO/' . $key . '.md' );
	ia16_check( is_string( $text ), 'fuente ' . $key );
	return trim( $text );
}

$clock = new class implements Clock {
	public function now(): DateTimeImmutable { return new DateTimeImmutable( '2026-12-18T12:00:00Z' ); }
};

// Tabla de tipos del canal.
$types = array(
	'audio'            => MediaKind::Voice,
	'VOICE'            => MediaKind::Voice,
	' image '          => MediaKind::Image,
	'video'            => MediaKind::Video,
	'sticker'          => MediaKind::Sticker,
	'reaction'         => MediaKind::Reaction,
	'location'         => MediaKind::Location,
	'document'         => MediaKind::Document,
	'contacts'         => MediaKind::Unknown,
	'message.unsupported' => MediaKind::Unknown,
	''                 => MediaKind::Unknown,
	str_repeat( 'a', 40 ) => MediaKind::Unknown,
);
foreach ( $types as $type => $expected ) {
	ia16_check( MediaKind::from_type( (string) $type ) === $expected, 'tipo ' . $type );
}
ia16_check( ! MediaKind::Sticker->needs_human() && ! MediaKind::Reaction->needs_human(), 'gestos no derivan' );
foreach ( array( MediaKind::Voice, MediaKind::Image, MediaKind::Video, MediaKind::Location, MediaKind::Document, MediaKind::Unknown ) as $kind ) {
	ia16_check( $kind->needs_human() && null !== $kind->reply_key() && strlen( $kind->reason() ) <= 64, 'deriva ' . $kind->value );
}

// Los textos aprobados son planos, breves, sin promesas de tiempo ni comentario de piel.
foreach ( array( 'media-voice', 'media-image' ) as $key ) {
	$text = ia16_source( $key );
	ia16_check( '' !== $text && strlen( $text ) < 300 && str_contains( $text, 'videos' ) === ( 'media-image' === $key ) && 1 === preg_match( '//u', $text ), 'texto ' . $key );
	ia16_check( ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ) && ! str_contains( $text, '{{' ), 'texto plano ' . $key );
	ia16_check( 0 === preg_match( '/piel|minutos|horas|pronto|inmediat|\d/iu', $text ), 'sin piel ni tiempos ' . $key );
}

$replies  = 0;
$notified = 0;
$queued   = array();
$enabled  = true;
$build    = static function ( IA16Store $store, bool $automatic, ?callable $reply = null ) use ( $clock, &$notified, &$queued, &$enabled ): HandleMedia {
	return new HandleMedia(
		$store,
		new IA16Work(),
		$clock,
		$reply ?? static fn( string $key ): string => ia16_source( $key ),
		static function ( Conversation $t ) use ( &$enabled ): bool { return $enabled; },
		static function ( Conversation $t, string $event ) use ( &$queued ): void { $queued[] = $t->version . ':' . $event; },
		static function ( Conversation $t ) use ( &$notified ): void { ++$notified; },
		$automatic
	);
};

// Nota de voz: mensaje aprobado y el hilo sube a Por revisar con motivo.
$store = new IA16Store();
$media = $build( $store, true );
ia16_check( 'pending' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ), 'voz automática' );
ia16_check( ConversationState::Waiting === $store->thread->state && 'media_voice' === $store->thread->reason, 'voz en revisión con motivo' );
ia16_check( 1 === count( $store->rows ) && 'bot' === $store->rows[0]->author && Delivery::Pending === $store->rows[0]->delivery, 'voz un mensaje' );
ia16_check( ia16_source( 'media-voice' ) === $store->rows[0]->body, 'voz texto aprobado' );
ia16_check( 1 === $notified && array( $store->thread->version . ':evento-a' ) === $queued, 'voz aviso y salida' );
// Segunda entrega de la misma nota: ni respuesta repetida ni segundo aviso.
$writes = $store->writes;
ia16_check( 'discarded' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ), 'repetido descartado' );
ia16_check( 'discarded' === $media->handle( 'thread', 1, 2, $store->thread->version, MediaKind::Image, 'evento-a' ), 'ya en espera descartado' );
ia16_check( $writes === $store->writes && 1 === count( $store->rows ) && 1 === $notified && 1 === count( $queued ), 'sin repetición' );

// Sticker y reacción: sin escritura, sin respuesta, sin traspaso, en cualquier estado.
foreach ( array( MediaKind::Sticker, MediaKind::Reaction ) as $kind ) {
	$store = new IA16Store();
	$media = $build( $store, true );
	$before = $notified;
	ia16_check( 'ignored' === $media->handle( 'thread', 1, 1, 1, $kind, 'evento-a' ), 'ignora ' . $kind->value );
	ia16_check( 'ignored' === $media->handle( 'thread', 1, 1, 1, $kind, 'evento-a' ), 'ignora de nuevo ' . $kind->value );
	ia16_check( 0 === $store->writes && ConversationState::Bot === $store->thread->state && $before === $notified, 'sin efectos ' . $kind->value );
}

// Foto: texto de imagen y traspaso; ningún texto menciona la piel.
$store = new IA16Store();
$media = $build( $store, true );
ia16_check( 'pending' === $media->handle( 'thread', 1, 1, 1, MediaKind::Image, 'evento-a' ), 'foto' );
ia16_check( 'media_image' === $store->thread->reason && ia16_source( 'media-image' ) === $store->rows[0]->body, 'foto motivo y texto' );

// Ubicación, documento, video y desconocido usan el texto genérico y derivan.
foreach ( array( MediaKind::Location, MediaKind::Document, MediaKind::Video, MediaKind::Unknown ) as $kind ) {
	$store = new IA16Store();
	$media = $build( $store, true );
	ia16_check( 'pending' === $media->handle( 'thread', 1, 1, 1, $kind, 'evento-a' ), 'deriva ' . $kind->value );
	ia16_check( 'media_' . $kind->value === $store->thread->reason && ia16_source( 'media-image' ) === $store->rows[0]->body, 'motivo ' . $kind->value );
}

// Sin envío automático: sugerencia interna y traspaso, nada para el cliente.
$store  = new IA16Store();
$queued = array();
$media  = $build( $store, false );
ia16_check( 'suggested' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ), 'sugerencia' );
ia16_check( 'event' === $store->rows[0]->kind && Delivery::Internal === $store->rows[0]->delivery && array() === $queued && ConversationState::Waiting === $store->thread->state, 'sugerencia interna' );

// Adversos: hilo ajeno o inexistente, canal pausado, versión vieja, humano en control.
$store = new IA16Store();
$media = $build( $store, true );
ia16_check( 'discarded' === $media->handle( 'otro', 1, 1, 1, MediaKind::Voice, 'evento-a' ), 'hilo inexistente' );
ia16_check( 'discarded' === $media->handle( 'thread', 2, 1, 1, MediaKind::Voice, 'evento-a' ), 'equipo ajeno' );
ia16_check( 'discarded' === $media->handle( 'thread', 1, 1, 9, MediaKind::Voice, 'evento-a' ), 'versión vieja' );
$enabled = false;
ia16_check( 'discarded' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ) && 0 === $store->writes, 'canal pausado' );
$enabled       = true;
$store->thread = $store->thread->take( 7 );
ia16_check( 'discarded' === $media->handle( 'thread', 1, $store->thread->generation, $store->thread->version, MediaKind::Image, 'evento-a' ) && 0 === $store->writes, 'persona en control' );

// Texto aprobado ausente o inválido: igual pasa a una persona, sin inventar respuesta.
foreach ( array( 'excepción', 'vacío', 'etiqueta' ) as $case ) {
	$store  = new IA16Store();
	$reply  = match ( $case ) {
		'excepción' => static function ( string $key ): string { throw new InvalidArgumentException( 'unknown_template' ); },
		'vacío'     => static fn( string $key ): string => '  ',
		default     => static fn( string $key ): string => '<b>hola</b>',
	};
	$media = $build( $store, true, $reply );
	ia16_check( 'handoff' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ), 'handoff ' . $case );
	ia16_check( array() === $store->rows && ConversationState::Waiting === $store->thread->state, 'sin mensaje ' . $case );
}

// Una versión que cambia durante la transacción descarta sin responder.
$store = new IA16Store();
$media = $build(
	$store,
	true,
	static function ( string $key ) use ( $store ): string {
		$store->thread = $store->thread->take( 7 );
		return ia16_source( $key );
	}
);
ia16_check( 'discarded' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'evento-a' ) && array() === $store->rows, 'toma durante el turno' );

echo "IA16 OK\n";

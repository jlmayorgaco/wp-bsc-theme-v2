<?php
/**
 * CAN06: capacidades por canal y degradación clara de formatos. Sin red, sin credenciales; todo dato es sintético.
 *
 * Comprueba:
 * - una sola matriz (`ChannelPolicy::capabilities`) por versión y cuenta: botones, listas, plantillas, adjuntos, tamaños, ventana de 24 h y
 *   notas de voz, con un motivo en español para cada formato que no se admite;
 * - ventana cerrada, cuenta sin política, sin permiso de salida, cuenta sin una capacidad y producto no elegible;
 * - la degradación explícita (botones a lista numerada, tarjeta a texto) y el bloqueo con motivo: sin permiso de salida tampoco sale la alternativa;
 * - archivo caducado, demasiado grande o no conservado; rechazo de identificadores completos en una conversación de pago;
 * - el mismo identificador visible en WhatsApp, Instagram y la web, una historia caducada, una reacción a un mensaje ausente y un tipo desconocido
 *   sin perder los demás hechos de un lote real de los adaptadores;
 * - un comentario público no crea permiso de mensaje directo y la actividad fuera de ventana no reabre mensajes comerciales;
 * - una nota de voz sin transcripción recibe un único acuse y una alternativa humana visible; sin salida, ni siquiera el acuse;
 * - la bandeja proyecta las capacidades por hilo y los avisos de canal, sin enlaces ni marcas internas;
 * - el cableado en Module.php (último control: falla hasta que el coordinador aplique module-wiring.md).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

use BSC\Chat\Application\Assistant\HandleMedia;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Application\Inbox\InboxQueries;
use BSC\Chat\Application\Inbox\WindowStatus;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\MediaKind;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Meta\ChannelPolicy;
use BSC\Chat\Infrastructure\Meta\EventCodec;
use BSC\Chat\Infrastructure\Meta\Instagram;
use BSC\Chat\Infrastructure\Meta\InteractiveCodec;
use BSC\Chat\Infrastructure\Meta\Transport;
use BSC\Chat\Infrastructure\Meta\WhatsApp;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\UnitOfWork;

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$GLOBALS['can06_passed'] = 0;

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Doble mínimo de WordPress para `EventCodec`.
	 *
	 * @param mixed $value Valor.
	 * @param int   $flags Opciones.
	 */
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
		return json_encode( $value, $flags );
	}
}

/**
 * Comprueba una condición del contrato.
 *
 * @param bool   $ok Resultado esperado.
 * @param string $what Condición verificada.
 * @throws RuntimeException Si falla.
 */
function can06_check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'CAN06: ' . $what );
	}
	++$GLOBALS['can06_passed'];
}

/**
 * Comprueba que una llamada rechaza con un código.
 *
 * @param callable $call Llamada.
 * @param string   $code Código esperado.
 * @param string   $what Condición.
 */
function can06_rejects( callable $call, string $code, string $what ): void {
	try {
		$call();
	} catch ( InvalidArgumentException $error ) {
		can06_check( $code === $error->getMessage(), $what . ' (código ' . $error->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( 'CAN06: se aceptó ' . $what );
}

/** Almacén en memoria con control de versión. */
final class Can06Store implements ConversationStore {
	public Conversation $thread;
	/** @var list<Message> */
	public array $rows = array();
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
		$this->thread = $thread;
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		$this->thread->assert_version( $expected );
		$this->rows[] = $message;
		return $this->thread = $this->thread->next_message();
	}
	/** @return list<Message> */
	public function messages( string $id, int $team_id, int $after ): array { return $this->rows; }
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void { throw new LogicException(); }
	public function read_position( string $id, int $team_id, int $agent_id ): int { return 0; }
}

/** Transacción trivial. */
final class Can06Work implements UnitOfWork {
	public function run( callable $operation ): mixed { return $operation(); }
	public function run_or_join( callable $operation ): mixed { return $operation(); }
}

$clock = new class implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-21T12:00:00Z' );
	}
};
$now   = $clock->now();
$ago   = static fn( string $span ): DateTimeImmutable => $now->modify( '-' . $span );

$policies = array(
	'whatsapp'  => array(
		'wa-1' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array( 'service' => array( 'seat_ready' ) ) ),
		'wa-2' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array(), 'capabilities' => array( 'buttons' => false ) ),
	),
	'instagram' => array(
		'ig-1' => array( 'version' => 'v1', 'window_seconds' => 86400, 'templates' => array(), 'human_agent_seconds' => 0 ),
	),
);
$policy   = new ChannelPolicy( $clock, $policies );

// ---------------------------------------------------------------- Matriz por canal, versión y cuenta.
$wa = $policy->capabilities( 'whatsapp', 'wa-1', 'open', array( 'granted' => true ) );
can06_check( 'v1' === $wa['version'] && $wa['outbound'] && ! $wa['review'] && null === $wa['reason'], 'WhatsApp abierto envía' );
can06_check( array_keys( $wa['formats'] ) === ChannelPolicy::FORMATS, 'la matriz evalúa todos los formatos, en orden' );
foreach ( array( 'text', 'buttons', 'numbered_text', 'card', 'template', 'voice_in', 'image_in' ) as $format ) {
	can06_check( true === $wa['formats'][ $format ]['allowed'] && null === $wa['formats'][ $format ]['reason'], 'WhatsApp admite ' . $format );
}
can06_check( 3 === $wa['formats']['buttons']['limits']['max_items'] && 20 === $wa['formats']['buttons']['limits']['title_chars'] && 1024 === $wa['formats']['buttons']['limits']['body_chars'], 'límites de botones de WhatsApp' );
can06_check( 16777216 === $wa['formats']['voice_in']['limits']['max_bytes'] && 2592000 === $wa['formats']['voice_in']['limits']['retention_seconds'], 'tamaño y retención de la nota de voz de WhatsApp' );
can06_check( 'not_sent_by_bsc' === $wa['formats']['list']['reason'] && 'numbered_text' === $wa['formats']['list']['degrade_to'] && 10 === $wa['formats']['list']['limits']['max_items'], 'la lista nativa no se envía y se degrada a lista numerada' );
foreach ( array( 'image_out', 'audio_out', 'document_out' ) as $format ) {
	can06_check( false === $wa['formats'][ $format ]['allowed'] && 'not_sent_by_bsc' === $wa['formats'][ $format ]['reason'] && null === $wa['formats'][ $format ]['degrade_to'] && $wa['formats'][ $format ]['limits']['max_bytes'] > 0, 'adjunto de salida bloqueado con límite de Meta: ' . $format );
}

$ig = $policy->capabilities( 'instagram', 'ig-1', 'open', array( 'granted' => true ) );
can06_check( $ig['outbound'] && 1000 === $ig['formats']['text']['limits']['max_bytes'], 'Instagram: texto con límite en bytes' );
can06_check( 'not_in_channel' === $ig['formats']['template']['reason'] && 'not_in_channel' === $ig['formats']['list']['reason'] && 'not_in_channel' === $ig['formats']['document_out']['reason'], 'Instagram no tiene plantillas, listas ni documentos' );
can06_check( 'not_retained' === $ig['formats']['voice_in']['reason'] && 'not_retained' === $ig['formats']['image_in']['reason'], 'Instagram no entrega la nota de voz ni la imagen de modo que BSC las lea' );

$web = $policy->capabilities( 'web', 'web-1', 'none', array( 'granted' => true ) );
can06_check( 'web1' === $web['version'] && $web['outbound'] && true === $web['formats']['buttons']['allowed'] && true === $web['formats']['card']['allowed'], 'Web: botones y tarjeta' );
can06_check( 'not_in_channel' === $web['formats']['template']['reason'] && 'none' === $web['window'], 'Web: sin plantillas ni ventana' );
$web_gone = $policy->capabilities( 'web', 'web-1', 'none', array( 'granted' => false ) );
can06_check( ! $web_gone['outbound'] && $web_gone['review'] && 'session_expired' === $web_gone['formats']['text']['reason'], 'Web: sin sesión no sale nada' );

// Todo formato no admitido lleva su motivo en español; ninguno muestra el código.
foreach ( array( $wa, $ig, $web, $web_gone ) as $matrix ) {
	foreach ( $matrix['formats'] as $format => $entry ) {
		if ( $entry['allowed'] ) {
			can06_check( null === $entry['reason'] && null === $entry['text'], 'formato admitido sin motivo: ' . $format );
			continue;
		}
		can06_check( is_string( $entry['reason'] ) && is_string( $entry['text'] ) && 1 === preg_match( '/^[A-ZÁÉÍÓÚ].{20,}\.$/su', $entry['text'] ) && ! str_contains( $entry['text'], $entry['reason'] ), 'motivo en español: ' . $matrix['channel'] . ' ' . $format );
	}
}

// Ventana cerrada: WhatsApp solo admite plantilla aprobada; Instagram no admite nada y queda para una persona.
$wa_closed = $policy->capabilities( 'whatsapp', 'wa-1', 'closed', array( 'granted' => true ) );
can06_check( 'window_closed' === $wa_closed['formats']['text']['reason'] && 'window_closed' === $wa_closed['formats']['buttons']['reason'] && null === $wa_closed['formats']['buttons']['degrade_to'], 'WhatsApp cerrado: sin texto ni botones, y la alternativa tampoco sale' );
can06_check( true === $wa_closed['formats']['template']['allowed'] && $wa_closed['outbound'], 'WhatsApp cerrado: la plantilla aprobada sí' );
$ig_closed = $policy->capabilities( 'instagram', 'ig-1', 'closed', array( 'granted' => true ) );
can06_check( ! $ig_closed['outbound'] && $ig_closed['review'] && 'window_closed' === $ig_closed['reason'], 'Instagram cerrado: revisión humana con motivo' );
$unknown_window = $policy->capabilities( 'whatsapp', 'wa-1', 'unknown', array( 'granted' => true ) );
can06_check( 'window_unknown' === $unknown_window['formats']['text']['reason'], 'ventana sin verificar: sin texto libre' );
can06_check( 'window_unknown' === $policy->capabilities( 'whatsapp', 'wa-1', 'nonsense' )['formats']['text']['reason'], 'un estado de ventana inventado se trata como sin verificar' );

// Cuenta sin política, sin plantillas aprobadas y sin permiso de salida.
$stranger = $policy->capabilities( 'whatsapp', 'wa-ajena', 'open', array( 'granted' => true ) );
can06_check( ! $stranger['account_known'] && ! $stranger['outbound'] && $stranger['review'] && 'unknown_policy' === $stranger['reason'] && null === $stranger['version'], 'cuenta sin política: nada sale' );
$no_grant = $policy->capabilities( 'whatsapp', 'wa-1', 'open', array( 'granted' => false ) );
can06_check( ! $no_grant['outbound'] && 'permission_missing' === $no_grant['formats']['text']['reason'] && 'permission_missing' === $no_grant['formats']['template']['reason'], 'sin permiso de salida no sale ni el texto ni la plantilla' );
can06_check( null === $no_grant['formats']['numbered_text']['degrade_to'] || ! $no_grant['formats']['numbered_text']['allowed'], 'sin permiso tampoco se ofrece la alternativa' );
can06_check( 'permission_missing' === ChannelPolicy::resolve( 'buttons', $no_grant )['reason'] && 'blocked' === ChannelPolicy::resolve( 'buttons', $no_grant )['mode'] && ChannelPolicy::resolve( 'buttons', $no_grant )['review'], 'sin permiso, los botones se bloquean y piden revisión' );
$wa_2 = $policy->capabilities( 'whatsapp', 'wa-2', 'open', array( 'granted' => true ) );
can06_check( 'account_lacks' === $wa_2['formats']['buttons']['reason'] && 'numbered_text' === $wa_2['formats']['buttons']['degrade_to'] && 'template_not_approved' === $wa_2['formats']['template']['reason'], 'la cuenta sin botones degrada a lista numerada; sin plantillas lo dice' );
$not_eligible = $policy->capabilities( 'whatsapp', 'wa-1', 'open', array( 'granted' => true, 'product_eligible' => false ) );
can06_check( 'product_not_eligible' === $not_eligible['formats']['card']['reason'] && 'text' === $not_eligible['formats']['card']['degrade_to'], 'producto no elegible: la tarjeta pasa a texto' );
can06_check( true === $policy->capabilities( 'whatsapp', 'wa-1', 'open', array( 'granted' => true, 'product_eligible' => true ) )['formats']['card']['allowed'], 'producto elegible: tarjeta' );

// resolve(): nativo, degradado o bloqueado.
can06_check( 'native' === ChannelPolicy::resolve( 'buttons', $wa )['mode'] && 'degraded' === ChannelPolicy::resolve( 'buttons', $wa_2 )['mode'] && 'numbered_text' === ChannelPolicy::resolve( 'buttons', $wa_2 )['format'], 'resolve: nativo y degradado' );
can06_check( 'blocked' === ChannelPolicy::resolve( 'template', $ig )['mode'] && 'blocked' === ChannelPolicy::resolve( 'inventado', $wa )['mode'], 'resolve: bloqueado o desconocido' );
can06_check( 'Este formato no está disponible en este canal.' === ChannelPolicy::reason_text( 'codigo_inventado' ), 'un motivo desconocido no se muestra como código' );

// ---------------------------------------------------------------- Archivos: caducado, grande, no conservado.
can06_check( true === ChannelPolicy::check_media( 'whatsapp', 'voice', 1000, 3600 )['allowed'], 'nota de voz normal' );
can06_check( 'file_too_large' === ChannelPolicy::check_media( 'whatsapp', 'voice', 16777217, 10 )['reason'], 'nota de voz demasiado grande' );
can06_check( 'file_expired' === ChannelPolicy::check_media( 'whatsapp', 'image', 100, 2592001 )['reason'], 'imagen caducada en el canal' );
can06_check( 'not_retained' === ChannelPolicy::check_media( 'instagram', 'voice', null, 5 )['reason'], 'Instagram no conserva el audio' );
can06_check( 'not_in_channel' === ChannelPolicy::check_media( 'web', 'image' )['reason'] && 'not_in_channel' === ChannelPolicy::check_media( 'whatsapp', 'video' )['reason'], 'canal o tipo sin soporte' );
can06_check( str_contains( (string) ChannelPolicy::check_media( 'whatsapp', 'image', 100, 2592001 )['text'], 'caducó' ), 'el archivo caducado se explica' );

// ---------------------------------------------------------------- Identificadores completos en una conversación de pago.
foreach ( array( 'Mi tarjeta es 4111 1111 1111 1111', 'cédula 1.020.304.050', 'Documento: 1020304050', 'cuenta de ahorros 123456789012', 'paga con 4111-1111-1111-1111 ya' ) as $text ) {
	can06_check( 'full_identifier' === ChannelPolicy::screen_identifiers( $text, true ), 'se rechaza en pago: ' . $text );
	can06_check( null === ChannelPolicy::screen_identifiers( $text, false ), 'fuera de pago no se revisa: ' . $text );
}
foreach ( array( 'Tu pedido 48213 va en camino', 'El total es $169.800 con envío', 'Llámanos al 3001234567', 'Terminada en 4242' ) as $text ) {
	can06_check( null === ChannelPolicy::screen_identifiers( $text, true ), 'texto normal en pago: ' . $text );
}

// ---------------------------------------------------------------- Degradación del mensaje enriquecido.
$offer   = static fn( bool $available = true ): ProductOffer => new ProductOffer( 7, null, null, 'bodega', $available, new Money( 6990000, 'COP' ), 'Espuma limpiadora 125 ml', 'https://tienda.test/producto/espuma/' );
$replies = array( array( 'key' => 'add', 'title' => 'Agregar a la bolsa' ), array( 'key' => 'other', 'title' => 'Ver otro tamaño' ) );
$rich    = static fn( bool $available = true, bool $with_card = true ): RichMessage => RichMessage::build( 'm1', '¿Te lo agrego a la bolsa?', $with_card ? RichMessage::card_from_offer( $offer( $available ), 'https://tienda.test/wp-content/uploads/espuma.jpg' ) : null, $replies, array( 'tienda.test' ) );
$codec   = new InteractiveCodec();
$native  = $codec->encode( $rich(), 'whatsapp', $wa );
can06_check( 'interactive' === $native['kind'] && array() === $native['degraded'], 'con capacidad completa sale nativo y sin degradación' );
can06_check( $codec->encode( $rich(), 'whatsapp' ) === array_diff_key( $native, array( 'degraded' => true ) ), 'sin matriz el comportamiento anterior no cambia' );
$plain = $codec->encode( $rich( true, false ), 'whatsapp', $wa_2 );
can06_check( 'text' === $plain['kind'] && 1 === count( $plain['messages'] ) && 'buttons' === $plain['degraded'][0]['format'] && 'numbered_text' === $plain['degraded'][0]['to'] && 'account_lacks' === $plain['degraded'][0]['reason'], 'botones sin soporte: texto con lista numerada y degradación explícita' );
$body = $plain['messages'][0]['body'];
can06_check( str_contains( $body, "1. Agregar a la bolsa\n2. Ver otro tamaño" ) && str_contains( $body, '¿Te lo agrego a la bolsa?' ) && str_contains( $body, 'Escríbenos el número o el nombre' ), 'la lista numerada conserva la pregunta y las opciones' );
can06_check( 'Esta cuenta no tiene habilitado este formato.' === $plain['degraded'][0]['text'], 'la degradación lleva su motivo en español' );
$with_card = $codec->encode( $rich(), 'whatsapp', $wa_2 );
can06_check( 'text' === $with_card['kind'] && str_contains( $with_card['messages'][0]['body'], 'https://tienda.test/producto/espuma/' ) && str_contains( $with_card['messages'][0]['body'], '1. Agregar a la bolsa' ), 'la tarjeta degradada conserva nombre, estado y enlace' );
$ineligible = $codec->encode( $rich( false ), 'whatsapp', $not_eligible );
can06_check( 'text' === $ineligible['kind'] && 'card' === $ineligible['degraded'][0]['format'] && 'product_not_eligible' === $ineligible['degraded'][0]['reason'] && str_contains( $ineligible['messages'][0]['body'], 'Agotado' ), 'producto agotado: texto con su estado' );
can06_rejects( static fn() => $codec->encode( $rich(), 'whatsapp', $no_grant ), 'channel_blocked', 'enviar sin permiso de salida (tampoco la alternativa)' );
can06_rejects( static fn() => $codec->encode( $rich(), 'instagram', $ig_closed ), 'channel_blocked', 'enviar a Instagram con la ventana cerrada' );
can06_rejects( static fn() => $codec->encode( $rich(), 'whatsapp', $ig ), 'channel_blocked', 'matriz de otro canal' );
can06_rejects( static fn() => $codec->encode( $rich(), 'whatsapp', $wa_closed ), 'channel_blocked', 'botones con la ventana cerrada: solo plantilla' );
$web_out = $codec->encode( $rich(), 'web', $web );
can06_check( 'web' === $web_out['kind'] && array() === $web_out['degraded'], 'web nativo' );
// Un texto que no cabe en el límite de bytes de Instagram se rechaza, no se recorta.
$ig_tight = $ig;
$ig_tight['formats']['buttons']['allowed']    = false;
$ig_tight['formats']['buttons']['reason']     = 'account_lacks';
$ig_tight['formats']['buttons']['degrade_to'] = 'numbered_text';
$ig_tight['formats']['numbered_text']['limits']['max_bytes'] = 30;
can06_rejects( static fn() => $codec->encode( $rich( true, false ), 'instagram', $ig_tight ), 'channel_limit', 'texto degradado que no cabe en el canal' );

// ---------------------------------------------------------------- Lote real: mismo ID visible, historia caducada, reacción ausente, tipo desconocido.
$http = static function (): array {
	throw new RuntimeException( 'sin red' );
};
$ig_adapter = new Instagram( new Transport( 'instagram', 'v22.0', array( 'ig-acct' => array( 'destination' => '1000000002', 'token' => 'token-de-ensayo' ) ), $clock, Closure::fromCallable( $http ) ) );
$wa_adapter = new WhatsApp( new Transport( 'whatsapp', 'v22.0', array( 'wa-acct' => array( 'destination' => '1000000003', 'token' => 'token-de-ensayo' ) ), $clock, Closure::fromCallable( $http ) ) );
$ts         = static fn( DateTimeImmutable $at ): string => (string) $at->getTimestamp();
$ig_batch   = array(
	'object' => 'instagram',
	'entry'  => array(
		array(
			'id'        => 'ig-acct',
			'time'      => $ts( $ago( '1 minute' ) ),
			'messaging' => array(
				array( 'sender' => array( 'id' => 'igsid-1' ), 'recipient' => array( 'id' => 'ig-acct' ), 'timestamp' => $ts( $ago( '5 minutes' ) ), 'message' => array( 'mid' => 'mid.visible-1', 'text' => 'hola' ) ),
				array( 'sender' => array( 'id' => 'igsid-1' ), 'recipient' => array( 'id' => 'ig-acct' ), 'timestamp' => $ts( $ago( '30 hours' ) ), 'message' => array( 'mid' => 'mid.story-1', 'text' => '¡qué lindo!', 'reply_to' => array( 'story' => array( 'id' => 'story-9', 'url' => 'https://cdn.example.test/historia-secreta' ) ) ) ),
				array( 'sender' => array( 'id' => 'igsid-1' ), 'recipient' => array( 'id' => 'ig-acct' ), 'timestamp' => $ts( $ago( '4 minutes' ) ), 'reaction' => array( 'mid' => 'mid.ausente', 'action' => 'react', 'reaction' => 'love' ) ),
				array( 'sender' => array( 'id' => 'igsid-1' ), 'recipient' => array( 'id' => 'ig-acct' ), 'timestamp' => $ts( $ago( '3 minutes' ) ), 'message' => array( 'mid' => 'mid.holograma', 'attachments' => array( array( 'type' => 'hologram', 'payload' => array( 'url' => 'https://cdn.example.test/adjunto-secreto' ) ) ) ) ),
				array( 'sender' => array( 'id' => 'igsid-1' ), 'recipient' => array( 'id' => 'ig-acct' ), 'timestamp' => $ts( $ago( '2 minutes' ) ), 'message' => array( 'mid' => 'mid.raro', 'is_unsupported' => true ) ),
				array( 'sender' => array( 'id' => 'ig-acct' ), 'recipient' => array( 'id' => 'igsid-1' ), 'timestamp' => $ts( $ago( '1 minute' ) ), 'message' => array( 'mid' => 'mid.eco', 'is_echo' => true, 'text' => 'Respondí desde la app' ) ),
			),
			'changes'   => array(
				array( 'field' => 'comments', 'value' => array( 'id' => 'comment-1', 'from' => array( 'id' => 'igsid-2' ), 'text' => '¿Cuánto cuesta?', 'timestamp' => $ts( $ago( '10 minutes' ) ), 'media' => array( 'id' => 'media-1' ) ) ),
			),
		),
	),
);
$ig_events  = $ig_adapter->parse( $ig_batch );
$kinds      = array_map( static fn( ChannelEvent $item ): string => $item->kind, $ig_events );
can06_check( array( 'message.text', 'story.reply', 'reaction', 'message.attachment', 'message.unsupported', 'message.echo', 'comment' ) === $kinds, 'el lote de Instagram conserva sus siete hechos: ' . implode( ',', $kinds ) );
$by_kind = array();
foreach ( $ig_events as $item ) {
	$round = EventCodec::decode( EventCodec::encode( $item ) );
	can06_check( $round->kind === $item->kind && $round->metadata === $item->metadata, 'el hecho sobrevive a cifrar y descifrar: ' . $item->kind );
	can06_check( ! str_contains( EventCodec::encode( $item ), 'cdn.example.test' ), 'ninguna URL de adjunto o historia se conserva: ' . $item->kind );
	$by_kind[ $item->kind ] = $item;
}
$text_view = EventCodec::present( $by_kind['message.text'] );
can06_check( 'message' === $text_view['category'] && $text_view['turn'] && ! $text_view['review'], 'el mensaje de texto abre turno' );
foreach ( array( 'reaction', 'message.echo' ) as $kind ) {
	$view = EventCodec::present( $by_kind[ $kind ] );
	can06_check( ! $view['turn'] && ! $view['review'], 'evento, no pregunta nueva: ' . $kind );
}
can06_check( EventCodec::present( $by_kind['message.echo'] )['halts'] && ! EventCodec::present( $by_kind['message.text'] )['halts'], 'la respuesta nativa del equipo detiene la automatización' );
can06_check( 'story' === EventCodec::present( $by_kind['story.reply'] )['category'] && EventCodec::present( $by_kind['story.reply'] )['review'], 'respuesta a historia: revisión' );
can06_check( 'expired' === EventCodec::context( $by_kind['story.reply'], $now )['state'] && 'maybe_available' === EventCodec::context( $by_kind['story.reply'], $now->modify( '-29 hours' ) )['state'], 'historia caducada tras 24 h' );
can06_check( 'La historia ya caducó: solo queda el texto de la clienta.' === EventCodec::context( $by_kind['story.reply'], $now )['label'], 'la historia caducada se explica' );
$known = array( 'mid.visible-1' => true );
can06_check( 'absent' === EventCodec::context( $by_kind['reaction'], $now, $known )['state'] && 'available' === EventCodec::context( $by_kind['reaction'], $now, array( 'mid.ausente' => true ) )['state'], 'reacción a un mensaje ausente' );
can06_check( 'attachment' === EventCodec::present( $by_kind['message.attachment'] )['category'] && 'other' === $by_kind['message.attachment']->metadata['attachment_type'], 'tipo de adjunto desconocido se anota como other' );
can06_check( 'unsupported' === EventCodec::present( $by_kind['message.unsupported'] )['category'] && EventCodec::present( $by_kind['message.unsupported'] )['review'], 'tipo sin soporte pide revisión' );
$comment_view = EventCodec::present( $by_kind['comment'] );
can06_check( 'comment' === $comment_view['category'] && false === $comment_view['dm_permission'] && ! $comment_view['turn'], 'un comentario no es mensaje directo ni permiso' );
$strange = new ChannelEvent( new InboundEvent( 'instagram', 'ig-acct', 'igsid-1', 'ev-raro', 'mid.raro-2', $ago( '1 minute' ) ), 'message.hologram', null, false, true, array() );
$strange_view = EventCodec::present( $strange );
can06_check( 'unknown' === $strange_view['category'] && ! $strange_view['supported'] && $strange_view['review'] && ! $strange_view['turn'] && str_contains( $strange_view['label'], 'no reconoce' ), 'un hecho de tipo desconocido se muestra y pide revisión' );
can06_check( EventCodec::decode( EventCodec::encode( $strange ) )->kind === 'message.hologram', 'el hecho desconocido también se conserva' );
foreach ( array( 'status.read', 'status.delivered', 'status.sent' ) as $kind ) {
	$view = EventCodec::present( new ChannelEvent( $strange->event, $kind, null, false, false, array() ) );
	can06_check( $view['receipt'] && ! $view['turn'] && ! $view['review'], 'acuse: ' . $kind );
}

// El mismo identificador visible llega por WhatsApp, Instagram y la web: tres hechos distintos, ninguno pisa a otro.
$wa_batch  = array(
	'entry' => array(
		array(
			'changes' => array(
				array(
					'field' => 'messages',
					'value' => array(
						'metadata' => array( 'phone_number_id' => 'wa-acct' ),
						'contacts' => array( array( 'wa_id' => '573001112233' ) ),
						'messages' => array(
							array( 'from' => '573001112233', 'id' => 'mid.visible-1', 'timestamp' => $ts( $ago( '5 minutes' ) ), 'type' => 'text', 'text' => array( 'body' => 'hola' ) ),
							array( 'from' => '573001112233', 'id' => 'wamid.holograma', 'timestamp' => $ts( $ago( '4 minutes' ) ), 'type' => 'hologram' ),
							array( 'from' => '573001112233', 'id' => 'wamid.reaccion', 'timestamp' => $ts( $ago( '3 minutes' ) ), 'type' => 'reaction', 'reaction' => array( 'message_id' => 'wamid.ausente', 'emoji' => '❤️' ) ),
							array( 'from' => '573001112233', 'id' => 'wamid.voz', 'timestamp' => $ts( $ago( '2 minutes' ) ), 'type' => 'audio', 'audio' => array( 'id' => '99887766' ) ),
						),
					),
				),
			),
		),
	),
);
$wa_events = $wa_adapter->parse( $wa_batch );
can06_check( 4 === count( $wa_events ) && array( 'message.text', 'message.unsupported', 'message.unsupported', 'message.audio' ) === array_map( static fn( ChannelEvent $item ): string => $item->kind, $wa_events ), 'el lote de WhatsApp conserva sus cuatro hechos, también el tipo desconocido' );
can06_check( 'attachment' === EventCodec::present( $wa_events[3] )['category'] && is_array( EventCodec::voice_ref( $wa_events[3] ) ), 'la nota de voz de WhatsApp conserva su referencia' );
$web_event = new ChannelEvent( new InboundEvent( 'web', 'web-1', 'sid-1', 'mid.visible-1', 'mid.visible-1', $ago( '5 minutes' ) ), 'message.text', 'hola', true, false, array() );
$identities = array( EventCodec::identity( $wa_events[0] ), EventCodec::identity( $by_kind['message.text'] ), EventCodec::identity( $web_event ) );
can06_check( 'mid.visible-1' === $wa_events[0]->event->message_id && 'mid.visible-1' === $by_kind['message.text']->event->message_id && 'mid.visible-1' === $web_event->event->message_id, 'el identificador visible es el mismo en las tres fuentes' );
can06_check( 3 === count( array_unique( $identities ) ), 'las tres identidades son distintas' );
can06_check( EventCodec::identity( $by_kind['message.text'] ) === EventCodec::identity( EventCodec::decode( EventCodec::encode( $by_kind['message.text'] ) ) ), 'la identidad es estable' );
can06_check( EventCodec::identity( $web_event ) !== EventCodec::identity( new ChannelEvent( $web_event->event, 'reaction', null, false, false, array() ) ), 'la reacción al mismo identificador no se confunde con el mensaje' );

// Un comentario público no crea permiso general de DM; la actividad fuera de ventana no reactiva nada comercial.
$grant   = static fn( string $purpose, bool $human = false ): array => array( 'channel' => 'instagram', 'account' => 'ig-1', 'sender' => 'igsid-1', 'purpose' => $purpose, 'granted' => true, 'human' => $human );
$entry   = static fn( string $kind, DateTimeImmutable $at ): array => array( 'event' => new InboundEvent( 'instagram', 'ig-1', 'igsid-1', 'ev-' . $kind, 'msg-' . $kind, $at ), 'kind' => $kind, 'echo' => false, 'private' => true );
$comment = array( $entry( 'comment', $ago( '2 hours' ) ) );
can06_check( 'window_closed' === $policy->decide( 'instagram', 'ig-1', 'igsid-1', 'service', null, $grant( 'service' ), $comment )['reason'], 'un comentario no abre la ventana de mensajes' );
can06_check( 'window_closed' === $policy->decide( 'instagram', 'ig-1', 'igsid-1', 'marketing', null, $grant( 'marketing', true ), $comment )['reason'], 'un comentario no habilita mensajes comerciales' );
can06_check( 'private_reply' === $policy->decide( 'instagram', 'ig-1', 'igsid-1', 'service', null, $grant( 'service', true ), $comment )['reason'], 'solo una persona puede dar la única respuesta privada' );
$stale = array( $entry( 'message.text', $ago( '3 days' ) ), $entry( 'reaction', $ago( '5 minutes' ) ), $entry( 'status.read', $ago( '1 minute' ) ) );
can06_check( 'window_closed' === $policy->decide( 'instagram', 'ig-1', 'igsid-1', 'service', null, $grant( 'service' ), $stale )['reason'], 'una reacción o un «visto» no reabren la ventana' );
can06_check( 'window_closed' === $policy->decide( 'instagram', 'ig-1', 'igsid-1', 'marketing', null, $grant( 'marketing' ), $stale )['reason'], 'la actividad fuera de ventana no reactiva mensajes comerciales' );
can06_check( false === $policy->capabilities( 'instagram', 'ig-1', 'closed', array( 'granted' => true ) )['outbound'], 'la matriz coincide con la decisión: nada sale' );

// ---------------------------------------------------------------- Nota de voz sin transcripción: un solo acuse y alternativa humana; sin salida, ni el acuse.
$enqueued = array();
$notified = 0;
$build    = static function ( Can06Store $store, bool $automatic, ?callable $capability ) use ( $clock, &$enqueued, &$notified ): HandleMedia {
	return new HandleMedia(
		$store,
		new Can06Work(),
		$clock,
		static fn( string $key ): string => trim( (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $key . '.md' ) ),
		static fn( Conversation $thread ): bool => true,
		static function ( Conversation $thread, string $event ) use ( &$enqueued ): void { $enqueued[] = $thread->version . ':' . $event; },
		static function ( Conversation $thread ) use ( &$notified ): void { ++$notified; },
		$automatic,
		null,
		null,
		null,
		$capability
	);
};
$open_cap = static fn( Conversation $thread, MediaKind $kind, string $channel ): array => array( 'outbound' => true, 'reason' => null, 'text' => null );
$store    = new Can06Store();
$media    = $build( $store, true, $open_cap );
can06_check( 'pending' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'ev-voz', 'whatsapp' ), 'nota de voz: acuse autorizado' );
$bodies = array_map( static fn( Message $row ): string => $row->body, $store->rows );
can06_check( 'bot' === $store->rows[1]->author && Delivery::Pending === $store->rows[1]->delivery && $store->thread->sequence_no === $store->rows[1]->sequence_no && 1 === count( $enqueued ), 'el único acuse saliente ocupa la secuencia que usa ReplyQueue' );
can06_check( 'system' === $store->rows[0]->author && Delivery::Internal === $store->rows[0]->delivery && str_contains( $bodies[0], 'queda para una asesora' ) && str_contains( $bodies[0], '[capability:voice_untranscribed:none]' ), 'la alternativa humana queda visible en el hilo' );
can06_check( ConversationState::Waiting === $store->thread->state && 'media_voice' === $store->thread->reason && 1 === $notified, 'el hilo pasa a una asesora con motivo' );
can06_check( 'discarded' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'ev-voz', 'whatsapp' ) && 1 === count( $enqueued ) && 2 === count( $store->rows ), 'la segunda entrega no repite el acuse' );

$closed_cap = static fn( Conversation $thread, MediaKind $kind, string $channel ): array => array( 'outbound' => false, 'reason' => 'window_closed', 'text' => ChannelPolicy::reason_text( 'window_closed' ) );
$enqueued   = array();
$notified   = 0;
$store      = new Can06Store();
$media      = $build( $store, true, $closed_cap );
can06_check( 'handoff' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'ev-voz-2', 'instagram' ), 'sin salida: pasa a una persona' );
can06_check( 1 === count( $store->rows ) && 'system' === $store->rows[0]->author && array() === $enqueued, 'sin salida no se encola ni el acuse' );
can06_check( str_contains( $store->rows[0]->body, 'Sin acuse automático' ) && str_contains( $store->rows[0]->body, '[capability:blocked:window_closed]' ) && ConversationState::Waiting === $store->thread->state && 1 === $notified, 'queda dicho por qué no salió y la asesora es avisada' );
$store = new Can06Store();
$media = $build( $store, true, static function (): array { throw new RuntimeException( 'sin matriz' ); } );
can06_check( 'handoff' === $media->handle( 'thread', 1, 1, 1, MediaKind::Image, 'ev-foto', 'whatsapp' ) && array() === $enqueued && str_contains( $store->rows[0]->body, '[capability:blocked:unknown_policy]' ), 'si la matriz falla, nada sale y se dice' );
$store = new Can06Store();
$media = $build( $store, true, static fn(): array => array( 'outbound' => false, 'reason' => '<script>', 'text' => str_repeat( 'x', 500 ) ) );
$media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'ev-voz-3', 'whatsapp' );
can06_check( ! str_contains( $store->rows[0]->body, '<script>' ) && str_contains( $store->rows[0]->body, 'unknown_policy' ) && strlen( $store->rows[0]->body ) < 400, 'un motivo mal formado no se vuelca al hilo' );
$store    = new Can06Store();
$enqueued = array();
$media    = $build( $store, true, null );
can06_check( 'pending' === $media->handle( 'thread', 1, 1, 1, MediaKind::Voice, 'ev-voz-4', 'whatsapp' ) && 1 === count( $store->rows ), 'sin matriz conectada el tratamiento anterior no cambia' );

// ---------------------------------------------------------------- La bandeja proyecta capacidades y avisos, sin enlaces ni marcas.
$windows   = static fn( array $channels ): array => array_map(
	static fn( string $channel ): array => 'instagram' === $channel
		? array( 'channel' => 'instagram', 'state' => 'closed', 'can_send' => 'none', 'closes_at' => null, 'seconds_left' => 0, 'reason' => 'window_closed' )
		: array( 'channel' => $channel, 'state' => 'open', 'can_send' => 'text', 'closes_at' => null, 'seconds_left' => null, 'reason' => 'window_open' ),
	$channels
);
$capturing = array();
$rows_for  = static function ( string $channel, string $thread_id ) use ( $store ): array {
	$conversation = new Conversation( $thread_id, 'identity', 1, ConversationState::Human, 7, 1, 1, 0 );
	return array(
		array(
			'thread'       => $conversation,
			'channel'      => $channel,
			'display_name' => 'Clienta de ensayo',
			'last_at'      => '2026-12-21T11:00:00Z',
			'unread'       => 0,
			'verified'     => false,
		),
	);
};
$messages = array(
	array( 'id' => 'a', 'at' => '2026-12-21T11:00:00Z', 'message' => new Message( 1, 'customer', 'unsupported', 'audio', Delivery::Received ) ),
	array( 'id' => 'b', 'at' => '2026-12-21T11:01:00Z', 'message' => new Message( 2, 'system', 'event', 'Sin acuse automático: La ventana de 24 horas está cerrada: solo se admiten plantillas aprobadas. [capability:blocked:window_closed]', Delivery::Internal ) ),
	array( 'id' => 'c', 'at' => '2026-12-21T11:02:00Z', 'message' => new Message( 3, 'system', 'event', 'Nota de voz sin transcribir: no se envió acuse y queda para una asesora [capability:voice_untranscribed:too_large]', Delivery::Internal ) ),
	array( 'id' => 'd', 'at' => '2026-12-21T11:03:00Z', 'message' => new Message( 4, 'system', 'event', 'Botones enviados como lista numerada https://cdn.example.test/x [capability:degraded:buttons:numbered_text]', Delivery::Internal ) ),
	array( 'id' => 'e', 'at' => '2026-12-21T11:04:00Z', 'message' => new Message( 5, 'system', 'event', 'Aviso interno cualquiera [nota:privada]', Delivery::Internal ) ),
	array( 'id' => 'f', 'at' => '2026-12-21T11:05:00Z', 'message' => new Message( 6, 'system', 'event', 'Botones enviados como lista numerada [capability:degraded:buttons:numbered_text]', Delivery::Internal ) ),
);
$actor     = new Actor( 7, 1, array( 'bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_notes' ) );
$queries   = static function ( string $channel, ?Closure $caps ) use ( $rows_for, $windows, $messages ): InboxQueries {
	return new InboxQueries(
		static fn( int $team, int $user, ?string $id = null, ?array $page = null ): array => $rows_for( $channel, 'thread-' . $channel ),
		static fn( int $team, string $id, ?int $before, int $limit, bool $notes ): array => $messages,
		static fn(): array => array(),
		static fn(): array => array(),
		str_repeat( 'k', 40 ),
		$windows,
		null,
		$caps
	);
};
$wire = static function ( array $asks ) use ( $policy ): array {
	$out = array();
	foreach ( $asks as $id => $ask ) {
		$account       = array( 'whatsapp' => 'wa-1', 'instagram' => 'ig-1', 'web' => 'web-1' )[ $ask['channel'] ];
		$out[ $id ] = $policy->capabilities( $ask['channel'], $account, $ask['window'], array( 'granted' => true ) );
	}
	return $out;
};
$seen = $queries( 'instagram', Closure::fromCallable( $wire ) )->get( $actor, 'thread-instagram' );
can06_check( 'known' === $seen['capabilities']['state'] && false === $seen['capabilities']['outbound'] && true === $seen['capabilities']['review'] && 'closed' === $seen['capabilities']['window'], 'la bandeja proyecta la matriz de Instagram cerrado' );
can06_check( 'window_closed' === $seen['capabilities']['formats']['text']['reason'] && str_contains( (string) $seen['capabilities']['formats']['text']['text'], '24 horas' ) && 'v1' === $seen['capabilities']['version'], 'con motivo en español y versión' );
can06_check( 1000 === $seen['capabilities']['formats']['text']['limits']['max_bytes'], 'con los límites numéricos' );
can06_check( ! str_contains( (string) wp_json_encode_can06( $seen['capabilities'] ), 'http' ), 'la matriz proyectada no lleva enlaces' );
$wa_seen = $queries( 'whatsapp', Closure::fromCallable( $wire ) )->get( $actor, 'thread-whatsapp' );
can06_check( true === $wa_seen['capabilities']['outbound'] && true === $wa_seen['capabilities']['formats']['buttons']['allowed'], 'WhatsApp abierto: se puede enviar' );
$web_seen = $queries( 'web', Closure::fromCallable( $wire ) )->get( $actor, 'thread-web' );
can06_check( 'none' === $web_seen['capabilities']['window'] && true === $web_seen['capabilities']['outbound'], 'la web no tiene ventana' );
$broken = $queries( 'whatsapp', static function (): array { throw new RuntimeException( 'sin matriz' ); } )->get( $actor, 'thread-whatsapp' );
can06_check( 'unknown' === $broken['capabilities']['state'] && false === $broken['capabilities']['outbound'] && array() === $broken['capabilities']['formats'], 'si la matriz falla, el hilo no promete nada y la bandeja sigue' );
can06_check( ! array_key_exists( 'capabilities', $queries( 'whatsapp', null )->get( $actor, 'thread-whatsapp' ) ), 'sin cableado no se proyecta nada (servidor anterior)' );
can06_check( 'unknown' === InboxQueries::capability_view( array( 'formats' => 'x' ), 'web' )['state'], 'una matriz mal formada es desconocida' );

$page   = $queries( 'whatsapp', null )->history( $actor, 'thread-whatsapp' );
$by_seq = array();
foreach ( $page['items'] as $item ) {
	$by_seq[ $item['sequence'] ] = $item['body'];
}
can06_check( isset( $by_seq[2], $by_seq[3], $by_seq[6] ) && str_ends_with( $by_seq[2], '[capability:blocked:window_closed]' ) && str_contains( $by_seq[3], 'voice_untranscribed:too_large' ), 'la asesora ve por qué no salió el acuse y que la nota quedó sin texto' );
can06_check( isset( $by_seq[6] ) && str_contains( $by_seq[6], 'degraded:buttons:numbered_text' ), 'la asesora ve qué se degradó' );
can06_check( ! isset( $by_seq[4] ) && ! isset( $by_seq[5] ), 'un aviso con enlace o una marca ajena sigue oculto' );

// ---------------------------------------------------------------- Cableado en Module.php (falla hasta que se aplique module-wiring.md).
$module = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Module.php' );
can06_check( str_contains( $module, 'function thread_capabilities(' ) && str_contains( $module, 'self::thread_capabilities(' ), 'Module.php: la bandeja recibe las capacidades de la política (module-wiring.md, punto 1)' );
can06_check( str_contains( $module, 'function media_capability(' ) && str_contains( $module, 'self::media_capability(' ), 'Module.php: HandleMedia consulta las capacidades del canal (module-wiring.md, punto 2)' );

echo 'CAN06 OK: ' . $GLOBALS['can06_passed'] . " comprobaciones.\n";

/**
 * Codifica JSON sin depender de WordPress.
 *
 * @param mixed $value Valor.
 */
function wp_json_encode_can06( mixed $value ): string {
	return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
}

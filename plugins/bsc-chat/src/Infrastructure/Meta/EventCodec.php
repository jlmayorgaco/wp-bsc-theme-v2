<?php
/**
 * Formato de eventos autenticados de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use DateTimeImmutable;
use InvalidArgumentException;

/** Proyecta y reconstruye exclusivamente el contenido cifrado. */
final class EventCodec {
	/** Referencia del audio de una nota de voz: el identificador del medio de Meta o la URL firmada del adjunto. */
	public const AUDIO_REF = 'audio_ref';

	/** Duración declarada del audio, en segundos, como texto decimal. Solo orienta; el límite lo mide el proveedor. */
	public const AUDIO_SECONDS = 'audio_seconds';

	/** CAN02: tipo de adjunto de Instagram. Es lo único del adjunto que se conserva: la URL nunca. */
	public const ATTACHMENT_TYPE = 'attachment_type';

	/** Tipo del hecho de una nota de voz que el adaptador entrega con su referencia. */
	public const VOICE_KIND = 'message.audio';

	/**
	 * Serializa únicamente los campos del contrato para el almacén cifrado.
	 *
	 * @param ChannelEvent $item Hecho privado.
	 */
	public static function encode( #[\SensitiveParameter] ChannelEvent $item ): string {
		$event = $item->event;
		$meta  = $item->metadata;
		ksort( $meta );
		return wp_json_encode(
			array(
				'channel'      => $event->channel,
				'account'      => $event->account,
				'sender'       => $event->sender,
				'event_id'     => $event->event_id,
				'message_id'   => $event->message_id,
				'occurred_at'  => $event->occurred_at->format( 'Y-m-d\TH:i:s.u\Z' ),
				'kind'         => $item->kind,
				'text'         => $item->text,
				'opens_turn'   => $item->opens_turn,
				'needs_review' => $item->needs_review,
				'metadata'     => $meta,
			),
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Reconstruye un hecho desde el registro autenticado.
	 *
	 * @param string $payload Contenido descifrado del registro.
	 * @throws InvalidArgumentException Si el registro es inválido.
	 */
	public static function decode( #[\SensitiveParameter] string $payload ): ChannelEvent {
		$data = json_decode( $payload, true, 32, JSON_THROW_ON_ERROR );
		foreach ( array( 'channel', 'account', 'sender', 'event_id', 'message_id', 'occurred_at', 'kind' ) as $key ) {
			if ( ! is_array( $data ) || ! is_string( $data[ $key ] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_event_payload' );
			}
		}
		if ( ! array_key_exists( 'text', $data ) || ( null !== $data['text'] && ! is_string( $data['text'] ) )
			|| ! is_bool( $data['opens_turn'] ?? null ) || ! is_bool( $data['needs_review'] ?? null ) || ! is_array( $data['metadata'] ?? null ) ) {
			throw new InvalidArgumentException( 'invalid_event_payload' );
		}
		foreach ( $data['metadata'] as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'invalid_event_payload' );
			}
		}
		// CAN02: Instagram no entrega audio por referencia ni guarda el enlace de un adjunto. Un registro que los traiga no es de este
		// canal y se rechaza antes de que algo pueda abrir esa URL.
		if ( 'instagram' === $data['channel'] && ( isset( $data['metadata'][ self::AUDIO_REF ] ) || self::VOICE_KIND === $data['kind'] ) ) {
			throw new InvalidArgumentException( 'invalid_event_payload' );
		}
		if ( isset( $data['metadata'][ self::ATTACHMENT_TYPE ] ) && 1 !== preg_match( '/^[a-z_]{1,32}$/D', $data['metadata'][ self::ATTACHMENT_TYPE ] ) ) {
			throw new InvalidArgumentException( 'invalid_event_payload' );
		}
		// La referencia del audio puede ser una URL firmada: solo caracteres de URL, sin espacios ni saltos de línea.
		if ( isset( $data['metadata'][ self::AUDIO_REF ] ) && 1 !== preg_match( '#^[A-Za-z0-9_.:/+=%?&~@!$*,;-]{1,2048}$#D', $data['metadata'][ self::AUDIO_REF ] ) ) {
			throw new InvalidArgumentException( 'invalid_event_payload' );
		}
		return new ChannelEvent(
			new InboundEvent( $data['channel'], $data['account'], $data['sender'], $data['event_id'], $data['message_id'], new DateTimeImmutable( $data['occurred_at'] ) ),
			$data['kind'],
			$data['text'],
			$data['opens_turn'],
			$data['needs_review'],
			$data['metadata']
		);
	}

	/** CAN06: segundos tras los que una historia ya no puede seguir publicada (24 h desde su respuesta, como mucho). */
	private const STORY_SECONDS = 86400;

	/**
	 * CAN06: cómo se presenta cada tipo de hecho. Recepción, presentación y envío son cosas distintas: aquí solo la presentación.
	 * `turn` indica si abre una pregunta nueva para el asistente; `review`, si una persona debe verlo; `halts`, si detiene la
	 * automatización porque el equipo ya respondió por su cuenta.
	 *
	 * @var array<string,array{category:string,label:string,turn:bool,review:bool,halts:bool}>
	 */
	private const PRESENTATION = array(
		'message.text'        => array( 'category' => 'message', 'label' => 'Mensaje', 'turn' => true, 'review' => false, 'halts' => false ),
		'message.echo'        => array( 'category' => 'echo', 'label' => 'Respuesta enviada por el equipo desde la app del canal', 'turn' => false, 'review' => false, 'halts' => true ),
		'comment.echo'        => array( 'category' => 'echo', 'label' => 'Comentario del equipo', 'turn' => false, 'review' => false, 'halts' => true ),
		'reaction'            => array( 'category' => 'reaction', 'label' => 'Reacción', 'turn' => false, 'review' => false, 'halts' => false ),
		'message.edited'      => array( 'category' => 'edit', 'label' => 'Mensaje editado por la clienta', 'turn' => false, 'review' => true, 'halts' => false ),
		'message.deleted'     => array( 'category' => 'retired', 'label' => 'Mensaje retirado por la clienta', 'turn' => false, 'review' => false, 'halts' => false ),
		'story.reply'         => array( 'category' => 'story', 'label' => 'Respuesta a una historia', 'turn' => false, 'review' => true, 'halts' => false ),
		'story.mention'       => array( 'category' => 'story', 'label' => 'Mención en una historia', 'turn' => false, 'review' => true, 'halts' => false ),
		'comment'             => array( 'category' => 'comment', 'label' => 'Comentario público', 'turn' => false, 'review' => true, 'halts' => false ),
		'message.attachment'  => array( 'category' => 'attachment', 'label' => 'Adjunto', 'turn' => false, 'review' => true, 'halts' => false ),
		'message.image'       => array( 'category' => 'attachment', 'label' => 'Imagen', 'turn' => false, 'review' => true, 'halts' => false ),
		'message.audio'       => array( 'category' => 'attachment', 'label' => 'Nota de voz', 'turn' => false, 'review' => true, 'halts' => false ),
		'message.unsupported' => array( 'category' => 'unsupported', 'label' => 'Contenido que el canal no permite mostrar', 'turn' => false, 'review' => true, 'halts' => false ),
	);

	/**
	 * CAN06: presentación de un hecho. Un tipo que no se reconoce se muestra como tal y pide revisión: nunca se descarta ni
	 * se trata como pregunta nueva, y no afecta a los demás hechos de su lote.
	 *
	 * @param ChannelEvent $item Hecho decodificado.
	 * @return array{category:string,label:string,turn:bool,review:bool,halts:bool,supported:bool,dm_permission:bool,receipt:bool}
	 */
	public static function present( #[\SensitiveParameter] ChannelEvent $item ): array {
		$kind    = $item->kind;
		$receipt = str_starts_with( $kind, 'status.' );
		$known   = self::PRESENTATION[ $kind ] ?? null;
		if ( null === $known && $receipt ) {
			// Un acuse (enviado, entregado, leído) no es conversación; uno desconocido pide revisión.
			$known = array( 'category' => 'receipt', 'label' => 'Acuse del canal', 'turn' => false, 'review' => 'status.unsupported' === $kind, 'halts' => false );
		}
		$supported = null !== $known;
		$known   ??= array( 'category' => 'unknown', 'label' => 'Tipo de hecho que BSC no reconoce', 'turn' => false, 'review' => true, 'halts' => false );
		return $known + array(
			'supported'     => $supported,
			// Un comentario público no es permiso de mensaje directo: solo habilita, a una persona, una respuesta privada.
			'dm_permission' => false,
			'receipt'       => $receipt,
		);
	}

	/**
	 * CAN06: estado del contexto al que alude un hecho: una historia que caducó, o un mensaje de una reacción que ya no está.
	 *
	 * @param ChannelEvent               $item Hecho decodificado.
	 * @param \DateTimeImmutable         $now Ahora.
	 * @param array<string,bool>|null    $known_ids Identificadores de mensaje del propio hilo, por clave. Nulo si no se conocen.
	 * @return array{state:string,label:?string}
	 */
	public static function context( #[\SensitiveParameter] ChannelEvent $item, \DateTimeImmutable $now, ?array $known_ids = null ): array {
		if ( in_array( $item->kind, array( 'story.reply', 'story.mention' ), true ) ) {
			$age = $now->getTimestamp() - $item->event->occurred_at->getTimestamp();
			return $age >= self::STORY_SECONDS
				? array( 'state' => 'expired', 'label' => 'La historia ya caducó: solo queda el texto de la clienta.' )
				: array( 'state' => 'maybe_available', 'label' => null );
		}
		if ( 'reaction' === $item->kind ) {
			$target = $item->metadata['message_id'] ?? null;
			if ( ! is_string( $target ) || '' === $target || ( null !== $known_ids && ! isset( $known_ids[ $target ] ) ) ) {
				return array( 'state' => 'absent', 'label' => 'Reacción a un mensaje que ya no está en esta conversación.' );
			}
			return array( 'state' => 'available', 'label' => null );
		}
		return array( 'state' => 'none', 'label' => null );
	}

	/**
	 * CAN06: identidad de un hecho entre canales. El mismo identificador visible en WhatsApp, Instagram o la web son hechos distintos.
	 *
	 * @param ChannelEvent $item Hecho decodificado.
	 */
	public static function identity( #[\SensitiveParameter] ChannelEvent $item ): string {
		$event = $item->event;
		return hash( 'sha256', implode( "\0", array( $event->channel, $event->account, $event->sender, $item->kind, $event->event_id ) ) );
	}

	/**
	 * Referencia y duración del audio de una nota de voz, o nulo si el hecho no es una nota de voz con referencia.
	 *
	 * La referencia es el único rastro del audio que se conserva (cifrado, con el resto del hecho). El audio no se guarda.
	 *
	 * @param ChannelEvent $item Hecho decodificado.
	 * @return array{ref:string,seconds:?float}|null
	 */
	public static function voice_ref( #[\SensitiveParameter] ChannelEvent $item ): ?array {
		$ref = $item->metadata[ self::AUDIO_REF ] ?? null;
		if ( self::VOICE_KIND !== $item->kind || ! is_string( $ref ) || '' === $ref ) {
			return null;
		}
		$seconds = $item->metadata[ self::AUDIO_SECONDS ] ?? null;
		$value   = is_string( $seconds ) && 1 === preg_match( '/^[0-9]{1,5}(?:\.[0-9]{1,3})?$/D', $seconds ) ? (float) $seconds : null;
		return array(
			'ref'     => $ref,
			'seconds' => $value,
		);
	}
}

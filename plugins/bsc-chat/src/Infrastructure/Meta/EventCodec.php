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

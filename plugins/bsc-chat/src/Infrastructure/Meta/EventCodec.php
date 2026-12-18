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
		return new ChannelEvent(
			new InboundEvent( $data['channel'], $data['account'], $data['sender'], $data['event_id'], $data['message_id'], new DateTimeImmutable( $data['occurred_at'] ) ),
			$data['kind'],
			$data['text'],
			$data['opens_turn'],
			$data['needs_review'],
			$data['metadata']
		);
	}
}

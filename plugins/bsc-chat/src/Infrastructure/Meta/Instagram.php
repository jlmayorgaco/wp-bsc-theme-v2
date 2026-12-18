<?php
/**
 * Adaptador de eventos de Instagram.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\BatchAdapter;
use InvalidArgumentException;

/** Separa mensajes privados y hechos públicos de cada cuenta profesional. */
final readonly class Instagram implements BatchAdapter {
	/**
	 * Asocia el transporte del canal.
	 *
	 * @param Transport $transport Transporte de cuentas aprobadas.
	 */
	public function __construct( private Transport $transport ) {}

	/**
	 * Procesa un lote verificado y descarta cuentas ajenas.
	 *
	 * @param array<string,mixed> $batch Lote firmado.
	 * @return list<ChannelEvent>
	 * @throws InvalidArgumentException Si el lote no tiene el esquema esperado.
	 */
	public function parse( array $batch ): array {
		if ( 'instagram' !== ( $batch['object'] ?? null ) || ! is_array( $batch['entry'] ?? null ) ) {
			throw new InvalidArgumentException( 'invalid_batch' );
		}
		$events = array();
		$seen   = array();
		foreach ( $batch['entry'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$account = $this->identifier( $entry['id'] ?? null );
			if ( null === $account || ! $this->transport->supports( 'instagram', $account ) ) {
				continue;
			}
			foreach ( array( 'messaging', 'changes' ) as $section ) {
				foreach ( is_array( $entry[ $section ] ?? null ) ? $entry[ $section ] : array() as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$event = $this->event( $account, $section, $item, $entry['time'] ?? null );
					if ( null === $event ) {
						continue;
					}
					$key = $account . '/' . $event->event->sender . '/' . $event->kind . '/' . $event->event->event_id;
					if ( ! isset( $seen[ $key ] ) ) {
						$seen[ $key ] = true;
						$events[]     = $event;
					}
				}
			}
		}
		return $events;
	}

	/**
	 * Normaliza un hecho con su remitente y origen.
	 *
	 * @param string              $account Cuenta profesional.
	 * @param string              $section Sección del lote.
	 * @param array<string,mixed> $item Hecho recibido.
	 * @param mixed               $entry_time Tiempo alternativo de entrada.
	 * @return ChannelEvent|null
	 */
	private function event( string $account, string $section, array $item, mixed $entry_time ): ?ChannelEvent {
		$kind     = 'unsupported';
		$text     = null;
		$metadata = array();
		$sender   = null;
		$id       = null;
		$time     = $item['timestamp'] ?? $entry_time;
		if ( 'messaging' === $section ) {
			$sender    = $this->identifier( $item['sender']['id'] ?? null );
			$recipient = $this->identifier( $item['recipient']['id'] ?? null );
			if ( null === $sender || null === $recipient || ( $recipient !== $account && $sender !== $account ) ) {
				return null;
			}
			$message = is_array( $item['message'] ?? null ) ? $item['message'] : array();
			$id      = $this->message_id( $message['mid'] ?? null );
			if ( $sender === $account || true === ( $message['is_echo'] ?? false ) ) {
				if ( $sender !== $account ) {
					return null;
				}
				$sender = $recipient;
				$kind   = 'message.echo';
			} elseif ( isset( $item['reaction'] ) && is_array( $item['reaction'] ) ) {
				$id   = $this->message_id( $item['reaction']['mid'] ?? null );
				$kind = 'reaction';
				if ( null !== $id ) {
					$metadata['message_id'] = $id;
					$id                     = hash( 'sha256', $sender . '|' . $id . '|' . ( is_scalar( $time ) ? (string) $time : '' ) . '|' . ( is_string( $item['reaction']['action'] ?? null ) ? $item['reaction']['action'] : '' ) );
				}
			} elseif ( null !== $id && array_key_exists( 'text', $message ) && is_string( $message['text'] ) && '' !== trim( $message['text'] ) ) {
				$text     = $message['text'];
				$story_id = $this->identifier( $message['reply_to']['story']['id'] ?? null );
				$kind     = isset( $message['reply_to']['story'] ) ? 'story.reply' : 'message.text';
				if ( null !== $story_id ) {
					$metadata['story_id'] = $story_id;
				}
				$ad_id = $this->identifier( $message['referral']['ad_id'] ?? $item['referral']['ad_id'] ?? null );
				if ( null !== $ad_id ) {
					$metadata['ad_id'] = $ad_id;
				}
			} else {
				$id = $id ?? $this->message_id( $item['postback']['mid'] ?? null );
			}
		} else {
			$value  = is_array( $item['value'] ?? null ) ? $item['value'] : array();
			$sender = $this->identifier( $value['from']['id'] ?? null );
			$id     = $this->identifier( $value['id'] ?? null );
			$time   = $value['timestamp'] ?? $time;
			if ( 'comments' === ( $item['field'] ?? null ) && null !== $sender && null !== $id ) {
				$kind = $sender === $account ? 'comment.echo' : 'comment';
				$text = 'comment' === $kind && is_string( $value['text'] ?? null ) ? $value['text'] : null;
				$refs = array(
					'parent_id' => $value['parent_id'] ?? null,
					'media_id'  => $value['media']['id'] ?? null,
					'ad_id'     => $value['ad_id'] ?? $value['media']['ad_id'] ?? null,
				);
				foreach ( $refs as $key => $ref ) {
					$reference = $this->identifier( $ref );
					if ( null !== $reference ) {
						$metadata[ $key ] = $reference;
					}
				}
			}
		}
		$timestamp = $this->timestamp( $time );
		if ( null === $id && null !== $sender && null !== $timestamp && 'unsupported' === $kind ) {
			$category = 'changes' === $section && is_string( $item['field'] ?? null ) ? $item['field'] : 'messaging';
			$id       = hash( 'sha256', $account . '|' . $sender . '|' . $timestamp . '|' . $category );
		}
		if ( null === $sender || null === $id || null === $timestamp ) {
			return null;
		}
		try {
			$event = $this->transport->normalize(
				array(
					'channel'    => 'instagram',
					'account'    => $account,
					'sender'     => $sender,
					'event_id'   => $id,
					'message_id' => $id,
					'timestamp'  => $timestamp,
				)
			);
			return new ChannelEvent( $event, $kind, $text, 'message.text' === $kind, false, $metadata );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Valida los identificadores de cuenta y de publicación.
	 *
	 * @param mixed $value Identificador recibido.
	 */
	private function identifier( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $value ) ? $value : null;
	}

	/**
	 * Conserva los identificadores codificados de mensajes privados.
	 *
	 * @param mixed $value Identificador del mensaje.
	 */
	private function message_id( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,512}$#D', $value ) ? $value : null;
	}

	/**
	 * Convierte segundos, milisegundos o fecha UTC a segundos UTC.
	 *
	 * @param mixed $value Tiempo recibido.
	 */
	private function timestamp( mixed $value ): ?string {
		if ( is_string( $value ) && preg_match( '/^[0-9]{1,13}$/D', $value ) ) {
			$value = (int) $value;
		}
		if ( is_int( $value ) && $value > 0 ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', $value > 9999999999 ? intdiv( $value, 1000 ) : $value );
		}
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value ) ? $value : null;
	}

	/**
	 * Solicita una entrega a una cuenta configurada.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $sender Destinatario del canal.
	 * @param string $body Texto autorizado.
	 * @throws InvalidArgumentException Si el destinatario o texto son inválidos.
	 */
	public function send( string $account, string $sender, string $body ): DeliveryResult {
		if ( ! $this->transport->supports( 'instagram', $account ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send( $account, $sender, $body );
	}
}

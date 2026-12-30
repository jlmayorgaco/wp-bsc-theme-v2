<?php
/**
 * Adaptador de lotes de WhatsApp Cloud API.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Assistant\MediaReview;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\BatchAdapter;
use InvalidArgumentException;

/** Convierte mensajes y estados de cuentas autorizadas en hechos independientes. */
final readonly class WhatsApp implements BatchAdapter {
	/**
	 * Asocia el transporte del canal.
	 *
	 * @param Transport $transport Transporte configurado para las cuentas.
	 */
	public function __construct( private Transport $transport ) {}

	/**
	 * Separa mensajes entrantes y cambios de estado.
	 *
	 * @param array<string,mixed> $batch Lote firmado y verificado.
	 * @return list<ChannelEvent>
	 * @throws InvalidArgumentException Si el lote o una cuenta son inválidos.
	 */
	public function parse( array $batch ): array {
		$events = array();
		foreach ( $this->items( $batch['entry'] ?? null ) as $entry ) {
			foreach ( $this->items( $entry['changes'] ?? null ) as $change ) {
				if ( 'messages' !== ( $change['field'] ?? null ) ) {
					continue;
				}
				$value = $change['value'] ?? null;
				if ( ! is_array( $value ) ) {
					throw new InvalidArgumentException( 'invalid_batch' );
				}
				$account = $value['metadata']['phone_number_id'] ?? null;
				if ( ! is_string( $account ) || ! $this->transport->supports( 'whatsapp', $account ) ) {
					throw new InvalidArgumentException( 'invalid_account' );
				}
				$contacts = $this->items( $value['contacts'] ?? array() );
				foreach ( $this->items( $value['messages'] ?? array() ) as $message ) {
					$sender = $this->sender( $message, $contacts );
					$event  = $this->event( $account, $sender, $message, 'message' );
					$type   = $message['type'] ?? null;
					$body   = $message['text']['body'] ?? null;
					$valid  = 'text' === $type && is_string( $body ) && '' !== trim( $body ) && strlen( $body ) <= 32768 && 1 === preg_match( '//u', $body );
					$meta   = array();
					foreach ( array( 'source_id', 'ctwa_clid' ) as $key ) {
						$ref = $message['referral'][ $key ] ?? null;
						if ( is_string( $ref ) && 1 === preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,512}$#D', $ref ) ) {
							$meta[ $key ] = $ref;
						}
					}
					// IA31: una nota de voz o una foto con id de medio conservan solo esa referencia (cifrada con el hecho), sin el archivo.
					$kind = 'message.unsupported';
					if ( $valid ) {
						$kind = 'message.text';
					} elseif ( 'audio' === $type && is_string( $message['audio']['id'] ?? null ) && 1 === preg_match( '/^[0-9]{1,40}$/D', $message['audio']['id'] ) ) {
						$kind                         = EventCodec::VOICE_KIND;
						$meta[ EventCodec::AUDIO_REF ] = $message['audio']['id'];
					} elseif ( 'image' === $type && is_string( $message['image']['id'] ?? null ) && 1 === preg_match( '/^[0-9]{1,40}$/D', $message['image']['id'] ) ) {
						$kind                              = 'message.image';
						$meta[ MediaReview::IMAGE_REF ]    = $message['image']['id'];
						$mime                              = $message['image']['mime_type'] ?? null;
						if ( is_string( $mime ) && 1 === preg_match( '#^[a-z]{1,16}/[a-z0-9.+-]{1,32}$#D', $mime ) ) {
							$meta[ MediaReview::IMAGE_MIME ] = $mime;
						}
					}
					$events[] = new ChannelEvent( $event, $kind, $valid ? $body : null, $valid, ! $valid, $meta );
				}
				foreach ( $this->items( $value['statuses'] ?? array() ) as $status ) {
					$name     = $status['status'] ?? null;
					$known    = in_array( $name, array( 'sent', 'delivered', 'read', 'failed' ), true );
					$sender   = $this->identifier( $status['recipient_user_id'] ?? $status['recipient_id'] ?? null );
					$event    = $this->event( $account, $sender, $status, 'status:' . ( $known ? $name : 'unsupported' ) );
					$meta     = array();
					$callback = $status['biz_opaque_callback_data'] ?? null;
					if ( is_string( $callback ) && 1 === preg_match( '/^[0-9a-f-]{36}$/D', $callback ) ) {
						$meta['callback'] = $callback;
					}
					$events[] = new ChannelEvent( $event, $known ? 'status.' . $name : 'status.unsupported', null, false, ! $known, $meta );
				}
			}
		}
		return $events;
	}

	/**
	 * Solicita una entrega al destinatario autorizado.
	 *
	 * @param string $account Cuenta empresarial.
	 * @param string $sender Destinatario opaco.
	 * @param string $body Texto autorizado.
	 */
	public function send( string $account, string $sender, #[\SensitiveParameter] string $body ): DeliveryResult {
		if ( ! $this->transport->supports( 'whatsapp', $account ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send( $account, $sender, $body );
	}

	/**
	 * Prioriza el identificador de usuario de la empresa.
	 *
	 * @param array<string,mixed>       $message Mensaje recibido.
	 * @param list<array<string,mixed>> $contacts Contactos de este cambio.
	 * @throws InvalidArgumentException Si falta identidad inequívoca.
	 */
	private function sender( array $message, array $contacts ): string {
		if ( isset( $message['from_user_id'] ) ) {
			return $this->identifier( $message['from_user_id'] );
		}
		$from = $message['from'] ?? null;
		if ( null === $from && 1 === count( $contacts ) ) {
			return $this->identifier( $contacts[0]['user_id'] ?? $contacts[0]['wa_id'] ?? null );
		}
		foreach ( $contacts as $contact ) {
			if ( is_string( $from ) && ( ( $contact['wa_id'] ?? null ) === $from || ( $contact['user_id'] ?? null ) === $from ) ) {
				return $this->identifier( $contact['user_id'] ?? $from );
			}
		}
		return $this->identifier( $from );
	}

	/**
	 * Valida el identificador opaco sin convertirlo a número.
	 *
	 * @param mixed $id Identificador opaco del proveedor.
	 * @throws InvalidArgumentException Si falta un identificador válido.
	 */
	private function identifier( mixed $id ): string {
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $id ) ) {
			throw new InvalidArgumentException( 'invalid_identifier' );
		}
		return $id;
	}

	/**
	 * Distingue un mensaje de sus acuses.
	 *
	 * @param string              $account Cuenta empresarial.
	 * @param string              $sender Identidad del contacto.
	 * @param array<string,mixed> $item Mensaje o estado.
	 * @param string              $type Clase del hecho.
	 * @return \BSC\Chat\Application\Data\InboundEvent
	 * @throws InvalidArgumentException Si los datos son inválidos.
	 */
	private function event( string $account, string $sender, array $item, string $type ): \BSC\Chat\Application\Data\InboundEvent {
		$id        = $item['id'] ?? null;
		$timestamp = $item['timestamp'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,512}$#D', $id )
			|| ! is_string( $timestamp ) || 1 !== preg_match( '/^[0-9]{1,10}$/D', $timestamp ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		$identity = 'message' === $type ? array( $type, $id ) : array( $type, $id, $sender, $timestamp );
		$event_id = hash( 'sha256', implode( '|', $identity ) );
		return $this->transport->normalize(
			array(
				'channel'    => 'whatsapp',
				'account'    => $account,
				'sender'     => $sender,
				'event_id'   => $event_id,
				'message_id' => $id,
				'timestamp'  => gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp ),
			)
		);
	}

	/**
	 * Comprueba el formato de las colecciones del proveedor.
	 *
	 * @param mixed $value Colección JSON de objetos.
	 * @return list<array<string,mixed>>
	 * @throws InvalidArgumentException Si la colección es inválida.
	 */
	private function items( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new InvalidArgumentException( 'invalid_batch' );
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) ) {
				throw new InvalidArgumentException( 'invalid_batch' );
			}
		}
		return $value;
	}
}

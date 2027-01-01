<?php
/**
 * Adaptador de eventos de Instagram.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Assistant\MediaReview;
use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\BatchAdapter;
use BSC\Chat\Ports\HumanAgentChannelAdapter;
use BSC\Chat\Ports\RichChannelAdapter;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Separa mensajes privados y hechos públicos de cada cuenta profesional.
 *
 * CAN02. La identidad de una persona en Instagram es su IGSID, ligado a la cuenta profesional que recibe: nunca un nombre, un alias
 * ni un teléfono, y nunca se fusiona con la de WhatsApp. Ninguna URL de un adjunto se conserva ni se abre: el adjunto, la mención
 * de historia y la respuesta a una historia llegan como hechos que piden revisión de una persona.
 */
final readonly class Instagram implements BatchAdapter, HumanAgentChannelAdapter, RichChannelAdapter {
	/** Tipos de adjunto que se anotan tal cual. Cualquier otro se anota como `other`. */
	private const ATTACHMENT_TYPES = array( 'image', 'video', 'audio', 'file', 'share', 'story_mention', 'ig_reel', 'reel', 'like_heart', 'location', 'template' );

	/** Hechos que nunca se contestan solos: los atiende una persona. */
	private const REVIEW_KINDS = array( 'story.reply', 'story.mention', 'message.attachment', 'message.unsupported' );

	/** Segundos en que un comentario admite una única respuesta privada (siete días). */
	private const PRIVATE_REPLY_SECONDS = 604800;

	/** Mayor ampliación de la etiqueta de agente humano que Meta admite (siete días). */
	private const HUMAN_AGENT_MAX = 604800;

	/**
	 * Asocia el transporte del canal.
	 *
	 * @param Transport $transport Transporte de cuentas aprobadas.
	 * @param int       $human_agent_seconds Segundos tras el último mensaje de la persona en que una respuesta humana puede llevar la
	 *                                       etiqueta `HUMAN_AGENT`. Cero (por defecto) la mantiene apagada.
	 * @param bool      $keep_images Permiso propio de lectura de fotos. Apagado (por defecto), la URL nunca se conserva.
	 * @throws InvalidArgumentException Si la ampliación supera los siete días.
	 */
	public function __construct( private Transport $transport, private int $human_agent_seconds = 0, private bool $keep_images = false ) {
		if ( $human_agent_seconds < 0 || $human_agent_seconds > self::HUMAN_AGENT_MAX ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
	}

	/**
	 * Normaliza un hecho con el transporte de la cuenta (el mismo contrato que usa la entrega).
	 *
	 * @param array<string,mixed> $data Evento.
	 * @throws InvalidArgumentException Si el evento es inválido.
	 */
	public function normalize( array $data ): InboundEvent {
		return $this->transport->normalize( $data );
	}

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
		$ref      = null;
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
				// El texto del eco sirve para reconocer un envío incierto propio; solo se guarda cifrado con el resto del hecho.
				if ( is_string( $message['text'] ?? null ) && '' !== trim( $message['text'] ) && strlen( $message['text'] ) <= 8000 && 1 === preg_match( '//u', $message['text'] ) ) {
					$metadata['echo_text'] = $message['text'];
				}
			} elseif ( isset( $item['reaction'] ) && is_array( $item['reaction'] ) ) {
				$id   = $this->message_id( $item['reaction']['mid'] ?? null );
				$kind = 'reaction';
				if ( null !== $id ) {
					$metadata['message_id'] = $id;
					$id                     = hash( 'sha256', $sender . '|' . $id . '|' . ( is_scalar( $time ) ? (string) $time : '' ) . '|' . ( is_string( $item['reaction']['action'] ?? null ) ? $item['reaction']['action'] : '' ) );
				}
			} elseif ( isset( $item['read'] ) && is_array( $item['read'] ) ) {
				// «Visto»: un acuse del último mensaje leído, no un mensaje. Nunca pide revisión ni abre un hilo.
				$ref = $this->message_id( $item['read']['mid'] ?? null );
				if ( null === $ref ) {
					return null;
				}
				$kind = 'status.read';
				$id   = hash( 'sha256', $account . '|' . $sender . '|' . $ref . '|read' );
			} elseif ( true === ( $message['is_deleted'] ?? false ) && null !== $id ) {
				$kind = 'message.deleted';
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
			} elseif ( null !== $id && is_array( $message['attachments'] ?? null ) && array() !== $message['attachments'] ) {
				// Solo el tipo se conserva. La URL del adjunto (de un CDN, caduca) no se guarda, salvo una foto con el permiso de lectura.
				$type = is_array( $message['attachments'][0] ?? null ) ? ( $message['attachments'][0]['type'] ?? null ) : null;
				$type = is_string( $type ) && in_array( $type, self::ATTACHMENT_TYPES, true ) ? $type : 'other';
				$kind = 'story_mention' === $type ? 'story.mention' : 'message.attachment';
				$metadata['attachment_type'] = $type;
				$url = $message['attachments'][0]['payload']['url'] ?? null;
				if ( $this->keep_images && 'image' === $type && 1 === count( $message['attachments'] ) && is_string( $url )
					&& 1 === preg_match( '#^https://[A-Za-z0-9_.:/+=%?&~@!$*,;-]{1,2040}$#D', $url ) ) {
					// Queda cifrada con el hecho. Quien descarga vuelve a validar el host y nunca envía un token.
					$kind                               = 'message.image';
					$metadata[ MediaReview::IMAGE_REF ] = $url;
				}
			} elseif ( null !== $id && true === ( $message['is_unsupported'] ?? false ) ) {
				$kind = 'message.unsupported';
			} else {
				$id = $id ?? $this->message_id( $item['postback']['mid'] ?? null );
			}
		} else {
			$value  = is_array( $item['value'] ?? null ) ? $item['value'] : array();
			$sender = $this->identifier( $value['from']['id'] ?? null );
			$id     = $this->identifier( $value['id'] ?? null );
			$time   = $value['timestamp'] ?? $time;
			if ( ! in_array( $item['field'] ?? null, array( 'comments', 'live_comments' ), true ) ) {
				// Menciones, publicaciones y otros campos no son conversación: no abren hilo ni piden revisión.
				return null;
			}
			if ( null !== $sender && null !== $id ) {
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
					'message_id' => $ref ?? $id,
					'timestamp'  => $timestamp,
				)
			);
			return new ChannelEvent( $event, $kind, $text, 'message.text' === $kind, 'message.image' === $kind || in_array( $kind, self::REVIEW_KINDS, true ), $metadata );
		} catch ( InvalidArgumentException $error ) {
			// Un reloj adelantado no descarta el mensaje: el lote falla y Meta lo repite. Lo demás es un hecho ajeno a la cuenta.
			if ( 'invalid_timestamp' === $error->getMessage() ) {
				throw $error;
			}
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
		if ( ! $this->recipient_ok( $account, $sender ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send( $account, $sender, $body );
	}

	/**
	 * CAN06: envía un mensaje enriquecido (respuestas rápidas, tarjeta o lista numerada) a una cuenta configurada.
	 *
	 * @param string              $account Cuenta profesional.
	 * @param string              $sender IGSID del destinatario.
	 * @param array<string,mixed> $encoded Carga del codificador.
	 * @throws InvalidArgumentException Si la carga es inválida.
	 */
	public function send_rich( string $account, string $sender, array $encoded ): DeliveryResult {
		if ( ! $this->recipient_ok( $account, $sender ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_rich( $account, $sender, $encoded );
	}

	/**
	 * Respuesta de una persona fuera de las 24 h, con la etiqueta `HUMAN_AGENT`.
	 *
	 * Apagada salvo que la política la habilite con segundos. Nunca sale la respuesta de un bot, una campaña ni un aviso de pedido:
	 * solo `agent`. Pasada la ampliación, o con el último mensaje de la persona en el futuro, falla sin tocar la red.
	 *
	 * @param string            $author Autor del mensaje: solo `agent` es una persona.
	 * @param string            $account Cuenta profesional.
	 * @param string            $sender IGSID del destinatario.
	 * @param string            $body Texto escrito por la persona.
	 * @param DateTimeImmutable $last_inbound Último mensaje de texto recibido de ese IGSID.
	 * @param DateTimeImmutable $now Instante del envío.
	 */
	public function send_human_agent( string $author, string $account, string $sender, #[\SensitiveParameter] string $body, DateTimeImmutable $last_inbound, DateTimeImmutable $now ): DeliveryResult {
		$age = $now->getTimestamp() - $last_inbound->getTimestamp();
		if ( 'agent' !== $author || $this->human_agent_seconds <= 0 || $age < 0 || $age >= $this->human_agent_seconds
			|| ! $this->recipient_ok( $account, $sender ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_tagged( $account, $sender, $body, 'HUMAN_AGENT' );
	}

	/**
	 * Envía el texto de una persona con la etiqueta `HUMAN_AGENT`. La política ya comprobó autor, opción y plazo; aquí solo se
	 * confirma que la ampliación está habilitada en este adaptador.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $sender IGSID del destinatario.
	 * @param string $body Texto escrito por la persona.
	 */
	public function send_as_human_agent( string $account, string $sender, #[\SensitiveParameter] string $body ): DeliveryResult {
		if ( $this->human_agent_seconds <= 0 || ! $this->recipient_ok( $account, $sender ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_tagged( $account, $sender, $body, 'HUMAN_AGENT' );
	}

	/**
	 * Respuesta privada a un comentario ya autorizada por la política (autor humano y plazo de siete días).
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $comment_id Comentario.
	 * @param string $body Texto escrito por la persona.
	 */
	public function reply_privately( string $account, string $comment_id, #[\SensitiveParameter] string $body ): DeliveryResult {
		if ( ! $this->transport->supports( 'instagram', $account ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_private_reply( $account, $comment_id, $body );
	}

	/**
	 * Un comentario admite una sola respuesta privada durante siete días. Meta rechaza la segunda; aquí se evita pedirla.
	 *
	 * @param ChannelEvent      $comment Hecho `comment` de una persona ajena a la cuenta.
	 * @param DateTimeImmutable $now Instante de la consulta.
	 */
	public function private_reply_open( ChannelEvent $comment, DateTimeImmutable $now ): bool {
		$age = $now->getTimestamp() - $comment->event->occurred_at->getTimestamp();
		return 'comment' === $comment->kind && 'instagram' === $comment->event->channel && $age >= 0 && $age < self::PRIVATE_REPLY_SECONDS
			&& $this->transport->supports( 'instagram', $comment->event->account );
	}

	/**
	 * Respuesta privada al comentario. Fuera de plazo, de un comentario propio o de otro tipo de hecho falla sin tocar la red.
	 *
	 * @param ChannelEvent      $comment Hecho `comment`.
	 * @param string            $body Texto autorizado.
	 * @param DateTimeImmutable $now Instante del envío.
	 */
	public function send_private_reply( ChannelEvent $comment, #[\SensitiveParameter] string $body, DateTimeImmutable $now ): DeliveryResult {
		if ( ! $this->private_reply_open( $comment, $now ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_private_reply( $comment->event->account, $comment->event->message_id, $body );
	}

	/**
	 * El destinatario es un IGSID numérico distinto de la propia cuenta. Un nombre, un alias o un teléfono nunca lo es.
	 *
	 * @param string $account Cuenta profesional.
	 * @param string $sender Destinatario.
	 */
	private function recipient_ok( string $account, string $sender ): bool {
		return $this->transport->supports( 'instagram', $account ) && $sender !== $account && 1 === preg_match( '/^[0-9]{1,30}$/D', $sender );
	}
}

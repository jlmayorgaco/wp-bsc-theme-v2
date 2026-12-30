<?php
/**
 * Codificación de mensajes enriquecidos por canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Ports\RichEncoder;
use InvalidArgumentException;

/**
 * Traduce un `RichMessage` a la carga de WhatsApp, Instagram o el widget web. Un canal sin soporte, o un mensaje sin
 * nada accionable, sale como texto equivalente. Esta clase no envía nada ni conoce destinatarios: cada elemento de
 * `messages` es el fragmento que `Transport` completa con `to` o `recipient`.
 *
 * Límites aplicados antes de enviar (WhatsApp e Instagram): hasta 3 respuestas, título de 20, cuerpo interactivo de
 * WhatsApp de 1024, título y subtítulo de la plantilla de Instagram de 80. Meta puede cambiarlos: revisar al conectar.
 */
final readonly class InteractiveCodec implements RichEncoder {
	private const WA_BODY   = 1024;
	private const IG_FIELD  = 80;
	private const LINK_TEXT = 'Ver producto';

	/**
	 * Codifica para un canal.
	 *
	 * @param RichMessage $message Mensaje ya validado.
	 * @param string      $channel `whatsapp`, `instagram`, `web` u otro, que degrada a texto.
	 * @param array<string,mixed>|null $capabilities CAN06: matriz de `ChannelPolicy::capabilities`. Con ella, lo que la cuenta no admite
	 *                                se degrada de forma explícita (botones a lista numerada, tarjeta a texto) y el resultado añade
	 *                                `degraded`; si ni el texto sale, se rechaza. Sin ella, se conserva el comportamiento anterior.
	 * @return array{kind:string,messages:list<array<string,mixed>>} `kind` es `interactive`, `web` o `text`. Con matriz, también `degraded`.
	 * @throws InvalidArgumentException Con `channel_limit` si el resultado no cabe en el canal, o `channel_blocked` si la matriz no deja enviar.
	 */
	public function encode( RichMessage $message, string $channel, ?array $capabilities = null ): array {
		if ( null !== $capabilities ) {
			return $this->constrained( $message, $channel, $capabilities );
		}
		return match ( $channel ) {
			'whatsapp'  => $this->whatsapp( $message ),
			'instagram' => $this->instagram( $message ),
			'web'       => $this->web( $message ),
			default     => $this->text( $message ),
		};
	}

	/**
	 * CAN06: codificación sujeta a la matriz de capacidades de la cuenta.
	 *
	 * @param RichMessage         $message Mensaje.
	 * @param string              $channel Canal.
	 * @param array<string,mixed> $capabilities Matriz.
	 * @return array{kind:string,messages:list<array<string,mixed>>,degraded:list<array{format:string,to:string,reason:string,text:string}>}
	 * @throws InvalidArgumentException Con `channel_blocked` o `channel_limit`.
	 */
	private function constrained( RichMessage $message, string $channel, array $capabilities ): array {
		if ( true !== ( $capabilities['outbound'] ?? false ) || ( $capabilities['channel'] ?? $channel ) !== $channel ) {
			throw new InvalidArgumentException( 'channel_blocked' );
		}
		$asks     = array();
		$degraded = array();
		if ( array() !== $message->wire_replies() ) {
			$asks[] = 'buttons';
		}
		if ( null !== $message->card ) {
			$asks[] = 'card';
		}
		foreach ( $asks as $format ) {
			$resolved = ChannelPolicy::resolve( $format, $capabilities );
			if ( 'blocked' === $resolved['mode'] ) {
				throw new InvalidArgumentException( 'channel_blocked' );
			}
			if ( 'degraded' === $resolved['mode'] ) {
				$degraded[] = array(
					'format' => $format,
					'to'     => (string) $resolved['format'],
					'reason' => (string) $resolved['reason'],
					'text'   => (string) $resolved['text'],
				);
			}
		}
		if ( array() === $degraded ) {
			$out             = $this->encode( $message, $channel );
			$out['degraded'] = array();
			return $out;
		}
		// Cualquier degradación lleva el mensaje entero a texto: una tarjeta o unas opciones sueltas cambiarían su sentido.
		$numbered = true === ( $capabilities['formats']['numbered_text']['allowed'] ?? false ) && array() !== $message->wire_replies();
		$body     = $numbered ? $this->numbered( $message ) : $message->to_text();
		$limits   = $capabilities['formats']['numbered_text']['limits'] ?? array();
		if ( ( isset( $limits['max_chars'] ) && mb_strlen( $body, 'UTF-8' ) > $limits['max_chars'] ) || ( isset( $limits['max_bytes'] ) && strlen( $body ) > $limits['max_bytes'] ) ) {
			throw new InvalidArgumentException( 'channel_limit' );
		}
		return array(
			'kind'     => 'text',
			'messages' => array(
				array(
					'type' => 'text',
					'body' => $body,
				),
			),
			'degraded' => $degraded,
		);
	}

	/**
	 * Texto con las opciones numeradas. La respuesta de la clienta entra por el flujo normal: no es un botón.
	 *
	 * @param RichMessage $message Mensaje.
	 */
	private function numbered( RichMessage $message ): string {
		$lines = array( $message->text );
		if ( null !== $message->card ) {
			$lines[] = $message->card['name'] . ' — ' . $message->status_label();
			$lines[] = $message->card['url'];
		}
		$lines[] = 'Opciones:';
		foreach ( array_values( $message->wire_replies() ) as $index => $reply ) {
			$lines[] = ( $index + 1 ) . '. ' . $reply['title'];
		}
		$lines[] = 'Escríbenos el número o el nombre de la opción que prefieras.';
		return implode( "\n", $lines );
	}

	/**
	 * Texto equivalente.
	 *
	 * @param RichMessage $message Mensaje.
	 * @return array{kind:string,messages:list<array<string,mixed>>}
	 */
	private function text( RichMessage $message ): array {
		return array(
			'kind'     => 'text',
			'messages' => array(
				array(
					'type' => 'text',
					'body' => $message->to_text(),
				),
			),
		);
	}

	/**
	 * Carga interactiva de WhatsApp: botones de respuesta con cabecera de imagen, o enlace si no hay botones.
	 *
	 * @param RichMessage $message Mensaje.
	 * @return array{kind:string,messages:list<array<string,mixed>>}
	 * @throws InvalidArgumentException Con `channel_limit` si el cuerpo no cabe.
	 */
	private function whatsapp( RichMessage $message ): array {
		$card    = $message->card;
		$replies = $message->wire_replies();
		$link    = null !== $card && $card['available'];
		if ( array() === $replies && ! $link ) {
			return $this->text( $message );
		}
		$body = $message->text;
		if ( null !== $card ) {
			$body .= "\n\n" . $card['name'] . ' — ' . $message->status_label() . "\n" . $card['url'];
		}
		if ( mb_strlen( $body, 'UTF-8' ) > self::WA_BODY ) {
			throw new InvalidArgumentException( 'channel_limit' );
		}
		$interactive = array(
			'type' => array() === $replies ? 'cta_url' : 'button',
			'body' => array( 'text' => $body ),
		);
		if ( null !== $card && null !== $card['image'] ) {
			$interactive['header'] = array(
				'type'  => 'image',
				'image' => array( 'link' => $card['image'] ),
			);
		}
		if ( array() === $replies && null !== $card ) {
			$interactive['action'] = array(
				'name'       => 'cta_url',
				'parameters' => array(
					'display_text' => self::LINK_TEXT,
					'url'          => $card['url'],
				),
			);
		} else {
			$buttons = array();
			foreach ( $replies as $reply ) {
				$buttons[] = array(
					'type'  => 'reply',
					'reply' => $reply,
				);
			}
			$interactive['action'] = array( 'buttons' => $buttons );
		}
		return array(
			'kind'     => 'interactive',
			'messages' => array(
				array(
					'type'        => 'interactive',
					'interactive' => $interactive,
				),
			),
		);
	}

	/**
	 * Instagram: la pregunta va en su propio texto y la tarjeta es una plantilla genérica con respuestas rápidas.
	 *
	 * @param RichMessage $message Mensaje.
	 * @return array{kind:string,messages:list<array<string,mixed>>}
	 * @throws InvalidArgumentException Con `channel_limit` si el título o subtítulo no caben.
	 */
	private function instagram( RichMessage $message ): array {
		$card  = $message->card;
		$quick = array();
		foreach ( $message->wire_replies() as $reply ) {
			$quick[] = array(
				'content_type' => 'text',
				'title'        => $reply['title'],
				'payload'      => $reply['id'],
			);
		}
		if ( null === $card && array() === $quick ) {
			return $this->text( $message );
		}
		$messages = array();
		if ( null === $card ) {
			$messages[] = array(
				'message' => array(
					'text'          => $message->text,
					'quick_replies' => $quick,
				),
			);
			return array(
				'kind'     => 'interactive',
				'messages' => $messages,
			);
		}
		$subtitle = $message->status_label();
		if ( mb_strlen( $card['name'], 'UTF-8' ) > self::IG_FIELD || mb_strlen( $subtitle, 'UTF-8' ) > self::IG_FIELD ) {
			throw new InvalidArgumentException( 'channel_limit' );
		}
		$element = array(
			'title'          => $card['name'],
			'subtitle'       => $subtitle,
			'default_action' => array(
				'type' => 'web_url',
				'url'  => $card['url'],
			),
		);
		if ( null !== $card['image'] ) {
			$element['image_url'] = $card['image'];
		}
		if ( $card['available'] ) {
			$element['buttons'] = array(
				array(
					'type'  => 'web_url',
					'url'   => $card['url'],
					'title' => self::LINK_TEXT,
				),
			);
		}
		$attachment = array(
			'attachment' => array(
				'type'    => 'template',
				'payload' => array(
					'template_type' => 'generic',
					'elements'      => array( $element ),
				),
			),
		);
		if ( array() !== $quick ) {
			$attachment['quick_replies'] = $quick;
		}
		return array(
			'kind'     => 'interactive',
			'messages' => array(
				array( 'message' => array( 'text' => $message->text ) ),
				array( 'message' => $attachment ),
			),
		);
	}

	/**
	 * Carga para el widget web. `text` es el equivalente completo para un widget sin `widget-cards.js`.
	 *
	 * @param RichMessage $message Mensaje.
	 * @return array{kind:string,messages:list<array<string,mixed>>}
	 */
	private function web( RichMessage $message ): array {
		$card = null;
		if ( null !== $message->card ) {
			$card = array(
				'name'      => $message->card['name'],
				'price'     => $message->card['available'] ? $message->card['price'] : null,
				'available' => $message->card['available'],
				'url'       => $message->card['url'],
				'image'     => $message->card['image'],
			);
		}
		return array(
			'kind'     => 'web',
			'messages' => array(
				array(
					'type'     => 'rich',
					'text'     => $message->to_text(),
					'question' => $message->text,
					'card'     => $card,
					'replies'  => $message->wire_replies(),
				),
			),
		);
	}
}

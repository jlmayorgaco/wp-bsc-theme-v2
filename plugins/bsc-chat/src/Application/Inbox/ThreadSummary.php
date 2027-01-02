<?php
/**
 * Resumen de tres líneas de un hilo en espera.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\NativeEcho;

/** Arma el resumen con reglas y datos del hilo, sin modelo ni notas privadas. */
final class ThreadSummary {
	private const LIMIT      = 160;
	private const PREFIX     = 'Sugerencia: ';
	private const SUGGESTION = 'assistant_suggestion';

	/**
	 * Resume qué pidió, qué se le ofreció y por qué espera.
	 *
	 * @param Conversation       $thread   Hilo visible para la asesora.
	 * @param array<int,Message> $messages Mensajes del hilo en orden.
	 * @return array<string,?string> Claves requested, offered, waiting y suggestion.
	 */
	public function build( Conversation $thread, array $messages ): array {
		$requested  = null;
		$offered    = null;
		$suggestion = null;
		$last_ask   = 0;
		$last_out   = 0;
		foreach ( $messages as $message ) {
			if ( 'customer' === $message->author && ! $message->is_internal() ) {
				$requested = $message;
				$last_ask  = $message->sequence_no;
			} elseif ( ! $message->is_internal() && in_array( $message->author, array( 'bot', 'agent' ), true ) ) {
				$offered  = $message;
				$last_out = $message->sequence_no;
			} elseif ( 'system' === $message->author && 'event' === $message->kind && str_starts_with( $message->body, self::PREFIX ) && ( null === $suggestion || $message->sequence_no > $suggestion->sequence_no ) ) {
				$suggestion = $message;
			}
		}
		// Vale mientras el hilo espera por ella o lo atiende una asesora, si es posterior a la última petición
		// y nadie respondió en público después. Una nota privada posterior no la invalida.
		$text   = null;
		$usable = ConversationState::Human === $thread->state || ( ConversationState::Waiting === $thread->state && self::SUGGESTION === $thread->reason );
		if ( null !== $suggestion && $usable && $suggestion->sequence_no > $last_ask && $suggestion->sequence_no > $last_out ) {
			$text = substr( $suggestion->body, strlen( self::PREFIX ) );
			$text = '' === trim( $text ) ? null : $text;
		}
		return array(
			'requested'  => null === $requested ? 'Aún no hay mensaje de la clienta.' : $this->short( $requested->body ),
			'offered'    => null === $offered ? 'Aún no se le ha ofrecido nada.' : $this->short( $offered->body ),
			'waiting'    => ConversationState::Human === $thread->state ? $this->taken_reason( null !== $suggestion ) : $this->reason( $thread->reason ),
			'suggestion' => $text,
		);
	}

	/**
	 * Motivo legible; un motivo propio de la asesora ya es visible en el hilo.
	 *
	 * @param string|null $reason Motivo guardado.
	 */
	private function reason( ?string $reason ): string {
		return match ( $reason ) {
			self::SUGGESTION                      => 'El asistente dejó una sugerencia para que la revises.',
			'action_or_classification_unavailable' => 'El asistente no pudo resolver la consulta.',
			NativeEcho::NATIVE                    => 'Alguien respondió desde la aplicación del canal. El asistente se detuvo.',
			NativeEcho::UNVERIFIED                => 'Llegó una respuesta del canal sin confirmar como propia. El asistente se detuvo.',
			null, ''                              => 'Espera a una asesora.',
			default                               => $this->short( $reason ),
		};
	}

	/**
	 * Motivo de una espera ya tomada, deducido de los mensajes de sistema.
	 *
	 * @param bool $had_suggestion Si el asistente dejó una sugerencia.
	 */
	private function taken_reason( bool $had_suggestion ): string {
		return $had_suggestion ? $this->reason( self::SUGGESTION ) : 'Una asesora atiende este chat.';
	}

	/**
	 * Compacta espacios y acorta el texto.
	 *
	 * @param string $text Texto original.
	 */
	private function short( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_strlen( $text ) > self::LIMIT ? mb_substr( $text, 0, self::LIMIT - 1 ) . '…' : $text;
	}
}

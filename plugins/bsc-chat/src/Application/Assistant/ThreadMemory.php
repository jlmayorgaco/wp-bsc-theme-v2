<?php
/**
 * Memoria del hilo para el turno del asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Assistant\SaleState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\ConversationStore;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Arma el contexto con los últimos turnos minimizados y el estado de la venta.
 *
 * Solo entran mensajes de texto que la clienta vio (suyos, o del bot o del
 * equipo ya enviados, entregados o leídos). Notas, eventos, mensajes de sistema
 * y borradores nunca entran. Los turnos de tema sensible se excluyen. El
 * estado se deriva de la ventana leída, de modo que sobrevive al recorte del
 * historial enviado.
 */
final class ThreadMemory {
	/** Turnos previos máximos que viajan al proveedor. */
	public const MAX_TURNS = 6;
	/** Caracteres máximos de cada turno previo. */
	public const MAX_TURN_CHARS = 160;
	/** Bytes máximos del mensaje actual dentro del contexto. */
	public const MAX_CURRENT_BYTES = 240;
	/**
	 * Ventana fija de mensajes, contada desde el último del hilo, que se lee por turno.
	 *
	 * Cubre los turnos que viajan y el estado de la venta. Debe ser menor que el
	 * tope de lectura del almacén (100), porque este devuelve los más antiguos
	 * posteriores al cursor y una ventana mayor dejaría fuera los más recientes.
	 */
	public const WINDOW = 60;

	/**
	 * Recibe la lectura del hilo y el minimizador.
	 *
	 * @param ConversationStore $store Lectura del historial.
	 * @param ContextMinimizer  $minimizer Redacción por patrones.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly ContextMinimizer $minimizer
	) {}

	/**
	 * Estado de la venta incluyendo el mensaje actual.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param string $current Entrada agrupada del turno.
	 */
	public function state( string $id, int $team, #[SensitiveParameter] string $current ): SaleState {
		return $this->state_from( $this->visible( $id, $team ), $current );
	}

	/**
	 * Contexto con estado, historial minimizado y mensaje actual.
	 *
	 * @param string $id Hilo verificado.
	 * @param int    $team Equipo verificado.
	 * @param string $current Entrada agrupada del turno.
	 * @throws InvalidArgumentException Si no queda texto seguro del mensaje actual o su tema es sensible.
	 */
	public function context( string $id, int $team, #[SensitiveParameter] string $current ): SafeContext {
		if ( $this->minimizer->is_sensitive( $current ) ) {
			throw new InvalidArgumentException( 'history_context_sensitive' );
		}
		$now = $this->truncate( $this->minimizer->minimize( $current ), self::MAX_CURRENT_BYTES );
		if ( ! $this->minimizer->has_content( $now ) ) {
			throw new InvalidArgumentException( 'history_context_empty' );
		}
		// Una sola lectura del hilo por turno.
		$visible = $this->visible( $id, $team );
		$state   = $this->state_from( $visible, $current )->render();
		// El mensaje entrante ya suele estar guardado: no se repite como historial.
		while ( array() !== $visible ) {
			$last = end( $visible );
			if ( 'customer' !== $last->author || ! str_contains( $current, $last->body ) ) {
				break;
			}
			array_pop( $visible );
		}
		$turns = array();
		foreach ( $visible as $message ) {
			if ( $this->minimizer->is_sensitive( $message->body ) ) {
				continue;
			}
			$text = trim( $this->first_chars( $this->minimizer->minimize( $message->body ), self::MAX_TURN_CHARS ) );
			if ( $this->minimizer->has_content( $text ) ) {
				$turns[] = ( 'customer' === $message->author ? 'C: ' : 'A: ' ) . $text;
			}
		}
		$turns = array_slice( $turns, -self::MAX_TURNS );
		// Se descartan primero los turnos más antiguos hasta que el conjunto cabe.
		while ( true ) {
			$text = $this->compose( $state, $turns, $now );
			if ( strlen( $text ) <= SafeContext::MAX_BYTES || array() === $turns ) {
				break;
			}
			array_shift( $turns );
		}
		try {
			return new SafeContext( $text );
		} catch ( InvalidArgumentException $error ) {
			// Una combinación de turnos formó un patrón privado: se envía sin historial.
			unset( $error );
			return new SafeContext( $this->compose( $state, array(), $now ) );
		}
	}

	/**
	 * Estado de la venta a partir de los mensajes ya leídos.
	 *
	 * @param Message[] $visible Mensajes visibles, del más antiguo al más reciente.
	 * @param string    $current Entrada del turno.
	 */
	private function state_from( array $visible, #[SensitiveParameter] string $current ): SaleState {
		$state = SaleState::empty();
		foreach ( $visible as $message ) {
			if ( 'customer' === $message->author ) {
				$state = $state->observe( $message->body );
			}
		}
		$last = end( $visible );
		return false !== $last && 'customer' === $last->author && str_contains( $current, $last->body ) ? $state : $state->observe( $current );
	}

	/**
	 * Une las partes del contexto.
	 *
	 * @param string   $state Línea de estado, posiblemente vacía.
	 * @param string[] $turns Turnos ya minimizados.
	 * @param string   $now Mensaje actual minimizado.
	 */
	private function compose( string $state, array $turns, string $now ): string {
		$lines = array();
		if ( '' !== $state ) {
			$lines[] = 'Estado: ' . $state;
		}
		return implode( "\n", array_merge( $lines, $turns, array( 'Actual: ' . $now ) ) );
	}

	/**
	 * Mensajes visibles para la clienta dentro de la ventana, de más antiguo a más reciente.
	 *
	 * Solo entregas que la clienta vio: lo suyo, y lo enviado, entregado o leído.
	 * Borradores, pendientes, fallidos, cancelados e inciertos no entran.
	 *
	 * @param string $id Hilo.
	 * @param int    $team Equipo.
	 * @return list<Message>
	 */
	private function visible( string $id, int $team ): array {
		$thread = $this->store->get( $id, $team );
		if ( null === $thread ) {
			return array();
		}
		$seen = array( Delivery::Received, Delivery::Sent, Delivery::Delivered, Delivery::Read );
		return array_values(
			array_filter(
				self::without_checkout( $this->store->messages( $id, $team, max( 0, $thread->sequence_no - self::WINDOW ) ) ),
				static fn( Message $m ): bool => 'system' !== $m->author && 'text' === $m->kind && in_array( $m->delivery, $seen, true )
			)
		);
	}

	/** No trasladar nombres, direcciones ni respuestas de facturación al modelo. */
	public static function without_checkout( array $messages ): array {
		$result = array();
		$private = false;
		$prompt = false;
		foreach ( $messages as $message ) {
			if ( str_contains( $message->body, 'action=bsc_routine' ) ) {
				$result = array();
				continue;
			}
			if ( 'customer' === $message->author && filter_var( trim( $message->body ), FILTER_VALIDATE_EMAIL ) ) {
				continue;
			}
			if ( 'system' === $message->author && 'event' === $message->kind && (
				str_starts_with( $message->body, \BSC\Chat\Application\Sales\WhatsAppCheckout::PREFIX ) ||
				str_starts_with( $message->body, \BSC\Chat\Application\Sales\WhatsAppLink::PREFIX )
			) ) {
				// Descartar también el inicio truncado de una captura más larga que la ventana.
				$result = array();
				$private = true;
				$prompt = true;
				continue;
			}
			if ( $private ) {
				if ( in_array( $message->author, array( 'agent', 'bot' ), true ) ) {
					$private = $prompt;
					$prompt = false;
				}
				continue;
			}
			$result[] = $message;
		}
		return $result;
	}

	/**
	 * Primeros caracteres de un texto UTF-8.
	 *
	 * @param string $text Texto válido en UTF-8.
	 * @param int    $chars Máximo de caracteres.
	 */
	private function first_chars( string $text, int $chars ): string {
		return 1 === preg_match( '/^.{0,' . $chars . '}/usD', $text, $found ) ? $found[0] : '';
	}

	/**
	 * Recorta por bytes sin partir un carácter.
	 *
	 * @param string $text Texto depurado.
	 * @param int    $bytes Máximo de bytes.
	 */
	private function truncate( string $text, int $bytes ): string {
		$cut = strlen( $text ) <= $bytes ? $text : substr( $text, 0, $bytes );
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}
		return trim( $cut );
	}
}

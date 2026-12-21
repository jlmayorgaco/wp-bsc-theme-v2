<?php
/**
 * Si se puede escribir ya en el hilo de una espera de taller.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Ports\ChannelPolicy;
use BSC\Chat\Ports\ConversationStore;
use Closure;

/**
 * Aplica la misma política de salida que usa la entrega, con el aviso como servicio pedido por la clienta.
 *
 * - WhatsApp: dentro de las 24 h de su último mensaje, texto libre. Fuera, solo sirve la plantilla `workshop_seat_available`
 *   si la política la tiene aprobada (devuelve `template`); si no, no se escribe y el motivo es `template_not_approved`.
 * - Instagram: solo dentro de su ventana (`window_closed` fuera).
 * - Web: solo con la sesión de la visitante viva (`session_expired`).
 * - Un hilo con una asesora no recibe avisos del bot (`advisor_handling`).
 * Devuelve verdadero, `template` o el motivo, nunca otra cosa.
 */
final class SeatWindow {
	/**
	 * Reúne la política y las lecturas del servidor.
	 *
	 * @param ChannelPolicy     $policy Política de salida compartida con la entrega.
	 * @param ConversationStore $threads Historial.
	 * @param Closure           $identity `fn(string $thread): ?array{channel:string,account:string,sender:string}`.
	 * @param Closure           $events Hechos recibidos del hilo para la ventana: `fn(string $thread): list<array<string,mixed>>`.
	 * @param Closure           $web_alive `fn(string $sender): bool` sesión de la visitante viva.
	 * @param int               $team Equipo.
	 */
	public function __construct(
		private readonly ChannelPolicy $policy,
		private readonly ConversationStore $threads,
		private readonly Closure $identity,
		private readonly Closure $events,
		private readonly Closure $web_alive,
		private readonly int $team
	) {}

	/**
	 * Decide para el hilo.
	 *
	 * @param string $channel Canal de la espera.
	 * @param string $thread Hilo.
	 * @param int    $team Equipo de la espera.
	 * @return bool|string Verdadero, `template` (solo WhatsApp fuera de ventana) o el motivo.
	 */
	public function __invoke( string $channel, string $thread, int $team ): bool|string {
		$who  = ( $this->identity )( $thread );
		$read = null === $who ? null : $this->threads->get( $thread, $this->team );
		if ( ! is_array( $who ) || null === $read || $team !== $this->team || $who['channel'] !== $channel ) {
			return 'identity_unknown';
		}
		if ( ConversationState::Bot !== $read->state ) {
			return 'advisor_handling';
		}
		if ( 'web' === $channel ) {
			return true === ( $this->web_alive )( $who['sender'] ) ? true : 'session_expired';
		}
		$decision = $this->policy->decide(
			$channel,
			$who['account'],
			$who['sender'],
			'service',
			null,
			array(
				'channel' => $channel,
				'account' => $who['account'],
				'sender'  => $who['sender'],
				'purpose' => 'service',
				'human'   => false,
				'granted' => true,
			),
			( $this->events )( $thread )
		);
		if ( true === $decision['allowed'] ) {
			return true;
		}
		if ( 'window_closed' === $decision['reason'] ) {
			if ( 'whatsapp' !== $channel ) {
				return 'window_closed';
			}
			$by_template = $this->policy->decide(
				$channel,
				$who['account'],
				$who['sender'],
				SeatTemplate::PURPOSE,
				SeatTemplate::NAME,
				array(
					'channel' => $channel,
					'account' => $who['account'],
					'sender'  => $who['sender'],
					'purpose' => SeatTemplate::PURPOSE,
					'human'   => false,
					'granted' => true,
				),
				array()
			);
			return true === $by_template['allowed'] ? 'template' : 'template_not_approved';
		}
		return 1 === preg_match( '/^[a-z_]{3,40}$/D', $decision['reason'] ) ? $decision['reason'] : 'channel_closed';
	}
}

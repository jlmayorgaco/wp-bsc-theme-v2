<?php
/**
 * Estado de la ventana de 24 horas de un hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Ports\ChannelPolicy;
use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Calcula cuánto falta para el cierre y qué se podrá enviar después.
 *
 * El canal web no tiene ventana de 24 horas ni plantillas: eso es de Meta. Mientras la visitante conserve su sesión
 * se le puede escribir con texto libre, y el servidor lo hace cumplir al publicar la respuesta (`WebChannel::send`
 * falla si la sesión caducó o se revocó). Por eso aquí el estado es `none` (sin ventana) y `can_send` es `text`.
 */
final class WindowStatus {
	private const CLOSING_SECONDS = 7200;
	private const FORMAT          = 'Y-m-d\TH:i:s\Z';

	/**
	 * Recibe la política de salida, que también aporta la duración, y el reloj.
	 *
	 * @param ChannelPolicy $policy Política de META06: decide y expone la duración.
	 * @param Clock         $clock Reloj UTC.
	 */
	public function __construct( private ChannelPolicy $policy, private Clock $clock ) {}

	/**
	 * Estado listo para la bandeja. El estado y el envío posible salen siempre de la política.
	 *
	 * @param string                 $channel Canal del hilo: whatsapp, instagram o web. Se normaliza a minúsculas.
	 * @param string                 $account Cuenta empresarial.
	 * @param string                 $sender Remitente opaco.
	 * @param DateTimeImmutable|null $last_inbound Último mensaje válido de la clienta.
	 * @param DateTimeImmutable|null $comment_at Último comentario pendiente.
	 * @param bool                   $human Permite aplicar las excepciones de atención humana.
	 * @return array{channel:string,state:string,can_send:string,closes_at:?string,seconds_left:?int,reason:string}
	 * @throws InvalidArgumentException Si el canal no existe.
	 */
	public function for_thread( string $channel, string $account, string $sender, ?DateTimeImmutable $last_inbound, ?DateTimeImmutable $comment_at = null, bool $human = true ): array {
		$channel = strtolower( trim( $channel ) );
		if ( 'web' === $channel ) {
			return $this->build( $channel, 'none', 'text', null, null, 'no_window' );
		}
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_channel' );
		}
		$last   = $last_inbound?->setTimezone( new DateTimeZone( 'UTC' ) );
		$events = array();
		if ( null !== $last ) {
			$events[] = array(
				'event'   => new InboundEvent( $channel, $account, $sender, 'window-status', 'window-status', $last ),
				'kind'    => 'message.text',
				'echo'    => false,
				'private' => true,
			);
		}
		// CAN02: el último comentario sin responder habilita, solo a una persona, una respuesta privada.
		if ( $human && null !== $comment_at ) {
			$events[] = array(
				'event'   => new InboundEvent( $channel, $account, $sender, 'window-status-comment', 'window-status-comment', $comment_at->setTimezone( new DateTimeZone( 'UTC' ) ) ),
				'kind'    => 'comment',
				'echo'    => false,
				'private' => true,
			);
		}
		// El permiso no cambia la ventana: se consulta con un permiso de servicio vigente y sin plantilla.
		$grant    = array(
			'channel' => $channel,
			'account' => $account,
			'sender'  => $sender,
			'purpose' => 'service',
			'granted' => true,
			'human'   => $human,
		);
		$decision = $this->policy->decide( $channel, $account, $sender, 'service', null, $grant, $events );
		if ( 'unknown_policy' === $decision['reason'] ) {
			return $this->build( $channel, 'closed', 'none', null, 0, 'unknown_policy' );
		}
		// La duración solo sirve para mostrar el cierre y la cuenta atrás.
		$seconds = $this->policy->window_seconds( $channel, $account );
		$close   = null !== $last && null !== $seconds ? $last->modify( '+' . $seconds . ' seconds' ) : null;
		$closes  = null === $close ? null : $close->format( self::FORMAT );
		if ( ! $decision['allowed'] ) {
			return $this->build( $channel, 'closed', 'whatsapp' === $channel ? 'template' : 'none', $closes, 0, $decision['reason'] );
		}
		if ( in_array( $decision['reason'], array( 'human_agent', 'private_reply' ), true ) ) {
			// Plazo ampliado de una persona: no hay cuenta atrás de 24 h que mostrar.
			return $this->build( $channel, 'open', 'text', null, null, $decision['reason'] );
		}
		$left  = null === $close ? null : max( 0, $close->getTimestamp() - $this->clock->now()->getTimestamp() );
		$state = null !== $left && $left <= self::CLOSING_SECONDS ? 'closing' : 'open';
		return $this->build( $channel, $state, 'text', $closes, $left, $decision['reason'] );
	}

	/**
	 * SEC03: forma pública del estado para la bandeja. Qué se puede enviar lo decide siempre el servidor.
	 *
	 * - `open`: se puede escribir texto libre (incluye el cierre próximo y el canal web, que no tiene ventana: `until` es null).
	 * - `closed`: la política no admite texto libre (en WhatsApp haría falta una plantilla aprobada; en Instagram, esperar a la clienta).
	 * - `unknown`: no se pudo calcular (sin estado, política ausente o canal inválido). Se trata como cerrada para el texto libre.
	 *
	 * @param array{channel:string,state:string,can_send:string,closes_at:?string,seconds_left:?int,reason:string}|null $status Resultado de for_thread, o null si no se pudo calcular.
	 * @return array{state:string,until:?string,can_send:string,reason:string}
	 */
	public static function public_view( ?array $status ): array {
		if ( null === $status || 'unknown_policy' === ( $status['reason'] ?? '' ) ) {
			return array(
				'state'    => 'unknown',
				'until'    => null,
				'can_send' => 'none',
				'reason'   => 'unknown',
			);
		}
		$state = in_array( $status['state'] ?? '', array( 'open', 'closing', 'none' ), true ) && 'text' === ( $status['can_send'] ?? '' ) ? 'open' : 'closed';
		return array(
			'state'    => $state,
			'until'    => $status['closes_at'] ?? null,
			'can_send' => 'open' === $state ? 'text' : (string) ( $status['can_send'] ?? 'none' ),
			'reason'   => (string) ( $status['reason'] ?? '' ),
		);
	}

	/**
	 * Forma única de salida.
	 *
	 * @param string      $channel Canal.
	 * @param string      $state open, closing, closed o none.
	 * @param string      $can_send text, template o none.
	 * @param string|null $closes_at Cierre en UTC.
	 * @param int|null    $seconds_left Segundos restantes.
	 * @param string      $reason Motivo de la política.
	 * @return array{channel:string,state:string,can_send:string,closes_at:?string,seconds_left:?int,reason:string}
	 */
	private function build( string $channel, string $state, string $can_send, ?string $closes_at, ?int $seconds_left, string $reason ): array {
		return array(
			'channel'      => $channel,
			'state'        => $state,
			'can_send'     => $can_send,
			'closes_at'    => $closes_at,
			'seconds_left' => $seconds_left,
			'reason'       => $reason,
		);
	}
}

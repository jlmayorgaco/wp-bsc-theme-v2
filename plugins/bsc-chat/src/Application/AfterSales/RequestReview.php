<?php
/**
 * Solicitud voluntaria de reseña tras una recepción confirmada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Ports\Clock;
use Closure;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Ofrece, una sola vez por pedido, contar cómo le fue. La reseña es voluntaria y nunca se pide con un caso abierto.
 *
 * Reglas:
 * - Apagado por defecto. Solo con la entrega confirmada y pasados los días que la tienda configuró (1 a 60), y no después de
 *   `EXPIRES_DAYS`. Las mismas revisiones de la guía (`OfferGuide::screen`): titularidad, devolución, caso abierto, baja y permiso.
 * - Sin incentivos ni presión: el texto sale de `care.md` y la prueba comprueba que no ofrece nada a cambio ni insiste.
 * - Un solo acceso a la evaluación por pedido, aunque tenga varias referencias: el enlace sale una vez, cuando la clienta elige
 *   «Dejar reseña». Un pedido sin enlace no se ofrece: no se promete un acceso que no existe.
 * - Opinión privada y contenido publicable van separados. «Opinar en privado» guarda el texto como nota interna del equipo y nunca
 *   lo publica; solo la reseña que la clienta escribe en la tienda por el enlace puede publicarse.
 * - Un rechazo («No, gracias») termina todo el seguimiento del pedido: no hay otra solicitud ni una guía pendiente.
 * - Un texto que cuenta una reacción inesperada, también dentro de una opinión privada, no se archiva: cancela el seguimiento, pausa
 *   las promociones y pasa a una asesora (`OfferGuide::record_reaction`). No se hacen preguntas clínicas.
 * - Cada paso es una escritura condicional: una respuesta repetida, o en dos procesos, produce un solo efecto.
 *
 * Cierres propios, además de los de `OfferGuide`:
 * - `review_days(): ?int` días tras la confirmación en que se ofrece, o null si la tienda no lo activó.
 * - `review_url( int $order_id, array $order ): ?string` enlace https único de evaluación del pedido, sin datos personales.
 * - `keep( int $order_id, string $thread_id, string $text ): bool` guarda la opinión privada como nota interna. Nunca publica.
 */
final class RequestReview {
	public const CHOICE_PUBLIC  = 'public';
	public const CHOICE_PRIVATE = 'private';
	public const CHOICE_NO      = 'no';

	/** Días máximos tras la confirmación en que todavía se ofrece. */
	public const EXPIRES_DAYS = 90;
	/** Largo máximo de la opinión privada. */
	public const MAX_PRIVATE = 2000;

	private const NO_HOST = 'bsc.invalid';

	/**
	 * Tokens de los envíos reservados por este proceso, por pedido.
	 *
	 * @var array<int,string>
	 */
	private array $held = array();

	/**
	 * Reúne la guía (revisiones y textos), el reloj y los cierres propios.
	 *
	 * @param OfferGuide $guide Revisiones comunes, textos y cancelación.
	 * @param Clock      $clock Reloj.
	 * @param Closure    $read Estado de los pasos del pedido (el de `OfferGuide`).
	 * @param Closure    $move Cambio condicional de estado (el de `OfferGuide`).
	 * @param Closure    $review_days Días tras la confirmación.
	 * @param Closure    $review_url Enlace único de evaluación.
	 * @param Closure    $keep Nota interna de la opinión privada.
	 */
	public function __construct(
		private readonly OfferGuide $guide,
		private readonly Clock $clock,
		private readonly Closure $read,
		private readonly Closure $move,
		private readonly Closure $review_days,
		private readonly Closure $review_url,
		private readonly Closure $keep
	) {}

	/**
	 * Pregunta con sus tres respuestas rápidas. Un identificador de botón solo vale para este pedido.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto de la pregunta.
	 * @throws InvalidArgumentException Si no cumple los límites de `RichMessage`.
	 */
	public static function question( int $order_id, string $text ): RichMessage {
		return RichMessage::build(
			'rev-' . $order_id,
			$text,
			null,
			array(
				array(
					'key'   => self::CHOICE_PUBLIC,
					'title' => 'Dejar reseña',
				),
				array(
					'key'   => self::CHOICE_PRIVATE,
					'title' => 'Opinar en privado',
				),
				array(
					'key'   => self::CHOICE_NO,
					'title' => 'No, gracias',
				),
			),
			array( self::NO_HOST )
		);
	}

	/**
	 * Interpreta lo que la clienta escribió en vez de pulsar un botón. Solo «1», «2», «3» y frases claras; todo lo demás es null.
	 *
	 * @param string $text Texto recibido.
	 * @return string|null `public`, `private`, `no` o null.
	 */
	public static function interpret( string $text ): ?string {
		$t = OfferGuide::fold( $text );
		if ( '' === $t || mb_strlen( $t, 'UTF-8' ) > 60 ) {
			return null;
		}
		return match ( true ) {
			1 === preg_match( '/^(1|dejar resena|resena|quiero dejar (una )?resena|publica)$/D', $t )        => self::CHOICE_PUBLIC,
			1 === preg_match( '/^(2|opinar en privado|privado|en privado|opinion privada)$/D', $t )          => self::CHOICE_PRIVATE,
			1 === preg_match( '/^(3|no|no gracias|no quiero|no deseo|no por favor|ya no|no me interesa)$/D', $t ) => self::CHOICE_NO,
			default                                                                                         => null,
		};
	}

	/**
	 * Valida el enlace único de evaluación: https, sin espacios, sin datos personales y de tamaño razonable.
	 *
	 * @param mixed $url Valor que devolvió el cierre.
	 */
	public static function valid_url( mixed $url ): bool {
		return is_string( $url ) && strlen( $url ) <= 300 && 1 === preg_match( '#^https://[a-z0-9.-]+\.[a-z]{2,}(?:/[^\s<>"\'@]*)?$#iD', $url );
	}

	/**
	 * Prepara la solicitud y reserva su envío. No escribe a la clienta.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed> `send` (con `message`, `text`, `order_id`, `thread_id`, `token`) o una parada con su `reason`.
	 */
	public function before_send( int $order_id ): array {
		$first = $this->evaluate( $order_id );
		if ( 'send' !== $first['status'] ) {
			return $this->guide->persist( $order_id, $first );
		}
		$thread = (string) $first['thread_id'];
		try {
			if ( true !== ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, null, OfferGuide::RESERVED, $thread ) ) {
				return OfferGuide::stop( 'skip', 'in_progress' );
			}
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'reserve_failed' );
		}
		$token                   = bin2hex( random_bytes( 8 ) );
		$this->held[ $order_id ] = $token;
		$again                   = $this->evaluate( $order_id, true );
		if ( 'send' !== $again['status'] ) {
			unset( $this->held[ $order_id ] );
			try {
				$permanent = OfferGuide::permanent( (string) $again['reason'] );
				( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::RESERVED, $permanent ? OfferGuide::CANCELLED : null, $thread );
				if ( $permanent ) {
					$this->guide->cancel_all( $order_id, $thread );
				}
			} catch ( Throwable ) {
				unset( $this->held[ $order_id ] );
			}
			return $again;
		}
		$again['token'] = $token;
		return $again;
	}

	/**
	 * Cierra el paso con el resultado del envío.
	 *
	 * @param array<string,mixed> $result Resultado de `before_send()` o de una respuesta.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		$order_id = (int) ( $result['order_id'] ?? 0 );
		$token    = $result['token'] ?? null;
		$settle   = $result['settle'] ?? null;
		if ( 'send' !== ( $result['status'] ?? null ) || OfferGuide::STEP_REVIEW !== ( $result['step'] ?? null ) || ! is_string( $token ) || ( $this->held[ $order_id ] ?? null ) !== $token || ! is_array( $settle ) ) {
			return 'not_held';
		}
		unset( $this->held[ $order_id ] );
		$thread = (string) $result['thread_id'];
		try {
			if ( 'sent' === $outcome ) {
				if ( null === $settle['sent'] ) {
					return 'sent';
				}
				return true === ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, $settle['from'], $settle['sent'], $thread ) ? 'sent' : 'not_held';
			}
			if ( 'failed' === $outcome || 'aborted' === $outcome ) {
				if ( null === $settle['from'] ) {
					return 'released';
				}
				return true === ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, $settle['from'], $settle['failed'], $thread ) ? 'released' : 'not_held';
			}
		} catch ( Throwable ) {
			return 'reconcile';
		}
		return 'reconcile';
	}

	/**
	 * Pulsación de una de las tres opciones.
	 *
	 * @param int    $order_id Pedido al que dice responder el botón.
	 * @param string $wire_id Identificador del botón recibido del canal.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return array<string,mixed> `send` con el `text` de la respuesta, o una parada.
	 */
	public function reply( int $order_id, string $wire_id, string $thread_id ): array {
		try {
			$choice = self::question( max( 1, $order_id ), '-' )->resolve( $wire_id );
		} catch ( InvalidArgumentException ) {
			$choice = null;
		}
		if ( null === $choice || $order_id < 1 ) {
			return OfferGuide::stop( 'skip', 'invalid' );
		}
		return $this->choose( $order_id, $choice, $thread_id );
	}

	/**
	 * Texto libre de la clienta cuando hay una solicitud abierta. Una reacción inesperada va a una asesora; lo que no se entiende no
	 * cambia nada.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto recibido.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return array<string,mixed>
	 */
	public function reply_text( int $order_id, string $text, string $thread_id ): array {
		if ( OfferGuide::is_reaction( $text ) ) {
			return $this->guide->record_reaction( $order_id, $thread_id );
		}
		$states = $this->states( $order_id );
		if ( OfferGuide::PRIVATE_OPEN === ( $states[ OfferGuide::STEP_REVIEW ]['state'] ?? null ) ) {
			return $this->private_text( $order_id, $text, $thread_id );
		}
		$choice = self::interpret( $text );
		return null === $choice ? OfferGuide::stop( 'skip', 'unclear' ) : $this->choose( $order_id, $choice, $thread_id );
	}

	/**
	 * Opinión privada: se guarda como nota interna del equipo y nunca se publica.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Lo que escribió la clienta.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return array<string,mixed> `send` con el agradecimiento, o una parada.
	 */
	public function private_text( int $order_id, string $text, string $thread_id ): array {
		if ( OfferGuide::is_reaction( $text ) ) {
			return $this->guide->record_reaction( $order_id, $thread_id );
		}
		$gate = $this->gate( $order_id, $thread_id, OfferGuide::PRIVATE_OPEN );
		if ( 'ok' !== $gate['status'] ) {
			return $gate;
		}
		$clean = trim( $text );
		if ( '' === $clean || mb_strlen( $clean, 'UTF-8' ) > self::MAX_PRIVATE || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $clean ) || 1 !== preg_match( '//u', $clean ) ) {
			return OfferGuide::stop( 'skip', 'invalid_text' );
		}
		try {
			if ( true !== ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::PRIVATE_OPEN, OfferGuide::DONE, $thread_id ) ) {
				return OfferGuide::stop( 'skip', 'duplicate' );
			}
			if ( true !== ( $this->keep )( $order_id, $thread_id, $clean ) ) {
				( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::DONE, OfferGuide::PRIVATE_OPEN, $thread_id );
				return OfferGuide::stop( 'error', 'keep_failed' );
			}
			return $this->reply_result( $order_id, $thread_id, $gate, 'review_thanks', array() );
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'keep_failed' );
		}
	}

	/**
	 * Aplica la elección de la clienta.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $choice `public`, `private` o `no`.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return array<string,mixed>
	 */
	private function choose( int $order_id, string $choice, string $thread_id ): array {
		$gate = $this->gate( $order_id, $thread_id, OfferGuide::ASKED );
		if ( 'ok' !== $gate['status'] ) {
			return $gate;
		}
		try {
			if ( self::CHOICE_NO === $choice ) {
				if ( true !== ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::ASKED, OfferGuide::DECLINED, $thread_id ) ) {
					return OfferGuide::stop( 'skip', 'duplicate' );
				}
				// Un rechazo termina el seguimiento: lo que no salió (la guía) tampoco sale.
				$this->guide->cancel_all( $order_id, $thread_id );
				return $this->reply_result( $order_id, $thread_id, $gate, 'review_declined', array( 'from' => null ) );
			}
			if ( self::CHOICE_PRIVATE === $choice ) {
				if ( true !== ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::ASKED, OfferGuide::PRIVATE_OPEN, $thread_id ) ) {
					return OfferGuide::stop( 'skip', 'duplicate' );
				}
				return $this->reply_result(
					$order_id,
					$thread_id,
					$gate,
					'review_private',
					array(
						'from'   => OfferGuide::PRIVATE_OPEN,
						'failed' => OfferGuide::ASKED,
					)
				);
			}
			$url = ( $this->review_url )( $order_id, $gate['order'] );
			if ( ! self::valid_url( $url ) ) {
				return OfferGuide::stop( 'skip', 'no_link' );
			}
			if ( true !== ( $this->move )( $order_id, OfferGuide::STEP_REVIEW, OfferGuide::ASKED, OfferGuide::LINKED, $thread_id ) ) {
				return OfferGuide::stop( 'skip', 'duplicate' );
			}
			return $this->reply_result(
				$order_id,
				$thread_id,
				$gate,
				'review_public',
				array(
					'from'   => OfferGuide::LINKED,
					'failed' => OfferGuide::ASKED,
				),
				array( 'url' => (string) $url )
			);
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'reply_failed' );
		}
	}

	/**
	 * Revisa que la respuesta llegue por el hilo con titularidad y a una solicitud que está en el estado esperado.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread_id Hilo por el que llegó.
	 * @param string $expected Estado en que debe estar la solicitud.
	 * @return array<string,mixed> `ok` con `order` y `owner`, o una parada.
	 */
	private function gate( int $order_id, string $thread_id, string $expected ): array {
		$screen = $this->guide->screen( $order_id, false );
		if ( 'ok' !== $screen['status'] ) {
			return $this->guide->persist( $order_id, $screen );
		}
		if ( $screen['owner']['thread_id'] !== $thread_id ) {
			return OfferGuide::stop( 'skip', 'unowned' );
		}
		$row = $this->states( $order_id )[ OfferGuide::STEP_REVIEW ] ?? null;
		if ( null === $row || $row['thread_id'] !== $thread_id || $expected !== $row['state'] ) {
			return OfferGuide::stop( 'skip', 'not_asked' );
		}
		return $screen;
	}

	/**
	 * Arma el resultado de una respuesta con su texto aprobado.
	 *
	 * @param int                  $order_id Pedido.
	 * @param string               $thread_id Hilo.
	 * @param array<string,mixed>  $gate Resultado de `gate()`.
	 * @param string               $section Sección de `care.md`.
	 * @param array<string,mixed>  $settle Cierre del envío.
	 * @param array<string,string> $extra Marcadores propios.
	 * @return array<string,mixed>
	 */
	private function reply_result( int $order_id, string $thread_id, array $gate, string $section, array $settle, array $extra = array() ): array {
		try {
			$text = $this->guide->section( $section, $order_id, $gate['order'], $extra );
		} catch ( InvalidArgumentException | DomainException ) {
			return OfferGuide::stop( 'error', 'copy_failed' );
		}
		$token                   = bin2hex( random_bytes( 8 ) );
		$this->held[ $order_id ] = $token;
		return array(
			'status'    => 'send',
			'step'      => OfferGuide::STEP_REVIEW,
			'text'      => $text,
			'order_id'  => $order_id,
			'thread_id' => $thread_id,
			'team_id'   => (int) $gate['owner']['team_id'],
			'token'     => $token,
			'settle'    => $settle + array(
				'from'   => null,
				'sent'   => null,
				'failed' => null,
			),
		);
	}

	/**
	 * Una sola evaluación de la solicitud, sin escribir.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $mine Si la reserva de la solicitud ya es de este proceso.
	 * @return array<string,mixed>
	 */
	private function evaluate( int $order_id, bool $mine = false ): array {
		$screen = $this->guide->screen( $order_id );
		if ( 'ok' !== $screen['status'] ) {
			return $screen;
		}
		$owner = $screen['owner'];
		try {
			$states = ( $this->read )( $order_id );
			$days   = ( $this->review_days )();
			$url    = ( $this->review_url )( $order_id, $screen['order'] );
		} catch ( Throwable ) {
			return OfferGuide::stop( 'error', 'read_failed' );
		}
		$review = $states[ OfferGuide::STEP_REVIEW ]['state'] ?? null;
		if ( OfferGuide::RESERVED === $review && ! $mine ) {
			return OfferGuide::stop( 'skip', 'in_progress', $owner );
		}
		if ( null !== $review && ! ( $mine && OfferGuide::RESERVED === $review ) ) {
			return OfferGuide::stop( 'skip', OfferGuide::DECLINED === $review ? 'declined' : ( OfferGuide::CANCELLED === $review ? 'cancelled' : 'already_asked' ), $owner );
		}
		if ( OfferGuide::CANCELLED === ( $states[ OfferGuide::STEP_GUIDE ]['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'cancelled', $owner );
		}
		if ( OfferGuide::RESERVED === ( $states[ OfferGuide::STEP_GUIDE ]['state'] ?? null ) ) {
			return OfferGuide::stop( 'skip', 'guide_pending', $owner );
		}
		if ( ! is_int( $days ) || $days < 1 || $days > 60 ) {
			return OfferGuide::stop( 'skip', 'no_schedule', $owner );
		}
		$now = $this->clock->now()->getTimestamp();
		if ( $now < $screen['confirmed_at'] + $days * 86400 ) {
			return OfferGuide::stop( 'skip', 'not_due', $owner );
		}
		if ( $now > $screen['confirmed_at'] + self::EXPIRES_DAYS * 86400 ) {
			return OfferGuide::stop( 'skip', 'expired', $owner );
		}
		if ( ! self::valid_url( $url ) ) {
			return OfferGuide::stop( 'skip', 'no_link', $owner );
		}
		try {
			$message = self::question( $order_id, $this->guide->section( 'review_ask', $order_id, $screen['order'] ) );
		} catch ( InvalidArgumentException | DomainException ) {
			return OfferGuide::stop( 'error', 'copy_failed', $owner );
		}
		return array(
			'status'    => 'send',
			'step'      => OfferGuide::STEP_REVIEW,
			'message'   => $message,
			'text'      => AskAboutDelivery::body( $message ),
			'order_id'  => $order_id,
			'thread_id' => (string) $owner['thread_id'],
			'team_id'   => (int) $owner['team_id'],
			'channel'   => (string) $owner['channel'],
			'settle'    => array(
				'from'   => OfferGuide::RESERVED,
				'sent'   => OfferGuide::ASKED,
				'failed' => null,
			),
		);
	}

	/**
	 * Estado de los pasos, o vacío si no se pudo leer.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,array{state:string,thread_id:string}>
	 */
	private function states( int $order_id ): array {
		try {
			$read = ( $this->read )( $order_id );
		} catch ( Throwable ) {
			return array();
		}
		return is_array( $read ) ? $read : array();
	}
}

<?php
/**
 * Guía de uso por referencia tras una recepción confirmada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * Manda, una sola vez por pedido y solo con la recepción confirmada, los pasos de uso que la ficha de cada referencia aprueba.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no lee ni escribe nada.
 * - Solo con la entrega confirmada (`DeliveryLedger::confirmation`), nunca por la guía, `shipped` o `completed`, y dentro de
 *   `GUIDE_DAYS` desde esa confirmación. Titularidad: solo por el hilo con titularidad del pedido.
 * - Un solo mensaje por pedido con todas las referencias. Cada una dice el paso de rutina y las advertencias aprobadas de su ficha
 *   (`ProductFacts::for_product`), vigentes al enviar. Nada de lo que escribe un modelo entra: el texto sale de `care.md`.
 * - Sin ficha completa de alguna referencia se cancela la propuesta entera (no se manda una guía a medias ni se inventa un paso):
 *   el resultado trae `review = sheet` para que el equipo complete la ficha. No se marca: se reintenta mientras dure la ventana.
 * - Se cancela, y queda marcado para siempre, con una devolución, un caso abierto, una baja o una reacción inesperada. Ante una
 *   reacción se ofrece la revisión de una asesora (`review = advisor`) y las promociones del pedido quedan en pausa.
 * - Verifica, reserva con una escritura condicional y vuelve a verificar con la reserva tomada. El resultado del envío cierra la
 *   reserva: `sent` la consume, `failed` y `aborted` la liberan y `ambiguous` la deja en conciliación (nadie reenvía).
 * - No hace preguntas clínicas ni ofrece nada a cambio: es una guía de servicio, no una promoción.
 *
 * Contratos de los cierres que conecta el módulo (la ficha no permite crear un puerto ni un adaptador):
 * - `lines( int $order_id ): list<array{product_id:int,name:string,returned:bool}>` líneas del pedido.
 * - `sheet( int $product_id ): ?array` forma de `ProductFacts::for_product`, o null si no hay ficha publicada.
 * - `subject_of( int $order_id, array $order, array $owner, int $origin_at ): ?array` el `$subject` de `ContactFacts`.
 * - `read( int $order_id ): array` por paso (`guide`, `review`): `array{state:string,thread_id:string}`.
 * - `move( int $order_id, string $step, ?string $from, ?string $to, string $thread_id ): bool` cambio condicional de estado
 *   (`null` en `$from` es «no hay fila»; `null` en `$to` borra la fila). Verdadero solo si esta llamada lo cambió.
 * - `allows( string $channel, string $thread, int $team ): bool` ventana y permiso del canal en este momento.
 * - `hand_off( string $thread, int $team ): string` pasa el hilo a una asesora (`OpenIssue::hand_off`).
 */
final class OfferGuide {
	public const STEP_GUIDE  = 'guide';
	public const STEP_REVIEW = 'review';

	/** Estados de un paso. */
	public const RESERVED     = 'reserved';
	public const SENT         = 'sent';
	public const ASKED        = 'asked';
	public const LINKED       = 'linked';
	public const PRIVATE_OPEN = 'private';
	public const DONE         = 'done';
	public const DECLINED     = 'declined';
	public const CANCELLED    = 'cancelled';

	/** Días desde la confirmación en que todavía se manda la guía. */
	public const GUIDE_DAYS = 14;
	/** Referencias distintas que caben en una guía. */
	public const MAX_REFERENCES = 5;
	/** Largo máximo del mensaje de la guía. */
	public const MAX_TEXT = 1500;

	private const CHANNEL  = 'whatsapp';
	private const PURPOSE  = 'care';
	private const INACTIVE = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );
	/** Motivos que cancelan para siempre. */
	private const PERMANENT = array( 'returned', 'withdrawn', 'case_open', 'reaction', 'too_many' );
	/** Reacción de la clienta que no se debe tratar como guía ni como reseña. */
	private const REACTION = '/\b(irrit\w*|ardor|ardio|arde|ardiendo|brote|brotes|alergi\w*|enrojec\w*|enrojeci\w*|rojez|picazon|comezon|hinchazon|hinchad\w*|sarpullid\w*|quemo|quemadur\w*|quemazon|ampollas?|reaccion)\b/u';
	private const NEGATION = '/\b(no|nunca|ninguna?|sin|tampoco|jamas)\b(?:\s+\p{L}+){0,3}\s*$/u';

	/**
	 * Tokens de las reservas ganadas por este proceso, por pedido.
	 *
	 * @var array<int,string>
	 */
	private array $held = array();

	/**
	 * Reúne el libro de entregas, la evidencia, los textos y los cierres del módulo.
	 *
	 * @param DeliveryLedger    $ledger Pedido, titularidad, confirmación y pausa de promociones.
	 * @param ConversationStore $threads Historial (solo se lee el estado).
	 * @param ReplyComposer     $copy Textos aprobados (`care.md`).
	 * @param Clock             $clock Reloj.
	 * @param ContactFacts      $facts Evidencia vigente: permiso, baja e incidencia.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $allows Canal, hilo y equipo: si ahora se puede escribir.
	 * @param Closure           $subject_of Sujeto de la evidencia.
	 * @param Closure           $lines Líneas del pedido.
	 * @param Closure           $sheet Ficha publicada de un producto.
	 * @param Closure           $read Estado de los pasos del pedido.
	 * @param Closure           $move Cambio condicional de estado.
	 * @param Closure           $hand_off Traspaso a una asesora.
	 */
	public function __construct(
		private readonly DeliveryLedger $ledger,
		private readonly ConversationStore $threads,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly ContactFacts $facts,
		private readonly Closure $enabled,
		private readonly Closure $allows,
		private readonly Closure $subject_of,
		private readonly Closure $lines,
		private readonly Closure $sheet,
		private readonly Closure $read,
		private readonly Closure $move,
		private readonly Closure $hand_off
	) {}

	/**
	 * Minúsculas sin tildes ni puntuación, para comparar lo que escribe la clienta.
	 *
	 * @param string $text Texto recibido.
	 */
	public static function fold( string $text ): string {
		$t = strtr(
			mb_strtolower( trim( $text ), 'UTF-8' ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N} ]+/u', ' ', $t ) ) );
	}

	/**
	 * Dice si un texto cuenta una reacción inesperada (irritación, brote, ardor...). Una negación cercana («no me irritó») no cuenta.
	 *
	 * @param string $text Texto recibido.
	 */
	public static function is_reaction( string $text ): bool {
		$t = self::fold( $text );
		if ( '' === $t || mb_strlen( $t, 'UTF-8' ) > 400 ) {
			return false;
		}
		if ( 0 === preg_match_all( self::REACTION, $t ) ) {
			return false;
		}
		return ! self::negated_all( $t );
	}

	/**
	 * Verdadero si todas las menciones de reacción van después de una negación.
	 *
	 * @param string $folded Texto plegado.
	 */
	private static function negated_all( string $folded ): bool {
		preg_match_all( self::REACTION, $folded, $found, PREG_OFFSET_CAPTURE );
		foreach ( $found[0] as $hit ) {
			if ( 1 !== preg_match( self::NEGATION, substr( $folded, 0, (int) $hit[1] ) ) ) {
				return false;
			}
		}
		return array() !== $found[0];
	}

	/**
	 * Revisiones comunes a la guía y a la reseña, sin escribir. Las usa también `RequestReview`.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $outbound Si la revisión es para escribir primero (ventana del canal y hilo libre) o para contestar.
	 * @return array<string,mixed> `status` `ok` con `order`, `owner`, `lines` y `confirmed_at`; o `off`, `skip`, `cancel`, `blocked` o `error` con `reason`.
	 */
	public function screen( int $order_id, bool $outbound = true ): array {
		if ( ! ( $this->enabled )() ) {
			return self::stop( 'off', 'off' );
		}
		if ( $order_id < 1 ) {
			return self::stop( 'skip', 'ignored' );
		}
		try {
			$order = $this->ledger->order( $order_id );
			if ( ! is_array( $order ) ) {
				return self::stop( 'skip', 'ignored' );
			}
			if ( 'ship' !== $order['kind'] ) {
				return self::stop( 'skip', 'excluded' );
			}
			if ( in_array( $order['status'], self::INACTIVE, true ) ) {
				return self::stop( 'skip', 'inactive' );
			}
			$owner = $this->ledger->owner( $order_id, $order );
			if ( null === $owner ) {
				return self::stop( 'skip', 'unowned' );
			}
			$done = $this->ledger->confirmation( $order_id );
			$at   = null === $done ? 0 : (int) strtotime( $done['at'] );
			if ( null === $done || $at < 1 ) {
				return self::stop( 'skip', 'unconfirmed' );
			}
			$lines = ( $this->lines )( $order_id );
			if ( ! is_array( $lines ) ) {
				return self::stop( 'error', 'read_failed' );
			}
			foreach ( $lines as $line ) {
				if ( true === ( $line['returned'] ?? false ) ) {
					return self::stop( 'cancel', 'returned', $owner );
				}
			}
			if ( $order['case_open'] ) {
				return self::stop( 'cancel', 'case_open', $owner );
			}
			$blocked = $this->evidence( $order_id, $order, $owner, $at );
			if ( null !== $blocked ) {
				return $blocked;
			}
			if ( $outbound ) {
				$read = $this->threads->get( (string) $owner['thread_id'], (int) $owner['team_id'] );
				if ( null === $read ) {
					return self::stop( 'skip', 'unowned' );
				}
				if ( ConversationState::Human === $read->state ) {
					return self::stop( 'skip', 'held', $owner );
				}
				if ( true !== ( $this->allows )( $owner['channel'], $owner['thread_id'], $owner['team_id'] ) ) {
					return self::stop( 'blocked', 'channel_closed', $owner );
				}
			}
		} catch ( Throwable ) {
			return self::stop( 'error', 'read_failed' );
		}
		return array(
			'status'       => 'ok',
			'order'        => $order,
			'owner'        => $owner,
			'lines'        => $lines,
			'confirmed_at' => $at,
		);
	}

	/**
	 * Evidencia del servidor: permiso, baja e incidencia. La compra posterior no importa aquí.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param int                 $origin_at Marca Unix de la confirmación.
	 * @return array<string,mixed>|null Resultado de parada, o null si no hay bloqueo.
	 */
	private function evidence( int $order_id, array $order, array $owner, int $origin_at ): ?array {
		$subject = ( $this->subject_of )( $order_id, $order, $owner, $origin_at );
		if ( ! is_array( $subject ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', (string) ( $subject['person'] ?? '' ) ) ) {
			return self::stop( 'error', 'no_subject' );
		}
		$read = $this->facts->facts( self::PURPOSE, $subject['person'], (string) $owner['channel'], $subject );
		foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $key ) {
			if ( ! isset( $read[ $key ] ) || ! is_bool( $read[ $key ] ) ) {
				return self::stop( 'error', 'evidence_incomplete' );
			}
		}
		if ( $read['withdrawn'] ) {
			return self::stop( 'cancel', 'withdrawn', $owner );
		}
		if ( $read['issue_open'] ) {
			return self::stop( 'cancel', 'case_open', $owner );
		}
		return $read['authorized'] ? null : self::stop( 'blocked', 'no_authorization', $owner );
	}

	/**
	 * Prepara la guía y reserva su envío. No escribe a la clienta: devuelve el texto para que lo entregue quien conecta el módulo.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed> `status` `send` (con `text`, `order_id`, `thread_id`, `team_id`, `token`) o una parada con su `reason`.
	 */
	public function before_send( int $order_id ): array {
		$first = $this->evaluate( $order_id );
		if ( 'send' !== $first['status'] ) {
			return $this->persist( $order_id, $first );
		}
		$thread = (string) $first['thread_id'];
		try {
			if ( true !== ( $this->move )( $order_id, self::STEP_GUIDE, null, self::RESERVED, $thread ) ) {
				return self::stop( 'skip', 'in_progress' );
			}
		} catch ( Throwable ) {
			return self::stop( 'error', 'reserve_failed' );
		}
		$token                   = bin2hex( random_bytes( 8 ) );
		$this->held[ $order_id ] = $token;
		// Con la reserva en la mano se lee todo otra vez: lo que llegó en medio (caso, baja, devolución, ficha) gana.
		$again = $this->evaluate( $order_id, true );
		if ( 'send' !== $again['status'] ) {
			unset( $this->held[ $order_id ] );
			$this->release( $order_id, $thread, in_array( $again['reason'], self::PERMANENT, true ) ? self::CANCELLED : null );
			return $this->persist( $order_id, $again, true );
		}
		$again['token'] = $token;
		return $again;
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * @param array<string,mixed> $result Resultado de `before_send()`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $result, string $outcome ): string {
		$order_id = (int) ( $result['order_id'] ?? 0 );
		$token    = $result['token'] ?? null;
		if ( 'send' !== ( $result['status'] ?? null ) || self::STEP_GUIDE !== ( $result['step'] ?? null ) || ! is_string( $token ) || ( $this->held[ $order_id ] ?? null ) !== $token ) {
			return 'not_held';
		}
		unset( $this->held[ $order_id ] );
		try {
			if ( 'sent' === $outcome ) {
				return true === ( $this->move )( $order_id, self::STEP_GUIDE, self::RESERVED, self::SENT, (string) $result['thread_id'] ) ? 'sent' : 'not_held';
			}
			if ( 'failed' === $outcome || 'aborted' === $outcome ) {
				return true === ( $this->move )( $order_id, self::STEP_GUIDE, self::RESERVED, null, (string) $result['thread_id'] ) ? 'released' : 'not_held';
			}
			return 'reconcile';
		} catch ( Throwable ) {
			return 'reconcile';
		}
	}

	/**
	 * Trata un texto de la clienta: si cuenta una reacción inesperada cancela la guía y la reseña, pausa las promociones del pedido
	 * y pasa el hilo a una asesora. Un texto sin reacción no hace nada.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto recibido.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return array<string,mixed> `status` `cancel` (con `text` para la clienta y `review = advisor`) o `skip`.
	 */
	public function react( int $order_id, string $text, string $thread_id ): array {
		if ( ! self::is_reaction( $text ) ) {
			return self::stop( 'skip', 'no_reaction' );
		}
		return $this->record_reaction( $order_id, $thread_id );
	}

	/**
	 * Registra una reacción inesperada que contó la clienta o que una asesora anotó en su nombre.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread_id Hilo con titularidad del pedido.
	 * @return array<string,mixed> `cancel` con `reason = reaction`, o una parada.
	 */
	public function record_reaction( int $order_id, string $thread_id ): array {
		$screen = $this->screen( $order_id, false );
		if ( ! in_array( $screen['status'], array( 'ok', 'cancel' ), true ) ) {
			return $screen;
		}
		$owner = $screen['owner'] ?? null;
		if ( ! is_array( $owner ) || $owner['thread_id'] !== $thread_id ) {
			return self::stop( 'skip', 'unowned' );
		}
		try {
			$this->cancel_all( $order_id, $thread_id );
			$this->ledger->mark_case( $order_id, 'reaction' );
			$text  = $this->section( 'reaction', $order_id, $screen['order'] ?? $this->ledger->order( $order_id ) );
			$moved = ( $this->hand_off )( $thread_id, (int) $owner['team_id'] );
		} catch ( Throwable ) {
			return self::stop( 'error', 'reaction_failed' );
		}
		return array(
			'status'    => 'cancel',
			'reason'    => 'reaction',
			'review'    => 'advisor',
			'text'      => $text,
			'thread_id' => $thread_id,
			'hand_off'  => $moved,
		);
	}

	/**
	 * Una sola evaluación, sin escribir: revisa, lee las fichas y compone el mensaje.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $mine Si la reserva de la guía ya es de este proceso.
	 * @return array<string,mixed>
	 */
	private function evaluate( int $order_id, bool $mine = false ): array {
		$screen = $this->screen( $order_id );
		if ( 'ok' !== $screen['status'] ) {
			return $screen;
		}
		$owner  = $screen['owner'];
		$thread = (string) $owner['thread_id'];
		try {
			$states = ( $this->read )( $order_id );
		} catch ( Throwable ) {
			return self::stop( 'error', 'read_failed' );
		}
		$guide = $states[ self::STEP_GUIDE ]['state'] ?? null;
		if ( self::RESERVED === $guide && ! $mine ) {
			return self::stop( 'skip', 'in_progress', $owner );
		}
		if ( null !== $guide && ! ( $mine && self::RESERVED === $guide ) ) {
			return self::stop( 'skip', self::CANCELLED === $guide ? 'cancelled' : 'already_sent', $owner );
		}
		if ( in_array( $states[ self::STEP_REVIEW ]['state'] ?? null, array( self::DECLINED, self::CANCELLED ), true ) ) {
			return self::stop( 'skip', 'ended', $owner );
		}
		if ( $this->clock->now()->getTimestamp() > $screen['confirmed_at'] + self::GUIDE_DAYS * 86400 ) {
			return self::stop( 'skip', 'expired', $owner );
		}
		$items = array();
		foreach ( $screen['lines'] as $line ) {
			$id = (int) ( $line['product_id'] ?? 0 );
			if ( $id > 0 && ! isset( $items[ $id ] ) ) {
				$items[ $id ] = (string) ( $line['name'] ?? '' );
			}
		}
		if ( array() === $items ) {
			return self::stop( 'skip', 'no_lines', $owner );
		}
		if ( count( $items ) > self::MAX_REFERENCES ) {
			return self::stop( 'cancel', 'too_many', $owner );
		}
		try {
			$parts = array();
			foreach ( $items as $id => $name ) {
				$usage = self::usage( ( $this->sheet )( $id ) );
				if ( null === $usage || '' === trim( $name ) || 1 !== preg_match( '/^[^<>{}]{1,120}$/u', $name ) ) {
					return self::stop( 'cancel', 'no_sheet', $owner, 'sheet' );
				}
				$parts[] = $this->section(
					'guide_item',
					$order_id,
					$screen['order'],
					array(
						'product' => trim( $name ),
						'step'    => $usage['step'],
						'usage'   => $usage['warnings'],
					)
				);
			}
			$text = $this->section( 'guide_intro', $order_id, $screen['order'] ) . "\n\n" . implode( "\n", $parts ) . "\n\n" . $this->section( 'guide_close', $order_id, $screen['order'] );
		} catch ( InvalidArgumentException | DomainException ) {
			return self::stop( 'error', 'copy_failed', $owner );
		} catch ( Throwable ) {
			return self::stop( 'error', 'read_failed', $owner );
		}
		if ( mb_strlen( $text, 'UTF-8' ) > self::MAX_TEXT ) {
			return self::stop( 'cancel', 'too_long', $owner );
		}
		return array(
			'status'    => 'send',
			'step'      => self::STEP_GUIDE,
			'text'      => $text,
			'order_id'  => $order_id,
			'thread_id' => $thread,
			'team_id'   => (int) $owner['team_id'],
			'channel'   => (string) $owner['channel'],
			'items'     => array_keys( $items ),
		);
	}

	/**
	 * Paso y advertencias aprobadas de una ficha, o null si no sirve para una guía. Lo que no cumple la forma conocida no se manda.
	 *
	 * @param mixed $sheet Ficha publicada (`ProductFacts::for_product`).
	 * @return array{step:string,warnings:string}|null
	 */
	public static function usage( mixed $sheet ): ?array {
		if ( ! is_array( $sheet ) || true !== ( $sheet['complete'] ?? false ) ) {
			return null;
		}
		$step = $sheet['routine_step'] ?? null;
		if ( ! is_string( $step ) || 1 !== preg_match( '/^[\p{L}][\p{L} ]{2,29}$/uD', $step ) ) {
			return null;
		}
		$warnings = $sheet['warnings'] ?? array();
		if ( ! is_array( $warnings ) || count( $warnings ) > 8 ) {
			return null;
		}
		foreach ( $warnings as $warning ) {
			if ( ! is_string( $warning ) || 1 !== preg_match( '/^[^<>{}\r\n]{3,120}$/u', $warning ) || 1 === preg_match( '#https?:|www\.|@#i', $warning ) ) {
				return null;
			}
		}
		return array(
			'step'     => $step,
			'warnings' => implode( ' ', $warnings ),
		);
	}

	/**
	 * Una sección de `care.md` con sus marcadores ya sustituidos.
	 *
	 * @param string               $name Sección.
	 * @param int                  $order_id Pedido.
	 * @param mixed                $order Lectura del pedido.
	 * @param array<string,string> $extra Marcadores propios de la sección.
	 * @throws DomainException Si falta la sección.
	 */
	public function section( string $name, int $order_id, mixed $order, array $extra = array() ): string {
		$number = is_array( $order ) && '' !== (string) ( $order['number'] ?? '' ) ? (string) $order['number'] : (string) $order_id;
		$text   = $this->copy->render(
			'care',
			$extra + array(
				'order'   => '#' . $number,
				'product' => '',
				'step'    => '',
				'usage'   => '',
				'url'     => '',
			)
		);
		$parts  = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			if ( $parts[ $i ] === $name && '' !== trim( $parts[ $i + 1 ] ) ) {
				return trim( $parts[ $i + 1 ] );
			}
		}
		throw new DomainException( 'missing_section' );
	}

	/**
	 * Marca la cancelación permanente de la guía y la reseña del pedido (lo que no existe se crea cancelado).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $thread_id Hilo.
	 */
	public function cancel_all( int $order_id, string $thread_id ): void {
		$states = ( $this->read )( $order_id );
		foreach ( array( self::STEP_GUIDE, self::STEP_REVIEW ) as $step ) {
			$now = $states[ $step ]['state'] ?? null;
			if ( ! in_array( $now, array( self::CANCELLED, self::DECLINED, self::SENT, self::DONE, self::LINKED ), true ) ) {
				( $this->move )( $order_id, $step, $now, self::CANCELLED, $thread_id );
			}
		}
	}

	/**
	 * Dice si un motivo de cancelación es permanente.
	 *
	 * @param string $reason Motivo.
	 */
	public static function permanent( string $reason ): bool {
		return in_array( $reason, self::PERMANENT, true );
	}

	/**
	 * Guarda las cancelaciones permanentes que descubrió una evaluación.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $result Parada de `evaluate()`.
	 * @param bool                $released Si ya se liberó o canceló la reserva.
	 * @return array<string,mixed>
	 */
	public function persist( int $order_id, array $result, bool $released = false ): array {
		if ( 'cancel' === $result['status'] && self::permanent( (string) $result['reason'] ) && ! $released && isset( $result['thread_id'] ) ) {
			try {
				$this->cancel_all( $order_id, (string) $result['thread_id'] );
			} catch ( Throwable ) {
				return self::stop( 'error', 'cancel_failed' );
			}
		}
		return $result;
	}

	/**
	 * Devuelve la reserva: libera la fila o la deja cancelada.
	 *
	 * @param int         $order_id Pedido.
	 * @param string      $thread_id Hilo.
	 * @param string|null $to Estado final, o null para borrar la fila.
	 */
	private function release( int $order_id, string $thread_id, ?string $to ): void {
		try {
			( $this->move )( $order_id, self::STEP_GUIDE, self::RESERVED, $to, $thread_id );
			if ( self::CANCELLED === $to ) {
				$this->cancel_all( $order_id, $thread_id );
			}
		} catch ( Throwable ) {
			// La reserva queda como «en conciliación»: nadie reenvía y una persona la revisa.
			unset( $this->held[ $order_id ] );
		}
	}

	/**
	 * Resultado de una parada.
	 *
	 * @param string                   $status `off`, `skip`, `cancel`, `blocked` o `error`.
	 * @param string                   $reason Motivo corto.
	 * @param array<string,mixed>|null $owner Hilo con titularidad, si ya se conoce.
	 * @param string|null              $review `advisor` o `sheet` si corresponde una revisión.
	 * @return array<string,mixed>
	 */
	public static function stop( string $status, string $reason, ?array $owner = null, ?string $review = null ): array {
		$out = array(
			'status' => $status,
			'reason' => $reason,
			'review' => $review,
		);
		if ( null !== $owner ) {
			$out['thread_id'] = (string) $owner['thread_id'];
			$out['team_id']   = (int) $owner['team_id'];
		}
		return $out;
	}
}

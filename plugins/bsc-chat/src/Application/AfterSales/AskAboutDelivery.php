<?php
/**
 * Pregunta única sobre la entrega de un pedido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\DeliveryLedger;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pregunta una sola vez «¿todo bien con tu pedido?» cuando ya pasó el plazo estimado de la transportadora.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - Solo con un plazo verificable: una guía válida (código y enlace de una transportadora autorizada, como en `OnTracking`), la
 *   marca de cuándo se guardó y un tiempo estimado de esa transportadora que la tienda configuró. Sin alguno de los tres no
 *   pregunta; nunca inventa una fecha ni la dice a la clienta.
 * - Solo si el canal lo permite en ese momento (ventana abierta y permiso de la finalidad), decidido por quien conecta el módulo.
 *   Si no lo permite no escribe nada: se puede preguntar más tarde, sigue siendo la primera vez.
 * - Una pregunta por pedido, de por vida: la fila `asked` se escribe con una escritura condicional en la misma transacción que
 *   el mensaje. Una guía corregida después, un barrido repetido o dos procesos no preguntan otra vez.
 * - No pregunta con la entrega ya confirmada ni con un caso abierto, ni si hay una asesora atendiendo el hilo: la pregunta es
 *   del bot y esperará a que la asesora lo devuelva.
 * - Titularidad: solo por el hilo del chat vinculado a ese pedido o la identidad verificada de su cliente; el mensaje solo dice
 *   el número del pedido, nunca guía, dirección ni datos de la clienta.
 * - El silencio no es entrega: nada aquí marca el pedido como entregado ni vuelve a preguntar por el mismo envío.
 */
final class AskAboutDelivery {
	public const OFF         = 'off';
	public const IGNORED     = 'ignored';
	public const EXCLUDED    = 'excluded';
	public const INACTIVE    = 'inactive';
	public const NO_DEADLINE = 'no_deadline';
	public const NOT_DUE     = 'not_due';
	public const SETTLED     = 'settled';
	public const UNOWNED     = 'unowned';
	public const BLOCKED     = 'blocked';
	public const HELD        = 'held';
	public const ASKED       = 'asked';
	public const DUPLICATE   = 'duplicate';

	/** Claves cerradas de las tres respuestas rápidas. */
	public const REPLY_OK      = 'ok';
	public const REPLY_MISSING = 'missing';
	public const REPLY_ISSUE   = 'issue';

	/** Tiempo estimado máximo que se acepta de la configuración, en días. */
	public const MAX_TRANSIT_DAYS = 30;

	/** Estados de pedido en que no hay nada que preguntar. */
	private const INACTIVE_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );
	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;
	/** Antigüedad máxima de la fila que el barrido mira, en días. */
	private const SWEEP_DAYS = 45;
	/** Un mensaje enriquecido sin tarjeta no usa ningún enlace: el anfitrión solo cumple el contrato de `RichMessage`. */
	private const NO_HOST = 'bsc.invalid';

	/**
	 * Reúne el libro de entregas, los puertos y las barreras de configuración.
	 *
	 * @param DeliveryLedger    $ledger Pedido, titularidad y fila de la pregunta (`Infrastructure\Store\Delivery`).
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados (`delivery.md`).
	 * @param Clock             $clock Reloj.
	 * @param Closure           $enqueue Entrega duradera: recibe el hilo ya actualizado y la pregunta con sus tres opciones.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $allows Recibe canal, hilo y equipo y dice si ahora se puede escribir a la clienta (ventana y permiso).
	 * @param Closure           $transit_days Recibe la clave de la transportadora y devuelve su tiempo estimado en días, o null.
	 */
	public function __construct(
		private readonly DeliveryLedger $ledger,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $enabled,
		private readonly Closure $allows,
		private readonly Closure $transit_days
	) {}

	/**
	 * Huella de la guía vigente de un pedido, o null si no hay una guía válida de una transportadora autorizada.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 */
	public static function guide_key( array $order ): ?string {
		if ( 'ship' !== ( $order['kind'] ?? '' ) ) {
			return null;
		}
		$code    = OnTracking::code( (string) ( $order['code'] ?? '' ) );
		$carrier = OnTracking::carrier( (string) ( $order['link'] ?? '' ) );
		if ( '' === $code || null === $carrier || (int) ( $order['id'] ?? 0 ) < 1 ) {
			return null;
		}
		return OnTracking::fingerprint( (int) $order['id'], $carrier['key'], $code );
	}

	/**
	 * Momento (Unix) desde el que se puede preguntar, o null si no hay un plazo verificable.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param Closure             $transit_days Tiempo estimado por transportadora.
	 */
	public static function deadline( array $order, Closure $transit_days ): ?int {
		$carrier = OnTracking::carrier( (string) ( $order['link'] ?? '' ) );
		$saved   = (int) ( $order['saved_at'] ?? 0 );
		if ( null === self::guide_key( $order ) || null === $carrier || $saved < 1 ) {
			return null;
		}
		$days = $transit_days( $carrier['key'] );
		if ( ! is_int( $days ) || $days < 1 || $days > self::MAX_TRANSIT_DAYS ) {
			return null;
		}
		return $saved + $days * 86400;
	}

	/**
	 * Pregunta con sus tres respuestas rápidas. La referencia depende del pedido y de la guía con la que se preguntó, así que un
	 * identificador de botón solo vale para esa pregunta.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella de la guía con la que se pregunta.
	 * @param string $text Texto de la pregunta.
	 * @throws InvalidArgumentException Si el mensaje no cumple los límites de `RichMessage`.
	 */
	public static function question( int $order_id, string $key, string $text ): RichMessage {
		return RichMessage::build(
			'dlv-' . $order_id . '-' . substr( $key, 0, 12 ),
			$text,
			null,
			array(
				array(
					'key'   => self::REPLY_OK,
					'title' => 'Todo bien',
				),
				array(
					'key'   => self::REPLY_MISSING,
					'title' => 'No llegó',
				),
				array(
					'key'   => self::REPLY_ISSUE,
					'title' => 'Tuve una novedad',
				),
			),
			array( self::NO_HOST )
		);
	}

	/**
	 * Texto del mensaje: la pregunta y sus opciones numeradas, para que la clienta pueda contestar «1», «2» o «3» aunque el canal no
	 * muestre botones. Se interpreta en `RecordDeliveryReply::interpret()`.
	 *
	 * @param RichMessage $question Pregunta con sus respuestas rápidas.
	 */
	public static function body( RichMessage $question ): string {
		$lines = array( $question->text );
		foreach ( $question->replies as $index => $reply ) {
			$lines[] = ( $index + 1 ) . '. ' . $reply['title'];
		}
		return implode( "\n", $lines );
	}

	/**
	 * Secciones de `delivery.md` con el pedido ya sustituido.
	 *
	 * @param ReplyComposer       $copy Textos aprobados.
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{ask:string,received:string,issue:string,label:string}
	 * @throws DomainException Si falta una sección.
	 */
	public static function sections( ReplyComposer $copy, int $order_id, array $order ): array {
		$text  = $copy->render( 'delivery', array( 'order' => '#' . ( '' !== (string) $order['number'] ? (string) $order['number'] : (string) $order_id ) ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( array( 'ask', 'received', 'issue', 'suggestion' ) as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new DomainException( 'missing_section' );
			}
		}
		return array(
			'ask'      => $out['ask'],
			'received' => $out['received'],
			'issue'    => $out['issue'],
			'label'    => $out['suggestion'],
		);
	}

	/**
	 * Reintenta las preguntas que ya tocan. Es la red del módulo: lo cuelga `Module::periodic()`. Cada pedido se aísla: la falla de
	 * uno no detiene a los demás y se cuenta como `failed`.
	 *
	 * @param int $limit Máximo de pedidos por barrido (1 a 200).
	 * @return array<string,int> Cantidad por resultado de `handle()`, más `failed`.
	 * @throws InvalidArgumentException Si el límite no es válido.
	 */
	public function sweep( int $limit = 50 ): array {
		if ( $limit < 1 || $limit > 200 ) {
			throw new InvalidArgumentException( 'invalid_sweep_limit' );
		}
		if ( ! ( $this->enabled )() ) {
			return array();
		}
		$now    = $this->clock->now()->getTimestamp();
		$counts = array();
		$ids    = $this->ledger->candidates(
			$limit,
			self::SWEEP_DAYS,
			function ( array $order ) use ( $now ): bool {
				$due = self::deadline( $order, $this->transit_days );
				return null !== $due && $due <= $now && ! $order['case_open'] && ! $order['delivery_confirmed']
					&& ! in_array( $order['status'], self::INACTIVE_STATUSES, true );
			}
		);
		foreach ( $ids as $order_id ) {
			try {
				$result = $this->handle( (int) $order_id );
			} catch ( Throwable $error ) {
				$result = 'failed';
			}
			$counts[ $result ] = ( $counts[ $result ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * Pregunta por la entrega de un pedido si corresponde. Se puede repetir sin efecto.
	 *
	 * Con `$carrier_delivered` (VT15: la transportadora, o su simulador, reporta la guía vigente como entregada) no espera el plazo
	 * estimado: pregunta ya, con las mismas barreras y la misma fila única por pedido. El reporte no confirma nada: solo la clienta.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $carrier_delivered Si la transportadora reportó la entrega de la guía vigente.
	 * @return string OFF, IGNORED, EXCLUDED, INACTIVE, NO_DEADLINE, NOT_DUE, SETTLED, UNOWNED, BLOCKED, HELD, ASKED o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y el siguiente barrido lo reintenta.
	 */
	public function handle( int $order_id, bool $carrier_delivered = false ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = $this->ledger->order( $order_id );
		if ( ! is_array( $order ) ) {
			return self::IGNORED;
		}
		if ( 'ship' !== $order['kind'] ) {
			return self::EXCLUDED;
		}
		if ( in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		$key = self::guide_key( $order + array( 'id' => $order_id ) );
		if ( null === $key ) {
			return self::NO_DEADLINE;
		}
		if ( ! $carrier_delivered ) {
			$due = self::deadline( $order + array( 'id' => $order_id ), $this->transit_days );
			if ( null === $due ) {
				return self::NO_DEADLINE;
			}
			if ( $due > $this->clock->now()->getTimestamp() ) {
				return self::NOT_DUE;
			}
		}
		if ( $order['delivery_confirmed'] || $order['case_open'] ) {
			return self::SETTLED;
		}
		if ( null !== $this->ledger->row( $order_id ) ) {
			return self::DUPLICATE;
		}
		$owner = $this->ledger->owner( $order_id, $order );
		if ( null === $owner ) {
			return self::UNOWNED;
		}
		if ( true !== ( $this->allows )( $owner['channel'], $owner['thread_id'], $owner['team_id'] ) ) {
			return self::BLOCKED;
		}
		$texts    = self::sections( $this->copy, $order_id, $order );
		$question = self::question( $order_id, $key, $texts['ask'] );
		return $this->send( $order_id, $key, $owner, $question );
	}

	/**
	 * Escribe la fila y el mensaje en una sola transacción. Si el hilo cambió entre la lectura y el mensaje, se relee.
	 *
	 * @param int                 $order_id Pedido.
	 * @param string              $key Huella de la guía.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param RichMessage         $question Pregunta con sus opciones.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 * @throws RuntimeException Si falla la persistencia.
	 */
	private function send( int $order_id, string $key, array $owner, RichMessage $question ): string {
		$thread  = (string) $owner['thread_id'];
		$team    = (int) $owner['team_id'];
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read = $this->threads->get( $thread, $team );
			if ( null === $read ) {
				return self::UNOWNED;
			}
			if ( ConversationState::Human === $read->state ) {
				return self::HELD;
			}
			try {
				return $this->work->run(
					function () use ( $order_id, $key, $thread, $team, $read, $question ): string {
						if ( DeliveryLedger::SAME === $this->ledger->ask( $order_id, $key, $thread ) ) {
							return self::DUPLICATE;
						}
						$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', self::body( $question ), Delivery::Pending ), $read->version );
						( $this->enqueue )( $next, $question );
						return self::ASKED;
					}
				);
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa, también la fila. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'delivery_ask_failed' );
	}
}

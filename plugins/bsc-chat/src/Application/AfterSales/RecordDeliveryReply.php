<?php
/**
 * Respuesta de la clienta a la pregunta de entrega.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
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
 * Registra qué respondió la clienta (o una asesora en su nombre) sobre la entrega de un pedido.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - «Todo bien» guarda en el pedido la confirmación con su origen y su fecha. Es lo único que declara la entrega: ni el silencio,
 *   ni la guía, ni `shipped`, ni `completed`, ni lo que diga la transportadora lo hacen.
 * - «No llegó» y «Tuve una novedad» abren un caso (`OpenIssue`) en «Por revisar» con el pedido vinculado, y pausan promociones. Una
 *   asesora puede afinar la novedad como producto faltante o dañado.
 * - Si la transportadora discrepa prevalece la revisión: «entregado» con un «No llegó» deja el caso abierto y anotado; «no entregado»
 *   con un «Todo bien» no confirma nada y abre un caso por discrepancia. Con un caso abierto, «Todo bien» no lo cierra ni confirma.
 * - Una respuesta solo vale para la pregunta que se hizo: el botón lleva el pedido y la guía con la que se preguntó. Si la guía
 *   cambió después, un «Todo bien» queda obsoleto (no confirma una entrega de otra guía) pero una novedad siempre se acepta.
 * - Titularidad: la respuesta debe llegar por el hilo con titularidad del pedido y, del lado de la clienta, de una pregunta que el
 *   chat hizo por ese hilo. Una respuesta ajena no escribe nada ni comparte datos del pedido.
 * - Una respuesta es un solo efecto: repetida, en dos procesos o con una versión distinta del hilo no duplica mensajes ni casos.
 */
final class RecordDeliveryReply {
	public const OFF       = 'off';
	public const IGNORED   = 'ignored';
	public const INACTIVE  = 'inactive';
	public const INVALID   = 'invalid';
	public const UNOWNED   = 'unowned';
	public const NOT_ASKED = 'not_asked';
	public const STALE     = 'stale';
	public const CONFIRMED = 'confirmed';
	public const OPENED    = 'opened';
	public const CASE_OPEN = 'case_open';
	public const DUPLICATE = 'duplicate';
	public const HANDOFF   = 'handoff';

	/** Orígenes de una confirmación. */
	public const ORIGIN_CUSTOMER = OpenIssue::ORIGIN_CUSTOMER;
	public const ORIGIN_ADVISOR  = OpenIssue::ORIGIN_ADVISOR;

	/** Lo que dice la transportadora, según quien conecte el módulo. */
	public const CARRIER_DELIVERED     = 'delivered';
	public const CARRIER_NOT_DELIVERED = 'not_delivered';

	/** Estados de pedido en que no hay entrega que registrar. */
	private const INACTIVE_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft' );
	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;

	/**
	 * Reúne el libro de entregas, el caso y las barreras de configuración.
	 *
	 * @param DeliveryLedger    $ledger Pedido, titularidad y fila de la pregunta.
	 * @param OpenIssue         $issue Apertura de casos.
	 * @param ConversationStore $threads Historial.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ReplyComposer     $copy Textos aprobados (`delivery.md`).
	 * @param Clock             $clock Reloj.
	 * @param Closure           $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado.
	 * @param Closure           $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure           $carrier Recibe el pedido y devuelve `delivered`, `not_delivered` o null si no hay dato de la transportadora.
	 */
	public function __construct(
		private readonly DeliveryLedger $ledger,
		private readonly OpenIssue $issue,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $enabled,
		private readonly Closure $carrier
	) {}

	/**
	 * Trata la pulsación de una de las tres opciones de la pregunta.
	 *
	 * @param int    $order_id Pedido al que dice responder el botón.
	 * @param string $wire_id Identificador del botón recibido del canal.
	 * @param string $thread_id Hilo por el que llegó la respuesta.
	 * @return string OFF, IGNORED, INACTIVE, INVALID, UNOWNED, NOT_ASKED, STALE, CONFIRMED, OPENED, CASE_OPEN o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y se puede repetir.
	 */
	public function handle( int $order_id, string $wire_id, string $thread_id ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$row = $this->ledger->row( $order_id );
		if ( null === $row || $row['thread_id'] !== $thread_id ) {
			return self::NOT_ASKED;
		}
		try {
			$choice = AskAboutDelivery::question( $order_id, $row['key'], '-' )->resolve( $wire_id );
		} catch ( InvalidArgumentException $error ) {
			$choice = null;
		}
		if ( null === $choice ) {
			return self::INVALID;
		}
		return $this->record( $order_id, $choice, self::ORIGIN_CUSTOMER, $thread_id );
	}

	/**
	 * Interpreta lo que la clienta escribió sin pulsar un botón. Solo acepta «1», «2» o «3» y expresiones claras; todo lo demás es
	 * null y nunca se toma por una confirmación. Una novedad con «roto», «dañado» o «faltó» precisa el motivo.
	 *
	 * @param string $text Texto recibido.
	 * @return array{choice:string,detail:?string}|null
	 */
	public static function interpret( string $text ): ?array {
		$t = mb_strtolower( trim( $text ), 'UTF-8' );
		$t = strtr(
			$t,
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
		$t = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[^\p{L}\p{N} ]+/u', ' ', $t ) ) );
		if ( '' === $t || mb_strlen( $t, 'UTF-8' ) > 80 ) {
			return null;
		}
		$pick = static fn( string $choice, ?string $detail = null ): array => array(
			'choice' => $choice,
			'detail' => $detail,
		);
		if ( 1 === preg_match( '/^[123]$/D', $t ) ) {
			return $pick(
				array(
					'1' => AskAboutDelivery::REPLY_OK,
					'2' => AskAboutDelivery::REPLY_MISSING,
					'3' => AskAboutDelivery::REPLY_ISSUE,
				)[ $t ]
			);
		}
		if ( 1 === preg_match( '/\b(roto|rota|rotos|rotas|danad[oa]s?|quebrad[oa]s?|derramad[oa]s?)\b/u', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_ISSUE, OpenIssue::DAMAGED );
		}
		if ( 1 === preg_match( '/\b(incomplet[oa]s?|falt[oa]|falto|faltan|faltaron|falta)\b/u', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_ISSUE, OpenIssue::MISSING );
		}
		if ( 1 === preg_match( '/^(tuve una novedad|novedad|tengo una novedad)$/D', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_ISSUE );
		}
		if ( 1 === preg_match( '/^(no (me )?(ha )?(llego|llegado)( aun| todavia)?|aun no (me )?(ha )?(llego|llegado)|todavia no (me )?(ha )?(llego|llegado))$/D', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_MISSING );
		}
		// VT15: «no lo recibí», «no he recibido mi pedido», «aún no lo recibo». Va antes de «lo recibí» y nunca lo confirma.
		if ( 1 === preg_match( '/^(?:(?:aun|todavia) )?no (?:lo |la |me )?(?:he |han )?(?:recibi|recibido|recibo|llega)(?: (?:mi|el) pedido| nada)?(?: aun| todavia)?$/D', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_MISSING );
		}
		if ( 1 === preg_match( '/^(?:todo bien|todo esta bien|ya me llego|ya llego|ya me llego todo bien|me llego todo bien|llego todo bien|ya me llego bien|(?:si )?(?:ya )?(?:lo recibi|recibi (?:mi|el) pedido|confirmo (?:la entrega|el recibido)))(?: gracias)?$/D', $t ) ) {
			return $pick( AskAboutDelivery::REPLY_OK );
		}
		return null;
	}

	/**
	 * Trata un texto libre de la clienta cuando hay una pregunta de entrega abierta en su hilo. Un texto que no se entiende no
	 * confirma nada: pasa a una asesora (`OpenIssue::hand_off`).
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto recibido.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return string Los de `record()`, más HANDOFF.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function reply_text( int $order_id, string $text, string $thread_id ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$row = $this->ledger->row( $order_id );
		if ( null === $row || $row['thread_id'] !== $thread_id || DeliveryLedger::ASKED !== $row['state'] ) {
			return self::NOT_ASKED;
		}
		$order = $this->ledger->order( $order_id );
		$owner = is_array( $order ) ? $this->ledger->owner( $order_id, $order ) : null;
		if ( null === $owner || $owner['thread_id'] !== $thread_id ) {
			return self::UNOWNED;
		}
		$read = self::interpret( $text );
		if ( null === $read ) {
			$this->issue->hand_off( $thread_id, (int) $owner['team_id'] );
			return self::HANDOFF;
		}
		return $this->record( $order_id, $read['choice'], self::ORIGIN_CUSTOMER, $thread_id, 0, $read['detail'] );
	}

	/**
	 * Registra una respuesta ya resuelta: la clienta por el chat o una asesora que habló con ella.
	 *
	 * @param int         $order_id Pedido.
	 * @param string      $choice `ok`, `missing` o `issue` (`AskAboutDelivery::REPLY_*`).
	 * @param string      $origin `customer_chat` o `advisor`.
	 * @param string      $thread_id Hilo por el que llegó o con el que se habló.
	 * @param int         $actor_id Asesora, obligatoria si el origen es `advisor`.
	 * @param string|null $detail Con `issue`, `missing_item` o `damaged` si la asesora lo precisó.
	 * @return string OFF, IGNORED, INACTIVE, INVALID, UNOWNED, NOT_ASKED, STALE, CONFIRMED, OPENED, CASE_OPEN o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y se puede repetir.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	public function record( int $order_id, string $choice, string $origin, string $thread_id, int $actor_id = 0, ?string $detail = null ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$valid = in_array( $choice, array( AskAboutDelivery::REPLY_OK, AskAboutDelivery::REPLY_MISSING, AskAboutDelivery::REPLY_ISSUE ), true )
			&& in_array( $origin, array( self::ORIGIN_CUSTOMER, self::ORIGIN_ADVISOR ), true )
			&& ( self::ORIGIN_ADVISOR === $origin ? $actor_id > 0 : 0 === $actor_id )
			&& ( null === $detail || ( AskAboutDelivery::REPLY_ISSUE === $choice && in_array( $detail, array( OpenIssue::MISSING, OpenIssue::DAMAGED ), true ) ) )
			&& $order_id > 0 && 1 === preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id );
		if ( ! $valid ) {
			return self::INVALID;
		}
		$order = $this->ledger->order( $order_id );
		if ( ! is_array( $order ) ) {
			return self::IGNORED;
		}
		if ( 'ship' !== $order['kind'] || in_array( $order['status'], self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		$owner = $this->ledger->owner( $order_id, $order );
		if ( null === $owner || $owner['thread_id'] !== $thread_id ) {
			return self::UNOWNED;
		}
		$current = AskAboutDelivery::guide_key( $order );
		$carrier = ( $this->carrier )( $order );
		$carrier = in_array( $carrier, array( self::CARRIER_DELIVERED, self::CARRIER_NOT_DELIVERED ), true ) ? $carrier : null;
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			try {
				$result = $this->work->run( fn(): array => $this->apply( $order_id, $order, $owner, $choice, $origin, $actor_id, $detail, $current, $carrier ) );
				$this->repair( $order_id, $result, $origin );
				return $result['outcome'];
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'delivery_reply_failed' );
	}

	/**
	 * Todo lo que escribe la respuesta, en una transacción.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param string              $choice Respuesta.
	 * @param string              $origin Origen.
	 * @param int                 $actor_id Asesora, o cero.
	 * @param string|null         $detail Precisión de la asesora.
	 * @param string|null         $current Huella de la guía vigente, o null.
	 * @param string|null         $carrier Lo que dice la transportadora.
	 * @return array{outcome:string,confirm:bool}
	 * @throws DomainException Si el hilo cambió.
	 */
	private function apply( int $order_id, array $order, array $owner, string $choice, string $origin, int $actor_id, ?string $detail, ?string $current, ?string $carrier ): array {
		$row = $this->ledger->row( $order_id, true );
		if ( null === $row ) {
			if ( self::ORIGIN_ADVISOR !== $origin ) {
				return $this->done( self::NOT_ASKED );
			}
			// La asesora registra algo que habló con la clienta sin que el bot preguntara: queda el ciclo de ese pedido, una vez.
			$this->ledger->ask( $order_id, $current ?? str_repeat( '0', 64 ), (string) $owner['thread_id'] );
			$row = $this->ledger->row( $order_id, true );
		}
		if ( null === $row || $row['thread_id'] !== $owner['thread_id'] ) {
			return $this->done( self::NOT_ASKED );
		}
		if ( AskAboutDelivery::REPLY_OK === $choice ) {
			return $this->received( $order_id, $order, $owner, $row, $origin, $actor_id, $current, $carrier );
		}
		$reason = AskAboutDelivery::REPLY_MISSING === $choice ? OpenIssue::NOT_ARRIVED : ( $detail ?? OpenIssue::INCIDENT );
		return $this->negative( $order_id, $order, $owner, $reason, $origin, $actor_id, self::CARRIER_DELIVERED === $carrier && OpenIssue::NOT_ARRIVED === $reason );
	}

	/**
	 * «Todo bien».
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param array<string,mixed> $row Fila de la pregunta, bloqueada.
	 * @param string              $origin Origen.
	 * @param int                 $actor_id Asesora, o cero.
	 * @param string|null         $current Huella de la guía vigente.
	 * @param string|null         $carrier Lo que dice la transportadora.
	 * @return array{outcome:string,confirm:bool}
	 */
	private function received( int $order_id, array $order, array $owner, array $row, string $origin, int $actor_id, ?string $current, ?string $carrier ): array {
		if ( $order['case_open'] || DeliveryLedger::ISSUE === $row['state'] ) {
			return $this->done( self::CASE_OPEN );
		}
		if ( DeliveryLedger::RECEIVED === $row['state'] ) {
			return $this->done( self::DUPLICATE, true );
		}
		if ( self::ORIGIN_CUSTOMER === $origin && $row['key'] !== $current ) {
			// La guía cambió después de preguntar: este «todo bien» es de otro envío y no confirma nada.
			return $this->done( self::STALE );
		}
		if ( self::CARRIER_NOT_DELIVERED === $carrier ) {
			return $this->negative( $order_id, $order, $owner, OpenIssue::MISMATCH, $origin, $actor_id, true );
		}
		if ( DeliveryLedger::CHANGED !== $this->ledger->answer( $order_id, DeliveryLedger::RECEIVED, $actor_id ) ) {
			return $this->done( self::DUPLICATE, true );
		}
		$texts = AskAboutDelivery::sections( $this->copy, $order_id, $order );
		$this->say( $owner, $texts, $texts['received'], self::ORIGIN_CUSTOMER === $origin );
		return $this->done( self::CONFIRMED, true );
	}

	/**
	 * «No llegó», «Tuve una novedad» o una discrepancia: abre el caso y contesta a la clienta una sola vez.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param array<string,mixed> $owner Hilo con titularidad.
	 * @param string              $reason Motivo.
	 * @param string              $origin Origen.
	 * @param int                 $actor_id Asesora, o cero.
	 * @param bool                $discrepancy Si hay discrepancia con la transportadora.
	 * @return array{outcome:string,confirm:bool}
	 */
	private function negative( int $order_id, array $order, array $owner, string $reason, string $origin, int $actor_id, bool $discrepancy ): array {
		$opened = $this->issue->join( $order_id, $order, $owner, $reason, $origin, $actor_id, $discrepancy );
		if ( OpenIssue::OPENED !== $opened['outcome'] ) {
			return $this->done( self::DUPLICATE );
		}
		$texts = AskAboutDelivery::sections( $this->copy, $order_id, $order );
		$this->say( $owner, $texts, $texts['issue'], self::ORIGIN_CUSTOMER === $origin );
		return $this->done( self::OPENED );
	}

	/**
	 * Contesta en el hilo: un mensaje del bot a la clienta (también si el caso acaba de dejar el hilo en «Por revisar»), o una nota interna si habla una asesora o el hilo está con una persona.
	 *
	 * @param array<string,mixed>  $owner Hilo con titularidad.
	 * @param array<string,string> $texts Secciones.
	 * @param string               $text Texto a decir.
	 * @param bool                 $customer Si responde la clienta (y no una asesora).
	 * @throws DomainException Si el hilo no existe.
	 */
	private function say( array $owner, array $texts, string $text, bool $customer ): void {
		$thread = (string) $owner['thread_id'];
		$team   = (int) $owner['team_id'];
		$read   = $this->threads->get( $thread, $team );
		if ( null === $read ) {
			throw new DomainException( 'stale_thread' );
		}
		if ( $customer && ConversationState::Human !== $read->state ) {
			$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $read->version );
			( $this->enqueue )( $next );
			return;
		}
		// Con una persona atendiendo el bot calla, y si responde una asesora no hay nada que decirle a la clienta: queda como nota interna.
		$this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'system', 'event', $texts['label'] . ' ' . $text, Delivery::Internal ), $read->version );
	}

	/**
	 * Resultado interno.
	 *
	 * @param string $outcome Resultado.
	 * @param bool   $confirm Si la confirmación del pedido debe quedar escrita (y se repara en una repetición).
	 * @return array{outcome:string,confirm:bool}
	 */
	private function done( string $outcome, bool $confirm = false ): array {
		return array(
			'outcome' => $outcome,
			'confirm' => $confirm,
		);
	}

	/**
	 * Escribe en el pedido lo que no cabe en la transacción de la base: la confirmación con su origen y su fecha. Es idempotente, así
	 * que una repetición también repara un primer intento que cayó entre el commit y esta escritura.
	 *
	 * @param int                                $order_id Pedido.
	 * @param array{outcome:string,confirm:bool} $result Resultado de la transacción.
	 * @param string                             $origin Origen.
	 * @throws RuntimeException Si no se pudo escribir la confirmación.
	 */
	private function repair( int $order_id, array $result, string $origin ): void {
		if ( ! $result['confirm'] ) {
			return;
		}
		if ( ! $this->ledger->confirm( $order_id, $origin, $this->clock->now()->getTimestamp() ) ) {
			throw new RuntimeException( 'delivery_confirm_failed' );
		}
		if ( self::CONFIRMED === $result['outcome'] ) {
			try {
				$this->ledger->note( $order_id, 'Chat: la entrega quedó confirmada (' . ( self::ORIGIN_CUSTOMER === $origin ? 'clienta por el chat' : 'asesora' ) . '). Cobro, preparación y despacho siguen siendo estados aparte.' );
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
	}
}

<?php
/**
 * Confirmación de un pedido contraentrega antes de despacharlo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Domain\Sales\CodConfirmation;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Pide a la clienta que confirme un pedido contraentrega antes de despacharlo, y lo deja para revisión si no responde a tiempo.
 *
 * Reglas:
 * - Apagado por defecto: sin la bandera no hace ninguna lectura ni escritura.
 * - Solo pedidos contraentrega con envío, activos y sin despachar. Recogida, pedidos sin envío y los que ya no están activos se
 *   excluyen. El pedido nunca se modifica salvo la marca de estado (`ledger['mark']`) y una nota privada.
 * - Es un mensaje de servicio (finalidad `shipping`): una pregunta con dos opciones y nada comercial. El canal decide si se puede
 *   escribir en ese momento (ventana y permiso de la finalidad); si no se puede, no se escribe nada y se reintenta.
 * - Una pregunta por pedido, de por vida: la fila `asked` se escribe con una escritura condicional en la misma transacción que
 *   el mensaje. Un barrido repetido, un evento repetido o dos procesos no preguntan otra vez.
 * - Confirmar deja el pedido «listo para despacho». Sin respuesta dentro del plazo, o si no se pudo escribir a la clienta dentro del
 *   plazo desde el pedido, queda «para revisión» con aviso al equipo. Pedir cambios, dudar o querer cancelar también pasa a
 *   revisión. **Nada de esto cancela, reembolsa ni cambia el estado del pedido de WooCommerce.**
 * - Si ya se guardó una guía de despacho sin confirmación, el pedido pasa a revisión con aviso (el despacho no se deshace aquí).
 * - Una respuesta tardía de la clienta sobre un pedido en revisión no lo libera: avisa al equipo. Solo una asesora libera.
 * - Titularidad: solo por el hilo que el chat vinculó al pedido (`ledger['owner']`). El mensaje solo dice el número del pedido.
 *
 * Contrato del libro `$ledger` (adaptador por escribir; funciones con estos nombres):
 * - `order( int ): ?array{id,number,status,method,kind,created_at,dispatched,customer_id}`: relee el pedido con el CRUD, sin
 *   escribir. `method` es el id del método de pago, `kind` es `ship` si lleva envío, `dispatched` es true con guía válida.
 * - `owner( int, array ): ?array{thread_id,team_id,channel}`: hilo con titularidad comprobada (la regla de `DeliveryLedger::owner`).
 * - `row( int, bool = false ): ?array{state,reason,thread_id,asked_at}`: fila del pedido; con bloqueo si el segundo valor es true.
 * - `move( int $order, ?string $expected, string $state, string $reason, string $thread, string $origin, int $actor, int $at ): bool`:
 *   escritura condicional dentro de la transacción en curso. `expected` null inserta (falla si ya existe); si no, solo actualiza si
 *   la fila sigue en ese estado. Con el mismo estado y el mismo motivo devuelve false (no repite).
 * - `mark( int $order, string $state, string $reason, string $origin, int $at ): bool`: marca privada del pedido (listo para despacho
 *   o para revisión). No cambia el estado de WooCommerce.
 * - `alert( int $order, string $reason ): void`: aviso al equipo fuera del hilo (secundario: una falla no deshace nada).
 * - `note( int $order, string $text ): void`: nota privada del pedido (secundaria).
 * - `unasked( int $limit, int $days, Closure $due_of ): list<int>`: pedidos contraentrega sin fila que valen una lectura.
 * - `pending( int $limit, Closure $due_of ): list<int>`: pedidos con fila `asked`; `due_of` recibe la fila y dice si ya venció.
 */
final class ConfirmCod {
	public const OFF       = 'off';
	public const INVALID   = 'invalid';
	public const IGNORED   = 'ignored';
	public const EXCLUDED  = 'excluded';
	public const INACTIVE  = 'inactive';
	public const NO_WINDOW = 'no_window';
	public const UNOWNED   = 'unowned';
	public const BLOCKED   = 'blocked';
	public const HELD      = 'held';
	public const ASKED     = 'asked';
	public const PENDING   = 'pending';
	public const DUPLICATE = 'duplicate';
	public const NOT_ASKED = 'not_asked';
	public const CONFIRMED = 'confirmed';
	public const REVIEWED  = 'reviewed';
	public const LATE      = 'late';
	public const UNCLEAR   = 'unclear';
	public const PROCEED   = 'proceed';
	public const STOPPED   = 'stopped';
	/** El pedido ya salió: no hay nada que confirmar, y si faltaba la confirmación queda para revisión. */
	public const DISPATCHED = 'dispatched';

	/** Funciones que debe traer el libro. */
	private const LEDGER = array( 'order', 'owner', 'row', 'move', 'mark', 'alert', 'note', 'unasked', 'pending' );
	/**
	 * Funciones opcionales del libro (reserva de existencias):
	 * - `hold( int $order, string $action, int $until, int $at ): bool`: `take`, `keep` o `release`, condicional y dentro de la
	 *   transacción en curso; false si la acción ya no aplica (`CodConfirmation::hold_allows`). Idempotente.
	 * - `hold_state( int ): ?string`: `held`, `kept`, `released` o null.
	 * - `stock( int ): ?bool`: si hoy alcanza la existencia de todas las líneas, o null si no se pudo leer. Solo lectura.
	 */
	private const OPTIONAL = array( 'hold', 'hold_state', 'stock' );
	/** Estados de pedido en que no hay nada que confirmar. */
	private const INACTIVE_STATUSES = array( 'pending', 'failed', 'cancelled', 'refunded', 'trash', 'draft', 'auto-draft', 'checkout-draft', 'completed' );
	/** Veces que se relee el hilo si otra persona lo cambia entre la lectura y el mensaje. */
	private const ATTEMPTS = 3;
	/** Antigüedad máxima del pedido que el barrido mira, en días. */
	private const SWEEP_DAYS = 30;
	/** Motivo de espera del hilo. */
	private const WAIT_REASON = 'cod_review';
	/** Un mensaje enriquecido sin tarjeta no usa ningún enlace: el anfitrión solo cumple el contrato de `RichMessage`. */
	private const NO_HOST = 'bsc.invalid';
	/** Secciones que debe traer `cod-confirm.md`. */
	private const SECTIONS = array( 'ask', 'confirmed', 'review_ack', 'team_no_reply', 'team_declined', 'team_unreachable', 'team_dispatched', 'team_late', 'note_confirmed', 'note_confirmed_advisor', 'note_review', 'team_late_payment', 'note_late_payment' );

	/**
	 * Funciones del libro, ya validadas.
	 *
	 * @var array<string,Closure>
	 */
	private array $ledger;

	/**
	 * Reúne el libro del pedido, los puertos y las barreras de configuración.
	 *
	 * @param array<string,callable> $ledger Libro del pedido (contrato en la descripción de la clase).
	 * @param ConversationStore      $threads Historial.
	 * @param UnitOfWork             $work Transacción compartida.
	 * @param ReplyComposer          $copy Textos aprobados (`cod-confirm.md`).
	 * @param Clock                  $clock Reloj.
	 * @param Closure                $enqueue Entrega duradera del mensaje del bot: recibe el hilo ya actualizado, la pregunta con sus opciones (o null) y la finalidad.
	 * @param Closure                $enabled Interruptor del módulo. Apagado por defecto, se lee en cada llamada.
	 * @param Closure                $allows Recibe canal, hilo, equipo y finalidad y dice si ahora se puede escribir a la clienta (ventana y permiso).
	 * @param Closure                $hours Plazo en horas de la confirmación (entero de 1 a 168), o null si no está configurado.
	 * @param Closure|null           $deposit Porcentaje de anticipo configurado (entero de 0 a 90), o null si no hay. Opcional.
	 * @throws InvalidArgumentException Si falta una función del libro.
	 */
	public function __construct(
		array $ledger,
		private readonly ConversationStore $threads,
		private readonly UnitOfWork $work,
		private readonly ReplyComposer $copy,
		private readonly Clock $clock,
		private readonly Closure $enqueue,
		private readonly Closure $enabled,
		private readonly Closure $allows,
		private readonly Closure $hours,
		private readonly ?Closure $deposit = null
	) {
		$this->ledger = array();
		foreach ( self::LEDGER as $name ) {
			if ( ! isset( $ledger[ $name ] ) || ! is_callable( $ledger[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_ledger' );
			}
			$this->ledger[ $name ] = Closure::fromCallable( $ledger[ $name ] );
		}
		// Reserva de existencias (PAGO02): opcional, pero `hold` y `hold_state` van juntas; `stock` solo la usa el pago tardío.
		if ( isset( $ledger['hold'] ) !== isset( $ledger['hold_state'] ) ) {
			throw new InvalidArgumentException( 'invalid_ledger' );
		}
		foreach ( self::OPTIONAL as $name ) {
			if ( isset( $ledger[ $name ] ) ) {
				if ( ! is_callable( $ledger[ $name ] ) ) {
					throw new InvalidArgumentException( 'invalid_ledger' );
				}
				$this->ledger[ $name ] = Closure::fromCallable( $ledger[ $name ] );
			}
		}
	}

	/**
	 * Si hoy se puede ofrecer contraentrega: módulo encendido y plazo válido configurado. Sin configuración devuelve false y no lee
	 * ni escribe nada más. Lo consulta quien arma las opciones de pago; esta clase no decide el método de pago.
	 */
	public function offered(): bool {
		return CodConfirmation::offered( ( $this->enabled )(), ( $this->hours )() );
	}

	/**
	 * Anticipo configurado para un pedido, en centavos. Null si no hay anticipo válido configurado, si el pedido no se lee o si no
	 * trae total. Es una cifra para mostrar y cobrar por el flujo de pago existente: aquí no se cobra nada.
	 *
	 * @param int $order_id Pedido.
	 */
	public function deposit_for( int $order_id ): ?int {
		if ( null === $this->deposit || ! ( $this->enabled )() || $order_id < 1 ) {
			return null;
		}
		$order = ( $this->ledger['order'] )( $order_id );
		return is_array( $order ) && is_int( $order['total_cents'] ?? null ) ? CodConfirmation::deposit_cents( $order['total_cents'], ( $this->deposit )() ) : null;
	}

	/**
	 * Un pago verificado llegó para un pedido. Si su reserva ya se había liberado y la existencia no alcanza (o no se pudo leer), el
	 * pedido pasa a revisión con aviso al equipo y caso abierto: se detiene el despacho y NO se reembolsa ni se cancela nada; la
	 * conciliación del cobro sigue su camino (`ReconcileOrder`) y una persona decide. En cualquier otro caso no hace nada. Se puede
	 * repetir: la revisión por pago tardío se escribe una sola vez.
	 *
	 * @param int $order_id Pedido con pago verificado por el servidor.
	 * @return string OFF, IGNORED, PROCEED, STOPPED o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y se puede repetir.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	public function late_payment( int $order_id ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		if ( ! isset( $this->ledger['hold_state'] ) ) {
			return self::PROCEED;
		}
		$order = ( $this->ledger['order'] )( $order_id );
		if ( ! is_array( $order ) || (int) ( $order['created_at'] ?? 0 ) < 1 ) {
			return self::IGNORED;
		}
		$hold = ( $this->ledger['hold_state'] )( $order_id );
		$hold = is_string( $hold ) ? $hold : null;
		// La existencia solo se mira si la reserva se liberó: es lo único que puede detener el despacho.
		$stock = CodConfirmation::HOLD_RELEASED === $hold && isset( $this->ledger['stock'] ) ? ( $this->ledger['stock'] )( $order_id ) : null;
		if ( 'proceed' === CodConfirmation::late_payment( $hold, is_bool( $stock ) ? $stock : null ) ) {
			return self::PROCEED;
		}
		$owner  = ( $this->ledger['owner'] )( $order_id, $order );
		$thread = is_array( $owner ) ? (string) $owner['thread_id'] : '';
		$team   = is_array( $owner ) ? (int) $owner['team_id'] : 0;
		$result = $this->transact(
			function () use ( $order_id, $order, $thread, $team ): array {
				$row = ( $this->ledger['row'] )( $order_id, true );
				return $this->enter_review( $order_id, $order, is_array( $row ) ? (string) $row['state'] : null, '' !== $thread ? $thread : ( is_array( $row ) ? (string) $row['thread_id'] : '' ), $team, CodConfirmation::LATE_PAYMENT, CodConfirmation::ORIGIN_SYSTEM );
			}
		);
		$this->after( $order_id, $result );
		return self::DUPLICATE === $result['outcome'] ? self::DUPLICATE : self::STOPPED;
	}

	/**
	 * Pregunta con sus dos respuestas rápidas. La referencia depende del pedido: un botón solo vale para esa pregunta.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto de la pregunta.
	 * @throws InvalidArgumentException Si el mensaje no cumple los límites de `RichMessage`.
	 */
	public static function question( int $order_id, string $text ): RichMessage {
		return RichMessage::build(
			'cod-' . $order_id,
			$text,
			null,
			array(
				array(
					'key'   => CodConfirmation::REPLY_CONFIRM,
					'title' => 'Confirmo',
				),
				array(
					'key'   => CodConfirmation::REPLY_CHANGE,
					'title' => 'Necesito cambios',
				),
			),
			array( self::NO_HOST )
		);
	}

	/**
	 * Texto del mensaje: la pregunta y sus opciones numeradas, para que la clienta pueda contestar «1» o «2» sin botones.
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
	 * Secciones de `cod-confirm.md` con el pedido ya sustituido.
	 *
	 * @param ReplyComposer $copy Textos aprobados.
	 * @param string        $label Número visible con almohadilla.
	 * @return array<string,string>
	 * @throws DomainException Si falta una sección.
	 */
	public static function sections( ReplyComposer $copy, string $label ): array {
		$text  = $copy->render( 'cod-confirm', array( 'order' => $label ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( self::SECTIONS as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new DomainException( 'missing_section' );
			}
		}
		return $out;
	}

	/**
	 * Recorre los pedidos contraentrega que toca preguntar o pasar a revisión. Lo cuelga `Module::periodic()`. Cada pedido se aísla:
	 * la falla de uno no detiene a los demás y se cuenta como `failed`.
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
		$window = CodConfirmation::window( ( $this->hours )() );
		if ( null === $window ) {
			return array();
		}
		$now    = $this->clock->now()->getTimestamp();
		$counts = array();
		$ids    = array_merge(
			( $this->ledger['pending'] )(
				$limit,
				static fn( array $row ): bool => CodConfirmation::ASKED === ( $row['state'] ?? '' ) && CodConfirmation::reply_by( (int) ( $row['asked_at'] ?? 0 ), $window ) <= $now
			),
			( $this->ledger['unasked'] )(
				$limit,
				self::SWEEP_DAYS,
				static fn( array $order ): bool => CodConfirmation::is_cod( $order['method'] ?? null ) && 'ship' === ( $order['kind'] ?? '' ) && ! in_array( $order['status'] ?? '', self::INACTIVE_STATUSES, true )
			)
		);
		foreach ( array_slice( array_values( array_unique( array_map( 'intval', $ids ) ) ), 0, $limit ) as $order_id ) {
			try {
				$result = $this->handle( $order_id );
			} catch ( Throwable $error ) {
				$result = 'failed';
			}
			$counts[ $result ] = ( $counts[ $result ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/**
	 * Hace lo que toca con un pedido: pedir la confirmación, esperar, o pasarlo a revisión. Se puede repetir sin efecto, y es el punto
	 * de entrada tanto del barrido como del evento de pedido nuevo y del de guía guardada.
	 *
	 * @param int $order_id Pedido.
	 * @return string OFF, IGNORED, EXCLUDED, INACTIVE, NO_WINDOW, UNOWNED, BLOCKED, HELD, ASKED, PENDING, DUPLICATE, REVIEWED o DISPATCHED.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y el siguiente barrido lo reintenta.
	 */
	public function handle( int $order_id ): string {
		if ( ! ( $this->enabled )() || $order_id < 1 ) {
			return self::OFF;
		}
		$order = ( $this->ledger['order'] )( $order_id );
		if ( ! is_array( $order ) || (int) ( $order['created_at'] ?? 0 ) < 1 ) {
			return self::IGNORED;
		}
		if ( ! CodConfirmation::is_cod( $order['method'] ?? null ) || 'ship' !== ( $order['kind'] ?? '' ) ) {
			return self::EXCLUDED;
		}
		if ( in_array( $order['status'] ?? '', self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		$window = CodConfirmation::window( ( $this->hours )() );
		if ( null === $window ) {
			return self::NO_WINDOW;
		}
		$now = $this->clock->now()->getTimestamp();
		$row = ( $this->ledger['row'] )( $order_id );
		if ( is_array( $row ) && CodConfirmation::ASKED !== $row['state'] ) {
			return self::DUPLICATE;
		}
		if ( true === ( $order['dispatched'] ?? false ) ) {
			// Ya salió sin confirmación: no hay nada que pedir. Se avisa una sola vez y el despacho no se toca.
			$this->review( $order_id, $order, $row, CodConfirmation::DISPATCHED );
			return self::DISPATCHED;
		}
		if ( is_array( $row ) ) {
			if ( CodConfirmation::reply_by( (int) $row['asked_at'], $window ) <= $now ) {
				return $this->review( $order_id, $order, $row, CodConfirmation::NO_REPLY );
			}
			return self::PENDING;
		}
		$result = $this->ask( $order_id, $order );
		if ( in_array( $result, array( self::UNOWNED, self::BLOCKED, self::HELD ), true )
			&& CodConfirmation::ask_by( (int) $order['created_at'], $window ) <= $now ) {
			return $this->review( $order_id, $order, null, CodConfirmation::UNREACHABLE );
		}
		return $result;
	}

	/**
	 * Trata la pulsación de una de las dos opciones de la pregunta.
	 *
	 * @param int    $order_id Pedido al que dice responder el botón.
	 * @param string $wire_id Identificador del botón recibido del canal.
	 * @param string $thread_id Hilo por el que llegó la respuesta.
	 * @return string Los de `record()`, más INVALID si el botón no es de esta pregunta.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y se puede repetir.
	 */
	public function handle_button( int $order_id, string $wire_id, string $thread_id ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		try {
			$choice = self::question( max( 1, $order_id ), '-' )->resolve( $wire_id );
		} catch ( InvalidArgumentException $error ) {
			$choice = null;
		}
		return null === $choice ? self::INVALID : $this->record( $order_id, $choice, CodConfirmation::ORIGIN_CUSTOMER, $thread_id );
	}

	/**
	 * Trata un texto libre de la clienta cuando hay una confirmación abierta en su hilo. Un texto que no se entiende no confirma
	 * nada y no escribe nada: devuelve UNCLEAR para que quien llama lo pase a una asesora.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $text Texto recibido.
	 * @param string $thread_id Hilo por el que llegó.
	 * @return string Los de `record()`, más UNCLEAR.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function reply_text( int $order_id, string $text, string $thread_id ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$row = ( $this->ledger['row'] )( $order_id );
		if ( ! is_array( $row ) || $row['thread_id'] !== $thread_id || CodConfirmation::ASKED !== $row['state'] ) {
			return self::NOT_ASKED;
		}
		$choice = CodConfirmation::interpret( $text );
		return null === $choice ? self::UNCLEAR : $this->record( $order_id, $choice, CodConfirmation::ORIGIN_CUSTOMER, $thread_id );
	}

	/**
	 * Confirma por una asesora que habló con la clienta. Es la única forma de liberar un pedido en revisión.
	 *
	 * @param int $order_id Pedido.
	 * @param int $actor_id Asesora.
	 * @return string Los de `record()`.
	 * @throws RuntimeException Si falla una lectura o escritura.
	 */
	public function confirm_by_advisor( int $order_id, int $actor_id ): string {
		return $this->record( $order_id, CodConfirmation::REPLY_CONFIRM, CodConfirmation::ORIGIN_ADVISOR, '', $actor_id );
	}

	/**
	 * Registra una respuesta ya resuelta: la clienta por el chat o una asesora que habló con ella.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $choice `confirm` o `change` (una asesora solo confirma).
	 * @param string $origin `customer_chat` o `advisor`.
	 * @param string $thread_id Hilo por el que llegó la respuesta (vacío si es una asesora).
	 * @param int    $actor_id Asesora, obligatoria si el origen es `advisor`.
	 * @return string OFF, INVALID, IGNORED, EXCLUDED, INACTIVE, DISPATCHED, NOT_ASKED, UNOWNED, CONFIRMED, REVIEWED, LATE o DUPLICATE.
	 * @throws RuntimeException Si falla una lectura o escritura: nada queda a medias y se puede repetir.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	public function record( int $order_id, string $choice, string $origin, string $thread_id, int $actor_id = 0 ): string {
		if ( ! ( $this->enabled )() ) {
			return self::OFF;
		}
		$advisor = CodConfirmation::ORIGIN_ADVISOR === $origin;
		$valid   = $order_id > 0
			&& ( $advisor ? ( $actor_id > 0 && CodConfirmation::REPLY_CONFIRM === $choice ) : ( CodConfirmation::ORIGIN_CUSTOMER === $origin && 0 === $actor_id
				&& in_array( $choice, array( CodConfirmation::REPLY_CONFIRM, CodConfirmation::REPLY_CHANGE ), true ) && 1 === preg_match( '/^[A-Za-z0-9-]{36}$/D', $thread_id ) ) );
		if ( ! $valid ) {
			return self::INVALID;
		}
		$order = ( $this->ledger['order'] )( $order_id );
		if ( ! is_array( $order ) ) {
			return self::IGNORED;
		}
		if ( ! CodConfirmation::is_cod( $order['method'] ?? null ) || 'ship' !== ( $order['kind'] ?? '' ) ) {
			return self::EXCLUDED;
		}
		if ( in_array( $order['status'] ?? '', self::INACTIVE_STATUSES, true ) ) {
			return self::INACTIVE;
		}
		if ( true === ( $order['dispatched'] ?? false ) ) {
			return self::DISPATCHED;
		}
		$row   = ( $this->ledger['row'] )( $order_id );
		$owner = null;
		if ( ! $advisor ) {
			if ( ! is_array( $row ) || $row['thread_id'] !== $thread_id ) {
				return self::NOT_ASKED;
			}
			$owner = ( $this->ledger['owner'] )( $order_id, $order );
			if ( ! is_array( $owner ) || $owner['thread_id'] !== $thread_id ) {
				return self::UNOWNED;
			}
		}
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			try {
				$result = $this->work->run( fn(): array => $this->apply( $order_id, $order, $owner, $choice, $origin, $actor_id ) );
				$this->after( $order_id, $result );
				return $result['outcome'];
			} catch ( DomainException $error ) {
				// Otra persona cambió el hilo: la transacción se revirtió completa. Se relee y se repite.
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'cod_confirm_failed' );
	}

	/**
	 * Pide la confirmación. Si no se puede ahora no escribe nada.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @throws RuntimeException Si falla la persistencia.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	private function ask( int $order_id, array $order ): string {
		$owner = ( $this->ledger['owner'] )( $order_id, $order );
		if ( ! is_array( $owner ) ) {
			return self::UNOWNED;
		}
		if ( true !== ( $this->allows )( $owner['channel'], $owner['thread_id'], (int) $owner['team_id'], CodConfirmation::PURPOSE ) ) {
			return self::BLOCKED;
		}
		$texts    = self::sections( $this->copy, self::label( $order, $order_id ) );
		$question = self::question( $order_id, $texts['ask'] );
		$thread   = (string) $owner['thread_id'];
		$team     = (int) $owner['team_id'];
		$failure  = null;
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
					function () use ( $order_id, $thread, $team, $read, $question ): string {
						$at = $this->clock->now()->getTimestamp();
						if ( ! ( $this->ledger['move'] )( $order_id, null, CodConfirmation::ASKED, '', $thread, CodConfirmation::ORIGIN_SYSTEM, 0, $at ) ) {
							return self::DUPLICATE;
						}
						$this->hold( $order_id, CodConfirmation::HOLD_TAKE, $at );
						$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', self::body( $question ), Delivery::Pending ), $read->version );
						( $this->enqueue )( $next, $question, CodConfirmation::PURPOSE );
						return self::ASKED;
					}
				);
			} catch ( DomainException $error ) {
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'cod_confirm_failed' );
	}

	/**
	 * Pasa el pedido a revisión con aviso al equipo. Una sola vez por pedido: repetirlo no escribe nada.
	 *
	 * @param int                      $order_id Pedido.
	 * @param array<string,mixed>      $order Lectura del pedido.
	 * @param array<string,mixed>|null $row Fila `asked` leída, o null si no hay.
	 * @param string                   $reason Motivo (`CodConfirmation::NO_REPLY`, `UNREACHABLE`, `DISPATCHED`).
	 * @throws RuntimeException Si falla la persistencia.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	private function review( int $order_id, array $order, ?array $row, string $reason ): string {
		$owner  = ( $this->ledger['owner'] )( $order_id, $order );
		$thread = is_array( $row ) ? (string) $row['thread_id'] : ( is_array( $owner ) ? (string) $owner['thread_id'] : '' );
		$team   = is_array( $owner ) ? (int) $owner['team_id'] : 0;
		$result = $this->transact(
			fn(): array => $this->enter_review( $order_id, $order, null === $row ? null : CodConfirmation::ASKED, $thread, $team, $reason, CodConfirmation::ORIGIN_SYSTEM )
		);
		$this->after( $order_id, $result );
		return self::DUPLICATE === $result['outcome'] ? self::DUPLICATE : self::REVIEWED;
	}

	/**
	 * Aplica una respuesta dentro de la transacción.
	 *
	 * @param int                      $order_id Pedido.
	 * @param array<string,mixed>      $order Lectura del pedido.
	 * @param array<string,mixed>|null $owner Titularidad (null si es una asesora).
	 * @param string                   $choice `confirm` o `change`.
	 * @param string                   $origin Origen.
	 * @param int                      $actor_id Asesora o cero.
	 * @return array{outcome:string,state:string,reason:string,origin:string,at:int,section:string}
	 */
	private function apply( int $order_id, array $order, ?array $owner, string $choice, string $origin, int $actor_id ): array {
		$row    = ( $this->ledger['row'] )( $order_id, true );
		$state  = is_array( $row ) ? (string) $row['state'] : null;
		$thread = is_array( $owner ) ? (string) $owner['thread_id'] : ( is_array( $row ) ? (string) $row['thread_id'] : '' );
		$team   = is_array( $owner ) ? (int) $owner['team_id'] : 0;
		$now    = $this->clock->now()->getTimestamp();
		$none   = array(
			'outcome' => self::DUPLICATE,
			'state'   => '',
			'reason'  => '',
			'origin'  => $origin,
			'at'      => $now,
			'section' => '',
		);
		if ( CodConfirmation::REPLY_CHANGE === $choice ) {
			if ( CodConfirmation::REVIEW === $state || ! CodConfirmation::can_move( $state, CodConfirmation::REVIEW, $origin ) ) {
				return $none;
			}
			return $this->enter_review( $order_id, $order, $state, $thread, $team, CodConfirmation::DECLINED, $origin, true );
		}
		if ( CodConfirmation::REPLY_CONFIRM === $choice && CodConfirmation::ORIGIN_CUSTOMER === $origin && CodConfirmation::REVIEW === $state ) {
			// Tardía: el pedido sigue en revisión y solo una asesora lo libera. Se avisa una vez.
			if ( ! ( $this->ledger['move'] )( $order_id, CodConfirmation::REVIEW, CodConfirmation::REVIEW, CodConfirmation::LATE, $thread, $origin, 0, $now ) ) {
				return $none;
			}
			$this->team_event( $thread, $team, self::label( $order, $order_id ), 'team_late' );
			return array(
				'outcome' => self::LATE,
				'state'   => '',
				'reason'  => '',
				'origin'  => $origin,
				'at'      => $now,
				'section' => '',
			);
		}
		if ( ! CodConfirmation::can_move( $state, CodConfirmation::CONFIRMED, $origin ) || CodConfirmation::CONFIRMED === $state ) {
			return $none;
		}
		if ( ! ( $this->ledger['move'] )( $order_id, $state, CodConfirmation::CONFIRMED, '', $thread, $origin, $actor_id, $now ) ) {
			return $none;
		}
		( $this->ledger['mark'] )( $order_id, CodConfirmation::CONFIRMED, '', $origin, $now );
		$this->hold( $order_id, CodConfirmation::HOLD_KEEP, $now );
		if ( CodConfirmation::ORIGIN_CUSTOMER === $origin ) {
			$this->say( $thread, $team, self::label( $order, $order_id ), 'confirmed' );
		}
		return array(
			'outcome' => self::CONFIRMED,
			'state'   => CodConfirmation::CONFIRMED,
			'reason'  => '',
			'origin'  => $origin,
			'at'      => $now,
			'section' => CodConfirmation::ORIGIN_CUSTOMER === $origin ? 'note_confirmed' : 'note_confirmed_advisor',
		);
	}

	/**
	 * Escribe el paso a revisión, la marca del pedido y los avisos del hilo. Debe correr dentro de la transacción.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param string|null         $expected Estado esperado de la fila (null si no hay fila).
	 * @param string              $thread Hilo, o vacío si no se conoce.
	 * @param int                 $team Equipo.
	 * @param string              $reason Motivo.
	 * @param string              $origin Origen.
	 * @param bool                $acknowledge Si se responde a la clienta con el acuse.
	 * @return array{outcome:string,state:string,reason:string,origin:string,at:int,section:string}
	 */
	private function enter_review( int $order_id, array $order, ?string $expected, string $thread, int $team, string $reason, string $origin, bool $acknowledge = false ): array {
		$now = $this->clock->now()->getTimestamp();
		if ( ! ( $this->ledger['move'] )( $order_id, $expected, CodConfirmation::REVIEW, $reason, $thread, $origin, 0, $now ) ) {
			return array(
				'outcome' => self::DUPLICATE,
				'state'   => '',
				'reason'  => '',
				'origin'  => $origin,
				'at'      => $now,
				'section' => '',
			);
		}
		( $this->ledger['mark'] )( $order_id, CodConfirmation::REVIEW, $reason, $origin, $now );
		if ( CodConfirmation::NO_REPLY === $reason ) {
			// Venció sin respuesta: la reserva se libera una vez. Las demás revisiones la conservan hasta que una persona decida.
			$this->hold( $order_id, CodConfirmation::HOLD_RELEASE, $now );
		}
		$label   = self::label( $order, $order_id );
		$section = array(
			CodConfirmation::NO_REPLY     => 'team_no_reply',
			CodConfirmation::DECLINED     => 'team_declined',
			CodConfirmation::UNREACHABLE  => 'team_unreachable',
			CodConfirmation::DISPATCHED   => 'team_dispatched',
			CodConfirmation::LATE_PAYMENT => 'team_late_payment',
		)[ $reason ];
		if ( $acknowledge ) {
			$this->say( $thread, $team, $label, 'review_ack' );
		}
		$this->team_event( $thread, $team, $label, $section );
		return array(
			'outcome' => self::REVIEWED,
			'state'   => CodConfirmation::REVIEW,
			'reason'  => $reason,
			'origin'  => $origin,
			'at'      => $now,
			'section' => CodConfirmation::LATE_PAYMENT === $reason ? 'note_late_payment' : 'note_review',
		);
	}

	/**
	 * Acción sobre la reserva de existencias, dentro de la transacción en curso. Sin las funciones opcionales no hace nada. Solo
	 * actúa si el estado actual la permite, así repetirla (confirmación duplicada, doble vencimiento) deja una sola reserva.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $action `take`, `keep` o `release`.
	 * @param int    $at Momento (reloj inyectado).
	 */
	private function hold( int $order_id, string $action, int $at ): void {
		if ( ! isset( $this->ledger['hold'] ) ) {
			return;
		}
		$state = ( $this->ledger['hold_state'] )( $order_id );
		if ( ! CodConfirmation::hold_allows( is_string( $state ) ? $state : null, $action ) ) {
			return;
		}
		$window = CodConfirmation::window( ( $this->hours )() );
		( $this->ledger['hold'] )( $order_id, $action, CodConfirmation::hold_until( $at, $window ?? 0 ), $at );
	}

	/**
	 * Texto aprobado de una sección.
	 *
	 * @param string $label Número visible.
	 * @param string $section Sección.
	 * @throws DomainException Si falta la sección.
	 */
	private function text( string $label, string $section ): string {
		return self::sections( $this->copy, $label )[ $section ] ?? throw new DomainException( 'missing_section' );
	}

	/**
	 * Avisos secundarios, ya confirmada la transacción: una falla aquí no deshace el registro.
	 *
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $result Resultado de `apply()` o `enter_review()`.
	 */
	private function after( int $order_id, array $result ): void {
		if ( ! in_array( $result['outcome'], array( self::CONFIRMED, self::REVIEWED ), true ) ) {
			return;
		}
		try {
			if ( CodConfirmation::REVIEW === $result['state'] ) {
				( $this->ledger['alert'] )( $order_id, (string) $result['reason'] );
			}
			$order = ( $this->ledger['order'] )( $order_id );
			( $this->ledger['note'] )( $order_id, $this->text( self::label( is_array( $order ) ? $order : array(), $order_id ), (string) $result['section'] ) );
		} catch ( Throwable $error ) {
			return;
		}
	}

	/**
	 * Mensaje del bot a la clienta (acuse). Con una asesora atendiendo el hilo no se escribe nada.
	 *
	 * @param string $thread Hilo.
	 * @param int    $team Equipo.
	 * @param string $label Número visible.
	 * @param string $section Sección del texto.
	 * @throws DomainException Si otra ruta cambió el hilo.
	 */
	private function say( string $thread, int $team, string $label, string $section ): void {
		$read = '' === $thread ? null : $this->threads->get( $thread, $team );
		if ( null === $read || ConversationState::Human === $read->state ) {
			return;
		}
		$text = self::sections( $this->copy, $label )[ $section ];
		$next = $this->threads->append( $thread, $team, new Message( $read->sequence_no + 1, 'bot', 'text', $text, Delivery::Pending ), $read->version );
		( $this->enqueue )( $next, null, CodConfirmation::PURPOSE );
	}

	/**
	 * Aviso interno del hilo. Pasa el hilo a espera si estaba en bot o resuelto; con una asesora lo deja igual.
	 *
	 * @param string $thread Hilo, o vacío si no se conoce.
	 * @param int    $team Equipo.
	 * @param string $label Número visible.
	 * @param string $section Sección del texto.
	 * @throws DomainException Si otra ruta cambió el hilo.
	 */
	private function team_event( string $thread, int $team, string $label, string $section ): void {
		$read = '' === $thread ? null : $this->threads->get( $thread, $team );
		if ( null === $read ) {
			return;
		}
		$current = $this->wake( $read );
		$text    = $this->text( $label, $section );
		$this->threads->append( $thread, $team, new Message( $current->sequence_no + 1, 'system', 'event', $text, Delivery::Internal ), $current->version );
	}

	/**
	 * Pasa un hilo a espera si estaba en bot o resuelto, y lo guarda.
	 *
	 * @param Conversation $thread Hilo leído dentro de la transacción.
	 * @throws DomainException Si otra ruta cambió el hilo.
	 */
	private function wake( Conversation $thread ): Conversation {
		$current = $thread;
		if ( ConversationState::Resolved === $current->state ) {
			$next = $current->reopen();
			$this->threads->save( $next, $current->version );
			$current = $next;
		}
		if ( ConversationState::Bot !== $current->state ) {
			return $current;
		}
		$next = $current->request_human( self::WAIT_REASON, $this->clock->now() );
		$this->threads->save( $next, $current->version );
		return $next;
	}

	/**
	 * Corre una operación en transacción y la repite si el hilo cambió.
	 *
	 * @param Closure $operation Operación.
	 * @return array{outcome:string,state:string,reason:string,origin:string,at:int,section:string}
	 * @throws RuntimeException Si falla la persistencia.
	 * @throws DomainException Si el hilo no cede tras los intentos.
	 */
	private function transact( Closure $operation ): array {
		$failure = null;
		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			try {
				return $this->work->run( $operation );
			} catch ( DomainException $error ) {
				$failure = $error;
			}
		}
		throw $failure instanceof DomainException ? $failure : new RuntimeException( 'cod_confirm_failed' );
	}

	/**
	 * Número visible del pedido con almohadilla.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @param int                 $order_id Pedido.
	 */
	private static function label( array $order, int $order_id ): string {
		$number = (string) ( $order['number'] ?? '' );
		return '#' . ( '' !== $number ? $number : (string) $order_id );
	}
}

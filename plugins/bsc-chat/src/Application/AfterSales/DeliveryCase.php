<?php
/**
 * Cambio de destino de un pedido y casos de posventa con trazabilidad (VT14).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\AfterSales;

use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeZone;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Separa lo que el chat puede pedir, lo que una asesora puede aplicar y lo que pasa a un caso.
 *
 * Reglas:
 *
 * - **Apagado por defecto.** Sin la bandera no lee ni escribe nada.
 * - **Desde el chat** ({@see self::from_chat()}): solo la titular verificada del hilo y sobre un pedido suyo. Un cambio de destino de
 *   un pedido de envío activo, sin guía, sin despacho y sin pago en disputa sigue a `ChangeAddress` (solicitud para el equipo). Con
 *   guía o despacho se abre el caso {@see OpenIssue::ADDRESS_GUIDE}; con el pago en disputa, {@see OpenIssue::DISPUTE}.
 *   Cancelación, daño, garantía y devolución siempre se escalan con su motivo. La respuesta es una sección aprobada que no promete
 *   reembolso, cambio ni plazo; el caso lleva responsable y plazo interno (`OpenIssue`) y uno solo por pedido y motivo.
 * - **Revisión de la asesora** ({@see self::review()}): recalcula el flete con la tarifa del servidor. Si el total cambia, el
 *   resultado es `confirm` con los importes del servidor y nada se escribe hasta que la clienta acepte ese total.
 * - **Aplicación** ({@see self::apply()}): relee el pedido. Si llegó la guía, se despachó o el pago entró en disputa, rechaza la
 *   escritura tardía, devuelve el estado actual y abre el caso una sola vez. Si cambió cualquier otro dato desde la revisión
 *   (otra asesora aplicó antes, cambió el total) también rechaza. La escritura es condicional (`write` recibe la huella de la
 *   revisión y debe negarse si ya no coincide), así que dos asesoras en cualquier orden producen una sola escritura.
 * - **Traza.** Cada cambio aplicado y cada rechazo tardío dejan una entrada con quién, cuándo, pedido, huellas con clave del
 *   destino antes y después, flete y total antes y después. La dirección nunca va en la traza, en el resultado ni en el caso.
 *
 * Contrato de las operaciones (`$ops`), que conecta el montaje:
 *
 * - `facts( int $order ): ?array{customer_id:int,status:string,kind:string,guide:bool,disputed:bool,shipping:int,total:int,destination:string}`
 *   lectura del servidor; importes en la unidad mínima de la moneda; `destination` es la huella con clave del destino actual.
 * - `quote( int $order, string $address ): ?array{shipping:int,total:int}` flete y total que resultarían con el destino nuevo.
 * - `write( int $order, string $address, string $snapshot, array $quote ): bool` aplica el destino y el flete solo si
 *   `self::snapshot()` del pedido releído dentro del bloqueo sigue igual a `$snapshot`; si no, no escribe y devuelve false.
 * - `incident( int $order, string $reason, string $thread ): string` abre el caso (`OpenIssue::open` con origen de la clienta).
 * - `audit( array $entry ): void` guarda la entrada de la traza.
 * - `fingerprint( string $address ): string` huella con clave de una dirección, la misma que usa `facts`.
 */
final class DeliveryCase {
	public const OFF       = 'off';
	public const REFUSED   = 'refused';
	public const CHANGE    = 'change';
	public const ESCALATED = 'escalated';
	public const BLOCKED   = 'blocked';
	public const READY     = 'ready';
	public const CONFIRM   = 'confirm';
	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const STALE     = 'stale';

	/** Temas que llegan desde el chat. */
	public const TOPIC_ADDRESS  = 'address_change';
	public const TOPIC_CANCEL   = 'cancellation';
	public const TOPIC_DAMAGED  = 'damaged';
	public const TOPIC_WARRANTY = 'warranty';
	public const TOPIC_RETURN   = 'return_request';

	/** Tema de posventa y motivo del caso que abre. */
	private const AFTER_SALES = array(
		self::TOPIC_CANCEL   => OpenIssue::CANCELLATION,
		self::TOPIC_DAMAGED  => OpenIssue::DAMAGED,
		self::TOPIC_WARRANTY => OpenIssue::WARRANTY,
		self::TOPIC_RETURN   => OpenIssue::RETURN_ITEM,
	);

	/** Estados desde los que el pedido sigue activo. */
	private const ACTIVE = array( 'pending', 'failed', 'on-hold', 'processing', 'preparing' );

	/** Estados que ya cuentan como despachados. */
	private const DISPATCHED = array( 'shipped', 'completed' );

	/** Operaciones que el montaje debe conectar. */
	private const OPS = array( 'facts', 'quote', 'write', 'incident', 'audit', 'fingerprint' );

	/**
	 * Operaciones ya como funciones.
	 *
	 * @var array<string,Closure>
	 */
	private array $ops;

	/** @var Closure():mixed Interruptor del módulo. */
	private Closure $enabled;

	/** @var Closure(string):mixed Clienta verificada del hilo. */
	private Closure $customer;

	/** @var Closure(int):mixed Si la persona del equipo puede aplicar cambios de destino. */
	private Closure $staff;

	/**
	 * Recibe el reloj, las operaciones y los resolutores.
	 *
	 * @param Clock                  $clock Reloj.
	 * @param array<string,callable> $ops Operaciones (ver el contrato de la clase).
	 * @param callable               $enabled `fn(): bool`, se lee en cada llamada. Apagado por defecto.
	 * @param callable               $customer `fn( string $thread ): ?int` clienta verificada (`LinkThreads::recognise`).
	 * @param callable               $staff `fn( int $actor ): bool` si la persona puede aplicar el cambio.
	 * @throws InvalidArgumentException Si falta una operación.
	 */
	public function __construct( private readonly Clock $clock, array $ops, callable $enabled, callable $customer, callable $staff ) {
		$out = array();
		foreach ( self::OPS as $name ) {
			if ( ! isset( $ops[ $name ] ) || ! is_callable( $ops[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_ops' );
			}
			$out[ $name ] = Closure::fromCallable( $ops[ $name ] );
		}
		$this->ops      = $out;
		$this->enabled  = Closure::fromCallable( $enabled );
		$this->customer = Closure::fromCallable( $customer );
		$this->staff    = Closure::fromCallable( $staff );
	}

	/**
	 * Huella de la lectura del pedido que decide si una escritura sigue vigente. No contiene la dirección, solo su huella.
	 *
	 * @param array<string,mixed> $facts Lectura validada.
	 */
	public static function snapshot( array $facts ): string {
		return hash(
			'sha256',
			implode(
				'|',
				array(
					'vt14',
					(string) $facts['status'],
					(string) $facts['kind'],
					true === $facts['guide'] ? '1' : '0',
					true === $facts['disputed'] ? '1' : '0',
					(string) $facts['shipping'],
					(string) $facts['total'],
					(string) $facts['destination'],
				)
			)
		);
	}

	/**
	 * Decide qué hacer con lo que pidió la clienta por el chat.
	 *
	 * @param string $thread Hilo.
	 * @param mixed  $order_id Pedido.
	 * @param string $topic Tema (`TOPIC_*`).
	 * @return array{status:string,reason:string,section:string,case:string,due_at:string} `section` es la sección aprobada de
	 *         `order-status.md` que se le responde (vacía en `change`: responde `ChangeAddress`). `case` es el motivo del caso.
	 */
	public function from_chat( string $thread, mixed $order_id, string $topic ): array {
		if ( ! $this->on() ) {
			return self::chat( self::OFF, '', '' );
		}
		$customer = $this->verified( $thread );
		if ( null === $customer ) {
			return self::chat( self::REFUSED, 'unverified', 'login' );
		}
		$facts = is_int( $order_id ) && $order_id > 0 ? $this->read( $order_id ) : null;
		if ( null === $facts || $facts['customer_id'] !== $customer ) {
			return self::chat( self::REFUSED, 'not_found', 'not_found' );
		}
		if ( isset( self::AFTER_SALES[ $topic ] ) ) {
			return $this->escalate( $order_id, self::AFTER_SALES[ $topic ], $thread, 'unavailable' );
		}
		if ( self::TOPIC_ADDRESS !== $topic ) {
			return self::chat( self::REFUSED, 'invalid', 'unavailable' );
		}
		$block = self::blocker( $facts );
		return match ( $block ) {
			null                    => self::chat( self::CHANGE, '', '' ),
			'pickup'                => self::chat( self::REFUSED, 'pickup', 'pickup' ),
			'closed'                => self::chat( self::REFUSED, 'closed', 'address_closed' ),
			OpenIssue::DISPUTE      => $this->escalate( $order_id, OpenIssue::DISPUTE, $thread, 'link_paying_stale' ),
			default                 => $this->escalate( $order_id, OpenIssue::ADDRESS_GUIDE, $thread, 'address_dispatched' ),
		};
	}

	/**
	 * Revisión de la asesora: recalcula flete y total con el destino nuevo y dice si hace falta la confirmación de la clienta.
	 *
	 * @param int    $actor Persona del equipo.
	 * @param int    $order_id Pedido.
	 * @param string $address Dirección nueva (de la solicitud de `ChangeAddress`).
	 * @return array{status:string,reason:string,snapshot:string,before:array{shipping:int,total:int},after:array{shipping:int,total:int},state:array<string,mixed>}
	 */
	public function review( int $actor, int $order_id, #[SensitiveParameter] string $address ): array {
		$gate = $this->gate( $actor, $order_id );
		if ( is_array( $gate ) && isset( $gate['status'] ) ) {
			return $gate;
		}
		$facts = $gate['facts'];
		if ( null !== self::blocker( $facts ) ) {
			return self::team( self::BLOCKED, (string) self::blocker( $facts ), $facts );
		}
		if ( $this->same_destination( $facts, $address ) ) {
			return self::team( self::UNCHANGED, '', $facts );
		}
		$quote = $this->quote( $order_id, $address );
		if ( null === $quote ) {
			return self::team( self::REFUSED, 'no_quote', $facts );
		}
		return self::team( $quote['total'] === $facts['total'] ? self::READY : self::CONFIRM, '', $facts, $quote );
	}

	/**
	 * Aplica el destino nuevo si nada cambió desde la revisión. Con otro total exige `$confirmed_total` igual al total del servidor.
	 *
	 * @param int      $actor Persona del equipo.
	 * @param string   $thread Hilo de la clienta (para el caso si llegó la guía).
	 * @param int      $order_id Pedido.
	 * @param string   $address Dirección nueva.
	 * @param string   $snapshot Huella devuelta por `review()`.
	 * @param int|null $confirmed_total Total que la clienta aceptó, o null si no hubo confirmación.
	 * @return array{status:string,reason:string,snapshot:string,before:array{shipping:int,total:int},after:array{shipping:int,total:int},state:array<string,mixed>,case:string}
	 */
	public function apply( int $actor, string $thread, int $order_id, #[SensitiveParameter] string $address, string $snapshot, ?int $confirmed_total = null ): array {
		$gate = $this->gate( $actor, $order_id );
		if ( is_array( $gate ) && isset( $gate['status'] ) ) {
			return $gate + array( 'case' => '' );
		}
		$facts = $gate['facts'];
		if ( null !== self::blocker( $facts ) ) {
			return $this->late( $actor, $thread, $order_id, $facts, (string) self::blocker( $facts ) );
		}
		if ( $this->same_destination( $facts, $address ) ) {
			// Reintento de un cambio que ya quedó: nada se escribe ni se traza dos veces.
			return self::team( self::UNCHANGED, '', $facts ) + array( 'case' => '' );
		}
		if ( ! hash_equals( self::snapshot( $facts ), $snapshot ) ) {
			return $this->late( $actor, $thread, $order_id, $facts, 'changed' );
		}
		$quote = $this->quote( $order_id, $address );
		if ( null === $quote ) {
			return self::team( self::REFUSED, 'no_quote', $facts ) + array( 'case' => '' );
		}
		$confirmed = $quote['total'] !== $facts['total'];
		if ( $confirmed && $confirmed_total !== $quote['total'] ) {
			// El importe que vale es el del servidor: otro número, o ninguno, vuelve a pedir la confirmación.
			return self::team( self::CONFIRM, null === $confirmed_total ? '' : 'total_mismatch', $facts, $quote ) + array( 'case' => '' );
		}
		try {
			$written = true === ( $this->ops['write'] )( $order_id, $address, $snapshot, $quote );
		} catch ( Throwable ) {
			return self::team( self::REFUSED, 'unavailable', $facts ) + array( 'case' => '' );
		}
		if ( ! $written ) {
			$fresh = $this->read( $order_id ) ?? $facts;
			return $this->late( $actor, $thread, $order_id, $fresh, self::blocker( $fresh ) ?? 'changed' );
		}
		$this->trace( 'destination.changed', $actor, $order_id, $facts, $quote, $this->print( $address ), $confirmed ? 'confirmed_total' : '' );
		return self::team( self::APPLIED, '', $facts, $quote ) + array( 'case' => '' );
	}

	/**
	 * Escritura tardía: no se aplica, se traza, se devuelve el estado actual y, si el pedido ya tiene guía o el pago está en disputa,
	 * se abre el caso una sola vez (`OpenIssue` decide por pedido y motivo).
	 *
	 * @param int                 $actor Persona del equipo.
	 * @param string              $thread Hilo.
	 * @param int                 $order_id Pedido.
	 * @param array<string,mixed> $facts Lectura actual.
	 * @param string              $why Motivo del rechazo.
	 * @return array<string,mixed>
	 */
	private function late( int $actor, string $thread, int $order_id, array $facts, string $why ): array {
		$case = in_array( $why, array( 'guide', 'dispatched' ), true ) ? OpenIssue::ADDRESS_GUIDE : ( OpenIssue::DISPUTE === $why ? OpenIssue::DISPUTE : '' );
		if ( '' !== $case ) {
			try {
				( $this->ops['incident'] )( $order_id, $case, $thread );
			} catch ( Throwable ) {
				$case = '';
			}
		}
		$this->trace( 'destination.stale', $actor, $order_id, $facts, null, '', $why );
		return self::team( self::STALE, $why, $facts ) + array( 'case' => $case );
	}

	/**
	 * Bandera, permiso y lectura comunes a la revisión y la aplicación.
	 *
	 * @param int $actor Persona.
	 * @param int $order_id Pedido.
	 * @return array<string,mixed> Un resultado de rechazo (con `status`) o `['facts' => ...]`.
	 */
	private function gate( int $actor, int $order_id ): array {
		$empty = array(
			'status'   => self::OFF,
			'reason'   => '',
			'snapshot' => '',
			'before'   => array(
				'shipping' => 0,
				'total'    => 0,
			),
			'after'    => array(
				'shipping' => 0,
				'total'    => 0,
			),
			'state'    => array(),
		);
		if ( ! $this->on() ) {
			return $empty;
		}
		if ( $actor < 1 || ! $this->allowed( $actor ) ) {
			return array_merge( $empty, array( 'status' => self::REFUSED, 'reason' => 'forbidden' ) );
		}
		$facts = $order_id > 0 ? $this->read( $order_id ) : null;
		if ( null === $facts ) {
			return array_merge( $empty, array( 'status' => self::REFUSED, 'reason' => 'not_found' ) );
		}
		return array( 'facts' => $facts );
	}

	/**
	 * Abre el caso y arma la respuesta a la clienta.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo de `OpenIssue`.
	 * @param string $thread Hilo.
	 * @param string $section Sección aprobada.
	 * @return array{status:string,reason:string,section:string,case:string,due_at:string}
	 */
	private function escalate( int $order_id, string $reason, string $thread, string $section ): array {
		try {
			$outcome = ( $this->ops['incident'] )( $order_id, $reason, $thread );
		} catch ( Throwable ) {
			$outcome = '';
		}
		if ( OpenIssue::OPENED !== $outcome && OpenIssue::DUPLICATE !== $outcome ) {
			return self::chat( self::REFUSED, 'unavailable', 'unavailable' );
		}
		$due = OpenIssue::OPENED === $outcome ? OpenIssue::deadline( $reason, $this->clock->now() )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ) : '';
		return self::chat( self::ESCALATED, OpenIssue::OPENED === $outcome ? '' : 'duplicate', $section, $reason, $due );
	}

	/**
	 * Por qué el destino ya no se puede cambiar, o null si sí.
	 *
	 * @param array<string,mixed> $facts Lectura validada.
	 * @return string|null `closed`, `pickup`, `guide`, `dispatched` o `payment_dispute`.
	 */
	private static function blocker( array $facts ): ?string {
		$status = $facts['status'];
		if ( ! in_array( $status, self::ACTIVE, true ) && ! in_array( $status, self::DISPATCHED, true ) ) {
			return 'closed';
		}
		if ( 'pickup' === $facts['kind'] ) {
			return 'pickup';
		}
		if ( 'ship' !== $facts['kind'] ) {
			return 'closed';
		}
		if ( true === $facts['guide'] ) {
			return 'guide';
		}
		if ( in_array( $status, self::DISPATCHED, true ) ) {
			return 'dispatched';
		}
		if ( true === $facts['disputed'] ) {
			return OpenIssue::DISPUTE;
		}
		return null;
	}

	/**
	 * Lectura del pedido validada, o null si no existe, no responde o trae algo inválido.
	 *
	 * @param int $order_id Pedido.
	 * @return array<string,mixed>|null
	 */
	private function read( int $order_id ): ?array {
		try {
			$facts = ( $this->ops['facts'] )( $order_id );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_array( $facts ) ) {
			return null;
		}
		$ints  = array( 'customer_id', 'shipping', 'total' );
		$texts = array( 'status', 'kind', 'destination' );
		foreach ( $ints as $key ) {
			if ( ! isset( $facts[ $key ] ) || ! is_int( $facts[ $key ] ) || $facts[ $key ] < 0 ) {
				return null;
			}
		}
		foreach ( $texts as $key ) {
			if ( ! isset( $facts[ $key ] ) || ! is_string( $facts[ $key ] ) || 1 !== preg_match( '/^[a-z0-9_-]{1,128}$/D', $facts[ $key ] ) ) {
				return null;
			}
		}
		if ( ! isset( $facts['guide'], $facts['disputed'] ) || ! is_bool( $facts['guide'] ) || ! is_bool( $facts['disputed'] ) ) {
			return null;
		}
		return array_intersect_key( $facts, array_flip( array_merge( $ints, $texts, array( 'guide', 'disputed' ) ) ) );
	}

	/**
	 * Flete y total del servidor con el destino nuevo, o null si no se pudo calcular.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $address Dirección.
	 * @return array{shipping:int,total:int}|null
	 */
	private function quote( int $order_id, #[SensitiveParameter] string $address ): ?array {
		try {
			$quote = ( $this->ops['quote'] )( $order_id, $address );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_array( $quote ) || ! isset( $quote['shipping'], $quote['total'] ) || ! is_int( $quote['shipping'] ) || ! is_int( $quote['total'] )
			|| $quote['shipping'] < 0 || $quote['total'] < $quote['shipping'] ) {
			return null;
		}
		return array(
			'shipping' => $quote['shipping'],
			'total'    => $quote['total'],
		);
	}

	/**
	 * Si la dirección nueva es el destino que el pedido ya tiene.
	 *
	 * @param array<string,mixed> $facts Lectura.
	 * @param string              $address Dirección.
	 */
	private function same_destination( array $facts, #[SensitiveParameter] string $address ): bool {
		$print = $this->print( $address );
		return '' !== $print && hash_equals( $facts['destination'], $print );
	}

	/**
	 * Huella con clave de la dirección, o vacío si la operación falla.
	 *
	 * @param string $address Dirección.
	 */
	private function print( #[SensitiveParameter] string $address ): string {
		try {
			$print = ( $this->ops['fingerprint'] )( $address );
		} catch ( Throwable ) {
			return '';
		}
		return is_string( $print ) && 1 === preg_match( '/^[a-z0-9_-]{1,128}$/D', $print ) ? $print : '';
	}

	/**
	 * Entrada de la traza. Secundaria: si el almacén falla, el resultado no cambia.
	 *
	 * @param string                             $event Evento.
	 * @param int                                $actor Persona.
	 * @param int                                $order_id Pedido.
	 * @param array<string,mixed>                $facts Lectura antes del cambio.
	 * @param array{shipping:int,total:int}|null $quote Flete y total después, o null si no hubo cambio.
	 * @param string                             $after Huella del destino nuevo, o vacío.
	 * @param string                             $note Motivo corto.
	 */
	private function trace( string $event, int $actor, int $order_id, array $facts, ?array $quote, string $after, string $note ): void {
		try {
			( $this->ops['audit'] )(
				array(
					'event'           => $event,
					'order_id'        => $order_id,
					'actor_id'        => $actor,
					'at'              => $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
					'before'          => $facts['destination'],
					'after'           => '' !== $after ? $after : $facts['destination'],
					'shipping_before' => $facts['shipping'],
					'shipping_after'  => null === $quote ? $facts['shipping'] : $quote['shipping'],
					'total_before'    => $facts['total'],
					'total_after'     => null === $quote ? $facts['total'] : $quote['total'],
					'note'            => $note,
				)
			);
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/** Si el módulo está encendido. Ante un error se asume apagado. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Si la persona puede aplicar cambios de destino. Ante un error, no.
	 *
	 * @param int $actor Persona.
	 */
	private function allowed( int $actor ): bool {
		try {
			return true === ( $this->staff )( $actor );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Clienta verificada del hilo, o null.
	 *
	 * @param string $thread Hilo.
	 */
	private function verified( string $thread ): ?int {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) ) {
			return null;
		}
		try {
			$customer = ( $this->customer )( $thread );
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $customer ) && $customer > 0 ? $customer : null;
	}

	/**
	 * Resultado hacia la clienta.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param string $section Sección aprobada.
	 * @param string $case Motivo del caso.
	 * @param string $due Plazo interno del caso recién abierto.
	 * @return array{status:string,reason:string,section:string,case:string,due_at:string}
	 */
	private static function chat( string $status, string $reason, string $section, string $case = '', string $due = '' ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'section' => $section,
			'case'    => $case,
			'due_at'  => $due,
		);
	}

	/**
	 * Resultado hacia la asesora: estado actual del pedido sin la dirección.
	 *
	 * @param string                             $status Estado.
	 * @param string                             $reason Motivo.
	 * @param array<string,mixed>                $facts Lectura.
	 * @param array{shipping:int,total:int}|null $quote Flete y total con el destino nuevo.
	 * @return array{status:string,reason:string,snapshot:string,before:array{shipping:int,total:int},after:array{shipping:int,total:int},state:array<string,mixed>}
	 */
	private static function team( string $status, string $reason, array $facts, ?array $quote = null ): array {
		$before = array(
			'shipping' => $facts['shipping'],
			'total'    => $facts['total'],
		);
		return array(
			'status'   => $status,
			'reason'   => $reason,
			'snapshot' => self::snapshot( $facts ),
			'before'   => $before,
			'after'    => $quote ?? $before,
			'state'    => array(
				'status'   => $facts['status'],
				'guide'    => $facts['guide'],
				'disputed' => $facts['disputed'],
				'shipping' => $facts['shipping'],
				'total'    => $facts['total'],
			),
		);
	}
}

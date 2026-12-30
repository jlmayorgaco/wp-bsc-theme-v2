<?php
/**
 * Solicitud de cambio de dirección de un pedido.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\TrackingLedger;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Recoge la dirección nueva de un pedido ya pagado o en preparación y la deja como **solicitud para el equipo**: nunca la aplica sola.
 *
 * Reglas:
 *
 * - **Identidad.** Solo una cuenta verificada (`$customer`, que el montaje conecta a `LinkThreads::recognise`; un vínculo por código
 *   no identifica, CX04). Sin ella no se lee el pedido, no se dice si existe y se ofrece el acceso de verificación de SALE06.
 * - **Titularidad.** El pedido debe tener como cliente a esa cuenta. Uno ajeno, de invitada o inexistente da la misma respuesta
 *   («no encuentro ese pedido») y no escribe nada.
 * - **Antes del despacho.** La solicitud se guarda, el hilo pasa a una asesora (en bot o resuelto va a espera con el motivo
 *   {@see self::REASON}; en espera o atendido conserva su estado), el equipo recibe un aviso interno y el pedido recibe una nota
 *   privada. Ni el aviso ni la nota llevan la dirección. El pedido de WooCommerce no se modifica: una persona del equipo decide.
 * - **Despacho.** Una guía válida de una transportadora autorizada, el estado `shipped` o `completed` o una entrega confirmada
 *   cuentan como despachado: no se admite y se explica. Un pedido cancelado, reembolsado, de recogida o sin envío tampoco la admite.
 * - **Repetición.** La misma dirección es `duplicate` (sin fila, aviso ni nota) también entre dos procesos. Otra dirección del mismo
 *   pedido actualiza la solicitud y avisa una vez más. Hay una sola solicitud por pedido.
 * - **Privacidad.** La dirección se guarda cifrada (el almacén la cifra con la fila como contexto) y vence a los
 *   {@see self::RETENTION_DAYS} días. La respuesta a la clienta nunca la repite.
 * - **Atomicidad.** La solicitud, la espera del hilo y el aviso se confirman juntos: si algo falla, no queda nada a medias.
 * - **Apagado por defecto.** Sin la bandera del módulo no lee ni escribe nada.
 */
final class ChangeAddress {
	/** Motivo de espera que ve la asesora al abrir la bandeja. */
	public const REASON = 'address_change';

	/** Días que se conserva la solicitud. */
	public const RETENTION_DAYS = 30;

	/** Solicitudes que ve la asesora por hilo. */
	private const PER_THREAD = 20;

	/** Lote de una purga. */
	private const BATCH = 100;

	/** Intentos si otra ruta cambia el hilo entre la lectura y la escritura. */
	private const ATTEMPTS = 2;

	/** Largo de una dirección, en caracteres. */
	private const MIN_ADDRESS = 8;
	private const MAX_ADDRESS = 200;

	/** Lo que no puede ir en una dirección: enlaces, correos, marcado y marcadores de plantilla o del guardia. */
	private const FORBIDDEN = '/https?:|www\.|@|[<>`]|\{\{|\}\}|\[\[|\]\]/i';

	/** Estados desde los que el pedido sigue activo. */
	private const ACTIVE = array( 'pending', 'failed', 'on-hold', 'processing', 'preparing' );

	/** Estados que ya cuentan como despachados. */
	private const DISPATCHED = array( 'shipped', 'completed' );

	/** Secciones que el catálogo debe traer completas. Sin ellas no se toma la solicitud. */
	private const SECTIONS = array( 'login', 'not_found', 'unavailable', 'address_requested', 'address_updated', 'address_duplicate', 'address_dispatched', 'address_closed', 'address_invalid', 'pickup', 'team_note', 'team_note_preparing', 'team_note_updated', 'order_note', 'order_note_resolved', 'order_note_expired' );

	/** Todos los marcadores de `order-status.md`. */
	private const MARKERS = array( 'order', 'tracking', 'url' );

	/**
	 * Operaciones del almacén de solicitudes, ya como funciones.
	 *
	 * @var array{save:Closure,for_thread:Closure,purge:Closure,resolve:Closure}
	 */
	private array $vault;

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Identidad verificada de la clienta del hilo.
	 *
	 * @var Closure(string):mixed
	 */
	private Closure $customer;

	/**
	 * Enlace de verificación.
	 *
	 * @var Closure():mixed
	 */
	private Closure $access;

	/**
	 * Recibe los puertos, el almacén y los resolutores.
	 *
	 * Contrato del almacén (la capa de infraestructura lo implementa con la misma conexión que la unidad de trabajo, para que
	 * la solicitud, la espera y el aviso se confirmen juntos):
	 *
	 * - `save( order_id, thread_id, customer_id, address, created, expires ): array{outcome:string,id:int}`, con `created`,
	 *   `updated` (ya había una solicitud de ese pedido con otra dirección) o `duplicate` (la misma dirección). Una sola fila
	 *   por pedido, decidida por una clave única, también entre dos conexiones. La dirección se guarda cifrada con el
	 *   identificador de la fila como contexto y solo se compara por huella con clave. Otra clienta sobre el mismo pedido lanza.
	 * - `for_thread( thread_id, limit, now_unix ): list<array{id:int,order_id:int,customer_id:int,address:string,created_at:string,expires_at:string}>`,
	 *   solo las vigentes (`expires_at` posterior a `now_unix`): una vencida y aún sin purgar no se muestra.
	 * - `purge( now_unix, limit ): list<int>` borra lo vencido y devuelve los pedidos de las filas borradas.
	 * - `resolve( request_id, thread_id ): int` borra la solicitud (ya atendida) y devuelve su pedido, o cero si no era de ese hilo.
	 *
	 * @param ConversationStore      $store Historial condicional por versión.
	 * @param UnitOfWork             $work Transacción compartida con el almacén.
	 * @param Clock                  $clock Reloj.
	 * @param ReplyComposer          $copy Plantillas aprobadas (`order-status.md`).
	 * @param TrackingLedger         $ledger Lectura del pedido y nota privada (`Infrastructure\Store\Tracking`).
	 * @param array<string,callable> $vault Operaciones del almacén.
	 * @param callable               $customer `fn( string $thread ): ?int` con la clienta verificada del hilo (`LinkThreads::recognise`).
	 * @param callable               $enabled `fn(): bool` interruptor del módulo, se lee en cada llamada. Apagado por defecto.
	 * @param callable               $access `fn(): ?string` con el enlace HTTPS de verificación de SALE06.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ReplyComposer $copy,
		private readonly TrackingLedger $ledger,
		array $vault,
		callable $customer,
		callable $enabled,
		callable $access
	) {
		$ops = array();
		foreach ( array( 'save', 'for_thread', 'purge', 'resolve' ) as $name ) {
			if ( ! isset( $vault[ $name ] ) || ! is_callable( $vault[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
			$ops[ $name ] = Closure::fromCallable( $vault[ $name ] );
		}
		$this->vault    = $ops;
		$this->customer = Closure::fromCallable( $customer );
		$this->enabled  = Closure::fromCallable( $enabled );
		$this->access   = Closure::fromCallable( $access );
	}

	/**
	 * Registra la solicitud de cambio de dirección de un pedido de la clienta verificada del hilo.
	 *
	 * Resultado: `status` `requested`, `updated`, `duplicate`, `refused` u `off`; `reason` vacío o `unverified`, `not_found`,
	 * `dispatched`, `closed`, `pickup`, `invalid_address`, `no_thread`, `unavailable`, `busy`; `message` siempre un texto aprobado
	 * (vacío si está apagado o falta el catálogo); `access` el enlace de verificación solo cuando la clienta no está verificada.
	 *
	 * @param string $thread_id Conversación.
	 * @param int    $team Equipo autorizado.
	 * @param mixed  $order_id Pedido de WooCommerce (entero mayor que cero).
	 * @param mixed  $address Dirección nueva que escribió la clienta.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	public function handle( string $thread_id, int $team, mixed $order_id, #[SensitiveParameter] mixed $address ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', '', '' );
		}
		try {
			$this->texts( '#0' );
		} catch ( Throwable ) {
			return self::result( 'refused', 'unavailable', '' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return $this->refuse( 'no_thread', 'unavailable', '#0' );
		}
		$customer = $this->verified( $thread_id );
		if ( null === $customer ) {
			return self::result( 'refused', 'unverified', $this->say( 'login', '#0' ), $this->safe_url() );
		}
		if ( ! is_int( $order_id ) || $order_id < 1 ) {
			return $this->refuse( 'not_found', 'not_found', '#0' );
		}
		try {
			$order = $this->ledger->order( $order_id );
		} catch ( Throwable ) {
			return $this->refuse( 'unavailable', 'unavailable', '#0' );
		}
		// Ajeno, de invitada o inexistente: la misma respuesta, sin escribir nada.
		if ( null === $order || $order['customer_id'] !== $customer ) {
			return $this->refuse( 'not_found', 'not_found', '#0' );
		}
		$number = '#' . ( 1 === preg_match( '/^[A-Za-z0-9-]{1,20}$/D', (string) $order['number'] ) ? (string) $order['number'] : (string) $order_id );
		$closed = $this->closed_reason( $order );
		if ( null !== $closed ) {
			return $this->refuse( $closed[0], $closed[1], $number );
		}
		$clean = self::clean_address( $address );
		if ( null === $clean ) {
			return $this->refuse( 'invalid_address', 'address_invalid', $number );
		}
		$preparing = 'in_progress' === OnTracking::stages( $order )['preparation'];
		$request   = array(
			'order'     => $order_id,
			'customer'  => $customer,
			'address'   => $clean,
			'number'    => $number,
			'preparing' => $preparing,
		);
		for ( $attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt ) {
			try {
				$saved   = $this->work->run( fn(): array => $this->persist( $team, $thread_id, $request ) );
				$outcome = $saved['outcome'];
				if ( 'duplicate' !== $outcome ) {
					$this->annotate( $order_id, $number, $saved['id'], 'created' === $outcome );
				}
				return match ( $outcome ) {
					'duplicate' => self::result( 'duplicate', '', $this->say( 'address_duplicate', $number ) ),
					'updated'   => self::result( 'updated', '', $this->say( 'address_updated', $number ) ),
					default     => self::result( 'requested', '', $this->say( 'address_requested', $number ) ),
				};
			} catch ( DomainException ) {
				// Otra ruta cambió el hilo entre la lectura y la escritura: la transacción se revirtió completa y se relee.
				continue;
			} catch ( Throwable ) {
				break;
			}
		}
		return $this->refuse( 'busy', 'unavailable', $number );
	}

	/**
	 * Lee las solicitudes de un hilo para la asesora. Exige que el hilo sea del equipo que consulta.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo autorizado.
	 * @return list<array{id:int,order_id:int,customer_id:int,address:string,created_at:string,expires_at:string}>
	 */
	public function requests_for_thread( string $thread_id, int $team ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return array();
		}
		$out = array();
		foreach ( ( $this->vault['for_thread'] )( $thread_id, self::PER_THREAD, $this->clock->now()->getTimestamp() ) as $row ) {
			$out[] = array(
				'id'          => (int) $row['id'],
				'order_id'    => (int) $row['order_id'],
				'customer_id' => (int) $row['customer_id'],
				'address'     => (string) $row['address'],
				'created_at'  => (string) $row['created_at'],
				'expires_at'  => (string) $row['expires_at'],
			);
		}
		return $out;
	}

	/**
	 * Borra las solicitudes vencidas. Lo invoca la tarea periódica; no depende del interruptor para que la retención se cumpla siempre.
	 *
	 * @return int Solicitudes borradas en el lote.
	 */
	public function purge(): int {
		$gone = ( $this->vault['purge'] )( $this->clock->now()->getTimestamp(), self::BATCH );
		$gone = is_array( $gone ) ? array_values( array_unique( array_filter( array_map( 'intval', $gone ), static fn( int $id ): bool => $id > 0 ) ) ) : array();
		foreach ( $gone as $order_id ) {
			$this->settle( $order_id, 'order_note_expired' );
		}
		return count( $gone );
	}

	/**
	 * La asesora atendió la solicitud: se borra, se retira el aviso de bodega y el pedido deja la nota. No la aplica: la dirección del
	 * pedido la cambia una persona en Pedidos.
	 *
	 * @param string $thread_id Hilo de la solicitud.
	 * @param int    $team Equipo autorizado.
	 * @param int    $request_id Solicitud.
	 * @return bool True si la solicitud existía en ese hilo y quedó atendida.
	 */
	public function resolve_request( string $thread_id, int $team, int $request_id ): bool {
		if ( $request_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return false;
		}
		try {
			$order_id = (int) ( $this->vault['resolve'] )( $request_id, $thread_id );
		} catch ( Throwable ) {
			return false;
		}
		if ( $order_id < 1 ) {
			return false;
		}
		$this->settle( $order_id, 'order_note_resolved' );
		return true;
	}

	/**
	 * Retira el aviso de bodega y deja la nota. Secundaria: cada paso por separado, sin romper la retención.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $section Sección de la nota.
	 */
	private function settle( int $order_id, string $section ): void {
		try {
			$this->ledger->clear_address_change( $order_id );
		} catch ( Throwable $error ) {
			unset( $error );
		}
		try {
			$this->ledger->note( $order_id, $this->say( $section, '#' . $order_id ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Escribe la solicitud, la espera y el aviso dentro de la transacción.
	 *
	 * @param int                 $team Equipo.
	 * @param string              $thread_id Hilo.
	 * @param array<string,mixed> $request Pedido, clienta, dirección limpia, número visible y si está en preparación.
	 * @return array{outcome:string,id:int} `created`, `updated` o `duplicate`, y la solicitud.
	 * @throws InvalidArgumentException Si el hilo ya no existe o el almacén responde algo inválido. Un `DomainException` del almacén de hilos sube sin captura.
	 */
	private function persist( int $team, string $thread_id, array $request ): array {
		$thread = $this->store->get( $thread_id, $team );
		if ( null === $thread ) {
			throw new InvalidArgumentException( 'thread_gone' );
		}
		$now     = $this->clock->now();
		$saved   = ( $this->vault['save'] )( $request['order'], $thread_id, $request['customer'], $request['address'], $now, $now->modify( '+' . self::RETENTION_DAYS . ' days' ) );
		$outcome = is_array( $saved ) ? ( $saved['outcome'] ?? '' ) : '';
		if ( ! in_array( $outcome, array( 'created', 'updated', 'duplicate' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_store_result' );
		}
		$id = is_array( $saved ) ? (int) ( $saved['id'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			throw new InvalidArgumentException( 'invalid_store_result' );
		}
		if ( 'duplicate' === $outcome ) {
			return array(
				'outcome' => 'duplicate',
				'id'      => $id,
			);
		}
		$waiting = $this->escalate( $thread );
		$section = 'updated' === $outcome ? 'team_note_updated' : ( true === $request['preparing'] ? 'team_note_preparing' : 'team_note' );
		$this->store->append( $thread_id, $team, new Message( $waiting->sequence_no + 1, 'system', 'event', $this->say( $section, $request['number'] ), Delivery::Internal ), $waiting->version );
		return array(
			'outcome' => $outcome,
			'id'      => $id,
		);
	}

	/**
	 * Pasa un hilo a espera si estaba en bot o resuelto, y lo guarda. En espera o atendido lo devuelve igual.
	 *
	 * Un hilo resuelto se reabre y se pone en espera en dos pasos, cada uno con su versión.
	 *
	 * @param Conversation $thread Hilo leído dentro de la transacción.
	 * @throws DomainException Si otra ruta cambió el hilo.
	 */
	private function escalate( Conversation $thread ): Conversation {
		$current = $thread;
		if ( ConversationState::Resolved === $current->state ) {
			$next = $current->reopen();
			$this->store->save( $next, $current->version );
			$current = $next;
		}
		if ( ConversationState::Bot !== $current->state ) {
			return $current;
		}
		$next = $current->request_human( self::REASON, $this->clock->now() );
		$this->store->save( $next, $current->version );
		return $next;
	}

	/**
	 * Por qué el pedido no admite el cambio, o nulo si sí. Cobro, preparación, despacho y entrega son estados distintos.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{0:string,1:string}|null Motivo y sección que lo explica.
	 */
	private function closed_reason( array $order ): ?array {
		$status = (string) $order['status'];
		if ( ! in_array( $status, self::ACTIVE, true ) && ! in_array( $status, self::DISPATCHED, true ) ) {
			return array( 'closed', 'address_closed' );
		}
		if ( 'pickup' === $order['kind'] ) {
			return array( 'pickup', 'pickup' );
		}
		if ( 'ship' !== $order['kind'] ) {
			return array( 'closed', 'address_closed' );
		}
		$stages = OnTracking::stages( $order );
		if ( in_array( $status, self::DISPATCHED, true ) || 'dispatched' === $stages['dispatch'] || 'confirmed' === $stages['delivery'] ) {
			return array( 'dispatched', 'address_dispatched' );
		}
		return null;
	}

	/**
	 * Avisa a bodega y deja la nota del pedido. La marca lleva el instante y la solicitud, nunca la dirección; una actualización
	 * la renueva y no repite la nota. Secundarias: si fallan, la solicitud ya está.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $number Número visible.
	 * @param int    $request_id Solicitud.
	 * @param bool   $first Si es la primera vez que se solicita.
	 */
	private function annotate( int $order_id, string $number, int $request_id, bool $first ): void {
		try {
			$this->ledger->mark_address_change( $order_id, $this->clock->now()->getTimestamp(), $request_id );
		} catch ( Throwable $error ) {
			unset( $error );
		}
		if ( ! $first ) {
			return;
		}
		try {
			$this->ledger->note( $order_id, $this->say( 'order_note', $number ) );
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Rechazo con texto aprobado.
	 *
	 * @param string $reason Motivo.
	 * @param string $section Sección que lo explica.
	 * @param string $number Número visible del pedido.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	private function refuse( string $reason, string $section, string $number ): array {
		try {
			return self::result( 'refused', $reason, $this->say( $section, $number ) );
		} catch ( Throwable ) {
			return self::result( 'refused', 'unavailable', '' );
		}
	}

	/**
	 * Texto aprobado de una sección.
	 *
	 * @param string $name Sección.
	 * @param string $number Número visible, con almohadilla.
	 * @throws RuntimeException Si la sección no existe o está vacía.
	 */
	private function say( string $name, string $number ): string {
		$texts = $this->texts( $number );
		return $texts[ $name ];
	}

	/**
	 * Todas las secciones requeridas, ya con los marcadores puestos por la plantilla.
	 *
	 * @param string $number Número visible, con almohadilla.
	 * @return array<string,string>
	 * @throws RuntimeException Si falta o está vacía alguna.
	 */
	private function texts( string $number ): array {
		$text  = $this->copy->render( 'order-status', array_merge( array_fill_keys( self::MARKERS, '' ), array( 'order' => $number ) ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( self::SECTIONS as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new RuntimeException( 'section_missing' );
			}
		}
		return $out;
	}

	/** Si el módulo está encendido. Ante un error de lectura se asume apagado. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Comprueba que el hilo existe y es del equipo.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo.
	 */
	private function exists( string $thread_id, int $team ): bool {
		try {
			return null !== $this->store->get( $thread_id, $team );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Clienta verificada del hilo. Cualquier valor que no sea un entero mayor que cero (o un error) es «no verificada».
	 *
	 * @param string $thread_id Hilo.
	 */
	private function verified( string $thread_id ): ?int {
		try {
			$customer = ( $this->customer )( $thread_id );
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $customer ) && $customer >= 1 ? $customer : null;
	}

	/** Enlace de verificación, solo si es HTTPS, corto y sin caracteres de control ni marcado. */
	private function safe_url(): ?string {
		try {
			$url = ( $this->access )();
		} catch ( Throwable ) {
			return null;
		}
		return is_string( $url ) && strlen( $url ) <= 300 && 1 === preg_match( '#^https://[^\s<>"\'`{}\\\\\x00-\x1F\x7F]+$#D', $url ) ? $url : null;
	}

	/**
	 * Dirección limpia, o nulo si no sirve: texto UTF-8 de 8 a 200 caracteres, sin controles, enlaces, correos ni marcado, con
	 * letras y al menos dos palabras. Los espacios y saltos se reducen a un espacio.
	 *
	 * @param mixed $value Valor recibido.
	 */
	private static function clean_address( #[SensitiveParameter] mixed $value ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
			return null;
		}
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		$long  = mb_strlen( $clean, 'UTF-8' );
		if ( $long < self::MIN_ADDRESS || $long > self::MAX_ADDRESS || 1 === preg_match( self::FORBIDDEN, $clean )
			|| 1 !== preg_match( '/\p{L}/u', $clean ) || ! str_contains( $clean, ' ' ) ) {
			return null;
		}
		return $clean;
	}

	/**
	 * Resultado.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Motivo.
	 * @param string      $message Texto aprobado.
	 * @param string|null $access Enlace de verificación, solo si no está verificada.
	 * @return array{status:string,reason:string,message:string,access:?string}
	 */
	private static function result( string $status, string $reason, string $message, ?string $access = null ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'message' => $message,
			'access'  => $access,
		);
	}
}

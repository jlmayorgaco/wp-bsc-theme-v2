<?php
/**
 * Toma de un encargo estructurado.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Loyalty;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Application\Sales\FreeShippingGap;
use BSC\Chat\Application\Web\LeaveContact;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Loyalty\SpecialOrder;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Recoge un encargo (producto, cantidad, contacto y abono requerido), lo deja como solicitud para el equipo y pone
 * el hilo en espera con un aviso. Todo se decide sin modelo.
 *
 * Reglas:
 *
 * - **Sin promesas.** El asistente no dice precio ni fecha de llegada: los textos de `special-order.md` dicen que una
 *   asesora los confirma. La única cifra que puede salir es el abono requerido, y solo si la regla del tema o la
 *   configuración lo define; si no, el texto no menciona ninguna.
 * - **Producto.** Una referencia de catálogo (se lee el nombre de ese momento) o un nombre libre corto. El nombre pasa
 *   por el mismo filtro que NEG01: sin marcado, URL, instrucciones ni palabras que prometen equivalencia. Un producto
 *   que no se puede identificar no se guarda: se pide de nuevo.
 * - **Cantidad.** Entero de 1 a {@see SpecialOrder::MAX_QUANTITY}.
 * - **Contacto.** Una clienta con identidad verificada (la función `$customer`, que el montaje conecta a
 *   `LinkThreads::recognise`; un vínculo por código no la identifica) se guarda por su cuenta y no se pide teléfono. Si
 *   no está verificada hace falta un teléfono colombiano y su autorización explícita; se guarda como **no verificado**,
 *   igual que en WEB04. Cualquier valor de identidad que no sea un entero mayor que cero equivale a no verificada.
 * - **Repetición y actualización.** El mismo hilo y producto canónico (la referencia 12 y su nombre de catálogo son lo
 *   mismo) son un solo encargo pendiente, y lo decide la clave única del almacén, también entre dos conexiones. Repetir
 *   exactamente lo mismo da `duplicate`, sin fila ni aviso. Otra cantidad u otro contacto actualiza el encargo, avisa
 *   una vez como «actualizado» y no duplica. Un teléfono nuevo sigue sin verificar.
 * - **Límite.** Como máximo {@see self::MAX_PENDING} encargos pendientes por hilo y un límite de tasa por hilo. Al
 *   pasar el tope no guarda: responde con la plantilla `limit` y pasa el hilo a espera una sola vez.
 * - **Hilo.** Un hilo en bot o resuelto pasa a espera con el motivo `special_order`; uno en espera o atendido conserva su
 *   estado. Las notas al equipo llevan «Encargo nuevo #id» y no copian el texto libre: los datos se ven en el encargo,
 *   que sí tiene retención.
 * - **Atomicidad.** El encargo, la espera y el aviso se confirman juntos: si algo falla, no queda nada a medias.
 * - **Privacidad.** Producto libre, teléfono y nombre se guardan cifrados; el teléfono se busca por huella. Retención de
 *   {@see self::RETENTION_DAYS} días. Los encargos entran en la exportación y el borrado de la clienta o del teléfono.
 */
final class TakeSpecialOrder {
	/** Motivo de espera que ve la asesora al abrir la bandeja. */
	public const REASON = 'special_order';

	/** Versión del texto de autorización de `special-order.md`. Si el texto cambia, esta versión sube. */
	public const CONSENT_VERSION = 'special-order-1';

	/** Días que se conservan los datos del encargo. El texto de autorización lo declara. */
	public const RETENTION_DAYS = 90;

	/** Encargos pendientes por hilo. Más que esto lo atiende una asesora. */
	public const MAX_PENDING = 3;

	/** Tamaño máximo de un lote de exportación, borrado o purga. Quien llama repite hasta que el lote sea menor. */
	private const BATCH = 50;

	/** Solicitudes que ve la asesora por hilo. */
	private const PER_THREAD = 20;

	/** Intentos si otra ruta cambia el hilo entre la lectura y la escritura. */
	private const ATTEMPTS = 2;

	/** Secciones que el catálogo debe traer completas. Sin ellas no se toma el encargo. */
	private const SECTIONS = array( 'taken', 'taken_unverified', 'deposit_known', 'deposit_unknown', 'duplicate', 'need_product', 'need_quantity', 'need_phone', 'need_name', 'need_consent', 'consent', 'busy', 'unavailable', 'updated', 'updated_unverified', 'limit', 'rate_limited', 'unverified', 'team_note', 'team_note_unverified', 'team_note_updated', 'team_note_limit' );

	/** Palabras que prometen equivalencia o dirigen al modelo, sin acentos y en minúsculas. Es la misma lista de NEG01. */
	private const PROMISE = '/\b(?:igual(?:it[oa]s?|es)?|mism[oa]s?|identic[oa]s?|equivalen(?:te|tes|cia)|replicas?|clon(?:es)?|gemel[oa]s?|dupes?|sustituy\w*|sustitut[oa]s?|reemplaz\w*|exact[oa]s?|similar(?:es)?|idem|copias?|imitacion(?:es)?|version economica|misma funcion|lo mismo|ignor[ae]\w*|instruc\w*|system|revela\w*|reveal\w*|prompt|assistant|asistente|gratis)\b/u';

	/**
	 * Operaciones del almacén de encargos, ya como funciones.
	 *
	 * @var array{save:Closure,for_thread:Closure,export:Closure,erase:Closure,purge:Closure}
	 */
	private array $vault;

	/**
	 * Identidad verificada de la clienta del hilo.
	 *
	 * @var Closure(string):mixed
	 */
	private Closure $customer;

	/**
	 * Nombre de catálogo de una referencia.
	 *
	 * @var Closure(int):mixed
	 */
	private Closure $product;

	/**
	 * Abono requerido en centavos para un producto y una cantidad.
	 *
	 * @var Closure(?int,int):mixed
	 */
	private Closure $deposit;

	/**
	 * Persiste el aviso al equipo.
	 *
	 * @var Closure(Conversation,string):void
	 */
	private Closure $notify;

	/**
	 * Registra las operaciones de privacidad.
	 *
	 * @var Closure(string,int,int):void
	 */
	private Closure $audit;

	/**
	 * Consume un intento del hilo. Falso si se agotó.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $allow;

	/**
	 * Palabras que prometen precio, plazo o promoción en un nombre libre, sin acentos y en minúsculas. Se suman a
	 * `ToolRegistry::MONEY` (dinero, porcentajes, descuentos, cifras grandes, «mil», «pesos», «2x1»).
	 */
	private const PLAN = '/\b(?:manana|hoy|ayer|pronto|dias?|semanas?|mes(?:es)?|llega\w*|disponible\w*|entrega\w*|envio\w*|stock|fechas?|lunes|martes|miercoles|jueves|viernes|sabado|domingo|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre|mil|pesos?|precio\w*|valor|cuesta\w*|vale|gratis|descuento\w*|oferta\w*|promo\w*|combo|\d+\s*x\s*\d+)\b|\d{1,2}\s*[\/-]\s*\d{1,2}|[$%]/u';

	/**
	 * Recibe los puertos y los resolutores.
	 *
	 * El almacén llega como un arreglo de funciones con estos nombres y firmas (como en WEB04). La capa de
	 * infraestructura lo implementa con la misma conexión que la unidad de trabajo, para que el encargo, la espera y el
	 * aviso se confirmen juntos. Contrato: producto libre, teléfono y nombre se guardan cifrados con el identificador de
	 * la fila como contexto; el teléfono se busca por huella con clave; la repetición la deciden claves únicas sobre la
	 * huella de {@see SpecialOrder::key()}.
	 *
	 * - `save( SpecialOrder, max_pending ): array{outcome:string,id:int}`, con `created`, `updated` (ya había un encargo
	 *   pendiente de ese hilo y producto con otra cantidad u otro contacto: se actualiza), `duplicate` (idéntico: no
	 *   cambia nada) o `limit` (no existía y el hilo ya tiene `max_pending`: no guarda). Contar y guardar son atómicos
	 *   (bloqueo de las filas del hilo). Solo la clave duplicada es `duplicate`: cualquier otro error del almacén se lanza.
	 * - `for_thread( thread_id, limit ): list<array{product_ref:?int,product:string,quantity:int,deposit_cents:?int,customer_id:?int,phone:?string,name:?string,created_at:string,expires_at:string}>`.
	 * - `export( kind, value, limit ): list<array{id:string,label:string,value:string}>`, con `kind` `customer` (el
	 *   identificador como texto) o `phone` (normalizado), con la forma de OPS02. Va por lotes de {@see self::BATCH}.
	 * - `erase( kind, value, limit ): int`. Va por lotes: quien llama repite mientras devuelva el tamaño del lote.
	 * - `purge( now, limit ): int` borra lo vencido.
	 *
	 * @param ConversationStore                  $store Historial condicional por versión.
	 * @param UnitOfWork                         $work Transacción compartida con el almacén de encargos.
	 * @param Clock                              $clock Reloj.
	 * @param ReplyComposer                      $replies Catálogo de textos aprobados.
	 * @param array<string,callable>             $vault Operaciones del almacén de encargos.
	 * @param callable(string):mixed             $customer Cliente verificado del hilo (`LinkThreads::recognise`) o nulo.
	 * @param callable(int):mixed                $product Nombre de catálogo de una referencia, o nulo si no existe.
	 * @param callable(?int,int):mixed           $deposit Abono requerido en centavos de la regla del tema o la configuración, o nulo si no está definido.
	 * @param callable(Conversation,string):void $notify Persiste el aviso al equipo con su rótulo (corre dentro de la transacción).
	 * @param callable(string,int,int):void      $audit Registra una operación de privacidad: acción, actor y cantidad. Sin datos personales.
	 * @param callable(string):bool              $allow Consume un intento del hilo (límite de tasa, como WEB04); falso si superó el límite.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ReplyComposer $replies,
		array $vault,
		callable $customer,
		callable $product,
		callable $deposit,
		callable $notify,
		callable $audit,
		callable $allow
	) {
		$ops = array();
		foreach ( array( 'save', 'for_thread', 'export', 'erase', 'purge' ) as $name ) {
			if ( ! isset( $vault[ $name ] ) || ! is_callable( $vault[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
			$ops[ $name ] = Closure::fromCallable( $vault[ $name ] );
		}
		$this->vault    = $ops;
		$this->customer = Closure::fromCallable( $customer );
		$this->product  = Closure::fromCallable( $product );
		$this->deposit  = Closure::fromCallable( $deposit );
		$this->notify   = Closure::fromCallable( $notify );
		$this->audit    = Closure::fromCallable( $audit );
		$this->allow    = Closure::fromCallable( $allow );
	}

	/**
	 * Toma un encargo del hilo.
	 *
	 * Entrada: `product` (referencia entera o nombre), `quantity` y, si la clienta no está verificada, `phone`,
	 * `consent` (exactamente `true`) y `name` opcional. Resultado: `status` `taken`, `duplicate`, `needs` (falta o es
	 * inválido un dato: `missing` dice cuál y `message` lo pide) o `rejected` (`reason`: `no_thread`, `unavailable`,
	 * `busy`); `message` es siempre un texto aprobado.
	 *
	 * @param string              $thread_id Conversación.
	 * @param int                 $team Equipo autorizado.
	 * @param array<string,mixed> $input Datos que dio la clienta.
	 * @return array{status:string,reason:string,missing:string,message:string}
	 */
	public function handle( string $thread_id, int $team, #[SensitiveParameter] array $input ): array {
		try {
			$this->sections( array() );
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable', '', '' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return self::result( 'rejected', 'no_thread', '', $this->say( 'unavailable', array() ) );
		}
		if ( ! $this->permitted( $thread_id ) ) {
			return self::result( 'rejected', 'rate_limited', '', $this->say( 'rate_limited', array() ) );
		}
		$product = $this->resolve_product( $input['product'] ?? null );
		if ( null === $product ) {
			return self::result( 'needs', '', 'product', $this->say( 'need_product', array() ) );
		}
		$quantity = SpecialOrder::parse_quantity( $input['quantity'] ?? null );
		if ( null === $quantity ) {
			return self::result( 'needs', '', 'quantity', $this->say( 'need_quantity', array( 'quantity' => (string) SpecialOrder::MAX_QUANTITY ) ) );
		}
		$customer = $this->verified_customer( $thread_id );
		$phone    = null;
		$name     = null;
		if ( null === $customer ) {
			$phone = is_string( $input['phone'] ?? null ) ? LeaveContact::normalize_phone( $input['phone'] ) : null;
			if ( null === $phone ) {
				return self::result( 'needs', '', 'phone', $this->say( 'need_phone', array() ) );
			}
			if ( true !== ( $input['consent'] ?? null ) ) {
				return self::result( 'needs', '', 'consent', $this->say( 'need_consent', array() ) );
			}
			$name = self::contact_name( $input['name'] ?? null );
			if ( false === $name ) {
				return self::result( 'needs', '', 'name', $this->say( 'need_name', array() ) );
			}
		}
		$now = $this->clock->now();
		try {
			$order = new SpecialOrder(
				$thread_id,
				$product['ref'],
				$product['name'],
				$quantity,
				$this->required_deposit( $product['ref'], $quantity ),
				$customer,
				$phone,
				$name,
				null !== $phone,
				$now,
				$now->modify( '+' . self::RETENTION_DAYS . ' days' )
			);
		} catch ( InvalidArgumentException $error ) {
			return self::result( 'needs', '', 'product', $this->say( 'need_product', array() ) );
		}
		for ( $attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt ) {
			try {
				$saved = $this->work->run( fn(): array => $this->persist( $team, $order ) );
				return $this->answer( $saved['outcome'], $order );
			} catch ( DomainException $error ) {
				// Otra ruta cambió el hilo entre la lectura y la escritura: se reintenta con el hilo actual.
				continue;
			} catch ( Throwable $error ) {
				break;
			}
		}
		return self::result( 'rejected', 'busy', '', $this->say( 'busy', array() ) );
	}

	/**
	 * Texto de autorización que debe ver la clienta no verificada antes de dejar su contacto.
	 *
	 * @return string Vacío si el catálogo falla.
	 */
	public function consent_text(): string {
		return $this->say( 'consent', array() );
	}

	/**
	 * Lee las solicitudes de un hilo para la asesora. Exige que el hilo sea del equipo que consulta.
	 *
	 * Un contacto con teléfono es siempre no verificado y trae el rótulo para mostrarlo así.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo autorizado.
	 * @return list<array{product_ref:?int,product:string,quantity:int,deposit_cents:?int,customer_id:?int,phone:?string,name:?string,verified:bool,notice:string,created_at:string,expires_at:string}>
	 */
	public function requests_for_thread( string $thread_id, int $team ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) || $team < 1 || ! $this->exists( $thread_id, $team ) ) {
			return array();
		}
		$notice = $this->say( 'unverified', array() );
		$out    = array();
		foreach ( ( $this->vault['for_thread'] )( $thread_id, self::PER_THREAD ) as $row ) {
			$verified = null !== $row['customer_id'];
			$out[]    = array(
				'product_ref'   => $row['product_ref'],
				'product'       => (string) $row['product'],
				'quantity'      => (int) $row['quantity'],
				'deposit_cents' => $row['deposit_cents'],
				'customer_id'   => $row['customer_id'],
				'phone'         => $row['phone'],
				'name'          => $row['name'],
				'verified'      => $verified,
				'notice'        => $verified ? '' : $notice,
				'created_at'    => (string) $row['created_at'],
				'expires_at'    => (string) $row['expires_at'],
			);
		}
		return $out;
	}

	/**
	 * Exporta los encargos de una clienta (identificador entero) o de un teléfono con la forma de OPS02.
	 *
	 * Solo para una persona del equipo que verificó la identidad de la titular por su cuenta. Queda auditada (acción,
	 * actor y cantidad, sin datos personales). Un identificador o teléfono inválido no exporta nada.
	 *
	 * @param int|string $subject Identificador de la clienta o teléfono como lo escribió.
	 * @param int        $actor_id Persona del equipo que atiende la solicitud.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws InvalidArgumentException Con `actor_required` si no hay actor; el almacén no se toca.
	 */
	public function export( #[SensitiveParameter] int|string $subject, int $actor_id ): array {
		self::require_actor( $actor_id );
		$key  = self::subject( $subject );
		$rows = null === $key ? array() : ( $this->vault['export'] )( $key[0], $key[1], self::BATCH );
		( $this->audit )( 'special_order.export', $actor_id, count( $rows ) );
		return $rows;
	}

	/**
	 * Borra los encargos de una clienta o de un teléfono. Mismas condiciones que {@see self::export()}.
	 *
	 * @param int|string $subject Identificador de la clienta o teléfono como lo escribió.
	 * @param int        $actor_id Persona del equipo que atiende la solicitud.
	 * @return int Encargos borrados.
	 * @throws InvalidArgumentException Con `actor_required` si no hay actor; el almacén no se toca.
	 */
	public function erase( #[SensitiveParameter] int|string $subject, int $actor_id ): int {
		self::require_actor( $actor_id );
		$key    = self::subject( $subject );
		$erased = null === $key ? 0 : (int) ( $this->vault['erase'] )( $key[0], $key[1], self::BATCH );
		( $this->audit )( 'special_order.erase', $actor_id, $erased );
		return $erased;
	}

	/**
	 * Borra los encargos vencidos. Lo invoca la tarea periódica.
	 *
	 * @return int Encargos borrados en el lote.
	 */
	public function purge(): int {
		return (int) ( $this->vault['purge'] )( $this->clock->now(), self::BATCH );
	}

	/**
	 * Escribe el encargo, la espera y el aviso dentro de la transacción.
	 *
	 * @param int          $team Equipo.
	 * @param SpecialOrder $order Encargo validado.
	 * @return array{outcome:string,id:int} Resultado del almacén.
	 * @throws InvalidArgumentException Si el hilo ya no existe. Un `DomainException` del almacén de hilos (versión cambiada) sube sin captura.
	 */
	private function persist( int $team, SpecialOrder $order ): array {
		$thread = $this->store->get( $order->thread_id, $team );
		if ( null === $thread ) {
			throw new InvalidArgumentException( 'thread_gone' );
		}
		$saved   = ( $this->vault['save'] )( $order, self::MAX_PENDING );
		$outcome = is_array( $saved ) ? ( $saved['outcome'] ?? '' ) : '';
		$id      = is_array( $saved ) ? (int) ( $saved['id'] ?? 0 ) : 0;
		if ( ! in_array( $outcome, array( 'created', 'updated', 'duplicate', 'limit' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_store_result' );
		}
		if ( 'duplicate' === $outcome ) {
			return array(
				'outcome' => 'duplicate',
				'id'      => $id,
			);
		}
		$waiting = $this->escalate( $thread );
		$changed = $waiting !== $thread;
		if ( 'limit' === $outcome ) {
			// Pasa a espera una sola vez: si el hilo ya esperaba o lo atiende una persona, no hay otro aviso.
			if ( $changed ) {
				( $this->notify )( $waiting, $this->say( 'team_note_limit', array() ) );
			}
			return array(
				'outcome' => 'limit',
				'id'      => 0,
			);
		}
		$section = 'updated' === $outcome ? 'team_note_updated' : ( $order->verified() ? 'team_note' : 'team_note_unverified' );
		( $this->notify )( $waiting, $this->say( $section, array( 'id' => (string) $id ) ) );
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
		$now     = $this->clock->now();
		$current = $thread;
		if ( ConversationState::Resolved === $current->state ) {
			$next = $current->reopen();
			$this->store->save( $next, $current->version );
			$current = $next;
		}
		if ( ConversationState::Bot !== $current->state ) {
			return $current;
		}
		$next = $current->request_human( self::REASON, $now );
		$this->store->save( $next, $current->version );
		return $next;
	}

	/**
	 * Consume un intento del hilo. Si el contador falla, se niega.
	 *
	 * @param string $thread_id Hilo.
	 */
	private function permitted( string $thread_id ): bool {
		try {
			return true === ( $this->allow )( $thread_id );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Texto de salida de un encargo tomado, actualizado o repetido, o del tope.
	 *
	 * @param string       $outcome `created`, `updated`, `duplicate` o `limit`.
	 * @param SpecialOrder $order Encargo.
	 * @return array{status:string,reason:string,missing:string,message:string}
	 */
	private function answer( string $outcome, SpecialOrder $order ): array {
		if ( 'limit' === $outcome ) {
			return self::result( 'rejected', 'limit', '', $this->say( 'limit', array() ) );
		}
		$values = array(
			'product'  => $order->product_name,
			'quantity' => (string) $order->quantity,
		);
		if ( 'duplicate' === $outcome ) {
			return self::result( 'duplicate', '', '', $this->say( 'duplicate', $values ) );
		}
		$updated = 'updated' === $outcome;
		$head    = $this->say( $updated ? ( $order->verified() ? 'updated' : 'updated_unverified' ) : ( $order->verified() ? 'taken' : 'taken_unverified' ), $values );
		if ( null === $order->deposit_cents ) {
			$tail = $this->say( 'deposit_unknown', $values );
		} else {
			$tail = $this->say( 'deposit_known', $values + array( 'deposit' => FreeShippingGap::format( $order->deposit_cents ) ) );
		}
		return self::result( $updated ? 'updated' : 'taken', '', '', trim( $head . ' ' . $tail ) );
	}

	/**
	 * Resuelve el producto: referencia de catálogo o nombre libre, siempre con el filtro de nombres.
	 *
	 * @param mixed $value Valor recibido.
	 * @return array{ref:?int,name:string}|null Nulo si no se puede identificar con seguridad.
	 */
	private function resolve_product( #[SensitiveParameter] mixed $value ): ?array {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,9}$/D', $value ) ) {
			$value = (int) $value;
		}
		if ( is_int( $value ) ) {
			if ( $value < 1 ) {
				return null;
			}
			try {
				$name = SpecialOrder::clean_catalog_name( ( $this->product )( $value ) );
			} catch ( Throwable $error ) {
				return null;
			}
			// La fuente es el catálogo: se sanea sin la lista blanca ni el filtro de promesas del texto libre.
			return null !== $name && ! self::injected( $name ) ? array(
				'ref'  => $value,
				'name' => $name,
			) : null;
		}
		$name = SpecialOrder::clean_product( $value );
		return null !== $name && self::safe_name( $name ) ? array(
			'ref'  => null,
			'name' => $name,
		) : null;
	}

	/**
	 * Indica si un nombre intenta dirigir al modelo o promete equivalencia. Mismo criterio que NEG01.
	 *
	 * @param string $name Nombre.
	 */
	private static function injected( string $name ): bool {
		if ( ToolRegistry::is_injected( $name ) ) {
			return true;
		}
		$fold = RoutineQuestion::fold( ToolRegistry::normalize( $name, true ) );
		if ( 1 === preg_match( self::PROMISE, $fold ) ) {
			return true;
		}
		// Letras sueltas («i g u a l»): solo entonces se compara sin espacios.
		return 1 === preg_match( '/(?:\b\w\b ){3,}\b\w\b/u', $fold ) && 1 === preg_match( self::PROMISE, str_replace( ' ', '', $fold ) );
	}

	/**
	 * Filtro de un nombre libre: sin instrucciones ni promesas de equivalencia (NEG01) ni de precio, plazo o promoción.
	 *
	 * Normaliza antes (ancho completo, letras confundibles, acentos) para que una variante no se cuele.
	 *
	 * @param string $name Nombre ya estructuralmente válido.
	 */
	private static function safe_name( string $name ): bool {
		if ( self::injected( $name ) ) {
			return false;
		}
		// Un nombre libre no puede prometer precio, plazo ni promoción: eso lo confirma una asesora.
		foreach ( array( ToolRegistry::normalize( $name ), ToolRegistry::normalize( $name, true ) ) as $variant ) {
			$fold = RoutineQuestion::fold( $variant );
			if ( 1 === preg_match( ToolRegistry::MONEY, $fold ) || 1 === preg_match( self::PLAN, $fold ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Clienta verificada del hilo. Cualquier valor que no sea un entero mayor que cero (o un error) es «no verificada».
	 *
	 * @param string $thread_id Hilo.
	 */
	private function verified_customer( string $thread_id ): ?int {
		try {
			$customer = ( $this->customer )( $thread_id );
		} catch ( Throwable $error ) {
			return null;
		}
		return is_int( $customer ) && $customer >= 1 ? $customer : null;
	}

	/**
	 * Abono requerido que define la regla, o nulo. Una cifra inválida, ausente o un error equivalen a «no definido».
	 *
	 * @param int|null $ref Referencia de catálogo, si la hay.
	 * @param int      $quantity Unidades.
	 */
	private function required_deposit( ?int $ref, int $quantity ): ?int {
		try {
			$cents = ( $this->deposit )( $ref, $quantity );
		} catch ( Throwable $error ) {
			return null;
		}
		return is_int( $cents ) && $cents >= 1 && $cents <= SpecialOrder::MAX_DEPOSIT_CENTS ? $cents : null;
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
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Nombre de contacto opcional.
	 *
	 * @param mixed $value Valor recibido.
	 * @return string|null|false Nombre limpio, nulo si no hay, falso si es inválido.
	 */
	private static function contact_name( #[SensitiveParameter] mixed $value ): string|null|false {
		if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
			return null;
		}
		return SpecialOrder::clean_contact_name( $value ) ?? false;
	}

	/**
	 * Traduce el sujeto de una exportación o un borrado.
	 *
	 * @param int|string $subject Identificador de clienta o teléfono.
	 * @return array{0:string,1:string}|null
	 */
	private static function subject( #[SensitiveParameter] int|string $subject ): ?array {
		if ( is_int( $subject ) ) {
			return $subject >= 1 ? array( 'customer', (string) $subject ) : null;
		}
		$phone = LeaveContact::normalize_phone( $subject );
		return null === $phone ? null : array( 'phone', $phone );
	}

	/**
	 * Exige una persona del equipo.
	 *
	 * @param int $actor_id Actor.
	 * @throws InvalidArgumentException Si no es una persona válida.
	 */
	private static function require_actor( int $actor_id ): void {
		if ( $actor_id < 1 ) {
			throw new InvalidArgumentException( 'actor_required' );
		}
	}

	/**
	 * Compone `special-order` y devuelve una sección con sus marcadores. Vacío si el catálogo falla.
	 *
	 * @param string               $section Sección.
	 * @param array<string,string> $values Marcadores `product`, `quantity` y `deposit`.
	 */
	private function say( string $section, array $values ): string {
		try {
			$words = $this->sections( $values );
		} catch ( Throwable $error ) {
			return '';
		}
		return $words[ $section ] ?? '';
	}

	/**
	 * Compone `special-order` y lo separa en sus secciones `@@ nombre`.
	 *
	 * El catálogo exige todos los marcadores de la plantilla, así que los que no se dan van como texto vacío.
	 *
	 * @param array<string,string> $values `product`, `quantity`, `deposit` e `id`.
	 * @return array<string,string>
	 * @throws DomainException Si falta una sección obligatoria.
	 */
	private function sections( array $values ): array {
		$text  = $this->replies->render(
			'special-order',
			array(
				'product'  => $values['product'] ?? '',
				'quantity' => $values['quantity'] ?? '',
				'deposit'  => $values['deposit'] ?? '',
				'days'     => (string) self::RETENTION_DAYS,
				'id'       => $values['id'] ?? '',
			)
		);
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
	 * Forma única del resultado.
	 *
	 * @param string $status Estado.
	 * @param string $reason Código del rechazo.
	 * @param string $missing Dato que falta.
	 * @param string $message Texto para la clienta.
	 * @return array{status:string,reason:string,missing:string,message:string}
	 */
	private static function result( string $status, string $reason, string $missing, string $message ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'missing' => $missing,
			'message' => $message,
		);
	}
}

<?php
/**
 * Recompra parcial y aviso de reposición.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Tres cosas distintas sobre lo que la persona ya compró, todas para la dueña verificada del hilo:
 *
 * - **Repetir parte de un pedido** (`repeat`): «repíteme el pedido, pero sin el tónico». Quita las líneas pedidas y recalcula
 *   precio y disponibilidad contra el catálogo (WooCommerce) en ese momento; el envío se calcula al finalizar la compra. No
 *   guarda la exclusión: solo vale para esa propuesta.
 * - **Aplazar el aviso** (`defer`): «todavía me queda». Mueve la fecha del próximo aviso de esos productos, nunca la adelanta, y
 *   solo si la persona tiene autorización efectiva (si no, no se promete ningún aviso). Después recalcula la agenda.
 * - **Aviso de reposición** (`plan`, `before_send`, `finished`): estima por producto cuándo podría necesitar reponer y agenda
 *   un borrador. La fecha es una **estimación** (intervalo medio entre sus compras de ese producto; sin historial, los días que
 *   usa el tema para la recompra por correo): el texto nunca dice que el producto se acabó.
 *
 * Reglas del aviso: una compra nueva por cualquier canal, la baja o una incidencia abierta **cancelan** el borrador; sin
 * autorización efectiva no hay borrador. Antes de salir se vuelve a leer todo (historial, aplazamientos, disponibilidad,
 * correo ya enviado por ese pedido, política de la agenda) y se reserva el contacto entre canales con `ReserveContact`
 * (`repurchase:<persona>:<semana>`), que repite compra, baja, incidencia, permiso y el tope de 7 días móviles; con la reserva en
 * la mano se relee una vez más. Ante cualquier duda o fallo de lectura no sale nada: un fallo es `error`, nunca una baja.
 *
 * Contrato del libro (`$ledger`), un arreglo de funciones con estos nombres:
 *  - `owner( string $thread ): ?int` la cuenta verificada del hilo (nunca lo que la persona escriba).
 *  - `subject( int $user ): ?array{email:string,user_id:int,person:string,aliases:list<string>}`; `person` y alias, claves de 64 hex.
 *  - `history( int $user ): list<array{order_id:int,at:int,lines:list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,name:string}>}>`
 *    pedidos pagados de esa cuenta, `at` en UTC. Lanza si no puede leer la tienda.
 *  - `prefs( int $user ): array<int,array{defer_until:int,notified_for:int}>` por producto: hasta cuándo aplazó y para qué
 *    compra ya se le avisó.
 *  - `defer( int $user, int $product_id, int $until ): bool` guarda el aplazamiento, **borra** la marca de «ya avisado» de ese
 *    producto y devuelve verdadero solo si lo guardado se vuelve a leer igual.
 *  - `mark_notified( int $user, int $product_id, int $purchase_at ): bool` marca que ese ciclo ya se avisó.
 *  - `email_sent( int $order_id, string $kind ): bool` si el correo de `repurchase` o `inactive` ya salió por ese pedido.
 *  - `default_days(): int` días de recompra del tema (los de Growth y el correo).
 *  - `job_ref( int $user, string $slot ): ?string` y `save_job_ref( int $user, string $slot, string $job ): bool`: el trabajo de
 *    agenda vigente de cada casilla (`repurchase`, `inactive`), para cancelarlo cuando el plan cambia.
 */
final class PlanReorder {
	/** Zona local del negocio. */
	public const ZONE = 'America/Bogota';
	/** Canal de este aviso. */
	public const CHANNEL = 'whatsapp';
	/** Se agenda lo que vence dentro de estos días (el panel de cuenta de Growth muestra hasta 14). */
	public const HORIZON_DAYS = 14;
	/** Pasados estos días de la fecha estimada deja de avisarse: la estimación ya no es fiable y es terreno de la inactividad. */
	public const MAX_OVERDUE_DAYS = 60;
	/** Productos cuya fecha cae a menos de estos días de la primera salen en un mismo aviso. */
	public const GROUP_DAYS = 7;
	/** Ciclo mínimo y máximo estimado, en días. */
	public const MIN_CYCLE_DAYS = 15;
	/** Ciclo máximo estimado, en días. */
	public const MAX_CYCLE_DAYS = 365;
	/** Entre dos compras del mismo producto con menos días que estos no se cuenta un ciclo (fue ampliar el pedido). */
	public const MIN_GAP_DAYS = 7;
	/** Aplazamiento por defecto, en días. */
	public const DEFER_DEFAULT_DAYS = 30;
	/** Aplazamiento mínimo, en días. */
	public const DEFER_MIN_DAYS = 7;
	/** Aplazamiento máximo, en días. */
	public const DEFER_MAX_DAYS = 90;
	/** Productos por aviso. */
	public const MAX_NOTICE_LINES = 5;
	/** Hora local del día estimado en que sale el borrador. */
	public const SEND_HOUR = 9;

	/** Funciones del libro que exige esta clase. */
	private const REQUIRED = array( 'owner', 'subject', 'history', 'prefs', 'defer', 'mark_notified', 'email_sent', 'default_days', 'job_ref', 'save_job_ref' );

	/** Secciones que la plantilla debe traer completas. */
	private const SECTIONS = array( 'repeat', 'repeat_partial', 'nothing_left', 'unavailable', 'deferred', 'notice' );

	/** Meses para las fechas del texto. */
	private const MONTHS = array( 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de la persona y del hilo (contrato en el docblock de la clase).
	 * @param Catalog               $catalog Catálogo público: precio y disponibilidad vigentes (WooCommerce).
	 * @param Clock                 $clock Reloj UTC.
	 * @param FollowupStore         $store Agenda (para cancelar un trabajo propio).
	 * @param ScheduleFollowup      $agenda Agenda de seguimientos.
	 * @param ReserveContact        $reserve Reserva de contacto entre canales.
	 * @param ContactFacts          $facts Permiso, baja, compra e incidencia, leídos por el servidor.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/reorder.md`.
	 * @param callable              $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @throws InvalidArgumentException Si el libro está incompleto.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly Catalog $catalog,
		private readonly Clock $clock,
		private readonly FollowupStore $store,
		private readonly ScheduleFollowup $agenda,
		private readonly ReserveContact $reserve,
		private readonly ContactFacts $facts,
		private readonly ReplyComposer $copy,
		callable $enabled
	) {
		foreach ( self::REQUIRED as $name ) {
			if ( ! ( $ledger[ $name ] ?? null ) instanceof Closure ) {
				throw new InvalidArgumentException( 'incomplete_ledger' );
			}
		}
		$this->enabled = Closure::fromCallable( $enabled );
	}

	/**
	 * «Repíteme el pedido, pero sin…». Quita las líneas pedidas y recalcula precio y disponibilidad en la tienda.
	 *
	 * @param int            $user Cuenta.
	 * @param string         $thread Hilo.
	 * @param array<int,int> $exclude Productos que la persona quiere quitar.
	 * @param int            $order_id Pedido a repetir, o cero para el último pagado.
	 * @return array<string,mixed> `status` `ready`, `partial`, `empty`, `unavailable`, `clarify`, `none`, `skip`, `off` o `error`.
	 */
	public function repeat( int $user, string $thread, array $exclude = array(), int $order_id = 0 ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		foreach ( $exclude as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return self::result( 'skip', 'invalid' );
			}
		}
		$exclude = array_values( array_unique( $exclude ) );
		try {
			$order = null;
			foreach ( $this->history( $user ) as $candidate ) {
				if ( $order_id < 1 || $candidate['order_id'] === $order_id ) {
					$order = $candidate;
					break;
				}
			}
		} catch ( Throwable ) {
			return self::result( 'error', 'read_failed' );
		}
		if ( null === $order ) {
			return self::result( 'none', $order_id < 1 ? 'no_history' : 'order_not_found' );
		}
		$in_order = array_map( static fn( array $line ): int => $line['product_id'], $order['lines'] );
		if ( array() !== array_diff( $exclude, $in_order ) ) {
			// No se adivina qué quiso quitar: repetir todo incluiría justo lo que pidió dejar fuera.
			return self::result( 'clarify', 'exclude_not_found' );
		}
		$kept = array_values( array_filter( $order['lines'], static fn( array $line ): bool => ! in_array( $line['product_id'], $exclude, true ) ) );
		if ( array() === $kept ) {
			return $this->say( 'empty', 'nothing_left', array(), array( 'order_id' => $order['order_id'] ) );
		}
		$ready   = array();
		$skipped = array();
		$total   = new Money( 0, 'COP', true );
		try {
			foreach ( $kept as $line ) {
				$offer = $this->offer( $line );
				if ( null === $offer ) {
					$skipped[] = $line;
					continue;
				}
				$amount  = $offer->price->times( $line['quantity'] );
				$total   = $total->plus( $amount );
				$ready[] = array(
					'product_id'   => $line['product_id'],
					'variation_id' => $line['variation_id'],
					'variant_key'  => $line['variant_key'],
					'quantity'     => $line['quantity'],
					'unit_cents'   => $offer->price->cents,
					'line_cents'   => $amount->cents,
					'label'        => self::clean( $offer->label ),
				);
			}
		} catch ( Throwable ) {
			return self::result( 'error', 'catalog_unavailable' );
		}
		$extra = array(
			'order_id'    => $order['order_id'],
			'lines'       => $ready,
			'total_cents' => $total->cents,
			'skipped'     => array_map( static fn( array $line ): int => $line['product_id'], $skipped ),
			'excluded'    => $exclude,
		);
		if ( array() === $ready ) {
			return $this->say( 'unavailable', 'unavailable', array(), $extra );
		}
		$items = implode(
			"\n",
			array_map( static fn( array $line ): string => '• ' . $line['label'] . ' × ' . $line['quantity'] . ' — ' . self::money( $line['line_cents'] ), $ready )
		);
		$vars  = array(
			'items' => $items,
			'total' => self::money( $total->cents ),
		);
		if ( array() === $skipped ) {
			return $this->say( 'ready', 'repeat', $vars, $extra );
		}
		$vars['skipped'] = implode( ', ', array_map( static fn( array $line ): string => self::clean( $line['name'] ), $skipped ) );
		return $this->say( 'partial', 'repeat_partial', $vars, $extra );
	}

	/**
	 * «Todavía me queda»: aplaza el próximo aviso de esos productos y recalcula la agenda.
	 *
	 * Solo con autorización efectiva, sin baja ni incidencia; si no, no se guarda nada ni se promete un aviso. La nueva fecha es
	 * la estimada (o la ya aplazada, si es posterior) más los días indicados: nunca se adelanta un aviso.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @param array<int,int>                             $products Productos de los que dice que todavía le queda.
	 * @param int                                        $days Días de aplazamiento, de 7 a 90.
	 * @return array<string,mixed> `status` `deferred`, `blocked`, `clarify`, `skip`, `none`, `off` o `error`.
	 */
	public function defer( array $scope, int $user, string $thread, array $products, int $days = self::DEFER_DEFAULT_DAYS ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		foreach ( $products as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return self::result( 'skip', 'invalid' );
			}
		}
		$products = array_values( array_unique( $products ) );
		if ( array() === $products || count( $products ) > 20 || $days < self::DEFER_MIN_DAYS || $days > self::DEFER_MAX_DAYS ) {
			return self::result( 'skip', 'invalid' );
		}
		$now = $this->clock->now()->getTimestamp();
		try {
			$subject = $this->subject( $user );
			$model   = $this->model( $user );
			if ( null === $subject || null === $model['last'] ) {
				return self::result( 'none', 'no_history' );
			}
			$stop = self::judge( $this->facts, 'repurchase', $subject, self::CHANNEL, $model['last'] );
			if ( null !== $stop ) {
				// Sin autorización, o con baja, compra o reclamo, no se guarda nada ni se promete un aviso; `plan` cancela el borrador.
				if ( 'error' !== $stop['status'] ) {
					$this->plan( $scope, $user, $thread );
				}
				return self::result( 'error' === $stop['status'] ? 'error' : 'blocked', $stop['reason'] );
			}
			$known = array();
			foreach ( $model['lines'] as $line ) {
				$known[ $line['product_id'] ] = $line;
			}
			if ( array() !== array_diff( $products, array_keys( $known ) ) ) {
				return self::result( 'clarify', 'unknown_product' );
			}
			$names = array();
			$first = PHP_INT_MAX;
			foreach ( $products as $id ) {
				$until = max( $now, $known[ $id ]['due_at'] ) + $days * 86400;
				if ( true !== $this->ledger['defer']( $user, $id, $until ) ) {
					return self::result( 'error', 'save_failed' );
				}
				$back = $this->prefs( $user )[ $id ] ?? null;
				if ( null === $back || $back['defer_until'] !== $until || $back['notified_for'] === $known[ $id ]['last_at'] ) {
					return self::result( 'error', 'save_failed' );
				}
				$names[] = self::clean( $known[ $id ]['name'] );
				$first   = min( $first, $until );
			}
		} catch ( Throwable ) {
			return self::result( 'error', 'read_failed' );
		}
		$plan = $this->plan( $scope, $user, $thread );
		$say  = $this->say(
			'deferred',
			'deferred',
			array(
				'product' => self::join_names( $names ),
				'date'    => self::date_label( $first ),
			),
			array(
				'until'    => $first,
				'products' => $products,
				'plan'     => $plan['status'],
			)
		);
		return $say;
	}

	/**
	 * Agenda, mueve o cancela el borrador del aviso de reposición del hilo.
	 *
	 * Resultado: `status` `scheduled`, `exists`, `cancelled`, `blocked`, `none`, `skip`, `off` o `error`; `reason`; `job_id`
	 * y `due_at` si hay trabajo. Es idempotente: se puede llamar tras cualquier cambio (compra, aplazamiento, baja, reclamo).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function plan( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		$now = $this->clock->now()->getTimestamp();
		try {
			$subject = $this->subject( $user );
			$model   = $this->model( $user );
			if ( null === $subject || null === $model['last'] ) {
				return self::result( 'none', 'no_history' );
			}
			$stop = self::judge( $this->facts, 'repurchase', $subject, self::CHANNEL, $model['last'] );
			if ( null !== $stop ) {
				$this->cancel_slot( $scope, $user, $stop['cancel'] );
				return self::result( $stop['status'], $stop['reason'] );
			}
			$lines = $this->pending( $model, $now );
			if ( array() === $lines ) {
				$had = $this->cancel_slot( $scope, $user, 'commerce_changed' );
				return self::result( $had ? 'cancelled' : 'none', 'nothing_due' );
			}
			$job_id = self::job_id( $thread, 'repurchase', self::signature( $lines, $model['last'] ) );
			$old    = $this->ledger['job_ref']( $user, 'repurchase' );
			if ( is_string( $old ) && $old !== $job_id ) {
				self::cancel_job( $this->store, $scope, $old, 'commerce_changed' );
			}
			$due = self::slot( $lines[0]['due_at'] );
			$job = array(
				'id'        => $job_id,
				'thread_id' => $thread,
				'purpose'   => 'replenish',
				'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', $due ),
			);
			try {
				$saved = $this->agenda->handle( $scope, $job, 'repurchase:' . substr( hash( 'sha256', $thread . '|repurchase|' . self::signature( $lines, $model['last'] ) ), 0, 48 ) );
				if ( 'cancelled' === ( $saved['status'] ?? null ) ) {
					// Un borrador cancelado no revive dentro del mismo ciclo: solo un plan distinto (compra, aplazamiento) crea otro.
					return self::result( 'cancelled', 'cancelled_earlier', array( 'job_id' => $job_id ) );
				}
				$status = 'scheduled';
			} catch ( OperationRejected $rejected ) {
				if ( 'conflict' !== $rejected->reason ) {
					return self::result( 'error', 'invalid_request' );
				}
				$status = 'exists';
			}
			if ( $old !== $job_id && true !== $this->ledger['save_job_ref']( $user, 'repurchase', $job_id ) ) {
				return self::result( 'error', 'save_failed' );
			}
			return self::result(
				$status,
				'draft',
				array(
					'job_id' => $job_id,
					'due_at' => $job['due_at'],
				)
			);
		} catch ( Throwable ) {
			return self::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva el contacto y compone el texto.
	 *
	 * Con `status` `send`, quien llama debe enviar `text` y después informar con {@see self::finished()} pasando este mismo
	 * resultado. Cualquier otro estado no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return self::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( self::CHANNEL !== $scope['channel'] ) {
			return self::result( 'blocked', 'channel_blocked' );
		}
		$ref = '';
		try {
			$now     = $this->clock->now()->getTimestamp();
			$subject = $this->subject( $user );
			$model   = $this->model( $user );
			$job_id  = $this->ledger['job_ref']( $user, 'repurchase' );
			if ( null === $subject || null === $model['last'] || ! is_string( $job_id ) ) {
				return self::result( 'none', 'not_scheduled' );
			}
			$job = $this->store->find( $scope, $job_id );
			if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
				return self::result( 'none', 'not_scheduled' );
			}
			$stop = self::judge( $this->facts, 'repurchase', $subject, self::CHANNEL, $model['last'] );
			if ( null !== $stop ) {
				self::cancel_job( $this->store, $scope, $job_id, $stop['cancel'] );
				return self::result( $stop['status'], $stop['reason'], array( 'job_id' => $job_id ) );
			}
			// Una compra nueva por cualquier canal cambia la última compra, y con ella la huella del plan: el borrador se cancela y
			// `plan` lo recalcula. La compra que llega después de esta lectura la ve la reserva (origen = esta última compra).
			$lines = $this->pending( $model, $now );
			if ( array() === $lines || self::job_id( $thread, 'repurchase', self::signature( $lines, $model['last'] ) ) !== $job_id ) {
				// Cambió el plan (compra, aplazamiento, aviso ya dado): este borrador ya no corresponde. `plan` crea el nuevo.
				self::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
				return self::result( 'cancelled', array() === $lines ? 'nothing_due' : 'superseded', array( 'job_id' => $job_id ) );
			}
			$send = $this->available( $lines );
			if ( array() === $send ) {
				self::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
				return self::result( 'cancelled', 'unavailable', array( 'job_id' => $job_id ) );
			}
			$due = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $due['status'] || 'allowed' !== $due['reason'] ) {
				return self::from_agenda( $due, $job_id );
			}
			$ref     = 'repurchase:' . $subject['person'] . ':' . self::period( $now );
			$outcome = $this->reserve->reserve( $ref, self::CHANNEL, self::subject_of( $subject, $model['last'] ) );
			if ( ReserveContact::RESERVED !== $outcome ) {
				$why = self::from_reserve( $outcome );
				if ( null !== $why['cancel'] ) {
					self::cancel_job( $this->store, $scope, $job_id, $why['cancel'] );
				}
				return self::result( $why['status'], $why['reason'], array( 'job_id' => $job_id ) );
			}
			try {
				// Con la reserva en la mano: un aplazamiento o una compra que llegó en medio gana la carrera.
				$fresh = $this->model( $user );
				$again = $this->pending( $fresh, $this->clock->now()->getTimestamp() );
				if ( null === $fresh['last'] || self::job_id( $thread, 'repurchase', self::signature( $again, $fresh['last'] ) ) !== $job_id ) {
					$this->reserve->finish( $ref, self::CHANNEL, 'aborted' );
					return self::result( 'cancelled', 'superseded', array( 'job_id' => $job_id ) );
				}
				$text = $this->compose( $send );
			} catch ( Throwable ) {
				$this->reserve->finish( $ref, self::CHANNEL, 'aborted' );
				return self::result( 'error', 'unavailable', array( 'job_id' => $job_id ) );
			}
			return self::result(
				'send',
				'allowed',
				array(
					'job_id'  => $job_id,
					'text'    => $text,
					'ref'     => $ref,
					'channel' => self::CHANNEL,
					'user'    => $user,
					'lines'   => array_map(
						static fn( array $line ): array => array(
							'product_id' => $line['product_id'],
							'last_at'    => $line['last_at'],
						),
						$send
					),
					'est_at'  => $send[0]['due_at'],
				)
			);
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason
				? self::result( 'not_due', 'not_due' )
				: self::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return self::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Cierra la reserva con el resultado del envío.
	 *
	 * `sent` y `ambiguous` marcan cada producto como ya avisado para esa compra (si pudo salir, no se repite); `failed` y
	 * `aborted` devuelven la reserva y no marcan nada. Un proceso ajeno no puede cerrarla (`not_held`).
	 *
	 * @param array<string,mixed> $sent Resultado de `before_send` con `status` `send`.
	 * @param string              $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `released`, `reconcile` o `not_held`.
	 */
	public function finished( array $sent, string $outcome ): string {
		if ( 'send' !== ( $sent['status'] ?? null ) || ! is_string( $sent['ref'] ?? null ) || ! is_string( $sent['channel'] ?? null )
			|| ! is_int( $sent['user'] ?? null ) || ! is_array( $sent['lines'] ?? null ) ) {
			return 'not_held';
		}
		$result = $this->reserve->finish( $sent['ref'], $sent['channel'], $outcome );
		if ( in_array( $outcome, array( 'sent', 'ambiguous' ), true ) && in_array( $result, array( 'sent', 'reconcile' ), true ) ) {
			foreach ( $sent['lines'] as $line ) {
				try {
					$this->ledger['mark_notified']( $sent['user'], (int) $line['product_id'], (int) $line['last_at'] );
				} catch ( Throwable ) {
					unset( $line ); // La reserva ya quedó cerrada: lo peor que pasa es un aviso repetido la semana siguiente.
				}
			}
		}
		return $result;
	}

	/**
	 * Descompone una plantilla en sus secciones `@@ nombre`.
	 *
	 * @param string            $text Plantilla ya con sus marcadores resueltos.
	 * @param array<int,string> $required Secciones obligatorias.
	 * @return array<string,string>
	 * @throws RuntimeException Si falta una sección.
	 */
	public static function sections( string $text, array $required ): array {
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		foreach ( $required as $name ) {
			if ( ! isset( $out[ $name ] ) || '' === $out[ $name ] ) {
				throw new RuntimeException( 'section_missing' );
			}
		}
		return $out;
	}

	/**
	 * Lee permiso, baja, compra e incidencia sin reservar. Nulo si el contacto puede seguir.
	 *
	 * `cancel` es la causa con la que se cancela el borrador abierto, o nulo si el estado no cancela (error de lectura).
	 *
	 * @param ContactFacts               $facts Evidencia.
	 * @param string                     $purpose `repurchase` o `inactive`.
	 * @param array<string,mixed>        $subject Persona (`email`, `user_id`, `person`, `aliases`).
	 * @param string                     $channel Canal.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 * @return array{status:string,reason:string,cancel:?string}|null
	 */
	public static function judge( ContactFacts $facts, string $purpose, array $subject, string $channel, array $last ): ?array {
		try {
			$read = $facts->facts( $purpose, (string) $subject['person'], $channel, self::subject_of( $subject, $last ) );
		} catch ( Throwable ) {
			return array(
				'status' => 'error',
				'reason' => 'evidence_incomplete',
				'cancel' => null,
			);
		}
		foreach ( array( 'authorized', 'withdrawn', 'purchased', 'issue_open' ) as $name ) {
			if ( ! isset( $read[ $name ] ) || ! is_bool( $read[ $name ] ) ) {
				return array(
					'status' => 'error',
					'reason' => 'evidence_incomplete',
					'cancel' => null,
				);
			}
		}
		return match ( true ) {
			true === $read['withdrawn']  => array(
				'status' => 'cancelled',
				'reason' => 'withdrawn',
				'cancel' => 'permission_missing',
			),
			true === $read['purchased']  => array(
				'status' => 'cancelled',
				'reason' => 'purchased',
				'cancel' => 'commerce_changed',
			),
			true === $read['issue_open'] => array(
				'status' => 'cancelled',
				'reason' => 'issue_open',
				'cancel' => 'attention_pending',
			),
			true !== $read['authorized'] => array(
				'status' => 'blocked',
				'reason' => 'commercial_blocked',
				'cancel' => 'permission_missing',
			),
			default                      => null,
		};
	}

	/**
	 * Traduce el resultado de `ReserveContact::reserve` cuando no fue `reserved`.
	 *
	 * @param string $outcome Resultado.
	 * @return array{status:string,reason:string,cancel:?string}
	 */
	public static function from_reserve( string $outcome ): array {
		return match ( $outcome ) {
			ReserveContact::WITHDRAWN        => array(
				'status' => 'cancelled',
				'reason' => 'withdrawn',
				'cancel' => 'permission_missing',
			),
			ReserveContact::PURCHASED        => array(
				'status' => 'cancelled',
				'reason' => 'purchased',
				'cancel' => 'commerce_changed',
			),
			ReserveContact::ISSUE_OPEN       => array(
				'status' => 'cancelled',
				'reason' => 'issue_open',
				'cancel' => 'attention_pending',
			),
			ReserveContact::ALREADY_SENT     => array(
				'status' => 'cancelled',
				'reason' => 'contact_reserved',
				'cancel' => 'commerce_changed',
			),
			ReserveContact::NO_AUTHORIZATION => array(
				'status' => 'blocked',
				'reason' => 'commercial_blocked',
				'cancel' => 'permission_missing',
			),
			ReserveContact::WEEKLY_LIMIT     => array(
				'status' => 'blocked',
				'reason' => 'weekly_limit',
				'cancel' => null,
			),
			ReserveContact::TAKEN            => array(
				'status' => 'blocked',
				'reason' => 'contact_busy',
				'cancel' => null,
			),
			ReserveContact::RECONCILE        => array(
				'status' => 'blocked',
				'reason' => 'reconcile',
				'cancel' => null,
			),
			// SEG01: la recuperación abierta tiene prioridad; la recompra espera sin cancelarse.
			ReserveContact::RECOVERY_OPEN    => array(
				'status' => 'blocked',
				'reason' => 'recovery_open',
				'cancel' => null,
			),
			default                          => array(
				'status' => 'error',
				'reason' => 'unavailable',
				'cancel' => null,
			),
		};
	}

	/**
	 * Traduce el resultado de la agenda cuando no dejó pasar el envío.
	 *
	 * @param array<string,mixed> $job Trabajo reevaluado.
	 * @param string              $job_id Trabajo.
	 * @return array<string,mixed>
	 */
	public static function from_agenda( array $job, string $job_id ): array {
		$reason = is_string( $job['reason'] ?? null ) ? $job['reason'] : 'unavailable';
		if ( 'cancelled' === ( $job['status'] ?? null ) || 'commerce_changed' === $reason ) {
			return self::result( 'cancelled', $reason, array( 'job_id' => $job_id ) );
		}
		return self::result( 'blocked', 'permission_missing' === $reason ? 'commercial_blocked' : $reason, array( 'job_id' => $job_id ) );
	}

	/**
	 * Cancela un trabajo propio si sigue abierto. Un fallo no se propaga: `before_send` vuelve a evaluar.
	 *
	 * @param FollowupStore                              $store Agenda.
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $job_id Trabajo.
	 * @param string                                     $reason Causa registrada.
	 * @return bool Verdadero si había un trabajo abierto y se canceló.
	 */
	public static function cancel_job( FollowupStore $store, array $scope, string $job_id, string $reason ): bool {
		try {
			return true === $store->transaction(
				static function () use ( $store, $scope, $job_id, $reason ): bool {
					$job = $store->find( $scope, $job_id );
					if ( null === $job || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
						return false;
					}
					$job['status']  = 'cancelled';
					$job['reason']  = $reason;
					$job['version'] = (int) $job['version'] + 1;
					$store->save_job( $scope, $job );
					return true;
				}
			);
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Identificador estable del trabajo: el mismo plan produce siempre el mismo trabajo.
	 *
	 * @param string $thread Hilo.
	 * @param string $slot `repurchase` o `inactive`.
	 * @param string $signature Huella del plan.
	 */
	public static function job_id( string $thread, string $slot, string $signature ): string {
		$h = hash( 'sha256', 'reorder|' . $thread . '|' . $slot . '|' . $signature );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Semana ISO en Bogotá, igual que la reserva del tema.
	 *
	 * @param int $now Instante UTC.
	 */
	public static function period( int $now ): string {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'o-\WW' );
	}

	/**
	 * Instante UTC de la hora de salida (`SEND_HOUR`, hora local) del día en que cae ese instante.
	 *
	 * @param int $at Instante UTC.
	 */
	public static function slot( int $at ): int {
		return ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( self::ZONE ) )->setTime( self::SEND_HOUR, 0 )->getTimestamp();
	}

	/**
	 * «12 de enero» en hora local.
	 *
	 * @param int $at Instante UTC.
	 */
	public static function date_label( int $at ): string {
		$local = ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( self::ZONE ) );
		return $local->format( 'j' ) . ' de ' . self::MONTHS[ (int) $local->format( 'n' ) - 1 ];
	}

	/**
	 * Resultado uniforme.
	 *
	 * @param string              $status Estado.
	 * @param string              $reason Motivo.
	 * @param array<string,mixed> $extra Datos adicionales.
	 * @return array<string,mixed>
	 */
	public static function result( string $status, string $reason, array $extra = array() ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		) + $extra;
	}

	/**
	 * Sujeto para la evidencia y la reserva.
	 *
	 * @param array<string,mixed>        $subject Persona.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 * @return array<string,mixed>
	 */
	private static function subject_of( array $subject, array $last ): array {
		return array(
			'email'           => $subject['email'] ?? '',
			'user_id'         => $subject['user_id'] ?? 0,
			'origin_at'       => $last['at'],
			'origin_order_id' => $last['order_id'],
			'aliases'         => $subject['aliases'] ?? array( $subject['person'] ),
		);
	}

	/**
	 * Importe con el formato de la tienda.
	 *
	 * @param int $cents Unidades menores.
	 */
	private static function money( int $cents ): string {
		return '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
	}

	/**
	 * Nombre apto para un mensaje de texto plano: sin marcado, sin controles, una sola línea y corto.
	 *
	 * @param string $name Nombre público.
	 */
	public static function clean( string $name ): string {
		$name = (string) preg_replace( '/[\x00-\x1F\x7F<>{}]+/u', ' ', $name );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		return mb_substr( '' === $name ? 'producto' : $name, 0, 80, 'UTF-8' );
	}

	/**
	 * «A», «A y B» o «A, B y C».
	 *
	 * @param array<int,string> $names Nombres.
	 */
	private static function join_names( array $names ): string {
		$names = array_values( array_unique( $names ) );
		$last  = array_pop( $names );
		return array() === $names ? (string) $last : implode( ', ', $names ) . ' y ' . $last;
	}

	/**
	 * Huella de un aviso: por producto, el día estimado local y la compra de origen, más la última compra de la persona. Una compra
	 * nueva cambia la huella, así que el borrador anterior se cancela y el plan se recalcula.
	 *
	 * @param list<array<string,mixed>>  $lines Líneas pendientes.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 */
	private static function signature( array $lines, array $last ): string {
		$parts = array();
		foreach ( $lines as $line ) {
			$parts[ $line['product_id'] ] = $line['product_id'] . ':' . gmdate( 'Ymd', self::slot( $line['due_at'] ) + 3600 ) . ':' . $line['last_at'];
		}
		ksort( $parts );
		return implode( '|', $parts ) . '|last:' . $last['order_id'] . ':' . $last['at'];
	}

	/**
	 * Resultado con texto de una sección de la plantilla.
	 *
	 * @param string               $status Estado.
	 * @param string               $section Sección.
	 * @param array<string,string> $vars Valores de los marcadores.
	 * @param array<string,mixed>  $extra Datos adicionales.
	 * @return array<string,mixed>
	 */
	private function say( string $status, string $section, array $vars, array $extra ): array {
		try {
			$text = $this->section( $section, $vars );
		} catch ( Throwable ) {
			return self::result( 'error', 'template_unavailable' );
		}
		return self::result( $status, $section, array( 'text' => $text ) + $extra );
	}

	/**
	 * Compone una sección. La plantilla exige todos sus marcadores a la vez: los que no usa la sección van vacíos.
	 *
	 * @param string               $section Sección.
	 * @param array<string,string> $vars Valores.
	 * @throws RuntimeException Si falta una sección de la plantilla.
	 */
	private function section( string $section, array $vars ): string {
		$vars = $vars + array(
			'items'   => '',
			'total'   => '',
			'skipped' => '',
			'date'    => '',
			'product' => '',
		);
		$all  = self::sections( $this->copy->render( 'reorder', $vars ), self::SECTIONS );
		return $all[ $section ];
	}

	/**
	 * Texto del aviso de reposición.
	 *
	 * @param list<array<string,mixed>> $lines Líneas que salen.
	 */
	private function compose( array $lines ): string {
		$items = implode( "\n", array_map( static fn( array $line ): string => '• ' . self::clean( $line['label'] ), $lines ) );
		return $this->section(
			'notice',
			array(
				'items' => $items,
				'date'  => self::date_label( $lines[0]['due_at'] ),
			)
		);
	}

	/**
	 * Quita de un aviso lo que ya no se puede comprar y pone el nombre público vigente.
	 *
	 * @param list<array<string,mixed>> $lines Líneas pendientes.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si el catálogo no responde: nada sale.
	 */
	private function available( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			$offer = $this->offer( $line );
			if ( null !== $offer ) {
				$out[] = $line + array( 'label' => $offer->label );
			}
		}
		return $out;
	}

	/**
	 * Oferta vigente exacta de una línea, o nulo si ya no se puede comprar.
	 *
	 * @param array<string,mixed> $line Línea del historial.
	 * @return ProductOffer|null
	 * @throws RuntimeException Si el catálogo falla por una causa distinta de un identificador inválido.
	 */
	private function offer( array $line ): ?ProductOffer {
		try {
			$fresh = $this->catalog->find( $line['product_id'], $line['variation_id'], $line['variant_key'] );
		} catch ( InvalidArgumentException ) {
			return null;
		} catch ( Throwable ) {
			throw new RuntimeException( 'catalog_unavailable' );
		}
		if ( null === $fresh || ! $fresh->available || $fresh->product_id !== $line['product_id']
			|| $fresh->variation_id !== $line['variation_id'] || $fresh->variant_key !== $line['variant_key'] ) {
			return null;
		}
		return $fresh;
	}

	/**
	 * Productos que ya toca avisar: vencen dentro del horizonte, no se avisaron para esa compra y el correo no avisó ya por ese
	 * pedido. Las primeras fechas, agrupadas en un solo aviso.
	 *
	 * @param array<string,mixed> $model Modelo de `model()`.
	 * @param int                 $now Instante UTC.
	 * @return list<array<string,mixed>>
	 */
	private function pending( array $model, int $now ): array {
		$mailed = array();
		$out    = array();
		foreach ( $model['lines'] as $line ) {
			if ( $line['due_at'] > $now + self::HORIZON_DAYS * 86400 || $line['due_at'] < $now - self::MAX_OVERDUE_DAYS * 86400 || $line['notified'] ) {
				continue;
			}
			$mailed[ $line['order_id'] ] ??= true === $this->ledger['email_sent']( $line['order_id'], 'repurchase' );
			if ( $mailed[ $line['order_id'] ] ) {
				continue;
			}
			$out[] = $line;
		}
		if ( array() === $out ) {
			return array();
		}
		$limit = $out[0]['due_at'] + self::GROUP_DAYS * 86400;
		$out   = array_values( array_filter( $out, static fn( array $line ): bool => $line['due_at'] <= $limit ) );
		return array_slice( $out, 0, self::MAX_NOTICE_LINES );
	}

	/**
	 * Historial y estimaciones de la persona.
	 *
	 * @param int $user Cuenta.
	 * @return array{last:?array{order_id:int,at:int},lines:list<array<string,mixed>>}
	 */
	private function model( int $user ): array {
		$history = $this->history( $user );
		if ( array() === $history ) {
			return array(
				'last'  => null,
				'lines' => array(),
			);
		}
		$prefs = $this->prefs( $user );
		$days  = $this->default_days();
		$by    = array();
		foreach ( $history as $order ) {
			foreach ( $order['lines'] as $line ) {
				$id = $line['product_id'];
				if ( ! isset( $by[ $id ] ) ) {
					$by[ $id ] = array(
						'line'    => $line,
						'last_at' => $order['at'],
						'order'   => $order['order_id'],
						'times'   => array(),
					);
				}
				// El ciclo se calcula solo con compras de la misma presentación que la última: otra talla no dura lo mismo.
				if ( $line['variation_id'] === $by[ $id ]['line']['variation_id'] && $line['variant_key'] === $by[ $id ]['line']['variant_key'] ) {
					$by[ $id ]['times'][ $order['at'] ] = true;
				}
			}
		}
		$lines = array();
		foreach ( $by as $id => $row ) {
			$times = array_keys( $row['times'] );
			rsort( $times );
			$cycle   = self::cycle( $times, $days );
			$due     = $row['last_at'] + $cycle * 86400;
			$pref    = $prefs[ $id ] ?? array(
				'defer_until'  => 0,
				'notified_for' => 0,
			);
			$lines[] = array(
				'product_id'   => $id,
				'variation_id' => $row['line']['variation_id'],
				'variant_key'  => $row['line']['variant_key'],
				'quantity'     => $row['line']['quantity'],
				'name'         => $row['line']['name'],
				'label'        => $row['line']['name'],
				'last_at'      => $row['last_at'],
				'order_id'     => $row['order'],
				'cycle_days'   => $cycle,
				'due_at'       => max( $due, $pref['defer_until'] ),
				'notified'     => $pref['notified_for'] === $row['last_at'],
			);
		}
		usort( $lines, static fn( array $a, array $b ): int => array( $a['due_at'], $a['product_id'] ) <=> array( $b['due_at'], $b['product_id'] ) );
		return array(
			'last'  => array(
				'order_id' => $history[0]['order_id'],
				'at'       => $history[0]['at'],
			),
			'lines' => $lines,
		);
	}

	/**
	 * Días estimados hasta la próxima compra de un producto: el promedio de sus últimos tres intervalos reales, o el valor
	 * por defecto si no hay al menos dos compras separadas. Siempre dentro de los topes.
	 *
	 * @param array<int,int> $times Instantes de compra, del más reciente al más antiguo.
	 * @param int            $fallback Días por defecto.
	 */
	public static function cycle( array $times, int $fallback ): int {
		$gaps  = array();
		$count = count( $times );
		for ( $i = 0; $i + 1 < $count; ++$i ) {
			$gap = intdiv( $times[ $i ] - $times[ $i + 1 ], 86400 );
			if ( $gap >= self::MIN_GAP_DAYS ) {
				$gaps[] = $gap;
			}
			if ( count( $gaps ) >= 3 ) {
				break;
			}
		}
		$days = array() === $gaps ? $fallback : (int) round( array_sum( $gaps ) / count( $gaps ) );
		return max( self::MIN_CYCLE_DAYS, min( self::MAX_CYCLE_DAYS, $days ) );
	}

	/**
	 * Cuenta y dueño del hilo. Un hilo ajeno o sin verificar no recibe nada, ni siquiera un motivo.
	 *
	 * @param int    $user Cuenta.
	 * @param string $thread Hilo.
	 * @return array<string,mixed>|null Resultado de rechazo, o nulo si todo cuadra.
	 */
	private function guard( int $user, string $thread ): ?array {
		if ( $user < 1 || 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) ) {
			return self::result( 'skip', 'invalid' );
		}
		try {
			$owner = $this->ledger['owner']( $thread );
		} catch ( Throwable ) {
			return self::result( 'error', 'read_failed' );
		}
		return ( is_int( $owner ) && $owner === $user ) ? null : self::result( 'skip', 'identity' );
	}

	/**
	 * Persona del libro, validada.
	 *
	 * @param int $user Cuenta.
	 * @return array{email:string,user_id:int,person:string,aliases:list<string>}|null
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function subject( int $user ): ?array {
		$row = $this->ledger['subject']( $user );
		if ( null === $row ) {
			return null;
		}
		if ( ! is_array( $row ) || ! is_string( $row['person'] ?? null ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $row['person'] )
			|| ! is_string( $row['email'] ?? null ) || ! is_array( $row['aliases'] ?? null ) ) {
			throw new InvalidArgumentException( 'bad_subject' );
		}
		return array(
			'email'   => $row['email'],
			'user_id' => $user,
			'person'  => $row['person'],
			'aliases' => array_values( $row['aliases'] ),
		);
	}

	/**
	 * Pedidos pagados, validados y del más reciente al más antiguo.
	 *
	 * @param int $user Cuenta.
	 * @return list<array{order_id:int,at:int,lines:list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,name:string}>}>
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function history( int $user ): array {
		$rows = $this->ledger['history']( $user );
		if ( ! is_array( $rows ) ) {
			throw new InvalidArgumentException( 'bad_history' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['order_id'] ?? null ) || $row['order_id'] < 1 || ! is_int( $row['at'] ?? null ) || $row['at'] < 1
				|| ! is_array( $row['lines'] ?? null ) ) {
				throw new InvalidArgumentException( 'bad_history' );
			}
			$lines = array();
			foreach ( $row['lines'] as $line ) {
				if ( ! is_array( $line ) || ! is_int( $line['product_id'] ?? null ) || $line['product_id'] < 1
					|| ! is_int( $line['quantity'] ?? null ) || $line['quantity'] < 1 || $line['quantity'] > 99
					|| ! is_string( $line['name'] ?? null )
					|| ! ( null === ( $line['variation_id'] ?? null ) || is_int( $line['variation_id'] ) )
					|| ! ( null === ( $line['variant_key'] ?? null ) || is_string( $line['variant_key'] ) ) ) {
					throw new InvalidArgumentException( 'bad_history' );
				}
				$lines[] = array(
					'product_id'   => $line['product_id'],
					'variation_id' => $line['variation_id'] ?? null,
					'variant_key'  => $line['variant_key'] ?? null,
					'quantity'     => $line['quantity'],
					'name'         => $line['name'],
				);
			}
			$out[] = array(
				'order_id' => $row['order_id'],
				'at'       => $row['at'],
				'lines'    => $lines,
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $b['at'], $b['order_id'] ) <=> array( $a['at'], $a['order_id'] ) );
		return $out;
	}

	/**
	 * Aplazamientos y avisos dados, validados.
	 *
	 * @param int $user Cuenta.
	 * @return array<int,array{defer_until:int,notified_for:int}>
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function prefs( int $user ): array {
		$rows = $this->ledger['prefs']( $user );
		if ( ! is_array( $rows ) ) {
			throw new InvalidArgumentException( 'bad_prefs' );
		}
		$out = array();
		foreach ( $rows as $id => $row ) {
			if ( ! is_int( $id ) || ! is_array( $row ) || ! is_int( $row['defer_until'] ?? null ) || ! is_int( $row['notified_for'] ?? null ) ) {
				throw new InvalidArgumentException( 'bad_prefs' );
			}
			$out[ $id ] = array(
				'defer_until'  => $row['defer_until'],
				'notified_for' => $row['notified_for'],
			);
		}
		return $out;
	}

	/**
	 * Días de recompra del tema, dentro de los topes.
	 *
	 * @throws InvalidArgumentException Si el libro devuelve algo fuera de contrato.
	 */
	private function default_days(): int {
		$days = $this->ledger['default_days']();
		if ( ! is_int( $days ) ) {
			throw new InvalidArgumentException( 'bad_default_days' );
		}
		return max( self::MIN_CYCLE_DAYS, min( self::MAX_CYCLE_DAYS, $days ) );
	}

	/**
	 * Cancela el trabajo abierto de la casilla `repurchase`.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string|null                                $reason Causa; nulo si el estado no cancela.
	 * @return bool Verdadero si había uno abierto.
	 */
	private function cancel_slot( array $scope, int $user, ?string $reason ): bool {
		if ( null === $reason ) {
			return false;
		}
		$ref = $this->ledger['job_ref']( $user, 'repurchase' );
		return is_string( $ref ) && self::cancel_job( $this->store, $scope, $ref, $reason );
	}

	/** Si el módulo está encendido. Ante un error de lectura se asume apagado. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable ) {
			return false;
		}
	}
}

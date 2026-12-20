<?php
/**
 * Recompra por duración del producto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContactFacts;
use BSC\Chat\Ports\FollowupStore;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Reloj de reposición: cuándo se termina lo que la persona compró, según la **duración que el equipo cargó en la ficha** de cada
 * producto (ADM04, `ProductFacts::replenishment_days`) y la **cantidad comprada**, y el aviso con el carrito armado.
 *
 * Qué aporta frente a `PlanReorder` (OUT07), que estima el ciclo con los intervalos entre compras: aquí la fecha sale de la ficha.
 *  - Un producto de 60 días comprado hoy termina en 60 días; dos unidades duplican el plazo. Una compra anticipada suma su plazo a lo que todavía quedaba, no desde cero.
 *  - El aviso sale unos días antes de terminar (`LEAD_DAYS`, menos si el plazo es corto) y se agenda al comprar, no cerca de la fecha.
 *  - **Un producto sin duración no genera aviso.** Con ninguno con duración, `plan` contesta `none/no_duration` y no toca la agenda.
 *  - Se cancela si ya recompró (compra nueva por cualquier canal), por baja, por incidencia abierta o por falta de autorización.
 *  - El resultado trae `cart`: las líneas (producto, variación, clave, cantidad de la última compra, precio de hoy) para que SALE
 *    arme el carrito antes de enviar `text`. El texto promete ese carrito: si no se arma, **no se envía**.
 *
 * Lo que **no** duplica: libro (`Repurchase`), aplazamientos y marca de «ya avisado» (mismas preferencias, así que «todavía me
 * queda» y el cierre del envío valen para las dos clases), política de agenda, reserva de contacto semanal compartida
 * (`repurchase:<persona>:<semana>`), traducción de motivos, huella, cancelación y utilidades de `PlanReorder`.
 *
 * Comparte con `PlanReorder` la casilla `repurchase` del libro. El trabajo propio se reconoce por su clave de comando
 * (`replenish:`); `PlanReorder::plan` cancelaría uno ajeno, así que el conector debe llamar primero a esta clase y a `PlanReorder`
 * solo si aquí `plan` dijo `no_duration` (ver la evidencia).
 *
 * Contrato del libro: el de `PlanReorder` (se usan `owner`, `subject`, `history`, `prefs`, `mark_notified`, `email_sent`,
 * `job_ref` y `save_job_ref`). Contrato de duración: `fn( int $product_id ): ?int` con días de 7 a 730, o nulo si no hay.
 * Un valor fuera de rango es «sin duración»; un tipo ajeno o una excepción es `error`, nunca «sin duración».
 */
final class ReplenishmentClock {

	/** Casilla del libro compartida con `PlanReorder`. */
	public const SLOT = 'repurchase';

	/** Prefijo de la clave de comando que distingue los trabajos propios. */
	public const KEY_PREFIX = 'replenish:';

	/** Antelación habitual del aviso. */
	public const LEAD_DAYS = 7;

	/** Duración mínima y máxima de una unidad, en días (las de la ficha). */
	public const MIN_DURATION = 7;

	/** Duración máxima de una unidad, en días. */
	public const MAX_DURATION = 730;

	/** Días después de terminar a partir de los cuales el aviso ya no tiene sentido. */
	public const STALE_DAYS = 30;

	/** Más allá de esto no se agenda (evita fechas absurdas). */
	public const MAX_AHEAD_DAYS = 730;

	/** Fechas a menos de estos días de la primera salen en el mismo aviso. */
	public const GROUP_DAYS = 7;

	/** Líneas por aviso. */
	public const MAX_NOTICE_LINES = 5;

	/** Canal. */
	public const CHANNEL = PlanReorder::CHANNEL;

	/** Libro que se usa. */
	private const REQUIRED = array( 'owner', 'subject', 'history', 'prefs', 'mark_notified', 'email_sent', 'job_ref', 'save_job_ref' );

	/**
	 * Interruptor del módulo.
	 *
	 * @var Closure():mixed
	 */
	private Closure $enabled;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param array<string,Closure> $ledger Libro de `PlanReorder`.
	 * @param Closure               $duration `fn( int $product_id ): ?int` días de una unidad (ficha del producto).
	 * @param Catalog               $catalog Catálogo: precio y disponibilidad vigentes.
	 * @param Clock                 $clock Reloj UTC.
	 * @param FollowupStore         $store Agenda.
	 * @param ScheduleFollowup      $agenda Agenda de seguimientos.
	 * @param ReserveContact        $reserve Reserva de contacto entre canales.
	 * @param ContactFacts          $facts Permiso, baja, compra e incidencia.
	 * @param ReplyComposer         $copy Textos de `messages/es_CO/replenish.md`.
	 * @param callable              $enabled `fn(): bool` interruptor del módulo, apagado por defecto.
	 * @throws InvalidArgumentException Si el libro está incompleto.
	 */
	public function __construct(
		private readonly array $ledger,
		private readonly Closure $duration,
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
	 * Instante UTC en que se termina lo comprado. Cada compra suma `cantidad × días` a lo que todavía quedaba (o empieza el día
	 * de la compra si ya no quedaba nada).
	 *
	 * @param array<int,array{at:int,quantity:int}> $purchases Compras del producto, en cualquier orden.
	 * @param int                                   $days Duración de una unidad.
	 */
	public static function runout( array $purchases, int $days ): int {
		usort( $purchases, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		$end = 0;
		foreach ( $purchases as $purchase ) {
			$end = max( $end, $purchase['at'] ) + $purchase['quantity'] * $days * 86400;
		}
		return $end;
	}

	/**
	 * Días de antelación del aviso: `LEAD_DAYS`, o un cuarto del plazo si es corto, siempre entre uno y `LEAD_DAYS`.
	 *
	 * @param int $span_days Plazo de la última compra, en días.
	 */
	public static function lead_days( int $span_days ): int {
		return max( 1, min( self::LEAD_DAYS, intdiv( $span_days, 4 ) ) );
	}

	/**
	 * Agenda, mueve o cancela el borrador del aviso del hilo. Idempotente.
	 *
	 * Resultado: `status` `scheduled`, `exists`, `cancelled`, `blocked`, `none`, `skip`, `off` o `error`; `reason`; `job_id` y
	 * `due_at` si hay trabajo. `none/no_duration` significa que ningún producto comprado tiene duración: no se tocó la agenda.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function plan( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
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
				return PlanReorder::result( 'none', 'no_history' );
			}
			if ( 0 === $model['with_duration'] ) {
				return PlanReorder::result( 'none', 'no_duration' );
			}
			$stop = PlanReorder::judge( $this->facts, 'repurchase', $subject, self::CHANNEL, $model['last'] );
			if ( null !== $stop ) {
				$this->cancel_own( $scope, $user, $stop['cancel'] );
				return PlanReorder::result( $stop['status'], $stop['reason'] );
			}
			$lines = $this->pending( $model, $now );
			if ( array() === $lines ) {
				$had = $this->cancel_own( $scope, $user, 'commerce_changed' );
				return PlanReorder::result( $had ? 'cancelled' : 'none', 'nothing_due' );
			}
			$signature = self::signature( $lines, $model['last'] );
			$job_id    = PlanReorder::job_id( $thread, self::SLOT, 'clock|' . $signature );
			$old       = $this->ledger['job_ref']( $user, self::SLOT );
			if ( is_string( $old ) && $old !== $job_id ) {
				// Con una duración cargada manda este reloj: el trabajo anterior de la casilla (propio o de `PlanReorder`) cede.
				PlanReorder::cancel_job( $this->store, $scope, $old, 'commerce_changed' );
			}
			$job = array(
				'id'        => $job_id,
				'thread_id' => $thread,
				'purpose'   => 'replenish',
				'due_at'    => gmdate( 'Y-m-d\TH:i:s\Z', PlanReorder::slot( $lines[0]['due_at'] ) ),
			);
			try {
				$saved = $this->agenda->handle( $scope, $job, self::KEY_PREFIX . substr( hash( 'sha256', $thread . '|replenish|' . $signature ), 0, 48 ) );
				if ( 'cancelled' === ( $saved['status'] ?? null ) ) {
					// Un borrador cancelado no revive dentro del mismo plan: solo una compra o un aplazamiento crean otro.
					return PlanReorder::result( 'cancelled', 'cancelled_earlier', array( 'job_id' => $job_id ) );
				}
				$status = 'scheduled';
			} catch ( OperationRejected $rejected ) {
				if ( 'conflict' !== $rejected->reason ) {
					return PlanReorder::result( 'error', 'invalid_request' );
				}
				$status = 'exists';
			}
			if ( $old !== $job_id && true !== $this->ledger['save_job_ref']( $user, self::SLOT, $job_id ) ) {
				return PlanReorder::result( 'error', 'save_failed' );
			}
			return PlanReorder::result(
				$status,
				'draft',
				array(
					'job_id' => $job_id,
					'due_at' => $job['due_at'],
				)
			);
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Última comprobación antes de salir. Relee todo y, si procede, reserva el contacto y compone el texto con su carrito.
	 *
	 * Con `status` `send`: armar el carrito con `cart`, enviar `text` y avisar con {@see self::finished()}. Cualquier otro estado
	 * no reservó nada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $user Cuenta.
	 * @param string                                     $thread Hilo.
	 * @return array<string,mixed>
	 */
	public function before_send( array $scope, int $user, string $thread ): array {
		if ( ! $this->on() ) {
			return PlanReorder::result( 'off', 'off' );
		}
		$guard = $this->guard( $user, $thread );
		if ( null !== $guard ) {
			return $guard;
		}
		if ( self::CHANNEL !== $scope['channel'] ) {
			return PlanReorder::result( 'blocked', 'channel_blocked' );
		}
		$ref = '';
		try {
			$now     = $this->clock->now()->getTimestamp();
			$subject = $this->subject( $user );
			$model   = $this->model( $user );
			$job_id  = $this->ledger['job_ref']( $user, self::SLOT );
			if ( null === $subject || null === $model['last'] || ! is_string( $job_id ) ) {
				return PlanReorder::result( 'none', 'not_scheduled' );
			}
			$job = $this->store->find( $scope, $job_id );
			if ( null === $job || ! self::is_own( $job ) || ! in_array( $job['status'] ?? null, array( 'scheduled', 'held', 'blocked' ), true ) ) {
				return PlanReorder::result( 'none', 'not_scheduled' );
			}
			$stop = PlanReorder::judge( $this->facts, 'repurchase', $subject, self::CHANNEL, $model['last'] );
			if ( null !== $stop ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, $stop['cancel'] );
				return PlanReorder::result( $stop['status'], $stop['reason'], array( 'job_id' => $job_id ) );
			}
			$lines = $this->pending( $model, $now );
			if ( array() === $lines || PlanReorder::job_id( $thread, self::SLOT, 'clock|' . self::signature( $lines, $model['last'] ) ) !== $job_id ) {
				// Recompró (la huella cambió), aplazó, o se quitó la duración: este borrador ya no corresponde. `plan` crea el nuevo.
				PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
				return PlanReorder::result( 'cancelled', array() === $lines ? 'nothing_due' : 'superseded', array( 'job_id' => $job_id ) );
			}
			$send = $this->available( $lines );
			if ( array() === $send ) {
				PlanReorder::cancel_job( $this->store, $scope, $job_id, 'commerce_changed' );
				return PlanReorder::result( 'cancelled', 'unavailable', array( 'job_id' => $job_id ) );
			}
			$due = $this->agenda->due( $scope, $job_id );
			if ( 'held' !== $due['status'] || 'allowed' !== $due['reason'] ) {
				return PlanReorder::from_agenda( $due, $job_id );
			}
			$ref     = 'repurchase:' . $subject['person'] . ':' . PlanReorder::period( $now );
			$outcome = $this->reserve->reserve(
				$ref,
				self::CHANNEL,
				array(
					'email'           => $subject['email'],
					'user_id'         => $subject['user_id'],
					'origin_at'       => $model['last']['at'],
					'origin_order_id' => $model['last']['order_id'],
					'aliases'         => $subject['aliases'],
				)
			);
			if ( ReserveContact::RESERVED !== $outcome ) {
				$why = PlanReorder::from_reserve( $outcome );
				if ( null !== $why['cancel'] ) {
					PlanReorder::cancel_job( $this->store, $scope, $job_id, $why['cancel'] );
				}
				return PlanReorder::result( $why['status'], $why['reason'], array( 'job_id' => $job_id ) );
			}
			try {
				// Con la reserva en la mano: una compra o un aplazamiento que llegó en medio gana la carrera.
				$fresh = $this->model( $user );
				$again = $this->pending( $fresh, $this->clock->now()->getTimestamp() );
				if ( null === $fresh['last'] || PlanReorder::job_id( $thread, self::SLOT, 'clock|' . self::signature( $again, $fresh['last'] ) ) !== $job_id ) {
					$this->reserve->finish( $ref, self::CHANNEL, 'aborted' );
					return PlanReorder::result( 'cancelled', 'superseded', array( 'job_id' => $job_id ) );
				}
				$total = 0;
				$cart  = array();
				foreach ( $send as $line ) {
					$total += $line['line_cents'];
					$cart[] = array(
						'product_id'   => $line['product_id'],
						'variation_id' => $line['variation_id'],
						'variant_key'  => $line['variant_key'],
						'quantity'     => $line['quantity'],
						'unit_cents'   => $line['unit_cents'],
						'line_cents'   => $line['line_cents'],
						'label'        => PlanReorder::clean( $line['label'] ),
					);
				}
				$text = $this->compose( $send, $total );
			} catch ( Throwable ) {
				$this->reserve->finish( $ref, self::CHANNEL, 'aborted' );
				return PlanReorder::result( 'error', 'unavailable', array( 'job_id' => $job_id ) );
			}
			return PlanReorder::result(
				'send',
				'allowed',
				array(
					'job_id'      => $job_id,
					'text'        => $text,
					'ref'         => $ref,
					'channel'     => self::CHANNEL,
					'user'        => $user,
					'cart'        => $cart,
					'total_cents' => $total,
					'lines'       => array_map(
						static fn( array $line ): array => array(
							'product_id' => $line['product_id'],
							'last_at'    => $line['last_at'],
						),
						$send
					),
					'est_at'      => $send[0]['est_at'],
				)
			);
		} catch ( OperationRejected $rejected ) {
			return 'not_due' === $rejected->reason
				? PlanReorder::result( 'not_due', 'not_due' )
				: PlanReorder::result( 'none', 'not_scheduled' );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'unavailable' );
		}
	}

	/**
	 * Cierra la reserva con el resultado del envío (y del carrito: si no se armó, informar `failed`).
	 *
	 * `sent` y `ambiguous` marcan cada producto como ya avisado para esa compra; `failed` y `aborted` liberan sin marcar.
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
	 * Si el trabajo es de este reloj y no de `PlanReorder`.
	 *
	 * @param array<string,mixed> $job Trabajo de la agenda.
	 */
	private static function is_own( array $job ): bool {
		return is_string( $job['command_key'] ?? null ) && str_starts_with( $job['command_key'], self::KEY_PREFIX );
	}

	/**
	 * Huella del aviso: por producto, el día local de salida y la última compra de ese producto, más la última compra de la
	 * persona. Una compra nueva o un aplazamiento cambian la huella: el borrador viejo se cancela y se recalcula.
	 *
	 * @param list<array<string,mixed>>  $lines Líneas pendientes.
	 * @param array{order_id:int,at:int} $last Última compra pagada.
	 */
	private static function signature( array $lines, array $last ): string {
		$parts = array();
		foreach ( $lines as $line ) {
			$parts[ $line['product_id'] ] = $line['product_id'] . ':' . gmdate( 'Ymd', PlanReorder::slot( $line['due_at'] ) + 3600 ) . ':' . $line['last_at'] . ':' . $line['quantity'];
		}
		ksort( $parts );
		return implode( '|', $parts ) . '|last:' . $last['order_id'] . ':' . $last['at'];
	}

	/**
	 * Texto del aviso.
	 *
	 * @param list<array<string,mixed>> $lines Líneas que salen.
	 * @param int                       $total Total de hoy, en unidades menores.
	 * @throws RuntimeException Si falta la sección.
	 */
	private function compose( array $lines, int $total ): string {
		$items = implode(
			"\n",
			array_map(
				static fn( array $line ): string => '• ' . PlanReorder::clean( $line['label'] ) . ' × ' . $line['quantity'] . ' — ' . self::money( $line['line_cents'] ),
				$lines
			)
		);
		$all   = PlanReorder::sections(
			$this->copy->render(
				'replenish',
				array(
					'items' => $items,
					'total' => self::money( $total ),
					'date'  => PlanReorder::date_label( $lines[0]['est_at'] ),
				)
			),
			array( 'notice' )
		);
		return $all['notice'];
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
	 * Quita de un aviso lo que ya no se puede comprar, con nombre y precio vigentes.
	 *
	 * @param list<array<string,mixed>> $lines Líneas pendientes.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si el catálogo no responde: nada sale.
	 */
	private function available( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			try {
				$offer = $this->catalog->find( $line['product_id'], $line['variation_id'], $line['variant_key'] );
			} catch ( InvalidArgumentException ) {
				continue;
			} catch ( Throwable ) {
				throw new RuntimeException( 'catalog_unavailable' );
			}
			if ( ! $offer instanceof ProductOffer || ! $offer->available || $offer->product_id !== $line['product_id']
				|| $offer->variation_id !== $line['variation_id'] || $offer->variant_key !== $line['variant_key'] ) {
				continue;
			}
			$amount = $offer->price->times( $line['quantity'] );
			$out[]  = $line + array(
				'label'      => $offer->label,
				'unit_cents' => $offer->price->cents,
				'line_cents' => $amount->cents,
			);
		}
		return $out;
	}

	/**
	 * Productos que ya toca avisar y que no se avisaron para esa compra ni por correo, agrupados en un solo aviso.
	 *
	 * @param array<string,mixed> $model Modelo de `model()`.
	 * @param int                 $now Instante UTC.
	 * @return list<array<string,mixed>>
	 */
	private function pending( array $model, int $now ): array {
		$mailed = array();
		$out    = array();
		foreach ( $model['lines'] as $line ) {
			if ( $line['notified'] || $now > $line['est_at'] + self::STALE_DAYS * 86400 || $line['due_at'] > $now + self::MAX_AHEAD_DAYS * 86400 ) {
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
	 * Fechas de término por producto con duración.
	 *
	 * @param int $user Cuenta.
	 * @return array{last:?array{order_id:int,at:int},with_duration:int,lines:list<array<string,mixed>>}
	 * @throws InvalidArgumentException Si el libro o la duración devuelven algo fuera de contrato.
	 */
	private function model( int $user ): array {
		$history = $this->history( $user );
		if ( array() === $history ) {
			return array(
				'last'          => null,
				'with_duration' => 0,
				'lines'         => array(),
			);
		}
		$prefs = $this->prefs( $user );
		$by    = array();
		foreach ( $history as $order ) {
			foreach ( $order['lines'] as $line ) {
				$id = $line['product_id'];
				if ( ! isset( $by[ $id ] ) ) {
					// El historial viene del más reciente al más antiguo: la primera línea de cada producto es la última compra.
					$by[ $id ] = array(
						'line'      => $line,
						'last_at'   => $order['at'],
						'order'     => $order['order_id'],
						'purchases' => array(),
					);
				}
				$by[ $id ]['purchases'][] = array(
					'at'       => $order['at'],
					'quantity' => $line['quantity'],
				);
			}
		}
		$lines = array();
		$with  = 0;
		foreach ( $by as $id => $row ) {
			$days = $this->days( $id );
			if ( null === $days ) {
				continue;
			}
			++$with;
			$end     = self::runout( $row['purchases'], $days );
			$remind  = $end - self::lead_days( $row['line']['quantity'] * $days ) * 86400;
			$pref    = $prefs[ $id ] ?? array(
				'defer_until'  => 0,
				'notified_for' => 0,
			);
			$due     = max( $remind, $pref['defer_until'] );
			$lines[] = array(
				'product_id'   => $id,
				'variation_id' => $row['line']['variation_id'],
				'variant_key'  => $row['line']['variant_key'],
				'quantity'     => $row['line']['quantity'],
				'name'         => $row['line']['name'],
				'last_at'      => $row['last_at'],
				'order_id'     => $row['order'],
				'days'         => $days,
				'end_at'       => $end,
				'est_at'       => max( $end, $due ),
				'due_at'       => $due,
				'notified'     => $pref['notified_for'] === $row['last_at'],
			);
		}
		usort( $lines, static fn( array $a, array $b ): int => array( $a['due_at'], $a['product_id'] ) <=> array( $b['due_at'], $b['product_id'] ) );
		return array(
			'last'          => array(
				'order_id' => $history[0]['order_id'],
				'at'       => $history[0]['at'],
			),
			'with_duration' => $with,
			'lines'         => $lines,
		);
	}

	/**
	 * Duración de una unidad según la ficha, o nulo si no hay o está fuera de rango.
	 *
	 * @param int $product_id Producto.
	 * @throws InvalidArgumentException Si la función devuelve un tipo ajeno.
	 */
	private function days( int $product_id ): ?int {
		$days = ( $this->duration )( $product_id );
		if ( null === $days ) {
			return null;
		}
		if ( ! is_int( $days ) ) {
			throw new InvalidArgumentException( 'bad_duration' );
		}
		return $days >= self::MIN_DURATION && $days <= self::MAX_DURATION ? $days : null;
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
			return PlanReorder::result( 'skip', 'invalid' );
		}
		try {
			$owner = $this->ledger['owner']( $thread );
		} catch ( Throwable ) {
			return PlanReorder::result( 'error', 'read_failed' );
		}
		return ( is_int( $owner ) && $owner === $user ) ? null : PlanReorder::result( 'skip', 'identity' );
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
	 * Cancela el trabajo de la casilla solo si es de este reloj (no el de `PlanReorder`).
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Cuenta.
	 * @param string|null                                $reason Causa; nulo si el estado no cancela.
	 * @return bool Verdadero si había uno abierto.
	 */
	private function cancel_own( array $scope, int $user, ?string $reason ): bool {
		if ( null === $reason ) {
			return false;
		}
		$ref = $this->ledger['job_ref']( $user, self::SLOT );
		if ( ! is_string( $ref ) ) {
			return false;
		}
		$job = $this->store->find( $scope, $ref );
		return null !== $job && self::is_own( $job ) && PlanReorder::cancel_job( $this->store, $scope, $ref, $reason );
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

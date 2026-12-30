<?php
/**
 * Lectura de compras y preferencias de recompra de la tienda.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use Closure;
use RuntimeException;

/**
 * Adaptador del libro de `PlanReorder` y `PlanReactivation` sobre lo que ya existe en el tema:
 *  - los pedidos pagados de la cuenta (`wc_get_orders`, compatible con HPOS), con sus líneas y la clave de presentación
 *    `_bsc_product_variant_key` que el chat y el carrito guardan en cada línea;
 *  - los días de recompra y los meses de inactividad de `emails/bsc-followup-emails.php` (los mismos del panel de cuenta de
 *    Growth y de los correos), y las marcas de correo ya enviado por pedido (`_bsc_repurchase_recommendation_email_sent_at`,
 *    `_bsc_inactivity_5_month_email_sent_at`).
 *
 * Solo escribe tres metadatos de usuario propios del chat, nunca los del correo ni los pedidos:
 *  - `_bsc_chat_repurchase_prefs`: por producto, hasta cuándo aplazó el aviso y para qué compra ya se le avisó;
 *  - `_bsc_chat_reactivated_for`: compra para la que el chat ya escribió por inactividad;
 *  - `_bsc_chat_repurchase_jobs`: el trabajo de agenda vigente de cada casilla (`repurchase`, `inactive`).
 *
 * Toda escritura se vuelve a leer: devuelve verdadero solo si lo guardado coincide.
 */
final class Repurchase {
	/** Aplazamientos y avisos por producto. */
	public const PREFS_KEY = '_bsc_chat_repurchase_prefs';

	/** Compra para la que ya se escribió por inactividad. */
	public const REACTIVATED_KEY = '_bsc_chat_reactivated_for';

	/** Trabajo de agenda vigente por casilla. */
	public const JOBS_KEY = '_bsc_chat_repurchase_jobs';

	/** Marca del correo por pedido y motivo. */
	private const EMAIL_MARKS = array(
		'repurchase' => '_bsc_repurchase_recommendation_email_sent_at',
		'inactive'   => '_bsc_inactivity_5_month_email_sent_at',
	);

	/** Estados que cuentan como compra pagada (los mismos de la cola de seguimientos del tema). */
	private const PAID = array( 'processing', 'preparing', 'shipped', 'completed' );

	/** Pedidos que se leen por cuenta. */
	private const ORDER_LIMIT = 30;

	/**
	 * Inyecta la resolución de la cuenta verificada de un hilo.
	 *
	 * @param Closure $owner_of `fn( string $thread ): ?int`: la cuenta verificada del hilo (`identity_of()->customer_id` solo si
	 *                          `verified_at` no es nulo). Nunca lo que la persona escriba.
	 */
	public function __construct( private readonly Closure $owner_of ) {}

	/**
	 * Funciones del libro.
	 *
	 * @return array<string,Closure>
	 */
	public function ledger(): array {
		return array(
			'owner'            => fn( string $thread ): ?int => $this->owner( $thread ),
			'subject'          => fn( int $user ): ?array => $this->subject( $user ),
			'history'          => fn( int $user ): array => $this->history( $user ),
			'prefs'            => fn( int $user ): array => $this->prefs( $user ),
			'defer'            => fn( int $user, int $product, int $until ): bool => $this->defer( $user, $product, $until ),
			'mark_notified'    => fn( int $user, int $product, int $purchase_at ): bool => $this->mark_notified( $user, $product, $purchase_at ),
			'email_sent'       => fn( int $order, string $kind ): bool => $this->email_sent( $order, $kind ),
			'default_days'     => fn(): int => $this->default_days(),
			'inactive_months'  => fn(): int => $this->inactive_months(),
			'reactivated_for'  => fn( int $user ): int => $this->reactivated_for( $user ),
			'mark_reactivated' => fn( int $user, int $purchase_at ): bool => $this->mark_reactivated( $user, $purchase_at ),
			'job_ref'          => fn( int $user, string $slot ): ?string => $this->job_ref( $user, $slot ),
			'save_job_ref'     => fn( int $user, string $slot, string $job ): bool => $this->save_job_ref( $user, $slot, $job ),
		);
	}

	/**
	 * Cuenta verificada del hilo.
	 *
	 * @param string $thread Hilo.
	 */
	public function owner( string $thread ): ?int {
		$owner = ( $this->owner_of )( $thread );
		return is_int( $owner ) && $owner > 0 ? $owner : null;
	}

	/**
	 * Cuenta y correo para la evidencia, con la clave seudónima del tema.
	 *
	 * @param int $user Cuenta.
	 * @return array{email:string,user_id:int,person:string,aliases:list<string>}|null
	 */
	public function subject( int $user ): ?array {
		$data  = get_userdata( $user );
		$email = is_object( $data ) ? strtolower( trim( (string) ( $data->user_email ?? '' ) ) ) : '';
		if ( $user < 1 || '' === $email || ! is_email( $email ) ) {
			return null;
		}
		$person = function_exists( 'bsc_marketing_reminder_person_key' )
			? (string) bsc_marketing_reminder_person_key( $email, $user )
			: hash_hmac( 'sha256', 'u:' . $user, wp_salt( 'auth' ) );
		$guest  = function_exists( 'bsc_marketing_reminder_person_key' )
			? (string) bsc_marketing_reminder_person_key( $email )
			: hash_hmac( 'sha256', 'e:' . $email, wp_salt( 'auth' ) );
		return array(
			'email'   => $email,
			'user_id' => $user,
			'person'  => $person,
			'aliases' => array( $guest ), // La persona como invitada, antes de registrarse.
		);
	}

	/**
	 * Pedidos pagados de la cuenta, del más reciente al más antiguo, con sus líneas de producto.
	 *
	 * @param int $user Cuenta.
	 * @return list<array{order_id:int,at:int,lines:list<array{product_id:int,variation_id:?int,variant_key:?string,quantity:int,name:string}>}>
	 * @throws RuntimeException Si WooCommerce no está disponible: quien llama no debe tomarlo por «sin compras».
	 */
	public function history( int $user ): array {
		if ( $user < 1 ) {
			return array();
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			throw new RuntimeException( 'woocommerce_unavailable' );
		}
		$paid   = function_exists( 'bsc_get_followup_paid_statuses' ) ? (array) bsc_get_followup_paid_statuses() : self::PAID;
		$orders = wc_get_orders(
			array(
				'customer_id' => $user,
				'status'      => $paid,
				'limit'       => self::ORDER_LIMIT,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'return'      => 'objects',
			)
		);
		if ( ! is_array( $orders ) ) {
			throw new RuntimeException( 'orders_unreadable' );
		}
		$out = array();
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_qty_refunded_for_item' ) ) {
				throw new RuntimeException( 'order_refunds_unavailable' );
			}
			$created = is_object( $order ) ? $order->get_date_created() : null;
			if ( ! is_object( $created ) ) {
				continue;
			}
			$lines = array();
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$product   = (int) $item->get_product_id();
				$variation = (int) $item->get_variation_id();
				$quantity  = max( 0, (int) $item->get_quantity() + min( 0, (int) $order->get_qty_refunded_for_item( $item->get_id() ) ) );
				$key       = (string) $item->get_meta( '_bsc_product_variant_key', true );
				if ( $product < 1 || $quantity < 1 ) {
					continue;
				}
				$lines[] = array(
					'product_id'   => $product,
					'variation_id' => $variation > 0 ? $variation : null,
					'variant_key'  => ( $variation < 1 && '' !== $key ) ? $key : null,
					'quantity'     => min( 99, $quantity ),
					'name'         => wp_strip_all_tags( (string) $item->get_name() ),
				);
			}
			$out[] = array(
				'order_id' => (int) $order->get_id(),
				'at'       => (int) $created->getTimestamp(),
				'lines'    => $lines,
			);
		}
		return $out;
	}

	/**
	 * Aplazamientos y avisos por producto.
	 *
	 * @param int $user Cuenta.
	 * @return array<int,array{defer_until:int,notified_for:int}>
	 */
	public function prefs( int $user ): array {
		$raw = get_user_meta( $user, self::PREFS_KEY, true );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id => $row ) {
			if ( ! is_array( $row ) || (int) $id < 1 ) {
				continue;
			}
			$out[ (int) $id ] = array(
				'defer_until'  => max( 0, (int) ( $row['defer_until'] ?? 0 ) ),
				'notified_for' => max( 0, (int) ( $row['notified_for'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/**
	 * Aplaza el aviso de un producto y borra su marca de «ya avisado» para que el nuevo aviso pueda salir.
	 *
	 * @param int $user Cuenta.
	 * @param int $product Producto.
	 * @param int $until Instante UTC.
	 * @return bool Verdadero solo si lo guardado se vuelve a leer igual.
	 */
	public function defer( int $user, int $product, int $until ): bool {
		if ( $user < 1 || $product < 1 || $until < 1 ) {
			return false;
		}
		$prefs             = $this->prefs( $user );
		$prefs[ $product ] = array(
			'defer_until'  => $until,
			'notified_for' => 0,
		);
		update_user_meta( $user, self::PREFS_KEY, $prefs );
		return ( $this->prefs( $user )[ $product ] ?? null ) === $prefs[ $product ];
	}

	/**
	 * Marca que ese ciclo (la compra de ese instante) ya se avisó.
	 *
	 * @param int $user Cuenta.
	 * @param int $product Producto.
	 * @param int $purchase_at Instante UTC de la compra que originó el aviso.
	 * @return bool Verdadero solo si lo guardado se vuelve a leer igual.
	 */
	public function mark_notified( int $user, int $product, int $purchase_at ): bool {
		if ( $user < 1 || $product < 1 || $purchase_at < 1 ) {
			return false;
		}
		$prefs                             = $this->prefs( $user );
		$prefs[ $product ]                 = $prefs[ $product ] ?? array(
			'defer_until'  => 0,
			'notified_for' => 0,
		);
		$prefs[ $product ]['notified_for'] = $purchase_at;
		update_user_meta( $user, self::PREFS_KEY, $prefs );
		return ( $this->prefs( $user )[ $product ] ?? null ) === $prefs[ $product ];
	}

	/**
	 * Si el correo de ese motivo ya salió por ese pedido. Lanza si no se puede leer el pedido.
	 *
	 * @param int    $order Pedido.
	 * @param string $kind `repurchase` o `inactive`.
	 * @throws RuntimeException Si no se puede leer.
	 */
	public function email_sent( int $order, string $kind ): bool {
		if ( ! isset( self::EMAIL_MARKS[ $kind ] ) || ! function_exists( 'wc_get_order' ) ) {
			throw new RuntimeException( 'email_state_unreadable' );
		}
		$object = wc_get_order( $order );
		if ( ! is_object( $object ) ) {
			throw new RuntimeException( 'order_unreadable' );
		}
		return '' !== (string) $object->get_meta( self::EMAIL_MARKS[ $kind ], true );
	}

	/** Días de recompra del tema; 90 si el tema no está cargado. */
	public function default_days(): int {
		return function_exists( 'bsc_get_repurchase_inactivity_days' ) ? max( 1, (int) bsc_get_repurchase_inactivity_days() ) : 90;
	}

	/** Meses de inactividad del tema; 5 si el tema no está cargado. */
	public function inactive_months(): int {
		return function_exists( 'bsc_get_inactivity_followup_months' ) ? max( 1, (int) bsc_get_inactivity_followup_months() ) : 5;
	}

	/**
	 * Compra para la que el chat ya escribió por inactividad.
	 *
	 * @param int $user Cuenta.
	 */
	public function reactivated_for( int $user ): int {
		return max( 0, (int) get_user_meta( $user, self::REACTIVATED_KEY, true ) );
	}

	/**
	 * Deja la marca de reactivación.
	 *
	 * @param int $user Cuenta.
	 * @param int $purchase_at Instante UTC de la última compra.
	 * @return bool Verdadero solo si lo guardado se vuelve a leer igual.
	 */
	public function mark_reactivated( int $user, int $purchase_at ): bool {
		if ( $user < 1 || $purchase_at < 1 ) {
			return false;
		}
		update_user_meta( $user, self::REACTIVATED_KEY, $purchase_at );
		return $this->reactivated_for( $user ) === $purchase_at;
	}

	/**
	 * Trabajo de agenda vigente de una casilla.
	 *
	 * @param int    $user Cuenta.
	 * @param string $slot `repurchase` o `inactive`.
	 */
	public function job_ref( int $user, string $slot ): ?string {
		$raw = get_user_meta( $user, self::JOBS_KEY, true );
		$job = is_array( $raw ) ? ( $raw[ $slot ] ?? null ) : null;
		return is_string( $job ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $job ) ? $job : null;
	}

	/**
	 * Guarda el trabajo vigente de una casilla.
	 *
	 * @param int    $user Cuenta.
	 * @param string $slot `repurchase` o `inactive`.
	 * @param string $job Trabajo.
	 * @return bool Verdadero solo si lo guardado se vuelve a leer igual.
	 */
	public function save_job_ref( int $user, string $slot, string $job ): bool {
		if ( $user < 1 || ! in_array( $slot, array( 'repurchase', 'inactive' ), true ) ) {
			return false;
		}
		$raw          = get_user_meta( $user, self::JOBS_KEY, true );
		$raw          = is_array( $raw ) ? $raw : array();
		$raw[ $slot ] = $job;
		update_user_meta( $user, self::JOBS_KEY, $raw );
		return $this->job_ref( $user, $slot ) === $job;
	}
}

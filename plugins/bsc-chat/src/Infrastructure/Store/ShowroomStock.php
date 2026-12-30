<?php
/**
 * Existencias del showroom y apartados para recoger.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use wpdb;

/**
 * Descuenta y devuelve solo el stock `tienda` (showroom) con las operaciones estrictas
 * de BSC_Stock. Nunca toca `bodega`, que es el inventario de la tienda en línea.
 *
 * Cada escritura corre bajo el bloqueo por producto de BSC_Stock::with_product_lock, que
 * abre una transacción: si el descuento falla, el registro del apartado se revierte.
 * No registra datos personales: la tabla guarda solo el ID numérico de la clienta.
 *
 * Orden de bloqueos, siempre el mismo para evitar interbloqueos: primero el de la clienta
 * (serializa sus apartados y hace idempotente la repetición) y después el del producto.
 */
final readonly class ShowroomStock {
	/** Intentos de liberación antes de marcar un apartado como fallido. */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Recibe la conexión y los límites por clienta.
	 *
	 * @param wpdb $db Conexión WordPress.
	 * @param int  $max_active Apartados activos simultáneos por clienta.
	 * @param int  $cooldown Segundos sin poder apartar tras un vencimiento sin recoger.
	 */
	public function __construct( private wpdb $db, private int $max_active = 3, private int $cooldown = 86400 ) {}

	/**
	 * Devuelve la clienta solo con identidad verificada en un hilo del equipo.
	 *
	 * @param string $thread Conversación.
	 * @param int    $team Equipo autorizado.
	 * @throws OperationRejected Con `unavailable` si la consulta falla.
	 */
	public function verified_customer( string $thread, int $team ): ?int {
		if ( ! CommandInput::uuid( $thread ) || $team < 1 ) {
			return null;
		}
		$threads    = $this->db->prefix . 'bsc_chat_threads';
		$identities = $this->db->prefix . 'bsc_chat_identities';
		$row        = $this->db->get_row(
			$this->db->prepare(
				"SELECT i.customer_id FROM `{$threads}` t JOIN `{$identities}` i ON i.id=t.identity_id WHERE t.id=%s AND t.team_id=%d AND i.customer_id>0 AND i.verified_at IS NOT NULL AND i.verified_at<=UTC_TIMESTAMP(6)",
				$thread,
				$team
			)
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $row && (int) $row->customer_id > 0 ? (int) $row->customer_id : null;
	}

	/**
	 * Lee el stock `tienda` de un producto publicado.
	 *
	 * Un producto con matriz de variantes exige variante: `get_stock` suma todas, pero un
	 * descuento sin variante iría al meta del padre, que la sincronización pisa.
	 *
	 * @param int    $product_id Producto.
	 * @param string $variant_key Variante o cadena vacía.
	 * @throws OperationRejected Con `invalid_request` si el producto exige variante y no llega.
	 */
	public function showroom_units( int $product_id, string $variant_key ): ?int {
		if ( ! class_exists( 'BSC_Stock' ) || ! function_exists( 'get_post_status' ) || 'publish' !== get_post_status( $product_id ) || ! \BSC_Stock::has_dual_stock( $product_id ) ) {
			return null;
		}
		$matrix = function_exists( 'bsc_product_has_saved_variant_matrix' ) && bsc_product_has_saved_variant_matrix( $product_id );
		if ( $matrix && '' === $variant_key ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( ! $matrix && '' !== $variant_key ) {
			return null;
		}
		$stock = '' === $variant_key ? \BSC_Stock::get_stock( $product_id ) : \BSC_Stock::get_variant_stock( $product_id, $variant_key );
		return max( 0, (int) ( $stock['tienda'] ?? 0 ) );
	}

	/**
	 * Apartado activo de la clienta para un producto y variante.
	 *
	 * @param int    $customer Clienta.
	 * @param int    $product_id Producto.
	 * @param string $variant_key Variante o cadena vacía.
	 * @return array{id:string,expires_at:int,quantity:int}|null
	 * @throws OperationRejected Con `unavailable` si la consulta falla.
	 */
	public function active_pickup( int $customer, int $product_id, string $variant_key ): ?array {
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT id, expires_at, quantity FROM `{$table}` WHERE customer_id=%d AND product_id=%d AND variant_key=%s AND active=1", $customer, $product_id, $variant_key ),
			ARRAY_A
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return is_array( $row )
			? array(
				'id'         => (string) $row['id'],
				'expires_at' => (int) $row['expires_at'],
				'quantity'   => (int) $row['quantity'],
			)
			: null;
	}

	/**
	 * Aparta una unidad: repetición idempotente, límites por clienta y descuento atómico.
	 *
	 * La unicidad la sostiene el índice único: no se leen filas inexistentes con bloqueo,
	 * porque eso toma bloqueos de hueco que interbloquean a clientas distintas.
	 *
	 * @param int    $customer Clienta verificada.
	 * @param int    $product_id Producto.
	 * @param string $variant_key Variante o cadena vacía.
	 * @param int    $quantity Unidades.
	 * @param int    $now Instante Unix.
	 * @param int    $expires_at Vencimiento Unix.
	 * @return array{state:string,id:string,expires_at:int,quantity:int} Estado reserved, already_reserved, sold_out o limit.
	 * @throws OperationRejected Con `unavailable` si no se puede operar o `invalid_request` si falta la variante.
	 */
	public function reserve( int $customer, int $product_id, string $variant_key, int $quantity, int $now, int $expires_at ): array {
		if ( ! class_exists( 'BSC_Stock' ) || $customer < 1 || $product_id < 1 || $quantity < 1 ) {
			throw new OperationRejected( 'unavailable' );
		}
		$none = static fn( string $state ): array => array(
			'state'      => $state,
			'id'         => '',
			'expires_at' => 0,
			'quantity'   => 0,
		);
		// Falla antes de bloquear si el producto exige variante.
		if ( null === $this->showroom_units( $product_id, $variant_key ) ) {
			return $none( 'sold_out' );
		}
		$lock = 'bscpk:' . md5( $this->db->prefix . $customer );
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		try {
			$mine = $this->active_pickup( $customer, $product_id, $variant_key );
			if ( null !== $mine ) {
				return array( 'state' => 'already_reserved' ) + $mine;
			}
			if ( $this->over_limit( $customer, $now ) ) {
				return $none( 'limit' );
			}
			$id = self::uuid();
			for ( $try = 0; $try < 2; ++$try ) {
				$result = \BSC_Stock::with_product_lock(
					$product_id,
					fn() => $this->reserve_locked( $id, $customer, $product_id, $variant_key, $quantity, $now, $expires_at )
				);
				if ( ! is_wp_error( $result ) ) {
					return array(
						'state'      => 'reserved',
						'id'         => $id,
						'expires_at' => $expires_at,
						'quantity'   => $quantity,
					);
				}
				$code = $result->get_error_code();
				if ( 'bsc_stock_shortage' === $code ) {
					return $none( 'sold_out' );
				}
				if ( 'bsc_pickup_duplicate' === $code ) {
					$mine = $this->active_pickup( $customer, $product_id, $variant_key );
					return null === $mine ? $none( 'sold_out' ) : array( 'state' => 'already_reserved' ) + $mine;
				}
				// Un interbloqueo revierte la transacción entera: se reintenta una vez.
				if ( 'bsc_pickup_deadlock' !== $code ) {
					break;
				}
			}
			throw new OperationRejected( 'unavailable' );
		} finally {
			$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Cierra un apartado activo como recogido o cancelado. Idempotente y seguro frente a un vencimiento.
	 *
	 * Recoger no devuelve stock: la unidad ya salió del showroom. Cancelar la devuelve una vez.
	 * Cancelar un apartado ya vencido y sin barrer cuenta para el enfriamiento (`closed_at` > `expires_at`).
	 *
	 * @param string   $id Apartado.
	 * @param string   $mode `collected` o `cancelled`.
	 * @param int      $now Instante Unix.
	 * @param int|null $customer Dueña, o null si cierra el equipo.
	 * @return string `collected`, `cancelled`, `not_found` o `not_active`.
	 * @throws OperationRejected Con `unavailable` si no se puede operar.
	 */
	public function close( string $id, string $mode, int $now, ?int $customer ): string {
		if ( ! class_exists( 'BSC_Stock' ) || ! in_array( $mode, array( 'collected', 'cancelled' ), true ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$row   = $this->db->get_row( $this->db->prepare( "SELECT product_id, customer_id FROM `{$table}` WHERE id=%s", $id ), ARRAY_A );
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! is_array( $row ) || ( null !== $customer && (int) $row['customer_id'] !== $customer ) ) {
			return 'not_found';
		}
		$result = \BSC_Stock::with_product_lock( (int) $row['product_id'], fn() => $this->close_locked( $id, $mode, $now ) );
		if ( is_wp_error( $result ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return (string) $result;
	}

	/**
	 * Libera apartados vencidos, cada uno en su propia transacción.
	 *
	 * Un apartado que no se puede liberar no frena a los demás: se cuenta el intento y,
	 * al tercero o si la variante ya no existe, pasa a `failed` para revisión manual.
	 *
	 * @param int $now Instante Unix.
	 * @param int $limit Máximo por pasada.
	 * @throws OperationRejected Con `unavailable` si no se puede operar.
	 */
	public function release_due( int $now, int $limit ): int {
		if ( ! class_exists( 'BSC_Stock' ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		$table = $this->db->prefix . 'bsc_chat_pickups';
		// Los que ya fallaron van al final de la fila.
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT id, product_id FROM `{$table}` WHERE active=1 AND expires_at<=%d ORDER BY attempts ASC, expires_at ASC LIMIT %d", $now, max( 1, $limit ) ),
			ARRAY_A
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		$released = 0;
		foreach ( (array) $rows as $row ) {
			$id     = (string) $row['id'];
			$result = \BSC_Stock::with_product_lock( (int) $row['product_id'], fn() => $this->release_locked( $id, $now ) );
			if ( is_wp_error( $result ) ) {
				$this->register_failure( $id, $result->get_error_code(), $now );
				continue;
			}
			$released += (int) $result;
		}
		return $released;
	}

	/**
	 * Cuenta un intento fallido y, si es definitivo, aparta la fila de la cola.
	 *
	 * Solo registra el ID del apartado y el código del error, sin datos personales.
	 *
	 * @param string $id Apartado.
	 * @param string $code Código del error.
	 * @param int    $now Instante.
	 */
	private function register_failure( string $id, string $code, int $now ): void {
		// Perder el candado no dice nada de la fila: se reintenta sin contar.
		if ( 'bsc_lock_timeout' === $code ) {
			return;
		}
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$final = 'bsc_variant_stock_missing' === $code ? 1 : 0;
		$this->db->query(
			$this->db->prepare(
				"UPDATE `{$table}` SET attempts=attempts+1, state=IF(%d=1 OR attempts>=%d,'failed',state), closed_at=IF(%d=1 OR attempts>=%d,%d,closed_at), active=IF(%d=1 OR attempts>=%d,NULL,active) WHERE id=%s AND active=1",
				$final,
				self::MAX_ATTEMPTS,
				$final,
				self::MAX_ATTEMPTS,
				$now,
				$final,
				self::MAX_ATTEMPTS,
				$id
			)
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Alerta operativa sin datos personales.
		error_log( sprintf( 'bsc-chat showroom: apartado %s sin liberar (%s)', $id, preg_replace( '/[^a-z0-9_]/', '', strtolower( $code ) ) ) );
	}

	/**
	 * Indica si la clienta ya tiene demasiados apartados o está en enfriamiento.
	 *
	 * @param int $customer Clienta.
	 * @param int $now Instante.
	 * @throws OperationRejected Con `unavailable` si la consulta falla.
	 */
	private function over_limit( int $customer, int $now ): bool {
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$row   = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(active=1) AS open_count, SUM(active IS NULL AND expires_at>%d AND (state='released' OR (state='cancelled' AND closed_at>expires_at))) AS lapsed FROM `{$table}` WHERE customer_id=%d AND (active=1 OR expires_at>%d)",
				$now - $this->cooldown,
				$customer,
				$now - $this->cooldown
			),
			ARRAY_A
		);
		if ( $this->db->last_error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return is_array( $row ) && ( (int) $row['open_count'] >= $this->max_active || ( $this->cooldown > 0 && (int) $row['lapsed'] > 0 ) );
	}

	/**
	 * Cuerpo del apartado. Corre dentro del bloqueo y la transacción del producto.
	 *
	 * @param string $id UUID del apartado.
	 * @param int    $customer Clienta.
	 * @param int    $product_id Producto.
	 * @param string $variant_key Variante.
	 * @param int    $quantity Unidades.
	 * @param int    $now Instante.
	 * @param int    $expires_at Vencimiento.
	 * @return true|\WP_Error
	 */
	private function reserve_locked( string $id, int $customer, int $product_id, string $variant_key, int $quantity, int $now, int $expires_at ) {
		// Sin existencia no se escribe nada.
		if ( ( $this->showroom_units( $product_id, $variant_key ) ?? 0 ) < $quantity ) {
			return new \WP_Error( 'bsc_stock_shortage' );
		}
		$table    = $this->db->prefix . 'bsc_chat_pickups';
		$inserted = $this->db->query(
			$this->db->prepare(
				"INSERT INTO `{$table}` (id,customer_id,product_id,variant_key,quantity,state,active,attempts,created_at,expires_at) VALUES (%s,%d,%d,%s,%d,'active',1,0,%d,%d)",
				$id,
				$customer,
				$product_id,
				$variant_key,
				$quantity,
				$now,
				$expires_at
			)
		);
		if ( 1 !== $inserted ) {
			return new \WP_Error(
				str_contains( $this->db->last_error, 'Duplicate entry' ) ? 'bsc_pickup_duplicate' : ( str_contains( $this->db->last_error, 'Deadlock' ) ? 'bsc_pickup_deadlock' : 'bsc_pickup_write_failed' )
			);
		}
		// La condición de stock suficiente va dentro del UPDATE de BSC_Stock: nunca queda en negativo.
		$stock = '' === $variant_key
			? \BSC_Stock::adjust_strict( $product_id, 'tienda', -$quantity, 'Apartado showroom' )
			: \BSC_Stock::adjust_variant_stock_strict( $product_id, $variant_key, 'tienda', -$quantity, 'Apartado showroom' );
		return is_wp_error( $stock ) ? $stock : true;
	}

	/**
	 * Libera un apartado vencido. Si ya se cerró, no hace nada.
	 *
	 * @param string $id UUID del apartado.
	 * @param int    $now Instante.
	 * @return int|\WP_Error Uno si liberó, cero si ya estaba cerrado o aún no vence.
	 */
	private function release_locked( string $id, int $now ) {
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT product_id, variant_key, quantity FROM `{$table}` WHERE id=%s AND active=1 AND expires_at<=%d FOR UPDATE", $id, $now ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 0;
		}
		$closed = $this->mark_closed( $id, 'released', $now );
		if ( true !== $closed ) {
			return $closed;
		}
		$stock = $this->give_back( $row );
		return is_wp_error( $stock ) ? $stock : 1;
	}

	/**
	 * Cierra por recogida o cancelación. Corre dentro del bloqueo del producto.
	 *
	 * @param string $id Apartado.
	 * @param string $mode `collected` o `cancelled`.
	 * @param int    $now Instante.
	 * @return string|\WP_Error Estado final, `not_found` o `not_active`.
	 */
	private function close_locked( string $id, string $mode, int $now ) {
		$table = $this->db->prefix . 'bsc_chat_pickups';
		$row   = $this->db->get_row(
			$this->db->prepare( "SELECT product_id, variant_key, quantity, state, active FROM `{$table}` WHERE id=%s FOR UPDATE", $id ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 'not_found';
		}
		if ( null === $row['active'] ) {
			// Repetir el mismo cierre no cambia nada; cualquier otro estado final no se pisa.
			return $mode === $row['state'] ? $mode : 'not_active';
		}
		$done = $this->mark_closed( $id, $mode, $now );
		if ( true !== $done ) {
			return $done;
		}
		if ( 'collected' === $mode ) {
			return $mode;
		}
		$stock = $this->give_back( $row );
		return is_wp_error( $stock ) ? $stock : $mode;
	}

	/**
	 * Pasa el apartado de activo a un estado final.
	 *
	 * @param string $id Apartado.
	 * @param string $state Estado final.
	 * @param int    $now Instante.
	 * @return true|\WP_Error
	 */
	private function mark_closed( string $id, string $state, int $now ) {
		$table   = $this->db->prefix . 'bsc_chat_pickups';
		$updated = $this->db->query(
			$this->db->prepare( "UPDATE `{$table}` SET active=NULL, state=%s, closed_at=%d WHERE id=%s AND active=1", $state, $now, $id )
		);
		return 1 === $updated ? true : new \WP_Error( 'bsc_pickup_write_failed' );
	}

	/**
	 * Devuelve la unidad al stock `tienda`.
	 *
	 * @param array<string,mixed> $row Fila con product_id, variant_key y quantity.
	 * @return int|\WP_Error
	 */
	private function give_back( array $row ) {
		$quantity = (int) $row['quantity'];
		$product  = (int) $row['product_id'];
		$variant  = (string) $row['variant_key'];
		return '' === $variant
			? \BSC_Stock::adjust_strict( $product, 'tienda', $quantity, 'Apartado liberado showroom' )
			: \BSC_Stock::adjust_variant_stock_strict( $product, $variant, 'tienda', $quantity, 'Apartado liberado showroom' );
	}

	/** Genera un UUID v4 para el apartado. */
	private static function uuid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}

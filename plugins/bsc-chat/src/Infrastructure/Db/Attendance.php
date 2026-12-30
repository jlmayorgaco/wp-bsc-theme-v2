<?php
/**
 * Registro de asistencia a talleres y entrega de kit (TAL05).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Tablas `bsc_chat_workshop_attendance` y `bsc_chat_workshop_kit_delivery`, una fila por plaza (pedido, taller y horario).
 *
 * - La asistencia (`claim`) se decide con la clave primaria: `INSERT IGNORE` devuelve verdadero solo a quien inserta. Dos pantallas
 *   o dos procesos a la vez dejan una sola fila.
 * - El kit (`deliver_kit`) exige la asistencia y se entrega una sola vez. La fila y el descuento de inventario ocurren en UNA transacción:
 *   o quedan las dos cosas o ninguna. Quien llega segundo espera el bloqueo de la fila y recibe `duplicate`. Si el inventario no alcanza
 *   se deshace todo (`out_of_stock`). `revert_kit` devuelve exactamente lo descontado (instantánea `items`) y deja entregar de nuevo.
 * - Cada marca, entrega y corrección deja quién y cuándo en la propia fila y, con `$audit`, en el registro de cambios de la misma transacción.
 * - El inventario lo mueve `$stock` (WooCommerce en producción): `fn( producto, variación|null, cantidad, 'decrease'|'increase' ): ?int`
 *   devuelve el nivel resultante, nulo si el producto no gestiona inventario y lanza `RuntimeException('out_of_stock')` si no alcanza.
 * - Privacidad: `export` y `erase` operan sobre los pedidos de la titular. El borrado conserva la clave y marca `erased_at`.
 *
 * No decide permisos ni pagos: eso lo hacen `CheckIn` y `WorkshopKits`.
 */
final class Attendance {
	/** Pedidos máximos por operación de privacidad. */
	private const MAX_ORDERS = 500;

	/** Tabla de asistencia. */
	private readonly string $att;

	/** Tabla de entrega del kit. */
	private readonly string $kit;

	/**
	 * Vincula la conexión del sitio, la transacción compartida y las funciones externas.
	 *
	 * @param wpdb        $db Conexión del sitio.
	 * @param UnitOfWork  $work Transacción compartida con el registro de cambios.
	 * @param Closure     $stock Mueve el inventario.
	 * @param Closure|null $audit Deja el cambio en el registro: `fn( entidad, motivo, persona ): void`; se llama dentro de la transacción.
	 * @phpstan-param Closure(int,?int,int,string):?int $stock
	 * @phpstan-param Closure(string,string,int):void|null $audit
	 * @throws InvalidArgumentException Si el prefijo no es seguro.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Closure $stock, private readonly ?Closure $audit = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->att = $db->prefix . 'bsc_chat_workshop_attendance';
		$this->kit = $db->prefix . 'bsc_chat_workshop_kit_delivery';
	}

	/**
	 * Lee la asistencia de una plaza.
	 *
	 * @param int    $order Pedido.
	 * @param int    $workshop Taller.
	 * @param string $slot Horario.
	 * @return array{staff:int,present:int,at:int}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function find( int $order, int $workshop, string $slot ): ?array {
		$row = $this->db->get_row( $this->db->prepare( "SELECT staff_id, present, marked_at FROM `{$this->att}` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s", $order, $workshop, $slot ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'attendance_lookup_failed' );
		}
		return null === $row ? null : array(
			'staff'   => (int) $row->staff_id,
			'present' => (int) $row->present,
			'at'      => (int) $row->marked_at,
		);
	}

	/**
	 * Reclama el registro de asistencia. Verdadero solo para la primera llamada de esa plaza.
	 *
	 * @param int    $order Pedido.
	 * @param int    $workshop Taller.
	 * @param string $slot Horario.
	 * @param int    $staff Persona que marca.
	 * @param int    $present Personas que llegaron.
	 * @param int    $at Segundos Unix UTC.
	 * @throws RuntimeException Si falla la escritura (nada queda a medias).
	 */
	public function claim( int $order, int $workshop, string $slot, int $staff, int $present, int $at ): bool {
		return true === $this->work->run_or_join(
			function () use ( $order, $workshop, $slot, $staff, $present, $at ): bool {
				$done = $this->db->query( $this->db->prepare( "INSERT IGNORE INTO `{$this->att}` (order_id, workshop_id, slot_key, present, staff_id, marked_at) VALUES (%d, %d, %s, %d, %d, %d)", $order, $workshop, $slot, $present, $staff, $at ) );
				if ( false === $done || '' !== $this->db->last_error ) {
					throw new RuntimeException( 'attendance_insert_failed' );
				}
				if ( 1 !== (int) $done ) {
					return false;
				}
				$this->record( 'workshop_attendance', 'marked', $staff );
				return true;
			}
		);
	}

	/**
	 * Lee la entrega del kit de una plaza.
	 *
	 * @param int    $order Pedido.
	 * @param int    $workshop Taller.
	 * @param string $slot Horario.
	 * @return array{state:string,times:int,present:int,print:string,at:int}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function kit( int $order, int $workshop, string $slot ): ?array {
		$row = $this->db->get_row( $this->db->prepare( "SELECT state, times, present, kit_print, delivered_at FROM `{$this->kit}` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s", $order, $workshop, $slot ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'kit_lookup_failed' );
		}
		return null === $row ? null : array(
			'state'   => (string) $row->state,
			'times'   => (int) $row->times,
			'present' => (int) $row->present,
			'print'   => (string) $row->kit_print,
			'at'      => (int) $row->delivered_at,
		);
	}

	/**
	 * Entrega el kit una sola vez y descuenta el inventario en la misma transacción.
	 *
	 * @param int                                                                    $order Pedido.
	 * @param int                                                                    $workshop Taller.
	 * @param string                                                                 $slot Horario.
	 * @param int                                                                    $staff Persona que entrega.
	 * @param list<array{product_id:int,variation_id:?int,quantity:int}>             $lines Productos y cantidades ya multiplicadas por las personas.
	 * @param string                                                                 $print Huella del kit entregado.
	 * @param int                                                                    $at Segundos Unix UTC.
	 * @return array{status:string,at:int,times:int} `delivered`, `duplicate`, `no_attendance` u `out_of_stock`.
	 * @throws RuntimeException Si falla la base (nada queda a medias).
	 */
	public function deliver_kit( int $order, int $workshop, string $slot, int $staff, array $lines, string $print, int $at ): array {
		try {
			return $this->work->run_or_join(
				function () use ( $order, $workshop, $slot, $staff, $lines, $print, $at ): array {
					$present = $this->find( $order, $workshop, $slot );
					if ( null === $present ) {
						return $this->outcome( 'no_attendance' );
					}
					$stub = '[]';
					$done = $this->db->query(
						$this->db->prepare(
							"INSERT IGNORE INTO `{$this->kit}` (order_id, workshop_id, slot_key, state, present, times, kit_print, items, delivered_by, delivered_at) VALUES (%d, %d, %s, 'delivered', %d, 1, %s, %s, %d, %d)",
							$order,
							$workshop,
							$slot,
							$present['present'],
							$print,
							$stub,
							$staff,
							$at
						)
					);
					if ( false === $done || '' !== $this->db->last_error ) {
						throw new RuntimeException( 'kit_insert_failed' );
					}
					$times = 1;
					if ( 1 !== (int) $done ) {
						// Ya había fila: solo una corrección previa permite entregar otra vez, y solo una llamada la gana.
						$again = $this->db->query(
							$this->db->prepare(
								"UPDATE `{$this->kit}` SET state = 'delivered', present = %d, times = times + 1, kit_print = %s, delivered_by = %d, delivered_at = %d WHERE order_id = %d AND workshop_id = %d AND slot_key = %s AND state = 'reverted'",
								$present['present'],
								$print,
								$staff,
								$at,
								$order,
								$workshop,
								$slot
							)
						);
						if ( false === $again || '' !== $this->db->last_error ) {
							throw new RuntimeException( 'kit_update_failed' );
						}
						if ( 1 !== (int) $again ) {
							$known = $this->kit( $order, $workshop, $slot );
							return $this->outcome( 'duplicate', $known['at'] ?? 0, $known['times'] ?? 1 );
						}
						$known = $this->kit( $order, $workshop, $slot );
						$times = $known['times'] ?? 2;
					}
					$applied = array();
					$sorted  = $lines;
					usort( $sorted, static fn( array $a, array $b ): int => array( $a['product_id'], $a['variation_id'] ?? 0 ) <=> array( $b['product_id'], $b['variation_id'] ?? 0 ) );
					foreach ( $sorted as $line ) {
						$level     = ( $this->stock )( $line['product_id'], $line['variation_id'], $line['quantity'], 'decrease' );
						$applied[] = array(
							'product_id'   => $line['product_id'],
							'variation_id' => $line['variation_id'],
							'quantity'     => $line['quantity'],
							'tracked'      => null !== $level,
						);
					}
					$saved = $this->db->query(
						$this->db->prepare(
							"UPDATE `{$this->kit}` SET items = %s WHERE order_id = %d AND workshop_id = %d AND slot_key = %s AND state = 'delivered'",
							json_encode( $applied, JSON_THROW_ON_ERROR ),
							$order,
							$workshop,
							$slot
						)
					);
					if ( false === $saved || '' !== $this->db->last_error ) {
						throw new RuntimeException( 'kit_update_failed' );
					}
					$this->record( 'workshop_kit', 'delivered', $staff );
					return $this->outcome( 'delivered', $at, $times );
				}
			);
		} catch ( RuntimeException $error ) {
			if ( 'out_of_stock' === $error->getMessage() ) {
				return $this->outcome( 'out_of_stock' );
			}
			throw $error;
		}
	}

	/**
	 * Corrige una entrega: devuelve al inventario lo que se descontó y deja entregar otra vez.
	 *
	 * @param int    $order Pedido.
	 * @param int    $workshop Taller.
	 * @param string $slot Horario.
	 * @param int    $staff Persona que corrige.
	 * @param int    $at Segundos Unix UTC.
	 * @return array{status:string,at:int,times:int} `reverted` o `not_delivered`.
	 * @throws RuntimeException Si falla la base (nada queda a medias).
	 */
	public function revert_kit( int $order, int $workshop, string $slot, int $staff, int $at ): array {
		return $this->work->run_or_join(
			function () use ( $order, $workshop, $slot, $staff, $at ): array {
				$done = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$this->kit}` SET state = 'reverted', reverted_by = %d, reverted_at = %d WHERE order_id = %d AND workshop_id = %d AND slot_key = %s AND state = 'delivered'",
						$staff,
						$at,
						$order,
						$workshop,
						$slot
					)
				);
				if ( false === $done || '' !== $this->db->last_error ) {
					throw new RuntimeException( 'kit_update_failed' );
				}
				if ( 1 !== (int) $done ) {
					return $this->outcome( 'not_delivered' );
				}
				$json = $this->db->get_var( $this->db->prepare( "SELECT items FROM `{$this->kit}` WHERE order_id = %d AND workshop_id = %d AND slot_key = %s", $order, $workshop, $slot ) );
				$list = json_decode( is_string( $json ) ? $json : '[]', true );
				if ( ! is_array( $list ) ) {
					throw new RuntimeException( 'kit_items_unreadable' );
				}
				foreach ( $list as $line ) {
					if ( is_array( $line ) && true === ( $line['tracked'] ?? false ) ) {
						( $this->stock )( (int) $line['product_id'], isset( $line['variation_id'] ) ? (int) $line['variation_id'] : null, (int) $line['quantity'], 'increase' );
					}
				}
				$this->record( 'workshop_kit', 'reverted', $staff );
				$known = $this->kit( $order, $workshop, $slot );
				return $this->outcome( 'reverted', $at, $known['times'] ?? 1 );
			}
		);
	}

	/**
	 * Registros de asistencia y de kit de esos pedidos que aún no se borraron (exportador de privacidad). Sin datos de quien marcó.
	 *
	 * @param list<int> $orders Pedidos de la titular.
	 * @return list<array{kind:string,order_id:int,workshop_id:int,slot_key:string,present:int,at:int,state:string}>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function export( array $orders ): array {
		$ids = $this->ids( $orders );
		if ( array() === $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		$out  = array();
		foreach ( $this->db->get_results( "SELECT order_id, workshop_id, slot_key, present, marked_at FROM `{$this->att}` WHERE order_id IN ({$list}) AND erased_at IS NULL ORDER BY order_id, workshop_id, slot_key", ARRAY_A ) as $row ) {
			$out[] = array(
				'kind'        => 'attendance',
				'order_id'    => (int) $row['order_id'],
				'workshop_id' => (int) $row['workshop_id'],
				'slot_key'    => (string) $row['slot_key'],
				'present'     => (int) $row['present'],
				'at'          => (int) $row['marked_at'],
				'state'       => 'marked',
			);
		}
		foreach ( $this->db->get_results( "SELECT order_id, workshop_id, slot_key, present, delivered_at, state FROM `{$this->kit}` WHERE order_id IN ({$list}) AND erased_at IS NULL ORDER BY order_id, workshop_id, slot_key", ARRAY_A ) as $row ) {
			$out[] = array(
				'kind'        => 'kit',
				'order_id'    => (int) $row['order_id'],
				'workshop_id' => (int) $row['workshop_id'],
				'slot_key'    => (string) $row['slot_key'],
				'present'     => (int) $row['present'],
				'at'          => (int) $row['delivered_at'],
				'state'       => (string) $row['state'],
			);
		}
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'privacy_lookup_failed' );
		}
		return $out;
	}

	/**
	 * Marca como borrados los registros de esos pedidos. Conserva la clave (pedido, taller, horario) para que un código ya usado no
	 * registre ni entregue otra vez; la fila deja de exportarse.
	 *
	 * @param list<int> $orders Pedidos de la titular.
	 * @param int       $at Segundos Unix UTC.
	 * @return int Filas marcadas.
	 * @throws RuntimeException Si falla la escritura.
	 */
	public function erase( array $orders, int $at ): int {
		$ids = $this->ids( $orders );
		if ( array() === $ids ) {
			return 0;
		}
		$list  = implode( ',', $ids );
		$total = 0;
		foreach ( array( $this->att, $this->kit ) as $table ) {
			$done = $this->db->query( $this->db->prepare( "UPDATE `{$table}` SET erased_at = %d WHERE order_id IN ({$list}) AND erased_at IS NULL", $at ) );
			if ( false === $done || '' !== $this->db->last_error ) {
				throw new RuntimeException( 'privacy_erase_failed' );
			}
			$total += (int) $done;
		}
		return $total;
	}

	/**
	 * Deja el cambio en el registro de la misma transacción.
	 *
	 * @param string $entity Entidad.
	 * @param string $reason Motivo.
	 * @param int    $staff Persona.
	 */
	private function record( string $entity, string $reason, int $staff ): void {
		if ( null !== $this->audit ) {
			( $this->audit )( $entity, $reason, $staff );
		}
	}

	/**
	 * Resultado con forma fija.
	 *
	 * @param string $status Estado.
	 * @param int    $at Instante.
	 * @param int    $times Entregas.
	 * @return array{status:string,at:int,times:int}
	 */
	private function outcome( string $status, int $at = 0, int $times = 0 ): array {
		return array(
			'status' => $status,
			'at'     => $at,
			'times'  => $times,
		);
	}

	/**
	 * Pedidos válidos y acotados.
	 *
	 * @param list<int> $orders Pedidos.
	 * @return list<int>
	 */
	private function ids( array $orders ): array {
		$ids = array();
		foreach ( array_slice( $orders, 0, self::MAX_ORDERS ) as $order ) {
			if ( is_int( $order ) && $order > 0 ) {
				$ids[ $order ] = $order;
			}
		}
		return array_values( $ids );
	}
}

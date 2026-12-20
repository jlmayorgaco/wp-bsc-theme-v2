<?php
/**
 * Reserva de talleres por carrito: adaptador de Talleres.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Ports\WorkshopBookings;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/**
 * Habla con `plugins/talleres` por sus funciones públicas (`store.php`, `checkout.php`, `orders.php`). No escribe nunca en la
 * tabla de reservas ni programa correos: los cupos, los vencimientos y los recordatorios siguen siendo de Talleres. Las únicas
 * escrituras son metadatos privados del pedido (aviso ya enviado y revisión), serializados con el mismo cerrojo de pedido que usa
 * la sincronización de Talleres.
 */
final class WorkshopCheckout implements WorkshopBookings {
	/** Metadato con las huellas de los avisos ya reclamados. */
	private const NOTICES = '_bsc_chat_workshop_notices';
	/** Metadato con el último motivo de revisión. */
	private const REVIEW = '_bsc_chat_workshop_review';
	/** Huellas conservadas por pedido. */
	private const MAX_NOTICES = 20;

	/**
	 * Recibe la conexión de WordPress para leer las reservas del pedido.
	 *
	 * @param wpdb $db Conexión de WordPress.
	 * @throws InvalidArgumentException Si el prefijo no es seguro.
	 */
	public function __construct( private readonly wpdb $db ) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Añade las plazas al carrito por la función de Talleres.
	 *
	 * @param string $thread_id Hilo del chat.
	 * @param int    $team_id Equipo del hilo.
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @param int    $seats Personas.
	 */
	public function add( string $thread_id, int $team_id, int $workshop_id, string $slot_key, int $seats ): string {
		if ( ! function_exists( 'bsc_workshops_add_to_cart' ) || 1 !== preg_match( '/^[A-Za-z0-9-]{1,64}$/D', $thread_id )
			|| $team_id < 1 || $workshop_id < 1 || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,36}$/D', $slot_key ) || $seats < 1 || $seats > 999 ) {
			return self::FAILED;
		}
		$result = bsc_workshops_add_to_cart( $workshop_id, $slot_key, $seats );
		if ( self::CART !== $result ) {
			return in_array( $result, array( self::FULL, self::CLOSED ), true ) ? $result : self::FAILED;
		}
		// El pedido se crea en otra petición: la sesión de tienda lleva el hilo hasta que el tema lo copie al pedido.
		if ( function_exists( 'WC' ) && is_object( WC()->session ) ) {
			WC()->session->set(
				'bsc_chat_workshop_thread',
				array(
					'thread_id' => $thread_id,
					'team_id'   => $team_id,
				)
			);
		}
		return self::CART;
	}

	/** Términos del taller aceptados en esta sesión. */
	public function terms_accepted(): bool {
		return function_exists( 'bsc_workshops_terms_accepted' ) && true === (bool) bsc_workshops_terms_accepted();
	}

	/** Política de cupos publicada por Talleres. */
	public function policy(): string {
		return function_exists( 'bsc_workshops_seat_policy' ) ? (string) bsc_workshops_seat_policy() : '';
	}

	/**
	 * Lee el pedido y las reservas de Talleres de ese pedido.
	 *
	 * @param int $order_id Pedido.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function order( int $order_id ): ?array {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) || ! function_exists( 'bsc_workshops_order_slots' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return null;
		}
		$order->read_meta_data( true );
		$slots    = bsc_workshops_order_slots( $order );
		$physical = 0;
		foreach ( $order->get_items() as $item ) {
			if ( 0 === (int) $item->get_meta( '_bsc_workshop_id' ) ) {
				++$physical;
			}
		}
		$lines = array();
		if ( array() !== $slots ) {
			$table = bsc_workshops_table();
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT workshop_id, slot_key, seats, status, hold_until FROM `{$table}` WHERE order_id = %d", $order_id ) );
			if ( '' !== $this->db->last_error ) {
				throw new RuntimeException( 'workshop_read_failed' );
			}
			$booked = array();
			foreach ( (array) $rows as $row ) {
				$booked[ (int) $row->workshop_id . ':' . (string) $row->slot_key ] = $row;
			}
			foreach ( $slots as $key => $slot ) {
				$id       = (int) $slot['workshop_id'];
				$settings = bsc_workshops_settings( $id );
				$post     = function_exists( 'get_post' ) ? get_post( $id ) : null;
				$row      = $booked[ $key ] ?? null;
				$lines[]  = array(
					'workshop_id' => $id,
					'slot_key'    => (string) $slot['slot_key'],
					'seats'       => (int) $slot['seats'],
					'title'       => is_object( $post ) ? (string) $post->post_title : '',
					'label'       => (string) ( $settings['slots'][ $slot['slot_key'] ]['label'] ?? '' ),
					'start'       => (int) ( $settings['slots'][ $slot['slot_key'] ]['start'] ?? 0 ),
					'state'       => self::state_of( $row, (int) $slot['seats'] ),
					'hold_until'  => null === $row ? 0 : (int) $row->hold_until,
				);
			}
		}
		$team = (string) $order->get_meta( '_bsc_chat_team_id', true );
		return array(
			'number'    => (string) $order->get_order_number(),
			'paid'      => array() !== $slots && bsc_workshops_order_is_paid( $order ),
			'status'    => (string) $order->get_status(),
			'thread_id' => (string) $order->get_meta( '_bsc_chat_thread_id', true ),
			'team_id'   => ctype_digit( $team ) ? (int) $team : 0,
			'physical'  => $physical,
			'lines'     => $lines,
		);
	}

	/**
	 * Reclama la marca bajo el cerrojo del pedido de Talleres.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella del aviso.
	 * @throws RuntimeException Si el cerrojo no se obtiene o el pedido no existe.
	 */
	public function claim_notice( int $order_id, string $key ): bool {
		return true === $this->locked(
			$order_id,
			function ( object $order ) use ( $key ): bool {
				$have = $this->notices( $order );
				if ( in_array( $key, $have, true ) ) {
					return false;
				}
				$have[] = $key;
				$order->update_meta_data( self::NOTICES, wp_json_encode( array_slice( $have, -self::MAX_NOTICES ) ) );
				$order->save();
				return true;
			}
		);
	}

	/**
	 * Devuelve la marca si el aviso no salió.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $key Huella del aviso.
	 * @throws RuntimeException Si el cerrojo no se obtiene o el pedido no existe.
	 */
	public function release_notice( int $order_id, string $key ): void {
		$this->locked(
			$order_id,
			function ( object $order ) use ( $key ): bool {
				$have = array_values( array_diff( $this->notices( $order ), array( $key ) ) );
				$order->update_meta_data( self::NOTICES, wp_json_encode( $have ) );
				$order->save();
				return true;
			}
		);
	}

	/**
	 * Deja una nota única por motivo.
	 *
	 * @param int    $order_id Pedido.
	 * @param string $reason Motivo interno.
	 * @throws RuntimeException Si el cerrojo no se obtiene o el pedido no existe.
	 */
	public function review( int $order_id, string $reason ): void {
		$this->locked(
			$order_id,
			static function ( object $order ) use ( $reason ): bool {
				if ( $reason === (string) $order->get_meta( self::REVIEW, true ) ) {
					return false;
				}
				$order->update_meta_data( self::REVIEW, $reason );
				$order->add_order_note( 'Chat: reserva de taller que requiere una asesora (' . $reason . ').' );
				$order->save();
				return true;
			}
		);
	}

	/**
	 * Estado de una línea según la fila de Talleres.
	 *
	 * @param object|null $row Fila del pedido, taller y horario.
	 * @param int         $seats Personas de la línea.
	 */
	private static function state_of( ?object $row, int $seats ): string {
		if ( null === $row ) {
			return self::MISSING;
		}
		if ( 'cancelled' === (string) $row->status ) {
			return self::CANCELLED;
		}
		if ( (int) $row->seats < $seats ) {
			return self::MISSING;
		}
		return match ( (string) $row->status ) {
			'confirmed' => self::CONFIRMED,
			'pending'   => self::PENDING,
			default     => self::MISSING,
		};
	}

	/**
	 * Huellas reclamadas del pedido.
	 *
	 * @param object $order Pedido ya releído.
	 * @return list<string>
	 */
	private function notices( object $order ): array {
		$decoded = json_decode( (string) $order->get_meta( self::NOTICES, true ), true );
		return is_array( $decoded ) ? array_values( array_filter( $decoded, 'is_string' ) ) : array();
	}

	/**
	 * Ejecuta sobre el pedido recién leído, bajo el cerrojo que usa la sincronización de Talleres.
	 *
	 * @param int      $order_id Pedido.
	 * @param callable $operation Recibe el pedido y devuelve bool.
	 * @throws RuntimeException Si no hay cerrojo o pedido.
	 */
	private function locked( int $order_id, callable $operation ): bool {
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) || ! class_exists( 'BSC_DB_Lock' ) ) {
			throw new RuntimeException( 'workshop_unavailable' );
		}
		$done = \BSC_DB_Lock::run(
			'workshop-order:' . $order_id,
			static function () use ( $order_id, $operation ): bool|string {
				$order = wc_get_order( $order_id );
				if ( ! is_object( $order ) ) {
					return 'missing';
				}
				$order->read_meta_data( true );
				return $operation( $order );
			}
		);
		if ( is_bool( $done ) ) {
			return $done;
		}
		throw new RuntimeException( 'missing' === $done ? 'workshop_order_missing' : 'workshop_lock_timeout' );
	}
}

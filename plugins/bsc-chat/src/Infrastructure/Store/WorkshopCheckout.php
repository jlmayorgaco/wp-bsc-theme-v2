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
	/** Opción con las esperas de taller. */
	private const WISHES = 'bsc_chat_workshop_wishes';
	/** Esperas conservadas: las terminadas se descartan primero. */
	private const MAX_WISHES = 500;
	/** Opción con la petición explícita de cada hilo (permiso para el aviso de cupos). */
	private const REQUESTS = 'bsc_chat_workshop_requests';
	/** Dato de la sesión de tienda con el hilo que armó el carrito. */
	private const SESSION = 'bsc_chat_workshop_thread';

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
				self::SESSION,
				array(
					'thread_id' => $thread_id,
					'team_id'   => $team_id,
				)
			);
		}
		return self::CART;
	}

	/**
	 * Copia al pedido el hilo que armó el carrito de taller, una sola vez. Nunca cambia un vínculo ya puesto.
	 *
	 * Solo marca pedidos con plazas de taller y consume el dato de la sesión: un pedido posterior de la misma sesión no hereda el
	 * hilo. Sin dato válido no escribe nada.
	 *
	 * @param object $order Pedido recién creado.
	 * @param bool   $save Guardar el pedido (la ruta clásica lo guarda después).
	 */
	public function bind_session( object $order, bool $save ): bool {
		if ( ! function_exists( 'WC' ) || ! is_object( WC()->session ) || ! function_exists( 'bsc_workshops_order_slots' ) || ! $order instanceof \WC_Order ) {
			return false;
		}
		$mark = WC()->session->get( self::SESSION );
		if ( ! is_array( $mark ) || ! is_string( $mark['thread_id'] ?? null ) || ! is_int( $mark['team_id'] ?? null ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,64}$/D', $mark['thread_id'] ) || $mark['team_id'] < 1 || array() === bsc_workshops_order_slots( $order ) ) {
			return false;
		}
		WC()->session->set( self::SESSION, null );
		if ( '' !== (string) $order->get_meta( '_bsc_chat_thread_id', true ) ) {
			return false;
		}
		$order->update_meta_data( '_bsc_chat_thread_id', $mark['thread_id'] );
		$order->update_meta_data( '_bsc_chat_team_id', (string) $mark['team_id'] );
		if ( $save ) {
			$order->save();
		}
		return true;
	}

	/**
	 * Espera guardada.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function wish( array $scope, string $id ): ?array {
		$all = $this->read_wishes();
		$row = $all[ $id ] ?? null;
		return is_array( $row ) && $this->in_scope( $row, $scope ) ? array_merge( $row['wish'], array( 'status' => $row['state'] ) ) : null;
	}

	/**
	 * Guarda una espera bajo cerrojo. Los demás campos se conservan.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $wish Espera con `status`.
	 * @throws RuntimeException Si falla la lectura o la escritura.
	 */
	public function save_wish( array $scope, array $wish ): bool {
		return $this->mutate_wishes(
			static function ( array $all ) use ( $scope, $wish ): array {
				$all[ (string) $wish['id'] ] = array(
					'state'    => (string) $wish['status'],
					'workshop' => (int) $wish['workshop'],
					'team'     => $scope['team'],
					'channel'  => $scope['channel'],
					'wish'     => $wish,
				);
				return $all;
			}
		);
	}

	/**
	 * Cambio condicional de estado: verdadero solo para quien lo hizo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param string                                     $from Estado esperado.
	 * @param string                                     $to Estado nuevo.
	 * @throws RuntimeException Si falla la lectura o la escritura.
	 */
	public function move( array $scope, string $id, string $from, string $to ): bool {
		$moved = false;
		$this->mutate_wishes(
			function ( array $all ) use ( $scope, $id, $from, $to, &$moved ): array {
				$row = $all[ $id ] ?? null;
				if ( is_array( $row ) && $this->in_scope( $row, $scope ) && $row['state'] === $from ) {
					$all[ $id ]['state'] = $to;
					$moved               = true;
				}
				return $all;
			}
		);
		return $moved;
	}

	/**
	 * Esperas activas de un taller.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $workshop_id Taller.
	 * @param array<int,string>                          $states Estados que cuentan.
	 * @return list<string>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function waiting( array $scope, int $workshop_id, array $states = array( 'waiting' ) ): array {
		$ids = array();
		foreach ( $this->read_wishes() as $id => $row ) {
			if ( is_array( $row ) && $row['workshop'] === $workshop_id && in_array( $row['state'], $states, true ) && $this->in_scope( $row, $scope ) ) {
				$ids[] = (string) $id;
			}
		}
		return $ids;
	}

	/**
	 * Esperas con un aviso agendado o reservado de un taller.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $workshop_id Taller.
	 * @return list<string>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function promised( array $scope, int $workshop_id ): array {
		return $this->waiting( $scope, $workshop_id, array( 'planned', 'reserved' ) );
	}

	/**
	 * Nombre publicado del taller.
	 *
	 * @param int $workshop_id Taller.
	 */
	public function title( int $workshop_id ): ?string {
		$post = function_exists( 'get_post' ) ? get_post( $workshop_id ) : null;
		return is_object( $post ) && 'publish' === (string) $post->post_status ? (string) $post->post_title : null;
	}

	/**
	 * Si la fila pertenece al ámbito pedido.
	 *
	 * @param array<string,mixed>                        $row Fila guardada.
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 */
	private function in_scope( array $row, array $scope ): bool {
		return ( $row['team'] ?? null ) === $scope['team'] && ( $row['channel'] ?? null ) === $scope['channel'];
	}

	/**
	 * Lee las esperas guardadas, sin caché.
	 *
	 * @return array<string,array<string,mixed>>
	 * @throws RuntimeException Si WordPress no responde.
	 */
	private function read_wishes( string $option = self::WISHES ): array {
		if ( ! function_exists( 'get_option' ) ) {
			throw new RuntimeException( 'workshop_unavailable' );
		}
		// Otro proceso pudo escribir: la copia en memoria de este no sirve.
		foreach ( array( $option, 'alloptions', 'notoptions' ) as $key ) {
			wp_cache_delete( $key, 'options' );
		}
		$all = json_decode( (string) get_option( $option, '' ), true );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * Cambia las esperas bajo un cerrojo propio, leyendo y escribiendo la misma opción.
	 *
	 * @param callable $change Recibe todas las esperas y devuelve las nuevas.
	 * @throws RuntimeException Si no hay cerrojo o falla la escritura.
	 */
	private function mutate_wishes( callable $change, string $option = self::WISHES ): bool {
		if ( ! class_exists( 'BSC_DB_Lock' ) || ! function_exists( 'update_option' ) ) {
			throw new RuntimeException( 'workshop_unavailable' );
		}
		$done = \BSC_DB_Lock::run(
			'workshop-' . $option,
			function () use ( $change, $option ): bool {
				$all = $change( $this->read_wishes( $option ) );
				if ( count( $all ) > self::MAX_WISHES ) {
					$open = array_filter( $all, static fn( array $row ): bool => in_array( $row['state'] ?? 'open', array( 'waiting', 'planned', 'reserved', 'open' ), true ) );
					$done = array_diff_key( $all, $open );
					$all  = $open + array_slice( $done, -max( 0, self::MAX_WISHES - count( $open ) ), null, true );
				}
				$json = wp_json_encode( $all );
				if ( ! is_string( $json ) ) {
					return false;
				}
				// `update_option` devuelve falso cuando el valor no cambió: se comprueba lo guardado.
				return update_option( $option, $json, false ) || $this->read_wishes( $option ) === $all;
			}
		);
		if ( is_bool( $done ) ) {
			return $done;
		}
		throw new RuntimeException( 'workshop_lock_timeout' );
	}
	/**
	 * Esperas de una persona en un taller, de cualquier estado.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $user Persona.
	 * @param int                                        $workshop_id Taller.
	 * @return list<string>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function person_wishes( array $scope, int $user, int $workshop_id ): array {
		$ids = array();
		foreach ( $this->read_wishes() as $id => $row ) {
			if ( is_array( $row ) && $row['workshop'] === $workshop_id && $this->in_scope( $row, $scope ) && ( $row['wish']['user'] ?? 0 ) === $user ) {
				$ids[] = (string) $id;
			}
		}
		return $ids;
	}

	/**
	 * Esperas abiertas de un hilo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $thread Hilo.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function for_thread( array $scope, string $thread ): array {
		$out = array();
		foreach ( $this->read_wishes() as $id => $row ) {
			if ( is_array( $row ) && in_array( $row['state'], array( 'waiting', 'planned', 'reserved' ), true ) && $this->in_scope( $row, $scope ) && ( $row['wish']['thread'] ?? '' ) === $thread ) {
				$out[] = array_merge( $row['wish'], array( 'status' => $row['state'] ) );
			}
		}
		return $out;
	}

	/**
	 * Deja el último resultado de un intento de aviso: el motivo por el que salió o no salió.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @param string                                     $status Estado del intento.
	 * @param string                                     $reason Motivo.
	 * @param int                                        $at Instante Unix.
	 * @throws RuntimeException Si falla la lectura o la escritura.
	 */
	public function note( array $scope, string $id, string $status, string $reason, int $at ): void {
		$this->mutate_wishes(
			function ( array $all ) use ( $scope, $id, $status, $reason, $at ): array {
				if ( isset( $all[ $id ] ) && $this->in_scope( $all[ $id ], $scope ) ) {
					$all[ $id ]['last'] = array(
						'status' => substr( $status, 0, 20 ),
						'reason' => substr( $reason, 0, 40 ),
						'at'     => $at,
					);
				}
				return $all;
			}
		);
	}

	/**
	 * Último intento de aviso de una espera.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $id Espera.
	 * @return array{status:string,reason:string,at:int}|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function last_attempt( array $scope, string $id ): ?array {
		$row = $this->read_wishes()[ $id ] ?? null;
		return is_array( $row ) && $this->in_scope( $row, $scope ) && is_array( $row['last'] ?? null ) ? $row['last'] : null;
	}

	/**
	 * Guarda que la clienta pidió, con sus palabras, que la avisen de un cupo. Es la evidencia de permiso del aviso.
	 *
	 * @param string $thread Hilo.
	 * @param int    $workshop_id Taller.
	 * @param int    $seats Personas.
	 * @param int    $at Instante Unix.
	 * @throws RuntimeException Si falla la lectura o la escritura.
	 */
	public function record_request( string $thread, int $workshop_id, int $seats, int $at ): bool {
		return $this->mutate_wishes(
			static function ( array $all ) use ( $thread, $workshop_id, $seats, $at ): array {
				$all[ $thread . ':' . $workshop_id ] = array(
					'state'    => 'open',
					'thread'   => $thread,
					'workshop' => $workshop_id,
					'seats'    => $seats,
					'at'       => $at,
				);
				return $all;
			},
			self::REQUESTS
		);
	}

	/**
	 * Si el hilo pidió el aviso de cupos y la petición sigue vigente.
	 *
	 * @param string $thread Hilo.
	 * @param int    $now Instante Unix.
	 * @param int    $ttl Vigencia en segundos.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function requested( string $thread, int $now, int $ttl ): bool {
		foreach ( $this->read_wishes( self::REQUESTS ) as $row ) {
			if ( is_array( $row ) && ( $row['thread'] ?? '' ) === $thread && (int) ( $row['at'] ?? 0 ) + $ttl > $now ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Talleres publicados cuyo nombre aparece en el texto.
	 *
	 * @param string $text Mensaje de la clienta.
	 * @return list<array{id:int,title:string}>
	 */
	public function match_title( string $text ): array {
		if ( ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$haystack = self::fold( $text );
		$found    = array();
		foreach ( (array) get_posts(
			array(
				'post_type'   => 'bsc_workshop',
				'post_status' => array( 'publish' ),
				'numberposts' => 100,
			)
		) as $post ) {
			if ( ! is_object( $post ) ) {
				continue;
			}
			$title = self::fold( (string) $post->post_title );
			$words = array_values( array_filter( explode( ' ', $title ), static fn( string $w ): bool => strlen( $w ) > 3 ) );
			$hit   = '' !== $title && ( str_contains( $haystack, $title ) || ( array() !== $words && array() === array_filter( $words, static fn( string $w ): bool => ! str_contains( $haystack, $w ) ) ) );
			if ( $hit ) {
				$found[] = array(
					'id'    => (int) $post->ID,
					'title' => (string) $post->post_title,
				);
			}
		}
		return $found;
	}

	/**
	 * Minúsculas sin tildes ni signos, para comparar nombres.
	 *
	 * @param string $value Texto.
	 */
	private static function fold( string $value ): string {
		$value = strtr( mb_strtolower( $value ), array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n' ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $value ) );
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
					'state'       => self::seat_state( self::state_of( $row, (int) $slot['seats'] ), $row, $id, (string) $slot['slot_key'], (int) $slot['seats'], $settings ),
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
	 * Distingue «sin fila todavía» de «ya no caben»: una línea sin reserva a la que Talleres ya no puede dar plaza queda `full`.
	 *
	 * Con pago acreditado, `full` es un segundo cobro por una plaza que otra persona ya tiene: lo atiende una asesora. Sin pago no
	 * cambia nada para la clienta (la perdedora de la carrera no recibe aviso de vencimiento).
	 *
	 * @param string              $state Estado según la fila.
	 * @param object|null         $row Fila del pedido, taller y horario.
	 * @param int                 $workshop_id Taller.
	 * @param string              $slot_key Horario.
	 * @param int                 $seats Personas de la línea.
	 * @param array<string,mixed> $settings Ajustes del taller.
	 */
	private static function seat_state( string $state, ?object $row, int $workshop_id, string $slot_key, int $seats, array $settings ): string {
		if ( self::MISSING !== $state || ( null !== $row && (int) $row->seats >= $seats ) || ! function_exists( 'bsc_workshops_counts' ) || ! function_exists( 'bsc_workshops_available' ) ) {
			return $state;
		}
		$slot = $settings['slots'][ $slot_key ] ?? null;
		if ( ! is_array( $slot ) ) {
			return self::FULL;
		}
		return bsc_workshops_available( $slot, (int) ( bsc_workshops_counts( $workshop_id )[ $slot_key ] ?? 0 ) ) < $seats ? self::FULL : $state;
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

<?php
/**
 * Transactional replacement of BI03-owned episode projections.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use BSC\Chat\Ports\InteractionProjectionStore;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use wpdb;

/** Reemplaza los episodios del hilo bajo un bloqueo exclusivo. */
final class MySqlInteractionProjectionStore implements InteractionProjectionStore {
	/**
	 * Recibe las dependencias de la operación.
	 *
	 * @param wpdb $db Conexión WordPress.
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Reconstruye los episodios de un solo hilo bajo bloqueo.
	 *
	 * @param string   $thread_id Internal thread UUID.
	 * @param callable $build Complete retained-history loader and projector.
	 * @throws InvalidArgumentException Si no se puede completar la operación.
	 * @throws RuntimeException Si no se puede completar la operación.
	 * @throws Throwable Si falla la reconstrucción se revierte el lote.
	 */
	public function replace( string $thread_id, callable $build ): void {
		$table = $this->db->prefix . 'bsc_bi_episodes';
		if ( ! preg_match( '/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $thread_id )
			|| ! preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $table ) ) {
			throw new InvalidArgumentException( 'Invalid projection scope.' );
		}
		$database = $this->db->get_var( 'SELECT DATABASE()' );
		if ( ! is_string( $database ) || '' === $database ) {
			throw new RuntimeException( 'Projection database unavailable.' );
		}
		$lock = 'bsc_ep_' . substr( hash( 'sha256', $database . ':' . $table . ':' . $thread_id ), 0, 56 );
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			throw new RuntimeException( 'Projection lock unavailable.' );
		}
		$transaction = false;
		try {
			if ( false === $this->db->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( 'Projection transaction unavailable.' );
			}
			$transaction = true;
			$facts       = $build();
			if ( ! is_array( $facts ) ) {
				throw new InvalidArgumentException( 'Invalid projection.' );
			}
			$this->assert_lock( $lock );
			if ( false === $this->db->query( $this->db->prepare( "DELETE FROM `{$table}` WHERE thread_id = %s", $thread_id ) ) ) {
				throw new RuntimeException( 'Projection replacement failed.' );
			}
			$this->assert_lock( $lock );
			$store = new MySqlAnalyticsStore( $this->db );
			foreach ( $facts as $fact ) {
				if ( ! is_array( $fact ) || ( $fact['thread_id'] ?? null ) !== $thread_id ) {
					throw new InvalidArgumentException( 'Invalid projection scope.' );
				}
				$store->put( 'episodes', $fact );
				$this->assert_lock( $lock );
			}
			if ( false === $this->db->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Projection commit failed.' );
			}
			$transaction = false;
		} catch ( Throwable $error ) {
			if ( $transaction ) {
				$this->db->query( 'ROLLBACK' );
			}
			throw $error;
		} finally {
			$this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Verifica que la sesión aún conserva el bloqueo.
	 *
	 * @param string $lock Bloqueo de la proyección.
	 * @throws RuntimeException Si no se puede completar la operación.
	 */
	private function assert_lock( string $lock ): void {
		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) ) {
			throw new RuntimeException( 'Projection lock lost.' );
		}
	}
}

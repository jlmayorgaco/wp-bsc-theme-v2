<?php
/**
 * Persist commercial quotes on the shared connection.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\AuditStore as AuditPort;
use BSC\Chat\Ports\CartStore as CartPort;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Store quotes, invalidate dependent links and jobs atomically. */
final class CartStore implements CartPort {
	/** Intentos de una cotización ante un abrazo mortal o una espera de fila agotada. */
	private const ATTEMPTS = 3;

	/**
	 * Initialize the service.
	 *
	 * @param wpdb       $db Shared connection.
	 * @param UnitOfWork $work Shared transaction.
	 * @param AuditPort  $audit Incremental change writer on the same connection.
	 * @param Closure    $describe Public product metadata resolver, including retired products.
	 * @throws InvalidArgumentException For an incompatible database.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly AuditPort $audit,
		private readonly Closure $describe
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Read the active quote and its stored prices.
	 *
	 * @param string $thread_id Conversation.
	 * @return Cart|null
	 */
	public function current( string $thread_id ): ?Cart {
		$table = $this->db->prefix . 'bsc_chat_carts';
		$row   = $this->db->get_row( $this->db->prepare( "SELECT * FROM `{$table}` WHERE active_thread_id=%s AND state='quoted' AND expires_at>UTC_TIMESTAMP(6)", $thread_id ), ARRAY_A );
		$this->check_read();
		if ( null === $row ) {
			return null;
		}
		return $this->hydrate( $row );
	}

	/**
	 * Read only orders linked to the authorized conversation.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $offset Page offset.
	 * @param int    $limit Maximum IDs.
	 * @return int[]
	 * @throws InvalidArgumentException For invalid pagination.
	 */
	public function order_ids( string $thread_id, int $offset, int $limit ): array {
		if ( $offset < 0 || $offset > 1000 || $limit < 1 || $limit > 51 ) {
			throw new InvalidArgumentException( 'invalid_page' );
		}
		$table = $this->db->prefix . 'bsc_chat_orders';
		$ids   = $this->db->get_col(
			$this->db->prepare(
				"SELECT order_id FROM `{$table}` WHERE thread_id=%s ORDER BY updated_at DESC,id DESC LIMIT %d OFFSET %d",
				$thread_id,
				$limit,
				$offset
			)
		);
		$this->check_read();
		return array_map( 'intval', $ids );
	}

	/**
	 * Replace the active quote.
	 *
	 * @param Cart $cart New quote.
	 * @param int  $thread_version Expected thread version.
	 * @param int  $cart_version Expected previous quote version.
	 */
	public function replace( Cart $cart, int $thread_version, int $cart_version ): void {
		$this->transact(
			function () use ( $cart, $thread_version, $cart_version ): void {
				$team = $this->lock_thread( $cart->thread_id, $thread_version );
				$old  = $this->active_row( $cart->thread_id );
				if ( ( null === $old ? 0 : (int) $old['version'] ) !== $cart_version || $cart->version !== $cart_version + 1
					|| ( null !== $old && $old['id'] !== $cart->id ) ) {
					throw new OperationRejected( 'conflict' );
				}
				$table = $this->db->prefix . 'bsc_chat_carts';
				$lines = $this->db->prefix . 'bsc_chat_lines';
				$hash  = hash( 'sha256', wp_json_encode( $cart->lines, JSON_THROW_ON_ERROR ) );
				$sum   = $cart->subtotal()->cents;
				$conn  = $this->work->connection_id();
				if ( null === $old ) {
					$this->write(
						$this->db->prepare(
							"INSERT INTO `{$table}` (id,thread_id,active_thread_id,version,state,currency,subtotal_cents,quote_digest,expires_at,updated_at) SELECT %s,%s,%s,%d,'quoted','COP',%d,UNHEX(%s),DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),UTC_TIMESTAMP(6) WHERE CONNECTION_ID()={$conn}",
							$cart->id,
							$cart->thread_id,
							$cart->thread_id,
							$cart->version,
							$sum,
							$hash
						),
						true
					);
				} else {
					$this->invalidate( $cart->id, $cart->thread_id );
					$this->write(
						$this->db->prepare(
							"UPDATE `{$table}` SET version=%d,subtotal_cents=%d,quote_digest=UNHEX(%s),session_key=NULL,expires_at=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 MINUTE),updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND CONNECTION_ID()={$conn}",
							$cart->version,
							$sum,
							$hash,
							$cart->id,
							$cart_version
						),
						true
					);
					$this->write( $this->db->prepare( "DELETE FROM `{$lines}` WHERE cart_id=%s AND CONNECTION_ID()={$conn}", $cart->id ) );
				}
				foreach ( $cart->lines as $position => $line ) {
					$offer     = $line->offer;
					$variation = null === $offer->variation_id ? 'NULL' : (string) $offer->variation_id;
					$key       = null === $offer->variant_key ? 'NULL' : $this->db->prepare( '%s', $offer->variant_key );
					$this->write(
						$this->db->prepare(
							"INSERT INTO `{$lines}` (cart_id,position_no,product_id,variation_id,variant_key,quantity,unit_cents,total_cents) SELECT %s,%d,%d,{$variation},{$key},%d,%d,%d WHERE CONNECTION_ID()={$conn}",
							$cart->id,
							$position,
							$offer->product_id,
							$line->quantity,
							$offer->price->cents,
							$line->subtotal()->cents
						),
						true
					);
				}
				$this->record( $team, $cart );
			}
		);
	}

	/**
	 * Cancel the active quote.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $thread_version Expected thread version.
	 * @param int    $cart_version Expected quote version.
	 */
	public function cancel( string $thread_id, int $thread_version, int $cart_version ): Cart {
		return $this->transact(
			function () use ( $thread_id, $thread_version, $cart_version ): Cart {
				$team = $this->lock_thread( $thread_id, $thread_version );
				$row  = $this->active_row( $thread_id );
				if ( null === $row || (int) $row['version'] !== $cart_version ) {
					throw new OperationRejected( 'conflict' );
				}
				$old = $this->hydrate( $row );
				$this->invalidate( $old->id, $thread_id );
				$table = $this->db->prefix . 'bsc_chat_carts';
				$conn  = $this->work->connection_id();
				$this->write(
					$this->db->prepare(
						"UPDATE `{$table}` SET state='cancelled',active_thread_id=NULL,session_key=NULL,version=version+1,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND version=%d AND CONNECTION_ID()={$conn}",
						$old->id,
						$cart_version
					),
					true
				);
				$result = new Cart( $old->id, $thread_id, $cart_version + 1, $old->lines );
				$this->record( $team, $result );
				return $result;
			}
		);
	}

	/**
	 * Lock the conversation before checking either version.
	 *
	 * @param string $thread_id Conversation.
	 * @param int    $version Expected revision.
	 * @throws OperationRejected If the thread was updated concurrently.
	 */
	private function lock_thread( string $thread_id, int $version ): int {
		$table = $this->db->prefix . 'bsc_chat_threads';
		$conn  = $this->work->connection_id();
		$row   = $this->db->get_row(
			$this->db->prepare(
				"SELECT team_id,version FROM `{$table}` WHERE id=%s AND CONNECTION_ID()={$conn} FOR UPDATE",
				$thread_id
			),
			ARRAY_A
		);
		$this->check_read();
		if ( null === $row || (int) $row['version'] !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
		return (int) $row['team_id'];
	}

	/**
	 * Read the locked active quote.
	 *
	 * @param string $thread_id Conversation.
	 * @return array<string,mixed>|null
	 * @throws OperationRejected If the quote is no longer editable.
	 */
	private function active_row( string $thread_id ): ?array {
		$table = $this->db->prefix . 'bsc_chat_carts';
		$conn  = $this->work->connection_id();
		$row   = $this->db->get_row(
			$this->db->prepare(
				"SELECT *,expires_at>UTC_TIMESTAMP(6) AS valid FROM `{$table}` WHERE active_thread_id=%s AND CONNECTION_ID()={$conn} FOR UPDATE",
				$thread_id
			),
			ARRAY_A
		);
		$this->check_read();
		if ( null !== $row && 'quoted' === $row['state'] && '1' !== (string) $row['valid'] ) {
			$this->invalidate( (string) $row['id'], $thread_id );
			$this->write(
				$this->db->prepare(
					"UPDATE `{$table}` SET state='expired',active_thread_id=NULL,session_key=NULL,version=version+1,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND CONNECTION_ID()={$conn}",
					$row['id']
				),
				true
			);
			return null;
		}
		if ( null !== $row && 'quoted' !== $row['state'] ) {
			throw new OperationRejected( 'conflict' );
		}
		return $row;
	}

	/** Invalidate purchase links and queued or leased jobs for the quote.
	 *
	 * `jobs.ref_id` no tiene índice: buscar por él recorría y bloqueaba los trabajos pendientes de todos los hilos. Se busca por el
	 * hilo (índice `cancel_thread`; los trabajos de un carrito llevan el hilo del carrito) y se escribe por clave primaria.
	 *
	 * @param string $id Cart identifier.
	 * @param string $thread_id Conversation that owns the cart.
	 */
	private function invalidate( string $id, string $thread_id ): void {
		$links = $this->db->prefix . 'bsc_chat_links';
		$jobs  = $this->db->prefix . 'bsc_chat_jobs';
		$conn  = $this->work->connection_id();
		$this->write(
			$this->db->prepare(
				"UPDATE `{$links}` SET state='invalid',secret_cipher=NULL,session_key=NULL WHERE cart_id=%s AND state IN ('active','shared','ready','used') AND CONNECTION_ID()={$conn}",
				$id
			)
		);
		// Lectura sin bloqueo por el índice del hilo y escritura por clave primaria: así solo se bloquean los trabajos del carrito.
		// Un UPDATE por rango sobre `cancel_thread` toma bloqueos de hueco que frenan los INSERT de trabajos de otros hilos mientras
		// esta transacción espera el bloqueo de cambios del equipo (inversión de orden que terminaba en esperas de 3 s).
		$ids = $this->db->get_col(
			$this->db->prepare(
				"SELECT id FROM `{$jobs}` WHERE thread_id=%s AND ref_id=%s AND state IN ('pending','queued','leased')",
				$thread_id,
				$id
			)
		);
		$this->check_read();
		if ( array() === $ids ) {
			return;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$this->write(
			$this->db->prepare(
				"UPDATE `{$jobs}` SET state='cancelled',version=version+1,lease_id=NULL,lease_until=NULL,last_reason='cart_changed' WHERE id IN ({$marks}) AND state IN ('pending','queued','leased') AND CONNECTION_ID()={$conn}", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Un %s por cada identificador leído.
				...array_map( 'strval', $ids )
			)
		);
	}

	/**
	 * Restore the stored quote.
	 *
	 * @param array<string,mixed> $row Stored quote.
	 * @return Cart
	 */
	private function hydrate( array $row ): Cart {
		$table = $this->db->prefix . 'bsc_chat_lines';
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM `{$table}` WHERE cart_id=%s ORDER BY position_no", $row['id'] ), ARRAY_A );
		$this->check_read();
		$lines = array();
		foreach ( $rows as $line ) {
			$product   = (int) $line['product_id'];
			$variation = null === $line['variation_id'] ? null : (int) $line['variation_id'];
			$key       = null === $line['variant_key'] ? null : (string) $line['variant_key'];
			$meta      = ( $this->describe )( $product, $variation, $key );
			$offer     = new ProductOffer( $product, $variation, $key, 'snapshot', true, new Money( (int) $line['unit_cents'], 'COP', true ), $meta['label'], $meta['url'] );
			$lines[]   = new CartLine( $offer, (int) $line['quantity'] );
		}
		return new Cart( (string) $row['id'], (string) $row['thread_id'], (int) $row['version'], $lines );
	}

	/**
	 * Record the changed quote.
	 *
	 * @param int  $team Team scope.
	 * @param Cart $cart Changed quote.
	 */
	private function record( int $team, Cart $cart ): void {
		$this->audit->append( new Change( $team, 'cart', $cart->version, new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ), $cart->thread_id, $cart->id ) );
	}

	/**
	 * Execute a checked write.
	 *
	 * @param string $sql Prepared statement.
	 * @param bool   $required Require exactly one affected row.
	 * @throws RuntimeException If the write did not complete.
	 */
	private function write( string $sql, bool $required = false ): void {
		$result = $this->db->query( $sql );
		if ( false === $result || ( $required && 1 !== $result ) ) {
			throw new RuntimeException( 'cart_write_failed', false === $result ? $this->contention() : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Código numérico, no se imprime.
		}
	}

	/**
	 * Run a quote change, repeating it when MySQL aborts it for contention.
	 *
	 * Un abrazo mortal (1213) revierte toda la transacción, así que solo se repite la operación completa y solo si esta
	 * llamada abrió la transacción. Dentro de la transacción de otro comando no se reintenta: el fallo sube intacto.
	 * Un tiempo de espera de fila (1205) se trata igual. Tres intentos como máximo, con una pausa corta y distinta.
	 *
	 * @template T
	 * @param callable(): T $operation Quote change.
	 * @return T
	 * @throws RuntimeException When the change fails or contention persists.
	 */
	private function transact( callable $operation ): mixed {
		$owns = false;
		try {
			$this->work->connection_id();
		} catch ( RuntimeException ) {
			$owns = true;
		}
		for ( $attempt = 1; ; ++$attempt ) {
			try {
				return $this->work->run_or_join( $operation );
			} catch ( RuntimeException $error ) {
				if ( ! $owns || $attempt >= self::ATTEMPTS || ! in_array( $error->getCode(), array( 1213, 1205 ), true ) ) {
					throw $error;
				}
				usleep( random_int( 10000, 40000 ) * $attempt );
			}
		}
	}

	/**
	 * Classify the last statement error.
	 *
	 * @return int 1213 for a deadlock, 1205 for a row lock timeout, 0 otherwise.
	 */
	private function contention(): int {
		$error = (string) $this->db->last_error;
		if ( false !== stripos( $error, 'Deadlock found' ) ) {
			return 1213;
		}
		return false !== stripos( $error, 'Lock wait timeout exceeded' ) ? 1205 : 0;
	}

	/**
	 * Reject failed reads.
	 *
	 * @throws RuntimeException If the statement failed.
	 */
	private function check_read(): void {
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'cart_read_failed', $this->contention() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Código numérico, no se imprime.
		}
	}
}

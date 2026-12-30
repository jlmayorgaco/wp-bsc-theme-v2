<?php
/**
 * Recuperación acotada sobre referencias del chat.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\Change;
use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Nunca repite transportes inciertos ni modifica pedidos de WooCommerce. */
final class OperationsRecovery {
	/**
	 * Calcula la huella de la cuenta.
	 *
	 * @var Closure(int,string):string
	 */
	private Closure $account_key;
	/**
	 * Determina si falta el pago confirmado.
	 *
	 * @var Closure(int):?bool
	 */
	private Closure $orphan;

	/**
	 * Usa la conexión compartida para revisar reservas, pagos y trabajos vencidos.
	 *
	 * @param wpdb                        $db Conexión compartida.
	 * @param UnitOfWork                  $work Transacción compartida.
	 * @param AuditStore                  $audit Auditoría.
	 * @param Clock                       $clock Reloj UTC.
	 * @param callable(int,string):string $account_key Huella de cuenta del proveedor.
	 * @param callable(int):?bool         $orphan Consulta WooCommerce. Null indica estado desconocido.
	 * @throws InvalidArgumentException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly AuditStore $audit,
		private readonly Clock $clock,
		callable $account_key,
		callable $orphan
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,40}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->account_key = Closure::fromCallable( $account_key );
		$this->orphan      = Closure::fromCallable( $orphan );
	}

	/**
	 * Valida el ámbito y devuelve la clave de búsqueda.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 * @throws InvalidArgumentException Si la operación no puede completarse en el ámbito indicado.
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	private function key( int $account, int $team, string $channel, int $limit ): string {
		if ( $account < 1 || $team < 1 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) || $limit < 1 || $limit > 1000 ) {
			throw new InvalidArgumentException( 'invalid_recovery_scope' );
		}
		$key = ( $this->account_key )( $account, $channel );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
			throw new RuntimeException( 'invalid_account_key' );
		}
		return $key;
	}

	/**
	 * Lee el lote acotado de filas.
	 *
	 * @param string $sql Consulta preparada.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'recovery_read_failed' );
		}
		return $rows;
	}

	/**
	 * Actualiza solo los registros seleccionados.
	 *
	 * @param string $sql Consulta preparada.
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	private function write( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'recovery_write_failed' );
		}
		return (int) $result;
	}

	/**
	 * Expira cotizaciones y revoca enlaces bajo bloqueo.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function reservations( int $account, int $team, string $channel, int $limit ): bool {
		$key = $this->key( $account, $team, $channel, $limit );
		$p   = $this->db->prefix . 'bsc_chat_';
		return $this->work->run_or_join(
			function () use ( $key, $team, $channel, $limit, $p ): bool {
				$rows = $this->rows(
					$this->db->prepare(
						"SELECT c.id,c.thread_id,c.version FROM `{$p}carts` c
						JOIN `{$p}threads` t ON t.id=c.thread_id JOIN `{$p}identities` i ON i.id=t.identity_id
						WHERE t.team_id=%d AND i.channel=%s AND i.account_key=UNHEX(%s)
						AND c.state='quoted' AND c.expires_at<=UTC_TIMESTAMP(6) ORDER BY c.expires_at,c.id LIMIT %d FOR UPDATE",
						$team,
						$channel,
						$key,
						$limit
					)
				);
				foreach ( $rows as $row ) {
					$id = $row['id'];
					$this->write( $this->db->prepare( "UPDATE `{$p}links` SET state='invalid',secret_cipher=NULL,session_key=NULL WHERE cart_id=%s AND state IN ('active','shared','ready','used')", $id ) );
					$this->write( $this->db->prepare( "UPDATE `{$p}jobs` SET state='cancelled',version=version+1,lease_id=NULL,lease_until=NULL,last_reason='cart_expired' WHERE ref_id=%s AND state IN ('pending','queued','leased')", $id ) );
					if ( 1 !== $this->write( $this->db->prepare( "UPDATE `{$p}carts` SET state='expired',active_thread_id=NULL,session_key=NULL,version=version+1,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND state='quoted'", $id ) ) ) {
						throw new RuntimeException( 'recovery_conflict' );
					}
					$this->audit->append( new Change( $team, 'cart', (int) $row['version'] + 1, $this->clock->now(), $row['thread_id'], $id, null, 'expired' ) );
				}
				return count( $rows ) < $limit;
			}
		);
	}

	/**
	 * Marca pagos huérfanos o desconocidos para revisión sin alterar el pedido.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 */
	public function payments( int $account, int $team, string $channel, int $limit ): bool {
		$key      = $this->key( $account, $team, $channel, $limit );
		$p        = $this->db->prefix . 'bsc_chat_';
		$rows     = $this->rows(
			$this->db->prepare(
				"SELECT o.id,o.order_id,o.thread_id FROM `{$p}orders` o JOIN `{$p}threads` t ON t.id=o.thread_id
				JOIN `{$p}identities` i ON i.id=t.identity_id WHERE t.team_id=%d AND i.channel=%s
				AND i.account_key=UNHEX(%s) AND o.requires_review=0 AND o.verified_payment_key IS NULL
				AND o.updated_at<DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 5 MINUTE) ORDER BY o.updated_at,o.id LIMIT %d",
				$team,
				$channel,
				$key,
				$limit
			)
		);
		$complete = count( $rows ) < $limit;
		foreach ( $rows as $row ) {
			$orphan = ( $this->orphan )( (int) $row['order_id'] );
			if ( false === $orphan ) {
				$this->write( $this->db->prepare( "UPDATE `{$p}orders` SET updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND requires_review=0 AND verified_payment_key IS NULL", $row['id'] ) );
				continue;
			}
			$complete = false;
			$this->work->run_or_join(
				function () use ( $p, $row, $team ): void {
					$changed = $this->write( $this->db->prepare( "UPDATE `{$p}orders` SET requires_review=1,updated_at=UTC_TIMESTAMP(6) WHERE id=%s AND requires_review=0 AND verified_payment_key IS NULL", $row['id'] ) );
					if ( 1 === $changed ) {
						$this->audit->append( new Change( $team, 'order.review', 1, $this->clock->now(), $row['thread_id'], $row['id'], null, 'payment_review' ) );
					}
				}
			);
		}
		$review = $this->rows(
			$this->db->prepare(
				"SELECT o.id FROM `{$p}orders` o JOIN `{$p}threads` t ON t.id=o.thread_id
			JOIN `{$p}identities` i ON i.id=t.identity_id WHERE t.team_id=%d AND i.channel=%s
			AND i.account_key=UNHEX(%s) AND o.requires_review=1 LIMIT 1",
				$team,
				$channel,
				$key
			)
		);
		return $complete && array() === $review;
	}

	/**
	 * Recupera reservas de trabajo vencidas y aparta transportes ambiguos.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal vinculado.
	 * @param int    $limit Máximo por lote.
	 */
	public function jobs( int $account, int $team, string $channel, int $limit ): bool {
		$key = $this->key( $account, $team, $channel, $limit );
		$p   = $this->db->prefix . 'bsc_chat_';
		return $this->work->run_or_join(
			function () use ( $key, $team, $channel, $limit, $p ): bool {
				$rows     = $this->rows(
					$this->db->prepare(
						"SELECT j.id,j.state,j.attempts,j.kind,j.ref_id,j.thread_id,t.version FROM `{$p}jobs` j JOIN `{$p}threads` t ON t.id=j.thread_id
						JOIN `{$p}identities` i ON i.id=t.identity_id WHERE t.team_id=%d AND i.channel=%s
						AND i.account_key=UNHEX(%s) AND j.state IN ('leased','in_flight') AND j.lease_until<=UTC_TIMESTAMP(6)
						ORDER BY j.lease_until,j.id LIMIT %d FOR UPDATE",
						$team,
						$channel,
						$key,
						$limit
					)
				);
				$complete = count( $rows ) < $limit;
				foreach ( $rows as $row ) {
					$state    = 'in_flight' === $row['state'] ? 'uncertain' : ( (int) $row['attempts'] >= 4 ? 'failed' : 'pending' );
					$complete = $complete && 'pending' === $state;
					if ( 'uncertain' === $state && 'message.send' === $row['kind'] ) {
						$this->write( $this->db->prepare( "UPDATE `{$p}messages` SET delivery='uncertain' WHERE id=%s AND thread_id=%s AND delivery='in_flight'", $row['ref_id'], $row['thread_id'] ) );
						$this->audit->append( new Change( $team, 'delivery', (int) $row['version'], $this->clock->now(), $row['thread_id'], $row['ref_id'], null, 'transport_abandoned' ) );
					}
					$this->write( $this->db->prepare( "UPDATE `{$p}jobs` SET state=%s,lease_id=NULL,lease_until=NULL,last_reason='lease_expired',version=version+IF(kind='assistant.turn',0,1) WHERE id=%s", $state, $row['id'] ) );
				}
				$review = $this->rows(
					$this->db->prepare(
						"SELECT j.id FROM `{$p}jobs` j JOIN `{$p}threads` t ON t.id=j.thread_id
					JOIN `{$p}identities` i ON i.id=t.identity_id WHERE t.team_id=%d AND i.channel=%s
					AND i.account_key=UNHEX(%s) AND j.state IN ('uncertain','failed') LIMIT 1",
						$team,
						$channel,
						$key
					)
				);
				return $complete && array() === $review;
			}
		);
	}
}

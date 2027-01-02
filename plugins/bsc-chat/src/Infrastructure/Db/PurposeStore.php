<?php
/**
 * Privacidad por finalidad sobre las tablas del chat (DAT01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Ports\PurposeStore as PurposeStorePort;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Exporta y borra por finalidad solo lo de las identidades vinculadas y verificadas de la cuenta, y retira vínculos.
 *
 * Nunca toca pedidos de WooCommerce ni el enlace pedido-chat (`orders`): son obligación contable. El borrado de seguimiento
 * comercial deja la última decisión de marketing en `withdrawn` y sin evidencia: la audiencia de campañas exige un permiso
 * `granted` con evidencia, así que volver a escribir no recrea el permiso. Retirar el vínculo deja la identidad sin cuenta; solo
 * un desafío de verificación nuevo (VerificationStore o WhatsAppIdentityStore) la vuelve a unir.
 *
 * Con un registro de bajas (`ErasureRegister`) cada borrado y cada retiro de vínculos se anotan fuera de la base, la exportación se
 * bloquea mientras haya bajas sin aplicar y `reapply()` las repite solo sobre lo anterior a su fecha.
 */
final class PurposeStore implements PurposeStorePort {
	/** Tope de filas leídas por tabla en una exportación. */
	private const READ_LIMIT = 1000;

	/**
	 * Prefijo de las tablas del chat.
	 *
	 * @var string
	 */
	private readonly string $prefix;

	/**
	 * Registro ya resuelto. Ver register().
	 *
	 * @var ErasureRegister|null
	 */
	private ?ErasureRegister $register;

	/**
	 * Recibe la conexión y los cortes externos.
	 *
	 * @param \wpdb        $db Conexión WordPress.
	 * @param UnitOfWork   $work Transacción compartida.
	 * @param Closure|null $release `fn( string $identity_id ): int`: suelta la identidad de las campañas (OPS05).
	 * @param Closure|null $analytics `fn( list<string> $thread_ids ): int`: corta los vínculos de la analítica y cuenta filas cambiadas.
	 * @param ErasureRegister|null $register Registro de bajas. Por omisión, el configurado por el sitio.
	 * @throws InvalidArgumentException Si la conexión es ajena al sitio.
	 */
	public function __construct(
		private readonly \wpdb $db,
		private readonly UnitOfWork $work,
		private readonly ?Closure $release = null,
		private readonly ?Closure $analytics = null,
		?ErasureRegister $register = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->prefix   = $db->prefix . 'bsc_chat_';
		$this->register = $register;
	}

	/** Registro de bajas, resuelto al usarlo: una ruta mal configurada hace fallar la solicitud a la vista. */
	private function register(): ?ErasureRegister {
		return $this->register ??= ErasureRegister::configured();
	}

	/** @inheritDoc */
	public function export( string $email, string $purpose, int $offset, int $limit ): array {
		$this->register()?->assert_applied( $this->db );
		$customer = $this->customer( $email );
		if ( ! $customer ) {
			return array();
		}
		$threads = $this->threads( $this->verified( $customer, self::READ_LIMIT, 0, false ) );
		$rows    = match ( $purpose ) {
			'venta'       => $this->export_sale( $customer, $threads ),
			'seguimiento' => $this->export_followup( $this->verified( $customer, self::READ_LIMIT, 0, false ), $threads ),
			'analitica'   => $this->export_analytics( $threads ),
			default       => throw new InvalidArgumentException( 'invalid_purpose' ),
		};
		return array_slice( $rows, max( 0, $offset ), max( 0, $limit ) );
	}

	/** @inheritDoc */
	public function erase( string $email, string $purpose, int $offset, int $limit ): array {
		if ( ! in_array( $purpose, array( 'venta', 'seguimiento', 'analitica' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_purpose' );
		}
		$customer = $this->customer( $email );
		if ( ! $customer ) {
			$this->reapply();
			return array( 'identities' => 0, 'changed' => 0, 'retained' => 0 );
		}
		$done = $this->work->run(
			function () use ( $customer, $purpose, $offset, $limit ): array {
				$ids     = $this->verified( $customer, $limit, $offset, true );
				$changed = 0;
				$kept    = 0;
				// Se anota antes de borrar. La venta incluye lo de la cuenta aunque no queden identidades.
				$ref = $this->note( $purpose, $customer, $ids, 'venta' === $purpose && 0 === $offset );
				foreach ( $ids as $id ) {
					$threads = $this->threads( array( $id ) );
					list( $c, $k ) = match ( $purpose ) {
						'venta'       => $this->erase_sale( $threads ),
						'seguimiento' => $this->erase_followup( $id, $threads ),
						'analitica'   => $this->erase_analytics( $threads ),
					};
					$changed += $c;
					$kept    += $k;
				}
				// Lo que es de la titular y no de una identidad se borra una vez, en el primer lote.
				if ( 'venta' === $purpose && 0 === $offset ) {
					list( $c, $k ) = $this->erase_sale_customer( $customer );
					$changed      += $c;
					$kept         += $k;
				}
				if ( null !== $ref ) {
					ErasureRegister::mark( $this->db, $this->work, $ref );
				}
				return array( 'identities' => count( $ids ), 'changed' => $changed, 'retained' => $kept );
			}
		);
		$this->reapply();
		return $done;
	}

	/**
	 * Repite las bajas por finalidad y los retiros de vínculos que esta base no tiene aplicados. Repetirlo no cambia nada.
	 *
	 * @return int Bajas aplicadas.
	 */
	public function reapply(): int {
		$register = $this->register();
		if ( null === $register ) {
			return 0;
		}
		$done = 0;
		foreach ( $register->pending( $this->db ) as $entry ) {
			if ( 'completo' === $entry['scope'] ) {
				continue;
			}
			$this->work->run(
				function () use ( $entry ): void {
					$at = $entry['at'];
					foreach ( ErasureRegister::identities( $this->db, $entry['subjects'] ) as $id ) {
						$threads = $this->threads( array( $id ) );
						match ( $entry['scope'] ) {
							'venta'       => $this->erase_sale( $threads, $at ),
							'seguimiento' => $this->erase_followup( $id, $threads, $at ),
							'analitica'   => $this->erase_analytics( $threads ),
							'vinculo'     => $this->unlink_identity( $id, $entry['customer'], $at ),
						};
					}
					if ( 'venta' === $entry['scope'] && $entry['customer'] > 0 ) {
						$this->erase_sale_customer( $entry['customer'], $at );
					}
					ErasureRegister::mark( $this->db, $this->work, $entry['ref'] );
				}
			);
			++$done;
		}
		return $done;
	}

	/**
	 * Anota una operación dentro de su transacción, antes de cambiar nada.
	 *
	 * @param string       $scope Finalidad.
	 * @param int          $customer Cuenta.
	 * @param list<string> $ids Identidades del lote.
	 * @param bool         $account Si incluye datos de la cuenta aunque no haya identidades.
	 */
	private function note( string $scope, int $customer, array $ids, bool $account ): ?string {
		$register = $this->register();
		if ( null === $register || ( array() === $ids && ! $account ) ) {
			return null;
		}
		return $register->append( $scope, ErasureRegister::now( $this->db ), $customer, ErasureRegister::subjects( $this->db, $ids ) );
	}

	/** @inheritDoc */
	public function unlink( string $email, int $limit ): int {
		$customer = $this->customer( $email );
		if ( ! $customer ) {
			$this->reapply();
			return 0;
		}
		$count = $this->work->run(
			function () use ( $customer, $limit ): int {
				$p   = $this->prefix;
				$ids = $this->col( $this->db->prepare( "SELECT id FROM `{$p}identities` WHERE customer_id=%d ORDER BY id LIMIT %d FOR UPDATE", $customer, $limit ) );
				$ref = $this->note( 'vinculo', $customer, $ids, false );
				foreach ( $ids as $id ) {
					$this->unlink_identity( $id, $customer, null );
				}
				if ( null !== $ref ) {
					ErasureRegister::mark( $this->db, $this->work, $ref );
				}
				return count( $ids );
			}
		);
		$this->reapply();
		return $count;
	}

	/**
	 * Retira los vínculos de una identidad. Al reaplicar, una verificación posterior a la baja se conserva.
	 *
	 * @param string      $id Identidad.
	 * @param int         $customer Cuenta.
	 * @param string|null $at Fecha de la baja que se reaplica.
	 */
	private function unlink_identity( string $id, int $customer, ?string $at ): void {
		if ( null !== $at && ErasureRegister::since( $this->db, $id, $at )['verified'] ) {
			return;
		}
		$p       = $this->prefix;
		$threads = $this->threads( array( $id ) );
		if ( array() !== $threads ) {
			$in = $this->in( $threads );
			// Los desafíos de verificación pendientes o usados dejan de servir.
			$this->write( "UPDATE `{$p}links` SET state=IF(state='active','revoked',state),secret_cipher=NULL,session_key=NULL WHERE thread_id IN ({$in}) AND purpose IN ('identity','wa_identity')" );
			// Los vínculos entre hilos de canales distintos de la misma titular se retiran y pierden la cuenta.
			$old = null === $at ? '' : ' AND linked_at<=' . self::unix( $at );
			$this->write( "UPDATE `{$p}thread_links` SET revoked_at=IFNULL(revoked_at,UNIX_TIMESTAMP()),revoked_by=IFNULL(revoked_by,0),customer_id=NULL WHERE (thread_a IN ({$in}) OR thread_b IN ({$in})){$old}" );
		}
		if ( null !== $this->release ) {
			( $this->release )( $id );
		}
		$this->write( $this->db->prepare( "UPDATE `{$p}identities` SET customer_id=NULL,verified_at=NULL WHERE id=%s AND customer_id=%d", $id, $customer ) );
	}

	/**
	 * Venta: pedidos (solo lectura), carritos, solicitudes de dirección y encargos.
	 *
	 * @param int          $customer Cuenta.
	 * @param list<string> $threads Hilos verificados.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	private function export_sale( int $customer, array $threads ): array {
		$p   = $this->prefix;
		$out = array();
		if ( array() !== $threads ) {
			$in = $this->in( $threads );
			foreach ( $this->rows( "SELECT id,order_id,updated_at FROM `{$p}orders` WHERE thread_id IN ({$in}) ORDER BY id LIMIT " . self::READ_LIMIT ) as $row ) {
				$out[] = array( 'id' => 'order-' . $row['id'], 'label' => 'Pedido creado desde el chat', 'value' => '#' . $row['order_id'] . ' · ' . $row['updated_at'] );
			}
			foreach ( $this->rows( "SELECT id,state,currency,subtotal_cents,updated_at FROM `{$p}carts` WHERE thread_id IN ({$in}) ORDER BY id LIMIT " . self::READ_LIMIT ) as $row ) {
				$out[] = array( 'id' => 'cart-' . $row['id'], 'label' => 'Carrito del chat', 'value' => $row['state'] . ' · ' . $row['subtotal_cents'] . ' ' . $row['currency'] . ' (centavos) · ' . $row['updated_at'] );
			}
		}
		foreach ( $this->rows( $this->db->prepare( "SELECT id,order_id,created_at FROM `{$p}address_requests` WHERE customer_id=%d ORDER BY id LIMIT %d", $customer, self::READ_LIMIT ) ) as $row ) {
			$out[] = array( 'id' => 'address-' . $row['id'], 'label' => 'Solicitud de cambio de dirección', 'value' => 'Pedido #' . $row['order_id'] . ' · ' . gmdate( 'Y-m-d H:i:s', (int) $row['created_at'] ) );
		}
		foreach ( $this->rows( $this->db->prepare( "SELECT id,product_ref,quantity,deposit_cents,created_at FROM `{$p}special_orders` WHERE customer_id=%d ORDER BY id LIMIT %d", $customer, self::READ_LIMIT ) ) as $row ) {
			$out[] = array( 'id' => 'special-' . $row['id'], 'label' => 'Encargo', 'value' => 'Producto ' . (int) $row['product_ref'] . ' × ' . $row['quantity'] . ' · anticipo ' . (int) $row['deposit_cents'] . ' centavos · ' . gmdate( 'Y-m-d H:i:s', (int) $row['created_at'] ) );
		}
		return $out;
	}

	/**
	 * Seguimiento comercial: permisos de marketing, campañas, avisos de reposición y seguimientos programados.
	 *
	 * @param list<string> $ids Identidades verificadas.
	 * @param list<string> $threads Sus hilos.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	private function export_followup( array $ids, array $threads ): array {
		$p   = $this->prefix;
		$out = array();
		if ( array() === $ids ) {
			return $out;
		}
		$in = $this->in( $ids );
		foreach ( $this->rows( "SELECT id,purpose,version,decision,source,created_at FROM `{$p}consents` WHERE identity_id IN ({$in}) AND purpose='marketing' ORDER BY identity_id,version LIMIT " . self::READ_LIMIT ) as $row ) {
			$out[] = array( 'id' => 'consent-' . $row['id'], 'label' => 'Permiso de mensajes comerciales', 'value' => $row['decision'] . ' · versión ' . $row['version'] . ' · ' . $row['source'] . ' · ' . $row['created_at'] );
		}
		foreach ( $this->rows( "SELECT id,campaign_id,state,reason FROM `{$p}campaign_members` WHERE identity_id IN ({$in}) ORDER BY id LIMIT " . self::READ_LIMIT ) as $row ) {
			$out[] = array( 'id' => 'campaign-' . $row['id'], 'label' => 'Campaña', 'value' => $row['campaign_id'] . ' · ' . $row['state'] . ( null === $row['reason'] ? '' : ' · ' . $row['reason'] ) );
		}
		foreach ( $this->rows( "SELECT id,product_id FROM `{$p}restock` WHERE identity_id IN ({$in}) ORDER BY id LIMIT " . self::READ_LIMIT ) as $row ) {
			$out[] = array( 'id' => 'restock-' . $row['id'], 'label' => 'Aviso de reposición', 'value' => 'Producto ' . $row['product_id'] );
		}
		if ( array() !== $threads ) {
			$t = $this->in( $threads );
			foreach ( $this->rows( "SELECT id,state,due_at FROM `{$p}jobs` WHERE thread_id IN ({$t}) AND kind='followup' AND purpose='marketing' ORDER BY id LIMIT " . self::READ_LIMIT ) as $row ) {
				$out[] = array( 'id' => 'followup-' . $row['id'], 'label' => 'Seguimiento comercial programado', 'value' => $row['state'] . ' · ' . $row['due_at'] );
			}
		}
		return $out;
	}

	/**
	 * Analítica: episodios de atención aún vinculados a los hilos.
	 *
	 * @param list<string> $threads Hilos verificados.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	private function export_analytics( array $threads ): array {
		$table = $this->db->prefix . 'bsc_bi_episodes';
		if ( array() === $threads || '1' !== $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->rows( "SELECT id,channel,purpose,started_at,outcome FROM `{$table}` WHERE thread_id IN ({$this->in( $threads )}) ORDER BY started_at,id LIMIT " . self::READ_LIMIT ) as $row ) {
			$out[] = array( 'id' => 'episode-' . $row['id'], 'label' => 'Episodio de atención medido', 'value' => $row['channel'] . ' · ' . $row['purpose'] . ' · ' . $row['started_at'] . ' · ' . ( $row['outcome'] ?? 'open' ) );
		}
		return $out;
	}

	/**
	 * Venta de una identidad: carritos sin pedido y sus enlaces de pago. Los pedidos se conservan.
	 *
	 * @param list<string> $threads Hilos.
	 * @param string|null  $at Al reaplicar, solo lo anterior a la baja.
	 * @return array{0:int,1:int} Filas cambiadas y conservadas.
	 */
	private function erase_sale( array $threads, ?string $at = null ): array {
		if ( array() === $threads ) {
			return array( 0, 0 );
		}
		$p       = $this->prefix;
		$in      = $this->in( $threads );
		$kept    = (int) $this->db->get_var( "SELECT COUNT(*) FROM `{$p}orders` WHERE thread_id IN ({$in})" );
		$old     = null === $at ? '' : $this->db->prepare( ' AND c.updated_at<=%s', $at );
		$free    = "SELECT c.id FROM `{$p}carts` c WHERE c.thread_id IN ({$in}) AND NOT EXISTS (SELECT 1 FROM `{$p}orders` o WHERE o.cart_id=c.id){$old}";
		$paylink = null === $at ? '' : $this->db->prepare( " AND cart_id IN (SELECT id FROM `{$p}carts` WHERE updated_at<=%s)", $at );
		$changed = $this->write( "UPDATE `{$p}links` SET state=IF(state='active','revoked',state),secret_cipher=NULL,session_key=NULL WHERE thread_id IN ({$in}) AND purpose='checkout' AND (secret_cipher IS NOT NULL OR session_key IS NOT NULL OR state='active'){$paylink}" );
		$changed += $this->write( "DELETE l FROM `{$p}lines` l INNER JOIN ({$free}) f ON f.id=l.cart_id WHERE 1=1" );
		$changed += $this->write( "DELETE c FROM `{$p}carts` c WHERE c.thread_id IN ({$in}) AND NOT EXISTS (SELECT 1 FROM `{$p}orders` o WHERE o.cart_id=c.id){$old}" );
		return array( $changed, $kept );
	}

	/**
	 * Venta de la titular: solicitudes de dirección y encargos. Un encargo con anticipo se anonimiza y se conserva.
	 *
	 * @param int         $customer Cuenta.
	 * @param string|null $at Al reaplicar, solo lo anterior a la baja.
	 * @return array{0:int,1:int} Filas cambiadas y conservadas.
	 */
	private function erase_sale_customer( int $customer, ?string $at = null ): array {
		$p        = $this->prefix;
		$old      = null === $at ? '' : ' AND created_at<=' . self::unix( $at );
		$changed  = $this->write( $this->db->prepare( "DELETE FROM `{$p}address_requests` WHERE customer_id=%d", $customer ) . $old );
		$changed += $this->write( $this->db->prepare( "DELETE FROM `{$p}special_orders` WHERE customer_id=%d AND IFNULL(deposit_cents,0)=0", $customer ) . $old );
		$kept     = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM `{$p}special_orders` WHERE customer_id=%d", $customer ) );
		$changed += $this->write( $this->db->prepare( "UPDATE `{$p}special_orders` SET phone_fp=NULL,cipher='',customer_id=NULL WHERE customer_id=%d AND deposit_cents>0", $customer ) . $old );
		return array( $changed, $kept );
	}

	/**
	 * Seguimiento comercial de una identidad. Conserva la supresión mínima.
	 *
	 * @param string       $id Identidad.
	 * @param list<string> $threads Sus hilos.
	 * @param string|null  $at Al reaplicar, solo lo anterior a la baja: un permiso posterior se respeta.
	 * @return array{0:int,1:int} Filas cambiadas y conservadas.
	 */
	private function erase_followup( string $id, array $threads, ?string $at = null ): array {
		$p       = $this->prefix;
		$changed = 0;
		$latest  = $this->rows( $this->db->prepare( "SELECT version,decision,created_at FROM `{$p}consents` WHERE identity_id=%s AND purpose='marketing' ORDER BY version DESC LIMIT 1 FOR UPDATE", $id ) )[0] ?? null;
		$newer   = null !== $at && null !== $latest && (string) $latest['created_at'] > $at;
		$active  = null !== $at && ErasureRegister::since( $this->db, $id, $at )['active'];
		$cut     = fn( string $column ): string => null === $at ? '' : $this->db->prepare( " AND {$column}<=%s", $at );
		if ( null !== $latest && 'withdrawn' !== $latest['decision'] && ! $newer ) {
			$changed += $this->write(
				$this->db->prepare(
					"INSERT INTO `{$p}consents` (id,identity_id,purpose,version,decision,source,policy_version,evidence_cipher,created_at) SELECT %s,%s,'marketing',%d,'withdrawn','privacy_erasure','dat01',NULL,UTC_TIMESTAMP(6) FROM DUAL WHERE 1=1",
					self::uuid(),
					$id,
					(int) $latest['version'] + 1
				)
			);
		}
		$changed += $this->write( $this->db->prepare( "UPDATE `{$p}consents` SET evidence_cipher=NULL WHERE identity_id=%s AND purpose='marketing' AND evidence_cipher IS NOT NULL", $id ) . $cut( 'created_at' ) );
		// Los avisos de reposición no tienen fecha: al reaplicar solo se borran si no hubo actividad posterior.
		if ( ! $active ) {
			$changed += $this->write( $this->db->prepare( "DELETE FROM `{$p}restock` WHERE identity_id=%s", $id ) );
		}
		if ( array() !== $threads ) {
			$in       = $this->in( $threads );
			$changed += $this->write( "UPDATE `{$p}events` e INNER JOIN `{$p}jobs` j ON j.id=e.id SET e.payload_cipher=NULL WHERE j.thread_id IN ({$in}) AND j.kind='followup' AND j.purpose='marketing' AND e.payload_cipher IS NOT NULL" . $cut( 'j.created_at' ) );
			$changed += $this->write( "UPDATE `{$p}jobs` SET state='cancelled',lease_id=NULL,lease_until=NULL,version=version+1,last_reason='privacy_erasure' WHERE thread_id IN ({$in}) AND kind='followup' AND purpose='marketing' AND state IN ('pending','leased','held')" . $cut( 'created_at' ) );
		}
		if ( null !== $this->release && ! $newer ) {
			$changed += (int) ( $this->release )( $id );
		}
		return array( $changed, null === $latest ? 0 : 1 );
	}

	/**
	 * Analítica de una identidad.
	 *
	 * @param list<string> $threads Hilos.
	 * @return array{0:int,1:int} Filas cambiadas y conservadas (anonimizadas).
	 */
	private function erase_analytics( array $threads ): array {
		if ( array() === $threads || null === $this->analytics ) {
			return array( 0, 0 );
		}
		$changed = (int) ( $this->analytics )( $threads );
		return array( $changed, $changed );
	}

	/**
	 * Identidades vinculadas y verificadas de la cuenta. Una identidad sin verificar no se exporta ni se borra por finalidad.
	 *
	 * @param int  $customer Cuenta.
	 * @param int  $limit Máximo.
	 * @param int  $offset Desplazamiento.
	 * @param bool $lock Bloquear para escribir.
	 * @return list<string>
	 */
	private function verified( int $customer, int $limit, int $offset, bool $lock ): array {
		$p = $this->prefix;
		return $this->col( $this->db->prepare( "SELECT id FROM `{$p}identities` WHERE customer_id=%d AND verified_at <= UTC_TIMESTAMP(6) ORDER BY id LIMIT %d OFFSET %d" . ( $lock ? ' FOR UPDATE' : '' ), $customer, max( 1, $limit ), max( 0, $offset ) ) );
	}

	/**
	 * Hilos de unas identidades.
	 *
	 * @param list<string> $ids Identidades.
	 * @return list<string>
	 */
	private function threads( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		$p = $this->prefix;
		return $this->col( "SELECT id FROM `{$p}threads` WHERE identity_id IN ({$this->in( $ids )}) ORDER BY id" );
	}

	/**
	 * Segundos Unix de una fecha UTC de la base.
	 *
	 * @param string $at Fecha.
	 */
	private static function unix( string $at ): int {
		return ( new \DateTimeImmutable( $at, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * Lista SQL de UUID validados.
	 *
	 * @param list<string> $ids UUID.
	 * @throws InvalidArgumentException Si alguno no es un UUID.
	 */
	private function in( array $ids ): string {
		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id ) ) {
				throw new InvalidArgumentException( 'invalid_identifier' );
			}
		}
		return "'" . implode( "','", $ids ) . "'";
	}

	/**
	 * Columna de una consulta.
	 *
	 * @param string $sql Consulta.
	 * @return list<string>
	 * @throws RuntimeException Si falla.
	 */
	private function col( string $sql ): array {
		$col = $this->db->get_col( $sql );
		if ( '' !== $this->db->last_error || ! is_array( $col ) ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return array_values( array_map( 'strval', $col ) );
	}

	/**
	 * Filas de una consulta.
	 *
	 * @param string $sql Consulta.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si falla.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'privacy_read_failed' );
		}
		return array_values( $rows );
	}

	/**
	 * Resuelve la cuenta WordPress del correo confirmado.
	 *
	 * @param string $email Correo.
	 */
	private function customer( string $email ): int {
		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : 0;
	}

	/**
	 * Escritura atada a la conexión transaccional.
	 *
	 * @param string $sql Sentencia con WHERE.
	 * @return int Filas afectadas.
	 * @throws RuntimeException Si falla.
	 */
	private function write( string $sql ): int {
		$result = $this->db->query( $sql . ' AND CONNECTION_ID()=' . $this->work->connection_id() );
		if ( false === $result || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'privacy_write_failed' );
		}
		return (int) $result;
	}

	/** UUID v4 aleatorio. */
	private static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-' . dechex( 8 | ( hexdec( $hex[16] ) & 3 ) ) . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
}

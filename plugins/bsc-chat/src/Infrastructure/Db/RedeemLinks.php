<?php
/**
 * Registro SQL del canje de enlaces de compra (SALE03, CON03).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RedeemableLink;
use BSC\Chat\Ports\RedeemLinks as RedeemLinksPort;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/**
 * Un enlace solo se reclama con un UPDATE condicional `shared` a `claimed`; quien lo gana escribe su fila en `redeem`
 * con un nonce propio. `complete` y `release` solo actúan con ese nonce (requisito R1): un proceso lento que ya perdió
 * el reclamo por recuperación no puede liberar ni cerrar el del proceso nuevo.
 */
final class RedeemLinks implements RedeemLinksPort {
	/** Segundos tras los cuales la misma sesión puede recuperar un reclamo huérfano. */
	public const RECOVER_AFTER = 60;

	/**
	 * Nonces de los reclamos ganados por esta instancia, por enlace.
	 *
	 * @var array<string,string>
	 */
	private array $held = array();

	/**
	 * Recibe la conexión compartida.
	 *
	 * @param wpdb       $db Conexión de la transacción compartida.
	 * @param UnitOfWork $work Transacción compartida.
	 * @param Closure    $describe Etiqueta y URL públicas de un producto: `fn(int,?int,?string): array{label:string,url:string}`.
	 * @throws InvalidArgumentException Si la conexión no es la de la transacción.
	 */
	public function __construct( private readonly wpdb $db, private readonly UnitOfWork $work, private readonly Closure $describe ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,45}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Busca por digest sin bloquear ni cambiar estado.
	 *
	 * @param string $token Secreto recibido del navegador.
	 * @throws RuntimeException Si la lectura falla.
	 */
	public function find( #[SensitiveParameter] string $token ): ?RedeemableLink {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return null;
		}
		$p   = $this->db->prefix . 'bsc_chat_';
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT l.id,l.cart_id,l.cart_version,l.state,l.expires_at,LOWER(HEX(r.redeem_session)) AS claimed_by,c.thread_id,c.version,c.state AS cart_state
				FROM `{$p}links` l
				JOIN `{$p}carts` c ON c.id=l.cart_id
				LEFT JOIN `{$p}redeem` r ON r.link_id=l.id
				WHERE l.token_digest=UNHEX(%s) AND l.purpose='checkout'",
				hash( 'sha256', $token )
			),
			ARRAY_A
		);
		$this->check();
		// Un enlace solo vale mientras su cotización siga vigente y sea la versión que se compartió.
		if ( null === $row || 'quoted' !== $row['cart_state'] || (int) $row['version'] !== (int) $row['cart_version']
			|| ! in_array( $row['state'], array( 'shared', 'claimed', 'applied' ), true ) ) {
			return null;
		}
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM `{$p}lines` WHERE cart_id=%s ORDER BY position_no", $row['cart_id'] ), ARRAY_A );
		$this->check();
		$lines = array();
		foreach ( is_array( $rows ) ? $rows : array() as $line ) {
			$product   = (int) $line['product_id'];
			$variation = null === $line['variation_id'] ? null : (int) $line['variation_id'];
			$key       = null === $line['variant_key'] ? null : (string) $line['variant_key'];
			$meta      = ( $this->describe )( $product, $variation, $key );
			$offer     = new ProductOffer( $product, $variation, $key, 'snapshot', true, new Money( (int) $line['unit_cents'], 'COP', true ), $meta['label'], $meta['url'] );
			$lines[]   = new CartLine( $offer, (int) $line['quantity'] );
		}
		return new RedeemableLink(
			(string) $row['id'],
			new Cart( (string) $row['cart_id'], (string) $row['thread_id'], (int) $row['version'], $lines ),
			new DateTimeImmutable( (string) $row['expires_at'], new DateTimeZone( 'UTC' ) ),
			(string) $row['state'],
			is_string( $row['claimed_by'] ) && '' !== $row['claimed_by'] ? $row['claimed_by'] : null
		);
	}

	/**
	 * Transición atómica `shared` a `claimed`. La misma sesión recupera un reclamo vencido.
	 *
	 * @param string            $id Enlace.
	 * @param string            $session Huella de la sesión de tienda.
	 * @param DateTimeImmutable $now Instante UTC.
	 * @return string WON, SAME o LOST.
	 */
	public function claim( string $id, string $session, DateTimeImmutable $now ): string {
		if ( ! self::valid( $id, $session ) ) {
			return self::LOST;
		}
		return $this->work->run_or_join(
			function () use ( $id, $session, $now ): string {
				$p      = $this->db->prefix . 'bsc_chat_';
				$conn   = $this->work->connection_id();
				$at     = self::stamp( $now );
				$nonce  = bin2hex( random_bytes( 16 ) );
				$won    = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}links` SET state='claimed' WHERE id=%s AND purpose='checkout' AND state='shared' AND expires_at>%s AND CONNECTION_ID()={$conn}",
						$id,
						$at
					)
				);
				$this->check();
				if ( 1 === $won ) {
					$this->write(
						$this->db->prepare(
							"INSERT INTO `{$p}redeem` (link_id,redeem_session,claim_nonce,claimed_at) VALUES (%s,UNHEX(%s),UNHEX(%s),%s)
							ON DUPLICATE KEY UPDATE redeem_session=VALUES(redeem_session),claim_nonce=VALUES(claim_nonce),claimed_at=VALUES(claimed_at)",
							$id,
							$session,
							$nonce,
							$at
						)
					);
					$this->held[ $id ] = $nonce;
					return self::WON;
				}
				$row = $this->db->get_row(
					$this->db->prepare(
						"SELECT l.state,l.expires_at>%s AS alive,LOWER(HEX(r.redeem_session)) AS who,r.claimed_at,LOWER(HEX(r.claim_nonce)) AS nonce
						FROM `{$p}links` l LEFT JOIN `{$p}redeem` r ON r.link_id=l.id WHERE l.id=%s AND l.purpose='checkout' AND CONNECTION_ID()={$conn} FOR UPDATE",
						$at,
						$id
					),
					ARRAY_A
				);
				$this->check();
				if ( null === $row || 'claimed' !== $row['state'] || '1' !== (string) $row['alive'] || ! is_string( $row['who'] ) || ! hash_equals( $row['who'], $session ) ) {
					return self::LOST;
				}
				$claimed = new DateTimeImmutable( (string) $row['claimed_at'], new DateTimeZone( 'UTC' ) );
				if ( $now->getTimestamp() - $claimed->getTimestamp() < self::RECOVER_AFTER ) {
					return self::SAME;
				}
				// Recuperación del reclamo huérfano: nuevo nonce, el anterior deja de poder cerrarlo o liberarlo.
				$moved = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}redeem` SET claim_nonce=UNHEX(%s),claimed_at=%s WHERE link_id=%s AND claim_nonce=UNHEX(%s) AND redeem_session=UNHEX(%s) AND CONNECTION_ID()={$conn}",
						$nonce,
						$at,
						$id,
						(string) $row['nonce'],
						$session
					)
				);
				$this->check();
				if ( 1 !== $moved ) {
					return self::LOST;
				}
				$this->held[ $id ] = $nonce;
				return self::WON;
			}
		);
	}

	/**
	 * Marca el canje como aplicado. Solo lo hace quien ganó el reclamo vigente.
	 *
	 * @param string            $id Enlace.
	 * @param string            $session Huella de sesión.
	 * @param DateTimeImmutable $now Instante UTC.
	 */
	public function complete( string $id, string $session, DateTimeImmutable $now ): void {
		$nonce = $this->held[ $id ] ?? null;
		if ( null === $nonce || ! self::valid( $id, $session ) ) {
			return;
		}
		$p = $this->db->prefix . 'bsc_chat_';
		$this->db->query(
			$this->db->prepare(
				"UPDATE `{$p}links` l JOIN `{$p}redeem` r ON r.link_id=l.id
				SET l.state='applied',l.used_at=%s
				WHERE l.id=%s AND l.state='claimed' AND r.redeem_session=UNHEX(%s) AND r.claim_nonce=UNHEX(%s)",
				self::stamp( $now ),
				$id,
				$session,
				$nonce
			)
		);
		$this->check();
		unset( $this->held[ $id ] );
	}

	/**
	 * Devuelve el enlace a `shared` tras un fallo, solo con el reclamo vigente de esa sesión.
	 *
	 * @param string $id Enlace.
	 * @param string $session Huella de sesión.
	 */
	public function release( string $id, string $session ): void {
		$nonce = $this->held[ $id ] ?? null;
		if ( null === $nonce || ! self::valid( $id, $session ) ) {
			return;
		}
		$this->work->run_or_join(
			function () use ( $id, $session, $nonce ): void {
				$p       = $this->db->prefix . 'bsc_chat_';
				$mine    = $this->db->query(
					$this->db->prepare(
						"UPDATE `{$p}links` l JOIN `{$p}redeem` r ON r.link_id=l.id
						SET l.state='shared'
						WHERE l.id=%s AND l.state='claimed' AND r.redeem_session=UNHEX(%s) AND r.claim_nonce=UNHEX(%s)",
						$id,
						$session,
						$nonce
					)
				);
				$this->check();
				if ( 1 === $mine ) {
					$this->write( $this->db->prepare( "DELETE FROM `{$p}redeem` WHERE link_id=%s AND claim_nonce=UNHEX(%s)", $id, $nonce ) );
					unset( $this->held[ $id ] );
				}
			}
		);
	}

	/**
	 * Comprueba la forma de los identificadores antes de usarlos en una consulta.
	 *
	 * @param string $id Enlace.
	 * @param string $session Huella de sesión.
	 */
	private static function valid( string $id, string $session ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9-]{36}$/D', $id ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $session );
	}

	/**
	 * Fecha UTC con microsegundos para la base.
	 *
	 * @param DateTimeImmutable $at Instante.
	 */
	private static function stamp( DateTimeImmutable $at ): string {
		return $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' );
	}

	/**
	 * Escribe una fila y exige que la base no haya fallado.
	 *
	 * @param string $sql Escritura preparada.
	 * @throws RuntimeException Si falla.
	 */
	private function write( string $sql ): void {
		$this->db->query( $sql );
		$this->check();
	}

	/**
	 * Falla si la última consulta dejó un error.
	 *
	 * @throws RuntimeException Si la lectura o escritura falló.
	 */
	private function check(): void {
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'redeem_store_failed' );
		}
	}
}

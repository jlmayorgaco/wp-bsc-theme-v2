<?php
/**
 * Fuentes de Bubble Points para la herramienta de puntos del asistente (CRM02, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use InvalidArgumentException;
use wpdb;

/**
 * Lee, sin escribir, lo que `PointsTool` necesita además del saldo: los tramos de canje y los cupones de canje vigentes.
 *
 * Los tramos son los del plugin `bubble-points` (`config/coupons.php`, archivo de datos). Los cupones salen de las
 * publicaciones `shop_coupon` que el canje crea con `_bsc_bp_user_id`: solo los de la clienta, publicados, sin usar y con un
 * vencimiento futuro. Nunca devuelve el código del cupón.
 */
final class PointsSource {
	/** Tope de cupones que se leen por clienta. */
	private const LIMIT = 10;

	/**
	 * Vincula la conexión y el archivo de tramos.
	 *
	 * @param wpdb   $db Conexión del sitio.
	 * @param string $tiers_file Ruta del archivo `config/coupons.php` de Bubble Points.
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct( private readonly wpdb $db, private readonly string $tiers_file ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,49}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Tramos de canje, de menor a mayor. Vacío si el archivo falta o no tiene la forma esperada.
	 *
	 * @return list<array{points:int,price:int}>
	 */
	public function tiers(): array {
		if ( ! is_file( $this->tiers_file ) ) {
			return array();
		}
		$rows = ( static function ( string $file ): mixed {
			return require $file;
		} )( $this->tiers_file );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && is_int( $row['points'] ?? null ) && is_int( $row['price'] ?? null ) && $row['points'] > 0 && $row['price'] > 0 ) {
				$out[] = array(
					'points' => $row['points'],
					'price'  => $row['price'],
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => $a['points'] <=> $b['points'] );
		return $out;
	}

	/**
	 * Cupones de canje vigentes de la clienta.
	 *
	 * @param int $customer Clienta verificada.
	 * @return list<array{owner:int,amount:string,expires_at:int}>
	 */
	public function expiries( int $customer ): array {
		if ( $customer < 1 ) {
			return array();
		}
		$posts = $this->db->posts;
		$meta  = $this->db->postmeta;
		$now   = time();
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT p.ID, MAX(CASE WHEN m.meta_key='coupon_amount' THEN m.meta_value END) AS amount,
					MAX(CASE WHEN m.meta_key='date_expires' THEN m.meta_value END) AS expires,
					MAX(CASE WHEN m.meta_key='usage_count' THEN m.meta_value END) AS used
				FROM `{$posts}` p JOIN `{$meta}` m ON m.post_id=p.ID
				WHERE p.post_type='shop_coupon' AND p.post_status='publish'
				AND p.ID IN (SELECT post_id FROM `{$meta}` WHERE meta_key='_bsc_bp_user_id' AND meta_value=%s)
				GROUP BY p.ID ORDER BY p.ID DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tablas de WordPress del propio sitio.
				(string) $customer,
				self::LIMIT
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$expires = (int) ( $row['expires'] ?? 0 );
			if ( $expires > $now && 0 === (int) ( $row['used'] ?? 0 ) && is_numeric( $row['amount'] ?? null ) ) {
				$out[] = array(
					'owner'      => $customer,
					'amount'     => (string) $row['amount'],
					'expires_at' => $expires,
				);
			}
		}
		return $out;
	}
}

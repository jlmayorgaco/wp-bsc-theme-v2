<?php
/**
 * Segmento de audiencia de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use InvalidArgumentException;

/**
 * Describe a quién se dirige una campaña, sin datos de nadie: solo el tipo y sus parámetros.
 *
 * Tipos:
 *  - `bought_product`: compró el producto `product_id` en los últimos `days` días.
 *  - `bought_category`: compró algo de la categoría `category_id` en los últimos `days` días.
 *  - `lapsed`: compró alguna vez y no compra desde hace `days` días.
 *  - `points_expiring`: tiene puntos que vencen en los próximos `days` días.
 *  - `asked_not_bought`: escribió en los últimos `days` días y no compró en ese tiempo.
 *
 * El segmento solo acota quién puede ser candidato. Que se le pueda escribir lo decide siempre la autorización vigente por
 * finalidad y canal ({@see \BSC\Chat\Ports\CampaignStore::people()}) y, al salir, el motor de contacto.
 */
final readonly class Segment {
	public const BOUGHT_PRODUCT   = 'bought_product';
	public const BOUGHT_CATEGORY  = 'bought_category';
	public const LAPSED           = 'lapsed';
	public const POINTS_EXPIRING  = 'points_expiring';
	public const ASKED_NOT_BOUGHT = 'asked_not_bought';

	public const KINDS = array( self::BOUGHT_PRODUCT, self::BOUGHT_CATEGORY, self::LAPSED, self::POINTS_EXPIRING, self::ASKED_NOT_BOUGHT );

	/** Tope de días: más allá es una lista fría, no un segmento. */
	public const MAX_DAYS = 730;

	/**
	 * Construye y valida un segmento.
	 *
	 * @param string   $kind Tipo, uno de {@see self::KINDS}.
	 * @param int      $days Ventana en días (1 a {@see self::MAX_DAYS}).
	 * @param int|null $product_id Producto, solo para `bought_product`.
	 * @param int|null $category_id Categoría, solo para `bought_category`.
	 * @throws InvalidArgumentException Si los parámetros no corresponden al tipo.
	 */
	public function __construct( public string $kind, public int $days, public ?int $product_id = null, public ?int $category_id = null ) {
		if ( ! in_array( $kind, self::KINDS, true ) || $days < 1 || $days > self::MAX_DAYS ) {
			throw new InvalidArgumentException( 'invalid_segment' );
		}
		$needs_product  = self::BOUGHT_PRODUCT === $kind;
		$needs_category = self::BOUGHT_CATEGORY === $kind;
		$has_product    = null !== $product_id;
		$has_category   = null !== $category_id;
		if ( $needs_product !== $has_product || $needs_category !== $has_category
			|| ( $needs_product && $product_id < 1 ) || ( $needs_category && $category_id < 1 ) ) {
			throw new InvalidArgumentException( 'invalid_segment' );
		}
	}

	/**
	 * Lee un segmento guardado o recibido.
	 *
	 * @param array<string,mixed> $data Claves `kind`, `days` y, según el tipo, `product_id` o `category_id`.
	 * @throws InvalidArgumentException Si algo falta o sobra.
	 */
	public static function from_array( array $data ): self {
		$extra = array_diff( array_keys( $data ), array( 'kind', 'days', 'product_id', 'category_id' ) );
		if ( array() !== $extra || ! is_string( $data['kind'] ?? null ) || ! is_int( $data['days'] ?? null )
			|| ( isset( $data['product_id'] ) && ! is_int( $data['product_id'] ) ) || ( isset( $data['category_id'] ) && ! is_int( $data['category_id'] ) ) ) {
			throw new InvalidArgumentException( 'invalid_segment' );
		}
		return new self( $data['kind'], $data['days'], $data['product_id'] ?? null, $data['category_id'] ?? null );
	}

	/**
	 * Forma persistida y pública: solo parámetros.
	 *
	 * @return array<string,int|string>
	 */
	public function to_array(): array {
		$data = array(
			'kind' => $this->kind,
			'days' => $this->days,
		);
		if ( null !== $this->product_id ) {
			$data['product_id'] = $this->product_id;
		}
		if ( null !== $this->category_id ) {
			$data['category_id'] = $this->category_id;
		}
		return $data;
	}

	/**
	 * Inicio de la ventana de compra o consulta, en UTC.
	 *
	 * @param int $now Instante UTC.
	 */
	public function since( int $now ): int {
		return $now - $this->days * 86400;
	}
}

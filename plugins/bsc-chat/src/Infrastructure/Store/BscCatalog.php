<?php
/**
 * Read public offers from WooCommerce and BSC inventory.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use InvalidArgumentException;
use WC_Product;

/** Read-only adapter for exact offers and bounded catalog searches. */
final class BscCatalog implements Catalog {
	/**
	 * Read an exact public offer. Showroom stock cannot authorize web dispatch.
	 *
	 * @param int         $product_id Parent or simple product ID.
	 * @param int|null    $variation_id Exact WooCommerce variation ID.
	 * @param string|null $variant_key Exact BSC matrix key.
	 * @throws InvalidArgumentException For invalid identifiers.
	 */
	public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
		return $this->offer( $product_id, $variation_id, $variant_key, false );
	}

	/**
	 * Keep public sold-out references separate from offers eligible for purchase.
	 *
	 * @param int         $product_id Parent or simple product ID.
	 * @param int|null    $variation_id Exact variation ID.
	 * @param string|null $variant_key Exact matrix key.
	 * @param bool        $include_sold_out Include public references without warehouse stock.
	 * @throws InvalidArgumentException For invalid identifiers.
	 */
	private function offer( int $product_id, ?int $variation_id, ?string $variant_key, bool $include_sold_out ): ?ProductOffer {
		if ( $product_id < 1 || ( null !== $variation_id && $variation_id < 1 ) || ( null !== $variant_key && '' === trim( $variant_key ) ) ) {
			throw new InvalidArgumentException( 'invalid_identifier' );
		}
		if ( ! function_exists( 'wc_get_product' ) || 'COP' !== get_woocommerce_currency() ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || ! $product->is_visible() || $product->is_type( 'variation' )
			|| ( function_exists( 'get_post_field' ) && '' !== (string) get_post_field( 'post_password', $product_id ) ) ) {
			return null;
		}
		if ( ! in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog', 'search' ), true ) || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			return null;
		}
		$parent    = $product;
		$available = $parent->is_in_stock();
		$matrix    = function_exists( 'bsc_get_product_variant_matrix' ) ? bsc_get_product_variant_matrix( $product_id, true ) : array();
		$price     = '';
		$label     = $product->get_name();
		if ( $matrix ) {
			if ( null !== $variation_id || null === $variant_key ) {
				return null;
			}
			foreach ( $matrix as $row ) {
				if ( empty( $row['enabled'] ) || (string) ( $row['key'] ?? '' ) !== $variant_key ) {
					continue;
				}
				$available = $available && (int) ( $row['stock_bodega'] ?? 0 ) > 0;
				$price     = bsc_product_variant_effective_price( $row );
				$label     = trim( $label . ' ' . ( $row['color_name'] ?? '' ) . ' ' . ( $row['size_name'] ?? '' ) );
				break;
			}
			if ( ! $product->is_purchasable() || $product->is_type( 'variable' ) ) {
				return null;
			}
		} elseif ( $product->is_type( 'variable' ) ) {
			if ( null === $variation_id || null !== $variant_key ) {
				return null;
			}
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof \WC_Product_Variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $product_id
				|| 'publish' !== $variation->get_status() || ! $variation->variation_is_visible() || ! $variation->is_purchasable() ) {
				return null;
			}
			$available = $available && $variation->is_in_stock();
			$product   = $variation;
			$label     = $variation->get_name();
		} elseif ( null !== $variation_id || null !== $variant_key || ! $product->is_purchasable() ) {
				return null;
		}
		if ( $product->is_on_backorder( 1 ) || 'onbackorder' === $product->get_stock_status() ) {
			return null;
		}
		if ( ! $matrix && class_exists( 'BSC_Stock' ) && \BSC_Stock::has_dual_stock( $product->get_id() ) ) {
			$stock     = \BSC_Stock::get_stock( $product->get_id() );
			$available = $available && (int) ( $stock['bodega'] ?? 0 ) > 0;
			if ( ! in_array( $stock['envio_tipo'] ?? 'bodega', array( 'ambos', 'bodega' ), true ) ) {
				return null;
			}
		}
		if ( in_array( get_post_meta( $product_id, '_envio_tipo', true ), array( 'tienda', 'encargo' ), true ) ) {
			return null;
		}
		$price = $matrix ? $price : (string) $product->get_price();
		$money = $this->money( $price );

		$url = $parent->get_permalink();
		if ( null === $money || ( ! $available && ! $include_sold_out ) ) {
			return null;
		}
		try {
			return new ProductOffer( $product_id, $variation_id, $variant_key, 'bodega', $available, $money, $label, $url, null !== $variation_id );
		} catch ( InvalidArgumentException $error ) {
			return null;
		}
	}

	/**
	 * Search public names, SKUs and option labels. Limits scanning and returned offers.
	 *
	 * @param string $query Search text.
	 * @return list<ProductOffer>
	 * @throws InvalidArgumentException For an empty or oversized query.
	 */
	public function search( string $query ): array {
		return $this->lookup( $query, false );
	}

	/**
	 * Answer stock questions without relaxing the purchasable catalog contract.
	 *
	 * @param string $query Public reference.
	 * @return list<ProductOffer>
	 */
	public function search_with_availability( string $query ): array {
		$results = $this->lookup( $query, true );
		if ( 1 !== count( $results ) || $results[0]->available || 0 !== strcasecmp( trim( $query ), $results[0]->label ) ) {
			return $results;
		}
		$match = $results[0];
		if ( null === $match->variation_id && null === $match->variant_key ) {
			return $results;
		}
		$parent = wc_get_product( $match->product_id );
		if ( ! $parent instanceof WC_Product ) {
			return $results;
		}
		$options = null !== $match->variation_id ? $parent->get_children() : bsc_get_product_variant_matrix( $match->product_id, false );
		foreach ( array_slice( $options, 0, 40 ) as $option ) {
			$other = is_array( $option )
				? $this->find( $match->product_id, null, (string) $option['key'] )
				: $this->find( $match->product_id, (int) $option );
			if ( null !== $other && $match->label !== $other->label ) {
				$results[] = $other;
				break;
			}
		}
		return $results;
	}

	/**
	 * Resolve the bounded product search for either public information or purchase.
	 *
	 * @param string $query Public reference.
	 * @param bool   $include_sold_out Include unavailable references for display only.
	 * @return list<ProductOffer>
	 * @throws InvalidArgumentException For an empty or oversized query.
	 */
	private function lookup( string $query, bool $include_sold_out ): array {
		$query = trim( $query );
		if ( '' === $query || strlen( $query ) > 160 ) {
			throw new InvalidArgumentException( 'invalid_query' );
		}
		if ( ! function_exists( 'wc_get_product' ) || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		// Prioritize exact SKU before broader searches.
		if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
			$sku_id      = (int) wc_get_product_id_by_sku( $query );
			$sku_product = $sku_id > 0 ? wc_get_product( $sku_id ) : false;
			if ( $sku_product instanceof WC_Product ) {
				$offer = $sku_product->is_type( 'variation' )
					? $this->offer( (int) $sku_product->get_parent_id(), $sku_id, null, $include_sold_out )
					: $this->offer( $sku_id, null, null, $include_sold_out );
				if ( null !== $offer ) {
					return array( $offer );
				}
			}
		}
		return $this->offers_for( $this->candidate_ids( $query ), $query, $include_sold_out, 10 );
	}

	/** Señales verificables de la ficha pública. Nunca exponemos HTML ni texto de la descripción al modelo. */
	public function textures( ProductOffer $offer ): array {
		$product = wc_get_product( $offer->product_id );
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || ! $product->is_visible() ) {
			return array();
		}
		$copy = $product->get_short_description() . ' ' . $product->get_description();
		$copy = strtolower( remove_accents( wp_strip_all_tags( $copy ) ) );
		$copy = preg_replace( '/\s+/', ' ', $copy );
		$traits = array(
			'acuosa' => '/\b(?:(?:textura|acabado|base|consistencia|formula)\s*:?\s*(?:es |de |muy )?acuos[ao]|textura (?:tipo|de) agua)\b/',
			'ligera' => '/\b(?:textura|acabado|consistencia|formula)\s*:?\s*(?:muy |ultra ?|acuos[ao][, ]+(?:y )?)?liger[ao]\b/',
			'gel' => '/\b(?:en gel|tipo gel|textura (?:de )?gel)\b/',
			'cremosa' => '/\b(?:textura|acabado|consistencia|formula)\s*:?\s*cremos[ao]\b/',
		);
		return array_keys( array_filter( $traits, static fn( string $pattern ): bool => 1 === preg_match( $pattern, $copy ) ) );
	}

	/** Intersección de categorías públicas, incluidas sus presentaciones y sus agotados.
	 * @param list<string> $slugs
	 * @return list<ProductOffer>
	 */
	public function category_offers( array $slugs ): array {
		if ( ! $slugs || count( $slugs ) > 4 || ! function_exists( 'get_posts' ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}
		$ids = get_posts( array(
			'post_type' => 'product', 'post_status' => 'publish', 'has_password' => false,
			'fields' => 'ids', 'numberposts' => 80, 'orderby' => 'ID', 'order' => 'ASC',
			'tax_query' => array( array(
				'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => $slugs,
				'operator' => 'AND', 'include_children' => false,
			) ),
		) );
		return $this->offers_for( $ids, '', true, 100 );
	}

	/** Misma validación de bodega, precio y visibilidad para búsquedas y categorías. */
	private function offers_for( array $ids, string $query, bool $include_sold_out, int $limit ): array {
		$offers = array();
		foreach ( $ids as $candidate_id ) {
			$product = wc_get_product( $candidate_id );
			if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || ! $product->is_visible() ) {
				continue;
			}
			$id   = $product->get_id();
			$text = $product->get_name() . ' ' . $product->get_sku();
			$rows = function_exists( 'bsc_get_product_variant_matrix' ) ? bsc_get_product_variant_matrix( $id, false ) : array();
			$keys = array();
			if ( $rows ) {
				foreach ( $rows as $row ) {
					$option  = trim( ( $row['color_name'] ?? '' ) . ' ' . ( $row['size_name'] ?? '' ) );
					$matches = $this->matches( $text, $query ) || $this->matches( $option . ' ' . ( $row['key'] ?? '' ), $query );
					if ( ! empty( $row['enabled'] ) && ( $matches || $this->matches( $product->get_name() . ' ' . $option, $query ) ) ) {
						$keys[] = (string) $row['key'];
					}
				}
			} elseif ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$child = wc_get_product( $child_id );
					if ( $child instanceof WC_Product && ( $this->matches( $text, $query ) || $this->matches( $child->get_name() . ' ' . $child->get_sku(), $query ) ) ) {
						$offer = $this->offer( $id, (int) $child_id, null, $include_sold_out );
						if ( null !== $offer ) {
							$offers[] = $offer;
							if ( count( $offers ) >= $limit ) {
								return $offers;
							}
						}
					}
				}
			} elseif ( $this->matches( $text, $query ) ) {
				$keys[] = null;
			}
			foreach ( $keys as $key ) {
				$offer = $this->offer( $id, null, $key, $include_sold_out );
				if ( null !== $offer ) {
					$offers[] = $offer;
					if ( count( $offers ) >= $limit ) {
						return $offers;
					}
				}
			}
		}
		return $offers;
	}

	/**
	 * Query matching IDs before hydrating products. Never scan the first N catalog entries.
	 *
	 * @param string $query Public search term.
	 * @return list<int>
	 */
	private function candidate_ids( string $query ): array {
		$args  = array(
			'post_type'    => array( 'product', 'product_variation' ),
			'post_status'  => 'publish',
			'has_password' => false,
			'fields'       => 'ids',
			'numberposts'  => 40,
			'orderby'      => 'ID',
			'order'        => 'ASC',
		);
		$names = get_posts(
			$args + array(
				's'              => $query,
				'search_columns' => array( 'post_title' ),
			)
		);
		global $wpdb;
		$variants = $wpdb instanceof \wpdb ? $this->option_ids( $wpdb, $query ) : array();
		$ids      = array();
		foreach ( array_unique( array_merge( $names, $variants ) ) as $id ) {
			$parent = (int) wp_get_post_parent_id( $id );
			$ids[]  = $parent > 0 ? $parent : (int) $id;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Use one join for the four option sources and return only published candidate IDs.
	 *
	 * @param \wpdb  $db The current site's connection.
	 * @param string $query Public search term.
	 * @return list<int>
	 */
	private function option_ids( \wpdb $db, string $query ): array {
		if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $db->prefix ) ) {
			return array();
		}
		$sql  = $db->prepare(
			"SELECT DISTINCT p.ID FROM `{$db->prefix}posts` p
			INNER JOIN `{$db->prefix}postmeta` m ON p.ID = m.post_id
			WHERE p.post_type IN ('product', 'product_variation')
			AND p.post_status = 'publish' AND p.post_password = ''
			AND m.meta_key IN ('_sku', '_bsc_variant_matrix', '_bsc_color_variants', '_bsc_size_variants')
			AND (LOCATE(%s, m.meta_value) > 0 OR (m.meta_key <> '_sku' AND LOCATE(CONCAT(p.post_title, ' '), %s) = 1))
			ORDER BY p.ID ASC LIMIT 40",
			$query,
			$query
		);
		$rows = $db->get_results( $sql, ARRAY_A );
		return array_values( array_map( 'intval', array_column( $rows, 'ID' ) ) );
	}

	/**
	 * Match public fields only, even if a private matrix field matched a database query.
	 *
	 * @param string $text Public text.
	 * @param string $query Public search term.
	 */
	private function matches( string $text, string $query ): bool {
		return '' === $query || false !== stripos( remove_accents( $text ), remove_accents( $query ) );
	}

	/**
	 * Convert a store decimal to COP minor units without floating-point arithmetic.
	 *
	 * @param string $price Raw cart unit price.
	 */
	private function money( string $price ): ?Money {
		if ( ! preg_match( '/^(\d{1,12})(?:\.(\d{1,2})0*)?$/D', $price, $matches ) ) {
			return null;
		}
		$cents = (int) $matches[1] * 100 + (int) str_pad( $matches[2] ?? '', 2, '0' );
		return $cents > 0 ? new Money( $cents, 'COP' ) : null;
	}
}

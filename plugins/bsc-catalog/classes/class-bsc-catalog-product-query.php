<?php

class BSC_Catalog_Product_Query {
	private BSC_Catalog_Filter_Config $config;

	public function __construct( ?BSC_Catalog_Filter_Config $config = null ) {
		$this->config = $config ?: new BSC_Catalog_Filter_Config();
	}

	public function get_query( BSC_Catalog_Request_Context $context, array $overrides = array() ): WP_Query {
		return new WP_Query( $this->get_query_args( $context, $overrides ) );
	}

	public function get_query_args( BSC_Catalog_Request_Context $context, array $overrides = array() ): array {
		$base_category = $context->get_category() ?: $context->get_subgroup();

		$args = array(
			'post_type'              => 'product',
			'post_status'            => 'publish',
			'posts_per_page'         => 48,
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
			'has_password'           => false,
			'meta_query'             => array(
				// An option can cost more or less than the parent, so do not filter by its price.
				array( 'key' => '_price', 'value' => '', 'compare' => '!=' ),
			),
		);

		$sort_by_price = in_array( $context->get_orderby(), array( 'price', 'price-desc' ), true );
		$args = $this->apply_ordering( $args, $sort_by_price ? 'menu_order' : $context->get_orderby() );

		$tax_query = array();

		if ($base_category !== '') {
			$tax_query[] = array(
				'taxonomy'         => 'product_cat',
				'field'            => 'slug',
				'terms'            => array( $base_category ),
				'operator'         => 'IN',
				'include_children' => true,
			);
		}

		if ( '' !== $context->get_subcat() ) {
			$tax_query[] = array(
				'taxonomy'         => 'product_cat',
				'field'            => 'slug',
				'terms'            => array( $context->get_subcat() ),
				'include_children' => true,
			);
		}

		// A checkbox group accepts any of its values. Distinct groups still intersect.
		foreach ( $this->config->get_group_field_names( $context->get_group() ) as $field_name ) {
			$values = $context->get_selected_values( $field_name );
			if ( $values ) {
				$tax_query[] = array(
					'taxonomy'         => 'product_cat',
					'field'            => 'slug',
					'terms'            => $values,
					'operator'         => 'IN',
					'include_children' => true,
				);
			}
		}

		if (!empty( $tax_query )) {
			if (count( $tax_query ) > 1) {
				$tax_query['relation'] = 'AND';
			}

			$args['tax_query'] = $tax_query;
		}

		if (function_exists( 'bsc_apply_public_product_query_constraints' )) {
			$args = bsc_apply_public_product_query_constraints( $args );
		}

		$ids = $this->available_ids( $args, $context, $sort_by_price );
		// WordPress treats an empty post__in as unrestricted.
		$args['post__in'] = $ids ?: array( 0 );
		if ( $sort_by_price ) {
			$args['orderby'] = 'post__in';
		}
		return array_replace( $args, $overrides );
	}

	/** Return product IDs for a category before the shopper applies filters. */
	public function get_available_ids( string $category = '' ): array {
		$context = BSC_Catalog_Request_Context::from_request( array( 'category' => $category ), $this->config );
		$args    = $this->get_query_args( $context );
		return array_values( array_filter( $args['post__in'] ) );
	}

	/** Stock and price must agree with the card before counting pages. */
	private function available_ids( array $args, BSC_Catalog_Request_Context $context, bool $sort ): array {
		$check_prices = $sort || $context->has_min_price() || $context->has_max_price();
		$candidates = new WP_Query(
			array_replace(
				$args,
				array(
					'fields'                 => 'ids',
					'posts_per_page'         => -1,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			)
		);
		$prices = array();
		foreach ( array_chunk( $candidates->posts, 100 ) as $ids ) {
			if ( $check_prices ) {
				_prime_post_caches( $ids, true, true );
			} else {
				update_meta_cache( 'post', $ids );
			}
			foreach ( $ids as $id ) {
				// WooCommerce's stored status can lag the warehouse, shop or variant matrix.
				$available = function_exists( 'bsc_catalog_id_is_sellable' )
					? bsc_catalog_id_is_sellable( (int) $id )
					: ( class_exists( 'BSC_Stock' ) && BSC_Stock::has_dual_stock( $id )
						? BSC_Stock::get_total_stock( $id ) > 0
						: 'instock' === get_post_meta( $id, '_stock_status', true ) );
				if ( ! $available ) {
					continue;
				}
				if ( ! $check_prices ) {
					$prices[ $id ] = 0;
					continue;
				}
				$product = wc_get_product( $id );
				if ( ! $product instanceof WC_Product || ! $product->is_in_stock() || ( function_exists( 'bsc_catalog_product_is_sold_out' ) && bsc_catalog_product_is_sold_out( $product ) ) ) {
					continue;
				}
				$price = (float) bsc_storefront_price_amount( $product );
				if ( ( $context->has_min_price() && $price < $context->get_min_price() )
					|| ( $context->has_max_price() && $price > $context->get_max_price() ) ) {
					continue;
				}
				$prices[ $id ] = $price;
			}
		}
		if ( $sort ) {
			if ( 'price-desc' === $context->get_orderby() ) {
				arsort( $prices, SORT_NUMERIC );
			} else {
				asort( $prices, SORT_NUMERIC );
			}
		}
		return array_keys( $prices );
	}

	private function apply_ordering( array $args, string $orderby ): array {
		switch ($orderby) {
			case 'date':
				$args['orderby'] = 'date';
				$args['order']   = 'DESC';
				break;

			case 'popularity':
				$args['meta_key'] = 'total_sales';
				$args['orderby']  = 'meta_value_num';
				$args['order']    = 'DESC';
				break;

			case 'menu_order':
			default:
				$args['orderby'] = array(
					'menu_order' => 'ASC',
					'date'       => 'DESC',
					'ID'         => 'DESC',
				);
				break;
		}

		return $args;
	}
}

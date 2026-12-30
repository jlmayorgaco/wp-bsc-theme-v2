<?php
/** Preview explicit, reversible product complements without changing the cart. */
defined( 'ABSPATH' ) || exit;

/**
 * Build suggestions only from reviewed compatibility rules and currently sellable products.
 * Rules are data supplied by a future curated source; this function does not create or activate them.
 *
 * @param int[]   $source_ids       Product IDs already under consideration.
 * @param array[] $rules            Explicit source/product compatibility rules.
 * @param int[]   $existing_ids     Product and variation IDs already in the cart.
 * @param int     $limit            Maximum number of suggestions.
 * @return array{suggestions:array,excluded:array,activation_allowed:false}
 */
function bsc_build_complement_preview( array $source_ids, array $rules, array $existing_ids = array(), int $limit = 5 ): array {
	$source_ids  = array_values( array_unique( array_filter( array_map( 'absint', $source_ids ) ) ) );
	$existing_ids = array_values( array_unique( array_filter( array_map( 'absint', $existing_ids ) ) ) );
	$seen        = array_fill_keys( $source_ids, true );
	foreach ( $existing_ids as $existing_id ) {
		$seen[ $existing_id ] = true;
	}
	$suggestions = array();
	$excluded    = array();
	$limit       = max( 0, min( 20, $limit ) );

	foreach ( $rules as $rule ) {
		if ( count( $suggestions ) >= $limit ) {
			break;
		}
		if ( ! is_array( $rule ) ) {
			$excluded[] = array( 'reason' => 'invalid_rule' );
			continue;
		}
		$source_id    = absint( $rule['source_id'] ?? 0 );
		$product_id   = absint( $rule['product_id'] ?? 0 );
		$variation_id = absint( $rule['variation_id'] ?? 0 );
		$variant_key  = is_string( $rule['variant_key'] ?? null ) ? trim( $rule['variant_key'] ) : '';
		if ( ! $source_id || ! in_array( $source_id, $source_ids, true ) || ! $product_id ) {
			$excluded[] = array( 'product_id' => $product_id, 'reason' => 'source_or_product_not_in_scope' );
			continue;
		}
		if ( true !== ( $rule['approved'] ?? false ) || ! is_string( $rule['reason'] ?? null ) || '' === trim( $rule['reason'] ) || ! is_string( $rule['evidence'] ?? null ) || '' === trim( $rule['evidence'] ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'reason' => 'compatibility_requires_approval_and_evidence' );
			continue;
		}
		if ( $variation_id && '' !== $variant_key ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'reason' => 'choose_one_variant_type' );
			continue;
		}
		if ( isset( $seen[ $product_id ] ) || ( $variation_id && isset( $seen[ $variation_id ] ) ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'variation_id' => $variation_id ?: null, 'reason' => 'duplicate_or_already_in_cart' );
			continue;
		}
		$product = wc_get_product( $variation_id ?: $product_id );
		$parent  = $variation_id ? wc_get_product( $product_id ) : $product;
		if ( ! ( $product instanceof WC_Product ) || ! ( $parent instanceof WC_Product ) || ( $variation_id && ( ! ( $product instanceof WC_Product_Variation ) || $product->get_parent_id() !== $product_id ) ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'variation_id' => $variation_id ?: null, 'reason' => 'product_or_variant_missing' );
			continue;
		}
		$public = function_exists( 'bsc_product_is_publicly_listable' )
			? bsc_product_is_publicly_listable( $parent )
			: 'publish' === $parent->get_status();
		$custom_variant = null;
		if ( '' !== $variant_key ) {
			if ( ! function_exists( 'bsc_find_product_variant_matrix_row' ) || ! function_exists( 'bsc_product_variant_is_publicly_available' ) ) {
				$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'reason' => 'bsc_variant_validation_unavailable' );
				continue;
			}
			$custom_variant = bsc_find_product_variant_matrix_row( $product_id, $variant_key );
			if ( ! is_array( $custom_variant ) || ! bsc_product_variant_is_publicly_available( $custom_variant ) || ! function_exists( 'bsc_product_variant_stock_total' ) || bsc_product_variant_stock_total( $custom_variant ) < 1 ) {
				$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'variant_key' => $variant_key, 'reason' => 'custom_variant_missing_disabled_or_out_of_stock' );
				continue;
			}
		} elseif ( function_exists( 'bsc_get_product_variant_matrix' ) && bsc_get_product_variant_matrix( $product_id, true ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'reason' => 'custom_variant_requires_exact_key' );
			continue;
		}
		if ( ! $public || ! $product->is_purchasable() || ( '' === $variant_key && ! $product->is_in_stock() ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'variation_id' => $variation_id ?: null, 'reason' => 'not_public_purchasable_and_in_stock' );
			continue;
		}
		if ( ! $variation_id && $product->is_type( 'variable' ) ) {
			$excluded[] = array( 'source_id' => $source_id, 'product_id' => $product_id, 'reason' => 'variable_product_requires_exact_variant' );
			continue;
		}
		$seen[ $product_id ] = true;
		if ( $variation_id ) {
			$seen[ $variation_id ] = true;
		}
		$suggestions[] = array(
			'source_id'    => $source_id,
			'product_id'   => $product_id,
			'variation_id' => $variation_id ?: null,
			'variant_key'  => '' !== $variant_key ? $variant_key : null,
			'name'         => $product->get_name(),
			'price'        => is_array( $custom_variant ) && function_exists( 'bsc_product_variant_effective_price' ) ? bsc_product_variant_effective_price( $custom_variant ) : (string) $product->get_price(),
			'reason'       => trim( $rule['reason'] ),
			'evidence'     => trim( $rule['evidence'] ),
			'action'       => 'explicit_add_to_cart',
			'reversible'   => true,
			'price_change' => false,
			'margin_preview' => bsc_calculate_complement_margin_preview( $rule ),
		);
	}

	return array(
		'suggestions'       => $suggestions,
		'excluded'          => $excluded,
		'activation_allowed' => false,
	);
}

/** Calculate a tax-exclusive contribution preview only from supplied, complete commercial inputs. */
function bsc_calculate_complement_margin_preview( array $inputs ): array {
	$fields = array( 'gross_item_revenue_cop', 'discount_cop', 'cogs_cop', 'incremental_shipping_cop', 'minimum_contribution_rate' );
	foreach ( $fields as $field ) {
		if ( ! array_key_exists( $field, $inputs ) || ! is_numeric( $inputs[ $field ] ) || ! is_finite( (float) $inputs[ $field ] ) || (float) $inputs[ $field ] < 0 ) {
		return array( 'available' => false, 'passes_floor' => false, 'activation_allowed' => false, 'reason' => 'missing_or_invalid_commercial_input' );
		}
	}
	$gross    = (float) $inputs['gross_item_revenue_cop'];
	$discount = (float) $inputs['discount_cop'];
	$cogs     = (float) $inputs['cogs_cop'];
	$shipping = (float) $inputs['incremental_shipping_cop'];
	$floor    = (float) $inputs['minimum_contribution_rate'];
	if ( $discount > $gross || $floor > 1 ) {
		return array( 'available' => false, 'passes_floor' => false, 'activation_allowed' => false, 'reason' => 'invalid_discount_or_margin_floor' );
	}
	$net_revenue  = $gross - $discount;
	$contribution = $net_revenue - $cogs - $shipping;
	$rate         = $net_revenue > 0 ? $contribution / $net_revenue : null;

	return array(
		'available'                     => null !== $rate,
		'gross_item_revenue_cop'        => $gross,
		'discount_cop'                  => $discount,
		'net_item_revenue_ex_tax_cop'   => $net_revenue,
		'cogs_cop'                      => $cogs,
		'incremental_shipping_cop'      => $shipping,
		'contribution_cop'              => $contribution,
		'contribution_rate'             => $rate,
		'minimum_contribution_rate'     => $floor,
		'passes_floor'                  => null !== $rate && $rate >= $floor,
		'activation_allowed'            => false,
		'note'                          => 'El IVA y las devoluciones requieren validación en el pedido real; preview exento de IVA.',
	);
}

/** Validate a closed, non-personal input contract for the private CLI preview. */
function bsc_normalize_complement_preview_input( array $input ): array {
	$allowed_top = array( 'source_ids', 'existing_ids', 'rules', 'combos', 'limit' );
	if ( array_diff( array_keys( $input ), $allowed_top ) || ! isset( $input['source_ids'], $input['rules'] ) || ! is_array( $input['source_ids'] ) || ! is_array( $input['rules'] ) || ! array_is_list( $input['source_ids'] ) || ! array_is_list( $input['rules'] ) ) {
		throw new InvalidArgumentException( 'invalid_request_shape' );
	}
	if ( count( $input['source_ids'] ) > 100 || count( $input['rules'] ) > 100 ) {
		throw new InvalidArgumentException( 'request_limit_exceeded' );
	}
	$read_ids = static function ( $values, string $field ): array {
		if ( ! is_array( $values ) || ! array_is_list( $values ) || count( $values ) > 100 ) {
			throw new InvalidArgumentException( 'invalid_' . $field );
		}
		$ids = array();
		foreach ( $values as $value ) {
			if ( ! is_int( $value ) || $value < 1 ) {
				throw new InvalidArgumentException( 'invalid_' . $field );
			}
			$ids[] = $value;
		}
		return array_values( array_unique( $ids ) );
	};
	$source_ids = $read_ids( $input['source_ids'], 'source_ids' );
	if ( empty( $source_ids ) ) {
		throw new InvalidArgumentException( 'empty_source_ids' );
	}
	$existing_ids = $read_ids( $input['existing_ids'] ?? array(), 'existing_ids' );
	$reason_codes = array(
		'routine_pair'      => 'Complemento de rutina aprobado',
		'bundle_component'  => 'Componente de combo aprobado',
		'cross_sell'        => 'Complemento comercial aprobado',
	);
	$allowed_rule_keys = array( 'source_id', 'product_id', 'variation_id', 'variant_key', 'approved', 'reason_code', 'evidence_ref', 'gross_item_revenue_cop', 'discount_cop', 'cogs_cop', 'incremental_shipping_cop', 'minimum_contribution_rate' );
	$normalize_rule = static function ( $rule ) use ( $allowed_rule_keys, $reason_codes, $source_ids ): array {
		if ( ! is_array( $rule ) || array_diff( array_keys( $rule ), $allowed_rule_keys ) ) {
			throw new InvalidArgumentException( 'invalid_rule_shape' );
		}
		foreach ( array( 'source_id', 'product_id', 'approved', 'reason_code', 'evidence_ref' ) as $required ) {
			if ( ! array_key_exists( $required, $rule ) ) {
				throw new InvalidArgumentException( 'missing_rule_field' );
			}
		}
		if ( ! is_int( $rule['source_id'] ) || ! in_array( $rule['source_id'], $source_ids, true ) || ! is_int( $rule['product_id'] ) || $rule['product_id'] < 1 || true !== $rule['approved'] || ! is_string( $rule['reason_code'] ) || ! isset( $reason_codes[ $rule['reason_code'] ] ) || ! is_string( $rule['evidence_ref'] ) || ! preg_match( '/^BSC-[A-Z0-9][A-Z0-9_-]{1,32}$/D', $rule['evidence_ref'] ) ) {
			throw new InvalidArgumentException( 'invalid_or_unapproved_rule' );
		}
		$has_variation = isset( $rule['variation_id'] );
		$has_custom    = isset( $rule['variant_key'] );
		if ( $has_variation && ( ! is_int( $rule['variation_id'] ) || $rule['variation_id'] < 1 ) ) {
			throw new InvalidArgumentException( 'invalid_variation_id' );
		}
		if ( $has_custom && ( ! is_string( $rule['variant_key'] ) || ! preg_match( '/^[a-z0-9_-]{1,128}$/D', $rule['variant_key'] ) ) ) {
			throw new InvalidArgumentException( 'invalid_variant_key' );
		}
		if ( $has_variation && $has_custom ) {
			throw new InvalidArgumentException( 'multiple_variant_selectors' );
		}
		$normalized = array(
			'source_id'  => $rule['source_id'],
			'product_id' => $rule['product_id'],
			'approved'   => true,
			'reason'     => $reason_codes[ $rule['reason_code'] ],
			'evidence'   => $rule['evidence_ref'],
		);
		if ( $has_variation ) {
			$normalized['variation_id'] = $rule['variation_id'];
		}
		if ( $has_custom ) {
			$normalized['variant_key'] = $rule['variant_key'];
		}
		$economics = array( 'gross_item_revenue_cop', 'discount_cop', 'cogs_cop', 'incremental_shipping_cop', 'minimum_contribution_rate' );
		foreach ( $economics as $field ) {
			if ( array_key_exists( $field, $rule ) ) {
				if ( ! is_int( $rule[ $field ] ) && ! is_float( $rule[ $field ] ) ) {
					throw new InvalidArgumentException( 'invalid_commercial_input' );
				}
				$normalized[ $field ] = $rule[ $field ];
			}
		}
		return $normalized;
	};
	$rules = array_map( $normalize_rule, $input['rules'] );
	$combos = array();
	if ( isset( $input['combos'] ) ) {
		if ( ! is_array( $input['combos'] ) || ! array_is_list( $input['combos'] ) || count( $input['combos'] ) > 20 ) {
			throw new InvalidArgumentException( 'invalid_combos' );
		}
		foreach ( $input['combos'] as $combo ) {
			if ( ! is_array( $combo ) || array_diff( array_keys( $combo ), array( 'source_ids', 'components', 'economics', 'approved', 'reason_code', 'evidence_ref' ) ) || ! isset( $combo['source_ids'], $combo['components'], $combo['economics'], $combo['approved'], $combo['reason_code'], $combo['evidence_ref'] ) || ! is_array( $combo['components'] ) || ! array_is_list( $combo['components'] ) || ! is_array( $combo['economics'] ) || count( $combo['components'] ) < 2 || count( $combo['components'] ) > 10 ) {
				throw new InvalidArgumentException( 'invalid_combo_shape' );
			}
			if ( true !== $combo['approved'] || ! is_string( $combo['reason_code'] ) || ! isset( $reason_codes[ $combo['reason_code'] ] ) || ! is_string( $combo['evidence_ref'] ) || ! preg_match( '/^BSC-[A-Z0-9][A-Z0-9_-]{1,32}$/D', $combo['evidence_ref'] ) ) {
				throw new InvalidArgumentException( 'invalid_or_unapproved_combo' );
			}
			$combo_sources = $read_ids( $combo['source_ids'], 'combo_source_ids' );
			if ( empty( $combo_sources ) || array_diff( $combo_sources, $source_ids ) ) {
				throw new InvalidArgumentException( 'combo_source_out_of_scope' );
			}
			$components = array_map( $normalize_rule, $combo['components'] );
			foreach ( $components as $component ) {
				if ( ! in_array( $component['source_id'], $combo_sources, true ) ) {
					throw new InvalidArgumentException( 'component_source_out_of_combo_scope' );
				}
			}
			if ( array_diff( array_keys( $combo['economics'] ), array( 'gross_item_revenue_cop', 'discount_cop', 'cogs_cop', 'incremental_shipping_cop', 'minimum_contribution_rate' ) ) ) {
				throw new InvalidArgumentException( 'invalid_combo_economics' );
			}
			$economics   = array();
			foreach ( array( 'gross_item_revenue_cop', 'discount_cop', 'cogs_cop', 'incremental_shipping_cop', 'minimum_contribution_rate' ) as $field ) {
				$value = $combo['economics'][ $field ] ?? null;
				if ( ( ! is_int( $value ) && ! is_float( $value ) ) || $value < 0 || ! is_finite( (float) $value ) ) {
					throw new InvalidArgumentException( 'complete_combo_economics_required' );
				}
				$economics[ $field ] = $value;
			}
			if ( $economics['discount_cop'] > $economics['gross_item_revenue_cop'] || $economics['minimum_contribution_rate'] > 1 ) {
				throw new InvalidArgumentException( 'invalid_combo_economics' );
			}
			$combos[] = array( 'source_ids' => $combo_sources, 'components' => $components, 'economics' => $economics, 'approved' => true, 'reason' => $reason_codes[ $combo['reason_code'] ], 'evidence' => $combo['evidence_ref'] );
		}
	}
	$limit = $input['limit'] ?? 5;
	if ( ! is_int( $limit ) || $limit < 0 || $limit > 20 ) {
		throw new InvalidArgumentException( 'invalid_limit' );
	}
	return array( 'source_ids' => $source_ids, 'existing_ids' => $existing_ids, 'rules' => $rules, 'combos' => $combos, 'limit' => $limit );
}

/**
 * Preview a bundle only when every component has an explicit reviewed pair rule and supplied margin inputs.
 * No discount or cart line is written by this function.
 *
 * @param array[] $combos       Each entry: source_ids, components, economics.
 * @param int[]   $existing_ids IDs already in the cart.
 * @param int     $limit        Maximum number of complete combos.
 */
function bsc_build_combo_preview( array $combos, array $existing_ids = array(), int $limit = 5 ): array {
	$previews = array();
	$excluded = array();
	$limit    = max( 0, min( 10, $limit ) );
	foreach ( $combos as $combo ) {
		if ( count( $previews ) >= $limit ) {
			break;
		}
		if ( ! is_array( $combo ) || empty( $combo['source_ids'] ) || empty( $combo['components'] ) || ! is_array( $combo['source_ids'] ) || ! is_array( $combo['components'] ) ) {
			$excluded[] = array( 'reason' => 'invalid_combo_definition' );
			continue;
		}
		if ( true !== ( $combo['approved'] ?? false ) || ! is_string( $combo['reason'] ?? null ) || '' === trim( $combo['reason'] ) || ! is_string( $combo['evidence'] ?? null ) || '' === trim( $combo['evidence'] ) ) {
			$excluded[] = array( 'reason' => 'combo_requires_approval_and_evidence' );
			continue;
		}
		$component_preview = bsc_build_complement_preview( $combo['source_ids'], $combo['components'], $existing_ids, count( $combo['components'] ) );
		if ( count( $component_preview['suggestions'] ) !== count( $combo['components'] ) ) {
			$excluded[] = array( 'reason' => 'component_unavailable_or_not_approved', 'component_exclusions' => $component_preview['excluded'] );
			continue;
		}
		$economics = bsc_calculate_complement_margin_preview( is_array( $combo['economics'] ?? null ) ? $combo['economics'] : array() );
		if ( empty( $economics['available'] ) || empty( $economics['passes_floor'] ) ) {
			$excluded[] = array( 'reason' => 'complete_cost_and_margin_floor_required', 'margin_preview' => $economics );
			continue;
		}
		$previews[] = array(
			'reason'                 => trim( $combo['reason'] ),
			'evidence'               => trim( $combo['evidence'] ),
			'components'             => $component_preview['suggestions'],
			'margin_preview'         => $economics,
			'action'                 => 'explicit_add_components',
			'reversible'             => true,
			'discount_activation'    => false,
			'recommendation_active'  => false,
		);
	}
	return array( 'combos' => $previews, 'excluded' => $excluded, 'activation_allowed' => false );
}

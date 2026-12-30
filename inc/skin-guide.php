<?php
/**
 * WEB-13: optional guide to choose products by skin type, need and budget.
 *
 * Answers travel only in the query string. Nothing is stored, logged or sent
 * to analytics. Off until BSC > Configuracion enables it.
 */
defined( 'ABSPATH' ) || exit;

const BSC_SKIN_GUIDE_MAX_RESULTS = 12;

function bsc_skin_guide_enabled(): bool {
	return (bool) get_option( 'bsc_skin_guide_enabled', 0 );
}

/**
 * Answer -> catalog terms that already exist in the store. Pending editorial review (see PR).
 *
 * @return array{piel: array, necesidad: array, tope: int[]}
 */
function bsc_skin_guide_map(): array {
	$map = array(
		'piel'      => array(
			'grasa'    => array( 'label' => 'Piel grasa', 'terms' => array( 'sk-tipo-piel-grasa' ) ),
			'seca'     => array( 'label' => 'Piel seca', 'terms' => array( 'sk-tipo-piel-seca' ) ),
			'mixta'    => array( 'label' => 'Piel mixta', 'terms' => array( 'sk-tipo-piel-mixta' ) ),
			'normal'   => array( 'label' => 'Piel normal', 'terms' => array( 'sk-tipo-piel-normal' ) ),
			// The catalog has no sensitive-skin type: it is matched through the "Rojez" need.
			'sensible' => array( 'label' => 'Piel sensible', 'terms' => array( 'sk-necesidad-rojez' ) ),
		),
		'necesidad' => array(
			'hidratacion' => array( 'label' => 'Hidratación', 'terms' => array( 'sk-necesidad-resequedad' ) ),
			'manchas'     => array( 'label' => 'Manchas', 'terms' => array( 'sk-necesidad-machas' ) ),
			'acne'        => array( 'label' => 'Acné y poros', 'terms' => array( 'sk-necesidad-acne', 'sk-necesidad-puntos-negros' ) ),
			'barrera'     => array( 'label' => 'Barrera de la piel', 'terms' => array( 'sk-ingredient-ceramidas' ) ),
			'solar'       => array( 'label' => 'Protección solar', 'terms' => array( 'sk-rutina-s10-protectores-solares-crema' ) ),
		),
		'tope'      => array( 50000, 80000, 120000, 200000 ),
	);
	return apply_filters( 'bsc_skin_guide_map', $map );
}

/** Read and whitelist answers from a request array. Unknown values are dropped. */
function bsc_skin_guide_answers( array $source ): array {
	$map = bsc_skin_guide_map();
	$out = array( 'piel' => '', 'necesidad' => '', 'tope' => 0 );
	foreach ( array( 'piel' => 'bsc_piel', 'necesidad' => 'bsc_necesidad' ) as $key => $param ) {
		$value = isset( $source[ $param ] ) && is_scalar( $source[ $param ] ) ? sanitize_key( (string) $source[ $param ] ) : '';
		$out[ $key ] = isset( $map[ $key ][ $value ] ) ? $value : '';
	}
	$budget = isset( $source['bsc_tope'] ) && is_scalar( $source['bsc_tope'] ) ? (int) $source['bsc_tope'] : 0;
	$out['tope'] = in_array( $budget, $map['tope'], true ) ? $budget : 0;
	return $out;
}

function bsc_skin_guide_has_answers( array $answers ): bool {
	return '' !== $answers['piel'] || '' !== $answers['necesidad'] || $answers['tope'] > 0;
}

/** Term ids for slugs that exist, or an empty array. */
function bsc_skin_guide_term_ids( array $slugs ): array {
	$ids = array();
	foreach ( $slugs as $slug ) {
		$term = get_term_by( 'slug', $slug, 'product_cat' );
		if ( $term instanceof WP_Term ) {
			$ids[] = (int) $term->term_id;
		}
	}
	return $ids;
}

/**
 * Sellable products for the answers. Stock is read from _stock_status meta, not from the visibility term.
 *
 * @return array{products: WC_Product[], reasons: array<int,string[]>, unmapped: bool}
 */
function bsc_skin_guide_match( array $answers ): array {
	$result = array( 'products' => array(), 'reasons' => array(), 'unmapped' => false );
	if ( ! bsc_skin_guide_has_answers( $answers ) || ! function_exists( 'wc_get_product' ) ) {
		return $result;
	}
	$map       = bsc_skin_guide_map();
	$tax_query = array( 'relation' => 'AND' );
	$criteria  = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' === $answers[ $key ] ) {
			continue;
		}
		$ids = bsc_skin_guide_term_ids( $map[ $key ][ $answers[ $key ] ]['terms'] );
		if ( ! $ids ) {
			$result['unmapped'] = true;
			return $result;
		}
		$tax_query[] = array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $ids, 'include_children' => false );
		$criteria[ $key ] = $ids;
	}
	// Only a budget: nothing to match against. Ask for a type or need first.
	if ( ! $criteria ) {
		return $result;
	}
	$ids = get_posts( array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => 200,
		'no_found_rows'  => true,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'tax_query'      => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		'meta_query'     => array( array( 'key' => '_stock_status', 'value' => 'instock' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	) );
	$found = array();
	foreach ( $ids as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product || ! $product->is_type( array( 'simple', 'variable' ) )
			|| ! bsc_product_is_publicly_listable( $product ) || ! $product->is_purchasable()
			|| 'instock' !== $product->get_stock_status() || $product->get_meta( '_bsc_workshop_id', true )
			|| '' !== (string) get_post_field( 'post_password', $id, 'raw' ) ) {
			continue;
		}
		$lowest = bsc_get_product_lowest_available_price( $product );
		$price  = (float) ( $lowest['price'] ?? $product->get_price() );
		if ( $price <= 0 || ( $answers['tope'] > 0 && $price > $answers['tope'] ) ) {
			continue;
		}
		$found[] = array( 'product' => $product, 'price' => $price );
	}
	usort( $found, static fn( $a, $b ) => $a['price'] <=> $b['price'] );
	foreach ( array_slice( $found, 0, BSC_SKIN_GUIDE_MAX_RESULTS ) as $row ) {
		$result['products'][] = $row['product'];
		$result['reasons'][ $row['product']->get_id() ] = bsc_skin_guide_reasons( $row['product'], $answers );
	}
	return $result;
}

/** Why it fits: the store categories the product really has for each answer. */
function bsc_skin_guide_reasons( WC_Product $product, array $answers ): array {
	$map   = bsc_skin_guide_map();
	$names = array();
	foreach ( get_the_terms( $product->get_id(), 'product_cat' ) ?: array() as $term ) {
		$names[ $term->slug ] = $term->name;
	}
	$reasons = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' === $answers[ $key ] ) {
			continue;
		}
		$hit = array_values( array_intersect_key( $names, array_flip( $map[ $key ][ $answers[ $key ] ]['terms'] ) ) );
		if ( $hit ) {
			$reasons[] = $hit[0] . ' (' . $map[ $key ][ $answers[ $key ] ]['label'] . ')';
		}
	}
	return $reasons;
}

function bsc_skin_guide_stock_text( WC_Product $product ): string {
	$qty       = $product->managing_stock() ? (int) $product->get_stock_quantity() : 0;
	$threshold = (int) get_option( 'bsc_stock_hint_threshold', 3 );
	return ( $qty > 0 && $qty <= $threshold ) ? sprintf( 'Quedan %d', $qty ) : 'Disponible';
}

function bsc_skin_guide_whatsapp_url( array $answers ): string {
	$map   = bsc_skin_guide_map();
	$parts = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' !== $answers[ $key ] ) {
			$parts[] = $map[ $key ][ $answers[ $key ] ]['label'];
		}
	}
	$text = '¡Hola Bubble Skin Care! Quiero que me ayuden a elegir productos';
	if ( $parts ) {
		$text .= ' (' . implode( ', ', $parts ) . ')';
	}
	if ( $answers['tope'] > 0 ) {
		$text .= ' con un presupuesto de hasta $' . number_format( $answers['tope'], 0, ',', '.' );
	}
	return 'https://api.whatsapp.com/send?phone=' . bsc_get_whatsapp_number() . '&text=' . rawurlencode( $text . '.' );
}

function bsc_skin_guide_render( array $source = array() ): string {
	if ( ! bsc_skin_guide_enabled() ) {
		return '';
	}
	$answers = bsc_skin_guide_answers( $source ?: $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, whitelisted.
	$map     = bsc_skin_guide_map();
	$match   = bsc_skin_guide_match( $answers );
	$base    = get_permalink() ?: home_url( '/' );
	$ready   = bsc_skin_guide_has_answers( $answers );
	$shop    = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
	ob_start();
	?>
	<section class="bsc-skin-guide" aria-labelledby="bsc-skin-guide-title">
		<h2 class="bsc-skin-guide__title" id="bsc-skin-guide-title">Encuentra tu rutina</h2>
		<p class="bsc-skin-guide__intro">Cuéntanos qué buscas y te mostramos productos disponibles. No guardamos tus respuestas y no necesitas cuenta. Es una orientación, no un diagnóstico.</p>
		<form class="bsc-skin-guide__form" method="get" action="<?php echo esc_url( $base ); ?>">
			<label>Mi piel
				<select name="bsc_piel">
					<option value="">Sin elegir</option>
					<?php foreach ( $map['piel'] as $value => $row ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $answers['piel'], $value ); ?>><?php echo esc_html( $row['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>Lo que busco
				<select name="bsc_necesidad">
					<option value="">Sin elegir</option>
					<?php foreach ( $map['necesidad'] as $value => $row ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $answers['necesidad'], $value ); ?>><?php echo esc_html( $row['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>Presupuesto por producto
				<select name="bsc_tope">
					<option value="0">Sin tope</option>
					<?php foreach ( $map['tope'] as $cap ) : ?>
						<option value="<?php echo (int) $cap; ?>" <?php selected( $answers['tope'], $cap ); ?>>Hasta $<?php echo esc_html( number_format( $cap, 0, ',', '.' ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<div class="bsc-skin-guide__actions">
				<button type="submit" class="bsc-skin-guide__submit">Ver opciones</button>
				<?php if ( $ready ) : ?>
					<a class="bsc-skin-guide__clear" href="<?php echo esc_url( $base ); ?>">Borrar respuestas</a>
				<?php endif; ?>
			</div>
		</form>
		<?php if ( $ready ) : ?>
			<div class="bsc-skin-guide__results" aria-live="polite">
			<?php if ( $match['products'] ) : ?>
				<ul class="bsc-skin-guide__list">
				<?php
				$items = array();
				foreach ( $match['products'] as $index => $product ) :
					$item = bsc_ga4_get_product_item( $product, 1, $index );
					$item['price'] = (float) bsc_storefront_price_amount( $product );
					$items[] = $item;
					?>
					<li class="bsc-skin-guide__item">
						<a data-bsc-guide-item="<?php echo esc_attr( $item['item_id'] ); ?>" href="<?php echo esc_url( $product->get_permalink() ); ?>"><?php echo esc_html( $product->get_name() ); ?></a>
						<span class="bsc-skin-guide__price"><?php echo wp_kses_post( bsc_get_product_available_price_html( $product ) ); ?></span>
						<span class="bsc-skin-guide__stock"><?php echo esc_html( bsc_skin_guide_stock_text( $product ) ); ?><?php echo $product->is_type( 'variable' ) ? ' · varias presentaciones' : ''; ?></span>
						<?php if ( $match['reasons'][ $product->get_id() ] ) : ?>
							<span class="bsc-skin-guide__why">Por qué encaja: está en <?php echo esc_html( implode( ' y ', $match['reasons'][ $product->get_id() ] ) ); ?>.</span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
				</ul>
				<?php
				echo bsc_ga4_json_tag( 'bsc-ga4-guide', array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON escaped by bsc_ga4_json_tag.
					'item_list_id'   => 'skin_guide',
					'item_list_name' => 'Guía de piel',
					'currency'       => get_woocommerce_currency(),
					'items'          => $items,
				) );
				?>
			<?php else : ?>
				<div class="bsc-skin-guide__empty">
					<p><?php echo ( '' !== $answers['piel'] || '' !== $answers['necesidad'] )
						? 'No encontramos productos disponibles con esa combinación.'
						: 'Elige tu tipo de piel o lo que buscas para ver opciones.'; ?></p>
					<?php if ( '' !== $answers['piel'] || '' !== $answers['necesidad'] ) : ?>
						<p>Puedes ampliar el presupuesto, quitar una respuesta, explorar la tienda o pedirnos ayuda.</p>
						<div class="bsc-skin-guide__actions">
							<a class="bsc-skin-guide__browse" href="<?php echo esc_url( $shop ); ?>">Explorar la tienda</a>
							<a class="bsc-skin-guide__whatsapp" href="<?php echo esc_url( bsc_skin_guide_whatsapp_url( $answers ) ); ?>" target="_blank" rel="noopener noreferrer nofollow">Pedir asesoría por WhatsApp</a>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			</div>
		<?php endif; ?>
		<p class="bsc-skin-guide__note">Si tienes una condición de la piel o dudas médicas, consulta primero con un profesional de la salud.</p>
	</section>
	<?php
	return (string) ob_get_clean();
}

add_shortcode( 'bsc_guia_piel', static fn(): string => bsc_skin_guide_render() );

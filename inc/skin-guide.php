<?php
/**
 * WEB-13: optional guide to choose products by skin type, need and (optional) budget.
 *
 * Answers travel only in the query string. Nothing is stored, logged or sent
 * to analytics. Off until BSC > Configuracion enables it.
 * All answer -> catalog rules and budget caps live in inc/skin-guide-rules.php.
 */
defined( 'ABSPATH' ) || exit;

function bsc_skin_guide_enabled(): bool {
	return (bool) get_option( 'bsc_skin_guide_enabled', 0 );
}

/**
 * Rules from inc/skin-guide-rules.php, filterable with `bsc_skin_guide_rules`.
 *
 * @return array{piel: array, necesidad: array, topes: int[], holgura_pct: int, max_resultados: int, max_holgura: int}
 */
function bsc_skin_guide_rules(): array {
	static $base = null;
	if ( null === $base ) {
		$loaded = require __DIR__ . '/skin-guide-rules.php';
		$base   = is_array( $loaded ) ? $loaded : array();
	}
	$rules = apply_filters( 'bsc_skin_guide_rules', $base );
	$rules = is_array( $rules ) ? $rules : array();
	return $rules + array( 'piel' => array(), 'necesidad' => array(), 'topes' => array(), 'holgura_pct' => 0, 'max_resultados' => 12, 'max_holgura' => 4 );
}

/** Read and whitelist answers from a request array. Unknown values are dropped. */
function bsc_skin_guide_answers( array $source ): array {
	$rules = bsc_skin_guide_rules();
	$out   = array( 'piel' => '', 'necesidad' => '', 'tope' => 0 );
	foreach ( array( 'piel' => 'bsc_piel', 'necesidad' => 'bsc_necesidad' ) as $key => $param ) {
		$value = isset( $source[ $param ] ) && is_scalar( $source[ $param ] ) ? sanitize_key( (string) $source[ $param ] ) : '';
		$out[ $key ] = isset( $rules[ $key ][ $value ] ) ? $value : '';
	}
	$budget = isset( $source['bsc_tope'] ) && is_scalar( $source['bsc_tope'] ) ? (int) $source['bsc_tope'] : 0;
	$out['tope'] = in_array( $budget, array_map( 'intval', $rules['topes'] ), true ) ? $budget : 0;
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
 * Sellable products in any of the given categories, keyed by id. Stock is read from _stock_status meta.
 *
 * @return array<int, array{product: WC_Product, price: float, sales: int}>
 */
function bsc_skin_guide_pool( array $term_ids ): array {
	$ids = get_posts( array(
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => 300,
		'no_found_rows'  => true,
		'orderby'        => 'title',
		'order'          => 'ASC',
		'tax_query'      => array( array( 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $term_ids, 'include_children' => false ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		'meta_query'     => array( array( 'key' => '_stock_status', 'value' => 'instock' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	) );
	$pool = array();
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
		if ( $price <= 0 ) {
			continue;
		}
		$pool[ (int) $id ] = array( 'product' => $product, 'price' => $price, 'sales' => (int) $product->get_total_sales() );
	}
	return $pool;
}

/** Conversion order: in stock (always, pool is instock), best fit, popularity (total_sales), then lower price. */
function bsc_skin_guide_sort( array $rows ): array {
	usort( $rows, static fn( $a, $b ) => array( $b['fit'], $b['sales'], $a['price'] ) <=> array( $a['fit'], $a['sales'], $b['price'] ) );
	return $rows;
}

/**
 * Sellable products for the answers.
 *
 * Search stages, first one with anything wins: all answers with budget, relax the need,
 * relax the skin type, then relax the budget. `relaxed` tells what was relaxed.
 *
 * @return array{products: WC_Product[], stretch: WC_Product[], reasons: array<int,string[]>, unmapped: bool, relaxed: string}
 */
function bsc_skin_guide_match( array $answers ): array {
	$result = array( 'products' => array(), 'stretch' => array(), 'reasons' => array(), 'unmapped' => false, 'relaxed' => '' );
	if ( ! bsc_skin_guide_has_answers( $answers ) || ! function_exists( 'wc_get_product' ) ) {
		return $result;
	}
	$rules = bsc_skin_guide_rules();
	$pools = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' === $answers[ $key ] ) {
			continue;
		}
		$ids = bsc_skin_guide_term_ids( $rules[ $key ][ $answers[ $key ] ]['terms'] ?? array() );
		if ( $ids ) {
			$pools[ $key ] = bsc_skin_guide_pool( $ids );
		}
	}
	// Only a budget, or every answered criterion points to a missing category: nothing to match against.
	if ( ! $pools ) {
		$result['unmapped'] = '' !== $answers['piel'] || '' !== $answers['necesidad'];
		return $result;
	}
	$answered = array_values( array_filter( array( 'piel', 'necesidad' ), static fn( $k ) => '' !== $answers[ $k ] ) );
	$rows     = array();
	foreach ( $pools as $key => $pool ) {
		foreach ( $pool as $id => $row ) {
			$rows[ $id ] = ( $rows[ $id ] ?? $row + array( 'fit' => 0, 'hits' => array() ) );
			$rows[ $id ]['fit']++;
			$rows[ $id ]['hits'][] = $key;
		}
	}
	// Stages: [required criteria, keep budget?, relaxed label].
	$stages = array( array( array_keys( $pools ), true, (string) ( array_values( array_diff( $answered, array_keys( $pools ) ) )[0] ?? '' ) ) );
	if ( count( $pools ) > 1 ) {
		$stages[] = array( array( 'piel' ), true, 'necesidad' );
		$stages[] = array( array( 'necesidad' ), true, 'piel' );
	}
	if ( $answers['tope'] > 0 ) {
		$stages[] = array( array_keys( $pools ), false, 'presupuesto' );
		if ( count( $pools ) > 1 ) {
			$stages[] = array( array( 'piel' ), false, 'necesidad y presupuesto' );
			$stages[] = array( array( 'necesidad' ), false, 'piel y presupuesto' );
		}
	}
	$cap     = (float) $answers['tope'];
	$stretch = $cap * ( 1 + max( 0, (int) $rules['holgura_pct'] ) / 100 );
	foreach ( $stages as list( $need, $keep_budget, $label ) ) {
		$fit = array_filter( $rows, static fn( $r ) => ! array_diff( $need, $r['hits'] ) );
		if ( ! $fit ) {
			continue;
		}
		$main = $extra = array();
		foreach ( $fit as $r ) {
			if ( ! $keep_budget || $cap <= 0 || $r['price'] <= $cap ) {
				$main[] = $r;
			} elseif ( $r['price'] <= $stretch ) {
				$extra[] = $r;
			}
		}
		if ( ! $main && ! $extra ) {
			continue;
		}
		foreach ( array( 'products' => array( $main, (int) $rules['max_resultados'] ), 'stretch' => array( $extra, (int) $rules['max_holgura'] ) ) as $slot => $cfg ) {
			foreach ( array_slice( bsc_skin_guide_sort( $cfg[0] ), 0, max( 0, $cfg[1] ) ) as $r ) {
				$result[ $slot ][] = $r['product'];
				$result['reasons'][ $r['product']->get_id() ] = bsc_skin_guide_reasons( $r['product'], $answers );
			}
		}
		$result['relaxed'] = $label;
		return $result;
	}
	return $result;
}

/** Why it fits: the store categories the product really has for each answer. */
function bsc_skin_guide_reasons( WC_Product $product, array $answers ): array {
	$rules = bsc_skin_guide_rules();
	$names = array();
	foreach ( get_the_terms( $product->get_id(), 'product_cat' ) ?: array() as $term ) {
		$names[ $term->slug ] = $term->name;
	}
	$reasons = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' === $answers[ $key ] ) {
			continue;
		}
		$hit = array_values( array_intersect_key( $names, array_flip( $rules[ $key ][ $answers[ $key ] ]['terms'] ) ) );
		if ( $hit ) {
			$reasons[] = $hit[0] . ' (' . $rules[ $key ][ $answers[ $key ] ]['label'] . ')';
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
	$rules = bsc_skin_guide_rules();
	$parts = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' !== $answers[ $key ] ) {
			$parts[] = $rules[ $key ][ $answers[ $key ] ]['label'];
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

/** One result list. Appends analytics items to $items and returns the markup. */
function bsc_skin_guide_list_html( array $products, array $reasons, array &$items ): string {
	ob_start();
	echo '<ul class="bsc-skin-guide__list">';
	foreach ( $products as $product ) {
		$item          = bsc_ga4_get_product_item( $product, 1, count( $items ) );
		$item['price'] = (float) bsc_storefront_price_amount( $product );
		$items[]       = $item;
		?>
		<li class="bsc-skin-guide__item">
			<a data-bsc-guide-item="<?php echo esc_attr( $item['item_id'] ); ?>" href="<?php echo esc_url( add_query_arg( 'bsc_list', 'skin_guide', $product->get_permalink() ) ); ?>" referrerpolicy="no-referrer"><?php echo esc_html( $product->get_name() ); ?></a>
			<span class="bsc-skin-guide__price"><?php echo wp_kses_post( bsc_get_product_available_price_html( $product ) ); ?></span>
			<span class="bsc-skin-guide__stock"><?php echo esc_html( bsc_skin_guide_stock_text( $product ) ); ?><?php echo $product->is_type( 'variable' ) ? ' · varias presentaciones' : ''; ?></span>
			<?php if ( ! empty( $reasons[ $product->get_id() ] ) ) : ?>
				<span class="bsc-skin-guide__why">Por qué encaja: está en <?php echo esc_html( implode( ' y ', $reasons[ $product->get_id() ] ) ); ?>.</span>
			<?php endif; ?>
		</li>
		<?php
	}
	echo '</ul>';
	return (string) ob_get_clean();
}

/** Guide URL with exactly these answers; empty answers leave no parameter behind. */
function bsc_skin_guide_url( array $answers, string $base ): string {
	$args = array_filter( array(
		'bsc_piel'      => $answers['piel'],
		'bsc_necesidad' => $answers['necesidad'],
		'bsc_tope'      => $answers['tope'] > 0 ? (string) (int) $answers['tope'] : '',
	), 'strlen' );
	return $args ? add_query_arg( $args, $base ) : $base;
}

/** Current answers, each with a link that removes only that answer. */
function bsc_skin_guide_answers_html( array $answers, string $base ): string {
	$rules = bsc_skin_guide_rules();
	$chips = array();
	foreach ( array( 'piel', 'necesidad' ) as $key ) {
		if ( '' !== $answers[ $key ] ) {
			$chips[ $key ] = (string) $rules[ $key ][ $answers[ $key ] ]['label'];
		}
	}
	if ( $answers['tope'] > 0 ) {
		$chips['tope'] = 'Hasta $' . number_format( (float) $answers['tope'], 0, ',', '.' );
	}
	if ( ! $chips ) {
		return '';
	}
	$html = '<div class="bsc-skin-guide__answers"><p class="bsc-skin-guide__answers-title" id="bsc-skin-guide-answers">Tus respuestas (puedes cambiarlas arriba o quitarlas):</p><ul class="bsc-skin-guide__chips" aria-labelledby="bsc-skin-guide-answers">';
	foreach ( $chips as $key => $label ) {
		$without = array( $key => 'tope' === $key ? 0 : '' ) + $answers;
		$html   .= '<li class="bsc-skin-guide__chip">' . esc_html( $label )
			. ' <a class="bsc-skin-guide__remove" data-bsc-guide-remove="' . esc_attr( $key ) . '" href="' . esc_url( bsc_skin_guide_url( $without, $base ) ) . '" aria-label="' . esc_attr( 'Quitar respuesta: ' . $label ) . '">Quitar</a></li>';
	}
	return $html . '</ul></div>';
}

function bsc_skin_guide_render( array $source = array() ): string {
	if ( ! bsc_skin_guide_enabled() ) {
		return '';
	}
	$answers = bsc_skin_guide_answers( $source ?: $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, whitelisted.
	$rules   = bsc_skin_guide_rules();
	$match   = bsc_skin_guide_match( $answers );
	$base    = get_permalink() ?: home_url( '/' );
	$ready   = bsc_skin_guide_has_answers( $answers );
	$shop    = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
	$has_any = $match['products'] || $match['stretch'];
	$money   = static fn( $n ): string => '$' . number_format( (float) $n, 0, ',', '.' );
	ob_start();
	?>
	<section class="bsc-skin-guide" aria-labelledby="bsc-skin-guide-title">
		<h2 class="bsc-skin-guide__title" id="bsc-skin-guide-title">Encuentra tu rutina</h2>
		<p class="bsc-skin-guide__intro">Cuéntanos qué buscas y te mostramos productos disponibles. No guardamos tus respuestas y no necesitas cuenta. Es una orientación, no un diagnóstico.</p>
		<form class="bsc-skin-guide__form" method="get" action="<?php echo esc_url( $base ); ?>">
			<label>Mi piel
				<select name="bsc_piel">
					<option value="">Sin elegir</option>
					<?php foreach ( $rules['piel'] as $value => $row ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $answers['piel'], $value ); ?>><?php echo esc_html( $row['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>Lo que busco
				<select name="bsc_necesidad">
					<option value="">Sin elegir</option>
					<?php foreach ( $rules['necesidad'] as $value => $row ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $answers['necesidad'], $value ); ?>><?php echo esc_html( $row['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<details class="bsc-skin-guide__budget"<?php echo $answers['tope'] > 0 ? ' open' : ''; ?>>
				<summary>Opcional: ponerle un tope a mi presupuesto</summary>
				<label>Presupuesto por producto
					<select name="bsc_tope">
						<option value="0">Sin tope</option>
						<?php foreach ( $rules['topes'] as $cap ) : ?>
							<option value="<?php echo (int) $cap; ?>" <?php selected( $answers['tope'], (int) $cap ); ?>>Hasta <?php echo esc_html( $money( $cap ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</details>
			<div class="bsc-skin-guide__actions">
				<button type="submit" class="bsc-skin-guide__submit">Ver opciones</button>
				<?php if ( $ready ) : ?>
					<a class="bsc-skin-guide__clear" href="<?php echo esc_url( $base ); ?>">Borrar respuestas</a>
				<?php endif; ?>
			</div>
		</form>
		<?php if ( $ready ) : ?>
			<?php echo bsc_skin_guide_answers_html( $answers, $base ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside. ?>
			<div class="bsc-skin-guide__results" aria-live="polite">
			<?php if ( $has_any ) : ?>
				<?php
				$items = array();
				if ( $match['relaxed'] ) {
					$notes = array(
						'necesidad'              => 'No hay productos disponibles con las dos respuestas; estos son los más cercanos según tu tipo de piel.',
						'piel'                   => 'No hay productos disponibles con las dos respuestas; estos son los más cercanos según lo que buscas.',
						'presupuesto'            => 'No encontramos opciones dentro de ese presupuesto; estas son las más cercanas.',
						'necesidad y presupuesto' => 'No encontramos opciones con esa combinación; estas son las más cercanas según tu tipo de piel.',
						'piel y presupuesto'     => 'No encontramos opciones con esa combinación; estas son las más cercanas según lo que buscas.',
					);
					echo '<p class="bsc-skin-guide__relaxed">' . esc_html( $notes[ $match['relaxed'] ] ?? '' ) . '</p>';
				}
				if ( $match['products'] ) {
					echo bsc_skin_guide_list_html( $match['products'], $match['reasons'], $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
				}
				if ( $match['stretch'] ) :
					?>
					<h3 class="bsc-skin-guide__stretch-title">Si puedes estirarte un poco</h3>
					<p class="bsc-skin-guide__stretch-intro">Un poquito por encima de <?php echo esc_html( $money( $answers['tope'] ) ); ?>, por si alguno te convence más.</p>
					<?php
					echo bsc_skin_guide_list_html( $match['stretch'], $match['reasons'], $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
				endif;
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
						<p>Puedes quitar una respuesta, explorar la tienda o pedirnos ayuda.</p>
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

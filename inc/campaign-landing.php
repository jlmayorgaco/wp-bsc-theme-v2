<?php
/**
 * BSC-20: páginas de entrada para campañas (Instagram y otros canales).
 *
 * Una página de WordPress con la plantilla «Entrada de campaña» se configura en su propia caja:
 * productos o categoría, un cupón existente opcional y una ventana de inicio y fin (hora de Bogotá).
 *
 * Reglas:
 * - Precios, stock y descuentos salen siempre de WooCommerce. La página nunca escribe un precio
 *   ni un porcentaje propio: el cupón se describe con su tipo y valor guardados.
 * - Un producto agotado se reemplaza por sus alternativas revisadas o por productos disponibles
 *   de la categoría. Si no queda nada se ofrece la tienda: la página nunca queda vacía.
 * - Fuera de la ventana la página muestra un estado claro o redirige (302) a la categoría o a la
 *   tienda conservando solo los parámetros de campaña permitidos.
 * - No se indexa ni entra al mapa del sitio (ver bsc_seo_should_noindex()).
 * - No guarda datos de visitantes. La atribución sigue siendo la de WooCommerce con permiso.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_CAMPAIGN_LANDING_TEMPLATE  = 'page-campaign-landing.php';
const BSC_CAMPAIGN_LANDING_MAX_ITEMS = 8;
const BSC_CL_PRODUCTS_META           = '_bsc_cl_products';
const BSC_CL_CATEGORY_META           = '_bsc_cl_category';
const BSC_CL_COUPON_META             = '_bsc_cl_coupon';
const BSC_CL_STARTS_META             = '_bsc_cl_starts_at';
const BSC_CL_ENDS_META               = '_bsc_cl_ends_at';
const BSC_CL_ENDED_ACTION_META       = '_bsc_cl_ended_action';
const BSC_CL_ENDED_TEXT_META         = '_bsc_cl_ended_text';

/** Parámetros de campaña que se conservan al redirigir. Nunca otros. */
function bsc_campaign_landing_attribution_keys(): array {
	return array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'utm_id' );
}

function bsc_campaign_landing_is_page( $post = null ): bool {
	$post = get_post( $post );
	return $post instanceof WP_Post && 'page' === $post->post_type && BSC_CAMPAIGN_LANDING_TEMPLATE === get_page_template_slug( $post );
}

/** La consulta actual es una entrada de campaña. */
function bsc_campaign_landing_is_current(): bool {
	return ! is_admin() && is_page() && bsc_campaign_landing_is_page( get_queried_object_id() );
}

/**
 * @return array{products:int[],category:int,coupon:int,starts:int,ends:int,ended_action:string,ended_text:string}
 */
function bsc_campaign_landing_config( int $page_id ): array {
	$products = get_post_meta( $page_id, BSC_CL_PRODUCTS_META, true );
	$action   = (string) get_post_meta( $page_id, BSC_CL_ENDED_ACTION_META, true );
	return array(
		'products'     => array_slice( wp_parse_id_list( is_array( $products ) ? $products : array() ), 0, BSC_CAMPAIGN_LANDING_MAX_ITEMS ),
		'category'     => absint( get_post_meta( $page_id, BSC_CL_CATEGORY_META, true ) ),
		'coupon'       => absint( get_post_meta( $page_id, BSC_CL_COUPON_META, true ) ),
		'starts'       => (int) get_post_meta( $page_id, BSC_CL_STARTS_META, true ),
		'ends'         => (int) get_post_meta( $page_id, BSC_CL_ENDS_META, true ),
		'ended_action' => 'redirect' === $action ? 'redirect' : 'message',
		'ended_text'   => (string) get_post_meta( $page_id, BSC_CL_ENDED_TEXT_META, true ),
	);
}

/** 'scheduled' antes del inicio, 'ended' desde el fin (exclusivo), 'active' en medio o sin fechas. */
function bsc_campaign_landing_state( array $config, ?int $now = null ): string {
	$now = $now ?? time();
	if ( $config['starts'] > 0 && $config['starts'] > $now ) {
		return 'scheduled';
	}
	if ( $config['ends'] > 0 && $config['ends'] <= $now ) {
		return 'ended';
	}
	return 'active';
}

/** Producto que se puede mostrar y comprar ahora mismo con su precio real. */
function bsc_campaign_landing_product_is_offerable( $product ): bool {
	if ( ! $product instanceof WC_Product || ! $product->is_type( array( 'simple', 'variable' ) ) ) {
		return false;
	}
	if ( function_exists( 'bsc_product_is_publicly_listable' ) ? ! bsc_product_is_publicly_listable( $product ) : 'publish' !== $product->get_status() ) {
		return false;
	}
	if ( '' !== (string) get_post_field( 'post_password', $product->get_id(), 'raw' ) || $product->get_meta( '_bsc_workshop_id', true ) ) {
		return false;
	}
	if ( ! $product->is_purchasable() || '' === (string) $product->get_price() || (float) $product->get_price() <= 0 ) {
		return false;
	}
	return function_exists( 'bsc_catalog_product_is_sold_out' ) ? ! bsc_catalog_product_is_sold_out( $product ) : $product->is_in_stock();
}

/** Categoría configurada si existe y todavía tiene productos que se pueden comprar. */
function bsc_campaign_landing_category( array $config ): ?WP_Term {
	if ( $config['category'] <= 0 ) {
		return null;
	}
	$term = get_term( $config['category'], 'product_cat' );
	if ( ! $term instanceof WP_Term ) {
		return null;
	}
	if ( function_exists( 'bsc_catalog_term_has_sellable_products' ) && ! bsc_catalog_term_has_sellable_products( $term->term_id ) ) {
		return null;
	}
	return $term;
}

/** Destino cuando la campaña no está activa o se quedó sin productos: categoría con stock o tienda. */
function bsc_campaign_landing_fallback_url( array $config ): string {
	$term = bsc_campaign_landing_category( $config );
	if ( $term ) {
		$link = get_term_link( $term );
		if ( is_string( $link ) && '' !== $link ) {
			return $link;
		}
	}
	return function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' );
}

/**
 * Productos disponibles de la categoría (o de la tienda si no hay categoría), sin los ya elegidos.
 *
 * @param int[] $exclude
 * @return WC_Product[]
 */
function bsc_campaign_landing_category_products( array $config, array $exclude, int $limit ): array {
	if ( $limit <= 0 || ! function_exists( 'wc_get_products' ) ) {
		return array();
	}
	$term = bsc_campaign_landing_category( $config );
	$args = array(
		'status'     => 'publish',
		'type'       => array( 'simple', 'variable' ),
		'visibility' => 'catalog',
		'limit'      => $limit * 3,
		'orderby'    => 'menu_order title',
		'order'      => 'ASC',
		'exclude'    => $exclude,
		'stock_status' => array( 'instock', 'onbackorder' ),
		'return'     => 'objects',
	);
	if ( $term ) {
		$args['category'] = array( $term->slug );
	}
	$items = array();
	foreach ( wc_get_products( $args ) as $product ) {
		if ( count( $items ) >= $limit ) {
			break;
		}
		if ( bsc_campaign_landing_product_is_offerable( $product ) ) {
			$items[] = $product;
		}
	}
	return $items;
}

/**
 * Lo que la página puede ofrecer ahora.
 *
 * @return array{items:array<int,array{product:WC_Product,replaces:string}>,sold_out:string[],from_category:bool}
 */
function bsc_campaign_landing_items( array $config ): array {
	$items    = array();
	$seen     = array();
	$sold_out = array();
	foreach ( $config['products'] as $id ) {
		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product ) {
			continue;
		}
		if ( bsc_campaign_landing_product_is_offerable( $product ) ) {
			if ( empty( $seen[ $product->get_id() ] ) ) {
				$seen[ $product->get_id() ] = true;
				$items[]                    = array( 'product' => $product, 'replaces' => '' );
			}
			continue;
		}
		// Solo se nombra un producto público; uno privado o en borrador desaparece sin rastro.
		if ( ! ( function_exists( 'bsc_product_is_publicly_listable' ) ? bsc_product_is_publicly_listable( $product ) : 'publish' === $product->get_status() ) ) {
			continue;
		}
		$name       = wp_strip_all_tags( $product->get_name() );
		$sold_out[] = $name;
		$alternatives = function_exists( 'bsc_product_alternatives' ) ? bsc_product_alternatives( $product ) : array();
		foreach ( $alternatives as $alternative ) {
			if ( empty( $seen[ $alternative->get_id() ] ) && bsc_campaign_landing_product_is_offerable( $alternative ) ) {
				$seen[ $alternative->get_id() ] = true;
				$items[]                        = array( 'product' => $alternative, 'replaces' => $name );
			}
		}
	}
	$items         = array_slice( $items, 0, BSC_CAMPAIGN_LANDING_MAX_ITEMS );
	$from_category = false;
	// Sin productos elegidos, o todos agotados sin alternativa: se completa con la categoría o la tienda.
	if ( ! $items ) {
		foreach ( bsc_campaign_landing_category_products( $config, array_merge( array_keys( $seen ), $config['products'] ), BSC_CAMPAIGN_LANDING_MAX_ITEMS ) as $product ) {
			$items[] = array( 'product' => $product, 'replaces' => '' );
		}
		$from_category = (bool) $items;
	}
	return array( 'items' => $items, 'sold_out' => array_values( array_unique( $sold_out ) ), 'from_category' => $from_category );
}

/**
 * Cupón existente que la página puede anunciar ahora, descrito solo con lo guardado en WooCommerce.
 * Nunca un cupón personal (con correos permitidos), de primera compra, vencido, agotado o sin empezar.
 *
 * @return array{code:string,discount:string,minimum:string,restricted:bool,free_shipping:bool,expires:int}|null
 */
function bsc_campaign_landing_offer( array $config, ?int $now = null ): ?array {
	$now = $now ?? time();
	if ( $config['coupon'] <= 0 || 'shop_coupon' !== get_post_type( $config['coupon'] ) || 'publish' !== get_post_status( $config['coupon'] ) ) {
		return null;
	}
	$coupon = new WC_Coupon( $config['coupon'] );
	if ( ! $coupon->get_id() || '' === $coupon->get_code() || $coupon->get_email_restrictions() ) {
		return null;
	}
	if ( function_exists( 'bsc_fpo_is_offer_coupon' ) && bsc_fpo_is_offer_coupon( $coupon ) ) {
		return null;
	}
	$expires = $coupon->get_date_expires();
	if ( $expires && $expires->getTimestamp() <= $now ) {
		return null;
	}
	if ( $coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit() ) {
		return null;
	}
	$starts = (int) $coupon->get_meta( '_bsc_offer_starts_at' );
	if ( function_exists( 'bsc_offer_schedule_enabled' ) && bsc_offer_schedule_enabled() && $starts > $now ) {
		return null;
	}
	$amount = (float) $coupon->get_amount();
	switch ( $coupon->get_discount_type() ) {
		case 'percent':
			$discount = $amount > 0 ? sprintf( '%s %% de descuento', wc_format_localized_decimal( wc_format_decimal( $amount, false, true ) ) ) : '';
			break;
		case 'fixed_cart':
			$discount = $amount > 0 ? wp_strip_all_tags( wc_price( $amount ) ) . ' de descuento en el total' : '';
			break;
		case 'fixed_product':
			$discount = $amount > 0 ? wp_strip_all_tags( wc_price( $amount ) ) . ' de descuento por producto' : '';
			break;
		default:
			return null; // Un tipo que la página no sabe describir no se anuncia.
	}
	if ( '' === $discount && ! $coupon->get_free_shipping() ) {
		return null;
	}
	$minimum = (float) $coupon->get_minimum_amount();
	return array(
		'code'          => $coupon->get_code(),
		'discount'      => $discount,
		'minimum'       => $minimum > 0 ? wp_strip_all_tags( wc_price( $minimum ) ) : '',
		'restricted'    => (bool) ( $coupon->get_product_ids() || $coupon->get_product_categories() || $coupon->get_excluded_product_ids() || $coupon->get_excluded_product_categories() || $coupon->get_exclude_sale_items() ),
		'free_shipping' => $coupon->get_free_shipping(),
		'expires'       => $expires ? $expires->getTimestamp() : 0,
	);
}

/** URL de destino con solo los parámetros de campaña que el pedido podría conservar. */
function bsc_campaign_landing_redirect_url( string $target, array $query ): string {
	$args = array();
	foreach ( bsc_campaign_landing_attribution_keys() as $key ) {
		$value = $query[ $key ] ?? '';
		if ( ! is_string( $value ) ) {
			continue;
		}
		$value = sanitize_text_field( $value );
		if ( '' === $value || strlen( $value ) > 100 || ( function_exists( 'bsc_campaign_sensitive_value' ) && bsc_campaign_sensitive_value( $key, $value ) ) ) {
			continue;
		}
		$args[ $key ] = rawurlencode( $value );
	}
	return $args ? add_query_arg( $args, $target ) : $target;
}

/** Fuera de la ventana y con «redirigir» elegido, el visitante va a la categoría o la tienda. Quien edita ve la vista previa. */
function bsc_campaign_landing_maybe_redirect(): void {
	if ( ! bsc_campaign_landing_is_current() ) {
		return;
	}
	$page_id = get_queried_object_id();
	if ( current_user_can( 'edit_post', $page_id ) ) {
		return;
	}
	$config = bsc_campaign_landing_config( $page_id );
	if ( 'active' === bsc_campaign_landing_state( $config ) || 'redirect' !== $config['ended_action'] ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo se copian parámetros de campaña ya validados.
	wp_safe_redirect( bsc_campaign_landing_redirect_url( bsc_campaign_landing_fallback_url( $config ), wp_unslash( $_GET ) ), 302, 'BSC campaign' );
	exit;
}
add_action( 'template_redirect', 'bsc_campaign_landing_maybe_redirect', 5 );

/** La caché pública de la página no sobrevive al próximo inicio o fin de la campaña. */
function bsc_campaign_landing_cache_ttl( int $default, ?int $now = null ): int {
	if ( ! bsc_campaign_landing_is_current() ) {
		return $default;
	}
	$now    = $now ?? time();
	$config = bsc_campaign_landing_config( get_queried_object_id() );
	$next   = 0;
	foreach ( array( $config['starts'], $config['ends'] ) as $boundary ) {
		if ( $boundary > $now && ( 0 === $next || $boundary < $next ) ) {
			$next = $boundary;
		}
	}
	return $next > 0 ? max( 1, min( $default, $next - $now ) ) : $default;
}

/** IDs de las páginas con la plantilla, para sacarlas del mapa del sitio. */
function bsc_campaign_landing_page_ids( array $statuses = array( 'publish' ) ): array {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => $statuses,
				'posts_per_page' => 200,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => '_wp_page_template', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => BSC_CAMPAIGN_LANDING_TEMPLATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		)
	);
}

function bsc_campaign_landing_hide_from_sitemap( array $args, string $post_type ): array {
	if ( 'page' !== $post_type ) {
		return $args;
	}
	$ids = bsc_campaign_landing_page_ids();
	if ( $ids ) {
		$args['post__not_in'] = array_values( array_unique( array_merge( $args['post__not_in'] ?? array(), $ids ) ) );
	}
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'bsc_campaign_landing_hide_from_sitemap', 20, 2 );

/** Fuera de la búsqueda interna del sitio. */
add_action( 'pre_get_posts', static function ( WP_Query $query ): void {
	if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
		return;
	}
	$ids = bsc_campaign_landing_page_ids();
	if ( $ids ) {
		$query->set( 'post__not_in', array_values( array_unique( array_merge( (array) $query->get( 'post__not_in' ), $ids ) ) ) );
	}
} );

/* ---------- Admin: configuración por página ---------- */

function bsc_campaign_landing_add_box( string $post_type, $post ): void {
	if ( 'page' !== $post_type || ! class_exists( 'WC_Coupon' ) || ! bsc_campaign_landing_is_page( $post ) ) {
		return;
	}
	add_meta_box( 'bsc_campaign_landing', __( 'Entrada de campaña', 'bsc-2-0' ), 'bsc_campaign_landing_render_box', 'page', 'normal', 'high' );
}
add_action( 'add_meta_boxes', 'bsc_campaign_landing_add_box', 10, 2 );

/** Cupones que se pueden elegir: publicados y no personales. */
function bsc_campaign_landing_coupon_choices(): array {
	$ids     = get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'posts_per_page' => 200, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids', 'no_found_rows' => true ) );
	$choices = array();
	foreach ( $ids as $id ) {
		$coupon = new WC_Coupon( (int) $id );
		if ( $coupon->get_id() && ! $coupon->get_email_restrictions() && ! ( function_exists( 'bsc_fpo_is_offer_coupon' ) && bsc_fpo_is_offer_coupon( $coupon ) ) ) {
			$choices[ (int) $id ] = $coupon->get_code();
		}
	}
	return $choices;
}

function bsc_campaign_landing_render_box( WP_Post $post ): void {
	$config = bsc_campaign_landing_config( $post->ID );
	wp_nonce_field( 'bsc_campaign_landing_save', 'bsc_campaign_landing_nonce' );
	$state  = bsc_campaign_landing_state( $config );
	$labels = array( 'active' => 'Activa', 'scheduled' => 'Aún no empieza', 'ended' => 'Terminada' );
	?>
	<p><strong><?php esc_html_e( 'Estado ahora:', 'bsc-2-0' ); ?></strong> <?php echo esc_html( $labels[ $state ] ); ?>.
		<?php esc_html_e( 'La página no se indexa ni aparece en el mapa del sitio. Precios, stock y descuentos salen de WooCommerce.', 'bsc-2-0' ); ?></p>
	<p class="form-field">
		<label for="bsc_cl_products"><strong><?php esc_html_e( 'Productos', 'bsc-2-0' ); ?></strong></label><br>
		<select class="wc-product-search" multiple="multiple" data-sortable="true" id="bsc_cl_products" name="bsc_cl_products[]" data-placeholder="<?php esc_attr_e( 'Buscar producto', 'bsc-2-0' ); ?>" data-action="woocommerce_json_search_products" data-exclude_type="grouped,external">
			<?php foreach ( $config['products'] as $id ) :
				$item = wc_get_product( $id );
				if ( $item instanceof WC_Product ) : ?>
					<option value="<?php echo (int) $id; ?>" selected><?php echo esc_html( wp_strip_all_tags( $item->get_formatted_name() ) ); ?></option>
				<?php endif; ?>
			<?php endforeach; ?>
		</select>
		<span class="description"><?php echo esc_html( sprintf( 'Hasta %d. Si uno se agota se muestran sus alternativas revisadas o productos disponibles de la categoría.', BSC_CAMPAIGN_LANDING_MAX_ITEMS ) ); ?></span>
	</p>
	<p>
		<label for="bsc_cl_category"><strong><?php esc_html_e( 'Categoría', 'bsc-2-0' ); ?></strong></label><br>
		<?php
		wp_dropdown_categories(
			array(
				'taxonomy'          => 'product_cat',
				'name'              => 'bsc_cl_category',
				'id'                => 'bsc_cl_category',
				'selected'          => $config['category'],
				'show_option_none'  => __( 'Sin categoría (usa la tienda)', 'bsc-2-0' ),
				'option_none_value' => '0',
				'hide_empty'        => false,
				'hierarchical'      => true,
				'orderby'           => 'name',
			)
		);
		?>
		<br><span class="description"><?php esc_html_e( 'Completa la página si no eliges productos o se agotan, y es el destino cuando la campaña termina.', 'bsc-2-0' ); ?></span>
	</p>
	<p>
		<label for="bsc_cl_coupon"><strong><?php esc_html_e( 'Cupón existente (opcional)', 'bsc-2-0' ); ?></strong></label><br>
		<select id="bsc_cl_coupon" name="bsc_cl_coupon">
			<option value="0"><?php esc_html_e( 'Sin cupón', 'bsc-2-0' ); ?></option>
			<?php foreach ( bsc_campaign_landing_coupon_choices() as $id => $code ) : ?>
				<option value="<?php echo (int) $id; ?>" <?php selected( $config['coupon'], $id ); ?>><?php echo esc_html( $code ); ?></option>
			<?php endforeach; ?>
		</select>
		<br><span class="description"><?php esc_html_e( 'Se anuncia con el tipo y valor guardados en el cupón, solo mientras esté vigente y con usos disponibles. Los cupones personales no se listan.', 'bsc-2-0' ); ?></span>
	</p>
	<p>
		<label for="bsc_cl_starts_at"><strong><?php esc_html_e( 'Empieza (hora de Bogotá)', 'bsc-2-0' ); ?></strong></label><br>
		<input type="datetime-local" id="bsc_cl_starts_at" name="bsc_cl_starts_at" value="<?php echo esc_attr( bsc_offer_format_local( $config['starts'] ) ); ?>">
	</p>
	<p>
		<label for="bsc_cl_ends_at"><strong><?php esc_html_e( 'Termina (hora de Bogotá)', 'bsc-2-0' ); ?></strong></label><br>
		<input type="datetime-local" id="bsc_cl_ends_at" name="bsc_cl_ends_at" value="<?php echo esc_attr( bsc_offer_format_local( $config['ends'] ) ); ?>">
		<br><span class="description"><?php esc_html_e( 'Vacías: sin límite.', 'bsc-2-0' ); ?></span>
	</p>
	<p>
		<strong><?php esc_html_e( 'Fuera de las fechas', 'bsc-2-0' ); ?></strong><br>
		<label><input type="radio" name="bsc_cl_ended_action" value="message" <?php checked( 'message', $config['ended_action'] ); ?>> <?php esc_html_e( 'Mostrar el aviso y productos disponibles', 'bsc-2-0' ); ?></label><br>
		<label><input type="radio" name="bsc_cl_ended_action" value="redirect" <?php checked( 'redirect', $config['ended_action'] ); ?>> <?php esc_html_e( 'Redirigir a la categoría o la tienda', 'bsc-2-0' ); ?></label>
	</p>
	<p>
		<label for="bsc_cl_ended_text"><strong><?php esc_html_e( 'Aviso cuando termina (opcional)', 'bsc-2-0' ); ?></strong></label><br>
		<textarea id="bsc_cl_ended_text" name="bsc_cl_ended_text" rows="2" class="widefat" maxlength="300"><?php echo esc_textarea( $config['ended_text'] ); ?></textarea>
	</p>
	<p class="description"><?php esc_html_e( 'Para medir la campaña crea el enlace en BSC → Enlaces de campaña con destino «Entrada de campaña».', 'bsc-2-0' ); ?></p>
	<?php
}

/**
 * Valida lo publicado en la caja. Devuelve los valores limpios o null sin nonce válido.
 *
 * @param array<string,mixed> $input Campos sin barras.
 */
function bsc_campaign_landing_clean_input( array $input ): array {
	$products = array();
	foreach ( wp_parse_id_list( is_array( $input['bsc_cl_products'] ?? null ) ? array_filter( $input['bsc_cl_products'], 'is_scalar' ) : array() ) as $id ) {
		if ( $id > 0 && 'product' === get_post_type( $id ) ) {
			$products[] = $id;
		}
	}
	$category = absint( $input['bsc_cl_category'] ?? 0 );
	if ( $category > 0 && ! get_term( $category, 'product_cat' ) instanceof WP_Term ) {
		$category = 0;
	}
	$coupon = absint( $input['bsc_cl_coupon'] ?? 0 );
	if ( $coupon > 0 && ! array_key_exists( $coupon, bsc_campaign_landing_coupon_choices() ) ) {
		$coupon = 0;
	}
	$starts = bsc_offer_parse_local( sanitize_text_field( (string) ( $input['bsc_cl_starts_at'] ?? '' ) ) );
	$ends   = bsc_offer_parse_local( sanitize_text_field( (string) ( $input['bsc_cl_ends_at'] ?? '' ) ) );
	if ( $starts > 0 && $ends > 0 && $ends <= $starts ) {
		$ends = 0; // Un fin anterior al inicio nunca debe cerrar la campaña para siempre.
	}
	return array(
		BSC_CL_PRODUCTS_META     => array_slice( array_values( array_unique( $products ) ), 0, BSC_CAMPAIGN_LANDING_MAX_ITEMS ),
		BSC_CL_CATEGORY_META     => $category,
		BSC_CL_COUPON_META       => $coupon,
		BSC_CL_STARTS_META       => $starts,
		BSC_CL_ENDS_META         => $ends,
		BSC_CL_ENDED_ACTION_META => 'redirect' === ( $input['bsc_cl_ended_action'] ?? '' ) ? 'redirect' : 'message',
		BSC_CL_ENDED_TEXT_META   => mb_substr( sanitize_textarea_field( (string) ( $input['bsc_cl_ended_text'] ?? '' ) ), 0, 300 ),
	);
}

function bsc_campaign_landing_save( int $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! class_exists( 'WC_Coupon' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	if ( ! isset( $_POST['bsc_campaign_landing_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_campaign_landing_nonce'] ) ), 'bsc_campaign_landing_save' ) ) {
		return;
	}
	foreach ( bsc_campaign_landing_clean_input( wp_unslash( $_POST ) ) as $key => $value ) {
		if ( empty( $value ) || ( BSC_CL_ENDED_ACTION_META === $key && 'message' === $value ) ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}
}
add_action( 'save_post_page', 'bsc_campaign_landing_save', 20 );

/** El buscador de productos de WooCommerce solo en la página que tiene la caja. */
function bsc_campaign_landing_admin_assets( string $hook_suffix ): void {
	if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}
	$screen = get_current_screen();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo lectura del ID de la pantalla.
	$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	if ( ! $screen || 'page' !== $screen->post_type || ! bsc_campaign_landing_is_page( $post_id ) ) {
		return;
	}
	wp_enqueue_script( 'wc-enhanced-select' );
	wp_enqueue_style( 'woocommerce_admin_styles' );
}
add_action( 'admin_enqueue_scripts', 'bsc_campaign_landing_admin_assets', 20 );

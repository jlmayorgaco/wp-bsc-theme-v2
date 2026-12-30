<?php
/**
 * SEO meta tags, indexation rules and editable SEO fields.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/**
 * Trim text for SEO meta fields.
 *
 * @param string $text       Text to trim.
 * @param int    $max_length Maximum output length.
 */
function bsc_seo_trim_text( string $text, int $max_length = 160 ): string {
	$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	if ( function_exists( 'bsc_clean_product_description' ) ) {
		$text = bsc_clean_product_description( $text );
	}
	$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' );

	if ( '' === $text || mb_strlen( $text, 'UTF-8' ) <= $max_length ) {
		return $text;
	}

	return rtrim( mb_substr( $text, 0, max( 1, $max_length - 3 ), 'UTF-8' ), " \t\n\r\0\x0B.,;:-" ) . '...';
}

/**
 * Return a trimmed post meta value.
 *
 * @param int    $post_id Post ID.
 * @param string $key     Meta key.
 */
function bsc_seo_get_post_meta_value( int $post_id, string $key ): string {
	return trim( (string) get_post_meta( $post_id, $key, true ) );
}

/**
 * Return a trimmed term meta value.
 *
 * @param int    $term_id Term ID.
 * @param string $key     Meta key.
 */
function bsc_seo_get_term_meta_value( int $term_id, string $key ): string {
	return trim( (string) get_term_meta( $term_id, $key, true ) );
}

/**
 * Return the default SEO title.
 */
function bsc_seo_get_default_title(): string {
	$title = trim( (string) get_option( 'bsc_seo_default_title', '' ) );

	return '' !== $title ? $title : get_bloginfo( 'name' );
}

/**
 * Return the default SEO description.
 */
function bsc_seo_get_default_description(): string {
	$description = trim( (string) get_option( 'bsc_seo_default_description', '' ) );

	if ( '' !== $description ) {
		return bsc_seo_trim_text( $description );
	}

	$site_description = trim( (string) get_bloginfo( 'description' ) );
	if ( '' !== $site_description ) {
		return bsc_seo_trim_text( $site_description );
	}

	return bsc_seo_trim_text( 'Skincare coreano, maquillaje, hair care, inner beauty y dispositivos de belleza seleccionados por Bubbles Skin Care.' );
}

/**
 * Return the current WooCommerce product when viewing a product page.
 */
function bsc_seo_get_current_product(): ?WC_Product {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! class_exists( 'WooCommerce' ) ) {
		return null;
	}

	static $products = array();
	$id = get_queried_object_id();
	$products[ $id ] ??= wc_get_product( $id );
	return $products[ $id ] instanceof WC_Product ? $products[ $id ] : null;
}

/** Distinguish e.g. hair toners and facial toners without altering the catalog labels. */
function bsc_seo_category_section( WP_Term $term ): string {
	if ( ! $term->parent ) {
		return '';
	}
	$ancestors = get_ancestors( $term->term_id, 'product_cat', 'taxonomy' );
	$group     = $ancestors ? get_term( end( $ancestors ), 'product_cat' ) : null;
	$sections  = array(
		'group-skin-care' => 'Cuidado de la piel',
		'group-hair-care' => 'Cuidado del cabello',
		'group-make-up'   => 'Maquillaje',
	);
	return $group instanceof WP_Term ? ( $sections[ $group->slug ] ?? '' ) : '';
}

/**
 * Defaults for category pages without an editorial override.
 */
function bsc_seo_shopping_guide( WP_Term $term ): array {
	$guides = array(
		'sk-rutina-s10-protectores-solares-crema' => array(
			'title'       => 'Protectores solares coreanos en Colombia',
			'description' => 'Compara protectores solares coreanos en crema, sérum y barra. Revisa el acabado, la cantidad, el precio en pesos colombianos y las unidades disponibles.',
		),
		'sk-tipo-piel-grasa' => array(
			'title'       => 'Skincare coreano para piel grasa en Colombia',
			'description' => 'Encuentra skincare coreano para piel grasa. Compara texturas, acabados y tamaños de limpiadores, hidratantes y protectores solares. Consulta precios en COP.',
		),
	);
	return $guides[ $term->slug ] ?? array();
}

/**
 * Build the title for the current request.
 */
function bsc_seo_get_current_title(): string {
	if ( is_404() ) {
		return 'Página no encontrada | ' . get_bloginfo( 'name' );
	}
	if ( is_search() ) {
		return 'Buscar productos | ' . get_bloginfo( 'name' );
	}
	$product = bsc_seo_get_current_product();

	if ( $product instanceof WC_Product ) {
		$seo_title = bsc_seo_get_post_meta_value( $product->get_id(), '_bsc_seo_title' );
		return '' !== $seo_title ? $seo_title : $product->get_name() . ' | ' . get_bloginfo( 'name' );
	}

	if ( is_front_page() ) {
		$front_id = (int) get_option( 'page_on_front', 0 );
		$custom   = $front_id ? bsc_seo_get_post_meta_value( $front_id, '_bsc_seo_title' ) : '';
		if ( '' !== $custom ) {
			return $custom;
		}
		$default = bsc_seo_get_default_title();
		return $default === get_bloginfo( 'name' ) ? 'Skincare coreano en Colombia | Bubbles Skin Care' : $default;
	}
	if ( is_home() ) {
		return bsc_seo_get_default_title();
	}

	if ( is_singular() ) {
		$post_id   = get_queried_object_id();
		$seo_title = $post_id ? bsc_seo_get_post_meta_value( $post_id, '_bsc_seo_title' ) : '';
		if ( '' !== $seo_title ) {
			return $seo_title;
		}

		if ( is_page( 'contact-us' ) ) {
			return 'Tienda de skincare coreano en Bogotá | ' . get_bloginfo( 'name' );
		}
		if ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) {
			return 'Talleres de skincare coreano en Bogotá | ' . get_bloginfo( 'name' );
		}
		$title = $post_id ? get_the_title( $post_id ) : '';
		if ( 'Cart' === $title && function_exists( 'is_cart' ) && is_cart() ) {
			$title = 'Carrito';
		} elseif ( 'Checkout' === $title && function_exists( 'is_checkout' ) && is_checkout() ) {
			$title = 'Finalizar compra';
		}
		return '' !== $title ? $title . ' | ' . get_bloginfo( 'name' ) : bsc_seo_get_default_title();
	}

	if ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$seo_title = bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_title' );
			if ( '' !== $seo_title ) {
				return $seo_title;
			}
			$guide = bsc_seo_shopping_guide( $term );
			if ( $guide ) {
				return $guide['title'] . ' | ' . get_bloginfo( 'name' );
			}
			$section = bsc_seo_category_section( $term );
			$name    = bsc_get_product_category_display_name( $term );
			return $name . ( $section ? ' · ' . $section : '' ) . ' | ' . get_bloginfo( 'name' );
		}
	}

	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return 'Tienda | ' . get_bloginfo( 'name' );
	}

	return bsc_seo_get_default_title();
}

/**
 * Build the description for the current request.
 */
function bsc_seo_get_current_description(): string {
	if ( is_404() || is_search() ) {
		return '';
	}
	$product = bsc_seo_get_current_product();

	if ( $product instanceof WC_Product ) {
		$seo_description = bsc_seo_get_post_meta_value( $product->get_id(), '_bsc_seo_description' );
		if ( '' !== $seo_description ) {
			return bsc_seo_trim_text( $seo_description );
		}

		$product_description = $product->get_short_description();
		if ( '' === $product_description ) {
			$product_description = $product->get_description();
		}

		return bsc_seo_trim_text( $product_description ?: $product->get_name() . ' en ' . get_bloginfo( 'name' ) );
	}

	if ( is_front_page() || is_home() ) {
		$front_id = is_front_page() ? (int) get_option( 'page_on_front', 0 ) : 0;
		$custom   = $front_id ? bsc_seo_get_post_meta_value( $front_id, '_bsc_seo_description' ) : '';
		if ( '' !== $custom ) {
			return bsc_seo_trim_text( $custom );
		}
		return bsc_seo_get_default_description();
	}

	if ( is_singular() ) {
		$post_id         = get_queried_object_id();
		$seo_description = $post_id ? bsc_seo_get_post_meta_value( $post_id, '_bsc_seo_description' ) : '';
		if ( '' !== $seo_description ) {
			return bsc_seo_trim_text( $seo_description );
		}

		if ( is_page( 'contact-us' ) ) {
			return 'Visita Bubbles Skin Care en Bogotá, carrera 15 #93A-62, oficina 101. Abrimos de lunes a sábado de 10 a. m. a 6 p. m. Consulta existencias por WhatsApp.';
		}

		if ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) {
			return 'Talleres presenciales de skincare coreano en Bogotá. Aprende a crear tu rutina, consulta los horarios y reserva tu cupo o recibe un aviso de nuevas fechas.';
		}

		$excerpt = has_excerpt( $post_id ) ? get_the_excerpt( $post_id ) : '';
		$content = '' !== $excerpt ? $excerpt : get_post_field( 'post_content', $post_id );
		// These pages are composed by theme templates and may have no editor content.
		$fallbacks = array(
			'product-category' => 'Explora la tienda de belleza coreana por categoría. Encuentra productos para el cuidado de la piel y el cabello, y maquillaje de marcas coreanas.',
			'bubble-creators'  => 'Conoce el programa Bubble Creators, sus campañas y beneficios. Regístrate para crear contenido con Bubbles Skin Care y marcas de belleza coreana.',
			'shipping-returns' => 'Consulta tarifas y tiempos de envío en Colombia, condiciones de envío gratis y pasos para solicitar un cambio o una devolución en Bubbles Skin Care.',
			'faq'              => 'Resuelve dudas sobre cómo comprar en Bubbles Skin Care, medios de pago, disponibilidad de productos, envíos en Colombia y atención al cliente.',
		);
		$plain = bsc_seo_trim_text( strip_shortcodes( (string) $content ) );
		return '' !== $plain ? $plain : ( $fallbacks[ get_post_field( 'post_name', $post_id ) ] ?? '' );
	}

	if ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$seo_description = bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_description' );
			if ( '' !== $seo_description ) {
				return bsc_seo_trim_text( $seo_description );
			}

			$term_description = bsc_seo_trim_text( $term->description );
			if ( '' !== $term_description ) {
				return $term_description;
			}

			$guide = bsc_seo_shopping_guide( $term );
			if ( $guide ) {
				return bsc_seo_trim_text( $guide['description'] );
			}
			$section = bsc_seo_category_section( $term );
			$name    = bsc_get_product_category_display_name( $term );
			if ( $section ) {
				return bsc_seo_trim_text( sprintf( '%s en la sección de %s de Bubbles Skin Care. Consulta presentaciones, precios en pesos colombianos y disponibilidad.', $name, mb_strtolower( $section, 'UTF-8' ) ) );
			}
			return bsc_seo_trim_text( sprintf( 'Explora %s en Bubbles Skin Care. Compara productos y precios en pesos colombianos y consulta las opciones de envío para tu ciudad.', $name ) );
		}
	}

	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return bsc_seo_trim_text( 'Productos coreanos de skincare, maquillaje, hair care, inner beauty y dispositivos en Bubbles Skin Care.' );
	}

	return bsc_seo_get_default_description();
}

/**
 * Build a canonical URL for the current request.
 */
function bsc_seo_get_canonical_url(): string {
	// Each page of a paginated archive has its own canonical, without sorting or tracking parameters.
	if ( is_paged() && is_archive() ) {
		return (string) strtok( get_pagenum_link( max( 1, (int) get_query_var( 'paged' ) ), false ), '?' );
	}
	if ( is_singular() ) {
		$url = wp_get_canonical_url();
		return $url ? $url : get_permalink();
	}

	if ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$link = get_term_link( $term );
			return is_wp_error( $link ) ? home_url( '/' ) : (string) $link;
		}
	}

	if ( function_exists( 'is_shop' ) && is_shop() ) {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			return (string) wc_get_page_permalink( 'shop' );
		}

		return home_url( '/shop/' );
	}

	if ( is_search() ) {
		return home_url( '/' );
	}

	if ( is_front_page() || is_home() ) {
		return home_url( '/' );
	}

	return home_url( add_query_arg( array(), $GLOBALS['wp']->request ?? '' ) );
}

/**
 * Check whether the current catalog URL contains filter parameters.
 */
function bsc_seo_has_filter_query(): bool {
	$filter_keys = array( 'orderby', 'min_price', 'max_price', 'rating_filter', 'subcat', 'bsc_recover_cart' );
	if ( class_exists( 'BSC_Catalog_Filter_Config' ) ) {
		$config = new BSC_Catalog_Filter_Config();
		foreach ( array_keys( $config->get_groups() ) as $group ) {
			$filter_keys = array_merge( $filter_keys, $config->get_group_field_names( $group ) );
		}
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only query inspection for indexation rules.
	foreach ( array_keys( wp_unslash( $_GET ) ) as $key ) {
		$key = sanitize_key( wp_unslash( $key ) );

		if ( in_array( $key, $filter_keys, true ) || 0 === strpos( $key, 'filter_' ) || 0 === strpos( $key, 'query_type_' ) ) {
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			return true;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return false;
}

/**
 * Determine whether the current page should be noindexed.
 */
function bsc_seo_should_noindex(): bool {
	if ( is_404() || is_search() || is_preview() || ( function_exists( 'post_password_required' ) && is_singular() && post_password_required() ) ) {
		return true;
	}

	if ( function_exists( 'is_product' ) && is_product() ) {
		$product = bsc_seo_get_current_product();
		if ( $product && ( 'hidden' === $product->get_catalog_visibility() || '1' === (string) $product->get_meta( '_bsc_product_archived' ) ) ) {
			return true;
		}
	}

	if ( isset( $_GET['taller_resultado'] ) || isset( $_GET['bsc_recover_cart'] ) || is_page( array( 'login', 'register', 'registro-familia-bubbles', 'forgot-password', 'reset-password', 'mi-cuenta' ) ) || is_page_template( 'page-bubble-points.php' ) ) {
		return true;
	}

	if ( is_page() ) {
		$account_page = get_page_by_path( 'mi-cuenta' );
		if ( $account_page instanceof WP_Post && in_array( $account_page->ID, get_post_ancestors( get_queried_object_id() ), true ) ) {
			return true;
		}
	}

	if ( function_exists( 'is_cart' ) && is_cart() ) {
		return true;
	}

	if ( function_exists( 'is_checkout' ) && is_checkout() ) {
		return true;
	}

	if ( function_exists( 'is_account_page' ) && is_account_page() ) {
		return true;
	}

	if ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_category' ) && is_product_category() ) ) {
		return bsc_seo_has_filter_query();
	}

	return false;
}

/**
 * Return the best image URL for social previews.
 */
function bsc_seo_get_primary_image_url(): string {
	if ( function_exists( 'bsc_workshops_is_page' ) && bsc_workshops_is_page() ) {
		return wp_get_attachment_image_url( bsc_workshops_hero_id(), 'full' ) ?: get_template_directory_uri() . '/images/talleres/mesa.webp';
	}
	$product = bsc_seo_get_current_product();
	if ( $product instanceof WC_Product ) {
		$urls = bsc_seo_get_product_image_urls( $product );
		if ( ! empty( $urls[0] ) ) {
			return $urls[0];
		}
	}

	if ( function_exists( 'is_product_category' ) && is_product_category() ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$thumbnail_id = (int) get_term_meta( $term->term_id, 'thumbnail_id', true );
			$url          = $thumbnail_id ? wp_get_attachment_image_url( $thumbnail_id, 'full' ) : '';
			if ( $url ) {
				return esc_url_raw( $url );
			}
		}
	}

	if ( is_page() && function_exists( 'bsc_guide_kind' ) && bsc_guide_kind() ) {
		return bsc_guide_image( get_queried_object() );
	}
	$default_image_url = esc_url_raw( (string) get_option( 'bsc_seo_default_image_url', '' ) );
	if ( '' !== $default_image_url ) {
		return $default_image_url;
	}

	$site_icon_url = get_site_icon_url( 512 );
	if ( $site_icon_url ) {
		return esc_url_raw( $site_icon_url );
	}

	$custom_logo_id = (int) get_theme_mod( 'custom_logo' );
	$url            = $custom_logo_id ? wp_get_attachment_image_url( $custom_logo_id, 'full' ) : '';

	if ( $url ) {
		return esc_url_raw( $url );
	}

	return esc_url_raw( get_template_directory_uri() . '/images/bsc__placeholder_product.jpg' );
}

function bsc_product_needs_option_identifiers( WC_Product $product ): bool {
	return $product->is_type( 'variable' ) || ( $product->is_type( 'simple' )
		&& function_exists( 'bsc_get_product_variant_matrix' )
		&& count( bsc_get_product_variant_matrix( $product->get_id(), true ) ) > 1 );
}

/** Return product identifiers used by schema and Merchant Center. */
function bsc_seo_get_product_identifier( WC_Product $product ): array {
	// A parent code does not identify the particular option currently advertised.
	if ( bsc_product_needs_option_identifiers( $product ) ) {
		return array( 'gtin' => '', 'mpn' => '' );
	}
	$gtin_meta_keys = array( '_global_unique_id', '_gtin', '_wc_gpf_gtin', '_bsc_gtin', 'gtin' );
	$mpn_meta_keys  = array( '_mpn', '_wc_gpf_mpn', '_bsc_mpn', 'mpn' );
	$gtin           = '';
	$mpn            = '';

	if ( method_exists( $product, 'get_global_unique_id' ) ) {
		$gtin = (string) $product->get_global_unique_id();
	}

	foreach ( $gtin_meta_keys as $meta_key ) {
		if ( '' !== $gtin ) {
			break;
		}
		$gtin = (string) get_post_meta( $product->get_id(), $meta_key, true );
	}

	foreach ( $mpn_meta_keys as $meta_key ) {
		if ( '' !== $mpn ) {
			break;
		}
		$mpn = (string) get_post_meta( $product->get_id(), $meta_key, true );
	}

	return array(
		'gtin' => bsc_seo_valid_gtin( $gtin ),
		'mpn'  => sanitize_text_field( $mpn ),
	);
}

/** Accept GS1 lengths with a valid check digit. Preserve significant leading zeroes. */
function bsc_seo_valid_gtin( string $value ): string {
	$digits = preg_replace( '/[\s-]+/', '', $value );
	if ( ! preg_match( '/^(?:\d{8}|\d{12,14})$/D', $digits ) || ! trim( $digits, '0' ) ) {
		return '';
	}
	$sum = 0;
	foreach ( str_split( strrev( $digits ) ) as $offset => $digit ) {
		$sum += (int) $digit * ( $offset % 2 ? 3 : 1 );
	}
	return 0 === $sum % 10 ? $digits : '';
}

/**
 * Filter the WordPress document title.
 *
 * @param string $title Existing document title.
 */
function bsc_seo_filter_document_title( string $title ): string {
	$seo_title = bsc_seo_get_current_title();

	if ( is_paged() && ! is_404() && ( is_archive() || is_search() ) ) {
		$seo_title .= ' · Página ' . absint( get_query_var( 'paged' ) );
	}
	return '' !== $seo_title ? $seo_title : $title;
}
add_filter( 'pre_get_document_title', 'bsc_seo_filter_document_title', 20 );

/**
 * Filter robots directives for SEO-sensitive routes.
 *
 * @param array $robots Existing robots directives.
 */
function bsc_seo_filter_robots( array $robots ): array {
	$robots['max-image-preview'] = 'large';

	if ( bsc_seo_should_noindex() ) {
		$robots['noindex']  = true;
		$robots['nofollow'] = true;
		unset( $robots['index'], $robots['follow'] );
	}

	return $robots;
}
add_filter( 'wp_robots', 'bsc_seo_filter_robots', 999 );

/**
 * Output central SEO meta tags.
 */
function bsc_seo_output_meta_tags(): void {
	if ( is_singular() && post_password_required() ) {
		return;
	}
	$title       = bsc_seo_filter_document_title( '' );
	$description = bsc_seo_get_current_description();
	if ( '' !== $description && is_paged() && is_archive() && ! is_404() ) {
		$description = bsc_seo_trim_text( sprintf( 'Página %d. %s', absint( get_query_var( 'paged' ) ), $description ) );
	}
	$canonical   = bsc_seo_get_canonical_url();
	$image       = bsc_seo_get_primary_image_url();
	$product     = bsc_seo_get_current_product();
	$type        = $product ? 'product' : 'website';
	if ( is_page() && function_exists( 'bsc_guide_kind' ) && 'article' === bsc_guide_kind() ) {
		$type = 'article';
	}

	if ( $product && '' !== $product->get_price() ) {
		$choice = bsc_shopping_selected( $product );
		$price = $choice ? wc_format_decimal( $choice['price'], wc_get_price_decimals() ) : bsc_storefront_price_amount( $product );
		printf( '<meta property="product:price:amount" content="%s">' . "\n", esc_attr( $price ) );
		printf( '<meta property="product:price:currency" content="%s">' . "\n", esc_attr( get_woocommerce_currency() ) );
		printf( '<meta property="product:availability" content="%s">' . "\n", $product->is_in_stock() ? 'in stock' : 'out of stock' );
	}

	if ( '' !== $description ) {
		printf( '<meta name="description" content="%s">' . "\n", esc_attr( $description ) );
	}

	if ( '' !== $canonical && ! bsc_seo_should_noindex() ) {
		printf( '<link rel="canonical" href="%s">' . "\n", esc_url( $canonical ) );
	}

	printf( '<meta property="og:type" content="%s">' . "\n", esc_attr( $type ) );
	printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );
	if ( '' !== $description ) {
		printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $description ) );
	}
	if ( '' !== $canonical ) {
		printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $canonical ) );
	}
	if ( '' !== $image ) {
		printf( '<meta property="og:image" content="%s">' . "\n", esc_url( $image ) );
	}

	echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
	printf( '<meta name="twitter:title" content="%s">' . "\n", esc_attr( $title ) );
	if ( '' !== $description ) {
		printf( '<meta name="twitter:description" content="%s">' . "\n", esc_attr( $description ) );
	}
	if ( '' !== $image ) {
		printf( '<meta name="twitter:image" content="%s">' . "\n", esc_url( $image ) );
	}
}
remove_action( 'wp_head', 'rel_canonical' );
add_action( 'wp_head', 'bsc_seo_output_meta_tags', 8 );

/**
 * Parse category FAQ lines.
 *
 * @param string $value Raw FAQ textarea value.
 */
function bsc_seo_parse_faq_lines( string $value ): array {
	$faqs = array();
	foreach ( preg_split( '/\r\n|\r|\n/', $value ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || false === strpos( $line, '|' ) ) {
			continue;
		}

		list( $question, $answer ) = array_map( 'trim', explode( '|', $line, 2 ) );
		if ( '' === $question || '' === $answer ) {
			continue;
		}

		$faqs[] = array(
			'question' => sanitize_text_field( $question ),
			'answer'   => sanitize_textarea_field( $answer ),
		);
	}

	return array_slice( $faqs, 0, 8 );
}

/**
 * Return stored FAQ data for a product category.
 *
 * @param int $term_id Product category term ID.
 */
function bsc_seo_get_term_faqs( int $term_id ): array {
	$raw = (string) get_term_meta( $term_id, 'bsc_seo_faqs', true );
	if ( '' === $raw ) {
		return array();
	}

	$faqs = json_decode( $raw, true );
	if ( ! is_array( $faqs ) ) {
		return array();
	}

	return array_values(
		array_filter(
			$faqs,
			static function ( $faq ): bool {
				return is_array( $faq ) && ! empty( $faq['question'] ) && ! empty( $faq['answer'] );
			}
		)
	);
}

/**
 * Render visible SEO content for product categories.
 *
 * @param WP_Term $term Product category term.
 */
function bsc_seo_render_product_category_content( WP_Term $term ): void {
	$bottom_copy = bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_bottom_copy' );
	$faqs        = bsc_seo_get_term_faqs( $term->term_id );

	if ( '' === $bottom_copy && empty( $faqs ) ) {
		return;
	}

	echo '<section class="bsc__category-seo-content">';

	if ( '' !== $bottom_copy ) {
		echo '<div class="bsc__category-seo-copy">' . wp_kses_post( wpautop( $bottom_copy ) ) . '</div>';
	}

	if ( ! empty( $faqs ) ) {
		echo '<div class="bsc__category-seo-faq">';
		echo '<h2 class="bsc__title bsc__title--seo-faq">Preguntas frecuentes</h2>';
		foreach ( $faqs as $faq ) {
			echo '<details class="bsc__category-seo-faq-item">';
			echo '<summary>' . esc_html( $faq['question'] ) . '</summary>';
			echo '<p>' . esc_html( $faq['answer'] ) . '</p>';
			echo '</details>';
		}
		echo '</div>';
	}

	echo '</section>';
}

/**
 * Render product-level SEO admin fields.
 */
function bsc_seo_render_product_fields(): void {
	if ( ! function_exists( 'woocommerce_wp_text_input' ) || ! function_exists( 'woocommerce_wp_textarea_input' ) ) {
		return;
	}

	echo '<div class="options_group">';
	echo '<p class="form-field"><strong>SEO BSC</strong></p>';
	woocommerce_wp_text_input(
		array(
			'id'          => '_bsc_seo_title',
			'label'       => 'Meta title',
			'desc_tip'    => true,
			'description' => 'Titulo para Google/Open Graph. Recomendado: 50-60 caracteres.',
		)
	);
	woocommerce_wp_textarea_input(
		array(
			'id'          => '_bsc_seo_description',
			'label'       => 'Meta description',
			'desc_tip'    => true,
			'description' => 'Descripcion para resultados de busqueda. Recomendado: 140-160 caracteres.',
		)
	);
	woocommerce_wp_text_input(
		array(
			'id'          => '_bsc_search_intent',
			'label'       => 'Intencion SEO',
			'desc_tip'    => true,
			'description' => 'Uso interno: keyword o intencion principal de busqueda.',
		)
	);
	woocommerce_wp_text_input(
		array(
			'id'          => '_bsc_gtin',
			'label'       => 'GTIN/EAN',
			'desc_tip'    => true,
			'description' => 'Identificador para Product schema y Merchant Center cuando exista.',
		)
	);
	woocommerce_wp_text_input(
		array(
			'id'          => '_bsc_mpn',
			'label'       => 'MPN',
			'desc_tip'    => true,
			'description' => 'Referencia de fabricante para Merchant Center cuando exista.',
		)
	);
	echo '</div>';
}
add_action( 'woocommerce_product_options_general_product_data', 'bsc_seo_render_product_fields' );

/**
 * Save product-level SEO admin fields.
 *
 * @param WC_Product $product Product being saved.
 */
function bsc_seo_save_product_fields( WC_Product $product ): void {
	$fields = array(
		'_bsc_seo_title'       => 'sanitize_text_field',
		'_bsc_seo_description' => 'sanitize_textarea_field',
		'_bsc_search_intent'   => 'sanitize_text_field',
		'_bsc_gtin'            => 'sanitize_text_field',
		'_bsc_mpn'             => 'sanitize_text_field',
	);

	foreach ( $fields as $key => $callback ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verifies the product edit nonce; value is sanitized through an allowlisted callback before saving.
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			continue;
		}
		$value = call_user_func( $callback, wp_unslash( $_POST[ $key ] ) );
		if ( '_bsc_seo_description' === $key && function_exists( 'bsc_clean_product_description' ) ) {
			$value = bsc_clean_product_description( $value );
		}
		if ( '' === $value ) {
			$product->delete_meta_data( $key );
		} else {
			$product->update_meta_data( $key, $value );
		}
	}
}
add_action( 'woocommerce_admin_process_product_object', 'bsc_seo_save_product_fields' );

/**
 * Register the page and post SEO metabox.
 */
function bsc_seo_register_page_metabox(): void {
	foreach ( array( 'page', 'post' ) as $post_type ) {
		add_meta_box(
			'bsc-seo-meta',
			'SEO BSC',
			'bsc_seo_render_page_metabox',
			$post_type,
			'normal',
			'default'
		);
	}
}
add_action( 'add_meta_boxes', 'bsc_seo_register_page_metabox' );

/**
 * Render the page and post SEO metabox.
 *
 * @param WP_Post $post Current post.
 */
function bsc_seo_render_page_metabox( WP_Post $post ): void {
	wp_nonce_field( 'bsc_seo_page_meta', 'bsc_seo_page_meta_nonce' );
	?>
	<p>
		<label for="bsc_seo_page_title"><strong>Meta title</strong></label>
		<input type="text" class="widefat" id="bsc_seo_page_title" name="bsc_seo_page_title" value="<?php echo esc_attr( bsc_seo_get_post_meta_value( $post->ID, '_bsc_seo_title' ) ); ?>">
	</p>
	<p>
		<label for="bsc_seo_page_description"><strong>Meta description</strong></label>
		<textarea class="widefat" id="bsc_seo_page_description" name="bsc_seo_page_description" rows="3"><?php echo esc_textarea( bsc_seo_get_post_meta_value( $post->ID, '_bsc_seo_description' ) ); ?></textarea>
	</p>
	<p class="description">Estos campos alimentan Google, canonical context, Open Graph y Twitter Cards.</p>
	<?php
}

/**
 * Save the page and post SEO metabox.
 *
 * @param int $post_id Current post ID.
 */
function bsc_seo_save_page_metabox( int $post_id ): void {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}

	if (
		! isset( $_POST['bsc_seo_page_meta_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_seo_page_meta_nonce'] ) ), 'bsc_seo_page_meta' )
	) {
		return;
	}

	$title       = isset( $_POST['bsc_seo_page_title'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_seo_page_title'] ) ) : '';
	$description = isset( $_POST['bsc_seo_page_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bsc_seo_page_description'] ) ) : '';

	if ( '' === $title ) {
		delete_post_meta( $post_id, '_bsc_seo_title' );
	} else {
		update_post_meta( $post_id, '_bsc_seo_title', $title );
	}

	if ( '' === $description ) {
		delete_post_meta( $post_id, '_bsc_seo_description' );
	} else {
		update_post_meta( $post_id, '_bsc_seo_description', $description );
	}
}
add_action( 'save_post_page', 'bsc_seo_save_page_metabox' );
add_action( 'save_post_post', 'bsc_seo_save_page_metabox' );

/**
 * Render SEO fields when creating a product category.
 */
function bsc_seo_render_product_cat_add_fields(): void {
	wp_nonce_field( 'bsc_seo_category', 'bsc_seo_category_nonce' );
	?>
	<div class="form-field">
		<label for="bsc_seo_title">Meta title BSC</label>
		<input type="text" name="bsc_seo_title" id="bsc_seo_title" value="">
		<p>Titulo SEO para la categoria.</p>
	</div>
	<div class="form-field">
		<label for="bsc_seo_description">Meta description BSC</label>
		<textarea name="bsc_seo_description" id="bsc_seo_description" rows="3"></textarea>
		<p>Descripcion SEO corta para Google y redes.</p>
	</div>
	<div class="form-field">
		<label for="bsc_seo_bottom_copy">Copy SEO inferior</label>
		<textarea name="bsc_seo_bottom_copy" id="bsc_seo_bottom_copy" rows="5"></textarea>
		<p>Contenido visible al final de la categoria.</p>
	</div>
	<div class="form-field">
		<label for="bsc_seo_faqs">FAQs SEO</label>
		<textarea name="bsc_seo_faqs" id="bsc_seo_faqs" rows="5" placeholder="Pregunta | Respuesta"></textarea>
		<p>Una pregunta por linea, separando pregunta y respuesta con |.</p>
	</div>
	<?php
}
add_action( 'product_cat_add_form_fields', 'bsc_seo_render_product_cat_add_fields' );

/**
 * Render SEO fields when editing a product category.
 *
 * @param WP_Term $term Product category term.
 */
function bsc_seo_render_product_cat_edit_fields( WP_Term $term ): void {
	$faqs      = bsc_seo_get_term_faqs( $term->term_id );
	$faq_lines = array_map(
		static function ( array $faq ): string {
			return ( $faq['question'] ?? '' ) . ' | ' . ( $faq['answer'] ?? '' );
		},
		$faqs
	);
	?>
	<tr class="form-field">
		<th scope="row"><label for="bsc_seo_title">Meta title BSC</label></th>
		<td>
			<?php wp_nonce_field( 'bsc_seo_category', 'bsc_seo_category_nonce' ); ?>
			<input type="text" name="bsc_seo_title" id="bsc_seo_title" value="<?php echo esc_attr( bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_title' ) ); ?>">
			<p class="description">Titulo SEO para la categoria.</p>
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="bsc_seo_description">Meta description BSC</label></th>
		<td>
			<textarea name="bsc_seo_description" id="bsc_seo_description" rows="3"><?php echo esc_textarea( bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_description' ) ); ?></textarea>
			<p class="description">Descripcion SEO corta para Google y redes.</p>
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="bsc_seo_bottom_copy">Copy SEO inferior</label></th>
		<td>
			<textarea name="bsc_seo_bottom_copy" id="bsc_seo_bottom_copy" rows="5"><?php echo esc_textarea( bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_bottom_copy' ) ); ?></textarea>
			<p class="description">Contenido visible al final de la categoria.</p>
		</td>
	</tr>
	<tr class="form-field">
		<th scope="row"><label for="bsc_seo_faqs">FAQs SEO</label></th>
		<td>
			<textarea name="bsc_seo_faqs" id="bsc_seo_faqs" rows="5" placeholder="Pregunta | Respuesta"><?php echo esc_textarea( implode( "\n", $faq_lines ) ); ?></textarea>
			<p class="description">Una pregunta por linea, separando pregunta y respuesta con |.</p>
		</td>
	</tr>
	<?php
}
add_action( 'product_cat_edit_form_fields', 'bsc_seo_render_product_cat_edit_fields' );

/**
 * Save SEO fields for a product category.
 *
 * @param int $term_id Product category term ID.
 */
function bsc_seo_save_product_cat_fields( int $term_id ): void {
	// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce registers the manage_woocommerce capability.
	if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// Quick edits, imports and background term updates do not carry the SEO form.
	if ( ! current_user_can( 'edit_term', $term_id ) || ! isset( $_POST['bsc_seo_category_nonce'] ) ||
		! is_string( $_POST['bsc_seo_category_nonce'] ) ||
		! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_seo_category_nonce'] ) ), 'bsc_seo_category' ) ) {
		return;
	}
	$title       = isset( $_POST['bsc_seo_title'] ) ? sanitize_text_field( wp_unslash( $_POST['bsc_seo_title'] ) ) : '';
	$description = isset( $_POST['bsc_seo_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bsc_seo_description'] ) ) : '';
	$bottom_copy = isset( $_POST['bsc_seo_bottom_copy'] ) ? wp_kses_post( wp_unslash( $_POST['bsc_seo_bottom_copy'] ) ) : '';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bsc_seo_parse_faq_lines sanitizes each parsed FAQ field.
	$faqs = isset( $_POST['bsc_seo_faqs'] ) ? bsc_seo_parse_faq_lines( (string) wp_unslash( $_POST['bsc_seo_faqs'] ) ) : array();

	update_term_meta( $term_id, 'bsc_seo_title', $title );
	update_term_meta( $term_id, 'bsc_seo_description', $description );
	update_term_meta( $term_id, 'bsc_seo_bottom_copy', $bottom_copy );

	if ( empty( $faqs ) ) {
		delete_term_meta( $term_id, 'bsc_seo_faqs' );
	} else {
		update_term_meta( $term_id, 'bsc_seo_faqs', wp_json_encode( $faqs ) );
	}
}
add_action( 'created_product_cat', 'bsc_seo_save_product_cat_fields' );
add_action( 'edited_product_cat', 'bsc_seo_save_product_cat_fields' );

/**
 * Remove the sample page and private WooCommerce pages from core sitemaps.
 *
 * @param array  $args      Sitemap query args.
 * @param string $post_type Sitemap post type.
 */
function bsc_seo_filter_sitemap_pages( array $args, string $post_type ): array {
	if ( in_array( $post_type, array( 'page', 'product' ), true ) ) {
		$args['has_password'] = false;
	}
	if ( 'product' === $post_type && function_exists( 'wc_get_product_visibility_term_ids' ) ) {
		$visibility = wc_get_product_visibility_term_ids();
		// Only hidden products have both flags. A product can be catalog-only or search-only.
		$args['tax_query'][] = array(
			'relation' => 'OR',
			array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array( $visibility['exclude-from-catalog'] ), 'operator' => 'NOT IN' ),
			array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array( $visibility['exclude-from-search'] ), 'operator' => 'NOT IN' ),
		);
		$args['meta_query'][] = array(
			'relation' => 'OR',
			array( 'key' => '_bsc_product_archived', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_bsc_product_archived', 'value' => '1', 'compare' => '!=' ),
		);
		return $args;
	}
	if ( 'page' !== $post_type ) {
		return $args;
	}

	$excluded    = array();
	$sample_page = get_page_by_path( 'sample-page' );
	if ( $sample_page instanceof WP_Post ) {
		$excluded[] = $sample_page->ID;
	}

	foreach ( array( 'login', 'register', 'registro-familia-bubbles', 'forgot-password', 'reset-password', 'mi-cuenta', 'mi-cuenta/bubble-points' ) as $private_path ) {
		$private_page = get_page_by_path( $private_path );
		if ( $private_page instanceof WP_Post ) {
			$excluded[] = $private_page->ID;
			if ( 'mi-cuenta' === $private_path ) {
				// This also removes all numbered Bubble Points copies until cleanup finishes.
				$args['post_parent__not_in'] = array_values( array_unique( array_merge( $args['post_parent__not_in'] ?? array(), array( $private_page->ID ) ) ) );
			}
		}
	}

	if ( function_exists( 'wc_get_page_id' ) ) {
		foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
			$page_id = wc_get_page_id( $page );
			if ( $page_id > 0 ) {
				$excluded[] = $page_id;
			}
		}
	}

	if ( empty( $excluded ) ) {
		return $args;
	}

	$args['post__not_in'] = array_values( array_unique( array_merge( $args['post__not_in'] ?? array(), $excluded ) ) );

	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'bsc_seo_filter_sitemap_pages', 10, 2 );

/** Consolidate legacy numbered Bubble Points URLs on the canonical account page. */
function bsc_seo_redirect_duplicate_bubble_points(): void {
	$request = trim( (string) ( $GLOBALS['wp']->request ?? '' ), '/' );
	if ( preg_match( '#^mi-cuenta/bubble-points-[1-9][0-9]*$#', $request ) ) {
		wp_safe_redirect( home_url( '/mi-cuenta/bubble-points/' ), 301 );
		exit;
	}
}
add_action( 'template_redirect', 'bsc_seo_redirect_duplicate_bubble_points', 1 );

/**
 * Include navigable groups whose products are assigned only to children. Core
 * term counts omit those hubs and include empty grids from sold-out inventory.
 * Keep editorial pages, even if they are temporarily out of stock. Never
 * redirect, deindex or remove the product pages on account of stock alone.
 */
function bsc_seo_catalog_sitemap_ids(): ?array {
	if ( ! class_exists( 'BSC_Catalog_Product_Query' ) ) {
		return null;
	}
	$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'hierarchical' => false ) );
	if ( is_wp_error( $terms ) || ! $terms ) {
		return null;
	}
	$products = ( new BSC_Catalog_Product_Query() )->get_available_ids();
	// A store-wide inventory outage must not empty the current sitemap.
	if ( ! $products ) {
		return null;
	}
	$ids = array();
	foreach ( array_chunk( $products, 250 ) as $batch ) {
		$matches = wp_get_object_terms( $batch, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $matches ) ) {
			return null;
		}
		foreach ( $matches as $id ) {
			$ids[ (int) $id ] = true;
		}
	}
	foreach ( array_keys( $ids ) as $id ) {
		foreach ( get_ancestors( $id, 'product_cat', 'taxonomy' ) as $parent ) {
			$ids[ (int) $parent ] = true;
		}
	}
	foreach ( $terms as $term ) {
		// Do not introduce unused taxonomy placeholders that only have seed copy.
		if ( ! empty( $ids[ $term->term_id ] ) || (int) $term->count < 1 ) {
			continue;
		}
		if ( '' !== bsc_seo_trim_text( $term->description )
			|| '' !== bsc_seo_get_term_meta_value( $term->term_id, 'bsc_seo_bottom_copy' )
			|| bsc_seo_get_term_faqs( $term->term_id ) ) {
			$ids[ $term->term_id ] = true;
		}
	}
	return array_keys( $ids );
}

/** Respect the existing sitemap selection and always exclude the generic category. */
function bsc_seo_hide_uncategorized_product_cat( array $args, string $taxonomy ): array {
	if ( 'product_cat' !== $taxonomy ) {
		return $args;
	}

	$term     = get_term_by( 'slug', 'uncategorized', 'product_cat' );
	$excluded = wp_parse_id_list( $args['exclude'] ?? array() );
	if ( $term instanceof WP_Term ) {
		$excluded[] = $term->term_id;
	}
	$args['exclude'] = array_unique( $excluded );

	$ids = bsc_seo_catalog_sitemap_ids();
	if ( null !== $ids ) {
		if ( ! empty( $args['include'] ) ) {
			$ids = array_intersect( $ids, wp_parse_id_list( $args['include'] ) );
		}
		// WP_Term_Query ignores "exclude" when "include" is supplied.
		$ids = array_values( array_diff( $ids, $excluded ) );
		$args['include']    = $ids ?: array( 0 );
		$args['hide_empty'] = false;
	}
	return $args;
}
add_filter( 'wp_sitemaps_taxonomies_query_args', 'bsc_seo_hide_uncategorized_product_cat', 10, 2 );

/**
 * Exclude author and blog entries from the public WordPress sitemaps.
 *
 * @param WP_Sitemaps_Provider $provider Sitemap provider.
 * @param string               $name     Provider name.
 * @return WP_Sitemaps_Provider|false
 */
function bsc_seo_hide_users_sitemap( $provider, string $name ) {
	return 'users' === $name ? false : $provider;
}
add_filter( 'wp_sitemaps_add_provider', 'bsc_seo_hide_users_sitemap', 10, 2 );

/**
 * Exclude blog posts from the public sitemap.
 *
 * @param array $post_types Public post types in the sitemap.
 */
function bsc_seo_hide_blog_post_sitemap( array $post_types ): array {
	unset( $post_types['post'], $post_types['home_slide'] );
	return $post_types;
}
add_filter( 'wp_sitemaps_post_types', 'bsc_seo_hide_blog_post_sitemap' );

/**
 * A cached rewrite for the former public slide type can outlive the deployment.
 * WordPress discards the private query var and serves the home page with HTTP 200.
 * Reject only those old rules, leaving editor previews and real pages untouched.
 */
function bsc_seo_retire_slide_route( WP $request ): void {
	if (
		str_starts_with( (string) $request->matched_rule, 'home_slide/' )
		&& preg_match( '/(?:^|&)home_slide=/', (string) $request->matched_query )
		&& ! is_post_type_viewable( 'home_slide' )
	) {
		$request->query_vars = array( 'error' => '404' );
	}
}
add_action( 'parse_request', 'bsc_seo_retire_slide_route' );

/**
 * Exclude blog taxonomies from the public sitemap.
 *
 * @param array $taxonomies Public taxonomies in the sitemap.
 */
function bsc_seo_hide_blog_taxonomy_sitemaps( array $taxonomies ): array {
	unset( $taxonomies['category'], $taxonomies['post_tag'] );
	return $taxonomies;
}
add_filter( 'wp_sitemaps_taxonomies', 'bsc_seo_hide_blog_taxonomy_sitemaps' );

/**
 * The live WordPress bootstrap emits one newline before core's XML declaration.
 * Inspect the small, existing PHP buffer before core renders the sitemap or XSL.
 * Never start a buffer, trim a response, suppress warnings or disturb a handler.
 */
function bsc_seo_remove_sitemap_preamble(): void {
	if ( ! get_query_var( 'sitemap' ) && ! get_query_var( 'sitemap-stylesheet' ) ) {
		return;
	}
	if ( ! in_array( ob_get_length(), array( 1, 2 ), true ) ) {
		return;
	}
	$buffer = ob_get_status();
	if ( 'default output handler' !== ( $buffer['name'] ?? '' ) || ! ( $buffer['flags'] & PHP_OUTPUT_HANDLER_CLEANABLE ) ) {
		return;
	}
	if ( in_array( ob_get_contents(), array( "\n", "\r\n" ), true ) ) {
		ob_clean();
	}
}
add_action( 'template_redirect', 'bsc_seo_remove_sitemap_preamble', 9 );

/**
 * Add BSC-specific crawl directives to robots.txt.
 *
 * @param string $output    Existing robots.txt output.
 * @param bool   $is_public Whether the site is public.
 */
function bsc_seo_filter_robots_txt( string $output, bool $is_public ): string {
	if ( ! $is_public ) {
		return $output;
	}

	$lines = array(
		'Disallow: /cart/',
		'Disallow: /checkout/',
		'Disallow: /my-account/',
		'Disallow: /*?s=',
		'Disallow: /*?orderby=',
		'Disallow: /*filter_',
		'Disallow: /*subcat=',
		'Disallow: /*min_price=',
		'Disallow: /*max_price=',
	);
	$sitemap = home_url( '/wp-sitemap.xml' );
	// Core and other providers can both announce this index. Paths are case-sensitive.
	$index_pattern = '~^\h*(?i:sitemap)\h*:\h*' . preg_quote( $sitemap, '~' ) . '\h*(?:#.*)?$~';
	$result        = array();
	$agents        = array();
	$in_rules      = false;
	$insert_at     = null;
	foreach ( preg_split( '/\r\n|\n|\r/', rtrim( $output ) ) as $line ) {
		if ( preg_match( $index_pattern, $line ) ) {
			continue;
		}
		if ( preg_match( '/^\h*user-agent\h*:\h*([^\s#]+)/i', $line, $agent ) ) {
			if ( $in_rules ) {
				$agents   = array();
				$in_rules = false;
			}
			$agents[] = $agent[1];
		} elseif ( preg_match( '/^\h*(allow|disallow)\h*:\h*([^\s#]*)/i', $line, $rule ) ) {
			$in_rules = true;
			if ( array( '*' ) === $agents ) {
				$insert_at = count( $result ) + 1;
				if ( 'disallow' === strtolower( $rule[1] ) ) {
					$lines = array_diff( $lines, array( 'Disallow: ' . $rule[2] ) );
				}
			}
		}
		$result[] = $line;
	}

	// Never append storefront restrictions to a specific crawler's group.
	if ( null === $insert_at ) {
		if ( array( '*' ) !== $agents ) {
			if ( $agents && ! $in_rules ) {
				$result[] = 'Disallow:';
			}
			$result[] = 'User-agent: *';
		}
		$insert_at = count( $result );
	}
	array_splice( $result, $insert_at, 0, $lines );
	$result[] = 'Sitemap: ' . $sitemap;
	return implode( "\n", $result ) . "\n";
}
add_filter( 'robots_txt', 'bsc_seo_filter_robots_txt', 20, 2 );

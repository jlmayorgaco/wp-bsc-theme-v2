<?php
/** Public guides use native, editable WordPress pages and the core page sitemap. */
defined( 'ABSPATH' ) || exit;

const BSC_SHOWROOM_STREET = 'carrera 15 #93A-62, oficina 101';
const BSC_SHOWROOM_HOURS  = 'Lunes a sábado de 10 a. m. a 6 p. m.';

function bsc_showroom_map_url(): string {
	return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( BSC_SHOWROOM_STREET . ', Bogotá, Colombia' );
}

/** Do not advertise drafts, password-protected pages or a different page using our slug. */
function bsc_guide_url( string $slug ): string {
	$page = get_page_by_path( $slug, OBJECT, array( 'page' ) );
	if ( ! $page || 'publish' !== $page->post_status || '' !== $page->post_password ) {
		return '';
	}
	if ( $page->post_parent ) {
		if ( ! bsc_guide_url( 'blog' ) || 'index' !== get_post_meta( $page->post_parent, '_bsc_guide_root', true ) ) {
			return '';
		}
	} elseif ( ! get_post_meta( $page->ID, '_bsc_guide_root', true ) ) {
		return '';
	}
	return (string) get_permalink( $page );
}

function bsc_guide_kind(): string {
	if ( ! is_page() || post_password_required() ) {
		return '';
	}
	$page = get_queried_object();
	if ( ! $page instanceof WP_Post ) {
		return '';
	}
	$role = get_post_meta( $page->ID, '_bsc_guide_root', true );
	if ( in_array( $role, array( 'index', 'service' ), true ) ) {
		return $role;
	}
	if ( ! $page->post_parent || 'index' !== get_post_meta( $page->post_parent, '_bsc_guide_root', true )
		|| post_password_required( $page->post_parent ) ) {
		return '';
	}
	// WordPress checks access to the requested page. An editor may preview a
	// guide while its parent is still a draft, without adding any public links.
	$parent_status = get_post_status( $page->post_parent );
	$preview = 'draft' === $parent_status && ( is_preview() || 'draft' === $page->post_status )
		&& current_user_can( 'edit_post', $page->ID ) && current_user_can( 'read_post', $page->post_parent );
	return 'publish' === $parent_status || $preview ? 'article' : '';
}

/** Keep the published index and the recommendations on the same visibility rules. */
function bsc_guide_siblings( int $parent_id, int $exclude = 0 ): array {
	return get_posts( array(
		'post_parent' => $parent_id, 'post_type' => 'page', 'post_status' => 'publish',
		'has_password' => false, 'exclude' => $exclude ? array( $exclude ) : array(),
		'orderby' => 'date ID', 'order' => 'DESC', 'posts_per_page' => $exclude ? 3 : -1,
	) );
}

function bsc_guide_image( WP_Post $page ): string {
	$image = get_the_post_thumbnail_url( $page, 'large' );
	if ( $image ) {
		return $image;
	}
	$images = array(
		'donde-comprar-skincare-bogota' => 'talleres/experiencia.webp',
		'rutina-skincare-presupuesto'   => 'product-category/PORTADA_SKINCARE_INTERNA-1280w.webp',
		'rutina-coreana-principiantes'  => 'shop/2PAG_INTERNAR_IMAGENES_WEB-720w.webp',
		'medicube-cremas'               => 'shop/6PAG_INTERNAR_IMAGENES_WEB-720w.webp',
		'protectores-solares-piel-grasa' => 'shop/1PAG_INTERNAR_IMAGENES_WEB-720w.webp',
		'skin1004-o-beauty-of-joseon'   => 'talleres/mesa.webp',
		'skincare-coreano-original'     => 'bsc_contact_card_image2.png',
		'asesoria-skincare'             => 'shop/2PAG_INTERNAR_IMAGENES_WEB-720w.webp',
	);
	return get_template_directory_uri() . '/images/' . ( $images[ $page->post_name ] ?? 'talleres/rutina.webp' );
}

add_filter( 'page_template', static function ( string $template ): string {
	return bsc_guide_kind() ? get_template_directory() . '/template-parts/page-guides.php' : $template;
} );

/** Build the same article markup for editorial validation and the public head. */
function bsc_guide_article_schema( WP_Post $page, array $data, array $org ): array {
	return array_merge( $data, array(
		'@type'            => 'BlogPosting',
		'headline'         => $data['name'],
		'author'           => $org,
		'publisher'        => $org,
		'image'            => bsc_guide_image( $page ),
		'inLanguage'       => 'es-CO',
		'datePublished'    => get_the_date( DATE_W3C, $page ),
		'dateModified'     => get_the_modified_date( DATE_W3C, $page ),
		'mainEntityOfPage' => $data['url'],
	) );
}

add_action( 'wp_head', static function (): void {
	if ( ! is_page() || bsc_seo_should_noindex() ) {
		return;
	}
	$kind = bsc_guide_kind();
	if ( ! $kind && ! is_page( 'contact-us' ) ) {
		return;
	}
	$url = get_permalink( get_queried_object_id() );
	$org = bsc_seo_get_organization_schema();
	$data = array(
		'@context'    => 'https://schema.org',
		'url'         => $url,
		'name'        => get_the_title( get_queried_object_id() ),
		'description' => bsc_seo_get_current_description(),
	);
	if ( is_page( 'contact-us' ) ) {
		$data['@type'] = 'Store';
		$data['@id'] = $url . '#showroom';
		$data['name'] = get_bloginfo( 'name' );
		$data['parentOrganization'] = array( '@id' => $org['@id'] );
		$data['address'] = array(
			'@type' => 'PostalAddress', 'streetAddress' => BSC_SHOWROOM_STREET,
			'addressLocality' => 'Bogotá', 'addressCountry' => 'CO',
		);
		$data['telephone'] = '+' . bsc_get_whatsapp_number();
		$data['hasMap'] = bsc_showroom_map_url();
		$data['image'] = bsc_social_preview( null, null ) ?: bsc_seo_get_primary_image_url();
		$data['description'] = 'Visitas para comprar con cita previa. Retiro de pedidos pagados en la web con confirmación previa.';
		$data['openingHoursSpecification'] = array(
			'@type' => 'OpeningHoursSpecification',
			'dayOfWeek' => array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ),
			'opens' => '10:00', 'closes' => '18:00',
		);
	} elseif ( 'service' === $kind ) {
		$data['@type'] = 'Service';
		$data['provider'] = $org;
		$data['areaServed'] = 'Colombia';
		if ( str_contains( get_queried_object()->post_content, '$30.000 COP' ) ) {
			$data['offers'] = array( '@type' => 'Offer', 'price' => '30000', 'priceCurrency' => 'COP', 'url' => $url );
		}
	} elseif ( 'article' === $kind ) {
		$data = bsc_guide_article_schema( get_queried_object(), $data, $org );
	} else {
		$data['@type'] = 'Blog';
		$data['image'] = bsc_guide_image( get_queried_object() );
		$data['inLanguage'] = 'es-CO';
		$data['publisher'] = $org;
	}
	bsc_seo_print_json_ld( $data );
}, 25 );

function bsc_guide_catalog_url(): string {
	$url = get_term_link( 'group-skin-care', 'product_cat' );
	return is_wp_error( $url ) ? home_url( '/shop/' ) : $url;
}

function bsc_guide_selections(): array {
	return array(
		'rutina-skincare-presupuesto' => array( 'rice-water-bright-foaming-cleanser-the-face-shop', 'd-panthenol-barrier-soothing-cream-jumiso', 'aloe-soothing-sun-cream-cosrx' ),
		'protectores-solares-piel-grasa' => array( 'daily-tinted-fluid-sunscreen-beauty-of-joseon', 'relief-sun-aqua-fresh-beauty-of-joseon', 'cotton-soft-sun-stick-tocobo' ),
		'skin1004-o-beauty-of-joseon' => array( 'madagascar-centella-poremizing-deep-cleansing-foam-skin1004', 'green-plum-refreshing-cleanser-beauty-of-joseon' ),
		'rutina-coreana-principiantes' => array( 'green-plum-refreshing-cleanser-beauty-of-joseon', 'd-panthenol-barrier-soothing-cream-jumiso', 'onion-newpair-sunscreen-mini-isntree' ),
		'medicube-cremas' => array( 'pdrn-pink-collagen-capsule-cream-medicube', 'collagen-gel-cream-medicube' ),
		'rutina-coreana-piel-grasa' => array( 'green-plum-refreshing-cleanser-beauty-of-joseon', 'd-panthenol-barrier-soothing-cream-jumiso', 'relief-sun-aqua-fresh-beauty-of-joseon' ),
		'limpiador-gel-o-espuma' => array( 'green-plum-refreshing-cleanser-beauty-of-joseon', 'madagascar-centella-poremizing-deep-cleansing-foam-skin1004', 'rice-water-bright-foaming-cleanser-the-face-shop' ),
		'hidratante-antes-del-maquillaje' => array( 'collagen-gel-cream-medicube', 'd-panthenol-barrier-soothing-cream-jumiso' ),
		'protector-solar-con-color-o-sin-color' => array( 'daily-tinted-fluid-sunscreen-beauty-of-joseon', 'relief-sun-aqua-fresh-beauty-of-joseon' ),
		'neceser-skincare-viaje' => array( 'onion-newpair-sunscreen-mini-isntree', 'green-plum-refreshing-cleanser-beauty-of-joseon' ),
		'precio-skincare-por-mililitro' => array( 'd-panthenol-barrier-soothing-cream-jumiso', 'collagen-gel-cream-medicube' ),
		'rutina-coreana-noche-dos-pasos' => array( 'rice-water-bright-foaming-cleanser-the-face-shop', 'd-panthenol-barrier-soothing-cream-jumiso', 'collagen-gel-cream-medicube' ),
		'skincare-mini-o-tamano-completo' => array( 'onion-newpair-sunscreen-mini-isntree' ),
		'como-usar-tonico-coreano' => array( 'green-plum-refreshing-cleanser-beauty-of-joseon', 'd-panthenol-barrier-soothing-cream-jumiso' ),
		'protector-solar-barra-o-crema' => array( 'cotton-soft-sun-stick-tocobo', 'aloe-soothing-sun-cream-cosrx' ),
		'skincare-para-regalar' => array( 'collagen-gel-cream-medicube', 'pdrn-pink-collagen-capsule-cream-medicube' ),
		'reponer-skincare-agotado' => array( 'green-plum-refreshing-cleanser-beauty-of-joseon', 'madagascar-centella-poremizing-deep-cleansing-foam-skin1004', 'rice-water-bright-foaming-cleanser-the-face-shop' ),
	);
}

/** A direct return path from a product or a category to the matching guide. */
function bsc_guide_related_link( string $slug ): void {
	$category = array(
		'group-skin-care' => 'rutina-coreana-principiantes',
		'sk-marca-medicube' => 'medicube-cremas',
		'sk-marca-round-lab' => 'rutina-coreana-principiantes',
		'sk-marca-abib' => 'skincare-coreano-original',
		'sk-marca-dr-althea' => 'rutina-coreana-principiantes',
		'sk-marca-beauty-of-joseon' => 'skin1004-o-beauty-of-joseon',
		'sk-marca-skin-1004' => 'skin1004-o-beauty-of-joseon',
		'sk-tipo-piel-grasa' => 'protectores-solares-piel-grasa',
		'sk-rutina-s10-protectores-solares-crema' => 'protectores-solares-piel-grasa',
	);
	$guide = $category[ $slug ] ?? '';
	if ( ! $guide ) {
		foreach ( bsc_guide_selections() as $key => $products ) {
			if ( in_array( $slug, $products, true ) ) {
				$guide = $key;
				break;
			}
		}
	}
	if ( $guide && ! is_paged() && ! bsc_seo_has_filter_query() ) {
		$url = bsc_guide_url( 'blog/' . $guide );
		if ( $url ) {
			$page = get_page_by_path( 'blog/' . $guide, OBJECT, array( 'page' ) );
			printf( '<div class="bsc-guide-actions"><a href="%s">%s</a></div>', esc_url( $url ), esc_html( get_the_title( $page ) ) );
		}
	}
}

/** Each guide features only the selected, publicly purchasable options. */
function bsc_guide_products( string $slug ): array {
	$selections = bsc_guide_selections();
	$items = array();
	if ( ! function_exists( 'wc_get_product' ) ) {
		return $items;
	}
	foreach ( $selections[ $slug ] ?? array() as $path ) {
		$post = get_page_by_path( $path, OBJECT, array( 'product' ) );
		$item = $post ? wc_get_product( $post->ID ) : false;
		if ( ! $item || ! $item->is_visible() || ! $item->is_in_stock() || $item->is_on_backorder( 1 )
			|| ! bsc_merchant_center_product_is_feedable( $item ) ) {
			continue;
		}
		$options = bsc_shopping_choices( $item );
		$items[] = array(
			'product' => $item,
			'price'   => $options ? min( array_column( $options, 'price' ) ) : (float) bsc_storefront_price_amount( $item ),
			'options' => $options,
		);
	}
	return $items;
}

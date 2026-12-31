<?php
/**
 * High-intent landing routes (sunscreens, routine by need).
 *
 * Routes stay closed (404 + noindex) until the owner turns them on in BSC > Configuracion.
 * Products come from product categories or tags typed by the owner, never from fixed IDs.
 */
defined( 'ABSPATH' ) || exit;

class BSC_Growth_Intent_Routes {
	public const QUERY_VAR     = 'bsc_intent_route';
	public const OPTION_ON     = 'bsc_growth_routes_enabled';
	public const OPTION_FLUSH  = 'bsc_growth_routes_rewrite';
	public const REWRITE_LEVEL = '1';
	public const OPTION_NOTIFY = 'bsc_growth_routes_notify_enabled';

	public static function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'register_rewrite' ), 20 );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_close_route' ), 1 );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 1001 );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'document_title' ), 20 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/** Route definitions. Copy is neutral: no diagnoses, no promised results. */
	public static function routes(): array {
		return array(
			'protectores-solares' => array(
				'title'      => 'Protectores solares para el día a día',
				'lead'       => 'Elige tu protector entre las referencias que tenemos disponibles hoy, con formato y precio a la vista.',
				'need'       => 'protector-solar',
				'default'    => 'sk-rutina-s10-protectores-solares-crema',
				'kit_title'  => 'Kits con protector',
				'whatsapp'   => 'Hola Bubble Skin Care, quiero que me ayuden a elegir un protector solar.',
				'faq'        => array(
					array( '¿Cómo elijo mi protector?', 'Cuéntanos tu tipo de piel y tu presupuesto por WhatsApp y te sugerimos opciones disponibles.' ),
					array( '¿Qué pasa si mi favorito está agotado?', 'Te mostramos otras referencias disponibles y {notice}.' ),
					array( '¿Cuánto cuesta el envío?', 'El envío es gratis desde {threshold}. Antes de ese valor ves la tarifa de tu ciudad al pagar.' ),
				),
			),
			'piel-grasa'          => array(
				'title'      => 'Rutina para piel grasa',
				'lead'       => 'Productos para una rutina de piel grasa que hoy sí están disponibles, y kits que se ajustan a tu presupuesto.',
				'need'       => 'piel-grasa',
				'default'    => 'sk-tipo-piel-grasa',
				'kit_title'  => 'Kits para piel grasa',
				'whatsapp'   => 'Hola Bubble Skin Care, quiero armar una rutina para piel grasa.',
				'faq'        => array(
					array( '¿Por dónde empiezo?', 'Con pocos productos. Escríbenos y te ayudamos a armar una rutina sencilla dentro de tu presupuesto.' ),
					array( '¿Los kits siempre están?', 'Solo mostramos kits cuando todos sus productos están disponibles. Si uno se agota, lo cambiamos por otro.' ),
					array( '¿Cuánto cuesta el envío?', 'El envío es gratis desde {threshold}. Antes de ese valor ves la tarifa de tu ciudad al pagar.' ),
				),
			),
		);
	}

	public static function enabled(): bool {
		return (bool) get_option( self::OPTION_ON, 0 );
	}

	/** Restock requests on the route. Off by default: the route then says plainly that there is no automatic notice. */
	public static function notify_enabled(): bool {
		return (bool) get_option( self::OPTION_NOTIFY, 0 );
	}

	public static function kit_max_price(): int {
		return max( 0, (int) get_option( 'bsc_growth_routes_kit_max_price', 150000 ) );
	}

	public static function product_limit(): int {
		return max( 1, min( 24, (int) get_option( 'bsc_growth_routes_product_limit', 12 ) ) );
	}

	/** Category or tag slugs the owner chose for a route. */
	public static function term_slugs( string $key ): array {
		$routes = self::routes();
		if ( ! isset( $routes[ $key ] ) ) {
			return array();
		}
		$raw = (string) get_option( 'bsc_growth_route_' . str_replace( '-', '_', $key ) . '_terms', $routes[ $key ]['default'] );

		return array_values( array_filter( array_map( 'sanitize_title', explode( ',', $raw ) ) ) );
	}

	public static function register_rewrite(): void {
		add_rewrite_rule( '^ruta/([a-z0-9-]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );

		if ( self::enabled() && self::REWRITE_LEVEL !== get_option( self::OPTION_FLUSH ) ) {
			flush_rewrite_rules( false );
			update_option( self::OPTION_FLUSH, self::REWRITE_LEVEL, false );
		}
	}

	public static function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	public static function current_key(): string {
		$key = (string) get_query_var( self::QUERY_VAR );

		return isset( self::routes()[ $key ] ) ? $key : '';
	}

	public static function is_route_request(): bool {
		return '' !== (string) get_query_var( self::QUERY_VAR );
	}

	/** An unknown route, or any route while the switch is off, answers 404. */
	public static function maybe_close_route(): void {
		if ( ! self::is_route_request() ) {
			return;
		}
		if ( self::enabled() && '' !== self::current_key() ) {
			return;
		}
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	public static function template_include( string $template ): string {
		if ( self::is_route_request() && self::enabled() && '' !== self::current_key() ) {
			return BSC_Growth_Plugin::path( 'templates/intent-route.php' );
		}

		return $template;
	}

	public static function robots( array $robots ): array {
		if ( ! self::is_route_request() ) {
			return $robots;
		}
		$key = self::current_key();
		if ( ! self::enabled() || '' === $key || empty( self::context( $key )['products'] ) ) {
			$robots['noindex'] = true;
			$robots['nofollow'] = true;
			unset( $robots['index'], $robots['follow'] );
		}

		return $robots;
	}

	public static function document_title( $title ) {
		$key = self::current_key();
		if ( self::enabled() && '' !== $key ) {
			return self::routes()[ $key ]['title'] . ' | ' . get_bloginfo( 'name' );
		}

		return $title;
	}

	public static function enqueue_assets(): void {
		if ( ! self::is_route_request() || ! self::enabled() ) {
			return;
		}
		wp_enqueue_script( 'bsc-growth-intent-route', BSC_Growth_Plugin::url( 'assets/intent-route.js' ), array(), BSC_Growth_Plugin::asset_version( 'assets/intent-route.js' ), true );
		wp_localize_script(
			'bsc-growth-intent-route',
			'bscIntentRoute',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'bsc_growth_action' ),
			)
		);
	}

	/** Query products of the route, split by availability. Reads the _stock_status meta, not the visibility term. */
	private static function query_products( array $slugs, bool $sellable, int $limit ): array {
		if ( empty( $slugs ) ) {
			return array();
		}
		$stock = array(
			'key'     => '_stock_status',
			'value'   => 'outofstock',
			'compare' => $sellable ? '!=' : '=',
		);
		$query = new WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'orderby'                => 'meta_value_num',
				'meta_key'               => 'total_sales',
				'order'                  => 'DESC',
				'meta_query'             => array( $stock ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					'relation' => 'OR',
					array( 'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => $slugs ),
					array( 'taxonomy' => 'product_tag', 'field' => 'slug', 'terms' => $slugs ),
				),
			)
		);
		$items = array();
		foreach ( $query->posts as $id ) {
			$product = wc_get_product( (int) $id );
			if ( ! $product ) {
				continue;
			}
			$in_stock = 'outofstock' !== $product->get_stock_status();
			if ( $sellable && ( ! $in_stock || ! $product->is_purchasable() ) ) {
				continue;
			}
			$items[] = self::product_item( $product );
		}

		return $items;
	}

	private static function product_item( WC_Product $product ): array {
		$format = '';
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! is_callable( array( $attribute, 'get_name' ) ) ) {
				continue;
			}
			$name = (string) $attribute->get_name();
			if ( preg_match( '/formato|tama|size|volumen|contenido/i', $name ) ) {
				$format = trim( wp_strip_all_tags( $product->get_attribute( $name ) ) );
				break;
			}
		}
		$brand = '';
		foreach ( (array) get_the_terms( $product->get_id(), 'product_cat' ) as $term ) {
			if ( $term instanceof WP_Term && str_contains( $term->slug, '-marca' ) ) {
				$brand = $term->name;
				break;
			}
		}

		return array(
			'id'         => $product->get_id(),
			'name'       => wp_strip_all_tags( $product->get_name() ),
			'brand'      => $brand,
			'format'     => $format,
			'permalink'  => get_permalink( $product->get_id() ),
			'image'      => (string) wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ),
			'price_html' => $product->get_price_html(),
			'price'      => (float) $product->get_price(),
			'sku'        => (string) $product->get_sku(),
			'simple'     => $product->is_type( 'simple' ),
			'sellable'   => 'outofstock' !== $product->get_stock_status() && $product->is_purchasable(),
			'partial'    => self::has_sold_out_option( $product ),
		);
	}

	/** A variable product that is on sale but has at least one sold-out option. Nothing is chosen for the shopper. */
	private static function has_sold_out_option( WC_Product $product ): bool {
		if ( ! $product->is_type( 'variable' ) || 'outofstock' === $product->get_stock_status() ) {
			return false;
		}
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( (int) $child_id );
			if ( $child && 'publish' === $child->get_status() && ! $child->is_in_stock() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * GA4 list for the route, in the same shape as the catalog list, so a session that came through
	 * a route can be compared with the usual path by item_list_id. Catalog data only: no shopper data.
	 */
	public static function ga4_list( string $key, array $products ): array {
		if ( ! function_exists( 'bsc_ga4_get_product_item' ) || empty( $products ) ) {
			return array();
		}
		$items = array();
		foreach ( array_values( $products ) as $index => $row ) {
			$product = wc_get_product( (int) $row['id'] );
			if ( ! $product ) {
				continue;
			}
			$item = bsc_ga4_get_product_item( $product, 1, $index );
			if ( function_exists( 'bsc_storefront_price_amount' ) ) {
				$item['price'] = (float) bsc_storefront_price_amount( $product );
			}
			$items[] = $item;
		}

		return $items ? array(
			'currency'       => get_woocommerce_currency(),
			'item_list_id'   => self::list_id( $key ),
			'item_list_name' => self::list_id( $key ),
			'items'          => $items,
		) : array();
	}

	public static function list_id( string $key ): string {
		return 'ruta_' . sanitize_key( str_replace( '-', '_', $key ) );
	}

	/** Custom kits tagged with the route need whose products are all available and fit the budget. */
	private static function query_kits( string $need ): array {
		if ( ! class_exists( 'BSC_Growth_Bundle_Repository' ) ) {
			return array();
		}
		$repo = new BSC_Growth_Bundle_Repository();
		$kits = array();
		foreach ( $repo->get_bundles( 30 ) as $bundle ) {
			if ( 'custom' !== ( $bundle['source'] ?? '' ) || ! in_array( $need, (array) $bundle['needs'], true ) || empty( $bundle['product_ids'] ) ) {
				continue;
			}
			$items = array();
			$total = 0.0;
			foreach ( $bundle['product_ids'] as $product_id ) {
				$product = wc_get_product( (int) $product_id );
				if ( ! $product || 'publish' !== $product->get_status() || 'outofstock' === $product->get_stock_status() || ! $product->is_purchasable() ) {
					continue 2;
				}
				$items[] = self::product_item( $product );
				$total  += (float) $product->get_price();
			}
			if ( $total <= 0 || ( self::kit_max_price() > 0 && $total > self::kit_max_price() ) ) {
				continue;
			}
			$kits[] = array(
				'id'      => $bundle['id'],
				'title'   => $bundle['title'],
				'summary' => $bundle['summary'],
				'items'   => $items,
				'total'   => $total,
				'ids'     => wp_list_pluck( $items, 'id' ),
			);
		}

		return $kits;
	}

	public static function whatsapp_url( string $message ): string {
		$phone = function_exists( 'bsc_get_whatsapp_number' ) ? bsc_get_whatsapp_number() : preg_replace( '/\D/', '', (string) get_option( 'bsc_whatsapp_number', '' ) );

		return 'https://api.whatsapp.com/send?phone=' . $phone . '&text=' . rawurlencode( $message );
	}

	/** Everything the template needs for one route. */
	public static function context( string $key ): array {
		$routes = self::routes();
		if ( ! isset( $routes[ $key ] ) ) {
			return array();
		}
		$route = $routes[ $key ];
		$slugs = self::term_slugs( $key );
		$limit = self::product_limit();

		$threshold = (int) get_option( 'bsc_free_shipping_threshold', 300000 );
		$notify    = self::notify_enabled();
		$faq       = array();
		foreach ( $route['faq'] as $row ) {
			$faq[] = array(
				$row[0],
				strtr(
					$row[1],
					array(
						'{threshold}' => wp_strip_all_tags( BSC_Growth_Plugin::price_html( (float) $threshold ) ),
						'{notice}'    => $notify ? 'puedes pedirnos aviso cuando vuelva' : 'puedes preguntarnos por WhatsApp si va a volver',
					)
				),
			);
		}
		$products = self::query_products( $slugs, true, $limit );

		return array(
			'key'          => $key,
			'title'        => $route['title'],
			'lead'         => $route['lead'],
			'kit_title'    => $route['kit_title'],
			'products'     => $products,
			'list'         => self::ga4_list( $key, $products ),
			'notify'       => $notify,
			'sold_out'     => array_slice( self::query_products( $slugs, false, 4 ), 0, 4 ),
			'kits'         => self::query_kits( $route['need'] ),
			'kit_max'      => self::kit_max_price(),
			'faq'          => $faq,
			'whatsapp_url' => self::whatsapp_url( $route['whatsapp'] ),
			'shop_url'     => BSC_Growth_Plugin::shop_url(),
		);
	}

	/** Restock request when the notice is on; otherwise an honest availability question, with no promise. */
	public static function notify_url( array $item ): string {
		return self::whatsapp_url(
			self::notify_enabled()
				? 'Hola Bubble Skin Care, ¿me avisan cuando vuelva ' . $item['name'] . '?'
				: 'Hola Bubble Skin Care, ' . $item['name'] . ' aparece agotado. ¿Me ayudan a consultar disponibilidad?'
		);
	}
}

<?php
/**
 * BI09: mundo falso alrededor del circuito de compra de la tienda.
 *
 * Carga los archivos reales del tema (`inc/analytics/*.php`) con WordPress, WooCommerce y Meta sustituidos por dobles.
 * El transporte es falso: no abre conexiones, anota cada petición y deja de ser un envío real. Solo para pruebas en CLI.
 *
 * Por defecto lee el tema de este repositorio. `BSC_BI09_THEME` apunta a otra copia con `inc/analytics/` (así se prueban
 * las mutaciones sin tocar el tema).
 *
 * @package BSC_Chat
 */

namespace WooCommerce\Facebook\Events {
	if ( ! class_exists( Event::class ) ) {
		/** Evento de Meta: conserva los datos tal como los arma el tema. */
		class Event {
			/**
			 * Guarda los datos.
			 *
			 * @param array<string,mixed> $data Datos del evento.
			 */
			public function __construct( public array $data ) {}
		}
	}
}

namespace {
	if ( 'cli' !== PHP_SAPI ) {
		exit( 1 );
	}
	defined( 'ABSPATH' ) || define( 'ABSPATH', sys_get_temp_dir() . '/' );
	defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
	defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );

	$GLOBALS['bi09'] = array();

	// Ganchos de WordPress con el recorte de argumentos que hace el real.
	/**
	 * Registra un gancho.
	 *
	 * @param string   $hook Gancho.
	 * @param callable $callback Función.
	 * @param int      $priority Prioridad.
	 * @param int      $args Argumentos aceptados.
	 */
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['bi09_hooks'][ $hook ][ $priority ][] = array( $callback, $args );
		return true;
	}
	/** Alias de add_filter. */
	function add_action( ...$args ) {
		return add_filter( ...$args );
	}
	/**
	 * Quita un gancho.
	 *
	 * @param string   $hook Gancho.
	 * @param callable $callback Función.
	 * @param int      $priority Prioridad.
	 */
	function remove_filter( $hook, $callback, $priority = 10 ) {
		foreach ( $GLOBALS['bi09_hooks'][ $hook ][ $priority ] ?? array() as $i => $item ) {
			if ( $item[0] === $callback ) {
				unset( $GLOBALS['bi09_hooks'][ $hook ][ $priority ][ $i ] );
			}
		}
		return true;
	}
	/** Alias de remove_filter. */
	function remove_action( ...$args ) {
		return remove_filter( ...$args );
	}
	/**
	 * Aplica los filtros de un gancho.
	 *
	 * @param string $hook Gancho.
	 * @param mixed  $value Valor.
	 * @param mixed  ...$args Resto.
	 */
	function apply_filters( $hook, $value, ...$args ) {
		$priorities = $GLOBALS['bi09_hooks'][ $hook ] ?? array();
		ksort( $priorities );
		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as [ $callback, $count ] ) {
				$value = $callback( ...array_slice( array( $value, ...$args ), 0, $count ) );
			}
		}
		return $value;
	}
	/**
	 * Dispara una acción.
	 *
	 * @param string $hook Gancho.
	 * @param mixed  ...$args Argumentos.
	 */
	function do_action( $hook, ...$args ) {
		$priorities = $GLOBALS['bi09_hooks'][ $hook ] ?? array();
		ksort( $priorities );
		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as [ $callback, $count ] ) {
				$callback( ...array_slice( $args, 0, $count ) );
			}
		}
	}

	/** Salida anticipada de una respuesta JSON (el real termina el proceso). */
	final class Bi09JsonExit extends RuntimeException {}

	// Utilidades de WordPress que usa el circuito.
	/** Peticiones AJAX. */
	function wp_doing_ajax() {
		return false;
	}
	/** Contexto de tarea programada. */
	function wp_doing_cron() {
		return (bool) ( $GLOBALS['bi09']['cron'] ?? false );
	}
	/** Administración. */
	function is_admin() {
		return false;
	}
	/**
	 * Parte de una URL.
	 *
	 * @param string $url URL.
	 * @param int    $part Parte.
	 */
	function wp_parse_url( $url, $part = -1 ) {
		return parse_url( $url, $part );
	}
	/**
	 * JSON.
	 *
	 * @param mixed $value Valor.
	 * @param int   $flags Opciones.
	 */
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
	/**
	 * Etiqueta con datos: se anota en vez de imprimirse.
	 *
	 * @param string              $data Contenido.
	 * @param array<string,mixed> $attrs Atributos.
	 */
	function wp_print_inline_script_tag( $data, $attrs = array() ) {
		$GLOBALS['bi09']['tags'][] = array(
			'id'   => (string) ( $attrs['id'] ?? '' ),
			'data' => json_decode( $data, true ),
		);
	}
	/**
	 * Etiqueta con datos como texto.
	 *
	 * @param string              $data Contenido.
	 * @param array<string,mixed> $attrs Atributos.
	 */
	function wp_get_inline_script_tag( $data, $attrs = array() ) {
		return '<script id="' . ( $attrs['id'] ?? '' ) . '">' . $data . '</script>';
	}
	/** Respuesta de error. */
	function wp_send_json_error( $data = null, $status = 200 ) {
		throw new Bi09JsonExit( 'error:' . $status );
	}
	/** Respuesta correcta. */
	function wp_send_json_success( $data = null ) {
		throw new Bi09JsonExit( 'ok' );
	}
	/** Sal del sitio. */
	function wp_salt( $scheme = 'auth' ) {
		return 'bi09-test-only-key';
	}
	/** Quita un script. */
	function wp_dequeue_script( $handle ) {}
	/** Quita etiquetas. */
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
	/** Decimales de precio. */
	function wc_get_price_decimals() {
		return 0;
	}
	/** Precio a mostrar. */
	function wc_get_price_to_display( $product ) {
		return 0.0;
	}
	/** Términos de un producto. */
	function get_the_terms( $id, $taxonomy ) {
		return false;
	}
	/** Comprobación de error de WordPress. */
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
	/** Opciones. */
	function get_option( $name, $default = false ) {
		return $GLOBALS['bi09']['options'][ $name ] ?? $default;
	}
	/** Clave limpia. */
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	/** Texto limpio. */
	function sanitize_text_field( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
	/** Quita barras. */
	function wp_unslash( $value ) {
		return $value;
	}
	/** Entero positivo. */
	function absint( $value ) {
		return abs( (int) $value );
	}
	/** Variable de consulta. */
	function get_query_var( $name ) {
		return $GLOBALS['bi09']['query'][ $name ] ?? '';
	}
	/** Punto final de WooCommerce. */
	function is_wc_endpoint_url( $endpoint = '' ) {
		return $endpoint === ( $GLOBALS['bi09']['endpoint'] ?? '' );
	}
	/** Página de producto. */
	function is_product() {
		return false;
	}
	/** Carrito. */
	function is_cart() {
		return false;
	}
	/** Pago. */
	function is_checkout() {
		return false;
	}
	/** Categoría. */
	function is_shop() {
		return false;
	}
	function is_product_category() {
		return false;
	}
	/** Búsqueda. */
	function is_search() {
		return false;
	}
	/**
	 * Añade parámetros a una URL.
	 *
	 * @param array<string,string> $args Parámetros.
	 * @param string               $url URL.
	 */
	function add_query_arg( $args, $url ) {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
	/** URL de pago. */
	function wc_get_checkout_url() {
		return 'https://shop.example/checkout/';
	}
	/** Registro de WooCommerce. */
	function wc_get_logger() {
		return new class() {
			/**
			 * Anota un aviso.
			 *
			 * @param string              $message Mensaje.
			 * @param array<string,mixed> $data Datos.
			 */
			public function warning( $message, $data = array() ) {
				$GLOBALS['bi09']['log'][] = $message;
			}
		};
	}
	/** Pedido por ID. */
	function wc_get_order( $id ) {
		return $GLOBALS['bi09']['orders'][ (int) $id ] ?? null;
	}
	/** Entorno de Wompi. */
	function bsc_wompi_environment() {
		return $GLOBALS['bi09']['env'] ?? 'prod';
	}
	/** Pasarela de Wompi. */
	function bsc_is_wompi_gateway_id( $id ) {
		return in_array( (string) $id, array( 'wompi', 'wompi_wwp' ), true );
	}
	/** Dato temporal (permisos). */
	function get_transient( $key ) {
		return $GLOBALS['bi09']['transients'][ $key ] ?? false;
	}
	/** Guarda un dato temporal. */
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['bi09']['transients'][ $key ] = $value;
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['bi09']['transients'][ $key ] );
		return true;
	}
	/** ¿Hay una acción pendiente? */
	function as_has_scheduled_action( $hook, $args = array(), $group = '' ) {
		foreach ( $GLOBALS['bi09']['jobs'] ?? array() as $job ) {
			if ( $job['hook'] === $hook && $job['args'] === $args ) {
				return true;
			}
		}
		return false;
	}
	/** Programa una acción. */
	function as_schedule_single_action( $time, $hook, $args = array(), $group = '', $unique = false ) {
		$GLOBALS['bi09']['jobs'][] = array(
			'hook' => $hook,
			'args' => $args,
		);
		return 1;
	}
	/** Respaldo de WP-Cron: no debería usarse con el programador de acciones. */
	function wp_next_scheduled( $hook, $args = array() ) {
		return false;
	}
	/** Respaldo de WP-Cron. */
	function wp_schedule_single_event( $time, $hook, $args = array() ) {
		$GLOBALS['bi09']['jobs'][] = array(
			'hook' => $hook,
			'args' => $args,
		);
		return true;
	}
	/** Código de respuesta HTTP. */
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
	/**
	 * Transporte falso: pasa por `pre_http_request` como el real y solo anota. Nunca abre una conexión.
	 *
	 * @param string              $url URL.
	 * @param array<string,mixed> $args Opciones.
	 */
	function bi09_http( string $url, array $args ) {
		$args += array( 'method' => 'POST' );
		$pre   = apply_filters( 'pre_http_request', false, $args, $url );
		if ( false !== $pre ) {
			$GLOBALS['bi09']['blocked'][] = $url;
			return $pre;
		}
		$host = (string) parse_url( $url, PHP_URL_HOST );
		$kind = 'graph.facebook.com' === $host ? 'meta' : ( 'www.google-analytics.com' === $host ? 'ga4' : 'other' );
		$GLOBALS['bi09']['http'][] = array(
			'kind' => $kind,
			'url'  => $url,
			'body' => json_decode( (string) ( $args['body'] ?? '' ), true ),
		);
		if ( 'other' === $kind ) {
			return new WP_Error( 'bi09_unexpected_host', $host );
		}
		$script = &$GLOBALS['bi09']['status'][ $kind ];
		$code   = is_array( $script ) && $script ? array_shift( $script ) : ( 'ga4' === $kind ? 204 : 200 );
		return 0 === $code ? new WP_Error( 'bi09_unreachable', 'sin red' ) : array( 'response' => array( 'code' => $code ) );
	}
	/**
	 * Envío HTTP de WordPress.
	 *
	 * @param string              $url URL.
	 * @param array<string,mixed> $args Opciones.
	 */
	function wp_remote_post( $url, $args = array() ) {
		return bi09_http( (string) $url, array( 'method' => 'POST' ) + $args );
	}
	/** Los demás envíos no existen en este circuito. */
	function wp_remote_get( $url, $args = array() ) {
		throw new RuntimeException( 'wp_remote_get no debe usarse: ' . $url );
	}
	/** Envío general. */
	function wp_remote_request( $url, $args = array() ) {
		throw new RuntimeException( 'wp_remote_request no debe usarse: ' . $url );
	}
	/** Meta para WooCommerce. */
	function facebook_for_woocommerce() {
		static $api = null;
		$api ??= new class() {
			/** Conexión. */
			public function get_connection_handler() {
				return $this;
			}
			/** Conectado. */
			public function is_connected() {
				return true;
			}
			/** Integración. */
			public function get_integration() {
				return $this;
			}
			/** ID del Pixel. */
			public function get_facebook_pixel_id() {
				return (string) ( $GLOBALS['bi09']['pixel'] ?? '' );
			}
			/** API. */
			public function get_api() {
				return $this;
			}
			/**
			 * Envío de eventos de Pixel por servidor.
			 *
			 * @param string $pixel Pixel.
			 * @param array  $events Eventos.
			 */
			public function send_pixel_events( $pixel, $events ) {
				$data = array();
				foreach ( $events as $event ) {
					$data[] = $event->data;
				}
				$response = bi09_http( 'https://graph.facebook.com/v23.0/' . $pixel . '/events', array( 'body' => json_encode( array( 'data' => $data ) ) ) );
				$ok       = is_array( $response ) && 200 === $response['response']['code'];
				return new class( $ok ? count( $data ) : 0, ! $ok ) {
					/**
					 * Respuesta.
					 *
					 * @param int  $events_received Recibidos.
					 * @param bool $error Con error.
					 */
					public function __construct( public int $events_received, private bool $error ) {}
					/** ¿Error de la API? */
					public function has_api_error() {
						return $this->error;
					}
				};
			}
		};
		return $api;
	}

	/** Error de WordPress. */
	class WP_Error {
		/**
		 * Crea el error.
		 *
		 * @param string $code Código.
		 * @param string $message Mensaje.
		 */
		public function __construct( public string $code = '', public string $message = '' ) {}
	}
	/** Bloqueo: aquí corre directo. */
	class BSC_DB_Lock {
		/**
		 * Ejecuta bajo bloqueo.
		 *
		 * @param string   $resource Recurso.
		 * @param callable $callback Función.
		 * @param int      $timeout Espera.
		 */
		public static function run( $resource, $callback, $timeout = 5 ) {
			return $callback();
		}
	}
	/** Clase que comprueba la existencia de WooCommerce. */
	class WooCommerce {}
	/** Devolución. */
	class WC_Abstract_Order {}
	/** Devolución. */
	class WC_Order_Refund extends WC_Abstract_Order {}
	/** Seguimiento de Meta. */
	class WC_Facebookcommerce_EventsTracker {}
	/** Producto. */
	class WC_Product {
		/**
		 * Producto.
		 *
		 * @param array<string,mixed> $line Línea del fixture.
		 */
		public function __construct( private array $line ) {}
		/** ID. */
		public function get_id() {
			return $this->line['product_id'];
		}
		/** SKU. */
		public function get_sku() {
			return $this->line['sku'];
		}
		/** Nombre. */
		public function get_name() {
			return $this->line['name'];
		}
		/** Meta. */
		public function get_meta( $key, $single = true ) {
			return '';
		}
	}
	/** Identificadores de catálogo de Meta para WooCommerce. */
	class WC_Facebookcommerce_Utils {
		/** ID de catálogo. */
		public static function get_fb_retailer_id( $product ) {
			return 'catalog-' . $product->get_id();
		}
	}
	/** Línea de pedido. */
	class Bi09Item {
		/**
		 * Línea.
		 *
		 * @param array<string,mixed> $line Línea del fixture.
		 */
		public function __construct( private array $line ) {}
		/** Producto. */
		public function get_product() {
			return new WC_Product( $this->line );
		}
		/** Unidades. */
		public function get_quantity() {
			return $this->line['qty'];
		}
		/** Total de la línea. */
		public function get_total() {
			return $this->line['total'];
		}
		/** Nombre. */
		public function get_name() {
			return $this->line['name'];
		}
		/** Variación. */
		public function get_variation_id() {
			return $this->line['variation_id'];
		}
		/** Producto. */
		public function get_product_id() {
			return $this->line['product_id'];
		}
		/** Meta de la línea. */
		public function get_meta( $key, $single = true ) {
			return '';
		}
	}
	/** Pedido de WooCommerce. Los datos personales son centinelas: si salen en una carga, la prueba lo ve. */
	class WC_Order extends WC_Abstract_Order {
		/** @var array<string,mixed> */
		public array $meta = array();
		public string $state = 'pending';
		public string $transaction = '';
		public ?DateTimeImmutable $paid = null;
		/**
		 * Pedido.
		 *
		 * @param array<string,mixed> $spec Pedido del fixture.
		 */
		public function __construct( public array $spec ) {}
		/** ID. */
		public function get_id() {
			return $this->spec['id'];
		}
		/** Número visible. */
		public function get_order_number() {
			return $this->spec['number'];
		}
		/** Tipo. */
		public function get_type() {
			return 'shop_order';
		}
		/** Origen. */
		public function get_created_via() {
			return $this->spec['created_via'];
		}
		/** Pasarela. */
		public function get_payment_method() {
			return $this->spec['gateway'];
		}
		/** Estado. */
		public function has_status( $statuses ) {
			return in_array( $this->state, (array) $statuses, true );
		}
		/** ¿Espera pago? */
		public function needs_payment() {
			return 'pending' === $this->state;
		}
		/** ¿Pagado según WooCommerce? */
		public function is_paid() {
			return in_array( $this->state, array( 'processing', 'completed' ), true );
		}
		/** Fecha de pago. */
		public function get_date_paid() {
			return $this->paid;
		}
		/** Transacción. */
		public function get_transaction_id() {
			return $this->transaction;
		}
		/** Clave. */
		public function get_order_key() {
			return 'wc_order_bi09_' . $this->spec['id'];
		}
		/** Relee. */
		public function read_meta_data( $force = false ) {}
		/** Guarda. */
		public function save_meta_data() {}
		/** Lee un meta. */
		public function get_meta( $key, $single = true ) {
			return $this->meta[ $key ] ?? '';
		}
		/** Escribe un meta. */
		public function update_meta_data( $key, $value ) {
			$this->meta[ $key ] = $value;
		}
		/** Borra un meta. */
		public function delete_meta_data( $key ) {
			unset( $this->meta[ $key ] );
		}
		/** Total. */
		public function get_total() {
			return (string) $this->spec['total'];
		}
		/** Impuestos. */
		public function get_total_tax() {
			return (string) $this->spec['tax'];
		}
		/** Envío. */
		public function get_shipping_total() {
			return (string) $this->spec['shipping'];
		}
		/** Cupones. */
		public function get_coupon_codes() {
			return array();
		}
		/** Moneda. */
		public function get_currency() {
			return 'COP';
		}
		/** IP. */
		public function get_customer_ip_address() {
			return '192.0.2.1';
		}
		/** Agente. */
		public function get_customer_user_agent() {
			return 'Mozilla/5.0 (prueba)';
		}
		/** Correo: centinela. */
		public function get_billing_email() {
			return 'ana.sentinela@example.invalid';
		}
		/** Teléfono: centinela. */
		public function get_billing_phone() {
			return '3000000000';
		}
		/** Dirección: centinela. */
		public function get_billing_address_1() {
			return 'Calle Falsa 123 sentinela';
		}
		/** Nota del cliente: centinela. */
		public function get_customer_note() {
			return 'Nota de cliente sentinela';
		}
		/** Líneas. */
		public function get_items() {
			return array_map( static fn( array $line ) => new Bi09Item( $line ), $this->spec['items'] );
		}
	}

	// Ruta de los archivos del tema que se prueban.
	$bi09_theme = realpath( (string) getenv( 'BSC_BI09_THEME' ) ?: dirname( __DIR__, 4 ) );
	if ( false === $bi09_theme || ! is_file( $bi09_theme . '/inc/analytics/meta-purchase.php' ) ) {
		fwrite( STDERR, "BI09: no se encontró el tema.\n" );
		exit( 1 );
	}
	foreach ( array( 'consent', 'orders', 'ga4', 'ga4-delivery', 'meta-purchase' ) as $bi09_file ) {
		require $bi09_theme . '/inc/analytics/' . $bi09_file . '.php';
	}
	unset( $bi09_theme, $bi09_file );

	/** Funciones públicas del mundo falso. Cada una empieza con `bi09_`. */

	/**
	 * Estado limpio: pedidos, permisos, cola, transporte y cookies. Los ganchos del tema se conservan.
	 *
	 * @param array<string,mixed> $fixture Fixture.
	 */
	function bi09_reset( array $fixture ): void {
		$GLOBALS['bi09'] = array(
			'orders'     => array(),
			'transients' => array(),
			'jobs'       => array(),
			'http'       => array(),
			'blocked'    => array(),
			'tags'       => array(),
			'log'        => array(),
			'status'     => array(
				'meta' => array(),
				'ga4'  => array(),
			),
			'env'        => 'prod',
			'cron'       => false,
			'pixel'      => $fixture['pixel_id'],
			'options'    => array( 'bsc_ga4_measurement_id' => $fixture['measurement_id'] ),
			'query'      => array(),
			'endpoint'   => '',
		);
		putenv( 'BSC_GA4_API_SECRET=bi09-fixture-secret' );
		$_COOKIE                   = array();
		$_POST                     = array();
		$_GET                      = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	/**
	 * Crea un pedido pendiente a partir del fixture.
	 *
	 * @param array<string,mixed> $spec Pedido.
	 */
	function bi09_order( array $spec ): WC_Order {
		$order                                    = new WC_Order( $spec );
		$GLOBALS['bi09']['orders'][ $spec['id'] ] = $order;
		return $order;
	}

	/**
	 * La clienta paga en el sitio: cookies, formulario y las funciones reales de captura de permisos del tema.
	 *
	 * @param WC_Order            $order Pedido.
	 * @param array<string,mixed> $shopper Datos de la clienta del fixture.
	 * @param array<string,bool>  $consent `meta` y `analytics`.
	 */
	function bi09_checkout( WC_Order $order, array $shopper, array $consent ): void {
		bi09_cookies( $shopper, $consent );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'bsc_ga4_client_id'  => $shopper['client_id'],
			'bsc_ga4_session_id' => (string) ( time() - $shopper['session_age_seconds'] ),
		);
		bsc_meta_capture_purchase_consent( $order );
		bsc_ga4_capture_order_context( $order );
	}

	/**
	 * Cookies de la clienta.
	 *
	 * @param array<string,mixed> $shopper Datos de la clienta.
	 * @param array<string,bool>  $consent `meta` y `analytics`.
	 */
	function bi09_cookies( array $shopper, array $consent ): void {
		$_COOKIE = array(
			'bsc_meta_consent'          => ! empty( $consent['meta'] ) ? 'granted' : 'denied',
			'bsc_meta_purchase_consent' => $shopper['meta_receipt'],
			'bsc_analytics_consent'     => ! empty( $consent['analytics'] ) ? 'granted' : 'denied',
			'bsc_ga4_order_consent'     => $shopper['ga4_receipt'],
			'_fbp'                      => $shopper['fbp'],
			'_fbc'                      => $shopper['fbc'],
		);
	}

	/**
	 * Wompi aprueba: el estado, la fecha de pago y la transacción verificada.
	 *
	 * @param WC_Order $order Pedido.
	 * @param bool     $matching Si la transacción guardada coincide con la aprobada.
	 * @param bool     $proof Si el pedido guarda un ID de transacción.
	 */
	function bi09_pay( WC_Order $order, bool $matching = true, bool $proof = true ): void {
		$order->state       = 'processing';
		$order->paid        = new DateTimeImmutable( '@' . (int) ( time() - $order->spec['paid_hours_ago'] * 3600 ) );
		$order->transaction = $proof ? 'wompi-txn-' . $order->get_id() : '';
		$order->update_meta_data( '_bsc_wompi_approved_id', $matching ? 'wompi-txn-' . $order->get_id() : 'otra-transaccion' );
	}

	/**
	 * Ejecuta toda la cola programada como la ejecutaría una tarea (con el contexto de cron).
	 *
	 * @return int Trabajos ejecutados.
	 */
	function bi09_drain(): int {
		$ran                       = 0;
		$GLOBALS['bi09']['cron']   = true;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_COOKIE                   = array();
		while ( $GLOBALS['bi09']['jobs'] && $ran < 40 ) {
			$job = array_shift( $GLOBALS['bi09']['jobs'] );
			do_action( $job['hook'], ...$job['args'] );
			++$ran;
		}
		$GLOBALS['bi09']['cron'] = false;
		return $ran;
	}

	/**
	 * La clienta abre la página de gracias (o la recarga): imprime lo que el navegador recibiría.
	 *
	 * @param WC_Order            $order Pedido.
	 * @param array<string,mixed> $shopper Datos de la clienta.
	 * @param array<string,bool>  $consent Permisos actuales.
	 * @return array{meta:array<int,array<string,mixed>>,ga4:array<int,array<string,mixed>>}
	 */
	function bi09_thankyou( WC_Order $order, array $shopper, array $consent ): array {
		bi09_cookies( $shopper, $consent );
		$_SERVER['REQUEST_METHOD']                = 'GET';
		$_GET                                     = array(
			BSC_META_PRIVATE_VIEW => '1',
			'key'                 => $order->get_order_key(),
		);
		$GLOBALS['bi09']['query']['order-received'] = $order->get_id();
		$GLOBALS['bi09']['endpoint']                = 'order-received';
		$GLOBALS['bi09']['tags']                    = array();
		do_action( 'woocommerce_thankyou', $order->get_id() );
		return bi09_browser_events();
	}

	/** Eventos ofrecidos al navegador en la vista actual. */
	function bi09_browser_events(): array {
		ob_start();
		bsc_ga4_output_page_events();
		$html = (string) ob_get_clean();
		$ga4  = array();
		if ( preg_match_all( '#<script id="bsc-ga4-page">(.*?)</script>#s', $html, $found ) ) {
			foreach ( $found[1] as $json ) {
				$ga4[] = json_decode( $json, true );
			}
		}
		$meta = array();
		foreach ( $GLOBALS['bi09']['tags'] as $tag ) {
			if ( 'bsc-meta-purchase' === $tag['id'] ) {
				$meta[] = $tag['data'];
			}
		}
		return array(
			'meta' => $meta,
			'ga4'  => $ga4,
		);
	}

	/** Simula la siguiente vista sin llave de pedido, fuera de la caché pública. */
	function bi09_return_to_store(): array {
		$_GET                       = array( BSC_META_PRIVATE_VIEW => '1' );
		$GLOBALS['bi09']['query']    = array();
		$GLOBALS['bi09']['endpoint'] = '';
		$GLOBALS['bi09']['tags']     = array();
		bsc_meta_resume_wompi_purchase();
		return bi09_browser_events();
	}

	/**
	 * Retira el permiso en el navegador (cookies y llamadas de revocación del tema).
	 *
	 * @param array<string,mixed> $shopper Datos de la clienta.
	 */
	function bi09_revoke( array $shopper ): void {
		bi09_cookies( $shopper, array() );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		foreach ( array( 'bsc_meta_revoke_purchase_consent', 'bsc_ga4_revoke_order_consent' ) as $function ) {
			try {
				$function();
			} catch ( Bi09JsonExit $exit ) {
				continue;
			}
		}
	}

	/**
	 * Peticiones registradas por transporte.
	 *
	 * @param string $kind `meta` o `ga4`.
	 * @return array<int,array<string,mixed>>
	 */
	function bi09_sent( string $kind ): array {
		return array_values( array_filter( $GLOBALS['bi09']['http'], static fn( array $call ): bool => $call['kind'] === $kind ) );
	}

	/**
	 * Eventos que Meta recibió por servidor.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	function bi09_meta_events(): array {
		$events = array();
		foreach ( bi09_sent( 'meta' ) as $call ) {
			foreach ( $call['body']['data'] ?? array() as $event ) {
				$events[] = $event;
			}
		}
		return $events;
	}
}

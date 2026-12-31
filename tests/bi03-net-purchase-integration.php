<?php
/**
 * BI-03: anuncio → chat → compra web → dos avisos de Wompi → Pixel, CAPI y GA4 → devolución.
 *
 * WooCommerce local real (HPOS y MySQL). Wompi, Meta y GA4 se interceptan con `pre_http_request`:
 * ninguna petición sale de la máquina. Meta for WooCommerce no está instalado en local, así que su API
 * se sustituye por un doble mínimo que publica con `wp_remote_post` y pasa por la puerta de permiso del tema.
 * Correos, colas y cron quedan en memoria. Los datos son sintéticos y se borran aunque la prueba falle.
 * Ejecutar solo con BSC_LOCAL_INTEGRATION=1 contra bsc.local.
 */

namespace WooCommerce\Facebook\Events {
	if ( ! class_exists( Event::class, false ) ) {
		/** Doble del evento de Meta: conserva los datos tal como los arma el tema. */
		class Event {
			public function __construct( public array $data ) {}
		}
	}
}

namespace {
	if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
		exit( 1 );
	}
	putenv( 'BSC_GA4_API_SECRET=local-bi03-fixture' );

	$bi03 = array(
		'wompi'   => array(),  // Transacciones sintéticas que devuelve la API falsa.
		'capi'    => array(),  // Cuerpos aceptados por el colector de Meta.
		'ga4'     => array(),  // Cuerpos aceptados por el colector de GA4.
		'blocked' => array(),  // Hosts rechazados (cualquier otra salida).
		'denied'  => 0,        // Envíos a Meta que la puerta de permiso rechazó.
		'jobs'    => array(),  // Colas de Action Scheduler y WP-Cron, en memoria.
		'mails'   => 0,
	);

	/** Único transporte HTTP del proceso. Nunca abre una conexión. */
	function bi03_http( $pre, $args, $url ) {
		global $bi03;
		$host = strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) );
		$path = (string) parse_url( (string) $url, PHP_URL_PATH );
		if ( in_array( $host, array( 'production.wompi.co', 'sandbox.wompi.co' ), true ) && preg_match( '~^/v1/transactions/(local-qa-bi03-[A-Za-z0-9_-]+)$~D', $path, $match ) ) {
			$tx = $bi03['wompi'][ $match[1] ] ?? null;
			return array( 'headers' => array(), 'cookies' => array(), 'response' => array( 'code' => $tx ? 200 : 404, 'message' => '' ), 'body' => wp_json_encode( array( 'data' => $tx ) ) );
		}
		if ( 'graph.facebook.com' === $host && preg_match( '~^/v\d+(?:\.\d+)?/\d+/events$~D', $path ) ) {
			// La misma puerta que el tema aplica a toda conversión; aquí se evalúa antes de aceptar.
			$gate = bsc_meta_gate_conversion_requests( false, (array) $args, (string) $url );
			if ( is_wp_error( $gate ) ) {
				++$bi03['denied'];
				return $gate;
			}
			$bi03['capi'][] = json_decode( (string) $args['body'], true );
			return array( 'headers' => array(), 'cookies' => array(), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '{"events_received":1}' );
		}
		if ( 'www.google-analytics.com' === $host && '/mp/collect' === $path ) {
			$bi03['ga4'][] = json_decode( (string) $args['body'], true );
			return array( 'headers' => array(), 'cookies' => array(), 'response' => array( 'code' => 204, 'message' => 'No Content' ), 'body' => '' );
		}
		$bi03['blocked'][] = $host;
		return new WP_Error( 'bi03_network_blocked' );
	}

	/** Meta for WooCommerce no existe en local: doble con la misma forma pública que usa el tema. */
	function facebook_for_woocommerce() {
		static $plugin = null;
		return $plugin ??= new class() {
			public function get_connection_handler() { return $this; }
			public function is_connected() { return true; }
			public function get_integration() { return $this; }
			public function get_facebook_pixel_id() { return '1000000000000003'; }
			public function get_api() { return $this; }
			public function send_pixel_events( $pixel, array $events ) {
				$response = wp_remote_post(
					'https://graph.facebook.com/v23.0/' . $pixel . '/events',
					array( 'method' => 'POST', 'body' => wp_json_encode( array( 'data' => array_map( static fn( $event ) => $event->data, $events ) ) ) )
				);
				if ( is_wp_error( $response ) ) {
					return null;
				}
				$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				return new class( (int) ( $body['events_received'] ?? 0 ) ) {
					public function __construct( public int $events_received ) {}
					public function has_api_error() { return false; }
				};
			}
		};
	}
	if ( ! class_exists( 'WC_Facebookcommerce_Utils', false ) ) {
		class WC_Facebookcommerce_Utils {
			public static function get_fb_retailer_id( $product ) { return 'bi03_' . $product->get_id(); }
		}
	}

	// Antes de cargar WordPress: sin red, sin correo, sin colas persistentes.
	$bi03_hook = static fn( $fn, int $args = 1 ) => array( 'function' => $fn, 'accepted_args' => $args );
	$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = $bi03_hook( static fn() => new WP_Error( 'bi03_offline' ), 0 );
	$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = $bi03_hook( static function () { ++$GLOBALS['bi03']['mails']; return true; }, 0 );
	$GLOBALS['wp_filter']['action_scheduler_allow_async_request_runner'][ PHP_INT_MAX ][] = $bi03_hook( '__return_false', 0 );
	$GLOBALS['wp_filter']['pre_option_woocommerce_allow_tracking'][ PHP_INT_MAX ][] = $bi03_hook( static fn() => 'no', 0 );
	$GLOBALS['wp_filter']['pre_option_bsc_sale_backup_settings'][ PHP_INT_MAX ][] = $bi03_hook( static fn() => array(), 0 );
	require dirname( __DIR__, 4 ) . '/wp-load.php';
	if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) || ! preg_match( '/^(?:localhost|127\.0\.0\.1)(?::\d+)?$/D', DB_HOST ) ) {
		exit( 2 );
	}
	// El colector va al final de la cadena: decide la respuesta de cada petición después de las
	// demás protecciones de red locales y de la puerta de permiso de Meta.
	add_filter( 'pre_http_request', 'bi03_http', PHP_INT_MAX, 3 );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	add_filter( 'woocommerce_defer_transactional_emails', '__return_false', PHP_INT_MAX );
	foreach ( WC()->mailer()->get_emails() as $bi03_email ) {
		add_filter( 'woocommerce_email_enabled_' . $bi03_email->id, '__return_false', PHP_INT_MAX );
	}
	add_filter( 'pre_option_bsc_ga4_measurement_id', static fn(): string => 'G-BI03FIXTURE' );
	foreach ( array( 'pre_as_schedule_single_action' => 3, 'pre_as_enqueue_async_action' => 2 ) as $bi03_filter => $bi03_pos ) {
		add_filter( $bi03_filter, static function ( $pre, ...$rest ) use ( $bi03_pos ) {
			$hook = $rest[ $bi03_pos - 2 ];
			$GLOBALS['bi03']['jobs'][] = array( $hook, array_values( (array) $rest[ $bi03_pos - 1 ] ) );
			return 1;
		}, PHP_INT_MAX, 7 );
	}
	add_filter( 'pre_schedule_event', static function ( $pre, $event ) {
		$GLOBALS['bi03']['jobs'][] = array( $event->hook, array_values( (array) $event->args ) );
		return true;
	}, PHP_INT_MAX, 2 );
	add_filter( 'pre_get_scheduled_event', static fn() => false, PHP_INT_MAX );
	// El buzón de Wompi de producción queda en memoria: la base local no se toca.
	$bi03_inbox = array();
	add_filter( 'pre_option_bsc_wompi_inbox_v1_prod', static function () use ( &$bi03_inbox ) { return $bi03_inbox; }, PHP_INT_MAX );
	add_filter( 'pre_update_option_bsc_wompi_inbox_v1_prod', static function ( $value, $old ) use ( &$bi03_inbox ) {
		$bi03_inbox = $value;
		return $old;
	}, PHP_INT_MAX, 2 );

	$bi03_checks = 0;
	function bi03_check( bool $ok, string $label ): void {
		++$GLOBALS['bi03_checks'];
		if ( ! $ok ) {
			throw new RuntimeException( $label );
		}
		echo 'PASS ' . $label . PHP_EOL;
	}

	/** Ejecuta, como lo haría el cron, los trabajos de Meta y GA4 que quedaron en la cola en memoria. */
	function bi03_run_jobs(): int {
		$ran = 0;
		$cookies = $_COOKIE;
		$_COOKIE = array();
		add_filter( 'wp_doing_cron', '__return_true' );
		try {
			for ( $guard = 0; $guard < 20; ++$guard ) {
				$pending = array_filter( $GLOBALS['bi03']['jobs'], static fn( $job ) => in_array( $job[0], array( 'bsc_meta_send_wompi_purchase', 'bsc_ga4_deliver_order_event' ), true ) );
				if ( ! $pending ) {
					break;
				}
				$GLOBALS['bi03']['jobs'] = array_values( array_diff_key( $GLOBALS['bi03']['jobs'], $pending ) );
				foreach ( $pending as $job ) {
					do_action( $job[0], ...$job[1] );
					++$ran;
				}
			}
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
			$_COOKIE = $cookies;
		}
		return $ran;
	}

	function bi03_event( object $tx, string $secret ): string {
		$event = (object) array(
			'event'       => 'transaction.updated',
			'environment' => 'prod',
			'timestamp'   => time(),
			'data'        => (object) array( 'transaction' => $tx ),
			'signature'   => (object) array( 'properties' => array( 'transaction.id', 'transaction.status', 'transaction.amount_in_cents' ) ),
		);
		$event->signature->checksum = hash( 'sha256', $tx->id . $tx->status . $tx->amount_in_cents . $event->timestamp . $secret );
		return wp_json_encode( $event );
	}

	/** Salida del navegador en una vista: el JSON `bsc-meta-purchase` que lee js/analytics.js. */
	function bi03_pixel_payloads( string $html ): array {
		preg_match_all( '~<script[^>]*id="bsc-meta-purchase"[^>]*>(.*?)</script>~s', $html, $found );
		return array_map( static fn( $json ) => json_decode( $json, true ), $found[1] );
	}

	function bi03_thankyou( WC_Order $order ): array {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/checkout/order-received/' . $order->get_id() . '/?key=' . $order->get_order_key();
		$_GET = array( 'key' => $order->get_order_key() );
		ob_start();
		bsc_meta_render_wompi_purchase( $order->get_id() );
		$confirmation = ob_get_clean();
		// js/analytics.js recarga la siguiente vista pública como vista privada para Meta.
		$_SERVER['REQUEST_URI'] = '/?' . BSC_META_PRIVATE_VIEW . '=1';
		$_GET = array( BSC_META_PRIVATE_VIEW => '1' );
		ob_start();
		bsc_meta_resume_wompi_purchase();
		$next = ob_get_clean();
		$_GET = array();
		return array( bi03_pixel_payloads( $confirmation ), bi03_pixel_payloads( $next ) );
	}

	function bi03_reports( string $day, array $links ): array {
		bsc_business_load();
		$zone  = wp_timezone();
		$start = new DateTimeImmutable( $day . ' 00:00:00', $zone );
		$store = BSC_Business_Store::collect( $start, $start->modify( '+1 day' ) );
		return array(
			'sales'    => bsc_metrics_period_sales( $day, $day ),
			'campaign' => bsc_campaign_results( $links ),
			'ledger'   => $store['days'][ $day ]['channels'],
		);
	}

	global $wpdb;
	$cleanup      = array();
	$transients   = array();
	$settings     = class_exists( 'Wompi_Portal_Pagos_Main' ) ? Wompi_Portal_Pagos_Main::$settings : null;
	// El plugin real guarda el cliente de la API ya configurado; el doble de CI no lo guarda.
	$api_instance = class_exists( 'Wompi_Portal_Pagos_API' ) && property_exists( 'Wompi_Portal_Pagos_API', '_instance' ) ? new ReflectionProperty( 'Wompi_Portal_Pagos_API', '_instance' ) : null;
	$server       = $_SERVER;
	$wp_vars      = $GLOBALS['wp']->query_vars ?? array();
	$chat_hooks   = array();
	$resumed      = array();
	$product      = null;
	$secret       = 'bi03-event-' . wp_generate_password( 24, false );

	try {
		bi03_check( null !== $settings, 'La pasarela Wompi local está disponible para simular sus avisos' );
		bi03_check( 'COP' === get_woocommerce_currency(), 'La tienda vende en COP' );
		// Solo en memoria: producción con llaves ficticias. Toda petición a Wompi cae en bi03_http.
		Wompi_Portal_Pagos_Main::$settings = array_merge( $settings, array(
			'testmode'         => 'no',
			'event_secret_key' => $secret,
			'public_key'       => 'pub_prod_bi03fixture',
			'private_key'      => 'prv_prod_bi03fixture',
		) );
		$api_instance?->setAccessible( true );
		$api_instance?->setValue( null, null );
		bi03_check( 'prod' === bsc_wompi_environment(), 'Las conversiones solo se emiten con pagos de producción; la prueba lo simula en memoria' );

		// El chat no debe escribir ni avisar a nadie con un pedido sintético.
		foreach ( array( 'bsc_wompi_payment_verified', 'woocommerce_order_refunded', 'woocommerce_payment_complete', 'woocommerce_order_status_changed' ) as $hook ) {
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$fn = $entry['function'];
					if ( is_array( $fn ) && is_string( $fn[0] ) && str_starts_with( $fn[0], 'BSC\\Chat\\' ) ) {
						remove_action( $hook, $fn, $priority );
						$chat_hooks[] = array( $hook, $fn, $priority, $entry['accepted_args'] );
					}
				}
			}
		}
		// La seguridad local puede apagar los trabajadores de envío. Aquí todo destino está interceptado
		// por bi03_http, así que se vuelven a colgar solo en este proceso y solo si faltan.
		$workers = array(
			array( 'bsc_ga4_deliver_order_event', 'bsc_ga4_deliver_order_event', 10, 3 ),
			array( 'bsc_meta_send_wompi_purchase', 'bsc_meta_send_wompi_purchase', 10, 2 ),
			array( 'bsc_wompi_payment_verified', 'bsc_ga4_queue_purchase', 90, 1 ),
			array( 'woocommerce_order_refunded', 'bsc_ga4_queue_refund', 90, 2 ),
			array( 'woocommerce_thankyou', 'bsc_meta_render_wompi_purchase', 40, 1 ),
			array( 'wp_footer', 'bsc_meta_resume_wompi_purchase', 14, 1 ),
		);
		foreach ( $workers as $worker ) {
			if ( false === has_action( $worker[0], $worker[1] ) ) {
				add_action( ...$worker );
				$resumed[] = $worker;
			}
		}

		$campaign = 'bi03-qa-'. strtolower( wp_generate_password( 8, false ) );
		$links    = array( array( 'source' => 'instagram', 'medium' => 'paid_social', 'campaign' => $campaign ) );
		$today    = current_time( 'Y-m-d' );
		$before   = bi03_reports( $today, $links );

		$product = new WC_Product_Simple();
		$product->set_name( 'BI03 producto sintético' );
		$product->set_status( 'private' );
		$product->set_regular_price( 25000 );
		$product->update_meta_data( '_bsc_local_payment_qa', '1' );
		$product->save();
		update_post_meta( $product->get_id(), '_stock_bodega', 40 );
		update_post_meta( $product->get_id(), '_stock_tienda', 0 );
		BSC_Stock::sync_stock_status( $product->get_id() );

		// 1. Visita desde el anuncio, con permiso de analítica y de Meta.
		$landing = add_query_arg( array( 'utm_source' => 'instagram', 'utm_medium' => 'paid_social', 'utm_campaign' => $campaign, 'fbclid' => 'IwAR0bi03fixtureclick' ), home_url( '/shop/' ) );
		$_SERVER['REQUEST_URI'] = (string) wp_parse_url( $landing, PHP_URL_PATH ) . '?' . wp_parse_url( $landing, PHP_URL_QUERY );
		$_GET = array();
		wp_parse_str( (string) wp_parse_url( $landing, PHP_URL_QUERY ), $_GET );
		bi03_check( ! bsc_analytics_sensitive_request() && array( 'instagram_paid', 'Instagram · anuncio' ) === bsc_order_channel( 'utm', 'instagram', 'paid_social' ), 'La URL del anuncio es pública y su UTM se clasifica como anuncio de Instagram' );
		$ga_client = '31337.' . ( time() - 600 );
		$click = 'fb.1.' . ( time() * 1000 ) . '.IwAR0bi03fixtureclick';
		$_COOKIE = array(
			'bsc_analytics_consent'     => 'granted',
			'bsc_meta_consent'          => 'granted',
			'bsc_meta_purchase_consent' => bin2hex( random_bytes( 16 ) ),
			'bsc_ga4_order_consent'     => bin2hex( random_bytes( 16 ) ),
			'_ga'                       => 'GA1.1.' . $ga_client,
			'_fbp'                      => 'fb.1.' . ( time() * 1000 ) . '.424242',
			'_fbc'                      => $click,
		);
		$buyer = $_COOKIE;
		$transients[] = bsc_meta_purchase_consent_key();
		$transients[] = 'bsc_return_' . bsc_meta_purchase_consent_key();
		$transients[] = bsc_ga4_receipt_key();

		// 2. Señal de chat: la clienta escribe por WhatsApp y vuelve con el carrito que le armaron.
		// El enlace del chat no trae UTM, así que el origen de la sesión sigue siendo el anuncio.
		$chat = array( '_bsc_chat_cart_id' => 'bi03-cart-' . wp_generate_password( 8, false ), '_bsc_chat_cart_version' => 1, '_bsc_chat_thread_id' => 'bi03-thread-' . wp_generate_password( 8, false ) );

		// 3. Checkout web con Wompi.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/checkout/';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) BI03 fixture';
		$_GET  = array();
		$_POST = array(
			'payment_method'                          => 'wompi',
			'bsc_ga4_client_id'                       => $ga_client,
			'bsc_ga4_session_id'                      => (string) ( time() - 300 ),
			'wc_order_attribution_source_type'        => 'utm',
			'wc_order_attribution_utm_source'         => 'instagram',
			'wc_order_attribution_utm_medium'         => 'paid_social',
			'wc_order_attribution_utm_campaign'       => $campaign,
			'wc_order_attribution_session_entry'      => $landing,
			'wc_order_attribution_session_pages'      => '4',
			'wc_order_attribution_session_count'      => '1',
			'wc_order_attribution_user_agent'         => $_SERVER['HTTP_USER_AGENT'],
		);
		$order = wc_create_order( array( 'created_via' => 'checkout' ) );
		bi03_check( $order instanceof WC_Order, 'WooCommerce crea el pedido web sintético' );
		$cleanup[] = $order->get_id();
		$order->set_payment_method( 'wompi' );
		$order->set_currency( 'COP' );
		$order->set_billing_email( 'bi03-qa@example.invalid' );
		$order->set_customer_ip_address( '192.0.2.33' );
		$order->set_customer_user_agent( $_SERVER['HTTP_USER_AGENT'] );
		$order->update_meta_data( '_bsc_local_payment_qa', '1' );
		foreach ( $chat as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->add_product( $product, 2 );
		$order->calculate_totals( false );
		bsc_ga4_capture_order_context( $order );
		bsc_meta_capture_purchase_consent( $order );
		$order->save();
		do_action( 'woocommerce_checkout_order_created', $order );
		$id    = $order->get_id();
		$order = wc_get_order( $id );
		$total = (float) $order->get_total();
		$transients[] = (string) $order->get_meta( BSC_GA4_PENDING, true );
		bi03_check( 50000.0 === $total && 'COP' === $order->get_currency(), 'El pedido vale 50.000 COP' );
		bi03_check( 'instagram' === $order->get_meta( '_wc_order_attribution_utm_source' ) && 'paid_social' === $order->get_meta( '_wc_order_attribution_utm_medium' ) && $campaign === $order->get_meta( '_wc_order_attribution_utm_campaign' ), 'WooCommerce guarda el anuncio como único origen del pedido' );
		bi03_check( home_url( '/shop/' ) === $order->get_meta( '_wc_order_attribution_session_entry' ), 'La entrada se guarda sin UTM ni identificador de clic' );
		bi03_check( $ga_client === ( $order->get_meta( BSC_GA4_ORDER_CONTEXT, true )['client_id'] ?? '' ) && $click === ( $order->get_meta( BSC_META_PURCHASE_CONSENT, true )['_fbc'] ?? '' ), 'El checkout guarda el permiso y los identificadores de GA4 y Meta' );
		bi03_check( ! bsc_analytics_order_is_paid( $order ), 'Un pedido creado no es una venta' );

		// 4. La clienta sale a Wompi. Llegan dos avisos firmados de pago aprobado; el segundo es un duplicado.
		$_COOKIE = $_POST = $_GET = array();
		$_SERVER['REQUEST_URI'] = '/?wc-api=wompi';
		$tx = (object) array( 'id' => 'local-qa-bi03-' . $id . '-' . wp_generate_password( 6, false ), 'reference' => (string) $id, 'status' => 'APPROVED', 'amount_in_cents' => (int) round( $total * 100 ), 'currency' => 'COP', 'payment_method_type' => 'NEQUI' );
		$bi03['wompi'][ $tx->id ] = $tx;
		$body = bi03_event( $tx, $secret );
		bi03_check( 200 === bsc_wompi_process_webhook( 'POST', $body ) && 200 === bsc_wompi_process_webhook( 'POST', $body ), 'Los dos avisos de Wompi responden 200' );
		$paid  = wc_get_order( $id );
		$notes = array_filter( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 100 ) ), static fn( $note ) => str_contains( $note->content, 'Pago Wompi verificado.' ) );
		bi03_check( bsc_analytics_order_is_paid( $paid ) && $tx->id === $paid->get_transaction_id() && 'prod' === $paid->get_meta( '_bsc_wompi_approved_environment' ) && 1 === count( $notes ), 'El pago queda acreditado una vez, con una sola nota de verificación' );

		// 5. Las colas de Meta y GA4 corren como en el cron, sin cookies del navegador.
		bi03_check( bi03_run_jobs() >= 2,'Los avisos dejaron en cola el envío de Meta y de GA4' );
		bi03_check( 1 === count( $bi03['capi'] ) && 0 === $bi03['denied'], 'CAPI recibe una sola compra aunque Wompi avisó dos veces' );
		$capi = $bi03['capi'][0]['data'][0] ?? array();
		bi03_check( 1 === count( $bi03['capi'][0]['data'] ) && 'Purchase' === $capi['event_name'] && $total === (float) $capi['custom_data']['value'] && 'COP' === $capi['custom_data']['currency'] && $click === $capi['user_data']['click_id'], 'CAPI: Purchase de 50.000 COP con el clic del anuncio' );
		$purchases = array_values( array_filter( $bi03['ga4'], static fn( $call ) => 'purchase' === ( $call['events'][0]['name'] ?? '' ) ) );
		bi03_check( 1 === count( $purchases ) && 1 === count( $bi03['ga4'] ), 'GA4 Measurement Protocol recibe una sola compra' );
		$ga4 = $purchases[0]['events'][0]['params'];
		bi03_check( (string) $paid->get_order_number() === $ga4['transaction_id'] && $total === (float) $ga4['value'] && 'COP' === $ga4['currency'] && $ga_client === $purchases[0]['client_id'], 'GA4: transaction_id del pedido, 50.000 COP y el mismo cliente del navegador' );

		// 6. La clienta vuelve a la confirmación y la recarga.
		$_COOKIE = $buyer;
		list( $on_confirmation, $after_return ) = bi03_thankyou( $paid );
		list( $reload_confirmation, $after_reload ) = bi03_thankyou( wc_get_order( $id ) );
		bi03_check( ! $on_confirmation && ! $reload_confirmation, 'El Pixel nunca se carga en la URL privada de la confirmación' );
		bi03_check( 1 === count( $after_return ) && ! $after_reload, 'El navegador recibe una sola compra para el Pixel aunque recargue la confirmación' );
		$pixel = $after_return[0];
		bi03_check( $capi['event_id'] === $pixel['event_id'] && wp_json_encode( $capi['custom_data'] ) === wp_json_encode( $pixel['data'] ), 'Pixel y CAPI comparten event_id, importe, moneda y productos' );
		$GLOBALS['wp']->query_vars['order-received'] = $id;
		$GLOBALS['wp_query']->set( 'order-received', $id );
		$_GET = array( 'key' => $paid->get_order_key() );
		bi03_check( $id === bsc_ga4_order_from_confirmation()?->get_id(), 'La confirmación identifica el pedido con su llave' );
		ob_start();
		bsc_ga4_output_page_events();
		$ga4_page = ob_get_clean();
		$_GET = array();
		bi03_check( ! str_contains( $ga4_page, '"purchase"' ), 'La confirmación no repite en el navegador la compra que GA4 ya recibió del servidor' );
		$_COOKIE = array();

		// 7. Un tercer aviso tardío del mismo pago no repite nada.
		bi03_check( 200 === bsc_wompi_process_webhook( 'POST', bi03_event( $tx, $secret ) ), 'Un aviso tardío del mismo pago se acepta' );
		bi03_run_jobs();
		bi03_check( 1 === count( $bi03['capi'] ) && 1 === count( $bi03['ga4'] ), 'El aviso tardío no genera otra conversión en Meta ni en GA4' );

		// 8. Devolución parcial de una unidad, registrada en WooCommerce sin pedirla a Wompi.
		$refund = wc_create_refund( array(
			'order_id'       => $id,
			'amount'         => 25000,
			'refund_payment' => false,
			'restock_items'  => false,
			'line_items'     => array( array_key_first( $paid->get_items() ) => array( 'qty' => 1, 'refund_total' => 25000 ) ),
		) );
		bi03_check( $refund instanceof WC_Order_Refund, 'WooCommerce registra la devolución de una unidad' );
		$cleanup[] = $refund->get_id();
		bi03_run_jobs();
		bsc_ga4_deliver_order_event( 'refund', $refund->get_id(), 0 );
		bsc_ga4_deliver_order_event( 'refund', $refund->get_id(), 1 );
		$refunds = array_values( array_filter( $bi03['ga4'], static fn( $call ) => 'refund' === ( $call['events'][0]['name'] ?? '' ) ) );
		bi03_check( 1 === count( $refunds ) && 2 === count( $bi03['ga4'] ), 'GA4 recibe un solo refund aunque la entrega se repita' );
		$return = $refunds[0]['events'][0]['params'];
		bi03_check( $ga4['transaction_id'] === $return['transaction_id'] && 25000.0 === (float) $return['value'] && 'COP' === $return['currency'] && 1 === $return['items'][0]['quantity'], 'El refund usa el transaction_id de la compra, 25.000 COP y una unidad' );
		bi03_check( 1 === count( $bi03['capi'] ), 'La devolución no crea otra compra en Meta' );

		// 9. Informes del tema: una compra neta, sin contar el chat como otra venta.
		$after = bi03_reports( $today, $links );
		$delta = static fn( string $key ): float => (float) $after['sales'][ $key ] - (float) $before['sales'][ $key ];
		bi03_check( 1.0 === $delta( 'paid_orders' ) && 1.0 === $delta( 'checkout_orders' ) && $total === $delta( 'checkout_amount' ), 'Ventas del día: una compra web de 50.000 COP' );
		bi03_check( 1.0 === $delta( 'web_refunds' ) && 25000.0 === $delta( 'web_refund_total' ) && 25000.0 === $delta( 'web_net' ), 'Ventas del día: una devolución y 25.000 COP netos' );
		$channel = static function ( array $sales, string $prefix, string $field ): float {
			$sum = 0.0;
			foreach ( $sales['channels'] as $key => $row ) {
				if ( str_starts_with( (string) $key, $prefix . '/' ) ) {
					$sum += (float) $row[ $field ];
				}
			}
			return $sum;
		};
		$paid_delta   = $channel( $after['sales'], 'instagram_paid', 'payments' ) - $channel( $before['sales'], 'instagram_paid', 'payments' );
		$gross_delta  = $channel( $after['sales'], 'instagram_paid', 'gross' ) - $channel( $before['sales'], 'instagram_paid', 'gross' );
		$return_delta = $channel( $after['sales'], 'instagram_paid', 'refunded' ) - $channel( $before['sales'], 'instagram_paid', 'refunded' );
		$all_payments = array_sum( array_column( $after['sales']['channels'], 'payments' ) ) - array_sum( array_column( $before['sales']['channels'], 'payments' ) );
		bi03_check( 1.0 === $paid_delta && 1 === $all_payments && 25000.0 === $gross_delta - $return_delta, 'Canal: el anuncio de Instagram tiene el único crédito y 25.000 COP netos' );
		bi03_check( 0.0 === $channel( $after['sales'], 'whatsapp', 'payments' ) - $channel( $before['sales'], 'whatsapp', 'payments' ), 'Canal: WhatsApp no suma una segunda venta por la conversación' );
		bi03_check( 1 === $after['sales']['payments_with_source'] - $before['sales']['payments_with_source'], 'Una sola venta con origen conocido' );
		bi03_check( 1 === $after['campaign'][ 'instagram|paid_social|' . $campaign ]['orders'] && 25000.0 === $after['campaign'][ 'instagram|paid_social|' . $campaign ]['revenue'], 'Enlaces de campaña: un pedido y 25.000 COP netos' );
		$ledger = static fn( string $ch, string $field ): float => (float) $after['ledger'][ $ch ][ $field ] - (float) $before['ledger'][ $ch ][ $field ];
		bi03_check( 1.0 === $ledger( 'web', 'orders' ) && $total === $ledger( 'web', 'paid' ) && 1.0 === $ledger( 'web', 'refunds' ) && 25000.0 === $ledger( 'web', 'returned' ), 'Libro del negocio: una venta web y una devolución' );
		bi03_check( 0.0 === $ledger( 'otros', 'orders' ) + $ledger( 'showroom', 'orders' ) + $ledger( 'mixto', 'orders' ) + $ledger( 'talleres', 'orders' ), 'Libro del negocio: el chat no crea una venta en otro canal' );
		require_once dirname( __DIR__ ) . '/plugins/bsc-business/warehouse/bootstrap.php';
		$projection = BSC\Warehouse\Projector::project( wc_get_order( $id ) );
		$sale       = $projection['events'][ $id . ':sale' ]['row'] ?? array();
		bi03_check( null === $projection['excluded'] && 2 === count( $projection['events'] ) && 1 === $sale['orders'] && 'web' === $sale['channel'] && $tx->amount_in_cents === $sale['cash'], 'Almacén: un hecho de venta web y uno de devolución' );

		bi03_check( ! $bi03['blocked'], 'Ninguna petición salió hacia otro servicio' );
		bi03_check( 0 === $bi03['mails'], 'No se intentó enviar ningún correo' );
	} finally {
		$_COOKIE = $_POST = $_GET = array();
		$_SERVER = $server;
		$GLOBALS['wp']->query_vars = $wp_vars;
		$GLOBALS['wp_query']->set( 'order-received', '' );
		if ( null !== $settings ) {
			Wompi_Portal_Pagos_Main::$settings = $settings;
		}
		if ( null !== $api_instance ) {
			$api_instance->setValue( null, null );
		}
		foreach ( $chat_hooks as $hook ) {
			add_action( ...$hook );
		}
		foreach ( $resumed as $worker ) {
			remove_action( $worker[0], $worker[1], $worker[2] );
		}
		foreach ( array_filter( $transients ) as $key ) {
			delete_transient( $key );
		}
		foreach ( array_reverse( $cleanup ) as $record_id ) {
			$record = wc_get_order( $record_id );
			if ( $record instanceof WC_Abstract_Order ) {
				$record->delete( true );
			}
		}
		if ( $product instanceof WC_Product ) {
			// HPOS puede dejar líneas de la devolución: solo las de este producto y estos pedidos.
			$lines = $wpdb->get_results( $wpdb->prepare(
				"SELECT i.order_item_id, i.order_id FROM {$wpdb->prefix}woocommerce_order_items i
				 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id
				 WHERE m.meta_key = '_product_id' AND m.meta_value = %s",
				(string) $product->get_id()
			) );
			foreach ( $lines as $row ) {
				if ( in_array( (int) $row->order_id, $cleanup, true ) && ! wc_get_order( (int) $row->order_id ) ) {
					wc_delete_order_item( (int) $row->order_item_id );
				}
			}
			$product->delete( true );
		}
		$left = $product instanceof WC_Product ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = '_product_id' AND meta_value = %s", (string) $product->get_id() ) ) : 0;
		$orders_left = count( array_filter( $cleanup, static fn( $record_id ) => (bool) wc_get_order( $record_id ) ) );
		echo wp_json_encode( array(
			'checks'          => $bi03_checks,
			'capi'            => count( $bi03['capi'] ),
			'ga4'             => count( $bi03['ga4'] ),
			'queued_in_memory' => count( $bi03['jobs'] ),
			'chat_hooks_paused' => count( $chat_hooks ),
			'workers_resumed' => array_column( $resumed, 1 ),
			'orders_left'     => $orders_left,
			'lines_left'      => $left,
			'storage'         => 'local MySQL/HPOS',
		) ) . PHP_EOL;
	}
}

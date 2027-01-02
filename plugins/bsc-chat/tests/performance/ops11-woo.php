<?php
/**
 * OPS11: compra sintética de WooCommerce con y sin el módulo de chat. **Medición local, sin HTTP; no es staging.**
 *
 * Usa las bibliotecas reales de WordPress y WooCommerce contra una base `wp_lab_*` vacía y un `wp-content` temporal. Nunca
 * carga `wp-config.php` ni el sitio activo. El correo se descarta y toda petición HTTP de WordPress se bloquea y se cuenta:
 * el módulo corre con IA y Meta encendidas y sin proveedor.
 *
 * Cada variante corre en un proceso PHP nuevo. Dos rondas alternadas (sin/con y con/sin) de 30 pedidos pagados por variante;
 * antes de medir se hacen 3 pedidos de calentamiento que no cuentan. Del tema solo se cargan, en ambas variantes, el criterio
 * de pago (`inc/analytics/orders.php`) y `inc/payments/wompi-compat.php`. Por pedido: duración, consultas SQL y pico de memoria.
 * Al final, 3 pedidos con las tablas del chat borradas: la tienda debe seguir cobrando.
 *
 * Variables (todas obligatorias): BSC_OPS11_WP_ROOT, BSC_OPS11_WP_TEMP (`ops11-woo-<32 hex>`, vacío), BSC_OPS11_DB_HOST
 * (`127.0.0.1:puerto`), BSC_OPS11_DB_NAME (`wp_lab_…`), BSC_OPS11_DB_USER (no root), BSC_OPS11_DB_PASSWORD y
 * BSC_OPS11_HPOS (`0` o `1`). Uso: `php ops11-woo.php [--json=<archivo.json>]`.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

const OPS11_ORDERS = 30;
const OPS11_WARMUP = 3;

$ops11_env = static fn( string $name ): string => (string) getenv( $name );
$ops11_cfg = array(
	'root' => rtrim( str_replace( '\\', '/', $ops11_env( 'BSC_OPS11_WP_ROOT' ) ), '/' ),
	'temp' => rtrim( str_replace( '\\', '/', $ops11_env( 'BSC_OPS11_WP_TEMP' ) ), '/' ),
	'host' => $ops11_env( 'BSC_OPS11_DB_HOST' ),
	'name' => $ops11_env( 'BSC_OPS11_DB_NAME' ),
	'user' => $ops11_env( 'BSC_OPS11_DB_USER' ),
	'pass' => $ops11_env( 'BSC_OPS11_DB_PASSWORD' ),
	'hpos' => $ops11_env( 'BSC_OPS11_HPOS' ),
);
if ( 1 !== preg_match( '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/D', $ops11_cfg['host'] ) || 1 !== preg_match( '/^wp_lab_[a-z0-9_]+$/D', $ops11_cfg['name'] )
	|| '' === $ops11_cfg['user'] || 'root' === strtolower( $ops11_cfg['user'] ) || '' === $ops11_cfg['pass'] || ! in_array( $ops11_cfg['hpos'], array( '0', '1' ), true )
	|| 1 !== preg_match( '/^ops11-woo-[a-f0-9]{32}$/D', basename( $ops11_cfg['temp'] ) ) || ! is_dir( $ops11_cfg['temp'] )
	|| ! is_file( $ops11_cfg['root'] . '/wp-settings.php' ) || ! is_file( $ops11_cfg['root'] . '/wp-content/plugins/woocommerce/woocommerce.php' ) ) {
	fwrite( STDERR, "OPS11 Woo: solo laboratorio desechable (ver el encabezado del archivo).\n" );
	exit( 1 );
}

$ops11_stage   = isset( $argv[1] ) && ! str_starts_with( $argv[1], '--' ) ? $argv[1] : '';
$ops11_options = array();
foreach ( array_slice( $argv, 1 ) as $argument ) {
	if ( 1 === preg_match( '/^--([a-z]+)=(.*)$/D', $argument, $found ) ) {
		$ops11_options[ $found[1] ] = $found[2];
	}
}

if ( '' === $ops11_stage ) {
	exit( ops11_orchestrate( $ops11_cfg, $ops11_options['json'] ?? '' ) );
}

// ---- Procesos hijos: arrancan WordPress aislado ----
$ops11_started = hrtime( true );
$GLOBALS['ops11_http'] = 0;
define( 'ABSPATH', $ops11_cfg['root'] . '/' );
define( 'DB_NAME', $ops11_cfg['name'] );
define( 'DB_USER', $ops11_cfg['user'] );
define( 'DB_PASSWORD', $ops11_cfg['pass'] );
define( 'DB_HOST', $ops11_cfg['host'] );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_INSTALLING', 'install' === $ops11_stage );
define( 'WP_CONTENT_DIR', $ops11_cfg['temp'] );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'DISABLE_WP_CRON', true );
define( 'DISALLOW_FILE_MODS', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'WP_USE_THEMES', false );
define( 'WP_HOME', 'http://bsc.invalid' );
define( 'WP_SITEURL', WP_HOME );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG_DISPLAY', true );
$table_prefix = 'lab_';
$_SERVER['HTTP_HOST']       = 'bsc.invalid';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
require ABSPATH . 'wp-settings.php';

if ( 'install' === $ops11_stage ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	make_db_current_silent();
	populate_options();
	populate_roles();
	wp_cache_flush();
	update_option( 'timezone_string', 'America/Bogota' );
	update_option( 'woocommerce_currency', 'COP' );
	update_option( 'woocommerce_manage_stock', 'yes' );
	update_option( 'woocommerce_custom_orders_table_enabled', '1' === $ops11_cfg['hpos'] ? 'yes' : 'no' );
	update_option( 'active_plugins', array( 'woocommerce/woocommerce.php' ) );
	$user = wp_insert_user( array( 'user_login' => 'fixture', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	if ( is_wp_error( $user ) ) {
		exit( 1 );
	}
	echo "OPS11-WOO {}\n";
	exit( 0 );
}
if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Install' ) ) {
	fwrite( STDERR, "OPS11 Woo: WooCommerce no cargó.\n" );
	exit( 1 );
}
ops11_child( $ops11_stage, $ops11_options, $ops11_cfg, $ops11_started );

/** Un proceso de medición o de preparación, con WordPress ya cargado. */
function ops11_child( string $stage, array $options, array $cfg, int $started ): void {
	global $wpdb;
	$boot = array(
		'ms'      => round( ( hrtime( true ) - $started ) / 1e6, 1 ),
		'queries' => (int) $wpdb->num_queries,
		'memory'  => memory_get_usage(),
	);
	$variant = (string) getenv( 'BSC_OPS11_VARIANT' );
	$module  = class_exists( '\\BSC\\Chat\\Module', false );
	ops11_assert( $module === ( 'on' === $variant ), 'la variante pide el módulo y no coincide: ' . $variant );

	if ( 'schema' === $stage ) {
		\BSC\Chat\Module::install();
		$product = new WC_Product_Simple();
		$product->set_name( 'Producto sintético OPS11' );
		$product->set_regular_price( '48000' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100000 );
		$product->save();
		update_option( 'ops11_product', $product->get_id() );
		echo "OPS11-WOO {}\n";
		return;
	}
	if ( $module ) {
		ops11_assert( 'supervised' === \BSC\Chat\Module::mode() || 'degraded' === $stage, 'el módulo no está en modo supervisado: ' . \BSC\Chat\Module::mode() );
	}
	if ( 'degraded' === $stage ) {
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'bsc_chat_' ) . '%' ) );
		ops11_assert( count( $tables ) > 10, 'no hay tablas del chat que quitar' );
		foreach ( $tables as $table ) {
			$wpdb->query( "DROP TABLE `{$table}`" ); // phpcs:ignore -- laboratorio desechable.
		}
		$wpdb->suppress_errors( true );
	}

	ops11_assert( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ( '1' === $cfg['hpos'] ), 'almacenamiento de pedidos distinto del pedido' );
	WC()->frontend_includes();
	wc_load_cart();
	$product = (int) get_option( 'ops11_product' );
	$stock   = (int) wc_get_product( $product )->get_stock_quantity();
	$count   = 'degraded' === $stage ? 3 : OPS11_ORDERS;
	$warmup  = 'degraded' === $stage ? 0 : OPS11_WARMUP;
	$samples = array();
	$paid    = 0;
	$ids     = array();
	for ( $i = 0; $i < $warmup + $count; ++$i ) {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product, 1 );
		$data = array(
			'billing_first_name' => 'Cliente',
			'billing_last_name'  => 'Sintética',
			'billing_email'      => 'ops11-' . $i . '@example.invalid',
			'billing_phone'      => '3000000000',
			'billing_address_1'  => 'Calle Ficticia 1',
			'billing_city'       => 'Bogotá',
			'billing_state'      => 'CO-DC',
			'billing_country'    => 'CO',
			'payment_method'     => 'wompi',
		);
		memory_reset_peak_usage();
		$queries = (int) $wpdb->num_queries;
		$from    = hrtime( true );
		// El camino de la caja sin HTTP ni pasarela: los mismos ganchos de pedido y de pago verificado que usa la tienda.
		$id = WC()->checkout()->create_order( $data );
		ops11_assert( is_int( $id ) && $id > 0, 'no se creó el pedido' );
		$order = wc_get_order( $id );
		// `create_order` ya dispara `woocommerce_checkout_order_created`, donde WooCommerce, el tema y el chat reservan.
		do_action( 'woocommerce_checkout_order_processed', $id, $data, $order );
		$order->payment_complete( 'ops11-' . $id );
		do_action( 'bsc_wompi_payment_verified', $id );
		if ( $module ) {
			// En una petición real corre una vez, en `shutdown`.
			\BSC\Chat\Module::flush();
		}
		$sample = array(
			'ms'      => ( hrtime( true ) - $from ) / 1e6,
			'queries' => (int) $wpdb->num_queries - $queries,
			'peak'    => memory_get_peak_usage(),
		);
		$saved = wc_get_order( $id );
		$paid += $saved && $saved->is_paid() && 'processing' === $saved->get_status() && 'ops11-' . $id === $saved->get_transaction_id() ? 1 : 0;
		$ids[] = $id;
		if ( $i >= $warmup ) {
			$samples[] = $sample;
		}
	}
	wp_cache_flush();
	$left = (int) wc_get_product( $product )->get_stock_quantity();
	$jobs = null;
	if ( $module && 'degraded' !== $stage ) {
		$jobs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}bsc_chat_jobs`" ); // phpcs:ignore
	}
	echo 'OPS11-WOO ' . wp_json_encode(
		array(
			'boot'     => $boot,
			'samples'  => $samples,
			'orders'   => $warmup + $count,
			'distinct' => count( array_unique( $ids ) ),
			'paid'     => $paid,
			'stock'    => $stock - $left,
			'jobs'     => $jobs,
			'http'     => (int) $GLOBALS['ops11_http'],
			'hooks'    => $module && false !== has_action( 'bsc_wompi_payment_verified', array( \BSC\Chat\Module::class, 'on_payment_verified' ) ),
			'failure'  => $module ? \BSC\Chat\Module::failure() : null,
			'versions' => array( 'wordpress' => get_bloginfo( 'version' ), 'woocommerce' => WC_VERSION, 'php' => PHP_VERSION, 'mysql' => (string) $wpdb->get_var( 'SELECT VERSION()' ) ),
		)
	) . "\n";
}

function ops11_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'OPS11 Woo: ' . $label );
	}
}

/** Percentil por rango más cercano. */
function ops11_percentile( array $values, float $p ): float {
	sort( $values );
	return (float) $values[ max( 0, (int) ceil( $p * count( $values ) ) - 1 ) ];
}

/** @param list<array{ms:float,queries:int,peak:int}> $samples */
function ops11_summary( array $samples ): array {
	$out = array( 'orders' => count( $samples ) );
	foreach ( array( 'ms' => 1, 'queries' => 0, 'peak' => 0 ) as $key => $decimals ) {
		$values = array_column( $samples, $key );
		$out[ $key ] = array(
			'p50' => round( ops11_percentile( $values, 0.50 ), $decimals ),
			'p95' => round( ops11_percentile( $values, 0.95 ), $decimals ),
			'max' => round( (float) max( $values ), $decimals ),
		);
	}
	return $out;
}

/** Lanza un proceso hijo y devuelve lo que informó. */
function ops11_spawn( string $stage, string $variant, string $temp ): array {
	putenv( 'BSC_OPS11_VARIANT=' . $variant );
	$pipes   = array();
	$log     = $temp . '/child-' . $stage . '.err';
	$process = proc_open( array( PHP_BINARY, '-d', 'allow_url_fopen=0', __FILE__, $stage ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $log, 'w' ) ), $pipes );
	ops11_assert( is_resource( $process ), 'no se pudo lanzar ' . $stage );
	$out = (string) stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$code = proc_close( $process );
	if ( 0 !== $code || 1 !== preg_match( '/^OPS11-WOO (.*)$/m', $out, $found ) ) {
		throw new RuntimeException( "OPS11 Woo: {$stage}/{$variant} salió con {$code}: " . substr( trim( $out . "\n" . (string) file_get_contents( $log ) ), -1500 ) );
	}
	return (array) json_decode( $found[1], true, 8, JSON_THROW_ON_ERROR );
}

/** Tablas y vistas que ya tiene la base. Solo lee; un fallo de conexión no arrastra la clave a la traza. */
function ops11_table_count( array $cfg ): int {
	list( $host, $port ) = explode( ':', $cfg['host'] );
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	try {
		$db    = new mysqli( $host, $cfg['user'], $cfg['pass'], $cfg['name'], (int) $port );
		$count = (int) $db->query( 'SHOW TABLES' )->num_rows;
		$db->close();
	} catch ( mysqli_sql_exception $error ) {
		throw new RuntimeException( 'OPS11 Woo: no se pudo comprobar que la base esté vacía (error ' . $error->getCode() . ').' );
	}
	return $count;
}

/** Instala la base, alterna las variantes, comprueba la integridad e informa. */
function ops11_orchestrate( array $cfg, string $json ): int {
	$temp = $cfg['temp'];
	ops11_assert( array() === array_diff( (array) scandir( $temp ), array( '.', '..' ) ), 'el wp-content temporal no está vacío' );
	// La corrida instala y borra tablas: con una base reutilizada se aborta antes de escribir nada.
	ops11_assert( 0 === ops11_table_count( $cfg ), 'la base no está vacía; no se escribió nada' );
	mkdir( $temp . '/mu-plugins' );
	mkdir( $temp . '/themes' );
	file_put_contents(
		$temp . '/mu-plugins/ops11.php',
		<<<'PHP'
<?php
add_filter( 'pre_http_request', static function () { ++$GLOBALS['ops11_http']; return new WP_Error( 'offline' ); }, PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
add_filter( 'flush_rewrite_rules_hard', '__return_false', PHP_INT_MAX );
add_action( 'init', static function () {
	if ( class_exists( 'WC_Install' ) && ! get_option( 'woocommerce_version' ) ) {
		if ( '1' === getenv( 'BSC_OPS11_HPOS' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		}
		WC_Install::install();
	}
}, -100 );
// Lo mínimo del tema que usa la caja en ambas variantes: criterio de pago y compatibilidad de Wompi.
require getenv( 'BSC_OPS11_THEME' ) . '/inc/payments/wompi-compat.php';
require getenv( 'BSC_OPS11_THEME' ) . '/inc/analytics/orders.php';
// «Con módulo»: se carga como lo hace el tema, antes de `after_setup_theme`.
if ( 'on' === getenv( 'BSC_OPS11_VARIANT' ) ) {
	require getenv( 'BSC_OPS11_PLUGIN' ) . '/index.php';
}
PHP
	);
	putenv( 'BSC_OPS11_PLUGIN=' . str_replace( '\\', '/', dirname( __DIR__, 2 ) ) );
	putenv( 'BSC_OPS11_THEME=' . str_replace( '\\', '/', dirname( __DIR__, 4 ) ) );
	// IA, Meta y posventa encendidas sin credenciales: no hay proveedor. La red de WordPress además está bloqueada.
	foreach ( array( 'BSC_CHAT_ENABLED' => '1', 'BSC_CHAT_POSTSALE' => '1', 'BSC_CHAT_CHECKOUT_LINK' => '1', 'BSC_CHAT_DEEPSEEK_ENABLED' => '1', 'BSC_CHAT_META_ENABLED' => '1', 'BSC_CHAT_ENCRYPTION_KEY' => base64_encode( random_bytes( 48 ) ) ) as $name => $value ) {
		putenv( $name . '=' . $value );
	}
	foreach ( array( 'BSC_CHAT_SIMULATE', 'BSC_CHAT_ENV_FILE', 'BSC_CHAT_DEEPSEEK_API_KEY', 'BSC_CHAT_META_TOKEN' ) as $name ) {
		putenv( $name );
	}

	ops11_spawn( 'install', 'off', $temp );
	ops11_spawn( 'schema', 'on', $temp );
	$runs = array();
	foreach ( array( 1 => array( 'off', 'on' ), 2 => array( 'on', 'off' ) ) as $round => $order ) {
		foreach ( $order as $variant ) {
			$runs[] = array( 'round' => $round, 'variant' => $variant ) + ops11_spawn( 'measure', $variant, $temp );
		}
	}
	$degraded = ops11_spawn( 'degraded', 'on', $temp );

	$failures = array();
	$pooled   = array( 'off' => array(), 'on' => array() );
	foreach ( $runs as $run ) {
		$label = "ronda {$run['round']} {$run['variant']}";
		if ( $run['paid'] !== $run['orders'] || $run['distinct'] !== $run['orders'] || $run['stock'] !== $run['orders'] ) {
			$failures[] = "{$label}: pagados {$run['paid']}, distintos {$run['distinct']}, existencia descontada {$run['stock']} de {$run['orders']}";
		}
		if ( 'on' === $run['variant'] && ( true !== $run['hooks'] || null !== $run['failure'] ) ) {
			$failures[] = "{$label}: módulo sin ganchos o con fallo contenido (" . ( $run['failure'] ?? 'sin ganchos' ) . ')';
		}
		$pooled[ $run['variant'] ] = array_merge( $pooled[ $run['variant'] ], $run['samples'] );
	}
	if ( $degraded['paid'] !== $degraded['orders'] || $degraded['stock'] !== $degraded['orders'] ) {
		$failures[] = "sin tablas del chat: pagados {$degraded['paid']} de {$degraded['orders']}";
	}

	$report = array(
		'ticket'     => 'OPS11',
		'scope'      => 'medición local en CLI, sin HTTP, pasarela ni proveedor; no es staging ni producción',
		'hpos'       => $cfg['hpos'],
		'versions'   => $runs[0]['versions'],
		'rounds'     => array_map(
			static fn( array $r ): array => array( 'round' => $r['round'], 'variant' => $r['variant'], 'summary' => ops11_summary( $r['samples'] ), 'boot' => $r['boot'], 'paid' => $r['paid'], 'jobs' => $r['jobs'], 'http_blocked' => $r['http'], 'failure' => $r['failure'] ),
			$runs
		),
		'pooled'     => array( 'sin_modulo' => ops11_summary( $pooled['off'] ), 'con_modulo' => ops11_summary( $pooled['on'] ) ),
		'degraded'   => array( 'orders' => $degraded['orders'], 'paid' => $degraded['paid'], 'http_blocked' => $degraded['http'], 'failure' => $degraded['failure'] ),
		'failures'   => $failures,
	);
	if ( '' !== $json ) {
		ops11_assert( str_ends_with( $json, '.json' ) && is_dir( dirname( $json ) ) && ! is_link( $json ), 'ruta de informe no válida' );
		file_put_contents( $json, json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	$v = $report['versions'];
	echo "OPS11 Woo · medición LOCAL sin HTTP · HPOS={$cfg['hpos']} · WordPress {$v['wordpress']} · WooCommerce {$v['woocommerce']} · PHP {$v['php']} · MySQL {$v['mysql']}\n";
	echo "| ronda | variante | p50 ms | p95 ms | SQL p50 | SQL p95 | pico p95 MiB | arranque ms | arranque SQL | pagados | HTTP bloqueado |\n|---|---|---|---|---|---|---|---|---|---|---|\n";
	$line = static fn( string $round, string $name, array $s, string $tail ): string => sprintf( "| %s | %s | %.1f | %.1f | %d | %d | %.1f | %s |\n", $round, $name, $s['ms']['p50'], $s['ms']['p95'], $s['queries']['p50'], $s['queries']['p95'], $s['peak']['p95'] / 1048576, $tail );
	foreach ( $report['rounds'] as $r ) {
		echo $line( (string) $r['round'], 'off' === $r['variant'] ? 'sin módulo' : 'con módulo', $r['summary'], sprintf( '%.0f | %d | %d | %d', $r['boot']['ms'], $r['boot']['queries'], $r['paid'], $r['http_blocked'] ) );
	}
	echo $line( '1+2', 'sin módulo', $report['pooled']['sin_modulo'], '— | — | — | —' );
	echo $line( '1+2', 'con módulo', $report['pooled']['con_modulo'], '— | — | — | —' );
	echo "Sin tablas del chat: {$degraded['paid']} de {$degraded['orders']} pedidos pagados.\n";
	if ( array() !== $failures ) {
		echo 'FAIL ' . implode( "\nFAIL ", $failures ) . "\n";
		return 1;
	}
	echo "OPS11 Woo OK\n";
	return 0;
}

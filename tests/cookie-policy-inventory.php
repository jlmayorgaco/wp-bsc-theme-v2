<?php
/**
 * VEN-09: la tabla de page-cookies.php coincide con las cookies que la tienda instala.
 *
 * Sin WordPress, base de datos ni red. Recorre el código del tema y falla si:
 * - un punto del tema escribe cookies y este inventario no sabe resolverlo;
 * - una cookie que el tema escribe o habilita no tiene fila, o su fila está en otro grupo o con otra duración;
 * - una fila no corresponde a ninguna cookie real (las filas descriptivas deben estar justificadas);
 * - una cookie opcional se escribe sin el permiso que su grupo promete, o no se borra al rechazar.
 * Si WooCommerce y WordPress están junto al tema (copia local), contrasta también sus duraciones;
 * si no (CI), esas comprobaciones se marcan SKIP.
 *
 * Uso: php tests/cookie-policy-inventory.php
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root   = dirname( __DIR__ );
$fails  = 0;
$passes = 0;
$warns  = array();

function cpi_check( bool $ok, string $label ): void {
	global $fails, $passes;
	if ( $ok ) {
		++$passes;
		echo "PASS $label\n";
	} else {
		++$fails;
		echo "FAIL $label\n";
	}
}
function cpi_skip( string $label ): void {
	echo "SKIP $label\n";
}
function cpi_warn( string $label ): void {
	global $warns;
	$warns[] = $label;
	echo "WARN $label\n";
}
function cpi_read( string $path ): string {
	$text = is_file( $path ) ? file_get_contents( $path ) : false;
	return false === $text ? '' : $text;
}
function cpi_human( int $seconds ): string {
	foreach ( array( 31536000 => array( 'año', 'años' ), 86400 => array( 'día', 'días' ), 3600 => array( 'hora', 'horas' ), 60 => array( 'minuto', 'minutos' ) ) as $unit => $names ) {
		if ( $seconds >= $unit && 0 === $seconds % $unit ) {
			$n = intdiv( $seconds, $unit );
			return $n . ' ' . ( 1 === $n ? $names[0] : $names[1] );
		}
	}
	return $seconds . ' segundos';
}
/** Producto de una expresión como «180 * 24 * 60 * 60». */
function cpi_product( string $expr ): int {
	$total = 1;
	foreach ( explode( '*', $expr ) as $factor ) {
		$total *= (int) trim( $factor );
	}
	return $total;
}
/** Cuerpo de una función JS o PHP de nivel superior: desde su firma hasta la siguiente firma. */
function cpi_body( string $code, string $signature ): string {
	$start = strpos( $code, $signature );
	if ( false === $start ) {
		return '';
	}
	$next = strpos( $code, "\n  function ", $start + strlen( $signature ) );
	$php  = strpos( $code, "\nfunction ", $start + strlen( $signature ) );
	$ends = array_filter( array( $next, $php ), static fn( $v ) => false !== $v );
	return substr( $code, $start, $ends ? min( $ends ) - $start : null );
}

// ---------------------------------------------------------------------------
// 1. Filas de la política, tal como las ve el visitante.
// ---------------------------------------------------------------------------
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return (string) $url;
}
function get_privacy_policy_url() {
	return '';
}
function bsc_get_static_page_url( $slug ) {
	return 'https://tienda.invalid/' . $slug . '/';
}
function bsc_render_static_page_template( array $config ): void {
	call_user_func( $config['fallback_callback'] );
}
ob_start();
include $root . '/page-cookies.php';
$html = (string) ob_get_clean();

$rows = array(); // token => array( group, duration, label ).
$descriptive = array();
foreach ( preg_split( '/<div class="bsc__info-block">/', $html ) as $block ) {
	if ( ! preg_match( '~<h2>(.*?)</h2>~s', $block, $h ) || false === strpos( $block, 'bsc__cookie-table' ) ) {
		continue;
	}
	$group = html_entity_decode( trim( $h[1] ), ENT_QUOTES, 'UTF-8' );
	preg_match_all( '~<td data-label="Cookie"><code>(.*?)</code></td>.*?<td data-label="Duración">(.*?)</td>~s', $block, $m, PREG_SET_ORDER );
	foreach ( $m as $row ) {
		$label    = html_entity_decode( $row[1], ENT_QUOTES, 'UTF-8' );
		$duration = html_entity_decode( $row[2], ENT_QUOTES, 'UTF-8' );
		foreach ( array_map( 'trim', explode( ',', $label ) ) as $token ) {
			if ( preg_match( '/^[A-Za-z0-9_]+\*?$/D', $token ) ) {
				cpi_check( ! isset( $rows[ $token ] ), "La cookie $token aparece en una sola fila" );
				$rows[ $token ] = array( $group, $duration, $label );
			} else {
				$descriptive[ $token ] = array( $group, $duration, $label );
			}
		}
	}
}
cpi_check( count( $rows ) >= 10, 'La política tiene al menos 10 cookies con nombre (' . count( $rows ) . ')' );
cpi_check( 1 === preg_match( '/Última actualización: \d{1,2} de (?:enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre) de \d{4}\./u', $html ), 'La política tiene fecha de actualización' );

// ---------------------------------------------------------------------------
// 2. Inventario declarado: grupo esperado, permiso que la habilita y cuándo aparece.
//    gate: none (sin permiso), analytics (Analítica) o meta (Publicidad de Meta).
// ---------------------------------------------------------------------------
$need = 'Necesarias';
$func = 'Funcionales';
$anal = 'Analítica (opcional)';
$meta = 'Publicidad de Meta (opcional)';
$declared = array(
	'bsc_analytics_consent'     => array( $need, 'none', 'tema', 'al aceptar, rechazar o guardar preferencias' ),
	'bsc_meta_consent'          => array( $need, 'none', 'tema', 'al aceptar, rechazar o guardar preferencias' ),
	'bsc_ga4_order_consent'     => array( $need, 'analytics', 'tema', 'tras aceptar la analítica' ),
	'bsc_meta_purchase_consent' => array( $need, 'meta', 'tema', 'tras aceptar Meta' ),
	'bsc_skin_quiz_variant'     => array( $func, 'none', 'tema', 'primera visita al Skin Quiz, sin pedir permiso' ),
	'bsc_ep'                    => array( $anal, 'analytics', 'tema', 'tras aceptar la analítica' ),
	'bsc_search_journey'        => array( $anal, 'analytics', 'tema', 'tras aceptar la analítica' ),
	'wordpress_logged_in_*'     => array( $need, 'none', 'tema+WordPress', 'al iniciar sesión o crear cuenta' ),
	'wordpress_sec_*'           => array( $need, 'none', 'tema+WordPress', 'al iniciar sesión o crear cuenta' ),
	'wp_woocommerce_session_*'  => array( $need, 'none', 'WooCommerce', 'al usar la bolsa' ),
	'woocommerce_cart_hash'     => array( $need, 'none', 'WooCommerce', 'al usar la bolsa' ),
	'woocommerce_items_in_cart' => array( $need, 'none', 'WooCommerce', 'al usar la bolsa' ),
	'sbjs_*'                    => array( $anal, 'analytics', 'WooCommerce', 'tras aceptar la analítica' ),
	'_ga'                       => array( $anal, 'analytics', 'GA4', 'tras aceptar la analítica' ),
	'_ga_*'                     => array( $anal, 'analytics', 'GA4', 'tras aceptar la analítica' ),
	'_fbp'                      => array( $meta, 'meta', 'Meta', 'tras aceptar Meta' ),
	'_fbc'                      => array( $meta, 'meta', 'Meta', 'tras aceptar Meta' ),
);
// Filas que describen cookies de otro dominio, sin nombre fijo.
$descriptive_ok = array(
	'Cookies del widget de pago' => array( $need, 'inc/payments/wompi-compat.php', '~https://checkout\.wompi\.co/widget\.js~', 'Wompi las instala en su propio dominio al abrir el pago' ),
);
// Nombres que el tema toca pero que no llevan fila, con la razón.
$no_row = array(
	'_gid'                      => 'El tema solo la borra al rechazar; GA4 (gtag.js) no la crea.',
	'wc_facebook_signals_state' => 'El tema solo la borra; la crea el complemento Meta for WooCommerce, que no está en la copia local ni en CI. Verificar en producción con Meta activo y añadir fila si existe.',
);

// ---------------------------------------------------------------------------
// 3. Puntos del tema que escriben cookies. Cada uno debe tener un resolvedor.
// ---------------------------------------------------------------------------
$writers = '/\bsetcookie\s*\(|\bwc_setcookie\s*\(|document\.cookie\s*=(?!=)|cookieStore\.set\s*\(|\bwp_set_auth_cookie\s*\(|\$\.cookie\s*\(|\bCookies\.set\s*\(|[\'"]Set-Cookie\s*:/';
$hits    = array();
$files   = array(); // ruta relativa => contenido.
$iter    = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		static function ( SplFileInfo $file ): bool {
			$name = $file->getFilename();
			if ( $file->isDir() ) {
				return ! in_array( $name, array( '.git', 'node_modules', 'vendor', 'tests', 'test', '__tests__', '.claude', 'test-results', 'playwright-report' ), true );
			}
			return 1 === preg_match( '/\.(?:php|js|cjs|mjs)$/', $name ) && 1 !== preg_match( '/\.(?:min|test|spec)\.[cm]?js$/', $name );
		}
	)
);
foreach ( $iter as $file ) {
	$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
	$files[ $rel ] = cpi_read( $file->getPathname() );
	foreach ( preg_split( '/\R/', $files[ $rel ] ) as $i => $line ) {
		if ( preg_match( $writers, $line ) ) {
			$hits[] = array( $rel, $i + 1, $line );
		}
	}
}

$analytics_js = cpi_read( $root . '/js/analytics.js' );
$consent_php  = cpi_read( $root . '/inc/analytics/consent.php' );
$funnel_php   = cpi_read( $root . '/inc/analytics/funnel.php' );
$written      = array(); // name => list of array( source, seconds|null ).

/** Nombres que js/analytics.js escribe con writeCookie(), con su Max-Age. */
function cpi_analytics_js_writes( string $js, string $consent ): array {
	$vars = array();
	preg_match_all( "/\bvar (\w+) = '([^']*)';/", $js, $m, PREG_SET_ORDER );
	foreach ( $m as $v ) {
		$vars[ $v[1] ] = $v[2];
	}
	$ages = array();
	preg_match_all( '/\bvar (\w+) = ([\d\s*]+);/', $js, $m, PREG_SET_ORDER );
	foreach ( $m as $v ) {
		$ages[ $v[1] ] = cpi_product( $v[2] );
	}
	preg_match_all( '/<input type="checkbox" name="([a-z0-9_]+)"/', $consent, $m );
	$fields = $m[1];
	preg_match_all( '/(?<!function )\brenewOrderConsent\(\s*(\w+)/', $js, $m );
	$renewed = array_map( static fn( $v ) => $vars[ $v ] ?? "?$v", $m[1] );

	$out = array();
	preg_match_all( '/(?<!function )\bwriteCookie\(\s*([^,]+?)\s*,\s*([^,]+?)\s*,\s*([^,)]+?)\s*[,)]/', $js, $m, PREG_SET_ORDER );
	foreach ( $m as $call ) {
		list( , $name, , $age ) = $call;
		$seconds = ctype_digit( $age ) ? (int) $age : ( $ages[ $age ] ?? null );
		if ( 0 === $seconds ) {
			continue; // clearCookie(): borra, no instala.
		}
		if ( 'field.name' === $name ) {
			$names = $fields;
		} elseif ( 'cookie' === $name ) {
			$names = $renewed;
		} elseif ( isset( $vars[ $name ] ) ) {
			$names = array( $vars[ $name ] );
		} elseif ( preg_match( "/^'([^']+)'$/", $name, $lit ) ) {
			$names = array( $lit[1] );
		} else {
			$names = array( "?$name" );
		}
		foreach ( $names as $n ) {
			$out[] = array( $n, $seconds );
		}
	}
	return $out;
}

/** Nombres que js/analytics.js borra con clearCookie(). */
function cpi_analytics_js_clears( string $js ): array {
	$vars = array();
	preg_match_all( "/\bvar (\w+) = '([^']*)';/", $js, $m, PREG_SET_ORDER );
	foreach ( $m as $v ) {
		$vars[ $v[1] ] = $v[2];
	}
	$out = array();
	preg_match_all( '/\[([^\]]*)\]\.forEach\(clearCookie\)/', $js, $m );
	foreach ( $m[1] as $list ) {
		foreach ( array_map( 'trim', explode( ',', $list ) ) as $item ) {
			if ( preg_match( "/^'([^']+)'$/", $item, $lit ) ) {
				$out[] = $lit[1];
			} elseif ( preg_match( "/^'([^']+)'\s*\+/", $item, $lit ) ) {
				$out[] = $lit[1] . '*';
			}
		}
	}
	preg_match_all( "/(?<!function )\bclearCookie\(\s*'([^']+)'\s*\)/", $js, $m );
	$out = array_merge( $out, $m[1] );
	// revokeOrderConsent(X, ...) borra X cuando el permiso ya no existe.
	preg_match_all( '/(?<!function )\brevokeOrderConsent\(\s*(\w+)/', $js, $m );
	foreach ( $m[1] as $v ) {
		$out[] = $vars[ $v ] ?? "?$v";
	}
	return array_values( array_unique( $out ) );
}

foreach ( $hits as list( $rel, $line_no, $line ) ) {
	$where = "$rel:$line_no";
	if ( 'js/analytics.js' === $rel && false !== strpos( $line, "document.cookie = name + '='" ) ) {
		foreach ( cpi_analytics_js_writes( $analytics_js, $consent_php ) as list( $n, $s ) ) {
			if ( ! in_array( array( "$where (writeCookie)", $s ), $written[ $n ] ?? array(), true ) ) {
				$written[ $n ][] = array( "$where (writeCookie)", $s );
			}
		}
		cpi_check( true, "Resuelto el escritor de cookies de $where" );
	} elseif ( 'plugins/bsc-growth/assets/skin-quiz.js' === $rel && preg_match( '/document\.cookie\s*=\s*[\'`]([A-Za-z0-9_]+)=[^;]*;.*?max-age=(\d+)/i', $line, $c ) ) {
		$written[ $c[1] ][] = array( $where, (int) $c[2] );
		cpi_check( true, "Resuelto el escritor de cookies de $where" );
	} elseif ( 'inc/analytics/funnel.php' === $rel && preg_match( '/setcookie\(\s*([A-Z_]+)\s*,/', $line, $c )
		&& preg_match( "/const {$c[1]}\s*=\s*'([^']+)'/", $funnel_php, $name ) ) {
		// TTL: cada llamada a bsc_funnel_set_cookie() con una constante positiva.
		preg_match_all( '/(?<!function )\bbsc_funnel_set_cookie\([^;]*,\s*(-?)\s*([A-Z_]+)\s*\)/', $funnel_php, $calls, PREG_SET_ORDER );
		foreach ( $calls as $call ) {
			if ( '' === $call[1] && preg_match( "/const {$call[2]}\s*=\s*(\d+)\s*;/", $funnel_php, $ttl ) ) {
				$written[ $name[1] ][] = array( $where, (int) $ttl[1] );
			}
		}
		cpi_check( isset( $written[ $name[1] ] ), "Resuelto el escritor de cookies de $where ({$name[1]})" );
	} elseif ( 'inc/analytics/search-journey.php' === $rel && preg_match( '/\bsetcookie\(/', $line ) ) {
		// Nombre y TTL salen de las constantes del módulo (TTL en minutos).
		$sj = cpi_read( $root . '/inc/analytics/search-journey.php' );
		if ( preg_match( "/const BSC_SEARCH_JOURNEY_COOKIE\s*=\s*'([^']+)'/", $sj, $name ) && false !== strpos( $sj, "setcookie(\n\t\tBSC_SEARCH_JOURNEY_COOKIE," ) && preg_match( '/const BSC_SEARCH_JOURNEY_TTL\s*=\s*(\d+)\s*\*\s*MINUTE_IN_SECONDS\s*;/', $sj, $ttl ) ) {
			$written[ $name[1] ][] = array( $where, 60 * (int) $ttl[1] );
		}
		cpi_check( isset( $name[1], $written[ $name[1] ] ), "Resuelto el escritor de cookies de $where (bsc_search_journey)" );
	} elseif ( preg_match( '/\bwp_set_auth_cookie\(\s*[^,]+,\s*(true|false)/', $line, $c ) ) {
		foreach ( array( 'wordpress_logged_in_*', 'wordpress_sec_*' ) as $n ) {
			$written[ $n ][] = array( $where, 'true' === $c[1] ? 14 * 86400 : null );
		}
		cpi_check( true, "Resuelto el escritor de cookies de $where (sesión de WordPress)" );
	} else {
		cpi_check( false, "Escritura de cookies sin inventariar en $where: " . trim( $line ) . ' (añade su fila a page-cookies.php y su resolvedor aquí)' );
	}
}
cpi_check( count( $hits ) >= 6, 'El escaneo encontró los puntos de escritura conocidos (' . count( $hits ) . ')' );

// ---------------------------------------------------------------------------
// 4. Del código a la tabla: toda cookie escrita tiene fila, grupo y duración correctos.
// ---------------------------------------------------------------------------
foreach ( $written as $name => $sources ) {
	cpi_check( '?' !== $name[0], "El nombre $name se resuelve a un literal" );
	cpi_check( isset( $declared[ $name ] ), "$name está en el inventario del test" );
	cpi_check( isset( $rows[ $name ] ), "$name, escrita en {$sources[0][0]}, tiene fila en la política" );
	if ( ! isset( $rows[ $name ], $declared[ $name ] ) ) {
		continue;
	}
	cpi_check( $rows[ $name ][0] === $declared[ $name ][0], "$name está en el grupo «{$declared[ $name ][0]}» (tabla: «{$rows[ $name ][0]}»)" );
	foreach ( $sources as list( $where, $seconds ) ) {
		if ( null === $seconds ) {
			continue;
		}
		$human = cpi_human( $seconds );
		cpi_check( false !== stripos( $rows[ $name ][1], $human ), "$name dura $human según $where y la tabla dice «{$rows[ $name ][1]}»" );
	}
}

// ---------------------------------------------------------------------------
// 5. De la tabla al código: cada fila tiene una cookie real detrás.
// ---------------------------------------------------------------------------
foreach ( $rows as $token => $row ) {
	cpi_check( isset( $declared[ $token ] ), "La fila $token corresponde a una cookie inventariada" );
	if ( ! isset( $declared[ $token ] ) ) {
		continue;
	}
	cpi_check( $row[0] === $declared[ $token ][0], "La fila $token está en el grupo «{$declared[ $token ][0]}»" );
	if ( 'tema' === $declared[ $token ][2] || 'tema+WordPress' === $declared[ $token ][2] ) {
		cpi_check( isset( $written[ $token ] ), "La fila $token tiene una escritura real en el tema" );
	}
}
foreach ( $descriptive as $token => $row ) {
	$ok = $descriptive_ok[ $token ] ?? null;
	cpi_check( null !== $ok, "La fila descriptiva «{$token}» está justificada en el test" );
	if ( $ok ) {
		cpi_check( $row[0] === $ok[0] && 1 === preg_match( $ok[2], cpi_read( $root . '/' . $ok[1] ) ), "«{$token}»: {$ok[3]} ({$ok[1]})" );
	}
}
foreach ( $declared as $token => $info ) {
	cpi_check( isset( $rows[ $token ] ), "La cookie inventariada $token tiene fila" );
}

// ---------------------------------------------------------------------------
// 6. Terceros que el tema carga o habilita: evidencia en el tema.
// ---------------------------------------------------------------------------
cpi_check( false !== strpos( $analytics_js, "'https://www.googletagmanager.com/gtag/js?id='" ), 'GA4: el tema carga gtag.js (instala _ga y _ga_*)' );
cpi_check( 1 !== preg_match( '/cookie_(?:expires|prefix|domain|update|flags)/', $analytics_js ), 'GA4: el tema no cambia la duración ni el nombre de las cookies de Google (2 años por defecto)' );
cpi_check( false !== stripos( $rows['_ga'][1] ?? '', '2 años' ), 'GA4: la tabla dice 2 años para _ga' );
cpi_check( false !== strpos( $consent_php, "add_filter( 'facebook_for_woocommerce_integration_pixel_enabled', 'bsc_meta_filter_tracking'" ), 'Meta: el tema condiciona el píxel de Meta for WooCommerce (instala _fbp y _fbc)' );
cpi_warn( 'Meta: la duración de _fbp y _fbc (90 días) es la predeterminada de Meta y no se puede comprobar sin el complemento; verificar en producción.' );
cpi_check( 1 === preg_match( '/woocommerce_items_in_cart\|woocommerce_cart_hash\)=\/\.test\(document\.cookie\)/', cpi_read( $root . '/js/cart.js' ) ), 'WooCommerce: el tema lee las cookies de la bolsa' );
cpi_check( false !== strpos( cpi_read( $root . '/inc/analytics/order-attribution.php' ), "add_filter( 'wc_order_attribution_allow_tracking', 'bsc_order_attribution_default', PHP_INT_MAX )" ), 'WooCommerce: el tema controla la atribución de pedidos (sbjs_*)' );

foreach ( array( 'wc_session_expiration', 'wc_session_expiring', 'woocommerce_cookie', 'wc_order_attribution_cookie_lifetime_months', 'wc_order_attribution_session_length_minutes', 'auth_cookie_expiration' ) as $filter ) {
	$found = false;
	foreach ( $files as $text ) {
		if ( false !== strpos( $text, "'$filter'" ) ) {
			$found = true;
			break;
		}
	}
	cpi_check( ! $found, "El tema no filtra $filter (las duraciones de la tabla son las predeterminadas)" );
}

// Duraciones de WooCommerce y WordPress, si están junto al tema.
$wc = dirname( $root, 2 ) . '/plugins/woocommerce';
$wp = dirname( $root, 3 ) . '/wp-includes';
if ( is_dir( $wc ) ) {
	$session = cpi_read( $wc . '/includes/class-wc-session-handler.php' );
	cpi_check( false !== strpos( $session, "'wp_woocommerce_session_' . COOKIEHASH" ), 'WooCommerce: la cookie de sesión se llama wp_woocommerce_session_*' );
	cpi_check( false !== strpos( $session, 'is_user_logged_in() ? WEEK_IN_SECONDS : 2 * DAY_IN_SECONDS' ), 'WooCommerce: la sesión dura 2 días, o 7 con la cuenta abierta' );
	$row = $rows['wp_woocommerce_session_*'][1] ?? '';
	cpi_check( false !== stripos( $row, '2 días' ) && false !== stripos( $row, '7 días' ), "WooCommerce: la tabla recoge 2 y 7 días («{$row}»)" );
	cpi_check( false !== strpos( cpi_read( $wc . '/includes/class-wc-cart-session.php' ), 'wc_setcookie( $name, $value );' ), 'WooCommerce: woocommerce_cart_hash y woocommerce_items_in_cart son de sesión' );
	cpi_check( false !== stripos( $rows['woocommerce_cart_hash'][1] ?? '', 'Sesión' ), 'WooCommerce: la tabla dice «Sesión» para las cookies de la bolsa' );
	$controller = cpi_read( $wc . '/src/Internal/Orders/OrderAttributionController.php' );
	$sbjs       = cpi_read( $wc . '/assets/js/sourcebuster/sourcebuster.js' );
	if ( preg_match( "/'wc_order_attribution_cookie_lifetime_months',\s*([\d.]+)/", $controller, $life ) && preg_match( "/'wc_order_attribution_session_length_minutes',\s*(\d+)/", $controller, $len )
		&& false !== strpos( $sbjs, 'parseInt(params.lifetime * 30 * 24 * 60)' ) ) {
		$minutes = (int) ( (float) $life[1] * 30 * 24 * 60 );
		cpi_check( 0 === $minutes, 'Sourcebuster: con la vida de WooCommerce las sbjs_* quedan como cookies de sesión del navegador' );
		cpi_check( false !== stripos( $rows['sbjs_*'][1] ?? '', 'Sesión' ) && false !== stripos( $rows['sbjs_*'][1] ?? '', cpi_human( 60 * (int) $len[1] ) ), 'Sourcebuster: la tabla recoge la sesión y sbjs_session de ' . cpi_human( 60 * (int) $len[1] ) );
	} else {
		cpi_check( false, 'Sourcebuster: no se pudieron leer la vida y la sesión de las sbjs_* en WooCommerce' );
	}
	$attribution = cpi_read( $wc . '/assets/js/frontend/order-attribution.js' );
	cpi_check( false !== strpos( $attribution, 'removeTrackingCookies();' ) && false !== strpos( $attribution, "'sbjs_session'" ), 'Tras rechazar: WooCommerce borra las sbjs_* cuando el tema apaga la atribución' );
	cpi_check( false !== strpos( cpi_read( $wc . '/includes/wc-product-functions.php' ), "is_active_widget( false, false, 'woocommerce_recently_viewed_products', true )" ), 'WooCommerce: woocommerce_recently_viewed solo existe con el widget de vistos recientemente' );
} else {
	cpi_skip( 'WooCommerce no está junto al tema: no se contrastan sus duraciones' );
}
if ( is_dir( $wp ) ) {
	$pluggable = cpi_read( $wp . '/pluggable.php' );
	$constants = cpi_read( $wp . '/default-constants.php' );
	cpi_check( false !== strpos( $constants, "'wordpress_logged_in_' . COOKIEHASH" ) && false !== strpos( $constants, "'wordpress_sec_' . COOKIEHASH" ), 'WordPress: nombres wordpress_logged_in_* y wordpress_sec_*' );
	cpi_check( false !== strpos( $pluggable, "apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS" ), 'WordPress: «recordarme» dura 14 días; sin él, la cookie es de sesión' );
} else {
	cpi_skip( 'WordPress no está junto al tema: no se contrastan sus duraciones' );
}
foreach ( $files as $text ) {
	if ( false !== strpos( $text, 'woocommerce_recently_viewed' ) ) {
		cpi_check( false, 'El tema usa woocommerce_recently_viewed: añade su fila' );
		break;
	}
}

// ---------------------------------------------------------------------------
// 7. Permiso: primera visita, tras aceptar y tras rechazar.
// ---------------------------------------------------------------------------
$ga4 = cpi_read( $root . '/inc/analytics/ga4.php' );
cpi_check( false !== strpos( $ga4, "defined( 'BSC_GA4_REQUIRE_CONSENT' ) ? (bool) BSC_GA4_REQUIRE_CONSENT : true;" ), 'Primera visita: GA4 exige permiso salvo que se desactive a propósito' );

$update = cpi_body( $analytics_js, 'function updateTracking() {' );
$gate   = strpos( $update, 'if (!allowAnalytics) {' );
$back   = false === $gate ? false : strpos( $update, 'return;', $gate );
cpi_check( false !== strpos( $update, 'var allowAnalytics = hasAnalyticsConsent();' ) && false !== $back, 'updateTracking() sale antes de medir si no hay permiso de analítica' );
foreach ( array( 'startAnalytics()', 'renewOrderConsent(analyticsOrderCookie' ) as $call ) {
	$at = strpos( $update, $call );
	cpi_check( false !== $at && false !== $back && $at > $back, "Tras aceptar: $call solo corre después de la comprobación de permiso" );
}
foreach ( preg_split( '/\R/', $analytics_js ) as $i => $line ) {
	if ( preg_match( '/(?<!function )\brenewOrderConsent\(\s*(\w+)/', $line, $c ) ) {
		$ok = 'purchaseConsentCookie' === $c[1] ? false !== strpos( $line, 'metaAllowed' )
			: ( false !== strpos( $line, 'hasAnalyticsConsent()' ) || false !== strpos( $analytics_js, "if (measurementId && hasAnalyticsConsent()) {\n        renewOrderConsent(analyticsOrderCookie" ) || false !== strpos( $update, trim( $line ) ) );
		cpi_check( $ok, 'Tras aceptar: js/analytics.js:' . ( $i + 1 ) . " escribe {$c[1]} solo con permiso" );
	}
}
$save = cpi_body( $analytics_js, 'function savePreferences(reject) {' );
cpi_check( false !== strpos( $save, "writeCookie(field.name, !reject && field.checked ? 'granted' : 'denied', preferenceMaxAge);" ), 'Las cookies de preferencia solo se escriben al elegir (aceptar, rechazar o guardar)' );
cpi_check( 1 === substr_count( $analytics_js, 'writeCookie(field.name' ), 'Ninguna otra ruta escribe bsc_analytics_consent ni bsc_meta_consent' );

$order = cpi_read( $root . '/inc/analytics/order-attribution.php' );
cpi_check( 1 === preg_match( '/function bsc_order_attribution_default\( \$permitted \): bool \{.*?\n\treturn false;\n\}/s', $order ), 'Primera visita: la atribución de WooCommerce empieza apagada en el servidor' );
cpi_check( false !== strpos( cpi_body( $analytics_js, 'function allowOrderTracking() {' ), "consentState(analyticsCookie) === 'granted'" ), 'Tras aceptar: el navegador solo enciende sbjs_* con permiso de analítica' );

$metrics = cpi_read( $root . '/inc/analytics/metrics.php' );
cpi_check( false !== strpos( $metrics, "return 'granted' === ( \$_COOKIE['bsc_analytics_consent'] ?? '' );" ) && false !== strpos( cpi_body( $funnel_php, 'function bsc_funnel_can_record(): bool {' ), 'bsc_metrics_activity_allowed()' ), 'bsc_ep exige el permiso de analítica' );
preg_match_all( '/bsc_funnel_current_episode\( true \)/', $funnel_php, $m, PREG_OFFSET_CAPTURE );
foreach ( $m[0] as $call ) {
	$fn   = strrpos( substr( $funnel_php, 0, $call[1] ), "\nfunction " );
	$body = substr( $funnel_php, $fn, $call[1] - $fn );
	cpi_check( false !== strpos( $body, 'function bsc_funnel_current_episode' ) || false !== strpos( $body, 'bsc_funnel_can_record()' ), 'bsc_ep: crear un episodio en el byte ' . $call[1] . ' exige bsc_funnel_can_record()' );
}

$meta_allowed = cpi_body( $consent_php, 'function bsc_meta_tracking_allowed(): bool {' );
cpi_check( false !== strpos( $meta_allowed, 'if ( ! bsc_meta_has_consent()' ), 'Primera visita: el píxel de Meta no carga sin permiso' );
cpi_check( false !== strpos( $consent_php, "wp_dequeue_script( 'wc-facebook-signals' );" ), 'Sin permiso de Meta se retira el script de señales' );

$clears = cpi_analytics_js_clears( $analytics_js );
foreach ( $rows as $token => $row ) {
	if ( ! in_array( $row[0], array( $anal, $meta ), true ) ) {
		continue;
	}
	if ( in_array( $token, $clears, true ) ) {
		cpi_check( true, "Tras rechazar: el tema borra $token" );
	} elseif ( 'sbjs_*' === $token ) {
		cpi_check( false !== strpos( $analytics_js, 'if (tracker.params.allowTracking !== enabled) setTracking(enabled);' ), 'Tras rechazar: el tema apaga la atribución y WooCommerce borra sbjs_*' );
	} elseif ( 'bsc_ep' === $token ) {
		cpi_warn( 'Tras rechazar: bsc_ep es HttpOnly, no se borra desde el navegador; el servidor deja de usarla y vence a los 30 minutos sin actividad.' );
	} elseif ( 'bsc_search_journey' === $token ) {
		$sj_allowed = cpi_body( cpi_read( $root . '/inc/analytics/search-journey.php' ), 'function bsc_search_journey_allowed(): bool {' );
		cpi_check( false !== strpos( $sj_allowed, 'bsc_metrics_activity_allowed()' ), 'bsc_search_journey exige el permiso de analítica' );
		cpi_warn( 'Tras rechazar: bsc_search_journey es HttpOnly, no se borra desde el navegador; el servidor deja de usarla y vence a los 30 minutos sin actividad.' );
	} else {
		cpi_check( false, "Tras rechazar: nadie borra $token" );
	}
}
foreach ( array( 'bsc_ga4_order_consent', 'bsc_meta_purchase_consent' ) as $receipt ) {
	cpi_check( in_array( $receipt, $clears, true ), "Tras rechazar: se borra el comprobante $receipt" );
}
foreach ( $no_row as $name => $reason ) {
	$touched = in_array( $name, $clears, true ) || isset( $written[ $name ] );
	cpi_check( ! isset( $written[ $name ] ), "$name no se escribe en el tema (solo se borra)" );
	if ( $touched ) {
		cpi_warn( "$name sin fila: $reason" );
	}
}
foreach ( $clears as $name ) {
	$base = rtrim( $name, '*' );
	$ok   = isset( $rows[ $name ] ) || isset( $no_row[ $name ] ) || isset( $rows[ $base . '*' ] );
	cpi_check( $ok, "La cookie que se borra $name tiene fila o justificación" );
}

// Resumen por momento.
$phases = array();
foreach ( $declared as $token => $info ) {
	$phases[ $info[3] ][] = $token;
}
foreach ( $phases as $phase => $names ) {
	echo "INFO $phase: " . implode( ', ', $names ) . "\n";
}

echo "\nResumen: $passes PASS, $fails FAIL, " . count( $warns ) . " WARN\n";
exit( $fails > 0 ? 1 : 0 );

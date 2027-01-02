<?php
/**
 * REV02: revisión independiente de privacidad del tema con valores centinela. Solo datos sintéticos.
 *
 * Comprueba que los almacenes propios del tema con correo (contacto, boletín, creadoras y bolsas guardadas) entran en las
 * herramientas de privacidad de WordPress, que ningún manejador AJAX público devuelve el centinela sin sesión ni nonce, que
 * esas opciones no se cargan en cada página y que los avisos de fallo de correo no copian datos personales al registro de PHP.
 * Al final muestra, como dato informativo, cuántas líneas de los registros locales tienen forma de correo o de celular (solo
 * conteos). Limpia cada fila centinela aunque falle.
 *
 * Uso: powershell -File tools/test-payment-lab.ps1 -Woo tests/privacy-review-integration.php -Hpos 1 (laboratorio aislado, sin
 * wp-config ni red). Los registros que cuenta al final son los del laboratorio, no los de un sitio real.
 */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
$GLOBALS['rev02_mail_calls'] = 0;
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][]      = array( 'function' => static function () { ++$GLOBALS['rev02_mail_calls']; return false; }, 'accepted_args' => 0 );
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked', 'Local test only' ), 'accepted_args' => 0 );
require __DIR__ . '/support/isolated-wp.php';
add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new RuntimeException( 'wp_die' ); }, PHP_INT_MAX );

$GLOBALS['rev02_fail'] = 0;
function rev02_chk( bool $ok, string $label ): void {
	if ( ! $ok ) {
		++$GLOBALS['rev02_fail'];
		echo "FAIL $label\n";
		return;
	}
	echo "PASS $label\n";
}

$hex   = bin2hex( random_bytes( 4 ) );
$mark  = 'rev02c' . $hex;
$email = $mark . '@example.invalid';
$other = 'rev02o' . $hex . '@example.invalid';
$phone = '300026' . substr( (string) hexdec( $hex ), -4 );
$third = 'rev02n' . $hex . '@example.invalid';
$GLOBALS['rev02_emails'] = array( $email, $other, $third );
$stores = array(
	'bsc_contact_messages'       => 'form-data',
	'bsc_newsletter_subscribers' => 'form-data',
	'bsc_creator_applications'   => 'form-data',
	'bsc_abandoned_carts'        => 'abandoned-cart-rows',
);

/** Edita una opción real solo para añadir o quitar las filas centinela, sin leer ni mostrar las demás. */
function rev02_edit( string $option, string $lock, callable $edit ): void {
	BSC_DB_Lock::run( $lock, static function () use ( $option, $edit ): void {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( $option, 'options' );
		$rows = get_option( $option, array() );
		$rows = is_array( $rows ) ? $rows : array();
		$next = $edit( $rows );
		if ( $next !== $rows ) {
			update_option( $option, array_values( $next ), false );
		}
	}, 5 );
}
function rev02_mine( $row ): bool {
	return is_array( $row ) && in_array( strtolower( (string) ( $row['email'] ?? '' ) ), $GLOBALS['rev02_emails'], true );
}
function rev02_cleanup(): void {
	foreach ( $GLOBALS['rev02_stores'] as $option => $lock ) {
		rev02_edit( $option, $lock, static fn( array $rows ): array => array_values( array_filter( $rows, static fn( $row ): bool => ! rev02_mine( $row ) ) ) );
	}
	foreach ( array( 'contact', 'contact_status', 'newsletter', 'search' ) as $scope ) {
		delete_transient( bsc_rate_limit_key( $scope ) );
	}
	if ( ! empty( $GLOBALS['rev02_note_keys'] ) ) {
		BSC_DB_Lock::run( 'crm-notes', static function (): void {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'bsc_growth_customer_notes', 'options' );
			$notes = get_option( 'bsc_growth_customer_notes', array() );
			if ( is_array( $notes ) && array_intersect_key( $notes, array_flip( $GLOBALS['rev02_note_keys'] ) ) ) {
				update_option( 'bsc_growth_customer_notes', array_diff_key( $notes, array_flip( $GLOBALS['rev02_note_keys'] ) ), false );
			}
		}, 5 );
	}
	foreach ( $GLOBALS['rev02_orders'] ?? array() as $id ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->delete( true );
		}
	}
	$GLOBALS['rev02_orders'] = array();
	if ( ! empty( $GLOBALS['rev02_user'] ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $GLOBALS['rev02_user'] );
		$GLOBALS['rev02_user'] = 0;
	}
}
function rev02_count( string $option, ?string $only = null ): int {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( $option, 'options' );
	$rows = array_filter( (array) get_option( $option, array() ), 'rev02_mine' );
	return null === $only ? count( $rows ) : count( array_filter( $rows, static fn( $row ): bool => 0 === strcasecmp( (string) $row['email'], $only ) ) );
}
function rev02_total( string $only ): int {
	return array_sum( array_map( static fn( string $option ): int => rev02_count( $option, $only ), array_keys( $GLOBALS['rev02_stores'] ) ) );
}
/** Ejecuta un manejador AJAX y devuelve solo su salida; cualquier error queda como texto propio, no como fallo de la prueba. */
function rev02_run( callable $handler ): string {
	ob_start();
	try {
		$handler();
	} catch ( Throwable $error ) {
		echo 'wp_die' === $error->getMessage() ? '' : '[' . get_class( $error ) . ']';
	}
	return (string) ob_get_clean();
}
function rev02_leaks( string $out, array $needles ): bool {
	foreach ( $needles as $needle ) {
		if ( '' !== $needle && false !== stripos( $out, $needle ) ) {
			return true;
		}
	}
	return false;
}
$GLOBALS['rev02_stores'] = $stores;
register_shutdown_function( static function (): void {
	if ( '' !== ( $GLOBALS['rev02_probe'] ?? '' ) ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		echo 'FAIL AJAX público: ' . $GLOBALS['rev02_probe'] . " terminó el proceso sin pasar por wp_die\n";
		rev02_cleanup();
		exit( 1 );
	}
	rev02_cleanup();
} );

$now      = current_time( 'mysql' );
$secret   = 'Mensaje centinela ' . $mark . ' tel ' . $phone;
$contact  = wp_generate_uuid4();
$seed     = array(
	'bsc_contact_messages'       => array(
		array( 'id' => $contact, 'name' => 'Nombre ' . $mark, 'email' => $email, 'message' => $secret, 'date' => $now, 'status' => 'new', 'consent' => true ),
		array( 'id' => wp_generate_uuid4(), 'name' => 'Otra persona', 'email' => $other, 'message' => 'Mensaje de otra persona sintética.', 'date' => $now, 'status' => 'new', 'consent' => true ),
	),
	'bsc_newsletter_subscribers' => array(
		array( 'email' => strtoupper( $email ), 'date' => $now, 'status' => 'new', 'consent' => true ),
		array( 'email' => $other, 'date' => $now, 'status' => 'new', 'consent' => true ),
	),
	'bsc_creator_applications'   => array(
		array( 'id' => wp_generate_uuid4(), 'nombre' => 'Nombre ' . $mark, 'email' => $email, 'instagram' => '@' . $mark, 'mensaje' => $secret, 'status' => 'new', 'date' => $now ),
	),
	'bsc_abandoned_carts'        => array(
		array( 'cart_hash' => md5( $mark ), 'customer_id' => 0, 'email' => $email, 'items' => array(), 'total_html' => '$1', 'token' => $mark, 'created_at' => $now, 'updated_at' => $now, 'reminded_at' => '', 'recovered_at' => '', 'converted_at' => '', 'stopped_at' => $now ),
		array( 'cart_hash' => md5( $other ), 'customer_id' => 0, 'email' => $other, 'items' => array(), 'total_html' => '$1', 'token' => 'o' . $hex, 'created_at' => $now, 'updated_at' => $now, 'reminded_at' => '', 'recovered_at' => '', 'converted_at' => '', 'stopped_at' => $now ),
	),
);
$old_log = ini_get( 'error_log' );
$log     = tempnam( get_temp_dir(), 'rev02' );
try {
	foreach ( $seed as $option => $rows ) {
		rev02_edit( $option, $stores[ $option ], static fn( array $current ): array => array_merge( $current, $rows ) );
	}
	rev02_chk( 4 === rev02_total( $email ) && 3 === rev02_total( $other ), 'Fixture: filas centinela sembradas' );

	// 1. Las herramientas de privacidad de WordPress conocen cada almacén del tema con correo.
	$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
	$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
	$keys      = array( 'bsc-theme-contact', 'bsc-theme-newsletter', 'bsc-theme-creators', 'bsc-theme-abandoned-cart' );
	rev02_chk( array() === array_diff( $keys, array_keys( $exporters ) ), 'Exportar datos personales incluye contacto, boletín, creadoras y bolsas guardadas' );
	rev02_chk( array() === array_diff( $keys, array_keys( $erasers ) ), 'Borrar datos personales incluye contacto, boletín, creadoras y bolsas guardadas' );

	// 2. La exportación trae lo de la persona y nada de otra.
	if ( array() === array_diff( $keys, array_keys( $exporters ) ) ) {
		$export = '';
		$groups = 0;
		foreach ( $keys as $key ) {
			$page    = call_user_func( $exporters[ $key ]['callback'], $email, 1 );
			$groups += count( $page['data'] ?? array() );
			$export .= wp_json_encode( $page );
		}
		rev02_chk( 4 === $groups && str_contains( $export, $secret ) && str_contains( $export, '@' . $mark ), 'Exportación: cuatro registros de la persona, con mensaje y redes' );
		rev02_chk( ! str_contains( $export, $other ) && false === stripos( $export, 'otra persona' ), 'Exportación: ningún dato de otra persona' );
	}

	// 3. Las listas con correos no se cargan en cada petición.
	global $wpdb;
	$autoload = $wpdb->get_results( "SELECT option_name, autoload FROM {$wpdb->options} WHERE option_name IN ('bsc_contact_messages','bsc_newsletter_subscribers','bsc_creator_applications','bsc_abandoned_carts')", ARRAY_A );
	$loaded   = array_filter( $autoload, static fn( array $row ): bool => in_array( $row['autoload'], array( 'yes', 'on', 'auto-on', 'auto' ), true ) );
	rev02_chk( 4 === count( $autoload ) && array() === $loaded, 'Autoload: las cuatro listas con correos quedan fuera de la carga automática' );

	// 4. Ningún manejador AJAX público devuelve el centinela sin sesión ni nonce.
	wp_set_current_user( 0 );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REMOTE_ADDR']    = '203.0.113.60';
	// Solo los manejadores definidos en este tema (incluidos sus plugins internos); los de plugins de terceros no son de esta revisión.
	$root    = wp_normalize_path( get_template_directory() ) . '/';
	$probes  = array();
	foreach ( $GLOBALS['wp_filter'] as $hook => $filter ) {
		if ( ! str_starts_with( (string) $hook, 'wp_ajax_nopriv_' ) ) {
			continue;
		}
		foreach ( $filter->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				try {
					$reflection = is_array( $function ) ? new ReflectionMethod( $function[0], $function[1] ) : new ReflectionFunction( $function );
				} catch ( ReflectionException $error ) {
					continue;
				}
				if ( str_starts_with( wp_normalize_path( (string) $reflection->getFileName() ), $root ) ) {
					$probes[] = array( $hook, $function );
				}
			}
		}
	}
	$leaked = array();
	foreach ( $probes as list( $hook, $function ) ) {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$GLOBALS['rev02_probe'] = $hook;
		$out      = rev02_run( static fn() => call_user_func( $function ) );
		$GLOBALS['rev02_probe'] = '';
		if ( rev02_leaks( $out, array( $email, $mark, $phone ) ) ) {
			$leaked[] = $hook;
		}
	}
	rev02_chk( count( $probes ) >= 25 && array() === $leaked, 'AJAX público del tema: ' . count( $probes ) . ' manejadores sin nonce, ninguno devuelve el centinela' . ( $leaked ? ' (' . implode( ',', $leaked ) . ')' : '' ) );

	// 5. Con nonce de visitante, las consultas públicas tampoco revelan el centinela.
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$nonce                     = wp_create_nonce( 'bsc_ajax_action' );
	$_POST                     = array( 'nonce' => $nonce, 'ref' => $contact, 'email' => $other );
	$_REQUEST                  = $_POST;
	$out                       = rev02_run( 'bsc_contact_status' );
	rev02_chk( str_contains( $out, '"success":false' ) && ! rev02_leaks( $out, array( $email, $mark, $phone ) ), 'Consulta de radicado con correo ajeno: ni estado ni datos' );
	if ( function_exists( 'bsc_search_products' ) ) {
		$_POST    = array( 'nonce' => $nonce, 'query' => $email, 'term' => $email, 's' => $mark );
		$_REQUEST = $_POST;
		$out      = rev02_run( 'bsc_search_products' );
		rev02_chk( ! rev02_leaks( $out, array( $email, $phone ) ) && ! str_contains( $out, $secret ), 'Búsqueda pública por correo centinela no devuelve datos de formularios' );
	}

	// 6. Los avisos de correo fallido no copian datos personales al registro de PHP.
	ini_set( 'error_log', $log );
	foreach ( array( 'contact', 'newsletter' ) as $scope ) {
		delete_transient( bsc_rate_limit_key( $scope ) );
	}
	$_POST    = array( 'nonce' => $nonce, 'bsc_name' => 'Nombre ' . $mark, 'bsc_email' => $other, 'bsc_message' => $secret );
	$_REQUEST = $_POST;
	$contact_out = rev02_run( 'bsc_contact_form_submit' );
	$_POST    = array( 'nonce' => $nonce, 'email' => $third );
	$_REQUEST = $_POST;
	$news_out = rev02_run( 'bsc_newsletter_subscribe' );
	ini_set( 'error_log', false === $old_log ? '' : $old_log );
	$written = (string) file_get_contents( $log );
	rev02_chk( str_contains( $contact_out, '"success":true' ) && str_contains( $news_out, '"success":true' ) && $GLOBALS['rev02_mail_calls'] >= 2 && 1 === rev02_total( $third ), 'Formularios guardan el registro aunque el correo falle (simulado)' );
	// Las líneas del tema empiezan por «BSC». Las demás vienen del entorno local (fuera del repositorio) y solo se cuentan.
	$theme_lines = array_filter( explode( "\n", $written ), static fn( string $line ): bool => 1 === preg_match( '/^\[[^\]]+\] BSC /', $line ) );
	$foreign     = array_filter( explode( "\n", $written ), static fn( string $line ): bool => '' !== trim( $line ) && 1 !== preg_match( '/^\[[^\]]+\] BSC /', $line ) );
	rev02_chk( 2 === count( $theme_lines ) && ! rev02_leaks( implode( "\n", $theme_lines ), array( $other, $third, $mark, $phone, $secret ) ), 'Registro de PHP: los dos avisos de fallo del tema no llevan correo, nombre, teléfono ni mensaje' );
	echo 'INFO registro de PHP: ' . count( $foreign ) . ' líneas ajenas al tema durante el envío, ' . count( array_filter( $foreign, static fn( string $line ): bool => rev02_leaks( $line, array( $other, $third, $mark ) ) ) ) . " con el nombre o correo centinela\n";

	// 7. Borrar por correo quita solo a esa persona y repetir no cambia nada.
	if ( array() === array_diff( $keys, array_keys( $erasers ) ) ) {
		$before_other = rev02_total( $other );
		$removed      = 0;
		foreach ( $keys as $key ) {
			$result   = call_user_func( $erasers[ $key ]['callback'], $email, 1 );
			$removed += ! empty( $result['items_removed'] ) && empty( $result['items_retained'] ) && ! empty( $result['done'] ) ? 1 : 0;
		}
		$left = 0;
		foreach ( array_keys( $stores ) as $option ) {
			wp_cache_delete( $option, 'options' );
			foreach ( (array) get_option( $option, array() ) as $row ) {
				$left += is_array( $row ) && 0 === strcasecmp( (string) ( $row['email'] ?? '' ), $email ) ? 1 : 0;
			}
		}
		$after_other = rev02_total( $other );
		rev02_chk( 4 === $removed && 0 === $left, 'Borrado: las cuatro listas quedan sin filas del correo (sin distinguir mayúsculas)' );
		rev02_chk( $before_other === $after_other && $after_other >= 3, 'Borrado: las filas de otra persona siguen intactas' );
		$again = 0;
		foreach ( $keys as $key ) {
			$result = call_user_func( $erasers[ $key ]['callback'], $email, 1 );
			$again += empty( $result['items_removed'] ) && empty( $result['items_retained'] ) ? 1 : 0;
		}
		rev02_chk( 4 === $again, 'Borrado repetido: nada que quitar, sin errores' );
	}

	// 8. Notas de atención del CRM y cédula del checkout: entran en exportar y borrar, sin tocar a otra persona.
	$user_id = wp_insert_user( array( 'user_login' => $mark, 'user_email' => $email, 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ) );
	rev02_chk( is_int( $user_id ), 'Fixture: cuenta sintética creada' );
	$GLOBALS['rev02_user'] = is_int( $user_id ) ? $user_id : 0;
	$cedula                = '9' . substr( (string) hexdec( $hex ), -8 );
	$GLOBALS['rev02_note_keys'] = array( 'user-' . $user_id, 'email-' . md5( $email ), 'email-' . md5( $other ) );
	BSC_DB_Lock::run( 'crm-notes', static function () use ( $user_id, $email, $other, $secret ): void {
		wp_cache_delete( 'bsc_growth_customer_notes', 'options' );
		$notes = get_option( 'bsc_growth_customer_notes', array() );
		$notes = is_array( $notes ) ? $notes : array();
		$notes[ 'user-' . $user_id ]       = array( 'note' => $secret, 'updated_at' => current_time( 'mysql' ), 'updated_by' => 0 );
		$notes[ 'email-' . md5( $email ) ] = array( 'note' => $secret, 'updated_at' => current_time( 'mysql' ), 'updated_by' => 0 );
		$notes[ 'email-' . md5( $other ) ] = array( 'note' => 'Nota de otra persona sintética.', 'updated_at' => current_time( 'mysql' ), 'updated_by' => 0 );
		update_option( 'bsc_growth_customer_notes', $notes, false );
	}, 5 );
	update_user_meta( $user_id, 'billing_cedula', $cedula );
	update_user_meta( $user_id, '_billing_cedula', $cedula );
	$order = wc_create_order( array( 'customer_id' => $user_id ) );
	$order->set_billing_email( $email );
	$order->update_meta_data( '_billing_cedula', $cedula );
	$order->save();
	$GLOBALS['rev02_orders'] = array( $order->get_id() );
	$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
	$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );
	$crm_ready = isset( $exporters['bsc-theme-crm-notes'], $erasers['bsc-theme-crm-notes'] );
	rev02_chk( $crm_ready, 'Exportar y borrar incluyen las notas de atención del CRM' );
	if ( $crm_ready ) {
		$page = call_user_func( $exporters['bsc-theme-crm-notes']['callback'], $email, 1 );
		rev02_chk( 2 === count( $page['data'] ) && str_contains( wp_json_encode( $page ), $mark ) && false === stripos( wp_json_encode( $page ), 'otra persona' ), 'CRM: exporta las dos notas de la persona (cuenta y correo) y ninguna ajena' );
		$gone = call_user_func( $erasers['bsc-theme-crm-notes']['callback'], $email, 1 );
		wp_cache_delete( 'bsc_growth_customer_notes', 'options' );
		$notes = (array) get_option( 'bsc_growth_customer_notes', array() );
		rev02_chk( ! empty( $gone['items_removed'] ) && ! isset( $notes[ 'user-' . $user_id ], $notes[ 'email-' . md5( $email ) ] ) && isset( $notes[ 'email-' . md5( $other ) ] ), 'CRM: borra las notas de la persona y conserva la de otra' );
	}
	$customer_export = wp_json_encode( WC_Privacy_Exporters::customer_data_exporter( $email, 1 ) );
	$order_export    = wp_json_encode( WC_Privacy_Exporters::order_data_exporter( $email, 1 ) );
	rev02_chk( str_contains( $customer_export, $cedula ) && str_contains( $order_export, $cedula ), 'Exportación de WooCommerce incluye la cédula de la cuenta y del pedido' );
	WC_Privacy_Erasers::customer_data_eraser( $email, 1 );
	WC_Privacy_Erasers::remove_order_personal_data( wc_get_order( $order->get_id() ) );
	clean_user_cache( $user_id );
	$fresh = wc_get_order( $order->get_id() );
	rev02_chk( '' === (string) get_user_meta( $user_id, 'billing_cedula', true ) && '' === (string) get_user_meta( $user_id, '_billing_cedula', true ), 'Borrado de WooCommerce quita la cédula de la cuenta' );
	rev02_chk( $fresh && $cedula !== (string) $fresh->get_meta( '_billing_cedula', true ) && 'yes' === $fresh->get_meta( '_anonymized', true ), 'Anonimizar el pedido reemplaza la cédula' );

	// Informativo: conteos de forma de correo o celular en los registros locales y en opciones autocargadas. Nunca se imprimen valores.
	$pattern = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|(?<!\d)(?:\+?57\s?)?3\d{2}\s?\d{3}\s?\d{4}(?!\d)/';
	$files   = array_merge( array( WP_CONTENT_DIR . '/debug.log' ), glob( wp_upload_dir()['basedir'] . '/wc-logs/*.log' ) ?: array() );
	$lines   = 0;
	$hits    = 0;
	foreach ( $files as $file ) {
		if ( ! is_file( $file ) || filesize( $file ) > 50 * MB_IN_BYTES ) {
			continue;
		}
		foreach ( (array) file( $file, FILE_IGNORE_NEW_LINES ) as $line ) {
			++$lines;
			$hits += preg_match( $pattern, (string) $line ) ? 1 : 0;
		}
	}
	echo 'INFO registros locales: ' . count( array_filter( $files, 'is_file' ) ) . " archivos, $lines líneas, $hits con forma de correo o celular\n";
	$auto = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto') AND option_name LIKE 'bsc\\_%' AND option_value REGEXP '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\\\.[A-Za-z]{2,}'" );
	echo "INFO opciones bsc_* autocargadas con forma de correo: $auto\n";
} finally {
	ini_set( 'error_log', false === $old_log ? '' : $old_log );
	if ( is_file( $log ) ) {
		unlink( $log );
	}
	$_POST    = array();
	$_REQUEST = array();
	$created = $GLOBALS['rev02_orders'] ?? array();
	rev02_cleanup();
	$residue = array_sum( array_map( 'rev02_count', array_keys( $stores ) ) );
	wp_cache_delete( 'bsc_growth_customer_notes', 'options' );
	$notes   = (array) get_option( 'bsc_growth_customer_notes', array() );
	$residue += count( array_intersect_key( $notes, array_flip( $GLOBALS['rev02_note_keys'] ?? array() ) ) );
	$residue += false === get_user_by( 'email', $email ) ? 0 : 1;
	foreach ( $created as $id ) {
		$residue += wc_get_order( $id ) ? 1 : 0;
	}
	rev02_chk( 0 === $residue, 'Limpieza: no queda ninguna fila, nota, cuenta ni pedido centinela' );
}
echo 0 === $GLOBALS['rev02_fail'] ? "OK privacy-review\n" : "FALLARON {$GLOBALS['rev02_fail']}\n";
exit( 0 === $GLOBALS['rev02_fail'] ? 0 : 1 );

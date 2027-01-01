<?php
/**
 * DEM-05: descuento de primera compra a cambio de la inscripcion a la Newsletter.
 *
 * Construido pero APAGADO por defecto: la dueña aun no autoriza esta oferta. Mientras
 * `bsc_first_purchase_offer_enabled` sea 0 no se muestra nada, no se crea ningun cupon y
 * el flujo de la Newsletter queda igual que antes. Las reglas (porcentaje, tope, vigencia,
 * subtotal minimo) viven en inc/first-purchase-offer-config.php.
 *
 * El cupon NO se envia por correo: se muestra en pantalla al terminar la inscripcion.
 * La medicion es solo de cifras agregadas (sin correos).
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

wp_cache_add_non_persistent_groups( 'bsc_fpo_paid' );

/** Interruptor general. Apagado hasta que la dueña lo apruebe. */
function bsc_first_purchase_offer_enabled(): bool {
	return (bool) get_option( 'bsc_first_purchase_offer_enabled', 0 );
}

/**
 * Reglas de la oferta, ya saneadas.
 *
 * @return array{percent:float,cap_cop:int,expiry_days:int,min_subtotal:int,code_prefix:string}
 */
function bsc_fpo_config(): array {
	$raw = include get_template_directory() . '/inc/first-purchase-offer-config.php';
	$raw = apply_filters( 'bsc_first_purchase_offer_config', is_array( $raw ) ? $raw : array() );
	$raw = is_array( $raw ) ? $raw : array();

	$prefix = strtoupper( preg_replace( '/[^A-Za-z0-9-]/', '', (string) ( $raw['code_prefix'] ?? 'BIENVENIDA-' ) ) );

	return array(
		'percent'      => max( 1.0, min( 100.0, (float) ( $raw['percent'] ?? 10 ) ) ),
		'cap_cop'      => max( 0, (int) ( $raw['cap_cop'] ?? 0 ) ),
		'expiry_days'  => max( 1, min( 365, (int) ( $raw['expiry_days'] ?? 15 ) ) ),
		'min_subtotal' => max( 0, (int) ( $raw['min_subtotal'] ?? 0 ) ),
		'code_prefix'  => '' !== $prefix ? $prefix : 'BIENVENIDA-',
	);
}

/* ------------------------------------------------------------------------- */
/* Elegibilidad: solo quien no ha pagado ningun pedido                        */
/* ------------------------------------------------------------------------- */

/** Los pedidos pagados siguen contando al pasar a preparación o despacho. */
function bsc_fpo_paid_statuses(): array {
	return array_unique( array_merge( wc_get_is_paid_statuses(), array( 'preparing', 'shipped' ) ) );
}

/** ¿Este correo o esta cuenta ya tiene al menos un pedido pagado? */
function bsc_fpo_has_paid_orders( string $email = '', int $user_id = 0 ): bool {
	$email = strtolower( trim( $email ) );
	$key   = $email . '|' . $user_id;
	$hit = wp_cache_get( $key, 'bsc_fpo_paid' );
	if ( false !== $hit ) {
		return (bool) $hit;
	}
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return false;
	}

	$statuses = bsc_fpo_paid_statuses();
	$found    = false;

	if ( '' !== $email && is_email( $email ) ) {
		$found = (bool) wc_get_orders(
			array(
				'billing_email' => $email,
				'status'        => $statuses,
				'limit'         => 1,
				'return'        => 'ids',
			)
		);
	}
	if ( ! $found && $user_id > 0 ) {
		$found = (bool) wc_get_orders(
			array(
				'customer_id' => $user_id,
				'status'      => $statuses,
				'limit'       => 1,
				'return'      => 'ids',
			)
		);
	}

	wp_cache_set( $key, $found ? 1 : 0, 'bsc_fpo_paid', 60 );
	return $found;
}

/* ------------------------------------------------------------------------- */
/* Cupon unico                                                                */
/* ------------------------------------------------------------------------- */

function bsc_fpo_email_hash( string $email ): string {
	return hash_hmac( 'sha256', strtolower( trim( $email ) ), wp_salt( 'auth' ) );
}

/** ID del cupon ya emitido para este correo (0 si no hay). */
function bsc_fpo_find_coupon_id( string $email ): int {
	$ids = get_posts(
		array(
			'post_type'      => 'shop_coupon',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_bsc_fpo_email_hash', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => bsc_fpo_email_hash( $email ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);

	return $ids ? (int) $ids[0] : 0;
}

function bsc_fpo_generate_code( string $prefix ): string {
	$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	do {
		$suffix = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$suffix .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
		}
		$code = $prefix . $suffix;
	} while ( wc_get_coupon_id_by_code( $code ) );

	return $code;
}

/**
 * Crea el cupon de primera compra para un correo (llamar con el candado de formularios tomado).
 *
 * @return array{status:string,code?:string,expires?:string,percent?:float,cap_cop?:int}
 *         status: issued | already | ineligible | error
 */
function bsc_fpo_issue_coupon( string $email ): array {
	if ( ! bsc_first_purchase_offer_enabled() || ! class_exists( 'WC_Coupon' ) || ! is_email( $email ) ) {
		return array( 'status' => 'error' );
	}
	if ( bsc_fpo_has_paid_orders( $email, get_current_user_id() ) ) {
		return array( 'status' => 'ineligible' );
	}
	if ( bsc_fpo_find_coupon_id( $email ) ) {
		return array( 'status' => 'already' );
	}

	$config  = bsc_fpo_config();
	$expires = time() + $config['expiry_days'] * DAY_IN_SECONDS;
	$coupon  = new WC_Coupon();
	$coupon->set_code( bsc_fpo_generate_code( $config['code_prefix'] ) );
	$coupon->set_discount_type( 'percent' );
	$coupon->set_amount( (string) $config['percent'] );
	$coupon->set_usage_limit( 1 );
	$coupon->set_usage_limit_per_user( 1 );
	$coupon->set_email_restrictions( array( strtolower( $email ) ) );
	$coupon->set_date_expires( $expires );
	$coupon->set_description( 'Primera compra (DEM-05). Un solo uso, ligado a un correo.' );
	if ( $config['min_subtotal'] > 0 ) {
		$coupon->set_minimum_amount( (string) $config['min_subtotal'] );
	}
	$coupon->update_meta_data( '_bsc_fpo', time() );
	$coupon->update_meta_data( '_bsc_fpo_email_hash', bsc_fpo_email_hash( $email ) );
	if ( ! $coupon->save() ) {
		return array( 'status' => 'error' );
	}

	return array(
		'status'  => 'issued',
		'code'    => strtoupper( $coupon->get_code() ),
		'expires' => wp_date( 'j \d\e F \d\e Y', $expires ),
		'percent' => $config['percent'],
		'cap_cop' => $config['cap_cop'],
	);
}

/* ------------------------------------------------------------------------- */
/* Cupon en el carrito: tope y solo primera compra                             */
/* ------------------------------------------------------------------------- */

function bsc_fpo_is_offer_coupon( $coupon ): bool {
	return $coupon instanceof WC_Coupon && (bool) $coupon->get_meta( '_bsc_fpo', true, 'edit' );
}

/** Aplica el tope reduciendo el porcentaje efectivo segun el subtotal del carrito. */
add_filter(
	'woocommerce_coupon_get_amount',
	static function ( $amount, $coupon ) {
		if ( ! bsc_fpo_is_offer_coupon( $coupon ) || ! function_exists( 'WC' ) || ! WC()->cart instanceof WC_Cart ) {
			return $amount;
		}
		$cap = bsc_fpo_config()['cap_cop'];
		if ( $cap <= 0 ) {
			return $amount;
		}
		$subtotal = 0.0;
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && $item['data'] instanceof WC_Product ) {
				$subtotal += (float) $item['data']->get_price() * (int) $item['quantity'];
			}
		}
		if ( $subtotal <= 0 || $subtotal * (float) $amount / 100 <= $cap ) {
			return $amount;
		}

		return (string) ( floor( $cap / $subtotal * 10000 ) / 100 );
	},
	10,
	2
);

/** El cupon solo vale para quien no tiene pedidos pagados (por correo de facturacion y por cuenta). */
add_filter(
	'woocommerce_coupon_is_valid',
	static function ( $valid, $coupon ) {
		if ( ! $valid || ! bsc_fpo_is_offer_coupon( $coupon ) ) {
			return $valid;
		}

		$emails = array_map( 'strtolower', (array) $coupon->get_email_restrictions() );
		$user   = 0;
		if ( function_exists( 'WC' ) && WC()->customer instanceof WC_Customer ) {
			$emails[] = strtolower( (string) WC()->customer->get_billing_email() );
		}
		if ( is_user_logged_in() ) {
			$user     = get_current_user_id();
			$emails[] = strtolower( (string) wp_get_current_user()->user_email );
		}
		foreach ( array_unique( array_filter( $emails ) ) as $email ) {
			if ( bsc_fpo_has_paid_orders( $email, $user ) ) {
				throw new Exception( 'Este cupón es solo para tu primera compra en BSC.', 100 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}
		if ( $user > 0 && bsc_fpo_has_paid_orders( '', $user ) ) {
			throw new Exception( 'Este cupón es solo para tu primera compra en BSC.', 100 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $valid;
	},
	10,
	2
);

/* ------------------------------------------------------------------------- */
/* Inscripcion: ganchos que usa inc/ajax/newsletter-actions.php               */
/* ------------------------------------------------------------------------- */

/** ¿La peticion de Newsletter viene del formulario de la oferta (y la oferta esta encendida)? */
function bsc_fpo_request_wants_offer(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- El nonce se verifica en el manejador AJAX antes de llamar aqui.
	return bsc_first_purchase_offer_enabled() && ! empty( $_POST['bsc_first_purchase_offer'] );
}

function bsc_fpo_request_has_consent(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Ver arriba.
	return in_array( $_POST['bsc_fpo_consent'] ?? null, array( '1', 1 ), true );
}

/**
 * Datos extra de la respuesta AJAX para quien se inscribe desde la oferta.
 *
 * @return array{message:string,coupon?:array<string,mixed>}
 */
function bsc_fpo_offer_response( string $email ): array {
	$result = bsc_fpo_issue_coupon( $email );

	switch ( $result['status'] ) {
		case 'issued':
			$cap = (int) $result['cap_cop'];
			return array(
				'message' => sprintf(
					'¡Listo! Tu cupón de primera compra es %1$s. Te da %2$s%% de descuento%3$s y vale hasta el %4$s. Úsalo en el pago con el mismo correo que acabas de escribir.',
					$result['code'],
					rtrim( rtrim( number_format( (float) $result['percent'], 2, ',', '' ), '0' ), ',' ),
					$cap > 0 ? ' (hasta $' . number_format( $cap, 0, ',', '.' ) . ')' : '',
					$result['expires']
				),
				'coupon'  => array(
					'code'    => $result['code'],
					'expires' => $result['expires'],
				),
			);
		case 'already':
			return array( 'message' => 'Ya generamos un cupón de primera compra para este correo. Por seguridad no lo mostramos de nuevo; escríbenos por WhatsApp si lo perdiste.' );
		case 'ineligible':
			return array( 'message' => 'Quedaste en la comunidad BSC. El descuento de primera compra es solo para quien aún no ha comprado con este correo.' );
	}

	return array( 'message' => 'Quedaste en la comunidad BSC, pero no pudimos generar el cupón ahora. Inténtalo de nuevo en unos minutos.' );
}

/* ------------------------------------------------------------------------- */
/* Invitacion en la tienda                                                    */
/* ------------------------------------------------------------------------- */

/** Paginas donde nunca se muestra: carrito, pago y cuenta. */
function bsc_fpo_is_excluded_page(): bool {
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
		return true;
	}

	return is_page_template( array( 'page-cart.php', 'page-checkout.php', 'page-mi-cuenta.php', 'page-login.php', 'page-register.php' ) );
}

/** ¿Hay que mostrar la invitacion a esta visita? */
function bsc_fpo_should_render(): bool {
	if ( ! bsc_first_purchase_offer_enabled() || is_admin() || is_feed() || bsc_fpo_is_excluded_page() ) {
		return false;
	}
	if ( is_user_logged_in() && bsc_fpo_has_paid_orders( (string) wp_get_current_user()->user_email, get_current_user_id() ) ) {
		return false;
	}

	return true;
}

function bsc_fpo_summary_text(): string {
	$config = bsc_fpo_config();
	$pct    = rtrim( rtrim( number_format( $config['percent'], 2, ',', '' ), '0' ), ',' );

	return $pct . '% de descuento en tu primera compra';
}

/** Bloque pequeño dentro del footer, con el formulario y la casilla de autorización. */
function bsc_fpo_render_inline(): void {
	if ( ! bsc_fpo_should_render() ) {
		return;
	}
	$privacy_url = get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/privacy/' );
	?>
	<section class="bsc-fpo" id="bsc-fpo-inline" aria-labelledby="bsc-fpo-title" data-bsc-fpo>
		<h2 class="bsc-fpo__title" id="bsc-fpo-title"><?php echo esc_html( bsc_fpo_summary_text() ); ?></h2>
		<p class="bsc-fpo__text">Suscríbete a la newsletter de BSC y te mostramos tu cupón al instante.</p>
		<form class="bsc-fpo__form" data-bsc-fpo-form novalidate>
			<label class="bsc-fpo__label" for="bsc-fpo-email">Tu correo</label>
			<input class="bsc-fpo__input" type="email" id="bsc-fpo-email" name="email" autocomplete="email" required>
			<label class="bsc-fpo__consent">
				<input type="checkbox" name="bsc_fpo_consent" value="1" required>
				<span>Acepto recibir novedades y promociones de BSC por correo y la <a href="<?php echo esc_url( $privacy_url ); ?>">política de privacidad</a>.</span>
			</label>
			<button class="bsc-fpo__submit" type="submit">Quiero mi cupón</button>
			<p class="bsc-fpo__feedback" data-bsc-fpo-feedback role="status" aria-live="polite"></p>
		</form>
	</section>
	<?php
}

/** Barra inferior opcional (solo escritorio; descartable y recordada). */
function bsc_fpo_render_bar(): void {
	if ( ! bsc_fpo_should_render() ) {
		return;
	}
	?>
	<div class="bsc-fpo-bar" data-bsc-fpo-bar hidden>
		<a class="bsc-fpo-bar__link" href="#bsc-fpo-inline" data-bsc-fpo-go><?php echo esc_html( bsc_fpo_summary_text() ); ?> · <span>Pídelo aquí</span></a>
		<button class="bsc-fpo-bar__close" type="button" data-bsc-fpo-dismiss aria-label="Cerrar la invitación">&times;</button>
	</div>
	<?php
}

function bsc_fpo_enqueue_assets(): void {
	if ( ! bsc_fpo_should_render() ) {
		return;
	}
	wp_enqueue_script(
		'bsc-2-0-first-purchase-offer',
		get_template_directory_uri() . '/js/first-purchase-offer.js',
		array( 'jquery', 'bsc-2-0-navigation' ),
		function_exists( 'bsc_get_asset_version' ) ? bsc_get_asset_version( 'js/first-purchase-offer.js' ) : null,
		true
	);
}

// Todo lo visible se registra solo con el interruptor encendido.
add_action(
	'init',
	static function (): void {
		if ( ! bsc_first_purchase_offer_enabled() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', 'bsc_fpo_enqueue_assets', 30 );
		add_action( 'wp_footer', 'bsc_fpo_render_bar', 20 );
	}
);

/* ------------------------------------------------------------------------- */
/* Medicion: solo cifras agregadas                                             */
/* ------------------------------------------------------------------------- */

/**
 * @return array{issued:int,converted:int,used_coupon:int,rate:float}
 *   issued: cupones emitidos; converted: inscritos con un pedido pagado despues de inscribirse;
 *   used_coupon: pedidos pagados que usaron el cupon.
 */
function bsc_fpo_metrics(): array {
	$ids = get_posts(
		array(
			'post_type'      => 'shop_coupon',
			'post_status'    => 'any',
			'posts_per_page' => 1000,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_bsc_fpo', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		)
	);
	$out = array( 'issued' => count( $ids ), 'converted' => 0, 'used_coupon' => 0, 'rate' => 0.0 );
	if ( ! $ids || ! function_exists( 'wc_get_orders' ) ) {
		return $out;
	}

	$statuses = bsc_fpo_paid_statuses();
	foreach ( $ids as $id ) {
		$coupon = new WC_Coupon( (int) $id );
		$emails = $coupon->get_email_restrictions();
		$since  = (int) $coupon->get_meta( '_bsc_fpo', true, 'edit' );
		if ( ! $emails || $since <= 0 ) {
			continue;
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => (string) $emails[0],
				'status'        => $statuses,
				'date_paid'     => '>=' . $since,
				'limit'         => 20,
			)
		);
		if ( $orders ) {
			++$out['converted'];
			foreach ( $orders as $order ) {
				if ( in_array( strtolower( $coupon->get_code() ), array_map( 'strtolower', $order->get_coupon_codes() ), true ) ) {
					++$out['used_coupon'];
					break;
				}
			}
		}
	}
	$out['rate'] = $out['issued'] > 0 ? round( $out['converted'] / $out['issued'] * 100, 1 ) : 0.0;

	return $out;
}

/** Panel de resultados (solo cifras) para la pagina de Newsletter del panel BSC. */
function bsc_fpo_render_admin_report(): void {
	if ( ! bsc_first_purchase_offer_enabled() && ! get_posts( array( 'post_type' => 'shop_coupon', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => '_bsc_fpo' ) ) ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		return;
	}
	$m = bsc_fpo_metrics();
	?>
	<div class="bsc-admin-note bsc-admin-note--warning bsc-admin-newsletter__fpo">
		<strong>Descuento de primera compra</strong> (<?php echo bsc_first_purchase_offer_enabled() ? 'encendido' : 'apagado, pendiente de aprobación de la dueña'; ?>):
		<?php echo esc_html( (string) $m['issued'] ); ?> inscripciones con cupón,
		<?php echo esc_html( (string) $m['converted'] ); ?> terminaron en compra pagada (<?php echo esc_html( number_format_i18n( $m['rate'], 1 ) ); ?>%),
		<?php echo esc_html( (string) $m['used_coupon'] ); ?> la pagaron con el cupón.
	</div>
	<?php
}

<?php
/**
 * BSC: Cookies policy page.
 *
 * Keep the table in step with what the store really sets: inc/analytics/consent.php,
 * js/analytics.js, WooCommerce and the payment widget. tests/cookie-policy-inventory.php
 * fails when a cookie is written without a row here, or a row has no cookie behind it.
 */

bsc_render_static_page_template(
	array(
		'page_class'        => 'page-cookies',
		'title'             => 'Política de cookies',
		'title_html'        => 'Pol&iacute;tica de <strong>cookies</strong>',
		'subtitle'          => 'Qué guardamos en tu navegador, para qué y cómo decidirlo',
		'fallback_callback' => static function (): void {
			$cookies = array(
				'Necesarias' => array(
					'intro' => 'Sin ellas no funcionan la bolsa, el inicio de sesión ni el pago. No piden permiso porque son imprescindibles para el servicio que solicitas.',
					'rows'  => array(
						array( 'wp_woocommerce_session_*', 'Bubbles Skin Care (WooCommerce)', 'Recordar tu bolsa y tus datos de envío mientras compras.', '2 días, o 7 días con la cuenta abierta' ),
						array( 'woocommerce_cart_hash, woocommerce_items_in_cart', 'Bubbles Skin Care (WooCommerce)', 'Saber si la bolsa cambió para mostrar la cantidad correcta.', 'Sesión' ),
						array( 'wordpress_logged_in_*, wordpress_sec_*', 'Bubbles Skin Care (WordPress)', 'Mantener abierta tu cuenta y proteger el acceso.', 'Sesión, o 14 días si eliges recordarte o acabas de crear tu cuenta' ),
						array( 'bsc_analytics_consent, bsc_meta_consent', 'Bubbles Skin Care', 'Guardar tu elección sobre analítica y publicidad.', '180 días' ),
						array( 'bsc_ga4_order_consent, bsc_meta_purchase_consent', 'Bubbles Skin Care', 'Respetar tu elección cuando el pago se confirma después de cerrar la tienda.', '180 días' ),
						array( 'Cookies del widget de pago', 'Wompi (Bancolombia)', 'Procesar el pago y prevenir fraude. Se instalan solo al abrir el pago y las rige la política de Wompi.', 'Según Wompi' ),
					),
				),
				'Funcionales' => array(
					'intro' => 'Recuerdan detalles de tu experiencia. No se comparten con terceros.',
					'rows'  => array(
						array( 'bsc_skin_quiz_variant', 'Bubbles Skin Care', 'Mostrarte la misma versión del Skin Quiz si vuelves a hacerlo.', '30 días' ),
					),
				),
				'Analítica (opcional)' => array(
					'intro' => 'Solo se activan si aceptas la analítica. Nos dicen cómo llegas a la tienda, qué buscas y en qué paso de la compra hay problemas.',
					'rows'  => array(
						array( '_ga, _ga_*', 'Google Analytics 4 (Google)', 'Contar visitas y compras sin identificarte por tu nombre.', '2 años' ),
						array( 'sbjs_*', 'Bubbles Skin Care (atribución de pedidos de WooCommerce)', 'Registrar de qué campaña o enlace llegó tu pedido.', 'Sesión del navegador; sbjs_session, 30 minutos' ),
						array( 'bsc_ep', 'Bubbles Skin Care', 'Contar los pasos de compra de una misma visita sin guardar quién eres.', '30 minutos sin actividad' ),
						array( 'bsc_search_journey', 'Bubbles Skin Care', 'Saber si una búsqueda terminó en un producto o en la bolsa, sin guardar lo que escribiste ni quién eres.', '30 minutos sin actividad' ),
					),
				),
				'Publicidad de Meta (opcional)' => array(
					'intro' => 'Solo se activan si aceptas la publicidad de Meta. Con ellas medimos y personalizamos anuncios en Facebook e Instagram.',
					'rows'  => array(
						array( '_fbp, _fbc', 'Meta Platforms', 'Relacionar tu visita con los anuncios que viste y medir compras.', '90 días' ),
					),
				),
			);
			?>
			<div class="bsc__info-block">
				<h2>Qué es una cookie</h2>
				<p>Una cookie es un archivo pequeño que el sitio guarda en tu navegador para recordar información entre una página y otra, como los productos de tu bolsa. Algunas son nuestras y otras las instalan proveedores que trabajan con nosotros.</p>
				<p>En <strong>bubblesskincare.com</strong> solo usamos las que necesitamos para venderte y, si nos das permiso, las que nos ayudan a medir y mejorar la tienda.</p>
			</div>

			<?php foreach ( $cookies as $group => $data ) : ?>
				<div class="bsc__info-block">
					<h2><?php echo esc_html( $group ); ?></h2>
					<p><?php echo esc_html( $data['intro'] ); ?></p>
					<div class="bsc__cookie-table-wrap">
						<table class="bsc__cookie-table">
							<thead>
								<tr>
									<th scope="col">Cookie</th>
									<th scope="col">Proveedor</th>
									<th scope="col">Para qué</th>
									<th scope="col">Duración</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $data['rows'] as $row ) : ?>
									<tr>
										<td data-label="Cookie"><code><?php echo esc_html( $row[0] ); ?></code></td>
										<td data-label="Proveedor"><?php echo esc_html( $row[1] ); ?></td>
										<td data-label="Para qué"><?php echo esc_html( $row[2] ); ?></td>
										<td data-label="Duración"><?php echo esc_html( $row[3] ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			<?php endforeach; ?>

			<div class="bsc__info-block">
				<h2>Cómo aceptar, rechazar o cambiar tu elección</h2>
				<p>La primera vez que entras te mostramos un aviso con tres opciones: aceptar, rechazar o personalizar. Rechazar no te impide comprar.</p>
				<p>Puedes cambiar o retirar tu permiso cuando quieras desde <strong>«Preferencias de cookies»</strong>, en el pie de página. Al retirarlo dejamos de usar esas cookies desde ese momento.</p>
				<p>También puedes borrar o bloquear las cookies desde la configuración de tu navegador. Si bloqueas las necesarias, la bolsa y el pago pueden dejar de funcionar.</p>
			</div>

			<div class="bsc__info-block">
				<h2>Con quién compartimos la información</h2>
				<p>Si aceptas la analítica, Google recibe datos de navegación y compra. Si aceptas la publicidad de Meta, Meta los recibe desde tu navegador y desde nuestro servidor para confirmar compras. Estos proveedores pueden tratar la información fuera de Colombia según sus propias políticas. Wompi recibe los datos necesarios para procesar tu pago.</p>
			</div>

			<div class="bsc__info-block">
				<h2>Tus derechos</h2>
				<p>De acuerdo con la Ley 1581 de 2012 y sus decretos reglamentarios, puedes conocer, actualizar, rectificar y pedir la supresión de tus datos, y revocar la autorización que nos diste. <?php if ( get_privacy_policy_url() ) : ?>Consulta nuestra <a href="<?php echo esc_url( get_privacy_policy_url() ); ?>">política de privacidad</a> o escríbenos<?php else : ?>Escríbenos<?php endif; ?> desde la página de <a href="<?php echo esc_url( bsc_get_static_page_url( 'contact-us' ) ); ?>">contacto</a>. Si no quedas conforme con la respuesta, puedes acudir a la Superintendencia de Industria y Comercio.</p>
			</div>

			<div class="bsc__info-block">
				<h2>Cambios en esta política</h2>
				<p>Actualizaremos esta página cuando cambien las cookies que usamos. Última actualización: 31 de diciembre de 2026.</p>
			</div>
			<?php
		},
	)
);

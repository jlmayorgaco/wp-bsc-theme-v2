<?php
/**
 * BSC: Claims / PQR page.
 */

bsc_render_static_page_template(
	array(
		'page_class'        => 'page-claims',
		'title'             => 'Peticiones, Quejas y Reclamos',
		'subtitle'          => 'Cómo radicar y consultar tus solicitudes',
		'fallback_callback' => static function (): void {
			?>
			<div class="bsc__info-block">
				<h2>Cómo radicar una solicitud</h2>
				<p>Registra tu petición, queja, reclamo, retracto o garantía en el <a href="<?php echo esc_url( bsc_get_static_page_url( 'contact-us' ) . '#bsc-contact-form' ); ?>">formulario de contacto</a> y elige el tipo de solicitud. Incluye el número de pedido y una descripción clara de lo ocurrido.</p>
				<p>Al enviarla recibes un radicado con fecha y hora de Colombia. Con ese radicado y el mismo correo puedes <a href="<?php echo esc_url( bsc_get_static_page_url( 'contact-us' ) . '#seguimiento' ); ?>">consultar el estado</a>.</p>
			</div>

			<div class="bsc__info-block">
				<h2>Retracto, garantía y cambios</h2>
				<p>Son trámites distintos. Antes de radicar, revisa las condiciones de <a href="<?php echo esc_url( bsc_get_static_page_url( 'shipping-returns' ) . '#retracto' ); ?>">retracto</a> y de <a href="<?php echo esc_url( bsc_get_static_page_url( 'shipping-returns' ) . '#garantia' ); ?>">garantía, daños o pedidos incorrectos</a>. Los cambios por preferencia son voluntarios y no limitan tus derechos legales.</p>
				<p>También puedes acudir a la <a href="https://www.sic.gov.co/" rel="noopener noreferrer">Superintendencia de Industria y Comercio (SIC)</a>.</p>
			</div>

			<div class="bsc__info-block">
				<h2>Información recomendada</h2>
				<ul>
					<li>Nombre completo y correo asociado a la compra.</li>
					<li>Número de pedido o referencia del producto.</li>
					<li>Descripción del caso y soporte fotográfico si aplica.</li>
				</ul>
			</div>

			<div class="bsc__info-block">
				<h2>Respuesta</h2>
				<p>Puedes iniciar el caso desde nuestra página de <a href="<?php echo esc_url( bsc_get_static_page_url( 'contact-us' ) ); ?>">contacto</a> o revisar el historial del pedido en <a href="<?php echo esc_url( bsc_get_account_orders_url() ); ?>">Mis Pedidos</a>.</p>
			</div>
			<?php
		},
	)
);

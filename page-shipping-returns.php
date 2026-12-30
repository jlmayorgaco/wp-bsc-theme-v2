<?php
/**
 * Template Name: Envíos y Devoluciones
 * BSC: Politica de envios, cambios y devoluciones.
 */

bsc_render_static_page_template(
	array(
		'page_class'        => 'page-shipping-returns',
		'title'             => 'Política de envíos',
		'title_html'        => 'Pol&iacute;tica de <strong>env&iacute;os</strong>',
		'body_class'        => 'bsc__static-body--pdf',
		'fallback_callback' => static function (): void {
			?>
			<section class="bsc__pdf-section">
				<p>En <strong>Bubbles Skin Care</strong> buscamos que tu experiencia de compra sea clara, segura y transparente. A continuaci&oacute;n, te explicamos c&oacute;mo funcionan nuestros env&iacute;os:</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>COBERTURA</h2>
				<p>Realizamos env&iacute;os a todo <strong>Colombia</strong> a trav&eacute;s de nuestras transportadoras aliadas : Env&iacute;a e Interrapid&iacute;simo, seleccionando siempre la mejor opci&oacute;n seg&uacute;n cobertura, tiempos y costo para cada destino.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>TIEMPOS DE DESPACHO</h2>
				<p>No se realizan env&iacute;os los fines de semana, ni los d&iacute;as festivos, solo <strong>se despachan pedidos los d&iacute;as h&aacute;biles (entre semana)</strong>, en horas h&aacute;biles.</p>
				<p>Pedidos en condiciones normales: Se despachan al siguiente d&iacute;a h&aacute;bil despu&eacute;s de confirmado el pago. En temporadas de alta demanda (Black Friday, promociones, lanzamientos, etc.): El despacho puede tardar entre 1 a 5 d&iacute;as h&aacute;biles por orden de pedido.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>TIEMPOS DE ENTREGA</h2>
				<p>El tiempo de entrega depende directamente de la transportadora y la ciudad de destino.</p>
				<p>Ciudades principales: 1 a 3 d&iacute;as h&aacute;biles aprox.<br>Resto del pa&iacute;s: 1 a 8 d&iacute;as h&aacute;biles aprox.</p>
				<p>Estos tiempos pueden variar por: Temporadas altas, condiciones clim&aacute;ticas, retrasos log&iacute;sticos de la transportadora, y/o zonas de dif&iacute;cil acceso. Una vez enviado tu pedido, recibir&aacute;s tu n&uacute;mero de gu&iacute;a para hacer seguimiento.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>COSTOS DE ENV&Iacute;O</h2>
				<p>Realizamos todos los env&iacute;os desde nuestra bodega en Bogot&aacute;, y manejamos las siguientes tarifas:</p>
				<ul>
					<li>Bogot&aacute; y Cundinamarca: <strong><?php echo esc_html( bsc_format_cop_shipping_price( bsc_get_bogota_shipping_price() ) ); ?></strong></li>
					<li>Resto del pa&iacute;s, excepto San Andr&eacute;s y Providencia: <strong><?php echo esc_html( bsc_format_cop_shipping_price( bsc_get_other_shipping_price() ) ); ?></strong></li>
					<li>San Andr&eacute;s y Providencia: <strong><?php echo esc_html( bsc_format_cop_shipping_price( bsc_get_san_andres_shipping_price() ) ); ?></strong></li>
					<?php $free_shipping_threshold = max( 0, (int) get_option( 'bsc_free_shipping_threshold', 300000 ) ); ?>
					<?php if ( $free_shipping_threshold > 0 ) : ?>
						<li>En compras desde <strong><?php echo esc_html( bsc_format_cop_shipping_price( $free_shipping_threshold ) ); ?></strong>, el env&iacute;o es <strong>GRATIS</strong>.</li>
					<?php else : ?>
						<li>El env&iacute;o es <strong>GRATIS</strong> en todos los pedidos.</li>
					<?php endif; ?>
				</ul>
			</section>

			<section class="bsc__pdf-section">
				<h2>CONDICIONES DE ENTREGA</h2>
				<p>La transportadora no garantiza horarios exactos de entrega.</p>
				<p>Es responsabilidad del cliente asegurarse de que haya alguien disponible para recibir el pedido.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>DIRECCI&Oacute;N INCORRECTA O AUSENCIA DEL CLIENTE</h2>
				<p>Si faltan datos, hay un error en la dirección o nadie puede recibir la compra, el paquete puede volver a nuestra bodega. Te informaremos si hay un costo de reenvío a tu cargo antes de programarlo.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>PRODUCTOS POR ENCARGO</h2>
				<p>Algunos productos se manejan bajo modalidad de pedido por encargo internacional (Marcados visiblemente como &ldquo;Por encargo&rdquo;).</p>
				<p>El tiempo estimado de llegada a Colombia es de 25 d&iacute;as h&aacute;biles</p>
				<p>La estimación de importación no equivale al plazo de entrega a domicilio. Confirma con nosotros la fecha de entrega antes de aceptar el encargo.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>RESPONSABILIDAD DE LA ENTREGA</h2>
				<p>Hacemos seguimiento con la transportadora. Si venció el plazo acordado o el producto no está disponible, puedes terminar la compra y solicitar la devolución íntegra del dinero. En esos casos el reintegro se realiza en un máximo de 15 días calendario.</p>
				<p><a href="<?php echo esc_url( home_url( '/contact-us/#bsc-contact-form' ) ); ?>">Reportar una novedad de entrega</a></p>
			</section>

			<section class="bsc__pdf-section bsc__pdf-section--title">
				<h2>Pol&iacute;tica de <strong>cambios y devoluciones</strong></h2>
				<div class="bsc__static-hero__wave" aria-hidden="true"></div>
			</section>

			<section class="bsc__pdf-section">
				<p>En <strong>Bubbles Skin Care</strong> buscamos brindarte la mejor experiencia. A continuaci&oacute;n, te explicamos nuestras condiciones de cambios, devoluciones y garant&iacute;as:</p>
			</section>

			<?php get_template_part( 'components/returns-policy' ); ?>

			<section class="bsc__pdf-section">
				<h2>ACLARACI&Oacute;N IMPORTANTE</h2>
				<p><strong>Bubbles Skin Care</strong> no garantiza resultados espec&iacute;ficos, ya que estos dependen del tipo de piel, constancia y uso adecuado de los productos.</p>
				<p>Nuestras recomendaciones no sustituyen la valoraci&oacute;n de un dermat&oacute;logo.</p>
			</section>
			<?php
		},
	)
);

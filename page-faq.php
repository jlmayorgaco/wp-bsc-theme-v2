<?php
/**
 * Template Name: Preguntas Frecuentes
 * BSC: FAQ - preguntas frecuentes de la tienda.
 */

bsc_render_static_page_template(
	array(
		'page_class'        => 'page-faq',
		'title'             => 'Preguntas Frecuentes',
		'title_html'        => '<strong>Preguntas</strong> frecuentes',
		'body_class'        => 'bsc__static-body--pdf bsc__faq',
		'fallback_callback' => static function (): void {
			?>
			<section class="bsc__pdf-section">
				<h2>&iquest;CU&Aacute;L ES EL HORARIO DE ATENCI&Oacute;N?</h2>
				<p>Nuestro horario de atenci&oacute;n es:</p>
				<ul>
					<li><strong>Online</strong> de lunes a viernes: 12:00 p.m. &ndash; 6:00 p.m. - S&aacute;bados de 9:00 am a 6:00 pm - domingos y festivos: No tenemos atenci&oacute;n</li>
					<li><strong>Showroom</strong> de lunes a s&aacute;bado: 9:00 a.m. &ndash; 6:00 p.m. - Domingos y festivos: No tenemos atenci&oacute;n</li>
				</ul>
				<p>En temporadas de alta demanda (Black Friday, lanzamientos, promociones), los tiempos de respuesta pueden aumentar.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;C&Oacute;MO PUEDO COMPRAR EN BUBBLES?</h2>
				<p>Puedes comprar directamente en nuestra <strong>p&aacute;gina web</strong>: a&ntilde;ades los productos al carrito, ingresas tus datos, realizas el pago y recibes la confirmaci&oacute;n de tu pedido.</p>
				<p>Tambi&eacute;n puedes escribirnos si necesitas ayuda antes de comprar.</p>
				<p>Adicionalmente, contamos con <strong>showroom en Bogot&aacute;</strong> Cra15#93A 62 Oficina 101, donde puedes comprar algunos productos disponibles seg&uacute;n el stock en tienda.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;LOS PRODUCTOS EST&Aacute;N DISPONIBLES?</h2>
				<p>S&iacute;. Si puedes a&ntilde;adir un producto al carrito, significa que est&aacute; disponible.</p>
				<p>Si aparece como &ldquo;Por encargo&rdquo;, no est&aacute; disponible en ese momento y muestran un tiempo estimado de entrega de hasta 25 d&iacute;as h&aacute;biles a partir del pago.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;HACEN ENV&Iacute;OS A TODO COLOMBIA?</h2>
				<p>S&iacute;, realizamos env&iacute;os a todo el pa&iacute;s a trav&eacute;s de nuestras transportadoras aliadas.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;CU&Aacute;NTO CUESTA EL ENV&Iacute;O?</h2>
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
				<h2>&iquest;CU&Aacute;NTO TARDA EN LLEGAR MI PEDIDO?</h2>
				<p>El tiempo de entrega depende directamente de la transportadora y la ciudad de destino.</p>
				<p>Ciudades principales: 1 a 3 d&iacute;as h&aacute;biles aprox.<br>Resto del pa&iacute;s: 1 a 8 d&iacute;as h&aacute;biles aprox.</p>
				<p>Estos tiempos pueden variar por: Temporadas altas, condiciones clim&aacute;ticas, retrasos log&iacute;sticos de la transportadora, y/o zonas de dif&iacute;cil acceso. Una vez enviado tu pedido, recibir&aacute;s tu n&uacute;mero de gu&iacute;a para hacer seguimiento.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;MANEJAN PAGOS CONTRA ENTREGA?</h2>
				<p>No. Actualmente no manejamos pagos contra entrega.</p>
				<p><strong>Llevamos mLlevamos m&aacute;s de 5 a&ntilde;os importandoaacute;s de 8 aLlevamos m&aacute;s de 5 a&ntilde;os importandontilde;os importando y vendiendo K-beauty en Colombia</strong>, por lo que puedes comprar con total tranquilidad. Todos los pedidos son despachados con transportadora y recibir&aacute;s tu n&uacute;mero de gu&iacute;a para hacer seguimiento de tu pedido.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;QU&Eacute; M&Eacute;TODOS DE PAGO MANEJAN?</h2>
				<p>Puedes pagar a trav&eacute;s de: tarjeta cr&eacute;dito, tarjeta d&eacute;bito, PSE, Nequi, llave o efectivo (aplica solo en el showroom la modalidad de efectivo).</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;LOS PRODUCTOS SON ORIGINALES?</h2>
				<p>S&iacute;, todos nuestros productos son 100% originales. Importamos directamente desde Corea y trabajamos con proveedores directos.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;VENDEN PRODUCTOS POR ENCARGO?</h2>
				<p>S&iacute;, podemos traerte por encargo los productos coreanos que desees. El tiempo estimado es de 25 d&iacute;as h&aacute;biles aproximadamente (Puede variar por aduanas y log&iacute;stica internacional).</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;PUEDO CAMBIAR O DEVOLVER UN PRODUCTO?</h2>
				<p>De acuerdo con la legislaci&oacute;n colombiana, puedes ejercer el derecho de retracto dentro de los cinco (5) d&iacute;as h&aacute;biles posteriores a la entrega del producto.</p>
				<p>Para aplicar:</p>
				<ul>
					<li>El producto debe estar sin uso</li>
					<li>Debe conservar empaque y sellos originales</li>
					<li>Debe estar en condiciones aptas para la venta</li>
				</ul>
				<p>Proceso:</p>
				<p>Puedes realizar el cambio en nuestro punto f&iacute;sico en Bogot&aacute;: Carrera 15 #93A -62 Oficina 101</p>
				<p>Si te encuentras en otra ciudad, deber&aacute;s enviar el producto</p>
				<p>El cliente debe asumir:</p>
				<ul>
					<li>El costo del env&iacute;o de devoluci&oacute;n</li>
					<li>El costo del nuevo env&iacute;o (en caso de cambio)</li>
				</ul>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;QU&Eacute; PASA SI NO ESTOY EN CASA CUANDO LLEGA EL PEDIDO?</h2>
				<p>Si el pedido no se puede entregar, la transportadora lo devuelve a nuestra bodega en Bogot&aacute; y para reenviarlo, debes pagar un nuevo env&iacute;o.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;QU&Eacute; PASA SI ME LLEGA UN PRODUCTO INCORRECTO O DA&Ntilde;ADO?</h2>
				<p>Debes reportarlo dentro de las 24 horas posteriores a la entrega con evidencia (fotos o video).</p>
				<p>Te ayudaremos a solucionarlo lo antes posible.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;QU&Eacute; PASA SI UN PRODUCTO ME GENERA REACCI&Oacute;N?</h2>
				<p>En caso de presentar una reacci&oacute;n adversa, ofrecemos acompa&ntilde;amiento de asesor&iacute;a para evaluar tu caso y ayudarte a ajustar tu rutina de skin care.</p>
				<p>Es importante tener en cuenta que cada piel es diferente, por lo que los resultados pueden variar seg&uacute;n el tipo de piel, uso y combinaci&oacute;n de productos. Para evaluar el caso, podremos solicitar: Evidencia fotogr&aacute;fica e informaci&oacute;n sobre el uso del producto.</p>
				<p><strong>Bubbles Skin Care</strong> se reserva el derecho de analizar cada caso de manera individual.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;OFRECEN ASESOR&Iacute;A PERSONALIZADA?</h2>
				<p>&iexcl;S&iacute;! Contamos con una asesor&iacute;a personalizada coreana online para ayudarte a elegir los productos correctos seg&uacute;n tu piel. Tiene un costo de $30.000, que es 100% redimible en productos y tiene fecha de vencimiento de 12 meses. La asesor&iacute;a es realizada por una cosmet&oacute;loga&ndash;cosmiatra y una persona con m&aacute;s de 10 a&ntilde;os de experiencia en productos coreanos, por lo que tendr&aacute;s acompa&ntilde;amiento con criterio profesional y pr&aacute;ctico. Escr&iacute;benos en nuestro Instagram: @bubbles.skincare o WhatsApp 315 6922859 para agendarla.</p>
			</section>

			<section class="bsc__pdf-section">
				<h2>&iquest;TIENEN TIENDA F&Iacute;SICA?</h2>
				<p>&iexcl;S&iacute;! Tenemos nuestro showroom en Bogot&aacute; en la Cra 15#93A 62 Oficina 101, en donde podr&aacute;s vivir toda la experiencia del K-Beauty</p>
			</section>
			<?php
		},
	)
);

<?php
/**
 * Cuerpo de la política de tratamiento de datos personales.
 *
 * Marco: Ley 1581 de 2012, Decreto 1377 de 2013 y Decreto 1074 de 2015 (cap. 25).
 * Los datos legales del responsable se editan en inc/legal-entity.php.
 * Es una base de trabajo: debe revisarla el responsable con su asesor legal antes de darla por definitiva.
 *
 * @package BSC2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'bsc_render_privacy_policy' ) ) {
	/**
	 * Imprime la política. Es una función aparte para poder probarla sin renderizar toda la plantilla.
	 */
	function bsc_render_privacy_policy(): void {
		$legal    = function_exists( 'bsc_legal_entity' ) ? bsc_legal_entity() : array();
		$legal   += array(
			'razon_social'   => '',
			'nit'            => '',
			'direccion'      => '',
			'correo_datos'   => '',
			'celular'        => '',
			'fecha_vigencia' => '',
		);
		$contact  = esc_url( bsc_get_static_page_url( 'contact-us' ) );
		$cookies  = esc_url( bsc_get_static_page_url( 'cookies' ) );
		$shipping = esc_url( bsc_get_static_page_url( 'shipping-returns' ) );
		$mail     = '' !== $legal['correo_datos'] && is_email( $legal['correo_datos'] ) ? $legal['correo_datos'] : '';
		$forms    = function_exists( 'bsc_privacy_get_form_retention_days' ) ? (int) bsc_privacy_get_form_retention_days() : 730;
		$photo    = class_exists( 'BSC_Growth_Skin_Quiz_Store' ) ? (int) BSC_Growth_Skin_Quiz_Store::retention_days() : 90;
		$photo    = max( 1, min( 90, $photo ) );

		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) && function_exists( 'bsc_legal_entity_missing' ) ) {
			$missing = bsc_legal_entity_missing();
			if ( $missing ) {
				echo '<div class="bsc__info-block" role="note"><p><strong>Aviso para administración (no lo ven los clientes):</strong> faltan estos datos legales del responsable: ' . esc_html( implode( ', ', $missing ) ) . '. Complétalos en <code>inc/legal-entity.php</code> o con el filtro <code>bsc_legal_entity</code>.</p></div>';
			}
		}

		$toc = array(
			'responsable'   => 'Responsable del tratamiento',
			'definiciones'  => 'Definiciones',
			'principios'    => 'Principios que aplicamos',
			'datos'         => 'Datos que recolectamos',
			'finalidades'   => 'Finalidades del tratamiento',
			'autorizacion'  => 'Autorización: cuándo y cómo la das',
			'skin-quiz'     => 'Skin Quiz y selfie (dato sensible)',
			'menores'       => 'Niños, niñas y adolescentes',
			'terceros'      => 'Encargados, terceros y transferencias',
			'cookies'       => 'Cookies y analítica',
			'conservacion'  => 'Conservación de los datos',
			'derechos'      => 'Tus derechos como titular',
			'procedimiento' => 'Cómo ejercer tus derechos: consultas y reclamos',
			'seguridad'     => 'Seguridad de la información',
			'cambios'       => 'Cambios y vigencia',
		);
		?>
		<nav class="bsc__info-block" aria-label="Contenido de la política">
			<h2>Contenido</h2>
			<ol>
				<?php foreach ( $toc as $id => $label ) : ?>
					<li><a href="#<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></a></li>
				<?php endforeach; ?>
			</ol>
		</nav>

		<div class="bsc__info-block" id="responsable">
			<h2>1. Responsable del tratamiento</h2>
			<?php if ( '' !== $legal['razon_social'] && '' !== $legal['nit'] ) : ?>
				<p>El responsable del tratamiento de tus datos personales es <strong><?php echo esc_html( $legal['razon_social'] ); ?></strong>, con NIT <?php echo esc_html( $legal['nit'] ); ?>, que opera la tienda en línea <strong>Bubbles Skin Care</strong> (en adelante, «Bubbles Skin Care» o «nosotros»).</p>
			<?php elseif ( '' !== $legal['razon_social'] ) : ?>
				<p>El responsable del tratamiento de tus datos personales es <strong><?php echo esc_html( $legal['razon_social'] ); ?></strong>, que opera la tienda en línea <strong>Bubbles Skin Care</strong> (en adelante, «Bubbles Skin Care» o «nosotros»).</p>
			<?php else : ?>
				<p>El responsable del tratamiento de tus datos personales es <strong>Bubbles Skin Care</strong> (en adelante, «Bubbles Skin Care» o «nosotros»), tienda en línea de cuidado de la piel que opera en Colombia.</p>
			<?php endif; ?>
			<p>Canales para consultas y reclamos sobre tus datos:</p>
			<ul>
				<?php if ( '' !== $legal['direccion'] ) : ?>
					<li>Domicilio: <?php echo esc_html( $legal['direccion'] ); ?></li>
				<?php endif; ?>
				<?php if ( '' !== $mail ) : ?>
					<li>Correo electrónico: <a href="mailto:<?php echo esc_attr( $mail ); ?>"><?php echo esc_html( $mail ); ?></a></li>
				<?php endif; ?>
				<?php if ( '' !== $legal['celular'] ) : ?>
					<li>Celular y WhatsApp: <?php echo esc_html( $legal['celular'] ); ?></li>
				<?php endif; ?>
				<li>Formulario de la página de <a href="<?php echo $contact; ?>">contacto</a>.</li>
			</ul>
			<p>Esta política desarrolla el derecho constitucional a conocer, actualizar y rectificar la información que se recoja sobre ti (artículo 15 de la Constitución) y cumple la Ley 1581 de 2012, el Decreto 1377 de 2013 y el Decreto 1074 de 2015. Aplica a los datos que recolectamos en este sitio, por WhatsApp y en nuestras redes sociales.</p>
		</div>

		<div class="bsc__info-block" id="definiciones">
			<h2>2. Definiciones</h2>
			<ul>
				<li><strong>Titular:</strong> la persona a quien se refieren los datos (tú).</li>
				<li><strong>Dato personal:</strong> cualquier información que te identifique o te pueda identificar.</li>
				<li><strong>Dato sensible:</strong> el que afecta tu intimidad o puede generar discriminación, como los datos biométricos o de salud.</li>
				<li><strong>Tratamiento:</strong> cualquier operación sobre los datos: recolectar, usar, almacenar, circular o suprimir.</li>
				<li><strong>Responsable:</strong> quien decide sobre la base de datos y el tratamiento.</li>
				<li><strong>Encargado:</strong> quien trata los datos por cuenta del responsable, como un proveedor de pagos o de alojamiento.</li>
				<li><strong>Autorización:</strong> tu consentimiento previo, expreso e informado para tratar tus datos.</li>
			</ul>
		</div>

		<div class="bsc__info-block" id="principios">
			<h2>3. Principios que aplicamos</h2>
			<p>Tratamos tus datos con legalidad, finalidad, libertad, veracidad, transparencia, acceso y circulación restringida, seguridad y confidencialidad (artículo 4 de la Ley 1581 de 2012). En la práctica: solo pedimos lo necesario, lo usamos para lo que te explicamos aquí y no lo compartimos más allá de lo que este documento indica.</p>
		</div>

		<div class="bsc__info-block" id="datos">
			<h2>4. Datos que recolectamos</h2>
			<ul>
				<li><strong>Compra y pago:</strong> nombre, documento de identidad, correo, teléfono, dirección y ciudad de entrega, productos, valor y estado del pago. No guardamos los datos de tu tarjeta ni de tu cuenta bancaria: los procesa Wompi.</li>
				<li><strong>Cuenta y Bubble Points:</strong> datos de acceso, historial de pedidos y puntos acumulados o redimidos.</li>
				<li><strong>Contacto:</strong> nombre, correo y el mensaje que nos escribes.</li>
				<li><strong>Newsletter:</strong> tu correo electrónico.</li>
				<li><strong>Bubble Creators y talleres:</strong> nombre, correo, redes sociales y la información que decidas contarnos.</li>
				<li><strong>Carrito pendiente:</strong> si dejas tus datos en el pago y no terminas la compra, el contenido de tu bolsa y tus datos de contacto.</li>
				<li><strong>Skin Quiz:</strong> tus respuestas sobre tu piel y rutina y, solo si eliges el modo Estudio con foto, una selfie (ver sección 7).</li>
				<li><strong>Navegación:</strong> páginas vistas, búsquedas, dispositivo y origen de la visita. La analítica y la publicidad opcionales solo se activan con tu consentimiento.</li>
				<li><strong>WhatsApp y redes:</strong> tu número, nombre de perfil y los mensajes que nos envías.</li>
			</ul>
		</div>

		<div class="bsc__info-block" id="finalidades">
			<h2>5. Finalidades del tratamiento</h2>
			<ul>
				<li>Procesar tu pedido: confirmar disponibilidad, cobrar, preparar y entregar (ver <a href="<?php echo $shipping; ?>">Envíos y Devoluciones</a>) y atender cambios, garantías y devoluciones.</li>
				<li>Cobrar a través de <strong>Wompi</strong> y prevenir fraude en el pago.</li>
				<li>Coordinar el envío con transportadoras y avisarte del estado de tu pedido.</li>
				<li>Crear y administrar tu cuenta y el programa <strong>Bubble Points</strong>.</li>
				<li>Responder consultas, soporte y mensajes de contacto, incluido WhatsApp.</li>
				<li>Enviarte el <strong>Newsletter</strong>, novedades y ofertas, solo si te suscribes. Puedes darte de baja en cualquier momento.</li>
				<li>Evaluar tu participación en <strong>Bubble Creators</strong> y gestionar talleres.</li>
				<li>Recordarte un <strong>carrito pendiente</strong>, solo si nos dejaste tus datos en el pago.</li>
				<li>Generar recomendaciones cosméticas con el <strong>Skin Quiz</strong>.</li>
				<li>Medir y mejorar el sitio con <strong>Google Analytics 4</strong> y, si aceptas, medir anuncios con Meta; solo con tu consentimiento.</li>
				<li>Cumplir obligaciones legales, contables y tributarias, y responder a requerimientos de autoridades.</li>
				<li>Prevenir fraude y proteger la seguridad del sitio y de tus pedidos.</li>
			</ul>
			<p>Si queremos usar tus datos para una finalidad distinta, te lo informaremos y, cuando se requiera, te pediremos una nueva autorización.</p>
		</div>

		<div class="bsc__info-block" id="autorizacion">
			<h2>6. Autorización: cuándo y cómo la das</h2>
			<p>Tratamos tus datos solo con tu autorización previa, expresa e informada, salvo las excepciones legales (por ejemplo, información que una autoridad solicita en ejercicio de sus funciones o datos que debemos conservar por ley). La obtenemos así:</p>
			<ul>
				<li><strong>Compra y registro:</strong> al enviar el formulario de pago o de registro con la casilla de aceptación y esta política a la vista. Aceptar es necesario para procesar el pedido.</li>
				<li><strong>Newsletter:</strong> al escribir tu correo y suscribirte. Es opcional y se revoca con el enlace de baja o escribiéndonos.</li>
				<li><strong>Skin Quiz y selfie:</strong> al iniciar el quiz y, por separado, al elegir el modo con foto y subirla.</li>
				<li><strong>Analítica y publicidad:</strong> con el aviso de cookies; puedes aceptar, rechazar o configurar, y cambiarlo cuando quieras desde «Preferencias de cookies».</li>
				<li><strong>Contacto, WhatsApp y Bubble Creators:</strong> al escribirnos por voluntad propia para el trámite que solicitas.</li>
			</ul>
			<p>Conservamos prueba de tu autorización. Puedes pedirnos copia cuando quieras y revocarla en cualquier momento (ver sección 14).</p>
		</div>

		<div class="bsc__info-block" id="skin-quiz">
			<h2>7. Skin Quiz y selfie (dato sensible)</h2>
			<p>El Skin Quiz funciona solo con tus respuestas. El modo <strong>Estudio con foto</strong> es <strong>facultativo</strong>: puedes comprar y usar todo el sitio sin enviar ninguna imagen.</p>
			<ul>
				<li><strong>Dato sensible:</strong> una imagen de tu rostro puede considerarse dato biométrico (artículo 5 de la Ley 1581). Por eso no estás obligada ni obligado a darla y solo la tratamos con tu <strong>autorización explícita</strong>, separada de las demás, al elegir ese modo.</li>
				<li><strong>Finalidad única:</strong> generar recomendaciones cosméticas. No la usamos para identificarte, perfilarte con otros fines, publicidad ni como diagnóstico médico: el resultado es orientación cosmética, no consejo médico ni dermatológico.</li>
				<li><strong>Procesamiento con Google Gemini:</strong> cuando la función está habilitada, la selfie, tus respuestas y un perfil cosmético derivado se envían a Google (Gemini) para generar el resultado. Es una transmisión a un encargado que puede estar fuera de Colombia (sección 10).</li>
				<li><strong>Conservación:</strong> máximo <?php echo (int) $photo; ?> días; luego se elimina con el proceso de limpieza del sitio. Puedes pedir su acceso o eliminación antes desde <a href="<?php echo $contact; ?>">contacto</a>.</li>
				<li><strong>Acceso restringido:</strong> la imagen se entrega solo por una ruta autorizada y sin guardarse en caché.</li>
			</ul>
			<p>No te pedimos datos de salud. Evita enviar fotos de otras personas o con información que no quieras compartir.</p>
		</div>

		<div class="bsc__info-block" id="menores">
			<h2>8. Niños, niñas y adolescentes</h2>
			<p>El sitio y las compras están dirigidos a personas mayores de edad. No recolectamos intencionalmente datos de menores de 18 años. Si eres menor, usa el sitio con acompañamiento de tu representante legal, que es quien debe autorizar cualquier tratamiento, cuidando siempre el interés superior y los derechos del menor. Si detectamos datos de un menor sin esa autorización, los eliminaremos.</p>
		</div>

		<div class="bsc__info-block" id="terceros">
			<h2>9. Encargados y terceros</h2>
			<p>No vendemos tus datos. Los compartimos solo en lo necesario para cumplir las finalidades anteriores, con contratos o condiciones que exigen confidencialidad y seguridad:</p>
			<ul>
				<li><strong>Wompi (Bancolombia):</strong> procesamiento del pago. Trata los datos de pago como responsable propio y se rige por su política.</li>
				<li><strong>Transportadoras y mensajería:</strong> nombre, teléfono y dirección para entregar tu pedido.</li>
				<li><strong>Google (Google LLC):</strong> Gemini (Skin Quiz) y Google Analytics 4 (analítica con tu consentimiento).</li>
				<li><strong>Meta Platforms:</strong> medición de anuncios en Facebook e Instagram, solo si aceptas la publicidad de Meta.</li>
				<li><strong>Proveedores de alojamiento, correo y soporte</strong> que operan el sitio por nuestra cuenta.</li>
				<li><strong>Autoridades</strong> cuando la ley o una orden lo exijan.</li>
			</ul>
		</div>

		<div class="bsc__info-block" id="transferencias">
			<h2>10. Transferencias y transmisiones internacionales</h2>
			<p>Algunos proveedores, como Google y Meta, pueden tratar datos en servidores fuera de Colombia, por ejemplo en Estados Unidos. Cuando es una <strong>transmisión</strong> a un encargado que actúa por nuestra cuenta, la hacemos bajo las condiciones del Decreto 1074 de 2015 y con proveedores que ofrecen medidas de seguridad y protección adecuadas. Cuando es una <strong>transferencia</strong> a un tercero responsable (por ejemplo, el pago con Wompi), solo ocurre con tu autorización o dentro de las excepciones legales. Aceptar la analítica, la publicidad o el Skin Quiz con foto implica esa autorización para ese servicio concreto.</p>
		</div>

		<div class="bsc__info-block" id="cookies">
			<h2>11. Cookies y analítica</h2>
			<p>Usamos cookies necesarias para que funcione la tienda y, solo si aceptas, cookies de analítica y publicidad. En la <a href="<?php echo $cookies; ?>">política de cookies</a> encuentras cuáles son, para qué sirven, cuánto duran y cómo cambiar tu elección.</p>
		</div>

		<div class="bsc__info-block" id="conservacion">
			<h2>12. Conservación de los datos</h2>
			<ul>
				<li><strong>Pedidos, facturación y pagos:</strong> el tiempo que exijan las normas comerciales, contables y tributarias (en general, hasta 10 años).</li>
				<li><strong>Cuenta y Bubble Points:</strong> mientras tengas cuenta activa. Puedes pedir su cierre.</li>
				<li><strong>Formularios (contacto, Newsletter, Bubble Creators):</strong> hasta <?php echo (int) $forms; ?> días; luego se eliminan. El Newsletter se detiene apenas te des de baja.</li>
				<li><strong>Carrito pendiente:</strong> por tiempo limitado y solo mientras sea útil recordarte la compra.</li>
				<li><strong>Selfie del Skin Quiz:</strong> máximo <?php echo (int) $photo; ?> días.</li>
				<li><strong>Analítica:</strong> según los periodos de Google y Meta indicados en la <a href="<?php echo $cookies; ?>">política de cookies</a>.</li>
			</ul>
			<p>Al terminar el plazo suprimimos los datos o los dejamos anónimos, salvo que una norma nos obligue a conservarlos.</p>
		</div>

		<div class="bsc__info-block" id="derechos">
			<h2>13. Tus derechos como titular</h2>
			<p>Según el artículo 8 de la Ley 1581 de 2012, puedes:</p>
			<ul>
				<li>Conocer, actualizar y rectificar tus datos personales.</li>
				<li>Solicitar prueba de la autorización que nos diste.</li>
				<li>Ser informada o informado, previa solicitud, sobre el uso que hemos dado a tus datos.</li>
				<li>Presentar quejas ante la <strong>Superintendencia de Industria y Comercio (SIC)</strong> por infracciones a la ley.</li>
				<li><strong>Revocar</strong> la autorización y/o solicitar la <strong>supresión</strong> de tus datos cuando no se respeten los principios, derechos y garantías legales, o cuando ya no sean necesarios. No procede si tienes un deber legal o contractual de permanecer en nuestras bases (por ejemplo, información contable de tus compras).</li>
				<li>Acceder de forma gratuita a tus datos personales.</li>
			</ul>
			<p>Pueden ejercer estos derechos tú, tus causahabientes, tu representante o apoderado, o quien actúe por estipulación a favor tuyo, acreditando su calidad.</p>
		</div>

		<div class="bsc__info-block" id="procedimiento">
			<h2>14. Cómo ejercer tus derechos: consultas y reclamos</h2>
			<p>Escríbenos
				<?php if ( '' !== $mail ) : ?>
					a <a href="mailto:<?php echo esc_attr( $mail ); ?>"><?php echo esc_html( $mail ); ?></a>,
				<?php endif; ?>
				desde la página de <a href="<?php echo $contact; ?>">contacto</a><?php echo '' !== $legal['celular'] ? ' o por WhatsApp al ' . esc_html( $legal['celular'] ) : ''; ?>. Cuéntanos tu nombre y documento, un medio para responderte, el pedido o correo con el que compraste y qué quieres hacer. Podemos pedirte confirmar tu identidad para proteger tus datos. El trámite es gratuito.</p>
			<h3>Consultas</h3>
			<p>Sirven para conocer o acceder a tus datos y a la prueba de tu autorización. Las respondemos en máximo <strong>10 días hábiles</strong> desde que las recibimos. Si no podemos, te avisamos el motivo y la nueva fecha, que no superará <strong>5 días hábiles</strong> adicionales.</p>
			<h3>Reclamos</h3>
			<p>Sirven para corregir, actualizar o suprimir datos, revocar tu autorización o denunciar un presunto incumplimiento. Debes indicar tu identificación, la descripción de los hechos, tu dirección o medio de respuesta y adjuntar los documentos que quieras hacer valer.</p>
			<ul>
				<li>Si el reclamo está incompleto, te lo informamos dentro de los <strong>5 días siguientes</strong> a recibirlo para que lo completes. Si pasan <strong>2 meses</strong> sin que lo hagas, entendemos que desististe.</li>
				<li>Una vez completo, incluimos en la base de datos la leyenda «reclamo en trámite» y lo resolvemos en máximo <strong>15 días hábiles</strong>.</li>
				<li>Si no es posible, te informamos el motivo y la nueva fecha, que no superará <strong>8 días hábiles</strong> adicionales.</li>
				<li>Si no somos los responsables de tus datos, trasladamos el reclamo a quien corresponda en máximo 2 días hábiles y te avisamos.</li>
			</ul>
			<h3>Queja ante la SIC</h3>
			<p>Solo puedes presentar una queja ante la Superintendencia de Industria y Comercio (<a href="https://www.sic.gov.co" rel="noopener" target="_blank">sic.gov.co</a>) una vez hayas agotado el trámite de consulta o reclamo ante nosotros (requisito de procedibilidad, artículo 16 de la Ley 1581 de 2012).</p>
		</div>

		<div class="bsc__info-block" id="seguridad">
			<h2>15. Seguridad de la información</h2>
			<p>Aplicamos medidas técnicas, humanas y administrativas razonables para proteger tus datos contra pérdida, uso o acceso no autorizado: conexión cifrada (HTTPS), acceso restringido por roles, imágenes del Skin Quiz con ruta autorizada y eliminación programada, y pagos procesados por Wompi sin que guardemos tus datos de tarjeta. Ningún sistema es infalible. Si ocurre un incidente que afecte tus datos, lo gestionaremos conforme a la ley y lo reportaremos a la SIC cuando corresponda.</p>
		</div>

		<div class="bsc__info-block" id="cambios">
			<h2>16. Cambios y vigencia</h2>
			<p>Esta política rige desde el <?php echo '' !== $legal['fecha_vigencia'] ? esc_html( $legal['fecha_vigencia'] ) : 'día de su publicación'; ?> y mientras tratemos tus datos. Si la modificamos de forma sustancial, te lo informaremos en el sitio o por un medio eficiente antes de aplicar el cambio, y cuando se requiera te pediremos una nueva autorización. Siempre encontrarás aquí la versión vigente.</p>
		</div>
		<?php
	}
}

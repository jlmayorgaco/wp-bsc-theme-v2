<?php
/**
 * BSC: Política de tratamiento de datos personales (Ley 1581 de 2012).
 */

bsc_render_static_page_template(
	array(
		'page_class'        => 'page-privacy',
		'title'             => 'Política de privacidad',
		'title_html'        => 'Pol&iacute;tica de <strong>privacidad</strong>',
		'subtitle'          => 'Cómo tratamos tus datos personales y cómo ejercer tus derechos',
		'fallback_callback' => 'bsc_render_privacy_policy',
	)
);

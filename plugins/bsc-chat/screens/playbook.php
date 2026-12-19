<?php
/**
 * Descriptor de la pantalla de guías de venta por tipo de pregunta (ADM18).
 *
 * El marco, la barra y el diálogo comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Guías de venta del asistente',
	'label'      => 'Guías de venta',
	'section'    => 'asistente',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/playbook.php',
	'order'      => 17,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/playbook.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/playbook.js' ),
	),
);

<?php
/**
 * Descriptor de la pantalla de activación guiada de canales (ADM14).
 *
 * El marco, la barra y el aviso comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Activación de canales',
	'label'      => 'Activación de canales',
	'section'    => 'ajustes',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/channels.php',
	'order'      => 10,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/channels.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/channels.js' ),
	),
);

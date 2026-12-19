<?php
/**
 * Descriptor de la pantalla de claves de proveedores (ADM20).
 *
 * El marco, la barra y el aviso comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Proveedores',
	'label'      => 'Proveedores',
	'section'    => 'ajustes',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/providers.php',
	'order'      => 20,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/providers.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/providers.js' ),
	),
);

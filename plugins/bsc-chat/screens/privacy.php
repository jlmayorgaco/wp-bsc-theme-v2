<?php
/**
 * Descriptor de la pantalla de auditoría y privacidad (ADM13).
 *
 * El marco, la barra y el diálogo comparten estilos con el inicio (`home.css`). La pantalla pide `bsc_chat_configure`
 * (el descriptor admite una sola capacidad). Exportar y borrar se ofrecen solo con `bsc_chat_privacy`: la vista no
 * dibuja ese bloque sin ella y el servidor lo exige de todos modos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Auditoría y privacidad',
	'label'      => 'Auditoría y privacidad',
	'section'    => 'ajustes',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/privacy.php',
	'order'      => 20,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/privacy.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/privacy.js' ),
	),
);

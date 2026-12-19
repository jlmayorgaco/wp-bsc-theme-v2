<?php
/**
 * Descriptor de la pantalla de inicio: centro de control (ADM01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Centro de control',
	'label'      => 'Inicio',
	'section'    => 'inicio',
	'capability' => 'bsc_chat_read',
	'view'       => 'views/home.php',
	'order'      => 0,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/home.js' ),
	),
);

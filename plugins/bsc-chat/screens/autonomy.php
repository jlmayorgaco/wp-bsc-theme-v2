<?php
/**
 * Descriptor de la pantalla de autonomía por intención y canal (ADM02).
 *
 * El marco, la barra y el diálogo comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Autonomía del asistente',
	'label'      => 'Autonomía',
	'section'    => 'asistente',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/autonomy.php',
	'order'      => 40,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/autonomy.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/autonomy.js' ),
	),
);

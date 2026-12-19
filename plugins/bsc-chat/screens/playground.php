<?php
/**
 * Descriptor de la pantalla del campo de pruebas con explicación (ADM06).
 *
 * El marco, la barra y el diálogo comparten estilos con el inicio (`home.css`). La pantalla pide la capacidad de
 * configurar porque deja elegir el borrador de la personalidad y de las guías.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Campo de pruebas del asistente',
	'label'      => 'Campo de pruebas',
	'section'    => 'asistente',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/playground.php',
	'order'      => 50,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/playground.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/playground.js' ),
	),
);

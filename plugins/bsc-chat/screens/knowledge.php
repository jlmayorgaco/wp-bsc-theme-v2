<?php
/**
 * Descriptor de la pantalla de conocimiento y preguntas sin respuesta (ADM03).
 *
 * El marco, la barra y el diálogo comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Conocimiento del asistente',
	'label'      => 'Conocimiento',
	'section'    => 'asistente',
	'capability' => 'bsc_chat_configure',
	'view'       => 'views/knowledge.php',
	'order'      => 15,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/knowledge.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/knowledge.js' ),
	),
);

<?php
/**
 * Descriptor de la pantalla de equipo: horarios y asignación (ADM11).
 *
 * La barra de secciones y el marco comparten estilos con el inicio (`home.css`).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Equipo',
	'label'      => 'Horarios y asignación',
	'section'    => 'equipo',
	'capability' => 'bsc_chat_assign',
	'view'       => 'views/team.php',
	'order'      => 10,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/team.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/team.js' ),
	),
);

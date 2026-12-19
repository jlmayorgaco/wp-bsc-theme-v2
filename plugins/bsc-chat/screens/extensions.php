<?php
/**
 * Descriptor de la pantalla de acciones internas extensibles (OPS06).
 *
 * El marco, la barra y el aviso comparten estilos con el inicio (`home.css`). Sin la ruta conectada (ver
 * `routes/extensions.php`) la pantalla dice que no pudo leer: conectar ruta y pantalla en el mismo commit.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	'title'      => 'Acciones internas',
	'label'      => 'Acciones internas',
	'section'    => 'automatizaciones',
	'capability' => 'bsc_chat_read',
	'view'       => 'views/extensions.php',
	'order'      => 50,
	'assets'     => array(
		'styles'  => array( 'assets/css/home.css', 'assets/css/extensions.css' ),
		'scripts' => array( 'assets/js/api.js', 'assets/js/extensions.js' ),
	),
);

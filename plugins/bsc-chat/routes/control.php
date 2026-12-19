<?php
/**
 * Descriptor de la ruta del centro de control (ADM01).
 *
 * Sin `handler`: la ruta queda inerte hasta que el módulo la conecte con
 * `Routes::bind( 'Control_summary', ... )` usando `ControlSummary`. Contrato en
 * docs/chat-bsc/contratos/ADM01.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Control_summary',
		'method'     => 'GET',
		'path'       => '/control',
		'capability' => 'bsc_chat_read',
		'status'     => 200,
	),
);

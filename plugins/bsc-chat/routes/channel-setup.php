<?php
/**
 * Descriptor de la ruta de la lista guiada de activación de canales (ADM14).
 *
 * Sin `handler`: la ruta queda inerte hasta que el módulo la conecte con `Routes::bind( 'ChannelSetup_checklist', ... )`
 * usando un controlador que llame a `ChannelChecklist::summarize()`. Solo lee: no envía mensajes, no llama a Meta y
 * ninguna respuesta incluye el valor de un secreto. Pide `bsc_chat_configure`. Contrato en
 * docs/chat-bsc/contratos/ADM14.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'ChannelSetup_checklist',
		'method'     => 'GET',
		'path'       => '/channel-setup',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'ChannelSetup_whatsappNumber',
		'method'     => 'GET',
		'path'       => '/channel-setup/whatsapp-number',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'ChannelSetup_saveWhatsappNumber',
		'method'     => 'PUT',
		'path'       => '/channel-setup/whatsapp-number',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'body'       => array(
			'number' => array(
				'type' => 'string',
				'min'  => 0,
				'max'  => 40,
			),
		),
	),
);

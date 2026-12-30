<?php
/**
 * Descriptor de las rutas de guías de venta por tipo de pregunta (ADM18).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` usando un controlador
 * que llame a `PlaybookStore` y `ApplyPlaybook::preview()`. Todas piden `bsc_chat_configure`. La guía es
 * estructurada: tono, emojis, largo, qué destacar, situaciones frecuentes, derivaciones y restricciones salen de
 * vocabularios cerrados (los valores los valida `Playbook::from_array`), las prioridades son IDs de término y el único
 * texto libre son las frases a evitar (filtro de salida) y el contexto (nota del equipo): ninguno llega al modelo como
 * instrucción. Las preguntas de seguimiento ya no son texto libre: son claves de un catálogo cerrado (`Playbook::ASKS`,
 * hasta 3 por guía) y una clave desconocida se rechaza con `unknown`. Los topes del descriptor son algo mayores que los límites del
 * dominio para que el servidor conteste `too_long` con el campo en lugar de un 400 genérico. La vista previa no
 * escribe. Un rechazo al publicar responde 422 y el motivo se pide a la vista previa. Contrato en
 * docs/chat-bsc/contratos/ADM18.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$marker = array( 'intent' => '[a-z_]{1,32}' );

$guide_fields = array(
	'tone'       => array(
		'type'   => 'enum',
		'values' => array( 'inherit', 'close', 'professional', 'enthusiastic', 'brief' ),
	),
	'emoji'      => array(
		'type'   => 'enum',
		'values' => array( 'inherit', 'none', 'one', 'some' ),
	),
	'length'     => array(
		'type'   => 'enum',
		'values' => array( 'inherit', 'short', 'medium' ),
	),
	'highlight'  => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 7,
	),
	'priorities' => array(
		'type'  => 'list',
		'items' => 'int',
		'min'   => 0,
		'max'   => 6,
	),
	'escalate'   => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 6,
	),
	'restrict'   => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 11,
	),
	'situations' => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 8,
	),
	'avoid'      => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 11,
	),
	'ask'        => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 6,
	),
	'context'    => array(
		'type' => 'string',
		'min'  => 0,
		'max'  => 1200,
	),
);

$uint = array(
	'type' => 'int',
	'min'  => 0,
	'max'  => 4294967295,
);

return array(
	array(
		'operation'  => 'Playbook_list',
		'method'     => 'GET',
		'path'       => '/playbook',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'Playbook_get',
		'method'     => 'GET',
		'path'       => '/playbook/{intent}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
	),
	array(
		'operation'  => 'Playbook_draft',
		'method'     => 'POST',
		'path'       => '/playbook/{intent}/draft',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $guide_fields + array( 'version' => $uint ),
	),
	array(
		'operation'  => 'Playbook_preview',
		'method'     => 'POST',
		'path'       => '/playbook/{intent}/preview',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $guide_fields,
	),
	array(
		'operation'  => 'Playbook_publish',
		'method'     => 'POST',
		'path'       => '/playbook/{intent}/publish',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => array( 'version' => $uint ),
	),
	array(
		'operation'  => 'Playbook_unpublish',
		'method'     => 'POST',
		'path'       => '/playbook/{intent}/unpublish',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => array( 'number' => $uint ),
	),
);

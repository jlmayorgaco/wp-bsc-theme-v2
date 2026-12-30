<?php
/**
 * Descriptor de las rutas de guiones por etapa de venta (IA27).
 *
 * Todas piden `bsc_chat_configure` y las atiende `BSC\Chat\Http\ScriptController` sobre `ScriptStore` y `PromptCatalog`.
 * El guion es Markdown de estilo: sin cifras, enlaces ni órdenes para saltarse reglas, y nunca decide precios, stock,
 * plazos ni permisos. El guardado lleva la versión del borrador leída (409 si otra persona guardó antes); publicar,
 * recuperar y retirar llevan el número publicado que la persona vio. Un rechazo de la revisión al publicar o recuperar
 * responde 422 y el motivo se pide a la vista previa. Contrato en docs/chat-bsc/contratos/IA27.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$marker  = array( 'stage' => '[a-z_]{1,32}' );
$uint = array(
	'type' => 'int',
	'min'  => 0,
	'max'  => 4294967295,
);

$script = array(
	'text'    => array(
		'type' => 'string',
		'min'  => 0,
		'max'  => 4000,
	),
	'sources' => array(
		'type'  => 'list',
		'items' => 'string',
		'min'   => 0,
		'max'   => 10,
	),
);

return array(
	array(
		'operation'  => 'Scripts_list',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'list',
		),
		'method'     => 'GET',
		'path'       => '/scripts',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
	),
	array(
		'operation'  => 'Scripts_get',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'get',
		),
		'method'     => 'GET',
		'path'       => '/scripts/{stage}',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
	),
	array(
		'operation'  => 'Scripts_compare',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'compare',
		),
		'method'     => 'GET',
		'path'       => '/scripts/{stage}/compare',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'query'      => array(
			'from' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 4294967295,
			),
			'to'   => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 4294967295,
			),
		),
	),
	array(
		'operation'  => 'Scripts_draft',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'draft',
		),
		'method'     => 'POST',
		'path'       => '/scripts/{stage}/draft',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $script + array( 'version' => $uint ),
	),
	array(
		'operation'  => 'Scripts_preview',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'preview',
		),
		'method'     => 'POST',
		'path'       => '/scripts/{stage}/preview',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => $script,
	),
	array(
		'operation'  => 'Scripts_publish',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'publish',
		),
		'method'     => 'POST',
		'path'       => '/scripts/{stage}/publish',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => array( 'version' => $uint ),
	),
	array(
		'operation'  => 'Scripts_revert',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'revert',
		),
		'method'     => 'POST',
		'path'       => '/scripts/{stage}/revert',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => array(
			'number'  => $uint,
			'version' => $uint,
		),
	),
	array(
		'operation'  => 'Scripts_retire',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'retire',
		),
		'method'     => 'POST',
		'path'       => '/scripts/{stage}/retire',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => $marker,
		'body'       => array( 'version' => $uint ),
	),
	array(
		'operation'  => 'Scripts_approve',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'approve',
		),
		'method'     => 'POST',
		'path'       => '/script-sources/{source}/approve',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'source' => '[a-z_]{1,32}' ),
		'body'       => array(
			'reference' => array(
				'type' => 'string',
				'min'  => 3,
				'max'  => 200,
			),
		),
	),
	array(
		'operation'  => 'Scripts_revoke',
		'handler'    => array(
			'class'  => 'BSC\Chat\Http\ScriptController',
			'method' => 'revoke',
		),
		'method'     => 'POST',
		'path'       => '/script-sources/{source}/revoke',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'markers'    => array( 'source' => '[a-z_]{1,32}' ),
		'body'       => array( 'revoke' => array( 'type' => 'bool' ) ),
	),
);

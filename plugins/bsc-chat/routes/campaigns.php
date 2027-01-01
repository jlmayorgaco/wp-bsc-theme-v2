<?php
/**
 * Descriptor de las rutas de campañas (MKT01).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `CampaignsController::bind()` (plan de conexión
 * en docs/chat-bsc/evidencia/MKT01.md). Usan la capacidad `bsc_chat_followup`, la misma de la agenda de contactos. Ninguna
 * ruta recibe ni devuelve datos de una persona: la audiencia sale del segmento y de la autorización vigente. Contrato en
 * docs/chat-bsc/contratos/MKT01.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$version = array(
	'version' => array(
		'type' => 'int',
		'min'  => 1,
		'max'  => 4294967295,
	),
);

$content = array(
	'name'        => array(
		'type' => 'string',
		'min'  => 1,
		'max'  => 80,
	),
	'kind'        => array(
		'type'   => 'enum',
		'values' => array( 'bought_product', 'bought_category', 'lapsed', 'points_expiring', 'asked_not_bought' ),
	),
	'days'        => array(
		'type' => 'int',
		'min'  => 1,
		'max'  => 730,
	),
	'product_id'  => array(
		'type'     => 'int',
		'min'      => 1,
		'max'      => 2147483647,
		'required' => false,
	),
	'category_id' => array(
		'type'     => 'int',
		'min'      => 1,
		'max'      => 2147483647,
		'required' => false,
	),
	'body'        => array(
		'type' => 'string',
		'min'  => 1,
		'max'  => 1000,
	),
	'send_at'     => array(
		'type' => 'string',
		'min'  => 20,
		'max'  => 32,
	),
);

return array(
	array(
		'operation'  => 'Campaigns_list',
		'method'     => 'GET',
		'path'       => '/campaigns',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'query'      => array( 'status', 'limit' ),
	),
	array(
		'operation'  => 'Campaigns_get',
		'method'     => 'GET',
		'path'       => '/campaigns/{campaign_id}',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
	),
	array(
		'operation'  => 'Campaigns_create',
		'method'     => 'POST',
		'path'       => '/campaigns',
		'capability' => 'bsc_chat_followup',
		'status'     => 201,
		'body'       => $content,
	),
	// CNX02: editar, ciclo de vida, vista previa y prueba local. Todo cambio lleva la versión observada.
	array(
		'operation'  => 'Campaigns_update',
		'method'     => 'PUT',
		'path'       => '/campaigns/{campaign_id}',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version + $content,
	),
	array(
		'operation'  => 'Campaigns_lifecycle',
		'method'     => 'POST',
		'path'       => '/campaigns/{campaign_id}/lifecycle',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version + array(
			'action'  => array(
				'type'   => 'enum',
				'values' => array( 'pause', 'resume', 'reschedule', 'archive', 'duplicate' ),
			),
			'send_at' => array(
				'type'     => 'string',
				'min'      => 20,
				'max'      => 32,
				'required' => false,
			),
		),
	),
	array(
		'operation'  => 'Campaigns_preview',
		'method'     => 'GET',
		'path'       => '/campaigns/{campaign_id}/preview',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
	),
	array(
		'operation'  => 'Campaigns_test',
		'method'     => 'POST',
		'path'       => '/campaigns/{campaign_id}/test',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version,
	),
	array(
		'operation'  => 'Campaigns_audience',
		'method'     => 'POST',
		'path'       => '/campaigns/{campaign_id}/audience',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version,
	),
	array(
		'operation'  => 'Campaigns_schedule',
		'method'     => 'POST',
		'path'       => '/campaigns/{campaign_id}/schedule',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version,
	),
	array(
		'operation'  => 'Campaigns_cancel',
		'method'     => 'POST',
		'path'       => '/campaigns/{campaign_id}/cancel',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
		'body'       => $version,
	),
	// OPS05: resultados frente al control (MKT10, CampaignResults). Solo lectura; se registra si el módulo entrega el cálculo.
	array(
		'operation'  => 'Campaigns_results',
		'method'     => 'GET',
		'path'       => '/campaigns/{campaign_id}/results',
		'capability' => 'bsc_chat_followup',
		'status'     => 200,
	),
);

<?php
/**
 * Descriptor de las rutas de auditoría y privacidad (ADM13).
 *
 * Sin `handler`: las rutas quedan inertes hasta que el módulo las conecte con `Routes::bind()` y
 * `AuditQueries` (src/Application/Operations/AuditQueries.php). La lectura del registro pide `bsc_chat_configure`
 * (el caso de uso admite también `bsc_chat_privacy`); exportar, bajar y borrar piden `bsc_chat_privacy`. El borrado y
 * la exportación NO deben pasar por `RequestGuard::command()`: esa guardia abre una transacción y la auditoría tiene
 * que confirmarse antes de actuar. `Idempotency-Key` es obligatoria en `Audit_erase` y la resuelve `AuditQueries`.
 * Errores que el módulo debe traducir al conectar:
 * `OperationRejected`: forbidden 403, invalid_request y confirmation_mismatch 400, export_expired 410, export_too_large 422,
 * version_conflict, request_unfinished e idempotency_mismatch 409. `RuntimeException`: audit_unavailable y
 * resource_lock_timeout 503 (no se escribió ni se borró nada), erase_failed 500 (pudo quedar a medias: clave nueva).
 * La bóveda de exportaciones exige `put`, `take` atómico y `purge` (ver el contrato en `AuditQueries`).
 * Contrato en docs/chat-bsc/contratos/ADM13.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$email = array(
	'type' => 'string',
	'min'  => 3,
	'max'  => 254,
);

return array(
	array(
		'operation'  => 'Audit_list',
		'method'     => 'GET',
		'path'       => '/audit',
		'capability' => 'bsc_chat_configure',
		'status'     => 200,
		'query'      => array(
			'cursor',
			'limit',
			'actor'  => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 4294967295,
			),
			'entity' => array(
				'type' => 'string',
				'max'  => 32,
			),
			'action' => array(
				'type' => 'string',
				'max'  => 64,
			),
			'from'   => array(
				'type' => 'string',
				'max'  => 20,
			),
			'to'     => array(
				'type' => 'string',
				'max'  => 20,
			),
		),
	),
	array(
		'operation'  => 'Audit_review',
		'method'     => 'POST',
		'path'       => '/audit/privacy/review',
		'capability' => 'bsc_chat_privacy',
		'status'     => 200,
		'body'       => array(
			'email' => $email,
		),
	),
	array(
		'operation'  => 'Audit_export',
		'method'     => 'POST',
		'path'       => '/audit/privacy/export',
		'capability' => 'bsc_chat_privacy',
		'status'     => 201,
		'body'       => array(
			'email' => $email,
		),
	),
	array(
		'operation'  => 'Audit_download',
		'method'     => 'POST',
		'path'       => '/audit/privacy/exports/{export_id}/download',
		'markers'    => array( 'export_id' => '[a-f0-9]{32}' ),
		'capability' => 'bsc_chat_privacy',
		'status'     => 200,
		'body'       => array(
			'format' => array(
				'type'   => 'enum',
				'values' => array( 'json' ),
			),
		),
	),
	array(
		'operation'  => 'Audit_erase',
		'method'     => 'POST',
		'path'       => '/audit/privacy/erase',
		'capability' => 'bsc_chat_privacy',
		'status'     => 200,
		'body'       => array(
			'email'        => $email,
			'confirmation' => array(
				'type' => 'string',
				'min'  => 8,
				'max'  => 300,
			),
			'version'      => array(
				'type' => 'string',
				'min'  => 16,
				'max'  => 16,
			),
		),
	),
);

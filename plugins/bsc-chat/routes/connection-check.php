<?php
/** Comprobación remota explícita de una conexión configurada. */
declare(strict_types=1);
defined( 'ABSPATH' ) || exit;
return array(
	array(
		'operation' => 'Connection_verify',
		'method' => 'POST',
		'path' => '/connection-check/verify',
		'capability' => 'bsc_chat_configure',
		'status' => 200,
		'body' => array(
			'channel' => array( 'type' => 'enum', 'values' => array( 'web', 'whatsapp', 'instagram', 'deepseek' ) ),
			'environment' => array( 'type' => 'enum', 'values' => array( 'local', 'staging', 'production' ) ),
			'purpose' => array( 'type' => 'enum', 'values' => array( 'support', 'assistant' ) ),
			'confirm' => array( 'type' => 'bool' ),
		),
	),
);

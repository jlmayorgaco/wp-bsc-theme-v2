<?php
/** Solo asesoría opcional. Las rutas /simulation siguen sin red. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'PracticeAdvice_turn',
		'method'     => 'POST',
		'path'       => '/practice-ai/{run_id}/turn',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 201,
		'body'       => array(
			'event_id'         => array( 'type' => 'string', 'min' => 1, 'max' => 80 ),
			'expected_version' => array( 'type' => 'int', 'min' => 0, 'max' => 100000 ),
			'channel'          => array( 'type' => 'enum', 'values' => array( 'whatsapp', 'instagram', 'web' ) ),
			'text'             => array( 'type' => 'string', 'min' => 1, 'max' => 180, 'required' => false ),
			'catalog'          => array( 'type' => 'enum', 'values' => array( 'bsc' ), 'required' => false ),
			'role'             => array( 'type' => 'enum', 'values' => array( 'customer', 'agent', 'supervisor' ), 'required' => false ),
			'action'           => array( 'type' => 'string', 'min' => 1, 'max' => 32, 'required' => false ),
			'quote_cop'        => array( 'type' => 'int', 'min' => 1, 'max' => 9999999, 'required' => false ),
			'allow_deepseek'   => array( 'type' => 'bool' ),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\PracticeAdviceController',
			'method' => 'turn',
		),
	),
);

<?php
/**
 * Descriptor de las rutas de simulación aislada (SIM02).
 *
 * Seis operaciones bajo `bsc-chat/v1/simulation`, todas con la capacidad propia `bsc_chat_simulate`, que `Routes` exige antes
 * de leer el cuerpo o buscar la ejecución (SEC05). Cada ejecución es un mundo de ensayo de `Application\Simulation\Run` con
 * adaptadores falsos: ninguna ruta toca pedidos, clientas ni productos reales ni habla con un proveedor. Los comandos exigen
 * `Idempotency-Key` (recibo HTTP) y además `event_id` y `expected_version` (deduplicación y versión de la ejecución).
 * No acepta destinos, URL ni rutas. Practicar admite una frase breve de prueba sin datos de contacto.
 * Las rutas solo existen con `BSC_CHAT_SIMULATION_RUNS` encendida (ver `Module::resolve()`). Contrato en
 * docs/chat-bsc/contratos/Simulacion.yaml.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
	array(
		'operation'  => 'Simulation_scenarios',
		'method'     => 'GET',
		'path'       => '/simulation/scenarios',
		'capability' => 'bsc_chat_simulate',
		'status'     => 200,
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'scenarios',
		),
	),
	array(
		'operation'  => 'Simulation_create',
		'method'     => 'POST',
		'path'       => '/simulation/runs',
		'capability' => 'bsc_chat_simulate',
		'status'     => 201,
		'body'       => array(
			'scenario' => array(
				'type'   => 'enum',
				'values' => array( 'tienda_minima', 'tienda_completa' ),
			),
			'seed'     => array(
				'type'     => 'int',
				'min'      => 0,
				'max'      => 2147483647,
				'required' => false,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'create',
		),
	),
	array(
		'operation'  => 'Simulation_read',
		'method'     => 'GET',
		'path'       => '/simulation/runs/{run_id}',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 200,
		'query'      => array(
			'after' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 100000,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'read',
		),
	),
	array(
		'operation'  => 'Simulation_event',
		'method'     => 'POST',
		'path'       => '/simulation/runs/{run_id}/events',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 201,
		'body'       => array(
			'event_id'         => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 80,
			),
			'expected_version' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 100000,
			),
			'role'             => array(
				'type'   => 'enum',
				'values' => array( 'customer', 'agent', 'supervisor' ),
			),
			'kind'             => array(
				'type'   => 'enum',
				'values' => array( 'customer_message', 'agent_reply', 'agent_note', 'take_thread', 'release_thread', 'supervisor_review' ),
			),
			'thread'           => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 16,
				'required' => true,
			),
			'script'           => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 40,
				'required' => false,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'event',
		),
	),
	array(
		'operation'  => 'Simulation_advance',
		'method'     => 'POST',
		'path'       => '/simulation/runs/{run_id}/advance',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 201,
		'body'       => array(
			'event_id'         => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 80,
			),
			'expected_version' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 100000,
			),
			'seconds'          => array(
				'type' => 'int',
				'min'  => 1,
				'max'  => 31622400,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'advance',
		),
	),
	array(
		'operation'  => 'Simulation_view',
		'method'     => 'GET',
		'path'       => '/simulation/runs/{run_id}/read',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 200,
		'query'      => array(
			'path'   => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 200,
			),
			'params' => array(
				'type' => 'string',
				'max'  => 2000,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'view',
		),
	),
	array(
		'operation'  => 'Simulation_command',
		'method'     => 'POST',
		'path'       => '/simulation/runs/{run_id}/commands',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 201,
		'body'       => array(
			'event_id'         => array(
				'type' => 'string',
				'min'  => 1,
				'max'  => 80,
			),
			'expected_version' => array(
				'type' => 'int',
				'min'  => 0,
				'max'  => 100000,
			),
			'role'             => array(
				'type'   => 'enum',
				'values' => array( 'agent', 'supervisor', 'customer' ),
			),
			'command'          => array(
				'type'   => 'enum',
				'values' => array( 'pause', 'thread_take', 'thread_resolve', 'thread_resume', 'thread_read', 'campaign_schedule', 'campaign_cancel', 'payment_prepare', 'practice' ),
			),
			'action'           => array(
				'type' => 'string', 'min' => 1, 'max' => 32, 'required' => false,
			),
			'text'             => array(
				'type' => 'string', 'min' => 1, 'max' => 180, 'required' => false,
			),
			'thread'           => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 64,
				'required' => false,
			),
			'campaign'         => array(
				'type'     => 'string',
				'min'      => 1,
				'max'      => 64,
				'required' => false,
			),
			'channel'          => array(
				'type'     => 'enum',
				'values'   => array( 'web', 'whatsapp', 'instagram' ),
				'required' => false,
			),
			'paused'           => array(
				'type'     => 'bool',
				'required' => false,
			),
			'version'          => array(
				'type'     => 'int',
				'min'      => 0,
				'max'      => 1000000000,
				'required' => false,
			),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'command',
		),
	),
	array(
		'operation'  => 'Simulation_delete',
		'method'     => 'DELETE',
		'path'       => '/simulation/runs/{run_id}',
		'markers'    => array( 'run_id' => '[a-z0-9_]{36}' ),
		'capability' => 'bsc_chat_simulate',
		'status'     => 200,
		'body'       => array(
			'confirm' => array( 'type' => 'bool' ),
		),
		'handler'    => array(
			'class'  => 'BSC\\Chat\\Http\\SimulationController',
			'method' => 'delete',
		),
	),
);

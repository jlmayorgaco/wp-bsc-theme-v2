<?php
/**
 * Biblioteca de la matriz de acceso (QA07).
 *
 * Lee `tests/fixtures/privacy/matrix.json` y la cruza con tres fuentes independientes: las rutas que el módulo registra de
 * verdad, los descriptores y operaciones del código, y los contratos YAML de `docs/chat-bsc`. Solo contiene funciones puras
 * sin WordPress ni base de datos. La suite `QA07.php` la carga; ejecutarla sola no hace nada.
 *
 * Una ruta registrada sin fila, una fila sin ruta, o una capacidad distinta del contrato son fallos, nunca avisos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) || ! defined( 'QA07_SUITE' ) ) {
	exit( 1 );
}

/** Roles sintéticos que admite la matriz. */
const QA07_ROLES = array( 'cliente', 'asesora', 'supervisora', 'administradora' );

/**
 * Carga y valida la forma de la matriz.
 *
 * @param string $file Ruta de matrix.json.
 * @return array{roles:array<string,list<string>>,routes:list<array<string,mixed>>,known_findings:array<string,array<string,mixed>>}
 */
function qa07_matrix_load( string $file ): array {
	$raw    = file_get_contents( $file );
	$matrix = false === $raw ? null : json_decode( $raw, true );
	if ( ! is_array( $matrix ) || ! isset( $matrix['roles'], $matrix['routes'] ) || ! is_array( $matrix['routes'] ) ) {
		throw new RuntimeException( 'matriz ilegible: ' . $file );
	}
	$matrix['known_findings'] = $matrix['known_findings'] ?? array();
	if ( array_keys( $matrix['roles'] ) !== QA07_ROLES ) {
		throw new RuntimeException( 'la matriz debe declarar exactamente los roles ' . implode( ',', QA07_ROLES ) );
	}
	$seen = array();
	foreach ( $matrix['routes'] as $row ) {
		foreach ( array( 'operation', 'method', 'path', 'access', 'registered', 'scope' ) as $field ) {
			if ( ! isset( $row[ $field ] ) ) {
				throw new RuntimeException( 'fila sin ' . $field . ': ' . json_encode( $row ) );
			}
		}
		$key = $row['method'] . ' ' . $row['path'];
		if ( isset( $seen[ $key ] ) || isset( $seen[ 'op:' . $row['operation'] ] ) ) {
			throw new RuntimeException( 'fila repetida: ' . $key );
		}
		$seen[ $key ]                     = true;
		$seen[ 'op:' . $row['operation'] ] = true;
	}
	return $matrix;
}

/**
 * Forma canónica de una ruta registrada: `METHOD /ruta/{marcador}`.
 *
 * @param string $registered Clave `METHOD patrón` tal como la guardó register_rest_route.
 */
function qa07_shape( string $registered ): string {
	return (string) preg_replace( '/\(\?P<([a-z_]+)>[^)]*\)/', '{$1}', $registered );
}

/**
 * Lee `operationId` y `x-wp-capability` de los contratos YAML.
 *
 * @param string $docs Carpeta docs/chat-bsc.
 * @return array<string,list<array{file:string,capability:?string}>>
 */
function qa07_contract_caps( string $docs ): array {
	$files = array_merge( array( $docs . '/openapi.yaml', $docs . '/extensiones.openapi.yaml', $docs . '/reportes.openapi.yaml' ), glob( $docs . '/contratos/*.yaml' ) ?: array() );
	$found = array();
	foreach ( $files as $file ) {
		$lines = is_file( $file ) ? file( $file, FILE_IGNORE_NEW_LINES ) : false;
		if ( false === $lines ) {
			continue;
		}
		$op = null;
		foreach ( $lines as $line ) {
			if ( 1 === preg_match( '/^\s+operationId:\s*([A-Za-z_]+)\s*$/', $line, $m ) ) {
				$op             = $m[1];
				$found[ $op ][] = array(
					'file'       => basename( $file ),
					'capability' => null,
				);
			} elseif ( null !== $op && 1 === preg_match( '/^\s+x-wp-capability:\s*([a-z_]+)\s*$/', $line, $m ) ) {
				$found[ $op ][ count( $found[ $op ] ) - 1 ]['capability'] = $m[1];
			}
		}
	}
	return $found;
}

/**
 * Cruza la matriz con lo registrado, lo declarado en código y los contratos. Devuelve la lista de problemas.
 *
 * @param array<string,mixed>                          $matrix Matriz cargada.
 * @param list<string>                                 $registered Formas `METHOD /ruta` realmente registradas.
 * @param array<string,array{0:string,1:string,2:string}> $declared Operación => método, ruta, capacidad (código).
 * @param array<string,list<array{file:string,capability:?string}>> $contracts Capacidades de los YAML.
 * @return list<string>
 */
function qa07_inventory( array $matrix, array $registered, array $declared, array $contracts ): array {
	$problems = array();
	$by_shape = array();
	$by_op    = array();
	foreach ( $matrix['routes'] as $row ) {
		$by_shape[ $row['method'] . ' ' . $row['path'] ] = $row;
		$by_op[ $row['operation'] ]                      = $row;
	}
	foreach ( $registered as $shape ) {
		if ( ! isset( $by_shape[ $shape ] ) ) {
			$problems[] = 'ruta registrada sin fila en la matriz: ' . $shape;
		} elseif ( true !== $by_shape[ $shape ]['registered'] ) {
			$problems[] = 'la matriz dice que no se registra, pero sí está: ' . $shape;
		}
	}
	foreach ( $matrix['routes'] as $row ) {
		$shape = $row['method'] . ' ' . $row['path'];
		if ( true === $row['registered'] && ! in_array( $shape, $registered, true ) ) {
			$problems[] = 'fila registrada que no existe en el módulo: ' . $shape;
		}
		if ( 'webhook' !== $row['access'] ) {
			if ( ! isset( $declared[ $row['operation'] ] ) ) {
				$problems[] = 'operación de la matriz que el código no declara: ' . $row['operation'];
			} elseif ( array( $row['method'], $row['path'], (string) ( $row['capability'] ?? '' ) ) !== $declared[ $row['operation'] ] && 'public' !== $row['access'] ) {
				$problems[] = 'la matriz y el código discrepan en ' . $row['operation'] . ': ' . json_encode( $declared[ $row['operation'] ] );
			}
		}
		foreach ( $contracts[ $row['operation'] ] ?? array() as $entry ) {
			if ( null !== $entry['capability'] && $entry['capability'] !== ( $row['capability'] ?? null ) ) {
				$problems[] = 'capacidad de ' . $row['operation'] . ' distinta del contrato ' . $entry['file'] . ': ' . $entry['capability'] . ' frente a ' . ( $row['capability'] ?? '' );
			}
		}
	}
	foreach ( array_keys( $declared ) as $operation ) {
		if ( ! isset( $by_op[ $operation ] ) ) {
			$problems[] = 'operación declarada en el código sin fila: ' . $operation;
		}
	}
	return $problems;
}

/**
 * Roles con la capacidad, según las capacidades que la propia matriz asigna a cada rol.
 *
 * @param array<string,mixed> $matrix Matriz.
 * @param string              $capability Capacidad.
 * @param list<string>        $requires Permisos adicionales que la ruta exige además de la capacidad.
 * @return list<string>
 */
function qa07_roles_with( array $matrix, string $capability, array $requires = array() ): array {
	return array_values( array_filter( QA07_ROLES, static fn( string $role ): bool => array() === array_diff( array_merge( array( $capability ), $requires ), $matrix['roles'][ $role ] ) ) );
}

/**
 * Resultado que la matriz exige de una ruta global para un rol: true permite, false niega con 403.
 *
 * @param array<string,mixed> $row Fila.
 * @param string              $role Rol.
 */
function qa07_allows_global( array $row, string $role ): bool {
	return in_array( $role, $row['allow'] ?? array(), true );
}

/**
 * Resultado que la matriz exige de una ruta de hilo según de quién sea el hilo.
 *
 * @param array<string,mixed> $row Fila.
 * @param string              $situation `own` (la persona es la responsable), `other` (otra asesora) o `free` (sin responsable).
 * @param string              $role Rol.
 */
function qa07_allows_thread( array $row, string $situation, string $role ): bool {
	return in_array( $role, $row[ $situation ] ?? array(), true );
}

/**
 * Reglas del ámbito de hilo, escritas aparte de las filas para poder contrastarlas con ellas.
 *
 * Responder, anotar, vender y ver pedidos exigen ser la responsable del hilo. Leer un hilo ajeno exige poder asignar. Tomar un
 * hilo exige que esté libre en espera o con el bot, y poder responder. Lo demás exige solo la capacidad.
 *
 * @param array<string,mixed> $matrix Matriz.
 * @param array<string,mixed> $row Fila de hilo.
 * @return array{own:list<string>,other:list<string>,free:list<string>}
 */
function qa07_thread_rules( array $matrix, array $row ): array {
	$cap     = (string) ( $row['effective_capability'] ?? $row['capability'] );
	$holders = qa07_roles_with( $matrix, $cap );
	$owner   = in_array( $cap, array( 'bsc_chat_reply', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders' ), true );
	$assign  = qa07_roles_with( $matrix, 'bsc_chat_assign' );
	$own     = $holders;
	if ( 'bsc_chat_read' === $cap ) {
		$other = array_values( array_intersect( $holders, $assign ) );
		$free  = $holders;
	} elseif ( $owner ) {
		$other = array();
		$free  = 'Inbox_take' === $row['operation'] ? array_values( array_intersect( $holders, qa07_roles_with( $matrix, 'bsc_chat_read' ) ) ) : array();
	} else {
		$other = $holders;
		$free  = $holders;
	}
	return compact( 'own', 'other', 'free' );
}

/**
 * Valor válido para un marcador de ruta.
 *
 * @param string $name Nombre del marcador.
 * @param string $thread UUID del hilo de la prueba.
 */
function qa07_marker( string $name, string $thread ): string {
	return match ( $name ) {
		'thread_id' => $thread,
		'reply_id', 'job_id', 'event' => '11111111-1111-4111-8111-111111111111',
		'version', 'entry_id', 'gap_id' => '1',
		'intent' => 'explore',
		'stage' => 'closing',
		'source' => 'sandro_melendez',
		'provider' => 'deepseek',
		'action' => 'restock',
		'campaign_id' => 'camp-1',
		'automation_key' => 'auto-1',
		'kind' => 'service',
		'export_id' => str_repeat( 'a', 32 ),
		default => throw new RuntimeException( 'marcador desconocido: ' . $name ),
	};
}

/**
 * Cuerpo válido para un esquema inicial del contrato.
 *
 * @param string $schema Esquema de CommandInput.
 * @param int    $version Versión del objeto.
 * @param int    $assignee Destinataria para Claim.
 * @return array<string,mixed>
 */
function qa07_schema_body( string $schema, int $version, int $assignee ): array {
	return match ( $schema ) {
		'Version' => array( 'version' => $version ),
		'Seen' => array( 'sequence' => 1 ),
		'LinkInput' => array(
			'version'      => $version,
			'cart_version' => 1,
		),
		'Share' => array(
			'version'      => $version,
			'cart_version' => 1,
			'link_id'      => '11111111-1111-4111-8111-111111111111',
		),
		'CartInput' => array(
			'version'      => $version,
			'cart_version' => 0,
			'lines'        => array( array( 'product_id' => 1, 'quantity' => 1 ) ),
		),
		'Withdrawal' => array(
			'version' => $version,
			'purpose' => 'marketing',
		),
		'Claim' => array(
			'version'     => $version,
			'assignee_id' => $assignee,
		),
		'Transfer' => array(
			'version' => $version,
			'reason'  => 'Prueba de permisos',
		),
		'TextInput' => array(
			'version' => $version,
			'text'    => 'Texto de prueba',
		),
		'TestInput' => array(
			'text'    => 'Hola',
			'channel' => 'web',
		),
		'Pause' => array(
			'version' => $version,
			'channel' => 'whatsapp',
			'paused'  => true,
		),
		'Rules' => array(
			'version'       => $version,
			'cart_enabled'  => false,
			'delay_minutes' => 60,
			'max_per_cart'  => 1,
		),
		'ConfigDraft' => array(
			'version'           => $version,
			'instructions'      => 'Sé amable.',
			'topics'            => array( 'catalog' ),
			'greeting'          => 'Hola',
			'handoff'           => 'Te paso con una asesora.',
			'mode'              => 'manual',
			'daily_limit_cents' => 0,
			'channels'          => array( 'whatsapp' ),
		),
		default => throw new RuntimeException( 'esquema sin cuerpo de prueba: ' . $schema ),
	};
}

/**
 * Valor válido para un campo de descriptor.
 *
 * @param array<string,mixed> $spec Especificación del campo.
 * @return mixed
 */
function qa07_value( array $spec ): mixed {
	return match ( $spec['type'] ) {
		'int' => max( 1, (int) ( $spec['min'] ?? 1 ) ),
		'bool' => false,
		'enum' => $spec['values'][0],
		'list' => array_fill( 0, (int) ( $spec['min'] ?? 0 ), 'int' === $spec['items'] ? 1 : 'x' ),
		default => str_repeat( 'a', max( 1, (int) ( $spec['min'] ?? 1 ) ) ),
	};
}

/**
 * Cuerpo válido para un descriptor con campos propios.
 *
 * @param array<string,array<string,mixed>> $fields Campos del descriptor.
 * @return array<string,mixed>
 */
function qa07_fields_body( array $fields ): array {
	$body = array();
	foreach ( $fields as $name => $spec ) {
		if ( $spec['required'] ?? true ) {
			$body[ $name ] = qa07_value( $spec );
		}
	}
	return $body;
}

/**
 * Busca un texto privado en cualquier parte de una estructura.
 *
 * @param mixed        $haystack Estructura o texto.
 * @param list<string> $needles Textos que no deben aparecer.
 * @return list<string> Los que aparecen.
 */
function qa07_leaks( mixed $haystack, array $needles ): array {
	$text = is_string( $haystack ) ? $haystack : (string) json_encode( $haystack, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
	// Se miran también las formas escapadas, para que `\u00f1` o `\/` no oculten nada.
	$plain = $text . "\n" . stripslashes( $text );
	$found = array();
	foreach ( $needles as $needle ) {
		if ( '' !== $needle && false !== stripos( $plain, $needle ) ) {
			$found[] = $needle;
		}
	}
	return $found;
}

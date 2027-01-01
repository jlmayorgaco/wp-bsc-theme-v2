<?php
/**
 * #326 / BSC-RM-015 y 016: tabla propia, opcional y reversible, para boletín y Bubble Creators.
 *
 * Apagada por defecto: mientras no se ejecute la migración, todo sigue en las opciones de siempre.
 * La opción original se conserva como copia congelada al migrar; cada guardado posterior quita de ella,
 * antes de escribir la tabla, los registros que ya no estén en la lista, para que un borrado o la
 * retención no dejen datos atrás.
 *
 * WP-CLI: wp bsc leads <status|migrate|rollback> <newsletter|creators> [--force]
 * Quien escribe debe tener el bloqueo de datos de formularios (bsc_form_data_lock).
 */
defined( 'ABSPATH' ) || exit;

/** Tope histórico de las opciones; la tabla no recorta. */
const BSC_LEAD_OPTION_CAP = 1000;

function bsc_lead_stores(): array {
	return array(
		'newsletter' => 'bsc_newsletter_subscribers',
		'creators'   => 'bsc_creator_applications',
	);
}

function bsc_lead_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'bsc_form_leads';
}

function bsc_leads_use_table( string $option ): bool {
	if ( ! in_array( $option, bsc_lead_stores(), true ) ) {
		return false;
	}
	$backends = get_option( 'bsc_form_lead_backends', array() );
	return is_array( $backends ) && 'table' === ( $backends[ $option ] ?? '' );
}

function bsc_leads_cap( string $option ): int {
	return bsc_leads_use_table( $option ) ? PHP_INT_MAX : BSC_LEAD_OPTION_CAP;
}

/**
 * Una lectura fallida se recuerda hasta el final de la petición: guardar la lista vacía
 * que devolvió borraría los registros.
 */
function bsc_leads_read_failed( string $option, bool $mark = false ): bool {
	static $failed = array();
	if ( $mark ) {
		$failed[ $option ] = true;
	}
	return ! empty( $failed[ $option ] );
}

/** @return array<int,object>|null Filas de la tabla en orden de alta, o null si no se pudo leer. */
function bsc_leads_table_rows( string $option ): ?array {
	global $wpdb;
	$found = $wpdb->get_results( $wpdb->prepare( 'SELECT id, payload FROM ' . bsc_lead_table() . ' WHERE store = %s ORDER BY id', $option ) );
	if ( ! is_array( $found ) || '' !== (string) $wpdb->last_error ) {
		bsc_leads_read_failed( $option, true );
		return null;
	}
	return $found;
}

function bsc_leads_rows( string $option ): array {
	if ( ! bsc_leads_use_table( $option ) ) {
		$rows = get_option( $option, array() );
		return is_array( $rows ) ? $rows : array();
	}
	return array_map(
		static fn( $row ) => json_decode( (string) $row->payload, true ),
		bsc_leads_table_rows( $option ) ?? array()
	);
}

function bsc_leads_encode( $row ): ?string {
	$json = json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	return false === $json ? null : $json;
}

function bsc_leads_save_option( string $option, array $rows ): bool {
	// update_option() también devuelve false cuando no hay cambios.
	return update_option( $option, $rows, false ) || get_option( $option, array() ) === $rows;
}

function bsc_leads_save( string $option, array $rows ): bool {
	$rows = array_values( $rows );
	if ( ! bsc_leads_use_table( $option ) ) {
		return bsc_leads_save_option( $option, $rows );
	}
	// La copia se limpia primero: si falla, la tabla queda intacta y repetir la operación la completa.
	if ( bsc_leads_read_failed( $option ) || ! bsc_leads_scrub_backup( $option, $rows ) ) {
		return false;
	}

	$saved = BSC_DB_Lock::transaction( static function () use ( $option, $rows ) {
		global $wpdb;
		$error    = new WP_Error( 'bsc_leads_write', 'No se pudo guardar la lista.' );
		$existing = bsc_leads_table_rows( $option );
		if ( null === $existing ) {
			return $error;
		}
		// Comparación por posición: un alta es una sola inserción y el orden se conserva.
		foreach ( $rows as $index => $row ) {
			$payload = bsc_leads_encode( $row );
			if ( null === $payload ) {
				return $error;
			}
			if ( ! isset( $existing[ $index ] ) ) {
				$ok = $wpdb->insert( bsc_lead_table(), array( 'store' => $option, 'payload' => $payload ) );
			} elseif ( $existing[ $index ]->payload !== $payload ) {
				$ok = $wpdb->update( bsc_lead_table(), array( 'payload' => $payload ), array( 'id' => $existing[ $index ]->id ) );
			} else {
				continue;
			}
			if ( false === $ok ) {
				return $error;
			}
		}
		foreach ( array_slice( $existing, count( $rows ) ) as $extra ) {
			if ( false === $wpdb->delete( bsc_lead_table(), array( 'id' => $extra->id ) ) ) {
				return $error;
			}
		}
		return true;
	} );

	return true === $saved;
}

/** Identifica un registro, no a una persona: `id` o, si falta, correo y fecha. */
function bsc_leads_row_key( $row ): string {
	if ( ! is_array( $row ) ) {
		return 'mail:' . strtolower( trim( (string) $row ) ) . '|';
	}
	if ( '' !== (string) ( $row['id'] ?? '' ) ) {
		return 'id:' . $row['id'];
	}
	return 'mail:' . strtolower( trim( (string) ( $row['email'] ?? '' ) ) ) . '|' . trim( (string) ( $row['date'] ?? '' ) );
}

/** Quita de la copia congelada los registros que ya no están en la lista vigente. */
function bsc_leads_scrub_backup( string $option, array $rows ): bool {
	$copy = get_option( $option, array() );
	if ( ! is_array( $copy ) ) {
		return true;
	}
	$current = array_count_values( array_map( 'bsc_leads_row_key', $rows ) );
	$copied  = array_count_values( array_map( 'bsc_leads_row_key', $copy ) );
	// Si hay menos registros iguales que en la copia, no se sabe cuál se borró: salen todos.
	$clean = array_values(
		array_filter(
			$copy,
			static function ( $row ) use ( $current, $copied ): bool {
				$key = bsc_leads_row_key( $row );
				return $copied[ $key ] <= ( $current[ $key ] ?? 0 );
			}
		)
	);
	return count( $clean ) === count( $copy ) || bsc_leads_save_option( $option, $clean );
}

function bsc_leads_set_backend( string $option, string $backend ): bool {
	$backends = get_option( 'bsc_form_lead_backends', array() );
	$backends = is_array( $backends ) ? $backends : array();
	$backends[ $option ] = $backend;
	update_option( 'bsc_form_lead_backends', $backends, false );
	return ( 'table' === $backend ) === bsc_leads_use_table( $option );
}

function bsc_leads_create_table(): bool {
	global $wpdb;
	$table = bsc_lead_table();
	$wpdb->query(
		"CREATE TABLE IF NOT EXISTS {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			store varchar(64) NOT NULL,
			payload longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY store (store)
		) ENGINE=InnoDB " . $wpdb->get_charset_collate()
	);
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Copia la opción a la tabla, la verifica y solo entonces cambia el origen. Repetirla no hace nada;
 * si se interrumpe, la opción sigue siendo el origen y la siguiente ejecución empieza de cero.
 *
 * @return array{changed:bool,rows:int}|WP_Error
 */
function bsc_leads_migrate( string $option ) {
	if ( ! in_array( $option, bsc_lead_stores(), true ) ) {
		return new WP_Error( 'bsc_leads_store', 'Lista desconocida.' );
	}
	if ( ! bsc_form_data_lock() ) {
		return new WP_Error( 'bsc_leads_busy', 'Hay una actualización en curso. Intenta nuevamente.' );
	}
	try {
		if ( bsc_leads_use_table( $option ) ) {
			return array( 'changed' => false, 'rows' => count( bsc_leads_rows( $option ) ) );
		}
		$rows = get_option( $option, array() );
		if ( ! is_array( $rows ) ) {
			return new WP_Error( 'bsc_leads_source', 'La opción de origen no es una lista; no se modificó.' );
		}
		$rows = array_values( $rows );
		if ( ! bsc_leads_create_table() ) {
			return new WP_Error( 'bsc_leads_table', 'No se pudo crear la tabla.' );
		}
		$copied = BSC_DB_Lock::transaction( static function () use ( $option, $rows ) {
			global $wpdb;
			$error = new WP_Error( 'bsc_leads_copy', 'La copia no coincide con el origen; no se cambió nada.' );
			if ( false === $wpdb->delete( bsc_lead_table(), array( 'store' => $option ) ) ) {
				return $error;
			}
			foreach ( $rows as $row ) {
				$payload = bsc_leads_encode( $row );
				if ( null === $payload || false === $wpdb->insert( bsc_lead_table(), array( 'store' => $option, 'payload' => $payload ) ) ) {
					return $error;
				}
			}
			$stored = bsc_leads_table_rows( $option );
			if ( null === $stored || array_map( static fn( $row ) => json_decode( (string) $row->payload, true ), $stored ) !== $rows ) {
				return $error;
			}
			return true;
		} );
		if ( true !== $copied ) {
			return $copied;
		}
		if ( ! bsc_leads_set_backend( $option, 'table' ) ) {
			return new WP_Error( 'bsc_leads_state', 'No se pudo activar la tabla.' );
		}
		return array( 'changed' => true, 'rows' => count( $rows ) );
	} finally {
		BSC_DB_Lock::release( 'form-data' );
	}
}

/**
 * Devuelve a la opción lo que hay en la tabla (incluidas las altas posteriores a la migración).
 * Con más filas que el tope antiguo se niega: el código de opciones las recortaría al siguiente alta.
 *
 * @return array{changed:bool,rows:int}|WP_Error
 */
function bsc_leads_rollback( string $option, bool $force = false ) {
	if ( ! in_array( $option, bsc_lead_stores(), true ) ) {
		return new WP_Error( 'bsc_leads_store', 'Lista desconocida.' );
	}
	if ( ! bsc_form_data_lock() ) {
		return new WP_Error( 'bsc_leads_busy', 'Hay una actualización en curso. Intenta nuevamente.' );
	}
	try {
		if ( ! bsc_leads_use_table( $option ) ) {
			return array( 'changed' => false, 'rows' => count( bsc_leads_rows( $option ) ) );
		}
		$rows = bsc_leads_rows( $option );
		if ( bsc_leads_read_failed( $option ) ) {
			return new WP_Error( 'bsc_leads_read', 'No se pudo leer la tabla; no se cambió nada.' );
		}
		if ( ! $force && count( $rows ) > BSC_LEAD_OPTION_CAP ) {
			return new WP_Error( 'bsc_leads_over_cap', 'La lista supera el tope de la opción. Exporta el CSV antes y usa --force.' );
		}
		if ( ! bsc_leads_save_option( $option, $rows ) || ! bsc_leads_set_backend( $option, 'option' ) ) {
			return new WP_Error( 'bsc_leads_state', 'No se pudo restaurar la opción; la tabla sigue activa.' );
		}
		// Sin copia residual en la tabla: los borrados posteriores solo tocan la opción.
		global $wpdb;
		$wpdb->delete( bsc_lead_table(), array( 'store' => $option ) );
		return array( 'changed' => true, 'rows' => count( $rows ) );
	} finally {
		BSC_DB_Lock::release( 'form-data' );
	}
}

/** Solo cuentas y estado; nunca imprime datos de personas. */
function bsc_leads_command( array $args, array $assoc = array() ): void {
	$action = (string) ( $args[0] ?? '' );
	$option = bsc_lead_stores()[ $args[1] ?? '' ] ?? '';
	if ( '' === $option || ! in_array( $action, array( 'status', 'migrate', 'rollback' ), true ) ) {
		WP_CLI::error( 'Uso: wp bsc leads <status|migrate|rollback> <newsletter|creators> [--force]' );
	}
	if ( 'status' === $action ) {
		WP_CLI::log( sprintf( 'Origen: %s. Registros: %d.', bsc_leads_use_table( $option ) ? 'tabla' : 'opción', count( bsc_leads_rows( $option ) ) ) );
		return;
	}
	$result = 'migrate' === $action ? bsc_leads_migrate( $option ) : bsc_leads_rollback( $option, ! empty( $assoc['force'] ) );
	if ( is_wp_error( $result ) ) {
		WP_CLI::error( $result->get_error_message() );
	}
	WP_CLI::success( sprintf( '%s Registros: %d.', $result['changed'] ? 'Hecho.' : 'Sin cambios.', $result['rows'] ) );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'bsc leads', 'bsc_leads_command' );
}

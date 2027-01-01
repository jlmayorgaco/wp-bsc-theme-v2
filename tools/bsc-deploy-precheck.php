<?php
/**
 * Prevalidación de solo lectura de un lote antes de publicarlo (VEN-12, #143).
 *
 * No carga WordPress, no ejecuta Git ni otros procesos, no escribe archivos y no abre red.
 * Comprueba lo que se puede leer en disco y que lo declarado esté completo. No demuestra
 * que una copia de seguridad se pueda restaurar ni que el listado del lote esté completo.
 *
 * Uso: php bsc-deploy-precheck.php --repo=DIR --manifest=LOTE.json --published=SHA
 * Salida: 0 sin fallos, 1 bloqueado, 2 uso incorrecto o entrada ilegible.
 *
 * @package BSC2
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- CLI independiente, sin WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Admite solo rutas del sistema de archivos local: sin envoltorios (http:, data:, phar:) ni rutas de red.
 *
 * @param string $path Ruta recibida.
 * @return bool
 */
function bsc_precheck_is_local_path( string $path ): bool {
	return '' !== $path
		&& ! preg_match( '/^[a-z][a-z0-9+.-]+:/i', $path )
		&& ! preg_match( '~^[\\\\/]{2}~', $path );
}

/**
 * Ruta relativa que no puede salir de su carpeta ni entrar en los metadatos de Git.
 *
 * @param mixed $path Ruta declarada en el manifiesto.
 * @return bool
 */
function bsc_precheck_is_relative_path( $path ): bool {
	return is_string( $path )
		&& (bool) preg_match( '~^[^/\\\\:\x00-\x1f]+(/[^/\\\\:\x00-\x1f]+)*$~D', $path )
		&& ! preg_match( '~(^|/)(\.{1,2}|\.git)(/|$)~i', $path );
}

/**
 * Identificador de Git completo en minúsculas.
 *
 * @param mixed $value Valor a comprobar.
 * @return bool
 */
function bsc_precheck_is_sha( $value ): bool {
	return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{40}$/D', $value );
}

/**
 * Texto declarado. Los marcadores «PENDIENTE» de la plantilla cuentan como vacíos.
 *
 * @param mixed $value Valor a comprobar.
 * @return bool
 */
function bsc_precheck_is_text( $value ): bool {
	return is_string( $value ) && '' !== trim( $value ) && 0 !== stripos( trim( $value ), 'PENDIENTE' );
}

/**
 * Fecha AAAA-MM-DD existente y no posterior al día de la revisión.
 *
 * @param mixed  $value Valor a comprobar.
 * @param string $today Día de la revisión.
 * @return bool
 */
function bsc_precheck_is_past_date( $value, string $today ): bool {
	return is_string( $value )
		&& 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts )
		&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
		&& $value <= $today;
}

/**
 * Lee un archivo local o devuelve null.
 *
 * @param string $path Ruta local.
 * @return string|null
 */
function bsc_precheck_read( string $path ): ?string {
	if ( ! bsc_precheck_is_local_path( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
		return null;
	}
	$content = file_get_contents( $path );

	return false === $content ? null : $content;
}

/**
 * Resuelve el HEAD de un clon o worktree leyendo sus metadatos, sin ejecutar Git.
 *
 * @param string $repo Carpeta del candidato.
 * @return string SHA o cadena vacía si no se puede determinar.
 */
function bsc_precheck_read_head( string $repo ): string {
	$absolute = static function ( string $path, string $base ): string {
		return preg_match( '~^([A-Za-z]:)?[\\\\/]~', $path ) ? $path : $base . '/' . $path;
	};
	$git_dir  = $repo . '/.git';
	$pointer  = bsc_precheck_read( $git_dir );
	if ( null !== $pointer ) {
		if ( 0 !== strpos( $pointer, 'gitdir: ' ) ) {
			return '';
		}
		$git_dir = $absolute( trim( substr( $pointer, 8 ) ), $repo );
	}

	$head = trim( (string) bsc_precheck_read( $git_dir . '/HEAD' ) );
	if ( bsc_precheck_is_sha( $head ) ) {
		return $head;
	}
	if ( ! preg_match( '~^ref: (refs/[A-Za-z0-9._/-]+)$~D', $head, $match ) || false !== strpos( $match[1], '..' ) ) {
		return '';
	}

	$common     = bsc_precheck_read( $git_dir . '/commondir' );
	$common_dir = null === $common ? $git_dir : $absolute( trim( $common ), $git_dir );
	$loose      = bsc_precheck_read( $common_dir . '/' . $match[1] );
	if ( null !== $loose ) {
		return bsc_precheck_is_sha( trim( $loose ) ) ? trim( $loose ) : '';
	}
	$packed = (string) bsc_precheck_read( $common_dir . '/packed-refs' );

	return preg_match( '~^([0-9a-f]{40}) ' . preg_quote( $match[1], '~' ) . '\r?$~m', $packed, $found ) ? $found[1] : '';
}

/**
 * Evalúa el lote. Los mensajes no repiten valores libres del manifiesto.
 *
 * @param array  $manifest     Manifiesto ya decodificado.
 * @param string $repo         Carpeta del candidato.
 * @param string $manifest_dir Carpeta del manifiesto, base de la evidencia.
 * @param string $published    SHA que sirve hoy producción, leído por quien publica.
 * @param string $today        Día de la revisión.
 * @return array<int, array{ok: bool, check: string, message: string}>
 */
function bsc_precheck_run( array $manifest, string $repo, string $manifest_dir, string $published, string $today ): array {
	$results = array();
	$check   = static function ( bool $ok, string $name, string $message ) use ( &$results ): void {
		$results[] = array(
			'ok'      => $ok,
			'check'   => $name,
			'message' => $message,
		);
	};

	$candidate = $manifest['candidate_sha'] ?? null;
	$previous  = $manifest['previous_sha'] ?? null;
	$check( bsc_precheck_is_text( $manifest['lot'] ?? null ), 'lot', 'Lote identificado.' );
	$check(
		bsc_precheck_is_sha( $candidate ) && bsc_precheck_is_sha( $previous ) && $candidate !== $previous,
		'shas',
		'SHA candidato y anterior completos y distintos.'
	);

	$head = bsc_precheck_read_head( $repo );
	$check( '' !== $head && $head === $candidate, 'head', 'El HEAD del candidato coincide con el SHA aprobado. HEAD leído: ' . ( '' === $head ? 'ilegible' : $head ) . '.' );
	$check( bsc_precheck_is_sha( $published ) && $published === $previous, 'published', 'Producción sirve el SHA anterior sobre el que se preparó la reversión.' );

	$files = $manifest['files'] ?? null;
	$root  = realpath( $repo );
	if ( ! is_array( $files ) || array() === $files || false === $root ) {
		$check( false, 'files', 'Falta el listado de archivos del lote o la carpeta del candidato.' );
	} else {
		$seen = array();
		foreach ( array_values( $files ) as $index => $file ) {
			$path = is_array( $file ) ? ( $file['path'] ?? null ) : null;
			if ( ! bsc_precheck_is_relative_path( $path ) || isset( $seen[ $path ] ) || ! array_key_exists( 'blob', $file ) ) {
				$check( false, 'files', 'Entrada ' . ( $index + 1 ) . ' inválida o repetida.' );
				continue;
			}
			$seen[ $path ] = true;
			$full          = $root . '/' . $path;

			if ( null === $file['blob'] ) {
				$check( ! file_exists( $full ) && ! is_link( $full ), 'files', 'Retirado: ' . $path );
				continue;
			}
			$real    = realpath( $full );
			$inside  = false !== $real && ! is_link( $full ) && 0 === strpos( $real, $root . DIRECTORY_SEPARATOR );
			$content = $inside ? bsc_precheck_read( $real ) : null;
			$check(
				null !== $content && sha1( 'blob ' . strlen( $content ) . "\0" . $content ) === $file['blob'],
				'files',
				'Contenido aprobado: ' . $path
			);
		}
	}

	foreach ( array( 'files', 'database' ) as $kind ) {
		$backup = $manifest['backups'][ $kind ] ?? array();
		$check(
			is_array( $backup )
				&& bsc_precheck_is_text( $backup['reference'] ?? null )
				&& bsc_precheck_is_past_date( $backup['verified_on'] ?? null, $today ),
			'backups',
			'Copia declarada y verificada: ' . $kind . '.'
		);
	}

	$rollback = $manifest['code_rollback'] ?? array();
	$rollback = is_array( $rollback ) ? $rollback : array();
	$check(
		bsc_precheck_is_sha( $previous ) && ( $rollback['sha'] ?? null ) === $previous && bsc_precheck_is_text( $rollback['method'] ?? null ),
		'rollback',
		'Reversión de código escrita hacia el SHA anterior.'
	);
	$evidence = $rollback['evidence'] ?? null;
	$record   = bsc_precheck_is_relative_path( $evidence ) ? bsc_precheck_read( $manifest_dir . '/' . $evidence ) : null;
	$check(
		bsc_precheck_is_past_date( $rollback['rehearsed_on'] ?? null, $today )
			&& null !== $record
			&& bsc_precheck_is_sha( $candidate )
			&& false !== strpos( $record, $candidate ),
		'rollback',
		'Ensayo de reversión fechado y con evidencia de este mismo candidato.'
	);

	// La clave es obligatoria: un lote sin cambios de datos lo declara con una lista vacía.
	$changes = $manifest['data_changes'] ?? null;
	if ( ! is_array( $changes ) ) {
		$check( false, 'data', 'Falta declarar los cambios de datos.' );
	} elseif ( array() === $changes ) {
		$check( true, 'data', 'El lote declara que no cambia datos.' );
	} else {
		$ids = array();
		foreach ( array_values( $changes ) as $index => $change ) {
			$change   = is_array( $change ) ? $change : array();
			$id       = $change['id'] ?? null;
			$valid_id = is_string( $id ) && preg_match( '/^[a-z0-9-]{1,40}$/D', $id ) && ! isset( $ids[ $id ] );
			if ( $valid_id ) {
				$ids[ $id ] = true;
			}
			$check(
				$valid_id
					&& bsc_precheck_is_text( $change['change'] ?? null )
					&& bsc_precheck_is_text( $change['current_value_saved'] ?? null )
					&& bsc_precheck_is_text( $change['rollback'] ?? null ),
				'data',
				'Valor actual guardado y reversión escrita: ' . ( $valid_id ? $id : 'entrada ' . ( $index + 1 ) ) . '.'
			);
		}
	}

	return $results;
}

/**
 * Punto de entrada de la línea de comandos.
 *
 * @param array $arguments Argumentos sin el nombre del script.
 * @return int Código de salida.
 */
function bsc_precheck_main( array $arguments ): int {
	$options = array();
	foreach ( $arguments as $argument ) {
		if ( ! preg_match( '/^--(repo|manifest|published)=(.+)$/D', $argument, $match ) || isset( $options[ $match[1] ] ) ) {
			$options = array();
			break;
		}
		$options[ $match[1] ] = $match[2];
	}
	if ( 3 !== count( $options ) || ! bsc_precheck_is_local_path( $options['repo'] ) || ! is_dir( $options['repo'] ) ) {
		fwrite( STDOUT, 'Uso: php bsc-deploy-precheck.php --repo=DIR --manifest=LOTE.json --published=SHA' . PHP_EOL );
		return 2;
	}

	$manifest = json_decode( (string) bsc_precheck_read( $options['manifest'] ), true );
	if ( ! is_array( $manifest ) ) {
		fwrite( STDOUT, 'No se pudo leer el manifiesto local como JSON.' . PHP_EOL );
		return 2;
	}

	$results  = bsc_precheck_run( $manifest, $options['repo'], dirname( $options['manifest'] ), $options['published'], gmdate( 'Y-m-d' ) );
	$failures = 0;
	foreach ( $results as $result ) {
		$failures += $result['ok'] ? 0 : 1;
		fwrite( STDOUT, ( $result['ok'] ? 'OK    ' : 'FALLA ' ) . $result['check'] . ': ' . $result['message'] . PHP_EOL );
	}
	fwrite(
		STDOUT,
		( $failures ? 'RESULTADO: BLOQUEADO (' . $failures . ' fallos).' : 'RESULTADO: sin fallos en lo comprobado. No publica ni sustituye la revisión.' ) . PHP_EOL
	);

	return $failures ? 1 : 0;
}

// Las pruebas definen la constante para cargar las funciones. Sin ella siempre se evalúa.
if ( ! defined( 'BSC_PRECHECK_LIBRARY' ) ) {
	exit( bsc_precheck_main( array_slice( $GLOBALS['argv'], 1 ) ) );
}

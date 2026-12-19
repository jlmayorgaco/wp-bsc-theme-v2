<?php
/**
 * Lectura segura de archivos descriptores del módulo.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure;

use InvalidArgumentException;

/**
 * Lista y carga los archivos `routes/`, `screens/` y `migrations/`.
 *
 * Un descriptor solo hace `return array( ... );`. No debe declarar funciones,
 * clases ni constantes: el resultado se memoriza por ruta y contenido, así una
 * segunda lectura en la misma petición no vuelve a incluir el archivo y no
 * produce un error fatal por redeclaración. La salida que imprima se descarta.
 * El listado no usa glob: una raíz con `[ ] * ?` se trata como texto literal.
 */
final class DescriptorFiles {
	/**
	 * Resultado de cada archivo ya incluido.
	 *
	 * @var array<string,mixed>
	 */
	private static array $memo = array();

	/**
	 * Nombres de los archivos .php de una carpeta, en orden alfabético.
	 *
	 * @param string $root Raíz del módulo.
	 * @param string $folder Carpeta dentro del módulo.
	 * @return list<string>
	 */
	public static function names( string $root, string $folder ): array {
		$dir = $root . '/' . $folder;
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$entries = scandir( $dir );
		if ( false === $entries ) {
			return array();
		}
		$names = array();
		foreach ( $entries as $entry ) {
			if ( str_ends_with( $entry, '.php' ) && ! is_dir( $dir . '/' . $entry ) ) {
				$names[] = $entry;
			}
		}
		sort( $names, SORT_STRING );
		return $names;
	}

	/**
	 * Incluye un descriptor sin salir de su carpeta y devuelve lo que retorna.
	 *
	 * @param string $root Raíz del módulo.
	 * @param string $folder Carpeta del descriptor.
	 * @param string $name Nombre del archivo.
	 * @return mixed
	 * @throws InvalidArgumentException Si es un enlace o resuelve fuera de su carpeta.
	 */
	public static function load( string $root, string $folder, string $name ): mixed {
		$file = $root . '/' . $folder . '/' . $name;
		$base = realpath( $root . '/' . $folder );
		$real = realpath( $file );
		if ( is_link( $file ) || false === $base || false === $real || ! is_file( $real )
			|| ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			throw new InvalidArgumentException( 'enlace simbólico o archivo fuera de su carpeta' );
		}
		$digest = hash_file( 'sha256', $real );
		if ( false === $digest ) {
			throw new InvalidArgumentException( 'archivo ilegible' );
		}
		$key = $real . '|' . $digest;
		if ( ! array_key_exists( $key, self::$memo ) ) {
			ob_start();
			try {
				self::$memo[ $key ] = ( static fn(): mixed => require $real )();
			} finally {
				ob_end_clean();
			}
		}
		return self::$memo[ $key ];
	}
}

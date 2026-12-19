<?php
/**
 * Register the chat module with WordPress.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat;

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( __NAMESPACE__ . '\\autoload' ) ) {
	/**
	 * Carga las clases del módulo desde src/ según su espacio de nombres.
	 *
	 * Solo resuelve nombres BSC\Chat\... formados por letras, números y guion bajo,
	 * y solo archivos que existen dentro de src/. Cualquier otra clase la ignora.
	 *
	 * @param string $class Nombre completo de la clase.
	 */
	function autoload( string $class ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( ! str_starts_with( $class, $prefix ) || 1 !== preg_match( '/^[A-Za-z0-9_]+(?:\\\\[A-Za-z0-9_]+)*$/D', substr( $class, strlen( $prefix ) ) ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) && ! is_link( $file ) ) {
			require_once $file;
		}
	}

	spl_autoload_register( __NAMESPACE__ . '\\autoload' );
}

require_once __DIR__ . '/src/Module.php';
require_once __DIR__ . '/src/Infrastructure/Security/Secrets.php';

Module::register();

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

// OPS12: comando `wp bsc-chat`, aviso de migración y prueba de salud. Se registran aunque el módulo esté apagado
// (instalar precede a encender) y solo bajo WP-CLI o en el administrador: la petición pública no los ve.
// Un despliegue parcial (falta el archivo) no puede tumbar la tienda: se omite sin ruido.
if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'is_admin' ) && is_admin() ) ) {
	try {
		\BSC\Chat\Admin\InstallCommand::register();
	} catch ( \Throwable $error ) {
		unset( $error );
	}
}

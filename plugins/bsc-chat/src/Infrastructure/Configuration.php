<?php
/**
 * Lectura de la configuración del módulo desde el entorno del servidor y desde wp-config.php.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure;

/**
 * Banderas y ajustes `BSC_CHAT_*` con dos orígenes y una precedencia fija.
 *
 * Precedencia: 1) variable de entorno del proceso; 2) constante de PHP con el mismo nombre (por ejemplo en `wp-config.php`);
 * 3) el valor por omisión del llamador. Un origen vacío cuenta como ausente. Las claves y los tokens no pasan por aquí:
 * viven en `Secrets`, que aplica su propia lista cerrada.
 *
 * Una bandera acepta `1`/`true` y `0`/`false` (en constantes también los booleanos y los enteros 0 y 1). Cualquier otro valor
 * es inválido y la bandera queda apagada. Si el entorno y la constante están ambos definidos y dicen cosas distintas, hay
 * conflicto y la bandera también queda apagada: ante la duda gana lo seguro. El diagnóstico nunca devuelve valores,
 * solo nombre, origen y estado.
 */
final class Configuration {
	/** Banderas booleanas que reconoce el módulo. */
	public const FLAGS = array(
		'BSC_CHAT_ENABLED',
		'BSC_CHAT_SIMULATE',
		'BSC_CHAT_SUPERVISE',
		'BSC_CHAT_DEEPSEEK_ENABLED',
		'BSC_CHAT_VOICE_ENABLED',
		'BSC_CHAT_VISION_ENABLED',
		'BSC_CHAT_INSTAGRAM_VISION_ENABLED',
		'BSC_CHAT_WEB_VISION_ENABLED',
		'BSC_CHAT_META_ENABLED',
		'BSC_CHAT_WEB_ENABLED',
		'BSC_CHAT_CHECKOUT_LINK',
		'BSC_CHAT_SHOPPING_ASSISTANT',
		'BSC_CHAT_WHATSAPP_CHECKOUT',
		'BSC_CHAT_WHATSAPP_CONSUMER',
		'BSC_CHAT_WHATSAPP_IDENTITY',
		'BSC_CHAT_WHATSAPP_GUEST_PROFILE',
		'BSC_CHAT_POSTSALE',
		'BSC_CHAT_WORKSHOPS',
		'BSC_CHAT_LOYALTY',
		'BSC_CHAT_EXTENSIONS',
		'BSC_CHAT_CAMPAIGNS',
		'BSC_CHAT_ANALYTICS',
		'BSC_CHAT_SIMULATION_RUNS',
	);

	/**
	 * Valor de texto de un ajuste no secreto: entorno primero, constante después.
	 *
	 * @param string $name Nombre `BSC_CHAT_*` en mayúsculas.
	 * @return string|null Texto no vacío o null si ningún origen lo define.
	 */
	public static function value( string $name ): ?string {
		$env = self::from_env( $name );
		if ( null !== $env ) {
			return $env;
		}
		return self::from_constant( $name );
	}

	/**
	 * Resuelve una bandera booleana.
	 *
	 * @param string $name     Nombre `BSC_CHAT_*`.
	 * @param bool   $fallback Valor si ningún origen la define.
	 * @return array{value:bool,state:string,source:string} `state`: `on`, `off`, `default`, `invalid` o `conflict`.
	 *         `source`: `env`, `constant`, `both` o `default`. Con `invalid` o `conflict` el valor es siempre falso.
	 */
	public static function flag( string $name, bool $fallback = false ): array {
		$env      = self::from_env( $name );
		$constant = self::raw_constant( $name );
		if ( null === $env && null === $constant ) {
			return array(
				'value'  => $fallback,
				'state'  => 'default',
				'source' => 'default',
			);
		}
		$source = null !== $env && null !== $constant ? 'both' : ( null !== $env ? 'env' : 'constant' );
		$seen   = array();
		if ( null !== $env ) {
			$seen[] = self::parse( $env );
		}
		if ( null !== $constant ) {
			$seen[] = self::parse( $constant );
		}
		if ( in_array( null, $seen, true ) ) { // Estricto: false no es null.
			return array(
				'value'  => false,
				'state'  => 'invalid',
				'source' => $source,
			);
		}
		if ( count( array_unique( $seen ) ) > 1 ) {
			return array(
				'value'  => false,
				'state'  => 'conflict',
				'source' => $source,
			);
		}
		return array(
			'value'  => true === $seen[0],
			'state'  => true === $seen[0] ? 'on' : 'off',
			'source' => $source,
		);
	}

	/**
	 * Estado saneado de todas las banderas, sin valores.
	 *
	 * @return list<array{name:string,state:string,source:string}>
	 */
	public static function report(): array {
		$rows = array();
		foreach ( self::FLAGS as $name ) {
			$flag   = self::flag( $name, 'BSC_CHAT_SUPERVISE' === $name );
			$rows[] = array(
				'name'   => $name,
				'state'  => $flag['state'],
				'source' => $flag['source'],
			);
		}
		return $rows;
	}

	/**
	 * Nombres de banderas con valor inválido o en conflicto.
	 *
	 * @return list<string>
	 */
	public static function problems(): array {
		$names = array();
		foreach ( self::report() as $row ) {
			if ( in_array( $row['state'], array( 'invalid', 'conflict' ), true ) ) {
				$names[] = $row['name'];
			}
		}
		return $names;
	}

	/**
	 * Convierte un texto en booleano estricto.
	 *
	 * @param string $text Texto ya normalizado.
	 */
	private static function parse( string $text ): ?bool {
		return match ( $text ) {
			'1', 'true' => true,
			'0', 'false' => false,
			default => null,
		};
	}

	/**
	 * Variable de entorno no vacía del propio módulo.
	 *
	 * @param string $name Nombre.
	 */
	private static function from_env( string $name ): ?string {
		if ( 1 !== preg_match( '/^BSC_CHAT_[A-Z0-9_]{1,60}$/D', $name ) ) {
			return null;
		}
		$value = getenv( $name );
		return is_string( $value ) && '' !== trim( $value ) ? $value : null;
	}

	/**
	 * Constante definida como texto, booleano o entero, normalizada a texto.
	 *
	 * @param string $name Nombre.
	 */
	private static function raw_constant( string $name ): ?string {
		if ( 1 !== preg_match( '/^BSC_CHAT_[A-Z0-9_]{1,60}$/D', $name ) || ! defined( $name ) ) {
			return null;
		}
		$value = constant( $name );
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		return is_string( $value ) && '' !== trim( $value ) ? $value : null;
	}

	/**
	 * Alias de `raw_constant` para los ajustes de texto.
	 *
	 * @param string $name Nombre.
	 */
	private static function from_constant( string $name ): ?string {
		return self::raw_constant( $name );
	}
}

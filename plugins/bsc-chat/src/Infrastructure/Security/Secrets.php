<?php
/**
 * Read server-side credentials by approved identifier.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Restricts lookups to server-side settings known to the module.
 *
 * Orden de lectura: variable de entorno real del proceso, constante de PHP con el mismo nombre (útil en `wp-config.php`) y
 * archivo de entorno (`EnvFile`). La primera que tenga un valor no vacío gana; las dos primeras son del servidor y la
 * pantalla de proveedores no las puede cambiar. El archivo se lee una sola vez por petición.
 */
final class Secrets {
	private const SETTINGS = array(
		'deepseek'    => 'BSC_CHAT_DEEPSEEK_KEY',
		'openai'      => 'BSC_CHAT_OPENAI_KEY',
		'anthropic'   => 'BSC_CHAT_ANTHROPIC_KEY',
		'gemini'      => 'BSC_CHAT_GEMINI_KEY',
		'meta_token'  => 'BSC_CHAT_META_TOKEN',
		'meta_app'    => 'BSC_CHAT_META_APP_SECRET',
		'meta_verify' => 'BSC_CHAT_META_VERIFY_TOKEN',
		// CAN02: Instagram Login tiene token, secreto de app y reto propios. Si falta uno, Instagram queda desconectado.
		'meta_ig_token'  => 'BSC_CHAT_META_IG_TOKEN',
		'meta_ig_app'    => 'BSC_CHAT_META_IG_APP_SECRET',
		'meta_ig_verify' => 'BSC_CHAT_META_IG_VERIFY_TOKEN',
		'encryption'  => 'BSC_CHAT_ENCRYPTION_KEY',
		'transcriber' => 'BSC_CHAT_TRANSCRIBER_KEY',
	);

	/**
	 * Contenido del archivo de entorno ya leído en esta petición.
	 *
	 * @var array<string,array{value:string,updated_at:?string}>|null
	 */
	private static ?array $file = null;

	/**
	 * Archivo ya localizado en esta petición: `false` si no hay ubicación válida.
	 *
	 * @var EnvFile|false|null
	 */
	private static EnvFile|false|null $handle = null;

	/**
	 * Firma (fecha de modificación y tamaño) del archivo cuando se leyó; cambia si otro proceso lo escribe.
	 *
	 * @var string|null
	 */
	private static ?string $signature = null;

	/**
	 * Verdadero si el archivo existe pero no se pudo leer: es «no disponible», no «sin claves».
	 *
	 * @var bool
	 */
	private static bool $broken = false;

	/**
	 * Read a secret without accepting an environment variable name from callers.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 */
	public static function get( string $identifier ): ?string {
		return self::resolve( $identifier )['value'] ?? null;
	}

	/**
	 * Resolve the label safe for diagnostics.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 */
	public static function setting_name( string $identifier ): ?string {
		return self::SETTINGS[ $identifier ] ?? null;
	}

	/**
	 * Identificadores de la lista cerrada.
	 *
	 * @return list<string>
	 */
	public static function identifiers(): array {
		return array_keys( self::SETTINGS );
	}

	/**
	 * Estado de una clave sin su valor.
	 *
	 * `last4` solo sale si la clave tiene 12 caracteres o más: de una más corta, cuatro caracteres serían demasiada parte.
	 * `usable` dice si la clave de cifrado tiene la forma que el módulo exige; en las demás es siempre verdadero.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 * @return array{name:string,configured:bool,source:string,last4:?string,updated_at:?string,usable:bool}
	 */
	public static function status( string $identifier ): array {
		$found = self::resolve( $identifier );
		$name  = self::setting_name( $identifier ) ?? '';
		if ( null === $found ) {
			return array(
				'name'       => $name,
				'configured' => false,
				'source'     => 'none',
				'last4'      => null,
				'updated_at' => null,
				'usable'     => 'encryption' !== $identifier,
			);
		}
		$value = $found['value'];
		return array(
			'name'       => $name,
			'configured' => true,
			'source'     => $found['source'],
			'last4'      => 'encryption' !== $identifier && strlen( $value ) >= 12 ? substr( $value, -4 ) : null,
			'updated_at' => $found['updated_at'],
			'usable'     => 'encryption' !== $identifier || self::master_key( $value ),
		);
	}

	/**
	 * Dónde está el archivo de entorno y si se puede escribir.
	 *
	 * @return array{path:?string,reason:?string,writable:bool} `reason` explica por qué no se puede escribir:
	 *         `no_location`, `invalid_path`, `inside_web_root`, `default_inside_web_root`, `directory_missing`,
	 *         `unreadable` (existe pero no se puede leer, o pesa más de 64 KiB) o `not_writable`.
	 */
	public static function location(): array {
		$found = EnvFile::locate( array_values( self::SETTINGS ) );
		if ( null === $found['file'] ) {
			return array(
				'path'     => $found['path'],
				'reason'   => $found['reason'],
				'writable' => false,
			);
		}
		self::entries();
		if ( self::$broken ) {
			return array(
				'path'     => $found['path'],
				'reason'   => 'unreadable',
				'writable' => false,
			);
		}
		$writable = $found['file']->writable();
		return array(
			'path'     => $found['path'],
			'reason'   => $writable ? null : 'not_writable',
			'writable' => $writable,
		);
	}

	/**
	 * Guarda o borra una clave en el archivo de entorno.
	 *
	 * @param string            $identifier  Internal key in the allowlist.
	 * @param string|null       $value       Valor nuevo; nulo borra la clave.
	 * @param bool              $create_only Solo escribe si la clave no existe todavía (la comprobación ocurre bajo el cerrojo).
	 * @param Closure|null      $before      Closure():void que corre con el cerrojo tomado, solo si habrá cambio.
	 * @param DateTimeImmutable $at     Instante del cambio.
	 * @return bool Verdadero si el archivo cambió.
	 * @throws InvalidArgumentException Si el identificador o el valor no son admitidos.
	 * @throws RuntimeException Si el archivo no se puede usar.
	 */
	public static function store( string $identifier, #[SensitiveParameter] ?string $value, bool $create_only, ?Closure $before, DateTimeImmutable $at ): bool {
		$name = self::setting_name( $identifier );
		if ( null === $name || ( null !== $value && ! EnvFile::valid_value( $value ) ) ) {
			throw new InvalidArgumentException( 'invalid_secret' );
		}
		$found = EnvFile::locate( array_values( self::SETTINGS ) );
		if ( null === $found['file'] ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		try {
			return $found['file']->update(
				static function ( array $current ) use ( $name, $value, $create_only ): ?array {
					if ( $create_only && isset( $current[ $name ] ) ) {
						return null;
					}
					if ( null === $value ) {
						unset( $current[ $name ] );
					} else {
						$current[ $name ] = $value;
					}
					return $current;
				},
				$at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				$before
			);
		} finally {
			self::reset();
		}
	}

	/** Olvida el archivo leído: la siguiente consulta lo vuelve a leer. */
	public static function reset(): void {
		self::$file      = null;
		self::$handle    = null;
		self::$signature = null;
		self::$broken    = false;
	}

	/** Verdadero si el archivo de entorno existe y no se puede leer. */
	public static function unreadable(): bool {
		self::entries();
		return self::$broken;
	}

	/**
	 * Huella de una clave de cifrado para reconocer la de esta instalación sin guardar la clave.
	 *
	 * @param string $master Clave en base64.
	 */
	public static function witness( #[SensitiveParameter] string $master ): string {
		return hash_hmac( 'sha256', 'bsc-chat/key-witness/v1', $master );
	}

	/**
	 * Primera fuente con un valor no vacío.
	 *
	 * @param string $identifier Internal key in the allowlist.
	 * @return array{value:string,source:string,updated_at:?string}|null
	 */
	private static function resolve( string $identifier ): ?array {
		$name = self::setting_name( $identifier );
		if ( null === $name ) {
			return null;
		}
		$value = getenv( $name );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return array(
				'value'      => $value,
				'source'     => 'env',
				'updated_at' => null,
			);
		}
		if ( defined( $name ) ) {
			$value = constant( $name );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return array(
					'value'      => $value,
					'source'     => 'constant',
					'updated_at' => null,
				);
			}
		}
		$entry = self::entries()[ $name ] ?? null;
		return null === $entry ? null : array(
			'value'      => $entry['value'],
			'source'     => 'file',
			'updated_at' => $entry['updated_at'],
		);
	}

	/**
	 * Archivo de entorno, leído una vez por petición y de nuevo si cambia su fecha o su tamaño.
	 *
	 * Un archivo que existe pero no se puede leer deja `$broken` y ninguna clave: quien llama debe tratarlo como «no
	 * disponible». Un archivo ausente es simplemente un archivo sin claves.
	 *
	 * @return array<string,array{value:string,updated_at:?string}>
	 */
	private static function entries(): array {
		if ( null === self::$handle ) {
			$found        = EnvFile::locate( array_values( self::SETTINGS ) );
			self::$handle = $found['file'] ?? false;
		}
		if ( false === self::$handle ) {
			self::$file   = array();
			self::$broken = false;
			return self::$file;
		}
		$signature = self::$handle->signature();
		if ( null === self::$file || $signature !== self::$signature ) {
			self::$signature = $signature;
			self::$broken    = false;
			try {
				self::$file = self::$handle->read();
			} catch ( Throwable ) {
				self::$file   = array();
				self::$broken = true;
			}
		}
		return self::$file;
	}

	/**
	 * La clave de cifrado es base64 estricto con al menos 32 bytes, como exige el módulo.
	 *
	 * @param string $value Valor leído.
	 */
	private static function master_key( #[SensitiveParameter] string $value ): bool {
		$raw = base64_decode( $value, true );
		return false !== $raw && strlen( $raw ) >= 32;
	}
}

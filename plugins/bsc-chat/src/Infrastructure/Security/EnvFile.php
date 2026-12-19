<?php
/**
 * Archivo de entorno del servidor con las claves de los proveedores.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Lee y escribe `NOMBRE=valor` en un archivo privado fuera de la raíz web.
 *
 * Formato estricto. Cada clave ocupa una línea `NOMBRE=valor` con un nombre de la lista cerrada y un valor de 8 a 512
 * caracteres ASCII imprimibles, sin espacios, comillas, acento grave ni barra invertida. Solo el primer `=` separa: un `=`
 * dentro del valor (el relleno del base64) no es ambiguo. La fecha de cada cambio se guarda en una línea de comentario
 * `# @updated NOMBRE AAAA-MM-DDTHH:MM:SSZ`. Todo lo demás se ignora al leer: comentarios, nombres desconocidos, líneas con
 * espacios alrededor del igual y valores mal formados. Al escribir se reescribe el archivo completo en su forma canónica:
 * las líneas ajenas se pierden, porque el archivo es de este módulo.
 *
 * La ruta sale de la variable de entorno o la constante `BSC_CHAT_ENV_FILE`; por omisión es `bsc-chat.env` junto a la
 * carpeta de WordPress. Se rechaza si cae dentro de `ABSPATH`, de `WP_CONTENT_DIR` o de la raíz pública del servidor
 * (`DOCUMENT_ROOT`, cuando existe: WordPress puede estar en una subcarpeta y su carpeta madre ser pública), comparando rutas resueltas con
 * `realpath` (un enlace simbólico no la saca de ahí) y solo por segmentos completos (`/wp-evil` no está dentro de `/wp`).
 *
 * Escritura. Un cerrojo `flock` sobre `<archivo>.lock` serializa lectura-modificación-escritura entre procesos. El nuevo
 * contenido va a un temporal con permisos 0600 en la misma carpeta, se sincroniza y se renombra sobre el archivo: quien
 * lee ve el contenido anterior o el nuevo completo, nunca uno a medias. Los permisos 0600 son lo máximo que PHP puede
 * pedir en Windows, donde los controla la ACL de la carpeta.
 */
final class EnvFile {
	/** Tope de tamaño del archivo que se acepta leer. */
	private const MAX_BYTES = 65536;

	/** Espera máxima por el cerrojo, en microsegundos. */
	private const LOCK_WAIT = 10000000;

	/** Valor admitido: ASCII imprimible sin espacios, y sin comillas, acento grave ni barra invertida. */
	private const VALUE = '/^[\x21\x23-\x26\x28-\x5b\x5d-\x5f\x61-\x7e]{8,512}$/D';

	/** Cabecera del archivo. */
	private const HEADER = '# BSC Chat · claves de proveedores. Archivo privado del servidor: no lo subas al repositorio ni a copias públicas.';

	/**
	 * Nombres admitidos, en el orden en que se escriben.
	 *
	 * @var list<string>
	 */
	private array $names;

	/**
	 * Fija el archivo ya validado y los nombres admitidos.
	 *
	 * @param string       $path  Ruta absoluta validada por locate().
	 * @param array<mixed> $names Nombres admitidos.
	 */
	private function __construct( private string $path, array $names ) {
		$this->names = array_values( array_filter( $names, static fn( mixed $name ): bool => is_string( $name ) && 1 === preg_match( '/^[A-Z][A-Z0-9_]{2,63}$/D', $name ) ) );
	}

	/**
	 * Resuelve y valida la ruta del archivo.
	 *
	 * @param array<mixed> $names Nombres admitidos.
	 * @return array{file:?EnvFile,path:?string,reason:?string} `reason` es nulo si la ubicación es válida; si no,
	 *         `no_location`, `invalid_path`, `inside_web_root`, `default_inside_web_root` (la ruta por omisión cae en la raíz pública:
	 *         hay que definir `BSC_CHAT_ENV_FILE`) o `directory_missing`.
	 */
	public static function locate( array $names ): array {
		$given = getenv( 'BSC_CHAT_ENV_FILE' );
		if ( ! is_string( $given ) || '' === trim( $given ) ) {
			$given = defined( 'BSC_CHAT_ENV_FILE' ) && is_string( constant( 'BSC_CHAT_ENV_FILE' ) ) ? (string) constant( 'BSC_CHAT_ENV_FILE' ) : '';
		}
		$explicit = '' !== trim( $given );
		if ( ! $explicit ) {
			$base = defined( 'ABSPATH' ) && is_string( constant( 'ABSPATH' ) ) ? self::normalize( (string) constant( 'ABSPATH' ) ) : '';
			if ( '' === $base || '/' === $base ) {
				return array(
					'file'   => null,
					'path'   => null,
					'reason' => 'no_location',
				);
			}
			$given = dirname( $base ) . '/bsc-chat.env';
		}
		$path = self::normalize( $given );
		if ( strlen( $given ) > 1024 || str_contains( $given, "\0" ) || 1 !== preg_match( '#^(?:/|[A-Za-z]:/)#', $path ) || 1 !== preg_match( '/^[A-Za-z0-9._-]{1,100}$/D', basename( $path ) ) || in_array( basename( $path ), array( '.', '..' ), true ) ) {
			return array(
				'file'   => null,
				'path'   => $path,
				'reason' => 'invalid_path',
			);
		}
		$path  = self::collapse( $path );
		$dir   = dirname( $path );
		$real  = realpath( $dir );
		$roots   = array();
		$sources = array(
			defined( 'ABSPATH' ) && is_string( constant( 'ABSPATH' ) ) ? (string) constant( 'ABSPATH' ) : '',
			defined( 'WP_CONTENT_DIR' ) && is_string( constant( 'WP_CONTENT_DIR' ) ) ? (string) constant( 'WP_CONTENT_DIR' ) : '',
			isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? $_SERVER['DOCUMENT_ROOT'] : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Solo se compara una ruta, no se usa su contenido.
		);
		foreach ( $sources as $source ) {
			if ( '' === $source || str_contains( $source, "\0" ) ) {
				continue;
			}
			$normal = self::normalize( $source );
			if ( 1 !== preg_match( '#^(?:/|[A-Za-z]:/)#', $normal ) || '/' === $normal ) {
				continue;
			}
			$roots[] = self::collapse( $normal );
			$found   = realpath( $source );
			if ( false !== $found ) {
				$roots[] = self::normalize( $found );
			}
		}
		$candidates = array( $path, $dir );
		if ( false !== $real ) {
			$candidates[] = self::normalize( $real );
			$candidates[] = self::normalize( $real ) . '/' . basename( $path );
			$file_real    = realpath( $path );
			if ( false !== $file_real ) {
				$candidates[] = self::normalize( $file_real );
			}
		}
		foreach ( $candidates as $candidate ) {
			foreach ( $roots as $root ) {
				if ( self::inside( $candidate, $root ) ) {
					return array(
						'file'   => null,
						'path'   => $path,
						'reason' => $explicit ? 'inside_web_root' : 'default_inside_web_root',
					);
				}
			}
		}
		if ( false === $real || ! is_dir( $real ) ) {
			return array(
				'file'   => null,
				'path'   => $path,
				'reason' => 'directory_missing',
			);
		}
		$resolved = self::normalize( $real ) . '/' . basename( $path );
		if ( is_link( $resolved ) ) {
			return array(
				'file'   => null,
				'path'   => $path,
				'reason' => 'invalid_path',
			);
		}
		return array(
			'file'   => new self( $resolved, $names ),
			'path'   => $path,
			'reason' => null,
		);
	}

	/**
	 * Comprueba la forma de un valor sin escribirlo.
	 *
	 * @param string $value Valor.
	 */
	public static function valid_value( #[SensitiveParameter] string $value ): bool {
		return 1 === preg_match( self::VALUE, $value );
	}

	/** Ruta resuelta del archivo. */
	public function path(): string {
		return $this->path;
	}

	/**
	 * Lee las claves del archivo de forma estricta.
	 *
	 * Un archivo ausente no tiene claves. Uno que existe pero no se puede leer (permisos, una carpeta en su lugar, un
	 * enlace, más de 64 KiB) lanza: tratarlo como vacío haría que el siguiente guardado lo reescribiera y perdiera lo que
	 * tenía.
	 *
	 * @return array<string,array{value:string,updated_at:?string}> Por nombre.
	 * @throws RuntimeException `env_file_unavailable` si existe y no se puede leer.
	 */
	public function read(): array {
		clearstatcache( true, $this->path );
		if ( ! file_exists( $this->path ) && ! is_link( $this->path ) ) {
			return array();
		}
		if ( is_link( $this->path ) || ! is_file( $this->path ) ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		$size = filesize( $this->path );
		if ( false === $size || $size > self::MAX_BYTES ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		$raw = @file_get_contents( $this->path, false, null, 0, self::MAX_BYTES + 1 );
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		return $this->parse( $raw );
	}

	/** Fecha de modificación y tamaño, o `none` si no existe: cambian cuando otro proceso escribe el archivo. */
	public function signature(): string {
		clearstatcache( true, $this->path );
		if ( ! file_exists( $this->path ) ) {
			return 'none';
		}
		$mtime = @filemtime( $this->path );
		$size  = @filesize( $this->path );
		return ( false === $mtime ? '?' : (string) $mtime ) . '/' . ( false === $size ? '?' : (string) $size ) . ( is_file( $this->path ) ? '' : '/odd' );
	}

	/**
	 * Si el archivo y su carpeta aceptan una escritura.
	 *
	 * Un archivo de solo lectura cuenta como no escribible aunque la carpeta lo sea: el renombrado lo reemplazaría, pero
	 * quien lo marcó así lo hizo a propósito.
	 */
	public function writable(): bool {
		$dir = dirname( $this->path );
		if ( ! is_dir( $dir ) || ! is_writable( $dir ) ) {
			return false;
		}
		return ! file_exists( $this->path ) || ( is_file( $this->path ) && is_writable( $this->path ) );
	}

	/**
	 * Cambia las claves bajo el cerrojo del archivo.
	 *
	 * `$mutate` recibe `nombre => valor` y devuelve el mapa nuevo, o nulo si no hay nada que cambiar. Un mapa idéntico
	 * tampoco escribe. `$before` se ejecuta con el cerrojo tomado y el cambio decidido, antes de tocar el archivo: si
	 * lanza, no se escribe nada (ahí va la auditoría).
	 *
	 * @param Closure      $mutate Closure(array<string,string>):?array<string,string>.
	 * @param string       $stamp  Instante UTC `AAAA-MM-DDTHH:MM:SSZ` de los valores que cambian.
	 * @param Closure|null $before Closure():void.
	 * @return bool Verdadero si el archivo cambió.
	 * @throws InvalidArgumentException Si un nombre o un valor no son admitidos.
	 * @throws RuntimeException `env_file_unavailable`, `env_file_busy` o `env_file_write_failed`.
	 */
	public function update( Closure $mutate, string $stamp, ?Closure $before = null ): bool {
		if ( 1 !== preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $stamp ) ) {
			throw new InvalidArgumentException( 'invalid_stamp' );
		}
		if ( ! $this->writable() ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		$lock = $this->lock();
		try {
			$current = $this->read();
			$values  = array_map( static fn( array $entry ): string => $entry['value'], $current );
			$next    = $mutate( $values );
			if ( null === $next ) {
				return false;
			}
			$entries = array();
			foreach ( $next as $name => $value ) {
				if ( ! is_string( $name ) || ! in_array( $name, $this->names, true ) || ! is_string( $value ) || ! self::valid_value( $value ) ) {
					throw new InvalidArgumentException( 'invalid_entry' );
				}
			}
			foreach ( $this->names as $name ) {
				if ( isset( $next[ $name ] ) ) {
					$same             = ( $values[ $name ] ?? null ) === $next[ $name ];
					$entries[ $name ] = array(
						'value'      => $next[ $name ],
						'updated_at' => $same ? ( $current[ $name ]['updated_at'] ?? null ) : $stamp,
					);
				}
			}
			if ( $entries === $this->canonical( $current ) ) {
				return false;
			}
			if ( null !== $before ) {
				$before();
			}
			$this->commit( $entries );
			return true;
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	/**
	 * Entradas leídas en el orden y la forma que se escriben.
	 *
	 * @param array<string,array{value:string,updated_at:?string}> $current Entradas leídas.
	 * @return array<string,array{value:string,updated_at:?string}>
	 */
	private function canonical( array $current ): array {
		$result = array();
		foreach ( $this->names as $name ) {
			if ( isset( $current[ $name ] ) ) {
				$result[ $name ] = $current[ $name ];
			}
		}
		return $result;
	}

	/**
	 * Toma el cerrojo exclusivo con espera acotada.
	 *
	 * @return resource
	 * @throws RuntimeException Si no se puede crear o tomar.
	 */
	private function lock() {
		$old    = umask( 0077 );
		$handle = @fopen( $this->path . '.lock', 'cb' );
		umask( $old );
		if ( false === $handle ) {
			throw new RuntimeException( 'env_file_unavailable' );
		}
		$waited = 0;
		while ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( $waited >= self::LOCK_WAIT ) {
				fclose( $handle );
				throw new RuntimeException( 'env_file_busy' );
			}
			usleep( 20000 );
			$waited += 20000;
		}
		return $handle;
	}

	/**
	 * Escribe el archivo completo con un temporal y un renombrado.
	 *
	 * @param array<string,array{value:string,updated_at:?string}> $entries Entradas en orden canónico.
	 * @throws RuntimeException Si no se puede escribir o renombrar.
	 * @throws Throwable Lo que falle al escribir, después de limpiar el temporal.
	 */
	private function commit( array $entries ): void {
		$lines = array( self::HEADER );
		foreach ( $entries as $name => $entry ) {
			$lines[] = $name . '=' . $entry['value'];
			if ( null !== $entry['updated_at'] ) {
				$lines[] = '# @updated ' . $name . ' ' . $entry['updated_at'];
			}
		}
		$content = implode( "\n", $lines ) . "\n";
		$temp    = dirname( $this->path ) . '/.' . basename( $this->path ) . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$old     = umask( 0077 );
		$handle  = @fopen( $temp, 'xb' );
		umask( $old );
		if ( false === $handle ) {
			throw new RuntimeException( 'env_file_write_failed' );
		}
		try {
			@chmod( $temp, 0600 );
			$written = fwrite( $handle, $content );
			if ( strlen( $content ) !== $written || ! fflush( $handle ) ) {
				throw new RuntimeException( 'env_file_write_failed' );
			}
			if ( function_exists( 'fsync' ) ) {
				fsync( $handle );
			}
			fclose( $handle );
			$handle = null;
			// En Windows un lector con el archivo abierto puede impedir el renombrado un instante: se reintenta.
			$renamed = false;
			for ( $try = 0; $try < 25 && ! $renamed; $try++ ) {
				$renamed = @rename( $temp, $this->path );
				if ( ! $renamed ) {
					usleep( 20000 );
				}
			}
			if ( ! $renamed ) {
				throw new RuntimeException( 'env_file_write_failed' );
			}
			@chmod( $this->path, 0600 );
		} catch ( Throwable $error ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle );
			}
			if ( is_file( $temp ) ) {
				@unlink( $temp );
			}
			throw $error;
		}
	}

	/**
	 * Interpreta el contenido sin aceptar nada fuera del formato.
	 *
	 * @param string $raw Contenido del archivo.
	 * @return array<string,array{value:string,updated_at:?string}>
	 */
	private function parse( #[SensitiveParameter] string $raw ): array {
		$values = array();
		$dates  = array();
		foreach ( explode( "\n", $raw ) as $line ) {
			$line = rtrim( $line, "\r" );
			if ( '' === $line ) {
				continue;
			}
			if ( '#' === $line[0] ) {
				if ( 1 === preg_match( '/^# @updated ([A-Z][A-Z0-9_]{2,63}) (\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)$/D', $line, $match ) ) {
					$dates[ $match[1] ] = $match[2];
				}
				continue;
			}
			if ( 1 !== preg_match( '/^([A-Z][A-Z0-9_]{2,63})=(.*)$/D', $line, $match ) || ! in_array( $match[1], $this->names, true ) || ! self::valid_value( $match[2] ) ) {
				continue;
			}
			$values[ $match[1] ] = $match[2];
		}
		$result = array();
		foreach ( $values as $name => $value ) {
			$result[ $name ] = array(
				'value'      => $value,
				'updated_at' => $dates[ $name ] ?? null,
			);
		}
		return $result;
	}

	/**
	 * Cambia separadores a `/`, quita el cierre y deja la raíz de unidad con su barra.
	 *
	 * @param string $path Ruta.
	 */
	private static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/{2,}#', '/', $path ) ?? $path;
		return '/' === $path ? $path : rtrim( $path, '/' );
	}

	/**
	 * Resuelve `.` y `..` sin tocar el disco.
	 *
	 * @param string $path Ruta absoluta normalizada.
	 */
	private static function collapse( string $path ): string {
		$prefix = '';
		if ( 1 === preg_match( '#^([A-Za-z]:)(/.*)?$#', $path, $match ) ) {
			$prefix = $match[1];
			$path   = $match[2] ?? '/';
		}
		$parts = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $part;
		}
		return $prefix . '/' . implode( '/', $parts );
	}

	/**
	 * Si una ruta es la raíz o está dentro de ella, por segmentos completos.
	 *
	 * @param string $path Ruta normalizada.
	 * @param string $root Raíz normalizada.
	 */
	private static function inside( string $path, string $root ): bool {
		$windows = '\\' === DIRECTORY_SEPARATOR;
		$path    = $windows ? strtolower( $path ) : $path;
		$root    = $windows ? strtolower( $root ) : $root;
		$root    = '/' === $root ? '' : rtrim( $root, '/' );
		return $path === $root || str_starts_with( $path, $root . '/' );
	}
}

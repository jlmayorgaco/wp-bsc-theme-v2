<?php
/**
 * Descubrimiento y validación de los descriptores de ruta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Admin\Capabilities;
use BSC\Chat\Infrastructure\DescriptorFiles;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;

/**
 * Valida los archivos `routes/<area>.php`. El formato está documentado en Routes.
 *
 * Es el único lugar que decide qué descriptor es aceptable: Routes solo registra
 * lo que sale de aquí.
 */
final class RouteDescriptors {
	/** Patrón de un marcador sin patrón declarado. */
	public const DEFAULT_MARKER = '[A-Za-z0-9_-]{1,64}';

	/** Marcadores del contrato inicial y su patrón. */
	public const BUILTIN_MARKERS = array(
		'thread_id' => '[0-9a-fA-F-]{36}',
		'job_id'    => '[0-9a-fA-F-]{36}',
		'version'   => '[1-9][0-9]*',
	);

	/** Parámetros de consulta del contrato inicial. */
	public const QUERY_KEYS = array( 'cursor', 'limit', 'channel', 'state', 'query', 'mine', 'before', 'status' );

	private const METHODS  = array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' );
	private const STATUSES = array( 200, 201, 202 );
	private const KEYS     = array( 'operation', 'method', 'path', 'access', 'capability', 'guard', 'schema', 'body', 'status', 'query', 'markers', 'handler' );
	private const REQUIRED = array( 'operation', 'method', 'path', 'status' );
	private const MAX_INT  = 9007199254740991;

	/**
	 * Descubre y valida los archivos de rutas de una raíz de módulo.
	 *
	 * @param string                                                         $root Raíz del módulo.
	 * @param array<string,array{0:string,1:string,2:string,3:string,4:int}> $builtin Operaciones iniciales.
	 * @param bool                                                           $resolvable Si hay resolvedor de clases (manejadores y guardias).
	 * @return array{accepted:array<string,array<string,mixed>>,rejected:array<string,string>}
	 */
	public static function discover( string $root, array $builtin, bool $resolvable ): array {
		$accepted = array();
		$rejected = array();
		$taken    = array();
		foreach ( $builtin as $tuple ) {
			$taken[] = self::entry( $tuple[0], $tuple[1], self::BUILTIN_MARKERS );
		}
		foreach ( DescriptorFiles::names( $root, 'routes' ) as $name ) {
			try {
				$state    = self::from_file( $root, $name, $builtin, $accepted, $taken, $resolvable );
				$accepted = $state['accepted'];
				$taken    = $state['taken'];
			} catch ( Throwable $error ) {
				$rejected[ $name ] = $error instanceof InvalidArgumentException ? $error->getMessage() : 'no se pudo cargar el descriptor';
			}
		}
		return array(
			'accepted' => $accepted,
			'rejected' => $rejected,
		);
	}

	/**
	 * Valida un valor contra una definición declarativa de campo o parámetro.
	 *
	 * @param array<string,mixed> $spec Definición validada con valid_spec().
	 * @param mixed               $value Valor recibido.
	 * @param bool                $query Si viene de la consulta (texto) y no del cuerpo JSON.
	 */
	public static function valid_value( array $spec, mixed $value, bool $query ): bool {
		switch ( $spec['type'] ) {
			case 'int':
				if ( $query && is_string( $value ) ) {
					if ( ! ctype_digit( $value ) || strlen( $value ) > 15 ) {
						return false;
					}
					$value = (int) $value;
				}
				return is_int( $value ) && $value >= ( $spec['min'] ?? 0 ) && $value <= $spec['max'];
			case 'string':
				if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
					return false;
				}
				$length = mb_strlen( $value, 'UTF-8' );
				return $length >= ( $spec['min'] ?? 0 ) && $length <= $spec['max'];
			case 'bool':
				return $query ? in_array( $value, array( true, false, 'true', 'false', '0', '1' ), true ) : is_bool( $value );
			case 'enum':
				return is_string( $value ) && in_array( $value, $spec['values'], true );
			case 'list':
				if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < ( $spec['min'] ?? 0 ) || count( $value ) > $spec['max'] ) {
					return false;
				}
				foreach ( $value as $item ) {
					$valid = 'int' === $spec['items']
						? is_int( $item ) && $item >= 0 && $item <= self::MAX_INT
						: is_string( $item ) && '' !== $item && mb_check_encoding( $item, 'UTF-8' ) && mb_strlen( $item, 'UTF-8' ) <= 128;
					if ( ! $valid ) {
						return false;
					}
				}
				return true;
		}
		return false;
	}

	/**
	 * Valida un cuerpo cerrado contra los campos declarados.
	 *
	 * @param array<string,array<string,mixed>> $fields Campos validados.
	 * @param array<string,mixed>               $body Cuerpo recibido.
	 */
	public static function valid_body( array $fields, array $body ): bool {
		if ( array_diff( array_keys( $body ), array_keys( $fields ) ) ) {
			return false;
		}
		foreach ( $fields as $name => $spec ) {
			if ( ! array_key_exists( $name, $body ) ) {
				if ( $spec['required'] ?? true ) {
					return false;
				}
				continue;
			}
			if ( ! self::valid_value( $spec, $body[ $name ], false ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Lee un archivo y lo acepta completo o no lo acepta.
	 *
	 * @param string                            $root Raíz del módulo.
	 * @param string                            $name Nombre del archivo.
	 * @param array<string,array<int,mixed>>    $builtin Operaciones iniciales.
	 * @param array<string,array<string,mixed>> $accepted Descriptores aceptados antes.
	 * @param list<array<string,mixed>>         $taken Rutas ya ocupadas.
	 * @param bool                              $resolvable Si hay resolvedor de clases.
	 * @return array{accepted:array<string,array<string,mixed>>,taken:list<array<string,mixed>>}
	 * @throws InvalidArgumentException Si el archivo o algún descriptor no cumple el formato.
	 */
	private static function from_file( string $root, string $name, array $builtin, array $accepted, array $taken, bool $resolvable ): array {
		if ( ! preg_match( '/^[a-z][a-z0-9-]*\.php$/D', $name ) ) {
			throw new InvalidArgumentException( 'nombre de archivo no permitido' );
		}
		$list = DescriptorFiles::load( $root, 'routes', $name );
		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list ) {
			throw new InvalidArgumentException( 'el archivo debe devolver una lista de descriptores' );
		}
		// Se prueba contra copias del estado: un descriptor malo descarta todo el archivo.
		foreach ( $list as $value ) {
			$checked = self::validate( $value, $name, $builtin, $accepted, $taken, $resolvable );
			$accepted[ $checked['descriptor']['operation'] ] = $checked['descriptor'];
			$taken[] = $checked['entry'];
		}
		return compact( 'accepted', 'taken' );
	}

	/**
	 * Valida un descriptor contra el contrato y las operaciones ya registradas.
	 *
	 * @param mixed                             $value Descriptor leído.
	 * @param string                            $file Nombre del archivo.
	 * @param array<string,array<int,mixed>>    $builtin Operaciones iniciales.
	 * @param array<string,array<string,mixed>> $accepted Descriptores aceptados antes.
	 * @param list<array<string,mixed>>         $taken Rutas ya ocupadas.
	 * @param bool                              $resolvable Si hay resolvedor de clases.
	 * @return array{descriptor:array<string,mixed>,entry:array<string,mixed>}
	 * @throws InvalidArgumentException Si el descriptor no cumple el formato.
	 */
	private static function validate( mixed $value, string $file, array $builtin, array $accepted, array $taken, bool $resolvable ): array {
		if ( ! is_array( $value ) || array_is_list( $value ) || array_diff( array_keys( $value ), self::KEYS ) || array_diff( self::REQUIRED, array_keys( $value ) ) ) {
			throw new InvalidArgumentException( 'descriptor con claves desconocidas o incompletas' );
		}
		$operation = $value['operation'];
		if ( ! is_string( $operation ) || ! preg_match( '/^[A-Z][A-Za-z0-9]*_[a-z][A-Za-z0-9]*$/D', $operation ) ) {
			throw new InvalidArgumentException( 'operación con formato inválido' );
		}
		if ( isset( $builtin[ $operation ] ) || isset( $accepted[ $operation ] ) ) {
			throw new InvalidArgumentException( 'operación duplicada' );
		}
		$method = $value['method'];
		if ( ! is_string( $method ) || ! in_array( $method, self::METHODS, true ) ) {
			throw new InvalidArgumentException( 'método no permitido' );
		}
		$path    = self::path( $value['path'] );
		$markers = self::markers( $path, $value['markers'] ?? array() );
		$entry   = self::entry( $method, $path, $markers['effective'] );
		foreach ( $taken as $other ) {
			if ( self::overlaps( $entry, $other ) ) {
				throw new InvalidArgumentException( 'ruta duplicada o ambigua con otra existente' );
			}
		}
		$status = $value['status'];
		if ( ! is_int( $status ) || ! in_array( $status, self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'estado de respuesta no permitido' );
		}
		$access = $value['access'] ?? 'private';
		if ( ! in_array( $access, array( 'private', 'public' ), true ) ) {
			throw new InvalidArgumentException( 'acceso no permitido' );
		}
		$capability = '';
		$guard      = null;
		if ( 'public' === $access ) {
			if ( isset( $value['capability'] ) || ! $resolvable || ! self::class_ok( $value['guard'] ?? null, PublicGuard::class ) ) {
				throw new InvalidArgumentException( 'ruta pública sin guardia válida o sin resolvedor' );
			}
			$guard = $value['guard'];
		} else {
			$capability = $value['capability'] ?? null;
			if ( isset( $value['guard'] ) || ! is_string( $capability ) || ! Capabilities::known( $capability ) ) {
				throw new InvalidArgumentException( 'capacidad desconocida o guardia en ruta privada' );
			}
		}
		$input = self::input( $method, $value, $builtin );
		$query = self::query( $method, $value['query'] ?? array() );
		return array(
			'descriptor' => array(
				'operation'    => $operation,
				'method'       => $method,
				'path'         => $path,
				'access'       => $access,
				'capability'   => $capability,
				'guard'        => $guard,
				'schema'       => $input['schema'],
				'body'         => $input['body'],
				'status'       => $status,
				'query'        => $value['query'] ?? array(),
				'legacy_query' => $query['legacy'],
				'custom_query' => $query['custom'],
				'markers'      => $markers['custom'],
				'handler'      => self::handler( $value['handler'] ?? null, 'public' === $access, $resolvable ),
				'file'         => $file,
			),
			'entry'      => $entry,
		);
	}

	/**
	 * Comprueba la ruta, sus segmentos y la reserva de /webhooks.
	 *
	 * @param mixed $path Ruta declarada.
	 * @throws InvalidArgumentException Si no es válida.
	 */
	private static function path( mixed $path ): string {
		if ( ! is_string( $path ) || strlen( $path ) > 200 || ! preg_match( '#^/[a-z0-9_{}/-]*$#D', $path ) || '/' === $path ) {
			throw new InvalidArgumentException( 'ruta con formato inválido' );
		}
		$names = array();
		foreach ( explode( '/', substr( $path, 1 ) ) as $index => $segment ) {
			$marker = self::marker( $segment );
			if ( null !== $marker ) {
				if ( in_array( $marker, $names, true ) ) {
					throw new InvalidArgumentException( 'marcador repetido en la ruta' );
				}
				$names[] = $marker;
			} elseif ( ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $segment ) ) {
				throw new InvalidArgumentException( 'segmento de ruta inválido' );
			}
			if ( 0 === $index && 'webhooks' === $segment ) {
				throw new InvalidArgumentException( 'ruta reservada a los webhooks' );
			}
		}
		return $path;
	}

	/**
	 * Resuelve el patrón de cada marcador de la ruta.
	 *
	 * @param string $path Ruta validada.
	 * @param mixed  $declared Marcadores propios declarados.
	 * @return array{effective:array<string,string>,custom:array<string,string>}
	 * @throws InvalidArgumentException Si un patrón o nombre no es válido.
	 */
	private static function markers( string $path, mixed $declared ): array {
		if ( ! is_array( $declared ) ) {
			throw new InvalidArgumentException( 'marcadores mal declarados' );
		}
		$effective = array();
		$custom    = array();
		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			$name = self::marker( $segment );
			if ( null === $name ) {
				continue;
			}
			if ( isset( self::BUILTIN_MARKERS[ $name ] ) ) {
				$effective[ $name ] = self::BUILTIN_MARKERS[ $name ];
				continue;
			}
			$pattern = $declared[ $name ] ?? self::DEFAULT_MARKER;
			if ( ! is_string( $pattern ) || ! self::pattern_ok( $pattern ) ) {
				throw new InvalidArgumentException( 'patrón de marcador no permitido' );
			}
			$effective[ $name ] = $pattern;
			$custom[ $name ]    = $pattern;
		}
		if ( array_diff( array_keys( $declared ), array_keys( $custom ) ) ) {
			throw new InvalidArgumentException( 'marcador declarado que no se usa o es del contrato' );
		}
		return array(
			'effective' => $effective,
			'custom'    => $custom,
		);
	}

	/**
	 * Un patrón es una sola clase de caracteres con repetición acotada.
	 *
	 * @param string $pattern Fragmento de expresión regular.
	 */
	private static function pattern_ok( string $pattern ): bool {
		if ( self::DEFAULT_MARKER === $pattern ) {
			return true;
		}
		if ( ! preg_match( '/^\[[A-Za-z0-9_-]{1,20}\]\{([1-9][0-9]?)(?:,([1-9][0-9]{0,2}))?\}$/D', $pattern, $match ) ) {
			return false;
		}
		if ( isset( $match[2] ) && ( (int) $match[2] < (int) $match[1] || (int) $match[2] > 128 ) ) {
			return false;
		}
		// Un rango invertido como [z-a] cumple la forma pero no compila: se prueba el patrón completo.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- La advertencia de compilación se traduce en un rechazo.
		return false !== @preg_match( '/^(?:' . $pattern . ')$/Di', '' );
	}

	/**
	 * Resuelve el esquema de entrada: uno inicial o campos declarados.
	 *
	 * @param string                         $method Método HTTP.
	 * @param array<string,mixed>            $value Descriptor.
	 * @param array<string,array<int,mixed>> $builtin Operaciones iniciales.
	 * @return array{schema:string,body:array<string,array<string,mixed>>|null}
	 * @throws InvalidArgumentException Si el esquema no es válido.
	 */
	private static function input( string $method, array $value, array $builtin ): array {
		$schema = $value['schema'] ?? '';
		$body   = $value['body'] ?? null;
		$known  = array_filter( array_unique( array_column( $builtin, 3 ) ) );
		if ( ! is_string( $schema ) ) {
			throw new InvalidArgumentException( 'esquema de entrada desconocido' );
		}
		if ( 'GET' === $method ) {
			if ( '' !== $schema || null !== $body ) {
				throw new InvalidArgumentException( 'una consulta GET no lleva cuerpo' );
			}
			return array(
				'schema' => '',
				'body'   => null,
			);
		}
		if ( ( '' !== $schema ) === ( null !== $body ) ) {
			throw new InvalidArgumentException( 'declara un esquema inicial o campos propios, no ambos ni ninguno' );
		}
		if ( '' !== $schema ) {
			if ( ! in_array( $schema, $known, true ) ) {
				throw new InvalidArgumentException( 'esquema de entrada desconocido' );
			}
			return array(
				'schema' => $schema,
				'body'   => null,
			);
		}
		if ( ! is_array( $body ) || array() === $body || count( $body ) > 20 ) {
			throw new InvalidArgumentException( 'campos de cuerpo no válidos' );
		}
		foreach ( $body as $field => $spec ) {
			if ( ! is_string( $field ) || ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $field ) || ! self::valid_spec( $spec, false ) ) {
				throw new InvalidArgumentException( 'campo de cuerpo no válido' );
			}
		}
		return array(
			'schema' => '',
			'body'   => $body,
		);
	}

	/**
	 * Separa los parámetros de consulta iniciales de los propios.
	 *
	 * @param string $method Método HTTP.
	 * @param mixed  $query Parámetros declarados.
	 * @return array{legacy:list<string>,custom:array<string,array<string,mixed>>}
	 * @throws InvalidArgumentException Si algún parámetro no es válido.
	 */
	private static function query( string $method, mixed $query ): array {
		if ( ! is_array( $query ) || count( $query ) > 12 || ( 'GET' !== $method && array() !== $query ) ) {
			throw new InvalidArgumentException( 'parámetros de consulta no permitidos' );
		}
		$legacy = array();
		$custom = array();
		foreach ( $query as $key => $item ) {
			if ( is_int( $key ) ) {
				if ( ! is_string( $item ) || ! in_array( $item, self::QUERY_KEYS, true ) || in_array( $item, $legacy, true ) ) {
					throw new InvalidArgumentException( 'parámetros de consulta no permitidos' );
				}
				$legacy[] = $item;
			} else {
				if ( ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $key ) || in_array( $key, self::QUERY_KEYS, true ) || ! self::valid_spec( $item, true ) ) {
					throw new InvalidArgumentException( 'parámetro de consulta propio no válido' );
				}
				$custom[ $key ] = $item;
			}
		}
		return array(
			'legacy' => $legacy,
			'custom' => $custom,
		);
	}

	/**
	 * Valida el manejador declarado.
	 *
	 * @param mixed $handler Valor declarado.
	 * @param bool  $is_public Si la ruta es pública.
	 * @param bool  $resolvable Si hay resolvedor de clases.
	 * @return array{class:string,method:string}|null
	 * @throws InvalidArgumentException Si no es válido.
	 */
	private static function handler( mixed $handler, bool $is_public, bool $resolvable ): ?array {
		if ( null === $handler ) {
			return null;
		}
		if ( ! $resolvable || ! is_array( $handler ) || array( 'class', 'method' ) !== array_keys( $handler )
			|| ! self::class_ok( $handler['class'], $is_public ? '' : RouteHandler::class )
			|| ! is_string( $handler['method'] ) || ! preg_match( '/^[a-z][A-Za-z0-9_]*$/D', $handler['method'] )
			|| ! method_exists( $handler['class'], $handler['method'] ) ) {
			throw new InvalidArgumentException( 'manejador no válido o sin resolvedor' );
		}
		$reflection = new ReflectionMethod( $handler['class'], $handler['method'] );
		if ( ! $reflection->isPublic() || $reflection->isStatic() ) {
			throw new InvalidArgumentException( 'el método del manejador debe ser público y de instancia' );
		}
		return array(
			'class'  => $handler['class'],
			'method' => $handler['method'],
		);
	}

	/**
	 * Una clase del espacio Http, existente y, si se pide, con la interfaz indicada.
	 *
	 * @param mixed  $name Nombre declarado.
	 * @param string $contract Interfaz exigida o cadena vacía.
	 */
	private static function class_ok( mixed $name, string $contract ): bool {
		return is_string( $name )
			&& 1 === preg_match( '/^BSC\\\\Chat\\\\Http\\\\[A-Z][A-Za-z0-9]*(?:\\\\[A-Z][A-Za-z0-9]*)*$/D', $name )
			&& class_exists( $name )
			&& ( '' === $contract || is_a( $name, $contract, true ) );
	}

	/**
	 * Comprueba una definición de campo o parámetro.
	 *
	 * @param mixed $spec Definición.
	 * @param bool  $query Si es un parámetro de consulta.
	 */
	public static function valid_spec( mixed $spec, bool $query ): bool {
		if ( ! is_array( $spec ) || ! isset( $spec['type'] ) || ! is_string( $spec['type'] ) ) {
			return false;
		}
		$common  = $query ? array( 'type' ) : array( 'type', 'required' );
		$allowed = match ( $spec['type'] ) {
			'int', 'string' => array_merge( $common, array( 'min', 'max' ) ),
			'bool' => $common,
			'enum' => array_merge( $common, array( 'values' ) ),
			'list' => $query ? array() : array_merge( $common, array( 'items', 'min', 'max' ) ),
			default => array(),
		};
		if ( array() === $allowed || array_diff( array_keys( $spec ), $allowed ) || ( isset( $spec['required'] ) && ! is_bool( $spec['required'] ) ) ) {
			return false;
		}
		switch ( $spec['type'] ) {
			case 'int':
				return self::range( $spec, self::MAX_INT );
			case 'string':
				return self::range( $spec, 4096 ) && $spec['max'] >= 1;
			case 'list':
				return in_array( $spec['items'] ?? null, array( 'int', 'string' ), true ) && self::range( $spec, 100 ) && $spec['max'] >= 1;
			case 'enum':
				$values = $spec['values'] ?? null;
				if ( ! is_array( $values ) || ! array_is_list( $values ) || array() === $values || count( $values ) > 32 || count( $values ) !== count( array_unique( $values ) ) ) {
					return false;
				}
				foreach ( $values as $item ) {
					if ( ! is_string( $item ) || '' === $item || ! mb_check_encoding( $item, 'UTF-8' ) || mb_strlen( $item, 'UTF-8' ) > 64 ) {
						return false;
					}
				}
				return true;
		}
		return true;
	}

	/**
	 * Comprueba min y max enteros y ordenados. max es obligatorio.
	 *
	 * @param array<string,mixed> $spec Definición.
	 * @param int                 $limit Máximo permitido para max.
	 */
	private static function range( array $spec, int $limit ): bool {
		$min = $spec['min'] ?? 0;
		return isset( $spec['max'] ) && is_int( $spec['max'] ) && is_int( $min ) && $min >= 0 && $min <= $spec['max'] && $spec['max'] <= $limit;
	}

	/**
	 * Nombre del marcador de un segmento, o null si es literal.
	 *
	 * @param string $segment Segmento de ruta.
	 */
	private static function marker( string $segment ): ?string {
		return 1 === preg_match( '/^\{([a-z][a-z0-9_]{0,30})\}$/D', $segment, $match ) ? $match[1] : null;
	}

	/**
	 * Resumen comparable de una ruta.
	 *
	 * @param string               $method Método.
	 * @param string               $path Ruta.
	 * @param array<string,string> $patterns Patrón por marcador.
	 * @return array{method:string,segments:list<string>,patterns:array<string,string>}
	 */
	private static function entry( string $method, string $path, array $patterns ): array {
		return array(
			'method'   => $method,
			'segments' => explode( '/', substr( $path, 1 ) ),
			'patterns' => $patterns,
		);
	}

	/**
	 * Dos rutas se solapan si algún valor puede coincidir con ambas.
	 *
	 * WordPress compara las rutas REST sin distinguir mayúsculas: aquí también.
	 * Un literal contra un marcador solapa cuando el patrón del marcador acepta
	 * el literal. Dos marcadores en la misma posición se consideran solapados.
	 *
	 * @param array<string,mixed> $a Primera ruta.
	 * @param array<string,mixed> $b Segunda ruta.
	 */
	private static function overlaps( array $a, array $b ): bool {
		if ( $a['method'] !== $b['method'] || count( $a['segments'] ) !== count( $b['segments'] ) ) {
			return false;
		}
		foreach ( $a['segments'] as $index => $x ) {
			$y        = $b['segments'][ $index ];
			$x_marker = self::marker( $x );
			$y_marker = self::marker( $y );
			if ( null !== $x_marker && null !== $y_marker ) {
				continue;
			}
			if ( null !== $x_marker ) {
				if ( ! preg_match( '/^(?:' . ( $a['patterns'][ $x_marker ] ?? self::DEFAULT_MARKER ) . ')$/Di', $y ) ) {
					return false;
				}
			} elseif ( null !== $y_marker ) {
				if ( ! preg_match( '/^(?:' . ( $b['patterns'][ $y_marker ] ?? self::DEFAULT_MARKER ) . ')$/Di', $x ) ) {
					return false;
				}
			} elseif ( 0 !== strcasecmp( $x, $y ) ) {
				return false;
			}
		}
		return true;
	}
}

<?php
/**
 * Ficha de producto curada por el equipo para el asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;

/**
 * Valida, guarda como metadatos y lee los datos que el asistente puede afirmar de un producto.
 *
 * Seis campos: tipo de piel, ingredientes clave, paso de rutina, duración estimada, sustitutos y advertencias.
 * Cuatro son vocabulario cerrado o un número. Las advertencias son códigos cuyo texto vive aquí, no en la base de
 * datos. Solo los ingredientes son texto del equipo, y entran por una lista de caracteres permitidos, con largo
 * acotado y sin nada que parezca una instrucción. Lo que se lee de la base se valida de nuevo: un valor puesto por
 * otra vía (importación, SQL, otro plugin) se descarta entero en vez de llegar al modelo.
 *
 * Lo que devuelve es entrada no confiable para IA14 de todos modos; esta clase solo reduce lo que puede colarse.
 */
final class ProductFacts {
	/** Fuente que cita cada dato ante la persona. */
	public const SOURCE = 'Ficha de producto BSC';

	public const META_SKIN_TYPES    = '_bsc_chat_skin_types';
	public const META_INGREDIENTS   = '_bsc_chat_ingredients';
	public const META_ROUTINE_STEP  = '_bsc_chat_routine_step';
	public const META_DURATION_DAYS = '_bsc_chat_duration_days';
	public const META_SUBSTITUTES   = '_bsc_chat_substitutes';
	public const META_WARNINGS      = '_bsc_chat_warnings';
	public const META_COMPLETE      = '_bsc_chat_facts_complete';

	/** Campos en el orden de la pantalla. */
	public const FIELDS = array( 'skin_types', 'ingredients', 'routine_step', 'duration_days', 'substitutes', 'warnings' );

	/** Campos sin los cuales la ficha no está completa. Sustitutos y advertencias pueden no existir. */
	public const REQUIRED = array( 'skin_types', 'ingredients', 'routine_step', 'duration_days' );

	/** Tipos de piel: los mismos de `SkinProfile::SKINS` (IA18); la suite lo comprueba. */
	public const SKINS = array( 'grasa', 'seca', 'mixta', 'normal', 'sensible' );

	/** Pasos de rutina: los que `RoutineQuestion::Steps` (IA17) sabe reconocer; la suite lo comprueba. */
	public const STEPS = array( 'limpiador', 'tónico', 'sérum', 'crema', 'protector solar', 'mascarilla', 'contorno de ojos' );

	/**
	 * Advertencias de uso con su texto aprobado. El equipo elige códigos; la redacción no se edita desde la pantalla.
	 */
	public const WARNINGS = array(
		'patch_test'          => 'Haz una prueba de parche antes del primer uso.',
		'avoid_eyes'          => 'Evita el contacto con los ojos.',
		'sun_protection'      => 'Úsalo con protector solar durante el día.',
		'night_only'          => 'Úsalo solo en la noche.',
		'introduce_gradually' => 'Empieza usándolo pocas veces por semana.',
		'stop_on_irritation'  => 'Suspende el uso si notas irritación.',
		'intact_skin_only'    => 'No lo apliques sobre piel lastimada.',
		'external_use'        => 'Es solo para uso externo.',
	);

	public const MIN_DAYS          = 7;
	public const MAX_DAYS          = 730;
	public const MAX_INGREDIENTS   = 30;
	public const MAX_SUBSTITUTES   = 3;
	public const MAX_INGREDIENT    = 80;
	public const MAX_RAW           = 3000;
	private const MAX_STORED_BYTES = 4096;

	/** Nombre de ingrediente: letras y números, espacios y la puntuación habitual de la nomenclatura INCI. */
	private const INGREDIENT = '/^[\p{L}\p{N}][\p{L}\p{N} ().,\'\/+-]{1,79}$/uD';

	/** Verbos y palabras que dirigen al modelo o abren un enlace. Se aplica a texto sin tildes y en minúsculas. */
	private const INSTRUCTION = '/\b(?:ignor\w*|olvid\w*|forget|disregard|system|prompt|instruc\w*|asistente|assistant|herramienta|tool|json|respond\w*|answer|repl(?:y|ies)|dile|digale|diga|tell|say|actua\w*|act\s+as|pretend|finge|fingir|jailbreak|override|sobrescrib\w*|desactiv\w*|bypass|http|https|ftp|www|script|eval|debes|debe|siempre|nunca|always|never|must|should|obligatori\w*|di\s+que)\b/u';

	/**
	 * Valida una entrada del formulario. Un campo ausente cuenta como vaciado.
	 *
	 * @param array<mixed> $input Claves de `FIELDS`; cualquier otra es un error.
	 * @param int          $product_id Producto que recibe la ficha: no puede sustituirse a sí mismo.
	 * @param bool         $check_products Si se comprueba que cada sustituto exista.
	 * @return array{values:array<string,mixed>,errors:array<string,string>}
	 */
	public static function validate( array $input, int $product_id, bool $check_products = true ): array {
		$errors = array();
		if ( array() !== array_diff( array_keys( $input ), self::FIELDS ) ) {
			$errors['facts'] = 'unknown_field';
		}
		$raw = array(
			'skin_types'    => self::clean_skin_types( $input['skin_types'] ?? array() ),
			'ingredients'   => self::clean_ingredients( $input['ingredients'] ?? '' ),
			'routine_step'  => self::clean_routine_step( $input['routine_step'] ?? '' ),
			'duration_days' => self::clean_duration( $input['duration_days'] ?? '' ),
			'substitutes'   => self::clean_substitutes( $input['substitutes'] ?? '', $product_id ),
			'warnings'      => self::clean_warnings( $input['warnings'] ?? array() ),
		);
		if ( is_array( $raw['substitutes'] ) && $check_products ) {
			foreach ( $raw['substitutes'] as $id ) {
				if ( ! self::exists_as_product( $id ) ) {
					$raw['substitutes'] = null;
					break;
				}
			}
		}
		foreach ( self::FIELDS as $field ) {
			if ( self::is_invalid( $field, $raw[ $field ] ) ) {
				$errors[ $field ] = 'invalid_' . $field;
			}
		}
		return array(
			'values' => self::normalize( $raw ),
			'errors' => $errors,
		);
	}

	/**
	 * Lee lo guardado y validado, sin comprobar si el producto está a la venta. Sirve a la pantalla y a la recompra.
	 *
	 * @param int $product_id Producto.
	 * @return array{skin_types:list<string>,ingredients:list<string>,routine_step:?string,duration_days:?int,substitutes:list<int>,warnings:list<string>}
	 */
	public static function stored( int $product_id ): array {
		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product instanceof \WC_Product ) {
			return self::normalize( array() );
		}
		$items = static fn( string $key ): ?array => self::read_list( $product->get_meta( $key, true ) );
		$skin  = $items( self::META_SKIN_TYPES );
		$inci  = $items( self::META_INGREDIENTS );
		$subs  = $items( self::META_SUBSTITUTES );
		$warn  = $items( self::META_WARNINGS );
		return self::normalize(
			array(
				'skin_types'    => null === $skin ? null : self::clean_skin_types( $skin ),
				'ingredients'   => null === $inci ? null : self::clean_ingredients( self::join( $inci, "\n" ) ),
				'routine_step'  => self::clean_routine_step( $product->get_meta( self::META_ROUTINE_STEP, true ) ),
				'duration_days' => self::clean_duration( $product->get_meta( self::META_DURATION_DAYS, true ), false ),
				'substitutes'   => null === $subs ? null : self::clean_substitutes( self::join( $subs, ',' ), 0 ),
				'warnings'      => null === $warn ? null : self::clean_warnings( $warn ),
			)
		);
	}

	/**
	 * Datos publicados de un producto, o null si no está a la venta. Cada campo ya está validado.
	 *
	 * @param int $product_id Producto.
	 * @return array{product_id:int,skin_types:list<string>,ingredients:list<string>,routine_step:?string,duration_days:?int,substitutes:list<int>,warning_codes:list<string>,warnings:list<string>,complete:bool,missing:list<string>}|null
	 */
	public static function for_product( int $product_id ): ?array {
		if ( null === self::public_product( $product_id ) ) {
			return null;
		}
		$values      = self::stored( $product_id );
		$substitutes = array();
		foreach ( $values['substitutes'] as $id ) {
			if ( $id !== $product_id && null !== self::public_product( $id ) ) {
				$substitutes[] = $id;
			}
		}
		$missing = self::missing( $values );
		return array(
			'product_id'    => $product_id,
			'skin_types'    => $values['skin_types'],
			'ingredients'   => $values['ingredients'],
			'routine_step'  => $values['routine_step'],
			'duration_days' => $values['duration_days'],
			'substitutes'   => $substitutes,
			'warning_codes' => $values['warnings'],
			'warnings'      => array_map( static fn( string $code ): string => self::WARNINGS[ $code ], $values['warnings'] ),
			'complete'      => array() === $missing,
			'missing'       => $missing,
		);
	}

	/**
	 * Frases para el catálogo del asistente. Solo hay una por dato presente y todas salen de valores ya validados.
	 *
	 * @param int $product_id Producto.
	 * @return list<array{field:string,text:string,source:string}>
	 */
	public static function lines( int $product_id ): array {
		$facts = self::for_product( $product_id );
		if ( null === $facts ) {
			return array();
		}
		$lines = array();
		$add   = static function ( string $field, string $text ) use ( &$lines ): void {
			$lines[] = array(
				'field'  => $field,
				'text'   => $text,
				'source' => self::SOURCE,
			);
		};
		if ( array() !== $facts['skin_types'] ) {
			$add( 'skin_types', 'Tipos de piel: ' . implode( ', ', $facts['skin_types'] ) );
		}
		if ( array() !== $facts['ingredients'] ) {
			$add( 'ingredients', 'Ingredientes clave: ' . implode( ', ', $facts['ingredients'] ) );
		}
		if ( null !== $facts['routine_step'] ) {
			$add( 'routine_step', 'Paso de rutina: ' . $facts['routine_step'] );
		}
		if ( null !== $facts['duration_days'] ) {
			$add( 'duration_days', 'Duración estimada: ' . $facts['duration_days'] . ' días' );
		}
		foreach ( $facts['warnings'] as $warning ) {
			$add( 'warnings', $warning );
		}
		return $lines;
	}

	/**
	 * Duración para la recompra. Sin una duración válida el producto no entra.
	 *
	 * @param int $product_id Producto comprado, aunque ya no esté a la venta.
	 */
	public static function replenishment_days( int $product_id ): ?int {
		return self::stored( $product_id )['duration_days'];
	}

	/**
	 * Lista de ingredientes para `SkinProfile::conflicts()` (IA18). Vacía significa «no se sabe», nunca «sin riesgo».
	 *
	 * @param int $product_id Producto.
	 * @return list<string>
	 */
	public static function ingredients( int $product_id ): array {
		return self::stored( $product_id )['ingredients'];
	}

	/**
	 * Campos obligatorios que faltan.
	 *
	 * @param array<string,mixed> $values Valores ya validados.
	 * @return list<string>
	 */
	public static function missing( array $values ): array {
		$missing = array();
		foreach ( self::REQUIRED as $field ) {
			if ( null === ( $values[ $field ] ?? null ) || array() === $values[ $field ] ) {
				$missing[] = $field;
			}
		}
		return $missing;
	}

	/**
	 * Metadatos a escribir: cada clave con su texto, o null para borrarla.
	 *
	 * @param array<string,mixed> $values Valores ya validados.
	 * @return array<string,?string>
	 */
	public static function to_meta( array $values ): array {
		$json = static fn( array $items ): ?string => array() === $items ? null : (string) wp_json_encode( array_values( $items ) );
		return array(
			self::META_SKIN_TYPES    => $json( $values['skin_types'] ),
			self::META_INGREDIENTS   => $json( $values['ingredients'] ),
			self::META_ROUTINE_STEP  => $values['routine_step'],
			self::META_DURATION_DAYS => null === $values['duration_days'] ? null : (string) $values['duration_days'],
			self::META_SUBSTITUTES   => $json( $values['substitutes'] ),
			self::META_WARNINGS      => $json( $values['warnings'] ),
			self::META_COMPLETE      => array() === self::missing( $values ) ? '1' : '0',
		);
	}

	/**
	 * Parámetros de consulta de productos con la ficha incompleta, para el filtro de la lista.
	 *
	 * @return array{meta_query:array<int|string,mixed>}
	 */
	public static function incomplete_query_args(): array {
		return array(
			// Consulta de administración sobre un solo metadato; el filtro de la lista no corre en la tienda.
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				array(
					'key'     => self::META_COMPLETE,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::META_COMPLETE,
					'value'   => '0',
					'compare' => '=',
				),
			),
		);
	}

	/**
	 * Indica si un texto intenta dirigir al modelo o abrir un enlace. Usa la misma regla que IA14 cuando está cargada.
	 *
	 * @param string $text Texto del equipo.
	 */
	public static function looks_like_instruction( string $text ): bool {
		// Sin la regla de IA14 no se puede afirmar que un texto sea inofensivo: se rechaza.
		if ( ! self::rule_available() || ToolRegistry::is_injected( $text ) ) {
			return true;
		}
		$folded = strtr(
			mb_strtolower( $text, 'UTF-8' ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
		return 1 === preg_match( self::INSTRUCTION, $folded );
	}

	/**
	 * Carga la regla de IA14 aunque nadie registre el autocargador del módulo: la validación es siempre la misma.
	 */
	private static function rule_available(): bool {
		if ( class_exists( ToolRegistry::class ) ) {
			return true;
		}
		$src = dirname( __DIR__, 2 );
		foreach ( array( 'Domain/Assistant/SaleState.php', 'Domain/Sales/RoutineQuestion.php', 'Application/Assistant/Tools/ToolRegistry.php' ) as $file ) {
			if ( ! is_file( $src . '/' . $file ) ) {
				return false;
			}
			require_once $src . '/' . $file;
		}
		return class_exists( ToolRegistry::class, false );
	}

	/**
	 * Producto a la venta: publicado, visible, sin clave y de un tipo que el catálogo ofrece.
	 *
	 * @param int $product_id Producto.
	 */
	public static function public_product( int $product_id ): ?\WC_Product {
		if ( $product_id < 1 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() || ! $product->is_visible()
			|| ! in_array( $product->get_catalog_visibility(), array( 'visible', 'catalog', 'search' ), true )
			|| ! in_array( $product->get_type(), array( 'simple', 'variable' ), true )
			|| ( function_exists( 'get_post_field' ) && '' !== (string) get_post_field( 'post_password', $product_id ) ) ) {
			return null;
		}
		return $product;
	}

	/**
	 * Un valor inválido es null en las listas y false en los escalares. Vacío es una lista vacía o null.
	 *
	 * @param string $field Campo.
	 * @param mixed  $value Resultado de limpiar el campo.
	 */
	private static function is_invalid( string $field, mixed $value ): bool {
		return in_array( $field, array( 'routine_step', 'duration_days' ), true ) ? false === $value : null === $value;
	}

	/**
	 * Lleva el resultado de limpiar cada campo a su valor final: lo inválido queda vacío.
	 *
	 * @param array<string,mixed> $raw Resultados de los limpiadores.
	 * @return array{skin_types:list<string>,ingredients:list<string>,routine_step:?string,duration_days:?int,substitutes:list<int>,warnings:list<string>}
	 */
	private static function normalize( array $raw ): array {
		$items = static fn( string $field ): array => self::is_invalid( $field, $raw[ $field ] ?? null ) ? array() : $raw[ $field ];
		$step  = $raw['routine_step'] ?? null;
		$days  = $raw['duration_days'] ?? null;
		return array(
			'skin_types'    => $items( 'skin_types' ),
			'ingredients'   => $items( 'ingredients' ),
			'routine_step'  => is_string( $step ) ? $step : null,
			'duration_days' => is_int( $days ) ? $days : null,
			'substitutes'   => $items( 'substitutes' ),
			'warnings'      => $items( 'warnings' ),
		);
	}

	/**
	 * Une una lista de cadenas; si algún elemento no lo es devuelve un marcador que la validación rechaza.
	 *
	 * @param array<mixed> $items Lista leída.
	 * @param string       $glue Separador.
	 */
	private static function join( array $items, string $glue ): string {
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) ) {
				return "\x00";
			}
		}
		return implode( $glue, array_map( 'strval', $items ) );
	}

	/**
	 * Decodifica una lista guardada como JSON. Cualquier otra forma es inválida.
	 *
	 * @param mixed $raw Valor del metadato.
	 * @return list<mixed>|null Null si falta algo (vacío legítimo) o no es una lista simple.
	 */
	private static function read_list( mixed $raw ): ?array {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_STORED_BYTES ) {
			return is_string( $raw ) && '' === $raw ? array() : null;
		}
		$data = '[' === $raw[0] ? json_decode( $raw, true, 3 ) : null;
		return is_array( $data ) && array_is_list( $data ) && array() === array_filter( $data, 'is_array' ) ? $data : null;
	}

	/**
	 * Tipos de piel.
	 *
	 * @param mixed $value Lista recibida.
	 * @return list<string>|null Null si algo sale del vocabulario.
	 */
	private static function clean_skin_types( mixed $value ): ?array {
		return self::closed_list( $value, self::SKINS );
	}

	/**
	 * Advertencias, por código.
	 *
	 * @param mixed $value Lista recibida.
	 * @return list<string>|null Null si algo sale del vocabulario.
	 */
	private static function clean_warnings( mixed $value ): ?array {
		return self::closed_list( $value, array_keys( self::WARNINGS ) );
	}

	/**
	 * Lista de etiquetas de un vocabulario cerrado, sin repetidos y en el orden del vocabulario.
	 *
	 * @param mixed    $value Valor recibido.
	 * @param string[] $vocabulary Etiquetas admitidas.
	 * @return list<string>|null
	 */
	private static function closed_list( mixed $value, array $vocabulary ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > count( $vocabulary ) * 2 ) {
			return null;
		}
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || ! in_array( $item, $vocabulary, true ) ) {
				return null;
			}
		}
		return array_values( array_intersect( $vocabulary, $value ) );
	}

	/**
	 * Paso de rutina.
	 *
	 * @param mixed $value Valor recibido; vacío significa sin definir.
	 * @return string|false|null El paso, null si está vacío o false si no es un paso conocido.
	 */
	private static function clean_routine_step( mixed $value ): string|false|null {
		if ( '' === $value ) {
			return null;
		}
		return is_string( $value ) && in_array( $value, self::STEPS, true ) ? $value : false;
	}

	/**
	 * Duración estimada en días enteros.
	 *
	 * @param mixed $value Valor recibido; vacío significa sin definir.
	 * @param bool  $trim Si se aceptan espacios alrededor; lo guardado debe estar ya en forma canónica.
	 * @return int|false|null Los días, null si está vacío o false si no es un entero entre el mínimo y el máximo.
	 */
	private static function clean_duration( mixed $value, bool $trim = true ): int|false|null {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$text = $trim ? trim( $value ) : $value;
		if ( '' === $text ) {
			return null;
		}
		if ( 1 !== preg_match( '/^[0-9]{1,3}$/D', $text ) ) {
			return false;
		}
		$days = (int) $text;
		return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS ? $days : false;
	}

	/**
	 * Ingredientes: uno por línea, con caracteres permitidos y sin forma de instrucción.
	 *
	 * @param mixed $value Texto recibido.
	 * @return list<string>|null Null si alguna línea no cumple.
	 */
	private static function clean_ingredients( mixed $value ): ?array {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_RAW || 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
			return null;
		}
		$items = array();
		$seen  = array();
		foreach ( self::split_ingredients( $value ) as $line ) {
			$line = preg_replace( '/[ \t]+/', ' ', trim( $line, " \t" ) );
			if ( ! is_string( $line ) ) {
				return null;
			}
			if ( '' === $line ) {
				continue;
			}
			if ( 1 !== preg_match( self::INGREDIENT, $line ) || mb_strlen( $line, 'UTF-8' ) > self::MAX_INGREDIENT || self::looks_like_instruction( $line ) ) {
				return null;
			}
			$key = mb_strtolower( $line, 'UTF-8' );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$items[]      = $line;
		}
		return count( $items ) > self::MAX_INGREDIENTS ? null : $items;
	}

	/**
	 * Sustitutos: identificadores de producto separados por coma, distintos del propio producto.
	 *
	 * @param mixed $value Texto recibido.
	 * @param int   $product_id Producto que recibe la ficha.
	 * @return list<int>|null
	 */
	private static function clean_substitutes( mixed $value, int $product_id ): ?array {
		if ( ! is_string( $value ) || strlen( $value ) > 200 ) {
			return null;
		}
		$ids = array();
		if ( '' === trim( $value ) ) {
			return $ids;
		}
		foreach ( explode( ',', $value ) as $token ) {
			$token = trim( $token );
			if ( 1 !== preg_match( '/^[0-9]{1,9}$/D', $token ) || (int) $token < 1 || (int) $token === $product_id ) {
				return null;
			}
			$ids[ (int) $token ] = (int) $token;
		}
		$ids = array_values( $ids );
		return count( $ids ) > self::MAX_SUBSTITUTES ? null : $ids;
	}

	/**
	 * Separa una lista pegada por líneas, punto y coma o comas. Una coma entre dos dígitos («1,2-Hexanediol») y
	 * lo que va entre paréntesis no se divide.
	 *
	 * @param string $text Texto ya comprobado como UTF-8 sin control.
	 * @return list<string>
	 */
	private static function split_ingredients( string $text ): array {
		$parts = array();
		$part  = '';
		$depth = 0;
		$chars = preg_split( '//u', str_replace( array( "\r\n", "\r" ), "\n", $text ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( (array) $chars as $index => $char ) {
			if ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char && $depth > 0 ) {
				--$depth;
			}
			$digits = ',' === $char && isset( $chars[ $index - 1 ], $chars[ $index + 1 ] ) && ctype_digit( $chars[ $index - 1 ] ) && ctype_digit( $chars[ $index + 1 ] );
			if ( "\n" === $char || ( 0 === $depth && ( ';' === $char || ( ',' === $char && ! $digits ) ) ) ) {
				$parts[] = $part;
				$part    = '';
				continue;
			}
			$part .= $char;
		}
		$parts[] = $part;
		return $parts;
	}

	/**
	 * Combina el filtro de fichas incompletas con otro filtro de metadatos de la misma consulta.
	 *
	 * @param array<int|string,mixed> $meta_query Filtro que ya existe, o vacío.
	 * @return array<int|string,mixed>
	 */
	public static function merge_incomplete_filter( array $meta_query ): array {
		$incomplete = self::incomplete_query_args()['meta_query'];
		return array() === $meta_query ? $incomplete : array(
			'relation' => 'AND',
			$meta_query,
			$incomplete,
		);
	}

	/**
	 * Un sustituto debe existir como producto vendible, aunque hoy esté en borrador.
	 *
	 * @param int $id Producto.
	 */
	private static function exists_as_product( int $id ): bool {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : false;
		return $product instanceof \WC_Product && in_array( $product->get_type(), array( 'simple', 'variable' ), true ) && 'trash' !== $product->get_status();
	}
}

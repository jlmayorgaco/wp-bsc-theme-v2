<?php
/**
 * Encargo estructurado de una clienta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Loyalty;

use BSC\Chat\Domain\Sales\RoutineQuestion;
use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Solicitud de un producto por encargo: qué, cuántas unidades, a quién contactar y qué abono se requiere.
 *
 * Es una solicitud para el equipo, no una venta: no tiene precio ni fecha de llegada, porque eso lo confirma una
 * asesora. Todo se valida al construir, así que un valor de este tipo ya es seguro de guardar y de citar:
 *
 * - Producto: una referencia de catálogo (entero positivo) con su nombre de catálogo saneado, o un nombre libre corto
 *   con letras, cifras y unos pocos signos. El nombre libre no lleva marcado, URL, correos, marcadores de plantilla ni
 *   saltos de línea. Ambos se guardan normalizados (NFKC): el ancho completo pasa a normal y las tildes sueltas se unen.
 * - Cantidad: entero de 1 a {@see self::MAX_QUANTITY}.
 * - Abono requerido: nulo si la regla no lo define; si no, un entero positivo en centavos con tope.
 * - Contacto, uno solo: una clienta verificada (`customer_id`) o un teléfono colombiano **no verificado** con la
 *   autorización explícita de la clienta. Nunca los dos, para que un dato escrito en el chat no se mezcle con una
 *   identidad comprobada.
 */
final readonly class SpecialOrder {
	/** Tope de unidades por encargo. Más que esto lo valora una asesora, no el chat. */
	public const MAX_QUANTITY = 10;

	/** Longitud máxima del nombre del producto. */
	public const MAX_NAME = 80;

	/** Longitud máxima del nombre de contacto. */
	public const MAX_CONTACT_NAME = 60;

	/** Tope del abono, en centavos (mil millones de pesos): lo que lo supere es un dato corrupto. */
	public const MAX_DEPOSIT_CENTS = 100_000_000_000;

	/**
	 * Caracteres permitidos en un nombre libre: los de NEG01 más el apóstrofo y el «&». Lo demás (`<`, `>`, `;`, `{`,
	 * `$`, `@`, `#`, corchetes) no entra. NEG01 todavía no admite `'` ni `&`: deuda de alinearlo.
	 */
	private const NAME_CHARS = '/^\p{L}[\p{L}\p{N} .,+()\/%&\'’-]{1,79}$/uD';

	/** Tilde, diéresis y virgulilla sueltas unidas a su letra (NFC) para el español, cuando no hay `intl`. */
	private const COMPOSED = array(
		"A\u{0301}" => 'Á',
		"E\u{0301}" => 'É',
		"I\u{0301}" => 'Í',
		"O\u{0301}" => 'Ó',
		"U\u{0301}" => 'Ú',
		"U\u{0308}" => 'Ü',
		"N\u{0303}" => 'Ñ',
		"a\u{0301}" => 'á',
		"e\u{0301}" => 'é',
		"i\u{0301}" => 'í',
		"o\u{0301}" => 'ó',
		"u\u{0301}" => 'ú',
		"u\u{0308}" => 'ü',
		"n\u{0303}" => 'ñ',
	);

	/** Dominios de primer nivel que delatan una dirección web escrita sin «http». */
	private const TLD = '/(?:^|[^\p{L}\p{N}])[\p{L}\p{N}-]+\.(?:com|co|net|org|io|me|shop|store|ly|link|app|xyz|info|biz|site|online|ru|cn|tk|ml)\b/iu';

	/**
	 * Valida y construye el encargo.
	 *
	 * @param string            $thread_id Hilo de la conversación.
	 * @param int|null          $product_ref Referencia de catálogo, o nulo si es un nombre libre.
	 * @param string            $product_name Nombre del producto ya limpio.
	 * @param int               $quantity Unidades, de 1 a el tope.
	 * @param int|null          $deposit_cents Abono requerido en centavos, o nulo si no está definido.
	 * @param int|null          $customer_id Clienta verificada, o nulo si el contacto es un teléfono.
	 * @param string|null       $phone Teléfono colombiano normalizado (`+57` y diez dígitos), o nulo.
	 * @param string|null       $contact_name Nombre de contacto opcional; solo con teléfono.
	 * @param bool              $consent Autorización explícita para contactar a ese teléfono.
	 * @param DateTimeImmutable $created_at Momento de la solicitud.
	 * @param DateTimeImmutable $expires_at Fin de la retención de los datos.
	 * @throws InvalidArgumentException Si algún dato incumple una regla.
	 */
	public function __construct(
		public string $thread_id,
		public ?int $product_ref,
		public string $product_name,
		public int $quantity,
		public ?int $deposit_cents,
		public ?int $customer_id,
		#[SensitiveParameter] public ?string $phone,
		#[SensitiveParameter] public ?string $contact_name,
		public bool $consent,
		public DateTimeImmutable $created_at,
		public DateTimeImmutable $expires_at
	) {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread_id ) ) {
			throw new InvalidArgumentException( 'invalid_thread' );
		}
		if ( null !== $product_ref && $product_ref < 1 ) {
			throw new InvalidArgumentException( 'invalid_product' );
		}
		if ( ( null === $product_ref ? self::clean_product( $product_name ) : self::clean_catalog_name( $product_name ) ) !== $product_name ) {
			throw new InvalidArgumentException( 'invalid_product' );
		}
		if ( $quantity < 1 || $quantity > self::MAX_QUANTITY ) {
			throw new InvalidArgumentException( 'invalid_quantity' );
		}
		if ( null !== $deposit_cents && ( $deposit_cents < 1 || $deposit_cents > self::MAX_DEPOSIT_CENTS ) ) {
			throw new InvalidArgumentException( 'invalid_deposit' );
		}
		if ( ( null === $customer_id ) === ( null === $phone ) || ( null !== $customer_id && $customer_id < 1 ) ) {
			throw new InvalidArgumentException( 'invalid_contact' );
		}
		if ( null !== $phone && ( 1 !== preg_match( '/^\+57(?:3[0-5][0-9]{8}|60[1-8][0-9]{7})$/D', $phone ) || ! $consent ) ) {
			throw new InvalidArgumentException( 'invalid_contact' );
		}
		if ( null !== $contact_name && ( null === $phone || self::clean_contact_name( $contact_name ) !== $contact_name ) ) {
			throw new InvalidArgumentException( 'invalid_contact_name' );
		}
		if ( $expires_at <= $created_at ) {
			throw new InvalidArgumentException( 'invalid_retention' );
		}
	}

	/** Verdadero solo si el contacto es una clienta con identidad comprobada. */
	public function verified(): bool {
		return null !== $this->customer_id;
	}

	/**
	 * Clave de repetición: el mismo hilo y el mismo producto canónico son el mismo encargo.
	 *
	 * El producto es su nombre sin tildes ni mayúsculas, tanto si llegó por referencia (nombre de catálogo) como si lo
	 * escribió la clienta: la referencia 12 y «Mascarilla de arroz» son lo mismo. La cantidad y el contacto no entran:
	 * cambiarlos actualiza el encargo pendiente.
	 */
	public function key(): string {
		return $this->thread_id . '|' . preg_replace( '/\s+/u', ' ', RoutineQuestion::fold( $this->product_name ) );
	}

	/**
	 * Limpia un nombre libre de producto: normalizado (NFC para validar, NFKC para guardar), con espacios simples y solo
	 * caracteres permitidos. Nulo si no es un nombre válido.
	 *
	 * Es la parte estructural del filtro. La parte semántica (promesas de equivalencia e instrucciones) la aplica la
	 * capa de aplicación con el mismo criterio que NEG01.
	 *
	 * @param mixed $value Valor recibido.
	 */
	public static function clean_product( mixed $value ): ?string {
		$name = self::compose( $value, false );
		if ( null === $name || ! self::name_ok( $name ) ) {
			return null;
		}
		$name = self::compose( $name, true );
		return null !== $name && self::name_ok( $name ) ? $name : null;
	}

	/**
	 * Sanea un nombre que viene del catálogo de la tienda, que es la fuente: sin controles, caracteres bidireccionales
	 * ni marcado, normalizado, con espacios simples y recortado a la longitud máxima. Nulo si no queda un nombre.
	 *
	 * @param mixed $value Nombre de catálogo.
	 */
	public static function clean_catalog_name( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 8 * self::MAX_NAME || 1 !== preg_match( '//u', $value ) ) {
			return null;
		}
		$name = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{00AD}]/u', ' ', $value );
		$name = (string) preg_replace( '/<[^>]*>|[<>{}\[\]]/u', ' ', $name );
		$name = self::compose( $name, true );
		if ( null === $name ) {
			return null;
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		if ( mb_strlen( $name, 'UTF-8' ) > self::MAX_NAME ) {
			$name = rtrim( mb_substr( $name, 0, self::MAX_NAME, 'UTF-8' ) );
		}
		return mb_strlen( $name, 'UTF-8' ) >= 2 ? $name : null;
	}

	/**
	 * Comprueba la forma de un nombre libre ya normalizado.
	 *
	 * @param string $name Nombre.
	 */
	private static function name_ok( string $name ): bool {
		return 1 === preg_match( self::NAME_CHARS, $name ) && 1 !== preg_match( self::TLD, $name ) && 1 !== preg_match( '/\bwww\b/iu', $name );
	}

	/**
	 * Normaliza un texto libre: NFC para validar (une las tildes sueltas) y, con `$compat`, NFKC para guardar (el ancho
	 * completo pasa a normal). Sin la extensión `intl` une las tildes del español y convierte el ancho completo a mano.
	 * Rechaza controles, UTF-8 inválido y textos largos; recorta y junta los espacios.
	 *
	 * @param mixed $value Valor recibido.
	 * @param bool  $compat Verdadero para NFKC.
	 * @return string|null Texto normalizado o nulo si no es válido.
	 */
	private static function compose( mixed $value, bool $compat ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 8 * self::MAX_NAME || 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return null;
		}
		if ( class_exists( \Normalizer::class ) ) {
			$done = \Normalizer::normalize( $value, $compat ? \Normalizer::FORM_KC : \Normalizer::FORM_C );
			$text = is_string( $done ) ? $done : $value;
		} else {
			$text = strtr( $value, self::COMPOSED );
			if ( $compat ) {
				$text = (string) preg_replace_callback(
					'/[\x{FF01}-\x{FF5E}]/u',
					static fn( array $char ): string => chr( (int) mb_ord( $char[0], 'UTF-8' ) - 0xFEE0 ),
					$text
				);
			}
		}
		return trim( (string) preg_replace( '/ +/u', ' ', $text ) );
	}

	/**
	 * Limpia el nombre de contacto. Nulo si no es válido.
	 *
	 * @param mixed $value Valor recibido.
	 */
	public static function clean_contact_name( #[SensitiveParameter] mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
			return null;
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		return 1 === preg_match( '/^\p{L}[\p{L} .\'’-]{0,' . ( self::MAX_CONTACT_NAME - 1 ) . '}$/uD', $name ) ? $name : null;
	}

	/**
	 * Interpreta la cantidad: un entero o una cadena de dígitos exactos, sin ceros a la izquierda ni espacios.
	 *
	 * @param mixed $value Valor recibido.
	 * @return int|null De 1 a el tope, o nulo.
	 */
	public static function parse_quantity( mixed $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,2}$/D', $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= 1 && $value <= self::MAX_QUANTITY ? $value : null;
	}
}

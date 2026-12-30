<?php
/**
 * Imagen descargada para revisión.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use SensitiveParameter;

/** Imagen descargada en memoria. Nunca se escribe en disco ni en la base de datos. */
final readonly class ImageClip {
	/** Tipos de imagen que se revisan. Nada más (ni SVG, ni GIF animado, ni documentos). */
	public const ALLOWED = array( 'image/jpeg', 'image/png', 'image/webp' );

	/**
	 * Tamaño en bytes.
	 *
	 * @var int
	 */
	public int $size;

	/**
	 * Guarda los bytes y el tipo ya comprobado contra el contenido.
	 *
	 * @param string $bytes Contenido de la imagen.
	 * @param string $mime Tipo real, deducido de los bytes.
	 */
	public function __construct( #[SensitiveParameter] public string $bytes, public string $mime ) {
		$this->size = strlen( $bytes );
	}

	/**
	 * Deduce el tipo real por las firmas de los primeros bytes, sin fiarse de lo que declare el canal.
	 *
	 * @param string $bytes Contenido.
	 * @return string|null Tipo permitido o nulo si no es una imagen admitida.
	 */
	public static function sniff( #[SensitiveParameter] string $bytes ): ?string {
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( str_starts_with( $bytes, "\x89PNG\r\n\x1A\n" ) ) {
			return 'image/png';
		}
		if ( strlen( $bytes ) >= 12 && str_starts_with( $bytes, 'RIFF' ) && 'WEBP' === substr( $bytes, 8, 4 ) ) {
			return 'image/webp';
		}
		return null;
	}

	/**
	 * Quita parámetros y pasa a minúsculas.
	 *
	 * @param string $mime Tipo declarado.
	 */
	public static function base_type( string $mime ): string {
		return strtolower( trim( explode( ';', $mime, 2 )[0] ) );
	}

	/**
	 * Indica si el tipo declarado está en la lista permitida.
	 *
	 * @param string $mime Tipo declarado.
	 */
	public static function is_allowed( string $mime ): bool {
		return in_array( self::base_type( $mime ), self::ALLOWED, true );
	}

	/** Evita que un volcado de depuración muestre la imagen. */
	public function __debugInfo(): array {
		return array(
			'mime' => $this->mime,
			'size' => $this->size,
		);
	}
}

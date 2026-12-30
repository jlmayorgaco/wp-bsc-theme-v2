<?php
/**
 * AudioClip.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

use SensitiveParameter;

/** Audio descargado en memoria. Nunca se escribe en disco ni en la base de datos. */
final readonly class AudioClip {
	/** Tipos de audio que envía Meta: ogg/opus, mpeg, mp4/aac y amr. */
	public const ALLOWED = array( 'audio/ogg', 'audio/opus', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr' );

	/**
	 * Tamaño en bytes.
	 *
	 * @var int
	 */
	public int $size;

	/**
	 * Guarda los bytes y el tipo sin parámetros.
	 *
	 * @param string $bytes Contenido del audio.
	 * @param string $mime Tipo de medio, con o sin parámetros.
	 */
	public function __construct( #[SensitiveParameter] public string $bytes, public string $mime ) {
		$this->size = strlen( $bytes );
	}

	/**
	 * Quita parámetros como codecs y pasa a minúsculas.
	 *
	 * @param string $mime Tipo de medio declarado.
	 */
	public static function base_type( string $mime ): string {
		return strtolower( trim( explode( ';', $mime, 2 )[0] ) );
	}

	/**
	 * Indica si el tipo está en la lista permitida.
	 *
	 * @param string $mime Tipo de medio declarado.
	 */
	public static function is_allowed( string $mime ): bool {
		return in_array( self::base_type( $mime ), self::ALLOWED, true );
	}

	/** Evita que un volcado de depuración muestre el audio. */
	public function __debugInfo(): array {
		return array(
			'mime' => $this->mime,
			'size' => $this->size,
		);
	}
}

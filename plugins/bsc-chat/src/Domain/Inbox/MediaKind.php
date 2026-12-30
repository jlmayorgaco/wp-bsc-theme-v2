<?php
/**
 * Clase de contenido recibido que no es texto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

/** Tratamiento definido para cada tipo de mensaje multimedia entrante. */
enum MediaKind: string {
	case Voice    = 'voice';
	case Image    = 'image';
	case Video    = 'video';
	case Sticker  = 'sticker';
	case Reaction = 'reaction';
	case Location = 'location';
	case Document = 'document';
	case Unknown  = 'unknown';

	/**
	 * Traduce el tipo declarado por el canal; lo no reconocido se trata como desconocido.
	 *
	 * @param string $type Tipo del canal (por ejemplo audio, image, sticker, reaction).
	 */
	public static function from_type( string $type ): self {
		$type = strtolower( trim( $type ) );
		return match ( true ) {
			strlen( $type ) > 32 => self::Unknown,
			in_array( $type, array( 'audio', 'voice', 'ptt', 'voice_note' ), true ) => self::Voice,
			in_array( $type, array( 'image', 'photo', 'picture' ), true ) => self::Image,
			in_array( $type, array( 'video', 'video_note' ), true ) => self::Video,
			'sticker' === $type => self::Sticker,
			'reaction' === $type => self::Reaction,
			'location' === $type => self::Location,
			in_array( $type, array( 'document', 'file' ), true ) => self::Document,
			default => self::Unknown,
		};
	}

	/**
	 * Indica si el contenido exige que una persona lo vea.
	 * Un sticker o una reacción son gestos sin petición y no derivan.
	 */
	public function needs_human(): bool {
		return ! in_array( $this, array( self::Sticker, self::Reaction ), true ); // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
	}

	/**
	 * Clave del texto aprobado; nula cuando no se responde.
	 */
	public function reply_key(): ?string {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
			self::Voice => 'media-voice',
			self::Sticker, self::Reaction => null,
			default => 'media-image',
		};
	}

	/**
	 * Motivo corto de espera para la bandeja Por revisar.
	 */
	public function reason(): string {
		return 'media_' . $this->value; // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
	}
}

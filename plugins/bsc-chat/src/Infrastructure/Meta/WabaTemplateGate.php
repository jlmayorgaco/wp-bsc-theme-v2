<?php
/**
 * Control local de plantillas por cuenta de WhatsApp.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Workshops\SeatTemplate;
use Closure;
use Throwable;

/** Lee una instantánea del registro de la WABA solicitada. Nunca llama a Meta. */
final class WabaTemplateGate {
	/** @param Closure $read fn(string $waba): ?array Devuelve waba_id y templates por nombre. */
	public function __construct( private readonly Closure $read ) {}

	/** Solo admite una plantilla aprobada de la categoría e idioma requeridos. */
	public function allows( string $waba, string $name, string $language, string $category, ?int $now = null ): bool {
		$now ??= time();
		if ( SeatTemplate::NAME !== $name || 'es_CO' !== $language || SeatTemplate::CATEGORY !== $category
			|| 1 !== preg_match( '/^[0-9]{1,30}$/D', $waba ) || ! TemplateRegistry::valid_name( $name )
			|| ! in_array( $category, array( 'MARKETING', 'UTILITY' ), true )
			|| 1 !== preg_match( '/^[a-z]{2}(?:_[A-Z]{2})?$/D', $language ) ) {
			return false;
		}
		try {
			$snapshot = ( $this->read )( $waba );
			if ( ! is_array( $snapshot ) || $waba !== ( $snapshot['waba_id'] ?? null )
				|| ! is_int( $snapshot['checked_at'] ?? null ) || ! is_int( $snapshot['expires_at'] ?? null )
				|| $snapshot['checked_at'] > $now || $snapshot['expires_at'] <= $now
				|| $snapshot['expires_at'] - $snapshot['checked_at'] > GraphTemplateReader::TTL ) {
				return false;
			}
			$row = $snapshot['templates'][ $name ] ?? null;
			return is_array( $row ) && true === ( $row['send_allowed'] ?? null ) && $name === ( $row['name'] ?? null )
				&& $language === ( $row['language'] ?? null )
				&& $category === ( $row['category'] ?? null )
				&& TemplateRegistry::APPROVED === ( $row['status'] ?? null )
				&& is_string( $row['meta_id'] ?? null ) && '' !== $row['meta_id'];
		} catch ( Throwable ) {
			return false;
		}
	}
}

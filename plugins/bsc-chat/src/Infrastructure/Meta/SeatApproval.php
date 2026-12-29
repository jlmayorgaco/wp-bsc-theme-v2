<?php
/** Permiso de uso de la plantilla de cupos para una única conexión de WhatsApp. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Workshops\SeatTemplate;
use Closure;
use RuntimeException;

final readonly class SeatApproval {
	private const LANGUAGE = 'es_CO';
	private string $cache_key;

	public function __construct(
		private string $waba,
		private string $template_id,
		string $fingerprint,
		private Closure $read,
		private Closure $write,
		private Closure $forget
	) {
		if ( 1 !== preg_match( '/^[0-9]{1,30}$/D', $template_id ) || '' === $fingerprint ) {
			throw new RuntimeException( 'invalid_seat_config' );
		}
		$this->cache_key = 'bsc_chat_seat_' . hash( 'sha256', $waba . '|' . $template_id . '|' . $fingerprint . '|' . SeatTemplate::BODY );
	}

	public static function wordpress( string $waba, string $id, string $fingerprint ): self {
		return new self( $waba, $id, $fingerprint, get_transient(...), set_transient(...), delete_transient(...) );
	}

	/** La lista se consulta al enviar. No hay peticiones HTTP implícitas en una vista o en un webhook. */
	public function approved( int $now ): array {
		$snapshot = ( $this->read )( $this->cache_key );
		if ( ! is_array( $snapshot ) || ( $snapshot['templates'][ SeatTemplate::NAME ]['meta_id'] ?? null ) !== $this->template_id ) {
			return array();
		}
		$gate = new WabaTemplateGate( static fn( string $waba ): array => $snapshot );
		return $gate->allows( $this->waba, SeatTemplate::NAME, self::LANGUAGE, SeatTemplate::CATEGORY, $now )
			? array( SeatTemplate::NAME => self::LANGUAGE ) : array();
	}

	/** Solo el comando de sincronización recorre el catálogo de Meta. */
	public function refresh( GraphTemplateReader $reader, string $version, #[\SensitiveParameter] string $token, int $now ): bool {
		( $this->forget )( $this->cache_key );
		$expected = array( 'id' => $this->template_id, 'language' => self::LANGUAGE, 'category' => SeatTemplate::CATEGORY );
		$snapshot = $reader->read( $this->waba, $version, $token, array( SeatTemplate::NAME => $expected ), $now );
		if ( ! ( $this->write )( $this->cache_key, $snapshot, GraphTemplateReader::TTL ) ) {
			throw new RuntimeException( 'template_sync_unavailable' );
		}
		return array() !== $this->approved( $now );
	}
}

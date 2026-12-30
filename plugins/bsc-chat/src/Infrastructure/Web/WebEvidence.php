<?php
/** Evidencia mínima del canal web real. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
use Closure;
use RuntimeException;
use Throwable;

/** Solo conserva fechas. El llamador habilita exclusivamente el modo supervisado real. */
final readonly class WebEvidence {
	public const KEY = 'bsc_chat_web_evidence_v1';
	private const TTL = 86400;

	public function __construct( private Closure $enabled, private Closure $read, private Closure $write, private Closure $now ) {}

	public static function wordpress( Closure $enabled ): self {
		// Una copia de la base de datos en otro dominio debe demostrar su propia conexión.
		$key = static fn(): string => self::KEY . '_' . hash( 'sha256', (string) home_url( '/' ) );
		return new self(
			$enabled,
			static fn(): mixed => get_option( $key(), array() ),
			static fn( array $value ) => self::save( $key(), $value ),
			static fn(): int => time()
		);
	}

	/** Evita perder una fecha cuando entrada y salida se confirman simultáneamente. */
	private static function save( string $option, array $value ): void {
		global $wpdb;
		$lock = hash( 'sha256', $option );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			throw new RuntimeException( 'web_evidence_unavailable' );
		}
		try {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$old = get_option( $option, array() );
			$merged = array();
			foreach ( array( 'last_inbound_at', 'last_outbound_at' ) as $key ) {
				$before = is_array( $old ) && is_int( $old[ $key ] ?? null ) ? $old[ $key ] : 0;
				$after = is_int( $value[ $key ] ?? null ) ? $value[ $key ] : 0;
				if ( max( $before, $after ) > 0 && max( $before, $after ) <= time() ) { $merged[ $key ] = max( $before, $after ); }
			}
			if ( ! update_option( $option, $merged, false ) && get_option( $option, null ) !== $merged ) {
				throw new RuntimeException( 'web_evidence_unavailable' );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Invocar después de aceptar durablemente una entrada autenticada por sesión. */
	public function received(): void { $this->record( 'last_inbound_at' ); }

	/** Invocar después de publicar la respuesta en la bandeja web. */
	public function accepted( DeliveryResult $result ): void {
		if ( Delivery::Sent === $result->delivery && is_string( $result->remote_id ) && 1 === preg_match( '/^web:[a-f0-9]{16}:[1-9][0-9]*$/D', $result->remote_id ) ) {
			$this->record( 'last_outbound_at' );
		}
	}

	/** Hechos para el checklist, sin identificadores ni contenido. */
	public function facts( bool $pause_covers ): array {
		$out = array( 'pause_covers' => $pause_covers, 'last_inbound_at' => null, 'last_outbound_at' => null );
		try {
			if ( ! ( $this->enabled )() ) { return $out; }
			$data = ( $this->read )();
			$now = ( $this->now )();
			foreach ( array( 'last_inbound_at', 'last_outbound_at' ) as $key ) {
				$at = is_array( $data ) ? ( $data[ $key ] ?? null ) : null;
				if ( is_int( $at ) && $at > 0 && $at <= $now && $now - $at < self::TTL ) { $out[ $key ] = gmdate( 'Y-m-d\TH:i:s\Z', $at ); }
			}
		} catch ( Throwable $error ) { unset( $error ); }
		return $out;
	}

	private function record( string $key ): void {
		try {
			if ( ! ( $this->enabled )() ) { return; }
			$old = ( $this->read )();
			$now = ( $this->now )();
			if ( ! is_int( $now ) || $now < 1 ) { return; }
			// Solo se preservan fechas conocidas y válidas.
			$values = array();
			foreach ( array( 'last_inbound_at', 'last_outbound_at' ) as $field ) {
				$at = is_array( $old ) ? ( $old[ $field ] ?? null ) : null;
				if ( is_int( $at ) && $at > 0 && $at <= $now ) { $values[ $field ] = $at; }
			}
			$values[ $key ] = $now;
			( $this->write )( $values );
		} catch ( Throwable $error ) { unset( $error ); }
	}
}

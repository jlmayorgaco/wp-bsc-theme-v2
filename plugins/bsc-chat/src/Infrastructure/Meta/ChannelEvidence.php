<?php
/**
 * Evidencia local de verificación y recepción de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use Closure;
use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Domain\Inbox\Delivery;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Guarda únicamente tiempos y códigos de evidencia. El llamador debe autenticar
 * el reto y el lote y confirmar su ingestión antes de registrar los hechos.
 */
final class ChannelEvidence {
	/** @var Closure(string):mixed */
	private Closure $read;
	/** @var Closure(string,array<string,int>):void */
	private Closure $write;
	/** @var Closure():int */
	private Closure $now;

	/**
	 * @param callable $read Lee una opción por nombre.
	 * @param callable $write Guarda una opción o lanza una excepción.
	 * @param callable $now Segundos UTC.
	 * @param int $ttl Vigencia máxima en segundos de la entrada autenticada.
	 */
	public function __construct( callable $read, callable $write, callable $now, private int $ttl = 86400 ) {
		if ( $ttl < 1 ) {
			throw new InvalidArgumentException( 'invalid_evidence_ttl' );
		}
		$this->read = Closure::fromCallable( $read );
		$this->write = Closure::fromCallable( $write );
		$this->now = Closure::fromCallable( $now );
	}

	/** Almacén de opciones de WordPress, sin carga automática. */
	public static function wordpress( int $ttl = 86400 ): self {
		return new self(
			static fn( string $key ): mixed => get_option( $key, null ),
			self::save_latest( ... ),
			static fn(): int => time(),
			$ttl
		);
	}

	/** Serializa los webhooks de una misma cuenta y relee bajo el bloqueo, incluso con caché persistente. */
	private static function save_latest( string $key, array $value ): void {
		global $wpdb;
		$lock = hash( 'sha256', $key );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) ) {
			throw new RuntimeException( 'evidence_lock_failed' );
		}
		try {
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$previous = get_option( $key, null );
			if ( is_int( $previous['at'] ?? null ) && $previous['at'] >= $value['at'] && $previous['at'] <= time() ) {
				return;
			}
			if ( ! update_option( $key, $value, false ) && get_option( $key, null ) !== $value ) {
				throw new RuntimeException( 'evidence_write_failed' );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Huella autenticada de la configuración efectiva. Incluir versión, cuenta,
	 * destino, credenciales y secreto de verificación de cada canal.
	 *
	 * @param array<string,string> $config Configuración completa del canal.
	 * @param string $key Clave privada estable para HMAC.
	 */
	public static function fingerprint( #[\SensitiveParameter] array $config, #[\SensitiveParameter] string $key ): string {
		if ( strlen( $key ) < 32 || array() === $config ) {
			throw new InvalidArgumentException( 'invalid_evidence_configuration' );
		}
		foreach ( $config as $name => $value ) {
			if ( ! is_string( $name ) || ! is_string( $value ) || '' === $value ) {
				throw new InvalidArgumentException( 'invalid_evidence_configuration' );
			}
		}
		ksort( $config );
		return hash_hmac( 'sha256', json_encode( $config, JSON_THROW_ON_ERROR ), $key );
	}

	/** Registrar después de validar el reto y antes de responder a Meta. */
	public function verified( string $channel, string $account, string $fingerprint ): void {
		$this->record( $channel, $account, $fingerprint, 'challenge' );
	}

	/**
	 * Registra únicamente una aceptación confirmada por Graph para esta configuración.
	 * El llamador debe vincular la configuración efectiva del transporte con la huella.
	 */
	public function accepted( string $channel, string $account, string $fingerprint, DeliveryResult $result ): void {
		if ( Delivery::Sent !== $result->delivery || null === $result->remote_id
			|| 1 !== preg_match( '#^[a-zA-Z0-9_.:/+=-]{1,300}$#D', $result->remote_id ) ) {
			return;
		}
		$this->record( $channel, $account, $fingerprint, 'outbound' );
	}

	/**
	 * Registrar solo después de verificar la firma, validar cuenta y confirmar
	 * la ingestión durable de al menos un mensaje entrante que abre turno.
	 *
	 * @param list<\BSC\Chat\Application\Data\ChannelEvent> $events Lote aceptado.
	 */
	public function received( string $channel, string $account, string $fingerprint, array $events ): void {
		$now    = ( $this->now )();
		$latest = 0;
		foreach ( $events as $item ) {
			if ( $item instanceof \BSC\Chat\Application\Data\ChannelEvent
				&& $item->event->channel === $channel && $item->event->account === $account
				&& 'message.text' === $item->kind && $item->opens_turn ) {
				$at = $item->event->occurred_at->getTimestamp();
				// Repetir un webhook antiguo no renueva la evidencia.
				if ( $at > 0 && $at <= $now && $now - $at < $this->ttl ) {
					$latest = max( $latest, $at );
				}
			}
		}
		if ( $latest > 0 ) {
			$this->record( $channel, $account, $fingerprint, 'inbound', $latest );
		}
	}

	/**
	 * Estado conservador para operaciones. Un reto solo nunca permite reanudar.
	 *
	 * @return array{connected:bool,inbound:bool,checked_at:string,review:bool,challenge_at:?string,inbound_at:?string,outbound_at:?string,reason:string}
	 */
	public function status( string $channel, string $account, string $fingerprint ): array {
		$base = $this->base( $channel, $account, $fingerprint );
		$now = ( $this->now )();
		$challenge = null;
		$inbound = null;
		$outbound = null;
		$invalid = false;
		try {
			foreach ( array( 'challenge', 'inbound', 'outbound' ) as $kind ) {
				$row = ( $this->read )( $base . '_' . $kind );
				if ( null === $row || false === $row ) {
					continue;
				}
				if ( ! is_array( $row ) || ! is_int( $row['at'] ?? null ) || $row['at'] < 1 || $row['at'] > $now ) {
					$invalid = true;
					continue;
				}
				if ( 'challenge' === $kind ) {
					$challenge = $row['at'];
				} elseif ( 'inbound' === $kind ) {
					$inbound = $row['at'];
				} else {
					$outbound = $row['at'];
				}
			}
		} catch ( Throwable ) {
			$invalid = true;
		}
		// Meta verifica el reto al suscribir, sin renovarlo diariamente. La huella
		// invalida ese reto si cambia la configuración y la entrada sí debe ser reciente.
		$connected = ! $invalid && null !== $challenge;
		$received = $connected && null !== $inbound && $now - $inbound < $this->ttl;
		return array(
			'connected' => $connected,
			'inbound' => $received,
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'review' => ! $received,
			'challenge_at' => null === $challenge ? null : gmdate( 'Y-m-d\TH:i:s\Z', $challenge ),
			'inbound_at' => null === $inbound ? null : gmdate( 'Y-m-d\TH:i:s\Z', $inbound ),
			'outbound_at' => null === $outbound || $now - $outbound >= $this->ttl ? null : gmdate( 'Y-m-d\TH:i:s\Z', $outbound ),
			'reason' => $invalid ? 'storage_unavailable' : ( ! $connected ? 'challenge_missing_or_expired' : ( ! $received ? 'inbound_missing_or_expired' : 'verified' ) ),
		);
	}

	private function record( string $channel, string $account, string $fingerprint, string $kind, ?int $at = null ): void {
		$key = $this->base( $channel, $account, $fingerprint ) . '_' . $kind;
		$now = ( $this->now )();
		if ( $now < 1 ) {
			throw new RuntimeException( 'invalid_evidence_clock' );
		}
		$at       ??= $now;
		$previous   = ( $this->read )( $key );
		if ( is_int( $previous['at'] ?? null ) && $previous['at'] <= $now && $previous['at'] >= $at ) {
			return;
		}
		( $this->write )( $key, array( 'at' => $at ) );
	}

	/** Nombres opacos separados por tipo de evidencia y configuración. */
	private function base( string $channel, string $account, string $fingerprint ): string {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			|| 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $account )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ) {
			throw new InvalidArgumentException( 'invalid_evidence_scope' );
		}
		return 'bsc_chat_meta_evidence_' . hash( 'sha256', $channel . '|' . $account . '|' . $fingerprint );
	}
}

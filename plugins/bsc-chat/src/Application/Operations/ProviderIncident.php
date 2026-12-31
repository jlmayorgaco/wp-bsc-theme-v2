<?php
/**
 * Registro de caídas de proveedor sin datos personales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeZone;
use Throwable;

/**
 * Anota que un proveedor falló durante un turno (SIM06): qué proveedor, con qué código y en qué hilo, nada más.
 *
 * El registro nunca lleva el texto de la clienta, su nombre, teléfono, correo, importes ni el mensaje de la excepción: solo
 * un proveedor de una lista cerrada, un código corto y una referencia del hilo derivada con SHA-256 (no reversible ni
 * enlazable con el identificador interno sin la sal fija). Un fallo del destino se contiene: anotar una caída nunca
 * provoca otra ni cambia la respuesta del turno.
 *
 * Apagado por defecto: el módulo solo lo conecta con la constante `BSC_CHAT_PROVIDER_INCIDENTS` en verdadero.
 */
final class ProviderIncident {
	/** Proveedores que se pueden anotar. */
	public const PROVIDERS = array( 'ai', 'store', 'meta', 'payments', 'carrier' );

	/**
	 * Destino del registro.
	 *
	 * @var Closure(array{provider:string,reason:string,thread_ref:string,at:string}):void
	 */
	private Closure $sink;

	/**
	 * Recibe el destino y el reloj.
	 *
	 * @param callable $sink Recibe el registro saneado.
	 * @param Clock    $clock Reloj UTC.
	 */
	public function __construct( callable $sink, private readonly Clock $clock ) {
		$this->sink = Closure::fromCallable( $sink );
	}

	/**
	 * Anota una caída. No lanza.
	 *
	 * @param string $provider Uno de `PROVIDERS`; cualquier otro se descarta.
	 * @param string $reason Código (`^[a-z0-9_]{1,40}$`); cualquier otro queda como `unknown`.
	 * @param string $thread Hilo del turno; solo sale su huella.
	 * @return bool Si el registro llegó al destino.
	 */
	public function record( string $provider, string $reason, string $thread ): bool {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			return false;
		}
		try {
			( $this->sink )(
				array(
					'provider'   => $provider,
					'reason'     => 1 === preg_match( '/^[a-z0-9_]{1,40}$/D', $reason ) ? $reason : 'unknown',
					'thread_ref' => self::reference( $thread ),
					'at'         => $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				)
			);
			return true;
		} catch ( Throwable $error ) {
			unset( $error );
			return false;
		}
	}

	/**
	 * Huella corta del hilo, estable entre registros del mismo hilo.
	 *
	 * @param string $thread Identificador del hilo.
	 */
	public static function reference( string $thread ): string {
		return substr( hash( 'sha256', 'bsc-chat-incident|' . $thread ), 0, 16 );
	}
}

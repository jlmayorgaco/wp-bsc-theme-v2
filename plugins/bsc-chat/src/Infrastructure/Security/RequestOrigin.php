<?php
/**
 * Origen de red de una petición pública, sin guardar la IP en claro.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Security;

use Closure;
use InvalidArgumentException;

/**
 * Resuelve la IP del cliente y la reduce a una clave opaca para las cuotas.
 *
 * Solo se confía en `X-Forwarded-For` cuando la conexión directa llega desde un proxy configurado de forma
 * explícita (IP o CIDR). Una cabecera reenviada por cualquier otro origen se ignora, así que no sirve para
 * suplantar la identidad de otra visitante ni para esquivar un límite.
 */
final class RequestOrigin {
	/** Clave de las peticiones sin origen válido: comparten una cubeta propia, nunca la de otra visitante. */
	public const UNKNOWN = 'unknown';

	/**
	 * Proxies de confianza como pares dirección binaria y bits de prefijo.
	 *
	 * @var list<array{0:string,1:int}>
	 */
	private array $trusted = array();

	/**
	 * Huella opaca de un valor.
	 *
	 * @var Closure(string):string
	 */
	private Closure $digest;

	/**
	 * Configura los proxies de confianza.
	 *
	 * @param list<string>          $trusted_proxies IP o CIDR de los proxies propios. Vacío: ninguno.
	 * @param (callable(string):string)|null $digest Huella con secreto del sitio. Sin ella se usa SHA-256 simple.
	 * @throws InvalidArgumentException Si una entrada no es una IP o un CIDR válido.
	 */
	public function __construct( array $trusted_proxies = array(), ?callable $digest = null ) {
		foreach ( $trusted_proxies as $entry ) {
			$parsed = is_string( $entry ) ? self::parse_range( trim( $entry ) ) : null;
			if ( null === $parsed ) {
				throw new InvalidArgumentException( 'invalid_trusted_proxy' );
			}
			$this->trusted[] = $parsed;
		}
		$this->digest = null === $digest ? static fn( string $value ): string => hash( 'sha256', $value ) : Closure::fromCallable( $digest );
	}

	/**
	 * Lista de proxies desde una cadena separada por comas. Las entradas inválidas se descartan.
	 *
	 * @param string $list Valor de configuración.
	 * @return list<string>
	 */
	public static function proxies( string $list ): array {
		$out = array();
		foreach ( explode( ',', $list ) as $entry ) {
			$entry = trim( $entry );
			if ( '' !== $entry && null !== self::parse_range( $entry ) ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * IP del cliente: la conexión directa o, detrás de un proxy de confianza, la última dirección no confiable de la cadena.
	 *
	 * @param string|null $remote Dirección de la conexión (`REMOTE_ADDR`).
	 * @param string|null $forwarded Valor de `X-Forwarded-For`.
	 * @return string|null Dirección normalizada, o nulo si el origen no es válido.
	 */
	public function resolve( ?string $remote, ?string $forwarded = null ): ?string {
		$peer = self::normalize( $remote );
		if ( null === $peer || ! $this->is_trusted( $peer ) || null === $forwarded || '' === trim( $forwarded ) ) {
			return $peer;
		}
		$hops = array_reverse( array_map( 'trim', explode( ',', $forwarded ) ) );
		foreach ( $hops as $hop ) {
			$ip = self::normalize( $hop );
			if ( null === $ip ) {
				// Una cadena corrupta no se interpreta: manda la conexión directa.
				return $peer;
			}
			if ( ! $this->is_trusted( $ip ) ) {
				return $ip;
			}
		}
		return $peer;
	}

	/**
	 * Clave opaca de cuota. IPv6 se agrupa por /64, que es lo que controla una sola conexión doméstica.
	 *
	 * @param string|null $ip Dirección ya resuelta.
	 * @return string `unknown` o `ip:` más una huella.
	 */
	public function key( ?string $ip ): string {
		$ip = self::normalize( $ip );
		if ( null === $ip ) {
			return self::UNKNOWN;
		}
		$packed = (string) inet_pton( $ip );
		if ( 16 === strlen( $packed ) ) {
			$packed = substr( $packed, 0, 8 );
		}
		return 'ip:' . substr( ( $this->digest )( 'origin:' . bin2hex( $packed ) ), 0, 32 );
	}

	/**
	 * Normaliza una dirección o devuelve nulo.
	 *
	 * @param string|null $value Texto recibido.
	 */
	public static function normalize( ?string $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$value = trim( $value );
		if ( '' === $value || strlen( $value ) > 45 || false === filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return null;
		}
		$packed = inet_pton( $value );
		if ( false === $packed ) {
			return null;
		}
		// Una IPv4 mapeada en IPv6 es la misma conexión que la IPv4.
		if ( 16 === strlen( $packed ) && str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$packed = substr( $packed, 12 );
		}
		$text = inet_ntop( $packed );
		return false === $text ? null : $text;
	}

	/**
	 * Indica si la dirección pertenece a un proxy configurado.
	 *
	 * @param string $ip Dirección normalizada.
	 */
	private function is_trusted( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		foreach ( $this->trusted as [ $base, $bits ] ) {
			if ( strlen( $base ) === strlen( $packed ) && self::within( $packed, $base, $bits ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compara los primeros bits de dos direcciones empaquetadas.
	 *
	 * @param string $packed Dirección.
	 * @param string $base Red.
	 * @param int    $bits Prefijo.
	 */
	private static function within( string $packed, string $base, int $bits ): bool {
		$bytes = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $bytes ) !== substr( $base, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $base[ $bytes ] ) & $mask );
	}

	/**
	 * Interpreta una IP o un CIDR.
	 *
	 * @param string $entry Texto configurado.
	 * @return array{0:string,1:int}|null
	 */
	private static function parse_range( string $entry ): ?array {
		$parts = explode( '/', $entry, 2 );
		$ip    = self::normalize( $parts[0] );
		if ( null === $ip ) {
			return null;
		}
		$packed = (string) inet_pton( $ip );
		$max    = strlen( $packed ) * 8;
		if ( isset( $parts[1] ) ) {
			if ( 1 !== preg_match( '/^[0-9]{1,3}$/D', $parts[1] ) || (int) $parts[1] > $max ) {
				return null;
			}
			return array( $packed, (int) $parts[1] );
		}
		return array( $packed, $max );
	}
}

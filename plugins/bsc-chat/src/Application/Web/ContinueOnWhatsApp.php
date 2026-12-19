<?php
/**
 * Continuidad del chat web en WhatsApp.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Arma el enlace `wa.me` con el número oficial y un texto prellenado.
 *
 * El enlace solo lleva el número del negocio y el texto aprobado: ningún dato de la visitante, ni su teléfono, ni su
 * nombre, ni el hilo ni la sesión. Si hace falta reconocer después la conversación, el texto incluye un código corto
 * de un solo uso (ocho caracteres al azar, con letras y dígitos sin ambigüedad) que vence en una hora. El código no
 * se deriva de nada: el almacén guarda su huella y la sesión a la que apunta, y lo entrega una sola vez.
 *
 * El enlace no depende del horario: seguir por WhatsApp es válido a cualquier hora. Con el canal web apagado no se
 * lee ni se escribe nada.
 */
final class ContinueOnWhatsApp {
	/** Caracteres del código: sin I, L, O, 0 ni 1. */
	private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/** Longitud del código. */
	private const CODE_LENGTH = 8;

	/** Segundos que vive un código. */
	public const CODE_TTL = 3600;

	/** Candidatos que se prueban por mensaje entrante: sirve para reconocer un código, no para adivinarlo. */
	private const CANDIDATES = 3;

	/** Tamaño máximo de un lote de purga. */
	private const BATCH = 100;

	/**
	 * Operaciones del almacén de códigos, ya como funciones.
	 *
	 * @var array{issue:Closure,redeem:Closure,erase_session:Closure,purge:Closure}
	 */
	private array $codes;

	/**
	 * Interruptor del canal web.
	 *
	 * @var Closure():bool
	 */
	private Closure $enabled;

	/**
	 * Número oficial de WhatsApp configurado.
	 *
	 * @var Closure():?string
	 */
	private Closure $number;

	/**
	 * Comprueba que la sesión sigue viva.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $alive;

	/**
	 * Consume un intento de la sesión.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $allow;

	/**
	 * Recibe los puertos y los resolutores.
	 *
	 * El almacén de códigos llega como un arreglo de funciones. Contrato: solo se guarda la huella con clave del
	 * código, nunca el código; emitir uno nuevo para una sesión reemplaza el anterior; canjear es una sola sentencia
	 * atómica que marca el código como usado y falla si ya estaba usado o vencido.
	 *
	 * - `issue( sid, code, expires ): void` guarda la huella y borra el código anterior de esa sesión.
	 * - `redeem( code, now ): ?string` gasta el código y devuelve la sesión a la que apunta, o nulo.
	 * - `erase_session( sid ): int`.
	 * - `purge( now, limit ): int` borra los códigos usados o vencidos.
	 *
	 * @param Clock                  $clock Reloj.
	 * @param ReplyComposer          $replies Catálogo de textos aprobados.
	 * @param array<string,callable> $codes Operaciones del almacén de códigos.
	 * @param callable():bool        $enabled Verdadero si el canal web está encendido.
	 * @param callable():?string     $number Número oficial configurado, o nulo si no lo hay.
	 * @param callable(string):bool  $alive Verdadero si la sesión (`sid`) sigue viva.
	 * @param callable(string):bool  $allow Consume un intento de la sesión; falso si superó el límite.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly Clock $clock,
		private readonly ReplyComposer $replies,
		array $codes,
		callable $enabled,
		callable $number,
		callable $alive,
		callable $allow
	) {
		$ops = array();
		foreach ( array( 'issue', 'redeem', 'erase_session', 'purge' ) as $name ) {
			if ( ! isset( $codes[ $name ] ) || ! is_callable( $codes[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
			$ops[ $name ] = Closure::fromCallable( $codes[ $name ] );
		}
		$this->codes   = $ops;
		$this->enabled = Closure::fromCallable( $enabled );
		$this->number  = Closure::fromCallable( $number );
		$this->alive   = Closure::fromCallable( $alive );
		$this->allow   = Closure::fromCallable( $allow );
	}

	/**
	 * Arma el enlace de WhatsApp.
	 *
	 * Resultado: `status` `ok` o `rejected`; `reason` vacío o `disabled`, `no_number`, `no_session`, `rate_limited`,
	 * `unavailable`; `message` el texto del botón o del rechazo; `url` el enlace, o nulo; `expires_in` los segundos
	 * que vale el código, o nulo si no hay código.
	 *
	 * @param string $sid Sesión de la visitante, ya verificada por la ruta.
	 * @param bool   $with_code Si se enlaza la conversación con un código de un solo uso.
	 * @return array{status:string,reason:string,message:string,url:?string,expires_in:?int}
	 */
	public function link( string $sid, bool $with_code = false ): array {
		if ( ! $this->on() ) {
			return self::result( 'rejected', 'disabled', '', null, null );
		}
		try {
			$words = $this->sections();
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable', '', null, null );
		}
		$number = $this->official_number();
		if ( null === $number ) {
			return self::result( 'rejected', 'no_number', $words['no_number'] ?? '', null, null );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || ! $this->session_alive( $sid ) ) {
			return self::result( 'rejected', 'no_session', $words['session_expired'] ?? '', null, null );
		}
		if ( ! $this->permitted( $sid ) ) {
			return self::result( 'rejected', 'rate_limited', $words['rate_limited'] ?? '', null, null );
		}
		$code = null;
		$text = $words['whatsapp_text_plain'] ?? '';
		if ( $with_code ) {
			$code = self::new_code();
			try {
				$text = $this->replies->render( 'web-offline', array( 'code' => $code ) );
				$text = self::section( $text, 'whatsapp_text' );
				( $this->codes['issue'] )( $sid, $code, $this->clock->now()->modify( '+' . self::CODE_TTL . ' seconds' ) );
			} catch ( Throwable $error ) {
				return self::result( 'rejected', 'unavailable', $words['unavailable'] ?? '', null, null );
			}
		}
		if ( '' === $text ) {
			return self::result( 'rejected', 'unavailable', $words['unavailable'] ?? '', null, null );
		}
		return self::result( 'ok', '', $words['whatsapp_offer'] ?? '', 'https://wa.me/' . $number . '?text=' . rawurlencode( $text ), null === $code ? null : self::CODE_TTL );
	}

	/**
	 * Reconoce un código de referencia en el mensaje que llega por WhatsApp y lo gasta.
	 *
	 * Devuelve la sesión web a la que apunta, o nulo si no hay código, ya se usó, venció o no existe. Prueba solo los
	 * primeros candidatos del mensaje. No depende del interruptor del canal: un código emitido sigue siendo de un solo
	 * uso aunque se apague el canal, y gastarlo no escribe nada más.
	 *
	 * @param string $text Texto del mensaje entrante.
	 * @return string|null Sesión web enlazada.
	 */
	public function redeem( string $text ): ?string {
		$text = strtoupper( mb_substr( $text, 0, 600, 'UTF-8' ) );
		if ( false === preg_match_all( '/(?<![A-Z0-9])[' . self::ALPHABET . ']{' . self::CODE_LENGTH . '}(?![A-Z0-9])/', $text, $found ) ) {
			return null;
		}
		$tried = 0;
		foreach ( $found[0] as $candidate ) {
			if ( 1 !== preg_match( '/[2-9]/', $candidate ) || 1 !== preg_match( '/[A-Z]/', $candidate ) ) {
				continue;
			}
			if ( ++$tried > self::CANDIDATES ) {
				break;
			}
			$sid = ( $this->codes['redeem'] )( $candidate, $this->clock->now() );
			if ( null !== $sid ) {
				return $sid;
			}
		}
		return null;
	}

	/**
	 * Borra los códigos de una sesión.
	 *
	 * @param string $sid Sesión.
	 * @return int Códigos borrados.
	 */
	public function erase_session( string $sid ): int {
		return 1 === preg_match( '/^[0-9a-f]{32}$/D', $sid ) ? ( $this->codes['erase_session'] )( $sid ) : 0;
	}

	/**
	 * Borra los códigos usados o vencidos. Lo invoca la tarea periódica.
	 *
	 * @return int Códigos borrados en el lote.
	 */
	public function purge(): int {
		return ( $this->codes['purge'] )( $this->clock->now(), self::BATCH );
	}

	/** Número oficial sin signos (`57…`), o nulo si falta o no es un celular colombiano. */
	private function official_number(): ?string {
		try {
			$raw = ( $this->number )();
		} catch ( Throwable $error ) {
			return null;
		}
		$normal = is_string( $raw ) ? LeaveContact::normalize_phone( $raw ) : null;
		return null !== $normal && str_starts_with( $normal, '+573' ) ? substr( $normal, 1 ) : null;
	}

	/** Verdadero si el canal web está encendido. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Comprueba la sesión sin dejar que un error la dé por viva.
	 *
	 * @param string $sid Sesión.
	 */
	private function session_alive( string $sid ): bool {
		try {
			return true === ( $this->alive )( $sid );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Consume un intento. Si el contador falla, se niega.
	 *
	 * @param string $sid Sesión.
	 */
	private function permitted( string $sid ): bool {
		try {
			return true === ( $this->allow )( $sid );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Código al azar con al menos una letra y un dígito.
	 *
	 * @throws \Random\RandomException Si el sistema no tiene fuente de azar.
	 */
	private static function new_code(): string {
		do {
			$code = '';
			for ( $i = 0; $i < self::CODE_LENGTH; ++$i ) {
				$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
		} while ( 1 !== preg_match( '/[2-9]/', $code ) || 1 !== preg_match( '/[A-Z]/', $code ) );
		return $code;
	}

	/**
	 * Secciones de `web-offline` sin código.
	 *
	 * @return array<string,string>
	 */
	private function sections(): array {
		return self::parse( $this->replies->render( 'web-offline', array( 'code' => '' ) ) );
	}

	/**
	 * Una sección del catálogo ya compuesto.
	 *
	 * @param string $text Catálogo compuesto.
	 * @param string $name Sección.
	 */
	private static function section( string $text, string $name ): string {
		return self::parse( $text )[ $name ] ?? '';
	}

	/**
	 * Separa el catálogo en sus secciones `## nombre`.
	 *
	 * @param string $text Catálogo compuesto.
	 * @return array<string,string>
	 */
	private static function parse( string $text ): array {
		$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		return $out;
	}

	/**
	 * Forma única del resultado.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Código del rechazo.
	 * @param string      $message Texto.
	 * @param string|null $url Enlace.
	 * @param int|null    $expires_in Vida del código.
	 * @return array{status:string,reason:string,message:string,url:?string,expires_in:?int}
	 */
	private static function result( string $status, string $reason, string $message, ?string $url, ?int $expires_in ): array {
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'message'    => $message,
			'url'        => $url,
			'expires_in' => $expires_in,
		);
	}
}

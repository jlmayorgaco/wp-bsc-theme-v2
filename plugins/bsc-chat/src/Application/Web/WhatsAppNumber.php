<?php
/**
 * Número público de WhatsApp de la tienda (CAN04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * El número al que la clienta escribe desde el enlace `wa.me`. Es un dato público, no un secreto: se guarda como ajuste del sitio (no en el
 * archivo de claves), se valida como celular colombiano en E.164 (`+573…`) y la variable `BSC_CHAT_WHATSAPP_NUMBER` solo sirve de respaldo
 * cuando el ajuste no existe. Guardar deja constancia sin el número; un valor no válido no cambia nada.
 */
final class WhatsAppNumber {
	/** @var Closure():?string */
	private Closure $read;

	/** @var Closure(string):void */
	private Closure $write;

	/** @var Closure():?string */
	private Closure $fallback;

	/** @var Closure(int,string):void */
	private Closure $audit;

	/**
	 * Recibe el almacén de ajustes y el respaldo.
	 *
	 * @param callable():?string      $read Lee el ajuste guardado (o nulo).
	 * @param callable(string):void   $write Guarda el ajuste; con texto vacío lo borra. Lanza si no puede.
	 * @param callable():?string      $fallback Respaldo de entorno o constante.
	 * @param callable(int,string):void $audit Constancia sin el número: actor y acción.
	 */
	public function __construct( callable $read, callable $write, callable $fallback, callable $audit ) {
		$this->read     = Closure::fromCallable( $read );
		$this->write    = Closure::fromCallable( $write );
		$this->fallback = Closure::fromCallable( $fallback );
		$this->audit    = Closure::fromCallable( $audit );
	}

	/**
	 * Normaliza a `+573XXXXXXXXX` o devuelve nulo (otro país, fijo, letras o formato roto).
	 *
	 * @param string $raw Texto escrito.
	 */
	public static function normalize( string $raw ): ?string {
		$normal = LeaveContact::normalize_phone( $raw );
		return null !== $normal && 1 === preg_match( '/^\+573[0-9]{9}$/D', $normal ) ? $normal : null;
	}

	/**
	 * Número vigente y de dónde sale.
	 *
	 * @return array{number:?string,source:?string}
	 */
	public function status(): array {
		foreach ( array(
			'setting'     => $this->read,
			'environment' => $this->fallback,
		) as $source => $read ) {
			try {
				$value = $read();
			} catch ( Throwable $error ) {
				continue;
			}
			$normal = is_string( $value ) ? self::normalize( $value ) : null;
			if ( null !== $normal ) {
				return array(
					'number' => $normal,
					'source' => $source,
				);
			}
		}
		return array(
			'number' => null,
			'source' => null,
		);
	}

	/** Número vigente, o nulo. */
	public function current(): ?string {
		return $this->status()['number'];
	}

	/**
	 * Guarda el número; con texto vacío lo quita.
	 *
	 * @param int    $actor Persona que cambia el ajuste.
	 * @param string $raw Número escrito.
	 * @return array{number:?string,source:?string}
	 * @throws InvalidArgumentException Con `invalid_phone` si no es un celular colombiano.
	 */
	public function save( int $actor, string $raw ): array {
		if ( '' === trim( $raw ) ) {
			( $this->write )( '' );
			( $this->audit )( $actor, 'whatsapp_number_cleared' );
			return $this->status();
		}
		$normal = self::normalize( $raw );
		if ( null === $normal ) {
			throw new InvalidArgumentException( 'invalid_phone' );
		}
		( $this->write )( $normal );
		( $this->audit )( $actor, 'whatsapp_number_saved' );
		return $this->status();
	}
}

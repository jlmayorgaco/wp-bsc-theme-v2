<?php
/**
 * Fecha comercial de un año concreto.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Una fecha del calendario ya calculada para un año: nombre, día (medianoche de America/Bogota) y cuánto antes se prepara el
 * borrador. No guarda datos de personas. El borrador se prepara dentro de `[prepare_from, starts_at)`; después de la fecha ya
 * no tiene sentido.
 */
final readonly class SeasonalDate {
	public const COMMERCIAL = 'commercial';
	public const OWN        = 'own';
	public const KINDS      = array( self::COMMERCIAL, self::OWN );

	/** Anticipación máxima: debe caber en el tope de {@see Campaign::MAX_AHEAD_DAYS}. */
	public const MAX_LEAD_DAYS = 60;

	/**
	 * Construye y valida.
	 *
	 * @param string                   $key Clave estable (minúsculas, dígitos y guion bajo).
	 * @param string                   $name Nombre visible.
	 * @param string                   $kind `commercial` u `own`.
	 * @param DateTimeImmutable        $date Día, a las 00:00 de America/Bogota.
	 * @param int                      $lead_days Días antes en que se prepara el borrador (1 a 60).
	 * @param int                      $send_before Días antes de la fecha en que se propone enviar (0 a `lead_days`).
	 * @param array<string,int|string> $segment Segmento propuesto, forma de {@see Segment::from_array()}.
	 * @param string                   $body Texto propuesto, con la forma de darse de baja.
	 * @throws InvalidArgumentException Si algo no cumple.
	 */
	public function __construct(
		public string $key,
		public string $name,
		public string $kind,
		public DateTimeImmutable $date,
		public int $lead_days,
		public int $send_before,
		public array $segment,
		public string $body
	) {
		if ( 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $key ) || '' === $name || mb_strlen( $name ) > 60
			|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $name ) || ! in_array( $kind, self::KINDS, true )
			|| $lead_days < 1 || $lead_days > self::MAX_LEAD_DAYS || $send_before < 0 || $send_before > $lead_days
			|| Campaign::ZONE !== $date->getTimezone()->getName() || '00:00:00' !== $date->format( 'H:i:s' ) ) {
			throw new InvalidArgumentException( 'invalid_seasonal_date' );
		}
		Segment::from_array( $segment );
	}

	/** Año de la fecha. */
	public function year(): int {
		return (int) $this->date->format( 'Y' );
	}

	/** Día en formato `Y-m-d`. */
	public function ymd(): string {
		return $this->date->format( 'Y-m-d' );
	}

	/** Primer instante (UTC) del día de la fecha. */
	public function starts_at(): int {
		return $this->date->getTimestamp();
	}

	/** Primer instante (UTC) en que se prepara el borrador: `lead_days` días calendario antes. */
	public function prepare_from(): int {
		return $this->date->modify( '-' . $this->lead_days . ' days' )->getTimestamp();
	}

	/**
	 * Indica si ahora toca preparar el borrador.
	 *
	 * @param int $now Instante UTC.
	 */
	public function is_preparing( int $now ): bool {
		return $now >= $this->prepare_from() && $now < $this->starts_at();
	}

	/** Día propuesto para enviar, sin ajustar por festivos. */
	public function send_day(): DateTimeImmutable {
		return $this->date->modify( '-' . $this->send_before . ' days' );
	}

	/** Nombre de la campaña con el año (ej. «Día de la Madre 2027»). */
	public function campaign_name(): string {
		return $this->name . ' ' . $this->year();
	}

	/** Zona de las fechas. */
	public static function zone(): DateTimeZone {
		return new DateTimeZone( Campaign::ZONE );
	}
}

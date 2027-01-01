<?php
/**
 * Tope de frecuencia, horas de silencio y prioridad entre envíos promocionales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Reglas puras: no leen ni escriben nada. La historia de envíos la entrega quien llama, ya filtrada por persona
 * (cualquier canal y cualquier origen: campaña o automatización). Los mensajes de servicio ni cuentan ni se bloquean.
 */
final class FrequencyCap {
	/** Clase de los mensajes que cuentan y se bloquean. */
	public const MARKETING = 'marketing';
	/** Clase de los mensajes que nunca cuentan ni se bloquean. */
	public const SERVICE = 'service';
	/** Zona del negocio. */
	public const ZONE = 'America/Bogota';

	/** Prioridad base por origen: la automatización de un hecho reciente gana a la campaña masiva. */
	private const PRIORITY = array(
		'cart'       => 90,
		'birthday'   => 80,
		'repurchase' => 70,
		'replenish'  => 60,
		'inactive'   => 50,
		'campaign'   => 30,
	);

	/**
	 * Configura el tope.
	 *
	 * @param int $limit Máximo de promociones por persona en la ventana.
	 * @param int $window_days Días móviles de la ventana.
	 * @param int $open_hour Primera hora permitida (0 a 23).
	 * @param int $close_hour Primera hora ya cerrada (1 a 24, mayor que la de apertura).
	 * @throws InvalidArgumentException Si algún valor sale de rango.
	 */
	public function __construct(
		private readonly int $limit = 1,
		private readonly int $window_days = 7,
		private readonly int $open_hour = 9,
		private readonly int $close_hour = 19
	) {
		if ( $limit < 1 || $limit > 20 || $window_days < 1 || $window_days > 90
			|| $open_hour < 0 || $open_hour > 23 || $close_hour <= $open_hour || $close_hour > 24 ) {
			throw new InvalidArgumentException( 'invalid_frequency_cap' );
		}
	}

	/**
	 * Prioridad de un origen. Mayor gana. `rank` (0 a 9) desempata entre campañas.
	 *
	 * @param string $source Origen: cart, birthday, repurchase, replenish, inactive o campaign.
	 * @param int    $rank Ajuste fino dentro del origen.
	 * @return int|null Nulo si el origen no se conoce o el ajuste sale de rango.
	 */
	public static function priority( string $source, int $rank = 0 ): ?int {
		return isset( self::PRIORITY[ $source ] ) && $rank >= 0 && $rank <= 9 ? self::PRIORITY[ $source ] + $rank : null;
	}

	/**
	 * Cuenta los envíos de la ventana. Una marca futura cuenta (se prefiere callar a duplicar).
	 *
	 * @param array<int,mixed> $sent_at Instantes UTC de promociones ya enviadas o reservadas a la persona.
	 * @param int              $now Instante UTC.
	 * @return int Cantidad en la ventana.
	 * @throws InvalidArgumentException Si hay una marca que no es entero positivo.
	 */
	public function recent( array $sent_at, int $now ): int {
		$since = $now - $this->window_days * 86400;
		$count = 0;
		foreach ( $sent_at as $at ) {
			if ( ! is_int( $at ) || $at < 1 ) {
				throw new InvalidArgumentException( 'invalid_history' );
			}
			if ( $at > $since ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Indica si cabe otra promoción.
	 *
	 * @param array<int,mixed> $sent_at Historia de la persona.
	 * @param int              $now Instante UTC.
	 * @return bool Verdadero si aún no se alcanzó el tope.
	 */
	public function allows( array $sent_at, int $now ): bool {
		return $this->recent( $sent_at, $now ) < $this->limit;
	}

	/**
	 * Indica si el instante cae en horas de silencio de la zona del negocio.
	 *
	 * @param int $now Instante UTC.
	 * @return bool Verdadero fuera del horario permitido.
	 */
	public function quiet( int $now ): bool {
		$hour = (int) $this->local( $now )->format( 'G' );
		return $hour < $this->open_hour || $hour >= $this->close_hour;
	}

	/**
	 * Primer instante permitido a partir de `$now` (el mismo si ya está permitido).
	 *
	 * @param int $now Instante UTC.
	 * @return int Instante UTC.
	 */
	public function next_open( int $now ): int {
		if ( ! $this->quiet( $now ) ) {
			return $now;
		}
		$local = $this->local( $now );
		$open  = $local->setTime( $this->open_hour, 0, 0 );
		if ( $open->getTimestamp() <= $now ) {
			$open = $local->modify( '+1 day' )->setTime( $this->open_hour, 0, 0 );
		}
		return $open->getTimestamp();
	}

	/**
	 * Día calendario del negocio, para saber qué envíos coinciden.
	 *
	 * @param int $at Instante UTC.
	 * @return string Fecha Y-m-d.
	 */
	public function day( int $at ): string {
		return $this->local( $at )->format( 'Y-m-d' );
	}

	/**
	 * Instante en la zona del negocio.
	 *
	 * @param int $at Instante UTC.
	 */
	private function local( int $at ): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( self::ZONE ) );
	}
}

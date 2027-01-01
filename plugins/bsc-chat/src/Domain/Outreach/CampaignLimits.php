<?php
/**
 * Presupuesto y tope de personas de una campaña.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

/**
 * Sin presupuesto, costo por mensaje o tope de personas configurados no se programa nada: las cifras son decisión del negocio y
 * no tienen valor por defecto. Los importes son enteros en pesos.
 */
final readonly class CampaignLimits {
	/**
	 * Recibe los límites ya validados; null significa «sin configurar».
	 *
	 * @param int|null $budget Presupuesto máximo por campaña, en pesos.
	 * @param int|null $unit_cost Costo estimado por mensaje, en pesos.
	 * @param int|null $max_recipients Personas máximas por campaña.
	 */
	public function __construct( public ?int $budget = null, public ?int $unit_cost = null, public ?int $max_recipients = null ) {
	}

	/**
	 * Lee los límites de la configuración. Lo que no sea un entero positivo cuenta como ausente.
	 *
	 * @param string|null $budget Presupuesto.
	 * @param string|null $unit_cost Costo por mensaje.
	 * @param string|null $max_recipients Tope de personas.
	 */
	public static function from_strings( ?string $budget, ?string $unit_cost, ?string $max_recipients ): self {
		return new self( self::positive( $budget ), self::positive( $unit_cost ), self::positive( $max_recipients ) );
	}

	/**
	 * Costo estimado, o null si no hay costo por mensaje.
	 *
	 * @param int $recipients Personas que recibirían el mensaje.
	 */
	public function estimate( int $recipients ): ?int {
		return null === $this->unit_cost ? null : $this->unit_cost * max( 0, $recipients );
	}

	/**
	 * Motivo del bloqueo, o cadena vacía si se puede programar.
	 *
	 * @param int $recipients Personas que recibirían el mensaje.
	 * @return string ``, `budget_missing`, `limit_missing`, `limit_exceeded` o `budget_exceeded`.
	 */
	public function reason( int $recipients ): string {
		if ( null === $this->budget || null === $this->unit_cost ) {
			return 'budget_missing';
		}
		if ( null === $this->max_recipients ) {
			return 'limit_missing';
		}
		if ( $recipients > $this->max_recipients ) {
			return 'limit_exceeded';
		}
		return $this->estimate( $recipients ) > $this->budget ? 'budget_exceeded' : '';
	}

	/**
	 * Entero positivo de hasta doce cifras, o null.
	 *
	 * @param string|null $value Texto.
	 */
	private static function positive( ?string $value ): ?int {
		return null !== $value && 1 === preg_match( '/^[1-9][0-9]{0,11}$/D', $value ) ? (int) $value : null;
	}
}

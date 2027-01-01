<?php
/**
 * Resultados de una campaña contra su grupo de control.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Outreach\ControlGroup;
use InvalidArgumentException;

/**
 * Compara por asignación (intención de tratar): cada persona cuenta en el grupo que le tocó, haya recibido o no el mensaje,
 * y las compras del grupo de control cuentan igual que las del grupo tratado. Solo suman las compras de la audiencia, dentro
 * de la ventana y con importe entero no negativo; un mismo pedido cuenta una vez. Si alguien del control recibió el mensaje, el
 * resultado se marca `contaminated` y no se declara significativo. Función pura: no lee ni escribe.
 */
final class CampaignResults {
	/** Mínimo de personas por grupo para declarar significancia. */
	public const MIN_GROUP = 30;
	/** Valor crítico de dos colas al 95 %. */
	private const Z_95 = 1.96;

	/**
	 * Calcula la comparación.
	 *
	 * @param string                    $campaign Identificador de la campaña.
	 * @param array<int,string>         $audience Claves de persona armadas para la campaña.
	 * @param list<array<string,mixed>> $purchases Compras: `person`, `order` (referencia), `amount` (centavos enteros), `at` (UTC).
	 * @param array<int,string>         $sent Personas que recibieron el mensaje.
	 * @param int                       $start Inicio de la ventana de atribución (UTC).
	 * @param int                       $days Días de la ventana (1 a 90).
	 * @param ControlGroup              $control Reparto usado al enviar.
	 * @param array<int,string>|null    $held_out Control guardado al programar; si viene, manda sobre `$control`.
	 * @return array<string,mixed> Resultados por grupo y comparación.
	 * @throws InvalidArgumentException Si la ventana o la audiencia son inválidas.
	 */
	public function compute( string $campaign, array $audience, array $purchases, array $sent, int $start, int $days, ControlGroup $control, ?array $held_out = null ): array {
		if ( $start < 1 || $days < 1 || $days > 90 || array() === $audience ) {
			throw new InvalidArgumentException( 'invalid_results_request' );
		}
		$groups  = null === $held_out ? $control->split( $campaign, $audience ) : array(
			'control'   => array_values( array_unique( array_intersect( $audience, $held_out ) ) ),
			'treatment' => array_values( array_unique( array_diff( $audience, $held_out ) ) ),
		);
		$end     = $start + $days * 86400;
		$sent_by = array_flip( $sent );
		$stats   = array();
		$member  = array();
		foreach ( array( 'control', 'treatment' ) as $name ) {
			$stats[ $name ] = array(
				'size'    => count( $groups[ $name ] ),
				'sent'    => 0,
				'buyers'  => 0,
				'orders'  => 0,
				'revenue' => 0,
			);
			foreach ( $groups[ $name ] as $person ) {
				$member[ $person ] = $name;
				if ( isset( $sent_by[ $person ] ) ) {
					++$stats[ $name ]['sent'];
				}
			}
		}
		$seen      = array();
		$buyers    = array();
		$ignored   = array(
			'invalid'  => 0,
			'outside'  => 0,
			'window'   => 0,
			'repeated' => 0,
		);
		$purchases = array_values( $purchases );
		usort( $purchases, static fn( array $x, array $y ): int => array( $x['at'] ?? 0, $x['order'] ?? '', $x['person'] ?? '', $x['amount'] ?? 0 ) <=> array( $y['at'] ?? 0, $y['order'] ?? '', $y['person'] ?? '', $y['amount'] ?? 0 ) );
		foreach ( $purchases as $p ) {
			$person = $p['person'] ?? null;
			$order  = $p['order'] ?? null;
			$amount = $p['amount'] ?? null;
			$at     = $p['at'] ?? null;
			if ( ! is_string( $person ) || ! is_string( $order ) || '' === $order || ! is_int( $amount ) || $amount < 0 || ! is_int( $at ) ) {
				++$ignored['invalid'];
			} elseif ( ! isset( $member[ $person ] ) ) {
				++$ignored['outside'];
			} elseif ( $at < $start || $at >= $end ) {
				++$ignored['window'];
			} elseif ( isset( $seen[ $order ] ) ) {
				++$ignored['repeated'];
			} else {
				$seen[ $order ] = true;
				$name           = $member[ $person ];
				++$stats[ $name ]['orders'];
				$stats[ $name ]['revenue'] += $amount;
				$buyers[ $person ]          = $name;
			}
		}
		foreach ( $buyers as $name ) {
			++$stats[ $name ]['buyers'];
		}
		foreach ( $stats as $name => $s ) {
			$stats[ $name ]['conversion']         = $s['size'] > 0 ? round( $s['buyers'] / $s['size'], 6 ) : null;
			$stats[ $name ]['revenue_per_person'] = $s['size'] > 0 ? round( $s['revenue'] / $s['size'], 2 ) : null;
		}
		$contaminated = $stats['control']['sent'] > 0;
		$lift         = $this->lift( $stats['treatment'], $stats['control'] );
		$enough       = $stats['treatment']['size'] >= self::MIN_GROUP && $stats['control']['size'] >= self::MIN_GROUP;
		$z            = $enough ? $this->z( $stats['treatment'], $stats['control'] ) : null;
		return array(
			'campaign'     => $campaign,
			'groups'       => $stats,
			'lift'         => $lift,
			'z'            => $z,
			'significant'  => $contaminated || ! $enough || null === $z ? null : abs( $z ) >= self::Z_95,
			'reason'       => $contaminated ? 'control_contaminated' : ( $enough ? 'ok' : 'sample_too_small' ),
			'contaminated' => $contaminated,
			'ignored'      => $ignored,
		);
	}

	/**
	 * Diferencia de conversión y de ingreso por persona entre tratado y control.
	 *
	 * @param array<string,mixed> $t Grupo tratado.
	 * @param array<string,mixed> $c Grupo de control.
	 * @return array{conversion_points:?float,conversion_relative:?float,revenue_per_person:?float}
	 */
	private function lift( array $t, array $c ): array {
		if ( 0 === $t['size'] || 0 === $c['size'] ) {
			return array(
				'conversion_points'   => null,
				'conversion_relative' => null,
				'revenue_per_person'  => null,
			);
		}
		return array(
			'conversion_points'   => round( $t['conversion'] - $c['conversion'], 6 ),
			'conversion_relative' => $c['conversion'] > 0 ? round( $t['conversion'] / $c['conversion'] - 1, 6 ) : null,
			'revenue_per_person'  => round( $t['revenue_per_person'] - $c['revenue_per_person'], 2 ),
		);
	}

	/**
	 * Estadístico z de dos proporciones con varianza agrupada.
	 *
	 * @param array<string,mixed> $t Grupo tratado.
	 * @param array<string,mixed> $c Grupo de control.
	 * @return float|null Nulo si no hay varianza.
	 */
	private function z( array $t, array $c ): ?float {
		$pooled = ( $t['buyers'] + $c['buyers'] ) / ( $t['size'] + $c['size'] );
		$var    = $pooled * ( 1 - $pooled ) * ( 1 / $t['size'] + 1 / $c['size'] );
		return $var > 0 ? round( ( $t['conversion'] - $c['conversion'] ) / sqrt( $var ), 4 ) : null;
	}
}

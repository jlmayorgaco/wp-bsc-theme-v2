<?php
/**
 * Ensayo de guion del asistente con plan registrado antes de iniciar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Compara una o varias versiones del guion contra el guion vigente (grupo de control). No cambia el guion de nadie por sí solo:
 * `assign` devuelve el brazo y el módulo decide qué texto usa; `evaluate` solo informa.
 *
 * Reglas:
 * - Apagado por defecto: sin el interruptor, `assign` no reparte y todas las personas siguen con el guion vigente.
 * - El plan (versiones, proporción de control, muestra mínima por brazo, horizonte, métrica principal y regla de parada) se fija
 *   antes de iniciar y se identifica con `plan_id`. Un informe con otro `plan_id` se rechaza: no se cambian reglas a mitad.
 * - Asignación por persona seudónima, estable entre conversaciones y reaperturas: HMAC con el secreto de la cuenta, que no se
 *   adivina ni depende del orden. Nunca se acepta un teléfono ni un correo como clave.
 * - El grupo de control (`ControlGroup`) no recibe la intervención: conserva el guion vigente.
 * - Una queja de seguridad detiene el ensayo para todas: `assign` deja de repartir y el informe queda `stopped_safety`.
 * - Nunca promueve un guion: `promote` siempre es false y la decisión es de una persona (`human_review`).
 * - Muestra insuficiente o intervalo que cruza cero: `insufficient_sample` o `inconclusive`. Antes del horizonte no hay veredicto.
 * - Solo conteos agregados. Las celdas con menos de `MIN_CELL` casos de un lado se suprimen.
 *
 * Cierres:
 * - `enabled(): bool` interruptor.
 * - `halted(): bool` si el ensayo ya se detuvo.
 * - `halt( string $reason ): void` detiene el ensayo de forma persistente e idempotente.
 */
final class ScriptExperiment {
	public const CONTROL = 'control';
	public const METRICS = array( 'resolution', 'handoff', 'satisfaction', 'sale' );
	/** Métricas en las que un valor menor es mejor. */
	public const LOWER_IS_BETTER = array( 'handoff' );
	public const MIN_ARM         = 30;
	public const MIN_CELL        = 5;
	public const MIN_HORIZON     = 7;
	public const MAX_HORIZON     = 90;
	public const Z               = 1.959964;

	private const NAME   = '/^[a-z0-9_.-]{1,32}$/D';
	private const PERSON = '/^[A-Za-z0-9_-]{16,64}$/D';

	/**
	 * Plan normalizado.
	 *
	 * @var array{name:string,versions:list<string>,control_bp:int,min_per_arm:int,horizon_days:int,started_at:string,primary:string,stop_on:string}
	 */
	private array $plan;

	public readonly string $plan_id;

	/**
	 * Valida y congela el plan.
	 *
	 * @param string              $secret Secreto de la cuenta (16 bytes o más).
	 * @param array<string,mixed> $plan Plan: name, versions, control_bp, min_per_arm, horizon_days, started_at, primary.
	 * @param Clock               $clock Reloj UTC.
	 * @param Closure             $enabled Interruptor.
	 * @param Closure             $halted Estado de parada.
	 * @param Closure             $halt Parada persistente.
	 * @throws InvalidArgumentException Si el plan no es válido.
	 */
	public function __construct(
		private readonly string $secret,
		array $plan,
		private readonly Clock $clock,
		private readonly Closure $enabled,
		private readonly Closure $halted,
		private readonly Closure $halt
	) {
		$this->plan    = self::normalize( $plan );
		$this->start();
		$this->plan_id = substr( hash( 'sha256', (string) json_encode( $this->plan ) ), 0, 16 );
		// Valida el secreto y la proporción con la misma regla del control de campañas.
		new ControlGroup( $secret, $this->plan['control_bp'] );
	}

	/**
	 * Plan normalizado.
	 *
	 * @param array<string,mixed> $plan Plan recibido.
	 * @return array{name:string,versions:list<string>,control_bp:int,min_per_arm:int,horizon_days:int,started_at:string,primary:string,stop_on:string}
	 * @throws InvalidArgumentException Si algún campo no es válido.
	 */
	private static function normalize( array $plan ): array {
		$name     = $plan['name'] ?? null;
		$versions = $plan['versions'] ?? null;
		if ( ! is_string( $name ) || 1 !== preg_match( self::NAME, $name ) || ! is_array( $versions ) || count( $versions ) < 1 || count( $versions ) > 4 ) {
			throw new InvalidArgumentException( 'invalid_plan' );
		}
		foreach ( $versions as $v ) {
			if ( ! is_string( $v ) || 1 !== preg_match( self::NAME, $v ) || self::CONTROL === $v ) {
				throw new InvalidArgumentException( 'invalid_plan_version' );
			}
		}
		$list = array_values( array_unique( $versions ) );
		if ( count( $list ) !== count( $versions ) ) {
			throw new InvalidArgumentException( 'invalid_plan_version' );
		}
		sort( $list, SORT_STRING );
		$bp      = $plan['control_bp'] ?? null;
		$min     = $plan['min_per_arm'] ?? null;
		$horizon = $plan['horizon_days'] ?? null;
		$primary = $plan['primary'] ?? null;
		$start   = $plan['started_at'] ?? null;
		if ( ! is_int( $bp ) || $bp < 100 || $bp > ControlGroup::MAX_BASIS_POINTS || ! is_int( $min ) || $min < self::MIN_ARM || $min > 100000
			|| ! is_int( $horizon ) || $horizon < self::MIN_HORIZON || $horizon > self::MAX_HORIZON || ! in_array( $primary, self::METRICS, true )
			|| ! is_string( $start ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $start ) ) {
			throw new InvalidArgumentException( 'invalid_plan' );
		}
		return array(
			'name'         => $name,
			'versions'     => $list,
			'control_bp'   => $bp,
			'min_per_arm'  => $min,
			'horizon_days' => $horizon,
			'started_at'   => $start,
			'primary'      => $primary,
			'stop_on'      => 'safety_complaint',
		);
	}

	/**
	 * Plan público (sin secreto).
	 *
	 * @return array<string,mixed>
	 */
	public function plan(): array {
		return $this->plan + array( 'plan_id' => $this->plan_id );
	}

	/**
	 * Brazo de una persona. Null si no participa: entonces usa el guion vigente y no cuenta en el ensayo.
	 *
	 * @param string $person Clave seudónima de la persona (nunca teléfono ni correo).
	 * @return array{arm:?string,control:bool,reason:string}
	 * @throws InvalidArgumentException Si la clave no es seudónima.
	 */
	public function assign( string $person ): array {
		if ( 1 !== preg_match( self::PERSON, $person ) || 1 === preg_match( '/^\d+$/D', $person ) ) {
			throw new InvalidArgumentException( 'invalid_person_key' );
		}
		$out = static fn( ?string $arm, string $reason ): array => array(
			'arm'     => $arm,
			'control' => self::CONTROL === $arm,
			'reason'  => $reason,
		);
		if ( true !== ( $this->enabled )() ) {
			return $out( null, 'off' );
		}
		if ( true === ( $this->halted )() ) {
			return $out( null, 'halted' );
		}
		$now   = $this->clock->now()->getTimestamp();
		$start = $this->start()->getTimestamp();
		if ( $now < $start ) {
			return $out( null, 'not_started' );
		}
		if ( $now >= $start + $this->plan['horizon_days'] * 86400 ) {
			return $out( null, 'ended' );
		}
		if ( ( new ControlGroup( $this->secret, $this->plan['control_bp'] ) )->holds_out( 'script.' . $this->plan['name'], $person ) ) {
			return $out( self::CONTROL, 'control' );
		}
		$versions = $this->plan['versions'];
		$digest   = hash_hmac( 'sha256', 'bsc-script|' . $this->plan['name'] . '|' . $person, $this->secret );
		return $out( $versions[ hexdec( substr( $digest, 0, 8 ) ) % count( $versions ) ], 'assigned' );
	}

	/**
	 * Registra una queja de seguridad: detiene el ensayo para todas. Idempotente.
	 */
	public function report_safety_complaint(): void {
		( $this->halt )( 'safety_complaint' );
	}

	/**
	 * Informe del ensayo. Cada fila es una conversación de una persona asignada.
	 *
	 * @param string                                                                                    $plan_id Plan con el que se inició.
	 * @param iterable<array{arm:string,resolved:bool,handed_off:bool,rating:?int,sold:bool,safety?:bool}> $rows Resultados.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el plan cambió desde el inicio.
	 */
	public function evaluate( string $plan_id, iterable $rows ): array {
		if ( ! hash_equals( $this->plan_id, $plan_id ) ) {
			throw new InvalidArgumentException( 'plan_changed' );
		}
		$arms   = array_merge( array( self::CONTROL ), $this->plan['versions'] );
		$counts = array();
		foreach ( $arms as $arm ) {
			$counts[ $arm ] = array_fill_keys( self::METRICS, array( 0, 0 ) );
		}
		$rejected = 0;
		$safety   = false;
		foreach ( $rows as $row ) {
			$arm = $row['arm'] ?? null;
			if ( ! is_string( $arm ) || ! isset( $counts[ $arm ] ) || ! is_bool( $row['resolved'] ?? null ) || ! is_bool( $row['handed_off'] ?? null ) || ! is_bool( $row['sold'] ?? null ) ) {
				++$rejected;
				continue;
			}
			$rating = $row['rating'] ?? null;
			if ( null !== $rating && ( ! is_int( $rating ) || $rating < 1 || $rating > 5 ) ) {
				++$rejected;
				continue;
			}
			$safety = $safety || true === ( $row['safety'] ?? false );
			foreach ( array(
				'resolution' => $row['resolved'],
				'handoff'    => $row['handed_off'],
				'sale'       => $row['sold'],
			) as $metric => $hit ) {
				$counts[ $arm ][ $metric ][0] += $hit ? 1 : 0;
				++$counts[ $arm ][ $metric ][1];
			}
			if ( null !== $rating ) {
				$counts[ $arm ]['satisfaction'][0] += $rating >= 4 ? 1 : 0;
				++$counts[ $arm ]['satisfaction'][1];
			}
		}
		if ( $safety ) {
			$this->report_safety_complaint();
		}
		$stopped = $safety || true === ( $this->halted )();
		$min     = $this->plan['min_per_arm'];
		$matured = $this->clock->now()->getTimestamp() >= $this->start()->getTimestamp() + $this->plan['horizon_days'] * 86400;
		$enough  = true;
		foreach ( $arms as $arm ) {
			$enough = $enough && $counts[ $arm ]['resolution'][1] >= $min;
		}

		$cards = array();
		foreach ( $arms as $arm ) {
			$metrics = array();
			foreach ( self::METRICS as $metric ) {
				list( $x, $n ) = $counts[ $arm ][ $metric ];
				$hide          = $this->odd( $x, $n );
				$metrics[ $metric ] = array(
					'n'          => ( $n > 0 && $n < self::MIN_CELL ) ? null : $n,
					'rate_milli' => $hide ? null : (int) round( 1000 * $x / $n ),
					'ci'         => $hide ? null : self::wilson( $x, $n ),
					'suppressed' => $hide,
				);
			}
			$cards[] = array(
				'arm'     => $arm,
				'control' => self::CONTROL === $arm,
				'metrics' => $metrics,
			);
		}

		$comparisons = array();
		foreach ( $this->plan['versions'] as $version ) {
			foreach ( self::METRICS as $metric ) {
				$comparisons[] = array(
					'arm'    => $version,
					'metric' => $metric,
				) + $this->compare( $counts[ $version ][ $metric ], $counts[ self::CONTROL ][ $metric ], $metric, $matured && ! $stopped );
			}
		}

		$status = match ( true ) {
			$stopped  => 'stopped_safety',
			! $enough => 'insufficient_sample',
			! $matured => 'running',
			default   => $this->primary_status( $comparisons ),
		};
		return array(
			'plan'        => $this->plan(),
			'status'      => $status,
			'arms'        => $cards,
			'comparisons' => $comparisons,
			'rejected'    => $rejected,
			'promote'     => false,
			'decision'    => 'human_review',
			'note'        => 'Ningún guion se promueve automáticamente. Una persona revisa el informe y decide.',
		);
	}

	/**
	 * Estado según la métrica principal.
	 *
	 * @param list<array<string,mixed>> $comparisons Comparaciones.
	 */
	private function primary_status( array $comparisons ): string {
		$verdicts = array();
		foreach ( $comparisons as $c ) {
			if ( $c['metric'] === $this->plan['primary'] ) {
				$verdicts[] = $c['verdict'];
			}
		}
		if ( in_array( 'insufficient_sample', $verdicts, true ) ) {
			return 'insufficient_sample';
		}
		return array() !== array_diff( $verdicts, array( 'inconclusive' ) ) ? 'difference' : 'inconclusive';
	}

	/**
	 * Diferencia de proporciones (versión menos control) con intervalo de Newcombe sobre los de Wilson.
	 *
	 * @param array{0:int,1:int} $a Versión: aciertos y total.
	 * @param array{0:int,1:int} $b Control.
	 * @param string             $metric Métrica.
	 * @param bool               $ready Si ya se puede dar veredicto (horizonte cumplido y sin parada).
	 * @return array<string,mixed>
	 */
	private function compare( array $a, array $b, string $metric, bool $ready ): array {
		list( $x1, $n1 ) = $a;
		list( $x2, $n2 ) = $b;
		if ( $n1 < $this->plan['min_per_arm'] || $n2 < $this->plan['min_per_arm'] || $this->odd( $x1, $n1 ) || $this->odd( $x2, $n2 ) ) {
			return array(
				'verdict'    => 'insufficient_sample',
				'diff_milli' => null,
				'ci'         => null,
			);
		}
		if ( ! $ready ) {
			// Sin mirar resultados antes del horizonte: no se muestra la diferencia parcial.
			return array(
				'verdict'    => 'pending',
				'diff_milli' => null,
				'ci'         => null,
			);
		}
		$p1   = $x1 / $n1;
		$p2   = $x2 / $n2;
		$w1   = self::interval( $x1, $n1 );
		$w2   = self::interval( $x2, $n2 );
		$d    = $p1 - $p2;
		$low  = $d - sqrt( ( $p1 - $w1[0] ) ** 2 + ( $w2[1] - $p2 ) ** 2 );
		$high = $d + sqrt( ( $w1[1] - $p1 ) ** 2 + ( $p2 - $w2[0] ) ** 2 );
		if ( $low > 0 || $high < 0 ) {
			$verdict = ( $low > 0 ) !== in_array( $metric, self::LOWER_IS_BETTER, true ) ? 'favorable' : 'unfavorable';
		} else {
			$verdict = 'inconclusive';
		}
		return array(
			'verdict'    => $verdict,
			'diff_milli' => (int) round( 1000 * $d ),
			'ci'         => array(
				'low_milli'  => (int) round( 1000 * $low ),
				'high_milli' => (int) round( 1000 * $high ),
			),
		);
	}

	/**
	 * Intervalo de Wilson al 95 % en milésimas.
	 *
	 * @param int $x Aciertos.
	 * @param int $n Total.
	 * @return array{low_milli:int,high_milli:int}|null Null sin casos.
	 * @throws InvalidArgumentException Si los conteos no son válidos.
	 */
	public static function wilson( int $x, int $n ): ?array {
		if ( $n < 0 || $x < 0 || $x > $n ) {
			throw new InvalidArgumentException( 'invalid_counts' );
		}
		if ( 0 === $n ) {
			return null;
		}
		$w = self::interval( $x, $n );
		return array(
			'low_milli'  => (int) round( 1000 * $w[0] ),
			'high_milli' => (int) round( 1000 * $w[1] ),
		);
	}

	/**
	 * Intervalo de Wilson como fracciones.
	 *
	 * @param int $x Aciertos.
	 * @param int $n Total, mayor que cero.
	 * @return array{0:float,1:float}
	 */
	private static function interval( int $x, int $n ): array {
		$z      = self::Z;
		$p      = $x / $n;
		$den    = 1 + $z * $z / $n;
		$center = ( $p + $z * $z / ( 2 * $n ) ) / $den;
		$half   = $z * sqrt( $p * ( 1 - $p ) / $n + $z * $z / ( 4 * $n * $n ) ) / $den;
		return array( max( 0.0, $center - $half ), min( 1.0, $center + $half ) );
	}

	/**
	 * Si un conteo deja pocos casos de un lado u otro.
	 *
	 * @param int $part Parte.
	 * @param int $whole Total.
	 */
	private function odd( int $part, int $whole ): bool {
		return 0 === $whole || ( $part > 0 && $part < self::MIN_CELL ) || ( $whole - $part > 0 && $whole - $part < self::MIN_CELL );
	}

	/**
	 * Inicio del ensayo.
	 *
	 * @throws InvalidArgumentException Si la fecha no es válida.
	 */
	private function start(): DateTimeImmutable {
		try {
			return new DateTimeImmutable( $this->plan['started_at'], new DateTimeZone( 'UTC' ) );
		} catch ( Throwable ) {
			throw new InvalidArgumentException( 'invalid_plan' );
		}
	}
}

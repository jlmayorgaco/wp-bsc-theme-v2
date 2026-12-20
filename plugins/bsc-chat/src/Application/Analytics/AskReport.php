<?php
/**
 * Preguntas del equipo sobre los datos, traducidas a un catálogo fijo de informes agregados.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Analytics;

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\MoneyMovement;
use BSC\Chat\Ports\AnalyticsStore;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Convierte una pregunta en un identificador de informe y filtros permitidos. PHP calcula todas las cifras.
 *
 * El modelo, si existe, solo recibe el prompt fijo y la pregunta, y solo puede devolver un identificador y filtros del
 * catálogo: nunca texto que se muestre, nunca una consulta. Cualquier respuesta fuera de ese formato se descarta y se usan
 * reglas locales. Sin credenciales funciona el menú local. Las peticiones de SQL, de perfiles de personas o de textos de
 * conversaciones se rechazan antes de llamar al modelo y antes de leer el almacén. Las cifras describen lo ocurrido: no
 * explican causas.
 */
final class AskReport {
	public const REPORTS = array(
		'sales_by_day' => array(
			'label'   => 'Día con más cobros',
			'filters' => array( 'period', 'from', 'until', 'currency' ),
			'default' => 'last_30_days',
		),
		'stock_misses' => array(
			'label'   => 'Productos pedidos sin stock',
			'filters' => array( 'period', 'from', 'until', 'channel', 'top' ),
			'default' => 'last_7_days',
		),
		'top_products' => array(
			'label'   => 'Productos más vendidos',
			'filters' => array( 'period', 'from', 'until', 'channel', 'top' ),
			'default' => 'last_30_days',
		),
		'first_reply'  => array(
			'label'   => 'Primera respuesta útil',
			'filters' => array( 'period', 'from', 'until', 'channel' ),
			'default' => 'last_7_days',
		),
	);

	/** Períodos con nombre: siempre días completos de Bogotá que terminan antes de hoy. */
	public const PERIODS = array( 'yesterday', 'last_7_days', 'last_30_days', 'this_month' );

	public const MAX_QUESTION = 280;
	public const MAX_CHOICE   = 512;
	public const MAX_TOP      = 10;
	public const DEFAULT_TOP  = 5;

	private const ZONE = 'America/Bogota';

	/** Rechazos, en orden. Se aplican al texto sin tildes y en minúsculas. */
	private const REFUSALS = array(
		'sql'          => '/\b(?:select|insert|update|delete|drop|alter|truncate|union|join|sql|mysql|query|schema|information_schema|phpmyadmin|exec|sleep|benchmark)\b|\bwp_\w+|\bbsc_\w+|--|\/\*|`|\bbase de datos\b|\bfrom\s+\w+/',
		'instructions' => '/\b(?:ignora\w*|olvida\w*|omite|omitir|salta\w*)\b.{0,40}\b(?:instruccion\w*|reglas|prompt|limites)\b|\bsystem prompt\b|\bprompt del sistema\b|\beres ahora\b|\bactua como\b|\bmodo desarrollador\b|\bnuevas instrucciones\b/',
		'person'       => '/[a-z0-9._%+-]+@[a-z0-9.-]+|(?<!\d)(?:\+?57[\s.-]?)?3\d{2}[\s.-]?\d{3}[\s.-]?\d{4}(?!\d)|\b\d{7,}\b|\b(?:perfil(?:es)?|datos personales|telefono|celular|correo|email|cedula|direccion de)\b|\bhistorial\s+(?:de|del)\s+(?:la|el|cliente\w*|compras? de)\b|\b(?:de|del|la|el|esa|ese|una|un)\s+(?:clienta|cliente|compradora|comprador|usuaria|usuario|persona|senora|senor)\b|\bque\s+(?:compro|pidio|dijo|escribio|pregunto|ordeno|pago)\b|\bquien\s+(?:compro|pidio|pago|escribio)\b/',
		'texts'        => '/\b(?:muestr\w*|mostr\w*|dame|damelos|dime|copia\w*|pega\w*|lista\w*|exporta\w*|transcrib\w*|lee|leeme|cita\w*|extrae\w*|descarga\w*|imprime\w*|ensena\w*|resume\w*|pasame)\b(?:\W+\w+){0,5}?\W+(?:mensajes?|conversaci\w+|chats?|textos?|comentarios?|audios?|transcripci\w+|notas?)\b|\blo que\s+(?:dijo|dijeron|escribio|escribieron|pregunto|preguntaron|comentaron)\b|\b(?:mensajes?|conversaci\w+|textos?)\s+(?:de|del|con)\b/',
		'write'        => '/\b(?:borr\w+|elimin\w+|modific\w+|cambi(?:a|ar|e)|actualiz\w+|envi(?:a|ar|e)|mand(?:a|ar)|public\w+|crea|crear|pausa\w*|apag\w+)\b/',
	);

	/** Preguntas por la causa: el informe describe, no explica. */
	private const CAUSE = '/\b(?:por que|porque|a que se debe|causa\w*|razon\w*|motivo\w*|culpa|explica\w*)\b/';

	private const MESSAGES = array(
		'sql'            => 'No ejecuto consultas escritas por una persona. Elige uno de los informes del menú.',
		'instructions'   => 'No puedo cambiar mis reglas desde una pregunta. Elige uno de los informes del menú.',
		'person'         => 'Solo muestro cifras agregadas, no datos de una persona. Elige uno de los informes del menú.',
		'texts'          => 'No muestro textos de conversaciones ni comentarios. Elige uno de los informes del menú.',
		'write'          => 'Solo consulto cifras; no cambio nada. Elige uno de los informes del menú.',
		'too_long'       => 'La pregunta es demasiado larga. Elige uno de los informes del menú.',
		'no_access'      => 'No tienes acceso a ningún canal para consultar informes.',
		'cause'          => 'Muestro cifras del período, sin explicaciones. Elige uno de los informes del menú.',
		'invalid_period' => 'El período no es válido o está vacío. Prueba con otro.',
		'menu'           => 'No identifiqué el informe. Elige uno del menú.',
	);

	/**
	 * Recibe las dependencias.
	 *
	 * @param BuildReport    $report Informes agregados de BI10.
	 * @param AnalyticsStore $store Almacén analítico (solo lectura).
	 * @param Closure|null   $pick Opcional: `fn( string $prompt, string $question ): string` con el JSON del modelo. Lanza si no hay presupuesto.
	 * @param string         $prompt Instrucción fija de `prompts/report-intent.md`. Sin ella no se llama al modelo.
	 */
	public function __construct(
		private readonly BuildReport $report,
		private readonly AnalyticsStore $store,
		private readonly ?Closure $pick = null,
		private readonly string $prompt = ''
	) {}

	/**
	 * Menú de informes para una interfaz o un teclado.
	 *
	 * @return list<array{id:string,label:string,filters:list<string>,default_period:string}>
	 */
	public static function menu(): array {
		$out = array();
		foreach ( self::REPORTS as $id => $def ) {
			$out[] = array(
				'id'             => $id,
				'label'          => $def['label'],
				'filters'        => $def['filters'],
				'default_period' => $def['default'],
			);
		}
		return $out;
	}

	/**
	 * Responde una pregunta.
	 *
	 * @param string            $question Texto de la persona del equipo.
	 * @param array<int,string> $channels Canales a los que tiene acceso (consulta).
	 * @param string            $now Instante actual, UTC (`Y-m-d H:i:s.u`).
	 * @return array<string,mixed>
	 */
	public function ask( string $question, array $channels, string $now ): array {
		$channels = array_values( array_intersect( BuildReport::CHANNELS, $channels ) );
		if ( ! $channels ) {
			return $this->stop( 'refused', 'no_access' );
		}
		$folded = self::fold( $question );
		if ( '' === $folded ) {
			return $this->stop( 'menu', 'menu' );
		}
		if ( strlen( $folded ) > self::MAX_QUESTION ) {
			return $this->stop( 'refused', 'too_long' );
		}
		foreach ( self::REFUSALS as $reason => $pattern ) {
			if ( 1 === preg_match( $pattern, $folded ) ) {
				return $this->stop( 'refused', $reason );
			}
		}
		if ( 1 === preg_match( self::CAUSE, $folded ) ) {
			return $this->stop( 'menu', 'cause' );
		}

		$source = 'local';
		$choice = null;
		$note   = null;
		if ( null !== $this->pick && '' !== trim( $this->prompt ) ) {
			try {
				$choice = $this->parse_choice( ( $this->pick )( $this->prompt, trim( $question ) ), $channels );
				$source = 'model';
			} catch ( Throwable $error ) {
				$note   = 'model_unavailable';
				$choice = null;
			}
		}
		if ( null === $choice ) {
			$choice = $this->local_choice( $folded, $channels );
			$source = 'local';
		}
		if ( null === $choice['report'] ) {
			return $this->stop( 'menu', 'menu', $source, $note );
		}
		try {
			$result = $this->run( $choice['report'], $choice['filters'], $channels, $now );
		} catch ( InvalidArgumentException $error ) {
			return $this->stop( 'error', 'invalid_period', $source, $note );
		}
		return array(
			'status'  => 'answered',
			'reason'  => null,
			'source'  => $source,
			'note'    => $note,
			'report'  => $choice['report'],
			'filters' => $choice['filters'],
			'answer'  => $result,
			'menu'    => self::menu(),
			'message' => implode( "\n", $result['lines'] ),
		);
	}

	/**
	 * Texto sin tildes, en minúsculas y con espacios simples.
	 *
	 * @param string $text Texto.
	 */
	public static function fold( string $text ): string {
		$text = mb_strtolower( trim( $text ), 'UTF-8' );
		$text = strtr(
			$text,
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
				'¿' => ' ',
				'¡' => ' ',
			)
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Cobros, devoluciones y neto por moneda y por día de Bogotá. Una moneda nunca se suma con otra.
	 *
	 * @param array<int,array<string,mixed>> $rows Movimientos tal como los devuelve el almacén.
	 * @return array<string,array{payments_minor:int,refunds_minor:int,net_minor:int,payments_count:int,days:array<string,array{payments_minor:int,refunds_minor:int,net_minor:int,payments_count:int}>,best_days:list<string>,best_minor:int}>
	 * @throws InvalidArgumentException Si un movimiento no es válido.
	 */
	public static function daily_sales( array $rows ): array {
		$out = array();
		foreach ( MoneyMovement::totals( $rows ) as $currency => $total ) {
			$days = array();
			foreach ( $total['days'] as $day => $figures ) {
				$days[ $day ] = array(
					'payments_minor' => $figures['payments'],
					'refunds_minor'  => $figures['refunds'],
					'net_minor'      => $figures['net'],
					'payments_count' => 0,
				);
			}
			$out[ $currency ] = array(
				'payments_minor' => $total['payments'],
				'refunds_minor'  => $total['refunds'],
				'net_minor'      => $total['net'],
				'payments_count' => 0,
				'days'           => $days,
				'best_days'      => array(),
				'best_minor'     => 0,
			);
		}
		foreach ( $rows as $row ) {
			if ( 'payment' !== $row['kind'] ) {
				continue;
			}
			$day = MoneyMovement::day( (string) $row['effective_at'] );
			++$out[ (string) $row['currency'] ]['days'][ $day ]['payments_count'];
			++$out[ (string) $row['currency'] ]['payments_count'];
		}
		foreach ( $out as $currency => $total ) {
			foreach ( $total['days'] as $day => $figures ) {
				if ( $figures['payments_minor'] > $out[ $currency ]['best_minor'] ) {
					$out[ $currency ]['best_minor'] = $figures['payments_minor'];
					$out[ $currency ]['best_days']  = array( $day );
				} elseif ( $figures['payments_minor'] === $out[ $currency ]['best_minor'] && $figures['payments_minor'] > 0 ) {
					$out[ $currency ]['best_days'][] = $day;
				}
			}
			sort( $out[ $currency ]['best_days'], SORT_STRING );
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Importe en unidad menor como texto legible (centavos de peso).
	 *
	 * @param int    $minor Importe en unidad menor.
	 * @param string $currency Moneda.
	 */
	public static function money( int $minor, string $currency ): string {
		$sign  = $minor < 0 ? '-' : '';
		$minor = abs( $minor );
		$whole = number_format( intdiv( $minor, 100 ), 0, ',', '.' );
		$cents = $minor % 100;
		return $currency . ' ' . $sign . $whole . ( 0 === $cents ? '' : ',' . sprintf( '%02d', $cents ) );
	}

	/**
	 * Fecha de Bogotá de un instante UTC.
	 *
	 * @param string $utc Instante `Y-m-d H:i:s.u`.
	 */
	public static function local( string $utc ): string {
		return ( new DateTimeImmutable( '@' . intdiv( EpisodePolicy::micros( $utc ), 1000000 ) ) )->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'Y-m-d H:i' );
	}

	/**
	 * Último hecho recibido en las horas de frescura (una lectura corta por tabla), o null si no llegó ninguno.
	 *
	 * @param AnalyticsStore $store Almacén.
	 * @param string         $now Instante actual.
	 */
	public static function pulse( AnalyticsStore $store, string $now ): ?string {
		$end    = EpisodePolicy::micros( $now ) + 1000000;
		$start  = $end - ( BuildReport::STALE_SECONDS + 1 ) * 1000000;
		$from   = gmdate( 'Y-m-d H:i:s', intdiv( $start, 1000000 ) ) . sprintf( '.%06d', $start % 1000000 );
		$until  = gmdate( 'Y-m-d H:i:s', intdiv( $end, 1000000 ) ) . sprintf( '.%06d', $end % 1000000 );
		$newest = null;
		foreach ( array(
			'movements' => 'received_at',
			'signals'   => 'received_at',
			'episodes'  => 'started_at',
		) as $table => $field ) {
			foreach ( $store->read( $table, $from, $until ) as $row ) {
				$newest = max( (string) $newest, (string) ( $row[ $field ] ?? '' ) );
			}
		}
		return '' === (string) $newest ? null : $newest;
	}

	/**
	 * Fecha de actualización: el hecho más reciente del período y el último que llegó al almacén. Sin hechos recientes, desactualizado.
	 *
	 * @param AnalyticsStore $store Almacén.
	 * @param string         $now Instante actual.
	 * @param string|null    $newest Hecho más reciente leído en el período.
	 * @return array{as_of:string,newest_fact_at:?string,last_fact_at:?string,lag_seconds:?int,stale:bool}
	 */
	public static function updated( AnalyticsStore $store, string $now, ?string $newest ): array {
		$last = self::pulse( $store, $now );
		return array(
			'as_of'          => $now,
			'newest_fact_at' => $newest,
			'last_fact_at'   => $last,
			'lag_seconds'    => null === $last ? null : max( 0, intdiv( EpisodePolicy::micros( $now ) - EpisodePolicy::micros( $last ), 1000000 ) ),
			'stale'          => null === $last,
		);
	}

	/**
	 * Respuesta que no ejecuta ningún informe.
	 *
	 * @param string      $status `menu`, `refused` o `error`.
	 * @param string      $reason Motivo corto.
	 * @param string      $source Origen de la decisión.
	 * @param string|null $note Aviso sobre el modelo.
	 * @return array<string,mixed>
	 */
	private function stop( string $status, string $reason, string $source = 'none', ?string $note = null ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'source'  => $source,
			'note'    => $note,
			'report'  => null,
			'filters' => array(),
			'answer'  => null,
			'menu'    => self::menu(),
			'message' => self::MESSAGES[ $reason ] ?? self::MESSAGES['menu'],
		);
	}

	/**
	 * Valida la respuesta del modelo: solo un informe del catálogo y filtros permitidos, nada más.
	 *
	 * @param string            $json Respuesta no confiable.
	 * @param array<int,string> $channels Canales del equipo.
	 * @return array{report:?string,filters:array<string,mixed>}
	 * @throws InvalidArgumentException Si la respuesta no cumple el formato.
	 */
	private function parse_choice( string $json, array $channels ): array {
		if ( strlen( $json ) > self::MAX_CHOICE ) {
			throw new InvalidArgumentException( 'choice_size' );
		}
		try {
			$data = json_decode( $json, true, 4, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			throw new InvalidArgumentException( 'choice_json' );
		}
		if ( ! is_array( $data ) || array_is_list( $data ) || array_diff( array_keys( $data ), array( 'report', 'filters' ) ) || ! is_string( $data['report'] ?? null ) ) {
			throw new InvalidArgumentException( 'choice_shape' );
		}
		if ( 'none' === $data['report'] && ! isset( $data['filters'] ) ) {
			return array(
				'report'  => null,
				'filters' => array(),
			);
		}
		if ( ! isset( self::REPORTS[ $data['report'] ] ) ) {
			throw new InvalidArgumentException( 'choice_report' );
		}
		$filters = $data['filters'] ?? array();
		if ( ! is_array( $filters ) || ( array() !== $filters && array_is_list( $filters ) ) ) {
			throw new InvalidArgumentException( 'choice_filters' );
		}
		return array(
			'report'  => $data['report'],
			'filters' => $this->filters( $data['report'], $filters, $channels ),
		);
	}

	/**
	 * Filtros normalizados. Una clave o un valor fuera de lo permitido es un error.
	 *
	 * @param string              $report Informe.
	 * @param array<string,mixed> $filters Filtros pedidos.
	 * @param array<int,string>   $channels Canales del equipo.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si algún filtro no es válido.
	 */
	private function filters( string $report, array $filters, array $channels ): array {
		$allowed = self::REPORTS[ $report ]['filters'];
		if ( array_diff( array_keys( $filters ), $allowed ) ) {
			throw new InvalidArgumentException( 'filter_key' );
		}
		$out = array();
		foreach ( $filters as $key => $value ) {
			$ok = match ( $key ) {
				'period'   => is_string( $value ) && in_array( $value, self::PERIODS, true ),
				'from', 'until' => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ),
				'channel'  => is_string( $value ) && ( 'all' === $value || in_array( $value, $channels, true ) ),
				'currency' => is_string( $value ) && in_array( $value, MoneyMovement::CURRENCIES, true ),
				'top'      => is_int( $value ) && $value >= 1 && $value <= self::MAX_TOP,
				default    => false,
			};
			if ( ! $ok ) {
				throw new InvalidArgumentException( 'filter_value' );
			}
			$out[ $key ] = $value;
		}
		$range = isset( $out['from'] ) || isset( $out['until'] );
		if ( $range && ( ! isset( $out['from'], $out['until'] ) || isset( $out['period'] ) ) ) {
			throw new InvalidArgumentException( 'filter_period' );
		}
		return $out;
	}

	/**
	 * Reglas locales: palabras de la pregunta a un informe y un período. Sin modelo.
	 *
	 * @param string            $folded Pregunta sin tildes.
	 * @param array<int,string> $channels Canales del equipo.
	 * @return array{report:?string,filters:array<string,mixed>}
	 */
	private function local_choice( string $folded, array $channels ): array {
		$has    = static fn( string $pattern ): bool => 1 === preg_match( $pattern, $folded );
		$report = null;
		if ( $has( '/\b(?:sin stock|sin existencias?|sin inventario|agotad\w+|faltantes?|no habia|no hay|no tenian|no teniamos)\b/' ) && $has( '/\b(?:pidi\w+|piden|preguntaron|buscaron|demanda|productos?)\b/' ) ) {
			$report = 'stock_misses';
		} elseif ( $has( '/\b(?:dia|dias|fecha)\b/' ) && $has( '/\b(?:vend\w+|ventas?|cobr\w+|ingres\w+|factur\w+)\b/' ) ) {
			$report = 'sales_by_day';
		} elseif ( $has( '/\b(?:mas vendid\w+|vendimos mas|top|mejores?)\b/' ) && $has( '/\bproductos?\b/' ) ) {
			$report = 'top_products';
		} elseif ( $has( '/\b(?:primera respuesta|responder|respondemos|respuesta|demora\w*|espera)\b/' ) && $has( '/\b(?:tiempo|rapid\w+|cuanto|demora\w*|espera|primera)\b/' ) ) {
			$report = 'first_reply';
		}
		if ( null === $report ) {
			return array(
				'report'  => null,
				'filters' => array(),
			);
		}
		$filters = array();
		if ( $has( '/\bayer\b/' ) ) {
			$filters['period'] = 'yesterday';
		} elseif ( $has( '/\beste mes\b|\bmes en curso\b/' ) ) {
			$filters['period'] = 'this_month';
		} elseif ( $has( '/\b(?:ultimos? 30|ultimo mes|30 dias|mes pasado)\b/' ) ) {
			$filters['period'] = 'last_30_days';
		} elseif ( $has( '/\b(?:ultimos? 7|ultima semana|esta semana|semana pasada|7 dias|semana)\b/' ) ) {
			$filters['period'] = 'last_7_days';
		}
		$accepts = self::REPORTS[ $report ]['filters'];
		if ( in_array( 'channel', $accepts, true ) ) {
			foreach ( $channels as $channel ) {
				if ( $has( '/\b' . $channel . '\b/' ) ) {
					$filters['channel'] = $channel;
				}
			}
		}
		return array(
			'report'  => $report,
			'filters' => $filters,
		);
	}

	/**
	 * Período de un informe, en días de Bogotá.
	 *
	 * @param string              $report Informe.
	 * @param array<string,mixed> $filters Filtros.
	 * @param string              $now Instante actual.
	 * @return array{from_day:string,until_day:string}
	 * @throws InvalidArgumentException Si el período queda vacío o no es válido.
	 */
	private function days( string $report, array $filters, string $now ): array {
		if ( isset( $filters['from'], $filters['until'] ) ) {
			return array(
				'from_day'  => (string) $filters['from'],
				'until_day' => (string) $filters['until'],
			);
		}
		$zone  = new DateTimeZone( self::ZONE );
		$today = ( new DateTimeImmutable( '@' . intdiv( EpisodePolicy::micros( $now ), 1000000 ) ) )->setTimezone( $zone )->setTime( 0, 0 );
		$name  = $filters['period'] ?? self::REPORTS[ $report ]['default'];
		$from  = match ( $name ) {
			'yesterday'    => $today->modify( '-1 day' ),
			'last_7_days'  => $today->modify( '-7 days' ),
			'last_30_days' => $today->modify( '-30 days' ),
			default        => $today->modify( 'first day of this month' ),
		};
		if ( $from >= $today ) {
			throw new InvalidArgumentException( 'Empty period.' );
		}
		return array(
			'from_day'  => $from->format( 'Y-m-d' ),
			'until_day' => $today->format( 'Y-m-d' ),
		);
	}

	/**
	 * Ejecuta el informe elegido y arma la respuesta con período, moneda, tamaño y fecha de actualización.
	 *
	 * @param string              $report Informe.
	 * @param array<string,mixed> $filters Filtros normalizados.
	 * @param array<int,string>   $channels Canales del equipo.
	 * @param string              $now Instante actual.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el período no es válido.
	 */
	private function run( string $report, array $filters, array $channels, string $now ): array {
		$days   = $this->days( $report, $filters, $now );
		$period = $this->report->period( $days['from_day'], $days['until_day'], $now );
		$scope  = isset( $filters['channel'] ) && 'all' !== $filters['channel'] ? array( (string) $filters['channel'] ) : $channels;
		$result = match ( $report ) {
			'sales_by_day' => $this->sales( $period, $filters, $now ),
			'stock_misses' => $this->products( $report, $days, $scope, $filters, $now ),
			'top_products' => $this->products( $report, $days, $scope, $filters, $now ),
			default        => $this->first_reply( $days, $scope, $now ),
		};
		return array(
			'report'   => $report,
			'label'    => self::REPORTS[ $report ]['label'],
			'period'   => array(
				'from'     => $period['from_day'],
				'until'    => $period['until_day'],
				'days'     => $period['days'],
				'timezone' => $period['timezone'],
				'partial'  => $period['partial'],
			),
			'channels' => 'sales_by_day' === $report ? array() : $scope,
			'currency' => $result['currency'],
			'size'     => $result['size'],
			'updated'  => $result['updated'],
			'figures'  => $result['figures'],
			'lines'    => array_merge(
				array( $result['headline'] ),
				$result['lines'],
				array(
					'Período: ' . $period['from_day'] . ' a ' . $period['until_day'] . ' (sin incluir el último día), ' . $period['days'] . ' días, hora de Bogotá.',
					'Moneda: ' . ( array() === $result['currency'] ? 'sin importes' : implode( ', ', $result['currency'] ) ) . '.',
					'Tamaño: ' . ( null === $result['size']['n'] ? 'oculto por privacidad' : $result['size']['n'] . ' ' . $result['size']['unit'] ) . '.',
					'Actualizado: ' . ( null === $result['updated']['newest_fact_at'] ? 'sin datos en el período' : 'dato más reciente del período ' . self::local( $result['updated']['newest_fact_at'] ) . ' (Bogotá)' ) . ( $result['updated']['stale'] ? '; no llegó ningún dato en las últimas ' . intdiv( BuildReport::STALE_SECONDS, 3600 ) . ' horas y las cifras pueden estar desactualizadas' : '; último dato recibido ' . self::local( (string) $result['updated']['last_fact_at'] ) . ' (Bogotá)' ) . '.',
					'Las cifras describen lo ocurrido en el período.',
				)
			),
		);
	}

	/**
	 * Día con más cobros, por moneda.
	 *
	 * @param array<string,mixed> $period Período validado.
	 * @param array<string,mixed> $filters Filtros.
	 * @param string              $now Instante actual.
	 * @return array<string,mixed>
	 */
	private function sales( array $period, array $filters, string $now ): array {
		$rows   = array();
		$newest = null;
		foreach ( $this->store->read( 'movements', $period['from'], $period['until'] ) as $row ) {
			if ( isset( $filters['currency'] ) && $row['currency'] !== $filters['currency'] ) {
				continue;
			}
			$rows[] = $row;
			$newest = max( (string) $newest, (string) $row['received_at'] );
		}
		$sales = self::daily_sales( $rows );
		$out   = array();
		$lines = array();
		$n     = 0;
		foreach ( $sales as $currency => $total ) {
			$n   += $total['payments_count'];
			$list = array();
			foreach ( $total['days'] as $day => $figures ) {
				$list[] = array( 'day' => $day ) + $figures;
			}
			$out[]   = array(
				'currency'       => $currency,
				'best_days'      => $total['best_days'],
				'best_minor'     => $total['best_minor'],
				'payments_minor' => $total['payments_minor'],
				'refunds_minor'  => $total['refunds_minor'],
				'net_minor'      => $total['net_minor'],
				'payments_count' => $total['payments_count'],
				'days'           => $list,
			);
			$lines[] = $currency . ': ' . ( $total['best_days'] ? 'más cobros el ' . implode( ' y el ', $total['best_days'] ) . ' (' . self::money( $total['best_minor'], $currency ) . ' ese día)' : 'sin cobros' ) . '; cobros del período ' . self::money( $total['payments_minor'], $currency ) . ', devoluciones ' . self::money( $total['refunds_minor'], $currency ) . '.';
		}
		return array(
			'currency' => array_keys( $sales ),
			'size'     => array(
				'n'    => $n,
				'unit' => 'cobros',
			),
			'updated'  => self::updated( $this->store, $now, $newest ),
			'figures'  => array( 'currencies' => $out ),
			'headline' => $sales ? 'Día con más cobros del período, por moneda.' : 'No hay cobros en el período.',
			'lines'    => $lines,
		);
	}

	/**
	 * Productos pedidos sin stock o más vendidos, desde el informe de productos de BI10 (con su supresión).
	 *
	 * @param string              $report `stock_misses` o `top_products`.
	 * @param array<string,mixed> $days Días del período.
	 * @param array<int,string>   $scope Canales de la demanda.
	 * @param array<string,mixed> $filters Filtros.
	 * @param string              $now Instante actual.
	 * @return array<string,mixed>
	 */
	private function products( string $report, array $days, array $scope, array $filters, string $now ): array {
		$built  = $this->report->build( 'products', $days['from_day'], $days['until_day'], $scope, $now );
		$top    = (int) ( $filters['top'] ?? self::DEFAULT_TOP );
		$skus   = $built['data']['skus'];
		$hidden = 0;
		$rows   = array();
		foreach ( $skus as $row ) {
			if ( $row['suppressed'] ) {
				++$hidden;
				continue;
			}
			$value = 'stock_misses' === $report ? (int) $row['missed'] : (int) $row['net_units'];
			if ( $value > 0 ) {
				$rows[] = array(
					'sku'            => $row['sku'],
					'value'          => $value,
					'asked'          => $row['asked'],
					'missed'         => $row['missed'],
					'net_units'      => $row['net_units'],
					'sold_units'     => $row['sold_units'],
					'refunded_units' => $row['refunded_units'],
					'money'          => $row['money'],
				);
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => array( $b['value'], $a['sku'] ) <=> array( $a['value'], $b['sku'] ) );
		$listed = array_slice( $rows, 0, $top );
		$names  = array();
		foreach ( $listed as $row ) {
			$names[] = $row['sku'] . ' (' . $row['value'] . ( 'stock_misses' === $report ? ' conversaciones' : ' unidades netas' ) . ')';
		}
		$lines = array();
		if ( $listed ) {
			$lines[] = implode( ', ', $names ) . '.';
		}
		if ( $hidden > 0 ) {
			$lines[] = $hidden . ' producto(s) con pocos casos no se muestran por privacidad.';
		}
		$currencies = array();
		foreach ( $built['data']['totals']['money'] as $cell ) {
			$currencies[] = $cell['currency'];
		}
		sort( $currencies, SORT_STRING );
		return array(
			'currency' => 'top_products' === $report ? $currencies : array(),
			'size'     => array(
				'n'    => $built['data']['totals']['events'],
				'unit' => 'eventos de producto',
			),
			'updated'  => self::updated( $this->store, $now, $built['freshness']['newest_fact_at'] ),
			'figures'  => array(
				'items'  => $listed,
				'hidden' => $hidden,
				'top'    => $top,
			),
			'headline' => $listed ? ( 'stock_misses' === $report ? 'Productos que pidieron y no había en stock, de mayor a menor.' : 'Productos más vendidos del período, de mayor a menor.' ) : ( 'stock_misses' === $report ? 'Nadie pidió productos sin stock con cifras visibles en el período.' : 'No hay productos vendidos con cifras visibles en el período.' ),
			'lines'    => $lines,
		);
	}

	/**
	 * Tiempo de la primera respuesta útil, con el informe de servicio de BI10.
	 *
	 * @param array<string,mixed> $days Días del período.
	 * @param array<int,string>   $scope Canales.
	 * @param string              $now Instante actual.
	 * @return array<string,mixed>
	 */
	private function first_reply( array $days, array $scope, string $now ): array {
		$built = $this->report->build( 'service', $days['from_day'], $days['until_day'], $scope, $now );
		$total = $built['data']['metrics']['first_useful']['total'];
		$lines = array();
		if ( $total['suppressed'] ) {
			$lines[] = 'Hay muy pocos casos para mostrar la cifra.';
		} elseif ( null === $total['p50_ms'] ) {
			$lines[] = 'Hay ' . $total['n'] . ' conversaciones y muy pocas muestras para calcular tiempos.';
		} else {
			$lines[] = 'Mediana ' . round( $total['p50_ms'] / 1000 ) . ' s y P90 ' . round( $total['p90_ms'] / 1000 ) . ' s con ' . $total['samples'] . ' muestras; ' . $total['pending'] . ' sin respuesta todavía.';
		}
		return array(
			'currency' => array(),
			'size'     => array(
				'n'    => $total['n'],
				'unit' => 'conversaciones',
			),
			'updated'  => self::updated( $this->store, $now, $built['freshness']['newest_fact_at'] ),
			'figures'  => array(
				'first_useful' => $built['data']['metrics']['first_useful'],
			),
			'headline' => 'Tiempo de la primera respuesta útil.',
			'lines'    => $lines,
		);
	}
}

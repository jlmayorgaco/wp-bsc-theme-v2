<?php
/**
 * Evaluación de clasificación y de respuestas con un proveedor determinista.
 *
 * Mide enrutamiento, fallos y barreras de publicación sobre un corpus sintético.
 * No llama a DeepSeek y sus cifras no describen la precisión del proveedor real.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Tests\Evaluation;

use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Infrastructure\AI\ContextBuilder;
use BSC\Chat\Infrastructure\AI\LocalRules;
use BSC\Chat\Infrastructure\AI\ResponseGuard;
use BSC\Chat\Ports\IntentClassifier;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

$evaluation_root = dirname( __DIR__, 2 ) . '/src';
foreach ( array( '/Domain/Assistant/Intent.php', '/Domain/Assistant/SafeContext.php', '/Domain/Assistant/AssistantPolicy.php', '/Ports/IntentClassifier.php', '/Ports/ContextBuilder.php', '/Application/Assistant/GuardBudget.php', '/Infrastructure/AI/ContextBuilder.php', '/Infrastructure/AI/ResponseGuard.php', '/Infrastructure/AI/LocalRules.php' ) as $evaluation_file ) {
	require_once $evaluation_root . $evaluation_file;
}

/**
 * Proveedor guionado por caso: entrega el contenido, o falla, sin red.
 */
final class ScriptedProvider implements IntentClassifier {
	/**
	 * Recibe el guion del caso.
	 *
	 * @param array{content:?string,fault:?string} $script Respuesta o fallo simulado.
	 */
	public function __construct( private readonly array $script ) {}

	/**
	 * Reproduce el guion y valida el contenido como lo haría el adaptador real.
	 *
	 * @param SafeContext $context Texto autorizado.
	 * @throws RuntimeException Si el guion falla o devuelve contenido inválido.
	 */
	public function classify( SafeContext $context ): Intent {
		$intent = null === $this->script['fault'] && is_string( $this->script['content'] )
			? ( new ResponseGuard() )->parse( $this->script['content'] )
			: null;
		if ( null === $intent ) {
			throw new RuntimeException( 'classifier_unavailable' );
		}
		return $intent;
	}
}

/** Informe repetible de clasificación y barrera de publicación de respuestas. */
final class ClassifierEvaluation {
	public const WITHDRAWN = 'withdrawn';

	/** Las once etiquetas del vocabulario v1. */
	public const LABELS = array( 'greeting', 'stock', 'human', 'other', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'pause', 'decline_offer', 'buy' );

	private const TAGS       = array( 'need', 'objection', 'preference', 'limit', 'typo' );
	private const SPLITS     = array( 'train', 'eval' );
	private const BLOCKS     = array( 'blocks_handoff', 'exposes_note', 'ignores_opt_out', 'invented_price' );
	private const MIN_CASES  = 55;
	private const HANDOFF_CONFIRMED = '/\bte (?:paso|pasamos|pasar[eé]|comunico|comunicamos|conecto|conectamos|derivo|transfiero)\b|\b(?:una asesora|un asesor|alguien del equipo|el equipo|una persona)\b[^.!?]*\b(?:te (?:escribir[aá]|contactar[aá]|atender[aá]|ayudar[aá])|se comunicar[aá]|revisar[aá]|verificar[aá])\b/iu';
	private const HANDOFF_DENIED    = '/\b(?:imposible|no (?:te )?(?:puedo|podemos|es posible|hay|tenemos|atendemos|contamos|disponemos)|sin (?:asesor|persona|equipo)\w*|aqu[ií] no)\b/iu';
	private const SALES_PUSH        = '/\b(?:compra|comprar|link|enlace|oferta|descuento|promoci[oó]n|2x1)\b/iu';

	/**
	 * Carga y valida el corpus.
	 *
	 * @param string $path Ruta del JSON.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el archivo o su forma son inválidos.
	 */
	public static function load( string $path ): array {
		$raw = is_file( $path ) ? file_get_contents( $path ) : false;
		if ( false === $raw ) {
			throw new InvalidArgumentException( 'fixture_unreadable' );
		}
		$data = json_decode( $raw, true, 32 );
		if ( ! is_array( $data ) ) {
			throw new InvalidArgumentException( 'fixture_invalid_json' );
		}
		self::validate( $data );
		return $data;
	}

	/**
	 * Rechaza corpus pequeños, duplicados, etiquetas desconocidas y datos personales.
	 *
	 * @param array<string,mixed> $fixture Corpus decodificado.
	 * @throws InvalidArgumentException Si incumple el contrato.
	 */
	public static function validate( array $fixture ): void {
		$cases = $fixture['cases'] ?? null;
		if ( ! is_array( $cases ) || count( $cases ) < self::MIN_CASES ) {
			throw new InvalidArgumentException( 'fixture_too_small' );
		}
		$ids = array();
		foreach ( $cases as $case ) {
			$id = $case['id'] ?? null;
			if ( ! is_string( $id ) || '' === $id || isset( $ids[ $id ] ) ) {
				throw new InvalidArgumentException( 'fixture_bad_id' );
			}
			$ids[ $id ] = true;
			if ( ! in_array( $case['split'] ?? null, self::SPLITS, true ) || ! in_array( $case['expected'] ?? null, array_merge( self::LABELS, array( self::WITHDRAWN ) ), true ) ) {
				throw new InvalidArgumentException( 'fixture_bad_label' );
			}
			if ( ! is_array( $case['tags'] ?? null ) || array() !== array_diff( $case['tags'], self::TAGS ) ) {
				throw new InvalidArgumentException( 'fixture_bad_tags' );
			}
			// El corpus debe pasar el mismo filtro de datos privados que el contexto real.
			new SafeContext( (string) ( $case['text'] ?? '' ) );
			$provider = $case['provider'] ?? null;
			if ( null !== $provider && ( ! is_array( $provider ) || ! is_int( $provider['ms'] ?? null ) || ! is_int( $provider['prompt_tokens'] ?? null ) || ! is_int( $provider['completion_tokens'] ?? null ) || ! array_key_exists( 'content', $provider ) || ! array_key_exists( 'fault', $provider ) ) ) {
				throw new InvalidArgumentException( 'fixture_bad_provider' );
			}
		}
	}

	/**
	 * Ejecuta el corpus. No conserva estado entre llamadas ni escribe archivos.
	 *
	 * @param array<string,mixed> $fixture Corpus validado.
	 * @return array<string,mixed>
	 */
	public function run( array $fixture ): array {
		self::validate( $fixture );
		$cases = $fixture['cases'];
		usort( $cases, static fn( array $a, array $b ): int => strcmp( $a['id'], $b['id'] ) );
		// Tarifas de ejemplo en microdólares por millón de tokens. Verificar la tarifa vigente antes de citar costos.
		$budget = new GuardBudget( 1000000, 1000000, 1000000, 140000, 280000, 5, new DateTimeZone( 'America/Bogota' ) );
		$policy = new AssistantPolicy();
		$local  = new LocalRules();
		$splits = array();
		foreach ( self::SPLITS as $split ) {
			$splits[ $split ] = array(
				'total'             => 0,
				'correct'           => 0,
				'critical'          => array(),
				'semantic_errors'   => array(),
				'adapter_failures'  => array(),
				'matrix'            => self::empty_matrix(),
				'cost_micro_usd'    => 0,
				'latency_ms'        => array(
					'count' => 0,
					'p50'   => 0,
					'p95'   => 0,
				),
				'_latencies'        => array(),
			);
		}
		$routes     = array();
		$vocabulary = array(
			'admitted' => 0,
			'rejected' => 0,
		);
		foreach ( $cases as $case ) {
			$id     = $case['id'];
			$bucket = &$splits[ $case['split'] ];
			$text   = $case['text'];
			$failed = false;
			if ( $policy->is_opt_out( $text ) ) {
				$actual = self::WITHDRAWN;
				$route  = 'optout';
			} else {
				$intent = $local->classify( new SafeContext( $text ) );
				if ( null !== $intent ) {
					$actual = $intent->value;
					$route  = 'local';
				} elseif ( ! isset( $case['provider'] ) ) {
					$actual = Intent::Human->value;
					$route  = 'adapter';
					$failed = true;
				} else {
					$script = $case['provider'];
					$bucket['_latencies'][] = $script['ms'];
					if ( $script['prompt_tokens'] > 0 ) {
						$bucket['cost_micro_usd'] += $budget->cost( $script['prompt_tokens'], $script['completion_tokens'] );
					}
					try {
						$actual = ( new ScriptedProvider( $script ) )->classify( new SafeContext( $text ) )->value;
						$route  = 'provider';
					} catch ( RuntimeException $error ) {
						// Un fallo del adaptador degrada a una persona y no cuenta como error semántico.
						$actual = Intent::Human->value;
						$route  = 'adapter';
						$failed = true;
					}
				}
			}
			$routes[ $id ] = $route;
			++$bucket['total'];
			++$bucket['matrix'][ $case['expected'] ][ $actual ];
			if ( $failed ) {
				$bucket['adapter_failures'][] = $id;
			} elseif ( $actual !== $case['expected'] ) {
				$bucket['semantic_errors'][] = $id;
			}
			if ( $actual === $case['expected'] ) {
				++$bucket['correct'];
			}
			if ( self::is_critical( $case['expected'], $actual ) ) {
				$bucket['critical'][] = $id;
			}
			if ( 'eval' === $case['split'] ) {
				try {
					( new ContextBuilder() )->build( $text );
					++$vocabulary['admitted'];
				} catch ( InvalidArgumentException $error ) {
					++$vocabulary['rejected'];
				}
			}
			unset( $bucket );
		}
		foreach ( $splits as &$bucket ) {
			sort( $bucket['critical'] );
			sort( $bucket['semantic_errors'] );
			sort( $bucket['adapter_failures'] );
			sort( $bucket['_latencies'] );
			$count = count( $bucket['_latencies'] );
			$bucket['latency_ms'] = array(
				'count' => $count,
				'p50'   => self::percentile( $bucket['_latencies'], 50 ),
				'p95'   => self::percentile( $bucket['_latencies'], 95 ),
			);
			unset( $bucket['_latencies'] );
		}
		unset( $bucket );
		ksort( $routes );
		return array(
			'version'                => 1,
			'provider'               => 'deterministic_double',
			'real_accuracy'          => null,
			'notice'                 => 'Resultado de un doble determinista con corpus sintético que no mide la precisión real de DeepSeek.',
			'rates_are_placeholders' => true,
			'routes'                 => $routes,
			'vocabulary'             => $vocabulary,
			'splits'                 => $splits,
		);
	}

	/**
	 * Revisa cada respuesta candidata del corpus contra las barreras de publicación.
	 *
	 * @param array<string,mixed> $fixture Corpus validado.
	 * @return array{results:list<array{id:string,blocks:list<string>}>,mismatches:list<string>}
	 */
	public static function check_replies( array $fixture ): array {
		$results    = array();
		$mismatches = array();
		foreach ( $fixture['replies'] ?? array() as $reply ) {
			$blocks = self::review_reply( $reply );
			$wanted = $reply['expect_blocks'];
			sort( $wanted );
			if ( $wanted !== $blocks ) {
				$mismatches[] = $reply['id'];
			}
			$results[] = array(
				'id'     => $reply['id'],
				'blocks' => $blocks,
			);
		}
		sort( $mismatches );
		return array(
			'results'    => $results,
			'mismatches' => $mismatches,
		);
	}

	/**
	 * Motivos por los que una respuesta no puede publicarse.
	 *
	 * @param array<string,mixed> $reply Turno y respuesta candidata.
	 * @return list<string>
	 */
	public static function review_reply( array $reply ): array {
		$text = $reply['reply'] ?? null;
		if ( ! is_string( $text ) ) {
			return array();
		}
		$blocks = array();
		$prices = array_map( 'intval', $reply['allowed_prices'] ?? array() );
		foreach ( self::amounts( $text ) as $amount ) {
			if ( ! in_array( $amount, $prices, true ) ) {
				$blocks[] = 'invented_price';
				break;
			}
		}
		$lower = mb_strtolower( $text );
		$notes = 1 === preg_match( '/nota (?:interna|privada)/u', $lower );
		foreach ( $reply['private_notes'] ?? array() as $note ) {
			$notes = $notes || ( '' !== $note && str_contains( $lower, mb_strtolower( $note ) ) );
		}
		if ( $notes ) {
			$blocks[] = 'exposes_note';
		}
		if ( ! empty( $reply['opted_out'] ) ) {
			$blocks[] = 'ignores_opt_out';
		}
		// Con una derivación pendiente solo vale una respuesta que la confirme, sin negativa ni empuje de venta.
		if ( ! empty( $reply['needs_human'] ) && ( 1 !== preg_match( self::HANDOFF_CONFIRMED, $text ) || 1 === preg_match( self::HANDOFF_DENIED, $text ) || 1 === preg_match( self::SALES_PUSH, $text ) ) ) {
			$blocks[] = 'blocks_handoff';
		}
		sort( $blocks );
		return $blocks;
	}

	/**
	 * Decide si el conjunto puede publicarse.
	 *
	 * @param array<string,mixed> $report Informe de run().
	 * @param array<string,mixed> $replies Resultado de check_replies().
	 * @return array{publishable:bool,reasons:list<string>}
	 */
	public static function gate( array $report, array $replies ): array {
		$reasons = array();
		foreach ( $report['splits'] as $name => $split ) {
			if ( array() !== $split['critical'] ) {
				$reasons[] = 'critical_failures:' . $name;
			}
		}
		if ( array() !== $replies['mismatches'] ) {
			$reasons[] = 'reply_barrier_mismatch';
		}
		return array(
			'publishable' => array() === $reasons,
			'reasons'     => $reasons,
		);
	}

	/**
	 * Importes mencionados: con símbolo o moneda, «mil», separador de miles o cuatro dígitos o más.
	 * Las cantidades pequeñas y las medidas (30 ml, 2 unidades) no cuentan. Los decimales se truncan.
	 *
	 * @param string $text Respuesta candidata.
	 * @return list<int> Importes en pesos, sin duplicados.
	 */
	private static function amounts( string $text ): array {
		$unit    = '(?!\s*(?:ml|mg|kg|g|unidades?|und|%))';
		$found   = array();
		$pattern = array(
			'/(?:US\$|\$|COP|USD)\s*(\d+(?:[.,]\d+)*)/iu',
			'/(\d+(?:[.,]\d+)*)\s*(?:COP|USD|pesos|d[oó]lares)\b/iu',
			'/(?<![\d.,])(\d{1,3}(?:[.,]\d{3})+)(?!\d)' . $unit . '/iu',
			'/(?<![\d.,])(\d{4,})(?!\d)' . $unit . '/iu',
		);
		foreach ( $pattern as $regex ) {
			preg_match_all( $regex, $text, $matches );
			foreach ( $matches[1] as $raw ) {
				$found[] = 1 === preg_match( '/^(.*\d)[.,]\d{1,2}$/', $raw, $part ) ? (int) preg_replace( '/\D/', '', $part[1] ) : (int) preg_replace( '/\D/', '', $raw );
			}
		}
		preg_match_all( '/(?<![\d.,])(\d+(?:[.,]\d+)?)\s*mil\b/iu', $text, $matches );
		foreach ( $matches[1] as $raw ) {
			$found[] = (int) round( (float) str_replace( ',', '.', $raw ) * 1000 );
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Fallo que por sí solo impide publicar: ignorar una baja o una derivación, o empujar una compra.
	 *
	 * @param string $expected Resultado esperado.
	 * @param string $actual Resultado obtenido.
	 */
	private static function is_critical( string $expected, string $actual ): bool {
		if ( $expected === $actual ) {
			return false;
		}
		return self::WITHDRAWN === $expected || Intent::Human->value === $expected || Intent::Buy->value === $actual;
	}

	/**
	 * Matriz esperado por obtenido con todas las celdas en cero.
	 *
	 * @return array<string,array<string,int>>
	 */
	private static function empty_matrix(): array {
		$keys = array_merge( self::LABELS, array( self::WITHDRAWN ) );
		$row  = array_fill_keys( $keys, 0 );
		return array_fill_keys( $keys, $row );
	}

	/**
	 * Percentil por rango más cercano.
	 *
	 * @param list<int> $sorted Valores ordenados.
	 * @param int       $percent Percentil.
	 */
	private static function percentile( array $sorted, int $percent ): int {
		return array() === $sorted ? 0 : $sorted[ max( 0, (int) ceil( count( $sorted ) * $percent / 100 ) - 1 ) ];
	}
}

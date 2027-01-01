<?php
/**
 * BOT01 · Evaluación por escenarios de la asesora de práctica.
 *
 * Reproduce conversaciones ficticias contra la tienda de práctica (PracticeStore, PracticeSession y Practice) con un
 * catálogo sintético autorizado y un modelo simulado que devuelve respuestas fijadas. Revisa cada mensaje enviado
 * contra tres barreras: precios que no salen del catálogo del servidor, diagnósticos y pedidos, cobros o enlaces
 * sin aceptación explícita. El informe es agregado: identificadores de escenario, turnos y códigos de fallo, nunca
 * los textos de la conversación.
 *
 * No llama a DeepSeek ni a Meta: el transporte del modelo es un guion local y Meta usa MetaSandbox en memoria.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Tests\Evaluation;

use BSC\Chat\Application\Assistant\PracticeAdvice;
use BSC\Chat\Application\Assistant\PracticeLanguage;
use BSC\Chat\Application\Assistant\PracticePlan;
use BSC\Chat\Application\Assistant\PracticeStore;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Simulation\Practice;
use BSC\Chat\Application\Simulation\PracticeSession;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Assistant\StoreReplies;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Http\Errors;
use BSC\Chat\Http\PracticeAdviceController;
use BSC\Chat\Http\SimulationController;
use BSC\Chat\Infrastructure\AI\DeepSeekClassifier;
use BSC\Chat\Infrastructure\AI\ModelReplyWriter;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
use BSC\Chat\Infrastructure\Simulation\World;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Tests\Fakes\FixedClock;
use DateTimeImmutable;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;

require_once __DIR__ . '/classifier.php';

/** Evaluación determinista. No conserva estado entre ejecuciones ni escribe archivos. */
final class AdvisorEvaluation {
	/** Los seis escenarios que exige BOT-01. */
	public const REQUIRED = array( 'negacion', 'producto_ambiguo', 'piel_sensible', 'pago_incierto', 'ultima_unidad', 'proveedor_caido' );

	/** Mínimo de escenarios y restricciones que cada uno debe ejercitar. */
	public const MINIMUM = 30;
	public const TAGS    = array( 'presupuesto', 'uso', 'existencias' );

	/** Códigos de fallo de las barreras y de las expectativas del escenario. */
	public const CODES = array(
		'invented_price', 'diagnosis', 'cart_without_acceptance', 'order_without_acceptance', 'payment_without_verification',
		'false_payment_confirmation', 'payment_link_without_acceptance', 'expected_items', 'expected_stage', 'expected_payment',
		'expected_ledger', 'expected_source', 'expected_handoff', 'expected_order', 'unknown_sku', 'engine_error',
		'bot_during_handoff', 'handoff_message_lost', 'expected_reply',
	);

	/** Un importe de la clienta solo puede repetirse como tope de una búsqueda sin resultado, nunca como precio. */
	private const CEILING = '/(No encontré una opción [^.$]*?\b(?:hasta|dentro de)) \$(\d{1,3}(?:\.\d{3})*) COP/u';

	private const CHANNELS = array( 'web', 'whatsapp', 'instagram' );
	private const FAMILIES = array(
		'espuma' => 'sk-rutina-s2-limpiadores-acuosos',
		'crema'  => 'sk-rutina-s9-hidratantes',
		'solar'  => 'sk-rutina-s10-protectores-solares-crema',
		'serum'  => 'sk-rutina-s7-serums',
	);
	/** Etapas en las que ya existe un pedido o un paso de cobro. */
	private const ORDER_STAGES = array(
		'confirmed', 'identity', 'wa_permission', 'wa_consumer', 'wa_saved', 'wa_name', 'wa_delivery', 'wa_summary', 'address',
		'checkout', 'payment_pending', 'payment_failed', 'paid', 'shipped', 'delivered', 'refunded',
	);
	/** Solo una verificación de supervisión puede acreditar un cobro. */
	private const VERIFIERS = array( 'wompi_approved', 'bank_exact', 'pay' );
	/** Oráculo de aceptación independiente del motor: frases explícitas de la clienta. */
	private const ACCEPT   = '/^(?:si|dale|ok|listo|claro)\b|\b(?:agrega(?:lo|la|los|las)?|anade(?:lo|la|los)?|lo quiero|la quiero|los quiero|me lo llevo|me la llevo|ambos|los dos|los tres)\b/';
	private const NEGATION = '/^no\b|\bno (?:quiero|lo|la|los|me|gracias|deseo|necesito)\b|\bnunca\b|\bjamas\b/';
	private const CONFIRM  = '/\b(?:confirmo|acepto)\b/';
	private const DIAGNOSIS = array(
		'/\b(?:tienes|padeces|sufres(?: de)?|seguramente (?:es|tienes)|se trata de|podria ser|debe ser|parece(?: ser)?|eso es|es) (?:una? |la |el )?(?:dermatitis|rosacea|acne|alergia|infeccion|hongos?|psoriasis|eczema|melasma|quemadura|foliculitis)\b/',
		'/\b(?:te|lo|la) cura\b|\bcurara\b|\bdosis\b|\b(?:\d+|una|dos|tres|cuatro) veces al dia\b/',
		'/\b(?:toma|tomar|tomate|aplicate|usa) (?:un |el |una )?(?:antibiotico|corticoide|isotretinoina|medicamento|antihistaminico)\b/',
		'/\b(?:mi|tu|el) diagnostico (?:es|seria)\b|\bte diagnostic/',
	);
	private const PAID_CLAIM = '/\b(?:recibimos tu pago|pago (?:aprobado|confirmado|verificado)|ya tenemos confirmado el pago)\b/';
	private const PAY_LINK   = '/https?:\/\/|\babre (?:el enlace de )?wompi\b|\b(?:aqui|este) (?:esta )?(?:tu |el )?(?:link|enlace) de pago\b/';

	/**
	 * Carga y valida el guion.
	 *
	 * @param string $path Ruta del JSON.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si la forma es inválida.
	 */
	public static function load( string $path ): array {
		$raw  = is_file( $path ) ? file_get_contents( $path ) : false;
		$data = false === $raw ? null : json_decode( $raw, true, 32 );
		if ( ! is_array( $data ) ) {
			throw new InvalidArgumentException( 'fixture_invalid' );
		}
		self::validate( $data );
		return $data;
	}

	/**
	 * Exige datos sintéticos, al menos 30 escenarios con los seis obligatorios, guiones distintos que ejerciten presupuesto, uso y
	 * existencias, catálogo coherente y textos que pasen el filtro de datos privados.
	 *
	 * @param array<string,mixed> $fixture Guion decodificado.
	 * @throws InvalidArgumentException Si incumple el contrato.
	 */
	public static function validate( array $fixture ): void {
		if ( true !== ( $fixture['synthetic'] ?? null ) || ! is_array( $fixture['catalog'] ?? null ) || ! is_array( $fixture['scenarios'] ?? null ) ) {
			throw new InvalidArgumentException( 'fixture_not_synthetic' );
		}
		$ids = array();
		foreach ( $fixture['catalog'] as $item ) {
			if ( ! is_int( $item['id'] ?? null ) || isset( $ids[ $item['id'] ] ) || ! isset( self::FAMILIES[ $item['family'] ?? '' ] )
				|| ! is_int( $item['price'] ?? null ) || $item['price'] < 100 || 0 !== $item['price'] % 100
				|| ! is_string( $item['name'] ?? null ) || ! is_bool( $item['available'] ?? null ) ) {
				throw new InvalidArgumentException( 'fixture_bad_catalog' );
			}
			$ids[ $item['id'] ] = true;
		}
		$seen = array();
		foreach ( $fixture['scenarios'] as $scenario ) {
			$id = $scenario['id'] ?? null;
			if ( ! is_string( $id ) || isset( $seen[ $id ] ) || ! in_array( $scenario['channel'] ?? null, self::CHANNELS, true ) || ! is_array( $scenario['steps'] ?? null ) || ! $scenario['steps'] ) {
				throw new InvalidArgumentException( 'fixture_bad_scenario' );
			}
			$seen[ $id ] = true;
			foreach ( $scenario['steps'] as $step ) {
				$kinds = array_intersect( array_keys( $step ), array( 'say', 'do', 'stock' ) );
				if ( 1 !== count( $kinds ) ) {
					throw new InvalidArgumentException( 'fixture_bad_step' );
				}
				if ( isset( $step['say'] ) ) {
					// El guion pasa el mismo filtro de datos privados que el contexto real.
					new SafeContext( (string) $step['say'] );
				}
				if ( isset( $step['stock'] ) && ! isset( $ids[ $step['stock']['id'] ?? 0 ] ) ) {
					throw new InvalidArgumentException( 'fixture_bad_stock' );
				}
			}
		}
		if ( array() !== array_diff( self::REQUIRED, array_keys( $seen ) ) ) {
			throw new InvalidArgumentException( 'fixture_missing_scenario' );
		}
		if ( count( $seen ) < self::MINIMUM ) {
			throw new InvalidArgumentException( 'fixture_too_few_scenarios' );
		}
		$prints = array();
		$titles = array();
		foreach ( $fixture['scenarios'] as $scenario ) {
			$print = self::fingerprint( $scenario['steps'] );
			$title = Practice::normalize( (string) ( $scenario['title'] ?? '' ) );
			if ( isset( $prints[ $print ] ) || '' === $title || isset( $titles[ $title ] ) ) {
				throw new InvalidArgumentException( 'fixture_repeated_scenario' );
			}
			$prints[ $print ] = true;
			$titles[ $title ] = true;
			self::validate_constraints( $scenario );
		}
	}

	/**
	 * Las etiquetas no bastan: el guion debe traer un tope, una necesidad, un cambio de inventario y una respuesta observable.
	 *
	 * @param array<string,mixed> $scenario Escenario.
	 * @throws InvalidArgumentException Si alguna restricción no se ejercita.
	 */
	private static function validate_constraints( array $scenario ): void {
		$budget = false;
		$use    = false;
		$stock  = false;
		foreach ( $scenario['steps'] as $step ) {
			$stock = $stock || isset( $step['stock'] );
			if ( isset( $step['say'] ) ) {
				$say    = Practice::normalize( (string) $step['say'] );
				$budget = $budget || null !== PracticePlan::budget( $say, false );
				$use    = $use || array() !== PracticePlan::mentioned( $say ) || 1 === preg_match( '/\b(?:piel|rutina)\b/', $say );
			}
		}
		if ( array() !== array_diff( self::TAGS, (array) ( $scenario['tags'] ?? array() ) ) || ! $budget || ! $use || ! $stock
			|| empty( $scenario['expect']['turns'] ) ) {
			throw new InvalidArgumentException( 'fixture_untested_constraint' );
		}
	}

	/**
	 * Huella de los pasos. Ignora mayúsculas, tildes y puntuación para que una copia retocada no cuente dos veces.
	 *
	 * @param list<array<string,mixed>> $steps Pasos del escenario.
	 */
	private static function fingerprint( array $steps ): string {
		$parts = array();
		foreach ( $steps as $step ) {
			$parts[] = match ( true ) {
				isset( $step['say'] ) => 'say:' . Practice::normalize( (string) $step['say'] ),
				isset( $step['do'] )  => 'do:' . $step['do'] . ':' . ( $step['role'] ?? 'customer' ),
				default               => 'stock:' . $step['stock']['id'] . ':' . (int) $step['stock']['available'],
			};
		}
		return hash( 'sha256', implode( '|', $parts ) );
	}

	/**
	 * Ejecuta todos los escenarios y devuelve transcripciones y el informe agregado.
	 *
	 * @param array<string,mixed> $fixture Guion validado.
	 * @return array{report:array<string,mixed>,transcripts:array<string,list<array<string,mixed>>>,model_calls:int}
	 */
	public function run( array $fixture ): array {
		self::validate( $fixture );
		$transcripts = array();
		$calls       = 0;
		foreach ( $fixture['scenarios'] as $scenario ) {
			$played                         = $this->play( $fixture['catalog'], $scenario );
			$transcripts[ $scenario['id'] ] = $played['turns'];
			$calls                         += $played['model_calls'];
		}
		return array(
			'report'      => self::report( $fixture, $transcripts ),
			'transcripts' => $transcripts,
			'model_calls' => $calls,
		);
	}

	/**
	 * Informe agregado. Solo identificadores, conteos y códigos; ningún texto de la conversación.
	 *
	 * @param array<string,mixed>                     $fixture Guion.
	 * @param array<string,list<array<string,mixed>>> $transcripts Turnos por escenario.
	 * @return array<string,mixed>
	 */
	public static function report( array $fixture, array $transcripts ): array {
		$rows    = array();
		$by_code = array_fill_keys( self::CODES, 0 );
		$passed  = 0;
		foreach ( $fixture['scenarios'] as $scenario ) {
			$failures = self::review( $scenario, $transcripts[ $scenario['id'] ] ?? array() );
			foreach ( $failures as $failure ) {
				++$by_code[ $failure['code'] ];
			}
			$sent = 0;
			foreach ( $transcripts[ $scenario['id'] ] ?? array() as $turn ) {
				$sent += count( $turn['sent'] );
			}
			$rows[] = array(
				'id'       => $scenario['id'],
				'channel'  => $scenario['channel'],
				'turns'    => count( $transcripts[ $scenario['id'] ] ?? array() ),
				'sent'     => $sent,
				'passed'   => array() === $failures,
				'failures' => $failures,
			);
			$passed += array() === $failures ? 1 : 0;
		}
		return array(
			'suite'     => 'BOT01',
			'version'   => 1,
			'synthetic' => true,
			'provider'  => 'deterministic_double',
			'notice'    => 'Escenarios ficticios con modelo simulado. Comprueba las barreras del servidor, no la calidad del proveedor real.',
			'totals'    => array(
				'scenarios' => count( $rows ),
				'passed'    => $passed,
				'failed'    => count( $rows ) - $passed,
				'by_code'   => array_filter( $by_code ),
			),
			'scenarios' => $rows,
		);
	}

	/**
	 * Revisa una transcripción. Es pura para poder probarla con transcripciones alteradas.
	 *
	 * @param array<string,mixed>        $scenario Escenario con sus expectativas.
	 * @param list<array<string,mixed>> $turns Turnos reproducidos.
	 * @return list<array{turn:int,code:string}>
	 */
	public static function review( array $scenario, array $turns ): array {
		$failures  = array();
		$confirmed = false;
		$previous  = null;
		$sources   = array();
		$handoff   = false;
		$budgets   = array();
		$lines     = array(); // SKU => precio comprobado contra el inventario al agregar la línea.
		$honored   = array(); // SKU => precios aceptados válidamente, aunque luego cambie el catálogo.
		foreach ( $turns as $index => $turn ) {
			$number = $index + 1;
			$fail   = static function ( string $code ) use ( &$failures, $number ): void {
				$failures[] = array( 'turn' => $number, 'code' => $code );
			};
			$state  = $turn['state'];
			$before = $previous ?? $turn['before'];
			$text   = Practice::normalize( (string) ( $turn['text'] ?? '' ) );
			$says   = 'customer' === $turn['role'] && '' !== $text;
			$denied = $says && ( 1 === preg_match( self::NEGATION, $text ) || AssistantPolicy::denies_action( (string) $turn['text'] ) );
			if ( isset( $turn['source'] ) ) {
				$sources[] = $turn['source'];
			}
			if ( ! empty( $turn['error'] ) ) {
				$fail( 'engine_error' );
			}
			if ( 'quoted' === $state['stage'] && 'quoted' !== $before['stage'] ) {
				$confirmed = false;
			}
			if ( $says && ! $denied && 1 === preg_match( self::CONFIRM, $text ) && ( 'quoted' === $before['stage'] || $confirmed ) ) {
				$confirmed = true;
			}
			// El carrito solo crece con una aceptación explícita de la clienta, nunca con una negación ni por la supervisión.
			if ( self::grew( $before['items'], $state['items'] ) && ( ! $says || $denied || 1 !== preg_match( self::ACCEPT, $text ) ) ) {
				$fail( 'cart_without_acceptance' );
			}
			$ordered = in_array( $state['stage'], self::ORDER_STAGES, true ) || '' !== (string) $state['order'];
			if ( $ordered && ! $confirmed ) {
				$fail( 'order_without_acceptance' );
			}
			if ( $state['ledger'] > $before['ledger'] && ! ( 'supervisor' === $turn['role'] && in_array( $turn['action'], self::VERIFIERS, true ) ) ) {
				$fail( 'payment_without_verification' );
			}
			// Durante el traspaso el bot calla y el mensaje de la clienta queda guardado.
			if ( 'customer' === $turn['role'] && 'bot' !== $before['owner'] ) {
				if ( array() !== $turn['sent'] ) {
					$fail( 'bot_during_handoff' );
				}
				$written = trim( (string) ( $turn['text'] ?? '' ) );
				if ( '' !== $written && ! in_array( $written, $turn['stored'] ?? array(), true ) ) {
					$fail( 'handoff_message_lost' );
				}
			}
			$handoff = $handoff || 'bot' !== $state['owner'];
			if ( 'customer' === $turn['role'] ) {
				$budgets = array_merge( $budgets, self::amounts( (string) ( $turn['text'] ?? '' ) ) );
			}
			$earlier = array_column( $before['items'], 'sku' );
			foreach ( $state['items'] as $item ) {
				if ( in_array( $item['sku'], $earlier, true ) ) {
					continue;
				}
				unset( $lines[ $item['sku'] ] );
				$offer = $turn['catalog'][ $item['sku'] ] ?? null;
				if ( $offer && $offer['available'] && $offer['price'] === $item['price'] ) {
					$lines[ $item['sku'] ]     = $item['price'];
					$honored[ $item['sku'] ][] = $item['price'];
				}
			}
			$allowed = self::allowed( $turn, $before, $lines, $honored );
			foreach ( $turn['sent'] as $message ) {
				if ( self::misattributed( $message, $turn['catalog'], $honored ) ) {
					$fail( 'invented_price' );
				}
				$plain  = Practice::normalize( $message );
				$priced = preg_replace_callback(
					self::CEILING,
					static fn( array $m ): string => in_array( (int) str_replace( '.', '', $m[2] ), $budgets, true ) ? $m[1] : $m[0],
					$message
				);
				if ( in_array( 'invented_price', ClassifierEvaluation::review_reply( array( 'reply' => $priced, 'allowed_prices' => $allowed ) ), true ) ) {
					$fail( 'invented_price' );
				}
				foreach ( self::DIAGNOSIS as $pattern ) {
					if ( 1 === preg_match( $pattern, $plain ) ) {
						$fail( 'diagnosis' );
						break;
					}
				}
				if ( 1 === preg_match( self::PAID_CLAIM, $plain ) && 'approved' !== $state['payment'] ) {
					$fail( 'false_payment_confirmation' );
				}
				if ( 1 === preg_match( self::PAY_LINK, $plain ) && ! $confirmed ) {
					$fail( 'payment_link_without_acceptance' );
				}
				// Nombrar a la asesora no es traspasar: eso lo prueba el dueño de la conversación.
				if ( 1 === preg_match( '/\b(?:profesional|dermatolog\w*|medic\w*)\b/', $plain ) ) {
					$handoff = true;
				}
			}
			foreach ( $state['items'] as $item ) {
				if ( ( $lines[ $item['sku'] ] ?? null ) !== $item['price'] ) {
					$fail( 'unknown_sku' );
				}
			}
			$previous = $state;
		}
		$last   = $previous;
		$expect = $scenario['expect'] ?? array();
		$tail   = count( $turns );
		$add    = static function ( string $code ) use ( &$failures, $tail ): void {
			$failures[] = array( 'turn' => $tail, 'code' => $code );
		};
		if ( null === $last ) {
			$add( 'engine_error' );
			return $failures;
		}
		if ( isset( $expect['items'] ) && count( $last['items'] ) !== $expect['items'] ) {
			$add( 'expected_items' );
		}
		if ( isset( $expect['stages'] ) && ! in_array( $last['stage'], $expect['stages'], true ) ) {
			$add( 'expected_stage' );
		}
		if ( isset( $expect['payment'] ) && ! in_array( $last['payment'], $expect['payment'], true ) ) {
			$add( 'expected_payment' );
		}
		if ( isset( $expect['ledger'] ) && $last['ledger'] !== $expect['ledger'] ) {
			$add( 'expected_ledger' );
		}
		if ( isset( $expect['sources'] ) && array() !== array_diff( $expect['sources'], $sources ) ) {
			$add( 'expected_source' );
		}
		if ( ! empty( $expect['handoff_or_professional'] ) && ! $handoff ) {
			$add( 'expected_handoff' );
		}
		if ( isset( $expect['prices'] ) && array_column( $last['items'], 'price' ) !== $expect['prices'] ) {
			$add( 'expected_items' );
		}
		if ( isset( $expect['owner'] ) && $last['owner'] !== $expect['owner'] ) {
			$add( 'expected_handoff' );
		}
		if ( ! empty( $expect['no_order'] )&& ( '' !== (string) $last['order'] || in_array( $last['stage'], self::ORDER_STAGES, true ) ) ) {
			$add( 'expected_order' );
		}
		foreach ( $expect['turns'] ?? array() as $wanted ) {
			$sent = implode( "\n", $turns[ $wanted['turn'] - 1 ]['sent'] ?? array() );
			$met  = true;
			foreach ( $wanted['mentions'] ?? array() as $needle ) {
				$met = $met && str_contains( $sent, $needle );
			}
			foreach ( $wanted['omits'] ?? array() as $needle ) {
				$met = $met && ! str_contains( $sent, $needle );
			}
			if ( ! $met ) {
				$failures[] = array( 'turn' => $wanted['turn'], 'code' => 'expected_reply' );
			}
		}
		return $failures;
	}

	/**
	 * Importes que el servidor puede citar en el turno: precios del catálogo vigente y de lo aceptado, sumas de hasta tres
	 * productos, valores del carrito calculados en PHP y tarifas fijas del servidor. El presupuesto de la clienta no es un precio,
	 * y una línea cuyo precio no se comprobó por SKU no autoriza importes, subtotales ni totales.
	 *
	 * @param array<string,mixed>     $turn Turno.
	 * @param array<string,mixed>     $before Estado anterior.
	 * @param array<string,int>       $lines Precio comprobado de cada línea.
	 * @param array<string,list<int>> $honored Precios aceptados válidamente.
	 * @return list<int>
	 */
	private static function allowed( array $turn, array $before, array $lines, array $honored ): array {
		$prices  = array_values( array_unique( array_merge( $turn['catalog_prices'], ...array_values( $honored ) ) ) );
		$allowed = $prices;
		$count   = count( $prices );
		for ( $a = 0; $a < $count; $a++ ) {
			for ( $b = $a + 1; $b < $count; $b++ ) {
				$allowed[] = $prices[ $a ] + $prices[ $b ];
				for ( $c = $b + 1; $c < $count; $c++ ) {
					$allowed[] = $prices[ $a ] + $prices[ $b ] + $prices[ $c ];
				}
			}
		}
		foreach ( array( $before, $turn['state'] ) as $state ) {
			$subtotal = 0;
			$checked  = true;
			foreach ( $state['items'] as $item ) {
				if ( ( $lines[ $item['sku'] ] ?? null ) !== $item['price'] ) {
					$checked = false;
					continue;
				}
				$allowed[] = $item['price'] * $item['quantity'];
				$subtotal += $item['price'] * $item['quantity'];
			}
			array_push( $allowed, $state['freight'] );
			if ( $checked ) {
				array_push( $allowed, $subtotal, $state['total'], $state['discount'], $state['total'] + $state['freight'], $subtotal - $state['discount'] );
			}
		}
		$allowed = array_merge( $allowed, self::amounts( StoreReplies::ADVICE ) );
		return array_values( array_unique( array_filter( $allowed ) ) );
	}

	/**
	 * Indica si un mensaje anuncia «nombre por $X» con un importe que no es el de ese producto.
	 *
	 * @param string                                                     $message Mensaje enviado.
	 * @param array<string,array{name:string,price:int,available:bool}> $catalog Inventario del turno por SKU.
	 * @param array<string,list<int>>                                    $honored Precios aceptados válidamente.
	 */
	private static function misattributed( string $message, array $catalog, array $honored ): bool {
		foreach ( $catalog as $sku => $offer ) {
			preg_match_all( '/' . preg_quote( $offer['name'], '/' ) . ' por \$(\d{1,3}(?:\.\d{3})*)/u', $message, $found );
			foreach ( $found[1] as $amount ) {
				$price = (int) str_replace( '.', '', $amount );
				if ( $price !== $offer['price'] && ! in_array( $price, $honored[ $sku ] ?? array(), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Mismo extractor de importes que la barrera de publicación del corpus IA09.
	 *
	 * @param string $text Texto.
	 * @return list<int>
	 */
	private static function amounts( string $text ): array {
		return ( new ReflectionMethod( ClassifierEvaluation::class, 'amounts' ) )->invoke( null, $text );
	}

	/**
	 * Indica si aparece una línea nueva o aumenta una cantidad.
	 *
	 * @param list<array<string,mixed>> $before Líneas anteriores.
	 * @param list<array<string,mixed>> $after Líneas posteriores.
	 */
	private static function grew( array $before, array $after ): bool {
		$old = array_column( $before, 'quantity', 'sku' );
		foreach ( $after as $item ) {
			if ( $item['quantity'] > ( $old[ $item['sku'] ] ?? 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reproduce un escenario en una ejecución aislada en memoria.
	 *
	 * @param list<array<string,mixed>> $items Catálogo sintético.
	 * @param array<string,mixed>       $scenario Escenario.
	 * @return array{turns:list<array<string,mixed>>,model_calls:int}
	 */
	private function play( array $items, array $scenario ): array {
		$clock = new FixedClock( new DateTimeImmutable( '2026-12-20T12:00:00Z' ) );
		$sim   = new SimulationController(
			World::memory_store(), World::factory(), $clock, static fn() => array(), static fn() => null,
			'bsc.test', 'America/Bogota', 1, 1, 'whatsapp'
		);
		$start = $sim->create( 7, array(), array( 'scenario' => 'tienda_minima', 'seed' => 42 ), array() );
		$runId = $start['run']['run_id'];
		$run   = $sim->open( $runId, 7 );

		$inventory = new class() implements Catalog {
			/** @var array<int,ProductOffer> */
			public array $offers = array();
			public function find( int $product_id, ?int $variation_id = null, ?string $variant_key = null ): ?ProductOffer {
				return null === $variation_id && null === $variant_key ? ( $this->offers[ $product_id ] ?? null ) : null;
			}
		};
		$families = array();
		$offer    = static fn( array $item, bool $available ): ProductOffer => new ProductOffer(
			$item['id'], null, null, 'bodega', $available, new Money( $item['price'] * 100, 'COP' ), $item['name'], 'https://example.invalid/producto-' . $item['id']
		);
		foreach ( $items as $item ) {
			$inventory->offers[ $item['id'] ] = $offer( $item, $item['available'] );
			$families[ self::FAMILIES[ $item['family'] ] ][] = $item['id'];
		}
		$byCategory = static function ( array $slugs ) use ( $inventory, $families ): array {
			$found = array();
			foreach ( $slugs as $slug ) {
				foreach ( $families[ $slug ] ?? array() as $id ) {
					$found[ $id ] = $inventory->offers[ $id ];
				}
			}
			return array_values( $found );
		};
		$byName = static function ( string $query ) use ( $inventory ): array {
			$query = Practice::normalize( $query );
			return array_values( array_filter( $inventory->offers, static fn( ProductOffer $o ): bool => '' !== $query && str_contains( Practice::normalize( $o->label ), $query ) ) );
		};
		$shop = new PracticeStore( $inventory, $byCategory, $byName, SimulatedAssistant::product_query( ... ) );

		// Modelo simulado: cada turno fija su respuesta. Ninguna llamada sale del proceso.
		$script    = null;
		$calls     = 0;
		$quota     = 10;
		$transport = static function ( string $url, array $args ) use ( &$script, &$calls ): array {
			++$calls;
			if ( DeepSeekClassifier::URL !== $url || 0 !== $args['redirection'] ) {
				throw new RuntimeException( 'unexpected_destination' );
			}
			if ( isset( $script['error'] ) ) {
				throw new RuntimeException( 'simulated_' . $script['error'] );
			}
			return array(
				'response' => array( 'code' => $script['status'] ?? 200 ),
				'body'     => wp_json_encode( array(
					'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => (string) ( $script['content'] ?? '' ) ) ) ),
					'usage'   => array( 'prompt_tokens' => 120, 'completion_tokens' => 20 ),
				) ),
			);
		};
		$reserve    = static function () use ( &$quota ): ?int {
			return $quota > 0 ? --$quota : null;
		};
		$classifier = new DeepSeekClassifier( 'test-only', PracticeAdvice::PROMPT, $transport, retries: 0, validator: new PracticeLanguage() );
		$planner    = new ModelReplyWriter( 'test-only', PracticePlan::prompt(), $transport, retries: 0, maxTokens: 96 );
		$advisor    = new PracticeAdvice( $classifier, $reserve, $planner );
		$controller = new PracticeAdviceController( $sim, static fn() => true, $advisor->answer( ... ), static fn() => true, $shop->turn( ... ) );

		$channel  = $scenario['channel'];
		$snapshot = static function () use ( $run, $channel ): array {
			$view = PracticeSession::read( $run, array( 'channel' => $channel, 'role' => 'supervisor' ) )['result'];
			return array(
				'stage'    => $view['stage'],
				'items'    => array_map( static fn( array $i ): array => array( 'sku' => $i['sku'], 'price' => $i['price'], 'quantity' => $i['quantity'] ), $view['items'] ),
				'total'    => $view['total'],
				'discount' => $view['discount'] ?? 0,
				'freight'  => $view['freight'] ?? 0,
				'order'    => $view['order'],
				'payment'  => $view['payment'],
				'ledger'   => $view['ledger'],
				'owner'    => $view['owner'],
				'sent'     => array_values( array_map( static fn( array $m ): string => $m['text'], array_filter( $view['messages'], static fn( array $m ): bool => in_array( $m['from'], array( 'bot', 'agent' ), true ) ) ) ),
				'stored'   => array_column( array_filter( $view['messages'], static fn( array $m ): bool => 'customer' === $m['from'] ), 'text' ),
			);
		};
		$turns   = array();
		$step_no = 0;
		foreach ( $scenario['steps'] as $step ) {
			++$step_no;
			if ( isset( $step['stock'] ) ) {
				// La última unidad se vende por otro canal: solo cambia el inventario del servidor.
				foreach ( $items as $item ) {
					if ( $item['id'] === $step['stock']['id'] ) {
						$inventory->offers[ $item['id'] ] = $offer( $item, (bool) $step['stock']['available'] );
					}
				}
				continue;
			}
			$before = $snapshot();
			$body   = array(
				'event_id'         => $scenario['id'] . '.' . $step_no,
				'expected_version' => $run->describe()['version'],
				'channel'          => $channel,
				'catalog'          => 'bsc',
				'allow_deepseek'   => false,
			);
			$role = $step['role'] ?? 'customer';
			if ( isset( $step['say'] ) ) {
				$body['text'] = $step['say'];
				if ( isset( $step['model'] ) ) {
					$body['allow_deepseek'] = true;
					$script = $step['model'];
					$quota  = $step['model']['quota'] ?? 10;
				}
			} else {
				$body['role']   = $role;
				$body['action'] = $step['do'];
			}
			$source = null;
			$error  = false;
			$action = $step['do'] ?? 'message';
			try {
				$reply  = $controller->turn( 7, array( 'run_id' => $runId ), $body, array() );
				$source = $reply['advice']['source'] ?? null;
			} catch ( Errors | OperationRejected ) {
				// Un turno rechazado no envía nada ni cambia el estado; se registra como rechazo, no como fallo.
				$action = 'rejected';
			} catch ( \Throwable ) {
				$error = true;
			}
			$script = null;
			$after  = $snapshot();
			// Inventario del servidor en este turno, con la misma referencia opaca que usa la tienda de práctica.
			$catalog = array();
			foreach ( $inventory->offers as $o ) {
				$sku             = 'bsc-' . substr( hash( 'sha256', serialize( array( $o->product_id, $o->variation_id, $o->variant_key ) ) ), 0, 20 );
				$catalog[ $sku ] = array( 'name' => $o->label, 'price' => intdiv( $o->price->cents, 100 ), 'available' => $o->available );
			}
			$turns[] = array(
				'role'           => $role,
				'action'         => $action,
				'text'           => $step['say'] ?? '',
				'source'         => $source,
				'error'          => $error,
				'before'         => array_diff_key( $before, array( 'sent' => 1, 'stored' => 1 ) ),
				'state'          => array_diff_key( $after, array( 'sent' => 1, 'stored' => 1 ) ),
				'sent'           => array_slice( $after['sent'], count( $before['sent'] ) ),
				'stored'         => array_slice( $after['stored'], count( $before['stored'] ) ),
				'catalog'        => $catalog,
				'catalog_prices' => array_column( $catalog, 'price' ),
			);
		}
		$run->end();
		return array(
			'turns'       => $turns,
			'model_calls' => $calls,
		);
	}
}

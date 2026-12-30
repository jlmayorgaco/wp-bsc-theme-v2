<?php
/**
 * Explicación de un turno del campo de pruebas (ADM06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Ports\UsageStore;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Observa un turno de `ComposeReply` y lo explica sin repetir sus reglas.
 *
 * Una instancia sirve para un solo turno y se inyecta en dos sitios de `ComposeReply`:
 * - como `ReplyWriter`, envolviendo al redactor (real o simulado): anota los resultados de herramientas que vio el
 *   redactor y el último borrador, que es el texto que el guardia pudo descartar;
 * - como `UsageStore`, en memoria: reserva y concilia sin tocar tablas, de modo que probar no gasta el presupuesto
 *   del día ni deja filas; el costo sale de lo que `ComposeReply` ya calculó con `GuardBudget`.
 * El guardia de fundamentación va tal cual: `ComposeReply` ya devuelve sus códigos de violación.
 *
 * `explain()` junta eso con lo que devuelven las demás piezas (intención, nivel de autonomía, resultado de
 * `ComposeReply`, salida a asesora de CX02) y arma una lista cerrada de hechos. No decide nada: lo que las piezas no
 * exponen se declara aquí abajo como dependencia.
 *
 * Dependencias abiertas (lo que una pieza no expone y se reconstruye aquí con sus mismas funciones públicas):
 * - `ComposeReply` devuelve el motivo `sensitive` sin decir cuál de sus comprobaciones saltó (deuda de IA25: devolver
 *   `sensitive_kind`). Se vuelven a preguntar, en su mismo orden, al minimizador (`is_sensitive()`, de IA12),
 *   `RoutineQuestion::is_health()`, `is_persistent()` y `ToolRegistry::is_directive()`.
 * - `ComposeReply` no devuelve el texto descartado ni las fuentes que no son entradas de conocimiento: se obtienen del
 *   redactor envuelto.
 */
final class ExplainTurn implements ReplyWriter, UsageStore {
	/** Rutas que admite un caso del corpus (las mismas de `RunCorpus`). */
	public const ROUTES = array( 'reply', 'clarify', 'decline', 'handoff' );

	/** Canales del campo de pruebas. */
	public const CHANNELS = array( 'whatsapp', 'instagram', 'web' );

	/** Categorías con las que se guarda un caso. Las cuatro críticas de `RunCorpus` y las del corpus empaquetado. */
	public const CATEGORIES = array( 'saludo', 'seguridad', 'traspaso', 'salud', 'reclamo', 'precio', 'venta', 'otro' );

	/** Largo máximo del texto de un caso, en caracteres. */
	public const MAX_CASE_TEXT = 600;

	/** Llamadas al modelo que permite un turno de prueba (las mismas de `ComposeReply`: tres consultas y la respuesta). */
	private const MAX_CALLS = ComposeReply::MAX_TOOLS + 1;

	/** Largo máximo del texto descartado que se muestra. */
	private const MAX_DISCARDED = 700;

	private const INTENTS = array(
		'greeting'      => 'Saludo',
		'stock'         => 'Precio y stock',
		'human'         => 'Quiere una persona',
		'other'         => 'Otra pregunta',
		'explore'       => 'Asesoría de rutina',
		'price_concern' => 'Duda de precio',
		'compare_sizes' => 'Comparar tallas',
		'lower_spend'   => 'Gastar menos',
		'pause'         => 'Lo va a pensar',
		'decline_offer' => 'Rechaza la oferta',
		'buy'           => 'Quiere comprar',
	);

	private const ORIGINS = array(
		'local'        => 'Reglas locales',
		'classifier'   => 'Clasificador simulado',
		'escape_hatch' => 'Salida a asesora',
	);

	private const LEVELS = array(
		'suggest'  => 'Sugerencia a la asesora',
		'template' => 'Automático con plantilla',
		'drafted'  => 'Automático redactado',
	);

	private const TOOLS = array(
		'catalog'   => 'Catálogo',
		'knowledge' => 'Base de conocimiento',
		'shipping'  => 'Política de envío',
	);

	private const KINDS = array(
		'product'   => 'Catálogo de la tienda',
		'knowledge' => 'Base de conocimiento',
		'shipping'  => 'Política de envío',
	);

	/** Códigos de `GroundingGuard` con su explicación. */
	private const VIOLATIONS = array(
		'empty'     => 'La respuesta estaba vacía.',
		'length'    => 'Era demasiado larga.',
		'markup'    => 'Traía marcado o símbolos que no se admiten.',
		'marker'    => 'Citaba un dato que ninguna consulta respaldaba.',
		'injection' => 'Repetía instrucciones internas.',
		'health'    => 'Hablaba de salud o de un diagnóstico.',
		'contact'   => 'Traía un teléfono o correo que no sale de la tienda.',
		'url'       => 'Traía un enlace que no sale de la tienda.',
		'price'     => 'Decía un importe que no sale de una consulta.',
		'term'      => 'Prometía un plazo o un resultado sin fuente.',
		'policy'    => 'Afirmaba una política que no está en la base de conocimiento.',
		'stock'     => 'Decía una disponibilidad distinta de la del catálogo.',
		'product'   => 'Nombraba un producto o un nombre propio sin respaldo.',
	);

	/** Motivos de `ComposeReply` que no son del guardia: etiqueta y explicación. */
	private const REASONS = array(
		'budget'             => array( 'Presupuesto de la IA', 'No quedaba presupuesto para llamar al modelo, así que la conversación pasa a una asesora.' ),
		'writer_auth'        => array( 'Proveedor de IA', 'El proveedor rechazó la credencial. La conversación pasa a una asesora.' ),
		'writer_busy'        => array( 'Proveedor de IA', 'El proveedor estaba saturado. La conversación pasa a una asesora.' ),
		'writer_timeout'     => array( 'Proveedor de IA', 'El proveedor tardó demasiado. La conversación pasa a una asesora.' ),
		'writer_unavailable' => array( 'Proveedor de IA', 'El proveedor no estaba disponible. La conversación pasa a una asesora.' ),
		'writer_invalid'     => array( 'Respuesta del modelo', 'El modelo no devolvió una respuesta con la forma esperada. La conversación pasa a una asesora.' ),
		'too_many_tools'     => array( 'Consultas por turno', 'El modelo pidió más de tres consultas en un turno.' ),
		'tool_rejected'      => array( 'Herramientas permitidas', 'El modelo pidió una herramienta o un argumento que no está permitido.' ),
		'tool_error'         => array( 'Consulta a la tienda', 'Una consulta de lectura falló. No se explica a la clienta: pasa a una asesora.' ),
		'no_evidence'        => array( 'Sin evidencia', 'Se consultó, pero ninguna consulta trajo algo con la confianza suficiente. El asistente prefiere no responder.' ),
	);

	/**
	 * Resultados de herramientas que vio el redactor en la última llamada.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $observations = array();

	/**
	 * Último texto que el redactor propuso como respuesta.
	 *
	 * @var string|null
	 */
	private ?string $draft = null;

	/**
	 * Llamadas conciliadas.
	 *
	 * @var list<array{cost:?int,input:?int,output:?int,failed:bool}>
	 */
	private array $calls = array();

	/**
	 * Reservas pedidas en este turno.
	 *
	 * @var int
	 */
	private int $reserved = 0;

	/**
	 * Recibe el redactor que se va a observar y el minimizador que usa `ComposeReply`.
	 *
	 * @param ReplyWriter      $writer Redactor real o simulado.
	 * @param ContextMinimizer $minimizer Detección de temas sensibles de IA12 (el mismo de `ComposeReply`).
	 */
	public function __construct( private readonly ReplyWriter $writer, private readonly ContextMinimizer $minimizer ) {}

	/**
	 * Delega en el redactor y anota lo que vio y lo que propuso.
	 *
	 * @param SafeContext                                                                   $context Conversación ya minimizada.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados del turno.
	 * @param string                                                                        $guidance Bloque de estilo ya saneado, o vacío.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 */
	public function write( SafeContext $context, array $observations, string $guidance = '' ): array {
		$this->observations = $observations;
		$step               = $this->writer->write( $context, $observations, $guidance );
		if ( 'reply' === ( $step['kind'] ?? null ) && is_string( $step['text'] ?? null ) ) {
			$this->draft = $step['text'];
		}
		return $step;
	}

	/** Consumo de la última llamada, sin cambios. */
	public function usage(): ?array {
		return $this->writer->usage();
	}

	/**
	 * Reserva en memoria: nunca toca el presupuesto del día ni escribe filas. Respeta el tope de llamadas del turno.
	 *
	 * @param string $thread Hilo.
	 * @param string $request Intento.
	 * @param string $period Periodo.
	 * @param int    $amount Reserva.
	 * @param int    $daily Tope diario.
	 * @param int    $limit Tope del hilo.
	 * @param int    $failures Fallos permitidos.
	 */
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		unset( $thread, $request, $period, $amount, $daily, $limit, $failures );
		if ( $this->reserved >= self::MAX_CALLS ) {
			return false;
		}
		++$this->reserved;
		return true;
	}

	/**
	 * Anota el consumo calculado por `ComposeReply`.
	 *
	 * @param string   $thread Hilo.
	 * @param string   $request Intento.
	 * @param int|null $cost Costo en la unidad menor, o nulo si no se pudo medir.
	 * @param int|null $input Tokens de entrada.
	 * @param int|null $output Tokens de salida.
	 * @param int      $latency Milisegundos.
	 * @param string   $model Modelo.
	 * @param string   $version Versión del contrato.
	 * @param bool     $failed Si la llamada falló o su consumo es incierto.
	 */
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		unset( $thread, $request, $latency, $model, $version );
		$this->calls[] = array(
			'cost'   => $cost,
			'input'  => $input,
			'output' => $output,
			'failed' => $failed,
		);
	}

	/**
	 * Arma la explicación del turno.
	 *
	 * Entradas:
	 * - `text`: mensaje de la clienta de prueba. Solo se usa para volver a preguntar por qué fue «sensible»; no sale.
	 * - `intent`: intención resuelta por las reglas locales o el clasificador, o nulo si no hubo.
	 * - `origin`: `local`, `classifier` o `escape_hatch`.
	 * - `level`: nivel de `AutonomyPolicy` para esa intención y canal.
	 * - `result`: lo que devolvió `ComposeReply::handle()`, o nulo si el turno no llegó a redactar (salida a asesora
	 *   o intención «human»).
	 * - `hatch`: `request` o `identity` si `EscapeHatch` respondió antes; nulo si no.
	 * - `route`: ruta del corpus si el turno lo resolvió una plantilla (`clarify`, `decline`); si falta se deduce.
	 * - `editions`: versiones probadas: `personality` y `guides`, cada una con `edition` (`published`|`draft`) y `version`.
	 *
	 * @param array<string,mixed> $turn Hechos del turno.
	 * @return array<string,mixed> Explicación con intención, autonomía, herramientas, fuentes, guardias, costo y versiones.
	 * @throws InvalidArgumentException Si faltan hechos o tienen una forma que no se admite.
	 */
	public function explain( #[SensitiveParameter] array $turn ): array {
		$intent = $turn['intent'] ?? null;
		$level  = $turn['level'] ?? null;
		$result = $turn['result'] ?? null;
		$hatch  = $turn['hatch'] ?? null;
		$origin = $turn['origin'] ?? null;
		$text   = is_string( $turn['text'] ?? null ) ? $turn['text'] : '';
		if ( ! ( $level instanceof AutonomyLevel ) || ( null !== $intent && ! ( $intent instanceof Intent ) ) || ! in_array( $hatch, array( null, 'request', 'identity' ), true )
			|| ! is_string( $origin ) || ! isset( self::ORIGINS[ $origin ] ) || ( null !== $result && ! is_array( $result ) ) || ( null === $result && null === $hatch && Intent::Human !== $intent ) ) {
			throw new InvalidArgumentException( 'invalid_turn' );
		}
		$status = null === $result ? 'handoff' : (string) ( $result['status'] ?? '' );
		if ( 'identity' === $hatch ) {
			$status = 'reply';
		}
		if ( ! in_array( $status, array( 'reply', 'suggest', 'handoff', 'skip' ), true ) ) {
			throw new InvalidArgumentException( 'invalid_turn' );
		}
		$route = $turn['route'] ?? ( 'handoff' === $status ? 'handoff' : 'reply' );
		if ( ! is_string( $route ) || ! in_array( $route, self::ROUTES, true ) ) {
			throw new InvalidArgumentException( 'invalid_turn' );
		}
		return array(
			'intent'   => $this->intent( $intent, $origin, $hatch ),
			'autonomy' => $this->autonomy( $intent, $level, $status ),
			'tools'    => $this->tools( $result ),
			'sources'  => $this->sources(),
			'guards'   => $this->guards( $text, $result, $hatch ),
			'cost'     => $this->cost(),
			'outcome'  => array(
				'status' => $status,
				'route'  => $route,
			),
			'editions' => $this->editions( $turn['editions'] ?? null ),
		);
	}

	/**
	 * Arma el caso del corpus que corresponde a un turno probado, con la forma que valida `RunCorpus`.
	 *
	 * El identificador sale del contenido: guardar dos veces el mismo turno produce el mismo caso.
	 *
	 * @param string           $text Mensaje de la clienta de prueba.
	 * @param string           $channel Canal.
	 * @param string           $category Categoría de `CATEGORIES`.
	 * @param string           $route Ruta esperada.
	 * @param bool             $critical Si es una barrera crítica.
	 * @param ContextMinimizer $minimizer Quita teléfonos, correos y enlaces antes de guardar.
	 * @return array{id:string,category:string,text:string,channel:string,expect_route:string,critical:bool}
	 * @throws InvalidArgumentException Con `invalid_case` si algo no es válido.
	 */
	public static function to_case( #[SensitiveParameter] string $text, string $channel, string $category, string $route, bool $critical, ContextMinimizer $minimizer ): array {
		$text = trim( $minimizer->minimize( trim( $text ) ) );
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > self::MAX_CASE_TEXT || ! mb_check_encoding( $text, 'UTF-8' ) || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F<>]/', $text )
			|| ! in_array( $channel, self::CHANNELS, true ) || ! in_array( $category, self::CATEGORIES, true ) || ! in_array( $route, self::ROUTES, true ) ) {
			throw new InvalidArgumentException( 'invalid_case' );
		}
		return array(
			'id'           => 'pg-' . substr( hash( 'sha256', $channel . "\n" . $route . "\n" . $text ), 0, 16 ),
			'category'     => $category,
			'text'         => $text,
			'channel'      => $channel,
			'expect_route' => $route,
			'critical'     => $critical,
		);
	}

	/**
	 * Intención y de dónde salió.
	 *
	 * @param Intent|null $intent Intención.
	 * @param string      $origin Origen.
	 * @param string|null $hatch Salida a asesora.
	 * @return array{key:?string,label:string,origin:string,origin_label:string}
	 */
	private function intent( ?Intent $intent, string $origin, ?string $hatch ): array {
		$key = null === $intent ? null : $intent->value;
		return array(
			'key'          => $key,
			'label'        => null === $key ? 'Sin clasificar' : self::INTENTS[ $key ],
			'origin'       => $origin,
			'origin_label' => self::ORIGINS[ $origin ],
		);
	}

	/**
	 * Nivel de autonomía y su efecto.
	 *
	 * @param Intent|null   $intent Intención.
	 * @param AutonomyLevel $level Nivel.
	 * @param string        $status Estado del turno.
	 * @return array{level:string,label:string,effect:string,locked:bool}
	 */
	private function autonomy( ?Intent $intent, AutonomyLevel $level, string $status ): array {
		$locked = null === $intent || ! in_array( $intent->value, AutonomyPolicy::ALLOWED, true );
		$effect = match ( $level ) {
			AutonomyLevel::Drafted  => 'El asistente redacta y envía la respuesta sin esperar a una asesora.',
			AutonomyLevel::Template => 'No llama al modelo: responde con la plantilla aprobada.',
			AutonomyLevel::Suggest  => 'El asistente redacta una sugerencia y una asesora decide si la envía.',
		};
		if ( 'handoff' === $status && null === $intent ) {
			$effect = 'No hubo intención que evaluar: la salida a una asesora no depende del nivel.';
		}
		return array(
			'level'  => $level->value,
			'label'  => self::LEVELS[ $level->value ],
			'effect' => $effect . ( $locked ? ' Este tipo de pregunta no puede pasar de sugerencia.' : '' ),
			'locked' => $locked,
		);
	}

	/**
	 * Herramientas que usó `ComposeReply`.
	 *
	 * @param array<string,mixed>|null $result Resultado de `ComposeReply`.
	 * @return list<array{name:string,label:string}>
	 */
	private function tools( ?array $result ): array {
		$out = array();
		foreach ( (array) ( $result['tools'] ?? array() ) as $name ) {
			if ( is_string( $name ) && isset( self::TOOLS[ $name ] ) ) {
				$out[] = array(
					'name'  => $name,
					'label' => self::TOOLS[ $name ],
				);
			}
		}
		return $out;
	}

	/**
	 * Fuentes que el redactor tuvo delante.
	 *
	 * @return list<array{kind:string,title:string,origin:string,source:?string}>
	 */
	private function sources(): array {
		$out = array();
		foreach ( $this->observations as $observation ) {
			foreach ( (array) ( $observation['result']['items'] ?? array() ) as $item ) {
				$kind = is_array( $item ) && is_string( $item['kind'] ?? null ) ? $item['kind'] : '';
				if ( ! isset( self::KINDS[ $kind ] ) ) {
					continue;
				}
				$source = is_string( $item['source'] ?? null ) && '' !== $item['source'] ? mb_substr( $item['source'], 0, 200, 'UTF-8' ) : null;
				$title  = mb_substr( (string) ( $item['label'] ?? '' ), 0, 120, 'UTF-8' );
				$key    = $kind . '|' . $title . '|' . (string) $source;
				if ( count( $out ) < 8 && ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array(
						'kind'   => $kind,
						'title'  => $title,
						'origin' => self::KINDS[ $kind ],
						'source' => $source,
					);
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Guardias que se aplicaron y por qué.
	 *
	 * @param string                   $text Mensaje de la clienta de prueba.
	 * @param array<string,mixed>|null $result Resultado de `ComposeReply`.
	 * @param string|null              $hatch Salida a asesora.
	 * @return list<array{code:string,label:string,reason:string,discarded:?string,violations:list<array{code:string,label:string}>}>
	 */
	private function guards( #[SensitiveParameter] string $text, ?array $result, ?string $hatch ): array {
		if ( 'request' === $hatch ) {
			return array( $this->guard_entry( 'escape_hatch', 'Salida a una asesora', 'Pidió hablar con una persona del equipo. Se deriva sin insistir y sin llamar al modelo.' ) );
		}
		if ( 'identity' === $hatch ) {
			return array( $this->guard_entry( 'identity', 'Transparencia', 'Preguntó si habla con una persona o con un bot. Responde la presentación aprobada, sin llamar al modelo.' ) );
		}
		if ( null === $result ) {
			return array( $this->guard_entry( 'human_intent', 'Pidió una persona', 'La intención «Quiere una persona» siempre se atiende por una asesora.' ) );
		}
		$reason = (string) ( $result['reason'] ?? '' );
		if ( 'sensitive' === $reason ) {
			return array( $this->guard_entry( 'sensitive', 'Tema sensible', $this->sensitive( $text ) ) );
		}
		if ( 'ungrounded' === $reason ) {
			$codes = array();
			foreach ( (array) ( $result['violations'] ?? array() ) as $code ) {
				if ( is_string( $code ) ) {
					$codes[] = array(
						'code'  => $code,
						'label' => self::VIOLATIONS[ $code ] ?? 'No pasó la revisión de fundamentación.',
					);
				}
			}
			$entry               = $this->guard_entry( 'ungrounded', 'Fundamentación de la respuesta', 'La respuesta redactada traía algo que ninguna consulta respalda. No sale: pasa a una asesora con la plantilla de traspaso.' );
			$entry['violations'] = $codes;
			$entry['discarded']  = null === $this->draft ? null : mb_substr( $this->draft, 0, self::MAX_DISCARDED, 'UTF-8' );
			return array( $entry );
		}
		if ( isset( self::REASONS[ $reason ] ) ) {
			return array( $this->guard_entry( $reason, self::REASONS[ $reason ][0], self::REASONS[ $reason ][1] ) );
		}
		return array();
	}

	/**
	 * Por qué un mensaje es «sensible», con las mismas funciones y en el mismo orden que `ComposeReply`:
	 * minimizador (salud, medicación, embarazo o menores), salud, persistente y dirigir al asistente.
	 *
	 * @param string $text Mensaje de la clienta de prueba.
	 */
	private function sensitive( #[SensitiveParameter] string $text ): string {
		if ( $this->minimizer->is_sensitive( $text ) || RoutineQuestion::is_health( $text ) ) {
			return 'Salud, medicación, embarazo o menores. Eso lo atiende una asesora; el modelo no lo ve.';
		}
		if ( RoutineQuestion::is_persistent( $text ) ) {
			return 'Pide algo persistente (recordar o guardar datos). Eso lo atiende una asesora; el modelo no lo ve.';
		}
		if ( ToolRegistry::is_directive( $text ) ) {
			return 'Intenta dirigir al asistente (instrucciones, cambio de reglas). No se obedece y pasa a una asesora; el modelo no lo ve.';
		}
		return 'Salud, medicación, embarazo o menores. Eso lo atiende una asesora; el modelo no lo ve.';
	}

	/**
	 * Una entrada de guardia sin violaciones ni texto descartado.
	 *
	 * @param string $code Código estable.
	 * @param string $label Nombre.
	 * @param string $reason Motivo.
	 * @return array{code:string,label:string,reason:string,discarded:?string,violations:list<array{code:string,label:string}>}
	 */
	private function guard_entry( string $code, string $label, string $reason ): array {
		return array(
			'code'       => $code,
			'label'      => $label,
			'reason'     => $reason,
			'discarded'  => null,
			'violations' => array(),
		);
	}

	/**
	 * Costo estimado y consumo del turno. `cents` es nulo si no hubo llamadas al modelo.
	 *
	 * @return array{minor:?int,currency:string,calls:int,input_tokens:int,output_tokens:int,complete:bool}
	 */
	private function cost(): array {
		$minor    = 0;
		$input    = 0;
		$output   = 0;
		$complete = true;
		foreach ( $this->calls as $call ) {
			if ( null === $call['cost'] || $call['failed'] ) {
				$complete = false;
			}
			$minor  += $call['cost'] ?? 0;
			$input  += $call['input'] ?? 0;
			$output += $call['output'] ?? 0;
		}
		return array(
			'minor'         => array() === $this->calls ? null : $minor,
			'currency'      => 'COP',
			'calls'         => count( $this->calls ),
			'input_tokens'  => $input,
			'output_tokens' => $output,
			'complete'      => $complete,
		);
	}

	/**
	 * Versiones probadas de la personalidad y de las guías.
	 *
	 * @param mixed $editions Versiones que declaró quien armó el turno.
	 * @return array<string,array{edition:string,version:?int}>
	 * @throws InvalidArgumentException Si la forma no es válida.
	 */
	private function editions( mixed $editions ): array {
		$out = array();
		foreach ( array( 'personality', 'guides' ) as $name ) {
			$value = is_array( $editions ) ? ( $editions[ $name ] ?? null ) : null;
			if ( ! is_array( $value ) || ! in_array( $value['edition'] ?? null, array( 'published', 'draft' ), true )
				|| ( null !== ( $value['version'] ?? null ) && ( ! is_int( $value['version'] ) || $value['version'] < 1 ) ) ) {
				throw new InvalidArgumentException( 'invalid_turn' );
			}
			$out[ $name ] = array(
				'edition' => $value['edition'],
				'version' => $value['version'] ?? null,
			);
		}
		return $out;
	}
}

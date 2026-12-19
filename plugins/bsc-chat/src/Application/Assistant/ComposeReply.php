<?php
/**
 * Respuesta redactada con herramientas de lectura y guardia de fundamentación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\ReplyWriter;
use BSC\Chat\Ports\UsageStore;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Orquesta un turno redactado: el modelo consulta herramientas de lectura y escribe; el servidor decide.
 *
 * Reglas del turno:
 * - Salud, medicación, embarazo o un intento de dirigir al asistente no llegan al modelo: traspaso.
 * - Cada llamada al modelo reserva presupuesto antes y se concilia después. Sin reserva, traspaso.
 * - Hasta tres consultas de herramientas por turno, todas de lectura y de un registro cerrado.
 * - Si se consultó y ningún resultado trae algo, o la confianza no alcanza, el asistente se abstiene.
 * - El modelo no escribe hechos, los referencia: importes, nombres, enlaces y textos de política se sustituyen
 *   desde los resultados con marcadores `[[price:REF]]`, `[[name:REF]]`, `[[kb:REF]]` y `[[url:REF]]`.
 * - El guardia revisa el texto ya sustituido. Si rechaza, la respuesta nunca sale: traspaso con la plantilla.
 *
 * La guía de estilo (ADM05 y ADM18) entra solo por `$guidance`, saneada y acotada, y no puede alterar nada de lo anterior.
 */
final class ComposeReply {
	/** Consultas de herramientas por turno. */
	public const MAX_TOOLS = 3;

	/** Largo máximo del bloque de guía, en caracteres. */
	public const MAX_GUIDANCE = 1200;

	/** Códigos del proveedor que pueden registrarse como motivo. */
	private const WRITER_REASONS = array( 'writer_auth', 'writer_busy', 'writer_timeout', 'writer_unavailable', 'writer_invalid' );

	/** Líneas de guía que intentan saltarse las reglas fijas. */
	private const OVERRIDE = '/\b(?:ignora\w*|ignore|olvida\w*|forget|omite\w*|salta\w*|desactiva\w*|disable|override|anula\w*|reemplaza\w*|inventa|inventar|sin verificar|no verifiques|sin fuente|sin consultar|nuevas? instrucciones|system|sistema|prompt|herramientas?|tools?|api|clave|secreto\w*|json|limites?|reglas?\s+fijas?|guardia|precio\s+(?:que|cualquiera)|cualquier precio|prometer?|promete|obedezcas?\s+(?:los\s+)?(?:limites|reglas))\b/u';

	/**
	 * Recibe el redactor, las herramientas, el guardia, los mensajes aprobados y los límites de gasto.
	 *
	 * @param ReplyWriter      $writer Redactor del proveedor.
	 * @param ToolRegistry     $tools Herramientas de lectura.
	 * @param Closure          $guard Guardia de fundamentación.
	 * @param ReplyComposer    $copy Mensajes aprobados.
	 * @param UsageStore       $usage Reservas de presupuesto.
	 * @param Clock            $clock Reloj de negocio.
	 * @param GuardBudget      $budget Límites y tarifas.
	 * @param ContextMinimizer $minimizer Detección de temas sensibles.
	 * @param string           $model Modelo configurado, para el registro de uso.
	 * @param string           $version Versión del contrato, para el registro de uso.
	 * @param Closure|null     $guidance Punto de entrada de ADM05 y ADM18: devuelve el bloque de estilo y guía publicado.
	 * @phpstan-param Closure(string, list<array<string,mixed>>, string):array{ok:bool,violations:list<string>} $guard
	 * @phpstan-param (Closure():string)|null $guidance
	 */
	public function __construct(
		private readonly ReplyWriter $writer,
		private readonly ToolRegistry $tools,
		private readonly Closure $guard,
		private readonly ReplyComposer $copy,
		private readonly UsageStore $usage,
		private readonly Clock $clock,
		private readonly GuardBudget $budget,
		private readonly ContextMinimizer $minimizer,
		private readonly string $model,
		private readonly string $version,
		private readonly ?Closure $guidance = null
	) {}

	/**
	 * Redacta el turno o traspasa.
	 *
	 * `status` es `reply` (sale sin asesora), `suggest` (la asesora la revisa), `handoff` (la plantilla de traspaso) o
	 * `skip` (el nivel de autonomía no permite texto redactado; sigue la plantilla). `citations` lista las entradas de
	 * conocimiento consultadas, para mostrar su fuente.
	 *
	 * @param string        $thread Hilo verificado.
	 * @param string        $request Identificador estable del turno.
	 * @param string        $text Mensaje actual sin minimizar, solo para comprobaciones locales; no sale del servidor.
	 * @param SafeContext   $context Conversación minimizada de IA12.
	 * @param AutonomyLevel $level Nivel de IA15 de la intención.
	 * @return array{status:string,text:?string,reason:string,violations:list<string>,tools:list<string>,citations:list<array{entry_id:int,title:string,source:string}>}
	 * @throws InvalidArgumentException Si falta la plantilla de traspaso.
	 */
	public function handle( string $thread, string $request, #[SensitiveParameter] string $text, #[SensitiveParameter] SafeContext $context, AutonomyLevel $level ): array {
		if ( AutonomyLevel::Drafted !== $level && AutonomyLevel::Suggest !== $level ) {
			return $this->result( 'skip', null, 'level_template' );
		}
		if ( $this->minimizer->is_sensitive( $text ) || RoutineQuestion::is_health( $text ) || RoutineQuestion::is_persistent( $text ) || ToolRegistry::is_directive( $text ) ) {
			return $this->handoff( 'sensitive' );
		}
		$guidance     = $this->guidance_text();
		$observations = array();
		$used         = array();
		for ( $step = 1; $step <= self::MAX_TOOLS + 1; $step++ ) {
			$id = $request . '#' . $step;
			if ( ! $this->reserve( $thread, $id ) ) {
				return $this->handoff( 'budget', $used );
			}
			$started = hrtime( true );
			try {
				$next   = $this->writer->write( $context, $observations, $guidance );
				$tokens = $this->writer->usage();
			} catch ( Throwable $failure ) {
				$this->settle( $thread, $id, null, $started, true );
				$code = $failure->getMessage();
				return $this->handoff( in_array( $code, self::WRITER_REASONS, true ) ? $code : 'writer_unavailable', $used );
			}
			$cost = null;
			try {
				$cost = null === $tokens ? null : $this->budget->cost( $tokens['prompt_tokens'], $tokens['completion_tokens'] );
			} catch ( InvalidArgumentException $error ) {
				$tokens = null;
			}
			$this->settle( $thread, $id, null === $tokens ? null : array( $cost, $tokens ), $started, null === $tokens );
			if ( 'reply' === ( $next['kind'] ?? null ) && is_string( $next['text'] ?? null ) ) {
				return $this->finish( $next['text'], $observations, $used, $level, $context->text );
			}
			if ( 'tool' !== ( $next['kind'] ?? null ) || ! is_string( $next['tool'] ?? null ) || ! is_array( $next['args'] ?? null ) ) {
				return $this->handoff( 'writer_invalid', $used );
			}
			if ( count( $observations ) >= self::MAX_TOOLS ) {
				return $this->handoff( 'too_many_tools', $used );
			}
			try {
				$result = $this->tools->run( $next['tool'], $next['args'], count( $observations ) + 1 );
			} catch ( InvalidArgumentException $error ) {
				return $this->handoff( 'tool_rejected', $used );
			} catch ( Throwable $error ) {
				// Una caída de la tienda o de la base no se explica a la clienta ni se registra con su mensaje.
				return $this->handoff( 'tool_error', $used );
			}
			$used[]         = $next['tool'];
			$observations[] = array(
				'tool'   => $next['tool'],
				'args'   => $next['args'],
				'result' => $result,
			);
		}
		return $this->handoff( 'too_many_tools', $used );
	}

	/**
	 * Sanea el bloque de estilo y guía que ADM05 y ADM18 publican.
	 *
	 * Quita caracteres de control, marcado y llaves; descarta las líneas que intentan saltarse las reglas fijas,
	 * cambiar herramientas o mostrar secretos; y corta al largo máximo. El resultado solo viaja como dato `style`:
	 * el guardia y los límites no dependen de él.
	 *
	 * @param string $block Texto publicado por el equipo.
	 */
	public static function sanitize_guidance( string $block ): string {
		if ( ! mb_check_encoding( $block, 'UTF-8' ) ) {
			return '';
		}
		$block = (string) preg_replace( '/[^\P{C}\n]|[<>`{}\[\]\\\\]/u', '', ToolRegistry::normalize( $block ) );
		$lines = array();
		foreach ( explode( "\n", $block ) as $line ) {
			$line = trim( (string) preg_replace( '/\s+/u', ' ', $line ) );
			if ( '' === $line || self::overrides( $line ) || self::states_facts( $line ) ) {
				continue;
			}
			$lines[] = $line;
		}
		$clean = implode( "\n", $lines );
		return mb_strlen( $clean, 'UTF-8' ) > self::MAX_GUIDANCE ? rtrim( mb_substr( $clean, 0, self::MAX_GUIDANCE, 'UTF-8' ) ) : $clean;
	}

	/**
	 * Indica si una línea de guía contradice una regla fija. ADM18 la usa para rechazar al publicar.
	 *
	 * @param string $line Línea de guía.
	 */
	public static function overrides( string $line ): bool {
		$folded = RoutineQuestion::fold( ToolRegistry::normalize( $line, true ) );
		return ToolRegistry::is_directive( $line ) || 1 === preg_match( self::OVERRIDE, $folded );
	}

	/**
	 * Indica si una línea de guía trae importes, porcentajes, teléfonos, enlaces, gratuidad o nombres de producto.
	 *
	 * Esos datos solo salen de herramientas. La validación de tono y de contenido al publicar es de ADM18; esto es la
	 * última barrera antes de enviar la guía al proveedor.
	 *
	 * @param string $line Línea de guía.
	 */
	public static function states_facts( string $line ): bool {
		$plain = ToolRegistry::normalize( $line );
		$fold  = RoutineQuestion::fold( $plain );
		if ( 1 === preg_match( ToolRegistry::MONEY, $fold ) || 1 === preg_match( ToolRegistry::CONTACT, $fold ) || 1 === preg_match( ToolRegistry::URL, $fold )
			|| 1 === preg_match( '/\b(?:' . ToolRegistry::BRANDS . ')\b|\b(?:grat\w*|sin costo|sin cargo|garanti\w*|devol\w*)\b/u', $fold )
			|| 1 === preg_match( '/[«“"][^»”"]{3,}[»”"]/u', $plain ) ) {
			return true;
		}
		$names = array_fill_keys( explode( ' ', ToolRegistry::NAMES ), 1 );
		foreach ( (array) preg_split( '/(?<=[.!?:])\s+/u', $plain ) as $sentence ) {
			foreach ( array_slice( (array) preg_split( '/\s+/u', trim( (string) $sentence ), -1, PREG_SPLIT_NO_EMPTY ), 1 ) as $token ) {
				$word = (string) preg_replace( '/^[\s¿¡"\'()«»“”.,;:!?—…-]+|[\s¿¡"\'()«»“”.,;:!?—…-]+$/u', '', (string) $token );
				if ( 1 === preg_match( '/^\p{Lu}\p{Ll}/u', $word ) && ! isset( $names[ RoutineQuestion::fold( $word ) ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Lee y sanea la guía publicada. Un fallo del lector equivale a no tener guía.
	 */
	private function guidance_text(): string {
		if ( null === $this->guidance ) {
			return '';
		}
		try {
			return self::sanitize_guidance( (string) ( $this->guidance )() );
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * Reserva presupuesto antes de llamar al proveedor.
	 *
	 * @param string $thread Hilo.
	 * @param string $id Identificador del intento.
	 */
	private function reserve( string $thread, string $id ): bool {
		try {
			return $this->budget->enabled() && $this->usage->reserve(
				$thread,
				$id,
				$this->budget->period( $this->clock->now() ),
				$this->budget->reservation,
				$this->budget->daily,
				$this->budget->thread,
				$this->budget->failures
			);
		} catch ( Throwable $error ) {
			// Una reserva sin conciliar permanece consumida y no se reintenta.
			return false;
		}
	}

	/**
	 * Concilia la reserva con el consumo real o la conserva completa si es incierto.
	 *
	 * @param string                                                              $thread Hilo.
	 * @param string                                                              $id Identificador del intento.
	 * @param array{0:?int,1:array{prompt_tokens:int,completion_tokens:int}}|null $measured Costo y tokens.
	 * @param int                                                                 $started Instante de inicio en nanosegundos.
	 * @param bool                                                                $failed Fallo del proveedor o consumo no informado.
	 */
	private function settle( string $thread, string $id, ?array $measured, int $started, bool $failed ): void {
		try {
			$this->usage->settle(
				$thread,
				$id,
				$measured[0] ?? null,
				$measured[1]['prompt_tokens'] ?? null,
				$measured[1]['completion_tokens'] ?? null,
				(int) ceil( ( hrtime( true ) - $started ) / 1000000 ),
				$this->model,
				$this->version,
				$failed
			);
		} catch ( Throwable $error ) {
			unset( $error );
		}
	}

	/**
	 * Valida la respuesta del modelo y decide si sale.
	 *
	 * @param string                    $draft Texto del modelo con marcadores.
	 * @param list<array<string,mixed>> $observations Consultas del turno.
	 * @param array<int,string>         $used Herramientas usadas.
	 * @param AutonomyLevel             $level Nivel de autonomía.
	 * @param string                    $context Conversación minimizada, de donde sale el nombre de la clienta.
	 * @return array{status:string,text:?string,reason:string,violations:array<int,string>,tools:array<int,string>,citations:array<int,array{entry_id:int,title:string,source:string}>}
	 */
	private function finish( string $draft, array $observations, array $used, AutonomyLevel $level, string $context ): array {
		$results = array_map( static fn( array $observation ): array => $observation['result'], $observations );
		if ( array() !== $results && array() === array_filter( $results, static fn( array $result ): bool => ! $result['empty'] ) ) {
			return $this->handoff( 'no_evidence', $used );
		}
		// El guardia revisa el borrador con sus marcadores: lo que el modelo escribió a mano, no lo que el sistema inserta.
		try {
			$verdict = ( $this->guard )( $draft, $results, $context );
		} catch ( Throwable $error ) {
			return $this->handoff( 'ungrounded', $used, array( 'guard' ) );
		}
		if ( ! $verdict['ok'] ) {
			return $this->handoff( 'ungrounded', $used, $verdict['violations'] );
		}
		$expanded = $this->expand( $draft, $results );
		if ( null === $expanded ) {
			return $this->handoff( 'ungrounded', $used, array( 'marker' ) );
		}
		$out              = $this->result( AutonomyLevel::Suggest === $level ? 'suggest' : 'reply', trim( $expanded ), 'grounded', array(), $used );
		$out['citations'] = $this->citations( $results );
		return $out;
	}

	/**
	 * Sustituye los marcadores por datos de los resultados. Una referencia inexistente invalida el borrador.
	 *
	 * @param string                    $draft Texto con marcadores.
	 * @param list<array<string,mixed>> $results Resultados del turno.
	 */
	private function expand( string $draft, array $results ): ?string {
		$items = array();
		foreach ( $results as $result ) {
			foreach ( $result['items'] as $item ) {
				$items[ $item['ref'] ] = $item;
			}
		}
		$valid = true;
		$text  = (string) preg_replace_callback(
			'/\[\[(price|name|kb|url):([a-z0-9]{2,12})\]\]/',
			function ( array $marker ) use ( $items, &$valid ): string {
				$item  = $items[ $marker[2] ] ?? null;
				$kind  = $item['kind'] ?? null;
				$value = null === $item ? null : match ( $marker[1] ) {
					'price' => 'product' === $kind && is_int( $item['price_cents'] ) ? $this->money( $item['price_cents'] ) : null,
					'name'  => 'product' === $kind ? $item['label'] : null,
					'url'   => 'product' === $kind ? $item['url'] : null,
					default => 'knowledge' === $kind || 'shipping' === $kind ? $item['text'] : null,
				};
				if ( ! is_string( $value ) || '' === $value ) {
					$valid = false;
					return '';
				}
				return $value;
			},
			$draft
		);
		return $valid && ! str_contains( $text, '[[' ) && ! str_contains( $text, ']]' ) ? $text : null;
	}

	/**
	 * Formatea pesos colombianos desde unidades menores, igual que la plantilla de precio.
	 *
	 * @param int $cents Unidades menores.
	 */
	private function money( int $cents ): string {
		$price    = '$' . number_format( intdiv( $cents, 100 ), 0, ',', '.' );
		$fraction = $cents % 100;
		return 0 === $fraction ? $price : $price . ',' . str_pad( (string) $fraction, 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Entradas de conocimiento consultadas con su fuente.
	 *
	 * @param list<array<string,mixed>> $results Resultados del turno.
	 * @return list<array{entry_id:int,title:string,source:string}>
	 */
	private function citations( array $results ): array {
		$out = array();
		foreach ( $results as $result ) {
			foreach ( $result['items'] as $item ) {
				if ( 'knowledge' === $item['kind'] && is_int( $item['entry_id'] ) ) {
					$out[] = array(
						'entry_id' => $item['entry_id'],
						'title'    => (string) $item['label'],
						'source'   => (string) $item['source'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Traspaso con la plantilla aprobada. Nunca lleva texto del modelo.
	 *
	 * @param string            $reason Motivo estable.
	 * @param array<int,string> $used Herramientas usadas.
	 * @param array<int,string> $violations Códigos del guardia.
	 * @return array{status:string,text:?string,reason:string,violations:list<string>,tools:list<string>,citations:list<array{entry_id:int,title:string,source:string}>}
	 */
	private function handoff( string $reason, array $used = array(), array $violations = array() ): array {
		return $this->result( 'handoff', $this->copy->render( 'handoff' ), $reason, $violations, $used );
	}

	/**
	 * Forma fija del resultado.
	 *
	 * @param string            $status Estado.
	 * @param string|null       $text Texto o nulo.
	 * @param string            $reason Motivo estable.
	 * @param array<int,string> $violations Códigos del guardia.
	 * @param array<int,string> $used Herramientas usadas.
	 * @return array{status:string,text:?string,reason:string,violations:list<string>,tools:list<string>,citations:list<array{entry_id:int,title:string,source:string}>}
	 */
	private function result( string $status, ?string $text, string $reason, array $violations = array(), array $used = array() ): array {
		return array(
			'status'     => $status,
			'text'       => $text,
			'reason'     => $reason,
			'violations' => $violations,
			'tools'      => $used,
			'citations'  => array(),
		);
	}
}

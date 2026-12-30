<?php
/**
 * Un turno del campo de pruebas (ADM06, OPS04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\ReplyWriter;
use Closure;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Arma un turno con las piezas del flujo real y lo explica, sin escribir nada.
 *
 * No toca tablas de chat: la reserva de uso es la de `ExplainTurn` (en memoria), no hay hilo ni mensaje y la intención se
 * evalúa con `AutonomyPolicy::level()`, que solo lee. El redactor es el simulado: este caso de uso no llama a ningún
 * proveedor. Quien lo construye decide si la simulación está activa; con ella apagada `run()` no debe llamarse.
 *
 * El historial de la clienta de prueba no alimenta al redactor: el simulado es determinista y solo mira el mensaje actual,
 * igual que el flujo real en simulación. Se acepta en el contrato para no romper la pantalla.
 */
final class PlayTurn {
	/** Intenciones que `ProcessTurn` redacta con herramientas (las mismas de su constante `COMPOSED`). */
	private const COMPOSED = array( 'explore', 'buy', 'stock', 'price_concern', 'compare_sizes', 'lower_spend' );

	/**
	 * Recibe las piezas ya construidas.
	 *
	 * @param ContextBuilder&ContextMinimizer $context Minimiza el mensaje y arma el contexto seguro.
	 * @param Closure                         $local Reglas locales: (SafeContext) => ?Intent.
	 * @param IntentClassifier                $classifier Clasificador simulado.
	 * @param ReplyWriter                     $writer Redactor simulado.
	 * @param EscapeHatch                     $hatch Salida a asesora (solo `is_request`, `asks_identity` y las respuestas fijas).
	 * @param AutonomyPolicy                  $autonomy Política de autonomía (solo lectura).
	 * @param Closure                         $compose Fábrica del redactor de respuestas: (ExplainTurn) => ComposeReply.
	 * @param Closure                         $template Texto de la plantilla de una intención: (Intent, SafeContext) => ?string.
	 * @param Closure                         $guidance Estilo y guía de la edición pedida: (Intent, string $personality, string $guides) => ?Closure.
	 * @param Closure                         $editions Versiones probadas: (string $personality, string $guides) => array{personality:array,guides:array}. Lanza `edition_unavailable`.
	 */
	public function __construct(
		private readonly ContextBuilder&ContextMinimizer $context,
		private readonly Closure $local,
		private readonly IntentClassifier $classifier,
		private readonly ReplyWriter $writer,
		private readonly EscapeHatch $hatch,
		private readonly AutonomyPolicy $autonomy,
		private readonly Closure $compose,
		private readonly Closure $template,
		private readonly Closure $guidance,
		private readonly Closure $editions
	) {}

	/**
	 * Ejecuta un turno de prueba.
	 *
	 * @param string $text Mensaje de la clienta de prueba.
	 * @param string $channel Canal de `ExplainTurn::CHANNELS`.
	 * @param string $personality `published` o `draft`.
	 * @param string $guides `published` o `draft`.
	 * @return array{reply:array{status:string,text:?string},explanation:array<string,mixed>}
	 * @throws OperationRejected Con `invalid_request` si la forma no vale, o `conflict` si la edición pedida no existe.
	 */
	public function run( #[SensitiveParameter] string $text, string $channel, string $personality, string $guides ): array {
		if ( ! in_array( $channel, ExplainTurn::CHANNELS, true ) || ! in_array( $personality, array( 'published', 'draft' ), true ) || ! in_array( $guides, array( 'published', 'draft' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		try {
			$editions = ( $this->editions )( $personality, $guides );
		} catch ( OperationRejected ) {
			throw new OperationRejected( 'conflict' );
		}
		try {
			$context = $this->context->build( $text );
		} catch ( InvalidArgumentException ) {
			// Sin contexto seguro (salud, menores, datos personales) el flujo real pasa el turno a una asesora sin clasificar.
			$context = null;
		}
		$explain = new ExplainTurn( $this->writer, $this->context );
		$turn    = array(
			'text'     => $text,
			'editions' => $editions,
		);
		$reply   = array(
			'status' => 'handoff',
			'text'   => null,
		);
		if ( null === $context ) {
			$turn += array(
				'intent' => Intent::Human,
				'level'  => AutonomyLevel::Suggest,
				'origin' => 'local',
				'result' => null,
				'hatch'  => null,
			);
			$reply = array(
				'status' => 'handoff',
				'text'   => trim( $this->hatch->handoff_reply() . ' ' . $this->hatch->estimate( null ) ),
			);
			return $this->done( $reply, $explain, $turn );
		}
		if ( $this->hatch->is_request( $text ) || $this->hatch->asks_identity( $text ) ) {
			$request = $this->hatch->is_request( $text );
			$reply   = array(
				'status' => $request ? 'handoff' : 'reply',
				'text'   => $request ? trim( $this->hatch->handoff_reply() . ' ' . $this->hatch->estimate( null ) ) : $this->hatch->identity_reply(),
			);
			$turn   += array(
				'intent' => null,
				'level'  => AutonomyLevel::Suggest,
				'origin' => 'escape_hatch',
				'result' => null,
				'hatch'  => $request ? 'request' : 'identity',
			);
			return $this->done( $reply, $explain, $turn );
		}
		$intent = ( $this->local )( $context );
		$origin = 'local';
		if ( null === $intent ) {
			$intent = $this->classifier->classify( $context );
			$origin = 'classifier';
		}
		$level  = Intent::Human === $intent ? AutonomyLevel::Suggest : $this->autonomy->level( $intent->value, $channel );
		$result = null;
		$route  = null;
		if ( Intent::Human === $intent ) {
			$reply = array(
				'status' => 'handoff',
				'text'   => trim( $this->hatch->handoff_reply() . ' ' . $this->hatch->estimate( null ) ),
			);
		} elseif ( in_array( $intent->value, self::COMPOSED, true ) ) {
			try {
				$result = ( $this->compose )( $explain )->handle( 'playground', 'playground-' . bin2hex( random_bytes( 6 ) ), $text, $context, $level, ( $this->guidance )( $intent, $personality, $guides ), $intent );
			} catch ( Throwable ) {
				throw new OperationRejected( 'unavailable' );
			}
			$reply = array(
				'status' => (string) $result['status'],
				'text'   => $result['text'] ?? null,
			);
			if ( 'skip' === $reply['status'] || null === $reply['text'] ) {
				$line  = ( $this->template )( $intent, $context );
				$reply = null === $line ? $reply : array(
					'status' => 'skip',
					'text'   => $line,
				);
			}
		} else {
			$line   = ( $this->template )( $intent, $context );
			$result = array(
				'status'     => null === $line ? 'handoff' : 'skip',
				'text'       => $line,
				'reason'     => 'level_template',
				'violations' => array(),
				'tools'      => array(),
				'citations'  => array(),
			);
			$reply  = array(
				'status' => null === $line ? 'handoff' : 'skip',
				'text'   => $line,
			);
			$route  = null === $line ? 'handoff' : 'reply';
		}
		$turn += array(
			'intent' => $intent,
			'level'  => $level,
			'origin' => $origin,
			'result' => Intent::Human === $intent ? null : $result,
			'hatch'  => null,
		);
		if ( null !== $route ) {
			$turn['route'] = $route;
		}
		return $this->done( $reply, $explain, $turn );
	}

	/**
	 * Junta la respuesta y la explicación.
	 *
	 * @param array{status:string,text:?string} $reply Respuesta.
	 * @param ExplainTurn                       $explain Observador del turno.
	 * @param array<string,mixed>               $turn Hechos del turno.
	 * @return array{reply:array{status:string,text:?string},explanation:array<string,mixed>}
	 * @throws OperationRejected Con `unavailable` si los hechos no encajan.
	 */
	private function done( array $reply, ExplainTurn $explain, array $turn ): array {
		try {
			return array(
				'reply'       => $reply,
				'explanation' => $explain->explain( $turn ),
			);
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'unavailable' );
		}
	}
}

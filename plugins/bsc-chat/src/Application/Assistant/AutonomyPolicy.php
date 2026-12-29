<?php
/**
 * Política de autonomía por intención y canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Ports\AutonomyStore;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DateInterval;
use InvalidArgumentException;

/**
 * Decide quién responde cada intención. El defecto y el tope son sugerencia:
 * subir exige muestra y tasa de aceptación, y bajar es automático.
 */
final class AutonomyPolicy {
	/**
	 * Únicas intenciones que pueden salir sin asesora: informativas, sin dinero, compra, reclamo ni traspaso.
	 * Es una lista de permitidas: toda intención nueva del vocabulario queda con una asesora hasta que alguien
	 * la añada aquí con su prueba. Quedan fuera `human`, `buy`, `other`, `price_concern`, `lower_spend`,
	 * `pause` y `decline_offer`.
	 */
	public const ALLOWED = array( 'greeting', 'stock', 'explore', 'compare_sizes' );

	/**
	 * Nivel fijo para quien aún no usa almacenamiento.
	 *
	 * @var AutonomyLevel|null
	 */
	private ?AutonomyLevel $fixed = null;

	/**
	 * Avisa al equipo de una bajada automática.
	 *
	 * @var Closure(string,string,string):void|null
	 */
	private ?Closure $notify;

	/**
	 * Configura los umbrales de subida y bajada.
	 *
	 * @param AutonomyStore|null                       $store Niveles y desenlaces. Sin almacén todo es sugerencia.
	 * @param Clock|null                               $clock Reloj. Necesario con almacén.
	 * @param int                                      $min_sample Desenlaces mínimos en la ventana para subir o bajar por tasa.
	 * @param int                                      $min_rate Porcentaje mínimo de sugerencias aceptadas tal cual.
	 * @param int                                      $discard_streak Descartes consecutivos que bajan el nivel.
	 * @param int                                      $window_days Días que cuenta la muestra.
	 * @param callable(string,string,string):void|null $notify Aviso privado: intención, canal y motivo.
	 * @param int                                      $sample_every En automático, uno de cada N turnos queda como sugerencia para medir. 0 lo desactiva.
	 * @param UnitOfWork|null                          $work Transacción que serializa lectura y cambio. Necesaria con almacén.
	 * @throws InvalidArgumentException Si un umbral no es válido o falta el reloj o la unidad de trabajo.
	 */
	public function __construct(
		private readonly ?AutonomyStore $store = null,
		private readonly ?Clock $clock = null,
		private readonly int $min_sample = 20,
		private readonly int $min_rate = 80,
		private readonly int $discard_streak = 5,
		private readonly int $window_days = 30,
		?callable $notify = null,
		private readonly int $sample_every = 5,
		private readonly ?UnitOfWork $work = null
	) {
		if ( $min_sample < 1 || $min_rate < 1 || $min_rate > 100 || $discard_streak < 1 || $window_days < 1 || $sample_every < 0 || ( null !== $store && ( null === $clock || null === $work ) ) ) {
			throw new InvalidArgumentException( 'invalid_autonomy_settings' );
		}
		$this->notify = null === $notify ? null : Closure::fromCallable( $notify );
	}

	/**
	 * Política sin almacén que aplica un mismo nivel a toda intención no bloqueada.
	 *
	 * @param AutonomyLevel $level Nivel común.
	 */
	public static function fixed( AutonomyLevel $level ): self {
		$policy        = new self();
		$policy->fixed = $level;
		return $policy;
	}

	/** Conserva la medición y el almacén, pero limita el turno a sugerencias para la asesora. */
	public function suggestions_only(): self {
		$copy        = clone $this;
		$copy->fixed = AutonomyLevel::Suggest;
		return $copy;
	}

	/**
	 * Identificador estable de la sugerencia interna de un hilo.
	 *
	 * @param string $thread Hilo.
	 * @param int    $sequence Número de mensaje de la sugerencia.
	 */
	public static function suggestion_id( string $thread, int $sequence ): string {
		return hash( 'sha256', $thread . ':' . $sequence );
	}

	/**
	 * Nivel vigente. Lo desconocido y lo bloqueado se resuelven como sugerencia.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 */
	public function level( string $intent, string $channel ): AutonomyLevel {
		if ( ! self::allowed( $intent ) ) {
			return AutonomyLevel::Suggest;
		}
		if ( null !== $this->fixed ) {
			return $this->fixed;
		}
		if ( ! self::valid_scope( $intent, $channel ) ) {
			return AutonomyLevel::Suggest;
		}
		return $this->store?->level( $intent, $channel ) ?? AutonomyLevel::Suggest;
	}

	/**
	 * Indica si este turno automático se deja como sugerencia para que la asesora lo valore.
	 *
	 * Es determinista: la huella del hilo más la secuencia eligen un turno de cada N, así que un reintento
	 * decide igual y la tasa y la racha de descartes siguen midiéndose aun en automático.
	 * Sin almacén no hay medición y nunca se muestrea.
	 *
	 * @param string $thread Hilo.
	 * @param int    $sequence Número que tendrá el mensaje de este turno.
	 *
	 * Cada turno ocupa dos secuencias (mensaje de la clienta y respuesta), por eso se cuenta `intdiv( secuencia, 2 )`:
	 * así el turno avanza de uno en uno y cualquier N cubre todos los hilos. Con secuencias en saltos pares,
	 * `secuencia % N` nunca alcanzaría la mitad de los hilos si N fuese par.
	 */
	public function sampled( string $thread, int $sequence ): bool {
		if ( null === $this->store || $this->sample_every < 1 ) {
			return false;
		}
		return 0 === ( crc32( $thread ) % $this->sample_every + intdiv( $sequence, 2 ) ) % $this->sample_every;
	}

	/**
	 * Registra una sugerencia para medir después su desenlace.
	 *
	 * @param string $id Identificador de la sugerencia.
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 *
	 * Con un ámbito inválido no hace nada y no lanza: el turno ya resolvió ese nivel como sugerencia y
	 * lanzar aquí revertiría la transacción del turno y dejaría a la clienta sin sugerencia ni traspaso.
	 * El módulo no tiene un registro inyectable en esta capa, así que la omisión no se registra.
	 */
	public function track( string $id, string $intent, string $channel ): void {
		if ( ! self::valid_scope( $intent, $channel ) ) {
			return;
		}
		$this->store?->track( $id, $intent, $channel, $this->now() );
	}

	/**
	 * Cambia el nivel por decisión de una persona. Bajar siempre se permite.
	 *
	 * Bloquea la fila de la intención y el canal, mide y cambia en la misma transacción. Tras una bajada
	 * automática solo cuenta la muestra posterior a ella, así que no se sube de nuevo sin desenlaces nuevos.
	 *
	 * @param string             $intent Valor de intención.
	 * @param string             $channel Canal.
	 * @param AutonomyLevel      $to Nivel pedido.
	 * @param int                $actor Persona responsable.
	 * @param AutonomyLevel|null $expected_from Nivel que la persona vio. Si, con la fila bloqueada, el vigente es otro, se rechaza con `level_changed` sin escribir. Null no lo comprueba.
	 * @param bool               $confirmed Si la persona confirmó una subida. Se decide con el nivel bloqueado: una subida sin confirmar se rechaza con `confirmation_required`. Por defecto es verdadero, como antes.
	 * @throws OperationRejected Si la intención no está permitida, no hay muestra y tasa suficientes, falta la confirmación o el nivel cambió a la vez.
	 */
	public function change( string $intent, string $channel, AutonomyLevel $to, int $actor, ?AutonomyLevel $expected_from = null, bool $confirmed = true ): AutonomyLevel {
		$this->assert_scope( $intent, $channel );
		if ( null === $this->store || null === $this->work || $actor < 1 ) {
			throw new OperationRejected( 'autonomy_unavailable' );
		}
		if ( ! self::allowed( $intent ) ) {
			throw new OperationRejected( 'locked_intent' );
		}
		$store = $this->store;
		// El rechazo esperado se devuelve y se lanza fuera: lanzar dentro marcaría solo-reversión una transacción ajena.
		$rejection = $this->work->run_or_join(
			function () use ( $store, $intent, $channel, $to, $actor, $expected_from, $confirmed ): ?string {
				$from = $store->lock( $intent, $channel, $this->now() );
				if ( null !== $expected_from && $from !== $expected_from ) {
					return 'level_changed';
				}
				if ( $to->rank() > $from->rank() ) {
					if ( ! $confirmed ) {
						return 'confirmation_required';
					}
					$stats = $store->stats( $intent, $channel, $this->window_start( $intent, $channel ) );
					$total = array_sum( $stats );
					if ( $total < $this->min_sample ) {
						return 'insufficient_sample';
					}
					if ( $stats['accepted'] * 100 < $this->min_rate * $total ) {
						return 'rate_below_threshold';
					}
				}
				if ( $to !== $from && ! $store->set_level( $intent, $channel, $from, $to, $actor, 'manual', $this->now() ) ) {
					return 'level_changed';
				}
				return null;
			}
		);
		if ( null !== $rejection ) {
			throw new OperationRejected(
				match ( $rejection ) {
					'insufficient_sample' => 'insufficient_sample',
					'rate_below_threshold' => 'rate_below_threshold',
					'confirmation_required' => 'confirmation_required',
					default => 'level_changed',
				}
			);
		}
		return $to;
	}

	/**
	 * Baja a sugerencia si hay una racha de descartes o la tasa cayó bajo el umbral.
	 *
	 * Serializa por intención y canal: bloquea la fila de nivel antes de leer, así dos descartes concurrentes
	 * se ven entre sí y el segundo evalúa con el primero ya confirmado.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @return string|null Motivo de la bajada, o null si no hubo cambio.
	 */
	public function review( string $intent, string $channel ): ?string {
		$store = $this->store;
		if ( null === $store || null === $this->work || ! self::allowed( $intent ) || ! self::valid_scope( $intent, $channel ) ) {
			return null;
		}
		return $this->work->run_or_join(
			function () use ( $store, $intent, $channel ): ?string {
				$current = $store->lock( $intent, $channel, $this->now() );
				if ( ! $current->is_automatic() ) {
					return null;
				}
				$reason = null;
				$latest = $store->recent( $intent, $channel, $this->discard_streak );
				if ( count( $latest ) === $this->discard_streak && array_unique( $latest ) === array( 'discarded' ) ) {
					$reason = 'discard_streak';
				} else {
					$stats = $store->stats( $intent, $channel, $this->window_start( $intent, $channel ) );
					$total = array_sum( $stats );
					if ( $total >= $this->min_sample && $stats['accepted'] * 100 < $this->min_rate * $total ) {
						$reason = 'low_acceptance';
					}
				}
				if ( null === $reason || ! $store->set_level( $intent, $channel, $current, AutonomyLevel::Suggest, 0, $reason, $this->now() ) ) {
					return null;
				}
				if ( null !== $this->notify ) {
					( $this->notify )( $intent, $channel, $reason );
				}
				return $reason;
			}
		);
	}

	/**
	 * Valida el formato de intención y canal antes de tocar el almacén.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si alguno no es válido.
	 */
	private function assert_scope( string $intent, string $channel ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z_]{0,31}$/D', $intent ) || null === Intent::tryFrom( $intent ) ) {
			throw new OperationRejected( 'unknown_intent' );
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,11}$/D', $channel ) ) {
			throw new OperationRejected( 'invalid_channel' );
		}
	}

	/**
	 * Indica si una intención puede salir sin asesora.
	 *
	 * @param string $intent Valor de intención.
	 */
	private static function allowed( string $intent ): bool {
		return in_array( $intent, self::ALLOWED, true );
	}

	/**
	 * Formato de intención y canal admitido por el almacén.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 */
	private static function valid_scope( string $intent, string $channel ): bool {
		return 1 === preg_match( '/^[a-z][a-z_]{0,31}$/D', $intent ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,11}$/D', $channel );
	}

	/**
	 * Inicio de la muestra vigente: la ventana, o el instante posterior a la última bajada automática.
	 *
	 * @param string $intent Valor de intención.
	 * @param string $channel Canal.
	 */
	private function window_start( string $intent, string $channel ): \DateTimeImmutable {
		$start   = $this->since();
		$demoted = $this->store?->last_auto_demotion( $intent, $channel );
		if ( null !== $demoted ) {
			$after = $demoted->modify( '+1 usec' );
			if ( $after > $start ) {
				$start = $after;
			}
		}
		return $start;
	}

	/** Inicio de la ventana de medición. */
	private function since(): \DateTimeImmutable {
		return $this->now()->sub( new DateInterval( 'P' . $this->window_days . 'D' ) );
	}

	/** Instante actual. */
	private function now(): \DateTimeImmutable {
		return $this->clock?->now() ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
	}
}

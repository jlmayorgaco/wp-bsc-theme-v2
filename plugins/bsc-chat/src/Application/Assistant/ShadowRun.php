<?php
/**
 * Modo sombra: el asistente prepara su respuesta junto a la de la asesora y no la envía (IA19).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ShadowStore;
use BSC\Chat\Ports\UsageStore;
use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Se llama después de que una asesora respondió. Redacta con las mismas piezas del turno real (`ComposeReply`), compara
 * con lo que escribió la persona y guarda solo métricas.
 *
 * Garantías:
 * - Nunca envía y nunca crea una sugerencia: esta clase no recibe ningún puerto de salida, de cola ni de mensajes. Lo que
 *   redacta se descarta al terminar la comparación y el resultado que devuelve no incluye texto.
 * - Apagada por defecto: sin un `enabled` que devuelva exactamente `true` no llama al modelo ni escribe.
 * - Idempotente: una respuesta de asesora (hilo y referencia) se compara una sola vez; repetirla no llama al modelo.
 * - No lanza: cualquier fallo queda en el estado devuelto y en la fila.
 * - Presupuesto propio y de menor prioridad (ver `reserve()`): tope diario y por hilo de sombra, y una reserva
 *   (`$real_floor`) del tope diario global que la sombra nunca toca, para que el texto real siempre pueda reservar. Sus
 *   reservas van a otro «hilo» (`shadow:` + hilo), así que no consumen el tope por conversación del texto real, y un fallo
 *   de la sombra se concilia con la reserva completa sin marcarse incierto, de modo que no suspende el día del texto real.
 *
 * Comparación determinista, sin otro modelo: acto de la respuesta (derivar, preguntar, dar precio, informar), derivación,
 * importes y productos citados, y longitud. «Intención» de la comparación es el acto de la respuesta; el informe agrupa por
 * la intención de la clienta que resolvió el turno.
 *
 * Una instancia no es reentrante: `run()` se usa como `UsageStore` del compositor solo mientras corre.
 */
final class ShadowRun implements UsageStore {
	/** Motivos de `ComposeReply` que son fallo del proveedor o de la tienda y no una decisión del asistente. */
	private const FAILURE_REASONS = array( 'writer_auth', 'writer_busy', 'writer_timeout', 'writer_unavailable', 'writer_invalid', 'tool_error' );

	/**
	 * Hay una corrida en marcha.
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Gasto de sombra ya registrado hoy, al empezar la corrida.
	 *
	 * @var int
	 */
	private int $base = 0;

	/**
	 * Costo conciliado en esta corrida.
	 *
	 * @var int
	 */
	private int $settled = 0;

	/**
	 * Reservas sin conciliar de esta corrida, por intento.
	 *
	 * @var array<string,int>
	 */
	private array $open = array();

	/**
	 * Recibe el registro, el presupuesto real, el interruptor y el compositor.
	 *
	 * @param ShadowStore  $store Registro de métricas.
	 * @param UsageStore   $usage Reservas del presupuesto real de IA (compartido con el texto real).
	 * @param Clock        $clock Reloj de negocio.
	 * @param GuardBudget  $budget Límites y tarifas del día.
	 * @param Closure      $enabled Interruptor general: devuelve `true` solo si la sombra está encendida.
	 * @param Closure      $compose Arma y corre el turno: recibe el `UsageStore` que debe usar, hilo, intento, texto, contexto, nivel e intención y devuelve lo que devuelve `ComposeReply::handle()`.
	 * @param Closure|null $mentions Productos que nombra un texto (referencias); sin ella no se comparan productos.
	 * @param int          $daily_cap Tope diario propio de la sombra en microdólares. Cero la deja sin gasto.
	 * @param int          $thread_cap Tope diario de sombra por hilo en microdólares. Cero la deja sin gasto.
	 * @param int          $real_floor Parte del tope diario global que la sombra nunca consume, en microdólares.
	 * @phpstan-param Closure():mixed $enabled
	 * @phpstan-param Closure(UsageStore,string,string,string,SafeContext,AutonomyLevel,?Intent):array<string,mixed> $compose
	 * @phpstan-param (Closure(string):list<string>)|null $mentions
	 */
	public function __construct(
		private readonly ShadowStore $store,
		private readonly UsageStore $usage,
		private readonly Clock $clock,
		private readonly GuardBudget $budget,
		private readonly Closure $enabled,
		private readonly Closure $compose,
		private readonly ?Closure $mentions = null,
		private readonly int $daily_cap = 0,
		private readonly int $thread_cap = 0,
		private readonly int $real_floor = 0
	) {}

	/**
	 * Prepara la respuesta en sombra y la compara con la de la asesora.
	 *
	 * El estado devuelto es `off` (interruptor apagado), `invalid` (identificadores inválidos), `duplicate` (ya se
	 * comparó), `skipped` (el nivel no llama al modelo), `budget` (tope de sombra o del día), `failed` (fallo del
	 * proveedor o error inesperado) o `done`. Nunca devuelve texto.
	 *
	 * @param string        $thread Hilo interno.
	 * @param string        $advisor_ref Identificador estable del mensaje de la asesora.
	 * @param string        $text Mensaje de la clienta al que respondió la asesora.
	 * @param SafeContext   $context Conversación minimizada hasta ese mensaje.
	 * @param Intent|null   $intent Intención que resolvió el turno.
	 * @param AutonomyLevel $level Nivel de autonomía de esa intención.
	 * @param string        $advisor_text Lo que respondió la asesora. Solo se mide; no se guarda.
	 * @param bool          $advisor_derived Si la asesora derivó la conversación a otra persona.
	 * @return array{state:string,reason:string}
	 */
	public function run( string $thread, string $advisor_ref, #[SensitiveParameter] string $text, #[SensitiveParameter] SafeContext $context, ?Intent $intent, AutonomyLevel $level, #[SensitiveParameter] string $advisor_text, bool $advisor_derived ): array {
		if ( ! $this->is_enabled() ) {
			return $this->outcome( 'off' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9-]{1,36}$/D', $thread ) || ! preg_match( '/^[A-Za-z0-9_.:-]{1,64}$/D', $advisor_ref ) ) {
			return $this->outcome( 'invalid' );
		}
		$now    = $this->clock->now();
		$period = $this->budget->period( $now );
		try {
			if ( ! $this->store->claim( $thread, $advisor_ref, $period, $now->getTimestamp() ) ) {
				return $this->outcome( 'duplicate' );
			}
		} catch ( Throwable $error ) {
			return $this->outcome( 'failed', 'store_unavailable' );
		}
		$metrics = array(
			'intent' => null === $intent ? '' : $intent->value,
			'level'  => $level->value,
		);
		try {
			if ( AutonomyLevel::Drafted !== $level && AutonomyLevel::Suggest !== $level ) {
				return $this->close(
					$thread,
					$advisor_ref,
					$metrics + array(
						'state'  => 'skipped',
						'reason' => 'level_template',
					)
				);
			}
			$this->base            = $this->store->spent( $period );
			$this->settled         = 0;
			$this->open            = array();
			$this->active          = true;
			$result                = ( $this->compose )( $this, 'shadow:' . $thread, 'shadow-' . $advisor_ref, $text, $context, $level, $intent );
			$this->active          = false;
			$metrics              += $this->compare( $result, $advisor_text, $advisor_derived );
			$metrics['cost_micro'] = $this->settled + array_sum( $this->open );
			return $this->close( $thread, $advisor_ref, $metrics );
		} catch ( Throwable $error ) {
			$this->active = false;
			return $this->close(
				$thread,
				$advisor_ref,
				$metrics + array(
					'state'      => 'failed',
					'reason'     => 'shadow_error',
					'cost_micro' => $this->settled + array_sum( $this->open ),
				)
			);
		}
	}

	/**
	 * Reserva de menor prioridad: respeta el tope propio de la sombra y deja libre `$real_floor` del tope diario global.
	 *
	 * @param string $thread Hilo de sombra.
	 * @param string $request Intento.
	 * @param string $period Periodo.
	 * @param int    $amount Reserva.
	 * @param int    $daily Tope diario global.
	 * @param int    $limit Tope por conversación.
	 * @param int    $failures Fallos inciertos que suspenden el día.
	 */
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		if ( ! $this->active || $this->daily_cap < 1 || $this->thread_cap < 1 || $amount < 1 ) {
			return false;
		}
		if ( $amount > $this->daily_cap - $this->base - $this->settled - array_sum( $this->open ) ) {
			return false;
		}
		if ( ! $this->usage->reserve( $thread, $request, $period, $amount, $daily - max( 0, $this->real_floor ), min( $limit, $this->thread_cap ), $failures ) ) {
			return false;
		}
		$this->open[ $request ] = $amount;
		return true;
	}

	/**
	 * Concilia sin marcar nunca el intento como incierto: un fallo o un costo desconocido cobran la reserva completa.
	 *
	 * @param string   $thread Hilo de sombra.
	 * @param string   $request Intento.
	 * @param int|null $cost Costo conocido o nulo.
	 * @param int|null $input Tokens de entrada.
	 * @param int|null $output Tokens de salida.
	 * @param int      $latency Milisegundos.
	 * @param string   $model Modelo.
	 * @param string   $version Versión del contrato.
	 * @param bool     $failed Fallo del proveedor o consumo no informado.
	 */
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$held   = $this->open[ $request ] ?? 0;
		$charge = $failed || null === $cost ? $held : min( $cost, $held );
		$this->usage->settle( $thread, $request, $charge, $failed ? null : $input, $failed ? null : $output, $latency, $model, $version, false );
		unset( $this->open[ $request ] );
		$this->settled += $charge;
	}

	/**
	 * Lee el interruptor: apagado ante cualquier cosa que no sea `true`, y también si falla.
	 */
	private function is_enabled(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Cierra la fila y devuelve el estado.
	 *
	 * @param string              $thread Hilo.
	 * @param string              $ref Respuesta de la asesora.
	 * @param array<string,mixed> $metrics Métricas con `state` y `reason`.
	 * @return array{state:string,reason:string}
	 */
	private function close( string $thread, string $ref, array $metrics ): array {
		$state  = (string) $metrics['state'];
		$reason = (string) ( $metrics['reason'] ?? '' );
		try {
			$this->store->finish( $thread, $ref, $metrics );
		} catch ( Throwable $error ) {
			return $this->outcome( 'failed', 'store_unavailable' );
		}
		return $this->outcome( $state, $reason );
	}

	/**
	 * Forma del resultado.
	 *
	 * @param string $state Estado.
	 * @param string $reason Motivo estable.
	 * @return array{state:string,reason:string}
	 */
	private function outcome( string $state, string $reason = '' ): array {
		return array(
			'state'  => $state,
			'reason' => $reason,
		);
	}

	/**
	 * Compara lo que redactó el asistente con lo que escribió la asesora.
	 *
	 * @param array<string,mixed> $result Resultado de `ComposeReply`.
	 * @param string              $advisor Texto de la asesora.
	 * @param bool                $advisor_derived Si la asesora derivó.
	 * @return array<string,mixed> Métricas, con `state` y `reason`.
	 */
	private function compare( array $result, string $advisor, bool $advisor_derived ): array {
		$status = is_string( $result['status'] ?? null ) ? $result['status'] : '';
		$reason = is_string( $result['reason'] ?? null ) && 1 === preg_match( '/^[a-z_]{1,32}$/D', $result['reason'] ) ? $result['reason'] : '';
		if ( 'handoff' === $status && 'budget' === $reason ) {
			return array(
				'state'  => 'budget',
				'reason' => 'budget',
				'status' => 'handoff',
			);
		}
		if ( 'handoff' === $status && in_array( $reason, self::FAILURE_REASONS, true ) ) {
			return array(
				'state'  => 'failed',
				'reason' => $reason,
				'status' => 'handoff',
			);
		}
		if ( 'skip' === $status || ! in_array( $status, array( 'reply', 'suggest', 'handoff' ), true ) ) {
			return array(
				'state'  => 'skipped',
				'reason' => '' === $reason ? 'no_result' : $reason,
				'status' => 'skip' === $status ? 'skip' : '',
			);
		}
		$derived = 'handoff' === $status;
		$own     = $derived || ! is_string( $result['text'] ?? null ) ? '' : $result['text'];
		$a_act   = $derived ? 'handoff' : self::act( $own );
		$b_act   = $advisor_derived ? 'handoff' : self::act( $advisor );
		return array(
			'state'             => 'done',
			'status'            => $status,
			'reason'            => $reason,
			'violations'        => self::codes( $result['violations'] ?? array(), 120 ),
			'tools'             => self::codes( $result['tools'] ?? array(), 64 ),
			'assistant_act'     => $a_act,
			'advisor_act'       => $b_act,
			'act_match'         => $a_act === $b_act ? 1 : 0,
			'assistant_derived' => $derived ? 1 : 0,
			'advisor_derived'   => $advisor_derived ? 1 : 0,
			'derived_match'     => $derived === $advisor_derived ? 1 : 0,
			'price_match'       => self::overlap( self::prices( $own ), self::prices( $advisor ) ),
			'product_match'     => $this->products( $own, $advisor ),
			'assistant_len'     => mb_strlen( $own, 'UTF-8' ),
			'advisor_len'       => mb_strlen( $advisor, 'UTF-8' ),
		);
	}

	/**
	 * Acto dominante de una respuesta: precio, pregunta o información.
	 *
	 * @param string $text Respuesta.
	 */
	private static function act( string $text ): string {
		if ( array() !== self::prices( $text ) ) {
			return 'price';
		}
		return 1 === preg_match( '/[?¿]/u', $text ) ? 'ask' : 'info';
	}

	/**
	 * Importes en pesos que escribe un texto, sin repetir y en orden.
	 *
	 * @param string $text Texto.
	 * @return list<int>
	 */
	private static function prices( string $text ): array {
		preg_match_all( '/\$\s*(\d{1,3}(?:[.,]\d{3})+|\d+)/u', $text, $found );
		$out = array();
		foreach ( $found[1] as $amount ) {
			$out[ (int) preg_replace( '/\D/', '', $amount ) ] = true;
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * Productos que nombran los dos textos.
	 *
	 * @param string $own Texto del asistente.
	 * @param string $advisor Texto de la asesora.
	 */
	private function products( string $own, string $advisor ): string {
		if ( null === $this->mentions ) {
			return 'unknown';
		}
		$a = array_values( array_unique( array_map( 'strval', ( $this->mentions )( $own ) ) ) );
		$b = array_values( array_unique( array_map( 'strval', ( $this->mentions )( $advisor ) ) ) );
		sort( $a );
		sort( $b );
		return self::overlap( $a, $b );
	}

	/**
	 * Relación entre lo que cita cada lado: `none`, `same`, `different`, `assistant_only` o `advisor_only`.
	 *
	 * @param array<int,int|string> $assistant Lo que cita el asistente, ordenado.
	 * @param array<int,int|string> $advisor Lo que cita la asesora, ordenado.
	 */
	private static function overlap( array $assistant, array $advisor ): string {
		if ( array() === $assistant && array() === $advisor ) {
			return 'none';
		}
		if ( array() === $advisor ) {
			return 'assistant_only';
		}
		if ( array() === $assistant ) {
			return 'advisor_only';
		}
		return $assistant === $advisor ? 'same' : 'different';
	}

	/**
	 * Códigos estables separados por coma, descartando lo que no tenga esa forma.
	 *
	 * @param mixed $values Lista de códigos.
	 * @param int   $max Largo máximo.
	 */
	private static function codes( mixed $values, int $max ): string {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_string( $value ) && 1 === preg_match( '/^[a-z0-9_]{1,24}$/D', $value ) ) {
				$out[] = $value;
			}
		}
		return substr( implode( ',', $out ), 0, $max );
	}
}

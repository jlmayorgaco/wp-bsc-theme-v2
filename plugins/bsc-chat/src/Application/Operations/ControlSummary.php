<?php
/**
 * Resumen del centro de control: canales, atención, gasto y alertas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\OperationsStore;
use Closure;
use Throwable;

/**
 * Proyecta únicamente cifras y códigos de causa. No incluye mensajes, direcciones,
 * identificadores de clientas ni configuración de proveedores: el panel traduce
 * cada código a su texto.
 */
final readonly class ControlSummary {
	/** Demora de cola, en segundos, desde la cual se avisa. */
	public const LAG_LIMIT = 300;

	/** Porcentaje del tope diario desde el cual se avisa. */
	public const BUDGET_WARNING = 80;

	private const MODES = array( 'simulation', 'supervised', 'auto' );

	/**
	 * Recibe el estado operativo y dos lecturas opcionales.
	 *
	 * `$queue` y `$spend` reciben cuenta y equipo. Devuelven `null` cuando la fuente
	 * no tiene datos; si lanzan, el resumen lo declara como «sin datos» con su alerta.
	 *
	 * @param OperationsStore $store Estado persistente por canal.
	 * @param Closure         $queue Atención: array{waiting:int,oldest_seconds:int|null,with_agent:int}|null.
	 * @param Closure         $spend Gasto de IA del día: array{spent_micro:int,cap_micro:int,period?:string}|null.
	 * @param Closure|null    $limits Admisión del día (IA32): list<array{channel,bag,reason,scope,turns,amount}>. Sin ella no hay alerta ni desglose.
	 * @param Closure|null    $payments Pagos por revisar (PAGO01): () => int|null. Devuelve null a quien no puede verlos (sin `bsc_chat_configure` ni supervisión); entonces no hay cifra ni alerta.
	 */
	public function __construct( private OperationsStore $store, private Closure $queue, private Closure $spend, private ?Closure $limits = null, private ?Closure $payments = null ) {}

	/**
	 * Arma el resumen autorizado del equipo.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param array  $channels Canales configurados.
	 * @phpstan-param list<string> $channels
	 * @param string $mode Modo de atención del módulo.
	 * @param bool   $can_pause Si la persona puede pausar (permiso de configuración).
	 * @return array{mode:string,degraded:bool,channels:list<array<string,mixed>>,attention:array<string,int|null>|null,spend:array<string,int|string|null>|null,alerts:list<array<string,string|null>>,can_pause:bool,limits?:array<string,mixed>,payments_review?:int}
	 * @throws OperationRejected Si el ámbito, un canal o el modo no son válidos.
	 */
	public function summarize( int $account, int $team, array $channels, string $mode, bool $can_pause ): array {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$items  = array();
		$alerts = array();
		foreach ( array_values( array_unique( $channels ) ) as $channel ) {
			HealthQueries::validate( $account, $team, $channel );
			if ( 'web' === $channel ) {
				$web = $this->web( $account, $team );
				$items[] = $web;
				if ( ( $web['uncertain_jobs'] ?? 0 ) > 0 ) {
					$alerts[] = self::alert( 'delivery_uncertain', 'critical', 'web', null );
				}
				continue;
			}
			$state   = $this->store->state( $account, $team, $channel );
			$metrics = $this->store->metrics( $account, $team, $channel );
			$connected = $metrics['connected'];
			$items[]   = array(
				'channel'           => $channel,
				'state'             => ! $connected ? 'down' : ( $state['paused'] ? 'paused' : 'active' ),
				'connected'         => $connected,
				'inbound'           => $metrics['inbound'],
				'outbound'          => ! $state['paused'] && $connected,
				'paused'            => $state['paused'],
				'version'           => $state['version'],
				'checked_at'        => $metrics['checked_at'],
				'queue_lag_seconds' => $metrics['queue_lag_seconds'],
				'failed_jobs'       => $metrics['failed_jobs'],
				'retries'           => $metrics['retries'] ?? null,
				'uncertain_jobs'    => $metrics['uncertain_jobs'] ?? null,
				'last_execution'    => $metrics['last_execution'] ?? null,
				'max_elapsed_s'     => $metrics['max_elapsed_s'] ?? null,
			);
			if ( ! $connected ) {
				$alerts[] = self::alert( 'channel_down', 'critical', $channel, 'channels' );
			} elseif ( ! $metrics['inbound'] ) {
				$alerts[] = self::alert( 'inbound_down', 'critical', $channel, 'channels' );
			}
			if ( $metrics['queue_lag_seconds'] > self::LAG_LIMIT ) {
				$alerts[] = self::alert( 'queue_lagging', 'warning', $channel, 'inbox' );
			}
			if ( ( $metrics['uncertain_jobs'] ?? 0 ) > 0 ) {
				$alerts[] = self::alert( 'delivery_uncertain', 'critical', $channel, null );
			}
			if ( $metrics['failed_jobs'] > ( $metrics['uncertain_jobs'] ?? 0 ) ) {
				$alerts[] = self::alert( 'failed_jobs', 'warning', $channel, 'inbox' );
			}
			if ( $metrics['review'] ) {
				$alerts[] = self::alert( 'review_pending', 'warning', $channel, 'channels' );
			}
		}
		$attention = $this->attention( $account, $team );
		if ( null === $attention ) {
			$alerts[] = self::alert( 'attention_unavailable', 'warning', null, null );
		}
		$spend = $this->spend( $account, $team );
		if ( null === $spend ) {
			$alerts[] = self::alert( 'spend_unavailable', 'warning', null, null );
		} elseif ( null !== $spend['percent'] && $spend['percent'] >= 100 ) {
			$alerts[] = self::alert( 'budget_exhausted', 'critical', null, 'assistant' );
		} elseif ( null !== $spend['percent'] && $spend['percent'] >= self::BUDGET_WARNING ) {
			$alerts[] = self::alert( 'budget_near', 'warning', null, 'assistant' );
		}
		// IA32: un tope de gasto de la cuenta, de una bolsa o global alerta aunque ningún hilo esté en espera.
		$rows    = $this->limit_rows();
		$reached = array();
		foreach ( $rows as $row ) {
			if ( in_array( $row['reason'], array( 'daily', 'monthly' ), true ) && in_array( $row['scope'], array( 'global', 'web_anon', 'identified', 'account' ), true ) ) {
				$reached[ $row['scope'] . ':' . $row['reason'] ] = array(
					'scope'  => $row['scope'],
					'reason' => $row['reason'],
				);
			}
		}
		if ( array() !== $reached ) {
			$alerts[] = self::alert( 'ai_limit_reached', isset( $reached['global:daily'] ) || isset( $reached['global:monthly'] ) ? 'critical' : 'warning', null, 'assistant' );
		}
		// PAGO01: pagos que la conciliación retuvo (importe distinto, sin prueba, conflicto o devolución retenida). Solo con permiso.
		$review = $this->payments_review();
		if ( null !== $review && $review > 0 ) {
			$alerts[] = self::alert( 'payments_review', 'warning', null, null );
		}
		$degraded = array() !== array_filter( $alerts, static fn( array $a ): bool => in_array( $a['code'], array( 'channel_down', 'inbound_down', 'queue_lagging', 'budget_exhausted' ), true ) );
		$out = array(
			'mode'      => $mode,
			'degraded'  => $degraded,
			'channels'  => $items,
			'attention' => $attention,
			'spend'     => $spend,
			'alerts'    => $alerts,
			'can_pause' => $can_pause,
		);
		if ( null !== $review ) {
			$out['payments_review'] = $review;
		}
		// El desglose por canal, motivo y bolsa solo lo ve quien administra (la misma capacidad que pausa).
		if ( $can_pause && null !== $this->limits ) {
			$out['limits'] = array(
				'reached'   => array_values( $reached ),
				'breakdown' => $rows,
			);
		}
		return $out;
	}

	/**
	 * Pagos por revisar, o nulo si no hay fuente, no hay permiso o la lectura falla (sin cifra ni alerta, nunca un cero falso).
	 */
	private function payments_review(): ?int {
		if ( null === $this->payments ) {
			return null;
		}
		try {
			$count = ( $this->payments )();
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $count ) && $count >= 0 ? $count : null;
	}

	/**
	 * Filas de admisión del día (IA32), o vacío si la fuente no responde o no está conectada.
	 *
	 * @return list<array{channel:string,bag:string,reason:string,scope:string,turns:int,amount:int}>
	 */
	private function limit_rows(): array {
		if ( null === $this->limits ) {
			return array();
		}
		try {
			$rows = ( $this->limits )();
		} catch ( Throwable ) {
			return array();
		}
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && is_string( $row['channel'] ?? null ) && is_string( $row['bag'] ?? null ) && is_string( $row['reason'] ?? null ) && is_string( $row['scope'] ?? null ) && is_int( $row['turns'] ?? null ) && is_int( $row['amount'] ?? null ) ) {
				$out[] = array(
					'channel' => $row['channel'],
					'bag'     => $row['bag'],
					'reason'  => $row['reason'],
					'scope'   => $row['scope'],
					'turns'   => $row['turns'],
					'amount'  => $row['amount'],
				);
			}
		}
		return $out;
	}

	/**
	 * Estado de la pausa web. Si no se puede leer queda «desconocido»: `paused` nulo y versión 0, sin ofrecer reanudar.
	 * El servidor trata ese estado como pausado para el bot (ver `Module::web_bot_paused`); la persona sigue respondiendo.
	 *
	 * @param int $account Cuenta autorizada.
	 * @param int $team Equipo autorizado.
	 * @return array<string,mixed>
	 */
	private function web( int $account, int $team ): array {
		try {
			$state = $this->store->state( $account, $team, 'web' );
		} catch ( Throwable ) {
			return array(
				'channel'           => 'web',
				'state'             => 'unknown',
				'connected'         => true,
				'inbound'           => true,
				'outbound'          => false,
				'paused'            => null,
				'version'           => 0,
				'checked_at'        => null,
				'queue_lag_seconds' => 0,
				'failed_jobs'       => 0,
			);
		}
		try {
			$metrics = $this->store->metrics( $account, $team, 'web' );
		} catch ( Throwable ) {
			$metrics = array();
		}
		return array(
			'channel'           => 'web',
			'state'             => $state['paused'] ? 'paused' : 'active',
			'connected'         => true,
			'inbound'           => true,
			'outbound'          => ! $state['paused'],
			'paused'            => $state['paused'],
			'version'           => $state['version'],
			'checked_at'        => $state['checked_at'],
			'queue_lag_seconds' => $metrics['queue_lag_seconds'] ?? null,
			'failed_jobs'       => $metrics['failed_jobs'] ?? null,
			'retries'           => $metrics['retries'] ?? null,
			'uncertain_jobs'    => $metrics['uncertain_jobs'] ?? null,
			'last_execution'    => $metrics['last_execution'] ?? null,
			'max_elapsed_s'     => $metrics['max_elapsed_s'] ?? null,
		);
	}

	/**
	 * Atención en espera, o nulo si la fuente no responde.
	 *
	 * @param int $account Cuenta autorizada.
	 * @param int $team Equipo autorizado.
	 * @return array{waiting:int,oldest_seconds:int|null,with_agent:int}|null
	 */
	private function attention( int $account, int $team ): ?array {
		try {
			$data = ( $this->queue )( $account, $team );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_array( $data ) || ! is_int( $data['waiting'] ?? null ) || ! is_int( $data['with_agent'] ?? null ) || $data['waiting'] < 0 || $data['with_agent'] < 0 ) {
			return null;
		}
		$oldest = $data['oldest_seconds'] ?? null;
		if ( null !== $oldest && ( ! is_int( $oldest ) || $oldest < 0 ) ) {
			return null;
		}
		return array(
			'waiting'        => $data['waiting'],
			'oldest_seconds' => 0 === $data['waiting'] ? null : $oldest,
			'with_agent'     => $data['with_agent'],
		);
	}

	/**
	 * Gasto de IA frente al tope, o nulo si falta el dato.
	 *
	 * @param int $account Cuenta autorizada.
	 * @param int $team Equipo autorizado.
	 * @return array{spent_micro:int,cap_micro:int,percent:int|null,period:string|null}|null
	 */
	private function spend( int $account, int $team ): ?array {
		try {
			$data = ( $this->spend )( $account, $team );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! is_array( $data ) || ! is_int( $data['spent_micro'] ?? null ) || ! is_int( $data['cap_micro'] ?? null ) || $data['spent_micro'] < 0 || $data['cap_micro'] < 0 ) {
			return null;
		}
		$period = $data['period'] ?? null;
		return array(
			'spent_micro' => $data['spent_micro'],
			'cap_micro'   => $data['cap_micro'],
			'percent'     => self::percent( $data['spent_micro'], $data['cap_micro'] ),
			'period'      => is_string( $period ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $period ) ? $period : null,
		);
	}

	/**
	 * Porcentaje entero del tope sin desbordar PHP_INT_MAX; se acota en 999.
	 *
	 * @param int $spent Gasto en microdólares.
	 * @param int $cap Tope en microdólares.
	 */
	private static function percent( int $spent, int $cap ): ?int {
		if ( $cap <= 0 ) {
			return null;
		}
		if ( intdiv( $spent, $cap ) >= 10 ) {
			return 999;
		}
		// Con topes enormes se reduce la escala: aquí el gasto es menor que diez veces el tope.
		if ( $cap > intdiv( PHP_INT_MAX, 1000 ) ) {
			$spent = intdiv( $spent, 1000 );
			$cap   = intdiv( $cap, 1000 );
		}
		return intdiv( $spent * 100, $cap );
	}

	/**
	 * Alerta con código de causa, gravedad y destino donde se resuelve.
	 *
	 * @param string      $code Causa.
	 * @param string      $severity Gravedad.
	 * @param string|null $channel Canal afectado.
	 * @param string|null $target Pantalla donde se resuelve.
	 * @return array{code:string,severity:string,channel:string|null,target:string|null}
	 */
	private static function alert( string $code, string $severity, ?string $channel, ?string $target ): array {
		return array(
			'code'     => $code,
			'severity' => $severity,
			'channel'  => $channel,
			'target'   => $target,
		);
	}
}

<?php
/**
 * Reservas de IA sobre el registro de eventos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\UsageStore as UsageStorePort;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Serializa el presupuesto mediante un bloqueo de sesión retenido hasta el commit. */
final readonly class UsageStore implements UsageStorePort {
	/**
	 * Registro de eventos del sitio.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Vincula la reserva y la conciliación a la misma conexión.
	 *
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Unidad de trabajo.
	 * @param Encryption $crypto Cifrado y huellas.
	 * @throws InvalidArgumentException Si la conexión o el prefijo no son válidos.
	 */
	public function __construct( private wpdb $db, private UnitOfWork $work, private Encryption $crypto ) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix ) || strlen( $db->prefix . 'bsc_chat_events' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_usage_connection' );
		}
		$this->table = $db->prefix . 'bsc_chat_events';
	}

	/**
	 * Reserva global y por conversación. La fecha lógica se guarda en occurred_at.
	 *
	 * @param string $thread Conversación interna.
	 * @param string $request Turno estable.
	 * @param string $period Fecha local del negocio.
	 * @param int    $amount Reserva máxima.
	 * @param int    $daily Límite global.
	 * @param int    $limit Límite por conversación.
	 * @param int    $failures Umbral de pausa.
	 * @throws RuntimeException Si falla la persistencia.
	 */
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $period ) || $amount <= 0 || $daily <= 0 || $limit <= 0 || $failures <= 0 ) {
			return false;
		}
		$key         = $this->key( $thread, $request );
		$thread_hash = hash( 'sha256', $thread );
		return $this->work->run(
			function () use ( $key, $thread_hash, $period, $amount, $daily, $limit, $failures ): bool {
				// Un bloqueo común cubre también reintentos que cruzan medianoche.
				$this->work->lock( 'ai_usage' );
				if ( null !== $this->find( $key ) ) {
					return false;
				}
				// El bloqueo ai_usage serializa reservas y conciliaciones. La lectura
				// diaria no debe bloquear los eventos de mensajería ajenos al gasto.
				$rows = $this->db->get_results(
					$this->db->prepare( "SELECT HEX(dedupe_key) AS k,payload_cipher,state FROM `{$this->table}` WHERE kind='ai.usage' AND occurred_at=%s", $period . ' 00:00:00' ),
					ARRAY_A
				);
				if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
					throw new RuntimeException( 'usage_read_failed' );
				}
				$total        = 0;
				$thread_total = 0;
				$uncertain    = 0;
				foreach ( $rows as $row ) {
					$data   = $this->decode( strtolower( $row['k'] ), $row['payload_cipher'] );
					$total += $data['charge'];
					if ( $thread_hash === $data['thread'] ) {
						$thread_total += $data['charge'];
					}
					if ( 'uncertain' === $row['state'] ) {
						++$uncertain;
					}
				}
				if ( $uncertain >= $failures || $amount > $daily - $total || $amount > $limit - $thread_total ) {
					return false;
				}
				$data       = array(
					'thread' => $thread_hash,
					'charge' => $amount,
				);
				$cipher     = $this->encode( $key, $data );
				$hex        = bin2hex( random_bytes( 16 ) );
				$id         = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
				$connection = $this->work->connection_id();
				$sql        = $this->db->prepare(
					"INSERT INTO `{$this->table}` (id,dedupe_key,kind,payload_cipher,state,received_at,occurred_at) SELECT %s,UNHEX(%s),'ai.usage',UNHEX(%s),'reserved',UTC_TIMESTAMP(6),%s WHERE CONNECTION_ID() = {$connection}",
					$id,
					$key,
					bin2hex( $cipher ),
					$period . ' 00:00:00'
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'usage_reserve_failed' );
				}
				return true;
			}
		);
	}

	/**
	 * Guarda únicamente métricas y conserva la reserva si el costo es incierto.
	 *
	 * @param string   $thread Conversación interna.
	 * @param string   $request Turno estable.
	 * @param int|null $cost Costo comprobado.
	 * @param int|null $input Tokens de entrada.
	 * @param int|null $output Tokens de salida.
	 * @param int      $latency Duración en milisegundos.
	 * @param string   $model Modelo configurado.
	 * @param string   $version Versión del contrato.
	 * @param bool     $failed Fallo de clasificación.
	 * @throws InvalidArgumentException Si las métricas son inválidas.
	 */
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		if ( ( null !== $cost && $cost < 0 ) || ( null !== $input && $input < 0 ) || ( null !== $output && $output < 0 )
			|| $latency < 0 || ! preg_match( '/^[a-zA-Z0-9_.-]{1,64}$/D', $model ) || ! preg_match( '/^[a-zA-Z0-9_.-]{1,64}$/D', $version ) ) {
			throw new InvalidArgumentException( 'invalid_usage_metrics' );
		}
		$key = $this->key( $thread, $request );
		$this->work->run(
			function () use ( $key, $cost, $input, $output, $latency, $model, $version, $failed ): void {
				$this->work->lock( 'ai_usage' );
				$row = $this->find( $key );
				if ( null === $row || 'reserved' !== $row['state'] ) {
					throw new RuntimeException( 'usage_not_reserved' );
				}
				$data               = $this->decode( $key, $row['payload_cipher'] );
				$over               = null !== $cost && $cost > $data['charge'];
				$data['charge']     = $failed ? $data['charge'] : ( $cost ?? $data['charge'] );
				$data['input']      = $input;
				$data['output']     = $output;
				$data['latency_ms'] = $latency;
				$data['model']      = $model;
				$data['version']    = $version;
				$state              = $failed || $over ? 'uncertain' : 'settled';
				$cipher             = $this->encode( $key, $data );
				$connection         = $this->work->connection_id();
				$sql                = $this->db->prepare(
					"UPDATE `{$this->table}` SET payload_cipher=UNHEX(%s),state=%s WHERE dedupe_key=UNHEX(%s) AND state='reserved' AND CONNECTION_ID() = {$connection}",
					bin2hex( $cipher ),
					$state,
					$key
				);
				if ( 1 !== $this->db->query( $sql ) ) {
					throw new RuntimeException( 'usage_settle_failed' );
				}
			}
		);
	}

	/**
	 * Admisión atómica: cuota de turnos, enfriamiento y reserva de gasto en todos los ámbitos, o ninguna.
	 *
	 * Todo ocurre bajo un solo bloqueo (`ai_quota`) y una transacción: dos solicitudes simultáneas al límite no pueden
	 * reservar ambas. La operación se registra por ID, de modo que repetir el mismo evento no vuelve a gastar. Solo
	 * se guardan contadores y causas, nunca texto, IP ni identificadores en claro.
	 *
	 * @param array<string,mixed> $q Solicitud armada por `Admission`.
	 * @return array{ok:bool,reason:string,scope:string,signal:bool}
	 * @throws InvalidArgumentException Si la solicitud no es válida.
	 * @throws RuntimeException Si falla la persistencia.
	 */
	public function admit( array $q ): array {
		if ( ! is_string( $q['op'] ?? null ) || '' === $q['op'] || ! is_array( $q['scopes'] ?? null ) || array() === $q['scopes'] || count( $q['scopes'] ) > 6
			|| ! is_string( $q['day'] ?? null ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $q['day'] ) || ! is_string( $q['month'] ?? null ) || 1 !== preg_match( '/^\d{4}-\d{2}$/D', $q['month'] )
			|| ! is_int( $q['now'] ?? null ) || ! is_int( $q['amount'] ?? null ) || $q['amount'] < 0 || ! is_int( $q['cooldown'] ?? null ) || ! is_int( $q['repeat'] ?? null )
			|| ! is_string( $q['channel'] ?? null ) || ! is_string( $q['bag'] ?? null ) || ! is_string( $q['text'] ?? null ) ) {
			throw new InvalidArgumentException( 'invalid_admission_request' );
		}
		foreach ( $q['scopes'] as $scope ) {
			if ( ! is_array( $scope ) || ! is_string( $scope['scope'] ?? null ) || ! is_string( $scope['key'] ?? null ) || '' === $scope['key']
				|| ! is_int( $scope['window'] ?? null ) || ! is_int( $scope['max'] ?? null ) || ! is_int( $scope['daily'] ?? null ) || ! is_int( $scope['monthly'] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_admission_request' );
			}
		}
		return $this->work->run(
			function () use ( $q ): array {
				$this->work->lock( 'ai_quota' );
				$now    = $q['now'];
				$amount = $q['amount'];
				$pre    = is_string( $q['pre'] ?? null ) ? $q['pre'] : null;
				$op_key = $this->quota_key( 'op', $q['op'] );
				if ( null !== $this->load( $op_key, 'ai.admit' ) ) {
					$this->tally( $q, 'duplicate', 0, '' );
					return array(
						'ok'     => false,
						'reason' => 'duplicate',
						'scope'  => '',
						'signal' => false,
					);
				}
				$rows = array();
				foreach ( $q['scopes'] as $i => $scope ) {
					$dk    = $this->quota_key( 'd', $q['day'] . '|' . $scope['scope'] . '|' . $scope['key'] );
					$mk    = $this->quota_key( 'm', $q['month'] . '|' . $scope['scope'] . '|' . $scope['key'] );
					$d     = $this->load( $dk, 'ai.quota' );
					$m     = $this->load( $mk, 'ai.quota' );
					$start = intdiv( $now, $scope['window'] ) * $scope['window'];
					$day   = ( $d['data'] ?? array() ) + array(
						'w'     => array( $start, 0 ),
						'spent' => 0,
						'cool'  => 0,
						'alert' => 0,
						'last'  => '',
						'reps'  => 0,
						'at'    => 0,
					);
					if ( ( $day['w'][0] ?? 0 ) !== $start ) {
						$day['w'] = array( $start, 0 );
					}
					$rows[ $i ] = array(
						'dk'    => $dk,
						'mk'    => $mk,
						'day'   => $day,
						'dx'    => null !== $d,
						'month' => ( $m['data'] ?? array() ) + array( 'spent' => 0 ),
						'mx'    => null !== $m,
						'dirty' => false,
					);
				}
				$reason = null;
				$hit    = -1;
				$signal = false;
				$budget_only = true === ( $q['budget_only'] ?? false );
				foreach ( $budget_only ? array() : $rows as $i => $row ) {
					if ( $row['day']['cool'] > $now ) {
						$reason = 'cooldown';
						$hit    = $i;
						break;
					}
				}
				if ( null === $reason && null !== $pre ) {
					$reason = $pre;
					$hit    = 0;
					++$rows[0]['day']['w'][1];
					$rows[0]['dirty'] = true;
				}
				// Un mensaje idéntico se tolera dos veces («sí», «sí»): a la tercera dentro de la ventana se descarta y se sigue contando.
				$same = ! $budget_only && '' !== $q['text'] && $rows[0]['day']['last'] === $q['text'] && $now - $rows[0]['day']['at'] < $q['repeat'];
				$reps = $same ? $rows[0]['day']['reps'] + 1 : 0;
				if ( null === $reason && $same && $rows[0]['day']['reps'] >= 1 ) {
					$reason                  = 'repeat';
					$hit                     = 0;
					$rows[0]['day']['reps']  = $reps;
					$rows[0]['day']['at']    = $now;
					$rows[0]['dirty']        = true;
				}
				if ( null === $reason && ! $budget_only ) {
					foreach ( $q['scopes'] as $i => $scope ) {
						if ( $rows[ $i ]['day']['w'][1] + 1 > $scope['max'] ) {
							$reason                       = 'burst';
							$hit                          = $i;
							$rows[ $i ]['day']['cool']    = $now + $q['cooldown'];
							$signal                       = 0 === $rows[ $i ]['day']['alert'];
							$rows[ $i ]['day']['alert']   = 1;
							$rows[ $i ]['dirty']          = true;
							break;
						}
					}
				}
				if ( null === $reason && $amount > 0 ) {
					foreach ( $q['scopes'] as $i => $scope ) {
						$over = $rows[ $i ]['day']['spent'] + $amount > $scope['daily'] ? 'daily' : ( $rows[ $i ]['month']['spent'] + $amount > $scope['monthly'] ? 'monthly' : null );
						if ( null !== $over ) {
							$reason                     = $over;
							$hit                        = $i;
							$signal                     = 0 === $rows[ $i ]['day']['alert'];
							$rows[ $i ]['day']['alert'] = 1;
							$rows[ $i ]['dirty']        = true;
							break;
						}
					}
				}
				$day_at  = $q['day'] . ' 00:00:00';
				if ( null === $reason ) {
					foreach ( $rows as $i => $row ) {
						if ( ! $budget_only ) {
							++$rows[ $i ]['day']['w'][1];
						}
						$rows[ $i ]['day']['spent'] += $amount;
						$rows[ $i ]['month']['spent'] += $amount;
						$rows[ $i ]['dirty']         = true;
					}
					if ( '' !== $q['text'] ) {
						$rows[0]['day']['last'] = $q['text'];
						$rows[0]['day']['reps'] = $reps;
						$rows[0]['day']['at']   = $now;
					}
				}
				foreach ( $rows as $row ) {
					if ( ! $row['dirty'] ) {
						continue;
					}
					$this->put( 'ai.quota', $row['dk'], $row['day'], 'open', $day_at, $row['dx'] );
					if ( null === $reason && $amount > 0 ) {
						$this->put( 'ai.quota', $row['mk'], $row['month'], 'open', $q['month'] . '-01 00:00:00', $row['mx'] );
					}
				}
				if ( null === $reason ) {
					$keys = array();
					foreach ( $rows as $row ) {
						$keys[] = $row['dk'];
						$keys[] = $row['mk'];
					}
					$this->put(
						'ai.admit',
						$op_key,
						array(
							'amount'  => $amount,
							'keys'    => $keys,
							'tally'   => $this->tally( $q, $amount > 0 ? 'model' : 'local', $amount, '' ),
						),
						$amount > 0 ? 'reserved' : 'settled',
						$day_at,
						false
					);
				} else {
					$this->tally( $q, $reason, 0, $hit >= 0 ? $q['scopes'][ $hit ]['scope'] : '' );
				}
				return array(
					'ok'     => null === $reason,
					'reason' => $reason ?? ( $amount > 0 ? 'model' : 'local' ),
					'scope'  => $hit >= 0 ? $q['scopes'][ $hit ]['scope'] : '',
					'signal' => $signal,
				);
			}
		);
	}

	/**
	 * Liquida la admisión de un turno con lo que realmente quedó cobrado en la reserva del modelo.
	 *
	 * Sin llamada al modelo se libera todo el importe; con un costo conocido se ajusta a él; con uno incierto se
	 * conserva la reserva completa y no se permite otra llamada automática de la misma operación.
	 *
	 * @param string $thread Hilo interno.
	 * @param string $request ID de la operación admitida (el del turno).
	 * @throws RuntimeException Si falla la persistencia.
	 */
	public function release_admission( string $thread, string $request ): void {
		// Las filas del turno: la del clasificador (`turno`) y las del redactor (`turno#1` a `turno#4`).
		$usage_keys = array( $this->key( $thread, $request ) );
		for ( $step = 1; $step <= 4; $step++ ) {
			$usage_keys[] = $this->key( $thread, $request . '#' . $step );
		}
		$op_key = $this->quota_key( 'op', $request );
		$this->work->run(
			function () use ( $usage_keys, $op_key ): void {
				$this->work->lock( 'ai_quota' );
				$op = $this->load( $op_key, 'ai.admit' );
				if ( null === $op || 'reserved' !== $op['state'] ) {
					return;
				}
				$list = implode( ',', array_map( static fn( string $key ): string => "UNHEX('" . $key . "')", $usage_keys ) );
				$rows = $this->db->get_results(
					"SELECT HEX(dedupe_key) AS k,payload_cipher,state FROM `{$this->table}` WHERE dedupe_key IN ({$list}) AND kind='ai.usage'",
					ARRAY_A
				);
				if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
					throw new RuntimeException( 'usage_read_failed' );
				}
				$amount = (int) $op['data']['amount'];
				$actual = 0;
				$state  = 'settled';
				foreach ( $rows as $row ) {
					$actual += $this->decode( strtolower( $row['k'] ), $row['payload_cipher'] )['charge'];
					$state   = 'uncertain' === $row['state'] ? 'uncertain' : $state;
				}
				$diff = $actual - $amount;
				if ( 0 !== $diff ) {
					foreach ( $op['data']['keys'] as $key ) {
						$row = $this->load( (string) $key, 'ai.quota' );
						if ( null === $row ) {
							continue;
						}
						$row['data']['spent'] = max( 0, (int) $row['data']['spent'] + $diff );
						$this->put( 'ai.quota', (string) $key, $row['data'], $row['state'], $row['at'], true );
					}
					$tally = $this->load( (string) $op['data']['tally'], 'ai.tally' );
					if ( null !== $tally ) {
						$tally['data']['amount'] = max( 0, (int) $tally['data']['amount'] + $diff );
						$this->put( 'ai.tally', (string) $op['data']['tally'], $tally['data'], $tally['state'], $tally['at'], true );
					}
				}
				$op['data']['amount'] = $actual;
				$this->put( 'ai.admit', $op_key, $op['data'], $state, $op['at'], true );
			}
		);
	}

	/**
	 * Resumen del día por canal, bolsa y motivo: cuántos turnos y cuánto gasto reservado o conciliado.
	 *
	 * @param string $day Fecha del negocio (`Y-m-d`).
	 * @return list<array{channel:string,bag:string,reason:string,scope:string,turns:int,amount:int}>
	 * @throws InvalidArgumentException Si la fecha no es válida.
	 * @throws RuntimeException Si falla la lectura.
	 */
	public function summary( string $day ): array {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $day ) ) {
			throw new InvalidArgumentException( 'invalid_summary_day' );
		}
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT HEX(dedupe_key) AS k,payload_cipher FROM `{$this->table}` WHERE kind='ai.tally' AND occurred_at=%s", $day . ' 00:00:00' ),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'usage_read_failed' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$data = json_decode( $this->crypto->decrypt( $row['payload_cipher'], 'ai_quota:' . strtolower( $row['k'] ) ), true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data ) || ! is_string( $data['channel'] ?? null ) || ! is_string( $data['bag'] ?? null ) || ! is_string( $data['reason'] ?? null ) ) {
				throw new RuntimeException( 'invalid_usage_record' );
			}
			$out[] = array(
				'channel' => $data['channel'],
				'bag'     => $data['bag'],
				'reason'  => $data['reason'],
				'scope'   => is_string( $data['scope'] ?? null ) ? $data['scope'] : '',
				'turns'   => (int) ( $data['n'] ?? 0 ),
				'amount'  => (int) ( $data['amount'] ?? 0 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['channel'], $a['bag'], $a['reason'], $a['scope'] ) <=> array( $b['channel'], $b['bag'], $b['reason'], $b['scope'] ) );
		return $out;
	}

	/**
	 * Borra, por lotes acotados, los contadores de admisión vencidos. No toca la reserva de uso del modelo (`ai.usage`).
	 *
	 * @param string $now Instante UTC (`Y-m-d H:i:s`) del reloj.
	 * @param int    $limit Máximo de filas por llamada (1 a 5000).
	 * @return int Filas borradas.
	 * @throws InvalidArgumentException Si el instante o el límite no son válidos.
	 * @throws RuntimeException Si falla el borrado.
	 */
	public function purge( string $now, int $limit = 500 ): int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $now ) || $limit < 1 || $limit > 5000 ) {
			throw new InvalidArgumentException( 'invalid_purge' );
		}
		$deleted = $this->db->query(
			$this->db->prepare( "DELETE FROM `{$this->table}` WHERE kind IN ('ai.quota','ai.tally','ai.admit') AND expires_at IS NOT NULL AND expires_at <= %s LIMIT {$limit}", $now )
		);
		if ( false === $deleted || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'usage_purge_failed' );
		}
		return (int) $deleted;
	}

	/**
	 * Suma una decisión al resumen del día y devuelve la clave del contador.
	 *
	 * @param array<string,mixed> $q Solicitud de admisión.
	 * @param string              $reason Causa o `model`/`local`.
	 * @param int                 $amount Importe reservado.
	 * @param string              $scope Ámbito que alcanzó el límite, o vacío.
	 */
	private function tally( array $q, string $reason, int $amount, string $scope ): string {
		$key = $this->quota_key( 't', $q['day'] . '|' . $q['channel'] . '|' . $q['bag'] . '|' . $reason . '|' . $scope );
		$row = $this->load( $key, 'ai.tally' );
		$at  = $q['day'] . ' 00:00:00';
		$this->put(
			'ai.tally',
			$key,
			array(
				'channel' => $q['channel'],
				'bag'     => $q['bag'],
				'reason'  => $reason,
				'scope'   => $scope,
				'n'       => (int) ( $row['data']['n'] ?? 0 ) + 1,
				'amount'  => (int) ( $row['data']['amount'] ?? 0 ) + $amount,
			),
			'open',
			$at,
			null !== $row
		);
		return $key;
	}

	/**
	 * Huella de un contador, separada por tipo para que ninguna clave pise a otra.
	 *
	 * @param string $kind Tipo de contador.
	 * @param string $value Valor que lo identifica.
	 */
	private function quota_key( string $kind, string $value ): string {
		return bin2hex( $this->crypto->fingerprint( $value, 'ai_quota:' . $kind ) );
	}

	/** Importes comprometidos, incluidas las reservas pendientes de conciliación. */
	public function global_usage( string $day, string $month ): array {
		$result = array();
		foreach ( array( 'd' => $day, 'm' => $month ) as $kind => $period ) {
			$row   = $this->load( $this->quota_key( $kind, $period . '|global|all' ), 'ai.quota', false );
			$spent = null === $row ? 0 : ( $row['data']['spent'] ?? null );
			if ( ! is_int( $spent ) || $spent < 0 ) {
				throw new RuntimeException( 'invalid_usage_record' );
			}
			$result[ $kind ] = $spent;
		}
		return array( 'today' => $result['d'], 'month' => $result['m'] );
	}

	/**
	 * Lee una fila de contador y la bloquea para actualizaciones.
	 *
	 * @param string $key Huella hexadecimal.
	 * @param string $kind Tipo de evento.
	 * @param bool   $lock Bloqueo para escritura.
	 * @return array{data:array<string,mixed>,state:string,at:string}|null
	 * @throws RuntimeException Si falla la lectura o el contenido no es válido.
	 */
	private function load( string $key, string $kind, bool $lock = true ): ?array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT payload_cipher,state,CAST(occurred_at AS CHAR) AS at FROM `{$this->table}` WHERE dedupe_key=UNHEX(%s) AND kind=%s" . ( $lock ? ' FOR UPDATE' : '' ), $key, $kind ),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'usage_read_failed' );
		}
		if ( ! isset( $rows[0] ) ) {
			return null;
		}
		$data = json_decode( $this->crypto->decrypt( $rows[0]['payload_cipher'], 'ai_quota:' . $key ), true, 8, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) ) {
			throw new RuntimeException( 'invalid_usage_record' );
		}
		return array(
			'data'  => $data,
			'state' => (string) $rows[0]['state'],
			'at'    => (string) $rows[0]['at'],
		);
	}

	/**
	 * Inserta o actualiza una fila de contador dentro de la transacción.
	 *
	 * @param string              $kind Tipo de evento.
	 * @param string              $key Huella hexadecimal.
	 * @param array<string,mixed> $data Contadores sin texto ni identificadores en claro.
	 * @param string              $state Estado.
	 * @param string              $at Fecha lógica.
	 * @param bool                $exists Si la fila ya existe.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function put( string $kind, string $key, array $data, string $state, string $at, bool $exists ): void {
		$cipher     = bin2hex( $this->crypto->encrypt( wp_json_encode( $data, JSON_THROW_ON_ERROR ), 'ai_quota:' . $key ) );
		$connection = $this->work->connection_id();
		if ( $exists ) {
			$sql = $this->db->prepare(
				"UPDATE `{$this->table}` SET payload_cipher=UNHEX(%s),state=%s WHERE dedupe_key=UNHEX(%s) AND kind=%s AND CONNECTION_ID() = {$connection}",
				$cipher,
				$state,
				$key,
				$kind
			);
		} else {
			$hex = bin2hex( random_bytes( 16 ) );
			$id  = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
			$sql = $this->db->prepare(
				"INSERT INTO `{$this->table}` (id,dedupe_key,kind,payload_cipher,state,received_at,occurred_at,expires_at) SELECT %s,UNHEX(%s),%s,UNHEX(%s),%s,UTC_TIMESTAMP(6),%s,DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 62 DAY) WHERE CONNECTION_ID() = {$connection}",
				$id,
				$key,
				$kind,
				$cipher,
				$state,
				$at
			);
		}
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'usage_quota_write_failed' );
		}
	}

	/**
	 * Calcula una clave irrepetible por solicitud y conversación.
	 *
	 * @param string $thread Conversación.
	 * @param string $request Turno.
	 * @throws InvalidArgumentException Si falta un identificador.
	 */
	private function key( string $thread, string $request ): string {
		if ( '' === $thread || '' === $request ) {
			throw new InvalidArgumentException( 'invalid_usage_identity' );
		}
		return bin2hex( $this->crypto->fingerprint( pack( 'N', strlen( $thread ) ) . $thread . $request, 'ai_usage' ) );
	}

	/**
	 * Bloquea la reserva antes de conciliar.
	 *
	 * @param string $key Huella hexadecimal.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function find( string $key ): ?array {
		$rows = $this->db->get_results(
			$this->db->prepare( "SELECT payload_cipher,state FROM `{$this->table}` WHERE dedupe_key=UNHEX(%s) AND kind='ai.usage' FOR UPDATE", $key ),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new RuntimeException( 'usage_read_failed' );
		}
		return $rows[0] ?? null;
	}

	/**
	 * Cifra importes y métricas sin contenido de conversación.
	 *
	 * @param string              $key Huella hexadecimal.
	 * @param array<string,mixed> $data Métricas sin texto.
	 */
	private function encode( string $key, array $data ): string {
		return $this->crypto->encrypt( wp_json_encode( $data, JSON_THROW_ON_ERROR ), 'ai_usage:' . $key );
	}

	/**
	 * Valida la carga antes de sumarla al presupuesto.
	 *
	 * @param string $key Huella hexadecimal.
	 * @param string $cipher Sobre cifrado.
	 * @return array<string,mixed>
	 * @throws RuntimeException Si la reserva no contiene métricas válidas.
	 */
	private function decode( string $key, string $cipher ): array {
		$data = json_decode( $this->crypto->decrypt( $cipher, 'ai_usage:' . $key ), true, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $data ) || ! is_int( $data['charge'] ?? null ) || $data['charge'] < 0 || ! is_string( $data['thread'] ?? null ) ) {
			throw new RuntimeException( 'invalid_usage_record' );
		}
		return $data;
	}
}

<?php
/**
 * OPS11: ensayo de capacidad local del chat con semilla fija, sobre el MySQL desechable de `tools/chat-test.sh`.
 *
 * Uso (desde la raíz del tema):
 *   bash tools/chat-test.sh --php plugins/bsc-chat/tests/performance/ops11-load.php [--profile=short|full] [--seed=11]
 *        [--chats=30] [--clients=6] [--turns=3] [--workers=2] [--panels=2] [--burst=10] [--history=400]
 *        [--provider-ms=250] [--reps=2] [--json=ruta] [--quiet]
 *   php ops11-load.php --plan-only [--seed=11] ...   solo imprime la huella del plan, sin base de datos.
 * Las variables de la base las exporta `tools/chat-test.sh` (o `tools/chat-env.sh env`).
 *
 * Fases de cada repetición, siempre sobre un prefijo de tablas nuevo que se borra al final:
 *   0. Historia extensa: un hilo con `--history` mensajes ya entregados (ChatStore real).
 *   A. Operación normal: `--chats` conversaciones repartidas entre `--clients` procesos, `--turns` turnos cada una, con
 *      `--workers` trabajadores y `--panels` asesoras leyendo la bandeja y el hilo extenso.
 *   B. Cron detenido: sin trabajadores llega un turno más por conversación y una ráfaga de `--burst` avisos en un solo lote.
 *      La cola crece y nada se procesa.
 *   C. Reanudar con interrupción: vuelven los trabajadores; el primero abandona su primer turno a mitad (sale sin terminar,
 *      como un proceso caído), su reserva se vence y un trabajador de reemplazo arranca. La cola debe vaciarse.
 *   D. Reentrega: se repiten todos los avisos y se barre la cola. No debe aparecer ningún mensaje ni trabajo nuevo.
 *
 * REAL: IngestBatch, EventStore, ProcessEvent, ChatStore, UnitOfWork, Outbox, Worker, ReplyQueue, AuditStore, InboxReader, Encryption.
 * SIMULADO: el proveedor de IA (espera sembrada de `--provider-ms` ±25 %), la entrega del canal (marca aceptado) y WordPress,
 * que no se carga. No hay red, ni Meta, ni WooCommerce. Las cifras son locales y no son de producción.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Queue\Worker;

require __DIR__ . '/ops11-lib.php';

/** Límites duros: el ensayo no debe saturar el equipo de desarrollo. */
const OPS11_LIMITS = array(
	'chats'       => array( 1, 30 ),
	'clients'     => array( 1, 6 ),
	'turns'       => array( 1, 5 ),
	'workers'     => array( 1, 4 ),
	'panels'      => array( 0, 2 ),
	'burst'       => array( 0, 10 ),
	'history'     => array( 0, 1000 ),
	'provider-ms' => array( 0, 1000 ),
	'think-min'   => array( 0, 3000 ),
	'think-max'   => array( 0, 5000 ),
	'reps'        => array( 1, 3 ),
	'drain-max'   => array( 5, 120 ),
	'seed'        => array( 0, 2147483647 ),
);
const OPS11_PROFILES = array(
	'short' => array( 'chats' => 8, 'clients' => 3, 'turns' => 2, 'workers' => 2, 'panels' => 2, 'burst' => 10, 'history' => 60, 'provider-ms' => 60, 'think-min' => 80, 'think-max' => 250, 'reps' => 1, 'drain-max' => 40, 'seed' => 11 ),
	'full'  => array( 'chats' => 30, 'clients' => 6, 'turns' => 3, 'workers' => 2, 'panels' => 2, 'burst' => 10, 'history' => 400, 'provider-ms' => 250, 'think-min' => 300, 'think-max' => 1200, 'reps' => 2, 'drain-max' => 90, 'seed' => 11 ),
);
/** Objetivos tomados del plan (ROADMAP-PRODUCCION §5): acuse p95 < 1 s, hilo utilizable p95 ≤ 1 s, novedades p95 ≤ 5 s. */
const OPS11_TARGETS = array( 'ack_p95_ms' => 1000.0, 'history_p95_ms' => 1000.0, 'turn_p95_ms' => 5000.0, 'mem_mb' => 64.0 );
/** Guardas holgadas del modo corto: evitan falsos rojos en un equipo cargado, no certifican los objetivos. */
const OPS11_GUARDS = array( 'ack_p95_ms' => 9000.0, 'history_p95_ms' => 9000.0, 'turn_p95_ms' => 30000.0, 'mem_mb' => 128.0 );

/** Textos neutros de clienta (sin palabras que pidan persona). */
const OPS11_LINES = array( 'Hola, quisiera saber el precio del producto', 'Tienen disponible el tono que vi en la tienda', 'Cuánto tarda el envío a mi ciudad', 'Me cuentan cómo se usa este producto', 'Y la presentación grande cuánto cuesta' );

/**
 * Plan determinista de la carga: mismos parámetros y semilla, mismo plan.
 *
 * @param array<string,int> $o Parámetros.
 * @return array{A:array<int,list<array<string,mixed>>>,B:array<int,list<array<string,mixed>>>,unique:int,hash:string}
 */
function ops11_plan( array $o ): array {
	mt_srand( (int) $o['seed'] );
	$plan    = array( 'A' => array(), 'B' => array() );
	$clients = (int) $o['clients'];
	$unique  = 0;
	$step    = static function ( string $phase, string $sender, int $n, int $size ) use ( $o, &$unique ): array {
		$batch = array();
		for ( $k = 0; $k < $size; ++$k ) {
			$batch[] = array( 'sender' => $sender, 'event' => 'e-' . $phase . '-' . $sender . '-' . $n . '-' . $k, 'text' => OPS11_LINES[ mt_rand( 0, count( OPS11_LINES ) - 1 ) ] . ' ' . mt_rand( 100, 999 ) );
			++$unique;
		}
		return array( 'batch' => $batch, 'dup' => 1 === mt_rand( 1, 4 ), 'think' => mt_rand( (int) $o['think-min'], max( (int) $o['think-min'], (int) $o['think-max'] ) ) );
	};
	for ( $c = 0; $c < $clients; ++$c ) {
		$plan['A'][ $c ] = array();
		$plan['B'][ $c ] = array();
	}
	for ( $t = 1; $t <= (int) $o['turns']; ++$t ) {
		for ( $i = 0; $i < (int) $o['chats']; ++$i ) {
			$plan['A'][ $i % $clients ][] = $step( 'a', 'c' . $i, $t, 1 );
		}
	}
	if ( (int) $o['history'] > 0 ) {
		$plan['A'][0][] = $step( 'a', 'hist', 1, 1 );
	}
	for ( $i = 0; $i < (int) $o['chats']; ++$i ) {
		$plan['B'][ $i % $clients ][] = $step( 'b', 'c' . $i, 1, 1 );
	}
	if ( (int) $o['burst'] > 0 ) {
		$plan['B'][ 1 % $clients ][] = $step( 'b', 'burst', 1, (int) $o['burst'] );
	}
	if ( (int) $o['history'] > 0 ) {
		$plan['B'][0][] = $step( 'b', 'hist', 1, 1 );
	}
	$plan['unique'] = $unique;
	$plan['hash']   = hash( 'sha256', (string) json_encode( array( $plan['A'], $plan['B'] ) ) );
	return $plan;
}

// ------------------------------------------------------------------ hijos

/** Clienta: recorre su parte del plan. @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function ops11_child_chat( array $cfg, int $idx, array $stack ): array {
	$out = array( 'stamps' => array(), 'refs' => array(), 'ack_ms' => array(), 'burst_ms' => array(), 'dup_ms' => array(), 'ack_failures' => 0, 'dup_mismatch' => 0, 'why' => array() );
	foreach ( $cfg['plan'][ $idx ] ?? array() as $step ) {
		$items = array();
		foreach ( $step['batch'] as $e ) {
			$at      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
			$items[] = new ChannelEvent( new InboundEvent( 'whatsapp', OPS11_ACCOUNT, 'ops11-' . $e['sender'], $e['event'], $e['event'], $at ), 'message.text', $e['text'], true );
			// La reentrega de la fase D repite el mismo instante: Meta reenvía el aviso idéntico.
			$out['stamps'][ $e['event'] ] = $at->format( 'Y-m-d\TH:i:s.uP' );
		}
		$refs = null;
		for ( $try = 0; $try < 3 && null === $refs; ++$try ) {
			$t = hrtime( true );
			try {
				$refs = $stack['ingest']->handle( $items );
				$ms   = ( hrtime( true ) - $t ) / 1e6;
				if ( count( $items ) > 1 ) {
					$out['burst_ms'][] = $ms;
				} else {
					$out['ack_ms'][] = $ms;
				}
			} catch ( Throwable $e ) {
				++$out['ack_failures'];
				$out['why'][ $e->getMessage() ] = ( $out['why'][ $e->getMessage() ] ?? 0 ) + 1;
				usleep( 50000 );
			}
		}
		if ( null !== $refs ) {
			array_push( $out['refs'], ...$refs );
			if ( $step['dup'] ) {
				// El proveedor repite el aviso: debe devolver las mismas referencias sin duplicar.
				$t             = hrtime( true );
				$again         = $stack['ingest']->handle( $items );
				$out['dup_ms'][] = ( hrtime( true ) - $t ) / 1e6;
				$out['dup_mismatch'] += $again === $refs ? 0 : 1;
			}
		}
		usleep( 1000 * (int) $step['think'] );
	}
	return $out;
}

/** Asesora: lista de hilos, detalle de uno sembrado y del hilo extenso. @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function ops11_child_panel( array $cfg, int $idx, array $stack ): array {
	mt_srand( (int) $cfg['seed'] + 100 + $idx );
	$reader = $stack['reader'];
	$out    = array( 'list_ms' => array(), 'detail_ms' => array(), 'history_ms' => array(), 'errors' => 0 );
	while ( ! is_file( (string) $cfg['stop_file'] ) ) {
		try {
			$t    = hrtime( true );
			$rows = $reader->threads( 1, 1 );
			$out['list_ms'][] = ( hrtime( true ) - $t ) / 1e6;
			if ( array() !== $rows ) {
				$pick = $rows[ mt_rand( 0, count( $rows ) - 1 ) ];
				$t    = hrtime( true );
				$reader->messages( 1, $pick['thread']->id, null, 20, false );
				$out['detail_ms'][] = ( hrtime( true ) - $t ) / 1e6;
			}
			if ( '' !== (string) $cfg['history_thread'] ) {
				$t = hrtime( true );
				$reader->messages( 1, (string) $cfg['history_thread'], null, 50, false );
				$out['history_ms'][] = ( hrtime( true ) - $t ) / 1e6;
			}
		} catch ( Throwable $e ) {
			++$out['errors'];
		}
		usleep( 1000 * mt_rand( 200, 500 ) );
	}
	return $out;
}

/** Trabajador: el barrido del vigilante y los tres tipos de trabajo del ensayo. @param array<string,mixed> $cfg Configuración. @return array<string,mixed> */
function ops11_child_worker( array $cfg, int $idx, array $stack ): array {
	mt_srand( (int) $cfg['seed'] + 200 + $idx );
	$db      = $stack['db'];
	$outbox  = $stack['outbox'];
	$store   = $stack['store'];
	$events  = $stack['events'];
	$process = $stack['process'];
	$work    = $stack['work'];
	$queue   = $stack['queue'];
	$worker  = new Worker( $outbox );
	$p       = $db->prefix . 'bsc_chat_';
	$abandon = 0 === $idx && ! empty( $cfg['abandon_file'] );
	$stats   = array( 'jobs' => array(), 'provider_ms' => array(), 'replies' => 0, 'superseded' => 0, 'stale_conflicts' => 0, 'recovered' => 0, 'errors' => 0, 'why' => array() );
	$next    = 0.0;
	$until   = microtime( true ) + 300.0;
	while ( microtime( true ) < $until ) {
		try {
			if ( microtime( true ) >= $next ) {
				// Como el vigilante de Action Scheduler, cada segundo en lugar de cada minuto.
				$stats['recovered'] += $outbox->recover();
				$next                = microtime( true ) + 1.0;
			}
			$ids = $outbox->due_ids( 20 );
		} catch ( Throwable $e ) {
			++$stats['errors'];
			$stats['why'][ 'barrido: ' . $e->getMessage() ] = ( $stats['why'][ 'barrido: ' . $e->getMessage() ] ?? 0 ) + 1;
			usleep( 100000 );
			continue;
		}
		if ( array() === $ids ) {
			if ( is_file( (string) $cfg['stop_file'] ) ) {
				break;
			}
			usleep( 40000 );
			continue;
		}
		foreach ( $ids as $id ) {
			$ran = false;
			$job = $db->get_row( $db->prepare( "SELECT kind,thread_id,ref_id,generation,version FROM `{$p}jobs` WHERE id=%s", $id ), ARRAY_A );
			if ( ! is_array( $job ) ) {
				continue;
			}
			try {
				$worker->run(
					$id,
					static function ( string $job_id, callable $begin ) use ( &$ran, &$stats, $job, $db, $p, $store, $events, $process, $work, $queue, $cfg, $abandon ): string {
						$ran                           = true;
						$stats['jobs'][ $job['kind'] ] = ( $stats['jobs'][ $job['kind'] ] ?? 0 ) + 1;
						if ( 'meta_ingest_whatsapp' === $job['kind'] ) {
							foreach ( $events->batches( array( (string) $job['ref_id'] ) ) as $batch ) {
								$process->handle( $batch );
							}
							return 'done';
						}
						if ( 'assistant.turn' === $job['kind'] ) {
							$thread = $store->get( (string) $job['thread_id'], 1 );
							if ( null === $thread || ! $thread->accepts_bot_reply( (int) $job['generation'], (int) $job['version'] ) ) {
								++$stats['superseded'];
								return 'done';
							}
							// Contexto como lo leería el asistente: en el hilo extenso esto recorre la historia reciente.
							$history = $store->messages( $thread->id, 1, max( 0, $thread->sequence_no - 20 ) );
							if ( $abandon ) {
								// Interrupción: el proceso sale con la reserva tomada y sin terminar, como si se cayera.
								file_put_contents( (string) $cfg['abandon_file'], $job_id );
								exit( 3 );
							}
							$t     = hrtime( true );
							$delay = (int) $cfg['provider_ms'];
							usleep( 1000 * mt_rand( (int) ( $delay * 0.75 ), (int) ( $delay * 1.25 ) ) );
							$stats['provider_ms'][] = ( hrtime( true ) - $t ) / 1e6;
							$reply                  = 'Respuesta simulada para ' . count( $history ) . ' mensajes del hilo.';
							try {
								$sent = (bool) $work->run(
									static function () use ( $store, $queue, $thread, $reply, $job ): bool {
										$fresh = $store->get( $thread->id, 1 );
										if ( null === $fresh || ! $fresh->accepts_bot_reply( (int) $job['generation'], (int) $job['version'] ) ) {
											return false;
										}
										$next = $store->append( $fresh->id, 1, new Message( $fresh->sequence_no + 1, 'bot', 'text', $reply, Delivery::Pending ), $fresh->version );
										$queue->enqueue_bot( $next );
										return true;
									}
								);
							} catch ( DomainException $e ) {
								++$stats['stale_conflicts'];
								$sent = false;
							}
							$sent ? ++$stats['replies'] : ++$stats['superseded'];
							return 'done';
						}
						if ( 'message.send' === $job['kind'] ) {
							$begin();
							// Entrega simulada: el canal acepta el mensaje. No hay WhatsApp.
							$done = $db->query( $db->prepare( "UPDATE `{$p}messages` SET delivery='accepted',sent_at=UTC_TIMESTAMP(6) WHERE id=%s AND delivery='pending'", (string) $job['ref_id'] ) );
							return false === $done ? 'retry' : 'done';
						}
						return 'failed';
					}
				);
			} catch ( Throwable $e ) {
				// Como Module::run_job, que contiene el fallo y deja el trabajo para el vigilante.
				++$stats['errors'];
				$stats['why'][ $e->getMessage() ] = ( $stats['why'][ $e->getMessage() ] ?? 0 ) + 1;
			}
			if ( $ran ) {
				break;
			}
		}
	}
	return $stats;
}

/** Punto de entrada de un hijo. @param array<string,string> $opts Opciones. */
function ops11_child_main( array $opts ): int {
	$env  = ops11_env();
	$cfg  = json_decode( (string) file_get_contents( (string) $opts['cfg'] ), true, 512, JSON_THROW_ON_ERROR );
	$role = (string) $opts['child'];
	$idx  = (int) ( $opts['idx'] ?? 0 );
	ops11_check( ops11_prefix_ok( (string) $cfg['prefix'] ), 'Prefijo inválido.' );
	$stack = ops11_stack( ops11_connect( $env ), (string) $cfg['prefix'] );
	echo "READY\n";
	$line = fgets( STDIN );
	ops11_check( is_string( $line ) && str_starts_with( $line, 'GO' ), 'Sin señal de salida.' );
	$started = microtime( true );
	$result  = match ( $role ) {
		'chat'   => ops11_child_chat( $cfg, $idx, $stack ),
		'panel'  => ops11_child_panel( $cfg, $idx, $stack ),
		'worker' => ops11_child_worker( $cfg, $idx, $stack ),
		default  => throw new RuntimeException( 'Rol desconocido.' ),
	};
	$result['role']        = $role;
	$result['idx']         = $idx;
	$result['elapsed_s']   = round( microtime( true ) - $started, 2 );
	$result['mem_peak_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );
	$result['db']          = $stack['db']->stats();
	echo 'RESULT ' . json_encode( $result ) . "\n";
	return 0;
}

// ------------------------------------------------------------------ orquestador

/** @return array<string,mixed> Proceso hijo listo. */
function ops11_spawn( string $role, int $idx, string $cfgfile, string $dir ): array {
	$err   = $dir . '/err-' . $role . $idx . '.txt';
	$pipes = array();
	$proc  = proc_open(
		array( PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', __FILE__, '--child=' . $role, '--idx=' . $idx, '--cfg=' . $cfgfile ),
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', $err, 'w' ) ),
		$pipes
	);
	ops11_check( is_resource( $proc ), 'No se pudo lanzar ' . $role . $idx . '.' );
	$line = fgets( $pipes[1] );
	ops11_check( "READY\n" === $line, $role . $idx . ' no quedó listo: ' . substr( (string) @file_get_contents( $err ), 0, 300 ) );
	return array( 'proc' => $proc, 'pipes' => $pipes, 'err' => $err, 'role' => $role, 'idx' => $idx );
}

/** @param array<string,mixed> $child Hijo. */
function ops11_go( array $child ): void {
	fwrite( $child['pipes'][0], "GO\n" );
	fflush( $child['pipes'][0] );
}

/** @param array<string,mixed> $child Hijo. @return array<string,mixed> */
function ops11_collect( array $child ): array {
	$result = null;
	while ( false !== ( $line = fgets( $child['pipes'][1] ) ) ) {
		if ( str_starts_with( $line, 'RESULT ' ) ) {
			$result = json_decode( substr( trim( $line ), 7 ), true );
		}
	}
	@fclose( $child['pipes'][0] );
	@fclose( $child['pipes'][1] );
	$code = proc_close( $child['proc'] );
	if ( ! is_array( $result ) ) {
		return array( 'role' => $child['role'], 'idx' => $child['idx'], 'lost' => true, 'exit' => $code, 'error' => substr( trim( (string) @file_get_contents( $child['err'] ) ), 0, 300 ) );
	}
	return $result;
}

/** @param array<string,mixed> $child Hijo. */
function ops11_running( array $child ): bool {
	return (bool) ( proc_get_status( $child['proc'] )['running'] ?? false );
}

/**
 * Ejecuta una fase con hijos sincronizados y muestreo de la cola cada 0,25 s.
 *
 * @param array<string,mixed> $cfg Configuración base (prefijo, semilla, archivos).
 * @param array<string,mixed> $spec chats (plan), workers, panels, abandon, drain.
 * @return array<string,mixed>
 */
function ops11_phase( mysqli $conn, array $cfg, array $spec, string $dir ): array {
	@mkdir( $dir, 0777, true );
	$cfg['stop_file']    = $dir . '/stop';
	$cfg['abandon_file'] = ! empty( $spec['abandon'] ) ? $dir . '/abandoned' : '';
	$cfg['plan']         = $spec['plan'] ?? array();
	$cfgfile             = $dir . '/cfg.json';
	file_put_contents( $cfgfile, json_encode( $cfg ) );
	$children = array();
	foreach ( array_keys( $cfg['plan'] ) as $i ) {
		$children[] = ops11_spawn( 'chat', (int) $i, $cfgfile, $dir );
	}
	for ( $i = 0; $i < (int) ( $spec['panels'] ?? 0 ); ++$i ) {
		$children[] = ops11_spawn( 'panel', $i, $cfgfile, $dir );
	}
	for ( $i = 0; $i < (int) ( $spec['workers'] ?? 0 ); ++$i ) {
		$children[] = ops11_spawn( 'worker', $i, $cfgfile, $dir );
	}
	$t0 = microtime( true );
	foreach ( $children as $child ) {
		ops11_go( $child );
	}
	$samples   = array();
	$results   = array();
	$abandoned = null;
	$sampled   = 0.0;
	$sample    = static function () use ( $conn, $cfg, $t0, &$samples, &$sampled ): array {
		$s          = ops11_queue_sample( $conn, (string) $cfg['prefix'] );
		$s['t']     = round( microtime( true ) - $t0, 2 );
		$samples[]  = $s;
		$sampled    = microtime( true );
		return $s;
	};
	// 1. Las clientas terminan su plan.
	$deadline = $t0 + 240.0;
	while ( microtime( true ) < $deadline && array() !== array_filter( $children, static fn( array $c ): bool => 'chat' === $c['role'] && ops11_running( $c ) ) ) {
		if ( microtime( true ) - $sampled >= 0.25 ) {
			$sample();
		}
		usleep( 20000 );
	}
	foreach ( $children as $k => $child ) {
		if ( 'chat' === $child['role'] ) {
			$results[] = ops11_collect( $child );
			unset( $children[ $k ] );
		}
	}
	$load_s = round( microtime( true ) - $t0, 2 );
	// 2. Con trabajadores, la cola debe vaciarse. El trabajador que abandona se reemplaza y su reserva se vence a mano.
	$drain_s = null;
	if ( (int) ( $spec['workers'] ?? 0 ) > 0 ) {
		$drain0 = microtime( true );
		while ( microtime( true ) - $drain0 < (float) $spec['drain'] ) {
			if ( null === $abandoned && '' !== $cfg['abandon_file'] && is_file( $cfg['abandon_file'] ) ) {
				foreach ( $children as $k => $child ) {
					if ( 'worker' === $child['role'] && 0 === $child['idx'] && ! ops11_running( $child ) ) {
						$job = trim( (string) file_get_contents( $cfg['abandon_file'] ) );
						ops11_check( 1 === preg_match( '/^[0-9a-f-]{36}$/D', $job ), 'Marca de abandono inválida.' );
						ops11_collect( $child );
						unset( $children[ $k ] );
						// La reserva dura 60 s; para no esperar un minuto se vence a mano. El vigilante la recupera igual.
						$conn->query( "UPDATE `{$cfg['prefix']}bsc_chat_jobs` SET lease_until=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 SECOND) WHERE id='{$job}' AND state='leased'" );
						$abandoned  = array( 'job' => $job, 'at_s' => round( microtime( true ) - $t0, 2 ), 'lease_expired' => (int) $conn->affected_rows );
						$cfg2       = $cfg;
						$cfg2['abandon_file'] = '';
						file_put_contents( $dir . '/cfg-reemplazo.json', json_encode( $cfg2 ) );
						$replacement = ops11_spawn( 'worker', 9, $dir . '/cfg-reemplazo.json', $dir );
						ops11_go( $replacement );
						$children[] = $replacement;
					}
				}
			}
			$s = microtime( true ) - $sampled >= 0.25 ? $sample() : null;
			// Sin trabajo vivo la fase termina. Si el abandono esperado no ocurrió, lo señala la comprobación de la fase C.
			if ( null !== $s && 0 === $s['live'] && ! ( '' !== $cfg['abandon_file'] && null === $abandoned && is_file( $cfg['abandon_file'] ) ) ) {
				$drain_s = round( microtime( true ) - $drain0, 2 );
				break;
			}
			usleep( 20000 );
		}
	} else {
		$sample();
	}
	file_put_contents( $cfg['stop_file'], '1' );
	foreach ( $children as $child ) {
		$results[] = ops11_collect( $child );
	}
	return array( 'results' => $results, 'samples' => $samples, 'load_s' => $load_s, 'drain_s' => $drain_s, 'abandoned' => $abandoned, 'start' => $t0, 'wall_s' => round( microtime( true ) - $t0, 2 ) );
}

/** Junta por rol las muestras de una fase. @param array<string,mixed> $phase Fase. @return array<string,mixed> */
function ops11_aggregate( array $phase ): array {
	$out = array( 'stamps' => array(), 'refs' => array(), 'ack' => array(), 'burst' => array(), 'dup' => array(), 'list' => array(), 'detail' => array(), 'history' => array(), 'provider' => array(), 'ack_failures' => 0, 'dup_mismatch' => 0, 'panel_errors' => 0, 'worker_errors' => 0, 'replies' => 0, 'superseded' => 0, 'stale_conflicts' => 0, 'recovered' => 0, 'jobs' => array(), 'why' => array(), 'lost' => array(), 'mem' => array(), 'sql' => array() );
	foreach ( $phase['results'] as $r ) {
		if ( ! empty( $r['lost'] ) ) {
			// El trabajador que abandona a propósito se recoge aparte y no llega aquí.
			$out['lost'][] = $r['role'] . $r['idx'] . ': ' . $r['error'];
			continue;
		}
		$role                 = (string) $r['role'];
		$out['mem'][ $role ]  = max( $out['mem'][ $role ] ?? 0.0, (float) $r['mem_peak_mb'] );
		$out['sql'][ $role ]['queries'] = ( $out['sql'][ $role ]['queries'] ?? 0 ) + (int) $r['db']['queries'];
		$out['sql'][ $role ]['errors']  = ( $out['sql'][ $role ]['errors'] ?? 0 ) + (int) $r['db']['errors'];
		$out['sql'][ $role ]['us']      = array_merge( $out['sql'][ $role ]['us'] ?? array(), $r['db']['us'] );
		if ( 'chat' === $role ) {
			array_push( $out['refs'], ...$r['refs'] );
			$out['stamps'] += $r['stamps'];
			array_push( $out['ack'], ...$r['ack_ms'] );
			array_push( $out['burst'], ...$r['burst_ms'] );
			array_push( $out['dup'], ...$r['dup_ms'] );
			$out['ack_failures'] += (int) $r['ack_failures'];
			$out['dup_mismatch'] += (int) $r['dup_mismatch'];
		} elseif ( 'panel' === $role ) {
			array_push( $out['list'], ...$r['list_ms'] );
			array_push( $out['detail'], ...$r['detail_ms'] );
			array_push( $out['history'], ...$r['history_ms'] );
			$out['panel_errors'] += (int) $r['errors'];
		} else {
			array_push( $out['provider'], ...$r['provider_ms'] );
			foreach ( array( 'replies', 'superseded', 'stale_conflicts', 'recovered' ) as $k ) {
				$out[ $k ] += (int) $r[ $k ];
			}
			$out['worker_errors'] += (int) $r['errors'];
			foreach ( $r['jobs'] as $k => $n ) {
				$out['jobs'][ $k ] = ( $out['jobs'][ $k ] ?? 0 ) + $n;
			}
		}
		foreach ( $r['why'] ?? array() as $m => $n ) {
			$out['why'][ $role . ': ' . $m ] = ( $out['why'][ $role . ': ' . $m ] ?? 0 ) + $n;
		}
	}
	foreach ( $out['sql'] as $role => $s ) {
		$out['sql'][ $role ] = array( 'queries' => $s['queries'], 'errors' => $s['errors'], 'ms' => ops11_summary( array_map( static fn( int $us ): float => $us / 1000, $s['us'] ) ) );
	}
	$out['queue'] = array(
		'pending_max' => array() === $phase['samples'] ? 0 : max( array_column( $phase['samples'], 'pending' ) ),
		'live_max'    => array() === $phase['samples'] ? 0 : max( array_column( $phase['samples'], 'live' ) ),
		'age_max_s'   => array() === $phase['samples'] ? 0.0 : max( array_column( $phase['samples'], 'age' ) ),
		'samples'     => count( $phase['samples'] ),
	);
	return $out;
}

/**
 * Latencia por turno. Un turno es la respuesta del bot y los avisos que contesta (una ráfaga cuenta una vez). Se mide desde el
 * último aviso del turno (o desde `$from`, si es posterior: el instante de reanudar) hasta que se guarda la respuesta.
 *
 * @param list<string> $refs Referencias de avisos.
 * @return list<float> Milisegundos.
 */
function ops11_turn_latency( mysqli $conn, string $prefix, array $refs, ?float $from ): array {
	$turns = array();
	foreach ( array_chunk( array_values( array_unique( $refs ) ), 200 ) as $chunk ) {
		$in = "'" . implode( "','", array_map( static fn( string $ref ): string => $conn->real_escape_string( $ref ), $chunk ) ) . "'";
		$r  = $conn->query( "SELECT e.thread_id, e.received_at, (SELECT MIN(m.created_at) FROM `{$prefix}bsc_chat_messages` m WHERE m.thread_id=e.thread_id AND m.author='bot' AND m.created_at>=e.received_at) FROM `{$prefix}bsc_chat_events` e WHERE e.id IN ({$in})" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
			if ( null !== $row[2] ) {
				$key           = $row[0] . '|' . $row[2];
				$turns[ $key ] = array( ops11_ts( (string) $row[2] ), max( $turns[ $key ][1] ?? 0.0, ops11_ts( (string) $row[1] ), $from ?? 0.0 ) );
			}
		}
	}
	return array_values( array_map( static fn( array $t ): float => round( max( 0.0, $t[0] - $t[1] ) * 1000, 2 ), $turns ) );
}

/** Conteos de las tablas del prefijo. @return array<string,int> */
function ops11_counts( mysqli $conn, string $p ): array {
	return array(
		'events'   => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_events`" ),
		'messages' => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_messages`" ),
		'customer' => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_messages` WHERE author='customer'" ),
		'bot'      => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_messages` WHERE author='bot'" ),
		'jobs'     => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_jobs`" ),
		'done'     => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_jobs` WHERE state='done'" ),
		'threads'  => ops11_int( $conn, "SELECT COUNT(*) FROM `{$p}bsc_chat_threads`" ),
	);
}

/**
 * Una repetición completa sobre un prefijo nuevo. Siempre borra sus tablas.
 *
 * @param array<string,int> $o Parámetros.
 * @param array<string,mixed> $plan Plan.
 * @return array<string,mixed>
 */
function ops11_rep( mysqli $conn, array $o, array $plan, int $rep, string $scratch ): array {
	$prefix = 'o' . bin2hex( random_bytes( 5 ) ) . '_';
	$checks = array();
	$add    = static function ( string $name, bool $ok, string $detail ) use ( &$checks ): void {
		$checks[] = array( 'name' => $name, 'ok' => $ok, 'detail' => $detail );
	};
	$status = static function () use ( $conn ): array {
		$out = array();
		$r   = $conn->query( "SHOW GLOBAL STATUS WHERE Variable_name IN ('Questions','Innodb_row_lock_waits','Innodb_row_lock_time')" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
			$out[ (string) $row[0] ] = (int) $row[1];
		}
		return $out;
	};
	try {
		$add( 'estado limpio: el prefijo nuevo no tiene tablas', array() === ops11_tables( $conn, $prefix ), $prefix );
		ops11_install( $conn, $prefix );
		$stack  = ops11_stack( $conn, $prefix );
		$hist   = '';
		$seed_t = microtime( true );
		if ( (int) $o['history'] > 0 ) {
			$hist = ops11_seed_history( $stack, 'ops11-hist', (int) $o['history'] );
		}
		$seed_s = round( microtime( true ) - $seed_t, 2 );
		$base   = ops11_counts( $conn, $prefix );
		$cfg    = array( 'prefix' => $prefix, 'seed' => (int) $o['seed'], 'provider_ms' => (int) $o['provider-ms'], 'history_thread' => $hist );
		$dir    = $scratch . '/r' . $rep;
		$s0     = $status();

		// A. Operación normal.
		$a     = ops11_phase( $conn, $cfg, array( 'plan' => $plan['A'], 'workers' => (int) $o['workers'], 'panels' => (int) $o['panels'], 'drain' => (float) $o['drain-max'] ), $dir . '/A' );
		$agg_a = ops11_aggregate( $a );
		$turn_a = ops11_turn_latency( $conn, $prefix, $agg_a['refs'], null );
		$add( 'A: la cola se vacía con operación normal', null !== $a['drain_s'], 'vaciado ' . ( $a['drain_s'] ?? 'sin terminar' ) . ' s' );
		$after_a = ops11_counts( $conn, $prefix );

		// B. Cron detenido.
		$b      = ops11_phase( $conn, $cfg, array( 'plan' => $plan['B'], 'workers' => 0, 'panels' => 0 ), $dir . '/B' );
		$agg_b  = ops11_aggregate( $b );
		$after_b = ops11_counts( $conn, $prefix );
		$pend_b = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE state='pending'" );
		$add( 'B: con el cron detenido nada se procesa', $after_b['messages'] === $after_a['messages'] && $after_b['done'] === $after_a['done'], 'mensajes ' . $after_a['messages'] . '→' . $after_b['messages'] . ', trabajos hechos ' . $after_a['done'] . '→' . $after_b['done'] );
		$add( 'B: la cola retiene cada aviso nuevo como trabajo pendiente', $pend_b === $after_b['jobs'] - $after_a['jobs'] && $pend_b > 0, $pend_b . ' pendientes de ' . ( $after_b['jobs'] - $after_a['jobs'] ) . ' trabajos nuevos' );

		// C. Reanudar con interrupción.
		$c      = ops11_phase( $conn, $cfg, array( 'plan' => array(), 'workers' => (int) $o['workers'], 'panels' => (int) $o['panels'], 'abandon' => true, 'drain' => (float) $o['drain-max'] ), $dir . '/C' );
		$agg_c  = ops11_aggregate( $c );
		$resume = $c['start'] + $stack['clock']->skew;
		$turn_c = ops11_turn_latency( $conn, $prefix, $agg_b['refs'], $resume );
		$add( 'C: la cola se vacía al reanudar', null !== $c['drain_s'], 'vaciado ' . ( $c['drain_s'] ?? 'sin terminar' ) . ' s, máximo pendiente ' . $agg_c['queue']['pending_max'] );
		$ab = $c['abandoned'];
		$add( 'C: la interrupción ocurrió a mitad de un turno', is_array( $ab ) && 1 === (int) $ab['lease_expired'], is_array( $ab ) ? 'trabajo ' . substr( $ab['job'], 0, 8 ) . ' a los ' . $ab['at_s'] . ' s' : 'el trabajador no abandonó ningún turno' );
		if ( is_array( $ab ) ) {
			$row = $conn->query( "SELECT state,attempts FROM `{$prefix}bsc_chat_jobs` WHERE id='{$ab['job']}'" )->fetch_row();
			$add( 'C: el turno abandonado se recuperó y terminó una vez', is_array( $row ) && 'done' === $row[0] && (int) $row[1] >= 2, 'estado ' . ( $row[0] ?? '?' ) . ', intentos ' . ( $row[1] ?? '?' ) );
		}

		// D. Reentrega de todos los avisos y nuevo barrido.
		$before_d = ops11_counts( $conn, $prefix );
		$refs     = array_merge( $agg_a['refs'], $agg_b['refs'] );
		$again    = array();
		$stamps   = $agg_a['stamps'] + $agg_b['stamps'];
		foreach ( array( 'A', 'B' ) as $ph ) {
			foreach ( $plan[ $ph ] as $steps ) {
				foreach ( $steps as $step ) {
					$items = array();
					foreach ( $step['batch'] as $e ) {
						// Meta reenvía el aviso idéntico: mismo instante que el envío original.
						ops11_check( isset( $stamps[ $e['event'] ] ), 'Aviso sin instante original.' );
						$items[] = new ChannelEvent( new InboundEvent( 'whatsapp', OPS11_ACCOUNT, 'ops11-' . $e['sender'], $e['event'], $e['event'], new DateTimeImmutable( $stamps[ $e['event'] ] ) ), 'message.text', $e['text'], true );
					}
					array_push( $again, ...$stack['ingest']->handle( $items ) );
				}
			}
		}
		$recovered = $stack['outbox']->recover();
		$due       = $stack['outbox']->due_ids( 100 );
		$after_d   = ops11_counts( $conn, $prefix );
		sort( $refs );
		sort( $again );
		$add( 'D: reentregar todos los avisos devuelve las mismas referencias', $refs === $again, count( $again ) . ' referencias' );
		$add( 'D: reanudar otra vez no duplica trabajos ni mensajes', $before_d === $after_d && 0 === $recovered && array() === $due, 'trabajos ' . $before_d['jobs'] . '→' . $after_d['jobs'] . ', mensajes ' . $before_d['messages'] . '→' . $after_d['messages'] . ', recuperados ' . $recovered . ', vencidos ' . count( $due ) );

		// Invariantes finales.
		$hist_customer = intdiv( (int) $o['history'] + 1, 2 );
		$hist_bot      = intdiv( (int) $o['history'], 2 );
		$unique        = count( array_unique( $refs ) );
		$add( 'cada aviso planificado quedó registrado una vez', $unique === (int) $plan['unique'] && $after_d['events'] === (int) $plan['unique'], $unique . ' referencias únicas, ' . $after_d['events'] . ' avisos guardados, ' . $plan['unique'] . ' planificados' );
		$add( 'cada aviso salió de pendiente', 0 === ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_events` WHERE state<>'processed'" ), 'avisos sin procesar: ' . ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_events` WHERE state<>'processed'" ) );
		$add( 'sin duplicados: un mensaje de clienta por aviso único', $after_d['customer'] - $hist_customer === (int) $plan['unique'], ( $after_d['customer'] - $hist_customer ) . ' mensajes de clienta nuevos' );
		$tails   = 0;
		$consec  = 0;
		$over    = 0;
		$threads = array();
		$r       = $conn->query( "SELECT thread_id,author FROM `{$prefix}bsc_chat_messages` ORDER BY thread_id,sequence_no" );
		while ( $r instanceof mysqli_result && ( $row = $r->fetch_row() ) ) {
			$threads[ $row[0] ][] = $row[1];
		}
		foreach ( $threads as $list ) {
			$prev = '';
			$cust = 0;
			$bots = 0;
			foreach ( $list as $author ) {
				'bot' === $author ? ++$bots : ++$cust;
				$consec += 'bot' === $author && 'bot' === $prev ? 1 : 0;
				$prev    = $author;
			}
			$tails += 'bot' === $prev ? 0 : 1;
			$over  += $bots > $cust ? 1 : 0;
		}
		$expected_threads = (int) $o['chats'] + ( (int) $o['history'] > 0 ? 1 : 0 ) + ( (int) $o['burst'] > 0 ? 1 : 0 );
		$add( 'un hilo por conversación', count( $threads ) === $expected_threads && $after_d['threads'] === $expected_threads, count( $threads ) . ' hilos con mensajes, ' . $after_d['threads'] . ' hilos, ' . $expected_threads . ' esperados' );
		$add( 'cada hilo termina con una respuesta', 0 === $tails, $tails . ' hilos sin contestar' );
		$add( 'sin respuestas duplicadas: ninguna respuesta sigue a otra', 0 === $consec && 0 === $over, 'seguidas ' . $consec . ', hilos con más respuestas que preguntas ' . $over );
		$new_bots = $after_d['bot'] - $hist_bot;
		$sends    = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE kind='message.send' AND state='done'" );
		$pending  = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages` WHERE author='bot' AND delivery<>'accepted'" );
		$add( 'un envío por respuesta y toda respuesta entregada', $sends === $new_bots && 0 === $pending, $new_bots . ' respuestas nuevas, ' . $sends . ' envíos, ' . $pending . ' sin entregar' );
		$bad  = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE state IN ('failed','uncertain')" );
		$live = ops11_int( $conn, "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs` WHERE state IN ('pending','leased','in_flight')" );
		$add( 'ningún trabajo vivo, fallido ni incierto', 0 === $bad && 0 === $live, 'vivos ' . $live . ', fallidos o inciertos ' . $bad );
		$lost = array_merge( $agg_a['lost'], $agg_b['lost'], $agg_c['lost'] );
		$add( 'todos los procesos entregaron resultado', array() === $lost, array() === $lost ? 'sin pérdidas' : implode( ' | ', $lost ) );
		$errs = $agg_a['ack_failures'] + $agg_b['ack_failures'] + $agg_a['panel_errors'] + $agg_c['panel_errors'] + $agg_a['worker_errors'] + $agg_c['worker_errors'];
		$add( 'sin errores de acuse, de bandeja ni de trabajador', 0 === $errs, 'acuse ' . ( $agg_a['ack_failures'] + $agg_b['ack_failures'] ) . ', bandeja ' . ( $agg_a['panel_errors'] + $agg_c['panel_errors'] ) . ', trabajador ' . ( $agg_a['worker_errors'] + $agg_c['worker_errors'] ) . ( array() === $agg_a['why'] + $agg_c['why'] ? '' : ' ' . json_encode( $agg_a['why'] + $agg_c['why'], JSON_UNESCAPED_UNICODE ) ) );
		$add( 'los avisos repetidos devolvieron la misma referencia', 0 === $agg_a['dup_mismatch'] + $agg_b['dup_mismatch'], 'discrepancias ' . ( $agg_a['dup_mismatch'] + $agg_b['dup_mismatch'] ) );
		$s1 = $status();

		$mem = array();
		foreach ( array( $agg_a, $agg_b, $agg_c ) as $g ) {
			foreach ( $g['mem'] as $role => $mb ) {
				$mem[ $role ] = max( $mem[ $role ] ?? 0.0, $mb );
			}
		}
		return array(
			'rep'     => $rep,
			'prefix'  => $prefix,
			'checks'  => $checks,
			'counts'  => array( 'unique_events' => $unique, 'customer_new' => $after_d['customer'] - $hist_customer, 'bot_new' => $new_bots, 'threads' => $after_d['threads'], 'jobs' => $after_d['jobs'], 'history_seeded' => (int) $o['history'] ),
			'metrics' => array(
				'history_seed_s'   => $seed_s,
				'ack_ms'           => ops11_summary( array_merge( $agg_a['ack'], $agg_b['ack'] ) ),
				'burst_ack_ms'     => ops11_summary( $agg_b['burst'] ),
				'dup_ack_ms'       => ops11_summary( array_merge( $agg_a['dup'], $agg_b['dup'] ) ),
				'turn_ms_normal'   => ops11_summary( $turn_a ),
				'turn_ms_resume'   => ops11_summary( $turn_c ),
				'provider_ms'      => ops11_summary( array_merge( $agg_a['provider'], $agg_c['provider'] ) ),
				'panel_list_ms'    => ops11_summary( array_merge( $agg_a['list'], $agg_c['list'] ) ),
				'panel_detail_ms'  => ops11_summary( array_merge( $agg_a['detail'], $agg_c['detail'] ) ),
				'history_detail_ms' => ops11_summary( array_merge( $agg_a['history'], $agg_c['history'] ) ),
				'queue'            => array( 'A' => $agg_a['queue'], 'B' => $agg_b['queue'], 'C' => $agg_c['queue'] ),
				'drain_s'          => array( 'A' => $a['drain_s'], 'C' => $c['drain_s'] ),
				'load_s'           => array( 'A' => $a['load_s'], 'B' => $b['load_s'] ),
				'replies'          => $agg_a['replies'] + $agg_c['replies'],
				'superseded'       => $agg_a['superseded'] + $agg_c['superseded'],
				'stale_conflicts'  => $agg_a['stale_conflicts'] + $agg_c['stale_conflicts'],
				'recovered_leases' => $agg_a['recovered'] + $agg_c['recovered'],
				'mem_peak_mb'      => $mem,
				'sql'              => array( 'A' => $agg_a['sql'], 'B' => $agg_b['sql'], 'C' => $agg_c['sql'] ),
				'mysql'            => array(
					'questions'      => ( $s1['Questions'] ?? 0 ) - ( $s0['Questions'] ?? 0 ),
					'row_lock_waits' => ( $s1['Innodb_row_lock_waits'] ?? 0 ) - ( $s0['Innodb_row_lock_waits'] ?? 0 ),
					'row_lock_ms'    => ( $s1['Innodb_row_lock_time'] ?? 0 ) - ( $s0['Innodb_row_lock_time'] ?? 0 ),
				),
			),
		);
	} finally {
		ops11_drop( $conn, $prefix );
	}
}

/** Veredicto de un umbral. @return array{name:string,value:?float,limit:float,ok:bool} */
function ops11_limit( string $name, ?float $value, float $limit ): array {
	return array( 'name' => $name, 'value' => $value, 'limit' => $limit, 'ok' => null !== $value && $value <= $limit );
}

/** @param array<string,mixed> $o Parámetros. */
function ops11_main( array $o ): int {
	$plan = ops11_plan( $o );
	if ( ! empty( $o['plan-only'] ) ) {
		echo json_encode( array( 'hash' => $plan['hash'], 'unique' => $plan['unique'] ) ) . "\n";
		return 0;
	}
	$env     = ops11_env();
	$conn    = ops11_connect( $env );
	$scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bsc-chat-ops11-' . bin2hex( random_bytes( 4 ) );
	@mkdir( $scratch, 0777, true );
	$say  = static function ( string $line ) use ( $o ): void {
		if ( empty( $o['quiet'] ) ) {
			echo $line . "\n";
		}
	};
	$reps = array();
	$fail = array();
	try {
		$say( 'OPS11 · medición LOCAL en MySQL desechable (no es producción) · perfil ' . $o['profile'] . ' · semilla ' . $o['seed'] . ' · plan ' . substr( $plan['hash'], 0, 12 ) . ' · ' . $plan['unique'] . ' avisos' );
		for ( $rep = 1; $rep <= (int) $o['reps']; ++$rep ) {
			$r      = ops11_rep( $conn, $o, $plan, $rep, $scratch );
			$reps[] = $r;
			foreach ( $r['checks'] as $c ) {
				$say( ( $c['ok'] ? 'PASS' : 'FAIL' ) . ' r' . $rep . ' ' . $c['name'] . ' · ' . $c['detail'] );
				if ( ! $c['ok'] ) {
					$fail[] = 'r' . $rep . ': ' . $c['name'];
				}
			}
			$m = $r['metrics'];
			$say( sprintf( 'r%d acuse p50/p95 %s/%s ms · ráfaga %s ms · turno normal p50/p95 %s/%s ms · turno al reanudar p50/p95 %s/%s ms · hilo extenso p95 %s ms', $rep, $m['ack_ms']['p50'], $m['ack_ms']['p95'], $m['burst_ack_ms']['p95'] ?? '-', $m['turn_ms_normal']['p50'], $m['turn_ms_normal']['p95'], $m['turn_ms_resume']['p50'], $m['turn_ms_resume']['p95'], $m['history_detail_ms']['p95'] ?? '-' ) );
			$say( sprintf( 'r%d cola: pendientes máx. A/B/C %d/%d/%d · vaciado A/C %s/%s s · memoria máx. %s MB · consultas MySQL %d · esperas de bloqueo %d', $rep, $m['queue']['A']['pending_max'], $m['queue']['B']['pending_max'], $m['queue']['C']['pending_max'], $m['drain_s']['A'] ?? '-', $m['drain_s']['C'] ?? '-', max( $m['mem_peak_mb'] ?: array( 0 ) ), $m['mysql']['questions'], $m['mysql']['row_lock_waits'] ) );
		}
		if ( count( $reps ) > 1 ) {
			$same = count( array_unique( array_map( static fn( array $r ): string => json_encode( array( $r['counts']['unique_events'], $r['counts']['customer_new'], $r['counts']['threads'] ) ), $reps ) ) ) === 1;
			$say( ( $same ? 'PASS' : 'FAIL' ) . ' repetir desde un estado limpio da los mismos avisos, mensajes de clienta e hilos' );
			if ( ! $same ) {
				$fail[] = 'repetición';
			}
		}
	} finally {
		foreach ( glob( $scratch . '/*/*/*' ) ?: array() as $f ) {
			@unlink( $f );
		}
		foreach ( array_merge( glob( $scratch . '/*/*' ) ?: array(), glob( $scratch . '/*' ) ?: array(), array( $scratch ) ) as $d ) {
			@rmdir( $d );
		}
	}
	// Objetivos del plan (perfil completo) o guardas holgadas (corto). Sobre el peor valor de las repeticiones.
	$lim    = 'full' === $o['profile'] ? OPS11_TARGETS : OPS11_GUARDS;
	$worst  = static fn( callable $f ): ?float => array() === $reps ? null : max( array_map( static fn( array $r ): float => (float) ( $f( $r['metrics'] ) ?? INF ), $reps ) );
	$limits = array(
		ops11_limit( 'acuse p95 (ms)', $worst( static fn( array $m ) => $m['ack_ms']['p95'] ), $lim['ack_p95_ms'] ),
		ops11_limit( 'hilo extenso p95 (ms)', (int) $o['history'] > 0 && (int) $o['panels'] > 0 ? $worst( static fn( array $m ) => $m['history_detail_ms']['p95'] ) : 0.0, $lim['history_p95_ms'] ),
		ops11_limit( 'turno con operación normal p95 (ms)', $worst( static fn( array $m ) => $m['turn_ms_normal']['p95'] ), $lim['turn_p95_ms'] ),
		ops11_limit( 'memoria pico por proceso (MB)', $worst( static fn( array $m ) => max( $m['mem_peak_mb'] ?: array( 0 ) ) ), $lim['mem_mb'] ),
	);
	foreach ( $limits as $l ) {
		$say( ( $l['ok'] ? 'OK  ' : 'PEND' ) . ' ' . ( 'full' === $o['profile'] ? 'objetivo' : 'guarda' ) . ' ' . $l['name'] . ': ' . ( $l['value'] ?? '-' ) . ' ≤ ' . $l['limit'] );
	}
	$report = array(
		'tool'     => 'OPS11 ops11-load.php',
		'warning'  => 'Medición local en un equipo de desarrollo con MySQL desechable (tmpfs). No representa producción ni staging.',
		'php'      => PHP_VERSION,
		'os'       => PHP_OS_FAMILY,
		'params'   => array_diff_key( $o, array( 'json' => 1, 'quiet' => 1 ) ),
		'plan'     => array( 'hash' => $plan['hash'], 'unique_events' => $plan['unique'] ),
		'reps'     => $reps,
		'limits'   => $limits,
		'failures' => $fail,
	);
	if ( '' !== (string) ( $o['json'] ?? '' ) ) {
		file_put_contents( (string) $o['json'], json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}
	$say( array() === $fail ? 'OPS11: integridad correcta en ' . count( $reps ) . ' repeticiones.' : 'OPS11 FALLÓ: ' . implode( '; ', $fail ) );
	return array() === $fail ? 0 : 1;
}

// ------------------------------------------------------------------ arranque

$opts = array();
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( preg_match( '/^--([a-z-]+)(?:=(.*))?$/Ds', $arg, $m ) ) {
		$opts[ $m[1] ] = $m[2] ?? '1';
	} else {
		fwrite( STDERR, "Argumento no reconocido.\n" );
		exit( 2 );
	}
}
if ( isset( $opts['child'] ) ) {
	try {
		exit( ops11_child_main( $opts ) );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'hijo ' . $opts['child'] . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
		exit( 1 );
	}
}
$profile = 'full' === ( $opts['profile'] ?? 'short' ) ? 'full' : 'short';
$params  = array( 'profile' => $profile, 'json' => (string) ( $opts['json'] ?? '' ), 'quiet' => isset( $opts['quiet'] ), 'plan-only' => isset( $opts['plan-only'] ) );
foreach ( OPS11_LIMITS as $key => [ $min, $max ] ) {
	$value = $opts[ $key ] ?? OPS11_PROFILES[ $profile ][ $key ];
	if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < $min || (int) $value > $max ) {
		fwrite( STDERR, "--{$key} debe ser un entero entre {$min} y {$max}.\n" );
		exit( 2 );
	}
	$params[ $key ] = (int) $value;
}
if ( $params['think-max'] < $params['think-min'] ) {
	fwrite( STDERR, "--think-max no puede ser menor que --think-min.\n" );
	exit( 2 );
}
try {
	exit( ops11_main( $params ) );
} catch ( Throwable $e ) {
	fwrite( STDERR, 'OPS11: ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	exit( 1 );
}

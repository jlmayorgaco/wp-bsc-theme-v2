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

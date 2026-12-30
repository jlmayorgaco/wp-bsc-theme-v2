<?php
/**
 * Sesión, alcance y recibos de comandos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Admin\TeamPolicy;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/** Protege las operaciones y conserva sus resultados en la transacción local. */
final class RequestGuard {
	/**
	 * Tabla de recibos de comando del sitio.
	 *
	 * @var string
	 */
	private readonly string $events;

	/**
	 * Conecta la autorización y el registro cifrado de comandos.
	 *
	 * @param TeamPolicy $policy Política vigente de equipo.
	 * @param wpdb       $db Conexión compartida.
	 * @param UnitOfWork $work Transacción compartida con el comando.
	 * @param Encryption $encryption Cifrado y huellas.
	 * @throws InvalidArgumentException Si la conexión o prefijo son inválidos.
	 */
	public function __construct(
		private readonly TeamPolicy $policy,
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $encryption
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $db->prefix )
			|| strlen( $db->prefix . 'bsc_chat_events' ) > 64 ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->events = $db->prefix . 'bsc_chat_events';
	}

	/**
	 * Exige cookie autenticada y nonce de la sesión REST.
	 *
	 * @param string $nonce Cabecera X-WP-Nonce.
	 * @throws Errors Si la sesión o nonce no son válidos.
	 */
	public function actor( string $nonce ): int {
		if ( ! function_exists( 'wp_validate_auth_cookie' ) || ! function_exists( 'get_current_user_id' )
			|| ! function_exists( 'wp_verify_nonce' ) || '' === $nonce ) {
			throw new Errors( 'unauthenticated' );
		}
		$user = get_current_user_id();
		if ( $user < 1 || wp_validate_auth_cookie( '', 'logged_in' ) !== $user || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			throw new Errors( 'unauthenticated' );
		}
		return $user;
	}

	/**
	 * Exige la capacidad de la ruta antes de mirar la petición o el objeto (SEC05, QA07-H02).
	 *
	 * Sin la capacidad la respuesta es siempre la misma: no depende de si el cuerpo es válido ni de si el objeto existe.
	 *
	 * @param int    $user Actor autenticado.
	 * @param string $capability Capacidad de la operación.
	 * @throws Errors Si la persona no tiene la capacidad.
	 */
	public function require_capability( int $user, string $capability ): void {
		if ( ! $this->policy->holds( $user, $capability ) ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Comprueba el ámbito obtenido del servidor.
	 *
	 * @param int      $user Actor autenticado.
	 * @param string   $capability Capacidad de la operación.
	 * @param int      $account Cuenta del objeto.
	 * @param int      $team Equipo del objeto.
	 * @param string   $channel Canal del objeto.
	 * @param int|null $assignee Responsable del objeto.
	 * @throws Errors Si el acceso ya no está permitido.
	 */
	public function authorize( int $user, string $capability, int $account, int $team, string $channel, ?int $assignee ): void {
		if ( ! $this->policy->allows( $user, $capability, $account, $team, $channel, $assignee ) ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Comprueba la toma de un hilo disponible o ya asignado al actor.
	 *
	 * @param int      $user Actor.
	 * @param int      $account Cuenta.
	 * @param int      $team Equipo.
	 * @param string   $channel Canal.
	 * @param string   $state Estado actual.
	 * @param int|null $assignee Responsable actual.
	 * @throws Errors Si el actor no puede tomar el hilo.
	 */
	public function authorize_take( int $user, int $account, int $team, string $channel, string $state, ?int $assignee ): void {
		if ( $user === $assignee ) {
			$this->authorize( $user, 'bsc_chat_reply', $account, $team, $channel, $assignee );
		} elseif ( ! $this->policy->can_take( $user, $account, $team, $channel, $state, $assignee ) ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Comprueba el supervisor y el destinatario.
	 *
	 * @param int    $user Actor.
	 * @param int    $target Destinatario.
	 * @param int    $account Cuenta.
	 * @param int    $team Equipo.
	 * @param string $channel Canal.
	 * @throws Errors Si el destino o supervisor carecen de acceso.
	 */
	public function authorize_assign( int $user, int $target, int $account, int $team, string $channel ): void {
		if ( ! $this->policy->can_assign( $user, $target, $account, $team, $channel ) ) {
			throw new Errors( 'forbidden' );
		}
	}

	/**
	 * Ejecuta únicamente trabajo local y guarda su resultado junto con los efectos.
	 *
	 * El autorizador debe consultar el estado vigente y lanzar ante denegación.
	 * El comando usa la misma conexión y no puede realizar transporte externo.
	 *
	 * @param int                 $actor Usuario autenticado.
	 * @param string              $route Ruta concreta validada.
	 * @param string              $method Método HTTP.
	 * @param string              $key UUID de idempotencia.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param callable():void     $authorize Autorización vigente del objeto.
	 * @param callable            $command Comando local con salida pública.
	 * @phpstan-param callable():array{status:int,data:array<string,mixed>} $command
	 * @return array{status:int,data:array<string,mixed>} Resultado confirmado.
	 * @throws Errors Si hay conflicto o falta autorización.
	 */
	public function command( int $actor, string $route, string $method, string $key, #[SensitiveParameter] array $body, callable $authorize, callable $command ): array {
		$authorize();
		if ( $actor < 1 || ! Routes::uuid( $key ) || ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true )
			|| ! str_starts_with( $route, '/bsc-chat/v1/' ) || strlen( $route ) > 256 ) {
			throw new Errors( 'invalid_request' );
		}
		$body     = self::canonical( $body );
		$route    = strtolower( rtrim( $route, '/' ) );
		$json     = wp_json_encode( $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
		$lookup   = bin2hex( $this->encryption->fingerprint( wp_json_encode( array( $actor, $route, $method, strtolower( $key ) ), JSON_THROW_ON_ERROR ), 'http_command_key' ) );
		$digest   = bin2hex( $this->encryption->fingerprint( $json, 'http_command_body' ) );
		$previous = $this->db->suppress_errors( true );
		try {
			return $this->work->run(
				function () use ( $authorize, $command, $actor, $lookup, $digest ): array {
					$authorize();
					$id         = wp_generate_uuid4();
					$connection = $this->work->connection_id();
					$sql        = $this->db->prepare(
						"INSERT INTO `{$this->events}` (id,dedupe_key,kind,actor_id,body_digest,state,received_at) SELECT %s,UNHEX(%s),'http_command',%d,UNHEX(%s),'pending',UTC_TIMESTAMP(6) WHERE CONNECTION_ID() = {$connection} ON DUPLICATE KEY UPDATE id=id",
						$id,
						$lookup,
						$actor,
						$digest
					);
					if ( false === $this->db->query( $sql ) ) {
						throw new RuntimeException( 'receipt_write_failed' );
					}
					$row = $this->db->get_row(
						$this->db->prepare(
							"SELECT id,HEX(body_digest) AS digest,payload_cipher,state FROM `{$this->events}` WHERE dedupe_key=UNHEX(%s) AND CONNECTION_ID() = {$connection} FOR UPDATE",
							$lookup
						),
						ARRAY_A
					);
					if ( ! is_array( $row ) || ! isset( $row['id'], $row['digest'], $row['state'] ) ) {
						throw new RuntimeException( 'receipt_read_failed' );
					}
					$authorize();
					if ( ! hash_equals( strtolower( $row['digest'] ), $digest ) ) {
						throw new Errors( 'conflict' );
					}
					if ( $id !== $row['id'] ) {
						if ( 'complete' !== $row['state'] || ! is_string( $row['payload_cipher'] ) ) {
							throw new RuntimeException( 'receipt_incomplete' );
						}
						$result = json_decode( $this->encryption->decrypt( $row['payload_cipher'], 'http_receipt:' . $lookup ), true, 512, JSON_THROW_ON_ERROR );
						if ( ! is_array( $result ) || ! isset( $result['status'], $result['data'] ) || ! is_int( $result['status'] ) || ! is_array( $result['data'] ) ) {
							throw new RuntimeException( 'receipt_invalid' );
						}
						return $result;
					}
					$result  = $command();
					$cipher  = $this->encryption->encrypt( wp_json_encode( $result, JSON_THROW_ON_ERROR ), 'http_receipt:' . $lookup );
					$updated = $this->db->query(
						$this->db->prepare(
							"UPDATE `{$this->events}` SET payload_cipher=%s,state='complete' WHERE id=%s AND state='pending' AND CONNECTION_ID() = {$connection}",
							$cipher,
							$id
						)
					);
					if ( 1 !== $updated ) {
						throw new RuntimeException( 'receipt_update_failed' );
					}
					return $result;
				}
			);
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	/**
	 * Ordena claves de objetos sin alterar el orden de listas.
	 *
	 * @param array<mixed> $value Datos validados.
	 * @return array<mixed> Datos canónicos.
	 */
	private static function canonical( array $value ): array {
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		foreach ( $value as &$item ) {
			if ( is_array( $item ) ) {
				$item = self::canonical( $item );
			}
		}
		unset( $item );
		return $value;
	}
}

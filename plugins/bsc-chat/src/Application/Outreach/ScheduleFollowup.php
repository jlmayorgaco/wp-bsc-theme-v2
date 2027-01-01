<?php
/**
 * Agenda borradores de contacto y reevalúa al vencer.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\FollowupStore;
use DateTimeImmutable;

/** Coordina la agenda bajo bloqueo transaccional. */
final readonly class ScheduleFollowup {
	/**
	 * Recibe reloj, política de contacto y agenda.
	 *
	 * @param FollowupStore $store Agenda duradera.
	 * @param Clock         $clock Reloj UTC.
	 * @param ContactPolicy $policy Política de contacto.
	 * @param bool          $require_fresh Exige caducidad explícita en los hechos de CNX01.
	 */
	public function __construct( private FollowupStore $store, private Clock $clock, private ContactPolicy $policy, private bool $require_fresh = false ) {}

	/**
	 * Registra un borrador con clave estable.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param array<string,mixed>                        $job Trabajo construido por el servidor.
	 * @param string                                     $key Clave estable.
	 * @throws OperationRejected Si el trabajo es inválido o la clave se reutiliza.
	 * @return array<string,mixed> Trabajo interno.
	 */
	public function handle( array $scope, array $job, string $key ): array {
		if ( $scope['account'] < 1 || $scope['team'] < 1 || '' === $key || strlen( $key ) > 128 || ! isset( $job['id'], $job['thread_id'], $job['purpose'], $job['due_at'] )
			|| ! is_string( $job['id'] ) || ! is_string( $job['thread_id'] ) || ! is_string( $job['due_at'] )
			|| ! self::uuid( $job['id'] ) || ! self::uuid( $job['thread_id'] )
			|| ! in_array( $job['purpose'], array( 'cart', 'replenish', 'payment', 'shipping', 'review', 'seat_notice' ), true )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $job['due_at'] )
			|| false === strtotime( $job['due_at'] )
			|| ! in_array( $scope['channel'], array( 'whatsapp', 'instagram' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$date   = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $job['due_at'] );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $date || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$job                  = array_intersect_key( $job, array_flip( array( 'id', 'thread_id', 'purpose', 'due_at' ) ) );
		$job['purpose_class'] = in_array( $job['purpose'], array( 'payment', 'shipping', 'seat_notice' ), true ) ? 'service' : 'marketing';
		$parts                = array( (string) $scope['account'], (string) $scope['team'], $scope['channel'], $job['thread_id'], $job['purpose'], $job['due_at'] );
		$bytes                = '';
		foreach ( $parts as $part ) {
			$bytes .= pack( 'N', strlen( $part ) ) . $part;
		}
		$fingerprint = hash( 'sha256', $bytes );
		return $this->store->transaction(
			function () use ( $scope, $job, $key, $fingerprint ): array {
				$existing = $this->store->by_key( $scope, $key );
				if ( null !== $existing ) {
					if ( ! hash_equals( (string) ( $existing['fingerprint'] ?? '' ), $fingerprint ) ) {
						throw new OperationRejected( 'conflict' );
					}
					return $existing;
				}
				if ( null !== $this->store->find( $scope, $job['id'] ) ) {
					throw new OperationRejected( 'conflict' );
				}
				$rules                = $this->store->rules( $scope );
				$job['channel']       = $scope['channel'];
				if ( $this->require_fresh ) {
					// El instante proviene del reloj del servidor y se conserva al repetir el comando.
					$job['scheduled_at'] = $this->clock->now()->getTimestamp();
				}
				$job['status']        = 'scheduled';
				$job['reason']        = 'draft';
				$job['version']       = 1;
				$job['rules_version'] = $rules['version'] ?? null;
				$job['command_key']   = $key;
				$job['fingerprint']   = $fingerprint;
				$this->store->save_job( $scope, $job );
				return $job;
			}
		);
	}

	/**
	 * Comprueba el formato del identificador.
	 *
	 * @param string $id Identificador canónico.
	 */
	private static function uuid( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id );
	}

	/**
	 * Reevalúa un trabajo vencido antes de entregarlo al transporte.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Trabajo.
	 * @return array<string,mixed> Trabajo actualizado.
	 * @throws OperationRejected Si no existe o aún no vence.
	 */
	public function due( array $scope, string $id ): array {
		return $this->store->transaction(
			function () use ( $scope, $id ): array {
				$job = $this->store->find( $scope, $id );
				if ( null === $job ) {
					throw new OperationRejected( 'not_found' );
				}
				if ( ! in_array( $job['status'] ?? null, array( 'scheduled', 'held' ), true ) ) {
					return $job;
				}
				$due = strtotime( (string) ( $job['due_at'] ?? '' ) );
				$now = $this->clock->now()->getTimestamp();
				if ( false === $due || $due > $now ) {
					throw new OperationRejected( 'not_due' );
				}
				$rules = $this->store->rules( $scope );
				$facts = $this->store->evidence( $scope, $job );
				// La lectura puede tardar. El reloj se vuelve a consultar antes de decidir.
				$now = $this->clock->now()->getTimestamp();
				$fresh = is_int( $facts['expires_at'] ?? null ) && $facts['expires_at'] > $now;
				$reason = $this->require_fresh && ! $fresh ? 'evidence_missing' : $this->policy->decide( $job, $facts, $rules, $now );
				$status = 'allowed' === $reason ? 'held' : 'blocked';
				if ( ( $job['status'] ?? null ) === $status && ( $job['reason'] ?? null ) === $reason
					&& ( $rules['version'] ?? null ) === ( $job['rules_version'] ?? null ) ) {
					return $job;
				}
				$job['status']        = $status;
				$job['reason']        = $reason;
				$job['rules_version'] = $rules['version'] ?? null;
				$job['version']       = (int) $job['version'] + 1;
				$this->store->save_job( $scope, $job );
				return $job;
			}
		);
	}

	/**
	 * Registra en la agenda lo que respondió el transporte. Solo un trabajo retenido (`held`) admite cierre.
	 *
	 * Sin este cierre un contacto ya enviado seguía retenido y ocupaba el cupo de promociones de la persona sin límite.
	 * `sent` deja de ocuparlo al pasar la ventana semanal. Cualquier respuesta que no sea un éxito o un fallo claro queda
	 * `uncertain`: sigue ocupando el cupo y no se reenvía hasta conciliar. `failed` y `aborted` conservan la retención para
	 * reintentar el mismo trabajo, sin crear otro.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param string                                     $id Trabajo.
	 * @param string                                     $outcome `sent`, `failed`, `aborted` o `ambiguous`.
	 * @return string `sent`, `uncertain`, `released` o `not_held`.
	 */
	public function settle( array $scope, string $id, string $outcome ): string {
		return $this->store->transaction(
			function () use ( $scope, $id, $outcome ): string {
				$job = $this->store->find( $scope, $id );
				if ( null === $job || 'held' !== ( $job['status'] ?? null ) ) {
					return 'not_held';
				}
				if ( 'failed' === $outcome || 'aborted' === $outcome ) {
					return 'released';
				}
				$job['status'] = 'sent' === $outcome ? 'sent' : 'uncertain';
				$job['reason'] = 'sent' === $outcome ? 'delivered' : 'reconcile';
				$job['version'] = (int) $job['version'] + 1;
				$this->store->save_job( $scope, $job );
				return $job['status'];
			}
		);
	}

	/**
	 * Cierra una reserva de reposición si la suscripción dejó de ser válida.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito del canal.
	 * @param string                                     $id Suscripción y trabajo vinculados.
	 * @param string                                     $reason Causa del cierre.
	 */
	public function cancel_restock( array $scope, string $id, string $reason ): void {
		$this->store->transaction(
			function () use ( $scope, $id, $reason ): void {
				$job = $this->store->find( $scope, $id );
				if ( null === $job || 'replenish' !== $job['purpose'] || ! in_array( $job['status'], array( 'scheduled', 'held', 'blocked' ), true ) ) {
					return;
				}
				$job['status'] = 'cancelled';
				$job['reason'] = 'withdrawal' === $reason ? 'permission_missing' : 'commerce_changed';
				++$job['version'];
				$this->store->save_job( $scope, $job );
			}
		);
	}
}

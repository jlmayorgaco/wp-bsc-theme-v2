<?php
/**
 * Adaptador REST de las preferencias y suscripciones de avisos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Infrastructure\Db\NotifyStore;
use Closure;
use InvalidArgumentException;

/**
 * Cada persona gestiona solo sus propios avisos: nunca recibe el identificador de otra en el cuerpo.
 *
 * Las rutas se declaran en `routes/notify.php` y este controlador las conecta con `bind()`.
 */
final readonly class NotifyController {
	/**
	 * Recibe el almacén y los datos públicos del cliente de avisos.
	 *
	 * @param NotifyStore $store Preferencias y suscripciones.
	 * @param Closure     $now Segundos Unix: () => int.
	 * @param int         $account Cuenta autorizada.
	 * @param int         $team Equipo autorizado.
	 * @param string      $channel Canal que acota la autorización.
	 * @param string|null $public_key Clave pública del servidor para suscribirse, o null si no hay.
	 * @param string      $worker_url Dirección del service worker con la bandeja en `?inbox=`.
	 */
	public function __construct( private NotifyStore $store, private Closure $now, private int $account, private int $team, private string $channel, private ?string $public_key, private string $worker_url ) {}

	/**
	 * Registra las cuatro rutas. Cada persona actúa solo sobre sí misma: el ámbito no trae responsable ajeno.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn( int $user ): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => $user,
		);
		$identity = static fn( array $data ): array => $data;
		$routes->bind( 'Notify_status', $scope, $this->status( ... ), $identity, $identity );
		$routes->bind( 'Notify_preferences', $scope, $this->preferences( ... ), $identity, $identity );
		$routes->bind( 'Notify_subscribe', $scope, $this->subscribe( ... ), $identity, $identity );
		$routes->bind( 'Notify_unsubscribe', $scope, $this->unsubscribe( ... ), $identity, $identity );
	}

	/**
	 * Estado de los avisos de la persona.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado.
	 * @param array<string,mixed> $query Consulta validada.
	 * @return array<string,mixed>
	 */
	public function status( int $actor, array $params, array $body, array $query ): array {
		return $this->state( $actor );
	}

	/**
	 * Activa, silencia o ajusta los medios de aviso.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado: enabled, push y mail.
	 * @param array<string,mixed> $query Consulta validada.
	 * @return array<string,mixed>
	 */
	public function preferences( int $actor, array $params, array $body, array $query ): array {
		$this->store->save_preferences( $actor, $body['enabled'], $body['push'], $body['mail'], (int) ( $this->now )() );
		return $this->state( $actor );
	}

	/**
	 * Guarda el dispositivo de la persona.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado: endpoint, p256dh y auth.
	 * @param array<string,mixed> $query Consulta validada.
	 * @return array<string,mixed>
	 * @throws Errors Si el dispositivo no es válido o alcanzó el máximo.
	 */
	public function subscribe( int $actor, array $params, array $body, array $query ): array {
		try {
			$saved = $this->store->subscribe( $actor, $body['endpoint'], $body['p256dh'], $body['auth'], (int) ( $this->now )() );
		} catch ( InvalidArgumentException $error ) {
			throw new Errors( 'invalid_request' );
		}
		if ( ! $saved ) {
			throw new Errors( 'conflict' );
		}
		return $this->state( $actor );
	}

	/**
	 * Retira el dispositivo de la persona.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores de la ruta.
	 * @param array<string,mixed> $body Cuerpo validado: endpoint.
	 * @param array<string,mixed> $query Consulta validada.
	 * @return array{removed:bool}
	 */
	public function unsubscribe( int $actor, array $params, array $body, array $query ): array {
		return array( 'removed' => $this->store->unsubscribe( $actor, $body['endpoint'] ) );
	}

	/**
	 * Proyección pública del estado de la persona.
	 *
	 * @param int $actor Persona autenticada.
	 * @return array{enabled:bool,push:bool,mail:bool,subscriptions:int,max_subscriptions:int,public_key:string|null,worker_url:string}
	 */
	private function state( int $actor ): array {
		return $this->store->preferences( $actor ) + array(
			'subscriptions'     => $this->store->subscriptions( $actor ),
			'max_subscriptions' => NotifyStore::MAX_SUBSCRIPTIONS,
			'public_key'        => $this->public_key,
			'worker_url'        => $this->worker_url,
		);
	}
}

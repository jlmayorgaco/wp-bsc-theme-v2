<?php
/**
 * Adaptador REST de campañas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\BuildAudience;
use BSC\Chat\Application\Outreach\ScheduleCampaign;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\CampaignLimits;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Ports\CampaignEditor;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Rutas declaradas en `routes/campaigns.php`, conectadas con {@see self::bind()}. El ámbito (cuenta, equipo y canal) lo
 * fija el módulo; el cuerpo nunca nombra a una persona: la audiencia sale del segmento y de la autorización vigente. Las
 * respuestas no incluyen identidades, hilos ni cuentas de tienda de las personas, solo conteos y motivos.
 *
 * Toda orden que cambia una campaña lleva la versión que la persona vio. La prueba de envío nunca contacta a un proveedor: va al
 * depósito local que entrega el módulo.
 */
final readonly class CampaignsController {
	/** Bloqueos de programación que se responden como conflicto; el detalle se consulta en la vista previa. */
	private const GATES = array( 'send_at_past', 'budget_missing', 'limit_missing', 'limit_exceeded', 'budget_exceeded', 'template_missing', 'template_not_approved', 'template_changed', 'control_invalid', 'approval_unavailable' );

	/**
	 * Inyecta los casos de uso y el ámbito fijo del canal de campañas.
	 *
	 * @param CampaignStore    $store Campañas.
	 * @param BuildAudience    $builder Armado de la audiencia.
	 * @param ScheduleCampaign $planner Programación, avance y cancelación.
	 * @param Clock            $clock Reloj UTC.
	 * @param int              $account Cuenta autorizada.
	 * @param int              $team Equipo autorizado.
	 * @param callable|null    $results `fn( array $scope, string $campaign_id ): array` (OPS05). Sin él, `Campaigns_results` no se conecta.
	 * @param CampaignLimits|null $limits Presupuesto y tope, solo para mostrar el costo en la vista previa.
	 * @param callable|null    $sink `fn( array $scope, string $text ): bool` depósito local de pruebas. Sin él, `Campaigns_test` no se conecta.
	 */
	public function __construct(
		private CampaignStore $store,
		private BuildAudience $builder,
		private ScheduleCampaign $planner,
		private Clock $clock,
		private int $account,
		private int $team,
		private ?\Closure $results = null,
		private ?CampaignLimits $limits = null,
		private ?\Closure $sink = null
	) {}

	/**
	 * Registra las operaciones.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn( int $user ): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => Campaign::CHANNEL,
			'assignee' => $user,
		);
		$identity = static fn( array $data ): array => $data;
		foreach ( array( 'list', 'get', 'create', 'audience', 'schedule', 'cancel', 'update', 'lifecycle', 'preview' ) as $action ) {
			$routes->bind( 'Campaigns_' . $action, $scope, $this->$action( ... ), $identity, $identity );
		}
		if ( null !== $this->results ) {
			$routes->bind( 'Campaigns_results', $scope, $this->results( ... ), $identity, $identity );
		}
		if ( null !== $this->sink ) {
			$routes->bind( 'Campaigns_test', $scope, $this->test( ... ), $identity, $identity );
		}
	}

	/**
	 * Lista las campañas.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta: `status` y `limit`.
	 * @return array{items:list<array<string,mixed>>}
	 * @throws Errors Si el filtro o el máximo no son válidos.
	 */
	public function list( int $actor, array $params, array $body, array $query = array() ): array {
		$state = $query['status'] ?? null;
		$limit = isset( $query['limit'] ) ? (int) $query['limit'] : 25;
		if ( ( null !== $state && ! in_array( $state, Campaign::STATES, true ) ) || $limit < 1 || $limit > 100 ) {
			throw new Errors( 'invalid_request' );
		}
		return array( 'items' => array_map( $this->view( ... ), $this->store->list( $this->scope(), $state, $limit ) ) );
	}

	/**
	 * Una campaña, con el conteo de su audiencia por estado.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws Errors Si no existe.
	 */
	public function get( int $actor, array $params, array $body, array $query = array() ): array {
		$campaign = $this->store->find( $this->scope(), (string) $params['campaign_id'] );
		if ( null === $campaign ) {
			throw new Errors( 'not_found' );
		}
		$counts = array();
		foreach ( $this->store->members( $this->scope(), $campaign->id ) as $member ) {
			$counts[ $member['state'] ] = ( $counts[ $member['state'] ] ?? 0 ) + 1;
		}
		ksort( $counts );
		return $this->view( $campaign ) + array( 'members' => $counts );
	}

	/**
	 * Crea una campaña en borrador.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores.
	 * @param array<string,mixed> $body Cuerpo: `name`, `kind`, `days`, `product_id`, `category_id`, `body` y `send_at`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws Errors Si el contenido, el segmento o la hora no son válidos.
	 * @throws InvalidArgumentException Si la hora no tiene el formato esperado.
	 */
	public function create( int $actor, array $params, array $body, array $query = array() ): array {
		try {
			$segment = new Segment( $body['kind'], $body['days'], $body['product_id'] ?? null, $body['category_id'] ?? null );
			self::no_placeholders( $body['body'] );
			$campaign = Campaign::create( self::uuid(), $this->team, $this->account, $body['name'], $segment, $body['body'], self::instant( $body['send_at'] ), $actor, $this->clock->now()->getTimestamp() );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		}
		$this->store->transaction( fn() => $this->store->insert( $campaign ) );
		return $this->view( $campaign );
	}

	/**
	 * Arma la audiencia.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version` observada.
	 * @param array<string,mixed> $query Consulta.
	 * @return array{status:string,size:int,truncated:bool,campaign:array<string,mixed>}
	 * @throws OperationRejected Si no existe, cambió o no admite audiencia.
	 */
	public function audience( int $actor, array $params, array $body, array $query = array() ): array {
		$this->expect( (string) $params['campaign_id'], (int) $body['version'] );
		$result             = $this->builder->handle( $this->scope(), (string) $params['campaign_id'] );
		$result['campaign'] = $this->public( $result['campaign'] );
		return $result;
	}

	/**
	 * Programa un contacto por persona.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version` observada.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si no existe, cambió o no tiene audiencia.
	 */
	public function schedule( int $actor, array $params, array $body, array $query = array() ): array {
		$this->expect( (string) $params['campaign_id'], (int) $body['version'], true );
		$result             = $this->gated( fn(): array => $this->planner->schedule( $this->scope(), (string) $params['campaign_id'], (int) $body['version'] ) );
		$result['campaign'] = $this->public( $result['campaign'] );
		return $result;
	}

	/**
	 * Edita el contenido. La campaña vuelve a borrador: hay que armar y revisar la audiencia otra vez.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version`, `name`, `kind`, `days`, `product_id`, `category_id`, `body` y `send_at`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws Errors Si no existe, cambió, ya no se puede editar o el contenido no es válido.
	 */
	public function update( int $actor, array $params, array $body, array $query = array() ): array {
		$editor = $this->store instanceof CampaignEditor ? $this->store : throw new Errors( 'unavailable' );
		$id     = (string) $params['campaign_id'];
		return $this->store->transaction(
			function () use ( $editor, $id, $body ): array {
				$current = $this->current( $id, (int) $body['version'] );
				try {
					$segment = new Segment( $body['kind'], $body['days'], $body['product_id'] ?? null, $body['category_id'] ?? null );
					self::no_placeholders( $body['body'] );
					$next = $current->revised( $body['name'], $segment, $body['body'], self::instant( $body['send_at'] ), $this->clock->now()->getTimestamp() );
				} catch ( InvalidArgumentException $error ) {
					throw new Errors( 'invalid_transition' === $error->getMessage() ? 'conflict' : 'invalid_request' );
				}
				$editor->revise( $next, $current->version );
				return $this->view( $next );
			}
		);
	}

	/**
	 * Pausa, reanuda, reprograma, archiva o duplica.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version`, `action` y, al reprogramar, `send_at`.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed> Siempre con `status` y `campaign`.
	 * @throws Errors Si la orden no es válida o el estado no la admite.
	 */
	public function lifecycle( int $actor, array $params, array $body, array $query = array() ): array {
		$id      = (string) $params['campaign_id'];
		$version = (int) $body['version'];
		$result  = match ( $body['action'] ) {
			'pause'      => $this->planner->pause( $this->scope(), $id, $version ),
			'resume'     => $this->gated( fn(): array => $this->planner->resume( $this->scope(), $id, $version ) ),
			'reschedule' => $this->reschedule( $id, $version, $body['send_at'] ?? null ),
			'archive'    => $this->archive( $id, $version ),
			'duplicate'  => $this->duplicate( $actor, $id, $version ),
			default      => throw new Errors( 'invalid_request' ),
		};
		$result['campaign'] = $this->public( $result['campaign'] );
		return $result;
	}

	/**
	 * Lo que pasaría al programar: audiencia, exclusiones, control, destinatarios, costo y bloqueo. No escribe nada.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si no existe o no tiene audiencia armada.
	 */
	public function preview( int $actor, array $params, array $body, array $query = array() ): array {
		$preview = $this->planner->preview( $this->scope(), (string) $params['campaign_id'] );
		return $preview + array(
			'estimated_cost' => $this->limits?->estimate( $preview['recipients'] ),
			'budget'         => $this->limits?->budget,
			'max_recipients' => $this->limits?->max_recipients,
		);
	}

	/**
	 * Deja el texto en el depósito local de pruebas. No hay ningún envío.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version` observada.
	 * @param array<string,mixed> $query Consulta.
	 * @return array{status:string,destination:string,body:string}
	 * @throws Errors Si no existe, cambió, está archivada o el depósito falla.
	 */
	public function test( int $actor, array $params, array $body, array $query = array() ): array {
		$campaign = $this->current( (string) $params['campaign_id'], (int) $body['version'] );
		if ( Campaign::ARCHIVED === $campaign->state ) {
			throw new Errors( 'conflict' );
		}
		if ( null === $this->sink || true !== ( $this->sink )( $this->scope(), $campaign->body ) ) {
			throw new Errors( 'unavailable' );
		}
		return array(
			'status'      => 'captured',
			'destination' => 'local_sink',
			'body'        => $campaign->body,
		);
	}

	/**
	 * Cancela la campaña y sus contactos abiertos.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo: `version` observada.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si no existe o cambió.
	 */
	public function cancel( int $actor, array $params, array $body, array $query = array() ): array {
		$this->expect( (string) $params['campaign_id'], (int) $body['version'], true );
		$result             = $this->planner->cancel( $this->scope(), (string) $params['campaign_id'] );
		$result['campaign'] = $this->public( $result['campaign'] );
		return $result;
	}

	/**
	 * Resultados de la campaña frente a su grupo de control, sin cifras inventadas.
	 *
	 * @param int                 $actor Persona autenticada.
	 * @param array<string,mixed> $params Marcadores: `campaign_id`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param array<string,mixed> $query Consulta.
	 * @return array<string,mixed>
	 * @throws Errors Si el cálculo no está conectado.
	 */
	public function results( int $actor, array $params, array $body, array $query = array() ): array {
		if ( null === $this->results ) {
			throw new Errors( 'unavailable' );
		}
		return ( $this->results )( $this->scope(), (string) $params['campaign_id'] );
	}

	/**
	 * Exige que la versión observada sea la vigente (nadie cambió la campaña entre tanto). Cancelar y programar de nuevo una
	 * campaña ya en ese estado se tolera: son idempotentes.
	 *
	 * @param string $id Campaña.
	 * @param int    $version Versión observada.
	 * @param bool   $idempotent Si repetir sobre el estado final es válido.
	 * @throws OperationRejected `not_found` o `conflict`.
	 */
	private function expect( string $id, int $version, bool $idempotent = false ): void {
		$current = $this->store->find( $this->scope(), $id );
		if ( null === $current ) {
			throw new OperationRejected( 'not_found' );
		}
		$final = $idempotent && in_array( $current->state, array( Campaign::SCHEDULED, Campaign::CANCELLED ), true );
		if ( $current->version !== $version && ! $final ) {
			throw new OperationRejected( 'conflict' );
		}
	}

	/**
	 * Convierte los bloqueos de programación en un conflicto público.
	 *
	 * @param \Closure $run Orden.
	 * @return array<string,mixed>
	 * @throws Errors `conflict` si un bloqueo la detuvo.
	 * @throws OperationRejected El resto de rechazos.
	 */
	private function gated( \Closure $run ): array {
		try {
			return $run();
		} catch ( OperationRejected $rejected ) {
			if ( in_array( $rejected->reason, self::GATES, true ) ) {
				throw new Errors( 'conflict' );
			}
			throw $rejected;
		}
	}

	/**
	 * Campaña vigente en la versión observada.
	 *
	 * @param string $id Campaña.
	 * @param int    $version Versión observada.
	 * @throws OperationRejected `not_found` o `conflict`.
	 */
	private function current( string $id, int $version ): Campaign {
		$campaign = $this->store->find( $this->scope(), $id, true );
		if ( null === $campaign ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( $campaign->version !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
		return $campaign;
	}

	/**
	 * Cambia la salida de una campaña en pausa.
	 *
	 * @param string $id Campaña.
	 * @param int    $version Versión observada.
	 * @param mixed  $send_at Instante ISO 8601.
	 * @return array<string,mixed>
	 * @throws Errors Si falta la hora o no es válida.
	 */
	private function reschedule( string $id, int $version, mixed $send_at ): array {
		try {
			$at = self::instant( is_string( $send_at ) ? $send_at : '' );
		} catch ( InvalidArgumentException ) {
			throw new Errors( 'invalid_request' );
		}
		return $this->planner->reschedule( $this->scope(), $id, $at, $version );
	}

	/**
	 * Archiva una campaña cerrada o sin programar. Repetirlo no cambia nada.
	 *
	 * @param string $id Campaña.
	 * @param int    $version Versión observada.
	 * @return array{status:string,campaign:array<string,mixed>}
	 * @throws Errors `conflict` si está programada, en pausa o le quedan envíos por conciliar.
	 */
	private function archive( string $id, int $version ): array {
		return $this->store->transaction(
			function () use ( $id, $version ): array {
				$found = $this->store->find( $this->scope(), $id, true );
				if ( null !== $found && Campaign::ARCHIVED === $found->state ) {
					return array(
						'status'   => 'archived',
						'campaign' => $found->to_array(),
					);
				}
				$current = $this->current( $id, $version );
				// Una archivada ya no se recorre: con un envío incierto abierto, su resultado no se registraría nunca.
				if ( array() !== $this->store->members( $this->scope(), $current->id, 'scheduled' ) ) {
					throw new Errors( 'conflict' );
				}
				try {
					$next = $current->archived( $this->clock->now()->getTimestamp() );
				} catch ( InvalidArgumentException ) {
					throw new Errors( 'conflict' );
				}
				$this->store->update( $next, $current->version );
				return array(
					'status'   => 'archived',
					'campaign' => $next->to_array(),
				);
			}
		);
	}

	/**
	 * Crea un borrador con el mismo contenido. No copia audiencia, envíos, aprobaciones ni control.
	 *
	 * La salida propuesta es la original si todavía está a más de un día, o mañana a la misma hora de creación.
	 *
	 * @param int    $actor Quien duplica.
	 * @param string $id Campaña de origen.
	 * @param int    $version Versión observada.
	 * @return array{status:string,campaign:array<string,mixed>}
	 */
	private function duplicate( int $actor, string $id, int $version ): array {
		return $this->store->transaction(
			function () use ( $actor, $id, $version ): array {
				$source = $this->current( $id, $version );
				$now    = $this->clock->now()->getTimestamp();
				$copy   = Campaign::create(
					self::uuid(),
					$this->team,
					$this->account,
					mb_substr( $source->name, 0, Campaign::MAX_NAME - 8 ) . ' (copia)',
					$source->segment,
					$source->body,
					min( max( $source->send_at, $now + 86400 ), $now + Campaign::MAX_AHEAD_DAYS * 86400 ),
					$actor,
					$now
				);
				$this->store->insert( $copy );
				return array(
					'status'   => 'duplicated',
					'campaign' => $copy->to_array(),
				);
			}
		);
	}

	/**
	 * Instante ISO 8601 con zona.
	 *
	 * @param string $value Texto.
	 * @throws InvalidArgumentException Si no tiene el formato esperado.
	 */
	private static function instant( string $value ): int {
		$at     = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $value );
		$errors = DateTimeImmutable::getLastErrors();
		if ( false === $at || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
			throw new InvalidArgumentException( 'invalid_send_at' );
		}
		return $at->getTimestamp();
	}

	/**
	 * Un marcador sin rellenar llegaría tal cual a la clienta.
	 *
	 * @param string $body Texto.
	 * @throws InvalidArgumentException Si queda algún marcador.
	 */
	private static function no_placeholders( string $body ): void {
		if ( str_contains( $body, '[[' ) || str_contains( $body, '{{' ) ) {
			throw new InvalidArgumentException( 'unresolved_variable' );
		}
	}

	/**
	 * Ámbito de las campañas.
	 *
	 * @return array{account:int,team:int,channel:string}
	 */
	private function scope(): array {
		return array(
			'account' => $this->account,
			'team'    => $this->team,
			'channel' => Campaign::CHANNEL,
		);
	}

	/**
	 * Proyección pública de una campaña.
	 *
	 * @param Campaign $campaign Campaña.
	 * @return array<string,mixed>
	 */
	private function view( Campaign $campaign ): array {
		return $this->public( $campaign->to_array() );
	}

	/**
	 * Quita lo interno y expresa los instantes en ISO 8601 UTC.
	 *
	 * @param array<string,mixed> $data Campaña como arreglo.
	 * @return array<string,mixed>
	 */
	private function public( array $data ): array {
		$iso = static fn( ?int $at ): ?string => null === $at ? null : gmdate( 'Y-m-d\TH:i:s\Z', $at );
		return array(
			'id'            => $data['id'],
			'name'          => $data['name'],
			'channel'       => $data['channel'],
			'segment'       => $data['segment'],
			'body'          => $data['body'],
			'state'         => $data['state'],
			'version'       => $data['version'],
			'send_at'       => $iso( $data['send_at'] ),
			'built_at'      => $iso( $data['built_at'] ),
			'audience_size' => $data['audience_size'],
			'created_at'    => $iso( $data['created_at'] ),
			'updated_at'    => $iso( $data['updated_at'] ),
		);
	}

	/** UUID v4. */
	private static function uuid(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
}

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
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Seis rutas declaradas en `routes/campaigns.php`, conectadas con {@see self::bind()}. El ámbito (cuenta, equipo y canal) lo
 * fija el módulo; el cuerpo nunca nombra a una persona: la audiencia sale del segmento y de la autorización vigente. Las
 * respuestas no incluyen identidades, hilos ni cuentas de tienda de las personas, solo conteos y motivos.
 */
final readonly class CampaignsController {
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
	 */
	public function __construct(
		private CampaignStore $store,
		private BuildAudience $builder,
		private ScheduleCampaign $planner,
		private Clock $clock,
		private int $account,
		private int $team,
		private ?\Closure $results = null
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
		foreach ( array( 'list', 'get', 'create', 'audience', 'schedule', 'cancel' ) as $action ) {
			$routes->bind( 'Campaigns_' . $action, $scope, $this->$action( ... ), $identity, $identity );
		}
		if ( null !== $this->results ) {
			$routes->bind( 'Campaigns_results', $scope, $this->results( ... ), $identity, $identity );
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
			$send_at = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $body['send_at'] );
			$errors  = DateTimeImmutable::getLastErrors();
			if ( false === $send_at || ( false !== $errors && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) ) {
				throw new InvalidArgumentException( 'invalid_send_at' );
			}
			$campaign = Campaign::create( self::uuid(), $this->team, $this->account, $body['name'], $segment, $body['body'], $send_at->getTimestamp(), $actor, $this->clock->now()->getTimestamp() );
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
		$result             = $this->planner->schedule( $this->scope(), (string) $params['campaign_id'] );
		$result['campaign'] = $this->public( $result['campaign'] );
		return $result;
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

<?php
/**
 * Prepara borradores de campaña para las fechas comerciales próximas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\SeasonalDate;
use BSC\Chat\Domain\Outreach\Segment;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;
use Throwable;

/**
 * Para cada fecha de {@see SeasonCalendar::due()} crea UNA campaña en `draft`, sin audiencia ni trabajos en la agenda. Solo un
 * humano la arma ({@see BuildAudience}) y la programa ({@see ScheduleCampaign}); y al salir cada trabajo vuelve a pasar por
 * `ContactPolicy` (permiso, baja, horario, tope). Este caso de uso nunca envía ni programa.
 *
 *  - Una vez por fecha y año: el identificador de la campaña sale de cuenta, equipo, clave y año; repetir la corrida devuelve
 *    `exists`. Un borrador cancelado o ya trabajado tampoco se recrea (el identificador sigue ocupado).
 *  - La salida propuesta es `send_before` días antes de la fecha a las 9:00 (o el día anterior más cercano que no sea festivo),
 *    nunca en el pasado y dentro del horario permitido ({@see Campaign::window_start()}).
 *  - Las fechas `pending` no generan nada y se devuelven para que alguien las resuelva.
 *  - Un fallo en una fecha (almacén caído, contenido inválido) no impide las demás; esa fecha queda en `failed` y se reintenta
 *    en la corrida siguiente.
 */
final class PrepareSeasonal {
	/** Hora local propuesta para la salida. */
	public const SEND_HOUR = 9;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param SeasonCalendar $calendar Calendario.
	 * @param CampaignStore  $store Campañas.
	 * @param Clock          $clock Reloj UTC.
	 */
	public function __construct(
		private readonly SeasonCalendar $calendar,
		private readonly CampaignStore $store,
		private readonly Clock $clock
	) {}

	/**
	 * Crea los borradores que falten.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito verificado.
	 * @param int                                        $actor Persona del equipo a quien se atribuyen los borradores.
	 * @return array{created:list<array<string,mixed>>,exists:list<array<string,mixed>>,failed:list<array<string,mixed>>,pending:list<array{key:string,name:string,reason:string}>}
	 * @throws OperationRejected `invalid_scope` si el ámbito o la persona no son válidos.
	 */
	public function run( array $scope, int $actor ): array {
		if ( $scope['account'] < 1 || $scope['team'] < 1 || $actor < 1 || Campaign::CHANNEL !== $scope['channel'] ) {
			throw new OperationRejected( 'invalid_scope' );
		}
		$now = $this->clock->now()->getTimestamp();
		$out = array(
			'created' => array(),
			'exists'  => array(),
			'failed'  => array(),
			'pending' => $this->calendar->pending(),
		);
		foreach ( $this->calendar->due( $now ) as $date ) {
			$id   = self::campaign_id( $scope['account'], $scope['team'], $date->key, $date->year() );
			$item = array(
				'key'      => $date->key,
				'year'     => $date->year(),
				'date'     => $date->ymd(),
				'campaign' => $id,
			);
			try {
				$status = $this->draft( $scope, $actor, $date, $id, $now );
			} catch ( Throwable ) {
				$status = 'failed';
			}
			$out[ $status ][] = $item;
		}
		return $out;
	}

	/**
	 * Identificador estable de la campaña de una fecha y año (formato UUID, derivado de un hash).
	 *
	 * @param int    $account Cuenta.
	 * @param int    $team Equipo.
	 * @param string $key Clave de la fecha.
	 * @param int    $year Año.
	 */
	public static function campaign_id( int $account, int $team, string $key, int $year ): string {
		$hex = substr( hash( 'sha256', 'mkt06|' . $account . '|' . $team . '|' . $key . '|' . $year ), 0, 32 );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-5' . substr( $hex, 13, 3 ) . '-a' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}

	/**
	 * Crea el borrador de una fecha si no existe.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param int                                        $actor Persona del equipo.
	 * @param SeasonalDate                               $date Fecha.
	 * @param string                                     $id Identificador de la campaña.
	 * @param int                                        $now Instante UTC.
	 * @return string `created`, `exists`.
	 * @throws OperationRejected Si el almacén rechaza el alta.
	 */
	private function draft( array $scope, int $actor, SeasonalDate $date, string $id, int $now ): string {
		if ( null !== $this->store->find( $scope, $id ) ) {
			return 'exists';
		}
		$wanted   = $this->calendar->send_day( $date )->setTime( self::SEND_HOUR, 0 )->getTimestamp();
		$campaign = Campaign::create(
			$id,
			$scope['team'],
			$scope['account'],
			$date->campaign_name(),
			Segment::from_array( $date->segment ),
			$date->body,
			Campaign::window_start( max( $now, $wanted ) ),
			$actor,
			$now
		);
		try {
			$this->store->insert( $campaign );
		} catch ( OperationRejected $rejected ) {
			if ( 'conflict' === $rejected->reason ) {
				return 'exists'; // Otro proceso lo creó entre la lectura y el alta.
			}
			throw $rejected;
		}
		return 'created';
	}
}

<?php
/**
 * Campaña programable.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Estados: `draft` (sin audiencia), `ready` (audiencia armada), `scheduled` (un contacto por persona en la agenda de OUT02),
 * `completed` (todas las personas llegaron a un estado final) y `cancelled`.
 *
 * Transiciones permitidas:
 *  - `draft`     → `ready`, `cancelled`
 *  - `ready`     → `ready` (rearmar la audiencia), `scheduled`, `cancelled`
 *  - `scheduled` → `completed`, `cancelled`
 *  - `completed` y `cancelled` son finales.
 *
 * Reglas de contenido: solo WhatsApp (el comercial por Instagram está apagado en la política de contacto); el texto debe
 * incluir cómo darse de baja con un solo mensaje (la palabra BAJA); el instante de salida no puede estar en el pasado ni a
 * más de {@see self::MAX_AHEAD_DAYS} días. El horario permitido es de {@see self::OPEN_HOUR} a {@see self::CLOSE_HOUR} en
 * America/Bogota: fuera de él, la salida se aplaza a la apertura siguiente ({@see self::window_start()}).
 */
final readonly class Campaign {
	public const DRAFT     = 'draft';
	public const READY     = 'ready';
	public const SCHEDULED = 'scheduled';
	public const COMPLETED = 'completed';
	public const CANCELLED = 'cancelled';

	public const STATES = array( self::DRAFT, self::READY, self::SCHEDULED, self::COMPLETED, self::CANCELLED );

	/** Zona horaria de las clientas. */
	public const ZONE = 'America/Bogota';
	/** Primera hora local en la que se puede escribir. */
	public const OPEN_HOUR = 9;
	/** Primera hora local en la que ya no se escribe. */
	public const CLOSE_HOUR = 19;
	/** Días hacia adelante que se puede programar. */
	public const MAX_AHEAD_DAYS = 90;
	/** Largo máximo del texto y del nombre. */
	public const MAX_BODY = 1000;
	public const MAX_NAME = 80;
	/** Canal único de campañas. */
	public const CHANNEL = 'whatsapp';

	/**
	 * Transiciones válidas por estado.
	 *
	 * @var array<string,list<string>>
	 */
	private const NEXT = array(
		self::DRAFT     => array( self::READY, self::CANCELLED ),
		self::READY     => array( self::READY, self::SCHEDULED, self::CANCELLED ),
		self::SCHEDULED => array( self::COMPLETED, self::CANCELLED ),
		self::COMPLETED => array(),
		self::CANCELLED => array(),
	);

	/**
	 * Construye desde datos ya validados. Usar {@see self::create()} o {@see self::from_array()}.
	 *
	 * @param string   $id Identificador UUID.
	 * @param int      $team Equipo.
	 * @param int      $account Cuenta del canal.
	 * @param string   $name Nombre interno.
	 * @param Segment  $segment Segmento.
	 * @param string   $body Texto que se enviará.
	 * @param int      $send_at Salida deseada, UTC.
	 * @param string   $state Estado.
	 * @param int      $version Versión.
	 * @param int|null $built_at Instante UTC en que se armó la audiencia.
	 * @param int      $audience_size Personas en la audiencia.
	 * @param int      $created_by Persona del equipo que la creó.
	 * @param int      $created_at Creación, UTC.
	 * @param int      $updated_at Último cambio, UTC.
	 * @param string   $channel Canal.
	 * @throws InvalidArgumentException Si algo no cumple las reglas.
	 */
	public function __construct(
		public string $id,
		public int $team,
		public int $account,
		public string $name,
		public Segment $segment,
		public string $body,
		public int $send_at,
		public string $state,
		public int $version,
		public ?int $built_at,
		public int $audience_size,
		public int $created_by,
		public int $created_at,
		public int $updated_at,
		public string $channel = self::CHANNEL
	) {
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id )
			|| $team < 1 || $account < 1 || $created_by < 1 || $version < 1 || $audience_size < 0 || self::CHANNEL !== $channel
			|| ! in_array( $state, self::STATES, true ) || $send_at < 1 || $created_at < 1 || $updated_at < 1
			|| ( null !== $built_at && $built_at < 1 ) || ( null === $built_at && in_array( $state, array( self::READY, self::SCHEDULED, self::COMPLETED ), true ) ) ) {
			throw new InvalidArgumentException( 'invalid_campaign' );
		}
		self::check_text( $name, $body );
	}

	/**
	 * Crea una campaña en borrador.
	 *
	 * @param string  $id UUID nuevo.
	 * @param int     $team Equipo.
	 * @param int     $account Cuenta.
	 * @param string  $name Nombre interno.
	 * @param Segment $segment Segmento.
	 * @param string  $body Texto, con la forma de darse de baja.
	 * @param int     $send_at Salida deseada, UTC.
	 * @param int     $actor Quien la crea.
	 * @param int     $now Instante UTC.
	 * @throws InvalidArgumentException Si el contenido o la hora no son válidos.
	 */
	public static function create( string $id, int $team, int $account, string $name, Segment $segment, string $body, int $send_at, int $actor, int $now ): self {
		if ( $send_at < $now || $send_at > $now + self::MAX_AHEAD_DAYS * 86400 ) {
			throw new InvalidArgumentException( 'invalid_send_at' );
		}
		return new self( $id, $team, $account, trim( $name ), $segment, trim( $body ), $send_at, self::DRAFT, 1, null, 0, $actor, $now, $now );
	}

	/**
	 * Valida nombre y texto.
	 *
	 * @param string $name Nombre.
	 * @param string $body Texto.
	 * @throws InvalidArgumentException Si no cumplen.
	 */
	private static function check_text( string $name, string $body ): void {
		if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME || 1 === preg_match( '/[\x00-\x1F\x7F]/', $name )
			|| '' === $body || mb_strlen( $body ) > self::MAX_BODY || 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $body ) ) {
			throw new InvalidArgumentException( 'invalid_campaign' );
		}
		if ( 1 !== preg_match( '/(?<![\p{L}\p{N}])BAJA(?![\p{L}\p{N}])/iu', $body ) ) {
			throw new InvalidArgumentException( 'opt_out_missing' );
		}
	}

	/**
	 * Audiencia armada (o rearmada).
	 *
	 * @param int $now Instante UTC.
	 * @param int $size Personas en la audiencia.
	 * @throws InvalidArgumentException Si el estado no lo permite.
	 */
	public function with_audience( int $now, int $size ): self {
		return $this->move( self::READY, $now, $size, $now );
	}

	/**
	 * Programada: ya hay un contacto por persona en la agenda.
	 *
	 * @param int $now Instante UTC.
	 * @throws InvalidArgumentException Si el estado no lo permite.
	 */
	public function scheduled( int $now ): self {
		return $this->move( self::SCHEDULED, $now, $this->audience_size, $this->built_at );
	}

	/**
	 * Cerrada: todas las personas llegaron a un estado final.
	 *
	 * @param int $now Instante UTC.
	 * @throws InvalidArgumentException Si el estado no lo permite.
	 */
	public function completed( int $now ): self {
		return $this->move( self::COMPLETED, $now, $this->audience_size, $this->built_at );
	}

	/**
	 * Cancelada.
	 *
	 * @param int $now Instante UTC.
	 * @throws InvalidArgumentException Si el estado no lo permite.
	 */
	public function cancelled( int $now ): self {
		return $this->move( self::CANCELLED, $now, $this->audience_size, $this->built_at );
	}

	/**
	 * Cambia de estado respetando la tabla de transiciones.
	 *
	 * @param string   $state Estado nuevo.
	 * @param int      $now Instante UTC.
	 * @param int      $size Tamaño de la audiencia.
	 * @param int|null $built Instante de armado.
	 * @throws InvalidArgumentException Si la transición no existe.
	 */
	private function move( string $state, int $now, int $size, ?int $built ): self {
		if ( ! in_array( $state, self::NEXT[ $this->state ], true ) ) {
			throw new InvalidArgumentException( 'invalid_transition' );
		}
		return new self( $this->id, $this->team, $this->account, $this->name, $this->segment, $this->body, $this->send_at, $state, $this->version + 1, $built, $size, $this->created_by, $this->created_at, max( $now, $this->updated_at ), $this->channel );
	}

	/**
	 * Primer instante (UTC) en que se puede escribir a partir de `$at`: el mismo si está dentro del horario, o la apertura
	 * del mismo día (si es antes) o del siguiente (si es después). Bogotá no tiene horario de verano.
	 *
	 * @param int $at Instante UTC.
	 */
	public static function window_start( int $at ): int {
		$local = ( new DateTimeImmutable( '@' . $at ) )->setTimezone( new DateTimeZone( self::ZONE ) );
		$hour  = (int) $local->format( 'G' );
		if ( $hour >= self::OPEN_HOUR && $hour < self::CLOSE_HOUR ) {
			return $at;
		}
		$day = $hour < self::OPEN_HOUR ? $local : $local->modify( '+1 day' );
		return $day->setTime( self::OPEN_HOUR, 0 )->getTimestamp();
	}

	/**
	 * Indica si el instante cae dentro del horario permitido.
	 *
	 * @param int $at Instante UTC.
	 */
	public static function in_window( int $at ): bool {
		return self::window_start( $at ) === $at;
	}

	/**
	 * Lee una campaña guardada.
	 *
	 * @param array<string,mixed> $row Fila con las claves de {@see self::to_array()} más `team`, `account` y `channel`.
	 * @throws InvalidArgumentException Si la fila no es válida.
	 */
	public static function from_array( array $row ): self {
		foreach ( array( 'id', 'name', 'body', 'state', 'channel' ) as $key ) {
			if ( ! is_string( $row[ $key ] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_campaign' );
			}
		}
		foreach ( array( 'team', 'account', 'send_at', 'version', 'audience_size', 'created_by', 'created_at', 'updated_at' ) as $key ) {
			if ( ! is_int( $row[ $key ] ?? null ) ) {
				throw new InvalidArgumentException( 'invalid_campaign' );
			}
		}
		if ( ! is_array( $row['segment'] ?? null ) || ( isset( $row['built_at'] ) && ! is_int( $row['built_at'] ) ) ) {
			throw new InvalidArgumentException( 'invalid_campaign' );
		}
		return new self( $row['id'], $row['team'], $row['account'], $row['name'], Segment::from_array( $row['segment'] ), $row['body'], $row['send_at'], $row['state'], $row['version'], $row['built_at'] ?? null, $row['audience_size'], $row['created_by'], $row['created_at'], $row['updated_at'], $row['channel'] );
	}

	/**
	 * Proyección completa (almacén y respuesta pública: no contiene datos de personas).
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'id'            => $this->id,
			'team'          => $this->team,
			'account'       => $this->account,
			'channel'       => $this->channel,
			'name'          => $this->name,
			'segment'       => $this->segment->to_array(),
			'body'          => $this->body,
			'send_at'       => $this->send_at,
			'state'         => $this->state,
			'version'       => $this->version,
			'built_at'      => $this->built_at,
			'audience_size' => $this->audience_size,
			'created_by'    => $this->created_by,
			'created_at'    => $this->created_at,
			'updated_at'    => $this->updated_at,
		);
	}
}

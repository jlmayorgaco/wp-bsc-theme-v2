<?php
/**
 * Pruebas del calendario comercial y de los borradores de temporada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Outreach\PrepareSeasonal;
use BSC\Chat\Application\Outreach\SeasonCalendar;
use BSC\Chat\Domain\Outreach\Campaign;
use BSC\Chat\Domain\Outreach\SeasonalDate;
use BSC\Chat\Ports\CampaignStore;
use BSC\Chat\Ports\Clock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
foreach ( array(
	'/src/Application/OperationRejected.php',
	'/src/Domain/Outreach/Segment.php',
	'/src/Domain/Outreach/Campaign.php',
	'/src/Domain/Outreach/SeasonalDate.php',
	'/src/Ports/Clock.php',
	'/src/Ports/CampaignStore.php',
	'/src/Application/Outreach/SeasonCalendar.php',
	'/src/Application/Outreach/PrepareSeasonal.php',
) as $file ) {
	require_once $root . $file;
}
define( 'MKT06_CONFIG', $root . '/config/calendario-co.php' );

/**
 * Comprueba una condición y termina con error si falla.
 *
 * @param bool   $ok Resultado.
 * @param string $label Qué se comprobó.
 */
function check_mkt06( bool $ok, string $label ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "MKT06 FALLA: {$label}\n" );
		exit( 1 );
	}
}

/**
 * Hora local de Bogotá como objeto de fecha.
 *
 * @param string $local Fecha y hora locales `Y-m-d H:i:s`.
 */
function mkt06_at( string $local ): DateTimeImmutable {
	return new DateTimeImmutable( $local, new DateTimeZone( 'America/Bogota' ) );
}

/**
 * Día `Y-m-d` de una fecha comercial, o nulo.
 *
 * @param SeasonCalendar $calendar Calendario.
 * @param string         $key Clave.
 * @param int            $year Año.
 */
function mkt06_day( SeasonCalendar $calendar, string $key, int $year ): ?string {
	return $calendar->find( $key, $year )?->ymd();
}

/**
 * Indica si construir el calendario con esta configuración falla con `invalid_calendar`.
 *
 * @param array<string,mixed> $config Configuración.
 */
function mkt06_rejects( array $config ): bool {
	try {
		new SeasonCalendar( $config );
	} catch ( InvalidArgumentException $e ) {
		return 'invalid_calendar' === $e->getMessage();
	}
	return false;
}

/** Reloj fijo. */
final class Mkt06Clock implements Clock {
	/**
	 * Fija el instante.
	 *
	 * @param DateTimeImmutable $at Instante.
	 */
	public function __construct( public DateTimeImmutable $at ) {}

	/** {@inheritDoc} */
	public function now(): DateTimeImmutable {
		return $this->at->setTimezone( new DateTimeZone( 'UTC' ) );
	}
}

/** Almacén en memoria que registra cada llamada. */
final class Mkt06Store implements CampaignStore {
	/** @var array<string,Campaign> */
	public array $rows = array();
	/** @var list<string> */
	public array $calls = array();
	/** Si hay valor, `insert` de ese identificador lanza `unavailable`. */
	public ?string $fail_insert = null;
	/** Si es cierto, `find` no ve nada (simula una carrera con otro proceso). */
	public bool $blind = false;

	/** {@inheritDoc} */
	public function transaction( callable $run ): mixed {
		$this->calls[] = 'transaction';
		return $run();
	}

	/** {@inheritDoc} */
	public function insert( Campaign $campaign ): void {
		$this->calls[] = 'insert';
		if ( $campaign->id === $this->fail_insert ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( isset( $this->rows[ $campaign->id ] ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$this->rows[ $campaign->id ] = $campaign;
	}

	/** {@inheritDoc} */
	public function update( Campaign $next, int $expected_version ): void {
		$this->calls[]           = 'update';
		$this->rows[ $next->id ] = $next;
	}

	/** {@inheritDoc} */
	public function find( array $scope, string $id, bool $lock = false ): ?Campaign {
		$this->calls[] = 'find';
		$row           = $this->rows[ $id ] ?? null;
		if ( $this->blind || null === $row || $row->account !== $scope['account'] || $row->team !== $scope['team'] ) {
			return null;
		}
		return $row;
	}

	/** {@inheritDoc} */
	public function list( array $scope, ?string $state, int $limit ): array {
		$this->calls[] = 'list';
		return array_values( $this->rows );
	}

	/** {@inheritDoc} */
	public function people( array $scope, int $limit, ?int $asked_since = null, ?array $only = null ): array {
		$this->calls[] = 'people';
		return array();
	}

	/** {@inheritDoc} */
	public function replace_members( array $scope, string $campaign_id, array $people, int $now ): int {
		$this->calls[] = 'replace_members';
		return 0;
	}

	/** {@inheritDoc} */
	public function members( array $scope, string $campaign_id, ?string $state = null ): array {
		$this->calls[] = 'members';
		return array();
	}

	/** {@inheritDoc} */
	public function mark_member( array $scope, string $campaign_id, string $identity_id, string $state, ?string $reason, ?string $job_id, int $now ): void {
		$this->calls[] = 'mark_member';
	}
}

/**
 * Configuración propia de la prueba, con los festivos reales.
 *
 * @param array<string,array<string,mixed>> $dates Fechas.
 * @param array<string,mixed>               $defaults Cambios sobre los valores por defecto.
 * @return array<string,mixed>
 */
function mkt06_config( array $dates, array $defaults = array() ): array {
	$real = require MKT06_CONFIG;
	return array(
		'version'  => 1,
		'zone'     => 'America/Bogota',
		'defaults' => array_merge( $real['defaults'], $defaults ),
		'dates'    => $dates,
		'holidays' => $real['holidays'],
	);
}

/**
 * Fecha propia de la prueba con regla fija.
 *
 * @param int                 $month Mes.
 * @param int                 $day Día.
 * @param array<string,mixed> $extra Campos extra.
 * @return array<string,mixed>
 */
function mkt06_fixed( int $month, int $day, array $extra = array() ): array {
	return array_merge(
		array(
			'name' => 'Prueba',
			'kind' => 'own',
			'rule' => array(
				'type'  => 'fixed',
				'month' => $month,
				'day'   => $day,
			),
		),
		$extra
	);
}

$scope = array(
	'account' => 7,
	'team'    => 3,
	'channel' => 'whatsapp',
);

/** Escenarios; se corren en orden directo e invertido. */
$scenarios = array();

// Fechas móviles de varios años, incluidos bisiestos (2024, 2028).
$scenarios['moviles'] = static function (): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	$expected = array(
		'dia_madre'    => array(
			2024 => '2024-05-12',
			2025 => '2025-05-11',
			2026 => '2026-05-10',
			2027 => '2027-05-09',
			2028 => '2028-05-14',
		),
		'amor_amistad' => array(
			2024 => '2024-09-21',
			2025 => '2025-09-20',
			2026 => '2026-09-19',
			2027 => '2027-09-18',
			2028 => '2028-09-16',
		),
		'black_friday' => array(
			2024 => '2024-11-29',
			2025 => '2025-11-28',
			2026 => '2026-11-27',
			2027 => '2027-11-26',
			2028 => '2028-11-24',
		),
		'cyber_monday' => array(
			2024 => '2024-12-02',
			2025 => '2025-12-01',
			2026 => '2026-11-30',
		),
	);
	foreach ( $expected as $key => $years ) {
		foreach ( $years as $year => $day ) {
			check_mkt06( mkt06_day( $calendar, $key, $year ) === $day, "{$key} {$year} cae el {$day}" );
		}
	}
	check_mkt06( mkt06_day( $calendar, 'dia_madre', 2026 ) !== mkt06_day( $calendar, 'dia_madre', 2027 ), 'la fecha cambia de un año a otro' );
	foreach ( array( 2024, 2025, 2028 ) as $year ) {
		check_mkt06( mkt06_day( $calendar, 'san_valentin', $year ) === "{$year}-02-14", "san valentín {$year}" );
		check_mkt06( mkt06_day( $calendar, 'dia_mujer', $year ) === "{$year}-03-08", "día de la mujer {$year}" );
		check_mkt06( mkt06_day( $calendar, 'navidad', $year ) === "{$year}-12-25", "navidad {$year}" );
	}
	// Contraste con el cálculo relativo de PHP durante 17 años seguidos.
	$zone = new DateTimeZone( 'America/Bogota' );
	for ( $year = 2024; $year <= 2040; $year++ ) {
		check_mkt06( mkt06_day( $calendar, 'dia_madre', $year ) === ( new DateTimeImmutable( "second sunday of may {$year}", $zone ) )->format( 'Y-m-d' ), "oráculo madre {$year}" );
		check_mkt06( mkt06_day( $calendar, 'amor_amistad', $year ) === ( new DateTimeImmutable( "third saturday of september {$year}", $zone ) )->format( 'Y-m-d' ), "oráculo amor y amistad {$year}" );
		check_mkt06( mkt06_day( $calendar, 'dia_padre', $year ) === ( new DateTimeImmutable( "third sunday of june {$year}", $zone ) )->format( 'Y-m-d' ), "oráculo padre {$year}" );
		check_mkt06( mkt06_day( $calendar, 'black_friday', $year ) === ( new DateTimeImmutable( "fourth thursday of november {$year} +1 day", $zone ) )->format( 'Y-m-d' ), "oráculo black friday {$year}" );
	}
	$madre = $calendar->find( 'dia_madre', 2027 );
	check_mkt06( null !== $madre && '7' === $madre->date->format( 'N' ) && 'Día de la Madre 2027' === $madre->campaign_name(), 'domingo y nombre' );
	check_mkt06( null === $calendar->find( 'dia_sin_iva', 2027 ) && null === $calendar->find( 'no_existe', 2027 ), 'pendiente e inexistente no se calculan' );
};

// Pascua y festivos (Ley Emiliani), con año bisiesto.
$scenarios['festivos'] = static function (): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	$easter   = array(
		2024 => '2024-03-31',
		2025 => '2025-04-20',
		2026 => '2026-04-05',
		2027 => '2027-03-28',
		2028 => '2028-04-16',
	);
	foreach ( $easter as $year => $day ) {
		check_mkt06( SeasonCalendar::easter( $year )->format( 'Y-m-d' ) === $day, "pascua {$year}" );
	}
	$expected = array(
		2024 => array( '01-01', '01-08', '03-25', '03-28', '03-29', '05-01', '05-13', '06-03', '06-10', '07-01', '07-20', '08-07', '08-19', '10-14', '11-04', '11-11', '12-08', '12-25' ),
		2026 => array( '01-01', '01-12', '03-23', '04-02', '04-03', '05-01', '05-18', '06-08', '06-15', '06-29', '07-20', '08-07', '08-17', '10-12', '11-02', '11-16', '12-08', '12-25' ),
	);
	foreach ( $expected as $year => $days ) {
		check_mkt06( array_keys( $calendar->holidays( $year ) ) === array_map( static fn ( string $d ): string => "{$year}-{$d}", $days ), "festivos {$year}" );
	}
	$days = $calendar->holidays( 2026 );
	check_mkt06( 'Viernes Santo' === $days['2026-04-03'] && 'Independencia de Colombia' === $days['2026-07-20'], 'nombres de festivos' );
	check_mkt06( $calendar->is_holiday( mkt06_at( '2026-08-17 15:00:00' ) ) && ! $calendar->is_holiday( mkt06_at( '2026-08-15 15:00:00' ) ), 'el 15 de agosto de 2026 se trasladó al lunes 17' );
	$moved = array( 'Reyes Magos', 'San José', 'San Pedro y San Pablo', 'Asunción de la Virgen', 'Día de la Raza', 'Todos los Santos', 'Independencia de Cartagena', 'Ascensión del Señor', 'Corpus Christi', 'Sagrado Corazón' );
	for ( $year = 1984; $year <= 2150; $year++ ) {
		check_mkt06( '7' === SeasonCalendar::easter( $year )->format( 'N' ), "pascua domingo {$year}" );
		$list = $calendar->holidays( $year );
		check_mkt06( count( $list ) >= 17 && count( $list ) <= 18, "cantidad de festivos {$year}" );
		foreach ( $moved as $name ) {
			$day = current( array_keys( array_filter( $list, static fn ( string $n ): bool => str_contains( $n, $name ) ) ) );
			check_mkt06( is_string( $day ) && '1' === ( new DateTimeImmutable( $day ) )->format( 'N' ), "{$name} {$year} cae en lunes" );
		}
	}
};

// Anticipación: la ventana de preparación y el 29 de febrero.
$scenarios['ventana'] = static function (): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	foreach ( array(
		2024 => '2024-02-23',
		2025 => '2025-02-22',
		2028 => '2028-02-23',
	) as $year => $from ) {
		$mujer = $calendar->find( 'dia_mujer', $year );
		check_mkt06( null !== $mujer && mkt06_at( "{$from} 00:00:00" )->getTimestamp() === $mujer->prepare_from(), "la preparación del día de la mujer {$year} empieza el {$from}" );
	}
	$mujer = $calendar->find( 'dia_mujer', 2024 );
	check_mkt06( null !== $mujer, 'día de la mujer 2024' );
	check_mkt06( ! $mujer->is_preparing( $mujer->prepare_from() - 1 ), 'un segundo antes, no' );
	check_mkt06( $mujer->is_preparing( $mujer->prepare_from() ), 'el primer segundo, sí' );
	check_mkt06( $mujer->is_preparing( $mujer->starts_at() - 1 ), 'el último segundo del día anterior, sí' );
	check_mkt06( ! $mujer->is_preparing( $mujer->starts_at() ), 'el día mismo, ya no' );
	$keys = static fn ( string $moment ): array => array_map( static fn ( SeasonalDate $d ): string => $d->key . $d->year(), $calendar->due( mkt06_at( $moment )->getTimestamp() ) );
	check_mkt06( array( 'dia_mujer2024' ) === $keys( '2024-02-29 10:00:00' ), 'el 29 de febrero de 2024 solo toca el día de la mujer' );
	check_mkt06( array( 'navidad2026' ) === $keys( '2026-12-20 10:00:00' ), 'el 20 de diciembre de 2026 solo toca Navidad' );
	check_mkt06( array() === $keys( '2026-07-01 10:00:00' ), 'en pleno julio no toca nada' );
	check_mkt06( array( 'amor_amistad2026' ) === $keys( '2026-08-25 10:00:00' ), 'finales de agosto: amor y amistad' );
};

// Camino normal de PrepareSeasonal.
$scenarios['borrador'] = static function () use ( $scope ): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	$store    = new Mkt06Store();
	$clock    = new Mkt06Clock( mkt06_at( '2027-04-20 12:00:00' ) );
	$prepare  = new PrepareSeasonal( $calendar, $store, $clock );
	$result   = $prepare->run( $scope, 11 );
	check_mkt06( 1 === count( $result['created'] ) && array() === $result['exists'] && array() === $result['failed'], 'una fecha próxima crea un borrador' );
	check_mkt06( 'dia_madre' === $result['created'][0]['key'] && '2027-05-09' === $result['created'][0]['date'], 'es el día de la madre de 2027' );
	$pending = array_column( $result['pending'], 'key' );
	sort( $pending );
	check_mkt06( array( 'aniversario_bsc', 'dia_sin_iva' ) === $pending, 'las fechas pendientes se informan' );
	check_mkt06( 1 === count( $store->rows ), 'un solo borrador guardado' );
	$campaign = array_values( $store->rows )[0];
	check_mkt06( Campaign::DRAFT === $campaign->state && null === $campaign->built_at && 0 === $campaign->audience_size, 'queda en borrador, sin audiencia' );
	check_mkt06( 'Día de la Madre 2027' === $campaign->name && 7 === $campaign->account && 3 === $campaign->team && 11 === $campaign->created_by, 'nombre y ámbito' );
	check_mkt06( 'lapsed' === $campaign->segment->kind && str_contains( $campaign->body, 'Día de la Madre' ) && str_contains( $campaign->body, 'BAJA' ), 'segmento y texto con la baja' );
	check_mkt06( mkt06_at( '2027-05-07 09:00:00' )->getTimestamp() === $campaign->send_at, 'se propone salir dos días antes a las 9:00' );
	check_mkt06( PrepareSeasonal::campaign_id( 7, 3, 'dia_madre', 2027 ) === $campaign->id && 1 === preg_match( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $campaign->id ), 'identificador estable' );
	check_mkt06( PrepareSeasonal::campaign_id( 7, 3, 'dia_madre', 2028 ) !== $campaign->id && PrepareSeasonal::campaign_id( 8, 3, 'dia_madre', 2027 ) !== $campaign->id, 'otro año u otra cuenta, otro identificador' );
	// Nunca envía ni programa: solo busca e inserta.
	check_mkt06( array() === array_diff( $store->calls, array( 'find', 'insert' ) ), 'solo find e insert: ' . implode( ',', $store->calls ) );
	// Una sola vez, aunque se repita o cambie de instancia.
	$again = $prepare->run( $scope, 11 );
	check_mkt06( array() === $again['created'] && 1 === count( $again['exists'] ) && 1 === count( $store->rows ), 'repetir no duplica' );
	$other = ( new PrepareSeasonal( SeasonCalendar::from_file( MKT06_CONFIG ), $store, $clock ) )->run( $scope, 99 );
	check_mkt06( array() === $other['created'] && 1 === count( $store->rows ) && 11 === array_values( $store->rows )[0]->created_by, 'otra instancia tampoco' );
	// Otra cuenta tiene su propio borrador.
	$scope_b = array(
		'account' => 8,
		'team'    => 3,
		'channel' => 'whatsapp',
	);
	check_mkt06( 1 === count( $prepare->run( $scope_b, 11 )['created'] ) && 2 === count( $store->rows ), 'otra cuenta tiene su borrador' );
	// Un borrador cancelado no se recrea.
	$store->rows[ $campaign->id ] = $campaign->cancelled( $clock->now()->getTimestamp() );
	$prepare->run( $scope, 11 );
	check_mkt06( Campaign::CANCELLED === $store->rows[ $campaign->id ]->state && 2 === count( $store->rows ), 'cancelado no vuelve' );
	// Fuera de la ventana no hay nada; en su primer instante sí.
	foreach ( array( '2027-04-10 23:59:59', '2027-05-09 00:00:00', '2027-06-30 12:00:00' ) as $moment ) {
		$quiet = new PrepareSeasonal( $calendar, new Mkt06Store(), new Mkt06Clock( mkt06_at( $moment ) ) );
		check_mkt06( array() === $quiet->run( $scope, 11 )['created'], "sin borrador a las {$moment}" );
	}
	$edge = new PrepareSeasonal( $calendar, new Mkt06Store(), new Mkt06Clock( mkt06_at( '2027-04-11 00:00:00' ) ) );
	check_mkt06( 1 === count( $edge->run( $scope, 11 )['created'] ), 'la ventana abre a medianoche' );
};

// Bisiesto, cambio de año y ajustes de la salida propuesta.
$scenarios['salida'] = static function () use ( $scope ): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	$send_at  = static function ( SeasonCalendar $calendar, string $moment ) use ( $scope ): array {
		$store = new Mkt06Store();
		( new PrepareSeasonal( $calendar, $store, new Mkt06Clock( mkt06_at( $moment ) ) ) )->run( $scope, 1 );
		return array_map( static fn ( Campaign $c ): int => $c->send_at, array_values( $store->rows ) );
	};
	check_mkt06( array( mkt06_at( '2028-03-06 09:00:00' )->getTimestamp() ) === $send_at( $calendar, '2028-02-29 10:00:00' ), 'bisiesto: día de la mujer sale el 6 de marzo' );
	check_mkt06( array( mkt06_at( '2026-12-22 09:00:00' )->getTimestamp() ) === $send_at( $calendar, '2026-12-20 10:00:00' ), 'navidad: salida el 22' );
	check_mkt06( array( mkt06_at( '2027-05-09 09:00:00' )->getTimestamp() ) === $send_at( $calendar, '2027-05-08 22:00:00' ), 'tarde: sale a las 9:00 del día siguiente' );
	check_mkt06( array( mkt06_at( '2027-05-07 12:00:00' )->getTimestamp() ) === $send_at( $calendar, '2027-05-07 12:00:00' ), 'dentro de horario y pasada la hora propuesta: sale ya' );
	// Salida en festivo: el 17 de agosto de 2026 lo es, así que retrocede al domingo 16.
	$holiday = new SeasonCalendar( mkt06_config( array( 'prueba' => mkt06_fixed( 8, 19, array( 'send_before' => 2 ) ) ) ) );
	check_mkt06( array( mkt06_at( '2026-08-16 09:00:00' )->getTimestamp() ) === $send_at( $holiday, '2026-08-10 10:00:00' ), 'festivo: la salida retrocede al 16' );
	// Una fecha de enero con 60 días de anticipación se prepara en noviembre del año anterior.
	$january = new SeasonCalendar( mkt06_config( array( 'enero' => mkt06_fixed( 1, 15, array( 'lead_days' => 60 ) ) ) ) );
	check_mkt06( array( mkt06_at( '2027-01-13 09:00:00' )->getTimestamp() ) === $send_at( $january, '2026-11-20 10:00:00' ), 'cruza de año: sale el 13 de enero de 2027' );
};

// Camino adverso.
$scenarios['adverso'] = static function () use ( $scope ): void {
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	$clock    = new Mkt06Clock( mkt06_at( '2027-04-20 12:00:00' ) );
	// Ámbito o persona inválidos: nada se toca.
	foreach ( array(
		array( 0, 3, 'whatsapp', 1 ),
		array( 7, 0, 'whatsapp', 1 ),
		array( 7, 3, 'instagram', 1 ),
		array( 7, 3, 'whatsapp', 0 ),
	) as $case ) {
		$store = new Mkt06Store();
		try {
			( new PrepareSeasonal( $calendar, $store, $clock ) )->run(
				array(
					'account' => $case[0],
					'team'    => $case[1],
					'channel' => $case[2],
				),
				$case[3]
			);
			check_mkt06( false, 'ámbito inválido debía rechazarse' );
		} catch ( OperationRejected $rejected ) {
			check_mkt06( 'invalid_scope' === $rejected->reason && array() === $store->calls, 'ámbito inválido sin efectos' );
		}
	}
	// Una fecha falla y las demás siguen; la siguiente corrida solo completa la que falló.
	$two                = new SeasonCalendar(
		mkt06_config(
			array(
				'uno' => mkt06_fixed( 5, 1 ),
				'dos' => mkt06_fixed( 5, 2 ),
			)
		)
	);
	$store              = new Mkt06Store();
	$store->fail_insert = PrepareSeasonal::campaign_id( 7, 3, 'uno', 2027 );
	$prepare            = new PrepareSeasonal( $two, $store, $clock );
	$result             = $prepare->run( $scope, 1 );
	check_mkt06( 1 === count( $result['created'] ) && 'dos' === $result['created'][0]['key'] && 1 === count( $result['failed'] ) && 'uno' === $result['failed'][0]['key'], 'un fallo no frena a las demás' );
	check_mkt06( 1 === count( $store->rows ), 'no queda nada a medias' );
	$store->fail_insert = null;
	$result             = $prepare->run( $scope, 1 );
	check_mkt06( 1 === count( $result['created'] ) && 'uno' === $result['created'][0]['key'] && 1 === count( $result['exists'] ) && 2 === count( $store->rows ), 'el reintento completa solo lo que faltaba' );
	// Carrera: otro proceso insertó entre la lectura y el alta.
	$store        = new Mkt06Store();
	$race         = new PrepareSeasonal( $calendar, $store, $clock );
	$race->run( $scope, 1 );
	$store->blind = true;
	$again        = $race->run( $scope, 1 );
	check_mkt06( 1 === count( $store->rows ) && array() === $again['created'] && 1 === count( $again['exists'] ), 'el conflicto cuenta como existente' );
	// Texto sin la forma de darse de baja: falla y no guarda.
	$store = new Mkt06Store();
	$bad   = new SeasonCalendar( mkt06_config( array( 'uno' => mkt06_fixed( 5, 1 ) ), array( 'body' => 'Hola, mira {name}.' ) ) );
	$res   = ( new PrepareSeasonal( $bad, $store, $clock ) )->run( $scope, 1 );
	check_mkt06( 1 === count( $res['failed'] ) && array() === $store->rows, 'sin BAJA no se crea borrador' );
	// Los festivos trasladados rigen desde 1984.
	try {
		$calendar->holidays( 1983 );
		check_mkt06( false, 'festivos antes de 1984' );
	} catch ( InvalidArgumentException $e ) {
		check_mkt06( 'invalid_year' === $e->getMessage(), 'festivos antes de 1984' );
	}
	// Año fuera de rango.
	foreach ( array( 1899, 2200 ) as $year ) {
		try {
			$calendar->occurrences( $year );
			check_mkt06( false, 'año fuera de rango' );
		} catch ( InvalidArgumentException $e ) {
			check_mkt06( 'invalid_year' === $e->getMessage(), "año {$year}" );
		}
	}
};

// Configuración: lo válido y lo inválido.
$scenarios['config'] = static function (): void {
	$real     = require MKT06_CONFIG;
	$text     = (string) file_get_contents( MKT06_CONFIG );
	$calendar = SeasonCalendar::from_file( MKT06_CONFIG );
	check_mkt06( 'America/Bogota' === $real['zone'], 'zona de Colombia' );
	foreach ( array( 'dia_madre', 'amor_amistad', 'black_friday', 'navidad', 'san_valentin', 'dia_mujer' ) as $key ) {
		check_mkt06( isset( $real['dates'][ $key ] ) && null !== $calendar->find( $key, 2027 ), "{$key} está en el calendario" );
	}
	check_mkt06( 2 === count( $calendar->pending() ) && array() === array_filter( array_column( $calendar->pending(), 'reason' ), static fn ( string $r ): bool => '' === $r ), 'dos pendientes con motivo' );
	check_mkt06( 1 !== preg_match( '/\b(19|20)[0-9]{2}-[01][0-9]-[0-3][0-9]\b/', $text ) && ! str_contains( $text, '2027' ), 'el archivo no trae años escritos' );
	$rule = static fn ( array $r, array $extra = array() ): array => array(
		'x' => array_merge(
			array(
				'name' => 'X',
				'kind' => 'own',
				'rule' => $r,
			),
			$extra
		),
	);
	$bad  = array(
		'regla desconocida'          => mkt06_config( $rule( array( 'type' => 'otra' ) ) ),
		'29 de febrero fijo'         => mkt06_config( array( 'x' => mkt06_fixed( 2, 29 ) ) ),
		'mes 13'                     => mkt06_config( array( 'x' => mkt06_fixed( 13, 1 ) ) ),
		'quinto domingo'             => mkt06_config(
			$rule(
				array(
					'type'    => 'nth_weekday',
					'month'   => 5,
					'weekday' => 7,
					'nth'     => 5,
				)
			)
		),
		'día de semana 8'            => mkt06_config(
			$rule(
				array(
					'type'    => 'nth_weekday',
					'month'   => 5,
					'weekday' => 8,
					'nth'     => 1,
				)
			)
		),
		'pendiente sin motivo'       => mkt06_config( $rule( array( 'type' => 'pending' ) ) ),
		'pendiente con motivo vacío' => mkt06_config(
			$rule(
				array(
					'type'   => 'pending',
					'reason' => '  ',
				)
			)
		),
		'anticipación 0'             => mkt06_config( array( 'x' => mkt06_fixed( 5, 1, array( 'lead_days' => 0 ) ) ) ),
		'anticipación 61'            => mkt06_config( array( 'x' => mkt06_fixed( 5, 1, array( 'lead_days' => 61 ) ) ) ),
		'envío más allá del aviso'   => mkt06_config(
			array(
				'x' => mkt06_fixed(
					5,
					1,
					array(
						'lead_days'   => 5,
						'send_before' => 6,
					)
				),
			)
		),
		'tipo de fecha'              => mkt06_config( array( 'x' => mkt06_fixed( 5, 1, array( 'kind' => 'otro' ) ) ) ),
		'segmento inválido'          => mkt06_config(
			array(
				'x' => mkt06_fixed(
					5,
					1,
					array(
						'segment' => array(
							'kind' => 'lapsed',
							'days' => 0,
						),
					)
				),
			)
		),
		'clave inválida'             => mkt06_config( array( 'Clave Mala' => mkt06_fixed( 5, 1 ) ) ),
		'festivo mal formado'        => array_merge( mkt06_config( array( 'x' => mkt06_fixed( 5, 1 ) ) ), array( 'holidays' => array( 'a' => array( 'name' => 'A' ) ) ) ),
		'zona distinta'              => array_merge( mkt06_config( array( 'x' => mkt06_fixed( 5, 1 ) ) ), array( 'zone' => 'UTC' ) ),
		'sin defaults'               => array(
			'zone'     => 'America/Bogota',
			'dates'    => array(),
			'holidays' => array(),
		),
	);
	foreach ( $bad as $label => $config ) {
		check_mkt06( mkt06_rejects( $config ), "configuración inválida: {$label}" );
	}
	check_mkt06( ! mkt06_rejects( mkt06_config( array( 'x' => mkt06_fixed( 5, 1 ) ) ) ), 'una configuración válida se acepta' );
	foreach ( array( '/no/existe/calendario.php', dirname( MKT06_CONFIG ) ) as $path ) {
		try {
			SeasonCalendar::from_file( $path );
			check_mkt06( false, 'ruta inválida debía rechazarse' );
		} catch ( InvalidArgumentException $e ) {
			check_mkt06( 'invalid_calendar' === $e->getMessage(), 'ruta inválida' );
		}
	}
	try {
		new SeasonalDate(
			'x',
			'X',
			'own',
			mkt06_at( '2027-05-01 10:00:00' ),
			5,
			1,
			array(
				'kind' => 'lapsed',
				'days' => 30,
			),
			'BAJA'
		);
		check_mkt06( false, 'fecha con hora debía rechazarse' );
	} catch ( InvalidArgumentException $e ) {
		check_mkt06( 'invalid_seasonal_date' === $e->getMessage(), 'fecha con hora' );
	}
};

$names = array_keys( $scenarios );
foreach ( $names as $name ) {
	$scenarios[ $name ]();
}
$before = get_included_files();
foreach ( array_reverse( $names ) as $name ) {
	$scenarios[ $name ]();
}
check_mkt06( get_included_files() === $before, 'la segunda pasada no carga archivos de más' );
echo "MKT06 OK\n";

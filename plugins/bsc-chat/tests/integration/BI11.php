<?php
/**
 * Panel de campañas y experiencia de atención (BI11): los dos preparadores de datos.
 *
 * Comprueba con reportes sintéticos con la forma del contrato de BI10 (reportes.openapi.yaml) que: el panel pide WhatsApp,
 * Instagram o el total y la suma de los canales da el total (muestra de 840 chats); el CSV y el panel dan las mismas cifras; los
 * vacíos (sin hechos, atraso, suprimido, pocas muestras, gasto ausente) se marcan en `gaps` y nunca se leen como cero; los
 * comentarios no se confunden con chats; las monedas no se suman; y ni el panel ni el CSV llevan datos de una persona. Corre en
 * orden directo, inverso y otra vez directo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Admin\Reports\CampaignReport;
use BSC\Chat\Admin\Reports\ConversationReport;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$module = dirname( __DIR__, 2 );
define( 'ABSPATH', __DIR__ . '/' );
spl_autoload_register(
	static function ( string $class ) use ( $module ): void {
		if ( str_starts_with( $class, 'BSC\\Chat\\' ) ) {
			$file = $module . '/src/' . str_replace( '\\', '/', substr( $class, 9 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

function bi11_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'BI11: ' . $message );
	}
}

/** Pide que algo falle con una excepción de argumento. */
function bi11_rejects( callable $run ): bool {
	try {
		$run();
	} catch ( InvalidArgumentException ) {
		return true;
	}
	return false;
}

const BI11_NOW = '2026-12-20 15:00:00.000000';

/**
 * Los 840 chats de la muestra: reparto por canal. WhatsApp 530, Instagram 310.
 *
 * @return array<string,int>
 */
function bi11_chats(): array {
	return array(
		'whatsapp'  => 530,
		'instagram' => 310,
	);
}

/**
 * Reporte sintético con la forma de BI10.
 *
 * @param string              $kind Tipo.
 * @param array<string,mixed> $data Cuerpo.
 * @param array<string,mixed> $over Cambios en el resto del reporte.
 * @return array<string,mixed>
 */
function bi11_report( string $kind, array $data, array $over = array() ): array {
	return array_replace_recursive(
		array(
			'kind'      => $kind,
			'period'    => array(
				'from'           => '2026-11-02',
				'until'          => '2026-11-30',
				'timezone'       => 'America/Bogota',
				'days'           => 28,
				'partial'        => false,
				'complete_until' => '2026-11-30 05:00:00.000000',
			),
			'channels'  => array( 'instagram', 'whatsapp' ),
			'policy'    => array( 'min_group' => 5 ),
			'freshness' => array(
				'as_of'          => BI11_NOW,
				'newest_fact_at' => '2026-12-20 14:00:00.000000',
				'lag_seconds'    => 3600,
				'stale'          => false,
			),
			'data'      => $data,
		),
		$over
	);
}

/**
 * Servicio sobre los canales pedidos: `n` es la suma de los chats de esos canales.
 *
 * @param list<string> $channels Canales.
 * @return array<string,mixed>
 */
function bi11_service( array $channels ): array {
	$chats = bi11_chats();
	$total = array_sum( array_intersect_key( $chats, array_flip( $channels ) ) );
	$metric = static fn( int $p50, int $p90 ): array => array(
		'total'      => array(
			'n'                 => $total,
			'suppressed'        => false,
			'samples'           => $total,
			'pending'           => 0,
			'invalid'           => 0,
			'p50_ms'            => $p50,
			'p90_ms'            => $p90,
			'percentile_reason' => null,
		),
		'by_channel' => array_map(
			static fn( string $channel ): array => array(
				'key'        => $channel,
				'n'          => $chats[ $channel ],
				'suppressed' => false,
				'reason'     => null,
				'p90_ms'     => $p90,
			),
			array_values( $channels )
		),
	);
	return bi11_report( 'service', array( 'metrics' => array( 'first_useful' => $metric( 60000, 600000 ), 'resolution' => $metric( 3600000, 7200000 ) ) ), array( 'channels' => $channels ) );
}

/**
 * Comentarios: una serie independiente de los chats.
 *
 * @return array<string,mixed>
 */
function bi11_comments(): array {
	return bi11_report(
		'comments',
		array(
			'created' => array(
				'total'      => array( 'n' => 13, 'suppressed' => false ),
				'by_channel' => array(
					array( 'key' => 'instagram', 'n' => 6, 'suppressed' => false, 'reason' => null ),
					array( 'key' => 'whatsapp', 'n' => 7, 'suppressed' => false, 'reason' => null ),
				),
			),
		)
	);
}

/**
 * Campañas con dos monedas y un anuncio sin gasto.
 *
 * @param array<string,mixed> $over Cambios.
 * @return array<string,mixed>
 */
function bi11_campaigns( array $over = array() ): array {
	return bi11_report(
		'campaigns',
		array(
			'ads'       => array(
				array( 'ad_id' => '444', 'campaign_id' => 'c444', 'currency' => 'COP', 'spend_minor' => 10000000, 'orders' => 7, 'paid_minor' => 70000000, 'refunded_minor' => 0, 'net_minor' => 70000000, 'roas_milli' => 7000, 'roas_reason' => null, 'assists' => 0, 'first_source' => 7, 'channels' => array( 'whatsapp' ), 'suppressed' => false ),
				array( 'ad_id' => '555', 'campaign_id' => 'c555', 'currency' => 'COP', 'spend_minor' => null, 'orders' => 6, 'paid_minor' => 30000000, 'refunded_minor' => 0, 'net_minor' => 30000000, 'roas_milli' => null, 'roas_reason' => 'no_data', 'assists' => 0, 'first_source' => 6, 'channels' => array( 'instagram' ), 'suppressed' => false ),
				array( 'ad_id' => '111', 'campaign_id' => 'c111', 'currency' => 'COP', 'spend_minor' => 20000000, 'orders' => null, 'paid_minor' => null, 'refunded_minor' => null, 'net_minor' => null, 'roas_milli' => null, 'roas_reason' => 'suppressed', 'assists' => null, 'first_source' => null, 'channels' => array( 'whatsapp' ), 'suppressed' => true ),
			),
			'campaigns' => array(),
			'totals'    => array(
				array( 'currency' => 'COP', 'spend_minor' => 30000000, 'linked_net_minor' => 100000000, 'linked_orders' => 13, 'basis_spend_minor' => 10000000, 'basis_net_minor' => 70000000, 'net_without_basis_minor' => 30000000, 'ads_without_spend' => 1, 'roas_milli' => 7000, 'suppressed' => false ),
				array( 'currency' => 'USD', 'spend_minor' => 5000, 'linked_net_minor' => 20000, 'linked_orders' => 6, 'basis_spend_minor' => 5000, 'basis_net_minor' => 20000, 'net_without_basis_minor' => 0, 'ads_without_spend' => 0, 'roas_milli' => 4000, 'suppressed' => false ),
			),
			'unattributed' => array( 'orders' => 9, 'reasons' => array(), 'net_by_currency' => array(), 'suppressed' => false ),
			'provisional'  => true,
			'method'       => array( 'model' => 'linked', 'window_days' => 7, 'grace_days' => 3, 'comparison' => 'meta_apart', 'attributed' => 19, 'orders' => 28, 'coverage_pct' => 68 ),
		),
		$over
	);
}

/**
 * Convierte un reporte en el CSV plano de BI10: `kind,from,until,path,value`.
 *
 * @param array<string,mixed> $report Reporte.
 * @return array{filename:string,rows:int,csv:string}
 */
function bi11_csv( array $report ): array {
	$lines = array( 'kind,from,until,path,value' );
	$walk  = static function ( string $path, mixed $node ) use ( &$walk, &$lines, $report ): void {
		if ( ! is_array( $node ) ) {
			$lines[] = implode( ',', array( $report['kind'], $report['period']['from'], $report['period']['until'], $path, is_bool( $node ) ? ( $node ? 'true' : 'false' ) : (string) $node ) );
			return;
		}
		foreach ( $node as $key => $item ) {
			$name = (string) $key;
			if ( is_array( $item ) && array_is_list( $node ) ) {
				foreach ( array( 'key', 'ad_id', 'campaign_id', 'sku', 'currency' ) as $field ) {
					if ( isset( $item[ $field ] ) && is_string( $item[ $field ] ) ) {
						$name = $item[ $field ];
						break;
					}
				}
			}
			$walk( $path . '.' . $name, $item );
		}
	};
	$walk( 'data', $report['data'] );
	return array(
		'filename' => 'bsc-report-' . $report['kind'] . '.csv',
		'rows'     => count( $lines ) - 1,
		'csv'      => implode( "\r\n", $lines ) . "\r\n",
	);
}

/** Valor de una ruta del CSV. */
function bi11_cell( string $csv, string $path ): ?string {
	foreach ( explode( "\r\n", $csv ) as $line ) {
		$parts = explode( ',', $line );
		if ( 5 === count( $parts ) && $parts[3] === $path ) {
			return $parts[4];
		}
	}
	return null;
}

/**
 * Preparador de atención sobre un servidor sintético que guarda los canales pedidos.
 *
 * @param array<string,mixed> $log Registro de las llamadas.
 */
function bi11_conversation( array &$log, ?callable $make = null ): ConversationReport {
	$make = $make ?? static function ( string $kind, array $channels ): array {
		return 'comments' === $kind ? bi11_comments() : bi11_service( $channels );
	};
	$build = static function ( string $kind, string $from, string $until, array $channels, string $now ) use ( &$log, $make ): array {
		$log[] = array( $kind, $channels );
		return $make( $kind, $channels );
	};
	$export = static function ( string $kind, string $from, string $until, array $channels, string $now ) use ( $make ): array {
		return bi11_csv( $make( $kind, $channels ) );
	};
	return new ConversationReport( $build, $export );
}

function bi11_scenarios(): array {
	return array(
		'WhatsApp, Instagram y total: se piden los canales correctos y la suma da el total (840 chats)' => static function (): void {
			$log   = array();
			$panel = bi11_conversation( $log );
			$ns    = array();
			foreach ( array( 'whatsapp', 'instagram', null ) as $channel ) {
				$report                 = $panel->prepare( 'service', '2026-11-02', '2026-11-30', $channel, BI11_NOW );
				$ns[ $channel ?? 'total' ] = $report['data']['metrics']['first_useful']['total']['n'];
				bi11_check( ( $channel ?? 'total' ) === $report['panel']['view'] && 'chats' === $report['panel']['unit'], 'Vista y unidad: ' . ( $channel ?? 'total' ) );
			}
			bi11_check( array( array( 'service', array( 'whatsapp' ) ), array( 'service', array( 'instagram' ) ), array( 'service', array( 'whatsapp', 'instagram' ) ) ) === $log, 'Canales pedidos.' );
			bi11_check( 530 === $ns['whatsapp'] && 310 === $ns['instagram'] && 840 === $ns['total'] && $ns['whatsapp'] + $ns['instagram'] === $ns['total'], 'WhatsApp más Instagram es el total: 840.' );
		},
		'el CSV y el panel dan las mismas cifras' => static function (): void {
			$log   = array();
			$panel = bi11_conversation( $log );
			foreach ( array( 'whatsapp', 'instagram', null ) as $channel ) {
				$report = $panel->prepare( 'service', '2026-11-02', '2026-11-30', $channel, BI11_NOW );
				$file   = $panel->export( 'service', '2026-11-02', '2026-11-30', $channel, BI11_NOW );
				bi11_check( (string) $report['data']['metrics']['first_useful']['total']['n'] === bi11_cell( $file['csv'], 'data.metrics.first_useful.total.n' ), 'Total igual en panel y CSV.' );
				bi11_check( (string) $report['data']['metrics']['first_useful']['total']['p90_ms'] === bi11_cell( $file['csv'], 'data.metrics.first_useful.total.p90_ms' ), 'P90 igual en panel y CSV.' );
				bi11_check( $file['rows'] === count( explode( "\r\n", trim( $file['csv'] ) ) ) - 1 && array( 'filename', 'rows', 'csv' ) === array_keys( $file ), 'Forma de la exportación.' );
			}
		},
		'los comentarios no son chats: otra unidad, su aclaración y ninguna suma con los chats' => static function (): void {
			$log     = array();
			$panel   = bi11_conversation( $log );
			$service = $panel->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW );
			$comment = $panel->prepare( 'comments', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( 'comments' === $comment['panel']['unit'] && in_array( 'comments_are_not_chats', $comment['panel']['notes'], true ), 'Aclaración de comentarios.' );
			bi11_check( 'chats' === $service['panel']['unit'] && ! in_array( 'comments_are_not_chats', $service['panel']['notes'], true ), 'El servicio cuenta chats.' );
			bi11_check( 13 === $comment['data']['created']['total']['n'] && 840 === $service['data']['metrics']['first_useful']['total']['n'], 'Cada serie con su número.' );
		},
		'sin hechos, atraso, suprimido y pocas muestras se marcan y no se leen como cero' => static function (): void {
			$log   = array();
			$cases = array(
				'no_facts'    => static fn( string $k, array $c ): array => bi11_comments_with( array( 'freshness' => array( 'newest_fact_at' => null, 'lag_seconds' => null, 'stale' => true ) ), 0 ),
				'stale'       => static fn( string $k, array $c ): array => bi11_comments_with( array( 'freshness' => array( 'stale' => true, 'lag_seconds' => 900000 ) ), 13 ),
				'suppressed'  => static fn( string $k, array $c ): array => bi11_comments_with( array(), null ),
				'no_data'     => static fn( string $k, array $c ): array => bi11_comments_with( array(), 0 ),
			);
			foreach ( $cases as $gap => $make ) {
				$report = bi11_conversation( $log, $make )->prepare( 'comments', '2026-11-02', '2026-11-30', null, BI11_NOW );
				bi11_check( in_array( $gap, $report['panel']['gaps'], true ), 'Marca ' . $gap . ': ' . implode( ',', $report['panel']['gaps'] ) );
			}
			$none = bi11_conversation( $log, $cases['no_facts'] )->prepare( 'comments', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( ! in_array( 'no_data', $none['panel']['gaps'], true ), 'Sin hechos no se disfraza de «cero casos».' );
			$clean = bi11_conversation( $log )->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( array() === $clean['panel']['gaps'], 'Un reporte sano no marca vacíos.' );
			$few = bi11_conversation(
				$log,
				static function (): array {
					$report = bi11_service( array( 'whatsapp', 'instagram' ) );
					$report['data']['metrics']['first_useful']['total'] = array( 'n' => 4, 'suppressed' => false, 'samples' => 4, 'pending' => 0, 'invalid' => 0, 'p50_ms' => null, 'p90_ms' => null, 'percentile_reason' => 'few_samples' );
					return $report;
				}
			)->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( in_array( 'few_samples', $few['panel']['gaps'], true ) && null === $few['data']['metrics']['first_useful']['total']['p90_ms'], 'Pocas muestras: P90 ausente, marcado.' );
		},
		'el período parcial se marca' => static function (): void {
			$log    = array();
			$report = bi11_conversation( $log, static fn(): array => bi11_service( array( 'whatsapp', 'instagram' ) ) + array() )->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( ! in_array( 'partial_period', $report['panel']['gaps'], true ), 'Completo.' );
			$part = bi11_conversation( $log, static fn(): array => array_replace_recursive( bi11_service( array( 'whatsapp', 'instagram' ) ), array( 'period' => array( 'partial' => true ) ) ) )->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW );
			bi11_check( in_array( 'partial_period', $part['panel']['gaps'], true ), 'Parcial.' );
		},
		'tipo, canal o reporte inválidos se rechazan' => static function (): void {
			$log   = array();
			$panel = bi11_conversation( $log );
			bi11_check( bi11_rejects( fn() => $panel->prepare( 'campaigns', '2026-11-02', '2026-11-30', null, BI11_NOW ) ), 'Campañas no es de atención.' );
			bi11_check( bi11_rejects( fn() => $panel->prepare( 'service', '2026-11-02', '2026-11-30', 'web', BI11_NOW ) ), 'Canal ajeno.' );
			bi11_check( bi11_rejects( fn() => $panel->export( 'inventado', '2026-11-02', '2026-11-30', null, BI11_NOW ) ), 'Exportar un tipo inventado.' );
			bi11_check( array() === $log, 'Nada se pidió a BI10.' );
			$broken = bi11_conversation( $log, static fn(): array => array( 'kind' => 'hours', 'data' => array(), 'freshness' => array() ) );
			bi11_check( bi11_rejects( fn() => $broken->prepare( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW ) ), 'Un reporte de otro tipo no pasa.' );
			$bad = new ConversationReport( static fn(): array => array(), static fn(): array => array( 'csv' => 5 ) );
			bi11_check( bi11_rejects( fn() => $bad->export( 'service', '2026-11-02', '2026-11-30', null, BI11_NOW ) ), 'Una exportación fuera de contrato no pasa.' );
		},
		'campañas: gasto, neto, ROAS y cobertura por moneda, sin sumar monedas; el gasto ausente no es cero' => static function (): void {
			$report = ( new CampaignReport( static fn(): array => bi11_campaigns(), static fn(): array => bi11_csv( bi11_campaigns() ) ) )->prepare( '2026-11-02', '2026-11-30', BI11_NOW );
			$panel  = $report['panel'];
			bi11_check( 68 === $panel['coverage'] && 'total' === $panel['view'], 'Cobertura.' );
			bi11_check( 2 === count( $panel['summary'] ) && array( 'COP', 'USD' ) === array_column( $panel['summary'], 'currency' ), 'Una fila por moneda.' );
			$cop = $panel['summary'][0];
			bi11_check( 30000000 === $cop['spend'] && 100000000 === $cop['net'] && 7000 === $cop['roas_milli'] && 1 === $cop['no_spend'], 'COP.' );
			bi11_check( 5000 === $panel['summary'][1]['spend'] && 4000 === $panel['summary'][1]['roas_milli'], 'USD aparte.' );
			foreach ( array( 'spend_missing', 'suppressed', 'provisional' ) as $gap ) {
				bi11_check( in_array( $gap, $panel['gaps'], true ), 'Marca ' . $gap . '.' );
			}
			$ads = array_column( $report['data']['ads'], null, 'ad_id' );
			bi11_check( null === $ads['555']['spend_minor'] && null === $ads['555']['roas_milli'] && 'no_data' === $ads['555']['roas_reason'], 'El anuncio sin gasto sigue siendo null.' );
			bi11_check( null === $ads['111']['net_minor'] && true === $ads['111']['suppressed'], 'El suprimido sigue suprimido.' );
		},
		'campañas: sin anuncios, sin cobertura y sin hechos se marcan; un reporte fuera de contrato se rechaza' => static function (): void {
			$empty = bi11_campaigns(
				array(
					'freshness' => array( 'newest_fact_at' => null, 'lag_seconds' => null, 'stale' => true ),
					'data'      => array( 'ads' => array(), 'totals' => array(), 'method' => array( 'coverage_pct' => null ), 'provisional' => false ),
				)
			);
			$empty['data']['ads']    = array();
			$empty['data']['totals'] = array();
			$report                  = ( new CampaignReport( static fn(): array => $empty, static fn(): array => bi11_csv( $empty ) ) )->prepare( '2026-11-02', '2026-11-30', BI11_NOW );
			foreach ( array( 'no_facts', 'no_ads', 'no_coverage' ) as $gap ) {
				bi11_check( in_array( $gap, $report['panel']['gaps'], true ), 'Marca ' . $gap . ': ' . implode( ',', $report['panel']['gaps'] ) );
			}
			bi11_check( array() === $report['panel']['summary'] && null === $report['panel']['coverage'], 'Sin cifras inventadas.' );
			bi11_check( ! in_array( 'spend_missing', $report['panel']['gaps'], true ), 'Sin anuncios no hay gasto que falte.' );
			$bad = new CampaignReport( static fn(): array => bi11_comments(), static fn(): array => array() );
			bi11_check( bi11_rejects( fn() => $bad->prepare( '2026-11-02', '2026-11-30', BI11_NOW ) ), 'Otro tipo de reporte.' );
			bi11_check( bi11_rejects( fn() => $bad->export( '2026-11-02', '2026-11-30', BI11_NOW ) ), 'Exportación vacía.' );
		},
		'el CSV de campañas coincide con el panel y no lleva datos personales' => static function (): void {
			$build  = static fn(): array => bi11_campaigns();
			$report = new CampaignReport( $build, static fn(): array => bi11_csv( bi11_campaigns() ) );
			$data   = $report->prepare( '2026-11-02', '2026-11-30', BI11_NOW );
			$file   = $report->export( '2026-11-02', '2026-11-30', BI11_NOW );
			bi11_check( '30000000' === bi11_cell( $file['csv'], 'data.totals.COP.spend_minor' ) && (string) $data['panel']['summary'][0]['spend'] === bi11_cell( $file['csv'], 'data.totals.COP.spend_minor' ), 'Gasto COP.' );
			bi11_check( '100000000' === bi11_cell( $file['csv'], 'data.totals.COP.linked_net_minor' ), 'Neto COP.' );
			bi11_check( '7000' === bi11_cell( $file['csv'], 'data.totals.COP.roas_milli' ) && '4000' === bi11_cell( $file['csv'], 'data.totals.USD.roas_milli' ), 'ROAS por moneda.' );
			bi11_check( '68' === bi11_cell( $file['csv'], 'data.method.coverage_pct' ), 'Cobertura.' );
			$json = json_encode( $data ) . $file['csv'];
			bi11_check( 1 !== preg_match( '/@|\+57|thread|episode|person|phone|email|token|secret/i', $json ), 'Sin datos personales ni claves.' );
		},
	);
}

/**
 * Comentarios con cambios y un recuento dado (null = suprimido).
 *
 * @param array<string,mixed> $over Cambios.
 * @param int|null            $n Recuento total.
 * @return array<string,mixed>
 */
function bi11_comments_with( array $over, ?int $n ): array {
	$report                                   = bi11_comments();
	$report['data']['created']['total']['n'] = $n;
	if ( null === $n ) {
		$report['data']['created']['total']['suppressed'] = true;
	}
	return array_replace_recursive( $report, $over );
}

try {
	$scenarios = bi11_scenarios();
	foreach ( array( $scenarios, array_reverse( $scenarios, true ), $scenarios ) as $pass => $set ) {
		foreach ( $set as $name => $scenario ) {
			try {
				$scenario();
			} catch ( Throwable $error ) {
				throw new RuntimeException( $name . ' (pasada ' . ( $pass + 1 ) . '): ' . $error->getMessage(), 0, $error );
			}
		}
	}
	echo "BI11 OK\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, $error->getMessage() . "\n" );
	exit( 1 );
}

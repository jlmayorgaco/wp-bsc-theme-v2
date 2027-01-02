<?php
declare(strict_types=1);
namespace BSC\Warehouse;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;

/** No web hooks. Destructive or persistent actions require an explicit switch. */
final class Command {
	public static function run( array $args, array $flags ): void {
		$op = $args[0] ?? 'status';
		try {
			$report = self::execute( $op, $flags );
			\WP_CLI::line( json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) );
			// Exit 1: failed control, or stale/unreconciled cut (below). Exit 3: current cut with warnings only.
			if ( false === ( $report['ok'] ?? null ) ) {
				\WP_CLI::halt( 1 );
			}
			if ( 'status' === $op && 'aviso' === $report['level'] ) {
				\WP_CLI::halt( 3 );
			}
			if ( 'status' === $op && !$report['healthy'] ) {
				\WP_CLI::error( 'Corte vencido, sin datos o incompleto.' );
			}
			if ( 'status' === $op && $report['pub']['issues'] ) {
				\WP_CLI::error( 'El corte tiene movimientos pendientes de conciliación.' );
			}
		} catch ( \Throwable $e ) {
			// Never echo a query, raw order, credentials or arbitrary exception text.
			$code = preg_match( '/^[a-z_0-9]{3,80}$/D', $e->getMessage() ) ? $e->getMessage() : 'verificar_entorno_y_datos';
			\WP_CLI::error( 'BSC DW · ' . $code );
		}
	}

	public static function execute( string $op, array $flags ): array {
		if ( PHP_SAPI !== 'cli' || '1' !== getenv( 'BSC_DW_ENABLED' ) || '1' !== getenv( 'BSC_DW_OPERATOR' )
			|| !current_user_can( 'manage_options' ) || !current_user_can( 'manage_woocommerce' ) ) {
			throw new RuntimeException( 'acceso_denegado' );
		}
		// Read-only controls, routed before the write switch: none of them changes the warehouse.
		if ( in_array( $op, [ 'cost-check', 'fingerprint', 'verify-copy' ], true ) ) {
			return self::control( $op, $flags );
		}
		$apply = true === ( $flags['apply'] ?? false );
		if ( !in_array( $op, [ 'migrate', 'load', 'sync', 'resume', 'rebuild', 'stock', 'publish', 'check', 'close',
			'status', 'import', 'retention', 'export', 'forget', 'restore-check' ], true ) ) {
			throw new RuntimeException( 'accion_desconocida' );
		}
		if ( !$apply && !in_array( $op, [ 'load', 'import', 'status', 'check', 'export', 'retention' ], true ) ) {
			throw new RuntimeException( 'falta_apply' );
		}
		if ( 'migrate' === $op ) {
			return [ 'schema' => Schema::migrate( Database::connect( 'MIGRATOR' ) ) ];
		}
		$db = Database::connect( 'WRITER' );
		if ( (int) $db->query( 'SELECT MAX(version) FROM dw_schema' )->fetchColumn() !== Schema::VERSION ) {
			throw new RuntimeException( 'migracion_requerida' );
		}
		$zone = new DateTimeZone( Contract::ZONE );
		$now = new DateTimeImmutable( 'now', $zone );
		$today = $now->format( 'Y-m-d' );
		$yesterday = $now->modify( '-1 day' )->format( 'Y-m-d' );
		$publisher = new Publisher( $db );
		if ( 'status' === $op ) {
			return Health::status( $db, $now );
		}
		if ( 'forget' === $op || 'export' === $op || 'retention' === $op ) {
			if ( '1' !== getenv( 'BSC_DW_PRIVACY' ) || !current_user_can( 'edit_others_shop_orders' ) ) {
				throw new RuntimeException( 'privacidad_restringida' );
			}
			if ( 'retention' === $op ) {
				$days = (int) getenv( 'BSC_DW_RETENTION_DAYS' );
				if ( $days < 1 ) {
					throw new RuntimeException( 'retencion_sin_configurar' );
				}
				$cutoff = $now->modify( "-$days days" )->format( 'Y-m-d' );
				$ids = $db->query( 'SELECT m.order_id FROM dw_money m LEFT JOIN dw_closed c ON c.month_key=LEFT(m.business_day,7)
					GROUP BY m.order_id HAVING MAX(m.business_day)<? AND COUNT(*)=COUNT(c.month_key) LIMIT 500', [ $cutoff ] )->fetchAll( PDO::FETCH_COLUMN );
				return [ 'eligible' => count( $ids ), 'applied' => $apply ? Privacy::sync( $db, array_map( 'intval', $ids ) ) : 0 ];
			}
			$id = filter_var( $flags['order'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
			if ( !$id ) {
				throw new RuntimeException( 'pedido_requerido' );
			}
			if ( 'export' === $op ) {
				self::checkRegister( $db );
				return Privacy::export( $db, $id );
			}
			return [ 'erased' => Privacy::sync( $db, [ $id ] ) ];
		}
		if ( $apply ) {
			$count = Privacy::sync( $db );
			if ( 'restore-check' === $op ) {
				return [ 'replayed' => $count, 'schema' => Schema::VERSION ];
			}
		}
		if ( 'import' === $op ) {
			$n = Inputs::import( $db, (string) ( $flags['kind'] ?? '' ), STDIN, $apply, true === ( $flags['correct'] ?? false ) );
			return [ 'rows' => $n, 'applied' => $apply ];
		}
		if ( 'check' === $op || 'close' === $op ) {
			$controls = null;
			if ( isset( $flags['control'] ) ) {
				$controls = [];
				foreach ( explode( ',', $flags['control'] ) as $pair ) {
					[ $method, $amount ] = array_pad( explode( '=', $pair ), 2, '' );
					if ( isset( $controls[ $method ] ) || !preg_match( '/^-?\d+(\.\d{1,2})?$/D', $amount ) ) {
						throw new RuntimeException( 'control_invalido' );
					}
					$controls[ $method ] = Contract::cents( $amount );
				}
			}
			return $publisher->reconcile( (string) ( $flags['month'] ?? '' ), $controls, 'close' === $op );
		}
		if ( 'publish' === $op ) {
			// DW-09. --if-stale only recovers a missed cut; it never creates the first one.
			if ( true === ( $flags['if-stale'] ?? false ) ) {
				$through = $db->query( 'SELECT through_day FROM dw_publication WHERE id=1' )->fetchColumn();
				if ( !$through || $through >= Health::expected( $now ) ) {
					return [ 'skipped' => true, 'through' => $through ?: null ];
				}
			}
			return $publisher->publish( $flags['through'] ?? $yesterday );
		}
		if ( 'America/Bogota' !== wp_timezone_string() || 'COP' !== get_woocommerce_currency() ) {
			throw new RuntimeException( 'verificar_moneda_y_zona' );
		}
		bsc_business_load();
		if ( 'stock' === $op ) {
			return [ 'locations' => Inventory::capture( $db ) ];
		}
		$cursor = $db->query( "SELECT * FROM dw_cursor WHERE job='orders'" )->fetch( PDO::FETCH_ASSOC );
		$ledger = get_option( 'bsc_bi_schema' ) ? \BSC_Business_Ledger::load( '2000-01-01' ) : [];
		$loader = new Loader( $db, new Costs( $db, $ledger ) );
		$source = [ \BSC_Business_Store::class, 'changes' ];
		// DW-09. A cut-off batch keeps its own range: finish it before computing the next one.
		$recovered = [];
		if ( $cursor && !$cursor['complete'] && ( 'sync' === $op || 'rebuild' === $op ) ) {
			$recovered = [ 'recovered' => $loader->load( $cursor['since_utc'], $cursor['until_utc'], $source, 'wc_get_order', true )['run'] ];
		}
		$time = static fn( string $day ) => ( new DateTimeImmutable( Inputs::date( $day ), $zone ) )->getTimestamp();
		if ( 'resume' === $op ) {
			if ( !$cursor || $cursor['complete'] ) {
				throw new RuntimeException( 'sin_pendientes' );
			}
			$from = $cursor['since_utc'];
			$until = $cursor['until_utc'];
		} elseif ( 'rebuild' === $op ) {
			$range = $db->query( "SELECT * FROM dw_cursor WHERE job='coverage'" )->fetch( PDO::FETCH_ASSOC );
			if ( !$range ) {
				throw new RuntimeException( 'requiere_carga_inicial' );
			}
			$from = $range['since_utc'];
			$until = $range['until_utc'];
		} elseif ( 'sync' === $op ) {
			$end = $db->query( "SELECT until_utc FROM dw_cursor WHERE job='coverage'" )->fetchColumn();
			if ( !$end ) {
				throw new RuntimeException( 'requiere_carga_inicial' );
			}
			$from = gmdate( 'Y-m-d H:i:s', strtotime( $end . ' UTC' ) - 3 * DAY_IN_SECONDS );
			$until = gmdate( 'Y-m-d H:i:s', time() - 60 );
		} else {
			$from = gmdate( 'Y-m-d H:i:s', $time( $flags['from'] ?? '' ) );
			$to = $flags['to'] ?? $yesterday;
			if ( $to >= $today ) {
				throw new RuntimeException( 'solo_dias_completos' );
			}
			$until = gmdate( 'Y-m-d H:i:s', $time( $to ) + DAY_IN_SECONDS );
		}
		return $loader->load( $from, $until, $source, 'wc_get_order', $apply ) + $recovered;
	}

	private static function control( string $op, array $flags ): array {
		$db = Database::connect( 'WRITER' );
		// A partial copy may lack any table: report it as different instead of failing on the schema.
		if ( 'verify-copy' === $op ) {
			return Backup::verify( $db, json_decode( (string) stream_get_contents( STDIN ), true ) );
		}
		if ( (int) $db->query( 'SELECT MAX(version) FROM dw_schema' )->fetchColumn() !== Schema::VERSION ) {
			throw new RuntimeException( 'migracion_requerida' );
		}
		if ( 'fingerprint' === $op ) {
			return Backup::fingerprint( $db );
		}
		self::checkRegister( $db );
		return CostControl::check( $db, STDIN, (string) ( $flags['month'] ?? '' ) );
	}

	private static function checkRegister( Database $db ): void {
		$register = get_option( 'bsc_dw_erasure_v1', [] );
		$tokens = array_keys( $register['tokens'] ?? [] );
		$done = $db->query( 'SELECT token FROM dw_suppressed' )->fetchAll( PDO::FETCH_COLUMN );
		if ( ( $register['check'] ?? '' ) !== Privacy::token( 1 ) ||
			count( $tokens ) !== count( $done ) || array_diff( $tokens, $done ) ) {
			throw new RuntimeException( 'reaplicar_bajas_primero' );
		}
	}
}

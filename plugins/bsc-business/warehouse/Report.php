<?php
declare(strict_types=1);
namespace BSC\Warehouse;

final class Report {
	public static function month( Database $db, string $month ): ?array {
		if ( !preg_match( '/^\d{4}-(0[1-9]|1[012])$/D', $month ) ) {
			throw new \InvalidArgumentException( 'mes_invalido' );
		}
		$sums = [];
		foreach ( array_keys( Contract::METRICS ) as $metric ) {
			$sums[] = "SUM(d.$metric) AS $metric";
		}
		$row = $db->query(
			'SELECT p.published, p.through_day, p.from_day, p.run_id, p.issues AS load_issues, ' . implode( ',', $sums ) . ',
			 SUM(d.missing) missing, IF(SUM(d.missing)+SUM(d.issues)=0,SUM(d.margin),NULL) margin
			 FROM dw_publication p JOIN dw_daily d ON d.run_id=p.run_id
			 WHERE p.id=1 AND d.business_day>=? AND d.business_day<DATE_ADD(?, INTERVAL 1 MONTH)
			 GROUP BY p.id', [ $month . '-01', $month . '-01' ]
		)->fetch( \PDO::FETCH_ASSOC );
		return $row ?: null;
	}

	public static function render(): void {
		if ( !bsc_business_can_manage_finance() || !getenv( 'BSC_DW_READER_USER' ) ) {
			return;
		}
		try {
			$now = new \DateTimeImmutable( 'yesterday', new \DateTimeZone( Contract::ZONE ) );
			$month = $now->format( 'Y-m' );
			$row = self::month( Database::connect( 'READER' ), $month );
		} catch ( \Throwable $e ) {
			echo '<p role="alert">Almacén sin conexión. El informe habitual sigue disponible.</p>';
			return;
		}
		if ( !$row ) {
			echo '<p>Sin movimientos publicados para el mes del último día completo.</p>';
			return;
		}
		echo '<details><summary>' . esc_html( "Cierre comercial · $month · COP" ) . '</summary>';
		echo '<p>' . esc_html( "Cobertura de la carga {$row['from_day']} a {$row['through_day']}. Publicado {$row['published']} UTC." ) . '</p>';
		if ( $row['load_issues'] || $row['through_day'] < $now->format( 'Y-m-d' ) || $row['from_day'] > $month . '-01' ) {
			echo '<p role="alert">Corte provisional. Revisa pendientes y cobertura antes de usar los importes.</p>';
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( Contract::METRICS + [ 'missing' => 'Movimientos con costos pendientes', 'margin' => 'Contribución antes de pauta' ] as $key => $title ) {
			$amount = $row[ $key ];
			if ( null === $amount ) {
				$value = 'Pendiente';
			} elseif ( in_array( $key, [ 'orders', 'baskets', 'seats', 'issues', 'missing' ], true ) ) {
				$value = (string) $amount;
			} else {
				$value = number_format( (int) $amount / 100, 2, ',', '.' );
			}
			echo '<tr><th scope="row">' . esc_html( $title ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></details>';
	}
}

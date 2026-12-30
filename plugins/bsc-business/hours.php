<?php
/** Weekday × hour, grouped by when each verified order was created. */
defined( 'ABSPATH' ) || exit;
if ( ! bsc_business_can_view() || ! isset( $bi ) ) {
	return;
}
$axis = bsc_business_filter( 'axis', $axes );
$focus = bsc_business_filter( 'focus' );
$scopes = array( 'all' => 'Todos los canales' ) + $channels;
$scope = bsc_business_filter( 'scope', $scopes, 'all' );
$focused = isset( $bi['ranks'][ $axis ][ $focus ] );
if ( $focused ) {
	$slots = $bi['ranks'][ $axis ][ $focus ]['slots'];
	?>
	<p><strong><?php echo esc_html( $label_for( $axis, $focus ) ); ?></strong> · Todos los canales · <a href="<?php echo esc_url( $url( $axis ) ); ?>">Volver al listado</a> · <a href="<?php echo esc_url( $url( 'hours' ) ); ?>">Quitar filtro</a></p>
	<?php
} else {
	if ( $axis ) {
		echo '<p class="bsc-business__warning">La selección ya no figura en el corte. Se muestra el canal completo.</p>';
	}
	$filter_form( array( 'scope' => array( 'Canal', $scopes, $scope ) ) );
	$slots = array_map( static fn( $row ) => $row['orders'], $bi['hours'][ $scope ] ?? array() );
}
$days = array_fill( 0, 7, 0 );
$hours = array_fill( 0, 24, 0 );
$revenue = array_fill( 0, 24, 0.0 );
$revenue_days = array_fill( 0, 7, 0.0 );
foreach ( $slots as $slot => $count ) {
	$day = intdiv( $slot, 24 );
	$hour = $slot % 24;
	$days[ $day ] += $count;
	$hours[ $hour ] += $count;
	if ( ! $focused ) {
		$revenue[ $hour ] += $bi['hours'][ $scope ][ $slot ]['paid'];
		$revenue_days[ $day ] += $bi['hours'][ $scope ][ $slot ]['paid'];
	}
}
$total = array_sum( $slots );
$peak = $slots ? max( $slots ) : 0;
$ties = static fn( array $counts ) => array_keys( $counts, max( $counts ), true );
?>
<p>Pedidos pagados del <?php echo esc_html( $window ); ?>, agrupados por día y hora de <strong>creación</strong> en <?php echo esc_html( $report['timezone'] ); ?>. Se cuentan pedidos, incluso si hubo devolución posterior.</p>
<?php
$cutoff = new DateTimeImmutable( $report['generated'] );
$bogota = $cutoff->setTimezone( new DateTimeZone( 'America/Bogota' ) );
if ( $cutoff->getOffset() !== $bogota->getOffset() ) : ?>
	<p class="bsc-business__warning">La hora del sitio difiere de la de Colombia. Al generar el informe eran las <?php echo esc_html( $cutoff->format( 'H:i' ) ); ?> del sitio y las <?php echo esc_html( $bogota->format( 'H:i' ) ); ?> en Bogotá. Confirma la zona de WordPress antes de programar campañas.</p>
<?php endif; ?>
<?php if ( ! $total ) : ?>
	<p class="bsc-business__warning">No hay pedidos con horario para esta selección.</p>
	<?php return; ?>
<?php endif; ?>
<div class="bsc-kpi-grid">
	<?php foreach ( array(
		array( 'Pedidos con horario', $total, '12 semanas de pagos' ),
		array( 'Día con más pedidos', $weekdays[ $ties( $days )[0] ], max( $days ) . ' pedidos' . ( count( $ties( $days ) ) > 1 ? ' · Empate' : '' ) ),
		array( 'Hora con más pedidos', sprintf( '%02d h', $ties( $hours )[0] ), max( $hours ) . ' pedidos' . ( count( $ties( $hours ) ) > 1 ? ' · Empate' : '' ) ),
		array( 'Mayor concentración', $slot_name( $ties( $slots )[0] ), $peak . ' pedidos' . ( count( $ties( $slots ) ) > 1 ? ' · Empate' : '' ) ),
	) as [ $title, $value, $note ] ) : ?>
		<div class="bsc-kpi-card"><div class="bsc-kpi-label"><?php echo esc_html( $title ); ?></div><div class="bsc-kpi-value"><?php echo esc_html( $value ); ?></div><div><?php echo esc_html( $note ); ?></div></div>
	<?php endforeach; ?>
</div>
<?php if ( $total < 50 || $peak < 5 ) : ?>
	<p class="bsc-business__warning">Pocos pedidos para elegir un horario de campaña. Considera estas franjas exploratorias hasta tener 50 pedidos y al menos 5 en la franja más activa.</p>
<?php endif; ?>
<div class="bsc-business__scroll">
	<table class="widefat bsc-business__heat">
		<caption>Pedidos por hora · un tono más oscuro indica mayor frecuencia</caption>
		<thead><tr><th>Día</th>
			<?php foreach ( $hours as $h => $_ ) : ?><th scope="col"><?php echo esc_html( sprintf( '%02d', $h ) ); ?></th><?php endforeach; ?>
			<th>Total</th>
		</tr></thead>
		<tbody>
		<?php foreach ( $weekdays as $day => $name ) : ?>
			<tr><th scope="row"><?php echo esc_html( $name ); ?></th>
			<?php foreach ( $hours as $h => $_ ) :
				$slot = $day * 24 + $h;
				$count = $slots[ $slot ] ?? 0;
				$note = $slot_name( $slot ) . ' · ' . $count . ' pedidos';
				if ( ! $focused ) {
					$note .= ' · ' . $display( $bi['hours'][ $scope ][ $slot ]['paid'] ?? 0, 'money' );
				}
				?>
				<td data-level="<?php echo esc_attr( ceil( 4 * $count / $peak ) ); ?>" title="<?php echo esc_attr( $note ); ?>"><?php echo esc_html( $count ?: '·' ); ?></td>
			<?php endforeach; ?>
			<th><?php echo esc_html( $days[ $day ] ); ?></th></tr>
		<?php endforeach; ?>
		</tbody>
		<tfoot><tr><th>Total</th>
			<?php foreach ( $hours as $count ) : ?><th><?php echo esc_html( $count ); ?></th><?php endforeach; ?>
			<th><?php echo esc_html( $total ); ?></th>
		</tr></tfoot>
	</table>
</div>
<?php if ( ! $focused ) : ?>
	<div class="bsc-admin-reports__split-grid">
	<?php foreach ( array( array( 'Día', $days, $revenue_days ), array( 'Hora', $hours, $revenue ) ) as [ $title, $counts, $sums ] ) :
		arsort( $sums, SORT_NUMERIC );
		?>
		<section><h3>Cobros por <?php echo esc_html( strtolower( $title ) ); ?></h3>
		<table class="widefat striped"><thead><tr><th><?php echo esc_html( $title ); ?></th><th>Pedidos</th><th>Cobros</th><th>Ticket</th></tr></thead><tbody>
		<?php foreach ( $sums as $i => $sum ) :
			if ( ! $counts[ $i ] ) {
				continue;
			}
			?>
			<tr><th scope="row"><?php echo esc_html( 7 === count( $counts ) ? $weekdays[ $i ] : sprintf( '%02d h', $i ) ); ?></th>
			<td><?php echo esc_html( $counts[ $i ] ); ?></td><td><?php echo esc_html( $display( $sum, 'money' ) ); ?></td><td><?php echo esc_html( $display( $sum / $counts[ $i ], 'money' ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table></section>
	<?php endforeach; ?>
	</div>
<?php endif; ?>
<p class="description">Para ver una referencia, categoría o marca, abre su nombre en el listado. Las horas indican cuándo se registraron pedidos, sin medir el efecto de enviar publicidad a esa hora. En el conjunto de los canales faltó la fecha de creación en <?php echo esc_html( $bi['missing_time'] ); ?> pedidos.</p>

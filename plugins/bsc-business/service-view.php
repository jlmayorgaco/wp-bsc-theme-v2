<?php
/** BI-05: rotation and lost service from the completed calculation. Aggregates per reference only. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $f, $download, $cards, $pct ) || ! bsc_business_can_manage_finance() ) {
	return;
}
$sv = $f['service'] ?? array();
$t = ( $sv['totals'] ?? array() ) + array( 'unknown_stock' => 0, 'estimated_refs' => 0, 'lost_units' => 0, 'lost_sales' => 0, 'unpriced_refs' => 0, 'censored' => 0 );
$num = static fn( $value, int $d = 1 ) => null === $value ? 'Sin dato' : number_format_i18n( $value, $d );
$money = static fn( $value ) => null === $value ? 'Sin precio' : html_entity_decode( wp_strip_all_tags( wc_price( $value, array( 'decimals' => 0 ) ) ), ENT_QUOTES, 'UTF-8' );
?>
<div class="bsc-business__filters">
	<h2>Rotación y servicio perdido</h2>
	<?php $download( 'service', 'Rotación CSV' ); ?>
	<?php $download( 'repurchase', 'Recompra por cohorte CSV' ); ?>
</div>
<?php if ( empty( $sv['rows'] ) ) : ?>
	<p class="bsc-business__warning">Todavía no hay observaciones diarias de stock. Cada cálculo guarda una por día; la rotación aparece cuando una referencia acumula <?php echo esc_html( BSC_Business_Retention::MIN_DAYS ); ?> días con stock.</p>
	<?php return; ?>
<?php endif; ?>
<?php
$failed = $sv['failed_by_stock'] ?? null;
$cards( array(
	array( 'Referencias observadas', $t['refs'], $t['unobserved'] . ' sin ninguna observación de stock · ' . $t['unknown_stock'] . ' con stock actual desconocido' ),
	array( 'Con muestra suficiente', $t['ranked'], 'Mínimo ' . BSC_Business_Retention::MIN_DAYS . ' días con stock' ),
	array( 'Días agotado con demanda', $t['lost_days'], $t['with_loss'] . ' referencias · ' . $t['censored'] . ' con demanda censurada' ),
	array( 'Ventas perdidas (estimación)', $money( $t['lost_sales'] ), $num( $t['lost_units'] ) . ' unidades en ' . $t['estimated_refs'] . ' referencias' . ( $t['unpriced_refs'] ? ' · ' . $t['unpriced_refs'] . ' sin precio' : '' ) ),
	array( 'Intentos rechazados por stock', null === $failed ? 'Sin dato' : $failed, null === $failed ? 'Sin registro de intentos en la ventana' : 'Desde ' . $sv['requests_from'] . ', en días agotados observados' ),
) );
?>
<p class="description">Ventana de <?php echo esc_html( $sv['window'] ); ?> días. Rotación = unidades vendidas en días con stock dividido por el stock medio de esos días. Días de inventario = stock actual dividido por la demanda diaria medida en días con stock; si el stock actual es desconocido se muestra «Desconocido», nunca cero. Un día sin observación no se cuenta como agotado. Un día agotado cuenta con demanda si la referencia vendió mientras tenía stock o si ese día hubo un intento de compra rechazado por falta de stock.</p>
<p class="description"><strong>Las ventas perdidas son una estimación</strong> con el método de demanda censurada de reposición: en cada día agotado se supone la demanda diaria medida en los días con stock, valorada al precio medio cobrado en los últimos 28 días. No es una venta registrada ni se suma a los cobros. Sin muestra suficiente no se estima ni se ordena la referencia.</p>
<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Referencia</th><th>Días observados</th><th>Días con stock</th><th>Días agotado</th><th>Unidades</th><th>Stock actual</th><th>Días de inventario</th><th>Rotación del periodo</th><th>Rotación a 30 días</th><th>Demanda</th><th>Días agotado con demanda</th><th>Unidades perdidas (est.)</th><th>Ventas perdidas (est.)</th></tr></thead><tbody>
	<?php foreach ( $sv['rows'] as $ref => $r ) :
		$r += array( 'stock' => null, 'days_inventory' => null, 'demand_status' => null, 'lost_units' => null, 'lost_sales' => null );
		$thin = 'Muestra insuficiente';
		?>
		<tr><th scope="row"><?php echo esc_html( $r['name'] ); ?></th>
		<td><?php echo esc_html( $r['observed'] . ' de ' . $r['window'] ); ?></td><td><?php echo esc_html( $r['available_days'] ); ?></td><td><?php echo esc_html( $r['out_days'] ); ?></td>
		<td><?php echo esc_html( $r['units'] ); ?></td>
		<td><?php echo esc_html( null === $r['stock'] ? 'Desconocido' : $r['stock'] ); ?></td>
		<td><?php echo esc_html( ! $r['ranked'] ? $thin : ( null === $r['stock'] ? 'Desconocido' : ( null === $r['days_inventory'] ? 'Sin ventas' : $num( $r['days_inventory'], 0 ) ) ) ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['rotation'], 2 ) : $thin ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['rotation_30'], 2 ) : $thin ); ?></td>
		<td><?php echo esc_html( BSC_Business_Replenishment::STATUS[ $r['demand_status'] ?? 'unknown' ] ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['lost_days'], 0 ) : $thin ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['lost_units'], 1 ) : $thin ); ?></td>
		<td><?php echo esc_html( ! $r['ranked'] ? $thin : ( null === $r['lost_units'] ? 'Sin dato' : $money( $r['lost_sales'] ) ) ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
</div>

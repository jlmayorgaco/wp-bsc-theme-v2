<?php
/** BI-05: rotation and lost service from the completed calculation. Aggregates per reference only. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $f, $download, $cards, $pct ) || ! bsc_business_can_manage_finance() ) {
	return;
}
$sv = $f['service'] ?? array();
$t = $sv['totals'] ?? array();
$num = static fn( $value, int $d = 1 ) => null === $value ? 'Sin dato' : number_format_i18n( $value, $d );
?>
<div class="bsc-business__filters">
	<h2>Rotación y servicio perdido</h2>
	<?php $download( 'service', 'Rotación CSV' ); ?>
</div>
<?php if ( empty( $sv['rows'] ) ) : ?>
	<p class="bsc-business__warning">Todavía no hay observaciones diarias de stock. Cada cálculo guarda una por día; la rotación aparece cuando una referencia acumula <?php echo esc_html( BSC_Business_Retention::MIN_DAYS ); ?> días con stock.</p>
	<?php return; ?>
<?php endif; ?>
<?php
$cards( array(
	array( 'Referencias observadas', $t['refs'], $t['unobserved'] . ' sin ninguna observación de stock' ),
	array( 'Con muestra suficiente', $t['ranked'], 'Mínimo ' . BSC_Business_Retention::MIN_DAYS . ' días con stock' ),
	array( 'Con días agotados y demanda previa', $t['with_loss'], $t['lost_days'] . ' días agotados en total' ),
	array( 'Pedidos fallidos por stock', 'Sin dato', 'No se guarda el motivo del fallo' ),
) );
?>
<p class="description">Ventana de <?php echo esc_html( $sv['window'] ); ?> días. Rotación = unidades vendidas en días con stock dividido por el stock medio de esos días. Un día sin observación no se cuenta como agotado. Los días agotados solo se atribuyen a la referencia si vendió mientras tenía stock. No se ordena ni se compara una referencia sin muestra suficiente, y no se estiman ventas perdidas en dinero.</p>
<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Referencia</th><th>Días observados</th><th>Días con stock</th><th>Días agotado</th><th>Unidades</th><th>Stock medio</th><th>Rotación del periodo</th><th>Rotación a 30 días</th><th>Días perdidos</th></tr></thead><tbody>
	<?php foreach ( $sv['rows'] as $ref => $r ) : ?>
		<tr><th scope="row"><?php echo esc_html( $r['name'] ); ?></th>
		<td><?php echo esc_html( $r['observed'] . ' de ' . $r['window'] ); ?></td><td><?php echo esc_html( $r['available_days'] ); ?></td><td><?php echo esc_html( $r['out_days'] ); ?></td>
		<td><?php echo esc_html( $r['units'] ); ?></td><td><?php echo esc_html( $num( $r['avg_stock'] ) ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['rotation'], 2 ) : 'Muestra insuficiente' ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['rotation_30'], 2 ) : 'Muestra insuficiente' ); ?></td>
		<td><?php echo esc_html( $r['ranked'] ? $num( $r['lost_days'], 0 ) : 'Muestra insuficiente' ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
</div>

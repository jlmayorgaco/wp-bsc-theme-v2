<?php
/** Scenario comparison. This screen never sends purchase orders. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $f ) || ! bsc_business_can_manage_finance() ) {
	return;
}
$plans = $f['plans'];
$scenario = (int) bsc_business_filter( 'scenario', array( 50 => true, 100 => true, 150 => true ), '100' );
$plan = $plans[ $scenario ] ?? null;
$buy = $plan['buy'] ?? array();
$rows = $f['rows'];
$quotes = count( array_filter( $rows, static fn( $r ) => isset( $r['supplier'] ) ) );
$eligible = count( array_filter( $rows, static fn( $r ) => isset( $r['qty'] ) ) );
$reasons = array_count_values( array_column( $rows, 'reason' ) );
$capital = $f['capital'];
arsort( $reasons );
?>
<div class="bsc-business__filters">
	<h2>Plan de compra a 90 días</h2>
	<a class="button" href="<?php echo esc_url( $edit( 'budget' ) ); ?>">Fijar presupuesto</a>
	<a class="button" href="<?php echo esc_url( $edit( 'quote' ) ); ?>">Cargar cotizaciones</a>
	<?php $download( 'plan', 'Plan y pendientes CSV', $scenario ); ?>
</div>
<?php
$cards( array(
	array( 'Presupuesto base', $f['budget'] ? $cop( $f['budget'] ) : 'Por definir', 'Disponible para la próxima compra' ),
	array( 'Stock valorado', $capital['priced'] ? $cop( $capital['value'] ) : 'Sin costos', $capital['priced'] . ' de ' . $capital['stock'] . ' unidades con costo' ),
	array( 'Sin ventas en 56 días', $capital['idle_refs'] ? $cop( $capital['idle'] ) : 'Sin señal', 'Exige costo y 28 días con stock observado' ),
) );
?>
<p class="description">La valoración multiplica las unidades actuales por el último costo vigente registrado. Se excluyen <?php echo esc_html( $capital['unknown'] ); ?> referencias sin conteo. Las cotizaciones se usan únicamente para la próxima compra.</p>
<?php if ( $capital['idle_refs'] ) : ?>
	<details><summary>Revisar capital sin rotación · <?php echo esc_html( count( $capital['idle_refs'] ) ); ?> referencias</summary>
	<ul><?php foreach ( array_slice( $capital['idle_refs'], 0, 20, true ) as $ref => $value ) : ?>
		<li><?php echo esc_html( $rows[ $ref ]['name'] . ' · ' . $rows[ $ref ]['stock'] . ' uds. · ' . $cop( $value ) ); ?></li>
	<?php endforeach; ?></ul></details>
<?php endif; ?>
<p>Se revisaron <?php echo esc_html( count( $rows ) ); ?> referencias y variantes. Hay <?php echo esc_html( $quotes ); ?> con cotización y <?php echo esc_html( $eligible ); ?> candidatas con margen positivo y necesidad de compra.</p>
<?php if ( ! $plan || ! $eligible ) : ?>
	<p class="bsc-business__warning">
		<?php if ( ! $plan ) : ?>Falta un presupuesto positivo en COP. <?php endif; ?>
		<?php if ( ! $quotes ) : ?>Empieza con una referencia vendida. Registra el costo de la próxima compra y sus plazos. <?php elseif ( ! $eligible ) : ?>Ninguna referencia cumple los criterios de compra. Revisa los motivos abajo. <?php endif; ?>
		Con menos de 14 días observados con existencias, el cálculo requiere una demanda manual de 30 días.
	</p>
<?php endif; ?>
<?php if ( $plans ) : ?>
	<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Escenario</th><th>Presupuesto</th><th>Inversión</th><th>Saldo</th><th>Unidades</th><th>Aporte potencial</th><th>Método</th></tr></thead><tbody>
	<?php foreach ( $plans as $pct_budget => $p ) : ?>
		<tr><th scope="row"><a href="<?php echo esc_url( $url( 'imports', array( 'scenario' => $pct_budget ) ) ); ?>"><?php echo esc_html( $pct_budget . ' %' . ( $scenario === $pct_budget ? ' · Seleccionado' : '' ) ); ?></a></th>
		<td><?php echo esc_html( $cop( $p['budget'] ) ); ?></td><td><?php echo esc_html( $cop( $p['spent'] ) ); ?></td>
		<td><?php echo esc_html( $cop( $p['budget'] - $p['spent'] ) ); ?></td><td><?php echo esc_html( array_sum( $p['buy'] ) ); ?></td>
		<td><?php echo esc_html( $cop( $p['margin'] ) ); ?></td><td><?php echo esc_html( 'exact' === $p['method'] ? 'Óptimo del modelo' : 'Por aporte por peso' ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
	</div>
	<p class="description">Elige un porcentaje para ver el detalle. El aporte supone que se venden todas las unidades propuestas al precio neto indicado. El plan aproximado por aporte por peso se usa si el problema supera el límite de cálculo. No se envían órdenes a proveedores.</p>
<?php endif; ?>
<?php if ( $buy ) :
	$vendors = array();
	$manual = 0;
	foreach ( $buy as $ref => $n ) {
		$r = $rows[ $ref ];
		$vendors[ $r['supplier'] ] = ( $vendors[ $r['supplier'] ] ?? 0 ) + $n * $r['cost'];
		$manual += (int) $r['manual'];
	}
	?>
	<h3>Compra propuesta · <?php echo esc_html( $scenario . ' %' ); ?></h3>
	<p><?php echo esc_html( count( $buy ) . ' referencias · ' . $manual . ' con demanda manual · ' . count( $vendors ) . ' proveedores' ); ?></p>
	<p><?php foreach ( $vendors as $vendor => $spent ) : ?><span class="bsc-business__driver"><?php echo esc_html( $vendor . ' · ' . $cop( $spent ) ); ?></span><?php endforeach; ?></p>
	<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Referencia</th><th>Proveedor</th><th>Stock</th><th>En camino</th><th>Plazo</th><th>Demanda 30 días</th><th>Comprar</th><th>Inversión</th><th>Aporte potencial</th></tr></thead><tbody>
	<?php foreach ( $buy as $ref => $n ) :
		$r = $rows[ $ref ];
		?>
		<tr><th scope="row"><a href="<?php echo esc_url( $edit( 'quote', $ref ) ); ?>"><?php echo esc_html( $r['name'] ); ?></a>
			<?php if ( $r['gap'] ) : ?><br><strong class="bsc-business__down"><?php echo esc_html( $r['gap'] . ' uds. sin cubrir antes de la llegada' ); ?></strong><?php endif; ?>
		</th><td><?php echo esc_html( $r['supplier'] ); ?></td><td><?php echo esc_html( $r['stock'] ); ?></td>
		<td><?php echo esc_html( $r['incoming'] . ' ' . $r['eta'] ); ?></td><td><?php echo esc_html( $r['lead'] . ' días' ); ?></td>
		<td><?php echo esc_html( number_format_i18n( $r['rate'] * 30, 1 ) . ( $r['manual'] ? ' · Manual' : ' · Historial' ) ); ?></td>
		<td><strong><?php echo esc_html( $n ); ?></strong></td><td><?php echo esc_html( $cop( $n * $r['cost'] ) ); ?></td><td><?php echo esc_html( $cop( $n * $r['unit_margin'] ) ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
	</div>
<?php endif; ?>
<?php $rep = BSC_Business_Replenishment::summary( $rows ); ?>
<h3>Sugerido frente a la regla actual</h3>
<p><?php echo esc_html( $rep['new'] . ' referencias en revisión por ser nuevas · ' . $rep['stockout'] . ' agotadas por mucho tiempo (demanda no medible, no es demanda cero) · ' . $rep['only_model'] . ' que solo pide el modelo · ' . $rep['only_rule'] . ' que solo pide la regla de stock bajo · ' . $rep['both'] . ' en las que coinciden. ' ); ?>
	<?php echo esc_html( null === $rep['median_error'] ? 'Aún no hay historial para medir el error.' : 'Error mediano de la demanda en las últimas 4 semanas: ' . number_format_i18n( $rep['median_error'] * 100, 0 ) . ' %.' ); ?>
	<?php echo esc_html( ' ' . $rep['censored'] . ' con demanda censurada (medida solo en días con stock) · ' . $rep['pending'] . ' sugerencias ' . strtolower( BSC_Business_Replenishment::APPROVAL ) . '.' ); ?></p>
<?php if ( $rep['policy_refs'] ) : ?>
<p><?php echo esc_html( 'Simulación de las últimas 4 semanas en ' . $rep['policy_refs'] . ' referencias con cotización: días agotados con el sugerido ' . $rep['model_stockout_days'] . ' frente a ' . $rep['rule_stockout_days'] . ' con la regla actual · capital medio en bodega ' . $cop( $rep['model_capital'] ) . ' frente a ' . $cop( $rep['rule_capital'] ) . '.' ); ?></p>
<?php endif; ?>
<p class="description">La regla actual pide reponer cuando el stock llega al umbral de stock bajo de Configuración. El error compara lo previsto con lo vendido en los días con stock de las últimas 4 semanas, usando solo los días anteriores para calcular el ritmo. La simulación parte del stock observado hace 4 semanas; en los días agotados usa el ritmo anterior, porque lo vendido ese día no mide la demanda. La regla compra el mínimo del proveedor al llegar al umbral; el sugerido cubre entrega, revisión y seguridad. Solo lectura: no se crean órdenes ni se cambia stock.</p>
<h3>Qué revisar antes de comprar</h3>
<p class="description">Las ventas de 28 días son unidades pagadas antes de devoluciones. La velocidad automática usa hasta 56 días con observación de stock positivo. Si se indicó demanda manual, prevalece mientras la cotización esté vigente. Confirma reservas, vencimientos, costo de divisa y mínimos globales de proveedor antes de aprobar una compra.</p>
<?php
$reason = bsc_business_filter( 'reason', $reasons );
$ordered = array();
foreach ( array_keys( $f['items'] + $rows ) as $ref ) {
	if ( '' === $reason || $reason === $rows[ $ref ]['reason'] ) {
		$ordered[ $ref ] = $rows[ $ref ];
	}
}
uasort( $ordered, static fn( $a, $b ) => isset( $b['supplier'] ) <=> isset( $a['supplier'] ) );
$pages = max( 1, (int) ceil( count( $ordered ) / 25 ) );
$page = min( $pages, max( 1, absint( bsc_business_filter( 'num' ) ) ) );
?>
<nav class="bsc-business__nav" aria-label="Motivo de revisión">
	<?php foreach ( array( '' => count( $rows ) ) + $reasons as $name => $count ) : ?>
		<a href="<?php echo esc_url( $url( 'imports', array( 'scenario' => $scenario, 'reason' => $name ) ) ); ?>" <?php if ( $reason === $name ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( ( $name ?: 'Todas' ) . ' · ' . $count ); ?></a>
	<?php endforeach; ?>
</nav>
<div class="bsc-business__scroll">
<table class="widefat striped"><thead><tr><th>Producto o variante</th><th>Stock</th><th>Vendidas 28 días</th><th>Días con stock / observados</th><th>Estado de la demanda</th><th>Regla actual</th><th>Error 4 semanas</th><th>Costo puesto en bodega</th><th>Aporte unitario</th><th>Decisión</th></tr></thead><tbody>
<?php foreach ( array_slice( $ordered, 25 * ( $page - 1 ), 25, true ) as $ref => $r ) : ?>
	<tr><th scope="row"><a href="<?php echo esc_url( $edit( 'quote', $ref ) ); ?>"><?php echo esc_html( $r['name'] ); ?></a></th>
	<td><?php echo esc_html( $r['stock'] ?? 'Sin cifra' ); ?></td><td><?php echo esc_html( $f['items'][ $ref ]['qty'] ?? 0 ); ?></td>
	<td><?php echo esc_html( $r['demand']['days'] . ' / ' . $r['demand']['observed'] ); ?></td>
	<td><?php echo esc_html( BSC_Business_Replenishment::STATUS[ $r['status'] ?? 'unknown' ] ); ?></td><td><?php echo esc_html( $r['compare'] ?? '' ); ?></td>
	<td><?php echo esc_html( isset( $r['backtest']['error'] ) ? number_format_i18n( $r['backtest']['error'] * 100, 0 ) . ' %' : 'Sin dato' ); ?></td>
	<td><?php echo esc_html( $cop( $r['cost'] ?? null ) ); ?></td><td><?php echo esc_html( $cop( $r['unit_margin'] ?? null ) ); ?></td>
	<td><?php echo esc_html( isset( $buy[ $ref ] ) ? 'Revisar compra de ' . $buy[ $ref ] : ( isset( $r['qty'] ) && $plan ? 'Fuera del presupuesto asignado' : $r['reason'] ) ); ?></td></tr>
<?php endforeach; ?>
</tbody></table>
</div>
<div class="bsc-business__filters">
	<?php if ( $page > 1 ) : ?><a class="button" href="<?php echo esc_url( $url( 'imports', compact( 'scenario', 'reason' ) + array( 'num' => $page - 1 ) ) ); ?>">Anterior</a><?php endif; ?>
	<span><?php echo esc_html( 'Página ' . $page . ' de ' . $pages ); ?></span>
	<?php if ( $page < $pages ) : ?><a class="button" href="<?php echo esc_url( $url( 'imports', compact( 'scenario', 'reason' ) + array( 'num' => $page + 1 ) ) ); ?>">Siguiente</a><?php endif; ?>
</div>

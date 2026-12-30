<?php
/** Private analytical views. No live sales query on page load. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $report, $section ) || ! bsc_business_can_manage_finance() ) {
	return;
}
bsc_business_load();
$f = bsc_business_finance( $report );
if ( ! $f ) {
	echo '<p class="bsc-business__warning">Esta sección requiere un corte actualizado de WooCommerce en COP. Pulsa Actualizar ahora.</p>';
	return;
}
$today = current_datetime()->format( 'Y-m-d' );
$cop = static fn( $value ) => null === $value ? 'Pendiente' : $display( $value / 100, 'money' );
$ratio = static fn( $a, $b ) => $b > 0 && null !== $a ? $pct( $a / $b ) : 'Sin base';
$edit = static fn( $kind, $ref = '' ) => $url( 'costs', array( 'kind' => $kind, 'ref' => $ref ) );
$private_url = admin_url( 'admin-post.php' );
$nonce = static function ( $kind, $op ) use ( $report ): void {
	?>
	<input type="hidden" name="action" value="bsc_business_finance">
	<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
	<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>">
	<input type="hidden" name="snapshot" value="<?php echo esc_attr( $report['snapshot'] ); ?>">
	<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'bsc_finance' ) ); ?>">
	<?php
};
$download = static function ( $kind, $label, $scenario = 100 ) use ( $nonce, $private_url ): void {
	?>
	<form method="post" action="<?php echo esc_url( $private_url ); ?>">
		<?php $nonce( $kind, 'download' ); ?>
		<input type="hidden" name="scenario" value="<?php echo esc_attr( $scenario ); ?>">
		<button class="button"><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
};
$cards = static function ( array $cards ): void {
	?>
	<div class="bsc-kpi-grid">
		<?php foreach ( $cards as [ $title, $value, $note ] ) : ?>
			<div class="bsc-kpi-card"><div class="bsc-kpi-label"><?php echo esc_html( $title ); ?></div>
				<div class="bsc-kpi-value"><?php echo esc_html( $value ); ?></div>
				<div><?php echo esc_html( $note ); ?></div></div>
		<?php endforeach; ?>
	</div>
	<?php
};
$error_key = 'bsc_bi_error_' . get_current_user_id();
$error = get_transient( $error_key );
if ( $error ) :
	delete_transient( $error_key );
	?>
	<p class="bsc-business__warning" role="alert"><?php echo esc_html( $error ); ?></p>
<?php endif; ?>
<?php if ( $f['revision'] !== BSC_Business_Ledger::revision() ) : ?>
	<p class="bsc-business__warning" role="alert">Hay cambios pendientes de cálculo. Actualiza el informe antes de tomar decisiones.</p>
	<?php return; ?>
<?php endif; ?>
<?php if ( absint( bsc_business_filter( 'saved' ) ) ) : ?>
	<p class="bsc-business__actions" role="status">Se guardaron los datos de gestión. Versión del registro <?php echo esc_html( $f['revision'] ); ?>.</p>
<?php endif; ?>
<?php
if ( 'costs' === $section ) {
	require __DIR__ . '/finance-input.php';
	return;
}
if ( 'service' === $section ) {
	require __DIR__ . '/service-view.php';
	return;
}
if ( 'imports' === $section ) {
	require __DIR__ . '/finance-plan.php';
	return;
}
$c = $f['current'];
$actual = $c['actual'];
$missing = array_filter( $f['items'], static fn( $r ) => $r['known'] < $r['qty'] );
$first = array_key_first( $missing );
?>
<?php if ( isset( $f['assistance'] ) ) : ?>
	<?php
	$groups = $f['assistance'];
	$web_count = array_sum( array_column( $groups, 'count' ) );
	$reviewed = $web_count - $groups['unknown']['count'];
	?>
	<h2>¿Cuántas compras web se completaron sin ayuda?</h2>
	<p><?php echo esc_html( $dates( $now ) ); ?> · 28 días cerrados por fecha de pago.
		Con evidencia en <?php echo esc_html( "$reviewed de $web_count" ); ?> pedidos (<?php echo esc_html( $ratio( $reviewed, $web_count ) ); ?>).</p>
	<table class="widefat striped">
		<thead><tr><th scope="col">Compra web</th><th scope="col">Pedidos</th><th scope="col">Minutos de ayuda</th><th scope="col">Contribución con costos reales</th><th scope="col">Pedidos excluidos del margen</th></tr></thead>
		<tbody>
		<?php foreach ( array( 'autonomous' => 'Autónoma', 'assisted' => 'Asistida', 'unknown' => 'Desconocida' ) as $key => $label ) : ?>
			<?php $group = $groups[ $key ]; ?>
			<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
				<td><?php echo esc_html( $group['count'] ); ?></td>
				<td><?php echo esc_html( $group['minutes'] ?? 'Sin dato' ); ?></td>
				<td><?php echo esc_html( $cop( $group['margin'] ) ); ?></td>
				<td><?php echo esc_html( $group['count'] - $group['known'] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p>Clasifica la ayuda en el pedido y actualiza el corte. Solo cuentan los siete días previos al pago.
		Los minutos se muestran por separado. El margen excluye pedidos con costos incompletos o estimados y no descuenta tiempo de atención.</p>
<?php endif; ?>
<div class="bsc-business__filters">
	<h2>Margen de contribución antes de pauta</h2>
	<?php $download( 'profit', 'Detalle de 56 días CSV' ); ?>
</div>
<p><strong><?php echo esc_html( $dates( $now ) ); ?></strong> · Por fecha de pago. Se incluyen devoluciones de esos pedidos hasta el cierre. Se excluyen <?php echo esc_html( $f['excluded'] ); ?> pedidos de talleres o mixtos en 56 días.</p>
<?php
$cards( array(
	array( 'Con costos registrados', $cop( $actual['margin'] ), $actual['orders'] . ' pedidos · ' . $ratio( $actual['margin'], $actual['net'] ) . ' sobre ingreso neto' ),
	array( 'Con gastos estimados', $cop( $c['estimate']['margin'] ), $c['estimate']['orders'] . ' pedidos con tarifas' ),
	array( 'Cobros cubiertos', $ratio( $actual['paid'], $c['paid'] ), $ratio( $c['covered'], $c['paid'] ) . ' incluyendo estimados' ),
	array( 'Cobros sin margen calculable', $cop( $c['pending']['paid'] ), $c['pending']['orders'] . ' pedidos pendientes' ),
) );
?>
<?php if ( $first ) : ?>
	<p class="bsc-business__warning">
		<strong>Empieza por <?php echo esc_html( $f['inventory'][ $first ]['name'] ); ?>.</strong>
		Es la referencia con mayores ventas entre las que tienen costos pendientes. Hay <?php echo esc_html( count( $missing ) ); ?> referencias por completar.
		<a href="<?php echo esc_url( $edit( 'cost', $first ) ); ?>">Registrar costo y fecha de vigencia</a>
	</p>
<?php elseif ( $c['pending']['orders'] ) : ?>
	<p class="bsc-business__warning">Faltan gastos o ajustes de devolución. <a href="<?php echo esc_url( $edit( 'order' ) ); ?>">Completar por pedido</a> o <a href="<?php echo esc_url( $edit( 'rule' ) ); ?>">definir tarifas estimadas</a>.</p>
<?php elseif ( ! $c['paid'] ) : ?>
	<p class="bsc-business__warning">No hay pagos de mercancía en este periodo.</p>
<?php endif; ?>
<p class="description">Los grupos son independientes. El margen usa el cobro tras descuentos, resta reembolsos, impuestos netos, costo de mercancía consumida, guía, empaque, comisión y otros gastos variables. Incluye el envío cobrado. Quedan fuera pauta y costos fijos. La cobertura se pondera por el importe pagado antes de devoluciones.</p>
<h3>Comparación y canales</h3>
<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Grupo</th><th>Cobrado</th><th>Con costos registrados</th><th>Contribución registrada</th><th>Contribución estimada</th><th>Pedidos pendientes</th></tr></thead><tbody>
	<?php foreach ( array( '28 días actuales' => $c, '28 días anteriores' => $f['previous'] ) + $f['channels'] as $ch => $t ) : ?>
		<tr><th scope="row"><?php echo esc_html( $channels[ $ch ] ?? $ch ); ?></th>
			<td><?php echo esc_html( $cop( $t['paid'] ) ); ?></td><td><?php echo esc_html( $ratio( $t['actual']['paid'], $t['paid'] ) ); ?></td>
			<td><?php echo esc_html( $cop( $t['actual']['margin'] ) ); ?></td><td><?php echo esc_html( $cop( $t['estimate']['margin'] ) ); ?></td>
			<td><?php echo esc_html( $t['pending']['orders'] ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
</div>
<h3>Conciliación de cobros · últimos 28 días</h3>
<p><?php echo esc_html( $c['unchecked'] . ' sin contrastar · ' . $c['unmatched'] . ' con diferencias · ' . $cop( $c['difference'] ) . ' en diferencias absolutas.' ); ?>
	<a href="<?php echo esc_url( $edit( 'order' ) ); ?>">Registrar cobros externos por pedido</a></p>
<h3>Margen bruto de producto · últimos 28 días</h3>
<p class="description">Líneas después de descuentos y antes de impuestos, reembolsos y gastos compartidos. Se ordenan por ventas. Cada variante conserva su propio costo.</p>
<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Referencia</th><th>Unidades con costo</th><th>Ventas</th><th>Costo</th><th>Margen bruto</th><th>%</th></tr></thead><tbody>
	<?php foreach ( $f['items'] as $ref => $r ) :
		$cost = $r['known'] === $r['qty'] ? $r['cost'] : null;
		$gross = null !== $cost ? $r['sales'] - $cost : null;
		?>
		<tr><th scope="row"><a href="<?php echo esc_url( $edit( 'cost', $ref ) ); ?>"><?php echo esc_html( $f['inventory'][ $ref ]['name'] ); ?></a></th>
		<td><?php echo esc_html( $r['known'] . ' / ' . $r['qty'] ); ?></td><td><?php echo esc_html( $cop( $r['sales'] ) ); ?></td>
		<td><?php echo esc_html( $cop( $cost ) ); ?></td><td><?php echo esc_html( $cop( $gross ) ); ?></td><td><?php echo esc_html( $ratio( $gross, $r['sales'] ) ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
</div>
<h3>Auditar pedidos · últimos 56 días</h3>
<?php
$states = array( 'pending' => 'Pendiente', 'estimate' => 'Estimado', 'actual' => 'Registrado' );
$choices = array( 'all' => 'Todos', 'diff' => 'Diferencias', 'loss' => 'Margen negativo' ) + $states;
$filter = bsc_business_filter( 'status', $choices, 'all' );
$orders = array_filter( $f['orders'], static fn( $o ) => 'all' === $filter || $o['state'] === $filter ||
	( 'diff' === $filter && ! empty( $o['delta'] ) ) || ( 'loss' === $filter && $o['margin'] < 0 ) );
uasort( $orders, static fn( $a, $b ) => $b['date'] <=> $a['date'] );
$pages = max( 1, (int) ceil( count( $orders ) / 25 ) );
$page = min( $pages, max( 1, absint( bsc_business_filter( 'num' ) ) ) );
?>
<nav class="bsc-business__nav" aria-label="Estado del margen">
	<?php foreach ( $choices as $value => $label ) : ?>
		<a href="<?php echo esc_url( $url( 'profit', array( 'status' => $value ) ) ); ?>" <?php if ( $value === $filter ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
	<?php endforeach; ?>
</nav>
<?php foreach ( array_slice( $orders, 25 * ( $page - 1 ), 25, true ) as $id => $o ) : ?>
	<details>
		<summary><?php echo esc_html( '#' . $id . ' · ' . $o['date'] . ' · ' . $o['method'] . ' · ' . $cop( $o['paid'] ) . ' · ' . $states[ $o['state'] ] . ( null !== $o['margin'] ? ' · Margen ' . $cop( $o['margin'] ) : '' ) ); ?></summary>
		<?php if ( $o['missing'] ) : ?><p>Por completar · <?php echo esc_html( implode( ', ', $o['missing'] ) ); ?></p><?php endif; ?>
		<p><?php echo esc_html( 'Envío incluido ' . $cop( $o['shipping'] ) . ' · Descuento ya aplicado ' . $cop( $o['discount'] ) . ' · Diferencia de conciliación ' . $cop( $o['delta'] ) ); ?></p>
		<ul>
		<?php foreach ( $o['detail'] as $line ) : ?>
			<li><a href="<?php echo esc_url( $edit( 'cost', $line['ref'] ) ); ?>"><?php echo esc_html( $f['inventory'][ $line['ref'] ]['name'] ); ?></a>
			<?php echo esc_html( ' × ' . $line['qty'] . ' · Costo de línea ' . $cop( $line['cost'] ) . ' · ' . $line['source'] ); ?></li>
		<?php endforeach; ?>
		</ul>
		<p>
		<?php foreach ( array( 'returned' => 'Reembolso', 'tax' => 'Impuestos', 'tax_back' => 'Impuesto devuelto', 'net' => 'Ingreso neto', 'cogs' => 'Mercancía', 'recovered' => 'Costo recuperado', 'freight' => 'Guía', 'packing' => 'Empaque', 'fee' => 'Comisión', 'other' => 'Otros' ) as $key => $label ) : ?>
			<span class="bsc-business__driver"><?php echo esc_html( $label . ' ' . $cop( $o[ $key ] ) ); ?></span>
		<?php endforeach; ?>
		</p>
		<a href="<?php echo esc_url( $edit( 'order', (string) $id ) ); ?>">Editar gastos y conciliación</a>
	</details>
<?php endforeach; ?>
<div class="bsc-business__filters">
	<?php if ( $page > 1 ) : ?><a class="button" href="<?php echo esc_url( $url( 'profit', array( 'status' => $filter, 'num' => $page - 1 ) ) ); ?>">Anterior</a><?php endif; ?>
	<span><?php echo esc_html( count( $orders ) . ' pedidos · ' . $page . ' / ' . $pages ); ?></span>
	<?php if ( $page < $pages ) : ?><a class="button" href="<?php echo esc_url( $url( 'profit', array( 'status' => $filter, 'num' => $page + 1 ) ) ); ?>">Siguiente</a><?php endif; ?>
</div>

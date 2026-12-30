<?php
/** Customer identities are resolved on demand after the additional permission check. */
defined( 'ABSPATH' ) || exit;
if ( ! bsc_business_can_view() || ! isset( $bi, $section ) ) {
	return;
}
$private = bsc_business_private_rows( $report['snapshot'] );
$labels = array( 'repeat' => 'Recurrentes', 'single' => 'Una fecha de compra', 'cooling' => 'En enfriamiento', 'inactive' => 'Inactivas' );
?>
<p>Del <?php echo esc_html( $year ); ?> · Todos los canales. Se restan los reembolsos de cada pedido pagado en estos 365 días y se excluyen los que quedaron en cero. El valor incluye impuestos y envío. No mide utilidad.</p>
<?php if ( 'customers' === $section ) :
	$segments = $customers['segments'];
	$late = ( $segments['cooling']['accounts'] ?? 0 ) + ( $segments['inactive']['accounts'] ?? 0 );
	?>
	<div class="bsc-kpi-grid">
		<?php foreach ( array(
			'Cuentas con compras' => $customers['accounts'],
			'Compraron en varios días' => $pct( $customers['accounts'] ? $customers['repeat'] / $customers['accounts'] : null ),
			'Fuera de plazo' => $late,
			'Pedidos sin cuenta' => $customers['guest_orders'],
		) as $title => $value ) : ?>
			<div class="bsc-kpi-card"><div class="bsc-kpi-label"><?php echo esc_html( $title ); ?></div><div class="bsc-kpi-value"><?php echo esc_html( $value ); ?></div></div>
		<?php endforeach; ?>
	</div>
	<p>La señal de enfriamiento aparece al pasar 1,5 veces el intervalo habitual entre compras, con un mínimo de 30 días. Al duplicar ese umbral la cuenta se clasifica como inactiva. Con menos de tres fechas de compra se usa
		<?php echo esc_html( null === $customers['cycle'] ? 'el umbral general de recompra de ' . $customers['fallback_days'] . ' días porque hay menos de 20 cuentas recurrentes' : 'el intervalo mediano de la tienda de ' . number_format_i18n( $customers['cycle'], 1 ) . ' días' ); ?>. Es una regla de seguimiento, no una probabilidad de abandono.</p>
	<div class="bsc-business__scroll">
		<table class="widefat striped"><thead><tr><th>Segmento</th><th>Cuentas</th><th>Pedidos</th><th>Valor neto</th><th>Por cuenta</th></tr></thead><tbody>
			<?php foreach ( $labels as $key => $name ) :
				$row = $segments[ $key ] ?? array( 'accounts' => 0, 'orders' => 0, 'net' => 0 );
				?>
				<tr><th scope="row"><?php echo esc_html( $name ); ?></th><td><?php echo esc_html( $row['accounts'] ); ?></td><td><?php echo esc_html( $row['orders'] ); ?></td>
				<td><?php echo esc_html( $display( $row['net'], 'money' ) ); ?></td><td><?php echo esc_html( $display( $row['accounts'] ? $row['net'] / $row['accounts'] : null, 'money' ) ); ?></td></tr>
			<?php endforeach; ?>
		</tbody></table>
	</div>
	<p class="description">Las compras sin cuenta sumaron <?php echo esc_html( $display( $customers['guest_net'], 'money' ) ); ?>. No se deduce la identidad de invitados ni se agrupan por correo.</p>
	<h3>Recompra por mes de primera compra observada</h3>
	<p>Se cuenta otra compra en un día posterior. Cada columna incluye solo las cuentas que ya tuvieron todo el plazo para volver. Puede haber compras anteriores fuera de estos 365 días.</p>
	<div class="bsc-business__scroll">
		<table class="widefat striped"><thead><tr><th>Mes</th><th>En 30 días</th><th>En 60 días</th><th>En 90 días</th></tr></thead><tbody>
		<?php foreach ( $customers['cohorts'] as $month => $windows ) : ?>
			<tr><th scope="row"><?php echo esc_html( $month ); ?></th>
			<?php foreach ( $windows as $cohort ) : ?>
				<td><?php echo esc_html( $cohort['eligible'] ? $cohort['repeat'] . ' de ' . $cohort['eligible'] . ' · ' . $pct( $cohort['repeat'] / $cohort['eligible'] ) : 'En observación' ); ?></td>
			<?php endforeach; ?></tr>
		<?php endforeach; ?>
		</tbody></table>
	</div>
	<h3>Detalle por cliente</h3>
<?php endif; ?>
<?php if ( ! $private ) : ?>
	<p class="bsc-business__warning">El detalle individual requiere permisos de administración de clientes y un cálculo completo del mismo corte.</p>
<?php elseif ( 'customers' === $section ) :
	$filters = array( 'all' => 'Todas las cuentas', 'late' => 'En enfriamiento e inactivas' ) + $labels;
	$sorts = array( 'net' => 'Mayor valor', 'orders' => 'Más pedidos', 'recency' => 'Más días sin comprar', 'days' => 'Más días de compra' );
	$sort = bsc_business_filter( 'sort', $sorts, 'net' );
	$segment = bsc_business_filter( 'segment', $filters, 'all' );
	$rows = array_filter( $private['accounts'], static fn( $r ) => 'all' === $segment || $segment === $r['segment'] || ( 'late' === $segment && $r['recency'] >= $r['threshold'] ) );
	uasort( $rows, static fn( $a, $b ) => $b[ $sort ] <=> $a[ $sort ] );
	$filter_form( array( 'segment' => array( 'Segmento', $filters, $segment ), 'sort' => array( 'Ordenar por', $sorts, $sort ) ) );
	?>
	<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Cuenta</th><th>Segmento</th><th>Última compra</th><th>Días sin comprar</th><th>Umbral</th><th>Pedidos</th><th>Días de compra</th><th>Valor neto</th><th>Por pedido</th></tr></thead><tbody>
	<?php foreach ( array_slice( $rows, 25 * ( $page - 1 ), 25, true ) as $id => $r ) :
		$user = get_user_by( 'id', $id );
		?>
		<tr><th scope="row">
			<?php if ( $user ) : ?>
				<a href="<?php echo esc_url( bsc_customers_edit_url( (int) $id ) ); ?>"><?php echo esc_html( $user->display_name . ' (#' . $id . ')' ); ?></a>
			<?php else : ?>
				Cuenta no disponible
			<?php endif; ?>
		</th>
		<td><?php echo esc_html( $labels[ $r['segment'] ] ); ?></td><td><?php echo esc_html( $r['last'] ); ?></td><td><?php echo esc_html( $r['recency'] ); ?></td>
		<td><?php echo esc_html( $r['threshold'] . ( null === $r['cycle'] ? ' días · General' : ' días · Propio' ) ); ?></td>
		<td><?php echo esc_html( $r['orders'] ); ?></td><td><?php echo esc_html( $r['days'] ); ?></td>
		<td><?php echo esc_html( $display( $r['net'], 'money' ) ); ?></td><td><?php echo esc_html( $display( $r['net'] / $r['orders'], 'money' ) ); ?></td></tr>
	<?php endforeach; ?>
	</tbody></table>
	</div>
	<?php $paginate( count( $rows ), compact( 'segment', 'sort' ) ); ?>
	<p class="description">Revisa el historial y el consentimiento antes de contactar. El sistema no envía mensajes.</p>
<?php elseif ( ! current_user_can( 'edit_shop_orders' ) ) : ?>
	<p>Se necesita acceso a pedidos de WooCommerce.</p>
<?php elseif ( ! $private['orders'] ) : ?>
	<p>No se encontraron pedidos con valor positivo.</p>
<?php else : ?>
	<p>Los 25 pedidos con mayor valor después de devoluciones. El descuento ya se aplicó al cobro.</p>
	<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Pedido</th><th>Pago</th><th>Canal</th><th>Unidades</th><th>Descuento</th><th>Cobrado</th><th>Devuelto</th><th>Valor neto</th></tr></thead><tbody>
	<?php foreach ( $private['orders'] as $id => $r ) :
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || ! current_user_can( 'edit_shop_order', $id ) ) {
			continue;
		}
		?>
		<tr><th scope="row"><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></th>
		<td><?php echo esc_html( $r['date'] ); ?></td><td><?php echo esc_html( $channels[ $r['channel'] ] ); ?></td><td><?php echo esc_html( $r['items'] ); ?></td>
		<?php foreach ( array( 'discount', 'paid', 'returned', 'net' ) as $field ) : ?><td><?php echo esc_html( $display( $r[ $field ], 'money' ) ); ?></td><?php endforeach; ?></tr>
	<?php endforeach; ?>
	</tbody></table>
	</div>
<?php endif; ?>

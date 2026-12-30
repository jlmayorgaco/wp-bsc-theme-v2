<?php
/** Read-only views of the completed calculation. No analytics run in the browser. */
defined( 'ABSPATH' ) || exit;
if ( ! bsc_business_can_view() || ! isset( $bi, $section ) ) {
	return;
}
$window = $dates( array( 'from' => $report['weeks'][0]['from'], 'to' => $now['to'] ) );
$year = $dates( array( 'from' => $bi['from'], 'to' => $now['to'] ) );
$filter_form = static function ( array $filters, bool $search = false ) use ( $section ): void {
	?>
	<form class="bsc-business__filters" method="get">
		<input type="hidden" name="page" value="bsc-reports">
		<input type="hidden" name="tab" value="negocio">
		<input type="hidden" name="bi" value="<?php echo esc_attr( $section ); ?>">
		<?php foreach ( $filters as $key => [ $name, $values, $active ] ) : ?>
			<label><?php echo esc_html( $name ); ?>
				<select name="<?php echo esc_attr( $key ); ?>">
					<?php foreach ( $values as $value => $text ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $active ); ?>><?php echo esc_html( $text ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		<?php endforeach; ?>
		<?php if ( $search ) : ?>
			<label>Buscar <input type="search" name="find" value="<?php echo esc_attr( bsc_business_filter( 'find' ) ); ?>"></label>
		<?php endif; ?>
		<button class="button">Aplicar</button>
	</form>
	<?php
};
$page = min( 1000000, max( 1, absint( bsc_business_filter( 'num' ) ) ) );
$paginate = static function ( int $count, array $params ) use ( $section, $page, $url ): void {
	$pages = max( 1, ceil( $count / 25 ) );
	?>
	<div class="bsc-business__filters">
		<?php if ( $page > 1 ) : ?>
			<a class="button" href="<?php echo esc_url( $url( $section, $params + array( 'num' => $page - 1 ) ) ); ?>">Anterior</a>
		<?php endif; ?>
		<span><?php echo esc_html( sprintf( 1 === $count ? '%d resultado · Página %d de %d' : '%d resultados · Página %d de %d', $count, $page, $pages ) ); ?></span>
		<?php if ( $page < $pages ) : ?>
			<a class="button" href="<?php echo esc_url( $url( $section, $params + array( 'num' => $page + 1 ) ) ); ?>">Siguiente</a>
		<?php endif; ?>
	</div>
	<?php
};
?>
<h2><?php echo esc_html( $sections[ $section ] ); ?></h2>
<?php
if ( isset( $axes[ $section ] ) ) :
	$sorts = array( 'sales' => 'Ventas', 'units' => 'Unidades', 'orders' => 'Pedidos', 'delta' => 'Mayor aumento', 'loss' => 'Mayor caída', 'sales_84' => 'Ventas en 84 días', 'units_84' => 'Unidades en 84 días' );
	$sort = bsc_business_filter( 'sort', $sorts, 'sales' );
	$find = bsc_business_filter( 'find' );
	$trends = array( 'thin' => 'Pocos pedidos', 'up' => 'Sube', 'down' => 'Baja', 'steady' => 'Estable', 'appeared' => 'Sin venta previa' );
	$rows = $bi['ranks'][ $section ];
	$total_sales = array_sum( array_column( $rows, 'sales' ) );
	if ( '' !== $find ) {
		$rows = array_filter( $rows, static function ( $key ) use ( $label_for, $find, $section, $items ): bool {
			$haystack = $label_for( $section, $key );
			if ( 'product' === $section ) {
				$haystack .= ' ' . $items[ $key ]['brand'] . ' ' . $items[ $key ]['category'] . ' ' . $key;
			}
			return false !== stripos( remove_accents( $haystack ), remove_accents( $find ) );
		}, ARRAY_FILTER_USE_KEY );
	}
	uasort( $rows, static fn( $a, $b ) => 'loss' === $sort ? $a['delta'] <=> $b['delta'] : $b[ $sort ] <=> $a[ $sort ] );
	?>
	<p><strong><?php echo esc_html( $dates( $now ) ); ?></strong> frente al <?php echo esc_html( $dates( $prev ) ); ?>. Ventas de mercancía después de descuentos, antes de impuestos, envío y devoluciones.</p>
	<?php $filter_form( array( 'sort' => array( 'Ordenar por', $sorts, $sort ) ), true ); ?>
	<div class="bsc-business__scroll">
		<table class="widefat striped bsc-business__ranking">
			<thead><tr><th><?php echo esc_html( $axes[ $section ] ); ?></th><th>Ventas / peso</th><th>Pedidos</th><th>Unidades / antes</th><th>Venta anterior</th><th>Variación</th><th>Unidades por semana</th><th>84 días</th><th>Previsión 7 días</th></tr></thead>
			<tbody>
			<?php foreach ( array_slice( $rows, 25 * ( $page - 1 ), 25, true ) as $key => $r ) :
				$max_units = max( 1, max( $r['weekly'] ) );
				?>
				<tr>
					<th scope="row"><a href="<?php echo esc_url( $url( 'hours', array( 'axis' => $section, 'focus' => $key ) ) ); ?>"><?php echo esc_html( $label_for( $section, $key ) ); ?></a>
						<?php if ( 'product' === $section ) : ?>
							<br><small><?php echo esc_html( $items[ $key ]['category'] . ' · ' . $items[ $key ]['brand'] . ' · Stock ' . ( $items[ $key ]['stock'] ?? 's/d' ) ); ?></small>
						<?php endif; ?>
					</th>
					<td><?php echo esc_html( $display( $r['sales'], 'money' ) ); ?><br><?php echo esc_html( $pct( $total_sales > 0 ? $r['sales'] / $total_sales : null ) ); ?></td>
					<td><?php echo esc_html( $r['orders'] ); ?></td>
					<td><?php echo esc_html( $r['units'] . ' / ' . $r['prior_units'] ); ?></td>
					<td><?php echo esc_html( $display( $r['prior_sales'], 'money' ) ); ?></td>
					<td><strong class="bsc-business__<?php echo esc_attr( $r['trend'] ); ?>"><?php echo esc_html( $trends[ $r['trend'] ] ); ?></strong><br><?php echo esc_html( $display( $r['delta'], 'money' ) . ' · ' . $pct( $r['change'] ) ); ?></td>
					<td><svg class="bsc-business__spark" viewBox="0 0 96 28" role="img" aria-label="<?php echo esc_attr( 'Unidades por semana ' . implode( ', ', $r['weekly'] ) ); ?>">
						<?php foreach ( $r['weekly'] as $i => $units ) :
							$height = 28 * $units / $max_units;
							?>
							<rect x="<?php echo esc_attr( $i * 8 ); ?>" y="<?php echo esc_attr( 28 - $height ); ?>" width="6" height="<?php echo esc_attr( $height ); ?>"><title><?php echo esc_html( $report['weeks'][ $i ]['to'] . ' · ' . $units . ' uds.' ); ?></title></rect>
						<?php endforeach; ?>
					</svg></td>
					<td><?php echo esc_html( $display( $r['sales_84'], 'money' ) ); ?><br><?php echo esc_html( $r['units_84'] . ' uds.' ); ?></td>
					<td>
						<?php if ( $r['forecast'] ) : ?>
							<strong><?php echo esc_html( number_format_i18n( $r['forecast']['estimate'], 1 ) . ' uds.' ); ?></strong>
							<br><?php echo esc_html( 'Error medio ' . number_format_i18n( $r['forecast']['mae'], 1 ) ); ?>
							<?php if ( 'product' === $section && null !== $items[ $key ]['stock'] && $r['forecast']['estimate'] > $items[ $key ]['stock'] ) : ?>
								<br><strong class="bsc-business__down">Revisar stock</strong>
							<?php endif; ?>
						<?php else : ?>
							Sin base
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php $paginate( count( $rows ), compact( 'sort', 'find' ) ); ?>
	<p class="description">La previsión semanal requiere 24 pedidos y ventas en 8 de las 12 semanas. Compara la última semana con el promedio de cuatro. Se muestra el error absoluto medio de las cuatro pruebas. Los agotados pueden ocultar demanda.</p>
	<p class="description">Abre un nombre para ver cuándo se compra. Cada gráfico usa su propia escala y termina en la última semana completa. El peso usa todas las ventas de mercancía de 28 días. Se marca un cambio del 20 % o más si hubo cinco pedidos en al menos uno de los periodos. Una categoría de rutina y una marca actuales por producto evitan duplicar ventas. Un pedido puede contener varias categorías.</p>
<?php elseif ( 'hours' === $section ) :
	require __DIR__ . '/hours.php';
elseif ( 'customers' === $section || 'orders' === $section ) :
	require __DIR__ . '/customers.php';
elseif ( 'months' === $section ) : ?>
	<p>Movimientos del <?php echo esc_html( $year ); ?> en todos los canales. Los extremos pueden corresponder a meses parciales. Los días indican la ventana consultada y no garantizan que se conserve todo el historial.</p>
	<div class="bsc-business__scroll">
	<table class="widefat striped"><thead><tr><th>Mes</th><th>Días</th><th>Pedidos</th><th>Cobrado</th><th>Devuelto</th><th>Neto</th><th>Neto diario</th><th>Ticket</th></tr></thead><tbody>
	<?php foreach ( array_reverse( $bi['months'], true ) as $month => $r ) :
		$net = $r['paid'] - $r['returned'];
		?>
		<tr><th scope="row"><?php echo esc_html( $month ); ?></th><td><?php echo esc_html( $r['days'] ); ?></td><td><?php echo esc_html( $r['orders'] ); ?></td>
			<?php foreach ( array( $r['paid'], $r['returned'], $net, $net / $r['days'], $r['orders'] ? $r['paid'] / $r['orders'] : null ) as $value ) : ?>
				<td><?php echo esc_html( $display( $value, 'money' ) ); ?></td>
			<?php endforeach; ?>
		</tr>
	<?php endforeach; ?>
	</tbody></table>
	</div>
	<?php if ( bsc_business_can_see_people() && current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_others_shop_orders' ) ) : ?>
		<h3>Datos para minería de compras</h3>
		<p>Descarga pagos y devoluciones con sus líneas de producto. Puedes vincular cuentas y pedidos dentro de un mismo archivo mediante códigos temporales. Los importes, las horas y los productos siguen siendo información privada.</p>
		<form class="bsc-business__filters" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'bsc_business_movements' ); ?>
			<input type="hidden" name="action" value="bsc_business_movements">
			<label>Desde <input type="date" name="from" required value="<?php echo esc_attr( $now['from'] ); ?>" max="<?php echo esc_attr( $now['to'] ); ?>"></label>
			<label>Hasta <input type="date" name="to" required value="<?php echo esc_attr( $now['to'] ); ?>" max="<?php echo esc_attr( $now['to'] ); ?>"></label>
			<button class="button">Descargar movimientos JSONL</button>
		</form>
		<p class="description">Hasta 90 días por archivo desde el navegador. Los datos se consultan al descargar. Para el historial completo se puede ejecutar <code>wp bsc-business mine</code> en el servidor.</p>
	<?php endif; ?>
<?php elseif ( 'pairs' === $section ) : ?>
	<p>Del <?php echo esc_html( $window ); ?> hubo <strong><?php echo esc_html( $bi['eligible'] ); ?> pedidos web</strong> con 1 a 20 referencias. Se excluyeron <?php echo esc_html( $bi['oversize'] ); ?> carritos mayores. Cada pareja cuenta una vez por pedido.</p>
	<?php if ( ! $bi['associations'] ) : ?>
		<p class="bsc-business__warning">Ninguna pareja se repitió al menos dos veces. Aún no hay base para sugerir un paquete.</p>
	<?php else : ?>
		<div class="bsc-business__scroll">
		<table class="widefat striped"><thead><tr><th>Producto A</th><th>Producto B</th><th>Juntos</th><th>% del total</th><th>B si compra A</th><th>A si compra B</th><th>Afinidad</th><th>Acción</th></tr></thead><tbody>
		<?php foreach ( $bi['associations'] as $pair ) :
			$a = $items[ $pair['a'] ];
			$b = $items[ $pair['b'] ];
			$ready_pair = $a['available'] && $b['available'] && $a['listed'] && $b['listed'];
			?>
			<tr><th scope="row"><?php echo esc_html( $a['name'] . ' (' . $pair['with_a'] . ')' ); ?></th><td><?php echo esc_html( $b['name'] . ' (' . $pair['with_b'] . ')' ); ?></td>
			<td><?php echo esc_html( $pair['orders'] ); ?></td>
			<?php foreach ( array( 'support', 'b_given_a', 'a_given_b' ) as $field ) : ?>
				<td><?php echo esc_html( $pct( $pair[ $field ] ) ); ?></td>
			<?php endforeach; ?>
			<td><?php echo esc_html( number_format_i18n( $pair['lift'], 2 ) . '×' ); ?></td>
			<td><?php echo esc_html( $pair['candidate'] ? ( $ready_pair ? 'Probar juntos' : 'Revisar stock y catálogo' ) : 'Observar' ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		</div>
	<?php endif; ?>
	<p class="description">Hasta 100 parejas por frecuencia. Una afinidad de 2× indica el doble de coincidencias de lo esperado si ambos productos se eligieran de forma independiente. Para sugerir una prueba se requieren 50 pedidos válidos, 10 por producto, 5 juntos y afinidad de 1,2×. La asociación por sí sola no demuestra que un paquete aumente los ingresos.</p>
<?php endif; ?>

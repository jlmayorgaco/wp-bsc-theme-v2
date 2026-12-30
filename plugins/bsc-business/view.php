<?php
/** Only aggregates from the latest completed run. */
defined( 'ABSPATH' ) || exit;
if ( ! bsc_business_can_view() ) {
	return;
}
$ready = ! empty( $report['insights'] );
?>
<div class="bsc-business">
	<div class="bsc-admin-reports__summary-bar">
		<h2>Análisis comercial</h2>
		<form class="bsc-admin-reports__filter-actions" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="bsc_business_report">
			<?php wp_nonce_field( 'bsc_business_report' ); ?>
			<?php if ( $ready ) : ?>
				<button class="button" name="format" value="csv">Productos CSV</button>
				<button class="button" name="format" value="json">Informe JSON</button>
			<?php endif; ?>
			<button class="button button-primary" name="format" value="refresh">Actualizar ahora</button>
		</form>
	</div>

	<?php if ( get_option( 'bsc_business_failed_at' ) ) : ?>
		<p role="alert" class="bsc-business__warning">La última actualización falló. Revisa WooCommerce y el programador antes de usar los datos anteriores.</p>
	<?php endif; ?>
	<?php if ( ! $ready ) : ?>
		<p>El primer cálculo está pendiente. WP-Cron prepara el informe a diario. También puedes calcularlo ahora.</p>
</div>
		<?php
		return;
	endif;
	$now = $report['current'];
	$prev = $report['previous'];
	$items = $report['products'];
	$signals = $report['opportunities'];
	$forecast = $report['forecast'];
	$money = static fn( $value ): string => null === $value ? 'Sin base' : wp_strip_all_tags( wc_price( $value, array( 'currency' => $report['currency'] ) ) );
	$dates = static fn( $period ): string => implode( ' al ', array_map(
		static fn( $date ) => ( new DateTimeImmutable( $date ) )->format( 'd/m/Y' ),
		array( $period['from'], $period['to'] )
	) );
	$display = static fn( $value, $key ): string => 'orders' === $key ? number_format_i18n( $value ) : html_entity_decode( $money( $value ), ENT_QUOTES, 'UTF-8' );
	$channels = array( 'web' => 'Web', 'showroom' => 'Showroom', 'talleres' => 'Talleres', 'mixto' => 'Taller con productos', 'otros' => 'Otros' );
	$bi = $report['insights'];
	$customers = $bi['customers'];
	$axes = array( 'product' => 'Productos', 'category' => 'Categorías', 'brand' => 'Marcas' );
	$sections = array( 'summary' => 'Resumen' ) + $axes + array( 'hours' => 'Días y horas', 'pairs' => 'Combinaciones', 'customers' => 'Clientes', 'orders' => 'Pedidos de mayor valor', 'months' => 'Tendencia mensual' );
	$financial = array( 'profit' => 'Rentabilidad', 'imports' => 'Importaciones', 'service' => 'Rotación y servicio', 'costs' => 'Cargar costos' );
	if ( bsc_business_can_manage_finance() ) {
		$sections = array( 'summary' => 'Resumen' ) + $financial + $sections;
	}
	$section = bsc_business_filter( 'bi', $sections, 'summary' );
	$url = static fn( $view, $params = array() ) => add_query_arg( array_map( 'rawurlencode', array( 'bi' => $view ) + $params ), admin_url( 'admin.php?page=bsc-reports&tab=negocio' ) );
	$pct = static fn( $ratio ) => null === $ratio ? 'Sin base' : number_format_i18n( 100 * $ratio, 1 ) . '%';
	$weekdays = array( 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo' );
	$slot_name = static fn( $slot ) => $weekdays[ intdiv( $slot, 24 ) ] . ' ' . sprintf( '%02d', $slot % 24 ) . ' h';
	$label_for = static fn( $axis, $key ) => 'product' === $axis ? $items[ $key ]['name'] : $key;
	$next = wp_next_scheduled( BSC_BUSINESS_HOOK );
	$event_labels = array( 'view_item' => 'Vistas de ficha', 'add_to_cart' => 'Acciones de añadir', 'begin_checkout' => 'Inicios de pago', 'search' => 'Búsquedas', 'search_no_results' => 'Sin resultados', 'abandoned_cart_capture' => 'Carritos registrados', 'abandoned_cart_recovered' => 'Carritos reabiertos' );
	?>
	<nav class="bsc-business__nav" aria-label="Análisis comercial">
		<?php foreach ( $sections as $key => $name ) : ?>
			<a href="<?php echo esc_url( $url( $key ) ); ?>" <?php if ( $section === $key ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $name ); ?></a>
		<?php endforeach; ?>
	</nav>
	<p class="description">Actualizado el <?php echo esc_html( wp_date( 'd/m/Y H:i', strtotime( $report['generated'] ) ) . ' (' . $report['timezone'] . ')' ); ?>. Próximo cálculo previsto para <?php echo esc_html( $next ? wp_date( 'd/m/Y H:i', $next ) : 'fecha pendiente' ); ?>.</p>
	<?php if ( ! $next || $now['to'] !== current_datetime()->modify( '-1 day' )->format( 'Y-m-d' ) || $report['currency'] !== get_woocommerce_currency() || $report['timezone'] !== wp_timezone_string() ) : ?>
		<p class="bsc-business__warning" role="alert">El corte está desactualizado o cambió la configuración. Actualiza el informe y revisa WP-Cron.</p>
	<?php endif; ?>
	<?php if ( 'summary' !== $section ) :
		if ( isset( $financial[ $section ] ) ) {
			require __DIR__ . '/finance-view.php';
		} else {
			require __DIR__ . '/explore.php';
		}
		?>
</div>
		<?php return; ?>
	<?php endif; ?>
	<p><strong><?php echo esc_html( $dates( $now ) ); ?></strong> frente al <?php echo esc_html( $dates( $prev ) . ' (' . $report['currency'] . ')' ); ?></p>
	<?php require __DIR__ . '/goal-view.php'; ?>
	<div class="bsc-kpi-grid">
		<?php foreach ( array( 'net' => 'Cobros netos', 'orders' => 'Pedidos pagados', 'ticket' => 'Ticket cobrado', 'returned' => 'Reembolsado' ) as $key => $label ) :
			$value = $now['total'][ $key ];
			$before = $prev['total'][ $key ];
			$delta = null !== $value && $before > 0 ? ( $value / $before - 1 ) * 100 : null;
			?>
			<div class="bsc-kpi-card">
				<div class="bsc-kpi-label"><?php echo esc_html( $label ); ?></div>
				<div class="bsc-kpi-value"><?php echo esc_html( $display( $value, $key ) ); ?></div>
				<div><?php echo esc_html( null === $before ? 'Sin base anterior' : 'Antes ' . $display( $before, $key ) ); ?>
				<?php if ( null !== $delta ) : ?>
					<strong><?php echo esc_html( ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta, 1 ) . '%' ); ?></strong>
				<?php endif; ?></div>
			</div>
		<?php endforeach; ?>
	</div>
	<p class="description">Los cobros incluyen envío e impuestos. El neto resta las devoluciones registradas en el periodo, incluso de pedidos anteriores. El ticket usa el total antes de devoluciones. La rentabilidad requiere costos y comisiones.</p>
	<?php if ( ! empty( $report['drivers'] ) ) :
		$labels = array( 'orders' => 'Cantidad de pedidos', 'ticket' => 'Ticket medio', 'refunds' => 'Reembolsos' );
		$change = $now['total']['net'] - $prev['total']['net'];
		?>
		<h2>Cómo se explica el cambio de <?php echo esc_html( $display( $change, 'net' ) ); ?></h2>
		<p>
			<?php foreach ( $report['drivers'] as $driver => $effect ) : ?>
				<span class="bsc-business__driver"><?php echo esc_html( $labels[ $driver ] ); ?> <strong><?php echo esc_html( ( $effect > 0 ? '+' : '' ) . $display( $effect, 'money' ) ); ?></strong></span>
			<?php endforeach; ?>
		</p>
		<p class="description">El efecto del volumen usa el ticket anterior. El del ticket usa la cantidad actual de pedidos. Un descenso en reembolsos suma al neto.</p>
	<?php endif; ?>

	<h2>Qué revisar primero</h2>
	<ol class="bsc-business__actions">
		<?php
		$web = $now['channels']['web'];
		$old_web = $prev['channels']['web'];
		$first_low = $signals['low'][0] ?? null;
		$first_out = $signals['out'][0] ?? null;
		$cooling = ( $customers['segments']['cooling']['accounts'] ?? 0 ) + ( $customers['segments']['inactive']['accounts'] ?? 0 );
		$drops = array_filter( $bi['ranks']['product'], static fn( $r ) => 'down' === $r['trend'] );
		uasort( $drops, static fn( $a, $b ) => $a['delta'] <=> $b['delta'] );
		$drop = array_key_first( $drops );
		$combos = array_filter( $bi['associations'], static fn( $pair ) => $pair['candidate'] && $items[ $pair['a'] ]['listed'] && $items[ $pair['b'] ]['listed'] && $items[ $pair['a'] ]['available'] && $items[ $pair['b'] ]['available'] );
		$combo = reset( $combos );
		?>
		<?php if ( $drop ) : ?>
			<li><strong><?php echo esc_html( $items[ $drop ]['name'] . ' cayó ' . $display( -$drops[ $drop ]['delta'], 'money' ) ); ?> en ventas.</strong>
			<a href="<?php echo esc_url( $url( 'product', array( 'sort' => 'loss' ) ) ); ?>">Ver caídas</a> y comprobar quiebres de stock, descuentos y visibilidad.</li>
		<?php endif; ?>
		<?php if ( $cooling ) : ?>
			<li><strong><?php echo esc_html( $cooling ); ?> cuentas superaron su plazo de recompra.</strong> <a href="<?php echo esc_url( $url( 'customers', array( 'segment' => 'late' ) ) ); ?>">Revisar por valor</a> y medir la recompra a 30 días frente a un grupo sin intervención. Verificar consentimiento antes de contactar.</li>
		<?php endif; ?>
		<?php if ( $combo ) : ?>
			<li><strong><?php echo esc_html( $items[ $combo['a'] ]['name'] . ' + ' . $items[ $combo['b'] ]['name'] ); ?></strong> en <?php echo esc_html( $combo['orders'] ); ?> pedidos web en 84 días. <a href="<?php echo esc_url( $url( 'pairs' ) ); ?>">Evaluar venta cruzada</a> y medir el margen por pedido.</li>
		<?php endif; ?>
		<?php if ( ! empty( $now['checkout']['failed'] ) ) : ?>
			<li><strong><?php echo esc_html( $now['checkout']['failed'] ); ?> pedidos web fallidos.</strong> Revisa los motivos en la pasarela y comprueba si hubo un pago posterior antes de contactar al comprador.</li>
		<?php elseif ( $web['orders'] < $old_web['orders'] ) : ?>
			<li><strong>Pagos web.</strong> Hubo <?php echo esc_html( $old_web['orders'] - $web['orders'] ); ?> pedidos pagados menos. Contrasta los inicios de pago con los rechazos y los pendientes de la pasarela.</li>
		<?php endif; ?>
		<?php if ( $web['orders'] && $old_web['orders'] && $web['ticket'] < $old_web['ticket'] ) : ?>
			<li><strong>El ticket web bajó <?php echo esc_html( $display( $old_web['ticket'] - $web['ticket'], 'money' ) ); ?>.</strong> Revisa descuentos y prueba una combinación con existencias de la sección de compras conjuntas. Mide el margen por carrito.</li>
		<?php endif; ?>
		<?php if ( $first_low ) : ?>
			<li><strong><?php echo esc_html( $items[ $first_low ]['name'] ); ?> tiene poco inventario.</strong>
				<?php echo esc_html( sprintf( 'Hay %d en stock. Se vendieron %d en 28 días.', $items[ $first_low ]['stock'], $items[ $first_low ]['units'] ) ); ?>
				<?php echo esc_html( $items[ $first_low ]['units'] ? 'Confirma el plazo de reposición.' : 'Verifica la demanda antes de reponer.' ); ?></li>
		<?php endif; ?>
		<?php if ( $first_out ) : ?>
			<li><strong><?php echo esc_html( $items[ $first_out ]['name'] ); ?> está agotado.</strong>
			<?php if ( ! empty( $signals['options'][ $first_out ] ) ) : ?>
				Evalúa ofrecer <?php echo esc_html( $items[ $signals['options'][ $first_out ][0] ]['name'] ); ?>. Valida función, formato y margen.
			<?php else : ?>
				Comprueba la demanda y ofrece un aviso de reposición con autorización.
			<?php endif; ?></li>
		<?php endif; ?>
		<?php if ( ! empty( $now['events']['search_no_results'] ) ) : ?>
			<li><strong><?php echo esc_html( $now['events']['search_no_results'] ); ?> búsquedas sin resultados.</strong> <a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-dashboard&dashboard_range=custom&dashboard_start=' . $now['from'] . '&dashboard_end=' . $now['to'] . '#bsc-dashboard-ecommerce-metrics' ) ); ?>">Revisar términos</a> y distinguir faltantes de errores de escritura.</li>
		<?php endif; ?>
		<?php if ( ! $first_out && ! $first_low && empty( $now['events']['search_no_results'] ) && empty( $now['checkout']['failed'] ) && $web['orders'] >= $old_web['orders'] ) : ?>
			<li>No se detectaron alertas de inventario, búsquedas vacías ni caídas en los pedidos web con los datos disponibles.</li>
		<?php endif; ?>
	</ol>

	<div class="bsc-admin-reports__split-grid">
		<section>
			<h2>Cobros netos por semana</h2>
			<?php
			$values = array_column( $report['weeks'], 'net' );
			$high = max( 0, max( $values ) );
			$low = min( 0, min( $values ) );
			$scale = 92 / max( 1, $high - $low );
			$zero = 4 + $high * $scale;
			?>
			<svg class="bsc-business__trend" viewBox="0 0 360 102" role="img" aria-label="Cobros netos de las últimas doce semanas. Valores exactos en el detalle semanal.">
				<line x1="0" x2="360" y1="<?php echo esc_attr( $zero ); ?>" y2="<?php echo esc_attr( $zero ); ?>" stroke="currentColor"/>
				<?php foreach ( $values as $i => $net ) : ?>
					<rect x="<?php echo esc_attr( 4 + $i * 30 ); ?>" y="<?php echo esc_attr( $zero - max( 0, $net ) * $scale ); ?>" width="22" height="<?php echo esc_attr( abs( $net ) * $scale ); ?>">
						<title><?php echo esc_html( $report['weeks'][ $i ]['to'] . ' / ' . $display( $net, 'net' ) ); ?></title>
					</rect>
				<?php endforeach; ?>
			</svg>
			<div class="bsc-admin-reports__summary-bar"><span><?php echo esc_html( $report['weeks'][0]['from'] ); ?></span><span><?php echo esc_html( $now['to'] ); ?></span></div>
			<details>
				<summary>Detalle semanal</summary>
				<table class="widefat striped"><thead><tr><th>Cierre</th><th>Pedidos</th><th>Neto</th></tr></thead><tbody>
					<?php foreach ( $report['weeks'] as $week ) : ?>
						<tr><td><?php echo esc_html( $week['to'] ); ?></td><td><?php echo esc_html( $week['orders'] ); ?></td><td><?php echo esc_html( $display( $week['net'], 'net' ) ); ?></td></tr>
					<?php endforeach; ?>
				</tbody></table>
			</details>
		</section>
		<section>
			<h2>Estimación para los próximos 7 días</h2>
			<?php if ( $forecast ) : ?>
				<p class="bsc-kpi-value"><?php echo esc_html( $display( $forecast['next_net'], 'net' ) ); ?></p>
				<p>Se usó <?php echo 'media_4' === $forecast['method'] ? 'el promedio de cuatro semanas' : 'la última semana'; ?>. El error absoluto medio fue de <strong><?php echo esc_html( $display( $forecast['mae'], 'net' ) ); ?></strong> por semana.</p>
				<p class="description">Se eligió el método con menor error al simular las últimas cuatro semanas con datos previos. La estimación no anticipa promociones, festivos ni cambios de inventario.</p>
			<?php else : ?>
				<p>Aún no hay suficiente actividad. Se necesitan al menos 24 pedidos pagados y 8 semanas con pagos entre las últimas 12.</p>
			<?php endif; ?>
			<p><strong>Recompra web.</strong> <?php echo esc_html( $report['web_repeat_accounts'] . ' de ' . $report['web_accounts'] ); ?> cuentas compraron al menos dos veces en estos 28 días. Se excluyen invitados.</p>
		</section>
	</div>
	<h2>Ventas por canal</h2>
	<div class="bsc-business__scroll">
		<table class="widefat striped">
			<thead><tr><th>Canal</th><th>Pedidos</th><th>Cobros</th><th>Devuelto</th><th>Neto</th><th>Neto anterior</th><th>Ticket</th></tr></thead>
			<tbody>
				<?php foreach ( $channels as $key => $label ) :
					$totals = $now['channels'][ $key ];
					?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
						<td><?php echo esc_html( $totals['orders'] ); ?></td>
						<?php foreach ( array( $totals['paid'], $totals['returned'], $totals['net'], $prev['channels'][ $key ]['net'], $totals['ticket'] ) as $amount ) : ?>
							<td><?php echo esc_html( $display( $amount, 'money' ) ); ?></td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<h2>Pago de pedidos web creados en el periodo</h2>
	<p class="description">Estado al generar el informe. Un pago tardío puede cambiar el resultado. Los reintentos pueden crear varios pedidos para una misma compra.</p>
	<div class="bsc-business__scroll">
		<table class="widefat striped">
			<thead><tr><th>Periodo</th><th>Creados</th><th>Confirmados</th><th>Fallidos</th><th>Cancelados</th><th>Sin confirmar</th><th>% pagado</th></tr></thead>
			<tbody>
				<?php foreach ( array( 'Actual' => $now, 'Anterior' => $prev ) as $label => $period ) :
					$checkout = $period['checkout'];
					?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th>
						<?php foreach ( array( 'created', 'confirmed', 'failed', 'cancelled', 'unconfirmed' ) as $field ) : ?>
							<td><?php echo esc_html( $checkout[ $field ] ); ?></td>
						<?php endforeach; ?>
						<td><?php echo esc_html( $checkout['created'] ? number_format_i18n( 100 * $checkout['confirmed'] / $checkout['created'], 1 ) . '%' : 'Sin base' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<h2>Inventario y demanda</h2>
	<p><?php echo esc_html( count( $signals['out'] ) ); ?> agotados y <?php echo esc_html( count( $signals['low'] ) ); ?> con dos unidades o menos o con cobertura estimada de hasta siete días. El orden prioriza unidades pagadas y luego vistas.</p>
	<?php
	$top = array_keys( array_filter( $items, static fn( $p ) => $p['units'] > 0 ) );
	usort( $top, static fn( $a, $b ) => $items[ $b ]['line_sales'] <=> $items[ $a ]['line_sales'] );
	foreach ( array( 'out' => 'Agotados y posibles alternativas', 'low' => 'Por reponer', 'top' => 'Más vendidos por importe' ) as $type => $label ) :
		$ids = 'top' === $type ? $top : $signals[ $type ];
		?>
		<details <?php echo 'out' === $type ? 'open' : ''; ?>>
			<summary><?php echo esc_html( $label . ' (' . count( $ids ) . ')' ); ?></summary>
			<?php if ( $ids ) : ?>
				<div class="bsc-business__scroll">
					<table class="widefat striped">
						<thead><tr><th>Producto</th><th>Vistas</th><th>Añadidas</th><th>Uds. web</th><th>Uds. totales</th><th>Stock</th><th><?php echo 'out' === $type ? 'Opciones para revisar' : ( 'low' === $type ? 'Días estimados' : 'Ventas de productos' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( array_slice( $ids, 0, 10 ) as $id ) :
							$p = $items[ $id ];
							?>
							<tr><th scope="row"><?php echo esc_html( $p['name'] ); ?></th>
								<td><?php echo esc_html( $now['observed_days'] ? $p['views'] : 'Sin datos' ); ?></td>
								<td><?php echo esc_html( $now['observed_days'] ? $p['adds'] : 'Sin datos' ); ?></td>
								<td><?php echo esc_html( $p['web_units'] ); ?></td>
								<td><?php echo esc_html( $p['units'] ); ?></td>
								<td><?php echo esc_html( $p['stock'] ?? 'Sin cifra' ); ?></td>
								<td>
									<?php
									if ( 'out' === $type ) {
										$names = array_map( static fn( $candidate ) => $items[ $candidate ]['name'], $signals['options'][ $id ] );
										echo esc_html( $names ? implode( ' / ', $names ) : 'Sin opción cercana' );
									} elseif ( 'low' === $type ) {
										echo esc_html( $p['units'] ? number_format_i18n( 28 * $p['stock'] / $p['units'], 1 ) : 'Sin ventas' );
									} else {
										echo esc_html( $display( $p['line_sales'], 'money' ) );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<p>Sin productos en este grupo.</p>
			<?php endif; ?>
		</details>
	<?php endforeach; ?>
	<p class="description">Hasta 10 por grupo. El CSV incluye el resto. Las ventas de líneas son posteriores al descuento y anteriores a devoluciones, impuestos y envío. Cobertura según ventas de 28 días con stock de tienda y bodega. Las opciones comparten categoría, cuestan hasta un 15 % más o menos y superan los mínimos de inventario.</p>
	<div class="bsc-admin-reports__split-grid">
		<section>
			<h2>Actividad web</h2>
			<p>Días con eventos registrados en cada periodo, <?php echo esc_html( $now['observed_days'] . '/28 y ' . $prev['observed_days'] . '/28' ); ?> respectivamente. Son eventos, no visitantes únicos.</p>
			<table class="widefat striped">
				<thead><tr><th>Evento</th><th>Actual</th><th>Anterior</th></tr></thead>
				<tbody>
				<?php foreach ( $event_labels as $key => $label ) : ?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $now['events'][ $key ] ?? 'Sin datos' ); ?></td><td><?php echo esc_html( $prev['events'][ $key ] ?? 'Sin datos' ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</section>
		<section>
			<h2>Compras conjuntas en la web</h2>
			<?php if ( ! $report['web_pairs'] ) : ?>
				<p>Sin pares repetidos en pedidos web pagados durante el periodo.</p>
			<?php else : ?>
				<ol>
					<?php foreach ( array_slice( $report['web_pairs'], 0, 5, true ) as $pair => $count ) :
						list( $a, $b ) = explode( ':', $pair );
						?>
						<li><strong><?php echo esc_html( $count ); ?> pedidos</strong> con <?php echo esc_html( $items[ $a ]['name'] . ' y ' . $items[ $b ]['name'] ); ?>.
							<?php echo esc_html( $items[ $a ]['available'] && $items[ $b ]['available'] ? 'Consultar afinidad en Combinaciones.' : 'Revisar existencias.' ); ?></li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
			<p class="description">Cada combinación cuenta una vez por pedido. Se excluyeron <?php echo esc_html( $report['large_baskets'] ); ?> pedidos de más de 20 referencias de este análisis.</p>
		</section>
	</div>
	<h2>Calidad de los datos</h2>
	<p>En 365 días se excluyeron <?php echo esc_html( $report['excluded']['unverified'] ); ?> pedidos con fecha de pago sin confirmación válida, <?php echo esc_html( $report['excluded']['other_currency'] ); ?> movimientos de otra moneda y <?php echo esc_html( $report['excluded']['unmatched_refund'] ); ?> reembolsos sin pago verificable.</p>
	<p class="description">El JSON incluye series, clasificaciones, horarios, combinaciones y segmentos agregados. Los nombres de clientes y los números de pedido quedan fuera de las descargas.</p>
</div>

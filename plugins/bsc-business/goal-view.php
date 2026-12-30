<?php
/** Goal, progress and contribution. Rendered only for administrators with finance access. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $report, $display ) || ! bsc_business_can_manage_finance() ) {
	return;
}
$state = bsc_business_goal_state( $report );
$config = $state['config'] ?? BSC_Business_Goal::config( get_option( BSC_Business_Goal::OPTION, array() ) );
$owners = BSC_Business_Goal::owners( get_option( BSC_Business_Goal::OWNERS, array() ) );
$cop = static fn( ?int $cents ): string => null === $cents ? 'Sin base' : $display( $cents / 100, 'money' );
$notice = bsc_business_filter( 'goal' );
$kinds = array( 'month' => 'Mensual', 'week' => 'Semanal' );
?>
<section id="bsc-goal" class="bsc-goal" aria-labelledby="bsc-goal-title">
	<h2 id="bsc-goal-title">Meta y contribución</h2>
	<?php if ( 'saved' === $notice ) : ?>
		<p class="bsc-business__actions" role="status">Meta guardada.</p>
	<?php elseif ( 'invalid' === $notice ) : ?>
		<p class="bsc-business__warning" role="alert">Escribe una meta en pesos enteros mayor que cero.</p>
	<?php endif; ?>
	<form class="bsc-business__filters" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="bsc_business_goal_save">
		<?php wp_nonce_field( 'bsc_business_goal', '_wpnonce', false ); ?>
		<label for="bsc-goal-kind">Periodo
			<select id="bsc-goal-kind" name="kind">
				<?php foreach ( $kinds as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $config['kind'], $value ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label for="bsc-goal-amount">Meta de cobros netos (COP)
			<input id="bsc-goal-amount" name="amount" type="text" inputmode="numeric" autocomplete="off" value="<?php echo esc_attr( $config['amount'] ?: '' ); ?>" aria-describedby="bsc-goal-help">
		</label>
		<fieldset class="bsc-goal__owners">
			<legend>Responsable de cada acción</legend>
			<?php foreach ( BSC_Business_Goal::ACTIONS as $key => $label ) : ?>
				<label for="bsc-owner-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?>
					<input id="bsc-owner-<?php echo esc_attr( $key ); ?>" name="owners[<?php echo esc_attr( $key ); ?>]" type="text" maxlength="80" value="<?php echo esc_attr( $owners[ $key ] ); ?>">
				</label>
			<?php endforeach; ?>
		</fieldset>
		<button class="button button-primary">Guardar meta</button>
	</form>
	<p id="bsc-goal-help" class="description">La meta es privada: solo la ven y editan administradores con acceso financiero. Cuenta únicamente pedidos pagados y aprobados por Wompi, con el cobro menos las devoluciones.</p>
	<?php if ( 'permission' === $state['blocked'] ) : return; endif; ?>
	<?php if ( $state['blocked'] ) : ?>
		<p class="bsc-business__warning" role="alert">El corte está incompleto o desactualizado. Actualiza el informe para ver el avance, la contribución y las previsiones.</p>
		<?php return; ?>
	<?php endif;
	$s = $state['summary'];
	$p = $s['period'];
	?>
	<p>Periodo <strong><?php echo esc_html( $kinds[ $p['kind'] ] ); ?></strong> del <?php echo esc_html( wp_date( 'd/m/Y', strtotime( $p['from'] ) ) . ' al ' . wp_date( 'd/m/Y', strtotime( $p['to'] ) ) ); ?>. Datos hasta el <?php echo esc_html( wp_date( 'd/m/Y', strtotime( $state['cutoff'] ) ) ); ?>.</p>
	<?php if ( $s['goal'] > 0 ) : ?>
		<p><label for="bsc-goal-progress">Avance frente a la meta: <strong><?php echo esc_html( number_format_i18n( 100 * $s['progress'], 1 ) ); ?> %</strong></label>
		<progress id="bsc-goal-progress" class="bsc-goal__bar" max="100" value="<?php echo esc_attr( min( 100, round( 100 * $s['progress'], 1 ) ) ); ?>"><?php echo esc_html( number_format_i18n( 100 * $s['progress'], 1 ) ); ?> %</progress></p>
	<?php else : ?>
		<p class="bsc-business__warning">Define una meta para ver el avance y la brecha.</p>
	<?php endif; ?>
	<div class="bsc-kpi-grid">
		<div class="bsc-kpi-card"><div class="bsc-kpi-label">Cobros netos</div><div class="bsc-kpi-value"><?php echo esc_html( $cop( $s['received'] ) ); ?></div><div><?php echo esc_html( $s['orders'] ); ?> pedidos Wompi</div></div>
		<div class="bsc-kpi-card"><div class="bsc-kpi-label">Brecha</div><div class="bsc-kpi-value"><?php echo esc_html( $cop( $s['gap'] ) ); ?></div><div><?php echo esc_html( $p['remaining'] ); ?> días restantes<?php echo esc_html( $s['per_day'] ? ' · ' . $cop( $s['per_day'] ) . ' por día' : '' ); ?></div></div>
		<div class="bsc-kpi-card"><div class="bsc-kpi-label">Proyección al ritmo actual</div><div class="bsc-kpi-value"><?php echo esc_html( $cop( $s['projection'] ) ); ?></div>
			<div><?php echo esc_html( null === $s['projection'] ? 'Requiere al menos 3 días con datos.' : ( null === $s['projection_gap'] ? 'Sin meta para comparar.' : ( $s['projection_gap'] >= 0 ? 'Supera la meta por ' : 'Queda por debajo por ' ) . $cop( abs( $s['projection_gap'] ) ) ) ); ?></div></div>
		<div class="bsc-kpi-card"><div class="bsc-kpi-label">Contribución</div><div class="bsc-kpi-value"><?php echo esc_html( $s['covered_orders'] ? $cop( $s['sum']['contribution'] ) : 'Sin costo' ); ?></div><div><?php echo esc_html( $s['covered_orders'] . ' de ' . $s['orders'] . ' pedidos con costo completo' ); ?></div></div>
	</div>
	<p class="description">La proyección multiplica el promedio diario por los días del periodo. No anticipa promociones, festivos ni stock. La contribución suma solo pedidos con costo completo. Un costo que falta no se toma como cero.</p>
	<h3>Contribución del periodo</h3>
	<div class="bsc-business__scroll" role="region" aria-label="Contribución del periodo" tabindex="0">
		<table class="widefat striped">
			<tbody>
				<?php foreach ( array( 'gross' => 'Ingreso antes de descuentos', 'discount' => 'Descuentos', 'product' => 'Costo de producto', 'freight' => 'Flete', 'fee' => 'Comisión de la pasarela', 'other' => 'Empaque y otros', 'contribution' => 'Contribución' ) as $key => $label ) : ?>
					<tr><th scope="row"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $s['covered_orders'] ? $cop( $s['sum'][ $key ] ) : 'Sin costo' ); ?></td></tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php if ( $s['missing_orders'] ) : ?>
		<p class="bsc-business__warning" role="status"><?php echo esc_html( $s['missing_orders'] ); ?> pedidos sin costo quedan fuera de la contribución. <a href="<?php echo esc_url( $url( 'costs' ) ); ?>">Cargar costos</a></p>
	<?php endif; ?>
	<h3>Tres acciones sugeridas</h3>
	<ol class="bsc-goal__actions">
		<?php foreach ( BSC_Business_Goal::actions( $s, $owners ) as $key => $action ) : ?>
			<li><strong><?php echo esc_html( $action['title'] ); ?>.</strong> <?php echo esc_html( $action['text'] ); ?>
				<br><em>Responsable: <?php echo esc_html( $action['owner'] ?: 'Sin asignar' ); ?></em></li>
		<?php endforeach; ?>
	</ol>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="bsc_business_goal_csv">
		<?php wp_nonce_field( 'bsc_business_goal_csv', '_wpnonce', false ); ?>
		<button class="button">Exportar pedidos del periodo CSV</button>
		<span class="description">La fila TOTAL es igual a la suma de las filas de pedidos.</span>
	</form>
</section>

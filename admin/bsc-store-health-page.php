<?php
/**
 * OPS-01: panel «Salud de la tienda» y aviso en el escritorio de BSC Admin.
 *
 * Solo muestra el último estado calculado; recalcular es una acción explícita.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', 'bsc_store_health_register_page', 30 );
add_action( 'admin_init', 'bsc_store_health_handle_post' );
add_action( 'admin_notices', 'bsc_store_health_admin_notice' );
add_action( 'admin_enqueue_scripts', 'bsc_store_health_enqueue_assets' );

function bsc_store_health_user_can_view(): bool {
	return current_user_can( 'manage_options' );
}

function bsc_store_health_register_page(): void {
	add_submenu_page(
		'bsc-dashboard',
		'Salud de la tienda',
		'Salud de la tienda',
		'manage_options',
		'bsc-store-health',
		'bsc_store_health_render_page'
	);
}

function bsc_store_health_is_bsc_screen(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Enrutamiento de solo lectura.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	return 0 === strpos( $page, 'bsc-' );
}

function bsc_store_health_enqueue_assets(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Enrutamiento de solo lectura.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'bsc-store-health' !== $page ) {
		return;
	}
	bsc_enqueue_admin_ui_assets();
	$css = get_template_directory() . '/admin/bsc-monitoring.css';
	wp_enqueue_style( 'bsc-monitoring', get_template_directory_uri() . '/admin/bsc-monitoring.css', array( 'bsc-admin-ui' ), file_exists( $css ) ? (string) filemtime( $css ) : '1' );
}

function bsc_store_health_handle_post(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Se verifica el nonce más abajo.
	if ( ! isset( $_POST['bsc_store_health_action'] ) || ! bsc_store_health_user_can_view() ) {
		return;
	}
	check_admin_referer( 'bsc_store_health', 'bsc_store_health_nonce' );
	$action = sanitize_key( wp_unslash( $_POST['bsc_store_health_action'] ) );
	if ( 'refresh' === $action ) {
		bsc_store_health_run( 'manual' );
	} elseif ( 'flags' === $action ) {
		foreach ( array_merge( array( 'master' => '' ), bsc_store_health_components() ) as $id => $label ) {
			update_option( 'bsc_ops_check_' . $id . '_enabled', isset( $_POST['bsc_ops_check'][ $id ] ) ? 1 : 0, false );
		}
		bsc_store_health_ensure_schedule();
		if ( bsc_store_health_component_enabled( 'master' ) ) {
			bsc_store_health_run( 'manual' );
		}
	} else {
		return;
	}
	wp_safe_redirect( add_query_arg( array( 'page' => 'bsc-store-health', 'bsc_notice' => 'updated' ), admin_url( 'admin.php' ) ) );
	exit;
}

function bsc_store_health_status_label( string $status ): string {
	$labels = array(
		'ok'          => 'OK',
		'warning'     => 'Atención',
		'critical'    => 'Crítico',
		'disabled'    => 'Desactivada',
		'unavailable' => 'No disponible',
	);
	return $labels[ $status ] ?? 'Info';
}

function bsc_store_health_badge_class( string $status ): string {
	$classes = array(
		'ok'       => 'bsc-admin-badge--success',
		'warning'  => 'bsc-admin-badge--warning',
		'critical' => 'bsc-admin-monitoring__badge--critical',
	);
	return $classes[ $status ] ?? 'bsc-admin-badge--muted';
}

/** Aviso en cualquier pantalla BSC y en el escritorio de WordPress. Lee el estado guardado. */
function bsc_store_health_admin_notice(): void {
	if ( ! bsc_store_health_user_can_view() || ! bsc_store_health_component_enabled( 'master' ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! bsc_store_health_is_bsc_screen() && ( ! $screen || 'dashboard' !== $screen->id ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Enrutamiento de solo lectura.
	if ( isset( $_GET['page'] ) && 'bsc-store-health' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
		return;
	}
	$alerts = bsc_store_health_active_alerts();
	if ( ! $alerts ) {
		return;
	}
	$critical = false;
	$titles   = array();
	foreach ( $alerts as $alert ) {
		$critical = $critical || 'critical' === $alert['status'];
		$titles[] = $alert['title'];
	}
	printf(
		'<div class="notice %1$s"><p><strong>Salud de la tienda:</strong> %2$s. <a href="%3$s">Revisar alertas</a></p></div>',
		esc_attr( $critical ? 'notice-error' : 'notice-warning' ),
		esc_html( implode( ' · ', $titles ) ),
		esc_url( admin_url( 'admin.php?page=bsc-store-health' ) )
	);
}

function bsc_store_health_render_page(): void {
	if ( ! bsc_store_health_user_can_view() ) {
		wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'bsc-2-0' ) );
	}
	$snapshot = bsc_store_health_snapshot();
	$checks   = (array) ( $snapshot['checks'] ?? array() );
	$config   = bsc_store_health_config();
	$stale    = ! empty( $snapshot['generated_at'] ) && time() - (int) $snapshot['generated_at'] > 45 * MINUTE_IN_SECONDS;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bandera de aviso tras redirigir.
	$updated = isset( $_GET['bsc_notice'] ) && 'updated' === sanitize_key( wp_unslash( $_GET['bsc_notice'] ) );
	?>
	<div class="wrap bsc-admin-monitoring">
		<div class="bsc-admin-page-header bsc-admin-page-header--compact">
			<div>
				<span class="bsc-admin-page-header__eyebrow">Operación</span>
				<h1>Salud de la tienda</h1>
				<p class="bsc-admin-page-header__description">Alertas de pagos, pedidos, inventario y tareas. Se recalculan cada 15 minutos y no envían correos ni mensajes.</p>
			</div>
			<div class="bsc-admin-page-header__actions">
				<form method="post">
					<?php wp_nonce_field( 'bsc_store_health', 'bsc_store_health_nonce' ); ?>
					<input type="hidden" name="bsc_store_health_action" value="refresh">
					<button type="submit" class="button button-primary">Recalcular ahora</button>
				</form>
			</div>
		</div>

		<?php if ( $updated ) : ?>
			<div class="bsc-admin-note bsc-admin-note--success">Estado actualizado.</div>
		<?php endif; ?>

		<p class="bsc-admin-monitoring__intro">
			<?php if ( empty( $snapshot['generated_at'] ) ) : ?>
				Aún no hay un cálculo. Pulsa «Recalcular ahora».
			<?php else : ?>
				Último cálculo: <?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $snapshot['generated_at'] ) ); ?>
				(<?php echo esc_html( 'cron' === ( $snapshot['source'] ?? '' ) ? 'automático' : 'manual' ); ?>).
				<?php if ( $stale ) : ?>
					<strong>Los datos tienen más de 45 minutos: revisa que WP-Cron esté corriendo.</strong>
				<?php endif; ?>
			<?php endif; ?>
		</p>

		<section>
			<h2>Alertas</h2>
			<div class="bsc-admin-monitoring__grid">
				<?php foreach ( bsc_store_health_components() as $id => $label ) : ?>
					<?php
					$check = $checks[ $id ] ?? array( 'title' => $label, 'status' => 'unavailable', 'summary' => 'Sin calcular.', 'items' => array(), 'count' => 0 );
					?>
					<article class="bsc-admin-monitoring__card bsc-admin-monitoring__card--<?php echo esc_attr( $check['status'] ); ?>">
						<div class="bsc-admin-monitoring__card-header">
							<h3><?php echo esc_html( $check['title'] ); ?></h3>
							<span class="bsc-admin-badge <?php echo esc_attr( bsc_store_health_badge_class( $check['status'] ) ); ?>"><?php echo esc_html( bsc_store_health_status_label( $check['status'] ) ); ?></span>
						</div>
						<p class="bsc-admin-monitoring__value"><?php echo esc_html( $check['summary'] ); ?></p>
						<?php if ( ! empty( $check['items'] ) ) : ?>
							<ul>
								<?php foreach ( $check['items'] as $item ) : ?>
									<li><?php echo esc_html( $item ); ?></li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<?php if ( ! empty( $check['url'] ) ) : ?>
							<a class="button button-small" href="<?php echo esc_url( $check['url'] ); ?>"><?php echo esc_html( $check['action'] ); ?></a>
						<?php endif; ?>
					</article>
				<?php endforeach; ?>
			</div>
		</section>

		<section class="bsc-admin-monitoring__section">
			<h2>Interruptores de estas alertas</h2>
			<p class="bsc-admin-monitoring__intro">Si una alerta falla o hace ruido, desactívala aquí sin tocar la tienda. «Todo el módulo» apaga el cálculo y el aviso.</p>
			<form method="post">
				<?php wp_nonce_field( 'bsc_store_health', 'bsc_store_health_nonce' ); ?>
				<input type="hidden" name="bsc_store_health_action" value="flags">
				<ul>
					<?php foreach ( array_merge( array( 'master' => 'Todo el módulo de alertas' ), bsc_store_health_components() ) as $id => $label ) : ?>
						<li>
							<label>
								<input type="checkbox" name="bsc_ops_check[<?php echo esc_attr( $id ); ?>]" value="1" <?php checked( bsc_store_health_component_enabled( $id ) ); ?>>
								<?php echo esc_html( $label ); ?>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
				<button type="submit" class="button">Guardar interruptores</button>
			</form>
		</section>

		<section class="bsc-admin-monitoring__section">
			<h2>Interruptores de módulos existentes</h2>
			<p class="bsc-admin-monitoring__intro">Estos módulos ya se pueden apagar desde <a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-settings' ) ); ?>">Configuración</a>. Wompi es la única pasarela: se pausa desde WooCommerce → Pagos, y el stock se corrige desde Productos.</p>
			<table class="widefat striped">
				<thead><tr><th>Módulo</th><th>Estado</th><th>Efecto al apagarlo</th></tr></thead>
				<tbody>
					<?php foreach ( bsc_store_health_kill_switches() as $switch ) : ?>
						<tr>
							<td><?php echo esc_html( $switch['label'] ); ?></td>
							<td><?php echo esc_html( $switch['on'] ? 'Activo' : 'Apagado' ); ?></td>
							<td><?php echo esc_html( $switch['effect'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>

		<section class="bsc-admin-monitoring__section">
			<h2>Umbrales</h2>
			<p class="bsc-admin-monitoring__intro">Se editan en <code>inc/ops/store-health-config.php</code>.</p>
			<table class="widefat striped">
				<tbody>
					<?php foreach ( $config as $key => $value ) : ?>
						<tr><td><code><?php echo esc_html( $key ); ?></code></td><td><?php echo esc_html( (string) $value ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>
	</div>
	<?php
}

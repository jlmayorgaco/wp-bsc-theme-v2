<?php
/**
 * Conversion dashboard powered by existing BSC metrics.
 */
defined( 'ABSPATH' ) || exit;

class BSC_Growth_Conversion {
	public static function register_hooks(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function register_admin_menu(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		add_submenu_page(
			'bsc-dashboard',
			'Conversion BSC',
			'Conversion',
			'manage_woocommerce',
			'bsc-conversion',
			array( __CLASS__, 'render_page' )
		);
	}

	public static function enqueue_assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'bsc-conversion' !== $page ) {
			return;
		}

		if ( function_exists( 'bsc_enqueue_admin_ui_assets' ) ) {
			bsc_enqueue_admin_ui_assets();
		}

		wp_enqueue_style(
			'bsc-growth-admin',
			get_template_directory_uri() . '/admin/bsc-growth.css',
			array( 'bsc-admin-ui' ),
			BSC_Growth_Plugin::admin_css_version()
		);
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ) );
		}

		$range   = self::get_range();
		$summary = function_exists( 'bsc_metrics_get_summary' )
			? bsc_metrics_get_summary( $range['start_date'], $range['end_date'] )
			: self::empty_summary();

		$counters = $summary['counters'];
		$sales    = $summary['sales'] ?? array();
		$funnel   = self::build_funnel( $counters );
		$skin_quiz = BSC_Growth_Skin_Quiz::get_tracking_summary( $range['start_date'], $range['end_date'] );
		?>
		<div class="wrap bsc-growth-admin">
			<h1>Conversión BSC</h1>
			<p class="bsc-growth-admin__intro">Actividad de la tienda web y pagos verificados en WooCommerce.</p>

			<form class="bsc-growth-admin__toolbar" method="get">
				<input type="hidden" name="page" value="bsc-conversion">
				<label>
					<span>Rango</span>
					<select name="range">
						<option value="today" <?php selected( $range['key'], 'today' ); ?>>Hoy</option>
						<option value="7d" <?php selected( $range['key'], '7d' ); ?>>Ultimos 7 dias</option>
						<option value="30d" <?php selected( $range['key'], '30d' ); ?>>Ultimos 30 dias</option>
					</select>
				</label>
				<button class="button button-primary" type="submit">Aplicar</button>
			</form>

			<section class="bsc-growth-admin__card">
				<h2>Actividad web del periodo</h2>
				<p>Las nuevas vistas, búsquedas y acciones de compra se cuentan con permiso de analítica. Las visitas servidas desde caché pueden faltar. Los pagos se concilian por separado con WooCommerce.</p>
				<p>Una persona puede añadir desde el catálogo o ir directamente al checkout sin ver la bolsa. Estos recuentos no equivalen a usuarios únicos.</p>
				<div class="bsc-growth-admin__funnel">
					<?php foreach ( $funnel as $step ) : ?>
						<div class="bsc-growth-admin__funnel-step">
							<span><?php echo esc_html( $step['label'] ); ?></span>
							<strong><?php echo esc_html( number_format_i18n( $step['value'] ) ); ?></strong>
							<small><?php echo esc_html( $step['rate'] ); ?></small>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<?php if ( isset( $sales['web_net'] ) ) : ?>
				<h2>Pedidos web creados en el periodo</h2>
				<p>Se muestra su estado actual. Revisa los casos con señales de pago o despacho que aún carecen de evidencia de cobro.</p>
				<div class="bsc-growth-admin__metrics-grid">
					<?php self::render_metric_card( 'Creados', number_format_i18n( $sales['web_created'] ) ); ?>
					<?php self::render_metric_card( 'Enviados o completados', number_format_i18n( $sales['web_shipped'] ) ); ?>
					<?php self::render_metric_card( 'Por verificar', number_format_i18n( $sales['web_unverified'] ) ); ?>
				</div>
				<h2>Cobros y devoluciones web del periodo</h2>
				<p>Por fecha de pago y de devolución, aunque el pedido se haya creado antes. Los importes incluyen envío e impuestos en la moneda de la tienda.</p>
				<div class="bsc-growth-admin__metrics-grid">
					<?php self::render_metric_card( 'Pagos verificados', number_format_i18n( $sales['checkout_orders'] ) ); ?>
					<?php self::render_metric_card( 'Cobrado', wp_strip_all_tags( BSC_Growth_Plugin::price_html( $sales['checkout_amount'] ) ) ); ?>
					<?php self::render_metric_card( 'Devoluciones (' . number_format_i18n( $sales['web_refunds'] ) . ')', wp_strip_all_tags( BSC_Growth_Plugin::price_html( $sales['web_refund_total'] ) ) ); ?>
					<?php self::render_metric_card( 'Cobrado menos devoluciones', wp_strip_all_tags( BSC_Growth_Plugin::price_html( $sales['web_net'] ) ) ); ?>
				</div>
				<?php if ( function_exists( 'bsc_metrics_render_coverage' ) && isset( $sales['ga4_delivery'] ) && current_user_can( 'manage_woocommerce' ) ) : ?>
					<section class="bsc-growth-admin__card bsc-growth-admin__channels">
						<?php bsc_metrics_render_coverage( $sales ); ?>
						<?php if ( function_exists( 'bsc_measurement_gap_render' ) ) { bsc_measurement_gap_render( $range['start_date'], $range['end_date'] ); } ?>
					</section>
				<?php endif; ?>
				<?php if ( isset( $sales['channels'] ) ) : ?>
					<?php self::render_channels( $sales ); ?>
				<?php endif; ?>
			<?php else : ?>
				<p>La conciliación de pedidos no está disponible con la versión actual del tema.</p>
			<?php endif; ?>

			<section class="bsc-growth-admin__card">
				<h2>Skin Quiz</h2>
				<div class="bsc-growth-admin__funnel">
					<?php foreach ( self::build_skin_quiz_funnel( $skin_quiz ) as $step ) : ?>
						<div class="bsc-growth-admin__funnel-step">
							<span><?php echo esc_html( $step['label'] ); ?></span>
							<strong><?php echo esc_html( number_format_i18n( $step['value'] ) ); ?></strong>
							<small><?php echo esc_html( $step['rate'] ); ?></small>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<div class="bsc-growth-admin__layout">
				<section class="bsc-growth-admin__card">
					<h2>Productos con mas senales</h2>
					<table class="widefat striped bsc-growth-admin__table">
						<thead>
							<tr>
								<th>Producto</th>
								<th>Vistas</th>
								<th>Add to cart</th>
								<th>Compras</th>
								<th>Ingresos</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $summary['top_products'] ) ) : ?>
								<tr><td colspan="5">Sin datos en este rango.</td></tr>
							<?php endif; ?>
							<?php foreach ( $summary['top_products'] as $product ) : ?>
								<tr>
									<td><a href="<?php echo esc_url( $product['edit_url'] ); ?>"><?php echo esc_html( $product['title'] ); ?></a></td>
									<td><?php echo esc_html( number_format_i18n( (int) $product['views'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $product['add_to_cart'] ) ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $product['purchases'] ) ); ?></td>
									<td><?php echo wp_kses_post( BSC_Growth_Plugin::price_html( (float) $product['revenue'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</section>

				<section class="bsc-growth-admin__card">
					<h2>Busquedas sin resultado</h2>
					<table class="widefat striped bsc-growth-admin__table">
						<thead>
							<tr>
								<th>Busqueda</th>
								<th>Veces</th>
								<th>Ultima vez</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $summary['no_result_searches'] ) ) : ?>
								<tr><td colspan="3">Sin busquedas perdidas.</td></tr>
							<?php endif; ?>
							<?php foreach ( $summary['no_result_searches'] as $search ) : ?>
								<tr>
									<td><?php echo esc_html( $search['query'] ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $search['no_results'] ) ); ?></td>
									<td><?php echo esc_html( (string) $search['last_at'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</section>
			</div>

			<section class="bsc-growth-admin__card">
				<h2>Carritos abandonados en este momento</h2>
				<p>El rango de fechas no se aplica a estos recuentos.</p>
				<div class="bsc-growth-admin__summary-grid">
					<?php foreach ( $summary['abandoned_snapshot'] as $label => $value ) : ?>
						<div><strong><?php echo esc_html( number_format_i18n( (int) $value ) ); ?></strong><span><?php echo esc_html( self::abandoned_label( (string) $label ) ); ?></span></div>
					<?php endforeach; ?>
				</div>
			</section>
		</div>
		<?php
	}

	private static function build_funnel( array $counters ): array {
		return array(
			array(
				'label' => 'Visitas producto',
				'value' => (int) $counters['view_item'],
				'rate'  => 'Vistas',
			),
			array(
				'label' => 'Añadidos',
				'value' => (int) $counters['add_to_cart'],
				'rate'  => 'Acciones',
			),
			array(
				'label' => 'Carrito',
				'value' => (int) $counters['view_cart'],
				'rate'  => 'Vistas opcionales',
			),
			array(
				'label' => 'Checkout',
				'value' => (int) $counters['begin_checkout'],
				'rate'  => 'Inicios',
			),
			array(
				'label' => 'Compra',
				'value' => (int) $counters['purchase'],
				'rate'  => 'Por fecha de pago',
			),
		);
	}

	private static function build_skin_quiz_funnel( array $skin_quiz ): array {
		return array(
			array(
				'label' => 'Visitas quiz',
				'value' => (int) $skin_quiz['quiz_view'],
				'rate'  => 'Base',
			),
			array(
				'label' => 'Fotos subidas',
				'value' => (int) $skin_quiz['photo_selected'] + (int) $skin_quiz['camera_captured'],
				'rate'  => self::format_rate( (int) $skin_quiz['photo_selected'] + (int) $skin_quiz['camera_captured'], $skin_quiz['quiz_view'] ),
			),
			array(
				'label' => 'Fotos rechazadas',
				'value' => (int) $skin_quiz['photo_quality_blocked'],
				'rate'  => self::format_rate( $skin_quiz['photo_quality_blocked'], max( 1, (int) $skin_quiz['photo_selected'] + (int) $skin_quiz['camera_captured'] ) ),
			),
			array(
				'label' => 'Resultados',
				'value' => (int) $skin_quiz['quiz_result'],
				'rate'  => self::format_rate( $skin_quiz['quiz_result'], $skin_quiz['quiz_submit'] ),
			),
			array(
				'label' => 'Rutinas al carrito',
				'value' => (int) $skin_quiz['routine_add_to_cart'],
				'rate'  => self::format_rate( $skin_quiz['routine_add_to_cart'], $skin_quiz['quiz_result'] ),
			),
		);
	}

	private static function render_channels( array $sales ): void {
		?>
		<section class="bsc-growth-admin__card bsc-growth-admin__channels">
			<h2 id="bsc-channels-title">Origen de los pedidos web</h2>
			<?php if ( ! $sales['channels'] ) : ?>
				<p>No hubo pedidos web, pagos ni devoluciones registrados en este periodo.</p>
			<?php else : ?>
				<?php if ( $sales['checkout_orders'] > 0 ) : ?>
					<p><strong><?php echo esc_html( number_format_i18n( $sales['payments_with_source'] ) . ' de ' . number_format_i18n( $sales['checkout_orders'] ) ); ?> pagos con origen registrado</strong>, incluido el tráfico directo. Los pedidos sin permiso de analítica o sin datos de origen pueden aparecer en «Sin origen».</p>
				<?php endif; ?>
				<p>«Con pago» cuenta los pedidos creados en estas fechas que tienen un cobro verificado a día de hoy. Los pagos, devoluciones y neto corresponden a movimientos del periodo, incluso de pedidos anteriores.</p>
				<div class="bsc-growth-admin__channel-scroll" role="region" aria-labelledby="bsc-channels-title" tabindex="0">
					<table class="widefat striped bsc-growth-admin__table">
						<thead>
							<tr>
								<th scope="col">Canal</th>
								<th scope="col">Dispositivo</th>
								<th scope="col">Creados</th>
								<th scope="col">Con pago</th>
								<th scope="col">Pagos</th>
								<th scope="col">Devuelto</th>
								<th scope="col">Neto cobrado</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $sales['channels'] as $row ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $row['channel'] ); ?></th>
									<td><?php echo esc_html( $row['device'] ); ?></td>
									<td data-label="Creados"><?php echo esc_html( number_format_i18n( $row['created'] ) ); ?></td>
									<td data-label="Con pago"><?php echo esc_html( number_format_i18n( $row['confirmed'] ) ); ?></td>
									<td data-label="Pagos"><?php echo esc_html( number_format_i18n( $row['payments'] ) ); ?></td>
									<td data-label="Devuelto"><?php echo wp_kses_post( BSC_Growth_Plugin::price_html( $row['refunded'] ) ); ?></td>
									<td data-label="Neto cobrado"><?php echo wp_kses_post( BSC_Growth_Plugin::price_html( $row['gross'] - $row['refunded'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="bsc-growth-admin__muted">Se distinguen los anuncios por las etiquetas del enlace. Un enlace entrante desde WhatsApp indica cómo llegó alguien a la tienda. Los clics para salir hacia WhatsApp y las conversaciones se miden por separado.</p>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_metric_card( string $label, string $value ): void {
		?>
		<div class="bsc-growth-admin__metric">
			<span><?php echo esc_html( $label ); ?></span>
			<strong><?php echo esc_html( $value ); ?></strong>
		</div>
		<?php
	}

	private static function get_range(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filter.
		$key = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '7d';

		if ( ! in_array( $key, array( 'today', '7d', '30d' ), true ) ) {
			$key = '7d';
		}

		$now   = current_datetime();
		$today = $now->format( 'Y-m-d' );
		$start = $today;

		if ( '7d' === $key ) {
			$start = $now->modify( '-6 days' )->format( 'Y-m-d' );
		} elseif ( '30d' === $key ) {
			$start = $now->modify( '-29 days' )->format( 'Y-m-d' );
		}

		return array(
			'key'        => $key,
			'start_date' => $start,
			'end_date'   => $today,
		);
	}

	private static function empty_summary(): array {
		return array(
			'counters'           => function_exists( 'bsc_metrics_empty_counters' ) ? bsc_metrics_empty_counters() : array_fill_keys( array( 'view_item', 'view_cart', 'begin_checkout', 'add_to_cart', 'purchase', 'purchase_revenue' ), 0 ),
			'top_products'       => array(),
			'no_result_searches' => array(),
			'abandoned_snapshot' => array(
				'active'    => 0,
				'reminded'  => 0,
				'recovered' => 0,
				'converted' => 0,
			),
		);
	}

	private static function format_rate( $numerator, $denominator ): string {
		$rate = function_exists( 'bsc_metrics_rate' )
			? bsc_metrics_rate( (float) $numerator, (float) $denominator )
			: ( (float) $denominator > 0 ? round( ( (float) $numerator / (float) $denominator ) * 100, 1 ) : 0.0 );

		return number_format_i18n( $rate, 1 ) . '%';
	}

	private static function abandoned_label( string $key ): string {
		$labels = array(
			'active'    => 'Activos',
			'reminded'  => 'Recordados',
			'recovered' => 'Recuperados',
			'converted' => 'Convertidos',
		);

		return $labels[ $key ] ?? $key;
	}
}

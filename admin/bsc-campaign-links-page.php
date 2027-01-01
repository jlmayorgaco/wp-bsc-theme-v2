<?php
/**
 * BSC Admin: generator of measured campaign links (DEM-03).
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_init', 'bsc_campaign_links_handle_post' );
add_action( 'admin_enqueue_scripts', 'bsc_campaign_links_enqueue_assets' );
add_action( 'wp_ajax_bsc_campaign_product_search', 'bsc_campaign_links_ajax_product_search' );

function bsc_campaign_links_user_can_manage(): bool {
	return current_user_can( 'manage_woocommerce' );
}

function bsc_campaign_links_enqueue_assets(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'bsc-campaign-links' !== $page || ! bsc_campaign_links_user_can_manage() ) {
		return;
	}
	bsc_enqueue_admin_ui_assets();
	$css = get_template_directory() . '/admin/bsc-campaign-links.css';
	$js  = get_template_directory() . '/js/admin/bsc-campaign-links.js';
	wp_enqueue_style( 'bsc-campaign-links', get_template_directory_uri() . '/admin/bsc-campaign-links.css', array( 'bsc-admin-ui' ), file_exists( $css ) ? (string) filemtime( $css ) : '1' );
	wp_enqueue_script( 'bsc-campaign-links', get_template_directory_uri() . '/js/admin/bsc-campaign-links.js', array(), file_exists( $js ) ? (string) filemtime( $js ) : '1', true );
	wp_localize_script(
		'bsc-campaign-links',
		'bscCampaignLinks',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'bsc_campaign_product_search' ),
		)
	);
}

/** Available products only: published and not sold out. */
function bsc_campaign_links_ajax_product_search(): void {
	check_ajax_referer( 'bsc_campaign_product_search', 'nonce' );
	if ( ! bsc_campaign_links_user_can_manage() ) {
		wp_send_json_error( array( 'message' => 'No tienes permisos.' ), 403 );
	}
	$term = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
	if ( strlen( $term ) < 2 ) {
		wp_send_json_success( array( 'products' => array() ) );
	}
	$query = new WP_Query(
		array(
			'post_type'              => 'product',
			'post_status'            => 'publish',
			's'                      => $term,
			'posts_per_page'         => 30,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		)
	);
	$out = array();
	foreach ( $query->posts as $id ) {
		if ( count( $out ) >= 10 ) {
			break;
		}
		if ( bsc_campaign_product_is_available( (int) $id ) ) {
			$out[] = array( 'id' => (int) $id, 'title' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) );
		}
	}
	wp_send_json_success( array( 'products' => $out ) );
}

function bsc_campaign_links_redirect( string $type, string $message ): void {
	set_transient( 'bsc_campaign_notice_' . get_current_user_id(), array( $type, $message ), 60 );
	wp_safe_redirect( add_query_arg( 'page', 'bsc-campaign-links', admin_url( 'admin.php' ) ) );
	exit;
}

function bsc_campaign_links_handle_post(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin routing parameter.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'bsc-campaign-links' !== $page || ! isset( $_POST['bsc_campaign_action'] ) ) {
		return;
	}
	if ( ! bsc_campaign_links_user_can_manage() ) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ), '', array( 'response' => 403 ) );
	}
	if ( ! isset( $_POST['bsc_campaign_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_campaign_nonce'] ) ), 'bsc_campaign_links' ) ) {
		wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ), '', array( 'response' => 403 ) );
	}
	$action = sanitize_key( wp_unslash( $_POST['bsc_campaign_action'] ) );
	if ( 'delete' === $action ) {
		bsc_campaign_delete_link( isset( $_POST['link_index'] ) ? absint( wp_unslash( $_POST['link_index'] ) ) : -1 );
		bsc_campaign_links_redirect( 'success', 'Enlace eliminado de la lista.' );
	}
	if ( 'create' !== $action ) {
		return;
	}
	$input = array();
	foreach ( array( 'channel', 'campaign', 'content', 'destination', 'destination_value' ) as $field ) {
		$value = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : '';
		// Let bsc_campaign_make_link reject encoded email addresses before sanitize_text_field strips %40.
		$input[ $field ] = in_array( $field, array( 'campaign', 'content' ), true ) ? $value : sanitize_text_field( $value );
	}
	// The destination value depends on the destination type chosen.
	$type = sanitize_key( $input['destination'] );
	if ( in_array( $type, array( 'product', 'category', 'route', 'landing' ), true ) ) {
		$input['destination_value'] = isset( $_POST[ 'destination_' . $type ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'destination_' . $type ] ) ) : '';
	}
	$link = bsc_campaign_make_link( $input );
	if ( is_string( $link ) ) {
		bsc_campaign_links_redirect( 'error', $link );
	}
	bsc_campaign_store_link( $link );
	bsc_campaign_links_redirect( 'success', 'Enlace creado. Cópialo de la lista.' );
}

function bsc_render_campaign_links_page(): void {
	if ( ! bsc_campaign_links_user_can_manage() ) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ), '', array( 'response' => 403 ) );
	}
	$notice = get_transient( 'bsc_campaign_notice_' . get_current_user_id() );
	if ( $notice ) {
		delete_transient( 'bsc_campaign_notice_' . get_current_user_id() );
	}
	$links      = bsc_campaign_links();
	$results    = bsc_campaign_results( $links );
	$presets    = bsc_campaign_channel_presets();
	$routes     = bsc_campaign_route_choices();
	$landings   = function_exists( 'bsc_campaign_landing_page_ids' ) ? bsc_campaign_landing_page_ids() : array();
	$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'name' ) );
	$categories = is_array( $categories ) ? $categories : array();
	if ( function_exists( 'bsc_catalog_filter_sellable_terms' ) ) {
		$categories = bsc_catalog_filter_sellable_terms( $categories );
	}
	?>
	<div class="wrap bsc-admin-campaigns">
		<div class="bsc-admin-page-header bsc-admin-page-header--compact">
			<div>
				<span class="bsc-admin-page-header__eyebrow">Marketing</span>
				<h1>Enlaces de campaña</h1>
				<p class="bsc-admin-page-header__description">Crea enlaces con origen medido. El pedido guarda la campaña solo si la persona aceptó la analítica.</p>
			</div>
		</div>

		<?php if ( is_array( $notice ) ) : ?>
			<div class="bsc-admin-note <?php echo 'error' === $notice[0] ? 'bsc-admin-note--warning' : 'bsc-admin-note--success'; ?>" role="status">
				<?php echo esc_html( (string) $notice[1] ); ?>
			</div>
		<?php endif; ?>

		<form method="post" class="bsc-admin-filter-panel bsc-admin-campaigns__form">
			<?php wp_nonce_field( 'bsc_campaign_links', 'bsc_campaign_nonce' ); ?>
			<input type="hidden" name="bsc_campaign_action" value="create">
			<div class="bsc-admin-field">
				<label for="bsc-campaign-channel">Canal</label>
				<select id="bsc-campaign-channel" name="channel" required>
					<?php foreach ( $presets as $key => $preset ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $preset['label'] . ' (' . $preset['source'] . ' / ' . $preset['medium'] . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-admin-field">
				<label for="bsc-campaign-name">Nombre de campaña</label>
				<input type="text" id="bsc-campaign-name" name="campaign" maxlength="60" required aria-describedby="bsc-campaign-name-help">
				<p id="bsc-campaign-name-help" class="description">Se guarda en minúsculas, sin tildes y con guiones. Ejemplo: Día de la Madre 2026 → dia-de-la-madre-2026.</p>
			</div>
			<div class="bsc-admin-field">
				<label for="bsc-campaign-content">Contenido (opcional)</label>
				<input type="text" id="bsc-campaign-content" name="content" maxlength="40">
			</div>
			<div class="bsc-admin-field">
				<label for="bsc-campaign-destination">Destino</label>
				<select id="bsc-campaign-destination" name="destination" data-bsc-destination>
					<option value="home">Inicio</option>
					<option value="product">Producto disponible</option>
					<option value="category">Categoría</option>
					<option value="route">Página de entrada</option>
					<?php if ( $landings ) : ?>
						<option value="landing">Entrada de campaña</option>
					<?php endif; ?>
				</select>
			</div>
			<div class="bsc-admin-field" data-bsc-destination-panel="product" hidden>
				<label for="bsc-campaign-product-search">Buscar producto</label>
				<input type="search" id="bsc-campaign-product-search" autocomplete="off" placeholder="Nombre del producto">
				<input type="hidden" name="destination_product" value="">
				<p class="description" data-bsc-product-selected>Ningún producto elegido.</p>
				<ul class="bsc-admin-campaigns__results" data-bsc-product-results></ul>
			</div>
			<div class="bsc-admin-field" data-bsc-destination-panel="category" hidden>
				<label for="bsc-campaign-category">Categoría</label>
				<select id="bsc-campaign-category" name="destination_category">
					<?php foreach ( $categories as $term ) : ?>
						<?php if ( $term instanceof WP_Term ) : ?>
							<option value="<?php echo esc_attr( (string) $term->term_id ); ?>"><?php echo esc_html( $term->name ); ?></option>
						<?php endif; ?>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-admin-field" data-bsc-destination-panel="route" hidden>
				<label for="bsc-campaign-route">Página</label>
				<select id="bsc-campaign-route" name="destination_route">
					<?php foreach ( $routes as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php if ( $landings ) : ?>
				<div class="bsc-admin-field" data-bsc-destination-panel="landing" hidden>
					<label for="bsc-campaign-landing">Entrada de campaña</label>
					<select id="bsc-campaign-landing" name="destination_landing">
						<?php foreach ( $landings as $landing_id ) : ?>
							<option value="<?php echo esc_attr( (string) $landing_id ); ?>"><?php echo esc_html( get_the_title( $landing_id ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			<?php endif; ?>
			<div class="bsc-admin-filter-panel__actions">
				<button type="submit" class="button button-primary">Generar enlace</button>
			</div>
		</form>

		<h2>Enlaces creados</h2>
		<p class="description">Se conservan los últimos <?php echo esc_html( (string) BSC_CAMPAIGN_LINKS_LIMIT ); ?> enlaces.</p>
		<div class="bsc-admin-table-wrap bsc-admin-table-wrap--flush">
			<table class="wp-list-table widefat fixed striped bsc-admin-campaigns__table">
				<thead>
					<tr><th>Fecha</th><th>Canal</th><th>Campaña</th><th>Destino</th><th>Enlace</th><th>Acciones</th></tr>
				</thead>
				<tbody>
				<?php if ( ! $links ) : ?>
					<tr><td colspan="6">Aún no has creado enlaces.</td></tr>
				<?php endif; ?>
				<?php foreach ( $links as $index => $link ) : ?>
					<tr>
						<td><?php echo esc_html( (string) ( $link['created_at'] ?? '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $presets[ $link['channel'] ?? '' ]['label'] ?? ( $link['source'] ?? '' ) ) ); ?></td>
						<td><?php echo esc_html( (string) ( $link['campaign'] ?? '' ) . ( ! empty( $link['content'] ) ? ' · ' . $link['content'] : '' ) ); ?></td>
						<td><?php echo esc_html( (string) ( $link['destination'] ?? '' ) ); ?></td>
						<td><input type="text" readonly class="bsc-admin-campaigns__url" id="bsc-campaign-url-<?php echo esc_attr( (string) $index ); ?>" value="<?php echo esc_attr( (string) ( $link['url'] ?? '' ) ); ?>" aria-label="Enlace de campaña"></td>
						<td>
							<button type="button" class="button" data-bsc-copy="bsc-campaign-url-<?php echo esc_attr( (string) $index ); ?>">Copiar</button>
							<form method="post" class="bsc-admin-campaigns__inline">
								<?php wp_nonce_field( 'bsc_campaign_links', 'bsc_campaign_nonce' ); ?>
								<input type="hidden" name="bsc_campaign_action" value="delete">
								<input type="hidden" name="link_index" value="<?php echo esc_attr( (string) $index ); ?>">
								<button type="submit" class="button-link-delete">Quitar</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<h2>Resultados por campaña</h2>
		<p class="description">Pedidos con pago aprobado de Wompi y valor neto de reembolsos. Solo cuentan visitas con analítica aceptada.</p>
		<div class="bsc-admin-table-wrap bsc-admin-table-wrap--flush">
			<table class="wp-list-table widefat fixed striped">
				<thead><tr><th>Origen / medio</th><th>Campaña</th><th>Pedidos pagados</th><th>Ingresos</th></tr></thead>
				<tbody>
				<?php if ( ! $results ) : ?>
					<tr><td colspan="4">Sin campañas para medir.</td></tr>
				<?php endif; ?>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['source'] . ' / ' . $row['medium'] ); ?></td>
						<td><?php echo esc_html( $row['campaign'] ); ?></td>
						<td><?php echo esc_html( (string) $row['orders'] ); ?></td>
						<td><?php echo wp_kses_post( wc_price( $row['revenue'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php
}

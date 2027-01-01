<?php
/**
 * Admin workflow for Bubble Creators applications stored by the public form.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'admin_enqueue_scripts', 'bsc_enqueue_creators_admin_assets' );
add_action( 'admin_init', 'bsc_creators_handle_actions' );

function bsc_enqueue_creators_admin_assets(): void {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page routing.
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ('bsc-creators' !== $page) {
		return;
	}

	if (function_exists( 'bsc_enqueue_admin_ui_assets' )) {
		bsc_enqueue_admin_ui_assets();
	}

	$css_path = get_template_directory() . '/admin/bsc-creators.css';

	wp_enqueue_style(
		'bsc-admin-creators',
		get_template_directory_uri() . '/admin/bsc-creators.css',
		array( 'bsc-admin-ui' ),
		file_exists( $css_path ) ? (string) filemtime( $css_path ) : '1'
	);
}

function bsc_creators_user_can_manage(): bool {
	return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
}

function bsc_creators_get_applications(): array {
	return array_values( bsc_leads_rows( 'bsc_creator_applications' ) );
}

function bsc_creators_save_applications( array $applications ): void {
	if ( ! bsc_leads_save( 'bsc_creator_applications', $applications ) ) {
		wp_die( esc_html__( 'No se pudo guardar el cambio. Recarga la página e intenta nuevamente.', 'bsc-2-0' ) );
	}
}

function bsc_creators_status_options(): array {
	return array(
		'new'       => 'Nueva',
		'contacted' => 'Contactada',
		'approved'  => 'Aprobada',
		'discarded' => 'Descartada',
	);
}

function bsc_creators_normalize_status( string $status ): string {
	$aliases = array(
		'reviewed' => 'contacted',
		'rejected' => 'discarded',
	);

	$status = $aliases[ $status ] ?? $status;

	return array_key_exists( $status, bsc_creators_status_options() ) ? $status : 'new';
}

function bsc_creators_handle_actions(): void {
	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

	if ('bsc-creators' !== $page || ! bsc_creators_user_can_manage()) {
		return;
	}

	if (isset( $_POST['bsc_creator_action'] )) {
		if (! isset( $_POST['bsc_creators_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_creators_nonce'] ) ), 'bsc_creators_action' )) {
			wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ) );
		}

		$action = sanitize_key( wp_unslash( $_POST['bsc_creator_action'] ) );
		bsc_form_data_guard_admin( 'bsc_creator_applications' );

		if ('update_status' === $action) {
			$index        = isset( $_POST['application_id'] ) ? absint( wp_unslash( $_POST['application_id'] ) ) : -1;
			$status       = isset( $_POST['application_status'] ) ? sanitize_key( wp_unslash( $_POST['application_status'] ) ) : 'new';
			$notes        = isset( $_POST['application_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['application_notes'] ) ) : '';
			$applications = bsc_creators_get_applications();

			if (isset( $applications[ $index ] )) {
				$applications[ $index ]['status']     = bsc_creators_normalize_status( $status );
				$applications[ $index ]['notes']      = $notes;
				$applications[ $index ]['updated_at'] = current_time( 'mysql' );
				$applications[ $index ]['updated_by'] = get_current_user_id();
				bsc_creators_save_applications( $applications );
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => 'bsc-creators',
						'bsc_notice' => 'updated',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		if ('delete_application' === $action) {
			$index        = isset( $_POST['application_id'] ) ? absint( wp_unslash( $_POST['application_id'] ) ) : -1;
			$applications = function_exists( 'bsc_privacy_delete_indexed_row' )
				? bsc_privacy_delete_indexed_row( bsc_creators_get_applications(), $index )
				: array_values( array_diff_key( bsc_creators_get_applications(), array( $index => true ) ) );

			bsc_creators_save_applications( $applications );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => 'bsc-creators',
						'bsc_notice' => 'deleted',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}
	}

	if (isset( $_GET['bsc_export'], $_GET['_wpnonce'] ) && 'creators' === sanitize_key( wp_unslash( $_GET['bsc_export'] ) )) {
		if (! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bsc_creators_export' )) {
			wp_die( esc_html__( 'Solicitud no válida.', 'bsc-2-0' ) );
		}

		bsc_creators_export_csv();
	}
}

function bsc_creators_export_csv(): void {
	while (ob_get_level() > 0) {
		ob_end_clean();
	}

	header( 'Content-Type: text/csv; charset=UTF-8' );
	header( 'Content-Disposition: attachment; filename="bubble-creators-' . wp_date( 'Y-m-d' ) . '.csv"' );
	header( 'Pragma: no-cache' );
	header( 'Expires: 0' );

	$out = fopen( 'php://output', 'w' );
	fwrite( $out, "\xEF\xBB\xBF" );
	fputcsv( $out, array( 'Fecha', 'Estado', 'Nombre', 'Email', 'Instagram', 'TikTok', 'Origen', 'Mensaje', 'Notas', 'Consentimiento', 'IP hash', 'Retencion dias' ) );

	foreach (bsc_creators_get_applications() as $application) {
		fputcsv(
			$out,
			bsc_csv_safe_row(
			array(
				$application['date'] ?? '',
				bsc_creators_status_options()[ bsc_creators_normalize_status( (string) ( $application['status'] ?? 'new' ) ) ],
				$application['nombre'] ?? '',
				$application['email'] ?? '',
				$application['instagram'] ?? '',
				$application['tiktok'] ?? '',
				$application['source'] ?? '',
				$application['mensaje'] ?? '',
				$application['notes'] ?? '',
				! empty( $application['consent'] ) ? 'si' : 'no',
				$application['ip_hash'] ?? '',
				$application['retention_days'] ?? '',
			)
			)
		);
	}

	fclose( $out );
	exit;
}

function bsc_render_creators_page(): void {
	if (! bsc_creators_user_can_manage()) {
		wp_die( esc_html__( 'No tienes permisos.', 'bsc-2-0' ) );
	}

	$applications = bsc_creators_get_applications();
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin filter.
	$status_filter  = isset( $_GET['creator_status'] ) ? sanitize_key( wp_unslash( $_GET['creator_status'] ) ) : '';
	$statuses       = bsc_creators_status_options();
	$status_filter  = array_key_exists( $status_filter, $statuses ) ? $status_filter : '';
	$notice_message = '';
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag after redirect.
	if (isset( $_GET['bsc_notice'] )) {
		$notice_message = 'deleted' === sanitize_key( wp_unslash( $_GET['bsc_notice'] ) ) ? 'Solicitud eliminada.' : 'Solicitud actualizada.';
	}
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
	$export_url = wp_nonce_url(
		add_query_arg(
			array(
				'page'       => 'bsc-creators',
				'bsc_export' => 'creators',
			),
			admin_url( 'admin.php' )
		),
		'bsc_creators_export'
	);
	?>
	<div class="wrap bsc-admin-creators">
		<div class="bsc-admin-page-header bsc-admin-page-header--compact">
			<div>
				<span class="bsc-admin-page-header__eyebrow">Comunidad</span>
				<h1>Bubble Creators</h1>
				<p class="bsc-admin-page-header__description">Revisa solicitudes, perfiles sociales, seguimiento y privacidad desde una vista operativa.</p>
			</div>
			<div class="bsc-admin-page-header__actions">
				<a href="<?php echo esc_url( $export_url ); ?>" class="button button-primary">Exportar CSV</a>
			</div>
		</div>

		<?php if ('' !== $notice_message) : ?>
			<div class="bsc-admin-note bsc-admin-note--success">
				<?php echo esc_html( $notice_message ); ?>
			</div>
		<?php endif; ?>

		<form method="get" class="bsc-admin-creators__filters bsc-admin-filter-panel">
			<input type="hidden" name="page" value="bsc-creators">
			<div class="bsc-admin-field">
				<label for="creator_status">Estado</label>
				<select id="creator_status" name="creator_status">
					<option value="">Todos</option>
					<?php foreach ($statuses as $status_key => $status_label) : ?>
						<option value="<?php echo esc_attr( $status_key ); ?>" <?php selected( $status_filter, $status_key ); ?>>
							<?php echo esc_html( $status_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-admin-filter-panel__actions">
				<button type="submit" class="button button-primary">Filtrar</button>
			</div>
		</form>

		<div class="bsc-admin-table-wrap bsc-admin-table-wrap--flush bsc-admin-table-wrap--spacious">
		<table class="wp-list-table widefat fixed striped bsc-admin-creators__table">
			<thead>
				<tr>
					<th>Fecha</th>
					<th>Estado</th>
					<th>Nombre</th>
					<th>Email</th>
					<th>Instagram</th>
					<th>TikTok</th>
					<th>Origen</th>
					<th>Mensaje</th>
					<th>Notas</th>
					<th>Privacidad</th>
					<th>Acciones</th>
				</tr>
			</thead>
			<tbody>
			<?php
			$visible_rows = 0;
			foreach ($applications as $index => $application) :
				$status = bsc_creators_normalize_status( (string) ( $application['status'] ?? 'new' ) );
				$message = (string) ( $application['mensaje'] ?? '' );
				$message_preview = wp_trim_words( $message, 18 );
				$normalized_message = preg_replace( '/\s+/u', ' ', trim( $message ) );
				$normalized_preview = wp_trim_words( $message, 18, '' );
				$message_is_truncated = is_string( $normalized_message ) && $normalized_preview !== $normalized_message;

				if ($status_filter && $status !== $status_filter) {
					continue;
				}

				++$visible_rows;
				$instagram_url = esc_url( $application['instagram'] ?? '' );
				$tiktok_url    = esc_url( $application['tiktok'] ?? '' );
				?>
				<tr>
					<td><?php echo esc_html( $application['date'] ?? '' ); ?></td>
					<td><?php echo esc_html( $statuses[ $status ] ); ?></td>
					<td><?php echo esc_html( $application['nombre'] ?? '' ); ?></td>
					<td><a href="mailto:<?php echo esc_attr( $application['email'] ?? '' ); ?>"><?php echo esc_html( $application['email'] ?? '' ); ?></a></td>
					<td>
						<?php if ($instagram_url) : ?>
							<a href="<?php echo esc_url( $instagram_url ); ?>" target="_blank" rel="noopener noreferrer">Instagram</a>
						<?php else : ?>
							<span class="bsc-admin-creators__link-empty">No registrado</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ($tiktok_url) : ?>
							<a href="<?php echo esc_url( $tiktok_url ); ?>" target="_blank" rel="noopener noreferrer">TikTok</a>
						<?php else : ?>
							<span class="bsc-admin-creators__link-empty">No registrado</span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( $application['source'] ?? 'bubble-creators-form' ); ?></td>
					<td class="bsc-admin-creators__message">
						<?php if ( $message_is_truncated ) : ?>
							<details class="bsc-admin-creators__message-details">
								<summary>
									<span class="bsc-admin-creators__message-preview"><?php echo esc_html( $message_preview ); ?></span>
									<span class="bsc-admin-creators__message-expand">Ver mensaje completo</span>
									<span class="bsc-admin-creators__message-collapse">Ocultar mensaje</span>
								</summary>
								<div class="bsc-admin-creators__message-full"><?php echo esc_html( $message ); ?></div>
							</details>
						<?php else : ?>
							<?php echo esc_html( $message ); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( wp_trim_words( (string) ( $application['notes'] ?? '' ), 14 ) ); ?></td>
					<td>
						<?php
						$retention_days = absint( $application['retention_days'] ?? 0 );
						echo esc_html( $retention_days > 0 ? 'Retencion: ' . $retention_days . ' dias' : 'Sin retencion definida' );
						?>
					</td>
					<td>
						<form method="post" class="bsc-admin-creators__status-form">
							<?php wp_nonce_field( 'bsc_creators_action', 'bsc_creators_nonce' ); ?>
							<input type="hidden" name="bsc_data_revision" value="<?php echo esc_attr( bsc_form_data_revision( 'bsc_creator_applications' ) ); ?>">
							<input type="hidden" name="bsc_creator_action" value="update_status">
							<input type="hidden" name="application_id" value="<?php echo esc_attr( $index ); ?>">
							<select name="application_status">
								<?php foreach ($statuses as $status_key => $status_label) : ?>
									<option value="<?php echo esc_attr( $status_key ); ?>" <?php selected( $status, $status_key ); ?>>
										<?php echo esc_html( $status_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<textarea name="application_notes" rows="2" placeholder="Notas internas"><?php echo esc_textarea( $application['notes'] ?? '' ); ?></textarea>
							<button type="submit" class="button button-small">Guardar</button>
						</form>
						<form method="post" class="bsc-admin-creators__delete-form">
							<?php wp_nonce_field( 'bsc_creators_action', 'bsc_creators_nonce' ); ?>
							<input type="hidden" name="bsc_data_revision" value="<?php echo esc_attr( bsc_form_data_revision( 'bsc_creator_applications' ) ); ?>">
							<input type="hidden" name="bsc_creator_action" value="delete_application">
							<input type="hidden" name="application_id" value="<?php echo esc_attr( $index ); ?>">
							<button type="submit" class="button button-small bsc-admin-button-danger" onclick="return confirm('Eliminar esta solicitud y sus datos personales?');">Eliminar datos</button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if (0 === $visible_rows) : ?>
				<tr><td colspan="11" class="bsc-admin-empty-state"><?php echo esc_html( $status_filter ? 'No hay solicitudes con este estado.' : 'No hay solicitudes de creators todavia.' ); ?></td></tr>
			<?php endif; ?>
			</tbody>
		</table>
		</div>
	</div>
	<?php
}

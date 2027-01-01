<?php
defined( 'ABSPATH' ) || exit;

function bsc_workshops_admin_url( int $id = 0 ): string {
	return add_query_arg( 'page', 'bsc-talleres', $id ? add_query_arg( 'taller', $id, admin_url( 'admin.php' ) ) : admin_url( 'admin.php' ) );
}

add_action( 'admin_enqueue_scripts', static function ( string $hook ) {
	if ( ! str_ends_with( $hook, '_page_bsc-talleres' ) ) {
		return;
	}
	bsc_enqueue_admin_ui_assets();
	$base = get_template_directory_uri() . '/plugins/talleres/';
	wp_enqueue_style( 'bsc-workshops-admin', $base . 'admin.css', array( 'bsc-admin-ui' ), bsc_get_asset_version( 'plugins/talleres/admin.css' ) );
	$dependencies = array();
	if ( current_user_can( 'upload_files' ) ) {
		wp_enqueue_media();
		$dependencies[] = 'media-editor';
	}
	wp_enqueue_script( 'bsc-workshops-admin', $base . 'admin.js', $dependencies, bsc_get_asset_version( 'plugins/talleres/admin.js' ), true );
	if ( current_user_can( 'upload_files' ) ) {
		wp_localize_script( 'bsc-workshops-admin', 'bscWorkshopsAdmin', array(
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'posterNonce' => wp_create_nonce( 'bsc_workshops_video_poster' ),
		) );
	}
} );

function bsc_workshops_admin_guard(): void {
	if ( ! bsc_current_user_has_bsc_page_access( 'bsc-talleres' ) ) {
		wp_die( 'No tienes acceso a Talleres.', '', array( 'response' => 403 ) );
	}
}

function bsc_workshops_admin_slot_fields( string $key, array $slot ): void {
	$when = $slot['start'] ? wp_date( 'Y-m-d\TH:i', $slot['start'], wp_timezone() ) : '';
	$prefix = 'slots[' . $key . ']';
	?>
	<div class="bsc-workshops-admin__slot" data-workshop-slot>
		<label class="bsc-workshops-admin__slot-label">Horario visible <input name="<?php echo esc_attr( $prefix . '[label]' ); ?>" type="text" maxlength="120" value="<?php echo esc_attr( $slot['label'] ); ?>" placeholder="Sáb 24 - 10:00 a. m." required></label>
		<label>Cupos <input name="<?php echo esc_attr( $prefix . '[capacity]' ); ?>" type="number" min="0" max="999" value="<?php echo esc_attr( $slot['capacity'] ); ?>" required></label>
		<label>Fecha real (recordatorio) <input name="<?php echo esc_attr( $prefix . '[start]' ); ?>" type="datetime-local" value="<?php echo esc_attr( $when ); ?>"></label>
		<div class="bsc-workshops-admin__slot-meta">
			<label class="bsc-workshops-admin__check"><input type="checkbox" name="<?php echo esc_attr( $prefix . '[open]' ); ?>" value="1" <?php checked( $slot['open'] ); ?>> Abierto a reservas</label>
			<?php if ( isset( $slot['used'] ) ) : ?>
				<span class="bsc-admin-badge <?php echo $slot['used'] ? 'bsc-admin-badge--locked' : 'bsc-admin-badge--muted'; ?>"><?php echo esc_html( sprintf( '%d ocupados · %d disponibles', $slot['used'], bsc_workshops_available( $slot, $slot['used'] ) ) ); ?></span>
			<?php endif; ?>
			<button type="button" class="button-link-delete" data-remove-workshop-slot>Quitar horario</button>
		</div>
	</div>
	<?php
}

function bsc_workshops_admin_video_item( int $video ): void {
	$poster = get_the_post_thumbnail_url( $video, 'medium' );
	?>
	<li class="bsc-workshops-admin__video" data-video-id="<?php echo esc_attr( $video ); ?>" draggable="true">
		<div class="bsc-workshops-admin__video-media">
			<video src="<?php echo esc_url( wp_get_attachment_url( $video ) ); ?>"<?php if ( $poster ) : ?> poster="<?php echo esc_url( $poster ); ?>"<?php endif; ?> preload="metadata" controls muted playsinline></video>
			<span class="bsc-workshops-admin__video-position" data-video-position></span>
		</div>
		<label class="bsc-workshops-admin__video-title">
			<span>Título en la página</span>
			<input type="text" name="video_titles[<?php echo esc_attr( $video ); ?>]" value="<?php echo esc_attr( $video ? get_post_field( 'post_title', $video, 'raw' ) : '' ); ?>" maxlength="120" placeholder="Ej.: Así son nuestros talleres" data-video-title>
		</label>
		<span class="bsc-workshops-admin__video-poster" data-video-poster-status aria-live="polite"></span>
		<div class="bsc-workshops-admin__video-actions">
			<button type="button" class="button button-small" data-move-video="-1" aria-label="Mover antes" title="Mover antes">&larr;</button>
			<button type="button" class="button button-small" data-move-video="1" aria-label="Mover después" title="Mover después">&rarr;</button>
			<button type="button" class="button-link-delete" data-remove-video>Quitar</button>
		</div>
	</li>
	<?php
}

function bsc_workshops_render_admin(): void {
	bsc_workshops_admin_guard();
	$id = absint( $_GET['taller'] ?? 0 );
	$post = bsc_workshops_get( $id );
	$settings = bsc_workshops_settings( $id );
	$counts = $post ? bsc_workshops_counts( $id ) : array();
	$list = bsc_workshops_posts( array( 'draft', 'publish' ) );
	$notices = array(
		'saved' => 'Taller guardado.',
		'gallery_saved' => 'Videos del carrusel guardados.',
		'hero_saved' => 'Imagen del encabezado guardada.',
		'updated' => 'Inscripción actualizada.',
		'queued' => 'Correo añadido a la cola.',
		'invalid' => 'Revisa el título, precio, horarios y cupos. Las fechas reales deben ser válidas.',
		'needs_price' => 'Ingresa un precio mayor a cero para publicar horarios con cupos.',
		'capacity' => 'La capacidad no puede quedar por debajo de los cupos ocupados.',
		'slot_history' => 'Este horario tiene inscripciones. Puedes cerrarlo para conservar su historial.',
		'changed' => 'El taller cambió mientras lo editabas. Revisa la versión actual y vuelve a guardar.',
		'closed' => 'La acción requiere un taller publicado o un horario vigente.',
		'no_availability' => 'Abre un horario con cupos antes de avisar a la lista.',
		'failed' => 'No se pudo completar la operación. Inténtalo nuevamente.',
	);
	$notice = sanitize_key( wp_unslash( $_GET['notice'] ?? '' ) );
	?>
	<div class="wrap bsc-workshops-admin">
		<header class="bsc-admin-page-header">
			<div>
				<span class="bsc-admin-page-header__eyebrow">BSC · Experiencias</span>
				<h1>Talleres</h1>
				<p class="bsc-admin-page-header__description">Publica la agenda, gestiona cupos e inscripciones y cuida cómo se ve la página pública.</p>
			</div>
			<div class="bsc-admin-page-header__actions">
				<a class="button" href="<?php echo esc_url( bsc_workshops_public_url() ); ?>" target="_blank" rel="noopener">Ver página pública</a>
				<a class="button button-primary" href="<?php echo esc_url( bsc_workshops_admin_url() . '#taller-editor' ); ?>">+ Nuevo taller</a>
			</div>
		</header>
		<?php if ( isset( $notices[ $notice ] ) ) : ?>
			<div class="notice is-dismissible <?php echo in_array( $notice, array( 'saved', 'gallery_saved', 'hero_saved', 'updated', 'queued' ), true ) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $notices[ $notice ] ); ?></p></div>
		<?php endif; ?>
		<nav class="bsc-workshops-admin__nav" aria-label="Secciones de Talleres">
			<a href="#taller-editor"><?php echo $post ? 'Editar taller' : 'Crear taller'; ?></a>
			<?php if ( $post ) : ?><a href="#taller-inscripciones">Inscripciones</a><?php endif; ?>
			<?php if ( current_user_can( 'upload_files' ) ) : ?>
				<a href="#taller-hero">Imagen del encabezado</a>
				<a href="#taller-videos">Videos del carrusel</a>
			<?php endif; ?>
		</nav>

		<div class="bsc-workshops-admin__layout">
			<aside class="bsc-admin-panel bsc-workshops-admin__agenda" aria-labelledby="taller-agenda-title">
				<div class="bsc-admin-panel__header">
					<div>
						<h2 class="bsc-admin-panel__title" id="taller-agenda-title">Agenda</h2>
						<p class="bsc-admin-panel__description"><?php echo esc_html( sprintf( 1 === count( $list ) ? '%d taller' : '%d talleres', count( $list ) ) ); ?></p>
					</div>
				</div>
				<?php if ( ! $list ) : ?>
					<p class="bsc-workshops-admin__empty">Aún no hay talleres. Crea el primero con el formulario.</p>
				<?php else : ?>
					<ul class="bsc-workshops-admin__list">
						<?php foreach ( $list as $item ) : ?>
							<li>
								<a href="<?php echo esc_url( bsc_workshops_admin_url( $item->ID ) . '#taller-editor' ); ?>"<?php if ( $item->ID === $id ) { echo ' aria-current="page"'; } ?>>
									<strong><?php echo esc_html( $item->post_title ); ?></strong>
									<span class="bsc-workshops-admin__badges">
										<span class="bsc-admin-badge <?php echo 'publish' === $item->post_status ? 'bsc-admin-badge--success' : 'bsc-admin-badge--muted'; ?>"><?php echo 'publish' === $item->post_status ? 'Publicado' : 'Borrador'; ?></span>
										<?php if ( bsc_workshops_is_demo( $item->ID ) ) : ?><span class="bsc-admin-badge bsc-admin-badge--warning">Demo local</span><?php endif; ?>
									</span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<a class="button bsc-workshops-admin__new" href="<?php echo esc_url( bsc_workshops_admin_url() . '#taller-editor' ); ?>">+ Nuevo taller</a>
			</aside>

			<section class="bsc-admin-panel bsc-workshops-admin__editor-panel" id="taller-editor" aria-labelledby="taller-editor-title">
				<div class="bsc-admin-panel__header">
					<div>
						<h2 class="bsc-admin-panel__title" id="taller-editor-title"><?php echo $post ? esc_html( 'Editar · ' . $post->post_title ) : 'Crear taller'; ?></h2>
						<p class="bsc-admin-panel__description"><?php echo $post ? 'Los cambios se publican al guardar.' : 'Completa los datos y guarda como borrador o publícalo.'; ?></p>
					</div>
					<?php if ( $post ) : ?><a class="button" href="#taller-inscripciones">Ver inscripciones</a><?php endif; ?>
				</div>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="bsc-workshops-admin__editor">
					<input type="hidden" name="action" value="bsc_workshop_save">
					<input type="hidden" name="workshop" value="<?php echo esc_attr( $post ? $id : 0 ); ?>">
					<input type="hidden" name="revision" value="<?php echo esc_attr( $post ? bsc_workshops_revision( $post, $settings ) : '' ); ?>">
					<?php wp_nonce_field( 'bsc_workshop_save' ); ?>

					<div class="bsc-workshops-admin__group">
						<h3>Información</h3>
						<label>Nombre del taller <input name="title" value="<?php echo esc_attr( $post->post_title ?? '' ); ?>" maxlength="160" required placeholder="K-Beauty &amp; Matcha"></label>
						<label>Descripción <textarea name="description" rows="3" maxlength="1600"><?php echo esc_textarea( $post->post_excerpt ?? '' ); ?></textarea></label>
						<label>Lugar e indicaciones para el correo <textarea name="venue" rows="2" maxlength="500"><?php echo esc_textarea( $settings['venue'] ); ?></textarea></label>
					</div>

					<div class="bsc-workshops-admin__group bsc-workshops-admin__group--split">
						<div>
							<h3>Precio y estado</h3>
							<div class="bsc-workshops-admin__fields">
								<label>Precio por persona (COP) <input name="price" type="number" min="0" max="4000000" step="1" value="<?php echo esc_attr( $settings['price'] ); ?>" required></label>
								<label>Estado <select name="visibility"><option value="draft">Borrador</option><option value="publish" <?php selected( $post->post_status ?? '', 'publish' ); ?>>Publicado</option></select></label>
								<?php $costs = bsc_workshops_costs( $post ? $id : 0 ); ?>
								<label>Costo del kit por persona (COP) <input name="kit_cost" type="number" min="0" max="4000000" step="1" value="<?php echo esc_attr( $costs['kit_cost'] ); ?>"></label>
								<label>Costo fijo por fecha (COP) <input name="fixed_cost" type="number" min="0" max="40000000" step="1" value="<?php echo esc_attr( $costs['fixed_cost'] ); ?>"></label>
							</div>
							<p class="description">Los costos solo alimentan el informe de plazas y contribución; no cambian el precio.</p>
						</div>
						<div>
							<h3>Foto del taller</h3>
							<div class="bsc-workshops-admin__media">
								<input type="hidden" name="image" value="<?php echo esc_attr( $settings['image'] ); ?>">
								<?php if ( current_user_can( 'upload_files' ) ) : ?>
									<div class="bsc-workshops-admin__media-thumb" data-workshop-image><?php echo wp_get_attachment_image( $settings['image'], 'thumbnail' ); ?></div>
									<button type="button" class="button" data-choose-workshop-image>Elegir foto</button>
									<button type="button" class="button-link-delete" data-clear-workshop-image>Quitar foto</button>
								<?php else : ?>
									<p class="description">Necesitas permiso para subir archivos.</p>
								<?php endif; ?>
							</div>
						</div>
					</div>

					<div class="bsc-workshops-admin__group">
						<div class="bsc-workshops-admin__group-head">
							<h3>Horarios y cupos</h3>
							<button type="button" class="button" data-add-workshop-slot>+ Añadir horario</button>
						</div>
						<p class="description">Escribe el horario tal como debe verse en la agenda. Con fecha real, el cupo cierra al empezar el taller y el correo sale unas 24 horas antes. Zona horaria: <?php echo esc_html( wp_timezone_string() ); ?>.</p>
						<div class="bsc-workshops-admin__slots" data-workshop-slots>
							<?php foreach ( $settings['slots'] as $key => $slot ) : ?>
								<?php bsc_workshops_admin_slot_fields( $key, $slot + array( 'used' => $counts[ $key ] ?? 0 ) ); ?>
							<?php endforeach; ?>
						</div>
						<template data-workshop-slot-template><?php bsc_workshops_admin_slot_fields( '__new__', array( 'label' => '', 'capacity' => 1, 'start' => 0, 'open' => true ) ); ?></template>
					</div>

					<div class="bsc-admin-sticky-submit bsc-workshops-admin__submit">
						<button class="button button-primary button-large" type="submit">Guardar taller</button>
					</div>
				</form>
			</section>
		</div>

		<?php if ( $post ) { bsc_workshops_render_bookings( $post, $settings ); } ?>

		<?php if ( current_user_can( 'upload_files' ) ) : ?>
			<div class="bsc-workshops-admin__section-head">
				<h2>Página pública</h2>
				<p>Lo que ven los clientes en /talleres. Cada bloque se guarda por separado.</p>
			</div>
			<div class="bsc-workshops-admin__public">
				<?php
				$hero         = bsc_workshops_hero_id();
				$default_hero = get_template_directory_uri() . '/images/talleres/portada-escritorio-1040w.webp';
				?>
				<section class="bsc-admin-panel bsc-workshops-admin__hero" id="taller-hero" aria-labelledby="taller-hero-title">
					<div class="bsc-admin-panel__header">
						<div>
							<h2 class="bsc-admin-panel__title" id="taller-hero-title">Imagen del encabezado</h2>
							<p class="bsc-admin-panel__description">Foto horizontal de al menos 1920 px de ancho.</p>
						</div>
					</div>
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-workshop-hero>
						<input type="hidden" name="action" value="bsc_workshop_save_hero">
						<input type="hidden" name="workshop" value="<?php echo esc_attr( $id ); ?>">
						<input type="hidden" name="hero_image" value="<?php echo esc_attr( $hero ?: '' ); ?>">
						<?php wp_nonce_field( 'bsc_workshop_save_hero' ); ?>
						<div class="bsc-workshops-admin__hero-preview" data-hero-preview data-default-src="<?php echo esc_url( $default_hero ); ?>">
							<img src="<?php echo esc_url( $hero ? wp_get_attachment_image_url( $hero, 'large' ) : $default_hero ); ?>" alt="">
						</div>
						<p class="bsc-workshops-admin__hero-status" data-hero-status><?php echo $hero ? esc_html( 'Imagen personalizada: ' . get_the_title( $hero ) ) : 'Imagen original del tema.'; ?></p>
						<p class="description">La vista previa recorta la imagen igual que la página: franja horizontal, centrada a lo ancho y un poco por debajo del centro a lo alto.</p>
						<div class="bsc-workshops-admin__actions">
							<button class="button button-primary" type="submit">Guardar imagen</button>
							<button type="button" class="button" data-choose-hero-image>Cambiar imagen</button>
							<button type="button" class="button-link-delete" data-reset-hero-image<?php if ( ! $hero ) { echo ' hidden'; } ?>>Volver a la original</button>
							<span class="bsc-workshops-admin__dirty" data-dirty hidden>Cambios sin guardar</span>
						</div>
					</form>
				</section>

				<section class="bsc-admin-panel bsc-workshops-admin__gallery" id="taller-videos" aria-labelledby="taller-videos-title">
					<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-workshop-gallery>
						<div class="bsc-admin-panel__header">
							<div>
								<h2 class="bsc-admin-panel__title" id="taller-videos-title">Videos del carrusel</h2>
								<p class="bsc-admin-panel__description">Se muestran en este orden. Arrastra las tarjetas o usa las flechas; el título aparece debajo de cada video.</p>
							</div>
							<button type="button" class="button" data-choose-workshop-videos>+ Añadir o cambiar videos</button>
						</div>
						<input type="hidden" name="action" value="bsc_workshop_save_gallery">
						<input type="hidden" name="workshop" value="<?php echo esc_attr( $id ); ?>">
						<?php wp_nonce_field( 'bsc_workshop_save_gallery' ); ?>
						<?php $videos = bsc_workshops_gallery_ids(); ?>
						<input type="hidden" name="video_ids" value="<?php echo esc_attr( implode( ',', $videos ) ); ?>">
						<p class="bsc-workshops-admin__empty" data-videos-empty<?php if ( $videos ) { echo ' hidden'; } ?>>No hay videos elegidos. Mientras tanto la página muestra tres fotos de ejemplo.</p>
						<ol class="bsc-workshops-admin__videos" data-workshop-videos>
							<?php foreach ( $videos as $video ) { bsc_workshops_admin_video_item( $video ); } ?>
						</ol>
						<template data-workshop-video-template><?php bsc_workshops_admin_video_item( 0 ); ?></template>
						<div class="bsc-workshops-admin__actions">
							<button class="button button-primary" type="submit">Guardar videos</button>
							<button type="button" class="button-link-delete" data-clear-workshop-videos>Quitar todos</button>
							<span class="bsc-workshops-admin__dirty" data-dirty hidden>Cambios sin guardar</span>
						</div>
					</form>
				</section>
			</div>
		<?php endif; ?>
	</div>
	<?php
}

function bsc_workshops_revision( WP_Post $post, array $settings ): string {
	return hash( 'sha256', wp_json_encode( array( $post->post_title, $post->post_excerpt, $post->post_status, $settings ) ) );
}

function bsc_workshops_admin_redirect( int $id, string $notice, string $section = 'taller-editor' ): void {
	wp_safe_redirect( add_query_arg( 'notice', $notice, bsc_workshops_admin_url( $id ) ) . '#' . $section, 303 );
	exit;
}

add_action( 'admin_post_bsc_workshop_save_hero', 'bsc_workshops_admin_save_hero' );
function bsc_workshops_admin_save_hero(): void {
	bsc_workshops_admin_guard();
	check_admin_referer( 'bsc_workshop_save_hero' );
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_die( 'No tienes permiso para cambiar imágenes.', '', array( 'response' => 403 ) );
	}
	$image = absint( bsc_workshops_input( 'hero_image' ) );
	$workshop = absint( bsc_workshops_input( 'workshop' ) );
	if ( $image && ! wp_attachment_is_image( $image ) ) {
		bsc_workshops_admin_redirect( $workshop, 'failed', 'taller-hero' );
	}
	if ( $image ) {
		update_option( 'bsc_workshops_hero', $image, false );
	} else {
		delete_option( 'bsc_workshops_hero' );
	}
	bsc_workshops_admin_redirect( $workshop, $image === bsc_workshops_hero_id() ? 'hero_saved' : 'failed', 'taller-hero' );
}

add_action( 'admin_post_bsc_workshop_save_gallery', 'bsc_workshops_admin_save_gallery' );
function bsc_workshops_admin_save_gallery(): void {
	bsc_workshops_admin_guard();
	check_admin_referer( 'bsc_workshop_save_gallery' );
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_die( 'No tienes permiso para administrar videos.', '', array( 'response' => 403 ) );
	}
	$videos = bsc_workshops_video_ids( explode( ',', bsc_workshops_input( 'video_ids' ) ) );
	$saved  = update_option( 'bsc_workshops_gallery', $videos, false ) || $videos === get_option( 'bsc_workshops_gallery' );
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each title is sanitized below.
	$titles = isset( $_POST['video_titles'] ) && is_array( $_POST['video_titles'] ) ? wp_unslash( $_POST['video_titles'] ) : array();
	foreach ( $videos as $video ) {
		if ( ! isset( $titles[ $video ] ) || ! is_string( $titles[ $video ] ) || ! current_user_can( 'edit_post', $video ) ) {
			continue;
		}
		$title = sanitize_text_field( $titles[ $video ] );
		if ( '' !== $title && get_post_field( 'post_title', $video, 'raw' ) !== $title ) {
			$saved = ! is_wp_error( wp_update_post( array( 'ID' => $video, 'post_title' => $title ), true ) ) && $saved;
		}
	}
	bsc_workshops_admin_redirect( absint( bsc_workshops_input( 'workshop' ) ), $saved ? 'gallery_saved' : 'failed', 'taller-videos' );
}

add_action( 'wp_ajax_bsc_workshops_video_poster', 'bsc_workshops_admin_video_poster' );
/**
 * Stores a frame captured in the browser as the video's poster (its featured image).
 */
function bsc_workshops_admin_video_poster(): void {
	check_ajax_referer( 'bsc_workshops_video_poster' );
	$video = absint( bsc_workshops_input( 'video_id' ) );
	if ( ! bsc_current_user_has_bsc_page_access( 'bsc-talleres' ) || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $video ) ) {
		wp_send_json_error( array( 'message' => 'Sin permiso.' ), 403 );
	}
	if ( ! bsc_workshops_video_ids( array( $video ) ) ) {
		wp_send_json_error( array( 'message' => 'Video no válido.' ), 400 );
	}
	$existing = get_the_post_thumbnail_url( $video, 'medium' );
	if ( $existing ) {
		wp_send_json_success( array( 'url' => $existing ) );
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below and by media_handle_upload().
	if ( empty( $_FILES['poster']['tmp_name'] ) || ! empty( $_FILES['poster']['error'] ) || (int) $_FILES['poster']['size'] > 5 * MB_IN_BYTES ) {
		wp_send_json_error( array( 'message' => 'Imagen no válida.' ), 400 );
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$_FILES['poster']['name'] = sanitize_file_name( pathinfo( (string) get_attached_file( $video ), PATHINFO_FILENAME ) . '-poster.jpg' );
	$_FILES['poster']['type'] = 'image/jpeg';
	$poster = media_handle_upload(
		'poster',
		$video,
		array( 'post_title' => get_the_title( $video ) . ' (portada)' ),
		array( 'test_form' => false, 'mimes' => array( 'jpg|jpeg|jpe' => 'image/jpeg' ) )
	);
	if ( is_wp_error( $poster ) ) {
		wp_send_json_error( array( 'message' => $poster->get_error_message() ), 400 );
	}
	if ( ! wp_attachment_is_image( $poster ) || ! set_post_thumbnail( $video, $poster ) ) {
		wp_delete_attachment( $poster, true );
		wp_send_json_error( array( 'message' => 'No se pudo enlazar la portada.' ), 500 );
	}
	wp_send_json_success( array( 'url' => (string) get_the_post_thumbnail_url( $video, 'medium' ) ) );
}

add_action( 'admin_post_bsc_workshop_save', 'bsc_workshops_admin_save' );
function bsc_workshops_admin_save(): void {
	bsc_workshops_admin_guard();
	check_admin_referer( 'bsc_workshop_save' );
	$id          = absint( bsc_workshops_input( 'workshop' ) );
	$title       = sanitize_text_field( bsc_workshops_input( 'title' ) );
	$description = sanitize_textarea_field( bsc_workshops_input( 'description' ) );
	$venue       = sanitize_textarea_field( bsc_workshops_input( 'venue' ) );
	$price       = filter_var( bsc_workshops_input( 'price' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 4000000 ) ) );
	$visibility  = 'publish' === bsc_workshops_input( 'visibility' ) ? 'publish' : 'draft';
	$image       = absint( bsc_workshops_input( 'image' ) );
	$raw_slots   = isset( $_POST['slots'] ) && is_array( $_POST['slots'] ) ? wp_unslash( $_POST['slots'] ) : array();
	$costs       = array(
		'kit_cost'   => filter_var( '' === bsc_workshops_input( 'kit_cost' ) ? '0' : bsc_workshops_input( 'kit_cost' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 4000000 ) ) ),
		'fixed_cost' => filter_var( '' === bsc_workshops_input( 'fixed_cost' ) ? '0' : bsc_workshops_input( 'fixed_cost' ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 40000000 ) ) ),
	);
	if ( in_array( false, $costs, true ) ) {
		bsc_workshops_admin_redirect( $id, 'invalid' );
	}
	if ( '' === $title || mb_strlen( $title ) > 160 || false === $price || mb_strlen( $description ) > 1600 || mb_strlen( $venue ) > 500 || count( $raw_slots ) > 80 ) {
		bsc_workshops_admin_redirect( $id, 'invalid' );
	}
	$slots = array();
	foreach ( $raw_slots as $key => $row ) {
		$label = sanitize_text_field( $row['label'] ?? '' );
		$capacity = filter_var( $row['capacity'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0, 'max_range' => 999 ) ) );
		$when = is_string( $row['start'] ?? null ) ? $row['start'] : '';
		$date = '' !== $when ? DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $when, wp_timezone() ) : false;
		if ( ! wp_is_uuid( $key, 4 ) || '' === $label || mb_strlen( $label ) > 120 || false === $capacity
			|| ( '' !== $when && ( ! $date || $date->format( 'Y-m-d\TH:i' ) !== $when || $date->getTimestamp() <= 0 ) ) ) {
			bsc_workshops_admin_redirect( $id, 'invalid' );
		}
		$open = '1' === ( $row['open'] ?? '' );
		if ( 'publish' === $visibility && $open && $capacity > 0 && 0 === $price ) {
			bsc_workshops_admin_redirect( $id, 'needs_price' );
		}
		$slots[ $key ] = array( 'label' => $label, 'capacity' => $capacity, 'start' => $date ? $date->getTimestamp() : 0, 'open' => $open );
	}
	$image = wp_attachment_is_image( $image ) ? $image : 0;
	$result = BSC_DB_Lock::run( 'workshop:' . $id, static function () use ( $id, $title, $description, $visibility, $price, $venue, $image, $slots, $costs ) {
		global $wpdb;
		$table = bsc_workshops_table();
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$old = bsc_workshops_get( $id );
		$before = $old ? bsc_workshops_settings( $id ) : array( 'slots' => array() );
		if ( ! current_user_can( 'upload_files' ) ) {
			$image = $before['image'] ?? 0;
		}
		if ( $id && ( ! $old || ! hash_equals( bsc_workshops_revision( $old, $before ), bsc_workshops_input( 'revision' ) ) ) ) {
			return 'changed';
		}
		foreach ( bsc_workshops_counts( $id ) as $key => $used ) {
			if ( ! isset( $slots[ $key ] ) || $used > $slots[ $key ]['capacity'] ) {
				return 'capacity';
			}
		}
		$removed = array_diff_key( $before['slots'], $slots );
		foreach ( $removed as $key => $slot ) {
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE workshop_id = %d AND slot_key = %s LIMIT 1", $id, $key ) ) ) {
				return 'slot_history';
			}
		}
		return BSC_DB_Lock::transaction( static function () use ( $wpdb, $table, $id, $title, $description, $visibility, $price, $venue, $image, $slots, $before, $old, $costs ) {
			$saved = wp_insert_post( wp_slash( array( 'ID' => $id, 'post_type' => 'bsc_workshop', 'post_status' => $visibility, 'post_title' => $title, 'post_excerpt' => $description ) ), true );
			if ( is_wp_error( $saved ) || ! $saved ) {
				return new WP_Error( 'workshop_write_failed' );
			}
			$settings = compact( 'price', 'venue', 'image', 'slots' );
			if ( $settings !== $before && false === update_post_meta( $saved, '_bsc_workshop_settings', wp_slash( $settings ) ) ) {
				clean_post_cache( $saved );
				return new WP_Error( 'workshop_write_failed' );
			}
			if ( bsc_workshops_costs( (int) $saved ) !== $costs && false === update_post_meta( $saved, '_bsc_workshop_costs', $costs ) ) {
				clean_post_cache( $saved );
				return new WP_Error( 'workshop_write_failed' );
			}
			if ( 'publish' === $visibility ) {
				foreach ( $slots as $key => $slot ) {
					$previous = $before['slots'][ $key ] ?? null;
					if ( $previous && ( $previous['start'] !== $slot['start'] || $previous['label'] !== $slot['label'] || $before['venue'] !== $venue || $old->post_status !== $visibility ) ) {
						$confirmed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET mail_due = %d, confirmation_sent = 0, reminder_for = 0 WHERE workshop_id = %d AND slot_key = %s AND status = 'confirmed'", time(), $saved, $key ) );
						$pending = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET mail_due = %d, receipt_sent = 0 WHERE workshop_id = %d AND slot_key = %s AND status = 'pending' AND order_id = 0", time(), $saved, $key ) );
						if ( false === $confirmed || false === $pending ) {
							clean_post_cache( $saved );
							return new WP_Error( 'workshop_write_failed' );
						}
					}
				}
				if ( ! bsc_workshops_queue_waiting( $saved, $settings ) ) {
					clean_post_cache( $saved );
					return new WP_Error( 'workshop_write_failed' );
				}
			}
			return (int) $saved;
		} );
	} );
	if ( is_int( $result ) ) {
		bsc_workshops_kick_mail();
		bsc_workshops_availability_changed( 'workshop_saved' );
		bsc_workshops_admin_redirect( $result, 'saved' );
	}
	bsc_workshops_admin_redirect( $id, is_string( $result ) ? $result : 'failed' );
}

function bsc_workshops_render_bookings( WP_Post $post, array $settings ): void {
	global $wpdb;
	$table = bsc_workshops_table();
	$id = $post->ID;
	$page = max( 1, absint( $_GET['inscripciones'] ?? 1 ) );
	$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE workshop_id = %d", $id ) );
	$pages = max( 1, (int) ceil( $total / 30 ) );
	$page = min( $page, $pages );
	$bookings = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE workshop_id = %d ORDER BY created_at DESC, id DESC LIMIT 30 OFFSET %d", $id, ( $page - 1 ) * 30 ) );
	$states = array( 'pending' => 'Pendiente de pago', 'confirmed' => 'Confirmada', 'waiting' => 'Lista de aviso', 'cancelled' => 'Cancelada' );
	$demo = bsc_workshops_is_demo( $id );
	?>
	<section class="bsc-admin-panel bsc-workshops-admin__bookings" id="taller-inscripciones">
		<div class="bsc-admin-panel__header">
			<div>
				<h2 class="bsc-admin-panel__title">Inscripciones · <?php echo esc_html( $post->post_title ); ?></h2>
				<p class="bsc-admin-panel__description"><?php echo esc_html( sprintf( 1 === $total ? '%d inscripción' : '%d inscripciones', $total ) ); ?></p>
			</div>
		</div>
		<?php if ( ! $total ) : ?>
			<p class="bsc-workshops-admin__empty">Aún no hay inscripciones para este taller.</p>
		<?php else : ?>
			<div class="bsc-admin-table-wrap">
				<table class="widefat striped">
					<thead><tr><th scope="col">Persona</th><th scope="col">Horario</th><th scope="col">Cupos y total</th><th scope="col">Estado y correo</th><th scope="col">Acciones</th></tr></thead>
					<tbody>
					<?php foreach ( $bookings as $row ) : ?>
						<?php $order = $row->order_id && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row->order_id ) : false; ?>
						<tr>
							<td><strong><?php echo esc_html( $row->name ); ?></strong>
								<?php if ( $row->email ) : ?><br><a href="mailto:<?php echo esc_attr( $row->email ); ?>"><?php echo esc_html( $row->email ); ?></a><?php endif; ?>
							</td>
							<td><?php echo esc_html( $settings['slots'][ $row->slot_key ]['label'] ?? '—' ); ?></td>
							<td><?php echo $row->seats ? esc_html( $row->seats . ' · ' . bsc_workshops_price( (int) $row->amount ) ) : '—'; ?></td>
							<td>
								<strong><?php echo esc_html( $states[ $row->status ] ?? $row->status ); ?></strong>
								<?php if ( $order ) : ?><br><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><?php echo esc_html( 'Pedido #' . $order->get_order_number() ); ?></a><?php endif; ?>
								<?php if ( $row->mail_due ) : ?><br><small><?php echo esc_html( 'Correo en cola · ' . wp_date( 'd/m/Y H:i', (int) $row->mail_due ) ); ?></small><?php endif; ?>
								<?php if ( $row->receipt_sent || $row->confirmation_sent ) : ?><br><small><?php echo $row->confirmation_sent ? ( $demo ? 'Confirmación simulada' : 'Confirmación enviada' ) : ( $demo ? 'Solicitud simulada' : 'Solicitud enviada' ); ?></small><?php endif; ?>
								<?php if ( $row->reminder_sent ) : ?><br><small><?php echo esc_html( ( $demo ? 'Recordatorio simulado · ' : 'Recordatorio enviado · ' ) . wp_date( 'd/m/Y H:i', (int) $row->reminder_sent ) ); ?></small><?php endif; ?>
								<?php if ( $row->notice_sent ) : ?><br><small><?php echo $demo ? 'Aviso simulado' : 'Aviso enviado'; ?></small><?php endif; ?>
							</td>
							<td>
								<?php if ( 'cancelled' !== $row->status && ( ! $row->order_id || ( 'confirmed' === $row->status && $row->email ) ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bsc-workshops-admin__actions">
										<input type="hidden" name="action" value="bsc_workshop_booking">
										<input type="hidden" name="workshop" value="<?php echo esc_attr( $id ); ?>">
										<input type="hidden" name="booking" value="<?php echo esc_attr( $row->id ); ?>">
										<?php wp_nonce_field( 'bsc_workshop_booking_' . $row->id ); ?>
										<?php if ( 'pending' === $row->status ) : ?><button class="button button-primary" name="change" value="confirm">Confirmar pago</button><?php endif; ?>
										<?php if ( 'confirmed' === $row->status && $row->email ) : ?><button class="button" name="change" value="remind">Enviar recordatorio</button><?php endif; ?>
										<?php if ( 'waiting' === $row->status && $row->email && ! $row->notice_sent ) : ?><button class="button" name="change" value="notify">Avisar disponibilidad</button><?php endif; ?>
										<?php if ( ! $row->order_id ) : ?><button class="button-link-delete" name="change" value="cancel" data-cancel-workshop-booking><?php echo 'waiting' === $row->status ? 'Quitar de la lista' : 'Cancelar reserva'; ?></button><?php endif; ?>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php if ( $pages > 1 ) : ?>
				<nav aria-label="Páginas de inscripciones"><?php echo wp_kses_post( paginate_links( array(
					'base'         => bsc_workshops_admin_url( $id ) . '&inscripciones=%#%',
					'format'       => '',
					'current'      => $page,
					'total'        => $pages,
					'add_fragment' => '#taller-inscripciones',
				) ) ); ?></nav>
			<?php endif; ?>
		<?php endif; ?>
	</section>
	<?php
}

add_action( 'admin_post_bsc_workshop_booking', 'bsc_workshops_admin_booking' );
function bsc_workshops_admin_booking(): void {
	$id = absint( bsc_workshops_input( 'workshop' ) );
	$booking = absint( bsc_workshops_input( 'booking' ) );
	$action = bsc_workshops_input( 'change' );
	bsc_workshops_admin_guard();
	check_admin_referer( 'bsc_workshop_booking_' . $booking );
	$result = BSC_DB_Lock::run( 'workshop:' . $id, static function () use ( $id, $booking, $action ) {
		global $wpdb;
		$table = bsc_workshops_table();
		wp_cache_delete( $id, 'posts' );
		wp_cache_delete( $id, 'post_meta' );
		$post = bsc_workshops_get( $id );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND workshop_id = %d", $booking, $id ) );
		if ( ! $row || ! $post || 'cancelled' === $row->status ) {
			return 'closed';
		}
		if ( $row->order_id && 'remind' !== $action ) {
			return 'closed';
		}
		$settings = bsc_workshops_settings( $id );
		$slot = $settings['slots'][ $row->slot_key ] ?? null;
		$now = time();
		$changes = array();
		$notice = 'updated';
		if ( 'cancel' === $action ) {
			$changes = array( 'status' => 'cancelled', 'notice_sent' => 0, 'mail_due' => $slot && $row->email ? $now : 0, 'force_reminder' => 0 );
		} elseif ( 'publish' !== $post->post_status ) {
			return 'closed';
		} elseif ( 'notify' === $action && 'waiting' === $row->status && $row->email && ! $row->notice_sent ) {
			if ( ! bsc_workshops_open_slots( $settings, bsc_workshops_counts( $id ) ) ) {
				return 'no_availability';
			}
			$changes = array( 'mail_due' => $now );
			$notice = 'queued';
		} elseif ( ! $slot || ( $slot['start'] && $slot['start'] <= $now ) ) {
			return 'closed';
		} elseif ( 'confirm' === $action && 'pending' === $row->status ) {
			$changes = array( 'status' => 'confirmed', 'mail_due' => $row->email ? $now : 0 );
		} elseif ( 'remind' === $action && 'confirmed' === $row->status && $row->email ) {
			$changes = array( 'force_reminder' => 1, 'mail_due' => $now );
			$notice = 'queued';
		}
		if ( ! $changes ) {
			return 'closed';
		}
		return BSC_DB_Lock::transaction( static function () use ( $wpdb, $table, $booking, $changes, $post, $id, $settings, $slot, $action, $notice ) {
			if ( false === $wpdb->update( $table, $changes, array( 'id' => $booking ) ) ) {
				return new WP_Error( 'workshop_write_failed' );
			}
			if ( 'cancel' === $action && $slot && 'publish' === $post->post_status && ! bsc_workshops_queue_waiting( $id, $settings ) ) {
				return new WP_Error( 'workshop_write_failed' );
			}
			return $notice;
		} );
	} );
	if ( in_array( $result, array( 'updated', 'queued' ), true ) ) {
		bsc_workshops_kick_mail();
		bsc_workshops_availability_changed( 'booking_changed' );
	}
	bsc_workshops_admin_redirect( $id, is_string( $result ) ? $result : 'failed', 'taller-inscripciones' );
}

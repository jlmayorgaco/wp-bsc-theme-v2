<?php
/**
 * Ofertas con inicio y fin programados (diapositivas del home y cupones de campaña).
 *
 * Las fechas se guardan como marcas de tiempo UTC y se capturan en hora de Bogotá.
 * El fin (_bsc_offer_ends_at) es la única fecha de vencimiento de una diapositiva y se respeta
 * siempre: una promoción vencida nunca se renderiza, aunque el interruptor esté apagado.
 * El inicio programado, el calendario, los eventos de purga y el inicio de cupones sí dependen
 * del interruptor bsc_offer_schedule_enabled. La caché pública del home se acorta para que una
 * página no sobreviva al próximo límite y el navegador oculta las vencidas mientras tanto.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

const BSC_OFFER_STARTS_META     = '_bsc_offer_starts_at';
const BSC_OFFER_ENDS_META       = '_bsc_offer_ends_at';
const BSC_OFFER_LINK_META       = '_bsc_offer_campaign_url';
const BSC_OFFER_BOUNDARY_EVENT  = 'bsc_offer_boundary';
const BSC_OFFER_COUPON_NOT_YET  = 79001;

/** Interruptor general: apagado por defecto hasta la aprobación de la dueña (BSC → Configuración). */
function bsc_offer_schedule_enabled(): bool {
	return (bool) get_option( 'bsc_offer_schedule_enabled', 0 );
}

function bsc_offer_timezone(): DateTimeZone {
	return new DateTimeZone( 'America/Bogota' );
}

/** Convierte "Y-m-d\TH:i" (hora de Bogotá) a marca UTC; 0 si está vacío o es inválido. */
function bsc_offer_parse_local( string $value ): int {
	$value = trim( $value );
	if ( '' === $value ) {
		return 0;
	}
	$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, bsc_offer_timezone() );
	$errors = DateTimeImmutable::getLastErrors();
	if ( ! $date || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) ) {
		return 0;
	}
	return $date->getTimestamp();
}

function bsc_offer_format_local( int $timestamp ): string {
	if ( $timestamp <= 0 ) {
		return '';
	}
	return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( bsc_offer_timezone() )->format( 'Y-m-d\TH:i' );
}

/** Una oferta sin fechas está siempre activa; inicio inclusivo, fin exclusivo. */
function bsc_offer_is_active( int $starts_at, int $ends_at, ?int $now = null ): bool {
	$now = $now ?? time();
	return ( $starts_at <= 0 || $starts_at <= $now ) && ( $ends_at <= 0 || $ends_at > $now );
}

function bsc_offer_post_window( int $post_id ): array {
	return array(
		(int) get_post_meta( $post_id, BSC_OFFER_STARTS_META, true ),
		(int) get_post_meta( $post_id, BSC_OFFER_ENDS_META, true ),
	);
}

/** Cláusula meta_query que deja pasar solo las diapositivas dentro de su ventana (o sin vencer, sin inicio). */
function bsc_offer_meta_query( ?int $now = null, bool $with_start = true ): array {
	$now   = $now ?? time();
	$query = array(
		'relation'            => 'AND',
		'bsc_offer_start'     => array(
			'relation' => 'OR',
			array( 'key' => BSC_OFFER_STARTS_META, 'compare' => 'NOT EXISTS' ),
			array( 'key' => BSC_OFFER_STARTS_META, 'value' => '', 'compare' => '=' ),
			array( 'key' => BSC_OFFER_STARTS_META, 'value' => 0, 'type' => 'NUMERIC', 'compare' => '<=' ),
			array( 'key' => BSC_OFFER_STARTS_META, 'value' => $now, 'type' => 'NUMERIC', 'compare' => '<=' ),
		),
		'bsc_offer_end'       => array(
			'relation' => 'OR',
			array( 'key' => BSC_OFFER_ENDS_META, 'compare' => 'NOT EXISTS' ),
			array( 'key' => BSC_OFFER_ENDS_META, 'value' => '', 'compare' => '=' ),
			array( 'key' => BSC_OFFER_ENDS_META, 'value' => 0, 'type' => 'NUMERIC', 'compare' => '<=' ),
			array( 'key' => BSC_OFFER_ENDS_META, 'value' => $now, 'type' => 'NUMERIC', 'compare' => '>' ),
		),
	);
	if ( ! $with_start ) {
		unset( $query['bsc_offer_start'] );
	}
	return $query;
}

/**
 * Agrega la ventana a los argumentos de WP_Query de las diapositivas.
 * El fin se aplica siempre (regla de seguridad); el inicio solo con el interruptor encendido.
 */
function bsc_offer_filter_slides_args( array $args ): array {
	$window   = bsc_offer_meta_query( null, bsc_offer_schedule_enabled() );
	$existing = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
	$args['meta_query']    = $existing ? array( 'relation' => 'AND', $existing, $window ) : $window;
	$args['cache_results'] = false; // La consulta cambia con el reloj.
	return $args;
}

/** Próximo límite de cualquier diapositiva publicada después de $now (0 si no hay): fin siempre, inicio con el interruptor. */
function bsc_offer_next_boundary( ?int $now = null ): int {
	global $wpdb;
	$now  = $now ?? time();
	$keys = bsc_offer_schedule_enabled() ? array( BSC_OFFER_STARTS_META, BSC_OFFER_ENDS_META ) : array( BSC_OFFER_ENDS_META );
	$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
	$rows = $wpdb->get_col( $wpdb->prepare(
		"SELECT MIN(CAST(m.meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} m
		 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
		 WHERE p.post_type = 'home_slide' AND p.post_status = 'publish'
		   AND m.meta_key IN ({$in}) AND CAST(m.meta_value AS UNSIGNED) > %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
		array_merge( $keys, array( $now ) )
	) );
	return (int) ( $rows[0] ?? 0 );
}

/**
 * Segundos que el home puede vivir en la caché pública sin sobrevivir al próximo límite.
 * Única implementación del tope de s-maxage: la usa bsc_frontend_page_cache_headers().
 */
function bsc_offer_cache_ttl( int $default, ?int $now = null ): int {
	$now  = $now ?? time();
	$next = bsc_offer_next_boundary( $now );
	return $next > $now ? max( 1, min( $default, $next - $now ) ) : $default;
}

/** Programa un evento en cada límite futuro de la diapositiva y retira los anteriores. */
function bsc_offer_schedule_events( int $post_id ): void {
	wp_clear_scheduled_hook( BSC_OFFER_BOUNDARY_EVENT, array( $post_id ) );
	if ( ! bsc_offer_schedule_enabled() ) {
		return;
	}
	[ $starts, $ends ] = bsc_offer_post_window( $post_id );
	foreach ( array_unique( array_filter( array( $starts, $ends ) ) ) as $timestamp ) {
		if ( $timestamp > time() ) {
			wp_schedule_single_event( $timestamp + 1, BSC_OFFER_BOUNDARY_EVENT, array( $post_id ) );
		}
	}
}

/** En cada límite, avisa a la caché de página para que se purgue. */
function bsc_offer_run_boundary( int $post_id = 0 ): void {
	if ( ! bsc_offer_schedule_enabled() ) {
		return;
	}
	update_option( 'bsc_offer_schedule_version', time(), false );
	do_action( 'bsc_purge_page_cache', 'offer_schedule', $post_id );
	if ( function_exists( 'wp_cache_flush_group' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'post-queries' );
	}
}
add_action( BSC_OFFER_BOUNDARY_EVENT, 'bsc_offer_run_boundary' );

/* ---------- Sugerencias del calendario ---------- */

function bsc_offer_calendar(): array {
	static $calendar = null;
	if ( null === $calendar ) {
		$calendar = (array) apply_filters( 'bsc_offer_calendar', (array) require get_template_directory() . '/inc/offer-calendar.php' );
	}
	return $calendar;
}

function bsc_offer_event_date( array $event, int $year ): ?DateTimeImmutable {
	$timezone = bsc_offer_timezone();
	$month    = (int) ( $event['month'] ?? 0 );
	if ( $month < 1 || $month > 12 ) {
		return null;
	}
	if ( 'fixed' === ( $event['rule'] ?? '' ) ) {
		$day = (int) ( $event['day'] ?? 0 );
		return checkdate( $month, $day, $year ) ? new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $day ), $timezone ) : null;
	}
	if ( 'nth_dow' === ( $event['rule'] ?? '' ) ) {
		$names = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );
		$dow   = (int) ( $event['dow'] ?? -1 );
		$nth   = (int) ( $event['nth'] ?? 0 );
		if ( ! isset( $names[ $dow ] ) || 0 === $nth || $nth > 5 || $nth < -1 ) {
			return null;
		}
		$ordinals = array( 1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', 5 => 'fifth', -1 => 'last' );
		$first    = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), $timezone );
		$date     = $first->modify( $ordinals[ $nth ] . ' ' . $names[ $dow ] . ' of this month' );
		return $date && (int) $date->format( 'n' ) === $month ? $date : null;
	}
	return null;
}

/** Próximas ocurrencias (sin vencer) de cada campaña, ordenadas por fecha. */
function bsc_offer_suggestions( ?int $now = null ): array {
	$now         = $now ?? time();
	$this_year   = (int) wp_date( 'Y', $now, bsc_offer_timezone() );
	$suggestions = array();
	foreach ( bsc_offer_calendar() as $key => $event ) {
		foreach ( array( $this_year, $this_year + 1 ) as $year ) {
			$date = is_array( $event ) ? bsc_offer_event_date( $event, $year ) : null;
			if ( ! $date ) {
				continue;
			}
			$starts = $date->modify( '-' . max( 0, (int) ( $event['lead_days'] ?? 0 ) ) . ' days' )->setTime( 0, 0 );
			$ends   = $date->modify( '+' . max( 0, (int) ( $event['trail_days'] ?? 0 ) ) . ' days' )->setTime( 23, 59 );
			if ( $ends->getTimestamp() <= $now ) {
				continue;
			}
			$suggestions[] = array(
				'key'    => sanitize_key( (string) $key ) . '_' . $year,
				'label'  => (string) ( $event['label'] ?? $key ),
				'date'   => $date->format( 'Y-m-d' ),
				'starts' => $starts->format( 'Y-m-d\TH:i' ),
				'ends'   => $ends->format( 'Y-m-d\TH:i' ),
			);
			break;
		}
	}
	usort( $suggestions, static fn( $a, $b ) => strcmp( $a['starts'], $b['starts'] ) );
	return $suggestions;
}

function bsc_offer_render_suggestions(): void {
	$suggestions = bsc_offer_suggestions();
	if ( ! $suggestions ) {
		return;
	}
	echo '<p><label for="bsc_offer_suggestion"><strong>' . esc_html__( 'Sugerencia del calendario', 'bsc-2-0' ) . '</strong></label><br><select id="bsc_offer_suggestion" data-bsc-offer-suggestion><option value="">' . esc_html__( 'Elegir una fecha comercial…', 'bsc-2-0' ) . '</option>';
	foreach ( $suggestions as $suggestion ) {
		printf(
			'<option value="%1$s" data-starts="%2$s" data-ends="%3$s">%4$s · %5$s</option>',
			esc_attr( $suggestion['key'] ),
			esc_attr( $suggestion['starts'] ),
			esc_attr( $suggestion['ends'] ),
			esc_html( $suggestion['label'] ),
			esc_html( $suggestion['date'] )
		);
	}
	echo '</select><span class="description"> ' . esc_html__( 'Solo rellena las fechas; puedes ajustarlas antes de guardar.', 'bsc-2-0' ) . '</span></p>';
}

/* ---------- Admin: diapositivas ---------- */

/** El fin de la promoción siempre se puede editar; el inicio programado solo con el interruptor encendido. */
function bsc_offer_add_slide_box(): void {
	$title = bsc_offer_schedule_enabled() ? __( 'Programación (hora de Bogotá)', 'bsc-2-0' ) : __( 'Vigencia (hora de Bogotá)', 'bsc-2-0' );
	add_meta_box( 'bsc_offer_schedule', $title, 'bsc_offer_render_slide_box', 'home_slide', 'side', 'default' );
}
add_action( 'add_meta_boxes_home_slide', 'bsc_offer_add_slide_box' );

function bsc_offer_render_window_fields( int $starts, int $ends, bool $with_end = true, bool $with_start = true ): void {
	wp_nonce_field( 'bsc_offer_schedule_save', 'bsc_offer_nonce' );
	if ( $with_start ) {
		bsc_offer_render_suggestions();
		printf(
			'<p><label for="bsc_offer_starts_at"><strong>%1$s</strong></label><br><input type="datetime-local" id="bsc_offer_starts_at" name="bsc_offer_starts_at" value="%2$s"></p>',
			esc_html__( 'Empieza', 'bsc-2-0' ),
			esc_attr( bsc_offer_format_local( $starts ) )
		);
	}
	if ( $with_end ) {
		printf(
			'<p><label for="bsc_offer_ends_at"><strong>%1$s</strong></label><br><input type="datetime-local" id="bsc_offer_ends_at" name="bsc_offer_ends_at" value="%2$s"></p>',
			esc_html__( 'Termina', 'bsc-2-0' ),
			esc_attr( bsc_offer_format_local( $ends ) )
		);
	}
	echo '<p class="description">' . ( $with_start
		? esc_html__( 'Déjalas vacías para que no tenga límite. Fuera de la ventana se oculta sola.', 'bsc-2-0' )
		: esc_html__( 'Opcional. Pasada esta fecha la diapositiva sale sola de la portada.', 'bsc-2-0' ) ) . '</p>';
}

function bsc_offer_render_slide_box( WP_Post $post ): void {
	[ $starts, $ends ] = bsc_offer_post_window( $post->ID );
	bsc_offer_render_window_fields( $starts, $ends, true, bsc_offer_schedule_enabled() );
	bsc_offer_render_campaign_link( $post->ID );
}

/** Pick an existing acquisition link for sharing. Internal navigation must not replace the original UTM. */
function bsc_offer_render_campaign_link( int $post_id ): void {
	if ( ! bsc_offer_schedule_enabled() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$current = (string) get_post_meta( $post_id, BSC_OFFER_LINK_META, true );
	$links   = bsc_campaign_links();
	?>
	<p>
		<label for="bsc_offer_campaign"><strong>Enlace de campaña para compartir</strong></label><br>
		<select id="bsc_offer_campaign" name="bsc_offer_campaign" class="widefat">
			<option value="">Sin enlace</option>
			<?php foreach ( $links as $link ) : ?>
				<option value="<?php echo esc_attr( $link['url'] ); ?>" <?php selected( $current, $link['url'] ); ?>>
					<?php echo esc_html( implode( ' · ', array_filter( array( $link['campaign'], $link['source'], $link['content'] ?? '', $link['destination'] ) ) ) ); ?>
				</option>
			<?php endforeach; ?>
			<?php if ( '' !== $current && ! in_array( $current, array_column( $links, 'url' ), true ) ) : ?>
				<option value="<?php echo esc_attr( $current ); ?>" selected>Enlace anterior fuera de la lista</option>
			<?php endif; ?>
		</select>
		<input class="widefat" readonly id="bsc_offer_url" aria-label="URL de campaña" value="<?php echo esc_attr( $current ); ?>" <?php echo '' === $current ? 'hidden' : ''; ?>>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=bsc-campaign-links' ) ); ?>" target="_blank" rel="noopener">Crear un enlace medido en otra pestaña</a>
	</p>
	<?php
}

/** Called only after checking the schedule nonce and edit_post capability. */
function bsc_offer_save_campaign_link( int $post_id ): void {
	if ( ! bsc_offer_schedule_enabled() || ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['bsc_offer_campaign'] ) || ! is_string( $_POST['bsc_offer_campaign'] ) ) {
		return;
	}
	$url = wp_unslash( $_POST['bsc_offer_campaign'] );
	if ( '' === $url ) {
		delete_post_meta( $post_id, BSC_OFFER_LINK_META );
	} elseif ( in_array( $url, array_column( bsc_campaign_links(), 'url' ), true ) ) {
		update_post_meta( $post_id, BSC_OFFER_LINK_META, esc_url_raw( $url ) );
	}
}

/** Lee y valida los campos publicados; devuelve null si el nonce no es válido. */
function bsc_offer_read_posted_window( bool $with_end = true, ?int $kept_starts = null ): ?array {
	if ( ! isset( $_POST['bsc_offer_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bsc_offer_nonce'] ) ), 'bsc_offer_schedule_save' ) ) {
		return null;
	}
	// Con el interruptor apagado el inicio no se publica: se conserva el guardado y solo cuenta para validar el fin.
	$starts = null !== $kept_starts ? $kept_starts : bsc_offer_parse_local( sanitize_text_field( wp_unslash( $_POST['bsc_offer_starts_at'] ?? '' ) ) );
	$ends   = $with_end ? bsc_offer_parse_local( sanitize_text_field( wp_unslash( $_POST['bsc_offer_ends_at'] ?? '' ) ) ) : 0;
	if ( $starts > 0 && $ends > 0 && $ends <= $starts ) {
		$ends = 0; // Un fin anterior al inicio nunca debe esconder la oferta para siempre.
	}
	return array( $starts, $ends );
}

function bsc_offer_save_slide( int $post_id ): void {
	if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	$scheduling = bsc_offer_schedule_enabled();
	$window     = bsc_offer_read_posted_window( true, $scheduling ? null : bsc_offer_post_window( $post_id )[0] );
	if ( null === $window ) {
		return;
	}
	$fields = $scheduling ? array( BSC_OFFER_STARTS_META => $window[0], BSC_OFFER_ENDS_META => $window[1] ) : array( BSC_OFFER_ENDS_META => $window[1] );
	foreach ( $fields as $key => $value ) {
		if ( $value > 0 ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}
	bsc_offer_save_campaign_link( $post_id );
	bsc_offer_schedule_events( $post_id );
}
add_action( 'save_post_home_slide', 'bsc_offer_save_slide', 20 );
add_action( 'before_delete_post', static function ( $post_id ): void {
	wp_clear_scheduled_hook( BSC_OFFER_BOUNDARY_EVENT, array( (int) $post_id ) );
} );

/* ---------- Cupones de campaña ---------- */

function bsc_offer_render_coupon_field(): void {
	if ( ! bsc_offer_schedule_enabled() ) {
		return;
	}
	global $post;
	$coupon = $post ? new WC_Coupon( $post->ID ) : null;
	$starts = $coupon ? (int) $coupon->get_meta( BSC_OFFER_STARTS_META ) : 0;
	echo '<div class="options_group">';
	bsc_offer_render_window_fields( $starts, 0, false );
	if ( $post ) {
		bsc_offer_render_campaign_link( $post->ID );
	}
	echo '</div>';
}
add_action( 'woocommerce_coupon_options', 'bsc_offer_render_coupon_field' );

function bsc_offer_save_coupon( int $post_id, $coupon ): void {
	if ( ! bsc_offer_schedule_enabled() ) {
		return;
	}
	$window = bsc_offer_read_posted_window( false );
	if ( null === $window || ! current_user_can( 'edit_post', $post_id ) || ! $coupon instanceof WC_Coupon ) {
		return;
	}
	if ( $window[0] > 0 ) {
		$coupon->update_meta_data( BSC_OFFER_STARTS_META, $window[0] );
	} else {
		$coupon->delete_meta_data( BSC_OFFER_STARTS_META );
	}
	$coupon->save_meta_data();
	bsc_offer_save_campaign_link( $post_id );
}
add_action( 'woocommerce_coupon_options_save', 'bsc_offer_save_coupon', 10, 2 );

function bsc_offer_coupon_error_code(): int {
	return BSC_OFFER_COUPON_NOT_YET;
}

function bsc_offer_coupon_start_message( WC_Coupon $coupon ): string {
	$starts = (int) $coupon->get_meta( BSC_OFFER_STARTS_META );
	$when   = $starts > 0 ? wp_date( 'j \d\e F \a \l\a\s g:i a', $starts, bsc_offer_timezone() ) : '';
	return $when
		? sprintf( 'Este cupón aún no está disponible. Empieza el %s.', $when )
		: 'Este cupón aún no está disponible.';
}

function bsc_offer_validate_coupon( $valid, $coupon ) {
	if ( ! bsc_offer_schedule_enabled() || ! $coupon instanceof WC_Coupon ) {
		return $valid;
	}
	$starts = (int) $coupon->get_meta( BSC_OFFER_STARTS_META );
	if ( $starts > 0 && $starts > time() ) {
		throw new Exception( esc_html( bsc_offer_coupon_start_message( $coupon ) ), BSC_OFFER_COUPON_NOT_YET ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
	return $valid;
}
add_filter( 'woocommerce_coupon_is_valid', 'bsc_offer_validate_coupon', 10, 2 );

/** Al encender el interruptor se programan las diapositivas existentes; al apagarlo se retiran los eventos. */
function bsc_offer_switch_changed( $old_value, $value ): void {
	$ids = get_posts( array( 'post_type' => 'home_slide', 'post_status' => 'publish', 'posts_per_page' => 50, 'fields' => 'ids', 'no_found_rows' => true ) );
	foreach ( $ids as $post_id ) {
		bsc_offer_schedule_events( (int) $post_id ); // Limpia siempre; reprograma solo si está encendido.
	}
}
add_action( 'update_option_bsc_offer_schedule_enabled', 'bsc_offer_switch_changed', 10, 2 );
add_action( 'add_option_bsc_offer_schedule_enabled', static function ( $option, $value ): void {
	bsc_offer_switch_changed( 0, $value );
}, 10, 2 );

/* ---------- Admin: script de sugerencias ---------- */

function bsc_offer_admin_assets( string $hook_suffix ): void {
	if ( ! bsc_offer_schedule_enabled() ) {
		return;
	}
	if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || ! in_array( $screen->post_type, array( 'home_slide', 'shop_coupon' ), true ) ) {
		return;
	}
	$path = get_template_directory() . '/js/admin/bsc-offer-schedule.js';
	wp_enqueue_script( 'bsc-offer-schedule-admin', get_template_directory_uri() . '/js/admin/bsc-offer-schedule.js', array(), (string) filemtime( $path ), true );
}
add_action( 'admin_enqueue_scripts', 'bsc_offer_admin_assets' );

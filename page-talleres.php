<?php
/**
 * Template Name: Talleres coreanos
 */
defined( 'ABSPATH' ) || exit;

$assets = get_template_directory_uri() . '/images/talleres/';
$workshops = bsc_workshops_posts( array( 'publish' ) );
$agenda = array();
$next = null;
$now = time();
$months = array( 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre' );
foreach ( $workshops as $workshop ) {
	$settings = bsc_workshops_settings( $workshop->ID );
	$counts = bsc_workshops_counts( $workshop->ID );
	$state = bsc_workshops_agenda_state( $settings, $counts, $now );
	$settings['slots'] = $state['slots'];
	$open = $state['open'];
	$first_date = $state['next'];
	if ( $first_date && ( ! $next || $first_date < $next['start'] ) ) {
		$next = array( 'title' => $workshop->post_title, 'start' => $first_date );
	}
	$month = $first_date ? $months[ (int) wp_date( 'n', $first_date, wp_timezone() ) - 1 ] : '';
	$agenda[] = compact( 'workshop', 'settings', 'counts', 'open', 'month' ) + array(
		'status' => $state['status'],
		'priority' => $open ? ( $first_date ?: PHP_INT_MAX - 1 ) : PHP_INT_MAX,
	);
}
usort( $agenda, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
$can_book = ! empty( $agenda[0]['open'] );
$agenda_cta = $can_book ? '¡ Quierooo asistir !' : ( $agenda ? 'Avísame de nuevas fechas' : 'Consultar próximas fechas' );
$status = isset( $_GET['taller_resultado'] ) && is_string( $_GET['taller_resultado'] ) ? sanitize_key( wp_unslash( $_GET['taller_resultado'] ) ) : '';
$message = bsc_workshops_message( $status );
$privacy_url = get_privacy_policy_url();
$benefits = array(
	'smile'   => '<strong>Taller coreano</strong> presencial en Bogotá',
	'heart'   => '<strong>Estudio privado</strong> cerca al parque de la 93',
	'spark'   => '<strong>Experiencia coreana</strong> de 2 horas y media',
	'rainbow' => '<strong>Incluye:</strong> taller presencial de skincare coreano, guía kbeauty, bebida coreana, bandana de skincare, bolsita con stickers de Bubbles, sheet mask, pasaporte de sellos (¡el 6.º taller es gratis!) y 20% de descuento en productos coreanos ese día!',
	'person'  => '¡Si vienes con una amiga o amigo,<br><strong>10% de descuento para cada uno!</strong>',
);
$icons = array(
	'smile'   => 'M16 3a13 13 0 1 0 0 26 13 13 0 0 0 0-26ZM11 13h.1m9.9 0h.1M12 18a4 4 0 0 0 8 0',
	'heart'   => 'M16 27C13 24 3 17 3 11a6.5 6.5 0 0 1 13-1 6.5 6.5 0 0 1 13 1c0 6-10 13-13 16Z',
	'spark'   => 'M16 2c1 9 5 13 14 14-9 1-13 5-14 14C15 21 11 17 2 16 11 15 15 11 16 2Z',
	'rainbow' => 'M4 19a12 12 0 0 1 24 0m-21 0a9 9 0 0 1 18 0m-15 0a6 6 0 0 1 12 0M2 26a3 3 0 0 1 1-5 4 4 0 0 1 7 0 3 3 0 0 1 1 5H2Zm19 0a3 3 0 0 1 1-5 4 4 0 0 1 7 0 3 3 0 0 1 1 5h-9Z',
	'person'  => 'M16 4a7 7 0 1 1 0 14 7 7 0 0 1 0-14ZM5 29c0-6 5-11 11-11s11 5 11 11',
);
$questions = array(
	'¿Necesito llevar algo al taller coreano?' => 'Nada, nosotras te damos todoooo skincare, dispositivos coreanos, tips, trucos y más! Solo ven sin maquillaje.',
	'¿Puedo ir sin saber nada de skincare?' => 'Sí. Te acompañamos paso a paso para que puedas repetir la rutina en casa.',
	'¿Dónde queda exactamente?' => 'Los talleres son presenciales en Bogotá, cerca al Parque de la 93. Compartimos los detalles del lugar con la reserva confirmada.',
	'¿Puedo cambiar mi fecha?' => bsc_workshops_seat_policy(),
);

get_header();
?>
<main class="bsc bsc-workshops" id="talleres">
	<section class="bsc-workshops__hero" aria-labelledby="talleres-title">
		<?php
		$hero_alt = 'Mesa del taller Bubbles con espejos, toallas y accesorios de skincare';
		$hero_id  = bsc_workshops_hero_id();
		$hero_preview = $hero_id ? wp_get_attachment_image_src( $hero_id, 'medium' ) : false;
		$hero_img = $hero_id ? wp_get_attachment_image( $hero_id, 'full', false, array(
			'alt'           => trim( (string) get_post_meta( $hero_id, '_wp_attachment_image_alt', true ) ) ?: $hero_alt,
			'sizes'         => '100vw',
			'fetchpriority' => 'high',
			'loading'       => 'eager',
			'decoding'      => 'async',
			'data-workshop-preview' => ! empty( $hero_preview[3] ) ? $hero_preview[0] : '',
		) ) : '';
		?>
		<?php if ( $hero_img ) : ?>
			<?php echo $hero_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-escaped markup. ?>
		<?php else : ?>
			<picture>
				<?php
				// Allow for the extra width cropped by object-fit: cover at each hero height.
				$mobile_sizes = '(max-width: 404px) 461px, (max-width: 692px) 114vw, 790px';
				foreach ( array( 'avif', 'webp' ) as $format ) :
					$mobile_sources = bsc_get_theme_image_srcset_items( 'images/talleres/portada-movil.webp', $format );
					?>
					<source media="(max-width: 760px)" type="image/<?php echo esc_attr( $format ); ?>"
						srcset="<?php echo esc_attr( implode( ', ', $mobile_sources ) ); ?>" sizes="<?php echo esc_attr( $mobile_sizes ); ?>">
				<?php endforeach; ?>
				<source type="image/avif" sizes="104vw"
					srcset="<?php echo esc_attr( implode( ', ', bsc_get_theme_image_srcset_items( 'images/talleres/portada-escritorio.webp', 'avif' ) ) ); ?>">
				<img src="<?php echo esc_url( $assets . 'portada-escritorio-2206w.webp' ); ?>"
					data-workshop-preview="<?php echo esc_url( $assets . 'previa-escritorio.webp' ); ?>"
					data-workshop-preview-mobile="<?php echo esc_url( $assets . 'previa-movil.webp' ); ?>"
					srcset="<?php echo esc_attr( implode( ', ', bsc_get_theme_image_srcset_items( 'images/talleres/portada-escritorio.webp', 'webp' ) ) ); ?>"
					sizes="104vw" alt="<?php echo esc_attr( $hero_alt ); ?>" width="2206" height="713"
					fetchpriority="high" loading="eager" decoding="async">
			</picture>
		<?php endif; ?>
		<a class="hero__button bsc-workshops__button bsc-workshops__hero-cta" data-bsc-intent="<?php echo $can_book ? 'workshop_dates' : 'workshop_notice'; ?>" href="#talleres-agenda"><?php echo esc_html( $agenda_cta ); ?></a>
	</section>

	<section class="bsc-workshops__wrap bsc-workshops__agenda" id="talleres-agenda" aria-labelledby="talleres-title">
		<h1 class="bsc__title" id="talleres-title"><strong>Talleres de skincare coreano</strong> en Bogotá</h1>
		<?php if ( $message ) : ?>
			<p class="bsc-workshops__notice" role="status"><?php echo esc_html( $message ); ?></p>
		<?php endif; ?>
		<?php if ( $next ) : ?>
			<?php $minutes = (int) ceil( ( $next['start'] - $now ) / MINUTE_IN_SECONDS ); ?>
			<div class="bsc-workshops__next" data-start="<?php echo esc_attr( $next['start'] ); ?>">
				<div class="bsc-workshops__next-title"><span>Nuestro próximo taller coreano:</span><strong>¡<?php echo esc_html( $next['title'] ); ?> - en Bogotá!</strong></div>
				<div class="bsc-workshops__countdown" aria-hidden="true">
					<?php foreach ( array( 'días' => intdiv( $minutes, 1440 ), 'hrs' => intdiv( $minutes % 1440, 60 ), 'min' => $minutes % 60 ) as $unit => $value ) : ?>
						<span><b data-workshop-countdown><?php echo esc_html( sprintf( '%02d', $value ) ); ?></b><small><?php echo esc_html( $unit ); ?></small></span>
					<?php endforeach; ?>
				</div>
				<span class="screen-reader-text"><?php echo esc_html( sprintf( '%s de %s a las %s', wp_date( 'j', $next['start'] ), $months[ (int) wp_date( 'n', $next['start'] ) - 1 ], wp_date( 'H:i', $next['start'] ) ) ); ?></span>
			</div>
		<?php endif; ?>
		<div class="bsc-workshops__agenda-layout">
			<aside class="bsc-workshops__benefits" aria-label="Qué incluye el taller">
				<ul>
					<?php foreach ( $benefits as $icon => $copy ) : ?>
						<li><?php if ( 'smile' === $icon ) : ?><img src="<?php echo esc_url( $assets . 'carita.png' ); ?>" width="30" height="30" alt="" aria-hidden="true" loading="lazy" decoding="async"><?php else : ?><svg width="30" height="30" viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="1.35" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo esc_attr( $icons[ $icon ] ); ?>"/></svg><?php endif; ?><span><?php echo wp_kses( $copy, array( 'strong' => array(), 'br' => array() ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</aside>
			<div class="bsc-workshops__cards">
				<?php if ( ! $agenda ) : ?>
					<div class="bsc-workshops__empty">
						<h3>Estamos preparando nuevas fechas</h3>
						<p>Escríbenos para preguntar por el próximo taller o planear una experiencia privada con tu grupo.</p>
						<a class="bsc-workshops__button bsc-workshops__button--outline" href="<?php echo esc_url( bsc_get_whatsapp_url( 'talleres' ) ); ?>">Consultar por WhatsApp</a>
					</div>
				<?php endif; ?>
				<?php foreach ( $agenda as $entry ) : ?>
					<?php get_template_part( 'plugins/talleres/card', null, $entry + compact( 'assets', 'privacy_url' ) ); ?>
				<?php endforeach; ?>
			</div>
		</div>
	</section>

	<div class="bsc-workshops__ribbon">
		<div class="bsc-workshops__ribbon-track">
			<?php for ( $copy_index = 0; $copy_index < 4; $copy_index++ ) : ?>
				<p<?php echo $copy_index ? ' aria-hidden="true"' : ''; ?>>
					<?php foreach ( array( 'Taller coreano privado y personalizado', 'Presencial en Bogotá', 'Descuentos exclusivos', 'Entiende la famosa rutina coreana según tu tipo de piel' ) as $ribbon_item ) : ?>
						<?php echo esc_html( $ribbon_item ); ?> <span aria-hidden="true">///</span>
					<?php endforeach; ?>
				</p>
			<?php endfor; ?>
		</div>
	</div>

	<?php get_template_part( 'plugins/talleres/gallery', null, compact( 'assets' ) ); ?>

	<div class="bsc-workshops__photo-band">
		<img src="<?php echo esc_url( $assets . 'rutina.webp' ); ?>"
			srcset="<?php echo esc_url( $assets . 'rutina-640w.webp' ); ?> 640w, <?php echo esc_url( $assets . 'rutina-960w.webp' ); ?> 960w, <?php echo esc_url( $assets . 'rutina.webp' ); ?> 1320w"
			sizes="100vw" data-workshop-preview="<?php echo esc_url( $assets . 'previa-rutina.webp' ); ?>"
			width="1320" height="1100" alt="" loading="lazy" decoding="async" fetchpriority="low">
		<p class="bsc-workshops__bubble bsc-workshops__bubble--question">¿Cuál es el verdadero <em>secreto</em><br> de los <em>coreanos</em>?</p>
		<p class="bsc-workshops__bubble bsc-workshops__bubble--answer">¡Descúbrelo en nuestros <em>talleres K-Beauty</em>!<br> <em>¡Cada uno es diferente y único!</em></p>
	</div>
	<section class="bsc-workshops__wrap bsc-workshops__help" aria-labelledby="talleres-invitacion">
		<div class="bsc-workshops__faq">
			<h2 class="screen-reader-text">Preguntas frecuentes</h2>
			<?php foreach ( $questions as $question => $answer ) : ?>
				<details<?php if ( array_key_first( $questions ) === $question ) { echo ' open'; } ?>>
					<summary><?php echo esc_html( $question ); ?></summary>
					<p><?php echo esc_html( $answer ); ?></p>
				</details>
			<?php endforeach; ?>
		</div>
		<div class="bsc-workshops__invitation">
			<div class="bsc-workshops__hearts" aria-hidden="true">
				<?php for ( $i = 0; $i < 3; ++$i ) : ?>
					<svg width="30" height="30" viewBox="0 0 32 32" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"><path d="<?php echo esc_attr( $icons['heart'] ); ?>"/></svg>
				<?php endfor; ?>
			</div>
			<h2 id="talleres-invitacion">¿Te animas a vivir la verdadera rutina coreana en tu piel?</h2>
			<ul class="bsc-workshops__perks">
				<li>100% presencial en Bogotá</li>
				<?php if ( $can_book ) : ?><li>Cupos muuuy limitados</li><?php endif; ?>
				<li>20% OFF en K-Beauty</li>
				<li>Taller coreano personalizado y exclusivo</li>
			</ul>
			<a class="bsc-workshops__button bsc-workshops__invitation-cta" href="#talleres-agenda"><?php echo esc_html( $can_book ? '¡ Quiero ir a mi taller coreano!' : $agenda_cta ); ?></a>
			<a class="bsc-workshops__private-link" href="<?php echo esc_url( bsc_get_whatsapp_url( 'talleres' ) ); ?>">¿Quieres un taller privado? Cumpleaños, despedidas, o solo con tu grupo...</a>
		</div>
	</section>
</main>
<?php get_footer(); ?>

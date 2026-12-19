<?php
/**
 * Inicio de Chat BSC: centro de control (ADM01).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Todo el contenido dinámico lo pinta
 * home.js con textContent; aquí solo hay estructura y rótulos fijos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$can_configure = function_exists( 'current_user_can' ) && current_user_can( 'bsc_chat_configure' );
$current       = 'bsc-chat-home';
$nav           = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$destinations  = array(
	'inbox'    => array( 'conversaciones', 'Conversaciones' ),
	'channels' => array( 'ajustes', 'Ajustes' ),
	'assistant' => array( 'asistente', 'Asistente' ),
);
?>
<section class="bsc-chat bsc-home" data-bsc-home data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-mode="<?php echo esc_attr( $mode ); ?>" data-configure="<?php echo $can_configure ? '1' : '0'; ?>" aria-label="Centro de control de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-pill data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<?php $inbox = isset( $nav['conversaciones'] ) ? reset( $nav['conversaciones'] ) : null; ?>
		<?php if ( $inbox ) : ?>
			<a class="bsc-home__queue" data-queue-summary href="<?php echo esc_url( admin_url( 'admin.php?page=' . $inbox['slug'] ) ); ?>">Cola sin datos</a>
		<?php else : ?>
			<span class="bsc-home__queue" data-queue-summary>Cola sin datos</span>
		<?php endif; ?>
		<?php if ( $can_configure ) : ?>
			<button type="button" class="bsc-home__pause" data-pause-open disabled>Pausar bot</button>
		<?php endif; ?>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Centro de control</h2>
		<p class="bsc-home__status" data-status role="status" aria-live="polite">Cargando centro de control…</p>
		<button type="button" data-retry hidden>Reintentar</button>
		<p class="bsc-home__manual" data-manual hidden>La atención pasó a manual mientras haya una falla activa. Las asesoras deben responder desde Conversaciones.</p>
		<div class="bsc-home__grid" data-content hidden>
			<section class="bsc-home__card" aria-labelledby="bsc-home-channels">
				<h3 id="bsc-home-channels">Canales</h3>
				<ul class="bsc-home__channels" data-channels></ul>
				<p data-empty hidden>No hay canales activos.<?php if ( isset( $nav['ajustes'] ) ) : $first = reset( $nav['ajustes'] ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $first['slug'] ) ); ?>">Ir a Ajustes · Canales</a><?php endif; ?></p>
			</section>
			<section class="bsc-home__card" aria-labelledby="bsc-home-attention">
				<h3 id="bsc-home-attention">Atención</h3>
				<dl class="bsc-home__facts">
					<dt>En espera</dt><dd data-waiting>Sin datos</dd>
					<dt>Más antigua</dt><dd data-oldest>Sin datos</dd>
					<dt>Con asesora</dt><dd data-with-agent>Sin datos</dd>
				</dl>
				<p class="bsc-home__fresh" data-fresh>Frescura: sin datos</p>
				<?php if ( $inbox ) : ?>
					<a data-waiting-link href="<?php echo esc_url( admin_url( 'admin.php?page=' . $inbox['slug'] ) ); ?>">Ver en la bandeja</a>
				<?php endif; ?>
			</section>
			<section class="bsc-home__card" aria-labelledby="bsc-home-spend">
				<h3 id="bsc-home-spend">Gasto de IA hoy</h3>
				<p class="bsc-home__spend" data-spend>Sin datos</p>
				<progress class="bsc-home__meter" data-meter max="100" value="0" aria-label="Gasto frente al tope diario" hidden></progress>
			</section>
			<section class="bsc-home__card bsc-home__card--wide" aria-labelledby="bsc-home-alerts">
				<h3 id="bsc-home-alerts">Requiere atención</h3>
				<p data-no-alerts>Nada pendiente.</p>
				<ul class="bsc-home__alerts" data-alerts aria-label="Requiere atención"></ul>
			</section>
		</div>
	</main>
	<?php if ( $can_configure ) : ?>
		<dialog class="bsc-home__dialog" data-dialog aria-labelledby="bsc-home-dialog-title">
			<form method="dialog" data-form>
				<h2 id="bsc-home-dialog-title" data-dialog-title>Pausar bot</h2>
				<p data-dialog-text></p>
				<fieldset data-scope>
					<legend>Alcance</legend>
				</fieldset>
				<p data-dialog-status role="status" aria-live="polite"></p>
				<div class="bsc-home__actions">
					<button type="button" data-cancel>Cancelar</button>
					<button type="submit" class="bsc-home__confirm" data-confirm>Confirmar pausa</button>
				</div>
			</form>
		</dialog>
	<?php endif; ?>
	<?php
	foreach ( $destinations as $name => $destination ) :
		if ( isset( $nav[ $destination[0] ] ) ) :
			$first = reset( $nav[ $destination[0] ] );
			?>
			<a hidden data-target="<?php echo esc_attr( $name ); ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $first['slug'] ) ); ?>"><?php echo esc_html( $destination[1] ); ?></a>
			<?php
		endif;
	endforeach;
	?>
</section>

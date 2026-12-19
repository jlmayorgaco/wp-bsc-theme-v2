<?php
/**
 * Acciones internas extensibles (OPS06).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Cada acción muestra una vista previa y solo se aplica al confirmarla.
 * Todo el contenido dinámico lo pinta extensions.js con textContent; aquí solo hay estructura y rótulos fijos.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-extensions';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
?>
<section class="bsc-chat bsc-home bsc-extensions" data-bsc-extensions data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Acciones internas de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Acciones internas</h2>
		<p class="bsc-extensions__hint">Talleres, rutinas, saldos, alertas y casos de entrega. Cada acción muestra primero una vista previa con el permiso que pide y no se aplica hasta que la confirmes. La confirmación queda ligada a esa vista previa: si algo cambió, se pide una nueva. Una acción sin conexión queda en atención manual.</p>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-extensions__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
			</div>
		</div>
		<div class="bsc-extensions__load" data-load role="status" aria-live="polite">
			<span data-load-text>Cargando las acciones…</span>
			<button type="button" data-load-retry hidden>Reintentar</button>
		</div>
		<div data-main hidden>
			<div class="bsc-home__actions">
				<button type="button" data-refresh>Actualizar</button>
			</div>
			<p class="bsc-extensions__off bsc-home__manual" data-off hidden>La función está apagada. La tienda sigue funcionando igual y no se pierde ningún dato. Lo ya hecho sigue visible abajo para conciliar.</p>
			<p class="bsc-extensions__empty" data-empty hidden>No tienes acciones disponibles con tus permisos.</p>
			<ul class="bsc-extensions__list" data-actions aria-label="Acciones"></ul>
			<section class="bsc-extensions__recent" aria-labelledby="bsc-extensions-recent-title">
				<h3 id="bsc-extensions-recent-title">Últimas acciones</h3>
				<p class="bsc-extensions__empty" data-recent-empty>Todavía no se aplicó ninguna acción.</p>
				<ul data-recent aria-label="Últimas acciones aplicadas"></ul>
			</section>
		</div>
	</main>
</section>

<?php
/**
 * Equipo, horarios y asignación (ADM11).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Todo el contenido dinámico lo pinta team.js con
 * textContent; aquí solo hay estructura y rótulos fijos. Comparte marco, barra y diálogo con el inicio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-team';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$zones   = array(
	'America/Bogota'                 => 'Colombia (Bogotá)',
	'America/Mexico_City'            => 'México (Ciudad de México)',
	'America/Lima'                   => 'Perú (Lima)',
	'America/Guayaquil'              => 'Ecuador (Guayaquil)',
	'America/Panama'                 => 'Panamá',
	'America/Santiago'               => 'Chile (Santiago)',
	'America/Argentina/Buenos_Aires' => 'Argentina (Buenos Aires)',
	'America/New_York'               => 'Este de EE. UU. (Nueva York)',
	'UTC'                            => 'UTC',
);
?>
<section class="bsc-chat bsc-home bsc-team" data-bsc-team data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Equipo de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Equipo</h2>
		<p class="bsc-home__status" data-status role="status" aria-live="polite">Cargando el equipo…</p>
		<button type="button" data-retry hidden>Reintentar</button>
		<div class="bsc-home__grid bsc-team__grid" data-content hidden>
			<section class="bsc-home__card" aria-labelledby="bsc-team-review">
				<h3 id="bsc-team-review">Esperas por revisar</h3>
				<p class="bsc-team__review" data-review>Sin datos</p>
				<p class="bsc-home__manual" data-review-note hidden></p>
			</section>
			<section class="bsc-home__card bsc-team__settings" aria-labelledby="bsc-team-settings">
				<h3 id="bsc-team-settings">Reparto automático</h3>
				<form data-settings-form>
					<label class="bsc-team__check"><input type="checkbox" data-auto> Asignación automática</label>
					<p class="bsc-team__hint">Reparte cada espera a quien está en turno y tiene menos chats. Nunca quita un chat que ya tiene responsable.</p>
					<label class="bsc-team__field">Avisar a supervisión tras (minutos)
						<input type="number" data-wait min="1" max="1440" step="1" inputmode="numeric" required>
					</label>
					<button type="submit" class="bsc-team__primary" data-settings-save>Guardar reparto</button>
					<p class="bsc-team__note" data-settings-status role="status" aria-live="polite"></p>
				</form>
			</section>
			<section class="bsc-home__card bsc-home__card--wide" aria-labelledby="bsc-team-people">
				<h3 id="bsc-team-people">Personas y horarios</h3>
				<p data-empty hidden>No hay personas con permiso para responder chats en este equipo.</p>
				<ul class="bsc-team__members" data-members aria-label="Personas del equipo"></ul>
			</section>
		</div>
	</main>
	<dialog class="bsc-home__dialog bsc-team__dialog" data-dialog aria-labelledby="bsc-team-dialog-title">
		<form method="dialog" data-form>
			<h2 id="bsc-team-dialog-title" data-dialog-title>Horario</h2>
			<label class="bsc-team__check"><input type="checkbox" data-available> Disponible para recibir chats</label>
			<label class="bsc-team__field">Zona horaria
				<select data-timezone>
					<?php foreach ( $zones as $zone => $label ) : ?>
						<option value="<?php echo esc_attr( $zone ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<fieldset class="bsc-team__windows">
				<legend>Tramos de atención</legend>
				<p class="bsc-team__hint" data-no-windows>Sin tramos: no recibirá chats.</p>
				<div data-windows></div>
				<button type="button" data-add>Agregar tramo</button>
			</fieldset>
			<p class="bsc-team__error" data-dialog-error role="alert" hidden></p>
			<div class="bsc-home__actions">
				<button type="button" data-cancel>Cancelar</button>
				<button type="submit" class="bsc-team__primary" data-save>Guardar horario</button>
			</div>
		</form>
	</dialog>
</section>

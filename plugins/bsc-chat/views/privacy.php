<?php
/**
 * Auditoría y privacidad (ADM13).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Todo el contenido dinámico lo pinta privacy.js con textContent; aquí solo
 * hay estructura y rótulos fijos. El bloque de privacidad (revisar, exportar y borrar) solo se dibuja con la capacidad
 * `bsc_chat_privacy`; el servidor la exige igualmente en cada ruta.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current     = 'bsc-chat-privacy';
$nav         = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$privacy_cap = 'bsc_chat_privacy';
$can_privacy = function_exists( 'current_user_can' ) && current_user_can( $privacy_cap );
?>
<section class="bsc-chat bsc-home bsc-privacy" data-bsc-privacy data-privacy="<?php echo $can_privacy ? '1' : '0'; ?>" data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Auditoría y privacidad de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Auditoría y privacidad</h2>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-privacy__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
			</div>
		</div>

		<section class="bsc-privacy__block" aria-labelledby="bsc-privacy-log">
			<h3 id="bsc-privacy-log">Registro de cambios y accesos</h3>
			<p class="bsc-privacy__hint">Solo lectura. Dice quién hizo qué y cuándo. No muestra mensajes, valores de ajustes ni datos de clientas. Las horas son de Colombia.</p>
			<form class="bsc-privacy__filters" data-filters aria-label="Filtros del registro" novalidate>
				<label>Persona (número)
					<input type="text" inputmode="numeric" name="actor" maxlength="10" autocomplete="off" data-filter="actor">
				</label>
				<label>Qué cambió
					<select name="entity" data-filter="entity">
						<option value="">Todo</option>
						<option value="config">Configuración</option>
						<option value="channel">Canales</option>
						<option value="privacy">Privacidad</option>
						<option value="customer_chat">Ficha de clienta</option>
						<option value="thread">Conversaciones</option>
						<option value="message">Mensajes</option>
						<option value="note">Notas</option>
						<option value="cart">Bolsa</option>
						<option value="order">Pedidos</option>
						<option value="delivery">Envíos</option>
					</select>
				</label>
				<label>Acción
					<input type="text" name="action" maxlength="64" autocomplete="off" spellcheck="false" placeholder="por ejemplo, published" data-filter="action">
				</label>
				<label>Desde
					<input type="date" name="from" data-filter="from">
				</label>
				<label>Hasta
					<input type="date" name="to" data-filter="to">
				</label>
				<div class="bsc-home__actions bsc-privacy__filter-actions">
					<button type="button" data-clear>Limpiar</button>
					<button type="submit" class="bsc-privacy__primary" data-search>Buscar</button>
				</div>
			</form>
			<p class="bsc-privacy__filter-note" data-filter-note role="status" aria-live="polite"></p>
			<div class="bsc-privacy__load" data-load role="status" aria-live="polite">
				<span data-load-text>Cargando el registro…</span>
				<button type="button" data-load-retry hidden>Reintentar</button>
			</div>
			<div data-main hidden>
				<p class="bsc-privacy__empty" data-empty hidden>No hay registros con estos filtros.</p>
				<div class="bsc-privacy__scroll" data-table-wrap>
					<table class="bsc-privacy__table" data-log>
						<caption>Registro de cambios y accesos, del más nuevo al más viejo</caption>
						<thead>
							<tr>
								<th scope="col">Cuándo</th>
								<th scope="col">Quién</th>
								<th scope="col">Qué hizo</th>
								<th scope="col">Dónde</th>
								<th scope="col">Referencia</th>
							</tr>
						</thead>
						<tbody data-rows></tbody>
					</table>
				</div>
				<div class="bsc-home__actions bsc-privacy__more">
					<button type="button" data-more hidden>Ver más antiguos</button>
				</div>
			</div>
		</section>

		<?php if ( $can_privacy ) : ?>
			<section class="bsc-privacy__block" aria-labelledby="bsc-privacy-tools" data-privacy-block>
				<h3 id="bsc-privacy-tools">Datos de una clienta</h3>
				<p class="bsc-privacy__hint">Primero revisa qué hay: la revisión cuenta los datos sin mostrarlos. Exportar y borrar quedan en el registro. La exportación se descarga una sola vez, vence a los 15 minutos y nunca se envía por los canales del chat.</p>
				<form class="bsc-privacy__review" data-review novalidate>
					<label>Correo de la clienta
						<input type="email" name="email" maxlength="254" autocomplete="off" spellcheck="false" required data-email aria-describedby="bsc-privacy-email-help">
					</label>
					<button type="submit" class="bsc-privacy__primary" data-review-go>Revisar datos</button>
				</form>
				<p class="bsc-privacy__hint" id="bsc-privacy-email-help">Escribe el correo con el que compró o escribió. La revisión no muestra mensajes.</p>
				<p class="bsc-privacy__result" data-review-status role="status" aria-live="polite"></p>
				<div data-found hidden>
					<h4>Qué hay guardado</h4>
					<ul class="bsc-privacy__counts" data-counts aria-label="Datos encontrados"></ul>
					<div class="bsc-home__actions bsc-privacy__tool-actions">
						<button type="button" data-export>Preparar exportación</button>
						<button type="button" class="bsc-privacy__danger" data-erase-open>Borrar datos…</button>
					</div>
					<div class="bsc-privacy__export" data-export-box hidden>
						<p data-export-text></p>
						<button type="button" data-download>Descargar archivo (una sola vez)</button>
					</div>
				</div>
			</section>
			<dialog class="bsc-home__dialog bsc-privacy__dialog" data-dialog aria-labelledby="bsc-privacy-dialog-title">
				<form method="dialog" data-erase-form novalidate>
					<h2 id="bsc-privacy-dialog-title">Borrar los datos de esta clienta</h2>
					<p>Se borran sus mensajes, su rutina y sus preferencias, su perfil de piel y las comparaciones del modo sombra. Se conservan las bajas y las referencias contables. <strong>No se puede deshacer.</strong></p>
					<p data-erase-count></p>
					<label>Para confirmar, escribe exactamente: <strong class="bsc-privacy__phrase" data-phrase></strong>
						<input type="text" name="confirmation" autocomplete="off" spellcheck="false" data-confirm-text aria-describedby="bsc-privacy-confirm-help">
					</label>
					<p class="bsc-privacy__hint" id="bsc-privacy-confirm-help" data-confirm-help>El botón se habilita cuando el texto coincide.</p>
					<p data-dialog-status role="status" aria-live="polite"></p>
					<div class="bsc-home__actions">
						<button type="button" data-cancel>Cancelar</button>
						<button type="submit" class="bsc-privacy__danger-confirm" data-confirm disabled>Borrar datos</button>
					</div>
				</form>
			</dialog>
		<?php endif; ?>
	</main>
</section>

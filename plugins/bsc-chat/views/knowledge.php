<?php
/**
 * Conocimiento del asistente y preguntas sin respuesta (ADM03).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. Todo el contenido dinámico lo pinta knowledge.js con
 * textContent; aquí solo hay estructura y rótulos fijos. Comparte marco, barra y diálogo con el inicio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-knowledge';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$topics  = array(
	'envios'        => 'Envíos',
	'devoluciones'  => 'Devoluciones',
	'bubble_points' => 'Bubble Points',
	'pagos'         => 'Pagos',
	'talleres'      => 'Talleres',
	'producto'      => 'Producto',
);
?>
<section class="bsc-chat bsc-home bsc-knowledge" data-bsc-knowledge data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Conocimiento del asistente de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Conocimiento del asistente</h2>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-knowledge__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
				<button type="button" class="bsc-knowledge__primary" data-notice-retry hidden>Reintentar</button>
			</div>
		</div>
		<div data-main>
			<div class="bsc-knowledge__tabs" role="tablist" aria-label="Conocimiento">
				<button type="button" role="tab" id="bsc-knowledge-tab-entries" aria-controls="bsc-knowledge-panel-entries" aria-selected="true" data-tab="entries">Respuestas</button>
				<button type="button" role="tab" id="bsc-knowledge-tab-gaps" aria-controls="bsc-knowledge-panel-gaps" aria-selected="false" tabindex="-1" data-tab="gaps">Preguntas sin respuesta</button>
			</div>
			<div role="tabpanel" id="bsc-knowledge-panel-entries" aria-labelledby="bsc-knowledge-tab-entries" tabindex="0" data-panel="entries">
				<div class="bsc-knowledge__toolbar">
					<label>Filtrar por estado
						<select data-filter-stage>
							<option value="">Todos los estados</option>
							<option value="draft">Borradores</option>
							<option value="published">Publicadas</option>
							<option value="live">Vigentes hoy</option>
							<option value="expired">Vencidas</option>
						</select>
					</label>
					<label>Filtrar por tema
						<select data-filter-topic>
							<option value="">Todos los temas</option>
							<?php foreach ( $topics as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<button type="button" class="bsc-knowledge__primary" data-new>Nueva entrada</button>
				</div>
				<p class="bsc-knowledge__load" data-entries-status role="status" aria-live="polite">Cargando las entradas…</p>
				<button type="button" data-entries-retry hidden>Reintentar</button>
				<p data-entries-empty hidden>Todavía no hay entradas. Crea la primera con «Nueva entrada».</p>
				<ul class="bsc-knowledge__list" data-entries aria-label="Entradas de conocimiento"></ul>
				<button type="button" data-entries-more hidden>Cargar más entradas</button>
				<section class="bsc-home__card bsc-knowledge__ask" aria-labelledby="bsc-knowledge-ask-title">
					<h3 id="bsc-knowledge-ask-title">Pregúntale al asistente</h3>
					<p class="bsc-knowledge__hint" data-ask-hint>La prueba solo cuenta lo publicado y vigente hoy: un borrador no responde hasta publicarse. No guarda la pregunta.</p>
					<div class="bsc-knowledge__ask-row">
						<label for="bsc-knowledge-ask">Pregunta de prueba</label>
						<input id="bsc-knowledge-ask" type="text" maxlength="500" autocomplete="off" data-ask>
						<button type="button" data-ask-send>Probar</button>
					</div>
					<div class="bsc-knowledge__result" data-ask-result role="status" aria-live="polite"></div>
				</section>
			</div>
			<div role="tabpanel" id="bsc-knowledge-panel-gaps" aria-labelledby="bsc-knowledge-tab-gaps" tabindex="0" data-panel="gaps" hidden>
				<div class="bsc-knowledge__toolbar">
					<label>Mostrar preguntas
						<select data-filter-gap>
							<option value="open">Abiertas</option>
							<option value="resolved">Resueltas</option>
							<option value="dismissed">Descartadas</option>
							<option value="all">Todas</option>
						</select>
					</label>
				</div>
				<p class="bsc-knowledge__hint">Las preguntas llegan sin correo, teléfono, nombre ni dirección. Se agrupan por parecido y se ordenan de más a menos frecuentes.</p>
				<p class="bsc-knowledge__load" data-gaps-status role="status" aria-live="polite">Cargando las preguntas…</p>
				<button type="button" data-gaps-retry hidden>Reintentar</button>
				<p data-gaps-empty hidden>No hay preguntas sin respuesta en este estado.</p>
				<ul class="bsc-knowledge__list" data-gaps aria-label="Preguntas sin respuesta agrupadas"></ul>
				<button type="button" data-gaps-more hidden>Cargar más preguntas</button>
			</div>
		</div>
	</main>
	<dialog class="bsc-home__dialog bsc-knowledge__dialog" data-editor aria-labelledby="bsc-knowledge-editor-title">
		<form data-editor-form novalidate>
			<h2 id="bsc-knowledge-editor-title" data-editor-title>Nueva entrada</h2>
			<p class="bsc-knowledge__origin" data-origin hidden><strong>Pregunta de origen:</strong> <span data-origin-text></span></p>
			<div class="bsc-knowledge__field">
				<label for="bsc-knowledge-topic">Tema</label>
				<select id="bsc-knowledge-topic" data-field="topic">
					<?php foreach ( $topics as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-knowledge__field">
				<label for="bsc-knowledge-title">Título</label>
				<input id="bsc-knowledge-title" type="text" maxlength="400" autocomplete="off" aria-describedby="bsc-knowledge-title-hint" data-field="title">
				<small id="bsc-knowledge-title-hint">Texto plano de una línea; se recorta a 120 caracteres.</small>
			</div>
			<div class="bsc-knowledge__field">
				<label for="bsc-knowledge-body">Respuesta</label>
				<textarea id="bsc-knowledge-body" rows="6" maxlength="4000" aria-describedby="bsc-knowledge-body-hint" data-field="body"></textarea>
				<small id="bsc-knowledge-body-hint">Texto plano, sin etiquetas HTML; se recorta a 1200 caracteres.</small>
			</div>
			<div class="bsc-knowledge__field">
				<label for="bsc-knowledge-source">Fuente</label>
				<input id="bsc-knowledge-source" type="text" maxlength="600" autocomplete="off" aria-describedby="bsc-knowledge-source-hint" data-field="source">
				<small id="bsc-knowledge-source-hint">Obligatoria para publicar. Dónde consta esta respuesta.</small>
			</div>
			<div class="bsc-knowledge__dates">
				<div class="bsc-knowledge__field">
					<label for="bsc-knowledge-from">Vigente desde</label>
					<input id="bsc-knowledge-from" type="date" data-field="valid_from">
				</div>
				<div class="bsc-knowledge__field">
					<label for="bsc-knowledge-until">Vigente hasta</label>
					<input id="bsc-knowledge-until" type="date" aria-describedby="bsc-knowledge-until-hint" data-field="valid_until">
				</div>
			</div>
			<small id="bsc-knowledge-until-hint">Fechas de Colombia; el último día cuenta. Vacío: sin límite.</small>
			<div class="bsc-knowledge__notice bsc-home__manual" data-editor-notice role="alert" hidden>
				<p data-editor-notice-text></p>
				<details data-current hidden open>
					<summary>Versión guardada por la otra persona</summary>
					<dl>
						<dt>Título</dt><dd data-current-title></dd>
						<dt>Respuesta</dt><dd data-current-body></dd>
						<dt>Fuente</dt><dd data-current-source></dd>
					</dl>
				</details>
				<div class="bsc-home__actions">
					<button type="button" data-editor-discard hidden>Descartar mi cambio</button>
					<button type="button" class="bsc-knowledge__primary" data-editor-retry hidden>Reintentar</button>
				</div>
			</div>
			<div class="bsc-home__actions">
				<button type="button" data-editor-cancel>Cancelar</button>
				<button type="button" data-editor-action="draft">Guardar borrador</button>
				<button type="button" class="bsc-knowledge__primary" data-editor-action="publish">Publicar</button>
				<button type="button" data-editor-action="save_published" hidden>Guardar cambios</button>
				<button type="button" class="bsc-knowledge__primary" data-editor-action="unpublish" hidden>Pasar a borrador</button>
			</div>
		</form>
	</dialog>
	<dialog class="bsc-home__dialog bsc-knowledge__confirm" data-confirm-dialog aria-labelledby="bsc-knowledge-confirm-title">
		<h2 id="bsc-knowledge-confirm-title" data-confirm-title>Confirmar</h2>
		<p data-confirm-text></p>
		<div class="bsc-home__actions">
			<button type="button" data-confirm-cancel>Cancelar</button>
			<button type="button" class="bsc-knowledge__primary" data-confirm-ok>Confirmar</button>
		</div>
	</dialog>
</section>

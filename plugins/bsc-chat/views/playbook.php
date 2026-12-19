<?php
/**
 * Guías de venta por tipo de pregunta (ADM18).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url, y opcionalmente $terms (ID => nombre de las categorías y marcas de la
 * tienda; si falta se leen de `product_cat`). Todo el contenido dinámico lo pinta playbook.js con textContent; aquí solo
 * hay estructura y rótulos fijos. Los vocabularios cerrados repiten las claves de `Playbook`; ADM18.php comprueba que
 * coinciden. Comparte marco, barra y diálogo con el inicio.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current = 'bsc-chat-playbook';
$nav     = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$selects = array(
	'tone'   => array(
		'label'   => 'Tono',
		'hint'    => 'Cómo suena en este tipo de pregunta. Sin indicación deja el de Personalidad.',
		'options' => array(
			'inherit'      => 'Sin indicación',
			'close'        => 'Cercana',
			'professional' => 'Profesional',
			'enthusiastic' => 'Entusiasta',
			'brief'        => 'Breve',
		),
	),
	'emoji'  => array(
		'label'   => 'Emojis',
		'hint'    => 'Cuántos puede usar en este tipo de pregunta.',
		'options' => array(
			'inherit' => 'Sin indicación',
			'none'    => 'Ninguno',
			'one'     => 'Uno como máximo',
			'some'    => 'Algunos',
		),
	),
	'length' => array(
		'label'   => 'Largo',
		'hint'    => 'Qué tan larga es la respuesta.',
		'options' => array(
			'inherit' => 'Sin indicación',
			'short'   => 'Corto',
			'medium'  => 'Medio',
		),
	),
);
$groups  = array(
	'highlight'  => array(
		'label'   => 'Qué destacar',
		'hint'    => 'Solo con datos de la tienda: el asistente no inventa ni precios ni plazos.',
		'options' => array(
			'texture'      => 'Textura',
			'size_yield'   => 'Tamaño y rendimiento',
			'routine_step' => 'Paso de la rutina',
			'shipping'     => 'Envío',
			'authenticity' => 'Autenticidad',
			'ingredients'  => 'Ingredientes declarados',
			'usage'        => 'Modo de uso',
		),
	),
	'situations' => array(
		'label'   => 'Situaciones frecuentes',
		'hint'    => 'Cada casilla se vuelve una frase fija que le da contexto al asistente.',
		'options' => array(
			'size_doubt'      => 'Duda entre tallas',
			'first_purchase'  => 'Primera compra',
			'gift'            => 'Regalo',
			'sensitive_skin'  => 'Piel sensible',
			'compares_prices' => 'Compara con otras tiendas',
			'asks_original'   => 'Pregunta si es original',
			'full_routine'    => 'Busca una rutina completa',
		),
	),
	'ask'        => array(
		'label'   => 'Preguntas de seguimiento',
		'hint'    => 'Se eligen del catálogo, hasta 3. Las escribe el sistema y la clienta las lee tal cual; el asistente solo decide si cerrar con una.',
		'options' => \BSC\Chat\Domain\Assistant\Playbook::ASKS,
	),
	'escalate'   => array(
		'label'   => 'Derivar a una asesora si menciona',
		'hint'    => 'El asistente ofrece pasar con una persona del equipo.',
		'options' => array(
			'health'        => 'Salud',
			'pregnancy'     => 'Embarazo o lactancia',
			'claim'         => 'Un reclamo',
			'order_problem' => 'Un problema con su pedido',
			'human'         => 'Pide hablar con una persona',
			'unsure'        => 'Duda mucho',
		),
	),
	'restrict'   => array(
		'label'   => 'Restricciones',
		'hint'    => 'Solo prohíben. Marcarlas nunca abre una puerta.',
		'options' => array(
			'no_discounts'     => 'No ofrecer descuentos ni cupones',
			'no_promises'      => 'No prometer resultados',
			'spanish_only'     => 'No responder en otro idioma',
			'no_pushing'       => 'No insistir ni presionar',
			'no_caps'          => 'No usar mayúsculas para enfatizar',
			'no_diagnose'      => 'No diagnosticar',
			'no_personal_data' => 'No pedir datos personales ni bancarios',
			'no_price_change'  => 'No cambiar precios ni tiempos de entrega',
			'no_invent_promos' => 'No inventar campañas ni ventajas',
			'one_question'     => 'Una sola pregunta por mensaje',
			'no_exclamations'  => 'No usar signos de exclamación',
		),
	),
);
$texts   = array(
	'avoid'   => array(
		'label' => 'Frases a evitar',
		'hint'  => 'Una por línea, hasta 10 de 60 caracteres. No se envían al asistente: si su respuesta contiene una, no se manda y pasa a una asesora. Sin marcadores, enlaces ni datos personales.',
		'rows'  => 3,
		'unit'  => 'frases',
		'max'   => 10,
	),
	'context' => array(
		'label' => 'Nota para el equipo',
		'hint'  => 'Hasta 300 caracteres. La ve el equipo; no se envía al asistente ni a la clienta.',
		'rows'  => 4,
		'unit'  => 'caracteres',
		'max'   => 300,
	),
);
// Categorías y marcas de la tienda (product_cat): se eligen por ID, nunca como texto. La pantalla puede pasarlas en $terms.
$term_list = array();
if ( isset( $terms ) && is_array( $terms ) ) {
	$term_list = $terms;
} elseif ( function_exists( 'get_terms' ) ) {
	$found     = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => false,
			'number'     => 500,
			'fields'     => 'id=>name',
		)
	);
	$term_list = is_array( $found ) ? $found : array();
}
?>
<section class="bsc-chat bsc-home bsc-playbook" data-bsc-playbook data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Guías de venta del asistente de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Guías de venta del asistente</h2>
		<p class="bsc-playbook__hint">Cada guía orienta cómo redacta el asistente un tipo de pregunta. No cambia precios, stock, plazos ni políticas: eso sigue saliendo de la tienda. Salud, diagnóstico, privacidad y bajas tampoco cambian. El tono, el saludo y los emojis generales se ajustan en Personalidad.</p>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-playbook__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
				<button type="button" class="bsc-playbook__primary" data-notice-retry hidden>Reintentar</button>
			</div>
		</div>
		<div data-main>
			<p class="bsc-playbook__load" data-list-status role="status" aria-live="polite">Cargando las guías…</p>
			<button type="button" data-list-retry hidden>Reintentar</button>
			<ul class="bsc-playbook__list" data-guides aria-label="Guías por tipo de pregunta"></ul>
		</div>
	</main>
	<dialog class="bsc-home__dialog bsc-playbook__dialog" data-editor aria-labelledby="bsc-playbook-editor-title">
		<form data-editor-form novalidate>
			<h2 id="bsc-playbook-editor-title" data-editor-title>Guía</h2>
			<p class="bsc-playbook__meta" data-editor-meta></p>
			<?php foreach ( $selects as $name => $select ) : ?>
				<div class="bsc-playbook__field">
					<label for="bsc-playbook-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $select['label'] ); ?></label>
					<select id="bsc-playbook-<?php echo esc_attr( $name ); ?>" data-field="<?php echo esc_attr( $name ); ?>" aria-describedby="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint">
						<?php foreach ( $select['options'] as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<small id="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint"><?php echo esc_html( $select['hint'] ); ?></small>
				</div>
			<?php endforeach; ?>
			<?php foreach ( $groups as $name => $group ) : ?>
				<fieldset class="bsc-playbook__group" data-group-field="<?php echo esc_attr( $name ); ?>" aria-describedby="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint">
					<legend><?php echo esc_html( $group['label'] ); ?></legend>
					<small id="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint"><?php echo esc_html( $group['hint'] ); ?>
					<?php
					if ( 'ask' === $name ) :
						?>
						<span data-count="ask" data-max="3">0 de 3 elegidas.</span><?php endif; ?></small>
					<?php foreach ( $group['options'] as $value => $label ) : ?>
						<label class="bsc-playbook__check"><input type="checkbox" data-group="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>"> <span><?php echo esc_html( $label ); ?></span></label>
					<?php endforeach; ?>
				</fieldset>
			<?php endforeach; ?>
			<fieldset class="bsc-playbook__group" data-group-field="priorities" aria-describedby="bsc-playbook-priorities-hint">
				<legend>Categorías o marcas a priorizar</legend>
				<small id="bsc-playbook-priorities-hint">Se eligen de la tienda, hasta 5. <span data-count="priorities" data-max="5">0 de 5 elegidas.</span></small>
				<?php if ( array() === $term_list ) : ?>
					<p class="bsc-playbook__hint">La tienda no tiene categorías para elegir.</p>
				<?php else : ?>
					<div class="bsc-playbook__terms" tabindex="0" role="group" aria-label="Categorías y marcas de la tienda">
						<?php foreach ( $term_list as $term_id => $term_name ) : ?>
							<label class="bsc-playbook__check"><input type="checkbox" data-group="priorities" value="<?php echo esc_attr( (string) $term_id ); ?>"> <span><?php echo esc_html( (string) $term_name ); ?></span></label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</fieldset>
			<?php foreach ( $texts as $name => $field ) : ?>
				<div class="bsc-playbook__field">
					<label for="bsc-playbook-<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<textarea id="bsc-playbook-<?php echo esc_attr( $name ); ?>" rows="<?php echo esc_attr( (string) $field['rows'] ); ?>" aria-describedby="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint" data-field="<?php echo esc_attr( $name ); ?>"></textarea>
					<small id="bsc-playbook-<?php echo esc_attr( $name ); ?>-hint"><?php echo esc_html( $field['hint'] ); ?> <span data-count="<?php echo esc_attr( $name ); ?>" data-max="<?php echo esc_attr( (string) $field['max'] ); ?>" data-unit="<?php echo esc_attr( $field['unit'] ); ?>">0 de <?php echo esc_html( (string) $field['max'] ); ?> <?php echo esc_html( $field['unit'] ); ?>.</span></small>
				</div>
			<?php endforeach; ?>
			<details class="bsc-playbook__live" data-live hidden>
				<summary data-live-summary>Versión publicada</summary>
				<dl data-live-body></dl>
			</details>
			<div class="bsc-playbook__notice bsc-home__manual" data-editor-notice role="alert" hidden>
				<p data-editor-notice-text></p>
				<details data-current hidden open>
					<summary>Versión guardada por la otra persona</summary>
					<dl data-current-body></dl>
				</details>
				<div class="bsc-home__actions">
					<button type="button" data-editor-discard hidden>Descartar mi cambio</button>
					<button type="button" class="bsc-playbook__primary" data-editor-retry hidden>Reintentar</button>
				</div>
			</div>
			<section class="bsc-playbook__preview" data-preview aria-labelledby="bsc-playbook-preview-title" hidden>
				<h3 id="bsc-playbook-preview-title">Vista previa</h3>
				<div data-preview-body role="status" aria-live="polite"></div>
			</section>
			<div class="bsc-home__actions">
				<button type="button" data-editor-cancel>Cancelar</button>
				<button type="button" data-editor-action="preview">Vista previa</button>
				<button type="button" data-editor-action="draft">Guardar borrador</button>
				<button type="button" class="bsc-playbook__primary" data-editor-action="publish">Publicar</button>
				<button type="button" data-editor-action="unpublish" hidden>Despublicar</button>
			</div>
		</form>
	</dialog>
	<dialog class="bsc-home__dialog bsc-playbook__confirm" data-confirm-dialog aria-labelledby="bsc-playbook-confirm-title">
		<h2 id="bsc-playbook-confirm-title" data-confirm-title>Confirmar</h2>
		<p data-confirm-text></p>
		<div class="bsc-home__actions">
			<button type="button" data-confirm-cancel>Cancelar</button>
			<button type="button" class="bsc-playbook__primary" data-confirm-ok>Confirmar</button>
		</div>
	</dialog>
</section>

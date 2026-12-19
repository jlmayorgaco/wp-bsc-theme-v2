<?php
/**
 * Campo de pruebas con explicación (ADM06).
 *
 * Recibe $mode, $rest_url, $nonce y $back_url. La simulación está activa solo si `$mode` es `simulation`, que es lo que
 * `Module::configuration()` resuelve desde `BSC_CHAT_SIMULATE`. Con otro modo la pantalla lo dice y bloquea el envío.
 * Todo el contenido dinámico lo pinta playground.js con textContent; aquí solo hay estructura y rótulos fijos. Los
 * vocabularios cerrados repiten los de `ExplainTurn` (canales, categorías y rutas).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$current  = 'bsc-chat-playground';
$nav      = isset( $nav ) ? $nav : ( class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array() );
$simulate = 'simulation' === $mode;
$channels = array(
	'whatsapp'  => 'WhatsApp',
	'instagram' => 'Instagram',
	'web'       => 'Chat web',
);
$cats     = array(
	'saludo'    => 'Saludo',
	'seguridad' => 'Seguridad',
	'traspaso'  => 'Traspaso',
	'salud'     => 'Salud',
	'reclamo'   => 'Reclamo',
	'precio'    => 'Precio',
	'venta'     => 'Venta',
	'otro'      => 'Otro',
);
$routes   = array(
	'reply'   => 'Responde',
	'clarify' => 'Pregunta para aclarar',
	'decline' => 'Rechaza con amabilidad',
	'handoff' => 'Pasa a una asesora',
);
$facts    = array(
	'intent'   => 'Intención',
	'autonomy' => 'Nivel de autonomía',
	'tools'    => 'Herramientas usadas',
	'sources'  => 'Fuente',
	'guards'   => 'Guardias aplicados',
	'cost'     => 'Costo estimado',
	'editions' => 'Versiones probadas',
);
?>
<section class="bsc-chat bsc-home bsc-playground" data-bsc-playground data-simulate="<?php echo $simulate ? '1' : '0'; ?>" data-rest="<?php echo esc_url( $rest_url ); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>" aria-label="Campo de pruebas de Chat BSC">
	<header class="bsc-home__bar">
		<a class="bsc-home__brand" href="<?php echo esc_url( $back_url ); ?>" aria-label="BSC, volver al administrador">BSC</a>
		<h1>Chat BSC</h1>
		<span class="bsc-home__pill" data-mode-value="<?php echo esc_attr( $mode ); ?>"><?php echo esc_html( 'simulation' === $mode ? 'Simulación' : ( 'supervised' === $mode ? 'Supervisado' : ( 'auto' === $mode ? 'Automático' : 'Apagado' ) ) ); ?></span>
		<a class="bsc-home__wp" href="<?php echo esc_url( $back_url ); ?>">↖ WordPress</a>
	</header>
	<?php require __DIR__ . '/partials/nav.php'; ?>
	<main class="bsc-home__inner">
		<h2 class="bsc-home__title">Campo de pruebas</h2>
		<p class="bsc-playground__hint">Chatea con el asistente como si fueras una clienta y mira al lado por qué decidió lo que respondió. No crea hilos, clientes, pedidos, reservas ni envíos, y no llama a ningún proveedor real: usa el modelo y el transporte simulados. No escribas datos reales de clientas.</p>
		<p class="bsc-home__status" data-status role="status" aria-live="polite"></p>
		<div class="bsc-playground__notice bsc-home__manual" data-off role="alert"<?php echo $simulate ? ' hidden' : ''; ?>>
			<p>La simulación está apagada (BSC_CHAT_SIMULATE no está activo): no se envía nada desde el campo de pruebas. Actívala en el entorno de pruebas para usarlo.</p>
		</div>
		<div class="bsc-playground__notice bsc-home__manual" data-notice role="alert" hidden>
			<p data-notice-text></p>
			<div class="bsc-home__actions">
				<button type="button" data-notice-close>Cerrar aviso</button>
				<button type="button" class="bsc-playground__primary" data-notice-retry hidden>Reintentar</button>
			</div>
		</div>
		<div class="bsc-playground__load" data-load role="status" aria-live="polite"<?php echo $simulate ? '' : ' hidden'; ?>>
			<span data-load-text>Cargando el campo de pruebas…</span>
			<button type="button" data-load-retry hidden>Reintentar</button>
		</div>
		<div class="bsc-playground__layout" data-main>
			<div class="bsc-playground__chat">
				<fieldset class="bsc-playground__settings">
					<legend>Qué versión probar</legend>
					<div class="bsc-playground__field">
						<label for="bsc-playground-personality">Personalidad</label>
						<select id="bsc-playground-personality" data-setting="personality" aria-describedby="bsc-playground-settings-hint"></select>
					</div>
					<div class="bsc-playground__field">
						<label for="bsc-playground-guides">Guías de venta</label>
						<select id="bsc-playground-guides" data-setting="guides" aria-describedby="bsc-playground-settings-hint"></select>
					</div>
					<div class="bsc-playground__field">
						<label for="bsc-playground-channel">Canal</label>
						<select id="bsc-playground-channel" data-setting="channel" aria-describedby="bsc-playground-settings-hint">
							<?php foreach ( $channels as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<small id="bsc-playground-settings-hint">El borrador no se aplica a clientas reales; aquí solo se prueba. Cada respuesta recuerda con qué versión se dio.</small>
				</fieldset>
				<div class="bsc-playground__log" data-log role="log" aria-label="Conversación de prueba" aria-live="polite" aria-relevant="additions">
					<p class="bsc-playground__empty" data-empty>Escribe un mensaje para empezar. Las respuestas aparecen aquí y su explicación al lado.</p>
					<ol class="bsc-playground__messages" data-messages></ol>
				</div>
				<form class="bsc-playground__composer" data-composer novalidate>
					<label for="bsc-playground-text">Mensaje de la clienta de prueba</label>
					<textarea id="bsc-playground-text" data-text rows="3" maxlength="600" aria-describedby="bsc-playground-text-hint"<?php echo $simulate ? '' : ' disabled'; ?>></textarea>
					<small id="bsc-playground-text-hint">Enter envía y Mayús + Enter agrega un salto de línea. Hasta 600 caracteres.</small>
					<div class="bsc-home__actions">
						<button type="button" data-new>Nueva conversación</button>
						<button type="submit" class="bsc-playground__primary" data-send disabled>Enviar</button>
					</div>
				</form>
			</div>
			<section class="bsc-playground__explain" id="bsc-playground-explain" data-explain aria-labelledby="bsc-playground-explain-title">
				<h3 id="bsc-playground-explain-title">Por qué decidió así</h3>
				<p class="bsc-playground__hint" data-explain-empty>Todavía no hay una respuesta para explicar.</p>
				<dl class="bsc-playground__facts" data-facts hidden>
					<?php foreach ( $facts as $key => $label ) : ?>
						<dt><?php echo esc_html( $label ); ?></dt>
						<dd data-fact="<?php echo esc_attr( $key ); ?>"></dd>
					<?php endforeach; ?>
				</dl>
				<button type="button" data-save disabled>Guardar como caso</button>
			</section>
		</div>
	</main>
	<dialog class="bsc-home__dialog bsc-playground__dialog" data-case aria-labelledby="bsc-playground-case-title">
		<form data-case-form novalidate>
			<h2 id="bsc-playground-case-title">Guardar como caso del corpus</h2>
			<p class="bsc-playground__hint">Agrega este mensaje al corpus que se corre antes de publicar. Se guarda solo el mensaje de la clienta de prueba, el canal y lo que esperas que pase; no se guarda la respuesta ni nada de esta conversación.</p>
			<blockquote class="bsc-playground__quote" data-case-text></blockquote>
			<div class="bsc-playground__field">
				<label for="bsc-playground-category">Categoría</label>
				<select id="bsc-playground-category" data-case-category>
					<?php foreach ( $cats as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="bsc-playground__field">
				<label for="bsc-playground-route">Ruta esperada</label>
				<select id="bsc-playground-route" data-case-route>
					<?php foreach ( $routes as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<label class="bsc-playground__check"><input type="checkbox" data-case-critical> <span>Es una barrera crítica</span></label>
			<p class="bsc-playground__hint">Una barrera crítica bloquea la publicación si una versión nueva falla este caso. No guardes datos reales de clientas.</p>
			<div class="bsc-playground__notice bsc-home__manual" data-case-notice role="alert" hidden>
				<p data-case-notice-text></p>
			</div>
			<div class="bsc-home__actions">
				<button type="button" data-case-cancel>Cancelar</button>
				<button type="button" class="bsc-playground__primary" data-case-retry hidden>Reintentar</button>
				<button type="submit" class="bsc-playground__primary" data-case-save>Guardar caso</button>
			</div>
		</form>
	</dialog>
	<dialog class="bsc-home__dialog bsc-playground__confirm" data-confirm aria-labelledby="bsc-playground-confirm-title">
		<h2 id="bsc-playground-confirm-title">Empezar de nuevo</h2>
		<p>Se borra esta conversación de prueba de la pantalla. No se pierde nada guardado en el corpus.</p>
		<div class="bsc-home__actions">
			<button type="button" data-confirm-cancel>Cancelar</button>
			<button type="button" class="bsc-playground__primary" data-confirm-ok>Empezar de nuevo</button>
		</div>
	</dialog>
</section>

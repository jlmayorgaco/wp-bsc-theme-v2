<?php
/**
 * Pruebas de la proactividad con señal en la web (reglas y widget).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Web\NudgeRules;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Application/Web/NudgeRules.php';

/**
 * Verifica una condición de la suite.
 *
 * @param bool   $condition Resultado esperado.
 * @param string $label     Caso que se comprueba.
 * @throws RuntimeException Si falla la condición.
 */
function check_cx03( bool $condition, string $label = '' ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CX03: ' . $label );
	}
}

// Textos: el mismo archivo Markdown que compilará el catálogo. Este doble sustituye a MarkdownReplies, que no
// conoce aún la plantilla (el coordinador la registra al integrar) y aplica sus mismas reglas de marcadores.
$copy_file = $root . '/messages/es_CO/nudge-free-shipping.md';
$copy_text = (string) file_get_contents( $copy_file );
$renders   = 0;
$render    = static function ( string $template, array $variables = array() ) use ( $copy_text, &$renders ): string {
	++$renders;
	if ( 'nudge-free-shipping' !== $template || array_diff( array_keys( $variables ), array( 'amount' ) ) ) {
		throw new InvalidArgumentException( 'invalid_variable' );
	}
	if ( ! isset( $variables['amount'] ) ) {
		throw new InvalidArgumentException( 'missing_placeholder' );
	}
	return trim( strtr( $copy_text, array( '{{amount}}' => $variables['amount'] ) ) );
};

// Hechos del servidor: umbral de 300.000 pesos y subtotal de 257.500 (faltan 42.500). Todo en centavos.
$facts = static fn( array $over = array() ): array => $over + array(
	'enabled'              => true,
	'page'                 => 'product',
	'signal'               => 'settled',
	'units'                => 2,
	'threshold_cents'      => 30000000,
	'subtotal_cents'       => 25750000,
	'free_shipping_coupon' => false,
);

/**
 * Comprueba que no hay invitación y el motivo.
 *
 * @param array<string,mixed> $decision Decisión.
 * @param string              $reason   Motivo esperado.
 * @param string              $label    Caso.
 */
function none_cx03( array $decision, string $reason, string $label ): void {
	check_cx03( false === $decision['show'] && $reason === $decision['reason'] && null === $decision['kind'] && null === $decision['text'] && null === $decision['action'] && null === $decision['dismiss'], $label . ' (' . $decision['reason'] . ')' );
}

$scenarios = static function () use ( $render, $facts, $copy_text ): void {
	$rules = new NudgeRules( $render );

	// Camino normal: cerca del envío gratis, con el monto exacto que falta.
	$d = $rules->decide( $facts() );
	check_cx03( true === $d['show'] && 'free_shipping' === $d['kind'] && 'shown' === $d['reason'], 'invitación de envío gratis' );
	check_cx03( str_contains( (string) $d['text'], 'Te faltan $42.500 para que tu envío sea gratis' ), 'monto exacto en el texto: ' . $d['text'] );
	check_cx03( 'Hablar con BSC' === $d['action'] && 'Cerrar aviso' === $d['dismiss'], 'acción y cierre del servidor' );
	check_cx03( ! str_contains( (string) $d['text'], '{{' ) && ! str_contains( (string) $d['text'], '<' ), 'sin marcadores ni marcado' );
	check_cx03( array( 'show', 'reason', 'kind', 'text', 'action', 'dismiss' ) === array_keys( $d ), 'forma cerrada' );

	// Formato de pesos (el mismo de CAT03): miles con punto y fracción con coma.
	$cents = $rules->decide( $facts( array( 'subtotal_cents' => 25745050 ) ) );
	check_cx03( str_contains( (string) $cents['text'], '$42.549,50' ), 'fracción: ' . $cents['text'] );
	$one = $rules->decide( $facts( array( 'subtotal_cents' => 29999900 ) ) );
	check_cx03( str_contains( (string) $one['text'], 'Te faltan $1 para' ), 'un peso: ' . $one['text'] );

	// «Cerca»: hasta el 25 % del umbral, inclusive (75.000 pesos). Un centavo más ya no.
	$edge = $rules->decide( $facts( array( 'subtotal_cents' => 22500000 ) ) );
	check_cx03( $edge['show'] && str_contains( (string) $edge['text'], '$75.000' ), 'justo en el límite de cercanía' );
	none_cx03( $rules->decide( $facts( array( 'subtotal_cents' => 22499999 ) ) ), 'not_near', 'un centavo fuera de la cercanía' );
	none_cx03( $rules->decide( $facts( array( 'subtotal_cents' => 100 ) ) ), 'not_near', 'carrito lejos del umbral' );
	$wide = ( new NudgeRules( $render, 50 ) )->decide( $facts( array( 'subtotal_cents' => 15000000 ) ) );
	check_cx03( $wide['show'], 'la cercanía es configurable' );

	// Por encima del umbral, con cupón de envío gratis o con umbral cero: no aparece.
	none_cx03( $rules->decide( $facts( array( 'subtotal_cents' => 30000000 ) ) ), 'qualified', 'justo en el umbral' );
	none_cx03( $rules->decide( $facts( array( 'subtotal_cents' => 45000000 ) ) ), 'qualified', 'por encima del umbral' );
	none_cx03( $rules->decide( $facts( array( 'free_shipping_coupon' => true ) ) ), 'qualified', 'cupón de envío gratis' );
	none_cx03( $rules->decide( $facts( array( 'threshold_cents' => 0 ) ) ), 'qualified', 'umbral cero' );
	none_cx03( $rules->decide( $facts( array( 'free_shipping_coupon' => true, 'threshold_cents' => null, 'subtotal_cents' => null ) ) ), 'qualified', 'cupón sin cifras' );

	// Monto ausente: ni se inventa ni se sustituye por otro texto.
	none_cx03( $rules->decide( $facts( array( 'threshold_cents' => null ) ) ), 'amount_missing', 'umbral ausente' );
	none_cx03( $rules->decide( $facts( array( 'subtotal_cents' => null ) ) ), 'amount_missing', 'subtotal ausente' );
	none_cx03( $rules->decide( $facts( array( 'threshold_cents' => null, 'subtotal_cents' => null ) ) ), 'amount_missing', 'sin cifras' );

	// Carrito vacío: no hay «falta poco».
	none_cx03( $rules->decide( $facts( array( 'units' => 0, 'subtotal_cents' => 0 ) ) ), 'empty_cart', 'carrito vacío' );

	// Sin señal no hay invitación, aunque el carrito esté cerca.
	none_cx03( $rules->decide( $facts( array( 'signal' => 'none' ) ) ), 'no_signal', 'sin señal' );
	none_cx03( $rules->decide( $facts( array( 'signal' => 'none', 'page' => 'cart' ) ) ), 'no_signal', 'sin señal en el carrito' );

	// Canal apagado.
	none_cx03( $rules->decide( $facts( array( 'enabled' => false ) ) ), 'channel_off', 'canal apagado' );
	none_cx03( $rules->decide( $facts( array( 'enabled' => false, 'signal' => 'dwell' ) ) ), 'channel_off', 'canal apagado con señal' );

	// Nunca en pago ni en la cuenta, con cualquier señal.
	foreach ( array( 'checkout', 'account' ) as $page ) {
		foreach ( array( 'settled', 'dwell', 'cart_return' ) as $signal ) {
			none_cx03( $rules->decide( $facts( array( 'page' => $page, 'signal' => $signal ) ) ), 'page_excluded', $page . ' ' . $signal );
		}
	}
	foreach ( array( 'product', 'category', 'cart', 'home', 'other' ) as $page ) {
		check_cx03( $rules->decide( $facts( array( 'page' => $page ) ) )['show'], 'página permitida: ' . $page );
	}

	// Permanencia en una ficha: solo en producto y sin cifras.
	$dwell = $rules->decide( $facts( array( 'signal' => 'dwell', 'subtotal_cents' => 100 ) ) );
	check_cx03( $dwell['show'] && 'product_dwell' === $dwell['kind'] && ! str_contains( (string) $dwell['text'], '$' ), 'permanencia en ficha' );
	none_cx03( $rules->decide( $facts( array( 'signal' => 'dwell', 'page' => 'category', 'subtotal_cents' => 100 ) ) ), 'signal_page', 'permanencia fuera de una ficha' );
	check_cx03( 'free_shipping' === $rules->decide( $facts( array( 'signal' => 'dwell' ) ) )['kind'], 'cerca del envío gratis gana a la permanencia' );
	$noamount = $rules->decide( $facts( array( 'signal' => 'dwell', 'threshold_cents' => null, 'subtotal_cents' => null, 'units' => 0 ) ) );
	check_cx03( $noamount['show'] && 'product_dwell' === $noamount['kind'], 'la permanencia no necesita cifras' );

	// Vuelta al carrito.
	$back = $rules->decide( $facts( array( 'signal' => 'cart_return', 'page' => 'cart', 'subtotal_cents' => 100 ) ) );
	check_cx03( $back['show'] && 'cart_idle' === $back['kind'] && ! str_contains( (string) $back['text'], '$' ), 'carrito detenido' );
	none_cx03( $rules->decide( $facts( array( 'signal' => 'cart_return', 'page' => 'cart', 'units' => 0, 'subtotal_cents' => 0 ) ) ), 'empty_cart', 'vuelta a un carrito vacío' );
	check_cx03( 'free_shipping' === $rules->decide( $facts( array( 'signal' => 'cart_return', 'page' => 'cart' ) ) )['kind'], 'carrito detenido y cerca del envío gratis' );
	check_cx03( 'cart_idle' === $rules->decide( $facts( array( 'signal' => 'cart_return', 'page' => 'cart', 'threshold_cents' => null, 'subtotal_cents' => null ) ) )['kind'], 'carrito detenido sin cifras' );

	// Hechos mal formados: se rechazan enteros, sin convertir lo que diga el cliente.
	$bad = array(
		'campo ajeno'       => $facts( array( 'remaining_cents' => 1 ) ),
		'cifra como texto'  => $facts( array( 'subtotal_cents' => '25750000' ) ),
		'cifra decimal'     => $facts( array( 'subtotal_cents' => 25750000.5 ) ),
		'cifra negativa'    => $facts( array( 'subtotal_cents' => -1 ) ),
		'umbral negativo'   => $facts( array( 'threshold_cents' => -5 ) ),
		'cifra descomunal'  => $facts( array( 'threshold_cents' => PHP_INT_MAX ) ),
		'booleano'          => $facts( array( 'subtotal_cents' => true ) ),
		'unidades de texto' => $facts( array( 'units' => '2' ) ),
		'unidades negativas' => $facts( array( 'units' => -1 ) ),
		'señal libre'       => $facts( array( 'signal' => 'otra' ) ),
		'página libre'      => $facts( array( 'page' => 'order-received' ) ),
		'página no texto'   => $facts( array( 'page' => 5 ) ),
		'enabled en texto'  => $facts( array( 'enabled' => 'yes' ) ),
		'cupón en texto'    => $facts( array( 'free_shipping_coupon' => 'true' ) ),
	);
	foreach ( $bad as $label => $broken ) {
		none_cx03( $rules->decide( $broken ), 'invalid_facts', $label );
	}
	$missing = $facts();
	unset( $missing['signal'] );
	none_cx03( $rules->decide( $missing ), 'invalid_facts', 'falta un campo' );

	// Textos: si el catálogo falla, no hay invitación (nunca un texto improvisado).
	$broken_render = new NudgeRules( static fn( string $t, array $v = array() ): string => throw new RuntimeException( 'catalog_unavailable' ) );
	none_cx03( $broken_render->decide( $facts() ), 'copy_unavailable', 'catálogo caído' );
	foreach ( array( "## free_shipping\nTe faltan {{amount}} " . str_repeat( 'ñ', 220 ) . "\n## action\nA\n## dismiss\nB", '', 'sin secciones', "## free_shipping\n\n## action\nA\n## dismiss\nB", "## free_shipping\nHola <b>x</b> {{amount}}\n## action\nA\n## dismiss\nB", "## free_shipping\nTe faltan {{amount}}\n## action\nA" ) as $text ) {
		$odd = new NudgeRules( static fn( string $t, array $v = array() ): string => $text );
		none_cx03( $odd->decide( $facts() ), 'copy_unavailable', 'texto inválido ' . json_encode( $text ) );
	}
	try {
		new NudgeRules( $render, 0 );
		throw new RuntimeException( 'CX03: se aceptó una cercanía de 0' );
	} catch ( InvalidArgumentException $error ) {
		check_cx03( 'invalid_near' === $error->getMessage(), 'cercanía inválida' );
	}

	// La fuente Markdown: secciones esperadas y un solo marcador.
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $copy_text, $markers );
	check_cx03( array( 'amount' ) === array_values( array_unique( $markers[1] ) ), 'solo el marcador amount' );
	foreach ( array( 'free_shipping', 'cart_idle', 'product_dwell', 'action', 'dismiss' ) as $section ) {
		check_cx03( 1 === preg_match( '/^##[ \t]+' . $section . '[ \t]*\r?$/m', $copy_text ), 'sección ' . $section );
	}
	check_cx03( ! str_contains( $copy_text, '<' ) && ! str_contains( $copy_text, "\r" ), 'sin marcado ni CR en el Markdown' );
};

$scenarios();
$before = $renders;
$scenarios();
check_cx03( $renders > $before, 'la segunda pasada vuelve a ejecutar las reglas (sin estado)' );

// Las reglas no leen nada del entorno: ni opciones, ni WooCommerce, ni la petición.
$source = (string) preg_replace( '/^\s*(\/\*\*?|\*|\/\/).*$/m', '', (string) file_get_contents( $root . '/src/Application/Web/NudgeRules.php' ) );
foreach ( array( '$_GET', '$_POST', '$_COOKIE', '$_SERVER', 'get_option', 'WC(', 'wc_', 'bsc_', 'time(', 'microtime', 'rand(', 'mb_' ) as $word ) {
	check_cx03( ! str_contains( $source, $word ), 'NudgeRules usa ' . $word );
}

// Decisiones reales para el widget: lo que el servidor entregaría a cada invitación.
$real  = new NudgeRules( $render );
$wires = array(
	'free_shipping' => $real->decide( $facts() ),
	'cart_idle'     => $real->decide( $facts( array( 'signal' => 'cart_return', 'page' => 'cart', 'subtotal_cents' => 100 ) ) ),
	'product_dwell' => $real->decide( $facts( array( 'signal' => 'dwell', 'subtotal_cents' => 100 ) ) ),
);
foreach ( $wires as $name => $wire ) {
	check_cx03( true === $wire['show'] && $name === $wire['kind'], 'decisión real ' . $name );
}

// El widget: DOM mínimo en node. Sin node se anota el motivo y la parte JS no se da por aprobada.
$harness = <<<'JS'
const assert = require('assert');
const fs = require('fs');
const file = process.argv[process.argv.length - 1];
const real = JSON.parse(process.env.CX03_DECISIONS);
const nudge = require(file);
assert.strictEqual(globalThis.BSCWebNudge, nudge, 'se expone en el ámbito global');

const ATTRS = new Set(['role', 'type', 'aria-label', 'data-kind']);
const wrote = [];
class Fake {
	constructor(tag) { this.tag = tag; this.children = []; this.attrs = {}; this.listeners = {}; this.className = ''; this.text = ''; this.parent = null; }
	set textContent(v) { this.text = String(v); this.children = []; }
	get textContent() { return this.text + this.children.map((c) => c.textContent).join(''); }
	set innerHTML(v) { throw new Error('innerHTML'); }
	set outerHTML(v) { throw new Error('outerHTML'); }
	insertAdjacentHTML() { throw new Error('insertAdjacentHTML'); }
	get style() { throw new Error('style'); }
	focus() { throw new Error('focus: no debe robar el foco'); }
	appendChild(c) { c.parent = this; this.children.push(c); return c; }
	remove() { if (this.parent) this.parent.children = this.parent.children.filter((c) => c !== this); this.parent = null; }
	setAttribute(k, v) { wrote.push(k); this.attrs[k] = String(v); }
	addEventListener(n, f) { (this.listeners[n] = this.listeners[n] || []).push(f); }
	click() { (this.listeners.click || []).slice().forEach((f) => f({ type: 'click' })); }
	all(pred, out) { out = out || []; if (pred(this)) out.push(this); this.children.forEach((c) => c.all(pred, out)); return out; }
	byClass(name) { return this.all((n) => n.className.split(' ').includes(name)); }
}

const flush = () => new Promise((resolve) => setImmediate(resolve));
const KEY = 'bsc-web-nudge';

/** Una página: reloj simulado, DOM mínimo y el almacén de la pestaña (compartido entre páginas de la misma sesión). */
function page(opts = {}) {
	const w = {
		t: 0, seq: 0, timers: [], requests: [], accepted: 0, typing: false, chatOpen: false, consent: opts.consent || 'granted', panel: false,
		reduce: false, answer: (signal) => real.free_shipping, listeners: [], fail: false, keydown: [], removedKey: 0,
	};
	const store = opts.store || { data: {}, fail: false };
	w.store = store;
	const doc = {
		hidden: false,
		activeElement: null,
		createElement: (tag) => new Fake(tag),
		querySelector: (sel) => (sel === '[data-bsc-cookie-panel]' && w.panel ? { hidden: false, getClientRects: () => [{}] } : null),
		addEventListener: (name, fn) => { if (name === 'keydown') w.keydown.push(fn); },
		removeEventListener: (name, fn) => { if (name === 'keydown') { w.keydown = w.keydown.filter((f) => f !== fn); w.removedKey += 1; } },
	};
	const mount = new Fake('div');
	const env = {
		doc,
		win: opts.noMedia ? {} : { matchMedia: (q) => ({ matches: q.includes('prefers-reduced-motion') && w.reduce }) },
		storage: {
			getItem: (k) => { if (store.fail || opts.getFails) throw new Error('storage'); return k in store.data ? store.data[k] : null; },
			setItem: (k, v) => { if (store.fail) throw new Error('storage'); store.data[k] = String(v); },
		},
		now: () => w.t,
		setTimeout: (fn, ms) => { const id = ++w.seq; w.timers.push({ id, at: w.t + ms, fn }); return id; },
		clearTimeout: (id) => { w.timers = w.timers.filter((x) => x.id !== id); },
		page: opts.page !== undefined ? opts.page : 'product',
		enabled: opts.enabled !== false,
		consentRequired: opts.consentRequired !== false,
		consent: () => w.consent,
		request: async (signal) => { w.requests.push(signal); if (w.reject) throw new Error('red'); return w.answer(signal); },
		isTyping: () => w.typing,
		isChatOpen: () => w.chatOpen,
		mount,
		onAccept: () => { w.accepted += 1; },
		cfg: Object.assign({ settleMs: 15000, dwellMs: 45000, cooldownMs: 60000, retryMs: 2000, staleMs: 120000, checkMs: 1000, textDelayMs: 50 }, opts.cfg || {}),
	};
	w.advance = async (ms) => {
		const end = w.t + ms;
		for (;;) {
			const due = w.timers.filter((x) => x.at <= end).sort((a, b) => a.at - b.at || a.id - b.id)[0];
			if (!due) break;
			w.timers = w.timers.filter((x) => x !== due);
			w.t = due.at;
			due.fn();
			await flush();
		}
		w.t = end;
		await flush();
	};
	w.key = (key, prevented) => w.keydown.slice().forEach((fn) => fn({ key, defaultPrevented: !!prevented }));
	w.node = () => mount.byClass('bsc-web__nudge')[0] || null;
	w.text = () => { const n = w.node(); return n ? n.byClass('bsc-web__nudge-text')[0].textContent : null; };
	w.saved = () => (KEY in store.data ? JSON.parse(store.data[KEY]) : null);
	w.env = env;
	w.doc = doc;
	w.ctl = nudge.start(env);
	return w;
}
const shown = async (w, ms) => { await w.advance(ms); await w.advance(100); };

(async () => {
	// Camino normal: tras la espera de entrada pregunta al servidor y muestra el texto del servidor tal cual.
	let w = page();
	assert.strictEqual(w.ctl.active, true);
	await w.advance(14999);
	assert.strictEqual(w.requests.length, 0, 'nunca al entrar');
	assert.strictEqual(w.node(), null);
	await shown(w, 1);
	assert.deepStrictEqual(w.requests, ['settled']);
	const card = w.node();
	assert.ok(card, 'aparece la invitación');
	assert.strictEqual(card.attrs['data-kind'], 'free_shipping');
	assert.strictEqual(w.text(), real.free_shipping.text, 'el monto sale del servidor');
	assert.ok(w.text().includes('$42.500'));
	const status = card.byClass('bsc-web__nudge-text')[0];
	assert.strictEqual(status.attrs.role, 'status', 'región de estado');
	const buttons = card.all((n) => n.tag === 'button');
	assert.deepStrictEqual(buttons.map((b) => b.attrs.type), ['button', 'button']);
	assert.strictEqual(buttons[0].textContent, real.free_shipping.action);
	assert.strictEqual(buttons[1].attrs['aria-label'], real.free_shipping.dismiss);
	assert.deepStrictEqual(w.saved(), { v: 1, shown: true }, 'solo la marca de una por sesión');
	assert.ok(wrote.every((k) => ATTRS.has(k)), 'atributos escritos: ' + wrote.join());
	assert.strictEqual(w.timers.length > 0, true);
	// El texto se escribe después de insertar la región, para que se anuncie.
	let early = page();
	await early.advance(15000);
	assert.strictEqual(early.node().byClass('bsc-web__nudge-text')[0].textContent, '', 'región vacía al insertarse');
	await early.advance(50);
	assert.strictEqual(early.text(), real.free_shipping.text);

	// Aceptar: abre el chat una vez y se va; no vuelve.
	buttons[0].click();
	assert.strictEqual(w.accepted, 1);
	assert.strictEqual(w.node(), null);
	await w.advance(600000);
	assert.strictEqual(w.requests.length, 1, 'no vuelve a preguntar');

	// Frecuencia: una por sesión. Tras descartarla con el botón, ni en esta página ni en las siguientes.
	w = page();
	await shown(w, 15000);
	w.node().all((n) => n.tag === 'button')[1].click();
	assert.strictEqual(w.node(), null);
	assert.deepStrictEqual(w.saved(), { v: 1, shown: true, dismissed: true });
	await w.advance(3600000);
	assert.strictEqual(w.requests.length, 1);
	for (const where of ['product', 'category', 'cart', 'home']) {
		const next = page({ store: w.store, page: where });
		assert.strictEqual(next.ctl.active, false, 'inerte en la sesión que ya la mostró: ' + where);
		assert.strictEqual(next.timers.length, 0, 'sin temporizadores');
		await next.advance(3600000);
		assert.strictEqual(next.requests.length, 0);
		assert.strictEqual(next.node(), null);
	}

	// Descartar con Escape: sin robar el foco, y los demás casos de la tecla no hacen nada.
	w = page();
	await shown(w, 15000);
	w.key('Enter'); w.key('Tab'); w.key('Escape', true);
	assert.ok(w.node(), 'otra tecla o un Escape ya atendido no la cierran');
	w.key('Escape');
	assert.strictEqual(w.node(), null, 'Escape la cierra');
	assert.strictEqual(w.keydown.length, 0, 'se retira el oyente de teclado');
	assert.deepStrictEqual(w.saved(), { v: 1, shown: true, dismissed: true });
	w.key('Escape');
	await w.advance(600000);
	assert.strictEqual(w.requests.length, 1);
	w = page();
	assert.strictEqual(w.keydown.length, 0, 'sin invitación no hay oyente de teclado');
	w.key('Escape');

	// Sin señal: el servidor no ofrece nada o lo ofrece mal formado → no hay invitación ni marca.
	const wrong = {
		'show:false': { show: false, reason: 'no_signal', kind: null, text: null, action: null, dismiss: null },
		'null': null,
		'texto': 'hola',
		'kind ajeno': Object.assign({}, real.free_shipping, { kind: 'discount' }),
		'sin texto': Object.assign({}, real.free_shipping, { text: '' }),
		'sin acción': Object.assign({}, real.free_shipping, { action: null }),
		'sin cierre': Object.assign({}, real.free_shipping, { dismiss: '' }),
		'marcado': Object.assign({}, real.free_shipping, { text: 'Te faltan $42.500 <img src=x onerror=alert(1)>' }),
		'control': Object.assign({}, real.free_shipping, { text: 'Te faltan $42.500\u202e' }),
		'marcador': Object.assign({}, real.free_shipping, { text: 'Te faltan {{amount}} para el envío' }),
		'muy largo': Object.assign({}, real.free_shipping, { text: 'Te faltan $42.500 ' + 'x'.repeat(300) }),
		'monto ausente': Object.assign({}, real.free_shipping, { text: 'Te faltan unos pesos para que tu envío sea gratis.' }),
		'show en texto': Object.assign({}, real.free_shipping, { show: 'true' }),
	};
	for (const [label, answer] of Object.entries(wrong)) {
		w = page();
		w.answer = () => answer;
		await shown(w, 15000);
		assert.strictEqual(w.node(), null, 'no se muestra: ' + label);
		assert.strictEqual(w.saved() && w.saved().shown, undefined, 'sin marca de mostrada: ' + label);
	}
	w = page({ page: 'home' }); w.reject = true;
	await shown(w, 15000);
	assert.strictEqual(w.node(), null, 'un fallo del servidor no muestra nada');
	await w.advance(600000);
	assert.strictEqual(w.requests.length, 1, 'ni insiste');

	// Canal apagado, páginas de pago y cuenta: nada se programa, nada se pregunta, nada se guarda.
	for (const opts of [{ enabled: false }, { page: 'checkout' }, { page: 'account' }, { page: 'order-received' }, { page: '' }]) {
		w = page(opts);
		assert.strictEqual(w.ctl.active, false, JSON.stringify(opts));
		assert.strictEqual(w.timers.length, 0);
		assert.strictEqual(w.keydown.length, 0);
		await w.advance(3600000);
		assert.strictEqual(w.requests.length, 0);
		assert.strictEqual(w.node(), null);
		assert.strictEqual(w.saved(), null, 'sin escrituras');
	}

	// Escribiendo: no aparece mientras la visitante escribe y espera a que pare.
	w = page(); w.typing = true;
	await w.advance(60000);
	assert.strictEqual(w.requests.length, 0, 'no pregunta ni muestra mientras escribe');
	assert.strictEqual(w.node(), null);
	w.typing = false;
	await shown(w, 2000);
	assert.strictEqual(w.requests.length, 1, 'una sola consulta aunque dos señales esperaran');
	assert.ok(w.node(), 'al dejar de escribir aparece');
	// Si empieza a escribir con la invitación a la vista, se retira y no vuelve.
	w.typing = true;
	await w.advance(1000);
	assert.strictEqual(w.node(), null, 'se retira al escribir');
	w.typing = false;
	await w.advance(600000);
	assert.strictEqual(w.node(), null, 'no vuelve');
	assert.strictEqual(w.requests.length, 1);
	// Escribir sin parar más allá de la vigencia de la señal: se descarta, sin preguntar.
	w = page({ cfg: { staleMs: 30000 } }); w.typing = true;
	await w.advance(300000);
	w.typing = false;
	await shown(w, 300000);
	assert.strictEqual(w.requests.length, 0);
	assert.strictEqual(w.node(), null);
	// La respuesta llega cuando ya escribe: no se muestra.
	w = page();
	let release;
	w.answer = () => new Promise((resolve) => { release = () => resolve(real.free_shipping); });
	await w.advance(15000);
	assert.strictEqual(w.requests.length, 1);
	w.typing = true;
	release();
	await w.advance(100);
	assert.strictEqual(w.node(), null, 'respuesta tardía con la visitante escribiendo');
	assert.strictEqual(w.saved() && w.saved().shown, undefined);

	// Panel de cookies abierto: no aparece, y si aparece el panel con la invitación a la vista, se retira.
	w = page(); w.panel = true;
	await w.advance(60000);
	assert.strictEqual(w.requests.length, 0);
	assert.strictEqual(w.node(), null);
	w.panel = false;
	await shown(w, 2000);
	assert.ok(w.node(), 'al cerrar el panel aparece');
	w.panel = true;
	await w.advance(1000);
	assert.strictEqual(w.node(), null, 'el panel tiene prioridad');

	// Chat abierto o pestaña oculta: tampoco.
	w = page(); w.chatOpen = true;
	await w.advance(60000);
	assert.strictEqual(w.requests.length, 0);
	w.chatOpen = false;
	await shown(w, 2000);
	assert.ok(w.node());
	w.chatOpen = true;
	await w.advance(1000);
	assert.strictEqual(w.node(), null, 'se retira al abrir el chat');
	w = page(); w.env.doc.hidden = true;
	await w.advance(60000);
	assert.strictEqual(w.requests.length, 0, 'pestaña oculta');
	w.env.doc.hidden = false;
	await shown(w, 2000);
	assert.ok(w.node());

	// Ronda 2 · foco en cualquier campo de la página (buscador, formularios) cuenta como escribir.
	const fieldOf = (tagName, extra) => Object.assign({ tagName }, extra || {});
	const fields = [fieldOf('INPUT', { type: 'search' }), fieldOf('INPUT', { type: 'text' }), fieldOf('INPUT'), fieldOf('INPUT', { type: 'email' }), fieldOf('TEXTAREA'), fieldOf('SELECT'), fieldOf('DIV', { isContentEditable: true })];
	for (const field of fields) {
		w = page();
		w.doc.activeElement = field;
		await w.advance(60000);
		assert.strictEqual(w.requests.length, 0, 'foco en ' + field.tagName + ' ' + (field.type || '') + ': no pregunta');
		assert.strictEqual(w.node(), null);
		w.doc.activeElement = null;
		await shown(w, 2000);
		assert.ok(w.node(), 'al salir del campo aparece');
		w.doc.activeElement = field;
		await w.advance(1000);
		assert.strictEqual(w.node(), null, 'se retira si el foco llega a ' + field.tagName);
		w.doc.activeElement = null;
		await w.advance(600000);
		assert.strictEqual(w.node(), null, 'no vuelve');
	}
	for (const field of [fieldOf('INPUT', { type: 'button' }), fieldOf('INPUT', { type: 'submit' }), fieldOf('INPUT', { type: 'checkbox' }), fieldOf('BUTTON'), fieldOf('A'), fieldOf('BODY'), null]) {
		w = page();
		w.doc.activeElement = field;
		await shown(w, 15000);
		assert.ok(w.node(), 'no cuenta como escribir: ' + (field ? field.tagName + ' ' + (field.type || '') : 'sin foco'));
	}

	// Ronda 2 · dos arranques sobre el mismo almacén no muestran dos avisos.
	w = page();
	const twin = nudge.start(w.env);
	await shown(w, 15000);
	assert.strictEqual(w.env.mount.byClass('bsc-web__nudge').length, 1, 'un solo aviso con dos arranques');
	assert.strictEqual(w.keydown.length, 1, 'un solo oyente de teclado');
	twin.stop();

	// Ronda 2 · si leer el almacén lanza, es inerte (aunque escribir funcione).
	const readFails = { data: {}, fail: false };
	w = page({ store: readFails, getFails: true });
	assert.strictEqual(w.ctl.active, false, 'getItem lanza: inerte');
	await w.advance(600000);
	assert.strictEqual(w.requests.length, 0);
	assert.strictEqual(w.node(), null);

	// Enfriamiento: tras actividad en el chat no aparece hasta pasar el enfriamiento.
	w = page();
	await w.advance(10000);
	w.ctl.activity();
	await w.advance(40000);
	assert.strictEqual(w.requests.length, 0, 'dentro del enfriamiento');
	assert.strictEqual(w.node(), null);
	await shown(w, 21000);
	assert.strictEqual(w.requests.length, 1, 'pasado el enfriamiento pregunta');
	assert.ok(w.t >= 70000, 'no antes de 10 s + 60 s: ' + w.t);
	assert.ok(w.node());
	// Otra actividad repetida alarga la espera, pero nunca se muestra dos veces.
	w = page();
	for (let i = 0; i < 5; i += 1) { w.ctl.activity(); await w.advance(20000); }
	assert.strictEqual(w.requests.length, 0, 'actividad continua: sigue en silencio');

	// Consentimiento: sin él, solo la espera de entrada (nada que observe a la visitante).
	for (const consent of ['unknown', 'denied']) {
		w = page({ page: 'product', consent });
		await shown(w, 15000);
		assert.deepStrictEqual(w.requests, ['settled'], 'la espera de entrada no necesita consentimiento (' + consent + ')');
		await w.advance(600000);
		assert.deepStrictEqual(w.requests, ['settled'], 'la permanencia no se mide sin consentimiento (' + consent + ')');
		assert.deepStrictEqual(Object.keys(w.saved()).sort(), ['shown', 'v'], 'solo la marca funcional');
	}
	// Con consentimiento, la permanencia en una ficha cuenta.
	w = page({ page: 'product' }); w.answer = (s) => (s === 'dwell' ? real.product_dwell : null);
	await w.advance(44999);
	assert.deepStrictEqual(w.requests, ['settled']);
	await shown(w, 1);
	assert.deepStrictEqual(w.requests, ['settled', 'dwell']);
	assert.strictEqual(w.node().attrs['data-kind'], 'product_dwell');
	assert.strictEqual(w.text(), real.product_dwell.text);
	// Retirar el consentimiento a medias cancela la señal y borra lo observado.
	w = page({ page: 'product' }); w.answer = () => null;
	await w.advance(20000);
	w.consent = 'denied';
	await w.advance(600000);
	assert.deepStrictEqual(w.requests, ['settled'], 'revocado: no hay permanencia');
	// Sin política de consentimiento (consent_required falso) la señal sí cuenta.
	w = page({ page: 'product', consentRequired: false, consent: 'unknown' }); w.answer = () => null;
	await w.advance(60000);
	assert.deepStrictEqual(w.requests, ['settled', 'dwell']);
	// Otras páginas no miden permanencia.
	w = page({ page: 'category' }); w.answer = () => null;
	await w.advance(60000);
	assert.deepStrictEqual(w.requests, ['settled']);

	// Vuelta al carrito: se recuerda en la sesión de la pestaña, solo con consentimiento.
	const session = { data: {}, fail: false };
	let step = page({ store: session, page: 'cart' }); step.answer = () => null;
	await step.advance(20000);
	assert.deepStrictEqual(step.requests, ['settled'], 'la primera vez no es una vuelta');
	assert.deepStrictEqual(step.saved(), { v: 1, cart_visited: true });
	step = page({ store: session, page: 'product' }); step.answer = () => null;
	assert.deepStrictEqual(step.saved(), { v: 1, cart_visited: true, cart_left: true });
	step = page({ store: session, page: 'cart' }); step.answer = (s) => (s === 'cart_return' ? real.cart_idle : null);
	await shown(step, 15000);
	assert.deepStrictEqual(step.requests, ['cart_return'], 'vuelta al carrito');
	assert.strictEqual(step.node().attrs['data-kind'], 'cart_idle');
	assert.strictEqual(step.text(), real.cart_idle.text);
	assert.deepStrictEqual(step.saved(), { v: 1, cart_visited: true, cart_left: true, shown: true });
	// Sin consentimiento no se recuerda nada del carrito y lo que había se borra.
	const seen = { data: { [KEY]: JSON.stringify({ v: 1, cart_visited: true, cart_left: true }) }, fail: false };
	step = page({ store: seen, page: 'cart', consent: 'denied' });
	step.answer = () => null;
	assert.deepStrictEqual(step.saved(), { v: 1 }, 'se borra lo observado');
	await step.advance(600000);
	assert.deepStrictEqual(step.requests, ['settled'], 'sin consentimiento no es una vuelta');
	const none = { data: {}, fail: false };
	step = page({ store: none, page: 'cart', consent: 'unknown' }); step.answer = () => null;
	assert.deepStrictEqual(step.saved(), { v: 1 }, 'sin consentimiento no se anota la visita');
	step = page({ store: none, page: 'home', consent: 'unknown' });
	assert.deepStrictEqual(step.saved(), { v: 1 });

	// Movimiento reducido: con la preferencia no hay animación; sin ella sí. Nunca sonido.
	w = page(); w.reduce = true;
	await shown(w, 15000);
	assert.ok(w.node(), 'con movimiento reducido igual se ofrece');
	assert.ok(!w.node().className.split(' ').includes('is-animated'), 'sin animación');
	w = page();
	await shown(w, 15000);
	assert.ok(w.node().className.split(' ').includes('is-animated'), 'con animación normal');
	w = page({ noMedia: true });
	await shown(w, 15000);
	assert.ok(!w.node().className.split(' ').includes('is-animated'), 'sin matchMedia no se anima');

	// Almacén no disponible: falla cerrado, sin invitación.
	w = page({ store: { data: {}, fail: true } });
	assert.strictEqual(w.ctl.active, false);
	await w.advance(600000);
	assert.strictEqual(w.requests.length, 0);
	assert.strictEqual(w.node(), null);
	// Almacén alterado: valores no esperados se ignoran sin romper.
	for (const raw of ['no json', '[]', '{"v":2,"shown":true}', '{"v":1,"shown":"yes"}', '{"v":1,"shown":1}', 'null']) {
		w = page({ store: { data: { [KEY]: raw }, fail: false } });
		assert.strictEqual(w.ctl.active, true, 'estado alterado ignorado: ' + raw);
	}
	w = page({ store: { data: { [KEY]: '{"v":1,"shown":true}' }, fail: false } });
	assert.strictEqual(w.ctl.active, false, 'estado válido de una invitación ya mostrada');

	// Detener: retira todo.
	w = page();
	await shown(w, 15000);
	w.ctl.stop();
	assert.strictEqual(w.node(), null);
	assert.strictEqual(w.timers.length, 0);
	assert.strictEqual(w.keydown.length, 0);

	// La fuente: sin HTML, sin estilos, sin foco, sin sonido, sin red, sin almacenamiento persistente.
	const source = fs.readFileSync(file, 'utf8');
	const code = source.replace(/^\s*(\/\*\*?|\*|\/\/).*$/gm, '');
	for (const word of ['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', '.style', "'style'", 'onclick', 'srcdoc',
		'.focus(', 'Audio', '.play(', 'vibrate', 'localStorage', 'document.cookie', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'gtag', 'fbq', 'dataLayer', 'Math.random']) {
		assert.ok(!code.includes(word), 'la fuente usa ' + word);
	}
	console.log('CX03 JS OK');
})().catch((error) => { console.error(error); process.exit(1); });
JS;
$node  = 'node';
$probe = @proc_open( array( $node, '--version' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
if ( ! is_resource( $probe ) ) {
	echo "CX03 JS OMITIDA: node no está disponible en PATH\n";
} else {
	stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	proc_close( $probe );
	$env     = array( 'CX03_DECISIONS' => json_encode( $wires, JSON_THROW_ON_ERROR ) ) + getenv();
	$process = proc_open( array( $node, '-', $root . '/assets/js/widget-nudge.js' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $io, null, $env );
	check_cx03( is_resource( $process ), 'no se pudo iniciar node' );
	fwrite( $io[0], $harness );
	fclose( $io[0] );
	$out  = stream_get_contents( $io[1] );
	$err  = stream_get_contents( $io[2] );
	$code = proc_close( $process );
	check_cx03( 0 === $code && str_contains( $out, 'CX03 JS OK' ), 'widget-nudge.js: ' . trim( $err . $out ) );
	echo $out;
}
echo "CX03 OK\n";

<?php
/**
 * Pruebas de tarjetas de producto y respuestas rápidas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Meta\InteractiveCodec;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/src/Domain/Sales/Money.php';
require_once $root . '/src/Domain/Sales/ProductOffer.php';
require_once $root . '/src/Domain/Inbox/RichMessage.php';
require_once $root . '/src/Ports/RichEncoder.php';
require_once $root . '/src/Infrastructure/Meta/InteractiveCodec.php';

/**
 * Verifica una condición de la suite.
 *
 * @param bool   $condition Resultado esperado.
 * @param string $label     Caso que se comprueba.
 * @throws RuntimeException Si falla la condición.
 */
function check_cx01( bool $condition, string $label = '' ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'CX01: ' . $label );
	}
}

/**
 * Comprueba que una operación se rechaza con el código esperado.
 *
 * @param callable $run   Operación.
 * @param string   $code  Código del rechazo.
 * @param string   $label Caso que se comprueba.
 * @throws RuntimeException Si no se rechaza.
 */
function reject_cx01( callable $run, string $code, string $label ): void {
	try {
		$run();
	} catch ( InvalidArgumentException $error ) {
		check_cx01( $code === $error->getMessage(), $label . ' (código ' . $error->getMessage() . ')' );
		return;
	}
	throw new RuntimeException( 'CX01: se aceptó ' . $label );
}

$hosts  = array( 'tienda.test' );
$codec  = new InteractiveCodec();
$offer  = static fn( bool $available = true, int $cents = 6990000, string $label = 'Espuma limpiadora 125 ml' ): ProductOffer => new ProductOffer( 7, null, null, 'bodega', $available, new Money( $cents, 'COP' ), $label, 'https://tienda.test/producto/espuma/' );
$image  = 'https://tienda.test/wp-content/uploads/espuma.jpg';
$card   = static fn( ?string $img = null, ?ProductOffer $o = null ): array => RichMessage::card_from_offer( $o ?? $offer(), $img ?? $image );
$replies = array(
	array( 'key' => 'add', 'title' => 'Agregar a la bolsa' ),
	array( 'key' => 'other', 'title' => 'Ver otro tamaño' ),
);
$build = static fn( ?array $c, array $r, string $text = '¿Te lo agrego a la bolsa?' ) => RichMessage::build( 'm1', $text, $c, $r, $hosts );

$scenarios = static function () use ( $hosts, $codec, $offer, $image, $card, $replies, $build ): void {
	// Camino normal: la misma oferta en tres formatos.
	$message = $build( $card(), $replies );
	check_cx01( 'Espuma limpiadora 125 ml' === $message->card['name'] && '$69.900' === $message->card['price'] && $message->card['available'], 'tarjeta normal' );
	check_cx01( 'https://tienda.test/producto/espuma/' === $message->card['url'] && $image === $message->card['image'], 'tarjeta con enlace e imagen propios' );

	$wa = $codec->encode( $message, 'whatsapp' );
	check_cx01( 'interactive' === $wa['kind'] && 1 === count( $wa['messages'] ), 'whatsapp interactivo' );
	$body = $wa['messages'][0];
	check_cx01( 'interactive' === $body['type'] && 'button' === $body['interactive']['type'] && ! isset( $body['to'] ), 'whatsapp: forma sin destinatario' );
	check_cx01( 'image' === $body['interactive']['header']['type'] && $image === $body['interactive']['header']['image']['link'], 'whatsapp: imagen' );
	check_cx01( str_contains( $body['interactive']['body']['text'], '$69.900' ) && str_contains( $body['interactive']['body']['text'], 'https://tienda.test/producto/espuma/' ), 'whatsapp: precio y enlace' );
	check_cx01( strlen( $body['interactive']['body']['text'] ) <= 1024, 'whatsapp: cuerpo' );
	$buttons = $body['interactive']['action']['buttons'];
	check_cx01( 2 === count( $buttons ) && 'reply' === $buttons[0]['type'] && 'rm:m1:add' === $buttons[0]['reply']['id'] && 'Agregar a la bolsa' === $buttons[0]['reply']['title'], 'whatsapp: botones' );

	$ig = $codec->encode( $message, 'instagram' );
	check_cx01( 'interactive' === $ig['kind'] && 2 === count( $ig['messages'] ), 'instagram: pregunta y tarjeta' );
	check_cx01( '¿Te lo agrego a la bolsa?' === $ig['messages'][0]['message']['text'] && ! isset( $ig['messages'][0]['message']['quick_replies'] ), 'instagram: la pregunta va sola' );
	$element = $ig['messages'][1]['message']['attachment']['payload']['elements'][0];
	check_cx01( 'generic' === $ig['messages'][1]['message']['attachment']['payload']['template_type'] && 'Espuma limpiadora 125 ml' === $element['title'] && '$69.900' === $element['subtitle'] && $image === $element['image_url'], 'instagram: plantilla genérica' );
	check_cx01( 'rm:m1:other' === $ig['messages'][1]['message']['quick_replies'][1]['payload'] && 'text' === $ig['messages'][1]['message']['quick_replies'][1]['content_type'], 'instagram: respuestas rápidas' );

	$web = $codec->encode( $message, 'web' );
	check_cx01( 'web' === $web['kind'] && 'rich' === $web['messages'][0]['type'] && 'rm:m1:add' === $web['messages'][0]['replies'][0]['id'], 'web: tarjeta' );
	check_cx01( '$69.900' === $web['messages'][0]['card']['price'] && str_contains( $web['messages'][0]['text'], 'Espuma limpiadora 125 ml' ), 'web: precio y texto de respaldo' );

	// Degradación a texto: canal sin soporte y mensaje sin nada accionable.
	$text = $codec->encode( $message, 'sms' );
	check_cx01( 'text' === $text['kind'] && 'text' === $text['messages'][0]['type'] && $message->to_text() === $text['messages'][0]['body'], 'canal sin soporte degrada a texto' );
	check_cx01( str_contains( $text['messages'][0]['body'], '$69.900' ) && str_contains( $text['messages'][0]['body'], 'https://tienda.test/producto/espuma/' ) && str_contains( $text['messages'][0]['body'], 'Ver otro tamaño' ), 'texto equivalente' );
	$plain = $codec->encode( $build( null, array() ), 'whatsapp' );
	check_cx01( 'text' === $plain['kind'] && 'text' === $plain['messages'][0]['type'], 'sin tarjeta ni botones: texto' );
	$no_card = $codec->encode( $build( null, $replies ), 'whatsapp' );
	check_cx01( 'button' === $no_card['messages'][0]['interactive']['type'] && ! isset( $no_card['messages'][0]['interactive']['header'] ), 'solo respuestas rápidas' );
	$link_only = $codec->encode( $build( $card(), array() ), 'whatsapp' );
	check_cx01( 'cta_url' === $link_only['messages'][0]['interactive']['type'] && 'Ver producto' === $link_only['messages'][0]['interactive']['action']['parameters']['display_text'], 'tarjeta sin botones: enlace' );

	// Límites de Meta: se rechazan antes del envío.
	reject_cx01( static fn() => $build( $card(), array( array( 'key' => 'a', 'title' => 'Uno' ), array( 'key' => 'b', 'title' => 'Dos' ), array( 'key' => 'c', 'title' => 'Tres' ), array( 'key' => 'd', 'title' => 'Cuatro' ) ) ), 'invalid_replies', 'cuatro botones' );
	reject_cx01( static fn() => $build( $card(), array( array( 'key' => 'a', 'title' => 'Un título de veintiún c' ) ) ), 'invalid_replies', 'título de 21 caracteres' );
	$three = array( array( 'key' => 'a', 'title' => 'ñandú ñandú ñandú ñan' ), array( 'key' => 'b', 'title' => 'Dos' ), array( 'key' => 'c', 'title' => 'Tres' ) );
	reject_cx01( static fn() => $build( $card(), $three ), 'invalid_replies', '21 caracteres con tildes' );
	$three[0]['title'] = 'ñandú ñandú ñandú ña';
	check_cx01( 3 === count( $build( $card(), $three )->replies ), 'tres botones de 20 caracteres caben' );
	reject_cx01( static fn() => $build( $card(), array( array( 'key' => 'a', 'title' => 'Uno' ), array( 'key' => 'a', 'title' => 'Dos' ) ) ), 'invalid_replies', 'clave repetida' );
	reject_cx01( static fn() => $build( $card(), array( array( 'key' => 'A b', 'title' => 'Uno' ) ) ), 'invalid_replies', 'clave libre' );
	reject_cx01( static fn() => $build( $card(), array( array( 'key' => 'a', 'title' => '' ) ) ), 'invalid_replies', 'título vacío' );
	reject_cx01( static fn() => $build( $card( null, $offer( true, 6990000, str_repeat( 'N', 81 ) ) ), array() ), 'invalid_card', 'nombre de 81 caracteres' );
	$long = str_repeat( 'a', 500 );
	$fat  = RichMessage::build( 'm1', $long, array( 'name' => str_repeat( 'N', 80 ), 'price' => new Money( 6990000, 'COP' ), 'available' => true, 'url' => 'https://tienda.test/' . str_repeat( 'u', 470 ), 'image' => null ), $replies, $hosts );
	reject_cx01( static fn() => $codec->encode( $fat, 'whatsapp' ), 'channel_limit', 'cuerpo de WhatsApp sobre 1024' );
	check_cx01( 'text' === $codec->encode( $fat, 'sms' )['kind'], 'el mismo mensaje sí cabe como texto' );

	// URL e imagen: solo el dominio propio.
	foreach ( array( 'https://evil.test/p/', 'http://tienda.test/p/', 'https://tienda.test@evil.test/p/', 'https://evil.test/https://tienda.test/', 'javascript:alert(1)', 'https://tienda.test:8443/p/', 'https://tienda.test/p/#x', "https://tienda.test/p/\n", 'https://sub.tienda.test/p/', '//tienda.test/p/' ) as $url ) {
		$bad = array( 'name' => 'X', 'price' => null, 'available' => true, 'url' => $url, 'image' => null );
		reject_cx01( static fn() => $build( $bad, array() ), 'invalid_card', 'URL ' . $url );
	}
	foreach ( array( 'https://evil.test/a.jpg', 'http://tienda.test/a.jpg', 'https://tienda.test/a.svg', 'data:image/png;base64,AAAA', 'https://tienda.test/a.jpg" onerror="x' ) as $img ) {
		$foreign = $build( $card( $img ), $replies );
		check_cx01( null === $foreign->card['image'], 'imagen ajena descartada: ' . $img );
		$sent = $codec->encode( $foreign, 'whatsapp' )['messages'][0]['interactive'];
		check_cx01( ! isset( $sent['header'] ) && 'button' === $sent['type'], 'sin imagen no hay cabecera' );
		check_cx01( ! isset( $codec->encode( $foreign, 'instagram' )['messages'][1]['message']['attachment']['payload']['elements'][0]['image_url'] ), 'instagram sin imagen' );
	}
	reject_cx01( static fn() => RichMessage::build( 'm1', 'Hola', $card(), array(), array() ), 'invalid_message', 'sin dominios propios' );

	// Precio ausente y producto agotado.
	$free = RichMessage::build( 'm2', '¿Quieres ver el producto?', array( 'name' => 'Crema', 'price' => null, 'available' => true, 'url' => 'https://tienda.test/crema/', 'image' => null ), $replies, $hosts );
	check_cx01( null === $free->card['price'], 'precio ausente' );
	$sent_free = $codec->encode( $free, 'whatsapp' )['messages'][0]['interactive']['body']['text'];
	check_cx01( ! str_contains( $sent_free, '$' ) && str_contains( $sent_free, 'Precio por confirmar' ), 'precio ausente no se inventa' );
	check_cx01( 'Precio por confirmar' === $codec->encode( $free, 'instagram' )['messages'][1]['message']['attachment']['payload']['elements'][0]['subtitle'], 'instagram: precio ausente' );
	$sold = $build( $card( null, $offer( false ) ), $replies, '¿Te muestro una alternativa?' );
	$sold_body = $codec->encode( $sold, 'whatsapp' )['messages'][0]['interactive']['body']['text'];
	check_cx01( ! $sold->card['available'] && str_contains( $sold_body, 'Agotado' ) && ! str_contains( $sold_body, '$69.900' ), 'agotado no muestra precio' );
	$sold_ig = $codec->encode( $sold, 'instagram' )['messages'][1]['message']['attachment']['payload']['elements'][0];
	check_cx01( 'Agotado' === $sold_ig['subtitle'] && ! isset( $sold_ig['buttons'] ), 'agotado sin acción de compra en Instagram' );
	check_cx01( 'text' === $codec->encode( $build( $card( null, $offer( false ) ), array() ), 'whatsapp' )['kind'], 'agotado sin botones: texto, sin enlace de compra' );
	check_cx01( false === $codec->encode( $sold, 'web' )['messages'][0]['card']['available'] && null === $codec->encode( $sold, 'web' )['messages'][0]['card']['price'], 'agotado en web' );

	// Texto malicioso: se rechaza, no se limpia a medias.
	foreach ( array( '<img src=x onerror=alert(1)>', '<script>alert(1)</script>', 'Crema [[price:9]]', 'Crema {{x}}', "Crema\u{202E}", "Crema\nnueva línea", "Crema\u{0000}", '  ', "\xC3\x28" ) as $name ) {
		$bad = array( 'name' => $name, 'price' => null, 'available' => true, 'url' => 'https://tienda.test/x/', 'image' => null );
		reject_cx01( static fn() => $build( $bad, array() ), 'invalid_card', 'nombre ' . bin2hex( $name ) );
		reject_cx01( static fn() => $build( null, array( array( 'key' => 'a', 'title' => $name ) ) ), 'invalid_replies', 'botón ' . bin2hex( $name ) );
		reject_cx01( static fn() => $build( null, array(), $name ), 'invalid_message', 'texto ' . bin2hex( $name ) );
	}
	reject_cx01( static fn() => RichMessage::build( 'm 1', 'Hola', null, array(), $hosts ), 'invalid_message', 'referencia libre' );
	reject_cx01( static fn() => RichMessage::build( 'm1', 'Hola', array( 'name' => 'X', 'price' => '$1', 'available' => true, 'url' => 'https://tienda.test/x/', 'image' => null ), array(), $hosts ), 'invalid_card', 'precio escrito a mano' );
	reject_cx01( static fn() => RichMessage::build( 'm1', 'Hola', array( 'name' => 'X', 'available' => true, 'url' => 'https://tienda.test/x/', 'image' => null, 'extra' => 1 ), array(), $hosts ), 'invalid_card', 'campo ajeno' );

	// Identificador de respuesta rápida: el servidor valida; nada se interpreta como texto libre.
	check_cx01( 'add' === $message->resolve( 'rm:m1:add' ) && 'other' === $message->resolve( 'rm:m1:other' ), 'identificadores válidos' );
	foreach ( array( 'rm:m2:add', 'rm:m1:buy', 'rm:m1:ADD', 'rm:m1:add ', ' rm:m1:add', 'rm:m1:add:x', 'add', 'Agregar a la bolsa', 'agregar a la bolsa', '', 'rm:m1:', 'rm::add', "rm:m1:add\0", 'rm:m1:add;DROP', str_repeat( 'a', 5000 ), 'rm:m1:../../add', 'RM:M1:ADD' ) as $forged ) {
		check_cx01( null === $message->resolve( $forged ), 'identificador manipulado rechazado: ' . bin2hex( $forged ) );
	}
	check_cx01( null === $build( $card(), array() )->resolve( 'rm:m1:add' ), 'mensaje sin botones no resuelve nada' );
};

$scenarios();
$scenarios();

// El widget: DOM mínimo en node. Sin node se anota el motivo y la parte JS no se da por aprobada.
$web_payload = $codec->encode( $build( $card(), $replies ), 'web' )['messages'][0];
$harness     = <<<'JS'
const assert = require('assert');
const fs = require('fs');
const file = process.argv[process.argv.length - 1];
const payload = JSON.parse(process.env.CX01_PAYLOAD);
const ATTRS = new Set(['href', 'rel', 'target', 'src', 'alt', 'loading', 'type', 'role', 'aria-label']);
const wrote = [];
class Fake {
	constructor(tag) { this.tag = tag; this.children = []; this.attrs = {}; this.listeners = {}; this.className = ''; this.text = ''; this.disabled = false; }
	set textContent(v) { this.text = String(v); this.children = []; }
	get textContent() { return this.text + this.children.map((c) => c.textContent).join(''); }
	set innerHTML(v) { throw new Error('innerHTML'); }
	set outerHTML(v) { throw new Error('outerHTML'); }
	insertAdjacentHTML() { throw new Error('insertAdjacentHTML'); }
	get style() { throw new Error('style'); }
	appendChild(c) { this.children.push(c); return c; }
	setAttribute(k, v) { wrote.push(k); this.attrs[k] = String(v); }
	addEventListener(n, f) { (this.listeners[n] = this.listeners[n] || []).push(f); }
	click() { (this.listeners.click || []).forEach((f) => f()); }
	find(tag, out) { out = out || []; if (this.tag === tag) out.push(this); this.children.forEach((c) => c.find(tag, out)); return out; }
}
const doc = { createElement: (t) => new Fake(t) };
const cards = require(file);
assert.strictEqual(globalThis.BSCWebCards, cards, 'se expone en el ámbito global');
const ORIGIN = 'https://tienda.test';
const clone = (o) => JSON.parse(JSON.stringify(o));
const picks = [];
const draw = (m) => cards.render(doc, ORIGIN, m, (id) => picks.push(id));

// Camino normal: la tarjeta del servidor.
let node = draw(payload);
assert.ok(node, 'tarjeta normal');
assert.strictEqual(node.find('a').length, 1);
assert.strictEqual(node.find('a')[0].attrs.href, 'https://tienda.test/producto/espuma/');
assert.strictEqual(node.find('a')[0].textContent, 'Espuma limpiadora 125 ml');
assert.strictEqual(node.find('a')[0].attrs.rel, 'noopener noreferrer');
assert.strictEqual(node.find('img')[0].attrs.src, payload.card.image);
assert.ok(node.textContent.includes('$69.900'));
const buttons = node.find('button');
assert.deepStrictEqual(buttons.map((b) => b.textContent), ['Agregar a la bolsa', 'Ver otro tamaño']);
buttons[0].click();
buttons[1].click();
assert.deepStrictEqual(picks, ['rm:m1:add'], 'solo envía el identificador, una vez');
assert.ok(buttons.every((b) => b.disabled), 'tras elegir se bloquean');
assert.ok(wrote.every((k) => ATTRS.has(k)), 'atributos escritos: ' + wrote.join());

// Enlace e imagen ajenos o peligrosos.
for (const url of ['https://evil.test/p/', 'javascript:alert(1)', 'https://tienda.test@evil.test/', 'https://tienda.test/p/#x', 'https://user:pw@tienda.test/p/', '', null, 5, 'https://tienda.test/p/ x']) {
	const m = clone(payload); m.card.url = url;
	node = draw(m);
	assert.ok(node, 'degrada a texto');
	assert.strictEqual(node.find('a').length, 0, 'sin enlace para ' + url);
	assert.strictEqual(node.find('button').length, 0, 'sin botones si la tarjeta es inválida');
	assert.ok(node.textContent.includes('¿Te lo agrego a la bolsa?') && !node.textContent.includes('evil'), 'solo la pregunta');
}
for (const image of ['https://evil.test/a.jpg', 'data:image/png;base64,AAAA', 'https://tienda.test/a.svg', 'javascript:1', 'https://tienda.test/a.jpg"onerror="x']) {
	const m = clone(payload); m.card.image = image;
	node = draw(m);
	assert.strictEqual(node.find('img').length, 0, 'sin imagen para ' + image);
	assert.strictEqual(node.find('a').length, 1, 'la tarjeta sigue');
}

// Texto malicioso: queda como texto, nunca como nodo.
for (const bad of ['<img src=x onerror=alert(1)>', '<script>alert(1)</script>', 'Crema [[price:1]]', 'Crema\u202E']) {
	const m = clone(payload); m.card.name = bad;
	node = draw(m);
	assert.strictEqual(node.find('a').length, 0, 'nombre rechazado ' + bad);
	assert.strictEqual(node.find('img').length, 0);
	assert.strictEqual(node.find('script').length, 0);
}
const markup = clone(payload); markup.question = '<b>hola</b>'; markup.text = '<b>hola</b>';
assert.strictEqual(draw(markup), null, 'pregunta con marcado y sin respaldo válido');
const scripted = clone(payload); scripted.card.price = '<img>';
assert.ok(draw(scripted).textContent.includes('Precio por confirmar'), 'precio con marcado no se muestra');

// Respuestas rápidas: cerradas.
const mutate = (fn) => { const m = clone(payload); fn(m); return draw(m).find('button').length; };
assert.strictEqual(mutate((m) => { m.replies.push({ id: 'rm:m1:a', title: 'Uno' }, { id: 'rm:m1:b', title: 'Dos' }); }), 0, 'más de 3');
assert.strictEqual(mutate((m) => { m.replies[0].title = 'Un título de veintiún c'; }), 0, 'título largo');
assert.strictEqual(mutate((m) => { m.replies[0].id = 'Agregar a la bolsa'; }), 0, 'identificador libre');
assert.strictEqual(mutate((m) => { m.replies[1].id = 'rm:m1:ADD'; }), 0, 'identificador fuera de formato');
assert.strictEqual(mutate((m) => { m.replies = 'x'; }), 0, 'lista inválida');
assert.strictEqual(mutate((m) => { m.replies[0].title = '<b>x</b>'; }), 0, 'título con marcado');
assert.strictEqual(mutate((m) => { delete m.replies; }), 0, 'sin respuestas');

// Precio ausente y agotado.
const free = clone(payload); free.card.price = null;
assert.ok(draw(free).textContent.includes('Precio por confirmar') && !draw(free).textContent.includes('$'));
const sold = clone(payload); sold.card.available = false; sold.card.price = null;
assert.ok(draw(sold).textContent.includes('Agotado'));

// Formas inválidas.
for (const bad of [null, undefined, 'texto', 5, [], {}, { type: 'text', text: 'x' }, { type: 'rich' }]) assert.strictEqual(draw(bad), null);

// La fuente no usa nada inseguro.
const source = fs.readFileSync(file, 'utf8');
for (const word of ['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', '.style', "'style'", 'onclick', 'srcdoc']) {
	assert.ok(!source.replace(/^\s*(\/\*\*?|\*|\/\/).*$/gm, '').includes(word), 'la fuente usa ' + word);
}
console.log('CX01 JS OK');
JS;
$node = 'node';
$probe = @proc_open( array( $node, '--version' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
if ( ! is_resource( $probe ) ) {
	echo "CX01 JS OMITIDA: node no está disponible en PATH\n";
} else {
	stream_get_contents( $pipes[1] );
	stream_get_contents( $pipes[2] );
	proc_close( $probe );
	$env     = array( 'CX01_PAYLOAD' => json_encode( $web_payload, JSON_THROW_ON_ERROR ) ) + getenv();
	$process = proc_open( array( $node, '-', $root . '/assets/js/widget-cards.js' ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $io, null, $env );
	check_cx01( is_resource( $process ), 'no se pudo iniciar node' );
	fwrite( $io[0], $harness );
	fclose( $io[0] );
	$out  = stream_get_contents( $io[1] );
	$err  = stream_get_contents( $io[2] );
	$code = proc_close( $process );
	check_cx01( 0 === $code && str_contains( $out, 'CX01 JS OK' ), 'widget-cards.js: ' . trim( $err . $out ) );
	echo $out;
}
echo "CX01 OK\n";

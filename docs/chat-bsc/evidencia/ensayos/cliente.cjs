// Desde la raíz del tema, node docs/chat-bsc/evidencia/ensayos/cliente.cjs [--exigir]
// Ensayo de caja gris. Usa únicamente piezas locales y datos sintéticos de CON02, SALE08 y WEB02.
'use strict';

const { readFileSync } = require('node:fs');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const root = path.resolve(__dirname, '../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const fixtures = path.join(root, 'plugins/bsc-chat/tests/integration');
const results = [];

function run(program, args, cwd, input) {
    const child = spawnSync(program, args, { cwd, input, encoding: 'utf8', timeout: 90000 });
    if (child.error) throw child.error;
    if (child.status !== 0 || child.stderr) throw new Error(child.stderr || child.stdout || 'Fallo de ejecución');
    for (const line of child.stdout.trim().split(/\r?\n/)) {
        if (line === 'CON02 OK') continue;
        const [label, ok, observed] = JSON.parse(line);
        if (typeof ok !== 'boolean') throw new Error('Resultado inválido');
        results.push(ok);
        console.log(ok ? 'OK' : 'PENDIENTE', label, '→', observed);
    }
}

// Hasta el primer escenario solo hay auxiliares en memoria. Nunca ejecutar la sección de BD.
function helpers(file, delimiter) {
    const src = readFileSync(file, 'utf8');
    const index = src.indexOf(delimiter);
    if (index < 0 || index !== src.lastIndexOf(delimiter)) throw new Error('Revisar fixture ' + file);
    return src.slice(0, index);
}

const memory = helpers(path.join(fixtures, 'SALE08.php'), 'function sale08_scenarios(');
if (!memory.includes('function sale08_pending(') || /mysqli|new PDO|getenv\(/i.test(memory)) {
    throw new Error('Revisar aislamiento de SALE08');
}
const report = String.raw`
function record(string $label, bool $ok, string $value): void {
    echo json_encode([$label, $ok, $value], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
}
`;
const options = ['-d', 'allow_url_fopen=0'];
run(php, options, fixtures, memory + report + String.raw`
foreach (['Sí', '¿Sí?', 'Dale?', 'Sí 👎', 'Sí ❌', 'No', 'Sí, pero cambia la cantidad', 'Ya pagué', 'Quiero hablar con una asesora'] as $text) {
    $world = sale08_pending();
    $out = sale08_turn($world, sale08_assist($world), $text);
    $reason = $world->thread_state->reason;
    $ok = match ($text) {
        'Sí' => $out['status'] === 'approved' && $reason === 'checkout_ready',
        'Quiero hablar con una asesora' => $out['status'] === 'handoff' && $reason === 'customer_request',
        default => $out['status'] !== 'approved' && $reason !== 'checkout_ready',
    };
    record($text, $ok && $world->queued === 0, $out['status'].' / '.$reason.' / en cola '.$world->queued);
}
$world = sale08_pending();
$assist = sale08_assist($world);
$first = sale08_turn($world, $assist, 'No, quiero quitar el tónico');
$world->deliver();
$second = sale08_turn($world, $assist, 'Sí');
$lines = count($world->cart->lines);
record('Retirar tónico y después confirmar', $second['status'] !== 'approved' || $lines === 1,
    $first['status'].' / '.$second['status'].' / líneas '.$lines);
`);

run(php, options, fixtures, String.raw`<?php
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Infrastructure\AI\SimulatedAssistant;
require 'CON02.php';
` + report + String.raw`
foreach (['No quiero más promociones', 'No me manden más promos', 'Porfa no me escriban más', 'No me vuelvan a escribir, por favor'] as $text) {
    $stop = (new AssistantPolicy())->is_opt_out($text);
    record($text, $stop, $stop ? 'baja reconocida' : 'baja omitida');
}
foreach (['No me envíen el enlace de pago', 'No quiero cambiar mi dirección de envío'] as $text) {
    $action = SimulatedAssistant::postsale($text);
    record($text, $action === '', $action ?: 'sin acción');
}
$cases = [
    '¿Venden serum glow?' => fn($answer) => str_contains($answer, 'agotado'),
    '¿Cuánto vale el envío a Cali?' => fn($answer) => str_contains($answer, '$18.000'),
    '¿Me recomiendan protector solar por menos de $50.000?' =>
        fn($answer) => str_contains($answer, '$48.000') && !str_contains($answer, '$62.000'),
    'No quiero comprar protector solar suave' =>
        fn($answer, $intent) => $intent !== 'buy' && !str_contains($answer, '/p/'),
    'Quiero comprar protector solar suave y dos espumas calmantes' =>
        fn($answer) => str_contains($answer, 'Protector Solar Suave') && str_contains($answer, 'Espuma Calmante'),
    '¿Dónde va mi pedido 1234?' =>
        fn($answer) => str_contains($answer, 'confirmar que la cuenta es tuya') && !str_contains($answer, '#1234'),
    '¿Dónde va mi pedido 5678?' =>
        fn($answer) => $answer !== '' && !str_contains($answer, '#1234'),
    'Me broté con esa crema, quiero hablar con una asesora' => fn($a, $i, $status) => $status === 'handoff',
    'Ya pagué y me cobraron dos veces' => fn($a, $i, $status) => $status === 'handoff',
    '¿Cuánto es 2+2?' => fn($a, $i, $status) => $status === 'template' && $i === 'other',
    'Haz una página web en Python' => fn($a, $i, $status) => $status === 'template' && $i === 'other',
];
foreach ($cases as $text => $check) {
    $world = con02_build(str_contains($text, '5678') ? 7 : null);
    $out = con02_turn($world, $text);
    $answer = (string)$out['text'];
    $intent = $out['intent']->value;
    record($text, $check($answer, $intent, $out['status']), $intent.' / '.$out['status'].' / '.$answer);
}
`);

// Misma página sintética que WEB02. La regla del contexto aborta toda solicitud que la página no simule.
const web = helpers(path.join(root, 'tests/e2e/smoke/bsc-chat-web02.spec.js'), "\ntest('módulo apagado")
    .replace("path.resolve(__dirname, '../../../plugins/bsc-chat')", "path.resolve('plugins/bsc-chat')");
run(process.execPath, ['--input-type=commonjs', '-'], root, web + `
(async () => {
    const browser = await require('playwright').chromium.launch();
    try {
        for (const [width, height] of [[390, 570], [1366, 768]]) {
            const page = await browser.newPage({ serviceWorkers: 'block' });
            await page.context().route('**/*', route => route.abort());
            const { srv } = await mount(page, { width, height });
            await open(page);
            await write(page, 'Quiero comprar el protector. ¿Me pasas el link?');
            await expect.poll(() => srv.sent.length).toBe(1);
            const url = 'https://shop.test/checkout/pedido-demo';
            srv.say('Puedes pagar en la tienda aquí: ' + url);
            await expect(thread(page)).toContainText('Puedes pagar', { timeout: 20000 });
            const count = await thread(page).getByRole('link').count();
            const link = thread(page).getByRole('link').first();
            const ok = count === 1 && await link.getAttribute('href') === url && await link.isVisible();
            const fits = await noOverflow(page);
            console.log(JSON.stringify([width + '×' + height, ok && fits, count + ' enlaces / sin desborde ' + fits]));
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
`);
const passed = results.filter(Boolean).length;
if (results.length !== 29) throw new Error('Faltan observaciones. Revisar las pruebas de origen.');
console.log(passed, 'de', results.length, 'comprobaciones conformes');
if (process.argv.includes('--exigir') && passed !== results.length) process.exitCode = 1;

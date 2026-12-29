// Desde la raíz del tema, node docs/chat-bsc/evidencia/ensayos/cliente.cjs [--exigir]
// Ensayo de caja gris. Datos locales de CON02 y SALE08, turnos VENTA y checkout seguro de VENTA06.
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

// Reproduce la frase original en el proceso que ahora la atiende. Los auxiliares
// antiguos no aplican el presupuesto, el carrito por versiones ni el pedido exacto.
function sales(number, scenario) {
    const file = path.join(fixtures, 'VENTA0' + number + '.php');
    const stop = number === 7 ? 'function v7_cases(' : 'function v' + number + '_scenarios(';
    let input = helpers(file, stop);
    if (number === 4) {
        const start = input.indexOf('final class V4Db {');
        const end = input.indexOf('function v4_memory(');
        if (start < 0 || end < start) throw new Error('Revisar aislamiento de VENTA04');
        input = input.slice(0, start) + input.slice(end);
    }
    if (/mysqli|new PDO|getenv\(/i.test(input)) throw new Error('Revisar aislamiento de ' + file);
    run(php, options, fixtures, input + report + scenario);
}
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
`);

sales(3, String.raw`
$world = new V3World(v3_data());
$turn = v3_process($world);
v3_say($world, $turn, V3_ACEITE.' y '.V3_TONICO);
$start = count($world->cart->lines);
v3_say($world, $turn, 'No, quiero quitar el tónico');
v3_say($world, $turn, 'Sí');
$approval = 'Selección aprobada por la clienta · cotización cart-1 v';
record('Retirar tónico y después confirmar', $start === 2 && $world->bag() === 'cart-1:2:1/SIM-LUM-01-100MLx2@6110000'
    && $world->events($approval.'1') === 0 && $world->events($approval.'2') === 1, $world->bag());
$world = new V3World(v3_data());
$text = 'Quiero comprar protector solar suave y dos espumas calmantes';
$out = v3_say($world, v3_process($world), $text);
$answer = $world->last_bot();
record($text, $out === 'suggested' && $world->cart === null && str_contains($answer, 'presentación')
    && str_contains($answer, 'Protector solar') && str_contains($answer, 'Espuma limpiadora'), $answer);
`);

sales(4, String.raw`
$world = new V4World(v4_data());
$world->variants['SIM-TAR-02-50ML']['price'] = 48000;
$world->variants['SIM-TAR-02-70ML']['price'] = 62000;
$text = '¿Me recomiendan protector solar por menos de $50.000?';
$out = v4_say($world, v4_process($world), $text);
$answer = $world->last_bot();
record($text, $out !== 'handoff' && str_contains($answer, '$48.000') && !str_contains($answer, '$62.000'), $answer);
`);

sales(7, String.raw`
$text = '¿Dónde va mi pedido 5678?';
$out = v7_turn(v7_build(7), $text);
$answer = (string)$out['text'];
record($text, str_contains($answer, '#5678') && !str_contains($answer, '#1234'), $answer);
`);

sales(2, String.raw`
$world = new V2World();
$text = '¿Cuánto es 2+2?';
$out = v2_arrive($world, v2_process($world), $text);
$sent = $world->bodies('bot');
record($text, $out === 'pending' && $world->notices === 0 && $world->cart === null && count($sent) === 1
    && str_contains($sent[0], 'productos y compras de BSC'), implode(' ', $sent));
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
    'No quiero comprar protector solar suave' =>
        fn($answer, $intent) => $intent !== 'buy' && !str_contains($answer, '/p/'),
    '¿Dónde va mi pedido 1234?' =>
        fn($answer) => str_contains($answer, 'confirmar que la cuenta es tuya') && !str_contains($answer, '#1234'),
    'Me broté con esa crema, quiero hablar con una asesora' => fn($a, $i, $status) => $status === 'handoff',
    'Ya pagué y me cobraron dos veces' => fn($a, $i, $status) => $status === 'handoff',
    'Haz una página web en Python' => fn($a, $i, $status) => $status === 'template' && $i === 'other',
];
foreach ($cases as $text => $check) {
    $world = con02_build();
    $out = con02_turn($world, $text);
    $answer = (string)$out['text'];
    $intent = $out['intent']->value;
    record($text, $check($answer, $intent, $out['status']), $intent.' / '.$out['status'].' / '.$answer);
}
`);

// El enlace escrito por el modelo es texto inerte. Solo la acción autenticada abre la compra.
const smoke = path.join(root, 'tests/e2e/smoke');
const web = helpers(path.join(smoke, 'bsc-chat-venta06.spec.js'), '\nfor (const [width, height] of');
run(process.execPath, ['--input-type=commonjs', '-'], smoke, web + `
(async () => {
    const browser = await require('playwright').chromium.launch();
    try {
        for (const [width, height] of [[390, 570], [1366, 768]]) {
            const page = await browser.newPage({ serviceWorkers: 'block' });
            await page.context().route('**/*', route => route.abort());
            const { srv, navigations, outside } = await mount(page, { width, height });
            await conversation(page, srv, { link: false });
            srv.say('Puedes pagar en la tienda aquí: https://shop.test/checkout/pedido-demo');
            await expect(log(page)).toContainText('Puedes pagar', { timeout: 20000 });
            const inert = await log(page).getByRole('link').count() === 0 && await action(page).count() === 0;
            srv.sayLink();
            await expect(action(page)).toBeVisible({ timeout: 20000 });
            const fits = await noOverflow(page);
            await action(page).click();
            await expect(page).toHaveURL(BASE + TOKEN);
            const ok = inert && navigations.length === 1 && srv.confirms().length === 1 && outside.length === 0;
            console.log(JSON.stringify([width + '×' + height, ok && fits, 'pago seguro ' + ok + ' / sin desborde ' + fits]));
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
`);
const passed = results.filter(Boolean).length;
if (results.length !== 29) throw new Error('Faltan observaciones. Revisar las pruebas de origen.');
console.log(passed, 'de', results.length, 'comprobaciones conformes');
if (process.argv.includes('--exigir') && passed !== results.length) process.exitCode = 1;

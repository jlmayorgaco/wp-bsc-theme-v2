const { test, expect } = require('@playwright/test');
const { spawn, spawnSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// SIM09: las ocho secciones leen y modifican solo una sesión demo aislada.
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo dentro de una carcasa de wp-admin. El servidor de la
// TIENDA es un doble en memoria con nombres propios («Tienda Real …») para detectar cualquier mezcla. El servidor de la
// DEMOSTRACIÓN no es un doble: es un proceso PHP que carga el SimulationController real, ProjectViews, Run y los adaptadores
// falsos de World (almacén en memoria), de modo que lo que ve la interfaz sale del código de producción de SIM09.
// El bundle se compila en memoria desde las fuentes (tools/build-bsc-chat-app.cjs): no se escribe nada en assets/.
// Todo el tráfico externo se bloquea y se cuenta. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const theme = path.resolve(__dirname, '../../..');
const plugin = path.join(theme, 'plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const API = ORIGIN + '/wp-json/bsc-chat/v1/';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor', 'bsc_chat_simulate'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };
const ME = 5;
const REAL = 'Clienta Real Única';

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

let bundle = '';
let harness = '';
function setup() {
test.beforeAll(async () => {
  process.env.NODE_PATH = path.join(theme, 'node_modules');
  require('node:module').Module._initPaths();
  const { build } = require(path.join(theme, 'tools/build-bsc-chat-app.cjs'));
  // SIM09_ROOT: copia del árbol (solo para comprobar que las pruebas fallan sin el arreglo). Sin ella, el tema real.
  const base = process.env.SIM09_ROOT || theme;
  bundle = (await build(base))['plugins/bsc-chat/assets/app/app.js'];
  // Montaje con `userId` variable (como el de SEC04) para simular un cambio de persona dentro de la demostración.
  const esbuild = require('esbuild');
  const src = path.join(base, 'plugins/bsc-chat/app/src');
  const stub = { name: 'wp', setup(b) {
    b.onResolve({ filter: /^@wordpress\// }, (args) => ({ path: args.path.slice(11), namespace: 'wp-global' }));
    b.onLoad({ filter: /.*/, namespace: 'wp-global' }, (args) => ({ contents: 'module.exports = window.wp.' + ({ element: 'element', 'api-fetch': 'apiFetch' }[args.path]) + ';', loader: 'js' }));
  } };
  const built = await esbuild.build({
    stdin: { resolveDir: src, loader: 'jsx', contents: `
      import { createElement, createRoot, render } from '@wordpress/element';
      import { createClient } from './api.js';
      import { createLive } from './live.js';
      import { Shell } from './shell/Shell.jsx';
      import { Inbox } from './sections/conversations/Inbox.jsx';
      const mount = document.getElementById('bsc-chat-app');
      const config = JSON.parse(mount.getAttribute('data-config'));
      const client = createClient({ restUrl: config.restUrl, nonce: config.nonce });
      const live = createLive({ client });
      mount.replaceChildren();
      const root = createRoot ? createRoot(mount) : null;
      window.__draw = (userId) => { const tree = createElement(Shell, { config: { ...config, userId }, client, live, views: { '/conversaciones': Inbox } }); if (root) root.render(tree); else render(tree, mount); };
      window.__draw(config.userId);` },
    bundle: true, format: 'iife', write: false, jsx: 'transform', jsxFactory: 'createElement', jsxFragment: 'Fragment', plugins: [stub], logLevel: 'silent',
    define: { 'process.env.NODE_ENV': '"production"' },
  });
  harness = built.outputFiles[0].text;
});
}

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return (int) $GLOBALS["argv"][3]; }
    function admin_url($p = '') { return 'https://example.invalid/wp-admin/' . $p; }
    function rest_url($p) { return 'https://example.invalid/wp-json/' . $p; }
    function wp_create_nonce($a) { return 'fixture-nonce'; }
    function wp_login_url($r = '') { return 'https://example.invalid/wp-login.php?redirect_to=' . rawurlencode($r); }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps), String(ME)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function configOf(html) {
  const raw = html.match(/data-config="([^"]*)"/)[1];
  return JSON.parse(raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>'));
}

// La configuración sale de la clase real; aquí solo se ajusta el modo (la simulación no es el modo de uso normal).
function withMode(html, mode) {
  const config = configOf(html);
  config.mode = mode;
  return html.replace(/data-config="([^"]*)"/, () => 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '"');
}

function adminPage(content, scripts) {
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css"><link rel="stylesheet" href="/theme/assets/css/app.css"></head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern">
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu"><li class="menu-top"><a href="/wp-admin/x" class="menu-top"><div class="wp-menu-name">BSC</div></a></li></ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const sid = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');

// ---- Proceso PHP con el controlador real de simulación (almacén en memoria, adaptadores falsos) ----
const SIDECAR = `<?php
declare(strict_types=1);
$root = $argv[1];
require_once $root . '/tests/bootstrap.php';
spl_autoload_register(static function (string $class) use ($root): void {
  if (str_starts_with($class, 'BSC\\\\Chat\\\\') && !str_starts_with($class, 'BSC\\\\Chat\\\\Tests\\\\')) {
    $file = $root . '/src/' . str_replace('\\\\', '/', substr($class, 9)) . '.php';
    if (is_file($file)) require_once $file;
  }
});
define('ABSPATH', sys_get_temp_dir() . '/');
function wp_generate_uuid4(): string { return bin2hex(random_bytes(4)) . '-0000-4000-8000-' . bin2hex(random_bytes(6)); }
class WP_Error { public function __construct(public string $code = '', public string $message = '', public array $data = array()) {} public function get_error_code(): string { return $this->code; } public function get_error_data(): array { return $this->data; } }
use BSC\\Chat\\Application\\Simulation\\Run;
use BSC\\Chat\\Http\\Errors;
use BSC\\Chat\\Http\\SimulationController;
use BSC\\Chat\\Infrastructure\\Simulation\\World;
use BSC\\Chat\\Ports\\Clock;
$offset = 0;
$base = getenv('BSC_SIM_FIXED_CLOCK') ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : null;
$real = new class($offset, $base) implements Clock {
  public function __construct(public int &$offset, private ?DateTimeImmutable $base) {}
  public function now(): DateTimeImmutable { return ($this->base ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . $this->offset . ' seconds'); }
};
$store = World::memory_store();
$factory = World::factory();
$known = array();
$controller = new SimulationController(
  $store, $factory, $real,
  static function (int $actor) use ($store, &$known): array {
    $out = array();
    foreach ($known[$actor] ?? array() as $id) { $row = $store->find($id); if (null !== $row) $out[] = array('run_id' => $row['run_id'], 'expires_at' => $row['expires_at']); }
    return $out;
  },
  static function (): void {},
  'site-1', 'America/Bogota', 1, 1, 'whatsapp'
);
$names = array('scenarios' => 'scenarios', 'create' => 'create', 'read' => 'read', 'event' => 'event', 'advance' => 'advance', 'delete' => 'delete', 'view' => 'view', 'command' => 'command');
while (($line = fgets(STDIN)) !== false) {
  $in = json_decode($line, true);
  try {
    if ('expire' === $in['op']) { $offset += 2400; $out = array('status' => 200, 'data' => array('offset' => $offset)); }
    elseif ('practiceCatalog' === $in['op']) {
      $catalog = new class implements BSC\\Chat\\Ports\\Catalog {
        public function find(int $product_id, ?int $variation_id = null, ?string $variant_key = null): ?BSC\\Chat\\Domain\\Sales\\ProductOffer {
          return new BSC\\Chat\\Domain\\Sales\\ProductOffer(1,null,null,'bodega',true,new BSC\\Chat\\Domain\\Sales\\Money(5890000,'COP'),'Limpiador suave BSC','https://example.invalid/producto/limpiador/');
        }
      };
      $shop = new BSC\\Chat\\Application\\Assistant\\PracticeStore($catalog,static fn()=>[$catalog->find(1)],static fn()=>[],static fn($q)=>'limpiador');
      $practice = new BSC\\Chat\\Http\\PracticeAdviceController($controller,static fn()=>false,static fn()=>throw new RuntimeException(),static fn()=>true,$shop->turn(...));
      $out = array('status'=>201,'data'=>$practice->turn((int)$in['actor'],$in['params'],$in['body'],[]));
    }
    elseif ('effects' === $in['op']) {
      $run = Run::resume($store, $factory, $real, $in['id'], 'site-1', (int) $in['actor']);
      $out = array('status' => 200, 'data' => array('effects' => $run->effects(), 'version' => $run->describe()['version']));
    } else {
      $data = $controller->{$names[$in['op']]}((int) $in['actor'], $in['params'] ?? array(), $in['body'] ?? array(), $in['query'] ?? array());
      if ('create' === $in['op']) { $known[(int) $in['actor']][] = $data['run']['run_id']; }
      $out = array('status' => 'create' === $in['op'] || 'command' === $in['op'] || 'event' === $in['op'] ? 201 : 200, 'data' => $data);
    }
  } catch (Throwable $error) {
    $reply = Errors::response($error);
    $out = array('status' => $reply->data['status'], 'data' => array('code' => $reply->code));
  }
  fwrite(STDOUT, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\\n");
}
`;

function startSidecar(fixedClock = false) {
  const file = path.join(os.tmpdir(), 'bsc-sim09-sidecar-' + crypto.randomUUID() + '.php');
  fs.writeFileSync(file, SIDECAR);
  const ext = path.join(path.dirname(php), 'ext');
  const args = fs.existsSync(ext) ? ['-d', 'extension_dir=' + ext, '-d', 'extension=mbstring', '-d', 'extension=sodium'] : [];
  const child = spawn(php, [...args, file, plugin], { stdio: ['pipe', 'pipe', 'pipe'], env: { ...process.env, BSC_SIM_FIXED_CLOCK: fixedClock ? '1' : '' } });
  let buffer = '';
  let stopped = false;
  let failure;
  const waiting = [];
  function fail(error) {
    failure = error;
    for (const task of waiting.splice(0)) task.reject(error);
  }
  child.on('error', fail);
  child.stdin.on('error', fail);
  const closed = new Promise(resolve => child.once('close', code => {
    if (!stopped || waiting.length || code !== 0) fail(new Error('El controlador PHP terminó antes de tiempo (' + code + ').'));
    resolve();
  }));
  child.stdout.setEncoding('utf8');
  child.stdout.on('data', (chunk) => {
    buffer += chunk;
    let index;
    while ((index = buffer.indexOf('\n')) >= 0) {
      const line = buffer.slice(0, index);
      buffer = buffer.slice(index + 1);
      const next = waiting.shift();
      if (!next) continue;
      try { next.resolve(JSON.parse(line)); } catch (error) { next.reject(error); fail(error); }
    }
  });
  let errors = '';
  child.stderr.on('data', (chunk) => { errors += chunk; });
  let chain = Promise.resolve();
  return {
    errors: () => errors,
    stopped: () => stopped,
    ask: (message) => {
      if (stopped) return Promise.reject(new Error('La prueba ya terminó.'));
      const turn = chain.then(() => new Promise((resolve, reject) => {
        if (failure) return reject(failure);
        waiting.push({ resolve, reject });
        child.stdin.write(JSON.stringify(message) + '\n');
      }));
      chain = turn.catch(() => {});
      return turn;
    },
    async stop() {
      // Un refresco de bandeja puede estar en vuelo cuando Playwright termina el caso.
      stopped = true;
      try {
        await chain;
        child.stdin.end();
        await closed;
        if (failure) throw failure;
      } finally {
        fs.rmSync(file, { force: true });
      }
    },
  };
}

// ---- Servidor de la tienda (doble) + puente a la demostración ----
function storeThreads() {
  return [1, 2, 3].map((n) => ({ id: sid(n), channel: 'whatsapp', state: n === 1 ? 'waiting' : 'bot', version: 1, display_name: n === 1 ? REAL : 'Tienda Real ' + n, last_at: iso(10 * n), unread: 0, verified: false, preview: 'Mensaje real ' + n, ...(n === 1 ? { waiting_since: iso(12), reason: 'Pidió una asesora' } : {}) }));
}

async function serve(context, sim, over = {}) {
  const state = {
    caps: ALL,
    mode: 'supervised',
    storeCalls: [],
    storeWrites: [],
    demoCalls: [],
    external: [],
    status: {},
    hold: null,
    harness: false,
    stall: false,
    stalled: [],
    release: null,
    demoStatus: 0,
    threads: storeThreads(),
    html: null,
    ...over,
  };
  state.html = withMode(render(state.caps), state.mode);
  // Nada sale a internet: lo que no es del sitio de prueba se aborta y se cuenta.
  await context.route((url) => url.origin !== ORIGIN, (route) => { state.external.push(route.request().url()); return route.abort('blockedbyclient'); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') return send(200, adminPage(state.html, [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>']));
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: state.harness ? harness : bundle, contentType: 'text/javascript' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const call = { endpoint, method: req.method(), body, query: url.searchParams, key: req.headers()['idempotency-key'], time: Date.now() };
    const json = (status, data, headers = {}) => route.fulfill({ status, json: data, headers });

    // Demostración: puente al controlador PHP real.
    if (endpoint === 'simulation/runs' || endpoint.startsWith('simulation/')) {
      if (sim.stopped()) return route.abort('aborted');
      state.demoCalls.push(call);
      const match = endpoint.match(/^simulation\/runs(?:\/([a-z0-9_]{36}))?(?:\/(read|commands|advance))?$/);
      if (!match) return json(404, {});
      const [, id, tail] = match;
      // apiFetch envía DELETE como POST con la cabecera de reemplazo de método.
      const method = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
      const op = !id ? 'create' : tail === 'read' ? 'view' : tail === 'commands' ? 'command' : tail === 'advance' ? 'advance' : method === 'DELETE' ? 'delete' : 'read';
      const query = {};
      url.searchParams.forEach((value, name) => { if (name !== '_locale') query[name] = value; });
      if (process.env.SIM09_DEBUG) console.log('REQ', req.method(), endpoint, op);
      if (state.practiceStatus && op === 'view' && query.path === 'practice') return json(state.practiceStatus, {});
      if (state.demoStatus && op === 'view') return json(state.demoStatus, {});
      const answer = await sim.ask({ op, actor: ME, params: id ? { run_id: id } : {}, body: body || {}, query });
      if (state.holdDemo && state.holdDemo.match(call) && !state.holdDemo.used) {
        state.holdDemo.used = true;
        await state.holdDemo.wait;
      }
      if (state.dropPaymentResponse && body?.action === 'pay' && answer.status === 201) {
        state.dropPaymentResponse = false;
        return json(502, {});
      }
      if (op === 'view' && answer.status === 200) {
        const tag = '"' + crypto.createHash('md5').update(JSON.stringify(answer.data)).digest('hex') + '"';
        if (req.headers()['if-none-match'] === tag) return route.fulfill({ status: 304, headers: { ETag: tag } });
        if (process.env.SIM09_DEBUG) console.log(op, endpoint.slice(-30), decodeURIComponent(url.search).slice(0, 120), 200);
        return json(200, answer.data, { ETag: tag });
      }
      if (process.env.SIM09_DEBUG) console.log(op, endpoint.slice(-60), decodeURIComponent(url.search).slice(0, 120), answer.status, answer.status >= 300 ? JSON.stringify(answer.data) : '');
      return json(answer.status, answer.data);
    }

    // Tienda.
    state.storeCalls.push(call);
    // Red de la tienda detenida: la petición no responde hasta `release()`.
    if (state.stall) await new Promise((resolve) => { state.stalled.push(resolve); });
    if (method(req) !== 'GET') state.storeWrites.push(call);
    if (state.hold && state.hold.match(call) && !state.hold.used) { state.hold.used = true; await state.hold.wait; }
    if (state.status[endpoint]) return json(state.status[endpoint], {});
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [{ channel: 'whatsapp', state: 'active', paused: false, version: 1, label: 'WhatsApp' }], attention: { waiting: 1, oldest_seconds: 60, with_agent: 0 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: true });
    if (endpoint === 'agents') return json(200, { items: [{ user_id: ME, display_name: 'Marcela (tienda)' }] });
    if (endpoint === 'threads' && req.method() === 'GET') return json(200, { items: state.threads.map((item) => ({ ...item })) });
    const thread = endpoint.match(/^threads\/([^/]+)(?:\/(\w+))?$/);
    if (thread && req.method() === 'GET') {
      const found = state.threads.find((item) => item.id === thread[1]);
      if (!found) return json(404, {});
      if (!thread[2]) return json(200, { ...found });
      if (thread[2] === 'messages') return json(200, { items: [{ id: sid(900), thread_id: found.id, sequence: 1, author: 'customer', kind: 'text', body: 'Mensaje real', delivery: 'received', at: iso(5) }] });
      if (thread[2] === 'cart') return json(200, { id: '', thread_id: found.id, version: 0, status: 'empty', currency: 'COP', delivery_cost: 'checkout', lines: [], subtotal_cents: 0 });
    }
    return json(200, { items: [] });
  });
  return state;
}
const method = (req) => req.method();

const problems = new WeakMap();
async function open(page, hash = '#/conversaciones', viewport = { width: 1440, height: 900 }) {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => { list.push('pageerror: ' + error.message); if (process.env.SIM09_DEBUG) console.log('PAGEERROR', error.message); });
    if (process.env.SIM09_DEBUG) page.on('console', (m) => console.log('CONSOLE', m.type(), m.text().slice(0, 200)));
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator('#bsc-chat-app .bsc-app__frame')).toBeVisible();
}

async function enter(page, scenario = 'tienda_minima') {
  const selector = page.getByRole('button', { name: 'Datos demo', exact: true });
  if (!await selector.isVisible()) {
    await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
  }
  await selector.click();
  const dialog = page.getByRole('dialog', { name: 'Explora la tienda demo' });
  await dialog.getByLabel('Escenario').selectOption(scenario);
  await dialog.getByRole('button', { name: 'Abrir tienda demo' }).click();
  await expect(banner(page)).toBeVisible();
}
const leave = (page) => page.getByRole('button', { name: 'Salir de la demostración' }).click();
const banner = (page) => page.locator('[data-banner="demo"]');
const store = (state) => state.storeCalls.map((c) => c.method + ' ' + c.endpoint);
const settle = async (page) => {
  await expect(page.locator('#bsc-app-main [data-state="loading"]')).toHaveCount(0, { timeout: 15000 });
};


module.exports = { setup, startSidecar, serve, open, enter, leave, banner, store, settle, problems, REAL, APP_URL, sid, ALL, ME, configOf, iso };

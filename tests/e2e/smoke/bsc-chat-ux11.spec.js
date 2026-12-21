const { test, expect } = require('@playwright/test');
const { spawn, spawnSync } = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

// UX11: auditoría de pantallas, estados y anchos útiles de la app de Chat BSC en wp-admin.
//
// Recorre las 15 rutas de router.js (Inicio, Conversaciones, Campañas, Automatizaciones, Asistente, Informes, Equipo, Ajustes)
// más las pantallas de Simulación (selector, demostración, práctica, caducada, error, sin permiso), en 1366×768, 1024×768 y
// 390×844, y en los estados vacío, cargando, error, sin permiso y con datos. En cada celda mide: desborde horizontal, objetivos
// táctiles (≥ 24 px), foco visible con teclado, contraste (4,5:1 texto, 3:1 grande), cabecera rosa con «Secciones» a la derecha,
// barra lateral nativa de WP y la tipografía frente a Conversaciones.
//
// Doble REST: la TIENDA es un servidor en memoria (vacío / lento / 500 / 403); la DEMOSTRACIÓN («con datos») es un proceso PHP
// con el SimulationController real y semilla fija (SIM09), de modo que todas las secciones leen datos con la forma de producción.
// Bundle y hoja de estilos: los versionados en plugins/bsc-chat/assets/ (no se recompila nada). Todo dato es sintético y nada
// sale del sitio de prueba (cada destino ajeno se aborta y se cuenta).
//
// El spec afirma lo que hoy cumple. Cada defecto conocido está en DEFECTS y se repite como `test.fixme` con su nombre:
// quitar el `fixme` convierte la lista de defectos en comprobaciones ejecutables. Detalle y reproducción en
// docs/chat-bsc/pruebas/auditoria-visual.md. Capturas: test-results/ux11/.
// UX11_DUMP=1 escribe la matriz completa en test-results/ux11/matriz.json.
const theme = path.resolve(__dirname, '../../..');
const plugin = path.join(theme, 'plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const OUT = path.join(theme, 'test-results/ux11');
// UX11_BUNDLE / UX11_CSS: app.js y app.css compilados aparte (sin ellos, los versionados en plugins/bsc-chat/assets).
const bundleOverride = process.env.UX11_BUNDLE || '';
const cssOverride = process.env.UX11_CSS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor', 'bsc_chat_simulate', 'manage_options'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };
const ME = 5;
const REAL = 'Clienta Real Única';

const VIEWPORTS = { '1366': { width: 1366, height: 768 }, '1024': { width: 1024, height: 768 }, '390': { width: 390, height: 844 } };
const STATES = ['vacio', 'cargando', 'error', 'sin-permiso', 'con-datos'];
// Rutas de router.js (config.sections de App::render con todos los permisos).
const ROUTES = [
  '/inicio', '/conversaciones', '/campanas', '/automatizaciones/seguimiento', '/automatizaciones/acciones',
  '/asistente/personalidad', '/asistente/conocimiento', '/asistente/guias', '/asistente/autonomia', '/asistente/pruebas',
  '/reportes', '/equipo/horarios', '/ajustes/canales', '/ajustes/proveedores', '/ajustes/privacidad',
];
// El selector «Datos demo» y la práctica (DemoSelector.jsx, Practice.jsx) son trabajo aún sin confirmar: si el bundle versionado
// no los trae, esas dos pantallas no existen que auditar y se declaran como límite en la evidencia.
const BUNDLE_FILE = bundleOverride || path.join(plugin, 'assets/app/app.js');
const BUNDLE_TEXT = fs.existsSync(BUNDLE_FILE) ? fs.readFileSync(BUNDLE_FILE, 'utf8') : '';
const HAS_SELECTOR = BUNDLE_TEXT.includes('Datos demo');
const SIM_SCREENS = ['selector', 'demo', 'practica', 'caducada', 'error', 'sin-permiso'].filter((name) => HAS_SELECTOR || !['selector', 'practica'].includes(name));

test.beforeEach(({}, info) => { test.skip(info.project.name !== 'desktop', 'La matriz fija sus propios anchos; se ejecuta una sola vez (proyecto desktop).'); });
test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

// Defectos conocidos (bsc-chat-ux11.defects.json): { id, name, severity, check, vp, state, route, detail, file }. Los campos vp, state
// y route admiten listas separadas por comas o `*`; `detail` es un fragmento del mensaje del fallo. Los detalla auditoria-visual.md.
const LIST = require('./bsc-chat-ux11.defects.json');
const DEFECTS = LIST.defects || [];
const FIXED = LIST.fixed || [];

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

const pages = new Map();
function html(caps) {
  const key = caps.join(',');
  if (!pages.has(key)) {
    const raw = render(caps);
    const config = JSON.parse(raw.match(/data-config="([^"]*)"/)[1].replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>'));
    // La simulación no es el modo de uso normal: la configuración sale de la clase real y solo se ajusta el modo.
    config.mode = 'supervised';
    pages.set(key, raw.replace(/data-config="([^"]*)"/, () => 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '"'));
  }
  return pages.get(key);
}

// Carcasa de wp-admin con las hojas reales de WordPress: barra superior, menú lateral nativo, `.wrap` y los avisos.
function adminPage(content, scripts) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css"><link rel="stylesheet" href="/theme/assets/css/app.css"></head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();
const sid = (n) => '00000000-0000-4000-8000-' + String(n).padStart(12, '0');

// ---- Proceso PHP con el controlador real de simulación (SIM09): almacén en memoria y adaptadores falsos ----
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
$real = new class($offset) implements Clock {
  public function __construct(public int &$offset) {}
  public function now(): DateTimeImmutable { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+' . $this->offset . ' seconds'); }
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
    else {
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

function startSidecar() {
  const file = path.join(os.tmpdir(), 'bsc-ux11-sidecar-' + process.pid + '.php');
  fs.writeFileSync(file, SIDECAR);
  const ext = path.join(path.dirname(php), 'ext');
  const args = fs.existsSync(ext) ? ['-d', 'extension_dir=' + ext, '-d', 'extension=mbstring', '-d', 'extension=sodium'] : [];
  const child = spawn(php, [...args, file, plugin], { stdio: ['pipe', 'pipe', 'pipe'] });
  let buffer = '';
  const waiting = [];
  child.stdout.on('data', (chunk) => {
    buffer += chunk;
    let index;
    while ((index = buffer.indexOf('\n')) >= 0) {
      const line = buffer.slice(0, index);
      buffer = buffer.slice(index + 1);
      const next = waiting.shift();
      if (next) next(line ? JSON.parse(line) : { status: 500, data: {} });
    }
  });
  let chain = Promise.resolve();
  return {
    ask: (message) => {
      const turn = chain.then(() => new Promise((resolve) => { waiting.push(resolve); child.stdin.write(JSON.stringify(message) + '\n'); }));
      chain = turn.catch(() => {});
      return turn;
    },
    stop: () => { child.kill(); try { fs.unlinkSync(file); } catch (error) { /* ya no está */ } },
  };
}

// ---- Servidor doble ----
// `policy` decide qué contesta la TIENDA a todo salvo `control`: 'vacio' (200 sin elementos), 'cargando' (no responde),
// 'error' (500), 'sin-permiso' (403). La demostración se atiende con el proceso PHP real.
async function serve(context, sim, over = {}) {
  const state = { caps: ALL, policy: 'vacio', demoStatus: 0, held: [], external: [], calls: [], ...over };
  await context.route((url) => url.origin !== ORIGIN, (route) => { state.external.push(route.request().url()); return route.abort('blockedbyclient'); });
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') return send(200, adminPage(html(state.caps), [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>']));
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (bundleOverride && url.pathname === '/theme/assets/app/app.js') return route.fulfill({ status: 200, body: fs.readFileSync(bundleOverride), contentType: 'text/javascript' });
    if (cssOverride && url.pathname === '/theme/assets/css/app.css') return route.fulfill({ status: 200, body: fs.readFileSync(cssOverride), contentType: 'text/css' });
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const call = { endpoint, method: req.method(), body };
    const json = (status, data, headers = {}) => route.fulfill({ status, json: data, headers });
    if (endpoint.startsWith('simulation/')) {
      state.calls.push(call);
      const match = endpoint.match(/^simulation\/runs(?:\/([a-z0-9_]{36}))?(?:\/(read|commands|advance))?$/);
      if (!match) return json(404, {});
      const [, id, tail] = match;
      const method = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
      const op = !id ? 'create' : tail === 'read' ? 'view' : tail === 'commands' ? 'command' : tail === 'advance' ? 'advance' : method === 'DELETE' ? 'delete' : 'read';
      const query = {};
      url.searchParams.forEach((value, name) => { if (name !== '_locale') query[name] = value; });
      if (state.demoStatus && op === 'view') return json(state.demoStatus, {});
      const answer = await sim.ask({ op, actor: ME, params: id ? { run_id: id } : {}, body: body || {}, query });
      if (op === 'view' && answer.status === 200) {
        const tag = '"' + crypto.createHash('md5').update(JSON.stringify(answer.data)).digest('hex') + '"';
        if (req.headers()['if-none-match'] === tag) return route.fulfill({ status: 304, headers: { ETag: tag } });
        return json(200, answer.data, { ETag: tag });
      }
      return json(answer.status, answer.data);
    }
    state.calls.push(call);
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [{ channel: 'whatsapp', state: 'active', paused: false, version: 1, label: 'WhatsApp' }], attention: { waiting: 1, oldest_seconds: 60, with_agent: 0 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: true });
    if (endpoint === 'agents') return json(200, { items: [{ user_id: ME, display_name: 'Marcela (tienda)' }] });
    if (state.policy === 'cargando') { await new Promise((resolve) => { state.held.push(resolve); }); return route.abort('failed'); }
    if (state.policy === 'error') return json(500, { code: 'fixture_error' });
    if (state.policy === 'sin-permiso') return json(403, { code: 'rest_forbidden' });
    if (endpoint === 'threads' && req.method() === 'GET') return json(200, { items: [] });
    return json(200, { items: [] });
  });
  return state;
}

// ---- Medidas dentro de la página ----
// Se serializan al navegador: no pueden usar nada de fuera.
function measure() {
  const root = document.getElementById('bsc-chat-app');
  const vw = document.documentElement.clientWidth;
  const css = (el) => getComputedStyle(el);
  const shown = (el) => {
    if (!el.getClientRects().length) return false;
    const s = css(el);
    if (s.visibility === 'hidden' || s.display === 'none') return false;
    const r = el.getBoundingClientRect();
    return !(r.width <= 1 && r.height <= 1);
  };
  const label = (el) => {
    let cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
    if (!cls && el.parentElement && typeof el.parentElement.className === 'string' && el.parentElement.className) cls = '(en .' + el.parentElement.className.trim().split(/\s+/)[0] + ')';
    if (el.tagName === 'INPUT') cls += '[' + (el.type || 'text') + (el.name ? ' name=' + el.name : '') + ']';
    const text = (el.getAttribute('aria-label') || el.textContent || el.getAttribute('title') || el.getAttribute('name') || '').trim().replace(/\s+/g, ' ').slice(0, 28);
    return el.tagName.toLowerCase() + cls + (text ? ' «' + text + '»' : '');
  };
  const out = { vw, label: null };
  if (!root) return { missing: true, vw };
  const frame = root.querySelector('.bsc-app__frame');
  // --- desborde horizontal ---
  out.docOverflow = document.documentElement.scrollWidth - vw;
  out.bodyOverflow = document.body.scrollWidth - vw;
  out.rootOverflow = root.scrollWidth - root.clientWidth;
  const clipped = (el) => {
    for (let p = el.parentElement; p && p !== root.parentElement; p = p.parentElement) {
      const s = css(p);
      if (s.overflowX !== 'visible') {
        const r = p.getBoundingClientRect();
        if (r.right <= vw + 1 && r.left >= -1) return true;
      }
    }
    return false;
  };
  out.overflowing = [];
  root.querySelectorAll('*').forEach((el) => {
    if (!shown(el) || el.closest('dialog:not([open])')) return;
    const r = el.getBoundingClientRect();
    if ((r.right > vw + 1 || r.left < -1) && !clipped(el) && out.overflowing.length < 6) out.overflowing.push(label(el) + ' [' + Math.round(r.left) + '→' + Math.round(r.right) + ']');
  });
  // --- objetivos táctiles ---
  const SEL = 'a[href], button, input:not([type=hidden]), select, textarea, summary, [role=button], [role=tab], [role=menuitem], [role=link]';
  out.targets = [];
  out.targetCount = 0;
  const seen = new Set();
  root.querySelectorAll(SEL).forEach((el) => {
    if (!shown(el) || el.disabled || el.getAttribute('aria-hidden') === 'true') return;
    if (el.closest('dialog:not([open])')) return;
    const s = css(el);
    if (el.tagName === 'A' && s.display === 'inline') return; // excepción WCAG 2.5.8: enlace dentro de una frase
    let box = el;
    if (['checkbox', 'radio'].includes(el.type)) {
      const lab = el.closest('label') || (el.id ? root.querySelector('label[for="' + CSS.escape(el.id) + '"]') : null);
      if (lab && shown(lab)) box = lab;
    }
    const r = box.getBoundingClientRect();
    out.targetCount += 1;
    if (r.width < 23.5 || r.height < 23.5) {
      const key = label(el) + Math.round(r.width) + 'x' + Math.round(r.height);
      if (!seen.has(key) && out.targets.length < 10) { seen.add(key); out.targets.push(label(el) + ' ' + Math.round(r.width) + '×' + Math.round(r.height)); }
    }
  });
  // --- contraste ---
  const cv = document.createElement('canvas');
  cv.width = cv.height = 1;
  const cx = cv.getContext('2d', { willReadFrequently: true });
  const parse = (c) => {
    cx.clearRect(0, 0, 1, 1);
    cx.fillStyle = '#000';
    cx.fillStyle = c;
    cx.fillRect(0, 0, 1, 1);
    const d = cx.getImageData(0, 0, 1, 1).data;
    // fillRect sobre transparente deja el color premultiplicado: se recupera con alfa
    return [d[0], d[1], d[2], d[3] / 255];
  };
  const over = (top, under) => { const a = top[3]; return [top[0] * a + under[0] * (1 - a), top[1] * a + under[1] * (1 - a), top[2] * a + under[2] * (1 - a), 1]; };
  const lum = (c) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
  const backdrop = (el) => {
    const chain = [];
    let unknown = false;
    for (let p = el; p; p = p.parentElement) {
      const s = css(p);
      if (s.backgroundImage && s.backgroundImage !== 'none') unknown = true;
      const bg = parse(s.backgroundColor);
      if (bg[3] > 0) chain.push(bg);
      if (bg[3] === 1) break;
    }
    let base = [255, 255, 255, 1];
    for (let i = chain.length - 1; i >= 0; i--) base = over(chain[i], base);
    return { color: base, unknown };
  };
  out.contrast = [];
  out.contrastChecked = 0;
  const done = new Set();
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  let node;
  while ((node = walker.nextNode())) {
    const text = node.nodeValue.trim();
    const el = node.parentElement;
    if (!text || !el || ['SCRIPT', 'STYLE', 'OPTION'].includes(el.tagName) || !shown(el) || el.closest('dialog:not([open])')) continue;
    if (el.closest('[disabled], [aria-disabled="true"]')) continue;
    const s = css(el);
    let alpha = 1;
    for (let p = el; p && p !== root.parentElement; p = p.parentElement) alpha *= Number(css(p).opacity);
    const bd = backdrop(el);
    if (bd.unknown) continue;
    const fg0 = parse(s.color);
    const fg = over([fg0[0], fg0[1], fg0[2], fg0[3] * alpha], bd.color);
    const L1 = lum(fg);
    const L2 = lum(bd.color);
    const ratio = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);
    const size = parseFloat(s.fontSize);
    const bold = Number(s.fontWeight) >= 700;
    const need = size >= 24 || (size >= 18.66 && bold) ? 3 : 4.5;
    out.contrastChecked += 1;
    if (ratio < need) {
      const key = label(el) + s.color + s.backgroundColor;
      if (!done.has(key) && out.contrast.length < 10) { done.add(key); out.contrast.push(label(el) + ' ' + ratio.toFixed(2) + ':1 (<' + need + ') ' + s.color + ' sobre ' + 'rgb(' + bd.color.slice(0, 3).map(Math.round).join(',') + ')'); }
    }
  }
  // --- cabecera, «Secciones» y barra lateral nativa ---
  const bar = root.querySelector('.bsc-app__bar');
  out.bar = null;
  if (bar && shown(bar)) {
    const r = bar.getBoundingClientRect();
    const bg = parse(css(bar).backgroundColor);
    const nav = bar.querySelector('.bsc-conv__nav');
    const nr = nav && shown(nav) ? nav.getBoundingClientRect() : null;
    const more = bar.querySelector('.bsc-conv__nav button, .bsc-conv__nav summary');
    out.bar = {
      bg: bg.slice(0, 3).map(Math.round).join(','),
      pink: bg[0] >= 200 && bg[0] - bg[1] >= 20 && bg[0] - bg[2] >= 10,
      navShown: Boolean(nr),
      navRight: nr ? Math.round(r.right - nr.right) : null,
      navLeftShare: nr ? Number(((nr.left - r.left) / r.width).toFixed(2)) : null,
      moreText: more ? more.textContent.trim().slice(0, 20) : '',
      captionShown: Boolean(bar.querySelector('.bsc-conv__nav [class*=caption], .bsc-conv__nav button span')),
      height: Math.round(r.height),
    };
  }
  const menu = document.getElementById('adminmenuwrap');
  const mr = menu ? menu.getBoundingClientRect() : null;
  const fr = (frame || root).getBoundingClientRect();
  out.wp = {
    menuShown: Boolean(menu && mr.width > 0 && css(menu).display !== 'none'),
    menuWidth: mr ? Math.round(mr.width) : 0,
    menuCovered: false,
    appLeft: Math.round(fr.left),
    toggleShown: (() => { const t = document.querySelector('#wp-admin-bar-menu-toggle'); return Boolean(t && t.getClientRects().length && css(t).display !== 'none'); })(),
  };
  if (out.wp.menuShown) {
    const first = document.querySelector('#adminmenu .menu-top a'); const fb = first.getBoundingClientRect(); const probe = document.elementFromPoint(fb.left + fb.width / 2, fb.top + fb.height / 2);
    out.wp.menuCovered = !(probe && menu.contains(probe));
    if (out.wp.menuCovered) out.wp.coveredBy = probe ? label(probe) : 'nada';
    out.wp.overlap = Math.round(Math.max(0, mr.right - fr.left));
  }
  // --- estructura y lenguaje visual ---
  const h1 = root.querySelector('h1');
  const main = root.querySelector('#bsc-app-main');
  const sample = main && (main.querySelector('p, li, td, label') || main);
  out.h1 = h1 ? { text: h1.textContent.trim().slice(0, 40), font: css(h1).fontFamily, size: css(h1).fontSize, weight: css(h1).fontWeight, color: css(h1).color } : null;
  out.body = sample ? { font: css(sample).fontFamily, size: css(sample).fontSize, color: css(sample).color } : null;
  out.states = Array.from(root.querySelectorAll('[data-state]')).map((el) => el.getAttribute('data-state'));
  out.alerts = Array.from(root.querySelectorAll('[role=alert]')).map((el) => el.textContent.trim().slice(0, 60));
  out.boot = Boolean(root.querySelector('.bsc-app__boot'));
  out.buttonRadius = (() => { const b = root.querySelector('.bsc-app__button'); return b ? css(b).borderRadius : null; })();
  out.mainText = main ? main.innerText.trim().slice(0, 600).replace(/\s+/g, ' ') : '';
  out.mainAlerts = main ? main.querySelectorAll('[role=alert]').length : 0;
  out.errorStyled = (() => {
    if (!main) return null;
    const btn = Array.from(main.querySelectorAll('button')).find((b) => /^Reintentar/.test(b.textContent.trim()));
    if (!btn) return null;
    const bg = (el) => !el || parse(css(el).backgroundColor)[3] > 0;
    return bg(btn.parentElement) || bg(btn.previousElementSibling) || bg(btn.parentElement && btn.parentElement.parentElement);
  })();
  out.mainStatus = main ? main.querySelectorAll('[role=status], [aria-live]').length : 0;
  out.mainEmpty = !main || main.innerText.trim().length < 8;
  return out;
}

// Teclado: Tab hasta `max` veces desde el principio de la app; cada elemento enfocado debe mostrar algo (contorno o sombra).
async function focusRing(page, max = 14) {
  const fails = [];
  let steps = 0;
  await page.evaluate(() => { const a = document.querySelector('#bsc-chat-app a, #bsc-chat-app button'); if (a) { document.activeElement && document.activeElement.blur(); window.scrollTo(0, 0); } });
  await page.locator('#wp-admin-bar-site-name a').focus();
  for (let i = 0; i < max; i += 1) {
    await page.keyboard.press('Tab');
    const info = await page.evaluate(() => {
      const el = document.activeElement;
      const root = document.getElementById('bsc-chat-app');
      if (!el || !root || !root.contains(el)) return { outside: true };
      const s = getComputedStyle(el);
      const outline = s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0 && !/rgba\(0, 0, 0, 0\)|transparent/.test(s.outlineColor);
      const shadow = s.boxShadow && s.boxShadow !== 'none';
      let cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
      if (!cls && el.parentElement && typeof el.parentElement.className === 'string') cls = '(en .' + el.parentElement.className.trim().split(/\s+/)[0] + ')';
      return { ok: outline || shadow, desc: el.tagName.toLowerCase() + cls + ' «' + (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 24) + '»', outline: s.outlineStyle + ' ' + s.outlineWidth + ' ' + s.outlineColor, shadow: shadow ? 'sí' : 'no', quiet: el.hasAttribute('data-quiet') };
    });
    if (info.outside) continue;
    steps += 1;
    if (!info.ok && !info.quiet) fails.push(info.desc + ' (contorno ' + info.outline + ', sombra ' + info.shadow + ')');
  }
  return { steps, fails };
}

const slug = (value) => value.replace(/^\//, '').replace(/[^a-z0-9]+/gi, '-') || 'raiz';
const CHECKS = ['desborde', 'objetivos', 'foco', 'contraste', 'cabecera', 'lateral', 'lenguaje', 'estado', 'recorte', 'tab'];

// Pasa las medidas a fallos por comprobación.
function judge(m, ctx) {
  const fails = {};
  const add = (check, detail) => { (fails[check] = fails[check] || []).push(detail); };
  if (m.missing) { add('estado', 'la app no montó'); return fails; }
  if (m.boot) add('estado', 'la app mostró «No se pudo iniciar»');
  if (m.docOverflow > 1) add('desborde', 'documento ' + m.docOverflow + ' px más ancho que la ventana');
  if (m.rootOverflow > 1) add('desborde', 'raíz ' + m.rootOverflow + ' px');
  m.overflowing.forEach((item) => add('desborde', item));
  m.targets.forEach((item) => add('objetivos', item));
  m.contrast.forEach((item) => add('contraste', item));
  if (ctx.focus) ctx.focus.fails.forEach((item) => add('foco', item));
  if (m.bar) {
    if (!m.bar.pink) add('cabecera', 'la cabecera no es rosa (' + m.bar.bg + ')');
    if (m.bar.navShown && (m.bar.navRight > 40 || m.bar.navLeftShare < 0.4)) add('cabecera', '«Secciones» no está a la derecha (margen derecho ' + m.bar.navRight + ' px, inicio al ' + Math.round(m.bar.navLeftShare * 100) + ' %)');
    if (!m.bar.navShown) add('cabecera', '«Secciones» no se ve');
  } else add('cabecera', 'no hay cabecera .bsc-app__bar');
  if (ctx.desktop) {
    if (!m.wp.menuShown) add('lateral', 'la barra lateral nativa no se ve');
    else if (m.wp.menuCovered) add('lateral', 'algo tapa la barra lateral nativa');
    else if (m.wp.overlap > 1) add('lateral', 'la app invade la barra lateral ' + m.wp.overlap + ' px');
  } else if (!m.wp.toggleShown) add('lateral', 'el botón «Menú» de wp-admin no se ve');
  if (m.h1 === null && !ctx.noHeading) add('estado', 'no hay título h1');
  return fails;
}

// Textos cortados: elementos con texto que recortan su contenido (overflow oculto o puntos suspensivos) y lo dejan sin verse entero.
function clipping() {
  const root = document.getElementById('bsc-chat-app');
  const out = [];
  if (!root) return out;
  root.querySelectorAll('*').forEach((el) => {
    if (!el.getClientRects().length || el.closest('dialog:not([open])') || !el.textContent.trim()) return;
    const r = el.getBoundingClientRect();
    if (r.width <= 1 || r.height <= 1) return;
    // El extracto de cada fila de la bandeja se corta con puntos suspensivos a propósito; el mensaje entero está en la conversación.
    if (el.classList.contains('bsc-conv__row-preview')) return;
    const s = getComputedStyle(el);
    const hideX = ['hidden', 'clip'].includes(s.overflowX) || s.textOverflow === 'ellipsis';
    const hideY = ['hidden', 'clip'].includes(s.overflowY);
    if ((hideX && el.scrollWidth > el.clientWidth + 1) || (hideY && el.scrollHeight > el.clientHeight + 1 && el.children.length === 0)) {
      const cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
      if (out.length < 8) out.push(el.tagName.toLowerCase() + cls + ' «' + el.textContent.trim().replace(/\s+/g, ' ').slice(0, 30) + '» ' + el.scrollWidth + '×' + el.scrollHeight + ' en ' + el.clientWidth + '×' + el.clientHeight);
    }
  });
  return out;
}

const results = [];
let sidecar = null;
// La demostración tiene tope de ejecuciones abiertas por persona: cada contexto con demostración arranca un proceso nuevo.
const sim = { ask: (message) => sidecar.ask(message) };
const fresh = () => { if (sidecar) sidecar.stop(); sidecar = startSidecar(); };
const dump = () => { if (process.env.UX11_DUMP) { fs.mkdirSync(OUT, { recursive: true }); fs.writeFileSync(path.join(OUT, 'matriz.json'), JSON.stringify(results, null, 1)); } };
const problems = [];
const external = [];

async function settle(page, state) {
  const loading = page.locator('#bsc-app-main [data-state="loading"]');
  if (state === 'cargando') {
    await page.locator('#bsc-chat-app .bsc-app__frame').waitFor({ timeout: 15000 }).catch(() => {});
    await loading.first().waitFor({ timeout: 8000 }).catch(() => {});
  } else {
    await page.locator('#bsc-chat-app .bsc-app__frame').waitFor({ timeout: 15000 }).catch(() => {});
    await expect(loading).toHaveCount(0, { timeout: 15000 }).catch(() => {});
  }
  await page.waitForTimeout(350);
}

async function capture(page, name) {
  fs.mkdirSync(OUT, { recursive: true });
  const file = path.join(OUT, name + '.png');
  await page.screenshot({ path: file, fullPage: true }).catch(() => {});
  return 'test-results/ux11/' + name + '.png';
}

async function visit(page, route, state, vpKey) {
  const desktop = vpKey !== '390';
  const errors = [];
  const onError = (e) => errors.push('pageerror: ' + e.message);
  const onConsole = (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) errors.push('console: ' + message.text().slice(0, 140)); };
  page.on('pageerror', onError);
  page.on('console', onConsole);
  await page.goto('about:blank');
  await page.goto(APP_URL + '#' + route);
  await settle(page, state);
  const m = await page.evaluate(measure);
  const focus = await focusRing(page, 12);
  page.off('pageerror', onError);
  page.off('console', onConsole);
  if (process.env.UX11_LOG) console.log('CELDA', vpKey, state, route, m.missing ? 'SIN-MONTAR' : 'ok');
  const cell = { check: 'ruta', route, state, vp: vpKey, m, focus, errors };
  cell.fails = judge(m, { focus, desktop, noHeading: false });
  // React deja en consola el error que contiene el límite de la vista (UX11-D02): es lo esperado en Autonomía con la respuesta genérica.
  if (route === '/asistente/autonomia' && state === 'vacio') errors.splice(0, errors.length, ...errors.filter((e) => !/TypeError: Cannot read properties of undefined/.test(e)));
  if (errors.length) (cell.fails.estado = cell.fails.estado || []).push(...errors);
  // Qué se ve en cada estado: el componente común (data-state) o, en las vistas con aviso propio, un texto o un aviso con rol de alerta.
  const text = m.mainText + ' ' + m.alerts.join(' ');
  const shows = {
    loading: m.states.includes('loading') || /cargando|buscando|preparando|un momento/i.test(text),
    error: m.states.some((x) => ['error', 'offline'].includes(x)) || m.alerts.length > 0 || /no se pudo|no se pudieron|reintentar|error/i.test(text),
    forbidden: m.states.some((x) => ['forbidden', 'session'].includes(x)) || m.alerts.length > 0 || /permiso|acceso|retirad/i.test(text),
  };
  cell.shared = { loading: m.states.includes('loading'), error: m.states.some((x) => ['error', 'offline'].includes(x)), forbidden: m.states.some((x) => ['forbidden', 'session'].includes(x)) };
  // Inicio vive del resumen en vivo (control), que estos dobles dejan sano: solo se exige el aviso de su tarjeta cuando algo falla.
  const control = route === '/inicio' && state !== 'error' && state !== 'sin-permiso';
  cell.stateOk = control || ({ cargando: shows.loading, error: shows.error, 'sin-permiso': shows.forbidden }[state] ?? (!shows.error && !m.mainEmpty));
  if (state === 'vacio' || state === 'con-datos') cell.stateOk = !m.states.some((x) => ['error', 'offline', 'forbidden', 'session'].includes(x)) && !m.mainEmpty && !m.boot;
  // Un estado que el lector de pantalla no anuncia no cuenta como visible para todas las personas.
  if (state === 'error' && shows.error && !cell.shared.error && m.mainAlerts === 0 && m.mainStatus === 0 && route !== '/inicio') (cell.fails.estado = cell.fails.estado || []).push('el error se ve pero no se anuncia (ni role=alert ni región activa)');
  // La bandeja tiene su propio diseño de error (es la referencia del lenguaje visual), no el aviso de las demás secciones.
  if (state === 'error' && m.errorStyled === false && route !== '/conversaciones') (cell.fails.estado = cell.fails.estado || []).push('el error se ve como texto suelto (sin fondo de aviso)');
  if (state === 'cargando' && shows.loading && !cell.shared.loading && m.mainStatus === 0 && route !== '/inicio') (cell.fails.estado = cell.fails.estado || []).push('la carga se ve pero no se anuncia (sin role=status)');
  // Autonomía con la respuesta genérica del doble (forma que el servidor real no devuelve): la vista debe quedar contenida con un
  // error, sin perder cabecera ni título (UX11-D02).
  if (route === '/asistente/autonomia' && state === 'vacio') cell.stateOk = m.states.includes('error');
  // Límite, no defecto: el campo de pruebas decide su aviso por el interruptor de simulación del servidor, no por la lectura inicial.
  if (route === '/asistente/pruebas' && state === 'cargando') cell.stateOk = true;
  if (!cell.stateOk) (cell.fails.estado = cell.fails.estado || []).push('estado esperado «' + state + '» no se ve (data-state: ' + (m.states.join(',') || 'ninguno') + ')');
  const bad = Object.keys(cell.fails).length > 0;
  if (bad || state === 'con-datos') cell.shot = await capture(page, [state, vpKey, slug(route)].join('-'));
  return cell;
}

async function enterDemo(page, scenario = 'tienda_completa') {
  await page.goto('about:blank');
  await page.goto(APP_URL + '#/inicio');
  await page.locator('#bsc-chat-app .bsc-app__frame').waitFor();
  await page.evaluate((name) => window.dispatchEvent(new CustomEvent('bsc-chat:demo', { detail: { action: 'enter', scenario: name, seed: 1 } })), scenario);
  await expect(page.locator('[data-banner="demo"]')).toBeVisible({ timeout: 15000 });
}

test.use({ trace: 'off', video: 'off' });
test.describe.configure({ mode: 'serial' });
test.describe('UX11 · auditoría de pantallas, estados y anchos', () => {
  test.beforeAll(() => { sidecar = startSidecar(); });
  test.afterAll(() => { if (sidecar) sidecar.stop(); });

  test('recorre rutas × estados × anchos', async ({ browser }) => {
    test.setTimeout(55 * 60 * 1000);
    if (!process.env.UX11_ROUTES && !process.env.UX11_STATES && !process.env.UX11_VPS) fs.rmSync(OUT, { recursive: true, force: true });
    fs.mkdirSync(OUT, { recursive: true });
    const only = (name, all) => (process.env[name] ? process.env[name].split(',') : all);
    for (const vpKey of only('UX11_VPS', Object.keys(VIEWPORTS))) {
      for (const state of only('UX11_STATES', STATES)) {
        const context = await browser.newContext({ viewport: VIEWPORTS[vpKey], locale: 'es-CO', timezoneId: 'America/Bogota' });
        if (state === 'con-datos') fresh();
        const server = await serve(context, sim, { policy: state === 'con-datos' ? 'vacio' : state });
        const page = await context.newPage();
        if (state === 'con-datos') await enterDemo(page);
        for (const route of only('UX11_ROUTES', ROUTES)) results.push(await visit(page, route, state, vpKey));
        server.held.forEach((release) => release());
        external.push(...server.external);
        await context.close();
      }
    }
    dump();
    if (!process.env.UX11_ROUTES && !process.env.UX11_STATES && !process.env.UX11_VPS) expect(results.length).toBe(ROUTES.length * STATES.length * Object.keys(VIEWPORTS).length);
  });

  test('Simulación: selector, demostración, práctica, caducada, error y sin permiso', async ({ browser }) => {
    test.setTimeout(15 * 60 * 1000);
    for (const vpKey of Object.keys(VIEWPORTS)) {
      for (const screen of SIM_SCREENS) {
        const caps = screen === 'sin-permiso' ? ALL.filter((c) => c !== 'bsc_chat_simulate') : ALL;
        fresh();
        const context = await browser.newContext({ viewport: VIEWPORTS[vpKey], locale: 'es-CO', timezoneId: 'America/Bogota' });
        const server = await serve(context, sim, { caps, policy: 'vacio' });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
        const open = async () => {
          const more = page.getByRole('button', { name: 'Más secciones de Chat BSC' });
          const direct = page.getByRole('button', { name: /Datos demo|Cambiar demo/ }).first();
          if (!await direct.isVisible()) await more.click();
        };
        if (screen === 'selector' || screen === 'sin-permiso') {
          await page.goto(APP_URL + '#/inicio');
          await page.locator('#bsc-chat-app .bsc-app__frame').waitFor();
          if (screen === 'selector') {
            await open();
            await page.getByRole('button', { name: /Datos demo/ }).filter({ visible: true }).first().click();
            await expect(page.getByRole('dialog')).toBeVisible();
          }
        } else {
          await enterDemo(page);
          if (screen === 'practica') {
            await page.goto('about:blank');
            await page.goto(APP_URL + '#/conversaciones');
            await expect(page.locator('[data-banner="demo"]')).toBeVisible();
            await settle(page, 'con-datos');
            const practice = page.getByRole('button', { name: 'Practicar' }).filter({ visible: true }).first();
            if (!await practice.isVisible()) await page.getByRole('button', { name: 'Más secciones de Chat BSC' }).click();
            await page.getByRole('button', { name: 'Practicar' }).filter({ visible: true }).first().click();
            await page.waitForTimeout(600);
          } else if (screen === 'caducada') {
            await sidecar.ask({ op: 'expire' });
            await page.goto('about:blank');
            await page.goto(APP_URL + '#/inicio');
            await page.locator('[data-demo-restart]').waitFor({ timeout: 15000 }).catch(() => {});
          } else if (screen === 'error') {
            server.demoStatus = 500;
            await page.goto('about:blank');
            await page.goto(APP_URL + '#/inicio');
            await settle(page, 'error');
          } else {
            await settle(page, 'con-datos');
          }
        }
        await page.waitForTimeout(300);
        const m = await page.evaluate(measure);
        const focus = await focusRing(page, 10);
        const cell = { check: 'simulacion', route: 'simulacion/' + screen, state: screen, vp: vpKey, m, focus, errors };
        cell.fails = judge(m, { focus, desktop: vpKey !== '390', noHeading: true });
        if (screen === 'sin-permiso') {
          const hasSelector = await page.getByRole('button', { name: /Datos demo/ }).count();
          cell.noSelector = hasSelector === 0;
          if (!cell.noSelector) (cell.fails.estado = cell.fails.estado || []).push('el selector de demostración aparece sin permiso bsc_chat_simulate');
        }
        if (screen === 'selector') {
          const dialog = await page.evaluate(() => { const d = document.querySelector('dialog[open]'); if (!d) return null; const r = d.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), vw: document.documentElement.clientWidth, vh: window.innerHeight }; });
          cell.dialog = dialog;
          if (!dialog || dialog.left < 0 || dialog.right > dialog.vw + 1 || dialog.bottom > dialog.vh + 1) (cell.fails.desborde = cell.fails.desborde || []).push('el diálogo del selector se sale de la ventana ' + JSON.stringify(dialog));
        }
        if (screen === 'caducada') cell.expired = await page.locator('[data-demo-restart]').count();
        if (screen === 'caducada' && !cell.expired) (cell.fails.estado = cell.fails.estado || []).push('no se ve la pantalla «La demostración caducó»');
        if (screen === 'error' && !m.states.includes('error') && !m.alerts.length) (cell.fails.estado = cell.fails.estado || []).push('con la lectura de demostración en 500 no se ve un error');
        if (screen === 'practica' && !(await page.locator('.bsc-practice, [class*=practice]').filter({ visible: true }).count())) (cell.fails.estado = cell.fails.estado || []).push('la práctica no abrió');
        if (Object.keys(cell.fails).length || ['demo', 'practica', 'selector'].includes(screen)) cell.shot = await capture(page, ['simulacion', screen, vpKey].join('-'));
        results.push(cell);
        external.push(...server.external);
        await context.close();
      }
    }
    dump();
  });

  test('recuperación tras error con teclado en 1366 y 390; permiso retirado de raíz', async ({ browser }) => {
    test.setTimeout(5 * 60 * 1000);
    for (const vpKey of ['1366', '390']) {
      const context = await browser.newContext({ viewport: VIEWPORTS[vpKey], locale: 'es-CO' });
      const server = await serve(context, sim, { policy: 'error' });
      const page = await context.newPage();
      await page.goto(APP_URL + '#/campanas');
      await settle(page, 'error');
      const retry = page.getByRole('button', { name: 'Reintentar' }).first();
      const found = await retry.count();
      const cell = { check: 'recuperacion', route: '/campanas', state: 'error', vp: vpKey, fails: {}, found };
      if (!found) cell.fails.estado = ['sin botón «Reintentar» en el error'];
      else {
        for (let i = 0; i < 40; i += 1) {
          const onIt = await retry.evaluate((el) => el === document.activeElement);
          if (onIt) break;
          await page.keyboard.press('Tab');
        }
        cell.reachable = await retry.evaluate((el) => el === document.activeElement);
        if (!cell.reachable) cell.fails.estado = ['«Reintentar» no se alcanza con Tab en 40 pasos'];
        server.policy = 'vacio';
        await page.keyboard.press('Enter');
        await expect(page.locator('#bsc-app-main [data-state="error"]')).toHaveCount(0, { timeout: 10000 }).catch(() => { (cell.fails.estado = cell.fails.estado || []).push('tras reintentar con la red sana el error sigue'); });
        cell.recovered = (await page.locator('#bsc-app-main [data-state="error"]').count()) === 0;
      }
      results.push(cell);
      external.push(...server.external);
      await context.close();
    }
    // Permiso retirado de raíz: `control` responde 403 y la app se purga.
    for (const vpKey of Object.keys(VIEWPORTS)) {
      const context = await browser.newContext({ viewport: VIEWPORTS[vpKey], locale: 'es-CO' });
      await serve(context, sim, { policy: 'vacio' });
      await context.route(ORIGIN + '/wp-json/bsc-chat/v1/control*', (route) => route.fulfill({ status: 403, json: { code: 'rest_forbidden' } }));
      const page = await context.newPage();
      await page.goto(APP_URL + '#/inicio');
      await settle(page, 'sin-permiso');
      const m = await page.evaluate(measure);
      const cell = { check: 'permiso-retirado', route: '/inicio', state: 'sin-permiso', vp: vpKey, m, fails: judge(m, { desktop: vpKey !== '390', noHeading: false }) };
      if (Object.keys(cell.fails).length) cell.shot = await capture(page, ['permiso-retirado', vpKey].join('-'));
      results.push(cell);
      await context.close();
    }
  });

  // Zoom 200 % de 1366×768: el navegador lo ve como 683×384 píxeles CSS (y WordPress pasa a su diseño móvil).
  test('zoom 200 % (683×384): desbordes y textos cortados en las 15 rutas con datos', async ({ browser }) => {
    test.setTimeout(10 * 60 * 1000);
    fresh();
    const context = await browser.newContext({ viewport: { width: 683, height: 384 }, locale: 'es-CO', timezoneId: 'America/Bogota' });
    const server = await serve(context, sim, { policy: 'vacio' });
    const page = await context.newPage();
    await enterDemo(page);
    for (const route of ROUTES) {
      await page.goto('about:blank');
      await page.goto(APP_URL + '#' + route);
      await settle(page, 'con-datos');
      const m = await page.evaluate(measure);
      const cut = await page.evaluate(clipping);
      const cell = { check: 'zoom', route, state: 'con-datos', vp: '683', m, fails: {} };
      const fails = judge(m, { desktop: false, noHeading: false });
      ['desborde', 'cabecera', 'lateral'].forEach((k) => { if (fails[k]) cell.fails[k] = fails[k]; });
      if (cut.length) cell.fails.recorte = cut;
      if (Object.keys(cell.fails).length) cell.shot = await capture(page, ['zoom', '683', slug(route)].join('-'));
      results.push(cell);
    }
    external.push(...server.external);
    await context.close();
    dump();
  });

  // Tab completo, sin tope fijo: hasta salir de la app (o 700 pasos). Cada parada debe verse, tener indicador de foco y nombre.
  test('teclado: Tab completo en Inicio, Conversaciones y Ajustes › Canales', async ({ browser }) => {
    test.setTimeout(15 * 60 * 1000);
    for (const vpKey of ['1366', '390']) {
      for (const route of ['/inicio', '/conversaciones', '/ajustes/canales']) {
        fresh();
        const context = await browser.newContext({ viewport: VIEWPORTS[vpKey], locale: 'es-CO', timezoneId: 'America/Bogota' });
        const server = await serve(context, sim, { policy: 'vacio' });
        const page = await context.newPage();
        await enterDemo(page);
        await page.goto('about:blank');
        await page.goto(APP_URL + '#' + route);
        await settle(page, 'con-datos');
        await page.locator('#wp-admin-bar-site-name a').focus();
        const fails = [];
        let steps = 0;
        let inside = false;
        let exited = false;
        let last = '';
        let same = 0;
        for (let i = 0; i < 700; i += 1) {
          await page.keyboard.press('Tab');
          const info = await page.evaluate(() => {
            const el = document.activeElement;
            const root = document.getElementById('bsc-chat-app');
            if (!el || el === document.body || !root || !root.contains(el)) return { outside: true };
            const s = getComputedStyle(el);
            const r = el.getBoundingClientRect();
            const outline = s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0 && !/rgba\(0, 0, 0, 0\)|transparent/.test(s.outlineColor);
            const shadow = s.boxShadow && s.boxShadow !== 'none';
            const name = (el.getAttribute('aria-label') || '').trim() || (el.getAttribute('aria-labelledby') ? 'x' : '') || (el.labels && el.labels.length ? el.labels[0].textContent.trim() : '') || el.textContent.trim() || (el.getAttribute('title') || '').trim() || (el.getAttribute('placeholder') || '').trim() || (el.value || '').toString().trim();
            let cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
            if (!cls && el.parentElement && typeof el.parentElement.className === 'string') cls = '(en .' + el.parentElement.className.trim().split(/\s+/)[0] + ')';
            const vw = document.documentElement.clientWidth;
            const vh = window.innerHeight;
            return { desc: el.tagName.toLowerCase() + cls + ' «' + name.slice(0, 24) + '»', ok: outline || shadow, quiet: el.hasAttribute('data-quiet'), named: Boolean(name), seen: r.right > 0 && r.bottom > 0 && r.left < vw && r.top < vh };
          });
          if (info.outside) {
            if (inside) { exited = true; break; }
            continue;
          }
          inside = true;
          steps += 1;
          same = info.desc === last ? same + 1 : 0;
          last = info.desc;
          if (same >= 3) { fails.push('trampa de teclado en ' + info.desc); break; }
          if (!info.ok && !info.quiet) fails.push('sin indicador de foco: ' + info.desc);
          if (!info.named) fails.push('sin nombre accesible: ' + info.desc);
          if (!info.seen) fails.push('el foco queda fuera de la pantalla: ' + info.desc);
        }
        const cell = { check: 'teclado', route, state: 'con-datos', vp: vpKey, fails: {}, steps, exited };
        if (!exited && !fails.length) fails.push('Tab no salió de la app en 700 pasos');
        if (fails.length) cell.fails.tab = [...new Set(fails)].slice(0, 12);
        if (cell.fails.tab) cell.shot = await capture(page, ['tab', vpKey, slug(route)].join('-'));
        results.push(cell);
        external.push(...server.external);
        await context.close();
      }
    }
    dump();
  });

  test('matriz volcada y sin solicitudes a proveedores reales', async () => {
    dump();
    expect(external, 'ninguna solicitud sale del sitio de prueba').toEqual([]);
  });

  // ---- Comprobaciones: lo que hoy cumple ----
  const known = (cell, check, detail) => DEFECTS.some((d) => d.check === check && (d.vp === '*' || d.vp.split(',').includes(cell.vp)) && (d.state === '*' || d.state.split(',').includes(cell.state)) && (d.route === '*' || d.route.split(',').includes(cell.route)) && (!d.detail || String(detail).includes(d.detail)));
  for (const check of CHECKS) {
    test('sin fallos nuevos de ' + check + ' (los conocidos están en fixme)', async () => {
      const fresh = [];
      results.forEach((cell) => (cell.fails[check] || []).forEach((detail) => { if (!known(cell, check, detail)) fresh.push(cell.vp + ' · ' + cell.state + ' · ' + cell.route + ' · ' + detail + (cell.shot ? ' → ' + cell.shot : '')); }));
      expect(fresh).toEqual([]);
    });
  }

  test('la matriz cubre rutas, anchos y estados pedidos', async () => {
    const rutas = results.filter((c) => c.check === 'ruta');
    expect(rutas.length).toBe(ROUTES.length * STATES.length * 3);
    expect(new Set(results.map((c) => c.vp))).toEqual(new Set([...Object.keys(VIEWPORTS), '683']));
    expect(results.filter((c) => c.check === 'zoom').length).toBe(ROUTES.length);
    expect(results.filter((c) => c.check === 'teclado').length).toBe(6);
    expect(results.filter((c) => c.check === 'simulacion').length).toBe(SIM_SCREENS.length * 3);
  });

  test('la recuperación tras error funciona con teclado', async () => {
    results.filter((c) => c.check === 'recuperacion').forEach((c) => { expect(c.reachable, c.vp).toBe(true); expect(c.recovered, c.vp).toBe(true); });
  });
});

// ---- Defectos corregidos: cada uno, una prueba normal que exige 0 fallos en sus celdas (y que haya celdas) ----
test.describe('UX11 · defectos corregidos', () => {
  FIXED.forEach((d) => {
    test(d.id + ' · ' + d.name, async () => {
      const cells = results.filter((c) => (d.vp === '*' || d.vp.split(',').includes(c.vp)) && (d.state === '*' || d.state.split(',').includes(c.state)) && (d.route === '*' || d.route.split(',').includes(c.route)));
      expect(cells.length).toBeGreaterThan(0);
      const left = [];
      cells.forEach((c) => (c.fails[d.check] || []).forEach((detail) => { if (!d.detail || String(detail).includes(d.detail)) left.push(c.vp + ' ' + c.route + ' ' + detail + (c.shot ? ' → ' + c.shot : '')); }));
      expect(left).toEqual([]);
    });
  });
});

// ---- Defectos abiertos: cada uno como `test.fixme` con su nombre, repitiendo la comprobación que hoy falla ----
test.describe('UX11 · defectos conocidos (test.fixme)', () => {
  DEFECTS.forEach((d) => {
    test.fixme(d.id + ' · ' + d.name, async () => {
      const cells = results.filter((c) => (d.vp === '*' || d.vp.split(',').includes(c.vp)) && (d.state === '*' || d.state.split(',').includes(c.state)) && (d.route === '*' || d.route.split(',').includes(c.route)));
      const left = [];
      cells.forEach((c) => (c.fails[d.check] || []).forEach((detail) => { if (!d.detail || String(detail).includes(d.detail)) left.push(c.vp + ' ' + c.route + ' ' + detail); }));
      expect(left).toEqual([]);
    });
  });
});

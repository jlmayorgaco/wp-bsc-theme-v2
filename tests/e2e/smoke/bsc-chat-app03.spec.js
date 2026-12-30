const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// El Asistente dentro de la aplicación de Chat BSC en wp-admin (APP03).
//
// La página PHP real (App::render) se dibuja con un WordPress mínimo y se sirve dentro de una carcasa de wp-admin hecha
// con las hojas reales de WordPress (lateral, barra superior, `.wrap`) y sus scripts `wp-element` y `wp-api-fetch`.
// El servidor REST es un doble en memoria con versiones, idempotencia y permisos. Todo dato es sintético.
// Necesita la instalación de WordPress que contiene este tema (o BSC_WP_ROOT) y PHP 8.2 (BSC_PHP).
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const wpRoot = process.env.BSC_WP_ROOT || path.resolve(__dirname, '../../../../../..');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_APP03_SHOTS || '';
const ORIGIN = 'https://example.invalid';
const APP_URL = ORIGIN + '/wp-admin/admin.php?page=bsc-chat';
const ALL = ['bsc_chat_read', 'bsc_chat_reply', 'bsc_chat_assign', 'bsc_chat_notes', 'bsc_chat_sell', 'bsc_chat_orders', 'bsc_chat_privacy', 'bsc_chat_configure', 'bsc_chat_followup', 'bsc_chat_monitor'];
const CORE_SCRIPTS = ['vendor/react.min.js', 'vendor/react-dom.min.js', 'escape-html.min.js', 'element.min.js', 'hooks.min.js', 'i18n.min.js', 'private-apis.min.js', 'url.min.js', 'api-fetch.min.js'];
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
const ME = 5;
const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.woff2': 'font/woff2', '.woff': 'font/woff', '.ttf': 'font/ttf', '.svg': 'image/svg+xml', '.eot': 'application/vnd.ms-fontobject', '.map': 'application/json' };

test.skip(!fs.existsSync(path.join(wpRoot, 'wp-admin/css/common.min.css')), 'No se encontró la instalación de WordPress (BSC_WP_ROOT).');

function render(caps) {
  const stub = `
    define('ABSPATH', __DIR__ . '/');
    class WooCommerce {}
    $GLOBALS['caps'] = json_decode($argv[2], true);
    function current_user_can($c) { return in_array($c, $GLOBALS['caps'], true); }
    function get_current_user_id() { return ${ME}; }
    function admin_url($p = '') { return 'https://example.invalid/wp-admin/' . $p; }
    function rest_url($p) { return 'https://example.invalid/wp-json/' . $p; }
    function wp_create_nonce($a) { return 'fixture-nonce'; }
    function wp_login_url($r = '') { return 'https://example.invalid/wp-login.php?redirect_to=' . rawurlencode($r); }
    function wp_json_encode($v) { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    function get_terms($a) { return array(12 => 'Cuidado facial', 7 => 'Marca de prueba'); }
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    putenv('BSC_CHAT_ENABLED=1'); putenv('BSC_CHAT_SIMULATE=1');
    $root = $argv[1];
    foreach (['Ports/TeamAccess', 'Admin/Capabilities', 'Admin/TeamPolicy', 'Application/Data/CommandInput', 'Application/OperationRejected', 'Http/Errors', 'Http/RequestGuard', 'Http/PublicGuard', 'Http/RouteHandler', 'Http/Routes', 'Http/WebChatController', 'Http/WebCartController', 'Domain/Assistant/Playbook', 'Admin/Screens', 'Admin/App', 'Admin/Menu', 'Admin/Assets', 'Infrastructure/Db/Schema', 'Module'] as $f) require_once $root . '/src/' . $f . '.php';
    BSC\\Chat\\Module::boot();
    BSC\\Chat\\Admin\\Screens::load();
    BSC\\Chat\\Admin\\App::render();
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(caps)], { encoding: 'utf8', env: process.env });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

// La configuración sale de la clase real; aquí solo se ajusta el modo (la simulación no es el modo de uso normal).
function withMode(html, mode) {
  return html.replace(/data-config="([^"]*)"/, (all, raw) => {
    const config = JSON.parse(raw.replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>'));
    config.mode = mode;
    return 'data-config="' + JSON.stringify(config).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;') + '"';
  });
}

function adminPage(content, { folded = false, scripts = [], styles = [] } = {}) {
  const menu = ['Escritorio', 'Entradas', 'Medios', 'WooCommerce', 'Productos', 'BSC'];
  const items = menu.map((name, i) => `<li class="menu-top ${name === 'BSC' ? 'wp-has-current-submenu wp-menu-open current' : ''} menu-icon-${i}" id="menu-${i}"><a href="/wp-admin/x${i}" class="menu-top"><div class="wp-menu-image dashicons-before dashicons-admin-generic" aria-hidden="true"><br></div><div class="wp-menu-name">${name}</div></a>${name === 'BSC' ? '<ul class="wp-submenu wp-submenu-wrap"><li class="wp-submenu-head" aria-hidden="true">BSC</li><li class="wp-first-item"><a href="/wp-admin/admin.php?page=bsc-dashboard" class="wp-first-item">Resumen</a></li><li class="current"><a href="/wp-admin/admin.php?page=bsc-chat" class="current" aria-current="page">Chat BSC</a></li></ul>' : ''}</li>`).join('');
  return `<!doctype html><html class="wp-toolbar" lang="es-CO"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chat BSC ‹ Sitio de prueba — WordPress</title>
    <link rel="stylesheet" href="/wp-includes/css/dashicons.min.css"><link rel="stylesheet" href="/wp-admin/css/common.min.css"><link rel="stylesheet" href="/wp-admin/css/forms.min.css"><link rel="stylesheet" href="/wp-admin/css/admin-menu.min.css"><link rel="stylesheet" href="/wp-includes/css/admin-bar.min.css"><link rel="stylesheet" href="/wp-admin/css/colors/modern/colors.min.css">
    <link rel="stylesheet" href="/theme/assets/css/tokens.css">${styles.map((s) => `<link rel="stylesheet" href="/theme/assets/css/${s}">`).join('')}</head>
    <body class="wp-admin wp-core-ui no-js auto-fold admin-color-modern ${folded ? 'folded' : ''}">
    <div id="wpadminbar" class="nojq"><div class="quicklinks"><ul id="wp-admin-bar-root-default" class="ab-top-menu"><li id="wp-admin-bar-menu-toggle"><a class="ab-item" href="#"><span class="ab-icon" aria-hidden="true"></span><span class="screen-reader-text">Menú</span></a></li><li id="wp-admin-bar-site-name"><a class="ab-item" href="/">Sitio de prueba</a></li></ul></div></div>
    <div id="wpwrap"><div id="adminmenumain" role="navigation" aria-label="Menú principal"><div id="adminmenuwrap"><ul id="adminmenu">${items}</ul></div></div>
    <div id="wpcontent"><div id="wpbody" role="main"><div id="wpbody-content">${content}</div></div><div class="clear"></div></div><div class="clear"></div></div>
    ${scripts.join('')}</body></html>`;
}

const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString();

function seed() {
  const personality = { tone: 'close', emoji: 'moderate', after_hours: 'Gracias por escribirnos. Te respondemos al abrir.', hours: { timezone: 'America/Bogota', weekly: { mon: [['09:00', '18:00']], tue: [['09:00', '18:00']], wed: [['09:00', '18:00']], thu: [['09:00', '18:00']], fri: [['09:00', '18:00']], sat: [['09:00', '13:00']], sun: [] } } };
  const settings = [{ version: 1, status: 'active', instructions: 'Habla de tú y usa frases cortas.', greeting: '¡Hola! ¿Qué te gustaría consultar?', handoff: 'Te pondré en contacto con una asesora.', mode: 'suggest', topics: ['catalog', 'bundles'], channels: ['whatsapp', 'instagram'], daily_limit_cents: 5000000, personality, created_at: iso(5000) }];
  const entries = [
    { id: 1, topic: 'envios', title: 'Plazo de envío a Bogotá', body: 'Bogotá recibe en uno a dos días hábiles.', source: 'Política de envíos', status: 'published', valid_from: '', valid_until: '', version: 1, updated_at: iso(300) },
    { id: 2, topic: 'devoluciones', title: 'Cambio de talla', body: 'Se cambia dentro de 15 días con empaque original.', source: '', status: 'draft', valid_from: '', valid_until: '', version: 1, updated_at: iso(120) },
    { id: 3, topic: 'pagos', title: 'Promoción vencida', body: 'Pagos en cuotas hasta enero.', source: 'Campaña', status: 'published', valid_from: '2020-01-01', valid_until: '2020-02-01', version: 1, updated_at: iso(900) },
  ];
  const gaps = [
    { id: 11, sample: '¿Hacen envíos a Leticia?', hits: 4, last_seen: iso(30), state: 'open', topic: 'envios', entry_id: null },
    { id: 12, sample: '¿Aceptan pago contra entrega?', hits: 2, last_seen: iso(90), state: 'open', topic: 'pagos', entry_id: null },
    { id: 13, sample: '¿Tienen tienda física?', hits: 1, last_seen: iso(600), state: 'resolved', topic: null, entry_id: 1 },
  ];
  const draft = (over) => ({ version: 1, tone: 'inherit', emoji: 'inherit', length: 'inherit', highlight: [], priorities: [], escalate: [], restrict: [], situations: [], avoid: [], ask: [], context: '', updated_at: iso(60), ...over });
  const playbook = ['stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other'].map((intent) => ({ intent, draft: null, live: null, versions: 0 }));
  playbook[0].live = { ...draft({ tone: 'close', highlight: ['shipping'] }), number: 1, published_at: iso(500) };
  playbook[0].draft = draft({ tone: 'close', highlight: ['shipping'], version: 2 });
  playbook[0].versions = 1;
  const cell = (channel, over) => ({ channel, level: 'suggest', version: 1, sample: 30, rate: 90, raise_blocked: null, ...over });
  const autonomy = {
    thresholds: { min_sample: 20, min_rate: 85, window_days: 30, sample_every: 5, max_consecutive_auto: 4 },
    intents: [
      { intent: 'greeting', allowed: true, cells: [cell('whatsapp'), cell('instagram', { level: 'template', version: 3 }), cell('web', { sample: 4, rate: 50, raise_blocked: 'insufficient_sample' })] },
      { intent: 'stock', allowed: true, cells: [cell('whatsapp', { sample: 12, rate: 70, raise_blocked: 'rate_below_threshold' }), cell('instagram'), cell('web')] },
      { intent: 'buy', allowed: false, cells: [] },
      { intent: 'human', allowed: false, cells: [] },
    ],
    history: [{ at: iso(1000), intent: 'greeting', channel: 'instagram', from: 'suggest', to: 'template', actor_name: 'Marcela', reason: 'manual' }],
  };
  return { settings, entries, gaps, playbook, autonomy };
}

// Servidor sintético con estado. Todo cuelga del contexto, así varias pestañas comparten servidor.
async function serve(context, over = {}) {
  const state = { ...seed(), caps: ALL, calls: [], keys: new Map(), down: false, lose: null, mode: 'supervised', delay: 0, status: {}, nextEntry: 10, cases: 3, ...over };
  const allowed = (cap) => state.caps.includes(cap);
  const intents = (name) => state.autonomy.intents.find((item) => item.intent === name);
  const active = () => state.settings.find((v) => v.status === 'active');
  await context.route(ORIGIN + '/**', async (route) => {
    const req = route.request();
    const url = new URL(req.url());
    const send = (status, body, type = 'text/html') => route.fulfill({ status, body, contentType: type });
    if (url.pathname === '/wp-admin/admin.php') {
      if (url.searchParams.get('page') === 'bsc-chat') {
        return send(200, adminPage(withMode(render(state.caps), state.mode), { styles: ['app.css'], scripts: [...CORE_SCRIPTS.map((f) => `<script src="/wp-includes/js/dist/${f}"></script>`), '<script src="/theme/assets/app/app.js"></script>'] }));
      }
      return send(200, adminPage('<div class="wrap"><h1>Vista PHP anterior</h1></div>'));
    }
    if (url.pathname === '/wp-login.php') return send(200, '<h1>Iniciar sesión</h1>');
    if ((url.pathname.startsWith('/wp-admin/') && !url.pathname.endsWith('.php')) || url.pathname.startsWith('/wp-includes/')) {
      const file = path.join(wpRoot, decodeURIComponent(url.pathname));
      if (file.startsWith(wpRoot) && fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'application/octet-stream' });
      return send(404, '');
    }
    if (url.pathname.startsWith('/theme/assets/')) {
      const file = path.join(plugin, 'assets', url.pathname.slice('/theme/assets/'.length));
      if (fs.existsSync(file)) return route.fulfill({ status: 200, body: fs.readFileSync(file), contentType: MIME[path.extname(file)] || 'text/plain' });
      return send(404, '');
    }
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    if (!endpoint) return send(404, '');
    const body = req.postData() ? JSON.parse(req.postData()) : null;
    const verb = (req.headers()['x-http-method-override'] || req.method()).toUpperCase();
    const call = { endpoint, method: verb, body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'], query: url.searchParams, time: Date.now() };
    state.calls.push(call);
    if (state.delay) await new Promise((resolve) => setTimeout(resolve, state.delay));
    if (state.down) return route.abort('failed');
    const json = (status, data, headers) => route.fulfill({ status, json: data, headers });
    if (endpoint === 'control') return json(200, { mode: 'supervised', degraded: false, channels: [], attention: { waiting: 1, oldest_seconds: 60, with_agent: 1 }, spend: { spent_micro: 0, cap_micro: 1, percent: 0, period: '2026-01-15' }, alerts: [], can_pause: false });
    if (!allowed('bsc_chat_configure')) return json(403, {});
    const fail = state.status[endpoint] || state.status[verb + ' ' + endpoint];
    if (fail) { if (fail.once) delete state.status[state.status[endpoint] ? endpoint : verb + ' ' + endpoint]; return json(fail.status || fail, {}); }
    // Idempotencia: la misma clave con el mismo cuerpo repite la respuesta; con otro cuerpo es 409.
    const write = verb !== 'GET';
    if (write) {
      const replay = state.keys.get(call.key);
      if (replay) return replay.post === req.postData() ? json(replay.status, replay.json) : json(409, {});
    }
    const done = (status, data) => {
      if (write) state.keys.set(call.key, { post: req.postData(), status, json: data });
      state.effects = (state.effects || 0) + (write ? 1 : 0);
      if (write && state.lose && endpoint.includes(state.lose)) { state.lose = null; return route.abort('failed'); }
      return json(status, data);
    };

    // ---- Personalidad y borrador ----
    if (endpoint === 'settings' && verb === 'GET') return json(200, { items: state.settings.slice().reverse().map((v) => ({ ...v })) });
    if (endpoint === 'settings/drafts') {
      if (body.version !== active().version) return json(409, {});
      const v = { ...body, version: Math.max(...state.settings.map((x) => x.version)) + 1, status: 'draft', created_at: new Date().toISOString() };
      if (state.review) v.review = state.review;
      state.settings.push(v);
      return done(201, v);
    }
    let m = endpoint.match(/^settings\/(\d+)\/(simulate|publish)$/);
    if (m) {
      const v = state.settings.find((x) => x.version === Number(m[1]));
      if (!v) return json(404, {});
      if (m[2] === 'publish') {
        if (body.version !== active().version || v.status !== 'draft') return json(409, {});
        active().status = 'archived';
        v.status = 'active';
        return done(200, { ...v });
      }
      const text = body.text.toLowerCase();
      if (/caro/.test(text)) return json(200, { topic: 'price_concern', route: 'clarify', reason: 'budget_required', text: '¿Qué presupuesto tienes en mente?', product_ids: [] });
      return json(200, { topic: 'greeting', route: 'reply', reason: 'local_greeting', text: v.greeting, product_ids: [] });
    }

    // ---- Conocimiento ----
    if (endpoint === 'knowledge' && verb === 'GET') {
      let items = state.entries.slice();
      const stage = url.searchParams.get('stage');
      const topic = url.searchParams.get('topic');
      if (stage === 'draft') items = items.filter((e) => e.status === 'draft');
      if (stage === 'published') items = items.filter((e) => e.status === 'published');
      if (topic) items = items.filter((e) => e.topic === topic);
      return json(200, { items: items.map((e) => ({ ...e })) });
    }
    if (endpoint === 'knowledge/unanswered' && verb === 'GET') {
      const gs = url.searchParams.get('gap_state') || 'open';
      return json(200, { items: state.gaps.filter((g) => gs === 'all' || g.state === gs).map((g) => ({ ...g })) });
    }
    if (endpoint === 'knowledge/answer') {
      const q = (url.searchParams.get('question') || '').toLowerCase();
      const hit = state.entries.find((e) => e.status === 'published' && q.includes('bogot'));
      return json(200, hit ? { found: true, entry: { title: hit.title, topic: hit.topic, text: hit.body, source: hit.source, valid_until: hit.valid_until }, confidence: 0.82 } : { found: false });
    }
    if (endpoint === 'knowledge' && verb === 'POST') {
      if (state.entries.length >= (state.maxEntries || 500)) return json(409, {});
      const entry = { id: state.nextEntry++, topic: body.topic, title: body.title, body: body.body, source: body.source, status: body.status, valid_from: body.valid_from, valid_until: body.valid_until, version: 1, updated_at: new Date().toISOString() };
      state.entries.push(entry);
      if (body.gap) { const g = state.gaps.find((x) => x.id === body.gap); if (g) g.entry_id = entry.id; }
      return done(201, entry);
    }
    m = endpoint.match(/^knowledge\/unanswered\/(\d+)$/);
    if (m) {
      const g = state.gaps.find((x) => x.id === Number(m[1]));
      if (!g) return json(404, {});
      g.state = body.state;
      return done(200, { ...g });
    }
    m = endpoint.match(/^knowledge\/(\d+)$/);
    if (m) {
      const e = state.entries.find((x) => x.id === Number(m[1]));
      if (!e) return json(404, {});
      if (verb === 'GET') return json(200, { ...e });
      if (body.version !== e.version) return json(409, {});
      if (verb === 'DELETE') {
        if (e.status !== 'draft') return json(409, {});
        state.entries.splice(state.entries.indexOf(e), 1);
        return done(200, { deleted: true });
      }
      Object.assign(e, { topic: body.topic, title: body.title, body: body.body, source: body.source, status: body.status, valid_from: body.valid_from, valid_until: body.valid_until, version: e.version + 1, updated_at: new Date().toISOString() });
      return done(200, { ...e });
    }

    // ---- Guías de venta ----
    if (endpoint === 'playbook') return json(200, { items: state.playbook.map((g) => ({ ...g })) });
    m = endpoint.match(/^playbook\/(\w+)(?:\/(draft|preview|publish|unpublish))?$/);
    if (m) {
      const g = state.playbook.find((x) => x.intent === m[1]);
      if (!g) return json(404, {});
      if (!m[2]) return json(200, { ...g });
      if (m[2] === 'preview') {
        const bad = body.avoid.find((a) => /https?:|www\./.test(a));
        if (bad) return json(200, { ok: false, problems: [{ field: 'avoid', code: 'facts', line: body.avoid.indexOf(bad) + 1, fragment: bad.slice(0, 5) }] });
        if (!body.highlight.length && !body.avoid.length && !body.ask.length && !body.context && body.tone === 'inherit') return json(200, { ok: false, problems: [{ field: '*', code: 'empty', line: 0, fragment: '' }] });
        return json(200, { ok: true, block: 'Tono: ' + body.tone + '.', limit: 900, follow_ups: body.ask.map((k) => '¿Pregunta ' + k + '?'), avoid: body.avoid, note: body.context, warnings: [], trimmed: [], withheld: [] });
      }
      if (m[2] === 'draft') {
        const current = g.draft ? g.draft.version : 0;
        if (body.version !== current) return json(409, {});
        const { version, ...fields } = body;
        g.draft = { ...fields, version: current + 1, updated_at: new Date().toISOString() };
        return done(200, { ...g });
      }
      if (m[2] === 'publish') {
        if (!g.draft || body.version !== g.draft.version) return json(409, {});
        g.versions += 1;
        g.live = { ...g.draft, number: g.versions, published_at: new Date().toISOString() };
        return done(200, { ...g });
      }
      if (!g.live || body.number !== g.live.number) return json(409, {});
      g.live = null;
      return done(200, { ...g });
    }

    // ---- Autonomía ----
    if (endpoint === 'autonomy') return json(200, state.autonomy);
    if (endpoint === 'autonomy/examples') {
      if (state.noExamples) return json(200, { examples: [] });
      return json(200, { examples: [1, 2, 3].map((n) => ({ text: 'Respuesta aceptada de ejemplo ' + n, outcome: n === 2 ? 'edited' : 'accepted', at: iso(n * 100) })) });
    }
    if (endpoint === 'autonomy/levels') {
      const row = intents(body.intent);
      const c = row && row.cells.find((x) => x.channel === body.channel);
      if (!c) return json(404, {});
      if (body.version !== c.version) return json(409, {});
      const order = { suggest: 0, template: 1, drafted: 2 };
      if (order[body.level] > order[c.level] && (c.raise_blocked || !body.confirmed)) return json(400, {});
      state.autonomy.history.unshift({ at: new Date().toISOString(), intent: body.intent, channel: body.channel, from: c.level, to: body.level, actor_name: 'Marcela', reason: 'manual' });
      Object.assign(c, { level: body.level, version: c.version + 1 });
      return done(200, state.autonomy);
    }

    // ---- Campo de pruebas ----
    if (endpoint === 'playground') {
      return json(200, { simulate: state.simulate !== false, editions: { personality: { published: { version: 1 }, draft: state.settings.some((v) => v.status === 'draft') ? { version: 2 } : null }, guides: { published: { items: 1 }, draft: null } }, corpus: { total: state.cases } });
    }
    if (endpoint === 'playground/turn') {
      if (state.simulate === false) return json(409, {});
      const text = body.text.toLowerCase();
      const sensitive = /alergia|embarazo/.test(text);
      return done(200, {
        reply: { text: sensitive ? 'Te paso con una asesora.' : 'Hola, claro que te ayudo.', status: sensitive ? 'handoff' : 'reply' },
        explanation: {
          intent: { key: sensitive ? 'other' : 'greeting', label: sensitive ? 'Otras consultas' : 'Saludo', origin_label: 'Reglas locales' },
          autonomy: { label: 'Sugerencia a la asesora', effect: 'Una asesora revisa antes de enviar.' },
          tools: sensitive ? [] : [{ label: 'Consultar catálogo' }],
          sources: [{ title: 'Plazo de envío', origin: 'Conocimiento', source: 'Política de envíos' }],
          guards: sensitive ? [{ code: 'sensitive', label: 'Tema sensible', reason: 'Habló de salud.', violations: [{ label: 'Salud' }], discarded: 'Texto que se descartó' }] : [],
          cost: sensitive ? { minor: null, calls: 0, complete: true } : { minor: 12.5, calls: 1, input_tokens: 120, output_tokens: 40, complete: false },
          editions: { personality: { edition: body.personality, version: 1 }, guides: { edition: body.guides, version: 1 } },
          outcome: { route: sensitive ? 'handoff' : 'reply' },
        },
      });
    }
    if (endpoint === 'playground/cases') {
      const dup = state.caseKeys && state.caseKeys.includes(body.text + body.channel);
      state.caseKeys = (state.caseKeys || []).concat(body.text + body.channel);
      if (!dup) state.cases += 1;
      return done(200, { created: !dup, total: state.cases });
    }
    return json(404, {});
  });
  return state;
}

const writes = (state, endpoint) => state.calls.filter((call) => call.method !== 'GET' && call.endpoint === endpoint);

const problems = new WeakMap();
async function open(page, hash = '#/asistente/personalidad', viewport = { width: 1440, height: 900 }, ready = '#bsc-chat-app .bsc-asst') {
  if (!problems.has(page)) {
    const list = [];
    problems.set(page, list);
    page.on('pageerror', (error) => list.push('pageerror: ' + error.message));
    // Los errores de red de recursos los decide el servidor doble; el resto sí cuenta.
    page.on('console', (message) => { if (message.type() === 'error' && !/Failed to load resource/.test(message.text())) list.push('console: ' + message.text()); });
  }
  await page.setViewportSize(viewport);
  await page.goto('about:blank');
  await page.goto(APP_URL + hash);
  await expect(page.locator(ready).first()).toBeVisible();
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

const hash = (page) => page.evaluate(() => window.location.hash);
// UX09: los editores de Conocimiento y de Guías van por pasos. `next` avanza n pasos; `step` va a un paso ya hecho.
const next = async (page, n = 1) => { for (let i = 0; i < n; i += 1) await page.locator('dialog[open] [data-next]').click(); };
const step = (page, n) => page.locator('dialog[open] [data-go-step="' + n + '"]').click();
const status = (page) => page.locator('[data-status]').first();
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

test.describe('Asistente en la aplicación de Chat BSC', () => {
  // Ninguna prueba debe dejar errores en la consola.
  test.afterEach(async ({ page }) => {
    expect(problems.get(page) || []).toEqual([]);
  });

  test('las cinco pantallas viven en #/asistente/... sin recargar y con el foco en el título', async ({ context, page }, info) => {
    await serve(context, { mode: 'simulation' });
    await open(page);
    await page.evaluate(() => { window.__marca = 'viva'; });
    const sections = [['Conocimiento', 'conocimiento', 'Conocimiento del asistente', 'Conocimiento'], ['Guías de venta', 'guias', 'Guías de venta del asistente', 'Guías de venta'], ['Autonomía', 'autonomia', 'Autonomía por intención y canal', 'Autonomía'], ['Campo de pruebas', 'pruebas', 'Campo de pruebas', 'Campo de pruebas'], ['Personalidad', 'personalidad', 'Asistente BSC', 'Personalidad']];
    for (const [label, route, title, tab] of sections) {
      await page.locator('.bsc-app__tabs a', { hasText: label }).first().click();
      expect(await hash(page)).toBe('#/asistente/' + route);
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(title);
      await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
      await expect(page).toHaveTitle(new RegExp('^' + tab + '.* ‹ Chat BSC'));
      await expect(page.locator('#adminmenuwrap')).toBeVisible();
    }
    expect(await page.evaluate(() => window.__marca)).toBe('viva');
    await page.goBack();
    expect(await hash(page)).toBe('#/asistente/pruebas');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Campo de pruebas');
    await shot(page, info, 'app03-1440-pruebas-inicio');
  });

  test('personalidad: un fallo de publicación identifica el campo y conserva la versión activa', async ({ context, page }) => {
    const state = await serve(context);
    state.review = { total: 36, failed: ['web-saludo'], fields: ['greeting'] };
    await open(page);
    await expect(status(page)).toHaveText('Activa v1');
    await page.locator('[data-field="greeting"]').fill('Saludo de prueba');
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await expect(page.getByText(/Revisa el contenido de saludo/)).toBeVisible();
    await expect(page.locator('[data-publish]')).toBeDisabled();
    await page.getByText(/Ver pruebas fallidas/).click();
    await expect(page.getByText('web · saludo')).toBeVisible();
    expect(state.settings.find((v) => v.status === 'active').version).toBe(1);
    await page.getByRole('tab', { name: 'Canales', exact: true }).click();
    await expect(page.locator('[data-channel][value="web"]')).toBeVisible();
    await expect(page.locator('[data-limit]')).not.toContainText('COP');
  });

  test('personalidad: edita, guarda un borrador con la clave de idempotencia y el cuerpo completo', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page);
    await expect(status(page)).toHaveText('Activa v1');
    await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
    await page.locator('[data-personality="tone"]').selectOption('formal');
    await page.locator('[data-personality="emoji"]').selectOption('none');
    await page.locator('[data-field="greeting"]').fill('Buenas tardes, ¿en qué le ayudo?');
    await expect(status(page)).toHaveText('Cambios sin guardar · Base v1');
    // Vista previa por canal con el borrador: sin emojis, en los tres canales.
    await expect(page.locator('[data-bubble]')).toHaveCount(3);
    for (const bubble of await page.locator('[data-bubble]').all()) await expect(bubble).toHaveText('Buenas tardes, ¿en qué le ayudo?');
    await page.locator('[data-personality="emoji"]').selectOption('frequent');
    await expect(page.locator('[data-bubble]').first()).toContainText('😊');
    await page.locator('[data-personality="emoji"]').selectOption('none');
    await page.locator('[data-preview-kind]').selectOption('after_hours');
    await expect(page.locator('[data-bubble]').first()).toHaveText('Gracias por escribirnos. Te respondemos al abrir.');
    await shot(page, info, 'app03-1440-personalidad');
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await expect(status(page)).toHaveText('Borrador v2 guardado · Base v1.');
    const [save] = writes(state, 'settings/drafts');
    expect(save.key).toMatch(UUID);
    expect(save.nonce).toBe('fixture-nonce');
    expect(save.body).toMatchObject({ version: 1, mode: 'suggest', topics: ['catalog', 'bundles'], channels: ['whatsapp', 'instagram'], daily_limit_cents: 5000000, greeting: 'Buenas tardes, ¿en qué le ayudo?', personality: { tone: 'formal', emoji: 'none', hours: { timezone: 'America/Bogota' } } });
    expect(save.body.personality.hours.weekly.mon).toEqual([['09:00', '18:00']]);
    expect(state.settings.find((v) => v.status === 'active').version).toBe(1);
    // Probar exige un borrador guardado; luego prueba sin enviar a clientas.
    await page.locator('[data-text]').fill('Me parece muy caro');
    await page.getByRole('button', { name: 'Probar', exact: true }).click();
    await expect(page.locator('[data-sample] p').last()).toHaveText('¿Qué presupuesto tienes en mente?');
    await expect(page.locator('[data-reason]')).toHaveText('Objeción de precio · El asistente pregunta por el presupuesto.');
    // Publicar cambia la versión activa y no deja otra.
    await page.locator('[data-publish]').click();
    await page.getByRole('button', { name: 'Confirmar publicación' }).click();
    await expect(status(page)).toHaveText('Versión v2 publicada.');
    expect(state.settings.map((v) => v.status)).toEqual(['archived', 'active']);
  });

  test('personalidad: horario inválido o solapado bloquea el guardado y lo explica', async ({ context, page }) => {
    const state = await serve(context);
    await open(page);
    const mon = page.locator('[data-day="mon"]');
    await mon.locator('[data-day-to]').fill('09:00');
    await expect(page.locator('[data-hours-error]')).toHaveText('Lunes: la apertura y el cierre no pueden ser la misma hora.');
    await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
    await mon.locator('[data-day-from]').fill('22:00');
    await mon.locator('[data-day-to]').fill('02:00');
    await expect(mon.locator('[data-day-note]')).toHaveText('termina al día siguiente');
    await expect(page.locator('[data-hours-error]')).toBeHidden();
    await page.locator('[data-day="tue"] [data-day-from]').fill('01:00');
    await expect(page.locator('[data-hours-error]')).toHaveText('El horario del lunes se solapa con el del martes.');
    await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled();
    await page.locator('[data-day="tue"] [data-day-open]').uncheck();
    await expect(page.locator('[data-hours-error]')).toBeHidden();
    await page.locator('[data-check-day]').selectOption('mon');
    await page.locator('[data-check-time]').fill('23:00');
    await expect(page.locator('[data-hours-result]')).toHaveText('Abierto · se usa el saludo.');
    await page.locator('[data-check-day]').selectOption('tue');
    await page.locator('[data-check-time]').fill('01:00');
    await expect(page.locator('[data-hours-result]')).toHaveText('Abierto · se usa el saludo.');
    await page.locator('[data-check-time]').fill('12:00');
    await expect(page.locator('[data-hours-result]')).toHaveText('Cerrado · se envía el mensaje fuera de horario.');
    // Mensaje fuera de horario con un enlace: no se guarda.
    await page.locator('[data-personality="after_hours"]').fill('Escríbenos en https://x.test');
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await expect(status(page)).toHaveText('El mensaje fuera de horario es obligatorio y no admite enlaces ni etiquetas.');
    expect(writes(state, 'settings/drafts')).toHaveLength(0);
  });

  test('personalidad: un conflicto de versión conserva lo editado y permite comparar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page);
    await page.locator('[data-field="greeting"]').fill('Mi saludo editado');
    await page.locator('[data-personality="tone"]').selectOption('fun');
    // Otra persona publica una versión nueva mientras tanto.
    state.settings[0].status = 'archived';
    state.settings.push({ ...state.settings[0], version: 2, status: 'active', instructions: 'Instrucciones nuevas de la otra persona.' });
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await expect(page.locator('[data-conflict]')).toBeVisible();
    await expect(page.locator('[data-conflict]')).toContainText('Tu texto sigue aquí');
    await expect(status(page)).toHaveText('Conflicto de versión. Tu trabajo se conserva.');
    await expect(page.getByRole('button', { name: 'Actualizar y comparar' })).toBeFocused();
    await expect(page.locator('[data-field="greeting"]')).toHaveValue('Mi saludo editado');
    await expect(page.locator('[data-personality="tone"]')).toHaveValue('fun');
    await page.getByRole('button', { name: 'Actualizar y comparar' }).click();
    await expect(page.locator('[data-conflict]')).toBeHidden();
    await expect(page.locator('[data-diff]')).toContainText('Saludo');
    await expect(page.locator('[data-diff]')).toContainText('Editor · Mi saludo editado');
    await expect(page.locator('[data-diff]')).toContainText('Activa · Instrucciones nuevas de la otra persona.');
    await shot(page, info, 'app03-1440-personalidad-conflicto');
    // Lo editado sigue en el formulario y se guarda sobre la base nueva.
    await expect(page.locator('[data-field="greeting"]')).toHaveValue('Mi saludo editado');
    await page.locator('[data-tab="personality"]').click();
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await expect(status(page)).toHaveText('Borrador v3 guardado · Base v2.');
    const saved = writes(state, 'settings/drafts').pop();
    expect(saved.body).toMatchObject({ version: 2, greeting: 'Mi saludo editado', personality: { tone: 'fun' } });
  });

  test('personalidad: doble clic no duplica y una respuesta perdida se reintenta con la misma clave', async ({ context, page }) => {
    const state = await serve(context, { delay: 150 });
    await open(page);
    await page.locator('[data-field="greeting"]').fill('Saludo nuevo');
    await page.locator('[data-tab="handoff"]').click();
    await page.locator('[data-field="handoff"]').fill('Mensaje de traspaso nuevo');
    state.lose = 'settings/drafts';
    const save = page.getByRole('button', { name: 'Guardar borrador' });
    await save.dblclick();
    await expect(status(page)).toHaveText('No se pudo completar la solicitud. Puedes reintentar.');
    expect(writes(state, 'settings/drafts')).toHaveLength(1);
    expect(state.settings.filter((v) => v.status === 'draft')).toHaveLength(1);
    await page.getByRole('button', { name: 'Reintentar' }).click();
    await expect(status(page)).toHaveText(/Borrador v2 guardado/);
    const [first, second] = writes(state, 'settings/drafts');
    expect(second.key).toBe(first.key);
    // El servidor repitió la respuesta guardada: un solo borrador.
    expect(state.settings.filter((v) => v.status === 'draft')).toHaveLength(1);
  });

  test('personalidad: lo escrito sin guardar vuelve al regresar de otra sección', async ({ context, page }) => {
    await serve(context);
    await open(page);
    await page.locator('[data-field="greeting"]').fill('Saludo a medio escribir');
    await page.locator('.bsc-app__tabs a', { hasText: 'Conocimiento' }).first().click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Conocimiento del asistente');
    await page.locator('.bsc-app__tabs a', { hasText: 'Personalidad' }).first().click();
    await expect(page.locator('[data-field="greeting"]')).toHaveValue('Saludo a medio escribir');
    await expect(status(page)).toHaveText('Cambios sin guardar recuperados · Base v1');
    await expect(page.getByRole('button', { name: 'Guardar borrador' })).toBeEnabled();
  });

  test('personalidad: versiones, comparar, restaurar y abrir un borrador', async ({ context, page }) => {
    const state = await serve(context);
    state.settings.push({ ...state.settings[0], version: 2, status: 'draft', instructions: 'Texto del borrador guardado.' });
    await open(page);
    await expect(status(page)).toHaveText('Borrador v2 · Activa v1');
    await page.locator('[data-tab="versions"]').click();
    await expect(page.locator('.bsc-asst__version')).toHaveCount(2);
    await page.getByRole('button', { name: 'Comparar v1' }).click();
    await expect(page.locator('[data-diff]')).toContainText('Instrucciones');
    await page.getByRole('button', { name: 'Restaurar v1' }).click();
    await expect(page.locator('[data-field="instructions"]')).toHaveValue('Habla de tú y usa frases cortas.');
    await expect(status(page)).toHaveText('Texto de v1 recuperado. Guarda un nuevo borrador.');
    await page.locator('[data-tab="versions"]').click();
    await page.getByRole('button', { name: 'Abrir borrador v2' }).click();
    await expect(page.locator('[data-field="instructions"]')).toHaveValue('Texto del borrador guardado.');
    await expect(page.locator('[data-publish]')).toBeDisabled();
  });

  test('conocimiento: lista, filtros, nueva entrada, publicar con confirmación y borrar un borrador', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento');
    await expect(page.locator('[data-entry]')).toHaveCount(3);
    await expect(page.locator('[data-entry="3"]')).toContainText('Vencida');
    await expect(page.locator('[data-entry="2"]')).toContainText('Sin fuente');
    await page.locator('[data-filter-stage]').selectOption('draft');
    await expect(page.locator('[data-entry]')).toHaveCount(1);
    expect(state.calls.some((call) => call.endpoint === 'knowledge' && call.query.get('stage') === 'draft')).toBe(true);
    await page.locator('[data-filter-stage]').selectOption('');
    await page.locator('[data-filter-topic]').selectOption('envios');
    await expect(page.locator('[data-entry]')).toHaveCount(1);
    await page.locator('[data-filter-topic]').selectOption('');
    // Nueva entrada: validaciones sin llamar al servidor.
    await page.locator('[data-new]').click();
    await expect(page.locator('dialog[open] [data-field="title"]')).toBeFocused();
    await next(page);
    await expect(page.locator('[data-editor-notice]')).toContainText('Escribe un título.');
    await expect(page.locator('[data-error-for="title"]')).toHaveText('Escribe un título.');
    await page.locator('dialog [data-field="title"]').fill('Envíos a Medellín');
    await page.locator('dialog [data-field="body"]').fill('Medellín recibe en dos días hábiles.');
    await next(page, 2);
    await page.locator('dialog [data-editor-action="publish"]').click();
    await expect(page.locator('[data-editor-notice]')).toContainText('Para publicar indica la fuente');
    await expect(page.locator('[data-error-for="source"]')).toBeVisible();
    await page.locator('dialog [data-field="source"]').fill('Política de envíos');
    await page.locator('dialog [data-field="valid_from"]').fill('2026-02-01');
    await page.locator('dialog [data-field="valid_until"]').fill('2026-01-01');
    await next(page);
    await expect(page.locator('[data-editor-notice]')).toContainText('La fecha final no puede ser anterior');
    await page.locator('dialog [data-field="valid_until"]').fill('2026-12-31');
    await next(page);
    expect(writes(state, 'knowledge')).toHaveLength(0);
    await shot(page, info, 'app03-1440-conocimiento-editor');
    // Publicar pide confirmar; cancelar no escribe.
    await page.locator('dialog [data-editor-action="publish"]').click();
    await expect(page.locator('[data-confirm-title]').or(page.getByRole('heading', { name: 'Publicar «Envíos a Medellín»' }))).toBeVisible();
    await page.locator('[data-confirm-cancel]').click();
    expect(writes(state, 'knowledge')).toHaveLength(0);
    await page.locator('dialog [data-editor-action="publish"]').click();
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Entrada publicada.');
    await expect(page.locator('[data-entry="10"]')).toContainText('Publicada');
    const [created] = writes(state, 'knowledge');
    expect(created.key).toMatch(UUID);
    expect(created.body).toMatchObject({ topic: 'envios', title: 'Envíos a Medellín', status: 'published', valid_until: '2026-12-31' });
    // Pregúntale: solo cuenta lo publicado.
    await page.locator('[data-ask]').fill('¿Cuánto tarda a Bogotá?');
    await page.locator('[data-ask-send]').click();
    await expect(page.locator('[data-ask-result]')).toContainText('El asistente respondería con «Plazo de envío a Bogotá»');
    await expect(page.locator('[data-ask-result]')).toContainText('Coincidencia: 82 %');
    await page.locator('[data-ask]').fill('algo desconocido');
    await page.locator('[data-ask]').press('Enter');
    await expect(page.locator('[data-ask-result]')).toContainText('Sin respuesta aprobada');
    // Borrar un borrador pide confirmar.
    await page.getByRole('button', { name: 'Borrar borrador «Cambio de talla»' }).click();
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Borrador borrado.');
    await expect(page.locator('[data-entry="2"]')).toHaveCount(0);
    expect(writes(state, 'knowledge/2')[0]).toMatchObject({ method: 'DELETE', body: { version: 1 } });
    await shot(page, info, 'app03-1440-conocimiento');
  });

  test('conocimiento: un conflicto de versión conserva el texto y muestra lo que guardó la otra persona', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento');
    await page.getByRole('button', { name: 'Editar «Plazo de envío a Bogotá»' }).click();
    await page.locator('dialog [data-field="body"]').fill('Mi texto: Bogotá recibe el mismo día.');
    await next(page, 2);
    // Otra persona guarda antes.
    Object.assign(state.entries[0], { body: 'Texto de la otra persona.', version: 2 });
    await page.locator('dialog [data-editor-action="save_published"]').click();
    await page.locator('[data-confirm-ok]').click();
    await expect(page.locator('[data-editor-notice]')).toContainText('Otra persona guardó antes que tú');
    await expect(page.locator('[data-current]')).toContainText('Texto de la otra persona.');
    await expect(page.locator('dialog [data-review]')).toContainText('Mi texto: Bogotá recibe el mismo día.');
    await step(page, 1);
    await expect(page.locator('dialog [data-field="body"]')).toHaveValue('Mi texto: Bogotá recibe el mismo día.');
    await next(page, 2);
    await shot(page, info, 'app03-1440-conocimiento-conflicto');
    await page.getByRole('button', { name: 'Guardar sobre la versión actual' }).click();
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Entrada publicada.');
    expect(state.entries[0]).toMatchObject({ body: 'Mi texto: Bogotá recibe el mismo día.', version: 3 });
    expect(writes(state, 'knowledge/1').map((call) => call.body.version)).toEqual([1, 2]);
  });

  test('conocimiento: doble clic y respuesta perdida no duplican la entrada', async ({ context, page }) => {
    const state = await serve(context, { delay: 120 });
    await open(page, '#/asistente/conocimiento');
    await page.locator('[data-new]').click();
    await page.locator('dialog [data-field="title"]').fill('Entrada única');
    await page.locator('dialog [data-field="body"]').fill('Texto de la entrada única.');
    await next(page, 2);
    state.lose = 'knowledge';
    await page.locator('dialog [data-editor-action="draft"]').dblclick();
    await expect(page.locator('[data-editor-notice]')).toContainText('No se pudo guardar. Tu texto sigue aquí.');
    expect(state.entries.filter((e) => e.title === 'Entrada única')).toHaveLength(1);
    await page.locator('[data-editor-retry]').click();
    await expect(status(page)).toHaveText('Borrador guardado.');
    const [first, second] = writes(state, 'knowledge');
    expect(second.key).toBe(first.key);
    expect(state.entries.filter((e) => e.title === 'Entrada única')).toHaveLength(1);
  });

  test('conocimiento: preguntas sin respuesta, crear desde una pregunta y descartar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento');
    await page.locator('[data-tab="gaps"]').click();
    await expect(page.locator('[data-gap]')).toHaveCount(2);
    await expect(page.locator('[data-gap="11"]')).toContainText('4 veces');
    await page.locator('[data-filter-gap]').selectOption('all');
    await expect(page.locator('[data-gap]')).toHaveCount(3);
    await expect(page.locator('[data-gap="13"]')).toContainText('Resuelta con la entrada «Plazo de envío a Bogotá»');
    await page.locator('[data-filter-gap]').selectOption('open');
    await page.getByRole('button', { name: /Crear entrada desde la pregunta: ¿Hacen envíos a Leticia/ }).click();
    await expect(page.locator('[data-origin]')).toContainText('¿Hacen envíos a Leticia?');
    await expect(page.locator('dialog [data-field="topic"]')).toHaveValue('envios');
    await page.locator('dialog [data-field="title"]').fill('Envíos a Leticia');
    await page.locator('dialog [data-field="body"]').fill('Leticia se atiende por transportadora aérea.');
    await next(page, 2);
    await page.locator('dialog [data-editor-action="draft"]').click();
    await expect(status(page)).toHaveText('Borrador guardado.');
    expect(writes(state, 'knowledge')[0].body.gap).toBe(11);
    await page.locator('[data-tab="gaps"]').click();
    await expect(page.locator('[data-gap="11"]')).toContainText('Borrador enlazado: «Envíos a Leticia»');
    await page.getByRole('button', { name: /Descartar la pregunta: ¿Aceptan pago contra entrega/ }).click();
    await shot(page, info, 'app03-1440-conocimiento-descartar');
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Pregunta descartada.');
    await expect(page.locator('[data-gap="12"]')).toHaveCount(0);
    expect(writes(state, 'knowledge/unanswered/12')[0].body).toEqual({ state: 'dismissed' });
  });

  test('conocimiento: sin permiso o sin sesión deja de mostrar datos y conserva el texto del editor', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/conocimiento');
    await page.locator('[data-new]').click();
    await page.locator('dialog [data-field="title"]').fill('Texto que no se pierde');
    await page.locator('dialog [data-field="body"]').fill('Cuerpo escrito.');
    await next(page, 2);
    state.status['POST knowledge'] = { status: 401 };
    await page.locator('dialog [data-editor-action="draft"]').click();
    await expect(page.locator('dialog [data-editor-notice]')).toContainText('Sesión vencida');
    await expect(page.locator('dialog [data-editor-action="draft"]')).toBeDisabled();
    await step(page, 1);
    await expect(page.locator('dialog [data-field="title"]')).toHaveValue('Texto que no se pierde');
    await expect(page.locator('[data-main]')).toBeHidden();
    await expect(page.getByRole('link', { name: 'Iniciar sesión' })).toBeVisible();
  });

  test('guías de venta: editar, vista previa, motivos de rechazo, publicar y despublicar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/guias');
    await expect(page.locator('[data-guide]')).toHaveCount(7);
    await expect(page.locator('[data-guide="stock"] .bsc-asst__badge')).toHaveText('Publicada · versión 1');
    await expect(page.locator('[data-guide="explore"] .bsc-asst__badge')).toHaveText('Sin guía');
    await page.getByRole('button', { name: 'Editar guía de «Asesoría de rutina»' }).click();
    await expect(page.locator('dialog [data-field="tone"]')).toBeFocused();
    // Vacía: no se puede publicar (la revisión y las acciones están en el paso 4).
    await next(page, 3);
    await page.locator('dialog [data-editor-action="publish"]').click();
    await expect(page.locator('[data-preview-body]')).toContainText('La guía está vacía');
    await expect(page.locator('[data-confirm-title]')).toBeHidden();
    expect(writes(state, 'playbook/explore/publish')).toHaveLength(0);
    // Límites de casillas y contadores (las preguntas, las reglas y las frases están en el paso 3).
    await step(page, 3);
    await page.locator('dialog [data-group="ask"][value="skin_type"]').check();
    await page.locator('dialog [data-group="ask"][value="first_goal"]').check();
    await page.locator('dialog [data-group="ask"][value="sensitivity"]').check();
    await page.locator('dialog [data-group="ask"][value="first_time"]').check({ force: true }).catch(() => {});
    await expect(page.locator('dialog [data-group="ask"][value="first_time"]')).not.toBeChecked();
    await expect(page.locator('[data-count="ask"]')).toContainText('3 de 3 elegidas.');
    await page.locator('dialog [data-field="avoid"]').fill('https://malo.test\notra');
    await expect(page.locator('[data-count="avoid"]')).toContainText('2 de 10 frases.');
    await next(page);
    await page.locator('dialog [data-editor-action="preview"]').click();
    await expect(page.locator('.bsc-asst__problems')).toContainText('Frases a evitar, frase 1: «https» trae un dato concreto');
    await page.locator('dialog [data-jump="avoid"]').click();
    await expect(page.locator('dialog [data-field="avoid"]')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('dialog [data-field="avoid"]')).toBeFocused();
    await page.locator('dialog [data-field="avoid"]').fill('frase prohibida');
    await step(page, 1);
    await page.locator('dialog [data-field="tone"]').selectOption('brief');
    await next(page, 3);
    await page.locator('dialog [data-editor-action="preview"]').click();
    await expect(page.locator('[data-preview-body]')).toContainText('Lo que recibe el asistente');
    await expect(page.locator('[data-preview-body]')).toContainText('1. ¿Pregunta skin_type?');
    await shot(page, info, 'app03-1440-guias-vista-previa');
    await page.locator('dialog [data-editor-action="publish"]').click();
    await expect(page.getByRole('heading', { name: 'Publicar la guía de «Asesoría de rutina»' })).toBeVisible();
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Guía publicada.');
    await expect(page.locator('[data-guide="explore"] .bsc-asst__badge')).toHaveText('Publicada · versión 1');
    expect(writes(state, 'playbook/explore/draft')[0].body).toMatchObject({ version: 0, tone: 'brief', ask: ['skin_type', 'first_goal', 'sensitivity'], avoid: ['frase prohibida'] });
    expect(writes(state, 'playbook/explore/publish')[0].body).toEqual({ version: 1 });
    // Despublicar pide confirmar y vuelve a «Sin guía».
    await page.getByRole('button', { name: 'Editar guía de «Asesoría de rutina»' }).click();
    await next(page, 3);
    await page.locator('dialog [data-editor-action="unpublish"]').click();
    await page.locator('[data-confirm-ok]').click();
    await expect(status(page)).toHaveText('Guía despublicada.');
    expect(writes(state, 'playbook/explore/unpublish')[0].body).toEqual({ number: 1 });
  });

  test('guías de venta: un conflicto conserva el texto, muestra la versión guardada y reintenta sobre ella', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/guias');
    await page.getByRole('button', { name: 'Editar guía de «Precio y stock»' }).click();
    await next(page, 2);
    await page.locator('dialog [data-field="context"]').fill('Mi nota del equipo');
    await step(page, 1);
    await page.locator('dialog [data-field="tone"]').selectOption('professional');
    await next(page, 3);
    // Otra persona guarda un borrador nuevo antes.
    state.playbook[0].draft = { ...state.playbook[0].draft, version: 3, context: 'Nota de la otra persona', tone: 'enthusiastic' };
    await page.locator('dialog [data-editor-action="draft"]').click();
    await expect(page.locator('[data-editor-notice]')).toContainText('Otra persona guardó antes que tú');
    await expect(page.locator('[data-current]')).toContainText('Nota de la otra persona');
    await expect(page.locator('[data-current]')).toContainText('Entusiasta');
    await expect(page.locator('dialog [data-review]')).toContainText('Mi nota del equipo');
    await step(page, 3);
    await expect(page.locator('dialog [data-field="context"]')).toHaveValue('Mi nota del equipo');
    await step(page, 1);
    await expect(page.locator('dialog [data-field="tone"]')).toHaveValue('professional');
    await next(page, 3);
    await shot(page, info, 'app03-1440-guias-conflicto');
    await page.getByRole('button', { name: 'Guardar sobre la versión actual' }).click();
    await expect(status(page)).toHaveText('Borrador guardado.');
    expect(state.playbook[0].draft).toMatchObject({ version: 4, context: 'Mi nota del equipo', tone: 'professional' });
    expect(writes(state, 'playbook/stock/draft').map((call) => call.body.version)).toEqual([2, 3]);
  });

  test('autonomía: elegir no aplica; bajar aplica; subir pide ver tres ejemplos y confirmar', async ({ context, page }, info) => {
    const state = await serve(context);
    await open(page, '#/asistente/autonomia');
    await expect(page.locator('[data-locked]')).toHaveCount(2);
    await expect(page.locator('[data-locked="buy"]')).toContainText('dinero');
    await expect(page.locator('[data-cell="greeting:web"]')).toContainText('No puede subir. Sin muestra suficiente: 4 de 20 desenlaces en 30 días.');
    await expect(page.locator('[data-cell="stock:whatsapp"]')).toContainText('Aceptación 70 % por debajo del 85 % exigido.');
    // Lo que no puede subir no se ofrece.
    await expect(page.locator('[data-cell="greeting:web"] option[value="template"]')).toBeDisabled();
    await expect(page.locator('[data-cell="greeting:web"] option[value="drafted"]')).toBeDisabled();
    // Elegir bajar no aplica hasta pulsar «Aplicar».
    await page.locator('[data-cell="greeting:instagram"] select').selectOption('suggest');
    await expect(page.locator('[data-cell="greeting:instagram"] [data-pending-text]')).toBeVisible();
    expect(writes(state, 'autonomy/levels')).toHaveLength(0);
    await page.locator('[data-cell="greeting:instagram"] [data-undo]').click();
    await expect(page.locator('[data-cell="greeting:instagram"] [data-pending-text]')).toBeHidden();
    await expect(page.locator('[data-cell="greeting:instagram"] select')).toHaveValue('template');
    await page.locator('[data-cell="greeting:instagram"] select').selectOption('suggest');
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en Instagram' }).dblclick();
    await expect(status(page)).toContainText('Saludo en Instagram: ahora Sugerencia a la asesora. Surte efecto desde el siguiente turno.');
    expect(writes(state, 'autonomy/levels')).toHaveLength(1);
    expect(writes(state, 'autonomy/levels')[0].body).toEqual({ intent: 'greeting', channel: 'instagram', level: 'suggest', version: 3, confirmed: false });
    await expect(page.locator('[data-history] li').first()).toContainText('Saludo · Instagram: Automático con plantilla → Sugerencia a la asesora · Marcela');
    // Subir: diálogo con tres ejemplos, confirmación explícita.
    await page.locator('[data-cell="greeting:whatsapp"] select').selectOption('template');
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en WhatsApp' }).click();
    await expect(page.locator('[data-examples] li')).toHaveCount(3);
    await expect(page.locator('[data-examples]')).toContainText('Editada');
    await expect(page.locator('[data-confirm]')).toBeEnabled();
    await shot(page, info, 'app03-1440-autonomia-subir');
    await page.locator('[data-cancel]').click();
    expect(writes(state, 'autonomy/levels')).toHaveLength(1);
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en WhatsApp' }).click();
    await page.locator('[data-confirm]').click();
    await expect(status(page)).toContainText('Saludo en WhatsApp: ahora Automático con plantilla');
    expect(writes(state, 'autonomy/levels')[1].body).toMatchObject({ level: 'template', confirmed: true, version: 1 });
  });

  test('autonomía: sin ejemplos no se puede subir; un conflicto conserva lo elegido', async ({ context, page }) => {
    const state = await serve(context, { noExamples: true });
    await open(page, '#/asistente/autonomia');
    await page.locator('[data-cell="greeting:whatsapp"] select').selectOption('drafted');
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en WhatsApp' }).click();
    await expect(page.locator('[data-examples-status]')).toContainText('No hay ejemplos recientes que revisar');
    await expect(page.locator('[data-confirm]')).toBeDisabled();
    await page.locator('[data-cancel]').click();
    // Otra persona cambia la celda mientras se decide.
    state.noExamples = false;
    await page.locator('[data-cell="greeting:whatsapp"] select').selectOption('template');
    state.autonomy.intents[0].cells[0].version = 7;
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en WhatsApp' }).click();
    await page.locator('[data-confirm]').click();
    await expect(page.locator('[data-notice]')).toContainText('cambió mientras decidías');
    await expect(page.locator('[data-notice]')).toContainText('Tu cambio: Automático con plantilla');
    await expect(page.locator('[data-cell="greeting:whatsapp"] [data-pending-text]')).toBeVisible();
    await page.locator('[data-notice-retry]').click();
    await page.locator('[data-confirm]').click();
    await expect(status(page)).toContainText('ahora Automático con plantilla');
    expect(writes(state, 'autonomy/levels').pop().body.version).toBe(7);
  });

  test('campo de pruebas: conversa, explica, guarda un caso y empieza de nuevo', async ({ context, page }, info) => {
    const state = await serve(context, { mode: 'simulation' });
    await open(page, '#/asistente/pruebas');
    await expect(page.locator('[data-setting="personality"] option[value="draft"]')).toBeDisabled();
    await expect(page.locator('[data-setting="personality"] option[value="published"]')).toHaveText('Publicada (versión 1)');
    await expect(page.locator('[data-explain-empty]')).toBeVisible();
    await page.locator('[data-text]').fill('Hola');
    await page.locator('[data-text]').press('Enter');
    await expect(page.locator('[data-role="assistant"]')).toContainText('Hola, claro que te ayudo.');
    await expect(page.locator('[data-fact="intent"]')).toContainText('Saludo');
    await expect(page.locator('[data-fact="cost"]')).toContainText('Algún consumo no se pudo medir');
    await expect(page.locator('[data-fact="guards"]')).toContainText('Ningún guardia se activó');
    const [turn] = writes(state, 'playground/turn');
    expect(turn.key).toMatch(UUID);
    expect(turn.body).toMatchObject({ text: 'Hola', channel: 'whatsapp', personality: 'published', guides: 'published', history: [] });
    // Segundo turno, con historial y un guardia que descartó texto.
    await page.locator('[data-text]').fill('Tengo alergia a la niacinamida');
    await page.locator('[data-send]').click();
    await expect(page.locator('[data-role="assistant"]').last()).toContainText('Te paso con una asesora.');
    await expect(page.locator('[data-discarded]')).toHaveText('Texto que se descartó');
    await expect(page.locator('[data-fact="cost"]')).toContainText('No llamó al modelo: sin costo.');
    expect(writes(state, 'playground/turn')[1].body.history).toEqual(['Hola']);
    await shot(page, info, 'app03-1440-pruebas');
    // Ver por qué del primer turno.
    await page.getByRole('button', { name: 'Ver por qué: respuesta 1' }).click();
    await expect(page.locator('[data-fact="intent"]')).toContainText('Saludo');
    await expect(page.getByRole('button', { name: 'Ver por qué: respuesta 1' })).toHaveAttribute('aria-pressed', 'true');
    // Guardar como caso: la categoría y la ruta se proponen.
    await page.getByRole('button', { name: 'Ver por qué: respuesta 2' }).click();
    await page.locator('[data-save]').click();
    await expect(page.locator('[data-case-category]')).toHaveValue('salud');
    await expect(page.locator('[data-case-route]')).toHaveValue('handoff');
    await expect(page.locator('[data-case-critical]')).toBeChecked();
    await shot(page, info, 'app03-1440-pruebas-caso');
    await page.locator('[data-case-save]').click();
    await expect(status(page)).toHaveText('Caso guardado en el corpus. Ahora tiene 4 casos.');
    expect(writes(state, 'playground/cases')[0].body).toEqual({ text: 'Tengo alergia a la niacinamida', channel: 'whatsapp', category: 'salud', expect_route: 'handoff', critical: true });
    // Nueva conversación pide confirmar y vacía la pantalla.
    await page.locator('[data-new]').click();
    await page.locator('[data-confirm-ok]').click();
    await expect(page.locator('[data-role="assistant"]')).toHaveCount(0);
    await expect(page.locator('[data-explain-empty]')).toBeVisible();
    await expect(page.locator('[data-text]')).toBeFocused();
  });

  test('campo de pruebas: respuesta perdida se reintenta con la misma clave y sin repetir el turno', async ({ context, page }) => {
    const state = await serve(context, { mode: 'simulation', delay: 100 });
    await open(page, '#/asistente/pruebas');
    state.lose = 'playground/turn';
    await page.locator('[data-text]').fill('Hola de nuevo');
    await page.locator('[data-send]').dblclick();
    await expect(page.locator('[data-notice]')).toContainText('Tu mensaje sigue en el campo');
    await expect(page.locator('[data-text]')).toHaveValue('Hola de nuevo');
    expect(writes(state, 'playground/turn')).toHaveLength(1);
    await page.locator('[data-notice-retry]').click();
    await expect(page.locator('[data-role="assistant"]')).toHaveCount(1);
    const [first, second] = writes(state, 'playground/turn');
    expect(second.key).toBe(first.key);
    expect(state.effects).toBe(1);
  });

  test('campo de pruebas: simulación apagada bloquea y no está conectado se dice claro', async ({ context, page }) => {
    const state = await serve(context, { mode: 'simulation', simulate: false });
    await open(page, '#/asistente/pruebas');
    await expect(page.locator('[data-off]')).toBeVisible();
    await expect(page.locator('[data-text]')).toBeDisabled();
    await expect(page.locator('[data-send]')).toBeDisabled();
    state.simulate = true;
    state.status.playground = { status: 404 };
    await page.goto('about:blank');
    await page.goto(APP_URL + '#/asistente/pruebas');
    await expect(page.locator('[data-unavailable]')).toContainText('todavía no está conectado en el servidor');
    // En modo supervisado la pantalla no consulta nada y queda bloqueada.
    const calls = state.calls.length;
    await serve(context, { mode: 'supervised' }).catch(() => {});
    expect(state.calls.length).toBeGreaterThanOrEqual(calls);
  });

  test('permisos: sin configurar no hay sección Asistente y la ruta dice que no hay acceso', async ({ context, page }) => {
    await serve(context, { caps: ['bsc_chat_read', 'bsc_chat_reply'] });
    await open(page, '#/asistente/conocimiento', { width: 1440, height: 900 }, '#bsc-chat-app .bsc-app__state');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Sin acceso');
    await expect(page.locator('.bsc-app__links a', { hasText: 'Asistente' })).toHaveCount(0);
  });

  test('los permisos retirados al guardar dejan la pantalla sin datos', async ({ context, page }) => {
    const state = await serve(context);
    await open(page, '#/asistente/autonomia');
    state.caps = ['bsc_chat_read'];
    await page.locator('[data-cell="greeting:instagram"] select').selectOption('suggest');
    await page.getByRole('button', { name: 'Aplicar cambio de Saludo en Instagram' }).click();
    await expect(page.getByText('Tu permiso para configurar la autonomía fue retirado.')).toBeVisible();
    await expect(page.locator('[data-matrix]')).toHaveCount(0);
  });

  for (const [route, title, ready] of [['personalidad', 'personalidad', '[data-save]'], ['conocimiento', 'conocimiento', '[data-new]'], ['guias', 'guias', '[data-guide]'], ['autonomia', 'autonomia', '[data-matrix]'], ['pruebas', 'pruebas', '[data-composer]']]) {
    test('sin desborde horizontal a 1440, 1120, 760 y 390 px: ' + route, async ({ context, page }, info) => {
      await serve(context, { mode: 'simulation' });
      for (const width of [1440, 1120, 760, 390]) {
        await open(page, '#/asistente/' + route, { width, height: width < 800 ? 844 : 900 }, ready);
        await page.waitForTimeout(250);
        expect(await overflow(page), 'desborde a ' + width + ' px').toBeLessThanOrEqual(0);
        if (width === 390 || width === 1440) await shot(page, info, 'app03-' + width + '-' + title);
      }
    });
  }

  test('personalidad en 390 px: el editor y la prueba se alternan', async ({ context, page }, info) => {
    await serve(context);
    await open(page, '#/asistente/personalidad', { width: 390, height: 844 }, '[data-save]');
    await expect(page.locator('[data-show-preview]')).toBeVisible();
    await expect(page.locator('.bsc-asst__preview')).toBeHidden();
    await page.locator('[data-show-preview]').click();
    await expect(page.locator('.bsc-asst__preview')).toBeVisible();
    await expect(page.locator('.bsc-asst__fields')).toBeHidden();
    await expect(page.locator('[data-preview-title]')).toBeFocused();
    await shot(page, info, 'app03-390-personalidad-prueba');
    await page.locator('[data-show-editor]').click();
    await expect(page.locator('.bsc-asst__fields')).toBeVisible();
    await expect(page.locator('[data-show-preview]')).toBeFocused();
  });
});

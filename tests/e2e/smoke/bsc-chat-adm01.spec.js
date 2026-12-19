const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
// Si se define, las capturas se guardan también en disco (evidencia). Sin datos reales.
const shots = process.env.BSC_ADM01_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  conversaciones: { 'bsc-chat': { slug: 'bsc-chat', label: 'Conversaciones', section: 'conversaciones' } },
  asistente: { 'bsc-chat-assistant': { slug: 'bsc-chat-assistant', label: 'Asistente', section: 'asistente' } },
  automatizaciones: { 'bsc-chat-followups': { slug: 'bsc-chat-followups', label: 'Seguimiento', section: 'automatizaciones' } }
};

function render(mode, configure, absolute = false) {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { global $argv; return ('1' === $argv[5] ? 'https://example.invalid' : '') . '/wp-admin/' . $v; }
    function current_user_can($c) { global $argv; return 'bsc_chat_configure' === $c ? '1' === $argv[3] : true; }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce';
    $mode = $argv[2]; $nav = json_decode($argv[4], true);
    require $argv[1] . '/views/home.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, mode, configure ? '1' : '0', JSON.stringify(NAV), absolute ? '1' : '0'], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

function summary(over = {}) {
  return {
    mode: 'supervised',
    degraded: false,
    channels: [
      { channel: 'whatsapp', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 3, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 12, failed_jobs: 0 },
      { channel: 'instagram', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 5, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 0, failed_jobs: 0 }
    ],
    attention: { waiting: 3, oldest_seconds: 720, with_agent: 2 },
    spend: { spent_micro: 420000, cap_micro: 2000000, percent: 21, period: '2026-01-15' },
    alerts: [],
    can_pause: true,
    ...over
  };
}

// Servidor sintético: conserva el estado entre recargas del mismo caso.
async function mount(page, state, options = {}) {
  state.summary = state.summary || summary(options.summary);
  state.calls = state.calls || [];
  await page.setViewportSize(options.viewport || { width: 1440, height: 960 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const body = req.postDataJSON();
    state.calls.push({ endpoint, method: req.method(), body, key: req.headers()['idempotency-key'], nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    if (state.fail && (!state.failOn || state.failOn === endpoint)) { const status = state.fail; if (!state.sticky) state.fail = 0; return route.fulfill({ status, json: {} }); }
    if (endpoint === 'control') return route.fulfill({ json: state.summary });
    if (endpoint === 'pause') {
      if (state.forbid === body.channel) return route.fulfill({ status: 403, json: {} });
      const item = state.summary.channels.find(c => c.channel === body.channel);
      if (!item || item.version !== body.version) return route.fulfill({ status: 409, json: {} });
      item.paused = body.paused; item.version++;
      item.state = body.paused ? 'paused' : 'active'; item.outbound = !body.paused;
      return route.fulfill({ json: { id: '00000000-0000-4000-8000-000000000001', state: 'completed' } });
    }
    return route.fulfill({ status: 404, json: {} });
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render(options.mode || 'supervised', options.configure !== false, options.absolute === true));
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  for (const file of ['api.js', 'home.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

async function shot(page, info, name) {
  const body = await page.screenshot({ fullPage: true });
  await info.attach(name, { body, contentType: 'image/png' });
  if (shots) { fs.mkdirSync(shots, { recursive: true }); fs.writeFileSync(path.join(shots, name + '.png'), body); }
}

test('estado de canales, atención, gasto y alertas con su causa', async ({ page }, info) => {
  const state = {};
  await mount(page, state, { summary: {
    channels: [
      { channel: 'whatsapp', state: 'down', connected: false, inbound: false, outbound: false, paused: false, version: 3, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 900, failed_jobs: 4 },
      { channel: 'instagram', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 5, checked_at: '2026-01-15T15:00:00Z', queue_lag_seconds: 0, failed_jobs: 0 }
    ],
    degraded: true,
    alerts: [
      { code: 'channel_down', severity: 'critical', channel: 'whatsapp', target: 'channels' },
      { code: 'queue_lagging', severity: 'warning', channel: 'whatsapp', target: 'inbox' }
    ]
  } });
  await expect(page.getByRole('heading', { name: 'Centro de control' })).toBeVisible();
  await expect(page.locator('[data-mode-pill]')).toHaveText('Supervisado');
  await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('Caído');
  await expect(page.locator('[data-channel-row="instagram"]')).toContainText('Activo');
  await expect(page.locator('[data-waiting]')).toHaveText('3');
  await expect(page.locator('[data-oldest]')).toContainText('12 min');
  await expect(page.locator('[data-spend]')).toContainText('21 %');
  const alerts = page.getByRole('list', { name: 'Requiere atención' });
  await expect(alerts).toContainText('WhatsApp está desconectado');
  await expect(alerts).toContainText('cola atrasada');
  await expect(page.locator('[data-manual]')).toContainText('atención pasó a manual');
  // Nada de secretos ni datos de clienta en el DOM.
  const text = await page.locator('.bsc-home').innerText();
  expect(text).not.toMatch(/token|secret|clave|@|\+57/i);
  await shot(page, info, 'ADM01-escritorio');
});

test('pausa global con confirmación, auditoría por intento y reflejo tras recargar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog.getByLabel('Todos los canales')).toBeChecked();
  expect(state.calls.filter(c => c.endpoint === 'pause')).toHaveLength(0);
  await dialog.getByRole('button', { name: 'Confirmar pausa' }).click();
  await expect(page.locator('[data-status]')).toContainText('Bot en pausa');
  const writes = state.calls.filter(c => c.endpoint === 'pause');
  expect(writes.map(w => w.body)).toEqual([
    { channel: 'whatsapp', version: 3, paused: true },
    { channel: 'instagram', version: 5, paused: true }
  ]);
  expect(writes.every(w => w.nonce === 'fixture-nonce' && /^[0-9a-f-]{36}$/.test(w.key))).toBe(true);
  expect(new Set(writes.map(w => w.key)).size).toBe(2);
  // Recarga: el servidor conserva la pausa y la pantalla la muestra.
  await mount(page, state);
  await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('En pausa');
  await expect(page.locator('[data-channel-row="instagram"]')).toContainText('En pausa');
  await expect(page.getByRole('button', { name: 'Reanudar bot' })).toBeVisible();
});

test('pausa de un solo canal y reanudación sin reenviar lo pendiente', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  await page.getByRole('dialog').getByLabel('Instagram').check();
  await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
  await expect(page.locator('[data-channel-row="instagram"]')).toContainText('En pausa');
  await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('Activo');
  expect(state.calls.filter(c => c.endpoint === 'pause')).toHaveLength(1);
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
  await page.getByRole('button', { name: 'Reanudar canal Instagram' }).click();
  await expect(page.getByRole('dialog')).toContainText('no se reenvía lo pendiente');
  await page.getByRole('dialog').getByRole('button', { name: 'Confirmar reanudación' }).click();
  await expect(page.locator('[data-channel-row="instagram"]')).toContainText('Activo');
});

test('adverso: doble clic envía una sola pausa y un conflicto pide revisar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.delay = 150;
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  const confirm = page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' });
  await confirm.dblclick();
  await expect(page.locator('[data-status]')).toContainText('Bot en pausa');
  expect(state.calls.filter(c => c.endpoint === 'pause')).toHaveLength(2); // un envío por canal, no cuatro
  // Reanudar con la cola sin conciliar: el servidor rechaza con 409.
  state.delay = 0; state.fail = 409; state.failOn = 'pause';
  await page.getByRole('button', { name: 'Reanudar bot' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Confirmar reanudación' }).click();
  await expect(page.getByRole('dialog').getByRole('status')).toContainText('revisión');
  await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('En pausa');
});

test('sin permiso de configuración no se ofrece la pausa', async ({ page }) => {
  const state = {};
  await mount(page, state, { configure: false });
  await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
  await expect(page.getByRole('button', { name: /Pausar|Reanudar/ })).toHaveCount(0);
  await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('carga, vacío, error recuperable y permiso retirado', async ({ page }) => {
  const state = { delay: 400 };
  await mount(page, state);
  await expect(page.locator('[data-status]')).toContainText('Cargando');
  await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
  // Vacío: ningún canal activo.
  const empty = { summary: summary({ channels: [], attention: { waiting: 0, oldest_seconds: null, with_agent: 0 } }) };
  await mount(page, empty);
  await expect(page.locator('[data-empty]')).toContainText('No hay canales activos');
  await expect(page.getByRole('button', { name: /Pausar|Reanudar/ })).toHaveCount(0);
  // Error recuperable.
  const broken = { fail: 503 };
  await mount(page, broken);
  await expect(page.locator('[data-status]')).toContainText('No se pudo cargar');
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(page.locator('[data-channel-row="whatsapp"]')).toBeVisible();
  // Sesión vencida y permiso retirado al cargar.
  const expired = { fail: 401 };
  await mount(page, expired);
  await expect(page.locator('[data-status]')).toContainText('Sesión vencida');
  await expect(page.locator('[data-channel-row]')).toHaveCount(0);
  const revoked = { fail: 403 };
  await mount(page, revoked);
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.getByRole('button', { name: /Pausar|Reanudar/ })).toHaveCount(0);
});

test('permiso retirado a mitad de la pausa (lectura también 403) oculta los controles', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.fail = 403; state.sticky = true; // la pausa y la relectura devuelven 403: permiso retirado de verdad
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
  await expect(page.locator('[data-status]')).toContainText('permiso');
  await expect(page.getByRole('button', { name: /Pausar|Reanudar/ })).toHaveCount(0);
  await expect(page.getByRole('dialog')).toHaveCount(0);
});

test('sin datos no se dibuja un cero falso', async ({ page }) => {
  await mount(page, {}, { summary: { attention: null, spend: null, alerts: [
    { code: 'attention_unavailable', severity: 'warning', channel: null, target: null },
    { code: 'spend_unavailable', severity: 'warning', channel: null, target: null }
  ] } });
  await expect(page.locator('[data-waiting]')).toHaveText('Sin datos');
  await expect(page.locator('[data-spend]')).toContainText('Sin datos');
  await expect(page.locator('[data-oldest]')).toContainText('Sin datos');
});

test('teclado: foco al abrir, Escape devuelve el foco y Tab no sale del diálogo', async ({ page }) => {
  await mount(page, {});
  const opener = page.getByRole('button', { name: 'Pausar bot' });
  await opener.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog')).toBeVisible();
  await expect(page.getByRole('dialog').getByLabel('Todos los canales')).toBeFocused();
  for (let i = 0; i < 8; i++) await page.keyboard.press('Tab');
  expect(await page.evaluate(() => !!document.activeElement.closest('dialog'))).toBe(true);
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(opener).toBeFocused();
});

test('navegación común: ocho secciones solo con permiso y selector en móvil', async ({ page }, info) => {
  await mount(page, {});
  const nav = page.getByRole('navigation', { name: 'Chat BSC' });
  await expect(nav.getByRole('link', { name: 'Inicio' })).toHaveAttribute('aria-current', 'page');
  await expect(nav.getByRole('link', { name: 'Conversaciones' })).toHaveAttribute('href', '/wp-admin/admin.php?page=bsc-chat');
  await expect(nav.getByRole('link', { name: 'Informes' })).toHaveCount(0);
  await expect(page.getByLabel('Sección')).toBeHidden();
  await page.setViewportSize({ width: 390, height: 844 });
  await expect(nav.getByRole('link', { name: 'Inicio' })).toBeHidden();
  await expect(page.getByLabel('Sección')).toBeVisible();
  await page.getByLabel('Sección').selectOption({ label: 'Asistente' });
  await page.waitForURL('**/admin.php?page=bsc-chat-assistant');
  await mount(page, {}, { viewport: { width: 390, height: 844 } });
  await expect(page.getByRole('button', { name: 'Pausar bot' })).toBeVisible();
  await shot(page, info, 'ADM01-movil');
  for (const width of [320, 390, 412, 768, 1024, 1366, 1536]) {
    await page.setViewportSize({ width, height: 844 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
  }
});

test('403 de /pause por un canal no bloquea la pantalla: informa del canal y recarga', async ({ page }) => {
  const state = { forbid: 'instagram' };
  await mount(page, state);
  await page.getByRole('button', { name: 'Pausar bot' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Confirmar pausa' }).click();
  await expect(page.getByRole('dialog').locator('[data-dialog-status]')).toContainText('Instagram');
  await expect(page.getByRole('dialog').locator('[data-dialog-status]')).toContainText('Se aplicó a 1 de 2');
  await expect(page.locator('[data-status]')).not.toContainText('permiso');
  await expect(page.locator('[data-channel-row="whatsapp"]')).toContainText('En pausa');
  expect(state.calls.filter(c => c.endpoint === 'control').length).toBeGreaterThanOrEqual(2);
  await page.getByRole('dialog').getByRole('button', { name: 'Cancelar' }).click();
  await expect(page.getByRole('button', { name: 'Pausar bot' })).toBeVisible();
});

test('selector móvil con admin_url absoluta navega; otro origen o ruta ajena no', async ({ page }) => {
  await mount(page, {}, { viewport: { width: 390, height: 844 }, absolute: true });
  const values = await page.locator('[data-nav-select] option').evaluateAll(o => o.map(x => x.value));
  expect(values.every(v => v.startsWith('https://example.invalid/wp-admin/'))).toBe(true);
  // Adversos: otro origen y misma origen fuera de wp-admin.
  for (const bad of ['https://evil.invalid/wp-admin/admin.php?page=x', 'https://example.invalid/otra/ruta', '//evil.invalid/wp-admin/', 'javascript:alert(1)']) {
    await page.evaluate(value => {
      const select = document.querySelector('[data-nav-select]');
      const option = document.createElement('option'); option.value = value; option.textContent = 'x'; select.append(option);
      select.value = value; select.dispatchEvent(new Event('change', { bubbles: true }));
    }, bad);
    await page.waitForTimeout(150);
    expect(page.url()).toBe('https://example.invalid/wp-admin/');
  }
  await page.getByLabel('Sección').selectOption({ label: 'Asistente' });
  await page.waitForURL('**/admin.php?page=bsc-chat-assistant');
});

test('En espera enlaza a la bandeja y la tarjeta muestra la frescura del dato', async ({ page }) => {
  await mount(page, {});
  await expect(page.locator('[data-queue-summary]')).toHaveAttribute('href', '/wp-admin/admin.php?page=bsc-chat');
  await expect(page.locator('[data-waiting-link]')).toHaveAttribute('href', '/wp-admin/admin.php?page=bsc-chat');
  await expect(page.locator('[data-fresh]')).toContainText('10:00');
  const empty = {};
  await mount(page, empty, { summary: { channels: [{ channel: 'whatsapp', state: 'active', connected: true, inbound: true, outbound: true, paused: false, version: 1, checked_at: '', queue_lag_seconds: 0, failed_jobs: 0 }] } });
  await expect(page.locator('[data-fresh]')).toContainText('sin datos');
});

// Application: el resumen se calcula sin WordPress ni base de datos.
function control(script) {
  const stub = `
    declare(strict_types=1);
    namespace BSC\\Chat\\Ports { interface OperationsStore {
      public function state( int $a, int $t, string $c ): array;
      public function metrics( int $a, int $t, string $c ): array;
      public function pause( int $a, int $t, string $c, int $v, bool $p, int $actor ): int;
    } }
    namespace {
      $root = $argv[1];
      require_once $root . '/src/Application/OperationRejected.php';
      require_once $root . '/src/Application/Operations/HealthQueries.php';
      require_once $root . '/src/Application/Operations/ControlSummary.php';
      use BSC\\Chat\\Application\\Operations\\ControlSummary;
      use BSC\\Chat\\Ports\\OperationsStore;
      final class Fake implements OperationsStore {
        public function __construct( public array $paused = array(), public array $lag = array(), public array $down = array() ) {}
        public function state( int $a, int $t, string $c ): array { return array( 'version' => 2, 'paused' => in_array( $c, $this->paused, true ), 'checked_at' => '2026-01-15T15:00:00Z' ); }
        public function metrics( int $a, int $t, string $c ): array { return array( 'queue_lag_seconds' => $this->lag[ $c ] ?? 0, 'failed_jobs' => 0, 'review' => false, 'connected' => ! in_array( $c, $this->down, true ), 'inbound' => ! in_array( $c, $this->down, true ), 'checked_at' => '2026-01-15T15:00:00Z' ); }
        public function pause( int $a, int $t, string $c, int $v, bool $p, int $actor ): int { return $v + 1; }
      }
      ${script}
    }`;
  const result = spawnSync(php, ['-r', stub, plugin], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
  return JSON.parse(result.stdout);
}

test('ControlSummary: cola atrasada y canal caído generan alerta con causa', () => {
  const out = control(`
    $summary = new ControlSummary( new Fake( array(), array( 'whatsapp' => 900 ), array( 'instagram' ) ), fn() => array( 'waiting' => 3, 'oldest_seconds' => 720, 'with_agent' => 2 ), fn() => array( 'spent_micro' => 1900000, 'cap_micro' => 2000000 ) );
    echo json_encode( $summary->summarize( 1, 1, array( 'whatsapp', 'instagram' ), 'supervised', true ) );
  `);
  const codes = out.alerts.map(a => a.code + ':' + a.channel);
  expect(codes).toContain('queue_lagging:whatsapp');
  expect(codes).toContain('channel_down:instagram');
  expect(out.alerts.map(a => a.code)).toContain('budget_near');
  expect(out.degraded).toBe(true);
  expect(out.spend.percent).toBe(95);
  expect(out.can_pause).toBe(true);
  // Lista cerrada de claves: sin mensajes, direcciones, identificadores de clienta ni secretos.
  expect(Object.keys(out).sort()).toEqual(['alerts', 'attention', 'can_pause', 'channels', 'degraded', 'mode', 'spend']);
  expect(Object.keys(out.attention).sort()).toEqual(['oldest_seconds', 'waiting', 'with_agent']);
});

test('ControlSummary: fuente caída es "sin datos" y entrada inválida se rechaza', () => {
  const out = control(`
    $summary = new ControlSummary( new Fake(), static function (): array { throw new \\RuntimeException( 'x' ); }, fn() => null );
    $a = $summary->summarize( 1, 1, array( 'whatsapp' ), 'supervised', false );
    try { $summary->summarize( 1, 1, array( 'telegram' ), 'supervised', false ); $r = 'aceptado'; } catch ( \\Throwable $e ) { $r = $e->reason; }
    try { $summary->summarize( 1, 1, array( 'whatsapp' ), 'otro', false ); $m = 'aceptado'; } catch ( \\Throwable $e ) { $m = $e->reason; }
    echo json_encode( array( 'a' => $a, 'canal' => $r, 'modo' => $m ) );
  `);
  expect(out.a.attention).toBeNull();
  expect(out.a.spend).toBeNull();
  expect(out.a.can_pause).toBe(false);
  expect(out.a.alerts.map(x => x.code).sort()).toEqual(['attention_unavailable', 'spend_unavailable']);
  expect(out.canal).toBe('invalid_request');
  expect(out.modo).toBe('invalid_request');
});

test('ControlSummary: valores cerca de PHP_INT_MAX no desbordan el porcentaje', () => {
  const out = control(`
    $max = PHP_INT_MAX;
    $run = fn( int $spent, int $cap ) => ( new ControlSummary( new Fake(), fn() => null, fn() => array( 'spent_micro' => $spent, 'cap_micro' => $cap ) ) )->summarize( 1, 1, array( 'whatsapp' ), 'supervised', false )['spend'];
    echo json_encode( array( 'igual' => $run( $max, $max ), 'casi' => $run( $max, $max - 1 ), 'mucho' => $run( $max, 1000 ), 'mitad' => $run( intdiv( $max, 2 ), $max ), 'normal' => $run( 95, 100 ) ) );
  `);
  expect(out.igual.percent).toBe(100);
  expect(out.casi.percent).toBe(100);
  expect(out.mucho.percent).toBe(999);
  expect(out.mitad.percent).toBe(49); // (MAX/2)/MAX es 49,99 %: se trunca
  expect(out.normal.percent).toBe(95);
});

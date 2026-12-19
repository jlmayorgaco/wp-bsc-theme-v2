const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const plugin = path.resolve(__dirname, '../../../plugins/bsc-chat');
const php = process.env.BSC_PHP || process.env.PHP_BINARY || 'php';
const shots = process.env.BSC_OPS06_SHOTS || '';

const NAV = {
  inicio: { 'bsc-chat-home': { slug: 'bsc-chat-home', label: 'Inicio', section: 'inicio' } },
  automatizaciones: { 'bsc-chat-extensions': { slug: 'bsc-chat-extensions', label: 'Acciones internas', section: 'automatizaciones' } }
};
const ALL = ['bsc_chat_read', 'bsc_chat_sell', 'bsc_chat_reply', 'bsc_chat_orders', 'bsc_chat_monitor'];
const STATUS = { not_found: 404, forbidden: 403, conflict: 409, invalid_request: 400, unavailable: 503 };

// El servidor es la clase PHP real (ExtensionActions + ExtensionsController) con adaptadores de ensayo y un libro en
// archivo, para que la repetición idempotente sobreviva entre peticiones. Ningún dato es real.
const BRIDGE = `
  define('ABSPATH', __DIR__);
  $root = $argv[1];
  spl_autoload_register(static function ($class) use ($root) {
    if (str_starts_with($class, 'BSC\\\\Chat\\\\')) { $f = $root . '/src/' . str_replace('\\\\', '/', substr($class, 9)) . '.php'; if (is_file($f)) require_once $f; }
  });
  use BSC\\Chat\\Application\\Data\\Actor;
  use BSC\\Chat\\Application\\Extensions\\ExtensionActions;
  use BSC\\Chat\\Application\\OperationRejected;
  use BSC\\Chat\\Http\\ExtensionsController;
  use BSC\\Chat\\Ports\\Clock;
  use BSC\\Chat\\Ports\\ExtensionAction;
  use BSC\\Chat\\Ports\\ExtensionLedger;
  $s = json_decode($argv[2], true);
  $file = $argv[3];
  $db = is_file($file) ? json_decode(file_get_contents($file), true) : ['applied' => [], 'by_key' => [], 'ledger' => []];
  final class Wall implements Clock { public function now(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); } }
  final class Fake implements ExtensionAction {
    public function __construct(private string $key, private array &$db, private array $s) {}
    public function preview(array $input): array {
      if ('missing' === $input['reference']) throw new OperationRejected('not_found');
      $rows = [['label' => 'Referencia', 'value' => $input['reference']]];
      if (isset($input['quantity'])) $rows[] = ['label' => 'Cantidad', 'value' => (string) $input['quantity']];
      return ['version' => $this->s['versions'][$this->key] ?? 1, 'rows' => $rows, 'effect' => 'Registra el cambio solicitado para ' . $this->key . '.'];
    }
    public function apply(array $input, int $version, string $key): array {
      $mode = $this->s['adapters'][$this->key];
      if ('throws' === $mode) throw new RuntimeException('caido');
      if ('reject' === $mode) throw new OperationRejected('conflict');
      if (!isset($this->db['by_key'][$key])) {
        $this->db['applied'][$this->key] = ($this->db['applied'][$this->key] ?? 0) + 1;
        $this->db['by_key'][$key] = ['reference' => 'ref-' . $this->key . '-' . $this->db['applied'][$this->key], 'summary' => 'Cambio registrado.'];
      }
      return $this->db['by_key'][$key];
    }
    public function verify(string $reference): bool { return 'unverified' !== $this->s['adapters'][$this->key]; }
  }
  final class FileLedger implements ExtensionLedger {
    public function __construct(private array &$db) {}
    public function claim(string $hash, string $digest, string $token_hash): bool { if (isset($this->db['ledger'][$hash]) || $this->token_used($token_hash)) return false; $this->db['ledger'][$hash] = ['digest' => $digest, 'token' => $token_hash, 'result' => null]; return true; }
    public function token_used(string $token_hash): bool { foreach ($this->db['ledger'] as $row) { if ($row['token'] === $token_hash) return true; } return false; }
    public function recall(string $hash): ?array { return isset($this->db['ledger'][$hash]) ? ['digest' => $this->db['ledger'][$hash]['digest'], 'result' => $this->db['ledger'][$hash]['result']] : null; }
    public function settle(string $hash, array $result): void { $this->db['ledger'][$hash]['result'] = $result + ['at' => time()]; }
    public function release(string $hash): void { unset($this->db['ledger'][$hash]); }
    public function recent(int $limit): array {
      $out = [];
      foreach (array_reverse($this->db['ledger']) as $row) { if (null !== $row['result']) $out[] = ['action' => $row['result']['action'], 'reference' => $row['result']['reference'], 'status' => $row['result']['status'], 'at' => $row['result']['at']]; }
      return array_slice($out, 0, $limit);
    }
  }
  $adapters = [];
  foreach ($s['adapters'] as $key => $mode) { if ('none' !== $mode) $adapters[$key] = new Fake($key, $db, $s); }
  $core = new ExtensionActions($adapters, new FileLedger($db), static fn(): string => str_repeat('k', 40), new Wall(), static fn(): bool => $s['enabled']);
  $actor = new Actor(7, 1, $s['caps']);
  $http = new ExtensionsController($core, static fn(int $u): Actor => $actor, 1, 1, 'whatsapp');
  $op = $argv[4]; $params = json_decode($argv[5], true) ?: []; $body = json_decode($argv[6], true) ?: [];
  try {
    $out = ['list' => fn() => $http->list(7, [], [], []), 'preview' => fn() => $http->preview(7, $params, $body, []), 'confirm' => fn() => $http->confirm(7, $params, $body, []), 'applied' => fn() => $db['applied']][$op]();
    echo json_encode(['ok' => $out]);
  } catch (OperationRejected $e) { echo json_encode(['rejected' => $e->reason]); }
  catch (BSC\\Chat\\Http\\Errors $e) { echo json_encode(['rejected' => 'conflict']); }
  file_put_contents($file, json_encode($db));
`;

function bridge(state, op, params = {}, body = {}) {
  const result = spawnSync(php, ['-r', BRIDGE, plugin, JSON.stringify(state.scenario), state.file, op, JSON.stringify(params), JSON.stringify(body)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout || String(result.error));
  return JSON.parse(result.stdout);
}

function render() {
  const stub = `
    define('ABSPATH', __DIR__);
    function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
    function admin_url($v = '') { return '/wp-admin/' . $v; }
    function current_user_can($c) { return true; }
    $rest_url = 'https://example.invalid/wp-json/bsc-chat/v1';
    $back_url = '/wp-admin/'; $nonce = 'fixture-nonce'; $mode = 'supervised';
    $nav = json_decode($argv[2], true);
    require $argv[1] . '/views/extensions.php';
  `;
  const result = spawnSync(php, ['-r', stub, plugin, JSON.stringify(NAV)], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || String(result.error));
  return result.stdout;
}

const scenario = (over = {}) => ({
  caps: ALL,
  enabled: true,
  adapters: { workshop: 'ok', routine: 'ok', balance: 'ok', alert: 'ok', delivery_case: 'ok' },
  versions: {},
  ...over
});

// Servidor sintético: delega en la clase PHP real y registra todo lo que pasa por la red.
async function mount(page, state, options = {}) {
  state.calls = [];
  state.replays = {};
  state.file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-ops06-')), 'db.json');
  state.scenario = state.scenario || scenario();
  await page.setViewportSize(options.viewport || { width: 1366, height: 900 });
  await page.route('https://example.invalid/**', async route => {
    const req = route.request(), url = new URL(req.url());
    if (url.pathname.startsWith('/wp-admin')) return route.fulfill({ contentType: 'text/html', body: '<main></main>' });
    const endpoint = url.pathname.split('/bsc-chat/v1/')[1];
    const key = req.headers()['idempotency-key'];
    const post = req.postData();
    state.calls.push({ endpoint, method: req.method(), post, key, nonce: req.headers()['x-wp-nonce'] });
    if (state.delay) await new Promise(resolve => setTimeout(resolve, state.delay));
    if (state.lose && endpoint.endsWith('/confirm')) {
      // La petición llega al servidor y se aplica, pero la respuesta no vuelve.
      state.lose = false;
      const m = /^extensions\/([a-z_]{1,24})\/confirm$/.exec(endpoint);
      bridge(state, 'confirm', { action: m[1] }, JSON.parse(post));
      return route.abort('failed');
    }
    if (state.fail && (!state.failOn || endpoint.endsWith(state.failOn))) {
      const status = state.fail;
      if (!state.sticky) state.fail = 0;
      return route.fulfill({ status, json: {} });
    }
    // Igual que el servidor: la misma Idempotency-Key con el mismo cuerpo devuelve la respuesta guardada.
    const replayKey = key && req.method() === 'POST' ? endpoint + '|' + key + '|' + post : '';
    if (replayKey && state.replays[replayKey]) return route.fulfill(state.replays[replayKey]);
    let reply;
    if (endpoint === 'extensions' && req.method() === 'GET') reply = bridge(state, 'list');
    else {
      const m = /^extensions\/([a-z_]{1,24})\/(preview|confirm)$/.exec(endpoint || '');
      if (!m || req.method() !== 'POST') return route.fulfill({ status: 404, json: {} });
      reply = bridge(state, m[2], { action: m[1] }, JSON.parse(post));
    }
    const response = reply.rejected ? { status: STATUS[reply.rejected], json: { code: reply.rejected } } : { contentType: 'application/json', body: JSON.stringify(reply.ok) };
    if (replayKey && !reply.rejected) state.replays[replayKey] = response;
    return route.fulfill(response);
  });
  await page.goto('https://example.invalid/wp-admin/');
  await page.setContent('<meta name="viewport" content="width=device-width, initial-scale=1">' + render());
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/tokens.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/home.css') });
  await page.addStyleTag({ path: path.join(plugin, 'assets/css/extensions.css') });
  for (const file of ['api.js', 'extensions.js']) await page.addScriptTag({ path: path.join(plugin, 'assets/js', file) });
}

const card = (page, key) => page.locator('[data-action="' + key + '"]');
const status = page => page.locator('[data-status]');
const confirmCalls = state => state.calls.filter(call => call.endpoint.endsWith('/confirm'));
async function preview(page, key, reference = 'caso-1', quantity = '') {
  const c = card(page, key);
  await c.getByLabel('Referencia').fill(reference);
  await c.getByLabel('Cantidad (opcional)').fill(quantity);
  await c.getByRole('button', { name: 'Ver vista previa' }).click();
}
const confirmButton = (page, key) => card(page, key).getByRole('button', { name: 'Confirmar y aplicar' });

test('lista las cinco acciones con su permiso y su modo, y la navegación', async ({ page }) => {
  await mount(page, { scenario: scenario({ adapters: { workshop: 'ok', routine: 'ok', balance: 'none', alert: 'ok', delivery_case: 'none' } }) });
  await expect(page.getByRole('heading', { name: 'Acciones internas', level: 2 })).toBeVisible();
  await expect(page.locator('[data-actions] > li')).toHaveCount(5);
  await expect(card(page, 'workshop')).toContainText('Taller');
  await expect(card(page, 'workshop')).toContainText('Habilitada');
  await expect(card(page, 'workshop')).toContainText('Permiso: Vender (bsc_chat_sell)');
  await expect(card(page, 'alert')).toContainText('bsc_chat_monitor');
  await expect(card(page, 'balance')).toContainText('Atención manual');
  await expect(card(page, 'balance').locator('input')).toHaveCount(0);
  await expect(card(page, 'delivery_case')).toContainText('todavía no tiene conexión');
  await expect(card(page, 'delivery_case').getByRole('button')).toHaveCount(0);
  await expect(page.getByRole('navigation', { name: 'Chat BSC' }).getByRole('link', { name: 'Automatizaciones' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('[data-recent-empty]')).toBeVisible();
});

test('éxito: vista previa con permiso, confirmación y resultado verificable', async ({ page }) => {
  const state = {};
  await mount(page, state);
  // Antes de la vista previa no hay nada que confirmar ni se pidió ninguna escritura.
  await expect(page.getByRole('button', { name: 'Confirmar y aplicar' })).toHaveCount(0);
  await preview(page, 'workshop', 'caso-1', '3');
  const seen = card(page, 'workshop').locator('[data-preview]');
  await expect(seen).toContainText('Vista previa');
  await expect(seen).toContainText('Referencia');
  await expect(seen).toContainText('caso-1');
  await expect(seen).toContainText('Cantidad');
  await expect(seen).toContainText('Registra el cambio solicitado para workshop');
  await expect(seen).toContainText('Permiso que se usa: Vender (bsc_chat_sell)');
  await expect(seen).toContainText('10 minutos');
  expect(confirmCalls(state)).toHaveLength(0);
  expect(bridge(state, 'applied').ok).toEqual([]);
  await expect(confirmButton(page, 'workshop')).toBeFocused();
  await confirmButton(page, 'workshop').click();
  const result = card(page, 'workshop').locator('[data-result]');
  await expect(result).toContainText('Hecho y verificado');
  await expect(result).toContainText('ref-workshop-1');
  await expect(status(page)).toContainText('Acción aplicada');
  await expect(page.locator('[data-recent] li')).toHaveCount(1);
  await expect(page.locator('[data-recent] li').first()).toContainText('Taller');
  await expect(page.locator('[data-recent] li').first()).toContainText('ref-workshop-1');
  // Cada escritura lleva nonce y clave de solicitud, y la confirmación repite versión, token y clave en el cuerpo.
  const [call] = confirmCalls(state);
  const body = JSON.parse(call.post);
  expect(call.nonce).toBe('fixture-nonce');
  expect(call.key).toMatch(/^[0-9a-f-]{36}$/);
  expect(body.key).toBe(call.key);
  expect(body.version).toBe(1);
  expect(body.token).toMatch(/^[0-9]+\.[0-9a-f]{8}\.[0-9a-f]{48}$/);
  expect(body).toMatchObject({ reference: 'caso-1', quantity: 3 });
  expect(bridge(state, 'applied').ok).toEqual({ workshop: 1 });
  expect(state.calls.filter(c => c.method === 'POST').every(c => /^[0-9a-f-]{36}$/.test(c.key))).toBe(true);
});

test('una vista previa se gasta una vez: reenviarla con otra clave da conflicto y no aplica de nuevo', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'alert');
  await confirmButton(page, 'alert').click();
  await expect(card(page, 'alert').locator('[data-result]')).toBeVisible();
  const body = JSON.parse(confirmCalls(state)[0].post);
  const again = bridge(state, 'confirm', { action: 'alert' }, { ...body, key: '99999999-9999-4999-8999-999999999999' });
  expect(again.rejected).toBe('conflict');
  expect(bridge(state, 'applied').ok).toEqual({ alert: 1 });
});

test('cancelar la vista previa no escribe nada', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'routine');
  await card(page, 'routine').getByRole('button', { name: 'Cancelar' }).click();
  await expect(card(page, 'routine').locator('[data-preview]')).toHaveCount(0);
  await expect(status(page)).toContainText('Vista previa cancelada');
  expect(confirmCalls(state)).toHaveLength(0);
  expect(bridge(state, 'applied').ok).toEqual([]);
});

test('doble clic en Confirmar: una sola solicitud y un solo efecto', async ({ page }) => {
  const state = { delay: 300 };
  await mount(page, state);
  await preview(page, 'alert');
  await confirmButton(page, 'alert').dblclick();
  await expect(card(page, 'alert').locator('[data-result]')).toContainText('Hecho y verificado');
  expect(confirmCalls(state)).toHaveLength(1);
  expect(bridge(state, 'applied').ok).toEqual({ alert: 1 });
});

test('una acción sin adaptador queda en atención manual y no ofrece escribir', async ({ page }) => {
  const state = { scenario: scenario({ adapters: { workshop: 'none', routine: 'ok', balance: 'ok', alert: 'ok', delivery_case: 'ok' } }) };
  await mount(page, state);
  await expect(card(page, 'workshop')).toContainText('Atención manual');
  await expect(card(page, 'workshop').locator('form')).toHaveCount(0);
  expect(state.calls.every(call => call.method === 'GET')).toBe(true);
});

test('la vista previa de una acción que perdió su adaptador a mitad de uso dice atención manual', async ({ page }) => {
  const state = {};
  await mount(page, state);
  state.scenario.adapters.workshop = 'none';
  await preview(page, 'workshop');
  await expect(card(page, 'workshop').locator('[data-manual]')).toContainText('Atención manual');
  await expect(page.getByRole('button', { name: 'Confirmar y aplicar' })).toHaveCount(0);
});

test('vacío: sin capacidades no hay acciones y se explica', async ({ page }) => {
  await mount(page, { scenario: scenario({ caps: ['bsc_chat_read'] }) });
  await expect(page.locator('[data-empty]')).toContainText('No tienes acciones disponibles');
  await expect(page.locator('[data-actions] > li')).toHaveCount(0);
});

test('la lista solo muestra lo que el permiso de la persona alcanza', async ({ page }) => {
  await mount(page, { scenario: scenario({ caps: ['bsc_chat_read', 'bsc_chat_sell'] }) });
  await expect(page.locator('[data-actions] > li')).toHaveCount(1);
  await expect(card(page, 'workshop')).toBeVisible();
  await expect(card(page, 'alert')).toHaveCount(0);
});

test('función apagada: sin acciones, la tienda sigue igual y lo hecho queda visible para conciliar', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'routine');
  await confirmButton(page, 'routine').click();
  await expect(card(page, 'routine').locator('[data-result]')).toBeVisible();
  state.scenario.enabled = false;
  await page.getByRole('button', { name: 'Actualizar', exact: true }).click();
  await expect(page.locator('[data-off]')).toContainText('La función está apagada');
  await expect(page.locator('[data-off]')).toContainText('La tienda sigue funcionando igual');
  await expect(page.locator('[data-actions] > li')).toHaveCount(0);
  await expect(page.locator('[data-empty]')).toBeHidden();
  await expect(page.locator('[data-recent] li')).toHaveCount(1);
  await expect(page.locator('[data-recent] li').first()).toContainText('Rutina');
  await expect(page.locator('[data-recent] li').first()).toContainText('ref-routine-1');
});

test('carga con espera', async ({ page }) => {
  await mount(page, { delay: 400 });
  await expect(page.locator('[data-load]')).toBeVisible();
  await expect(page.locator('[data-load]')).toContainText('Cargando');
  await expect(card(page, 'workshop')).toBeVisible();
  await expect(page.locator('[data-load]')).toBeHidden();
});

test('error recuperable al cargar y al actualizar', async ({ page }) => {
  const state = { fail: 503 };
  await mount(page, state);
  await expect(page.locator('[data-load]')).toContainText('No se pudieron leer');
  await page.getByRole('button', { name: 'Reintentar' }).click();
  await expect(card(page, 'workshop')).toBeVisible();
  state.fail = 503;
  await page.getByRole('button', { name: 'Actualizar', exact: true }).click();
  await expect(page.locator('[data-notice]')).toContainText('No se pudo actualizar');
  await expect(card(page, 'workshop')).toBeVisible();
  await page.getByRole('button', { name: 'Cerrar aviso' }).click();
  await expect(page.locator('[data-notice]')).toBeHidden();
});

test('error recuperable al confirmar: reintentar usa la misma clave y no aplica dos veces', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'delivery_case');
  state.fail = 503;
  state.failOn = '/confirm';
  await confirmButton(page, 'delivery_case').click();
  await expect(card(page, 'delivery_case').locator('[data-error]')).toContainText('No se pudo completar ahora');
  await expect(card(page, 'delivery_case').locator('[data-preview]')).toBeVisible();
  await card(page, 'delivery_case').getByRole('button', { name: 'Reintentar' }).click();
  await expect(card(page, 'delivery_case').locator('[data-result]')).toContainText('Hecho y verificado');
  const calls = confirmCalls(state);
  expect(calls).toHaveLength(2);
  expect(calls[0].key).toBe(calls[1].key);
  expect(calls[0].post).toBe(calls[1].post);
  expect(bridge(state, 'applied').ok).toEqual({ delivery_case: 1 });
});

test('si la respuesta se pierde en la red, reintentar recupera el mismo resultado', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'routine');
  state.lose = true;
  await confirmButton(page, 'routine').click();
  await expect(card(page, 'routine').locator('[data-error]')).toBeVisible();
  await card(page, 'routine').getByRole('button', { name: 'Reintentar' }).click();
  await expect(card(page, 'routine').locator('[data-result]')).toContainText('ref-routine-1');
  await expect(card(page, 'routine').locator('[data-result]')).toContainText('ya se había aplicado');
  expect(bridge(state, 'applied').ok).toEqual({ routine: 1 });
});

test('la referencia vacía o inexistente se explica sin escribir', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'workshop', '   ');
  await expect(card(page, 'workshop').locator('[data-out] [role="alert"]')).toContainText('Escribe una referencia');
  await preview(page, 'workshop', 'caso-1', '5000');
  await expect(card(page, 'workshop').locator('[data-out] [role="alert"]')).toContainText('número entero de 0 a 1000');
  expect(state.calls.filter(call => call.method === 'POST')).toHaveLength(0);
  await preview(page, 'workshop', 'missing');
  await expect(card(page, 'workshop').locator('[data-error]')).toContainText('No se encontró esa referencia');
  expect(confirmCalls(state)).toHaveLength(0);
});

test('versión distinta: lo que cambió desde la vista previa no se aplica y se pide otra', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'balance');
  state.scenario.versions = { balance: 2 };
  await confirmButton(page, 'balance').click();
  await expect(card(page, 'balance').locator('[data-error]')).toContainText('ya cambió');
  expect(bridge(state, 'applied').ok).toEqual([]);
  await preview(page, 'balance');
  await confirmButton(page, 'balance').click();
  await expect(card(page, 'balance').locator('[data-result]')).toContainText('Hecho y verificado');
  expect(JSON.parse(confirmCalls(state).at(-1).post).version).toBe(2);
});

test('resultado que no se pudo releer se marca sin verificar y manda a conciliar', async ({ page }) => {
  await mount(page, { scenario: scenario({ adapters: { workshop: 'ok', routine: 'unverified', balance: 'ok', alert: 'ok', delivery_case: 'ok' } }) });
  await preview(page, 'routine');
  await confirmButton(page, 'routine').click();
  await expect(card(page, 'routine').locator('[data-result]')).toContainText('Aplicado, sin verificar');
  await expect(card(page, 'routine').locator('[data-result]')).toContainText('Concílialo contra la tienda');
  await expect(page.locator('[data-recent] li').first()).toContainText('sin verificar');
});

test('permiso retirado o sesión vencida: se retira el contenido y se explica', async ({ page }) => {
  await mount(page, { fail: 401, sticky: true });
  await expect(status(page)).toContainText('Sesión vencida');
  await expect(page.locator('[data-actions] > li')).toHaveCount(0);
  await mount(page, { fail: 403, sticky: true });
  await expect(status(page)).toContainText('permiso');
  await expect(page.locator('[data-actions] > li')).toHaveCount(0);
  // Retirado a mitad de uso, justo al confirmar: nada se aplicó y la pantalla se vacía.
  const state = {};
  await mount(page, state);
  await preview(page, 'workshop');
  state.fail = 403;
  state.failOn = '/confirm';
  await confirmButton(page, 'workshop').click();
  await expect(status(page)).toContainText('fue retirado');
  await expect(page.locator('[data-actions] > li')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Confirmar y aplicar' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Actualizar', exact: true })).toHaveCount(0);
  expect(bridge(state, 'applied').ok).toEqual([]);
});

test('el servidor niega una acción sin la capacidad aunque el cliente la pida', async ({ page }) => {
  const state = { scenario: scenario({ caps: ['bsc_chat_read', 'bsc_chat_sell'] }) };
  await mount(page, state);
  expect(bridge(state, 'preview', { action: 'alert' }, { reference: 'x' }).rejected).toBe('forbidden');
  expect(bridge(state, 'preview', { action: 'BSC_Chat_Module' }, { reference: 'x' }).rejected).toBe('not_found');
  expect(bridge(state, 'applied').ok).toEqual([]);
});

test('datos del servidor como texto: un HTML en la referencia no se interpreta', async ({ page }) => {
  const evil = '<img src=x onerror="window.__pwn=1">';
  await mount(page, {});
  await preview(page, 'workshop', evil);
  await expect(card(page, 'workshop').locator('[data-preview]')).toContainText(evil);
  expect(await page.evaluate(() => window.__pwn === undefined && document.querySelectorAll('[data-actions] img').length)).toBe(0);
});

test('sin estilos en línea, sin enlaces externos y sin secretos en el DOM ni en el navegador', async ({ page }) => {
  const state = {};
  await mount(page, state);
  await preview(page, 'workshop');
  await confirmButton(page, 'workshop').click();
  await expect(card(page, 'workshop').locator('[data-result]')).toBeVisible();
  expect(await page.locator('[data-bsc-extensions] [style]').count()).toBe(0);
  expect(await page.locator('a[href^="http"]').count()).toBe(0);
  expect(await page.content()).not.toContain('kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk');
  expect(await page.evaluate(() => JSON.stringify([localStorage, sessionStorage]) + document.cookie)).not.toMatch(/token|[0-9a-f]{64}/);
});

for (const width of [320, 390, 768, 1366]) {
  test('sin desbordamiento y con objetivos de 44 px a ' + width + ' px', async ({ page }) => {
    await mount(page, { scenario: scenario({ adapters: { workshop: 'ok', routine: 'ok', balance: 'none', alert: 'ok', delivery_case: 'ok' } }) }, { viewport: { width, height: 900 } });
    await preview(page, 'workshop', 'caso-1', '3');
    await expect(card(page, 'workshop').locator('[data-preview]')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1)).toBe(true);
    for (const name of ['Confirmar y aplicar', 'Cancelar']) {
      const box = await card(page, 'workshop').getByRole('button', { name }).boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(43.5);
      expect(box.width).toBeGreaterThanOrEqual(43.5);
    }
    const input = await card(page, 'routine').getByLabel('Referencia').boundingBox();
    expect(input.height).toBeGreaterThanOrEqual(43.5);
  });
}

test('teclado: se llega, se previsualiza y se confirma sin ratón', async ({ page }) => {
  await mount(page, {});
  await card(page, 'workshop').getByLabel('Referencia').focus();
  await page.keyboard.type('caso-9');
  await page.keyboard.press('Enter');
  await expect(confirmButton(page, 'workshop')).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(card(page, 'workshop').locator('[data-result]')).toContainText('ref-workshop-1');
});

test('capturas: lista, vista previa, éxito, función apagada y permiso retirado (escritorio y móvil)', async ({ page }, info) => {
  test.skip(!shots || info.project.name !== 'desktop', 'Solo con BSC_OPS06_SHOTS y en el proyecto desktop.');
  fs.mkdirSync(shots, { recursive: true });
  for (const width of [390, 1366]) {
    const view = { width, height: 900 };
    const state = { scenario: scenario({ adapters: { workshop: 'ok', routine: 'ok', balance: 'none', alert: 'ok', delivery_case: 'none' } }) };
    await mount(page, state, { viewport: view });
    await expect(card(page, 'workshop')).toBeVisible();
    fs.writeFileSync(path.join(shots, 'OPS06-lista-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await preview(page, 'workshop', 'TALLER-DEMO-01', '3');
    await expect(card(page, 'workshop').locator('[data-preview]')).toBeVisible();
    fs.writeFileSync(path.join(shots, 'OPS06-vista-previa-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await confirmButton(page, 'workshop').click();
    await expect(card(page, 'workshop').locator('[data-result]')).toBeVisible();
    fs.writeFileSync(path.join(shots, 'OPS06-exito-' + width + '.png'), await page.screenshot({ fullPage: true }));
    state.scenario.enabled = false;
    await page.getByRole('button', { name: 'Actualizar', exact: true }).click();
    await expect(page.locator('[data-off]')).toBeVisible();
    fs.writeFileSync(path.join(shots, 'OPS06-apagada-' + width + '.png'), await page.screenshot({ fullPage: true }));
    await mount(page, { fail: 403, sticky: true }, { viewport: view });
    await expect(status(page)).toContainText('permiso');
    fs.writeFileSync(path.join(shots, 'OPS06-permiso-retirado-' + width + '.png'), await page.screenshot({ fullPage: true }));
  }
});

test('conexión: descriptor de rutas y pantalla aceptados y contrato publicado', async () => {
  const code = `
    define('ABSPATH', __DIR__);
    $m = $argv[1];
    spl_autoload_register(static function ($class) use ($m) {
      if (str_starts_with($class, 'BSC\\\\Chat\\\\')) { $f = $m . '/src/' . str_replace('\\\\', '/', substr($class, 9)) . '.php'; if (is_file($f)) require_once $f; }
    });
    require $m . '/src/Http/RouteDescriptors.php'; require $m . '/src/Infrastructure/DescriptorFiles.php'; require $m . '/src/Http/Routes.php'; require $m . '/src/Admin/Screens.php';
    $r = BSC\\Chat\\Http\\Routes::discover($m);
    $s = BSC\\Chat\\Admin\\Screens::discover($m);
    echo json_encode(['routes' => array_values(array_filter(array_keys($r['accepted']), fn($k) => str_starts_with($k, 'Extensions_'))), 'rejected' => $r['rejected']['extensions.php'] ?? null, 'screen' => $s['accepted']['bsc-chat-extensions']['section'] ?? null, 'screen_rejected' => $s['rejected']['extensions.php'] ?? null]);
  `;
  // Los descriptores validan texto con mbstring: si este PHP no lo trae cargado, se activa desde su carpeta ext.
  const loaded = spawnSync(php, ['-m'], { encoding: 'utf8' }).stdout || '';
  const dll = path.join(path.dirname(php), 'ext', 'php_mbstring.dll');
  const extra = !/^mbstring$/m.test(loaded) && fs.existsSync(dll) ? ['-d', 'extension_dir=' + path.dirname(dll), '-d', 'extension=mbstring'] : [];
  const result = spawnSync(php, [...extra, '-r', code, plugin], { encoding: 'utf8' });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  const found = JSON.parse(result.stdout);
  expect(found.rejected).toBeNull();
  expect(found.screen_rejected).toBeNull();
  expect(found.routes).toEqual(['Extensions_list', 'Extensions_preview', 'Extensions_confirm']);
  expect(found.screen).toBe('automatizaciones');
  const contract = fs.readFileSync(path.resolve(plugin, '../../docs/chat-bsc/extensiones.openapi.yaml'), 'utf8');
  expect(contract).toMatch(/^openapi: 3\.1\.0$/m);
  for (const id of found.routes) expect(contract).toContain('operationId: ' + id);
  for (const key of ['workshop', 'routine', 'balance', 'alert', 'delivery_case']) expect(contract).toContain(key);
  expect(contract).not.toMatch(/wpdb|sk-[a-z0-9]|password/i);
  // El contrato v0.1 no se toca: ninguna operación de extensiones vive allí.
  expect(fs.readFileSync(path.resolve(plugin, '../../docs/chat-bsc/openapi.yaml'), 'utf8')).not.toContain('Extensions_');
});

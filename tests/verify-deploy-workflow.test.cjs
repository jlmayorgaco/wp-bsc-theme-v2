'use strict';
// Ejecuta los scripts reales de .github/workflows/verify-deploy.yml con un curl y un sleep simulados,
// para comprobar cuándo el verificador falla: marcador distinto, sin respuesta, 500 o caché mal configurada.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {spawnSync} = require('node:child_process');

const workflow = fs.readFileSync(path.join(__dirname, '..', '.github', 'workflows', 'verify-deploy.yml'), 'utf8');
const bashProbe = spawnSync('bash', ['-c', 'echo ok'], {encoding: 'utf8'});
const hasBash = !bashProbe.error && bashProbe.status === 0;
const skip = hasBash ? false : 'bash no está disponible';

const SHA = 'a'.repeat(40);
const OTHER = 'b'.repeat(40);

function stepScript(name) {
  const lines = workflow.split('\n');
  const start = lines.findIndex(line => line.trim() === `- name: ${name}`);
  assert.notEqual(start, -1, `No existe el paso "${name}" en verify-deploy.yml`);
  const runAt = lines.findIndex((line, i) => i > start && line.trim() === 'run: |');
  assert.notEqual(runAt, -1, `El paso "${name}" no tiene bloque run`);
  const indent = lines[runAt + 1].match(/^ */)[0].length;
  const body = [];
  for (let i = runAt + 1; i < lines.length; i++) {
    if (lines[i].trim() !== '' && lines[i].match(/^ */)[0].length < indent) break;
    body.push(lines[i].slice(indent));
  }
  return body.join('\n');
}

const CURL_STUB = `#!/usr/bin/env bash
url="\${@: -1}"; hdr=""; wfmt=""
while [ $# -gt 0 ]; do
  case "$1" in -D) hdr="$2"; shift;; -w) wfmt="$2"; shift;; -o) shift;; esac
  shift
done
echo "$url" >> "$STUB_DIR/requests.log"
path="\${url#https://bubblesskincare.com}"; path="\${path%%\\?*}"
if [ "$path" = /deploy-version.txt ]; then
  n=$(( $(cat "$STUB_DIR/counter" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$STUB_DIR/counter"
  line=$(sed -n "\${n}p" "$STUB_DIR/versions.txt"); [ -z "$line" ] && line=$(tail -n 1 "$STUB_DIR/versions.txt")
  [ "$line" = FAIL ] && exit 22
  printf '%s\\r\\n' "$line"; exit 0
fi
route=$(grep "^$path " "$STUB_DIR/routes.txt" | head -n 1)
status=$(echo "$route" | cut -d' ' -f2); status="\${status:-404}"
cc=$(echo "$route" | cut -d' ' -f3-)
if [ -n "$hdr" ]; then
  { printf 'HTTP/1.1 %s\\r\\n' "$status"; [ -n "$cc" ] && printf 'cache-control: %s\\r\\n' "$cc"; } > "$hdr"
fi
[ -n "$wfmt" ] && printf '%s' "$status"
exit 0
`;

function run(step, {versions = [SHA], routes = {}, runId = '24681357913', sha = SHA} = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bsc-verify-'));
  try {
    fs.writeFileSync(path.join(dir, 'curl'), CURL_STUB, {mode: 0o755});
    fs.writeFileSync(path.join(dir, 'sleep'), '#!/usr/bin/env bash\nexit 0\n', {mode: 0o755});
    fs.writeFileSync(path.join(dir, 'versions.txt'), versions.join('\n') + '\n');
    fs.writeFileSync(path.join(dir, 'routes.txt'), Object.entries(routes).map(([p, v]) => `${p} ${v}`).join('\n') + '\n');
    fs.writeFileSync(path.join(dir, 'step.sh'), stepScript(step));
    const posixDir = spawnSync('bash', ['-c', 'cygpath -u "$1" 2>/dev/null || printf %s "$1"', '_', dir], {encoding: 'utf8'}).stdout.trim();
    const result = spawnSync('bash', ['-e', `${posixDir}/step.sh`], {
      encoding: 'utf8',
      env: {
        ...process.env,
        PATH: `${posixDir}:${process.env.PATH}`,
        STUB_DIR: posixDir,
        SITE: 'https://bubblesskincare.com',
        GITHUB_SHA: sha,
        GITHUB_RUN_ID: runId,
        GITHUB_RUN_ATTEMPT: '1',
        GITHUB_SERVER_URL: 'https://github.com',
        GITHUB_REPOSITORY: 'jlmayorgaco/wp-bsc-theme-v2',
      },
    });
    const requests = fs.existsSync(path.join(dir, 'requests.log'))
      ? fs.readFileSync(path.join(dir, 'requests.log'), 'utf8').trim().split('\n').filter(Boolean)
      : [];
    return {status: result.status, out: `${result.stdout}${result.stderr}`, requests};
  } finally {
    fs.rmSync(dir, {recursive: true, force: true});
  }
}

const VERSION = 'Esperar a que produccion reporte este commit';
const PAGES = 'La tienda responde y respeta cache selectivo';
const PURGE = 'Purgar cache HTML anterior';
const publicCache = 'public, max-age=60';
const privateCache = 'no-store, no-cache, must-revalidate, max-age=0';
const healthy = {
  '/': `200 ${publicCache}`,
  '/shop/': `200 ${publicCache}`,
  '/cart/': `200 ${privateCache}`,
  '/checkout/': `200 ${privateCache}`,
};

test('el verificador acepta el marcador que coincide con el commit esperado', {skip}, () => {
  const r = run(VERSION, {versions: [SHA]});
  assert.equal(r.status, 0, r.out);
  assert.match(r.out, /OK: produccion esta en a{40} \(intento 1/);
});

test('el verificador espera a que el marcador alcance al commit y tolera un fallo de red', {skip}, () => {
  const r = run(VERSION, {versions: [OTHER, 'FAIL', 'sin-formato', SHA]});
  assert.equal(r.status, 0, r.out);
  assert.match(r.out, /intento 4/);
  assert.match(r.out, /<sin respuesta>/);
});

test('el verificador falla tras 36 intentos si producción sigue en otro commit (reversión automática del webhook)', {skip}, () => {
  const r = run(VERSION, {versions: [OTHER]});
  assert.equal(r.status, 1);
  assert.equal(r.requests.length, 36);
  assert.match(r.out, new RegExp(`::error::Produccion reporta '${OTHER}' y se esperaba ${SHA}`));
  assert.match(r.out, /settings\/hooks/);
  assert.match(r.out, /Redeliver/);
});

test('el verificador falla y lo dice si el marcador no responde nunca', {skip}, () => {
  const r = run(VERSION, {versions: ['FAIL']});
  assert.equal(r.status, 1);
  assert.match(r.out, /::error::Produccion reporta '<sin respuesta>'/);
});

test('el verificador rechaza un marcador con formato distinto aunque contenga el commit', {skip}, () => {
  const r = run(VERSION, {versions: [`${SHA} extra`]});
  assert.equal(r.status, 1);
  assert.match(r.out, /<sin respuesta>/);
});

test('tras una reversión el commit esperado es el del revert, no el anterior', {skip}, () => {
  const revert = 'c'.repeat(40);
  assert.equal(run(VERSION, {versions: [SHA], sha: revert}).status, 1);
  assert.equal(run(VERSION, {versions: [revert], sha: revert}).status, 0);
});

test('las cuatro páginas sanas pasan', {skip}, () => {
  const r = run(PAGES, {routes: healthy});
  assert.equal(r.status, 0, r.out);
  assert.deepEqual(r.requests.map(u => new URL(u).pathname), ['/', '/shop/', '/cart/', '/checkout/']);
});

test('un 500 en cualquiera de las cuatro páginas hace fallar el verificador', {skip}, () => {
  for (const page of Object.keys(healthy)) {
    const r = run(PAGES, {routes: {...healthy, [page]: `500 ${healthy[page].slice(4)}`}});
    assert.equal(r.status, 1, `${page}: ${r.out}`);
    assert.match(r.out, new RegExp(`::error::${page.replace(/\//g, '\\/')} respondio 500`));
  }
});

test('una redirección 3xx se acepta y un 404 no', {skip}, () => {
  assert.equal(run(PAGES, {routes: {...healthy, '/checkout/': `302 ${privateCache}`}}).status, 0);
  assert.equal(run(PAGES, {routes: {...healthy, '/shop/': `404 ${publicCache}`}}).status, 1);
});

test('portada y tienda sin Cache-Control público fallan; carrito y checkout públicos fallan', {skip}, () => {
  const noPublic = run(PAGES, {routes: {...healthy, '/': '200 no-store'}});
  assert.equal(noPublic.status, 1);
  assert.match(noPublic.out, /\/ no envio Cache-Control public/);
  const leakyCart = run(PAGES, {routes: {...healthy, '/cart/': `200 ${publicCache}`}});
  assert.equal(leakyCart.status, 1);
  assert.match(leakyCart.out, /\/cart\/ no envio Cache-Control privado\/no-cache/);
  const missing = run(PAGES, {routes: {...healthy, '/checkout/': '200'}});
  assert.equal(missing.status, 1);
});

test('la sonda de caché nunca contiene siete o más dígitos seguidos', {skip}, () => {
  const r = run(PAGES, {routes: healthy, runId: '12345678901234'});
  assert.equal(r.status, 0, r.out);
  for (const url of r.requests) {
    assert.doesNotMatch(url, /\d{7,}/, url);
  }
});

test('la purga solo avisa: 412 y errores no hacen fallar el flujo', {skip}, () => {
  const ok = run(PURGE, {routes: {'/purge/': '200'}});
  assert.equal(ok.status, 0, ok.out);
  const precondition = run(PURGE, {routes: {'/purge/': '412'}});
  assert.equal(precondition.status, 0);
  assert.match(precondition.out, /::notice::/);
  const down = run(PURGE, {routes: {'/purge/': '500'}});
  assert.equal(down.status, 0);
  assert.match(down.out, /::warning::/);
});

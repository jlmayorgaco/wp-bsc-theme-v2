'use strict';
// Desktop OAuth only. Windows protects the client and refresh token for this user.
const fs = require('node:fs');
const path = require('node:path');
const { randomBytes, createHash } = require('node:crypto');
const http = require('node:http');
const { execFileSync } = require('node:child_process');
const { readDaily } = require('./bsc-ga4-daily.cjs');

const scope = 'https://www.googleapis.com/auth/analytics.readonly';
const random = () => randomBytes(32).toString('base64url');
const validProperty = id => /^[1-9]\d{0,18}$/.test(id || '');
function clientOf(data) {
  const c = data?.installed;
  if (!/^[\w.-]+\.apps\.googleusercontent\.com$/.test(c?.client_id || '') ||
      typeof c?.client_secret !== 'string' || !c.client_secret || /\s/.test(c.client_secret)) {
    throw Error('Selecciona el JSON de un cliente de escritorio de Google.');
  }
  return { client_id: c.client_id, client_secret: c.client_secret };
}

function vault() {
  if (process.platform !== 'win32' || !process.env.LOCALAPPDATA) throw Error('La autorización local requiere un perfil de Windows.');
  return path.join(process.env.LOCALAPPDATA, 'BSC', 'ga4', 'reports.dpapi');
}

function protect(input, save) {
  const script = "$ErrorActionPreference='Stop';Add-Type -AssemblyName System.Security;" +
    '$bytes=[Convert]::FromBase64String([Console]::In.ReadToEnd());' +
    '$result=[System.Security.Cryptography.ProtectedData]::' + (save ? 'Protect' : 'Unprotect') +
    '($bytes,$null,[System.Security.Cryptography.DataProtectionScope]::CurrentUser);' +
    '[Console]::Write([Convert]::ToBase64String($result))';
  try {
    const ps = path.join(process.env.SystemRoot, 'System32', 'WindowsPowerShell', 'v1.0', 'powershell.exe');
    const out = execFileSync(ps, ['-NoProfile', '-NonInteractive', '-Command', script], {
      input: Buffer.from(input).toString('base64'), encoding: 'utf8', windowsHide: true, timeout: 12000,
      stdio: ['pipe', 'pipe', 'pipe'],
    });
    if (!out) throw Error();
    return Buffer.from(out, 'base64');
  } catch { throw Error('Windows no pudo proteger o abrir la autorización del usuario.'); }
}
function storeConsent(data) {
  const file = vault();
  const encrypted = protect(JSON.stringify(data), true);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const temp = file + '.' + random();
  fs.writeFileSync(temp, encrypted, { flag: 'wx' });
  fs.renameSync(temp, file);
}

async function exchange(params, request = fetch) {
  let res;
  try {
    const raw = await request('https://oauth2.googleapis.com/token', {
      method: 'POST', body: new URLSearchParams(params), redirect: 'error', signal: AbortSignal.timeout(20000),
    });
    if (!raw.ok) throw Error();
    res = await raw.json();
  } catch { throw Error('Google no concedió el acceso. Revisa el cliente y vuelve a autorizar la lectura.'); }
  if (typeof res?.access_token !== 'string' || !res.access_token || /\s/.test(res.access_token)
    || (res.scope !== undefined && res.scope !== scope) || (params.grant_type === 'authorization_code' && res.scope !== scope)) {
    throw Error('El permiso de Google debe ser exclusivamente analytics.readonly.');
  }
  return res;
}

async function session() {
  let data;
  try { data = JSON.parse(protect(fs.readFileSync(vault()), false).toString('utf8')); }
  catch { throw Error('No hay una conexión local de GA4 disponible para este perfil.'); }
  const client = clientOf(data);
  if (!validProperty(data.property) || !data.refresh_token) throw Error('Vuelve a conectar GA4.');
  const res = await exchange({ ...client, refresh_token: data.refresh_token, grant_type: 'refresh_token' });
  if (res.refresh_token) storeConsent({ ...data, refresh_token: res.refresh_token });
  return { property: data.property, token: res.access_token };
}

function loginUrl(clientId, redirect, state, verifier) {
  const params = new URLSearchParams({
    client_id: clientId, redirect_uri: redirect, response_type: 'code', access_type: 'offline',
    scope, prompt: 'consent select_account', state, code_challenge_method: 'S256',
    code_challenge: createHash('sha256').update(verifier).digest('base64url'),
  });
  return 'https://accounts.google.com/o/oauth2/v2/auth?' + params;
}

// Bind only to IPv4 loopback on an OS-assigned port, accept a single matching callback.
async function authorize(client, onReady, timeout = 600000) {
  const state = random();
  const verifier = random();
  const start = '/' + random();
  return new Promise((resolve, reject) => {
    let base, used = false;
    const server = http.createServer((req, res) => {
      const finish = (code, text, headers = {}) => {
        res.writeHead(code, {
          'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store',
          'Referrer-Policy': 'no-referrer', 'Content-Security-Policy': "default-src 'none'",
          Connection: 'close', ...headers,
        });
        res.end(text);
      };
      if (used || !base || req.method !== 'GET' || 'http://' + req.headers.host !== base ||
          !req.url.startsWith('/') || req.url.startsWith('//')) return finish(404, '');
      let url;
      try { url = new URL(req.url, base); } catch { return finish(400, ''); }
      if (url.origin !== base) return finish(404, '');
      const redirect = base + '/callback';
      if (url.pathname === start) return finish(302, '', { Location: loginUrl(client.client_id, redirect, state, verifier) });
      if (url.pathname !== '/callback' || url.searchParams.get('state') !== state) return finish(400, 'Solicitud no reconocida.');
      used = true;
      clearTimeout(timer);
      server.close();
      if (!url.searchParams.get('code') || url.searchParams.has('error')) {
        finish(403, 'No se autorizó la lectura. Puedes cerrar esta pestaña.');
        return reject(Error('Autorización no concedida.'));
      }
      finish(200, 'Google respondió. Puedes cerrar esta pestaña. BSC comprobará el acceso al informe por separado.');
      resolve({ ...client, grant_type: 'authorization_code', code: url.searchParams.get('code'), code_verifier: verifier, redirect_uri: redirect });
    });
    const timer = setTimeout(() => {
      server.close();
      reject(Error('El plazo de autorización terminó. Puedes volver a iniciar la conexión.'));
    }, timeout);
    server.on('error', () => { clearTimeout(timer); reject(Error('No se pudo abrir el puerto local.')); });
    server.listen(0, '127.0.0.1', () => {
      base = 'http://127.0.0.1:' + server.address().port;
      onReady(base + start);
    });
  });
}

function readClient(file, property) {
  try {
    if (file === '--renew') {
      const current = JSON.parse(protect(fs.readFileSync(vault()), false).toString('utf8'));
      if (current.property !== property) throw Error();
      return clientOf(current);
    }
    return clientOf(JSON.parse(fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, '')));
  } catch { throw Error('Revisa la propiedad y el perfil local o el JSON de escritorio de Google.'); }
}

async function connect(property, file) {
  vault();
  if (!validProperty(property) || !file) throw Error('Uso: node tools/bsc-ga4-connect.cjs ID_PROPIEDAD ARCHIVO_DE_ESCRITORIO|--renew');
  const client = readClient(file, property);
  const grant = await authorize(client, url => console.log('Abre en tu navegador esta dirección local de un solo uso\n' + url));
  const tokens = await exchange(grant);
  if (!tokens.refresh_token) throw Error('Google no devolvió una autorización renovable.');
  const end = new Date(Date.now() - 77 * 3600000).toISOString().slice(0, 10);
  await readDaily({ property, token: tokens.access_token, end, count: 1 });
  storeConsent({ installed: client, property, refresh_token: tokens.refresh_token });
  console.log('Lectura verificada y autorización guardada en este perfil de Windows.');
}

if (require.main === module) connect(...process.argv.slice(2)).catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});
module.exports = { clientOf, exchange, loginUrl, session, authorize, protect, scope, readClient };

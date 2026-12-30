'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const { readClient } = require('../tools/bsc-ga4-connect.cjs');
const { clientOf, exchange, loginUrl, authorize, scope, protect } = require('../tools/bsc-ga4-connect.cjs');
const { runDaily } = require('../tools/bsc-ga4-daily.cjs');
const client = { client_id: 'test.apps.googleusercontent.com', client_secret: 'fake-desktop-value' };

test('isolates desktop configuration and honors only one read scope', () => {
  assert.deepEqual(clientOf({ installed: { ...client, token_uri: 'https://example.invalid' } }), client);
  assert.throws(() => clientOf({ web: client }));
  const url = new URL(loginUrl(client.client_id, 'http://127.0.0.1:9999/callback', 'marker', 'verifier'));
  assert.equal(url.origin, 'https://accounts.google.com');
  assert.equal(url.searchParams.get('scope'), 'https://www.googleapis.com/auth/analytics.readonly');
  assert.equal(url.searchParams.get('code_challenge_method'), 'S256');
  assert.equal(url.searchParams.get('access_type'), 'offline');
  assert.ok(!url.href.includes(client.client_secret) && !url.href.includes('verifier'));
});

test('loopback requires the right state, then accepts a single PKCE code with a matching verifier', async () => {
  let start;
  const ready = new Promise(resolve => { start = resolve; });
  const pending = authorize(client, start, 8000);
  const response = await fetch(await ready, { redirect: 'manual' });
  const params = new URL(response.headers.get('location')).searchParams;
  const callback = new URL(params.get('redirect_uri'));
  assert.equal(callback.hostname, '127.0.0.1');
  callback.searchParams.set('state', 'invalid');
  callback.searchParams.set('code', 'test-code');
  assert.equal((await fetch(callback)).status, 400);
  callback.searchParams.set('state', params.get('state'));
  assert.equal((await fetch(callback, { method: 'POST' })).status, 404);
  const success = await fetch(callback);
  const grant = await pending;
  assert.equal(success.status, 200);
  assert.equal(grant.code, 'test-code');
  assert.doesNotMatch(await success.text(), /test-code/);
  assert.equal(createHash('sha256').update(grant.code_verifier).digest('base64url'), params.get('code_challenge'));
  await assert.rejects(fetch(callback));
});

test('a refusal and timeout do not exchange a code or reveal server text', async () => {
  let start;
  const ready = new Promise(resolve => { start = resolve; });
  const denied = assert.rejects(authorize(client, start, 4000), /no concedida/);
  const response = await fetch(await ready, { redirect: 'manual' });
  const params = new URL(response.headers.get('location')).searchParams;
  const callback = new URL(params.get('redirect_uri'));
  callback.searchParams.set('state', params.get('state'));
  callback.searchParams.set('error', 'access_denied');
  assert.equal((await fetch(callback)).status, 403);
  await denied;
  await assert.rejects(authorize(client, () => {}, 30), /plazo/);
});

test('token transport has fixed HTTPS endpoint and rejects extra privileges', async () => {
  const params = { ...client, grant_type: 'authorization_code', code: 'fake' };
  const request = async (url, options) => {
    assert.equal(url, 'https://oauth2.googleapis.com/token');
    assert.equal(options.redirect, 'error');
    assert.equal(options.method, 'POST');
    assert.equal(options.body.get('code'), 'fake');
    return Response.json({ access_token: 'dummy', scope });
  };
  assert.equal((await exchange(params, request)).access_token, 'dummy');
  await assert.rejects(exchange(params, async () => Response.json({ access_token: 'dummy', scope: scope + ' other' })), /exclusivamente/);
  await assert.rejects(exchange(params, async () => { throw Error('sensitive'); }), e => !e.message.includes('sensitive'));
  await assert.rejects(runDaily(['2026-02-30'], {}), /fecha/);
  await assert.rejects(runDaily(['2026-01-01'], { BSC_GA4_PROPERTY_ID: '42' }), /token/);
});

test('Windows protects data for the current user without plaintext files', { skip: process.platform !== 'win32' }, () => {
  const secret = 'synthetic-comprobación';
  const encrypted = protect(secret, true);
  assert.equal(encrypted.includes(secret), false);
  assert.equal(protect(encrypted, false).toString('utf8'), secret);
});

test('renew uses the protected desktop client for the same property only', { skip: process.platform !== 'win32' }, () => {
  const fs = require('node:fs');
  const path = require('node:path');
  const before = process.env.LOCALAPPDATA;
  const temp = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'ga4-renew-'));
  const dir = path.join(temp, 'BSC', 'ga4');
  const file = path.join(dir, 'reports.dpapi');
  try {
    process.env.LOCALAPPDATA = temp;
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(file, protect(JSON.stringify({ installed: client, property: '12345', refresh_token: 'stub' }), true));
    assert.deepEqual(readClient('--renew', '12345'), client);
    assert.throws(() => readClient('--renew', '11111'), /perfil local/);
  } finally {
    process.env.LOCALAPPDATA = before;
    fs.rmSync(file, { force: true });
    for (const d of [dir, path.dirname(dir), temp]) fs.rmdirSync(d);
  }
});

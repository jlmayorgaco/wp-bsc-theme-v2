// Concurrent public-form test: N PHP processes release together against the
// local DB. Usage: node tools/test-form-concurrency.js [workers=8] [--legacy]
const { spawn, execFileSync } = require('child_process');
const { resolvePhpBinary, resolvePhpIni } = require('../tests/e2e/helpers/wp-fixture');
const php = resolvePhpBinary();
const workers = Math.min(10, Math.max(2, Number(process.argv[2]) || 8));
// BSC_WT_RUNNER + BSC_WT_THEME load a sibling worktree theme instead of the active one.
const target = require('path').resolve(__dirname, '../tests/form-concurrency.php');
const args = process.env.BSC_WT_RUNNER ? ['-c', resolvePhpIni(), process.env.BSC_WT_RUNNER, process.env.BSC_WT_THEME, target] : ['-c', resolvePhpIni(), target];
const env = { ...process.env, BSC_LOCAL_INTEGRATION: '1' };
const parse = output => JSON.parse(output.trim().split(/\r?\n/).filter(line => line.startsWith('{')).pop());
const run = (...a) => execFileSync(php, [...args, ...a], { encoding: 'utf8', env, windowsHide: true, stdio: ['ignore', 'pipe', 'ignore'] });
const spawnWorker = (form, i) => new Promise((resolve, reject) => {
  const child = spawn(php, [...args, 'worker', form, String(i)], { env, windowsHide: true });
  let out = ''; let err = '';
  child.stdout.on('data', x => { out += x; }); child.stderr.on('data', x => { err += x; });
  child.on('close', code => code ? reject(Error(err || out)) : resolve(parse(out)));
});
const state = parse(run('setup'));
const forms = ['newsletter', 'contact', 'creators', 'register', ...(process.argv.includes('--legacy') ? ['register_legacy'] : [])];
(async () => {
  const report = []; let failed = false;
  try {
    for (const form of forms) {
      env.BSC_TEST_STATE = JSON.stringify({ ...state, start: Date.now() / 1000 + 6 });
      const results = await Promise.all(Array.from({ length: workers }, (_, i) => spawnWorker(form, i)));
      const verify = parse(run('verify'));
      const ms = results.map(r => r.ms).sort((a, b) => a - b);
      const stored = form.startsWith('register') ? verify.users : verify[form];
      const expected = { newsletter: Math.min(6, workers), contact: workers, creators: workers, register: 1, register_legacy: 1 }[form];
      const ok = stored === expected && (form === 'register_legacy' || results.every(r => r.success || form === 'register'));
      report.push({ form, workers, accepted: results.filter(r => r.success).length, stored, expected, p50_ms: ms[Math.floor(ms.length / 2)], max_ms: ms[ms.length - 1], ok });
      if (!ok && form !== 'register_legacy') failed = true;
      run('cleanup');
    }
  } finally { env.BSC_TEST_STATE = JSON.stringify(state); run('cleanup'); }
  console.table(report);
  if (failed) throw Error('Form concurrency invariant failed');
  console.log('PASS: no lost or duplicated signups.');
})().catch(e => { console.error(e.message); process.exitCode = 1; });

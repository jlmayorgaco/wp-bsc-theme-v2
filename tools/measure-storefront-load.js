// Read-only GET load measurement (no form posts, no orders). Keeps concurrency modest.
// Usage: node tools/measure-storefront-load.js [base=http://bsc.local] [concurrency=8] [rounds=3] [path...]
const [base = 'http://bsc.local', c = '8', r = '3', ...paths] = process.argv.slice(2);
const targets = paths.length ? paths : ['/', '/shop/', '/cart/', '/checkout/'];
const concurrency = Math.min(10, Math.max(1, Number(c) || 8));
const pct = (a, p) => a[Math.min(a.length - 1, Math.floor(a.length * p))];
(async () => {
  const rows = [];
  for (const path of targets) {
    const times = []; let errors = 0; const statuses = {};
    for (let round = 0; round < (Number(r) || 3); round++) {
      await Promise.all(Array.from({ length: concurrency }, async () => {
        const t = performance.now();
        try { const res = await fetch(base + path, { redirect: 'manual' }); await res.arrayBuffer(); statuses[res.status] = (statuses[res.status] || 0) + 1; if (res.status >= 500) errors++; } catch (e) { errors++; statuses[e.cause?.code || e.name] = (statuses[e.cause?.code || e.name] || 0) + 1; }
        times.push(Math.round(performance.now() - t));
      }));
    }
    times.sort((a, b) => a - b);
    rows.push({ path, requests: times.length, errors, statuses: JSON.stringify(statuses), p50_ms: pct(times, 0.5), p95_ms: pct(times, 0.95), max_ms: times[times.length - 1] });
  }
  console.table(rows);
  if (rows.some(x => x.errors)) process.exitCode = 1;
})();

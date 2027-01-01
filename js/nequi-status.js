// This reader can only query an order. Never resubmit a checkout or a push.
window.bscWatchNequi = function (config, onState) {
  const started = Date.now();
  let timer;
  let active = false;
  let finished = false;

  function finish(data) {
    finished = true;
    clearTimeout(timer);
    document.removeEventListener('visibilitychange', check);
    window.removeEventListener('pageshow', resume);
    window.removeEventListener('online', check);
    onState(data);
  }

  async function check() {
    clearTimeout(timer);
    if (active || finished || document.hidden) return;
    active = true;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 12000);
    let data;
    try {
      const response = await fetch(config.endpoint, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        body: new URLSearchParams({ order: config.order, nonce: config.nonce }),
      });
      if (response.status === 403) return finish({ state: 'timeout' });
      const result = await response.json();
      if (result.success) data = result.data;
    } catch {
      // The customer may have temporarily lost connectivity when switching apps.
    } finally {
      clearTimeout(timeout);
      active = false;
    }
    if (['approved', 'failed', 'review'].includes(data?.state)) return finish(data);
    const elapsed = Date.now() - started;
    if (elapsed >= 300000) return finish({ state: 'timeout' });
    onState(data || { state: 'offline' });
    timer = setTimeout(check, elapsed < 45000 ? 5000 : 15000);
  }

  function resume(event) {
    if (event.persisted) check();
  }

  document.addEventListener('visibilitychange', check);
  window.addEventListener('pageshow', resume);
  window.addEventListener('online', check);
  timer = setTimeout(check, 3500);
};

if (window.bscNequiStatus) {
  window.bscWatchNequi(window.bscNequiStatus, ({ state }) => {
    if (['approved', 'failed', 'review'].includes(state)) location.reload();
  });
}

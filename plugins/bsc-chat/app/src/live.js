// Capa `live` de la aplicación (tiempo real, fase 1: consultas, sin WebSockets).
//
// Las vistas solo conocen `subscribe(topic, handler)`. Cómo llegan los datos es cosa del transporte, y se puede
// cambiar por uno de WebSockets (fase 2) sin tocar las vistas: basta otro objeto con esta forma.
//
//   transport = {
//     watch(topics: Set<string>)          // temas que esta pestaña necesita ahora
//     refresh(topic): Promise<event>      // lectura inmediata, la usa una vista tras escribir o reintentar
//     role(): 'leader'|'follower'|'paused'|'idle'
//     destroy()
//   }
//
// y que entregue cada novedad con `deliver(topic, event)`. Un evento es `{ type: 'data', data, at }`
// o `{ type: 'error', error }`.
//
// Transporte por consultas:
// - Solo consulta con la pestaña visible, con ETag / If-None-Match (el servidor responde 304 si nada cambió).
// - Sondeo adaptativo (PERF02, ajustado en PERF04): empieza a 2 s y, mientras las respuestas son 304, espacia a 4 s como máximo.
//   El techo es 4 s y no 15 s para que un aviso llegue en ≤5 s aun con la bandeja en calma. Cada 304 es barato: el servidor
//   compara una huella de la lista (InboxRevision) antes de leer, descifrar o proyectar la página.
//   Vuelve a 2 s al llegar datos nuevos, al recuperar el foco o la visibilidad y ante actividad de la persona (clic, tecla, toque).
// - Una sola pestaña por navegador consulta (la líder, por concesión en localStorage) y reparte el resultado
//   a las demás con BroadcastChannel. Sin BroadcastChannel no hay con quién compartir y cada pestaña consulta sola.
// - Ante un error la espera se duplica hasta un minuto. Un 401 o un 403 detiene el tema hasta un `refresh`.
// - SEC04: `purge()` olvida todo lo leído (último evento por tema, ETag, lectura vigente) y descarta las respuestas que
//   estaban en vuelo; lo llaman un 403, el cambio de persona y el cierre de sesión. Un 401 no purga lo que ven las vistas.
import { ApiError, isFatal } from './api.js';

export const TOPICS = Object.freeze({
  // Los dos temas comparten cadencia (2 s y escalera de espera), así que en la práctica salen juntos: un solo pulso.
  control: { path: 'control', interval: 2000 },
  // Bandeja (APP02): primera página de conversaciones. Trae versión, última actividad y responsable de cada hilo.
  inbox: { path: 'threads', query: { limit: 50 }, interval: 2000 },
});

const LEASE_KEY = 'bsc-chat-live-lease';
const CHANNEL = 'bsc-chat-live';
const BEAT = 2000;
const LEASE_TTL = 6000;
const INTEREST_TTL = 7000;
const MAX_BACKOFF = 60000;
const MAX_IDLE = 4000; // techo del espaciado cuando no hay cambios (PERF04: ≤5 s hasta ver un aviso)

function plainError(error) {
  return { status: error.status || 0, code: error.code || '', message: error.message || '', retryAt: error.retryAt || 0 };
}

function wire(event) {
  return event.type === 'error' ? { type: 'error', error: plainError(event.error) } : event;
}

function unwire(event) {
  return event.type === 'error' ? { type: 'error', error: new ApiError(event.error.status, event.error) } : event;
}

// SIM09: `scope` separa la fuente de datos. Vacío es la tienda (nombres de siempre); una demostración usa su propia concesión y su
// propio canal, así dos pestañas de ámbitos distintos nunca comparten lecturas, ETag ni liderazgo. Solo la purga de seguridad
// (403, otra persona, cierre de sesión) cruza ámbitos: viaja por el canal de la tienda y la demostración también la escucha.
export function createPollingTransport({ client, topics, deliver, onRole = () => {}, onPurge = () => {}, win = window, scope = '' }) {
  const doc = win.document;
  const id = Math.random().toString(36).slice(2) + Date.now().toString(36);
  const leaseKey = scope ? LEASE_KEY + ':' + scope : LEASE_KEY;
  const channel = typeof win.BroadcastChannel === 'function' ? new win.BroadcastChannel(scope ? CHANNEL + ':' + scope : CHANNEL) : null;
  const security = scope && typeof win.BroadcastChannel === 'function' ? new win.BroadcastChannel(CHANNEL) : null;
  const wanted = new Set();
  const peers = new Map(); // pestaña -> { topics, at }
  const cache = new Map(); // último evento por tema, para responder a una pestaña nueva
  const polls = new Map(); // tema -> { timer, controller, etag, failures, fatal, running, at }
  let leader = false;
  let beat = 0;
  let destroyed = false;
  let announced = '';
  // SEC04: sube con cada purga. Una lectura que empezó antes de la purga no se entrega ni se guarda.
  let generation = 0;

  const visible = () => doc.visibilityState !== 'hidden';
  const post = (message) => { if (channel && !destroyed) channel.postMessage({ ...message, from: id }); };
  const state = (topic) => {
    if (!polls.has(topic)) polls.set(topic, { timer: 0, controller: null, etag: '', failures: 0, idle: 0, fatal: false, running: false, at: 0, data: null });
    return polls.get(topic);
  };

  function role() {
    if (wanted.size === 0) return 'idle';
    if (!visible()) return 'paused';
    return leader ? 'leader' : 'follower';
  }
  function emitRole() {
    const now = role();
    if (now !== announced) { announced = now; onRole(now); }
  }

  // Concesión de liderazgo: una escritura en localStorage que vence si la líder deja de renovarla.
  function lease() {
    try { return JSON.parse(win.localStorage.getItem(leaseKey)); } catch (error) { return null; }
  }
  function drop() {
    try { if ((lease() || {}).id === id) win.localStorage.removeItem(leaseKey); } catch (error) { /* sin almacenamiento */ }
  }
  function claim() {
    if (!channel) return true;
    try {
      const current = lease();
      if (current && current.id !== id && Date.now() - current.at <= LEASE_TTL) return false;
      win.localStorage.setItem(leaseKey, JSON.stringify({ id, at: Date.now() }));
      return (lease() || {}).id === id;
    } catch (error) {
      return true; // sin almacenamiento no hay forma de coordinarse: mejor consultar que quedarse sin datos
    }
  }

  // Olvida lo leído. No toca `fatal`: un tema detenido por 401/403 sigue detenido hasta un `refresh` o una vista nueva.
  function forget() {
    generation += 1;
    cache.clear();
    polls.forEach((st) => {
      st.etag = '';
      st.data = null;
      st.idle = 0;
      if (st.controller) st.controller.abort();
    });
  }

  function publish(topic, event) {
    // Un 403 retira lo leído antes de entregar el error: ni esta pestaña ni las que se abran después reciben datos viejos.
    if (event.type === 'error' && event.error && event.error.status === 403) {
      forget();
      post({ t: 'purge' });
    }
    cache.set(topic, event);
    deliver(topic, event);
    post({ t: 'data', topic, event: wire(event) });
  }

  function delay(topic, st) {
    const base = topics[topic].interval;
    if (st.failures > 0) return Math.min(base * 2 ** st.failures, MAX_BACKOFF);
    return Math.min(base * 2 ** st.idle, MAX_IDLE);
  }
  function schedule(topic, wait) {
    const st = state(topic);
    win.clearTimeout(st.timer);
    st.timer = win.setTimeout(() => { st.timer = 0; run(topic); }, wait);
  }
  function halt(st) {
    win.clearTimeout(st.timer);
    st.timer = 0;
    if (st.controller) st.controller.abort();
  }

  async function run(topic) {
    const st = state(topic);
    if (st.running || destroyed || !leader || st.fatal) return;
    st.running = true;
    st.controller = new win.AbortController();
    const mine = generation;
    let event = null;
    try {
      const result = await client.conditional(topics[topic].path, { etag: st.etag, signal: st.controller.signal, query: topics[topic].query });
      if (mine !== generation) { st.running = false; return; }
      const recovered = st.failures > 0;
      st.failures = 0;
      if (!result.notModified) {
        st.idle = 0;
        st.etag = result.etag;
        event = { type: 'data', data: result.data, at: Date.now() };
        st.data = event;
      } else if (recovered && st.data) {
        st.idle = 0;
        // Sin cambios, pero la última lectura que vieron las vistas fue una falla: se reenvía el dato vigente.
        event = { ...st.data, at: Date.now() };
      }
    } catch (error) {
      st.running = false;
      if (error && error.name === 'AbortError') return;
      if (mine !== generation) return;
      st.failures += 1;
      st.fatal = isFatal(error);
      event = { type: 'error', error };
    }
    if (event === null) st.idle = Math.min(st.idle + 1, 4);
    st.running = false;
    st.at = Date.now();
    if (event) publish(topic, event);
    if (leader && !destroyed && !st.fatal && (wanted.has(topic) || wantedByPeers().has(topic))) schedule(topic, delay(topic, st));
  }

  function wantedByPeers() {
    const result = new Set();
    peers.forEach((peer, peerId) => {
      if (Date.now() - peer.at > INTEREST_TTL) peers.delete(peerId);
      else peer.topics.forEach((topic) => result.add(topic));
    });
    return result;
  }

  // La líder consulta la unión de lo que piden todas las pestañas visibles.
  function applyPolling() {
    const union = new Set([...wanted, ...wantedByPeers()]);
    union.forEach((topic) => {
      const st = state(topic);
      if (!st.timer && !st.running && !st.fatal) schedule(topic, Math.max(0, topics[topic].interval - (Date.now() - st.at)));
    });
    polls.forEach((st, topic) => { if (!union.has(topic)) halt(st); });
  }

  // Actividad: vuelve a la cadencia base y adelanta la próxima consulta si estaba espaciada.
  function wake() {
    polls.forEach((st, topic) => {
      if (st.idle === 0) return;
      st.idle = 0;
      if (leader && st.timer && !st.running) schedule(topic, Math.max(0, topics[topic].interval - (Date.now() - st.at)));
    });
  }

  function stopPolling() {
    polls.forEach(halt);
  }

  function sync() {
    if (destroyed) return;
    const active = visible() && wanted.size > 0;
    leader = active && claim();
    if (!active) drop();
    if (leader) applyPolling(); else stopPolling();
    if (active && !leader) post({ t: 'interest', topics: [...wanted] });
    win.clearTimeout(beat);
    beat = active ? win.setTimeout(sync, BEAT) : 0;
    emitRole();
  }

  function receive(message) {
    if (!message || message.from === id) return;
    if (message.t === 'data' && topics[message.topic]) {
      const event = unwire(message.event);
      if (event.type === 'error' && event.error.status === 403) forget();
      cache.set(message.topic, event);
      deliver(message.topic, event);
      const st = state(message.topic);
      if (leader && st.fatal && event.type === 'data') { st.fatal = false; st.failures = 0; applyPolling(); }
    } else if (message.t === 'interest') {
      peers.set(message.from, { topics: new Set((message.topics || []).filter((topic) => topics[topic])), at: Date.now() });
      if (leader) applyPolling();
    } else if (message.t === 'purge') {
      // Otra pestaña perdió el permiso: aquí también se descarta lo leído y las vistas purgan lo suyo.
      forget();
      onPurge();
    } else if (message.t === 'wake') {
      wake();
    } else if (message.t === 'bye') {
      peers.delete(message.from);
      if (leader) applyPolling();
    } else if (message.t === 'hello' && leader) {
      cache.forEach((event, topic) => post({ t: 'data', topic, event: wire(event) }));
    }
  }

  const onVisibility = () => {
    if (!visible()) { stopPolling(); drop(); post({ t: 'bye' }); } else polls.forEach((st) => { st.idle = 0; });
    sync();
  };
  // La actividad solo cuenta si hay algo espaciado que adelantar; una pestaña que no lidera avisa a la líder.
  const onActivity = () => {
    if (!visible()) return;
    if (leader) wake(); else if (wanted.size > 0) post({ t: 'wake' });
  };
  const onOnline = () => {
    polls.forEach((st) => { st.failures = 0; });
    sync();
  };
  const onStorage = (event) => {
    if (event.key === leaseKey && !event.newValue) win.setTimeout(sync, Math.random() * 250);
  };
  const onHide = () => { drop(); post({ t: 'bye' }); };

  if (channel) channel.onmessage = (event) => receive(event.data);
  // Una demostración solo oye la purga de la tienda, nunca sus lecturas ni su liderazgo.
  if (security) security.onmessage = (event) => { if (event.data && event.data.t === 'purge') receive({ t: 'purge', from: 'store' }); };
  doc.addEventListener('visibilitychange', onVisibility);
  ['pointerdown', 'keydown'].forEach((name) => doc.addEventListener(name, onActivity, true));
  win.addEventListener('focus', onActivity);
  win.addEventListener('online', onOnline);
  win.addEventListener('storage', onStorage);
  win.addEventListener('pagehide', onHide);

  return {
    watch(next) {
      if (destroyed) return;
      const fresh = [...next].some((topic) => !wanted.has(topic));
      // BOL01: una vista que vuelve a pedir un tema detenido por 401/403 lo reactiva: el permiso pudo regresar mientras estaba fuera.
      [...next].filter((topic) => !wanted.has(topic) && polls.has(topic) && polls.get(topic).fatal).forEach((topic) => {
        const st = polls.get(topic);
        st.fatal = false; st.failures = 0; st.idle = 0; st.etag = '';
      });
      wanted.clear();
      next.forEach((topic) => wanted.add(topic));
      if (fresh) post({ t: 'hello' });
      sync();
    },
    async refresh(topic) {
      if (destroyed) return { type: 'error', error: new ApiError(0, { code: 'purged', message: 'Lectura descartada.' }) };
      const st = state(topic);
      st.fatal = false;
      st.failures = 0;
      st.idle = 0;
      st.etag = '';
      if (st.controller) st.controller.abort();
      const mine = generation;
      let event;
      try {
        const result = await client.conditional(topics[topic].path, { query: topics[topic].query });
        if (mine !== generation) return { type: 'error', error: new ApiError(0, { code: 'purged', message: 'Lectura descartada.' }) };
        st.etag = result.etag;
        event = { type: 'data', data: result.data, at: Date.now() };
        st.data = event;
      } catch (error) {
        if (mine !== generation) return { type: 'error', error: new ApiError(0, { code: 'purged', message: 'Lectura descartada.' }) };
        st.failures = 1;
        st.fatal = isFatal(error);
        event = { type: 'error', error };
      }
      st.at = Date.now();
      st.running = false;
      publish(topic, event);
      if (leader && !st.fatal) schedule(topic, delay(topic, st));
      return event;
    },
    role,
    // Última lectura buena de un tema: una vista que vuelve a montarse la recibe sin esperar un cambio (un 304 no la repetiría).
    last(topic) {
      const event = cache.get(topic);
      return event && event.type === 'data' ? event : null;
    },
    purge() {
      forget();
      post({ t: 'purge' });
    },
    // Olvida lo leído sin avisar a otras pestañas: al cambiar de ámbito nada viejo se entrega hasta que el servidor confirme el permiso.
    reset() {
      forget();
    },
    destroy() {
      if (destroyed) return;
      post({ t: 'bye' });
      destroyed = true;
      forget();
      win.clearTimeout(beat);
      stopPolling();
      drop();
      doc.removeEventListener('visibilitychange', onVisibility);
      ['pointerdown', 'keydown'].forEach((name) => doc.removeEventListener(name, onActivity, true));
      win.removeEventListener('focus', onActivity);
      win.removeEventListener('online', onOnline);
      win.removeEventListener('storage', onStorage);
      win.removeEventListener('pagehide', onHide);
      if (channel) channel.close();
      if (security) security.close();
    },
  };
}

/**
 * `transport` es una función que recibe `{ client, topics, deliver, onRole, win }` y devuelve el transporte.
 * @param {{client:object, topics?:object, transport?:Function, win?:Window}} options
 */
export function createLive({ client, topics = TOPICS, transport, win = window, scope = '' }) {
  const handlers = new Map();
  const roles = new Set();
  const purged = new Set();
  let current = 'idle';
  const deliver = (topic, event) => {
    (handlers.get(topic) || new Set()).forEach((handler) => {
      try { handler(event); } catch (error) { /* una vista que falla no corta a las demás */ }
    });
  };
  const onRole = (role) => { current = role; roles.forEach((handler) => handler(role)); };
  const onPurge = () => purged.forEach((handler) => { try { handler(); } catch (error) { /* una vista que falla no corta a las demás */ } });
  const link = (transport || createPollingTransport)({ client, topics, deliver, onRole, onPurge, win, scope });
  const watching = () => new Set([...handlers].filter(([, set]) => set.size > 0).map(([topic]) => topic));

  return {
    /** Recibe cada novedad del tema. Devuelve la función que cancela la suscripción. */
    subscribe(topic, handler) {
      if (!topics[topic]) throw new Error('Tema no permitido.');
      if (!handlers.has(topic)) handlers.set(topic, new Set());
      handlers.get(topic).add(handler);
      link.watch(watching());
      // Una suscripción nueva (p. ej. al volver a una sección) recibe lo último leído: con ETag el servidor contestaría 304 y no habría novedad.
      const last = typeof link.last === 'function' ? link.last(topic) : null;
      if (last) {
        Promise.resolve().then(() => {
          if (handlers.get(topic).has(handler)) {
            try { handler(last); } catch (error) { /* una vista que falla no corta a las demás */ }
          }
        });
      }
      return () => {
        handlers.get(topic).delete(handler);
        link.watch(watching());
      };
    },
    /** Lee ahora el tema y lo reparte a todos los suscriptores. Devuelve el evento. */
    refresh(topic) {
      if (!topics[topic]) throw new Error('Tema no permitido.');
      return link.refresh(topic);
    },
    role: () => current,
    /** SEC04: olvida lo leído y descarta lo que estaba en vuelo (también en las demás pestañas del navegador). */
    purge: () => { if (typeof link.purge === 'function') link.purge(); },
    /** SIM09: descarta lo leído sin señal a otras pestañas (cambio de ámbito tienda/demostración). */
    reset: () => { if (typeof link.reset === 'function') link.reset(); },
    /** Avisa cuando OTRA pestaña purga (una purga propia no llama). Devuelve la función que cancela. */
    onPurge(handler) {
      purged.add(handler);
      return () => purged.delete(handler);
    },
    onRole(handler) {
      roles.add(handler);
      return () => roles.delete(handler);
    },
    destroy: () => link.destroy(),
  };
}

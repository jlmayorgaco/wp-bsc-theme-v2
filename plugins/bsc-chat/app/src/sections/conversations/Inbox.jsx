// Conversaciones (APP02): lista, hilo y bolsa en una sola vista, con paridad con la bandeja PHP.
//
// Rutas: `#/conversaciones`, `#/conversaciones/<id>` y `#/conversaciones/<id>/carrito`. La distribución (tres paneles,
// dos o uno) la decide el CSS según el ancho del contenedor; aquí solo se sabe qué nivel muestra la ruta:
// lista → chat → carrito. Atrás sube un nivel.
//
// Datos: las mismas rutas REST de la bandeja PHP (`threads`, `threads/{id}`, `/messages`, `/read`, `/take`, `/notes`,
// `/resume`, `/resolve`, `/assign`, `/cart`, `agents`) y, en la bolsa (APP06), `PUT /cart`, `/cart/link`, `/cart/share`,
// `products` y `/orders`. La lista llega por la capa `live` (tema `inbox`, cada 2 s con la
// pestaña visible); el hilo abierto se vuelve a leer cuando su versión o su última actividad cambian.
import { createElement, useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { classify, isFatal, uuid } from '../../api.js';
import { navigate } from '../../router.js';
import { Forbidden, SessionExpired } from '../../shell/States.jsx';
import { Cart } from './Cart.jsx';
import { Composer } from './Composer.jsx';
import { List } from './List.jsx';
import { Thread } from './Thread.jsx';
import { createDemoClient } from './demo.js';
import { STATE_NAMES, cartChanges, cartFacts, mergeMessages, mergeThreads, parseRoute, pathFor } from './store.js';

const PAGE = 50;
const TAKEN = 'Otra asesora tomó este chat primero. Tu borrador se conserva en este hilo; no se puede enviar desde aquí.';

function useOnline() {
  const [online, setOnline] = useState(() => window.navigator.onLine !== false);
  useEffect(() => {
    const up = () => setOnline(true);
    const down = () => setOnline(false);
    window.addEventListener('online', up);
    window.addEventListener('offline', down);
    return () => { window.removeEventListener('online', up); window.removeEventListener('offline', down); };
  }, []);
  return online;
}

export function Inbox({ config, client, live, route }) {
  const parsed = parseRoute(route.path);
  const id = parsed.id;
  const view = id ? (parsed.cart ? 'detail' : 'chat') : 'list';
  const can = (name) => config.capabilities.includes('bsc_chat_' + name);
  const userId = Number(config.userId) || 0;
  const online = useOnline();

  const [demo, setDemo] = useState(null);
  const api = demo || client;
  const apiRef = useRef(api);
  apiRef.current = api;
  const [threads, setThreads] = useState({});
  const [status, setStatus] = useState('loading');
  const [fatal, setFatal] = useState(null);
  const [next, setNext] = useState(null);
  const [filters, setFilters] = useState({ term: '', channel: '' });
  const [history, setHistory] = useState({ id: '', status: 'idle', items: [], next: null, loadingOlder: false });
  const [cart, setCart] = useState({ id: '', status: 'idle', data: null, changes: {}, before: null });
  const [confirmed, setConfirmed] = useState(false);
  const [gone, setGone] = useState('');
  const [busyId, setBusyId] = useState('');
  const [assignees, setAssignees] = useState([]);
  const [notices, setNotices] = useState({});
  const [announcement, setAnnouncement] = useState('');
  const threadsRef = useRef(threads);
  threadsRef.current = threads;
  const drafts = useRef(new Map());
  const pending = useRef(new Map());
  const baselines = useRef({});
  const moreLoaded = useRef(false);
  const generation = useRef(0);
  const previous = useRef({ id: '', state: '', owner: null, view: 'list' });
  const titleRef = useRef(null);
  const detailRef = useRef(null);
  const rowsRoot = useRef(null);
  const lastPath = useRef({ current: route.path, before: '' });
  const first = useRef(true);

  const announce = (text) => setAnnouncement(text);
  const selected = id ? threads[id] : null;

  // Pila mínima de rutas: Atrás vuelve con el historial si el nivel anterior es el padre, y reemplaza si no.
  useEffect(() => {
    if (lastPath.current.current !== route.path) lastPath.current = { current: route.path, before: lastPath.current.current };
  }, [route.path]);
  const up = (target) => {
    if (lastPath.current.before === target) window.history.back();
    else navigate(target, { replace: true });
  };

  const merge = useCallback((items) => setThreads((current) => mergeThreads(current, items)), []);
  const fail = useCallback((error) => {
    const kind = classify(error);
    if (kind === 'forbidden' || kind === 'session') { setFatal(kind); return true; }
    return false;
  }, []);

  // Lista por `live` (o local en la demostración).
  useEffect(() => {
    if (demo) return undefined;
    return live.subscribe('inbox', (event) => {
      if (event.type === 'data') {
        setFatal(null);
        merge(event.data.items || []);
        if (!moreLoaded.current) setNext(event.data.next_cursor || null);
        setStatus('ready');
      } else if (isFatal(event.error)) {
        fail(event.error);
      } else {
        setStatus((now) => (now === 'ready' ? now : 'error'));
      }
    });
  }, [live, demo, merge, fail]);

  const loadDemo = useCallback(async (source) => {
    const page = await source.get('threads');
    merge(page.items || []);
    setNext(null);
    setStatus('ready');
  }, [merge]);

  const retryList = () => {
    setStatus('loading');
    if (demo) loadDemo(demo); else live.refresh('inbox');
  };

  const more = next ? async () => {
    try {
      const page = await apiRef.current.get('threads', { query: { cursor: next, limit: PAGE } });
      moreLoaded.current = true;
      merge(page.items || []);
      setNext(page.next_cursor || null);
    } catch (error) { if (!fail(error)) announce('No se pudieron cargar más conversaciones.'); }
  } : null;

  useEffect(() => {
    if (!can('assign') || demo) return undefined;
    let alive = true;
    client.get('agents').then((page) => { if (alive) setAssignees(page.items || []); }).catch(() => {});
    return () => { alive = false; };
  }, [client, demo]);

  // Abrir una conversación: hilo, historial y bolsa.
  const loadHistory = useCallback(async (threadId, signal, refresh) => {
    try {
      const page = await apiRef.current.get('threads/' + encodeURIComponent(threadId) + '/messages', { query: { limit: PAGE }, signal });
      setHistory((now) => {
        if (now.id !== threadId) return now;
        const items = refresh ? mergeMessages(now.items, page.items || []) : mergeMessages([], page.items || []);
        return { ...now, status: 'ready', items, next: refresh ? now.next : (page.next_cursor || null) };
      });
    } catch (error) {
      if (error && error.name === 'AbortError') return;
      if (fail(error)) return;
      if (!refresh) setHistory((now) => (now.id === threadId ? { ...now, status: 'error' } : now));
    }
  }, [fail]);

  const loadCart = useCallback(async (threadId, signal) => {
    if (!can('sell')) return;
    try {
      const data = await apiRef.current.get('threads/' + encodeURIComponent(threadId) + '/cart', { signal });
      const facts = cartFacts(data);
      if (!baselines.current[threadId]) baselines.current[threadId] = facts;
      const changes = cartChanges(baselines.current[threadId], data);
      setCart((now) => {
        const merged = now.id === threadId ? { ...now.changes, ...changes } : changes;
        return { id: threadId, status: 'ready', data, changes: merged, before: baselines.current[threadId] };
      });
      if (Object.keys(changes).length > 0) setConfirmed(false);
    } catch (error) {
      if (error && error.name === 'AbortError') return;
      if (error && error.status === 404) { setCart({ id: threadId, status: 'ready', data: null, changes: {}, before: null }); return; }
      // Un 403 al leer la bolsa es de este hilo (no es dueña, o no hay compra): no retira el permiso de toda la vista.
      if (error && error.status === 403) { setCart({ id: threadId, status: 'forbidden', data: null, changes: {}, before: null }); return; }
      if (!fail(error)) setCart((now) => ({ ...now, id: threadId, status: 'error' }));
    }
  }, [fail]);

  useEffect(() => {
    if (!id) {
      setHistory({ id: '', status: 'idle', items: [], next: null, loadingOlder: false });
      setCart({ id: '', status: 'idle', data: null, changes: {}, before: null });
      setGone('');
      return undefined;
    }
    const controller = new AbortController();
    setGone('');
    setHistory({ id, status: 'loading', items: [], next: null, loadingOlder: false });
    setCart({ id, status: can('sell') ? 'loading' : 'idle', data: null, changes: {}, before: null });
    setConfirmed(false);
    (async () => {
      try {
        const thread = await apiRef.current.get('threads/' + encodeURIComponent(id), { signal: controller.signal });
        merge([thread]);
      } catch (error) {
        if (error && error.name === 'AbortError') return;
        if (error && error.status === 404) { setGone(id); return; }
        if (fail(error)) return;
        if (!threadsRef.current[id]) { setHistory({ id, status: 'error', items: [], next: null, loadingOlder: false }); return; }
      }
      loadHistory(id, controller.signal, false);
      loadCart(id, controller.signal);
    })();
    return () => controller.abort();
  }, [id, demo, merge, fail, loadHistory, loadCart]);

  // La versión o la última actividad del hilo abierto cambió (mensaje nuevo, cambio de asignación): se relee.
  const stamp = selected ? selected.version + '|' + selected.last_at : '';
  useEffect(() => {
    if (!id || !stamp || history.id !== id || history.status !== 'ready') return;
    loadHistory(id, undefined, true);
    loadCart(id);
  }, [stamp]);

  // La bolsa también se relee cada 10 s con la pestaña visible: un precio o un stock cambian sin tocar el hilo.
  useEffect(() => {
    if (!id || demo || !can('sell')) return undefined;
    const timer = window.setInterval(() => {
      if (document.visibilityState !== 'hidden') loadCart(id);
    }, 10000);
    return () => window.clearInterval(timer);
  }, [id, demo, loadCart]);

  // Anuncia cambios de asignación y estado del hilo abierto; avisa si otra persona lo tomó.
  useEffect(() => {
    const before = previous.current;
    if (selected && before.id === selected.id && (before.state !== selected.state || before.owner !== (selected.owner_id ?? null))) {
      const mine = selected.state === 'human' && String(selected.owner_id) === String(userId);
      announce('La conversación cambió: ' + (mine ? 'ahora la atiendes tú.' : STATE_NAMES[selected.state].toLowerCase() + '.'));
      if (selected.state === 'human' && !mine) {
        setNotices((now) => ({ ...now, [selected.id]: TAKEN }));
      } else if (selected.state !== 'human') {
        setNotices((now) => { const copy = { ...now }; delete copy[selected.id]; return copy; });
      }
    }
    previous.current = { ...before, id: selected ? selected.id : '', state: selected ? selected.state : '', owner: selected ? (selected.owner_id ?? null) : null };
  }, [selected && selected.id, selected && selected.state, selected && selected.owner_id]);

  // Al volver a la red se revalida lo que se veía.
  const onlineFirst = useRef(true);
  useEffect(() => {
    if (onlineFirst.current) { onlineFirst.current = false; return; }
    if (!online) return;
    if (!demo) live.refresh('inbox');
    if (id) { loadHistory(id, undefined, true); loadCart(id); }
  }, [online]);

  // Foco al cambiar de nivel (no en la primera pintura).
  useEffect(() => {
    if (first.current) { first.current = false; previous.current.view = view; return; }
    const from = previous.current.view;
    previous.current.view = view;
    const frame = window.requestAnimationFrame(() => {
      if (view === 'chat' && titleRef.current) titleRef.current.focus({ preventScroll: true });
      else if (view === 'detail' && detailRef.current) detailRef.current.focus({ preventScroll: true });
      else if (view === 'list' && from !== 'list' && rowsRoot.current) {
        const row = rowsRoot.current.querySelector('[data-id="' + (window.CSS && window.CSS.escape ? window.CSS.escape(previous.current.lastId || '') : '') + '"]');
        if (row) row.focus({ preventScroll: true });
      }
    });
    return () => window.cancelAnimationFrame(frame);
  }, [view, id]);
  if (id) previous.current.lastId = id;

  const open = (threadId) => navigate(pathFor(threadId));

  const markSeen = useCallback(async (threadId, sequence) => {
    try {
      await apiRef.current.post('threads/' + encodeURIComponent(threadId) + '/read', { sequence });
      setThreads((now) => (now[threadId] ? { ...now, [threadId]: { ...now[threadId], unread: 0 } } : now));
    } catch (error) { fail(error); }
  }, [fail]);

  const olderMessages = async () => {
    if (!history.next || history.loadingOlder) return;
    const threadId = id;
    setHistory((now) => ({ ...now, loadingOlder: true }));
    try {
      const page = await apiRef.current.get('threads/' + encodeURIComponent(threadId) + '/messages', { query: { before: history.next, limit: PAGE } });
      setHistory((now) => (now.id === threadId ? { ...now, loadingOlder: false, items: mergeMessages(page.items || [], now.items), next: page.next_cursor || null } : now));
    } catch (error) {
      setHistory((now) => ({ ...now, loadingOlder: false }));
      fail(error);
    }
  };

  const refreshAfter = async (threadId) => {
    try {
      const thread = await apiRef.current.get('threads/' + encodeURIComponent(threadId));
      merge([thread]);
    } catch (error) { fail(error); }
    if (demo) loadDemo(demo); else live.refresh('inbox');
  };

  // Una orden al servidor. Mismo texto tras una falla: misma clave de idempotencia y mismo cuerpo.
  const run = async (action, body, options = {}) => {
    const thread = threadsRef.current[id];
    if (!thread || busyId) return { ok: false, failure: '' };
    const threadId = thread.id;
    const textKey = options.text ? threadId + ':' + options.mode : '';
    let command = null;
    if (textKey) {
      const known = pending.current.get(textKey);
      command = known && known.text === options.text ? known : { text: options.text, key: uuid(), data: { ...body, version: thread.version, text: options.text } };
      pending.current.set(textKey, command);
    }
    const data = command ? command.data : { ...body, version: thread.version };
    setBusyId(threadId);
    announce('Procesando…');
    try {
      const result = await apiRef.current.post('threads/' + encodeURIComponent(threadId) + '/' + action, data, command ? { key: command.key } : {});
      if (textKey) {
        pending.current.delete(textKey);
        const draftKey = threadId + ':' + options.mode;
        if ((drafts.current.get(draftKey) || '').trim() === options.text) drafts.current.delete(draftKey);
      }
      if (action === 'messages') {
        setHistory((now) => (now.id === threadId ? { ...now, items: mergeMessages(now.items, [result]) } : now));
      } else if (result && typeof result.state === 'string') {
        merge([result]);
      }
      const messages = { take: 'Chat tomado.', messages: 'Respuesta registrada.', notes: 'Nota guardada.', resume: 'Conversación devuelta al bot.', resolve: 'Conversación resuelta.', assign: 'Conversación transferida.' };
      announce(messages[action] || 'Listo.');
      await refreshAfter(threadId);
      setBusyId('');
      return { ok: true };
    } catch (error) {
      setBusyId('');
      const kind = classify(error);
      if (kind === 'forbidden' || kind === 'session') {
        if (kind === 'forbidden') { drafts.current.clear(); pending.current.clear(); }
        setFatal(kind);
        return { ok: false, failure: '' };
      }
      if (kind === 'conflict') {
        if (textKey) pending.current.delete(textKey);
        announce('El chat cambió de responsable. Se conserva el borrador.');
        await refreshAfter(threadId);
        if (action === 'take') setNotices((now) => ({ ...now, [threadId]: TAKEN }));
        return { ok: false, failure: action === 'take' ? '' : 'El chat cambió de responsable. Se conserva el borrador.' };
      }
      announce('Operación sin confirmar.');
      if (kind === 'offline' && window.navigator.onLine === false) return { ok: false, failure: 'Sin conexión. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.' };
      if (textKey) loadHistory(threadId, undefined, true);
      return { ok: false, failure: textKey ? 'No se confirmó el envío. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.' : 'No se confirmó la operación. Revisa el historial antes de reintentar.' };
    }
  };

  const startDemo = () => {
    const source = createDemoClient(userId);
    setThreads({});
    setNext(null);
    setStatus('loading');
    setDemo(source);
    loadDemo(source);
  };

  if (!can('read')) return <Forbidden heading="Conversaciones" text="No tienes permiso para ver las conversaciones." />;
  if (fatal === 'forbidden') return <Forbidden heading="Conversaciones" />;

  const ownerName = (() => {
    if (!selected || selected.owner_id === undefined || selected.owner_id === null) return 'otra persona';
    const person = assignees.find((item) => String(item.user_id) === String(selected.owner_id));
    return person ? person.display_name : (selected.owner_name || 'otra asesora');
  })();
  const uncertain = history.items.some((message) => message.delivery === 'uncertain');
  const simulation = config.mode === 'simulation';

  let thread;
  if (selected) {
    thread = (
      <Thread
        thread={selected}
        history={history}
        titleRef={titleRef}
        canSell={can('sell')}
        onBack={() => up(pathFor(''))}
        onBag={() => navigate(pathFor(selected.id, true))}
        onOlder={olderMessages}
        onRetry={() => { setHistory({ id: selected.id, status: 'loading', items: [], next: null, loadingOlder: false }); loadHistory(selected.id, undefined, false); }}
        onSeen={markSeen}
      >
        <Composer
          key={selected.id}
          thread={selected}
          userId={userId}
          can={can}
          drafts={drafts.current}
          busy={busyId === selected.id}
          online={online}
          assignees={assignees}
          ownerName={ownerName}
          uncertain={uncertain}
          notice={notices[selected.id] || ''}
          run={run}
        />
      </Thread>
    );
  } else {
    thread = (
      <section className="bsc-conv__thread" aria-label="Conversación">
        <div className="bsc-conv__thread-head">
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={() => up(pathFor(''))}>← Volver</button>
          <h2 tabIndex="-1" ref={titleRef}>{gone ? 'Conversación no disponible' : id ? 'Cargando conversación…' : 'Selecciona una conversación'}</h2>
        </div>
        <p className="bsc-conv__empty" role="status" data-state={gone ? 'gone' : id ? 'loading' : 'idle'}>
          {gone ? 'Esta conversación ya no está disponible o no tienes acceso a ella.' : id ? 'Cargando…' : 'Elige un chat de la lista para ver el historial y responder.'}
        </p>
        {gone ? <button type="button" className="bsc-conv__button bsc-conv__gone" onClick={() => navigate(pathFor(''), { replace: true })}>Volver a la lista</button> : null}
      </section>
    );
  }

  return (
    <div className="bsc-conv" data-view={view}>
      {simulation ? (
        <div className="bsc-conv__demo" data-demo-bar>
          {demo ? 'Simulación · Los mensajes no se envían' : 'Modo simulado · Sin conexión a canales externos'}
          {demo ? null : <button type="button" className="bsc-conv__button" data-demo-start onClick={startDemo}>Abrir demostración</button>}
        </div>
      ) : null}
      {fatal === 'session' ? (
        <div className="bsc-conv__session" role="alert">
          <SessionExpired loginUrl={config.loginUrl} />
          <p>Tus borradores siguen en esta pantalla.</p>
        </div>
      ) : null}
      <div className="bsc-conv__workspace" data-view={view} ref={rowsRoot}>
        <List
          threads={threads}
          status={status}
          selectedId={id}
          userId={userId}
          canTeam={can('assign')}
          onOpen={open}
          onRetry={retryList}
          onMore={more}
          filters={filters}
          setFilters={setFilters}
        />
        {thread}
        <Cart
          cart={cart}
          changes={cart.changes}
          confirmed={confirmed}
          canSell={can('sell')}
          canOrders={can('orders')}
          hasThread={Boolean(id)}
          thread={selected}
          userId={userId}
          api={api}
          history={history}
          titleRef={detailRef}
          announce={announce}
          onReload={() => loadCart(id)}
          onThread={(latest) => merge([latest])}
          onBack={() => up(pathFor(id))}
          onConfirm={() => { baselines.current[id] = cartFacts(cart.data); setCart((now) => ({ ...now, changes: {}, before: baselines.current[id] })); setConfirmed(true); }}
          onRetry={() => loadCart(id)}
        />
      </div>
      <p className="bsc-app__sr" role="status" aria-live="polite" data-conv-status>{announcement}</p>
    </div>
  );
}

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
import { createElement, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { classify, isFatal, uuid } from '../../api.js';
import { navigate } from '../../router.js';
import { Forbidden, SessionExpired } from '../../shell/States.jsx';
import { Cart } from './Cart.jsx';
import { Callback } from './Callback.jsx';
import { Composer } from './Composer.jsx';
import { List } from './List.jsx';
import { Thread } from './Thread.jsx';
import { createDemoClient } from './demo.js';
import { SEARCH_DEBOUNCE_MS, cleanFilters, clearMine, readMine, writeMine, STATE_NAMES, appendResults, buildGroups, cartChanges, cartFacts, dropSearchItem, dropThreads, emptyCart, emptyHistory, emptySearch, GAP_NOTICE, LINK_TEXT, applySync, isSearching, linkState, mergeMessages, mergeThreads, needsRecheck, overlayResults, refineResults, searchParams, VERIFY_TIMEOUT_MS, parseRoute, pathFor, purgeThreadDrafts, reconcileThreads, shouldPollCart } from './store.js';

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

export function Inbox({ config, client, live, route, session, onPractice }) {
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
  const [fatal, setFatalState] = useState(null);
  // SEC04: el bloqueo por permiso retirado también se lee desde las funciones asíncronas, que no ven el estado de este render.
  const fatalRef = useRef(null);
  const setFatal = useCallback((kind) => { fatalRef.current = kind; setFatalState(kind); }, []);
  const locked = fatal === 'forbidden';
  // SEC04: sube cada vez que se purga. Una respuesta que empezó en una época anterior no pinta ni dispara nada.
  const [epoch, setEpoch] = useState(0);
  const epochRef = useRef(0);
  // SEC04: la pestaña que vuelve a la vista tras un rato fuera consulta permisos antes de mostrar texto.
  const [verifying, setVerifying] = useState(false);
  const verifyRef = useRef(0);
  const [stalled, setStalled] = useState(false);
  const awaySince = useRef(-1);
  const [next, setNext] = useState(null);
  // UX08: los filtros y la búsqueda viven en la sesión de la aplicación (en memoria): sobreviven a abrir un hilo, volver con
  // «Atrás» o pasar por Inicio, y se borran con la purga de SEC04 (`purgeSession`).
  const [filters, setFilters] = useState(() => cleanFilters(session.filters));
  // UX10: filtro personal (solo canal y estado). Lo que esté corrupto en el almacenamiento se descarta al leerlo.
  // En la demostración (la local de esta vista o la de SIM09) no se lee ni se guarda nada: la clave real es de la tienda.
  const inDemo = Boolean(demo || session.demo);
  const [mine, setMine] = useState(() => (inDemo ? null : readMine(userId)));
  useEffect(() => { setMine(inDemo ? null : readMine(userId)); }, [userId, inDemo]);
  const saveMine = () => { if (!inDemo) setMine(writeMine(userId, filters) || readMine(userId)); };
  const forgetMine = () => { if (inDemo) return; clearMine(userId); setMine(null); };
  useEffect(() => { if (session.userId > 0) Object.assign(session.filters, filters); }, [session, filters]);
  const canTeam = can('assign');
  // UX12: con texto o canal, la lista sale de una búsqueda en el servidor (solo nombre del contacto), aparte de `threads`.
  // En la demostración no hay servidor: se filtra lo local como antes.
  const searching = !demo && !locked && !verifying && isSearching(filters);
  const termKey = filters.term.trim();
  const [search, setSearch] = useState(() => emptySearch());
  const [searchTick, setSearchTick] = useState(0);
  const moreController = useRef(null);
  // Sin filtros del servidor (o en demo) manda la lista viva; esta también alimenta «Ver el siguiente chat».
  const groups = useMemo(() => buildGroups(threads, { ...(demo ? filters : {}), userId, canTeam }), [threads, filters, demo, userId, canTeam]);
  const searchGroups = useMemo(
    () => (searching ? buildGroups(overlayResults(refineResults(search.items, filters), threads), { userId, canTeam }) : null),
    [searching, search.items, threads, filters, userId, canTeam],
  );
  const [history, setHistory] = useState(() => emptyHistory());
  const [cart, setCart] = useState(() => emptyCart());
  const [confirmed, setConfirmed] = useState(false);
  const [closedBag, setClosedBag] = useState('');
  const [gone, setGone] = useState('');
  // Cada hilo envía por su cuenta: un envío pendiente en A no frena a B.
  const [busyIds, setBusyIds] = useState({});
  const busyRef = useRef({});
  const setBusy = (threadId, on) => {
    const next = { ...busyRef.current };
    if (on) next[threadId] = true; else delete next[threadId];
    busyRef.current = next;
    setBusyIds(next);
  };
  // Sube cuando un acuse limpia un borrador: un editor que se montó durante el envío vuelve a leerlo.
  const [draftRev, setDraftRev] = useState(0);
  const [assignees, setAssignees] = useState([]);
  const [notices, setNotices] = useState({});
  const [announcement, setAnnouncement] = useState('');
  const threadsRef = useRef(threads);
  threadsRef.current = threads;
  const drafts = useRef(session.drafts);
  const pending = useRef(session.pending);
  // CAN05: cursor de recuperación por hilo (memoria de la sesión) y ticket de la lectura de historial más reciente.
  const syncCursors = useRef(session.sync);
  const readTicket = useRef(0);
  // Otra persona (otra sesión de memoria): se deja de apuntar a los mapas de la anterior.
  useEffect(() => { drafts.current = session.drafts; pending.current = session.pending; syncCursors.current = session.sync; }, [session]);
  const baselines = useRef({});
  const idRef = useRef(id);
  idRef.current = id;
  const cartRef = useRef(null);
  const moreLoaded = useRef(false);
  const canSell = can('sell');
  const sale = useMemo(() => ({ id, api }), [id, api]);
  const activeSale = useRef(null);
  const previous = useRef({ id: '', state: '', owner: null, view: 'list' });
  const titleRef = useRef(null);
  const detailRef = useRef(null);
  const rowsRoot = useRef(null);
  const lastPath = useRef({ current: route.path, before: '' });
  const first = useRef(true);

  const announce = (text) => setAnnouncement(text);
  const selected = id && gone !== id ? threads[id] : null;

  // Pila mínima de rutas: Atrás vuelve con el historial si el nivel anterior es el padre, y reemplaza si no.
  useEffect(() => {
    if (lastPath.current.current !== route.path) lastPath.current = { current: route.path, before: lastPath.current.current };
  }, [route.path]);
  const up = (target) => {
    if (lastPath.current.before === target) window.history.back();
    else navigate(target, { replace: true });
  };

  // Perder el acceso borra lo escrito, también lo que el editor muestra (draftRev lo hace releer).
  const purge = useCallback(() => {
    drafts.current.clear();
    pending.current.clear();
    syncCursors.current.clear();
    setDraftRev((now) => now + 1);
  }, []);
  const merge = useCallback((items) => setThreads((current) => mergeThreads(current, items)), []);
  // BOL01: el servidor dejó de mostrar este hilo (reasignado, 404 uniforme). Se retira de la lista, del historial y
  // de la bolsa, y se borra solo lo escrito para ese hilo. La clave de los borradores es `hilo:modo`.
  const dropThread = useCallback((threadId) => {
    setThreads((current) => dropThreads(current, [threadId]));
    setSearch((current) => dropSearchItem(current, threadId));
    purgeThreadDrafts({ drafts: drafts.current, pending: pending.current, sync: syncCursors.current }, threadId);
    setDraftRev((now) => now + 1);
    if (baselines.current) delete baselines.current[threadId];
    if (idRef.current === threadId) {
      setGone(threadId);
      setHistory(emptyHistory(threadId));
      setCart(emptyCart(threadId));
    }
  }, []);
  // SEC04: permiso retirado. Se olvida todo lo de esta vista (lista, hilos, historial, bolsa, pedidos, clienta, borradores,
  // órdenes, filtros, avisos y la lectura en caché de `live`) y se descarta lo que estaba en vuelo.
  const wipe = useCallback(() => {
    epochRef.current += 1;
    verifyRef.current += 1;
    if (activeSale.current && activeSale.current.request) activeSale.current.request.abort();
    purge();
    baselines.current = {};
    moreLoaded.current = false;
    busyRef.current = {};
    threadsRef.current = {};
    previous.current = { ...previous.current, id: '', state: '', owner: null };
    setBusyIds({});
    setThreads({});
    setNext(null);
    setStatus('loading');
    setHistory(emptyHistory());
    setCart(emptyCart());
    setConfirmed(false);
    setClosedBag('');
    setGone('');
    setAssignees([]);
    setNotices({});
    setAnnouncement('');
    setFilters({ term: '', channel: '', state: '' });
    clearMine(userId);
    setMine(null);
    if (moreController.current) moreController.current.abort();
    setSearch(emptySearch());
    setDemo(null);
    setVerifying(false);
    setStalled(false);
    setEpoch(epochRef.current);
    live.purge();
  }, [live, purge, userId]);
  const fail = useCallback((error) => {
    const kind = classify(error);
    if (kind === 'forbidden' || kind === 'session') {
      // Sesión vencida: misma persona, misma pestaña, nada en disco; el borrador se conserva. Solo el permiso retirado purga.
      if (kind === 'forbidden') wipe();
      setFatal(kind);
      return true;
    }
    return false;
  }, [wipe, setFatal]);

  // Lista por `live` (o local en la demostración).
  useEffect(() => {
    if (demo) return undefined;
    return live.subscribe('inbox', (event) => {
      if (event.type === 'data') {
        setFatal(null);
        setRecovering(false);
        setThreads((current) => reconcileThreads(current, event.data.items || [], !event.data.next_cursor && !moreLoaded.current));
        if (!moreLoaded.current) setNext(event.data.next_cursor || null);
        setStatus('ready');
      } else if (isFatal(event.error)) {
        fail(event.error);
      } else {
        setStatus((now) => (now === 'ready' ? now : 'error'));
        setRecovering(true);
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
    const born = epochRef.current;
    try {
      const page = await apiRef.current.get('threads', { query: { cursor: next, limit: PAGE } });
      if (born !== epochRef.current) return;
      moreLoaded.current = true;
      merge(page.items || []);
      setNext(page.next_cursor || null);
    } catch (error) { if (born === epochRef.current && !fail(error)) announce('No se pudieron cargar más conversaciones.'); }
  } : null;

  // UX12: búsqueda con espera, cancelando la anterior. Una respuesta de otra consulta o de una época anterior se ignora.
  useEffect(() => {
    if (!searching) {
      if (moreController.current) moreController.current.abort();
      setSearch((now) => (now.status === 'idle' && now.items.length === 0 ? now : emptySearch()));
      return undefined;
    }
    const born = epochRef.current;
    const controller = new AbortController();
    const key = JSON.stringify(searchParams(filters));
    setSearch((now) => ({ ...now, key, status: 'loading', next: null, loadingMore: false }));
    const timer = window.setTimeout(async () => {
      try {
        const page = await client.get('threads', { query: { ...searchParams(filters), limit: PAGE }, signal: controller.signal });
        if (controller.signal.aborted || born !== epochRef.current) return;
        const items = page.items || [];
        setSearch({ key, status: 'ready', items, next: page.next_cursor || null, loadingMore: false });
        announce(items.length === 0 ? 'Sin coincidencias.' : items.length + (items.length === 1 ? ' conversación encontrada.' : ' conversaciones encontradas.') + (page.next_cursor ? ' Hay más.' : ''));
      } catch (error) {
        if (controller.signal.aborted || born !== epochRef.current || (error && error.name === 'AbortError')) return;
        // 403: fail() purga todo (SEC04) y cambia de época; sesión vencida: se muestra el aviso y la búsqueda se puede reintentar.
        fail(error);
        if (born === epochRef.current) setSearch((now) => ({ ...now, key, status: 'error', items: [], next: null, loadingMore: false }));
      }
    }, SEARCH_DEBOUNCE_MS);
    return () => { window.clearTimeout(timer); controller.abort(); if (moreController.current) moreController.current.abort(); };
  }, [searching, termKey, filters.channel, filters.state, searchTick, epoch, client, fail]);

  const searchMore = searching && search.status === 'ready' && search.next && !search.loadingMore ? async () => {
    const { key, next: cursor } = search;
    const born = epochRef.current;
    const controller = new AbortController();
    moreController.current = controller;
    setSearch((now) => (now.key === key ? { ...now, loadingMore: true } : now));
    try {
      const page = await client.get('threads', { query: { ...searchParams(filters), cursor, limit: PAGE }, signal: controller.signal });
      if (controller.signal.aborted || born !== epochRef.current) return;
      setSearch((now) => (now.key === key ? { ...now, items: appendResults(now.items, page.items || []), next: page.next_cursor || null, loadingMore: false } : now));
    } catch (error) {
      if (controller.signal.aborted || born !== epochRef.current || (error && error.name === 'AbortError')) return;
      setSearch((now) => (now.key === key ? { ...now, loadingMore: false } : now));
      if (!fail(error)) announce('No se pudieron cargar más resultados.');
    }
  } : null;

  useEffect(() => {
    if (!can('assign') || demo || locked) return undefined;
    let alive = true;
    const born = epochRef.current;
    client.get('agents').then((page) => { if (alive && born === epochRef.current) setAssignees(page.items || []); }).catch(() => {});
    return () => { alive = false; };
  }, [client, demo, locked]);

  // Abrir una conversación: hilo, historial y bolsa.
  const loadHistory = useCallback(async (threadId, signal, refresh) => {
    if (fatalRef.current === 'forbidden') return;
    const born = epochRef.current;
    // CAN05: solo la lectura más reciente se aplica (una respuesta lenta no pisa a una posterior). Con cursor se pide lo ocurrido
    // desde la última lectura; el servidor repite un solape para refrescar acuses y, si no puede unir, responde con una instantánea.
    const ticket = ++readTicket.current;
    const cursor = refresh ? syncCursors.current.get(threadId) : '';
    try {
      const page = await apiRef.current.get('threads/' + encodeURIComponent(threadId) + '/messages', { query: { limit: PAGE, sync: cursor || 'start' }, signal });
      if (born !== epochRef.current || ticket !== readTicket.current) return;
      if (typeof page.cursor === 'string') syncCursors.current.set(threadId, page.cursor);
      setHistory((now) => {
        if (now.id !== threadId) return now;
        // Sin historial listo (primera lectura o reintento tras un error) la instantánea es el historial.
        if (!refresh || now.status !== 'ready') return { ...now, status: 'ready', items: mergeMessages([], page.items || []), next: page.next_cursor || null };
        const merged = applySync(now.items, page);
        return { ...now, status: 'ready', items: merged.items, next: merged.next === undefined ? now.next : merged.next, gap: merged.gap || now.gap === true };
      });
      if (page.gap === true) announce(GAP_NOTICE);
    } catch (error) {
      if (born !== epochRef.current || ticket !== readTicket.current || (error && error.name === 'AbortError')) return;
      if (error && error.status === 404) { dropThread(threadId); return; }
      if (fail(error)) return;
      if (!refresh) setHistory((now) => (now.id === threadId ? { ...now, status: 'error' } : now));
    }
  }, [fail, dropThread]);

  // Cada visita tiene su propia identidad, incluso al volver A → B → A. La apertura,
  // el sondeo y el reintento comparten una sola lectura vigente por visita.
  useLayoutEffect(() => {
    const scope = { sale, request: null };
    activeSale.current = scope;
    return () => {
      activeSale.current = null;
      scope.request?.abort();
    };
  }, [sale]);

  const loadCart = useCallback(async () => {
    const scope = activeSale.current;
    const threadId = sale.id;
    if (!canSell || !threadId || scope?.sale !== sale || fatalRef.current === 'forbidden') return;
    scope.request?.abort();
    const request = new AbortController();
    scope.request = request;
    const born = epochRef.current;
    // Una respuesta ya recibida (o un cliente simulado) puede ignorar la cancelación; también se descarta la de una época anterior.
    const current = () => activeSale.current === scope && scope.request === request && born === epochRef.current;
    try {
      const data = await sale.api.get('threads/' + encodeURIComponent(threadId) + '/cart', { signal: request.signal });
      if (!current()) return;
      if (data?.thread_id !== threadId) {
        setCart({ id: threadId, status: 'error', data: null, changes: {}, before: null });
        return;
      }
      const facts = cartFacts(data);
      if (!baselines.current[threadId]) baselines.current[threadId] = facts;
      const changes = cartChanges(baselines.current[threadId], data);
      setCart((now) => {
        const merged = now.id === threadId ? { ...now.changes, ...changes } : changes;
        return { id: threadId, status: 'ready', data, changes: merged, before: baselines.current[threadId] };
      });
      if (Object.keys(changes).length > 0) setConfirmed(false);
    } catch (error) {
      if (!current() || error?.name === 'AbortError') return;
      // SEC01: un hilo sin bolsa responde 200 con versión 0; un 404 es un hilo inaccesible y no se trata como bolsa vacía.
      if (error && error.status === 404) { dropThread(threadId); return; }
      // Un 403 al leer la bolsa es de este hilo (no es dueña, o no hay compra): no retira el permiso de toda la vista.
      if (error && error.status === 403) { setCart({ id: threadId, status: 'forbidden', data: null, changes: {}, before: null }); return; }
      if (!fail(error)) setCart((now) => now.id === threadId ? { ...now, status: 'error' } : now);
    }
  }, [sale, canSell, fail, dropThread]);

  useEffect(() => {
    // Con el permiso retirado no se abre ni se sondea nada; al volver el acceso este efecto abre el hilo de nuevo.
    if (locked) return undefined;
    if (!id) {
      setHistory(emptyHistory());
      setCart(emptyCart());
      setGone('');
      return undefined;
    }
    const controller = new AbortController();
    const born = epochRef.current;
    setGone('');
    setHistory({ ...emptyHistory(id), status: 'loading' });
    setCart({ ...emptyCart(id), status: can('sell') ? 'loading' : 'idle' });
    setConfirmed(false);
    (async () => {
      try {
        const thread = await apiRef.current.get('threads/' + encodeURIComponent(id), { signal: controller.signal });
        if (controller.signal.aborted || born !== epochRef.current) return;
        merge([thread]);
      } catch (error) {
        if (controller.signal.aborted || born !== epochRef.current || error?.name === 'AbortError') return;
        if (error && error.status === 404) { dropThread(id); return; }
        if (fail(error)) return;
        if (!threadsRef.current[id]) { setHistory({ ...emptyHistory(id), status: 'error' }); return; }
      }
      loadHistory(id, controller.signal, false);
      loadCart();
    })();
    return () => controller.abort();
  }, [id, demo, locked, merge, fail, loadHistory, loadCart, dropThread]);

  // La lista completa ya no trae el hilo abierto (se reasignó): se cierra su vista en vez de dejar su historial a la vista.
  useEffect(() => {
    if (id && !demo && history.id === id && history.status === 'ready' && !threads[id]) dropThread(id);
  }, [threads, id, demo, history.id, history.status, dropThread]);

  // La versión o la última actividad del hilo abierto cambió (mensaje nuevo, cambio de asignación): se relee.
  const stamp = selected ? selected.version + '|' + selected.last_at : '';
  useEffect(() => {
    if (!id || !stamp || history.id !== id || history.status !== 'ready') return;
    loadHistory(id, undefined, true);
    loadCart();
  }, [stamp]);

  // La bolsa también se relee cada 10 s con la pestaña visible: un precio o un stock cambian sin tocar el hilo.
  cartRef.current = cart;
  useEffect(() => {
    if (!id || demo || !can('sell')) return undefined;
    const timer = window.setInterval(() => {
      // Sin bolsa (vacía, negada o con error) no hay nada que releer: los cambios llegan con la versión del hilo.
      if (fatalRef.current !== 'forbidden' && shouldPollCart(cartRef.current, id) && document.visibilityState !== 'hidden' && rowsRoot.current?.querySelector('.bsc-conv__detail')?.clientWidth) loadCart();
    }, 10000);
    return () => window.clearInterval(timer);
  }, [id, demo, loadCart]);

  // PERF04: los pedidos solo se piden con la columna de Venta a la vista (ancho > 0): cerrada, oculta por el ancho o sin hilo no hay solicitudes.
  const [bagShown, setBagShown] = useState(false);
  useLayoutEffect(() => {
    const pane = id ? rowsRoot.current?.querySelector('.bsc-conv__detail') : null;
    if (!pane) { setBagShown(false); return undefined; }
    const measure = () => setBagShown(pane.clientWidth > 0);
    measure();
    if (typeof window.ResizeObserver !== 'function') return undefined;
    const watcher = new window.ResizeObserver(measure);
    watcher.observe(pane);
    return () => watcher.disconnect();
  }, [id, view, closedBag, epoch]);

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
    reconnect();
  }, [online]);

  // CAN05: «reconectando» dura hasta que la lista, el historial (por cursor) y la bolsa se releyeron.
  const [recovering, setRecovering] = useState(false);
  const link = linkState(online, recovering);
  const reconnect = async () => {
    const born = epochRef.current;
    setRecovering(true);
    await Promise.allSettled([
      demo ? Promise.resolve(null) : live.refresh('inbox'),
      id ? loadHistory(id, undefined, true) : null,
      id ? loadCart() : null,
    ]);
    if (born !== epochRef.current) { setRecovering(false); return; }
    await resendUncertain(born);
    setRecovering(false);
  };
  // El envío que se cortó a medias se confirma con su misma clave (el servidor devuelve lo ya guardado o rechaza por versión: nunca duplica).
  // Solo sale si el hilo sigue en atención y es mío (CAN03) y el texto del editor es el mismo; si no, el borrador se queda como está.
  const resendUncertain = async (born) => {
    const threadId = idRef.current;
    const command = threadId ? pending.current.get(threadId + ':reply') : null;
    if (!command || !command.uncertain) return;
    // El estado se pide al servidor justo ahora: la lista en vivo solo trae la primera página y lo guardado puede ser viejo.
    let thread = null;
    try {
      thread = await apiRef.current.get('threads/' + encodeURIComponent(threadId));
    } catch (error) {
      if (born !== epochRef.current) return;
      if (error && error.status === 404) dropThread(threadId); else fail(error);
      return;
    }
    if (born !== epochRef.current || idRef.current !== threadId) return;
    merge([thread]);
    if (thread.state !== 'human' || String(thread.owner_id) !== String(userId)) {
      announce('Otra persona cambió este chat mientras no había conexión. Tu borrador se conserva sin enviarse.');
      return;
    }
    const form = rowsRoot.current ? rowsRoot.current.querySelector('.bsc-conv__form:not(.bsc-conv__form--note)') : null;
    const field = form ? form.querySelector('textarea') : null;
    if (!form || !field || field.value.trim() !== command.text || busyRef.current[threadId]) return;
    form.requestSubmit();
  };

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
        // UX02: si la fila ya no está (resuelta y plegada, filtrada, retirada), el foco no se pierde: cae en el título de la lista.
        const fallback = rowsRoot.current.querySelector('.bsc-conv__list [tabindex="-1"], .bsc-conv__list input[type="search"]');
        const target = row || fallback;
        if (target) target.focus({ preventScroll: true });
      }
    });
    return () => window.cancelAnimationFrame(frame);
  }, [view, id]);
  if (id) previous.current.lastId = id;

  // UX02: cerrar Resolver o Transferir (Escape, «Cancelar» o la confirmación) quita el panel del árbol y el foco se perdería en
  // <body>. Se recuerda que la persona lo cerró y, cuando el panel desaparece, el foco vuelve al disparador («Acciones de la
  // conversación»); si ese disparador ya no existe (el chat quedó resuelto o cambió de dueña), al título del hilo.
  useEffect(() => {
    const root = rowsRoot.current;
    if (!root) return undefined;
    let closing = false;
    const mark = () => { closing = true; };
    const onKey = (event) => { if (event.key === 'Escape' && event.target.closest && event.target.closest('.bsc-conv__panel')) mark(); };
    const onClick = (event) => { if (event.target.closest && event.target.closest('.bsc-conv__panel button')) mark(); };
    const lost = () => !document.activeElement || document.activeElement === document.body || !root.contains(document.activeElement);
    const watcher = new window.MutationObserver(() => {
      if (!closing || root.querySelector('.bsc-conv__panel')) return;
      closing = false;
      if (!lost()) return;
      const target = root.querySelector('[data-composer] .bsc-conv__trigger') || titleRef.current;
      if (target) target.focus({ preventScroll: true });
    });
    root.addEventListener('keydown', onKey, true);
    root.addEventListener('click', onClick, true);
    watcher.observe(root, { childList: true, subtree: true });
    return () => { root.removeEventListener('keydown', onKey, true); root.removeEventListener('click', onClick, true); watcher.disconnect(); };
  }, [locked, epoch, Boolean(id)]);

  const open = (threadId) => navigate(pathFor(threadId));

  // UX10: atajos de la vista. Viven en la raíz de Conversaciones (no en document), solo con modificador Alt o con Esc, y nunca
  // actúan si el foco está en un campo editable, si hay un panel o diálogo abierto o si otro control ya atendió la tecla.
  const shortcuts = useRef(null);
  useEffect(() => {
    const root = rowsRoot.current;
    if (!root) return undefined;
    const editable = (node) => Boolean(node && node.closest && (node.closest('input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="textbox"], [role="combobox"], [role="searchbox"], [role="listbox"], [role="spinbutton"]')
      || node.isContentEditable));
    const onKey = (event) => {
      const now = shortcuts.current;
      if (!now || event.defaultPrevented || event.isComposing || event.repeat || event.ctrlKey || event.metaKey || event.shiftKey) return;
      if (editable(event.target) || editable(document.activeElement)) return;
      // Un <dialog> nativo tiene rol implícito. Escape debe cerrar la confirmación sin salir del hilo.
      if (root.querySelector('dialog[open], [role="dialog"], [aria-modal="true"]')) return;
      if (event.key === 'Escape' && !event.altKey) {
        if (root.querySelector('.bsc-conv__panel, .bsc-conv__options') || now.view === 'list') return;
        event.preventDefault();
        now.back();
      } else if (event.altKey && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        const ids = Array.from(root.querySelectorAll('.bsc-conv__list .bsc-conv__row')).map((node) => node.getAttribute('data-id'));
        const at = ids.indexOf(now.id);
        const target = event.key === 'ArrowDown' ? ids[at + 1] : (at > 0 ? ids[at - 1] : (at < 0 ? ids[ids.length - 1] : undefined));
        event.preventDefault();
        if (target) now.open(target); else now.say(event.key === 'ArrowDown' ? 'No hay una conversación siguiente.' : 'No hay una conversación anterior.');
      }
    };
    root.addEventListener('keydown', onKey);
    return () => root.removeEventListener('keydown', onKey);
  }, [locked, epoch, Boolean(id)]);

  // «Siguiente pendiente»: el siguiente chat por revisar de la cola viva. Solo lo abre; tomarlo sigue siendo una acción aparte.
  const queue = (searchGroups || groups).flatMap(group => group.items.filter(item => item.state === 'waiting'));
  const queueAt = queue.findIndex((item) => item.id === id);
  const nextPending = id && !verifying ? (queueAt >= 0 ? queue[queueAt + 1] : queue[0]) || null : null;

  const markSeen = useCallback(async (threadId, sequence) => {
    if (fatalRef.current === 'forbidden') return;
    const born = epochRef.current;
    try {
      await apiRef.current.post('threads/' + encodeURIComponent(threadId) + '/read', { sequence });
      if (born !== epochRef.current) return;
      setThreads((now) => (now[threadId] ? { ...now, [threadId]: { ...now[threadId], unread: 0 } } : now));
    } catch (error) { if (born === epochRef.current) fail(error); }
  }, [fail]);

  const olderMessages = async () => {
    if (!history.next || history.loadingOlder) return;
    const threadId = id;
    const born = epochRef.current;
    setHistory((now) => ({ ...now, loadingOlder: true }));
    try {
      const page = await apiRef.current.get('threads/' + encodeURIComponent(threadId) + '/messages', { query: { before: history.next, limit: PAGE } });
      if (born !== epochRef.current) return;
      setHistory((now) => (now.id === threadId ? { ...now, loadingOlder: false, items: mergeMessages(page.items || [], now.items), next: page.next_cursor || null } : now));
    } catch (error) {
      if (born !== epochRef.current) return;
      setHistory((now) => ({ ...now, loadingOlder: false }));
      fail(error);
    }
  };

  const refreshAfter = async (threadId) => {
    const born = epochRef.current;
    try {
      const thread = await apiRef.current.get('threads/' + encodeURIComponent(threadId));
      if (born !== epochRef.current) return;
      merge([thread]);
    } catch (error) { if (born !== epochRef.current) return; fail(error); }
    if (demo) loadDemo(demo); else live.refresh('inbox');
  };

  // SEC04: al volver a la vista tras un rato fuera se consultan permisos antes de mostrar texto. Mientras tanto la lista,
  // el hilo y la bolsa se muestran sin contenido. Un 403 purga todo; un 404 retira el hilo; un 401 conserva y avisa
  // (misma decisión que MSG01); una red caída no es una negativa y deja ver lo que ya estaba.
  const verify = useCallback(async () => {
    const born = epochRef.current;
    const ticket = ++verifyRef.current;
    const target = idRef.current;
    const area = rowsRoot.current;
    const typing = Boolean(area && document.activeElement && document.activeElement.tagName === 'TEXTAREA' && area.contains(document.activeElement));
    setVerifying(true);
    setStalled(false);
    announce('Comprobando permisos…');
    const timer = window.setTimeout(() => {
      if (ticket === verifyRef.current) { setStalled(true); announce('No se pudo comprobar tu acceso.'); }
    }, VERIFY_TIMEOUT_MS);
    await Promise.allSettled([
      live.refresh('inbox'),
      target ? apiRef.current.get('threads/' + encodeURIComponent(target)).then(
        (thread) => { if (born === epochRef.current) merge([thread]); },
        (error) => {
          if (born !== epochRef.current) return;
          if (error && error.status === 404) dropThread(target); else fail(error);
        },
      ) : null,
    ]);
    window.clearTimeout(timer);
    if (ticket !== verifyRef.current) return;
    setVerifying(false);
    setStalled(false);
    announce('');
    if (typing) {
      window.requestAnimationFrame(() => {
        const box = rowsRoot.current && rowsRoot.current.querySelector('.bsc-conv__form textarea');
        if (box && !rowsRoot.current.contains(document.activeElement)) box.focus({ preventScroll: true });
      });
    }
  }, [live, merge, dropThread, fail]);

  useEffect(() => {
    if (demo) return undefined;
    const leave = () => { if (awaySince.current < 0) awaySince.current = Date.now(); };
    const back = (force) => {
      if (document.visibilityState === 'hidden' || (awaySince.current < 0 && force !== true)) return;
      const since = force === true ? 0 : awaySince.current;
      awaySince.current = -1;
      if (needsRecheck(since)) verify();
    };
    const visibility = () => { if (document.visibilityState === 'hidden') leave(); else back(); };
    const shown = (event) => { if (event.persisted) back(true); };
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('blur', leave);
    window.addEventListener('focus', back);
    window.addEventListener('pagehide', leave);
    window.addEventListener('pageshow', shown);
    return () => {
      document.removeEventListener('visibilitychange', visibility);
      window.removeEventListener('blur', leave);
      window.removeEventListener('focus', back);
      window.removeEventListener('pagehide', leave);
      window.removeEventListener('pageshow', shown);
    };
  }, [demo, verify]);

  // Una orden al servidor. Mismo texto tras una falla: misma clave de idempotencia y mismo cuerpo.
  const run = async (action, body, options = {}) => {
    const thread = threadsRef.current[id];
    if (!thread || busyRef.current[thread.id]) return { ok: false, failure: '' };
    const threadId = thread.id;
    const born = epochRef.current;
    const textKey = options.text ? threadId + ':' + options.mode : '';
    let command = null;
    if (textKey) {
      const known = pending.current.get(textKey);
      command = known && known.text === options.text ? known : { text: options.text, key: uuid(), data: { ...body, version: thread.version, text: options.text } };
      pending.current.set(textKey, command);
    }
    if (command) command.uncertain = false;
    const data = command ? command.data : { ...body, version: thread.version };
    setBusy(threadId, true);
    announce('Procesando…');
    try {
      const result = await apiRef.current.post('threads/' + encodeURIComponent(threadId) + '/' + action, data, command ? { key: command.key } : {});
      // SEC04: el permiso se retiró mientras viajaba la orden. No se pinta nada de lo que responda.
      if (born !== epochRef.current) return { ok: false, failure: '' };
      if (textKey) {
        pending.current.delete(textKey);
        const draftKey = threadId + ':' + options.mode;
        // El acuse es de lo que se envió: si la persona siguió escribiendo, lo nuevo se queda.
        if ((drafts.current.get(draftKey) || '').trim() === options.text) drafts.current.delete(draftKey);
        setDraftRev((now) => now + 1);
      }
      if (action === 'messages') {
        setHistory((now) => (now.id === threadId ? { ...now, items: mergeMessages(now.items, [result]) } : now));
      } else if (result && typeof result.state === 'string') {
        merge([result]);
      }
      const messages = { take: 'Chat tomado.', messages: 'Respuesta registrada.', notes: 'Nota guardada.', resume: 'Conversación devuelta al bot.', resolve: 'Conversación resuelta.', assign: 'Conversación transferida.' };
      announce(messages[action] || 'Listo.');
      await refreshAfter(threadId);
      if (born !== epochRef.current) return { ok: false, failure: '' };
      setBusy(threadId, false);
      return { ok: true };
    } catch (error) {
      if (born !== epochRef.current) return { ok: false, failure: '' };
      setBusy(threadId, false);
      const kind = classify(error);
      if (kind === 'forbidden' || kind === 'session') {
        if (kind === 'forbidden') wipe();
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
      // SEC03: 422 `bsc_chat_window_closed`: la ventana cerró. Se relee el hilo (trae `window`), se conserva el borrador y no se reintenta.
      if (error && error.status === 422 && error.code === 'bsc_chat_window_closed') {
        if (textKey) pending.current.delete(textKey);
        announce('La ventana de respuesta cerró. Se conserva el borrador.');
        await refreshAfter(threadId);
        return { ok: false, failure: 'La ventana de respuesta de este chat cerró; no se envió el mensaje. Tu borrador se conserva.' };
      }
      announce('Operación sin confirmar.');
      // CAN05: no se sabe si el servidor lo aplicó. Al volver la red se confirma con la misma clave antes de que nadie repita.
      if (command) command.uncertain = true;
      if (kind === 'offline' && window.navigator.onLine === false) return { ok: false, failure: 'Sin conexión. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.' };
      if (textKey) loadHistory(threadId, undefined, true);
      return { ok: false, failure: textKey ? 'No se confirmó el envío. Tu texto sigue aquí; reintenta con el mismo botón sin duplicar.' : 'No se confirmó la operación. Revisa el historial antes de reintentar.' };
    }
  };

  const startDemo = () => {
    const source = createDemoClient(userId);
    drafts.current = new Map();
    pending.current = new Map();
    setThreads({});
    setNext(null);
    setStatus('loading');
    setDemo(source);
    loadDemo(source);
  };

  if (!can('read')) return <Forbidden heading="Conversaciones" text="No tienes permiso para ver las conversaciones." />;
  if (locked) return <Forbidden heading="Conversaciones" />;

  const ownerName = (() => {
    if (!selected || selected.owner_id === undefined || selected.owner_id === null) return 'otra persona';
    const person = assignees.find((item) => String(item.user_id) === String(selected.owner_id));
    return person ? person.display_name : (selected.owner_name || 'otra asesora');
  })();
  const closeBag = () => {
    setClosedBag(id);
    if (parsed.cart) up(pathFor(id));
    else titleRef.current?.focus({ preventScroll: true });
  };
  const openBag = () => {
    setClosedBag('');
    navigate(pathFor(id, true));
    loadCart();
  };
  shortcuts.current = { view, id, open, say: announce, back: () => { if (view === 'detail') closeBag(); else up(pathFor('')); } };
  const simulation = config.mode === 'simulation';
  const hideBag = view !== 'detail' && (!id || !can('sell') || id === closedBag);

  // SEC04: mientras se comprueba el permiso al volver, nada con texto de clientas está en pantalla.
  const checking = verifying && Boolean(id);
  const maskedCart = verifying ? { ...emptyCart(id), status: can('sell') && id ? 'loading' : 'idle' } : cart;
  let thread;
  if (selected && !checking) {
    thread = (
      <Thread
        key={'thread' + epoch}
        thread={selected}
        history={history}
        titleRef={titleRef}
        canSell={can('sell')}
        onBack={() => up(pathFor(''))}
        owner={selected.state === 'human' && String(selected.owner_id) === String(userId)}
        quantity={cart.id === id ? cart.data?.lines?.reduce((sum, line) => sum + line.quantity, 0) : 0}
        onBag={openBag}
        onNext={nextPending ? () => open(nextPending.id) : null}
        onOlder={olderMessages}
        onRetry={() => { setHistory({ id: selected.id, status: 'loading', items: [], next: null, loadingOlder: false }); loadHistory(selected.id, undefined, false); }}
        onSeen={markSeen}
        media={!session.demo && selected.state === 'human' && String(selected.owner_id) === String(userId) && can('reply') ? { api: apiRef.current, canCorrect: can('notes') } : null}
      >
        {selected.callback && selected.state === 'human' && String(selected.owner_id) === String(userId) && can('reply') ? (
          <Callback key={selected.id} thread={selected} api={apiRef.current} onError={fail} />
        ) : null}
        {session.demo && selected.practice && onPractice ? (
          <div className="bsc-practice-link">
            <span>{selected.practice.summary}</span>
            <button type="button" className="bsc-conv__button" onClick={() => onPractice(selected.channel)}>Continuar práctica</button>
          </div>
        ) : <Composer
          key={selected.id}
          routineUpload={!session.demo && config.routineUpload}
          thread={selected}
          userId={userId}
          can={can}
          drafts={drafts.current}
          busy={Boolean(busyIds[selected.id])}
          draftRev={draftRev}
          online={online}
          assignees={assignees}
          ownerName={ownerName}
          notice={notices[selected.id] || ''}
          run={run}
        />}
      </Thread>
    );
  } else if (!id) {
    const waiting = status === 'ready' && !verifying ? queue[0] : null;
    thread = (
      <section className="bsc-conv__thread bsc-conv__welcome" aria-label="Conversación">
        <svg width="62" height="48" viewBox="0 0 62 48" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round" strokeLinecap="round">
          <path fill="#f7c0cd" d="M24 17h24a11 11 0 0 1 11 11v16l-8-5H27a11 11 0 0 1-11-11Z" />
          <path fill="white" d="M15 3h18a12 12 0 0 1 12 12v3a12 12 0 0 1-12 12H13L3 36V15A12 12 0 0 1 15 3Z" />
          <path d="M13 15q3-4 6 0t6 0 6 0 5 0" />
        </svg>
        <h2>{waiting ? 'Hay conversaciones en espera' : 'Selecciona una conversación'}</h2>
        {waiting ? (
          <button type="button" className="bsc-conv__button" onClick={() => open(waiting.id)}>Ver el siguiente chat</button>
        ) : <p>Elige un chat de la lista para ver el historial y responder.</p>}
      </section>
    );
  } else {
    thread = (
      <section className="bsc-conv__thread" aria-label="Conversación">
        <div className="bsc-conv__thread-head">
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={() => up(pathFor(''))}>← Volver</button>
          <h2 tabIndex="-1" ref={titleRef}>{checking ? 'Comprobando permisos…' : gone ? 'Conversación no disponible' : 'Cargando conversación…'}</h2>
        </div>
        <p className="bsc-conv__empty" role="status" data-state={checking ? 'verifying' : gone ? 'gone' : 'loading'}>
          {checking ? (stalled ? 'No se muestra nada hasta confirmar tu acceso.' : 'Se muestra el chat cuando se confirme tu acceso.') : gone ? 'Esta conversación ya no está disponible o no tienes acceso a ella.' : 'Cargando…'}
        </p>
        {gone ? <button type="button" className="bsc-conv__button bsc-conv__gone" onClick={() => navigate(pathFor(''), { replace: true })}>Volver a la lista</button> : null}
      </section>
    );
  }

  return (
    <div className="bsc-conv" data-view={view}>
      {simulation && !session.demo && !can('simulate') ? (
        <div className="bsc-conv__demo" data-demo-bar>
          {demo ? 'Simulación · Los mensajes no se envían' : 'Modo simulado · Sin conexión a canales externos'}
          {demo || id ? null : <button type="button" className="bsc-conv__button" data-demo-start onClick={startDemo}>Abrir demostración</button>}
        </div>
      ) : null}
      {verifying && stalled ? (
        <div className="bsc-conv__session" role="alert" data-state="verify-stalled">
          <p>No se pudo comprobar tu acceso. No se muestra ningún dato hasta confirmarlo.</p>
          <button type="button" className="bsc-conv__button" onClick={() => verify()}>Reintentar</button>
        </div>
      ) : null}
      {fatal === 'session' ? (
        <div className="bsc-conv__session" role="alert">
          <SessionExpired loginUrl={config.loginUrl} />
          <p>Tus borradores siguen en esta pantalla. Inicia sesión de nuevo para enviarlos.</p>
        </div>
      ) : null}
      <div className="bsc-conv__workspace" data-view={view} data-bag-hidden={hideBag || undefined} ref={rowsRoot}>
        <List
          key={'list' + epoch}
          groups={verifying ? [] : (searchGroups || groups)}
          status={verifying ? 'loading' : (searching ? 'ready' : status)}
          search={{ active: searching, status: search.status, loadingMore: search.loadingMore }}
          onSearchRetry={() => setSearchTick((now) => now + 1)}
          selectedId={id}
          onOpen={open}
          onRetry={retryList}
          onMore={searching ? searchMore : more}
          filters={filters}
          setFilters={setFilters}
          mine={inDemo ? null : mine}
          onSaveMine={inDemo ? null : saveMine}
          onForgetMine={inDemo ? null : forgetMine}
          mineOff={inDemo ? 'En la demostración no se guarda ni se lee tu filtro propio.' : ''}
        />
        {thread}
        <Cart
          key={'cart' + epoch}
          cart={maskedCart}
          changes={maskedCart.changes}
          confirmed={confirmed}
          canSell={can('sell')}
          canOrders={can('orders') && bagShown}
          hasThread={Boolean(id)}
          thread={verifying ? null : selected}
          userId={userId}
          api={api}
          history={verifying ? emptyHistory(id) : history}
          titleRef={detailRef}
          announce={announce}
          onReload={loadCart}
          onThread={(latest) => merge([latest])}
          onBack={closeBag}
          onConfirm={() => { baselines.current[id] = cartFacts(cart.data); setCart((now) => ({ ...now, changes: {}, before: baselines.current[id] })); setConfirmed(true); }}
          onRetry={loadCart}
        />
      </div>
      <div role="status" aria-live="polite" data-conv-link-region>
        {link ? <p className="bsc-conv__demo" data-conv-link={link}>{LINK_TEXT[link]}</p> : null}
        {selected && history.id === selected.id && history.gap ? <p className="bsc-conv__demo" data-conv-gap>{GAP_NOTICE}</p> : null}
      </div>
      <p className="bsc-app__sr" role="status" aria-live="polite" data-conv-status>{announcement}</p>
    </div>
  );
}

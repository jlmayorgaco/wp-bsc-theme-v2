// Datos puros de Conversaciones (APP02): agrupar, filtrar, mezclar y dar formato. Sin React ni red.
// Reglas tomadas de assets/js/inbox.js, thread.js, store.js y app.js de la bandeja PHP.
import { clearStepDrafts } from '../assistant/stepDrafts.js';

export const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Web' };
export const STATE_NAMES = { waiting: 'Por revisar', human: 'En atención', bot: 'Con el bot', resolved: 'Resuelta' };
export const GROUPS = [['waiting', 'Por revisar'], ['consult', 'Asesorías pendientes'], ['special', 'Encargos por cotizar'], ['mine', 'Mis chats'], ['team', 'Equipo'], ['bot', 'Con el bot'], ['resolved', 'Resueltas']];
export const DELIVERY = {
  pending: 'Pendiente', received: 'Recibido', in_flight: 'En proceso',
  accepted: 'Aceptado', delivered: 'Entregado', read: 'Leído',
  failed: 'Falló el envío', uncertain: 'Por confirmar · Revisa antes de reenviar',
  cancelled: 'Cancelado', internal: 'Interno', queued: 'En cola',
};

export const channelName = (value) => CHANNELS[value] || 'Otro canal';

export const normalize = (value) => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('es').trim();

export function clock(value) {
  const date = new Date(value);
  return value && !Number.isNaN(date.getTime())
    ? new Intl.DateTimeFormat('es-CO', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date)
    : '';
}

export const money = (cents) => '$' + Math.round(Number(cents || 0) / 100).toLocaleString('es-CO');

export function initials(name) {
  return String(name || '?').trim().split(/\s+/).slice(0, 2).map((part) => Array.from(part)[0] || '').join('').toLocaleUpperCase('es');
}

/** `/conversaciones`, `/conversaciones/<id>` o `/conversaciones/<id>/carrito`. */
export function parseRoute(path) {
  const parts = String(path || '').split('/').filter(Boolean);
  if (parts[0] !== 'conversaciones') return { id: '', cart: false };
  let id = '';
  try { id = parts[1] ? decodeURIComponent(parts[1]) : ''; } catch (error) { id = ''; }
  return { id, cart: parts[2] === 'carrito' };
}

export const pathFor = (id, cart = false) => '/conversaciones' + (id ? '/' + encodeURIComponent(id) + (cart ? '/carrito' : '') : '');

/** Mezcla hilos por id sin retroceder en versión. Devuelve un objeto nuevo solo si algo cambió. */
export function mergeThreads(current, items) {
  let next = current;
  for (const thread of items || []) {
    if (!thread || typeof thread.id !== 'string') continue;
    const previous = next[thread.id];
    if (!previous || thread.version >= previous.version) {
      if (next === current) next = { ...current };
      const merged = previous ? { ...previous, ...thread } : { ...thread };
      // La bandeja solo necesita saber que hay una solicitud. El teléfono no forma parte de la caché.
      if (merged.callback) {
        merged.callback = merged.state === 'human' && (!previous || previous.owner_id === merged.owner_id || thread.callback)
          ? { preference: merged.callback.preference } : null;
      }
      next[thread.id] = merged;
    }
  }
  return next;
}

/** Quita hilos por id (BOL01: el servidor ya no los muestra a esta persona). Devuelve el mismo objeto si nada cambió. */
export function dropThreads(current, ids) {
  const gone = (ids || []).filter((id) => Object.prototype.hasOwnProperty.call(current, id));
  if (gone.length === 0) return current;
  const next = { ...current };
  gone.forEach((id) => { delete next[id]; });
  return next;
}

/**
 * Una primera página completa (sin `next_cursor`) es la lista visible entera: lo que ya no viene se reasignó o dejó
 * de ser visible, y se retira. Con más páginas no se puede saber si un hilo ausente solo quedó fuera de la página.
 */
export function reconcileThreads(current, items, complete) {
  const merged = mergeThreads(current, items);
  if (!complete) return merged;
  const present = new Set((items || []).filter((thread) => thread && typeof thread.id === 'string').map((thread) => thread.id));
  return dropThreads(merged, Object.keys(merged).filter((id) => !present.has(id)));
}

// UX12: búsqueda en el servidor. Es una lectura aparte de la lista en vivo: sus resultados NUNCA pasan por
// `reconcileThreads` ni por `threads`, porque una lista filtrada no es la lista visible entera (BOL01) y retiraría hilos.
export const SEARCH_DEBOUNCE_MS = 300;
export const SEARCH_MAX = 128;
export const SEARCH_FIELDS = 'Se busca solo en el nombre del contacto, no en el texto de los mensajes.';

/** Hay búsqueda en servidor si hay texto (sin espacios sobrantes) o un canal elegido. */
export const isSearching = (filters) => Boolean(String(filters && filters.term || '').trim() || (filters && (filters.channel || filters.state)));

/** Parámetros de la consulta: texto recortado y acotado, canal y estado (solo valores conocidos). */
export function searchParams(filters) {
  const query = String(filters && filters.term || '').trim().slice(0, SEARCH_MAX);
  const channel = filters && filters.channel ? String(filters.channel) : '';
  const state = filters && Object.prototype.hasOwnProperty.call(STATE_NAMES, filters.state) ? filters.state : '';
  return { query, channel, state };
}

export const searchKey = (filters) => JSON.stringify(searchParams(filters));

export const emptySearch = () => ({ key: '', status: 'idle', items: [], next: null, loadingMore: false });

/** Defensa en profundidad: aunque el servidor responda de más, solo se muestra lo que coincide con el nombre y el canal. */
export function refineResults(items, filters) {
  const { query, channel, state } = searchParams(filters);
  const needle = normalize(query);
  return (items || []).filter((thread) => thread && typeof thread.id === 'string'
    && (!channel || thread.channel === channel)
    && (!state || thread.state === state)
    && (!needle || normalize(thread.display_name).includes(needle)));
}

/** Añade una página a los resultados sin duplicar por id y conservando el orden del servidor. */
export function appendResults(current, items) {
  const seen = new Set(current.map((thread) => thread.id));
  return current.concat((items || []).filter((thread) => thread && typeof thread.id === 'string' && !seen.has(thread.id) && seen.add(thread.id)));
}

/** Los resultados traen la lectura de cuando se buscó; si la lista viva tiene una versión igual o más nueva, manda esa. */
export function overlayResults(items, threads) {
  return items.map((thread) => {
    const live = threads[thread.id];
    return live && live.version >= thread.version ? { ...thread, ...live } : thread;
  });
}

export function dropSearchItem(search, id) {
  return search.items.some((thread) => thread.id === id) ? { ...search, items: search.items.filter((thread) => thread.id !== id) } : search;
}

/** Hay bolsa que releer cada 10 s solo si la lectura vigente es de este hilo y trae una bolsa con contenido. */
export function shouldPollCart(cart, threadId) {
  const data = cart && cart.id === threadId && (cart.status === 'ready' || cart.status === 'error') ? cart.data : null;
  return Boolean(data && data.thread_id === threadId && ((data.lines && data.lines.length > 0) || data.version > 0));
}

export function groupOf(thread, userId, canTeam) {
  if (thread.state === 'waiting' || (thread.state === 'human' && (canTeam || (userId && String(thread.owner_id) === String(userId))))) {
    if (['bsc_consult', 'bsc_consult_review'].includes(thread.reason)) return 'consult';
    if (thread.reason === 'bsc_special') return 'special';
  }
  if (thread.state === 'human') {
    if (userId && String(thread.owner_id) === String(userId)) return 'mine';
    return canTeam ? 'team' : null;
  }
  return ['waiting', 'bot', 'resolved'].includes(thread.state) ? thread.state : null;
}

export function previewOf(thread) {
  return thread.preview_visibility === 'private' || thread.preview_type === 'note' || thread.preview_internal === true ? '' : String(thread.preview || '');
}

/** Grupos visibles con búsqueda y canal. Mantiene el orden de la bandeja PHP. */
export function buildGroups(threads, { term = '', channel = '', state = '', userId = 0, canTeam = false }) {
  const needle = normalize(term);
  const buckets = new Map(GROUPS.map(([key]) => [key, []]));
  Object.values(threads).forEach((thread) => {
    const key = groupOf(thread, userId, canTeam);
    if (!key || !buckets.has(key) || (channel && channel !== thread.channel) || (state && state !== thread.state)) return;
    if (needle && !normalize(thread.display_name + ' ' + previewOf(thread)).includes(needle)) return;
    buckets.get(key).push(thread);
  });
  return GROUPS.map(([key, label]) => {
    const items = buckets.get(key);
    items.sort((a, b) => {
      const order = ['waiting', 'consult', 'special'].includes(key)
        ? String(a.waiting_since || a.last_at || '').localeCompare(String(b.waiting_since || b.last_at || ''))
        : String(b.last_at || '').localeCompare(String(a.last_at || ''));
      return order || String(a.id).localeCompare(String(b.id));
    });
    return { key, label, items };
  }).filter((group) => group.items.length > 0);
}

// CAN05: orden de los acuses. Una lectura que llega tarde (o un eco fuera de orden) nunca baja un mensaje de «entregado» a «aceptado».
const DELIVERY_RANK = { pending: 0, received: 0, in_flight: 1, accepted: 2, delivered: 3, read: 4 };

/** Elige entre el renglón conocido y el recibido para la misma secuencia, sin retroceder el estado de entrega (misma regla que el servidor). */
export function settleDelivery(current, incoming) {
  const before = DELIVERY_RANK[current.delivery];
  const after = DELIVERY_RANK[incoming.delivery];
  if (before === undefined || after === undefined) {
    if ((incoming.delivery === 'failed' || incoming.delivery === 'uncertain') && before >= 2) return current;
    if (current.delivery === 'failed' && incoming.delivery === 'uncertain') return current;
    return incoming;
  }
  return after < before ? current : incoming;
}

/** Mensajes por secuencia, sin notas (las notas van por otra ruta) y con los que no traen secuencia al final. */
export function mergeMessages(first, second) {
  const bySequence = new Map();
  const loose = [];
  for (const item of [...first, ...second]) {
    if (!item || item.kind === 'note') continue;
    if (Number.isInteger(item.sequence)) bySequence.set(item.sequence, bySequence.has(item.sequence) ? settleDelivery(bySequence.get(item.sequence), item) : item);
    else loose.push(item);
  }
  return [...bySequence.values()].sort((a, b) => a.sequence - b.sequence).concat(loose);
}

/** CAN05: texto visible cuando la recuperación no pudo unir la conversación (sin prometer historial que el registro no tiene). */
export const GAP_NOTICE = 'Faltan mensajes intermedios de esta conversación: no están en el registro de BSC y el canal no los entrega de nuevo.';

/** CAN05: estado de la conexión que ve la asesora: sin red, o con red pero sin haber confirmado aún lo último. */
export const LINK_TEXT = {
  offline: 'Sin conexión. Tu texto se conserva; si ya lo enviaste, se confirmará una sola vez al volver la red.',
  reconnecting: 'Reconectando… Se está recuperando lo que llegó mientras no había conexión.',
};
export const linkState = (online, recovering) => (!online ? 'offline' : (recovering ? 'reconnecting' : ''));

/**
 * CAN05: aplica una página de recuperación al historial en pantalla. Une por secuencia sin duplicar ni retroceder acuses; con hueco
 * (cursor vencido o demasiada distancia) sustituye lo mostrado por lo recuperado y lo indica.
 * @returns {{items:Array, next:(string|null|undefined), gap:boolean}} `next` indefinido: conservar el actual.
 */
export function applySync(items, page) {
  const incoming = (page && page.items) || [];
  if (page && page.gap === true) return { items: mergeMessages([], incoming), next: page.next_cursor || null, gap: true };
  return { items: mergeMessages(items, incoming), next: undefined, gap: false };
}

/**
 * Ventana de respuesta libre. `window_until` es opcional: sin dato no se bloquea nada (el servidor decide).
 * @returns {{open:boolean, known:boolean}}
 */
export function windowState(thread, now = Date.now()) {
  // SEC03: el servidor calcula `window {state, until, can_send, reason}`; manda sobre `window_until`.
  const info = thread && thread.window && typeof thread.window === 'object' ? thread.window : null;
  if (info && thread.channel !== 'web' && (info.state === 'open' || info.state === 'closed')) {
    return { open: info.state === 'open' && info.can_send !== false, known: true };
  }
  const until = Date.parse(thread && thread.window_until);
  if (!Number.isFinite(until) || thread.channel === 'web') return { open: true, known: false };
  return { open: until > now, known: true };
}

/** Líneas cuyo precio o disponibilidad cambió desde la última lectura (clave: producto + variación). */
export function lineKey(line) {
  const product = line.product || line;
  return String(product.product_id ?? product.label) + ':' + String(product.variation_id || '');
}

export function cartFacts(cart) {
  const map = {};
  (cart && cart.lines ? cart.lines : []).forEach((line) => {
    const product = line.product || line;
    map[lineKey(line)] = { unit: product.unit_cents, available: product.available !== false };
  });
  return map;
}

export function cartChanges(before, cart) {
  if (!before) return {};
  const changed = {};
  (cart && cart.lines ? cart.lines : []).forEach((line) => {
    const product = line.product || line;
    const old = before[lineKey(line)];
    if (!old) return;
    if (old.unit !== product.unit_cents) changed[lineKey(line)] = 'price';
    else if (old.available && product.available === false) changed[lineKey(line)] = 'stock';
  });
  return changed;
}

export const MAX_QUANTITY = 20;

/** Quién puede editar la bolsa: la titular del hilo en atención, con permiso de vender (APP06). */
export const isOwner = (thread, userId) => Boolean(thread && thread.state === 'human' && userId && String(thread.owner_id) === String(userId));

/** Motivo visible de la solo lectura, o '' si la bolsa se puede editar. */
export function lockReason(thread, userId, canSell) {
  if (thread?.practice && canSell) return 'Puedes cambiar la bolsa desde «Continuar práctica».';
  if (!canSell) return 'Tu rol no tiene permiso de vender: la bolsa es de solo lectura.';
  if (!thread) return '';
  if (thread.state === 'resolved') return 'Este chat está resuelto: la bolsa es de solo lectura.';
  if (thread.state === 'human' && !isOwner(thread, userId)) return 'Este chat lo atiende otra persona: la bolsa es de solo lectura.';
  if (thread.state !== 'human') return 'Toma el chat para editar la bolsa y preparar el enlace.';
  return '';
}

/** Línea de borrador a partir de una línea del servidor o de una oferta del catálogo. */
export function draftLine(source, quantity) {
  const product = source.product || source;
  return {
    key: lineKey(product), product_id: product.product_id, variation_id: product.variation_id || 0, variant_key: product.variant_key || '',
    label: product.label || product.name || 'Producto', sku: product.sku || '', unit_cents: product.unit_cents, available: product.available !== false,
    quantity: quantity ?? source.quantity ?? 1,
  };
}

/** Cuerpo del PUT: solo identidad y cantidad; el precio lo decide el servidor. */
export function wireLines(lines) {
  return lines.map((line) => {
    const out = { product_id: line.product_id, quantity: line.quantity };
    if (line.variation_id) out.variation_id = line.variation_id;
    else if (line.variant_key) out.variant_key = line.variant_key;
    return out;
  });
}

export const sameLines = (a, b) => JSON.stringify(wireLines(a)) === JSON.stringify(wireLines(b));

export const subtotalOf = (lines) => lines.reduce((sum, line) => sum + (Number(line.unit_cents) || 0) * line.quantity, 0);

/** Destino enmascarado: nunca se muestra completo. */
export function maskDestination(value) {
  const text = String(value || '').trim();
  if (!text) return '';
  const digits = text.replace(/\D/g, '');
  return digits.length >= 7 ? '••• ' + digits.slice(-4) : text.slice(0, 2) + '•••';
}

export function dateTime(value) {
  const date = new Date(value);
  return value && !Number.isNaN(date.getTime())
    ? new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(date)
    : '';
}

export const PAYMENT = { pending: 'Pago pendiente', paid: 'Pago acreditado', failed: 'Pago fallido', review: 'Pago en revisión', refunded: 'Pago reembolsado' };
export const ORDER_STATE = { pending: 'Pendiente de pago', processing: 'En proceso', 'on-hold': 'En espera', completed: 'Completado', cancelled: 'Cancelado', refunded: 'Reembolsado', failed: 'Fallido' };

// UX10: filtro personal. Solo canal y estado, valores conocidos (nunca el texto buscado, que puede ser un nombre de clienta).
// Vive en localStorage bajo la clave de la persona; lo que no tenga exactamente esa forma se descarta y se borra.
const MINE_KEY = 'bsc-chat:filter:';
const known = (map, value) => (typeof value === 'string' && Object.prototype.hasOwnProperty.call(map, value) ? value : '');

/** Filtros seguros: canal y estado solo con valores conocidos, texto como cadena acotada. Lo corrupto queda vacío. */
export function cleanFilters(value) {
  const source = value && typeof value === 'object' ? value : {};
  return { term: typeof source.term === 'string' ? source.term.slice(0, 128) : '', channel: known(CHANNELS, source.channel), state: known(STATE_NAMES, source.state) };
}

function storage() {
  try { return window.localStorage; } catch (error) { return null; }
}

export function clearMine(userId) {
  const store = storage();
  if (store && Number(userId) > 0) { try { store.removeItem(MINE_KEY + Number(userId)); } catch (error) { /* sin almacenamiento */ } }
}

/** @returns {{channel:string, state:string}|null} */
export function readMine(userId) {
  const store = storage();
  if (!store || !(Number(userId) > 0)) return null;
  let raw = null;
  try { raw = store.getItem(MINE_KEY + Number(userId)); } catch (error) { return null; }
  if (raw === null) return null;
  let value = null;
  try { value = JSON.parse(raw); } catch (error) { value = null; }
  const keys = value && typeof value === 'object' && !Array.isArray(value) ? Object.keys(value).sort().join(',') : '';
  const valid = keys === 'channel,state,v' && value.v === 1
    && (value.channel === '' || known(CHANNELS, value.channel)) && (value.state === '' || known(STATE_NAMES, value.state))
    && (value.channel !== '' || value.state !== '');
  if (!valid) { clearMine(userId); return null; }
  return { channel: value.channel, state: value.state };
}

export function writeMine(userId, filters) {
  const store = storage();
  const clean = cleanFilters(filters);
  if (!store || !(Number(userId) > 0) || (!clean.channel && !clean.state)) return null;
  const mine = { channel: clean.channel, state: clean.state };
  try { store.setItem(MINE_KEY + Number(userId), JSON.stringify({ v: 1, ...mine })); } catch (error) { return null; }
  return mine;
}

/** Mapa que ignora toda escritura: sesión sin identidad válida, nada se retiene. */
class NullMap extends Map {
  set() { return this; }
}

/**
 * Borradores y órdenes en curso de una persona (MSG01). Solo memoria de la pestaña: nada en sessionStorage,
 * localStorage ni servidor, y no sobreviven a recargar. Dentro, la clave es `hilo:modo`.
 * Sin una identidad válida (0, vacío, no numérica) no se retiene nada.
 */
export function createSession(userId, demo = false) {
  const id = Number(userId);
  const valid = Number.isSafeInteger(id) && id > 0;
  const filters = { term: '', channel: '', state: '' };
  // CAN05: `sync` guarda, por hilo, el cursor opaco de recuperación (solo memoria, como los borradores).
  return valid ? { userId: id, demo, drafts: new Map(), pending: new Map(), sync: new Map(), filters } : { userId: 0, drafts: new NullMap(), pending: new NullMap(), sync: new NullMap(), filters };
}

export function purgeSession(session) {
  if (!session) return;
  session.drafts.clear();
  session.pending.clear();
  if (session.sync) session.sync.clear();
  if (session.filters) Object.assign(session.filters, { term: '', channel: '', state: '' });
  // UX10: el filtro propio es de la persona, no de la sesión de la demostración: solo la sesión de la tienda lo borra.
  if (session.userId > 0 && !session.demo) clearMine(session.userId);
  // UX09: los borradores de los ajustes largos (sessionStorage) también son de la persona: la purga los borra.
  if (session.userId > 0 && !session.demo) clearStepDrafts(session.userId);
}

/** Borra lo escrito para un solo hilo (la clave es `hilo:modo`). Lo de otros hilos se queda. */
export function purgeThreadDrafts(session, threadId) {
  if (!session) return;
  if (session.sync) session.sync.delete(threadId); // CAN05: el cursor de recuperación es del hilo y de la persona
  [session.drafts, session.pending].forEach((map) => {
    [...map.keys()].filter((key) => String(key).startsWith(threadId + ':')).forEach((key) => map.delete(key));
  });
}

// SEC04: lecturas vacías que sustituyen al historial y a la bolsa cuando se pierde el acceso (misma forma que las iniciales).
export const emptyHistory = (id = '') => ({ id, status: 'idle', items: [], next: null, loadingOlder: false });
export const emptyCart = (id = '') => ({ id, status: 'idle', data: null, changes: {}, before: null });

/**
 * Una pestaña que estuvo fuera de vista un rato no muestra texto hasta consultar permisos al volver (SEC04).
 * `since` es el instante en que se fue; 0 o sin dato (regreso desde la caché de páginas) obliga a comprobar.
 */
export const RECHECK_AFTER_MS = 5000;
/** Si la comprobación de permisos no termina en este tiempo se avisa y se ofrece reintentar, sin mostrar datos. */
export const VERIFY_TIMEOUT_MS = 10000;
export const needsRecheck = (since, now = Date.now()) => !since || now - since >= RECHECK_AFTER_MS;

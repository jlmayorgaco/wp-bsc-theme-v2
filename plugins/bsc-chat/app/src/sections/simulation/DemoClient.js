// Fuente de datos de la demostración (SIM09).
//
// Las vistas de producción hablan con un cliente `{ get, post, put, del, conditional }`. En demostración reciben este, que
// tiene la misma forma pero NUNCA llama a una ruta comercial: toda petición va a `simulation/runs/<id>/...`, es decir, a la
// ejecución aislada de la persona. Lecturas: `read?path=<ruta de producción>&params=<consulta>`. Escrituras: una lista cerrada
// de comandos (`commands`); cualquier otra queda desactivada con su motivo, sin respaldo a la API real.
//
// El cliente es de una sola ejecución: `dispose()` cancela lo que estaba en vuelo y descarta toda respuesta tardía, de modo que
// al cambiar de ámbito nada de la fuente anterior llega a las vistas de la siguiente.
import { ApiError, uuid } from '../../api.js';

/** Evento de ventana con el que el selector (SIM03) pide entrar o salir: `{ action: 'enter'|'exit', scenario }`. */
export const DEMO_EVENT = 'bsc-chat:demo';

const STORAGE = 'bsc-chat-demo:';
const RUN = /^[a-z0-9_]{36}$/;

/** Ejecución recordada por esta pestaña (sessionStorage: otra pestaña o una sesión nueva no la hereda). */
export function storedDemo(userId, win = window) {
  try {
    const value = JSON.parse(win.sessionStorage.getItem(STORAGE + userId) || 'null');
    return value && RUN.test(String(value.run_id || '')) ? { run_id: value.run_id, scenario: String(value.scenario || ''), generation: Number(value.generation) || 1 } : null;
  } catch (error) {
    return null;
  }
}

export function rememberDemo(userId, demo, win = window) {
  try { win.sessionStorage.setItem(STORAGE + userId, JSON.stringify(demo)); } catch (error) { /* sin almacenamiento: la demostración no sobrevive a recargar */ }
}

export function forgetDemo(userId, win = window) {
  try { win.sessionStorage.removeItem(STORAGE + userId); } catch (error) { /* sin almacenamiento */ }
}

const NO_REAL = 'En la demostración nada se guarda en la tienda ni se envía a un proveedor.';

/**
 * Escrituras que sí tienen efecto, y solo dentro de la ejecución. `body` arma los campos del comando; `status` es el código que
 * la vista de producción espera de la operación original (p. ej. 202 «aceptado»).
 */
const COMMANDS = [
  { method: 'POST', path: /^pause$/, build: (_, body) => ({ command: 'pause', channel: body.channel, paused: body.paused === true, version: Number(body.version) || 0 }) },
  { method: 'POST', path: /^threads\/([^/]+)\/take$/, build: (m) => ({ command: 'thread_take', thread: m[1] }) },
  { method: 'POST', path: /^threads\/([^/]+)\/resolve$/, build: (m) => ({ command: 'thread_resolve', thread: m[1] }) },
  { method: 'POST', path: /^threads\/([^/]+)\/resume$/, build: (m) => ({ command: 'thread_resume', thread: m[1] }) },
  { method: 'POST', path: /^threads\/([^/]+)\/read$/, build: (m) => ({ command: 'thread_read', thread: m[1] }) },
  { method: 'POST', path: /^threads\/([^/]+)\/cart\/link$/, build: (m) => ({ command: 'payment_prepare', thread: m[1] }), status: 201 },
  { method: 'POST', path: /^threads\/([^/]+)\/cart\/share$/, build: (m) => ({ command: 'payment_prepare', thread: m[1] }), status: 202 },
  { method: 'POST', path: /^campaigns\/([^/]+)\/schedule$/, build: (m, body) => ({ command: 'campaign_schedule', campaign: m[1], version: Number(body.version) || 0 }) },
  { method: 'POST', path: /^campaigns\/([^/]+)\/cancel$/, build: (m, body) => ({ command: 'campaign_cancel', campaign: m[1], version: Number(body.version) || 0 }) },
];

/**
 * POST que solo consultan (vista previa, revisión, ensayo local): no cambian nada, así que se contestan como lecturas del mismo
 * `path` con el cuerpo (JSON corto) como parámetro `json`. La ruta lo valida y limita; no lleva archivos ni destinos.
 */
const READ_POSTS = [/^audit\/privacy\/review$/, /^settings\/[0-9]+\/simulate$/, /^playground\/turn$/];

/** Motivo visible de una operación sin comando. Va de lo específico a lo general. */
const REASONS = [
  [/^providers/, 'Las credenciales de proveedores son ficticias en la demostración: no se pueden cambiar ni generar.'],
  [/^audit\/privacy/, 'Exportar o borrar datos personales no aplica a una tienda ficticia.'],
  [/^(?:channel-setup|team)/, 'Los canales y los horarios de la demostración son de solo lectura.'],
  [/^(?:campaigns)/, 'En la demostración solo se programan o cancelan las campañas ya preparadas.'],
  [/^threads\/[^/]+\/(?:messages|notes)$/, 'En la demostración no se envían mensajes ni se guardan notas: no hay clientas reales.'],
  [/^threads\/[^/]+\/assign$/, 'En la demostración no se reasignan conversaciones.'],
  [/^threads\/[^/]+\/cart/, 'La bolsa de la demostración es de solo lectura.'],
  [/^(?:threads|products)/, 'Esta acción de la conversación no está disponible en la demostración.'],
  [/^playbook\/[a-z_]+\/preview$/, 'La vista previa de guías no está disponible en la demostración.'],
  [/^(?:knowledge|playbook|scripts|autonomy|playground|settings|automations|followups|rules|extensions)/, 'Esta sección es de solo lectura en la demostración.'],
];

function reasonFor(path) {
  const found = REASONS.find(([pattern]) => pattern.test(path));
  return found ? found[1] : NO_REAL;
}

function unavailable(path) {
  return new ApiError(422, { code: 'demo_unavailable', message: reasonFor(path) + ' ' + NO_REAL });
}

function aborted() {
  const error = new Error('Demostración cerrada.');
  error.name = 'AbortError';
  return error;
}

function clean(path) {
  return String(path || '').replace(/^\/+|\/+$/g, '');
}

function paramsOf(query) {
  const search = new URLSearchParams();
  Object.entries(query || {}).forEach(([name, value]) => {
    if (value !== undefined && value !== null && value !== '') search.set(name, String(value));
  });
  return search.toString();
}

/**
 * @param {{client:object, runId:string, onExpired?:Function}} options `client` es el cliente REST real, solo para llegar a `simulation/*`.
 */
export function createDemoClient({ client, runId, onExpired = () => {} }) {
  if (!RUN.test(runId)) throw new Error('Ejecución no válida.');
  const base = 'simulation/runs/' + runId;
  const live = new Set();
  let closed = false;
  let expired = false;

  /** Une la señal de la vista con la de la fuente: cerrar la fuente cancela todo lo pendiente. */
  function link(signal) {
    const controller = new AbortController();
    live.add(controller);
    const relay = () => controller.abort();
    if (signal) {
      if (signal.aborted) controller.abort(); else signal.addEventListener('abort', relay, { once: true });
    }
    return { signal: controller.signal, done: () => { live.delete(controller); if (signal) signal.removeEventListener('abort', relay); } };
  }

  /** Toda respuesta pasa por aquí: tras cerrar la fuente se descarta; un 404 de la ejecución es una caducidad, no un hilo ausente. */
  async function guard(call, signal) {
    if (closed) throw aborted();
    const mine = link(signal);
    try {
      const result = await call(mine.signal);
      if (closed) throw aborted();
      return result;
    } catch (error) {
      if (closed) throw aborted();
      if (error && error.status === 404) {
        if (!expired) { expired = true; onExpired(); }
        throw new ApiError(404, { code: 'demo_expired', message: 'La demostración caducó.' });
      }
      throw error;
    } finally {
      mine.done();
    }
  }

  const readPath = base + '/read';
  const readQuery = (path, query) => ({ path: clean(path), params: paramsOf(query) });

  async function version(signal) {
    const state = await client.get(base, { signal, query: { after: 100000 } });
    return Number(state.run.version);
  }

  async function command(path, method, body, options) {
    const key = clean(path);
    if (method === 'POST' && READ_POSTS.some((pattern) => pattern.test(key))) {
      const json = JSON.stringify(body || {});
      if (json.length > 1900) throw new ApiError(422, { code: 'demo_unavailable', message: 'El texto es demasiado largo para la demostración.' });
      const answer = await guard((signal) => client.get(readPath, { signal, query: { path: key, params: 'json=' + encodeURIComponent(json) } }), options.signal);
      return options.withStatus ? { status: 200, data: answer, key: options.key || '' } : answer;
    }
    const rule = COMMANDS.find((item) => item.method === method && item.path.test(key));
    if (!rule) throw unavailable(key);
    const fields = rule.build(rule.path.exec(key), body || {});
    const idem = options.key || uuid();
    const send = async (signal, expected) => client.post(base + '/commands', { event_id: idem, expected_version: expected, role: 'agent', ...fields }, { key: idem, signal, timeout: options.timeout });
    const data = await guard(async (signal) => {
      try {
        return await send(signal, await version(signal));
      } catch (error) {
        // Otra pestaña avanzó la ejecución: se relee la versión y se repite UNA vez con la misma clave (no duplica el efecto).
        if (error && error.status === 409) return send(signal, await version(signal));
        throw error;
      }
    }, options.signal);
    const result = data.result === undefined ? {} : data.result;
    return options.withStatus ? { status: rule.status || 200, data: result, key: idem } : result;
  }

  return {
    scope: 'demo:' + runId,
    runId,
    get: (path, options = {}) => guard((signal) => client.get(readPath, { signal, query: readQuery(path, options.query) }), options.signal),
    conditional: (path, options = {}) => guard((signal) => client.conditional(readPath, { etag: options.etag, signal, query: readQuery(path, options.query) }), options.signal),
    post: (path, data, options = {}) => command(path, 'POST', data, options),
    put: (path, data, options = {}) => command(path, 'PUT', data, options),
    del: (path, data, options = {}) => command(path, 'DELETE', data, options),
    /** Cierra la fuente: cancela lo pendiente y descarta lo que llegue después. */
    dispose() {
      closed = true;
      live.forEach((controller) => controller.abort());
      live.clear();
    },
  };
}

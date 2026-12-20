// Cliente REST de la aplicación de Chat BSC. Solo habla con `bsc-chat/v1`, sobre `wp.apiFetch`.
// La aplicación no decide permisos: traduce la respuesta del servidor a un estado común (ver `classify`).
import apiFetch from '@wordpress/api-fetch';

export function uuid() {
  const crypto = window.crypto;
  if (crypto.randomUUID) return crypto.randomUUID();
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

/** Error de la API. `status` 0 significa que la solicitud no llegó al servidor. */
export class ApiError extends Error {
  constructor(status, options = {}) {
    super(options.message || 'No se pudo completar la solicitud.');
    this.name = 'ApiError';
    this.status = status;
    this.code = options.code || '';
    this.retryAt = options.retryAt || 0;
    // Clave de idempotencia de la escritura que falló (nunca el cuerpo ni trazas): permite repetirla sin duplicar el efecto.
    this.key = options.key || '';
  }
}

/**
 * Estado común de una falla: `offline`, `session` (401), `forbidden` (403), `conflict` (409), `server` (5xx)
 * o `failed` para el resto. Las vistas eligen el estado de `States.jsx` con este valor.
 */
export function classify(error) {
  const status = error && typeof error.status === 'number' ? error.status : 0;
  if (status === 0) return 'offline';
  if (status === 401) return 'session';
  if (status === 403) return 'forbidden';
  if (status === 409) return 'conflict';
  return status >= 500 ? 'server' : 'failed';
}

/**
 * Qué puede hacer la persona tras una falla (CNX07). `renew` 401: la sesión caducó, se conserva lo escrito y la clave.
 * `purge` 403: el permiso se retiró, se borra lo local. `gone` 404: el hilo ya no es visible, se vuelve a la lista.
 * `refresh` 409: otra versión, se relee y se conserva lo editado. `wait` 429: se respeta `retryAt`.
 * `retry` 5xx (503 incluido) y `offline` sin respuesta: el resultado de una escritura es incierto. `rejected` el resto.
 */
export function recovery(error) {
  const status = error && typeof error.status === 'number' ? error.status : 0;
  if (status === 0) return 'offline';
  if (status === 401) return 'renew';
  if (status === 403) return 'purge';
  if (status === 404) return 'gone';
  if (status === 409) return 'refresh';
  if (status === 429) return 'wait';
  return status >= 500 ? 'retry' : 'rejected';
}

/** Marca (ms) hasta la que no conviene repetir tras un 429: `Retry-After` o, sin él, 30 s. */
export function waitUntil(error, now = Date.now()) {
  return error && error.retryAt > now ? error.retryAt : now + 30000;
}

/** Una escritura sin respuesta definitiva (corte, tiempo agotado o 5xx) pudo haberse aplicado en el servidor. */
export function isUncertain(error) {
  const kind = recovery(error);
  return kind === 'offline' || kind === 'retry';
}

/** Una falla de permiso o de sesión no se arregla repitiendo: la capa `live` deja de consultar. */
export function isFatal(error) {
  const kind = classify(error);
  return kind === 'session' || kind === 'forbidden';
}

function retryAt(response) {
  const header = response.headers.get('Retry-After');
  if (header === null) return 0;
  const seconds = Number(header);
  return Number.isFinite(seconds) ? Date.now() + Math.max(0, seconds) * 1000 : Date.parse(header) || 0;
}

/**
 * @param {{restUrl:string, nonce:string, fetcher?:Function}} options
 */
export function createClient({ restUrl, nonce, fetcher = apiFetch }) {
  const base = new URL(restUrl, window.location.href);
  if (base.origin !== window.location.origin || !['http:', 'https:'].includes(base.protocol)) {
    throw new Error('Origen no permitido.');
  }

  function endpoint(path, query) {
    if (!/^[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*$/.test(path)) throw new Error('Ruta no permitida.');
    const url = new URL(base);
    if (url.searchParams.has('rest_route')) {
      url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + path);
    } else {
      url.pathname = url.pathname.replace(/\/$/, '') + '/' + path;
    }
    Object.entries(query || {}).forEach(([name, value]) => {
      if (value !== undefined && value !== null && value !== '') url.searchParams.set(name, value);
    });
    return url.toString();
  }

  /** Devuelve la respuesta cruda (también 304) o lanza `ApiError`. Nunca lanza por un estado HTTP no exitoso sin traducirlo. */
  async function send(path, { method = 'GET', query, data, signal, key, etag, timeout = 0 } = {}) {
    const headers = { 'X-WP-Nonce': nonce };
    // Toda escritura lleva una clave de idempotencia: un reintento con la misma clave no repite el efecto.
    if (method !== 'GET') headers['Idempotency-Key'] = key || uuid();
    const used = headers['Idempotency-Key'] || '';
    if (etag) headers['If-None-Match'] = etag;
    // Con `timeout` la espera se corta y el resultado queda incierto: el servidor pudo haber aplicado la escritura.
    let timer = 0;
    let timedOut = false;
    if (timeout > 0 && typeof AbortController !== 'undefined') {
      const controller = new AbortController();
      if (signal) signal.addEventListener('abort', () => controller.abort());
      signal = controller.signal;
      timer = window.setTimeout(() => { timedOut = true; controller.abort(); }, timeout);
    }
    let response;
    try {
      response = await fetcher({ url: endpoint(path, query), method, headers, data, signal, parse: false, cache: 'no-store', credentials: 'same-origin' });
    } catch (thrown) {
      window.clearTimeout(timer);
      if (timedOut) throw new ApiError(0, { code: 'timeout', message: 'La solicitud tardó demasiado.', key: used });
      if (typeof Response !== 'undefined' && thrown instanceof Response) {
        response = thrown;
      } else if (thrown && thrown.name === 'AbortError') {
        throw thrown;
      } else {
        throw new ApiError(0, { code: 'offline', message: 'Sin conexión.', key: used });
      }
    }
    window.clearTimeout(timer);
    if (response.status === 304) return response;
    if (!response.ok) {
      // El código del servidor (p. ej. `bsc_chat_window_closed`) permite distinguir causas del mismo estado; sin cuerpo válido queda vacío.
      let code = '';
      try {
        const body = await response.clone().json();
        if (body && typeof body.code === 'string' && /^[a-z0-9_]{1,64}$/.test(body.code)) code = body.code;
      } catch (error) { /* cuerpo vacío o no JSON */ }
      throw new ApiError(response.status, { retryAt: retryAt(response), code, key: used });
    }
    response.idempotencyKey = used;
    return response;
  }

  async function json(response) {
    try {
      return await response.json();
    } catch (error) {
      throw new ApiError(502, { code: 'invalid_json', message: 'Respuesta no válida.' });
    }
  }

  return {
    /** Lectura simple. */
    async get(path, options = {}) {
      return json(await send(path, options));
    },
    /** Escritura con clave de idempotencia (la que se pasa en `key` o una nueva). */
    // Con `withStatus` devuelve `{ status, data, key }`: un 202 es «aceptado en cola», no «entregado».
    async post(path, data, options = {}) {
      const response = await send(path, { ...options, method: 'POST', data });
      const body = await json(response);
      return options.withStatus ? { status: response.status, data: body, key: response.idempotencyKey || '' } : body;
    },
    /** Reemplazo completo (PUT) con clave de idempotencia. */
    async put(path, data, options = {}) {
      return json(await send(path, { ...options, method: 'PUT', data }));
    },
    /** Borrado (DELETE) con clave de idempotencia y cuerpo (la versión que se borra). */
    async del(path, data, options = {}) {
      return json(await send(path, { ...options, method: 'DELETE', data }));
    },
    /** Lectura condicional para la capa `live`: `{ notModified }` o `{ data, etag }`. */
    async conditional(path, { etag, signal, query } = {}) {
      const response = await send(path, { etag, signal, query });
      if (response.status === 304) return { notModified: true, etag };
      return { notModified: false, data: await json(response), etag: response.headers.get('ETag') || '' };
    },
  };
}

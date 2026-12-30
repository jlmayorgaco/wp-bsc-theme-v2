// UX09 · Borradores locales de los ajustes largos (Privacidad, Conocimiento, Guías de venta y Constructor de campañas).
//
// Guardan lo escrito en `sessionStorage` de esta pestaña para que sobreviva a recargar y a pasar por otra sección. Reglas:
// - La clave lleva el número de la persona: otra persona en el mismo navegador no ve ni hereda nada.
// - Vencen a las 12 horas y se descartan si su forma no es la esperada.
// - `purgeSession` (store.js) llama a `clearStepDrafts`: un 403, un cambio de persona o cerrar la sesión los borra.
// - Nunca se guardan correos de clientas ni textos de conversaciones: solo lo que la persona del equipo redacta en el ajuste.
// Este módulo no importa nada para poder usarse desde store.js sin ciclos.
const PREFIX = 'bsc-chat:step-draft:';
const TTL_MS = 12 * 60 * 60 * 1000;
const VERSION = 1;

function storage() {
  try { return window.sessionStorage || null; } catch (error) { return null; }
}
const valid = (userId) => Number.isSafeInteger(Number(userId)) && Number(userId) > 0;
const keyOf = (userId, scope) => PREFIX + Number(userId) + ':' + scope;

/** Quien abre un borrador con otra identidad no hereda ni deja a la vista los de la persona anterior: se borran. */
function dropForeign(store, userId) {
  const mine = PREFIX + Number(userId) + ':';
  try {
    const doomed = [];
    for (let index = 0; index < store.length; index += 1) {
      const key = store.key(index);
      if (key && key.startsWith(PREFIX) && !key.startsWith(mine)) doomed.push(key);
    }
    doomed.forEach((key) => store.removeItem(key));
  } catch (error) { /* sin almacenamiento */ }
}

export function readStepDraft(userId, scope, now = Date.now()) {
  const store = storage();
  if (!store || !valid(userId)) return null;
  dropForeign(store, userId);
  const key = keyOf(userId, scope);
  let raw = null;
  try { raw = store.getItem(key); } catch (error) { return null; }
  if (raw === null) return null;
  let value = null;
  try { value = JSON.parse(raw); } catch (error) { value = null; }
  const good = value && typeof value === 'object' && value.v === VERSION && Number.isFinite(value.at) && now - value.at < TTL_MS && value.data && typeof value.data === 'object';
  if (!good) { try { store.removeItem(key); } catch (error) { /* sin almacenamiento */ } return null; }
  return value.data;
}

export function writeStepDraft(userId, scope, data) {
  const store = storage();
  if (!store || !valid(userId)) return false;
  dropForeign(store, userId);
  try { store.setItem(keyOf(userId, scope), JSON.stringify({ v: VERSION, at: Date.now(), data })); } catch (error) { return false; }
  return true;
}

export function clearStepDraft(userId, scope) {
  const store = storage();
  if (!store || !valid(userId)) return;
  try { store.removeItem(keyOf(userId, scope)); } catch (error) { /* sin almacenamiento */ }
}

/** Borradores de una persona cuyo alcance empieza por `prefix`: `[{ scope, data }]`. */
export function listStepDrafts(userId, prefix = '') {
  const store = storage();
  if (!store || !valid(userId)) return [];
  dropForeign(store, userId);
  const head = keyOf(userId, '');
  const found = [];
  try {
    for (let index = 0; index < store.length; index += 1) {
      const key = store.key(index);
      if (key && key.startsWith(head + prefix)) found.push(key.slice(head.length));
    }
  } catch (error) { return []; }
  return found.map((scope) => ({ scope, data: readStepDraft(userId, scope) })).filter((item) => item.data !== null);
}

/** Borra todos los borradores de una persona (la purga de SEC04). */
export function clearStepDrafts(userId) {
  const store = storage();
  if (!store || !valid(userId)) return;
  const head = keyOf(userId, '');
  try {
    const doomed = [];
    for (let index = 0; index < store.length; index += 1) {
      const key = store.key(index);
      if (key && key.startsWith(head)) doomed.push(key);
    }
    doomed.forEach((key) => store.removeItem(key));
  } catch (error) { /* sin almacenamiento */ }
}

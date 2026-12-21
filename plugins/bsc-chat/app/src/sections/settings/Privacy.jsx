// Ajustes · Auditoría y privacidad (ADM13), migrado con paridad desde views/privacy.php y assets/js/privacy.js.
//
// El registro es de solo lectura. Exportar y borrar los datos de una clienta usan los casos de uso de OPS02 y exigen
// `bsc_chat_privacy`; el servidor lo vuelve a exigir en cada ruta. El correo de la clienta vive solo en memoria mientras
// la pantalla está abierta: no se guarda en almacenamiento del navegador ni en la dirección. El borrado pide la frase
// exacta «BORRAR correo» y reutiliza la misma clave de idempotencia mientras la solicitud sea la misma.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';
import { FatalState, Heading, Modal, Notice, fatalKind } from '../assistant/common.jsx';
import { clock, whenYear } from './format.js';
import { StepProgress } from '../assistant/steps.jsx';
import { clearStepDraft, readStepDraft, writeStepDraft } from '../assistant/stepDrafts.js';

const ENTITIES = {
  thread: 'Conversación', message: 'Mensaje', note: 'Nota', cart: 'Bolsa', delivery: 'Envío', privacy: 'Privacidad',
  customer_chat: 'Ficha de clienta', order: 'Pedido', channel: 'Canal', config: 'Configuración',
};
const ACTIONS = {
  'review.requested': 'Revisó los datos de una clienta',
  'export.requested': 'Pidió exportar los datos de una clienta',
  'export.ready': 'Exportación preparada',
  'export.downloaded': 'Descargó la exportación',
  'erase.requested': 'Pidió borrar los datos de una clienta',
  'erase.conflict': 'Borrado rechazado: los datos habían cambiado',
  'erase.failed': 'El borrado falló',
  'erase.done': 'Borró los datos de una clienta',
};
const FILTER_ENTITIES = [
  ['', 'Todo'], ['config', 'Configuración'], ['channel', 'Canales'], ['privacy', 'Privacidad'], ['customer_chat', 'Ficha de clienta'],
  ['thread', 'Conversaciones'], ['message', 'Mensajes'], ['note', 'Notas'], ['cart', 'Bolsa'], ['order', 'Pedidos'], ['delivery', 'Envíos'],
];
const PAGE = 50;
const CONFIRM_WORD = 'BORRAR';
const BLANK = { actor: '', entity: '', action: '', from: '', to: '' };
// UX09: solo los filtros del registro se recuerdan en la pestaña. El correo de la clienta nunca: es un dato personal.
const DRAFT = 'privacy:filters';
const STEPS = ['Escribir el correo', 'Revisar los datos', 'Exportar o borrar'];
function restoreFilters(userId) {
  const saved = readStepDraft(userId, DRAFT);
  if (!saved || !saved.form || typeof saved.form !== 'object') return null;
  const form = {};
  for (const key of Object.keys(BLANK)) {
    if (typeof saved.form[key] !== 'string' || saved.form[key].length > 64) return null;
    form[key] = saved.form[key];
  }
  return JSON.stringify(form) === JSON.stringify(BLANK) ? null : form;
}

// Colombia no cambia de hora: un día local empieza a las 05:00 UTC.
function dayStart(value, plusDays) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
  const date = new Date(value + 'T00:00:00-05:00');
  if (Number.isNaN(date.getTime())) return null;
  date.setUTCDate(date.getUTCDate() + plusDays);
  return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
}
function entityLabel(code) {
  const base = String(code).split('.')[0];
  return (ENTITIES[base] || code) + (String(code).includes('.') ? ' · ' + String(code).split('.').slice(1).join('.') : '');
}
function actorLabel(actor) {
  if (!actor || actor.id === null || actor.id === undefined) return 'Sistema';
  return actor.name || 'Persona ' + actor.id;
}
function readFilters(form) {
  const value = (name) => form[name].trim();
  const query = {};
  const actor = value('actor');
  if (actor !== '') {
    if (!/^[1-9]\d{0,9}$/.test(actor)) return { error: 'El número de persona debe ser un entero positivo.' };
    query.actor = actor;
  }
  if (value('entity')) query.entity = value('entity');
  const action = value('action').toLowerCase();
  if (action !== '') {
    if (!/^[a-z0-9_.-]{1,64}$/.test(action)) return { error: 'La acción solo admite letras minúsculas, números, punto, guion y guion bajo.' };
    query.action = action;
  }
  const from = value('from');
  const to = value('to');
  if (from) { const f = dayStart(from, 0); if (!f) return { error: 'La fecha «Desde» no es válida.' }; query.from = f; }
  if (to) { const t = dayStart(to, 1); if (!t) return { error: 'La fecha «Hasta» no es válida.' }; query.to = t; }
  if (query.from && query.to && query.from >= query.to) return { error: 'La fecha «Desde» debe ser anterior a «Hasta».' };
  return { query };
}
const validLog = (data) => data && Array.isArray(data.items)
  && data.items.every((i) => i && Number.isInteger(i.id) && typeof i.at === 'string' && typeof i.entity === 'string' && i.actor && typeof i.actor === 'object')
  && (data.next_cursor === null || typeof data.next_cursor === 'string');

export function Privacy({ config, client }) {
  const canPrivacy = Array.isArray(config.capabilities) && config.capabilities.includes('bsc_chat_privacy');
  const [fatal, setFatal] = useState(null);
  const [notice, setNotice] = useState('');
  // Registro.
  const [items, setItems] = useState([]);
  const [more, setMore] = useState(false);
  const [loaded, setLoaded] = useState(false);
  const [firstFailed, setFirstFailed] = useState(false);
  const [listBusy, setListBusy] = useState(false);
  const [status, setStatus] = useState('');
  const [restored] = useState(() => restoreFilters(config.userId));
  const [form, setForm] = useState(restored || BLANK);
  const [filterNote, setFilterNote] = useState('');
  // Privacidad.
  const [privacyOn, setPrivacyOn] = useState(canPrivacy);
  const [email, setEmail] = useState('');
  const [review, setReview] = useState(null);
  const [exportInfo, setExportInfo] = useState(null);
  const [reviewStatus, setReviewStatus] = useState('');
  const [privBusy, setPrivBusy] = useState(false);
  const [erase, setErase] = useState(null);

  const fatalRef = useRef(null);
  const listBusyRef = useRef(false);
  const itemsRef = useRef([]);
  const loadedRef = useRef(false);
  const activeRef = useRef({});
  const cursorRef = useRef(null);
  const listNoticeRef = useRef(false);
  const controller = useRef(null);
  const privBusyRef = useRef(false);
  const privacyOnRef = useRef(privacyOn);
  privacyOnRef.current = privacyOn;
  const reviewRef = useRef(null);
  reviewRef.current = review;
  const exportRef = useRef(null);
  exportRef.current = exportInfo;
  const key = useRef({ value: null, signature: '' });
  const emailInput = useRef(null);
  const alive = useRef(true);

  function lock(kind, text) {
    fatalRef.current = kind;
    if (kind === 'forbidden') clearStepDraft(config.userId, DRAFT);
    if (controller.current) controller.current.abort();
    setFatal({ kind, text });
  }
  // Un 403 en una acción de privacidad quita solo esa parte: el registro sigue siendo legible.
  function dropPrivacy(text) {
    setErase(null);
    setPrivacyOn(false);
    setReview(null);
    setExportInfo(null);
    setNotice(text || 'Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
    setReviewStatus('');
    setStatus('');
  }

  // ---- Registro ------------------------------------------------------------------------------------------------
  async function load({ append = false } = {}) {
    if (fatalRef.current || listBusyRef.current) return;
    listBusyRef.current = true;
    setListBusy(true);
    if (controller.current) controller.current.abort();
    const mine = new AbortController();
    controller.current = mine;
    if (listNoticeRef.current) { setNotice(''); listNoticeRef.current = false; }
    setFirstFailed(false);
    if (loadedRef.current || append) setStatus(append ? 'Cargando más registros…' : 'Buscando…');
    const query = { ...activeRef.current, limit: PAGE };
    if (append && cursorRef.current) query.cursor = cursorRef.current;
    try {
      const data = await client.get('audit', { query, signal: mine.signal });
      if (!alive.current) return;
      if (!validLog(data)) throw new Error('Respuesta no válida.');
      const list = append ? itemsRef.current.concat(data.items) : data.items;
      itemsRef.current = list;
      setItems(list);
      cursorRef.current = data.next_cursor;
      loadedRef.current = true;
      setLoaded(true);
      setMore(data.next_cursor !== null);
      const total = list.length;
      setStatus(total === 0 ? 'No hay registros con estos filtros.' : total + (total === 1 ? ' registro mostrado.' : ' registros mostrados.') + (data.next_cursor ? ' Hay más antiguos.' : ''));
      // Sin la capacidad de privacidad, el bloque de exportar y borrar no se ofrece aunque la persona lo tuviera.
      if (data.privacy === false && privacyOnRef.current) dropPrivacy('Tu permiso de privacidad fue retirado. Ya no puedes exportar ni borrar datos.');
    } catch (error) {
      if (!alive.current || (error && error.name === 'AbortError')) return;
      const kind = fatalKind(error);
      if (kind === 'session') { lock('session', ''); return; }
      if (kind === 'forbidden') { lock('forbidden', 'Tu permiso para ver la auditoría fue retirado.'); return; }
      if (loadedRef.current) {
        setStatus('');
        setNotice('No se pudo actualizar el registro. Lo que ves es la última lectura. Intenta de nuevo en un momento.');
        listNoticeRef.current = true;
      } else {
        setFirstFailed(true);
      }
    } finally {
      listBusyRef.current = false;
      if (alive.current) setListBusy(false);
    }
  }
  useEffect(() => {
    alive.current = true;
    if (restored) {
      const parsed = readFilters(restored);
      if (parsed.error) setFilterNote(parsed.error);
      else activeRef.current = parsed.query;
      setStatus('Recuperamos los filtros que tenías en esta pestaña.');
    }
    load();
    return () => { alive.current = false; if (controller.current) controller.current.abort(); };
  }, []);

  // Los filtros escritos quedan en el borrador de la pestaña; vacíos, se quita.
  useEffect(() => {
    if (fatal) return;
    if (JSON.stringify(form) === JSON.stringify(BLANK)) clearStepDraft(config.userId, DRAFT);
    else writeStepDraft(config.userId, DRAFT, { form });
  }, [form, fatal]);

  function search(event) {
    event.preventDefault();
    const parsed = readFilters(form);
    if (parsed.error) { setFilterNote(parsed.error); return; }
    setFilterNote('');
    activeRef.current = parsed.query;
    cursorRef.current = null;
    load();
  }
  function clear() {
    setForm(BLANK);
    setFilterNote('');
    activeRef.current = {};
    cursorRef.current = null;
    load();
  }

  // ---- Privacidad ----------------------------------------------------------------------------------------------
  function resetReview(keepStatus) {
    setReview(null);
    setExportInfo(null);
    key.current = { value: null, signature: '' };
    if (!keepStatus) setReviewStatus('');
  }
  function privacyError(error, fallback) {
    if (error.status === 401) { lock('session', ''); return; }
    if (error.status === 403) { dropPrivacy(); return; }
    if (error.status === 400) { setNotice('La solicitud no es válida. Revisa el correo y vuelve a intentar.'); return; }
    if (error.status === 422) { setNotice('La clienta tiene demasiados datos para exportarlos desde aquí. Usa la herramienta de privacidad de WordPress. Borrarla sí es posible desde esta pantalla.'); return; }
    if (error.status === 503) { setNotice('El registro de auditoría no está disponible ahora. No se hizo ningún cambio. Intenta de nuevo en unos minutos.'); return; }
    setNotice(fallback);
  }
  function holdPriv(on) {
    privBusyRef.current = on;
    setPrivBusy(on);
  }

  async function runReview(event) {
    event.preventDefault();
    if (privBusyRef.current || fatalRef.current) return;
    const value = email.trim();
    const field = emailInput.current;
    if (value === '' || (field && !field.checkValidity())) {
      setReviewStatus('Escribe un correo válido.');
      if (field) field.focus();
      return;
    }
    holdPriv(true);
    setNotice('');
    resetReview(true);
    setReviewStatus('Revisando…');
    try {
      const data = await client.post('audit/privacy/review', { email: value });
      if (!data || typeof data.found !== 'boolean' || !Array.isArray(data.counts) || typeof data.version !== 'string') throw new Error('Respuesta no válida.');
      if (!data.found) {
        setReviewStatus('No hay datos de esta clienta en el chat.');
      } else {
        setReview({ email: value, version: data.version, total: data.total, counts: data.counts });
        setReviewStatus('Se encontraron ' + data.total + (data.total === 1 ? ' elemento.' : ' elementos.') + (data.truncated === true ? ' Es una clienta con muchos datos: esta revisión cubre solo una parte. El borrado igual los alcanza por tandas; si queda algo, te pedirá revisar de nuevo.' : ''));
      }
      load();
    } catch (error) {
      setReviewStatus('');
      privacyError(error, 'No se pudo revisar. No se hizo ningún cambio. Intenta de nuevo.');
    } finally {
      holdPriv(false);
    }
  }

  async function prepareExport() {
    const current = reviewRef.current;
    if (privBusyRef.current || fatalRef.current || !current) return;
    holdPriv(true);
    setNotice('');
    setReviewStatus('Preparando la exportación…');
    try {
      const data = await client.post('audit/privacy/export', { email: current.email });
      if (!data || !/^[a-f0-9]{32}$/.test(String(data.export_id)) || typeof data.expires_at !== 'string') throw new Error('Respuesta no válida.');
      setExportInfo({ id: data.export_id, expires: data.expires_at, rows: data.rows });
      setReviewStatus('Exportación preparada.');
      window.setTimeout(() => { const button = document.querySelector('#bsc-chat-app [data-download]'); if (button) button.focus(); }, 0);
      load();
    } catch (error) {
      setReviewStatus('');
      privacyError(error, 'No se pudo preparar la exportación. Intenta de nuevo.');
    } finally {
      holdPriv(false);
    }
  }

  async function download() {
    const info = exportRef.current;
    if (privBusyRef.current || fatalRef.current || !info) return;
    holdPriv(true);
    setNotice('');
    try {
      const data = await client.post('audit/privacy/exports/' + info.id + '/download', { format: 'json' });
      if (!data || !Array.isArray(data.rows)) throw new Error('Respuesta no válida.');
      const blob = new Blob([JSON.stringify({ generado: new Date().toISOString(), filas: data.rows }, null, 2)], { type: 'application/json' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'exportacion-chat-bsc.json';
      link.hidden = true;
      document.body.append(link);
      link.click();
      link.remove();
      window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
      setExportInfo(null);
      setReviewStatus('Archivo descargado. La copia temporal ya se borró del servidor.');
      load();
    } catch (error) {
      if (error.status === 410 || error.status === 404) {
        setExportInfo(null);
        setReviewStatus('');
        setNotice('La exportación venció o ya se descargó. Prepárala de nuevo.');
        window.setTimeout(() => { const button = document.querySelector('#bsc-chat-app [data-export]'); if (button) button.focus(); }, 0);
      } else {
        privacyError(error, 'No se pudo descargar. La exportación sigue disponible hasta que venza. Intenta de nuevo.');
      }
    } finally {
      holdPriv(false);
    }
  }

  // ---- Borrado con doble confirmación --------------------------------------------------------------------------
  const phrase = review ? CONFIRM_WORD + ' ' + review.email : '';
  const typed = erase ? erase.text.trim() : '';
  const matches = erase !== null && review !== null && typed.startsWith(CONFIRM_WORD + ' ') && typed.toLowerCase() === phrase.toLowerCase();

  function closeErase() {
    setErase(null);
    // El diálogo devuelve el foco al botón que lo abrió; si ese botón ya no existe, va al correo.
    window.setTimeout(() => {
      const active = document.activeElement;
      if (!active || active === document.body) { if (emailInput.current) emailInput.current.focus(); }
    }, 0);
  }
  async function runErase(event) {
    event.preventDefault();
    const current = reviewRef.current;
    if (privBusyRef.current || fatalRef.current || !current || !matches) return;
    // Una sola clave por intento: un reintento tras un fallo de red repite la misma solicitud, no otra.
    const signature = current.email + '|' + current.version;
    if (key.current.value === null || key.current.signature !== signature) key.current = { value: uuid(), signature };
    holdPriv(true);
    setErase((now) => (now ? { ...now, note: 'Borrando…' } : now));
    try {
      const data = await client.post('audit/privacy/erase', { email: current.email, confirmation: typed, version: current.version }, { key: key.current.value });
      if (!data || (data.state !== 'done' && data.state !== 'partial')) throw new Error('Respuesta no válida.');
      key.current = { value: null, signature: '' };
      const removed = Number.isInteger(data.removed) ? data.removed : 0;
      const erased = current.email;
      closeErase();
      resetReview();
      if (data.state === 'partial') {
        // Quedan datos: nunca se anuncia «borrado». Se vuelve a revisar y se confirma con una clave nueva.
        setEmail(erased);
        setReviewStatus('');
        setNotice('Borrado parcial: se quitaron ' + removed + (removed === 1 ? ' identidad' : ' identidades') + ' y aún quedan datos de esta clienta. Revisa de nuevo y confirma otra vez para continuar.');
        window.setTimeout(() => { const button = document.querySelector('#bsc-chat-app [data-review-go]'); if (button) button.focus(); }, 0);
        load();
        return;
      }
      setEmail('');
      setReviewStatus((data.replayed ? 'Esta solicitud ya se había completado. ' : 'Datos borrados (' + removed + (removed === 1 ? ' identidad). ' : ' identidades). ')) + (data.note || 'Se conservan bajas y referencias contables.'));
      window.setTimeout(() => { if (emailInput.current) emailInput.current.focus(); }, 0);
      load();
    } catch (error) {
      if (error.status === 401) { lock('session', ''); return; }
      if (error.status === 403) { dropPrivacy(); return; }
      if (error.status === 409) {
        // Los datos cambiaron o la solicitud anterior quedó a medias: hay que revisar de nuevo y usar otra clave.
        key.current = { value: null, signature: '' };
        closeErase();
        resetReview();
        setNotice('Los datos de la clienta cambiaron o la solicitud quedó a medias. No se borró nada nuevo. Vuelve a revisar y confirma otra vez.');
        load();
      } else if (error.status === 400) {
        setErase((now) => (now ? { ...now, note: 'La confirmación no es válida. Revisa el texto y vuelve a intentar.' } : now));
      } else if (error.status === 503) {
        // El registro no pudo comprobar la solicitud: no se borró nada y la misma clave sirve para reintentar.
        setErase((now) => (now ? { ...now, note: 'El registro de auditoría no está disponible ahora. No se borró nada. Intenta de nuevo en unos minutos.' } : now));
      } else {
        // Un 500 o una red caída: la solicitud pudo quedar a medias y la misma clave ya no sirve. Se revisa de nuevo con otra.
        key.current = { value: null, signature: '' };
        closeErase();
        resetReview();
        setNotice('El borrado pudo quedar a medias. Revisa de nuevo los datos de la clienta y confirma otra vez con una solicitud nueva.');
        load();
      }
    } finally {
      holdPriv(false);
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-set" data-view="settings-privacy">
        <FatalState kind={fatal.kind} heading="Auditoría y privacidad" config={config} forbidden={fatal.text} />
      </div>
    );
  }
  const setField = (name) => (event) => setForm((now) => ({ ...now, [name]: event.target.value }));
  const empty = loaded && items.length === 0;
  return (
    <div className="bsc-app__view bsc-set bsc-set--privacy" data-view="settings-privacy" aria-busy={listBusy ? 'true' : undefined}>
      <Heading>Auditoría y privacidad</Heading>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {notice ? (
        <Notice data-notice actions={<button type="button" className="bsc-app__button" data-notice-close onClick={() => { setNotice(''); listNoticeRef.current = false; }}>Cerrar aviso</button>}>
          <p data-notice-text>{notice}</p>
        </Notice>
      ) : null}

      <section className="bsc-set__block" aria-labelledby="bsc-privacy-log">
        <h2 id="bsc-privacy-log">Registro de cambios y accesos</h2>
        <p className="bsc-set__hint">Solo lectura. Dice quién hizo qué y cuándo. No muestra mensajes, valores de ajustes ni datos de clientas. Las horas son de Colombia.</p>
        <form className="bsc-set__filters" data-filters aria-label="Filtros del registro" noValidate onSubmit={search}>
          <label>Persona (número)
            <input type="text" inputMode="numeric" name="actor" maxLength={10} autoComplete="off" data-filter="actor" value={form.actor} onChange={setField('actor')} />
          </label>
          <label>Qué cambió
            <select name="entity" data-filter="entity" value={form.entity} onChange={setField('entity')}>
              {FILTER_ENTITIES.map(([value, label]) => <option value={value} key={value}>{label}</option>)}
            </select>
          </label>
          <label>Acción
            <input type="text" name="action" maxLength={64} autoComplete="off" spellCheck={false} placeholder="por ejemplo, published" data-filter="action" value={form.action} onChange={setField('action')} />
          </label>
          <label>Desde
            <input type="date" name="from" data-filter="from" value={form.from} onChange={setField('from')} />
          </label>
          <label>Hasta
            <input type="date" name="to" data-filter="to" value={form.to} onChange={setField('to')} />
          </label>
          <div className="bsc-set__actions bsc-set__filter-actions">
            <button type="button" className="bsc-app__button" data-clear onClick={clear}>Limpiar</button>
            <button type="submit" className="bsc-app__button bsc-app__button--solid" data-search>Buscar</button>
          </div>
        </form>
        <p className="bsc-set__filter-note" data-filter-note role="status" aria-live="polite">{filterNote}</p>
        {!loaded ? (
          <div className="bsc-set__load" data-load role="status" aria-live="polite">
            <span data-load-text>{firstFailed ? 'No se pudo leer el registro.' : 'Cargando el registro…'}</span>
            {firstFailed ? <button type="button" className="bsc-app__button" data-load-retry onClick={() => load()}>Reintentar</button> : null}
          </div>
        ) : (
          <div data-main>
            {empty ? <p className="bsc-set__empty" data-empty>No hay registros con estos filtros.</p> : null}
            {!empty ? (
              <div className="bsc-set__scroll" data-table-wrap>
                <table className="bsc-set__table" data-log>
                  <caption>Registro de cambios y accesos, del más nuevo al más viejo</caption>
                  <thead>
                    <tr>
                      <th scope="col">Cuándo</th>
                      <th scope="col">Quién</th>
                      <th scope="col">Qué hizo</th>
                      <th scope="col">Dónde</th>
                      <th scope="col">Referencia</th>
                    </tr>
                  </thead>
                  <tbody data-rows>
                    {items.map((item) => (
                      <tr data-change={String(item.id)} key={item.id}>
                        <td data-label="Cuándo">{whenYear(item.at)}</td>
                        <td data-label="Quién">{actorLabel(item.actor)}</td>
                        <td data-label="Qué hizo">
                          <span>{ACTIONS[item.action] || (item.action === '' ? 'Cambio registrado' : item.action)}</span>
                          {ACTIONS[item.action] && item.action ? <small className="bsc-set__code">{item.action}</small> : null}
                        </td>
                        <td data-label="Dónde">{entityLabel(item.entity)}</td>
                        <td data-label="Referencia"><code>{item.ref || '—'}</code></td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            ) : null}
            <div className="bsc-set__actions bsc-set__more">
              {more ? <button type="button" className="bsc-app__button" data-more disabled={listBusy} onClick={() => load({ append: true })}>Ver más antiguos</button> : null}
            </div>
          </div>
        )}
      </section>

      {privacyOn ? (
        <section className="bsc-set__block" aria-labelledby="bsc-privacy-tools" data-privacy-block>
          <h2 id="bsc-privacy-tools">Datos de una clienta</h2>
          <p className="bsc-set__hint">Primero revisa qué hay: la revisión cuenta los datos sin mostrarlos. Exportar y borrar quedan en el registro. La exportación se descarga una sola vez, vence a los 15 minutos y nunca se envía por los canales del chat.</p>
          <StepProgress steps={STEPS} current={review ? 2 : (privBusy && !exportInfo && reviewStatus === 'Revisando…' ? 1 : 0)} />
          <form className="bsc-set__review" data-review noValidate onSubmit={runReview}>
            <label>Correo de la clienta
              <input
                ref={emailInput}
                type="email"
                name="email"
                maxLength={254}
                autoComplete="off"
                spellCheck={false}
                required
                data-email=""
                aria-describedby="bsc-privacy-email-help"
                value={email}
                onChange={(event) => {
                  const next = event.target.value;
                  setEmail(next);
                  if (review && next.trim() !== review.email) { resetReview(); setReviewStatus('Cambiaste el correo. Revisa los datos de nuevo.'); }
                }}
              />
            </label>
            <button type="submit" className="bsc-app__button bsc-app__button--solid" data-review-go="" disabled={privBusy}>Revisar datos</button>
          </form>
          <p className="bsc-set__hint" id="bsc-privacy-email-help">Escribe el correo con el que compró o escribió. La revisión no muestra mensajes. El correo no se guarda en el navegador: si recargas, se escribe de nuevo.</p>
          <p className="bsc-set__result" data-review-status role="status" aria-live="polite">{reviewStatus}</p>
          {review ? (
            <div data-found>
              <h3>Qué hay guardado</h3>
              <ul className="bsc-set__counts" data-counts aria-label="Datos encontrados">
                {review.counts.map((item, index) => <li key={index}>{item.label + ': ' + item.count}</li>)}
              </ul>
              <div className="bsc-set__actions bsc-set__tool-actions">
                <button type="button" className="bsc-app__button" data-export="" disabled={privBusy} onClick={prepareExport}>Preparar exportación</button>
                <button type="button" className="bsc-app__button bsc-set__danger" data-erase-open="" disabled={privBusy} onClick={() => setErase({ text: '', note: '' })}>Borrar datos…</button>
              </div>
              {exportInfo ? (
                <div className="bsc-set__export" data-export-box>
                  <p data-export-text>{'Exportación lista con ' + exportInfo.rows + (exportInfo.rows === 1 ? ' elemento' : ' elementos') + '. Se descarga una sola vez y vence a las ' + clock(exportInfo.expires) + '. No se envía por los canales del chat.'}</p>
                  <button type="button" className="bsc-app__button" data-download="" disabled={privBusy} onClick={download}>Descargar archivo (una sola vez)</button>
                </div>
              ) : null}
            </div>
          ) : null}
        </section>
      ) : null}

      <Modal open={erase !== null && review !== null} onCancel={() => { if (!privBusyRef.current) closeErase(); }} labelledBy="bsc-privacy-dialog-title" className="bsc-set__dialog" focus="[data-confirm-text]">
        {erase && review ? (
          <form data-erase-form noValidate onSubmit={runErase}>
            <h2 id="bsc-privacy-dialog-title">Borrar los datos de esta clienta</h2>
            <p>Se borran sus mensajes, su rutina y sus preferencias, su perfil de piel y las comparaciones del modo sombra. Se conservan las bajas y las referencias contables. <strong>No se puede deshacer.</strong></p>
            <p data-erase-count>{'Datos que se borrarán: ' + review.total + (review.total === 1 ? ' elemento.' : ' elementos.')}</p>
            <label>Para confirmar, escribe exactamente: <strong className="bsc-set__phrase" data-phrase>{phrase}</strong>
              <input type="text" name="confirmation" autoComplete="off" spellCheck={false} data-confirm-text="" aria-describedby="bsc-privacy-confirm-help" value={erase.text} onChange={(event) => setErase((now) => ({ ...now, text: event.target.value }))} />
            </label>
            <p className="bsc-set__hint" id="bsc-privacy-confirm-help" data-confirm-help>{matches ? 'El texto coincide. Ya puedes borrar.' : 'El botón se habilita cuando el texto coincide exactamente.'}</p>
            <p data-dialog-status role="status" aria-live="polite">{erase.note}</p>
            <div className="bsc-set__actions">
              <button type="button" className="bsc-app__button" data-cancel onClick={() => { if (!privBusy) closeErase(); }}>Cancelar</button>
              <button type="submit" className="bsc-app__button bsc-set__danger-confirm" data-confirm disabled={!matches || privBusy}>Borrar datos</button>
            </div>
          </form>
        ) : null}
      </Modal>
    </div>
  );
}

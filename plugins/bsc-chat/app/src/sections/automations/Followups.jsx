// Automatizaciones · Seguimiento (OUT02/OUT08), migrado con paridad desde views/followups.php y assets/js/followups.js.
// Rutas REST: `followups` (lista con cursor), `followups/{id}/cancel` (cancelar con versión) y `rules` (reglas de envío, con versión).
// Todo texto del servidor entra como texto de React. Cada escritura lleva una clave de idempotencia: reintentar con el mismo cuerpo
// repite la clave y un 4xx la libera. Un 401 o 403 retira los datos y lo dice.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { labelOf } from '../conversations/List.jsx';
import { FatalState, Heading, Modal, createAttempts, fatalKind } from '../assistant/common.jsx';

const PURPOSES = { payment: 'Confirmación de compra', shipping: 'Guía de envío', cart: 'Carrito pendiente', replenish: 'Reposición', review: 'Solicitud de opinión' };
const SERVICE = ['payment', 'shipping'];
const PROMO = ['cart', 'replenish', 'review'];
const STATES = { scheduled: 'Programado', held: 'Pausado', blocked: 'Bloqueado', sent: 'Enviado', cancelled: 'Cancelado', failed: 'Fallido', uncertain: 'En conciliación' };
const REASONS = {
  allowed: 'Pendiente de envío',
  draft: 'Borrador',
  permission_missing: 'Sin autorización vigente',
  evidence_missing: 'Falta evidencia',
  attention_pending: 'Atención humana o incidencia',
  commerce_changed: 'Compra o disponibilidad cambió',
  channel_blocked: 'Canal u horario restringido',
  weekly_limit: 'Límite semanal alcanzado',
  rule_disabled: 'Regla deshabilitada',
  cancelled_by_operator: 'Cancelado por operador',
  instagram_commercial_disabled: 'Promoción de Instagram deshabilitada',
  unknown_purpose: 'Propósito no reconocido',
  cancelled_earlier: 'Cancelado antes; no se vuelve a crear',
  consent_withdrawn: 'La persona retiró su permiso',
  privacy_erasure: 'Datos borrados a petición',
  campaign_paused: 'Campaña en pausa',
  replied: 'La persona contestó',
  expired_window: 'Venció sin salir; no se envía tarde',
  control_group: 'Grupo de control',
  template_missing: 'Sin plantilla aprobada',
  template_not_approved: 'Plantilla no aprobada',
  template_changed: 'El texto cambió respecto a la plantilla',
  budget_missing: 'Sin presupuesto configurado',
  budget_exceeded: 'Supera el presupuesto',
  limit_missing: 'Sin máximo de personas configurado',
  limit_exceeded: 'Supera el máximo de personas',
};
const TABS = [
  { id: 'all', label: 'Actividad' },
  { id: 'orders', label: 'Pedidos' },
  { id: 'cart', label: 'Carritos' },
  { id: 'permissions', label: 'Autorizaciones' },
];
const CANCELABLE = ['scheduled', 'held', 'blocked'];
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
const PAGE = 25;

const ICONS = {
  whatsapp: (
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
      <path d="M4.7 17.1a8.9 8.9 0 1 1 3 2.9L3 21.2Z" />
      <path fill="currentColor" stroke="none" d="M9 7c.4 0 .6.2 1.3 2 .2.5-.5 1.2-1 1.7.8 1.6 2 2.6 3.9 3.4.6-.8 1-1.5 1.5-1.3l2 1c.6.3.3 1.7-.2 2.2-1 1.2-2.9.9-4.8-.2C9.5 14.7 7 12 7 9.5 7 8 8 7 9 7Z" />
    </svg>
  ),
  instagram: (
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
      <rect x="4" y="4" width="16" height="16" rx="5" />
      <circle cx="12" cy="12" r="3.7" />
      <circle cx="17" cy="7.5" r="1" fill="currentColor" stroke="none" />
    </svg>
  ),
};

function stamp(iso) {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return 'Sin fecha';
  const format = (timeZone) => new Intl.DateTimeFormat('es-CO', { dateStyle: 'short', timeStyle: 'short', timeZone }).format(date);
  return format('UTC') + ' UTC · ' + format('America/Bogota') + ' hora de Bogotá';
}

const visible = (item, tab) => tab === 'all'
  || (tab === 'orders' && SERVICE.includes(item.purpose))
  || (tab === 'cart' && item.purpose === 'cart')
  || (tab === 'permissions' && item.reason === 'permission_missing');

const validPage = (page) => page && Array.isArray(page.items);

export function Followups({ config, client }) {
  const [items, setItems] = useState([]);
  const [cursor, setCursor] = useState('');
  const [tab, setTab] = useState('all');
  const [channel, setChannel] = useState('');
  const [state, setState] = useState('');
  const [status, setStatus] = useState('Cargando seguimiento…');
  const [retry, setRetry] = useState(false);
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(null);
  const [rules, setRules] = useState(null);

  const attempts = useRef(createAttempts());
  const read = useRef(null);
  const blocked = useRef(null);
  const alive = useRef(true);
  const again = useRef(null);
  const working = useRef(false);
  const filters = useRef({ channel: '', state: '' });
  const cursorRef = useRef('');
  const rulesRef = useRef(null);
  rulesRef.current = rules;

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    blocked.current = kind;
    if (read.current) read.current.abort();
    setItems([]);
    setCursor('');
    setRules(null);
    setConfirming(null);
    setFatal(kind);
    return true;
  }

  async function load(append = false) {
    if (blocked.current) return;
    if (read.current) read.current.abort();
    const mine = new AbortController();
    read.current = mine;
    setStatus('Cargando seguimiento…');
    setRetry(false);
    if (!append) {
      setItems([]);
      setCursor('');
      cursorRef.current = '';
    }
    try {
      const page = await client.get('followups', {
        query: { limit: PAGE, cursor: append ? cursorRef.current : undefined, channel: filters.current.channel, status: filters.current.state },
        signal: mine.signal,
      });
      if (!alive.current || read.current !== mine) return;
      if (!validPage(page)) throw new Error('Respuesta no válida.');
      setItems((previous) => (append ? previous.concat(page.items) : page.items));
      cursorRef.current = page.next_cursor || '';
      setCursor(cursorRef.current);
      setStatus('');
    } catch (error) {
      if (!alive.current || (error && error.name === 'AbortError') || read.current !== mine || deny(error)) return;
      setStatus('No se pudo cargar el seguimiento. Puedes reintentar.');
      again.current = () => load(append);
      setRetry(true);
    }
  }

  useEffect(() => {
    alive.current = true;
    load();
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, []);

  function pick(next) {
    filters.current = { ...filters.current, ...next };
    if ('channel' in next) setChannel(next.channel);
    if ('state' in next) setState(next.state);
    load();
  }

  /** Falla de una escritura: un 409 recupera lo vigente; el resto deja reintentar. */
  async function failed(error, repeat, signature) {
    if (deny(error)) return;
    if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
    if (error.status === 409) {
      setStatus('Conflicto de versión. Se recuperó la información actual.');
      await load();
      if (!blocked.current && alive.current) setStatus('Conflicto de versión. Seguimiento actualizado.');
      return;
    }
    setStatus('No se pudo completar la solicitud. Puedes reintentar.');
    again.current = repeat;
    setRetry(true);
  }

  async function cancel(item) {
    if (working.current || blocked.current) return;
    working.current = true;
    setBusy(true);
    const signature = 'cancel:' + item.id + ':' + item.version;
    try {
      await client.post('followups/' + encodeURIComponent(item.id) + '/cancel', { version: item.version, reason: 'Cancelación solicitada por operador' }, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      setConfirming(null);
      working.current = false;
      await load();
      if (!blocked.current && alive.current) setStatus('Seguimiento cancelado. Lista actualizada.');
    } catch (error) {
      setConfirming(null);
      working.current = false;
      await failed(error, () => setConfirming(item), signature);
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  async function openRules() {
    setRules({ loading: true, note: 'Cargando reglas…', version: null, enabled: false, delay: '60', template: '' });
    await readRules(false);
  }

  /** Lee las reglas vigentes. Con `keep` conserva lo escrito y solo actualiza la versión (tras un conflicto). */
  async function readRules(keep) {
    try {
      const current = await client.get('rules');
      if (!alive.current || blocked.current || !rulesRef.current) return;
      setRules((previous) => (keep
        ? { ...previous, loading: false, version: current.version, note: 'Conflicto. Versión actual ' + current.version + '. Tu edición se conserva; revisa y guarda de nuevo.' }
        : { loading: false, version: current.version, enabled: Boolean(current.cart_enabled), delay: String(current.delay_minutes), template: current.template_name || '', note: '' }));
    } catch (error) {
      if (!alive.current || deny(error)) return;
      setRules((previous) => (previous ? { ...previous, loading: false, note: 'No se pudieron cargar las reglas. Cierra y vuelve a abrir para reintentar.' } : previous));
    }
  }

  async function saveRules(event) {
    event.preventDefault();
    const current = rulesRef.current;
    if (!current || current.loading || current.version === null || working.current || blocked.current) return;
    const delay = Number(current.delay);
    if (!Number.isInteger(delay) || delay < 15 || delay > 10080) {
      setRules({ ...current, note: 'La demora debe ser un número entero de minutos entre 15 y 10080.' });
      return;
    }
    const body = { version: current.version, cart_enabled: current.enabled, delay_minutes: delay, max_per_cart: 1, template_name: current.template.trim() || undefined };
    const signature = 'rules:' + JSON.stringify(body);
    working.current = true;
    setBusy(true);
    try {
      await client.put('rules', body, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      setRules(null);
      working.current = false;
      setStatus('Reglas guardadas.');
      await load();
      if (!blocked.current && alive.current) setStatus('Reglas guardadas.');
    } catch (error) {
      working.current = false;
      if (deny(error)) return;
      if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
      if (error.status === 409) {
        setStatus('Conflicto de versión. Se recuperó la información actual.');
        await readRules(true);
      } else {
        setRules((previous) => (previous ? { ...previous, note: 'No se pudo guardar. Intenta de nuevo.' } : previous));
      }
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut" data-view="followups">
        <FatalState kind={fatal} heading="Seguimiento" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  const shown = items.filter((item) => visible(item, tab));
  const message = status || (shown.length ? 'Seguimientos encontrados: ' + shown.length : (items.length || !retry ? 'No hay seguimientos para estos filtros.' : ''));
  return (
    <div className="bsc-app__view bsc-aut bsc-aut--followups" data-view="followups">
      <div className="bsc-aut__heading">
        <Heading>Seguimiento</Heading>
        <div className="bsc-cmp__actions">
          <a className="bsc-app__button" href="#/automatizaciones/seguimiento/automatizaciones" data-to-automations="">Automatizaciones</a>
          {config.canConfigure ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-rules="" onClick={openRules}>Reglas de envío</button> : null}
        </div>
      </div>
      <div className="bsc-aut__tabs" role="group" aria-label="Secciones de seguimiento">
        {TABS.map((entry) => (
          <button type="button" key={entry.id} data-tab={entry.id} aria-current={tab === entry.id ? 'true' : undefined} onClick={() => setTab(entry.id)}>{entry.label}</button>
        ))}
      </div>
      <div className="bsc-aut__filters" data-filters="">
        <label>Canal
          <select data-channel="" aria-label="Canal" value={channel} onChange={(event) => pick({ channel: event.target.value })}>
            <option value="">Todos los canales</option>
            <option value="whatsapp">WhatsApp</option>
            <option value="instagram">Instagram</option>
          </select>
        </label>
        <label>Estado
          <select data-state="" aria-label="Estado" value={state} onChange={(event) => pick({ state: event.target.value })}>
            <option value="">Todos los estados</option>
            {Object.entries(STATES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
          </select>
        </label>
      </div>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{message}</p>
      {retry ? <button type="button" className="bsc-app__button" data-retry="" onClick={() => { if (again.current) again.current(); }}>Reintentar</button> : null}
      {tab === 'permissions' ? <p className="bsc-aut__hint" data-permissions="">La consulta de autorizaciones requiere el registro de permisos. Aquí se muestran los bloqueos por falta de autorización.</p> : null}
      {shown.length ? (
        <div className="bsc-aut__list" data-list="">
          <table>
            <thead>
              <tr>{['Destinatario', 'Motivo', 'Condición', 'Estado', 'Fecha y zona', 'Acción'].map((title) => <th scope="col" key={title}>{title}</th>)}</tr>
            </thead>
            <tbody>
              {shown.map((item) => {
                const known = Object.prototype.hasOwnProperty.call(CHANNELS, item.channel) ? item.channel : 'other';
                const condition = item.status === 'sent' && item.reason === 'allowed' ? 'Envío confirmado' : REASONS[item.reason];
                return (
                  <tr key={item.id} data-id={item.id}>
                    <td data-label="Destinatario">
                      <span className="bsc-aut__recipient">
                        <span className="bsc-aut__avatar" data-icon={known} aria-hidden="true">{ICONS[known] || null}</span>
                        <span>
                          <strong>{labelOf({ id: String(item.thread_id || ''), channel: item.channel })}</strong>
                          <small>{CHANNELS[item.channel] || 'Canal desconocido'}</small>
                        </span>
                      </span>
                    </td>
                    <td data-label="Motivo">
                      <span className="bsc-aut__purpose" data-kind={SERVICE.includes(item.purpose) ? 'service' : 'marketing'}>
                        {PURPOSES[item.purpose] || 'Seguimiento'}
                        <small>{SERVICE.includes(item.purpose) ? 'Servicio' : (PROMO.includes(item.purpose) ? 'Promoción' : 'Finalidad desconocida')}</small>
                      </span>
                    </td>
                    <td data-label="Condición">{condition || 'Revisión de condiciones'}</td>
                    <td data-label="Estado"><span className="bsc-aut__state" data-state={item.status}>{STATES[item.status] || 'Desconocido'}</span></td>
                    <td data-label="Fecha y zona">{stamp(item.due_at)}</td>
                    <td data-label="Acción">
                      {CANCELABLE.includes(item.status)
                        ? <button type="button" className="bsc-app__button" data-cancel="" aria-label={'Cancelar seguimiento ' + String(item.id).slice(-4)} disabled={busy} onClick={() => setConfirming(item)}>Cancelar</button>
                        : '—'}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      ) : null}
      {cursor ? <button type="button" className="bsc-app__button" data-more="" onClick={() => load(true)}>Ver más</button> : null}

      <Modal open={confirming !== null} onCancel={() => { if (!working.current) setConfirming(null); }} labelledBy="bsc-aut-cancel-title" className="bsc-aut__dialog" focus="[data-keep]">
        {confirming ? (
          <div data-confirm="">
            <h2 id="bsc-aut-cancel-title">¿Cancelar este seguimiento?</h2>
            <p>{(PURPOSES[confirming.purpose] || 'Seguimiento') + ' · ' + (CHANNELS[confirming.channel] || 'Canal desconocido') + '. No se enviará.'}</p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-keep="" onClick={() => setConfirming(null)} disabled={busy}>Conservar</button>
              <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-cancel="" onClick={() => cancel(confirming)} disabled={busy}>Cancelar seguimiento</button>
            </div>
          </div>
        ) : null}
      </Modal>

      <Modal open={rules !== null} onCancel={() => { if (!working.current) setRules(null); }} labelledBy="bsc-aut-rules-title" className="bsc-aut__dialog" focus="[data-enabled]">
        {rules ? (
          <form data-form="" noValidate onSubmit={saveRules}>
            <h2 id="bsc-aut-rules-title">Reglas de envío</h2>
            <p>Las promociones requieren autorización vigente y una nueva revisión antes del envío.</p>
            <label className="bsc-aut__check"><input type="checkbox" data-enabled="" checked={rules.enabled} onChange={(event) => setRules({ ...rules, enabled: event.target.checked })} /> Seguimiento de carrito habilitado</label>
            <label className="bsc-aut__field">Demora en minutos
              <input type="number" data-delay="" min="15" max="10080" required value={rules.delay} onChange={(event) => setRules({ ...rules, delay: event.target.value })} />
            </label>
            <label className="bsc-aut__field">Plantilla aprobada
              <input type="text" data-template="" maxLength="128" value={rules.template} onChange={(event) => setRules({ ...rules, template: event.target.value })} />
            </label>
            <p>Máximo de un seguimiento por carrito.</p>
            <p role="status" data-rule-status="">{rules.note}</p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-close="" onClick={() => { if (!working.current) setRules(null); }}>Cerrar</button>
              <button type="submit" className="bsc-app__button bsc-app__button--solid" data-save="" disabled={busy || rules.loading || rules.version === null}>Guardar reglas</button>
            </div>
          </form>
        ) : null}
      </Modal>
    </div>
  );
}

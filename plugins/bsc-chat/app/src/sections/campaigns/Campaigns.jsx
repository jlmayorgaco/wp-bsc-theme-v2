// Campañas · lista y ciclo de vida (ADM07). Rutas REST de MKT01 (`bsc-chat/v1/campaigns`, capacidad `bsc_chat_followup`):
// lista con filtro de estado, una campaña con el conteo de su audiencia, armar audiencia, programar y cancelar.
// El contrato no expone pausar, reanudar, duplicar ni archivar: esta pantalla no los ofrece. Detener una campaña programada es
// cancelarla (el servidor cancela de inmediato los contactos aún abiertos). Una campaña programada no se edita.
// Todo texto del servidor entra como texto de React. Cada escritura lleva versión y una clave de idempotencia que se repite en
// el reintento; un 4xx la libera. Un 401 o un 403 retira los datos y lo dice.
import { Icon } from '../../shell/InboxControls.jsx';
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { Builder } from './Builder.jsx';
import { Calendar } from './Calendar.jsx';
import { Results } from './Results.jsx';
import { FatalState, Heading, Modal, createAttempts, fatalKind, when } from '../assistant/common.jsx';

const STATES = { draft: 'Borrador', ready: 'Lista para programar', scheduled: 'Programada', completed: 'Terminada', cancelled: 'Cancelada' };
const CHANNELS = { whatsapp: 'WhatsApp' };
const SEGMENTS = {
  bought_product: 'Compraron un producto',
  bought_category: 'Compraron en una categoría',
  lapsed: 'Sin comprar',
  points_expiring: 'Puntos por vencer',
  asked_not_bought: 'Preguntaron y no compraron',
};
const MEMBERS = { pending: 'Pendientes', scheduled: 'Programadas', skipped: 'Fuera', sent: 'Enviadas', blocked: 'Bloqueadas', cancelled: 'Canceladas' };
const SKIPS = { permission_missing: 'sin autorización vigente', purchased: 'compraron después', agenda_rejected: 'rechazadas por la agenda' };
const CANCELABLE = ['draft', 'ready', 'scheduled'];
const LIMIT = 50;
const UPCOMING = ['draft', 'ready', 'scheduled'];

const validList = (page) => page && Array.isArray(page.items);
const count = (value) => (Number.isInteger(value) && value >= 0 ? value : 0);

function segmentText(segment) {
  if (!segment || !Object.prototype.hasOwnProperty.call(SEGMENTS, segment.kind)) return 'Segmento desconocido';
  const days = Number.isInteger(segment.days) ? ' · ' + segment.days + ' días' : '';
  return SEGMENTS[segment.kind] + days;
}

function people(size) {
  return size === 1 ? '1 persona' : size + ' personas';
}

function skippedText(skipped) {
  const parts = Object.entries(skipped || {}).filter(([, value]) => count(value) > 0)
    .map(([reason, value]) => value + ' ' + (SKIPS[reason] || 'por otro motivo'));
  return parts.length ? ' Quedaron fuera: ' + parts.join(', ') + '.' : '';
}

function CampaignList({ config, client, focus }) {
  const [items, setItems] = useState([]);
  const [filter, setFilter] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [fatal, setFatal] = useState(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(null);
  const [detail, setDetail] = useState(null);

  const attempts = useRef(createAttempts());
  const read = useRef(null);
  const blocked = useRef(null);
  const alive = useRef(true);
  const working = useRef(false);
  const filterRef = useRef('');
  const again = useRef(null);

  function deny(failure) {
    const kind = fatalKind(failure);
    if (!kind) return false;
    blocked.current = kind;
    if (read.current) read.current.abort();
    setItems([]);
    setConfirming(null);
    setDetail(null);
    setFatal(kind);
    return true;
  }

  async function load() {
    if (blocked.current) return;
    if (read.current) read.current.abort();
    const mine = new AbortController();
    read.current = mine;
    setLoading(true);
    setError('');
    try {
      const page = await client.get('campaigns', { query: { limit: LIMIT, status: filterRef.current }, signal: mine.signal });
      if (!alive.current || read.current !== mine) return;
      if (!validList(page)) throw new Error('Respuesta no válida.');
      setItems(page.items);
      setLoading(false);
    } catch (failure) {
      if (!alive.current || (failure && failure.name === 'AbortError') || read.current !== mine || deny(failure)) return;
      setItems([]);
      setLoading(false);
      setError('No se pudieron cargar las campañas. Puedes reintentar.');
      again.current = load;
    }
  }

  useEffect(() => {
    alive.current = true;
    // Al volver del constructor la sección no cambia, así que la vista mueve el foco al título.
    if (focus) {
      const title = window.document.querySelector('[data-view="campaigns"] h1');
      if (title) title.focus();
    }
    load();
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, []);

  function pick(value) {
    filterRef.current = value;
    setFilter(value);
    setNote('');
    load();
  }

  /** Falla de una escritura: un 409 recupera lo vigente; el resto deja reintentar con la misma clave. */
  async function failed(failure, signature, repeat) {
    if (deny(failure)) return;
    if (failure.status >= 400 && failure.status < 500) attempts.current.release(signature);
    if (failure.status === 409) {
      setNote('La campaña cambió mientras la mirabas. Se recuperó la información actual; revisa y vuelve a intentar.');
      await load();
      return;
    }
    if (failure.status === 404) {
      setNote('La campaña ya no existe en este equipo. Se actualizó la lista.');
      await load();
      return;
    }
    setNote('No se pudo completar la acción. Puedes reintentar.');
    again.current = repeat;
    setError('retry');
  }

  /** Ejecuta una escritura de la campaña: `audience`, `schedule` o `cancel`. */
  async function act(kind, item) {
    if (working.current || blocked.current) return;
    working.current = true;
    setBusy(true);
    const signature = kind + ':' + item.id + ':' + item.version;
    try {
      const result = await client.post('campaigns/' + encodeURIComponent(item.id) + '/' + kind, { version: item.version }, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      setConfirming(null);
      setError('');
      working.current = false;
      if (kind === 'audience') {
        setNote('Audiencia armada: ' + people(count(result.size)) + (result.truncated ? ' (se guardaron las primeras 2000).' : '.'));
      } else if (kind === 'schedule') {
        setNote((result.status === 'exists' ? 'La campaña ya estaba programada.' : 'Campaña programada: ' + people(count(result.scheduled)) + '.') + skippedText(result.skipped));
      } else {
        setNote('Campaña cancelada. Los envíos pendientes no saldrán (' + count(result.cancelled_jobs) + ' contactos cancelados).');
      }
      await load();
    } catch (failure) {
      setConfirming(null);
      working.current = false;
      await failed(failure, signature, () => { setError(''); if (kind === 'audience') act(kind, item); else setConfirming({ kind, item }); });
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  async function open(item) {
    setDetail({ item, members: null, loading: true, failed: false });
    try {
      const full = await client.get('campaigns/' + encodeURIComponent(item.id));
      if (!alive.current || blocked.current) return;
      setDetail((previous) => (previous && previous.item.id === item.id ? { item: full && full.id ? full : item, members: full && full.members ? full.members : {}, loading: false, failed: false } : previous));
    } catch (failure) {
      if (!alive.current || deny(failure)) return;
      setDetail((previous) => (previous && previous.item.id === item.id ? { ...previous, loading: false, failed: true } : previous));
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-cmp" data-view="campaigns">
        <FatalState kind={fatal} heading="Campañas" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  const message = loading ? 'Cargando campañas…' : (items.length ? 'Campañas encontradas: ' + items.length : '');
  return (
    <div className="bsc-app__view bsc-aut bsc-cmp" data-view="campaigns">
      <div className="bsc-aut__heading">
        <Heading>Campañas</Heading>
        <div className="bsc-cmp__actions">
          <a className="bsc-app__button" href="#/campanas/calendario" data-calendar-link=""><Icon name="calendar" />Calendario</a>
          <a className="bsc-app__button bsc-app__button--solid" href="#/campanas/nueva" data-new="">Nueva campaña</a>
        </div>
      </div>
      <div className="bsc-aut__filters" data-filters="">
        <p className="bsc-aut__hint">Al programar se bloquea la edición. Puedes cancelar los envíos pendientes.</p>
        <label>Estado
          <select data-state-filter="" aria-label="Estado" value={filter} onChange={(event) => pick(event.target.value)}>
            <option value="">Todos los estados</option>
            {Object.entries(STATES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
          </select>
        </label>
      </div>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{error ? '' : (note || message)}</p>
      {error ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{error === 'retry' ? note : error}</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={() => { if (again.current) again.current(); }}>Reintentar</button>
        </div>
      ) : null}
      {!loading && !error && items.length === 0 ? (
        <div className="bsc-aut__empty" data-empty="">
          <p>{filter ? 'No hay campañas con este estado.' : 'Todavía no hay campañas. Crea la primera para escribirle a quienes ya te compraron y autorizaron mensajes.'}</p>
          {filter ? null : <a className="bsc-app__button" href="#/campanas/nueva" data-builder-link="">Abrir el constructor</a>}
        </div>
      ) : null}
      {items.length ? (
        <div className="bsc-aut__list" data-list="">
          <table>
            <thead>
              <tr>{['Campaña', 'Estado', 'Canal', 'Audiencia', 'Próxima salida', 'Acciones'].map((title) => <th scope="col" key={title}>{title}</th>)}</tr>
            </thead>
            <tbody>
              {items.map((item) => {
                const known = Object.prototype.hasOwnProperty.call(STATES, item.state);
                return (
                  <tr key={item.id} data-id={item.id}>
                    <td data-label="Campaña"><span><button type="button" className="bsc-cmp__name" data-detail="" aria-label={'Ver detalle de ' + item.name} onClick={() => open(item)}>{item.name}</button><small>{segmentText(item.segment)}</small></span></td>
                    <td data-label="Estado"><span className="bsc-aut__state bsc-cmp__state" data-state={item.state}>{known ? STATES[item.state] : 'Desconocido'}</span></td>
                    <td data-label="Canal">{CHANNELS[item.channel] || 'Canal desconocido'}</td>
                    <td data-label="Audiencia">{item.built_at ? people(count(item.audience_size)) : 'Sin armar'}</td>
                    <td data-label="Próxima salida">{UPCOMING.includes(item.state) ? when(item.send_at, 'Sin fecha') : '—'}</td>
                    <td data-label="Acciones">
                      <div className="bsc-cmp__actions">
                        <a className="bsc-app__button" href={'#/campanas/' + encodeURIComponent(item.id)} data-results="" title="Resultados" aria-label={'Resultados de ' + item.name}><Icon name="chart" /></a>
                        {item.state === 'draft' || item.state === 'ready'
                          ? <button type="button" className="bsc-app__button" data-audience="" aria-label={(item.state === 'ready' ? 'Rearmar audiencia de ' : 'Armar audiencia de ') + item.name} disabled={busy} onClick={() => act('audience', item)}>{item.state === 'ready' ? 'Rearmar audiencia' : 'Armar audiencia'}</button>
                          : null}
                        {item.state === 'ready'
                          ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-schedule="" aria-label={'Programar ' + item.name} disabled={busy} onClick={() => setConfirming({ kind: 'schedule', item })}>Programar</button>
                          : null}
                        {CANCELABLE.includes(item.state)
                          ? <button type="button" className="bsc-app__button" data-cancel="" title="Cancelar campaña" aria-label={'Cancelar ' + item.name} disabled={busy} onClick={() => setConfirming({ kind: 'cancel', item })}><Icon name="close" /></button>
                          : null}
                      </div>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      ) : null}
      {items.length >= LIMIT ? <p className="bsc-aut__hint" data-limit="">Se muestran las {LIMIT} más recientes. Filtra por estado para ver otras.</p> : null}

      <Modal open={confirming !== null} onCancel={() => { if (!working.current) setConfirming(null); }} labelledBy="bsc-cmp-confirm-title" className="bsc-aut__dialog" focus="[data-keep]">
        {confirming ? (
          <div data-confirm="">
            <h2 id="bsc-cmp-confirm-title">{confirming.kind === 'cancel' ? '¿Cancelar esta campaña?' : '¿Programar esta campaña?'}</h2>
            <p>
              {confirming.kind === 'cancel'
                ? confirming.item.name + '. Los envíos pendientes no saldrán y no se puede deshacer.'
                : confirming.item.name + '. Se agendará un mensaje por persona (' + people(count(confirming.item.audience_size)) + ') y se revisará de nuevo la autorización de cada una. Después no se edita.'}
            </p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-keep="" onClick={() => setConfirming(null)} disabled={busy}>{confirming.kind === 'cancel' ? 'Conservar' : 'Volver'}</button>
              <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-go="" onClick={() => act(confirming.kind, confirming.item)} disabled={busy}>{confirming.kind === 'cancel' ? 'Cancelar campaña' : 'Programar campaña'}</button>
            </div>
          </div>
        ) : null}
      </Modal>

      <Modal open={detail !== null} onCancel={() => setDetail(null)} labelledBy="bsc-cmp-detail-title" className="bsc-aut__dialog" focus="[data-close]">
        {detail ? (
          <div data-detail-box="">
            <h2 id="bsc-cmp-detail-title">{detail.item.name}</h2>
            <dl className="bsc-cmp__facts">
              <div><dt>Estado</dt><dd>{STATES[detail.item.state] || 'Desconocido'}</dd></div>
              <div><dt>Segmento</dt><dd>{segmentText(detail.item.segment)}</dd></div>
              <div><dt>Salida</dt><dd>{when(detail.item.send_at, 'Sin fecha')}</dd></div>
              <div><dt>Mensaje</dt><dd className="bsc-cmp__body">{detail.item.body}</dd></div>
            </dl>
            {detail.loading ? <p role="status">Cargando audiencia…</p> : null}
            {detail.failed ? <p role="alert" data-detail-error="">No se pudo cargar el conteo de la audiencia.</p> : null}
            {detail.members ? (
              <ul className="bsc-cmp__members" data-members="">
                {Object.entries(detail.members).map(([key, value]) => <li key={key}><span>{MEMBERS[key] || key}</span><strong>{count(value)}</strong></li>)}
                {Object.keys(detail.members).length === 0 ? <li>Sin personas en la audiencia.</li> : null}
              </ul>
            ) : null}
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-close="" onClick={() => setDetail(null)}>Cerrar</button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  );
}

/** La sección tiene cuatro vistas: `#/campanas` (lista), `#/campanas/nueva` (ADM16), `#/campanas/calendario` (ADM15) y `#/campanas/<id>` (resultados, ADM17). */
export function Campaigns(props) {
  const path = (props.route && props.route.path) || '';
  const first = useRef(true);
  const moved = !first.current;
  useEffect(() => { first.current = false; }, []);
  if (/\/nueva$/.test(path)) return <Builder config={props.config} client={props.client} focus={moved} />;
  if (/\/calendario$/.test(path)) return <Calendar config={props.config} client={props.client} />;
  const one = path.match(/^\/campanas\/([A-Za-z0-9-]{8,64})$/);
  if (one) return <Results config={props.config} client={props.client} id={one[1]} focus={moved} />;
  return <CampaignList config={props.config} client={props.client} focus={moved} />;
}

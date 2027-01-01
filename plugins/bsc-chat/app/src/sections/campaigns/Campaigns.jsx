// Campañas · lista y ciclo de vida (ADM07). Rutas REST de MKT01 (`bsc-chat/v1/campaigns`, capacidad `bsc_chat_followup`):
// lista con filtro de estado, una campaña con el conteo de su audiencia, armar audiencia, programar y cancelar.
// En el detalle (CNX02): editar (borrador o lista), pausar, reanudar, reprogramar (en pausa), archivar, duplicar, vista previa y
// prueba local. Las filas no cambian. Cancelar detiene del todo; una campaña programada no se edita.
// Todo texto del servidor entra como texto de React. Cada escritura lleva versión y una clave de idempotencia que se repite en
// el reintento; un 4xx la libera. Un 401 o un 403 retira los datos y lo dice.
import { Icon } from '../../shell/InboxControls.jsx';
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { Builder, CampaignPreview, SKIPS, bogotaYmd, sendAt, validate } from './Builder.jsx';
import { Calendar } from './Calendar.jsx';
import { Results } from './Results.jsx';
import { FatalState, Heading, Modal, createAttempts, fatalKind, when } from '../assistant/common.jsx';

const STATES = { draft: 'Borrador', ready: 'Lista para programar', scheduled: 'Programada', paused: 'En pausa', completed: 'Terminada', cancelled: 'Cancelada', archived: 'Archivada' };
const CHANNELS = { whatsapp: 'WhatsApp' };
const SEGMENTS = {
  bought_product: 'Compraron un producto',
  bought_category: 'Compraron en una categoría',
  lapsed: 'Sin comprar',
  points_expiring: 'Puntos por vencer',
  asked_not_bought: 'Preguntaron y no compraron',
};
const MEMBERS = { pending: 'Pendientes', scheduled: 'Programadas', skipped: 'Fuera', sent: 'Enviadas', blocked: 'Bloqueadas', cancelled: 'Canceladas' };
const CANCELABLE = ['draft', 'ready', 'scheduled', 'paused'];
const LIMIT = 50;
const UPCOMING = ['draft', 'ready', 'scheduled', 'paused'];
const EDITABLE = ['draft', 'ready'];
const ARCHIVABLE = ['draft', 'ready', 'completed', 'cancelled'];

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

const bogotaTime = (ms) => new Intl.DateTimeFormat('en-GB', { timeZone: 'America/Bogota', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(ms));

function lifeNote(kind, result) {
  if (kind === 'pause') {
    const open = count(result.in_flight);
    return 'Campaña en pausa: ' + count(result.cancelled_jobs) + ' envíos pendientes cancelados.' + (open ? ' ' + open + ' en curso quedan por conciliar.' : '');
  }
  if (kind === 'resume') return 'Campaña reanudada: ' + people(count(result.scheduled)) + '.' + skippedText(result.skipped);
  if (kind === 'reschedule') return 'Nueva salida guardada. La campaña sigue en pausa: reanúdala para agendarla.';
  if (kind === 'archive') return 'Campaña archivada.';
  if (kind === 'duplicate') return 'Copia creada como borrador, sin audiencia, envíos ni aprobaciones.';
  return 'Cambios guardados. La campaña volvió a borrador: arma la audiencia otra vez.';
}

/** Acciones de ciclo de vida de la campaña abierta. `run( tipo, datos )` escribe con la versión que se está viendo. */
function Lifecycle({ item, busy, problem, run }) {
  const [mode, setMode] = useState('');
  const [invalid, setInvalid] = useState('');
  const at = Date.parse(item.send_at);
  const [form, setForm] = useState(() => ({
    name: item.name,
    body: item.body || '',
    date: Number.isNaN(at) ? '' : bogotaYmd(at),
    time: Number.isNaN(at) ? '09:00' : bogotaTime(at),
  }));
  const set = (patch) => setForm((previous) => ({ ...previous, ...patch }));

  function submit(event) {
    event.preventDefault();
    const errors = { ...validate(0, form), ...(mode === 'edit' ? validate(2, form) : {}) };
    // Reprogramar no cambia el nombre: solo cuentan la fecha y, al editar, todos los campos.
    if (mode === 'reschedule') delete errors.name;
    const first = Object.values(errors)[0] || '';
    setInvalid(first);
    if (first) return;
    if (mode === 'reschedule') {
      run('reschedule', { send_at: sendAt(form.date, form.time) });
      return;
    }
    const segment = item.segment || {};
    const data = { name: form.name.trim(), kind: segment.kind, days: segment.days, body: form.body.trim(), send_at: sendAt(form.date, form.time) };
    if (segment.product_id) data.product_id = segment.product_id;
    if (segment.category_id) data.category_id = segment.category_id;
    run('edit', data);
  }

  const button = (kind, label, onClick) => <button type="button" className="bsc-app__button" data-life={kind} disabled={busy} onClick={onClick}>{label}</button>;

  return (
    <div data-lifecycle="">
      <div className="bsc-aut__actions">
        {item.state === 'scheduled' ? button('pause', 'Pausar', () => run('pause', {})) : null}
        {item.state === 'paused' ? button('resume', 'Reanudar', () => run('resume', {})) : null}
        {item.state === 'paused' ? button('reschedule', 'Reprogramar', () => { setInvalid(''); setMode('reschedule'); }) : null}
        {EDITABLE.includes(item.state) ? button('edit', 'Editar', () => { setInvalid(''); setMode('edit'); }) : null}
        {button('duplicate', 'Duplicar', () => run('duplicate', {}))}
        {ARCHIVABLE.includes(item.state) ? button('archive', 'Archivar', () => run('archive', {})) : null}
      </div>
      {mode ? (
        <form data-life-form={mode} noValidate onSubmit={submit}>
          {mode === 'edit' ? (
            <div>
              <div className="bsc-cmp__field"><label htmlFor="bsc-life-name">Nombre</label><input id="bsc-life-name" data-life-name="" type="text" maxLength="80" value={form.name} onChange={(event) => set({ name: event.target.value })} /></div>
              <div className="bsc-cmp__field"><label htmlFor="bsc-life-body">Mensaje</label><textarea id="bsc-life-body" data-life-body="" rows="4" maxLength="1000" value={form.body} onChange={(event) => set({ body: event.target.value })} /></div>
              <p className="bsc-aut__hint">Al guardar vuelve a borrador y hay que armar la audiencia otra vez.</p>
            </div>
          ) : null}
          <div className="bsc-cmp__field"><label htmlFor="bsc-life-date">Fecha de salida (hora de Bogotá)</label><input id="bsc-life-date" data-life-date="" type="date" value={form.date} onChange={(event) => set({ date: event.target.value })} /></div>
          <div className="bsc-cmp__field"><label htmlFor="bsc-life-time">Hora</label><input id="bsc-life-time" data-life-time="" type="time" value={form.time} onChange={(event) => set({ time: event.target.value })} /></div>
          {invalid ? <p className="bsc-cmp__invalid" role="alert" data-life-invalid="">{invalid}</p> : null}
          <div className="bsc-aut__actions">
            <button type="submit" className="bsc-app__button bsc-app__button--solid" data-life-save="" disabled={busy}>Guardar</button>
            <button type="button" className="bsc-app__button" data-life-discard="" disabled={busy} onClick={() => setMode('')}>Descartar</button>
          </div>
        </form>
      ) : null}
      {problem ? <p className="bsc-aut__error" role="alert" data-life-error="">{problem}</p> : null}
    </div>
  );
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
  const [problem, setProblem] = useState('');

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
  async function failed(failure, signature, repeat, scheduling) {
    if (deny(failure)) return;
    if (failure.status >= 400 && failure.status < 500) attempts.current.release(signature);
    if (failure.status === 409) {
      // Programar sin cambio de versión es una compuerta del servidor, no otra persona editando.
      let gated = false;
      if (scheduling) {
        try {
          const current = await client.get('campaigns/' + encodeURIComponent(scheduling.id));
          gated = Boolean(current) && current.version === scheduling.version;
        } catch (error) {
          if (deny(error)) return;
        }
      }
      setNote(gated
        ? 'El servidor no dejó programar: falta el presupuesto, el máximo de personas o la plantilla aprobada, o la salida venció. Abre el detalle y revisa «Ver destinatarios y costo».'
        : 'La campaña cambió mientras la mirabas. Se recuperó la información actual; revisa y vuelve a intentar.');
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
      await failed(failure, signature, () => { setError(''); if (kind === 'audience') act(kind, item); else setConfirming({ kind, item }); }, kind === 'schedule' ? item : null);
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  /** Orden de ciclo de vida sobre la campaña abierta. Si falla sin respuesta, el mismo botón reintenta con la misma clave. */
  async function life(kind, item, extra) {
    if (working.current || blocked.current) return;
    working.current = true;
    setBusy(true);
    setProblem('');
    const path = 'campaigns/' + encodeURIComponent(item.id);
    const body = kind === 'edit' ? { version: item.version, ...extra } : { version: item.version, action: kind, ...extra };
    const signature = kind + ':' + item.id + ':' + JSON.stringify(body);
    try {
      const options = { key: attempts.current.keyFor(signature) };
      const result = kind === 'edit' ? await client.put(path, body, options) : await client.post(path + '/lifecycle', body, options);
      attempts.current.release(signature);
      setDetail(null);
      setError('');
      setNote(lifeNote(kind, result || {}));
      await load();
    } catch (failure) {
      if (!alive.current || deny(failure)) return;
      if (failure.status >= 400 && failure.status < 500) attempts.current.release(signature);
      if (failure.status === 409 || failure.status === 404) {
        setDetail(null);
        setNote('El servidor no permitió la acción: la campaña cambió o no cumple las condiciones (fecha, presupuesto, máximo de personas o plantilla). Se recuperó la información actual.');
        await load();
      } else {
        setProblem(failure.status === 400
          ? 'El servidor no aceptó los datos. Revisa nombre, fecha y que el texto incluya BAJA y no tenga marcadores.'
          : 'No se pudo completar la acción. Puedes reintentar.');
      }
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  async function open(item) {
    setProblem('');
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
                : confirming.item.name + '. Se agendará un mensaje por persona (' + people(count(confirming.item.audience_size)) + ') y se revisará de nuevo la autorización de cada una. Después no se edita: puedes pausarla.'}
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
            {detail.members ? (
              <div>
                <CampaignPreview key={detail.item.id} client={client} campaign={detail.item} onDenied={deny} />
                <Lifecycle key={detail.item.id + ':' + detail.item.version} item={detail.item} busy={busy} problem={problem} run={(kind, extra) => life(kind, detail.item, extra)} />
              </div>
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

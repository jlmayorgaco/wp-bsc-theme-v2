// Campañas · Calendario (ADM15), en `#/campanas/calendario`. Vista de mes con las fechas comerciales y los festivos de Colombia
// (MKT06, calculados en el servidor y entregados en los datos de arranque `config.calendar` solo a quien puede configurar),
// las campañas de MKT01 (`GET campaigns`) y la automatización de carrito activa (`GET rules`).
// Una fecha próxima sin campaña avisa y lleva al constructor con su receta de temporada. Dos campañas el mismo día para la misma
// audiencia advierten del solapamiento. En pantallas angostas la cuadrícula se vuelve una lista por fecha (solo días con algo).
// No hay ruta para guardar fechas propias: no se ofrece. Todo texto del servidor entra como texto de React.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, fatalKind } from '../assistant/common.jsx';
import { bogotaYmd } from './Builder.jsx';

const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const WEEKDAYS = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
const STATES = { draft: 'Borrador', ready: 'Lista para programar', scheduled: 'Programada', paused: 'En pausa', completed: 'Terminada', cancelled: 'Cancelada', archived: 'Archivada' };
const ACTIVE = ['draft', 'ready', 'scheduled', 'paused'];
/** Lo cancelado o archivado no ocupa el calendario: ya no va a salir. */
const HIDDEN = ['cancelled', 'archived'];
const clock = (iso) => (Number.isNaN(Date.parse(iso)) ? '' : new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', hour: 'numeric', minute: '2-digit' }).format(new Date(iso)));

const pad = (n) => String(n).padStart(2, '0');
const ymd = (year, month, day) => year + '-' + pad(month + 1) + '-' + pad(day);
const norm = (text) => String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/** Días del mes: huecos al inicio (la semana empieza el lunes) y cada día con su fecha AAAA-MM-DD. */
export function monthDays(year, month) {
  const first = new Date(Date.UTC(year, month, 1));
  const lead = (first.getUTCDay() + 6) % 7;
  const total = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
  const cells = [];
  for (let i = 0; i < lead; i += 1) cells.push({ blank: true, key: 'b' + i });
  for (let day = 1; day <= total; day += 1) {
    const iso = ymd(year, month, day);
    cells.push({ blank: false, key: iso, ymd: iso, day, weekday: (lead + day - 1) % 7 });
  }
  return cells;
}

/** ¿La campaña cubre la fecha comercial? Su nombre la menciona (el borrador de temporada se llama «Día de la Madre 2027»). */
export function covers(campaign, date) {
  return ACTIVE.concat('completed').includes(campaign.state) && norm(campaign.name).includes(norm(date.name));
}

const audience = (campaign) => {
  const segment = campaign.segment || {};
  return [segment.kind, segment.product_id || 0, segment.category_id || 0].join(':');
};

/** Grupos de dos o más campañas vivas el mismo día para la misma audiencia. */
export function overlaps(campaigns) {
  const groups = new Map();
  campaigns.filter((item) => ACTIVE.includes(item.state)).forEach((item) => {
    const key = bogotaYmd(Date.parse(item.send_at)) + '|' + audience(item);
    groups.set(key, (groups.get(key) || []).concat(item));
  });
  return [...groups.entries()].filter(([, list]) => list.length > 1).map(([key, list]) => ({ day: key.split('|')[0], list }));
}

function longDate(iso) {
  const [year, month, day] = iso.split('-').map(Number);
  const weekday = WEEKDAYS[(new Date(Date.UTC(year, month - 1, day)).getUTCDay() + 6) % 7];
  return weekday + ' ' + day + ' de ' + MONTHS[month - 1];
}

const builderHref = (date) => '#/campanas/nueva?temporada=' + encodeURIComponent(date.key) + '&fecha=' + encodeURIComponent(date.date);

export function Calendar({ config, client }) {
  const calendar = config.calendar && typeof config.calendar === 'object' ? config.calendar : { available: false, reason: 'forbidden', dates: [], holidays: {}, years: [] };
  const today = bogotaYmd();
  const [view, setView] = useState(() => ({ year: Number(today.slice(0, 4)), month: Number(today.slice(5, 7)) - 1 }));
  const [campaigns, setCampaigns] = useState(null);
  const [rules, setRules] = useState(undefined);
  const [error, setError] = useState('');
  const [fatal, setFatal] = useState(null);

  const alive = useRef(true);
  const read = useRef(null);
  const blocked = useRef(null);

  async function load() {
    if (blocked.current) return;
    if (read.current) read.current.abort();
    const mine = new AbortController();
    read.current = mine;
    setError('');
    const [list, cart] = await Promise.allSettled([
      client.get('campaigns', { query: { limit: 100 }, signal: mine.signal }),
      client.get('rules', { signal: mine.signal }),
    ]);
    if (!alive.current || read.current !== mine) return;
    const denied = [list, cart].map((entry) => (entry.status === 'rejected' ? fatalKind(entry.reason) : null)).find(Boolean);
    if (denied) {
      blocked.current = denied;
      setFatal(denied);
      setCampaigns(null);
      return;
    }
    if (list.status === 'fulfilled' && list.value && Array.isArray(list.value.items)) {
      setCampaigns(list.value.items);
    } else {
      if (list.status === 'rejected' && list.reason && list.reason.name === 'AbortError') return;
      setCampaigns(null);
      setError('No se pudieron cargar las campañas. Puedes reintentar.');
    }
    setRules(cart.status === 'fulfilled' && cart.value ? { enabled: Boolean(cart.value.cart_enabled), delay: Number(cart.value.delay_minutes) || 0 } : null);
  }

  useEffect(() => {
    alive.current = true;
    const title = window.document.querySelector('[data-view="campaigns"] h1');
    if (title) title.focus();
    load();
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, []);

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-cmp" data-view="campaigns" data-calendar-view="">
        <FatalState kind={fatal} heading="Calendario de campañas" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  const loaded = campaigns !== null;
  const items = loaded ? campaigns : [];
  const dates = calendar.available && Array.isArray(calendar.dates) ? calendar.dates : [];
  const holidays = calendar.available && calendar.holidays && typeof calendar.holidays === 'object' ? calendar.holidays : {};
  const collisions = overlaps(items);
  const collisionDays = new Map(collisions.map((entry) => [entry.day, entry]));

  // Fechas dentro de su anticipación y todavía sin campaña. Solo se afirma «sin campaña» si las campañas se leyeron.
  const warnings = loaded
    ? dates.filter((date) => date.prepare_from <= today && today < date.date && !items.some((item) => covers(item, date)))
    : [];

  const cells = monthDays(view.year, view.month);
  const first = dates.length ? calendar.years[0] : Number(today.slice(0, 4));
  const last = dates.length ? calendar.years[calendar.years.length - 1] : Number(today.slice(0, 4)) + 1;
  const index = view.year * 12 + view.month;
  const canPrev = index > first * 12;
  const canNext = index < last * 12 + 11;
  const monthKey = view.year + '-' + pad(view.month + 1);
  const monthDates = dates.filter((date) => date.date.startsWith(monthKey));
  const monthCampaigns = items.filter((item) => !HIDDEN.includes(item.state) && bogotaYmd(Date.parse(item.send_at)).startsWith(monthKey));

  function move(delta) {
    const next = new Date(Date.UTC(view.year, view.month + delta, 1));
    const target = { year: next.getUTCFullYear(), month: next.getUTCMonth() };
    setView(target);
  }

  const summary = MONTHS[view.month] + ' ' + view.year + ': '
    + monthDates.length + (monthDates.length === 1 ? ' fecha comercial' : ' fechas comerciales') + ', '
    + (loaded ? monthCampaigns.length + (monthCampaigns.length === 1 ? ' campaña' : ' campañas') : 'campañas sin leer') + '.';

  return (
    <div className="bsc-app__view bsc-aut bsc-cmp bsc-cal" data-view="campaigns" data-calendar-view="">
      <div className="bsc-aut__heading">
        <Heading>Calendario de campañas</Heading>
        <div className="bsc-cmp__actions">
          <a className="bsc-app__button" href="#/campanas" data-to-list="">Ver lista</a>
          <a className="bsc-app__button bsc-app__button--solid" href="#/campanas/nueva" data-new="">Nueva campaña</a>
        </div>
      </div>

      {error ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{error}</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={load}>Reintentar</button>
        </div>
      ) : null}
      {!loaded && !error ? <p className="bsc-app__status" role="status" data-loading="">Cargando campañas…</p> : null}

      {!calendar.available ? (
        <div className="bsc-aut__manual" role="status" data-calendar-off={calendar.reason}>
          {calendar.reason === 'forbidden'
            ? 'Las fechas comerciales las ve quien puede configurar el asistente. Aquí solo se muestran las campañas.'
            : 'No se pudo cargar el calendario comercial. Recarga la página; si sigue igual, avisa a quien administra el sitio.'}
          {calendar.reason === 'forbidden' ? null : <button type="button" className="bsc-app__button" data-reload="" onClick={() => window.location.reload()}>Recargar</button>}
        </div>
      ) : null}

      {warnings.length ? (
        <section className="bsc-cal__alerts" aria-labelledby="bsc-cal-warn" data-warnings="">
          <h2 id="bsc-cal-warn">Fechas próximas sin campaña</h2>
          <ul>
            {warnings.map((date) => (
              <li key={date.key + date.date} data-warning={date.key}>
                <span><strong>{date.name}</strong> es el {longDate(date.date)}. Se prepara con {date.lead_days} días de anticipación y todavía no tiene campaña.</span>
                <a className="bsc-app__button bsc-app__button--solid" href={builderHref(date)} data-prepare={date.key}>Preparar campaña de {date.name}</a>
              </li>
            ))}
          </ul>
        </section>
      ) : null}
      {collisions.length ? (
        <section className="bsc-cal__alerts" aria-labelledby="bsc-cal-over" data-overlaps="">
          <h2 id="bsc-cal-over">Campañas que se solapan</h2>
          <ul>
            {collisions.map((entry) => (
              <li key={entry.day + entry.list[0].id} data-overlap={entry.day}>
                <span>{longDate(entry.day)}: {entry.list.map((item) => item.name).join(' y ')} van a la misma audiencia el mismo día. Una persona recibe como máximo una promoción cada 7 días: la segunda se omite para quien ya recibió la primera.</span>
              </li>
            ))}
          </ul>
        </section>
      ) : null}
      {rules && rules.enabled ? (
        <p className="bsc-aut__hint" data-automation="">Automatización activa: seguimiento de carrito{rules.delay ? ' a los ' + rules.delay + ' minutos' : ''}. Una persona recibe como máximo una promoción cada 7 días entre campañas y automatizaciones.</p>
      ) : null}
      {rules === null && loaded ? <p className="bsc-aut__hint" data-automation-off="">No se pudieron leer las automatizaciones.</p> : null}

      <div className="bsc-cal__bar">
        <button type="button" className="bsc-app__button" data-prev="" aria-label="Mes anterior" disabled={!canPrev} onClick={() => move(-1)}>‹</button>
        <h2 className="bsc-cal__month" data-month="" tabIndex="-1">{MONTHS[view.month] + ' ' + view.year}</h2>
        <button type="button" className="bsc-app__button" data-next="" aria-label="Mes siguiente" disabled={!canNext} onClick={() => move(1)}>›</button>
        <button type="button" className="bsc-app__button" data-today="" onClick={() => { setView({ year: Number(today.slice(0, 4)), month: Number(today.slice(5, 7)) - 1 }); }}>Hoy</button>
      </div>
      <p className="bsc-app__status" role="status" aria-live="polite" data-summary="">{summary}</p>
      <p className="bsc-aut__hint">Las fechas propias todavía no se pueden agregar desde aquí.</p>

      <ol className="bsc-cal__grid" data-grid="" aria-label={'Días de ' + MONTHS[view.month] + ' ' + view.year}>
        {WEEKDAYS.map((name) => <li key={name} className="bsc-cal__head" aria-hidden="true">{name}</li>)}
        {cells.map((cell) => {
          if (cell.blank) return <li key={cell.key} className="bsc-cal__blank" aria-hidden="true" />;
          const commercial = dates.filter((date) => date.date === cell.ymd);
          const holiday = holidays[cell.ymd];
          const here = items.filter((item) => !HIDDEN.includes(item.state) && bogotaYmd(Date.parse(item.send_at)) === cell.ymd);
          const clash = collisionDays.get(cell.ymd);
          const empty = !commercial.length && !holiday && !here.length;
          return (
            <li key={cell.key} className="bsc-cal__day" data-day={cell.ymd} data-empty={empty ? 'true' : 'false'} data-is-today={cell.ymd === today ? 'true' : undefined} aria-current={cell.ymd === today ? 'date' : undefined}>
              <time dateTime={cell.ymd}>
                <span className="bsc-cal__num" aria-hidden="true">{cell.day}</span>
                <span className="bsc-cal__long">{longDate(cell.ymd)}</span>
              </time>
              <ul>
                {holiday ? <li className="bsc-cal__holiday" data-holiday="">Festivo: {holiday}</li> : null}
                {commercial.map((date) => {
                  const covered = items.some((item) => covers(item, date));
                  const warn = warnings.includes(date);
                  const future = cell.ymd > today;
                  return (
                    <li key={date.key} className="bsc-cal__date" data-commercial={date.key} data-warn={warn ? 'true' : 'false'}>
                      <strong>{date.name}</strong>
                      {covered ? <small data-covered="">Con campaña</small> : null}
                      {warn ? <small data-alert="">Falta campaña</small> : null}
                      {!covered && future && loaded ? <a href={builderHref(date)} data-season-link={date.key} aria-label={'Preparar campaña de ' + date.name}>Preparar</a> : null}
                    </li>
                  );
                })}
                {here.map((item) => (
                  <li key={item.id} className="bsc-cal__campaign" data-campaign={item.id} data-state={item.state} data-clash={clash && clash.list.includes(item) ? 'true' : undefined}>
                    <a href={'#/campanas/' + encodeURIComponent(item.id)}>{item.name}</a>
                    <small>{STATES[item.state] || 'Desconocido'}</small>
                    <small data-time="">{clock(item.send_at)} hora de Bogotá</small>
                  </li>
                ))}
                {clash ? <li className="bsc-cal__clash" data-clash-note="">Solapamiento: misma audiencia este día.</li> : null}
              </ul>
            </li>
          );
        })}
      </ol>
      {loaded && !monthCampaigns.length && !monthDates.length ? <p className="bsc-aut__empty" data-month-empty="">No hay campañas ni fechas comerciales en este mes.</p> : null}
    </div>
  );
}

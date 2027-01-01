// Campañas · Resultados de una campaña (ADM17), en `#/campanas/<id>`.
// Fuentes reales: `GET campaigns/{id}` (MKT01: la campaña y su audiencia por estado) y `POST campaigns/{id}/cancel` (detener).
// Fuente propuesta, aún sin servidor: `GET campaigns/{id}/results`, con la forma que calcula `CampaignResults::compute` de MKT10
// (grupos tratado y control, diferencia, significancia) más, si existen, `cost_minor` y `roas_milli`. Si la ruta no responde, la
// pantalla lo dice y ofrece «Reintentar»; no inventa cifras.
// Regla de la ficha: una métrica ausente NO se dibuja como cero («Sin dato»), y una muestra pequeña se marca «No concluyente».
// Pausar y reanudar (CNX02, `POST campaigns/{id}/lifecycle`) se hacen desde el detalle de la lista: la pantalla remite allí. Detener es cancelar.
// Todo texto del servidor entra como texto de React. Cada escritura lleva versión y una clave de idempotencia.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, Modal, createAttempts, fatalKind, when } from '../assistant/common.jsx';

const STATES = { draft: 'Borrador', ready: 'Lista para programar', scheduled: 'Programada', paused: 'En pausa', completed: 'Terminada', cancelled: 'Cancelada', archived: 'Archivada' };
const KINDS = {
  bought_product: 'Compraron un producto',
  bought_category: 'Compraron en una categoría',
  lapsed: 'Sin comprar',
  points_expiring: 'Puntos por vencer',
  asked_not_bought: 'Preguntaron y no compraron',
};
const MEMBERS = [
  ['pending', 'Pendientes'],
  ['scheduled', 'Programadas'],
  ['sent', 'Enviadas'],
  ['skipped', 'Fuera de la audiencia'],
  ['blocked', 'Bloqueadas'],
  ['cancelled', 'Canceladas'],
];
const NO_SOURCE = [
  ['delivered', 'Entregados', 'El canal todavía no informa las entregas.'],
  ['read', 'Leídos', 'El canal todavía no informa las lecturas.'],
  ['replies', 'Respuestas', 'Las respuestas a campañas todavía no se cuentan por campaña.'],
  ['optouts', 'Bajas', 'Las bajas todavía no se atribuyen a una campaña.'],
];
const CANCELABLE = ['draft', 'ready', 'scheduled', 'paused'];
const IGNORED = { invalid: 'inválidas', outside: 'de personas fuera de la audiencia', window: 'fuera de la ventana', repeated: 'repetidas' };
const MIN_GROUP = 30;

const integer = (value) => (Number.isInteger(value) && value >= 0 ? value : null);
const finite = (value) => (typeof value === 'number' && Number.isFinite(value) ? value : null);

const NUMBER = new Intl.NumberFormat('es-CO');
const PERCENT = new Intl.NumberFormat('es-CO', { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 });
const MONEY = new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 });

export const fmt = {
  count: (value) => (integer(value) === null ? null : NUMBER.format(value)),
  percent: (value) => (finite(value) === null ? null : PERCENT.format(value)),
  money: (minor) => (finite(minor) === null ? null : MONEY.format(minor / 100)),
  points: (value) => (finite(value) === null ? null : (value > 0 ? '+' : '') + new Intl.NumberFormat('es-CO', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value * 100) + ' puntos'),
  relative: (value) => (finite(value) === null ? null : (value > 0 ? '+' : '') + PERCENT.format(value)),
};

/** Una métrica: el valor, o «Sin dato» con su motivo. Nunca 0 por ausencia. */
function Metric({ id, label, text, reason }) {
  const missing = text === null || text === undefined;
  return (
    <div className="bsc-res__metric" data-metric={id} data-missing={missing ? 'true' : 'false'}>
      <dt>{label}</dt>
      <dd>
        <strong>{missing ? 'Sin dato' : text}</strong>
        {missing && reason ? <small>{reason}</small> : null}
      </dd>
    </div>
  );
}

function segmentText(segment) {
  if (!segment || !Object.prototype.hasOwnProperty.call(KINDS, segment.kind)) return 'Segmento desconocido';
  return KINDS[segment.kind] + (Number.isInteger(segment.days) ? ' · ' + segment.days + ' días' : '');
}

/** Lectura del resultado frente al control: concluyente, no concluyente (con motivo) o significativo. */
export function verdict(results) {
  if (!results || !results.groups) return null;
  if (results.contaminated || results.reason === 'control_contaminated') {
    return { kind: 'inconclusive', text: 'No concluyente: el grupo de control recibió el mensaje, así que la comparación no es válida.' };
  }
  const t = results.groups.treatment;
  const c = results.groups.control;
  const small = results.reason === 'sample_too_small' || !t || !c || integer(t.size) === null || integer(c.size) === null || t.size < MIN_GROUP || c.size < MIN_GROUP;
  if (small) {
    return { kind: 'inconclusive', text: 'No concluyente: la muestra es pequeña (menos de ' + MIN_GROUP + ' personas por grupo). Las cifras son orientativas.' };
  }
  if (results.significant === true) return { kind: 'significant', text: 'La diferencia frente al control es significativa (95 %).' };
  if (results.significant === false) return { kind: 'flat', text: 'No hay una diferencia significativa frente al control (95 %).' };
  return { kind: 'inconclusive', text: 'No concluyente: el servidor no pudo calcular la significancia.' };
}

function GroupRow({ id, label, group }) {
  const g = group && typeof group === 'object' ? group : {};
  return (
    <tr data-group={id}>
      <th scope="row">{label}</th>
      <td data-label="Personas">{fmt.count(g.size) ?? 'Sin dato'}</td>
      <td data-label="Enviados">{fmt.count(g.sent) ?? 'Sin dato'}</td>
      <td data-label="Compraron">{fmt.count(g.buyers) ?? 'Sin dato'}</td>
      <td data-label="Pedidos">{fmt.count(g.orders) ?? 'Sin dato'}</td>
      <td data-label="Ingresos">{fmt.money(g.revenue) ?? 'Sin dato'}</td>
      <td data-label="Conversión">{fmt.percent(g.conversion) ?? 'Sin dato'}</td>
      <td data-label="Ingreso por persona">{fmt.money(finite(g.revenue_per_person) === null ? null : g.revenue_per_person) ?? 'Sin dato'}</td>
    </tr>
  );
}

export function Results({ config, client, id, focus }) {
  const [campaign, setCampaign] = useState(null);
  const [results, setResults] = useState(null);
  const [resultsError, setResultsError] = useState('');
  const [error, setError] = useState('');
  const [missing, setMissing] = useState(false);
  const [loading, setLoading] = useState(true);
  const [fatal, setFatal] = useState(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(false);

  const attempts = useRef(createAttempts());
  const alive = useRef(true);
  const read = useRef(null);
  const working = useRef(false);
  const blocked = useRef(null);

  function deny(failure) {
    const kind = fatalKind(failure);
    if (!kind) return false;
    blocked.current = kind;
    if (read.current) read.current.abort();
    setCampaign(null);
    setResults(null);
    setConfirming(false);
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
    setResultsError('');
    setMissing(false);
    const path = 'campaigns/' + encodeURIComponent(id);
    const [one, outcome] = await Promise.allSettled([
      client.get(path, { signal: mine.signal }),
      client.get(path + '/results', { signal: mine.signal }),
    ]);
    if (!alive.current || read.current !== mine) return;
    for (const entry of [one, outcome]) {
      if (entry.status === 'rejected' && entry.reason && entry.reason.name === 'AbortError') return;
      if (entry.status === 'rejected' && deny(entry.reason)) return;
    }
    setLoading(false);
    if (one.status === 'fulfilled' && one.value && typeof one.value === 'object' && one.value.id) {
      setCampaign(one.value);
    } else if (one.status === 'rejected' && one.reason && one.reason.status === 404) {
      setCampaign(null);
      setMissing(true);
    } else {
      setCampaign(null);
      setError('No se pudo cargar la campaña. Puedes reintentar.');
    }
    if (outcome.status === 'fulfilled' && outcome.value && typeof outcome.value === 'object' && outcome.value.groups) {
      setResults(outcome.value);
    } else {
      setResults(null);
      const status = outcome.status === 'rejected' && outcome.reason ? outcome.reason.status : 0;
      setResultsError(status === 404
        ? 'El servidor todavía no entrega los resultados frente al grupo de control (ruta no disponible). Puedes reintentar.'
        : 'No se pudieron cargar los resultados frente al grupo de control. Puedes reintentar.');
    }
  }

  useEffect(() => {
    alive.current = true;
    if (focus) {
      const title = window.document.querySelector('[data-view="campaigns"] h1');
      if (title) title.focus();
    }
    load();
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, [id]);

  async function stop() {
    if (!campaign || working.current || blocked.current) return;
    working.current = true;
    setBusy(true);
    const signature = 'cancel:' + campaign.id + ':' + campaign.version;
    try {
      const result = await client.post('campaigns/' + encodeURIComponent(campaign.id) + '/cancel', { version: campaign.version }, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      setConfirming(false);
      working.current = false;
      setNote('Campaña detenida. Los envíos pendientes no saldrán (' + (integer(result.cancelled_jobs) ?? 0) + ' contactos cancelados).');
      await load();
    } catch (failure) {
      setConfirming(false);
      working.current = false;
      if (!alive.current || deny(failure)) return;
      if (failure.status >= 400 && failure.status < 500) attempts.current.release(signature);
      if (failure.status === 409) {
        setNote('La campaña cambió mientras la mirabas. Se recuperó el estado actual; revisa y vuelve a intentar.');
        await load();
      } else {
        setNote('No se pudo detener la campaña. Puedes reintentar.');
      }
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-cmp" data-view="campaigns" data-results-view="">
        <FatalState kind={fatal} heading="Resultados de campaña" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  const members = campaign && campaign.members && typeof campaign.members === 'object' ? campaign.members : {};
  const built = Boolean(campaign && campaign.built_at);
  const reading = results ? verdict(results) : null;
  const t = results && results.groups ? results.groups.treatment : null;
  const c = results && results.groups ? results.groups.control : null;
  const lift = results && results.lift && typeof results.lift === 'object' ? results.lift : {};
  const ignored = results && results.ignored && typeof results.ignored === 'object'
    ? Object.entries(results.ignored).filter(([, value]) => integer(value) > 0)
    : [];
  const cost = results ? finite(results.cost_minor) : null;
  const roas = results ? finite(results.roas_milli) : null;

  return (
    <div className="bsc-app__view bsc-aut bsc-cmp bsc-res" data-view="campaigns" data-results-view="">
      <div className="bsc-aut__heading">
        <Heading>Resultados de campaña</Heading>
        <div className="bsc-cmp__actions">
          <a className="bsc-app__button" href="#/campanas" data-to-list="">Volver a Campañas</a>
        </div>
      </div>

      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{loading ? 'Cargando resultados…' : note}</p>

      {missing ? (
        <div className="bsc-aut__error" role="alert" data-missing-campaign="">
          <p>No se encontró esta campaña en este equipo. También puede ser que el servidor todavía no tenga activas las rutas de campañas.</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={load}>Reintentar</button>
          <a className="bsc-app__button" href="#/campanas">Ver campañas</a>
        </div>
      ) : null}
      {error ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{error}</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={load}>Reintentar</button>
        </div>
      ) : null}

      {campaign ? (
        <section className="bsc-res__summary" aria-labelledby="bsc-res-name" data-summary="">
          <h2 id="bsc-res-name">{campaign.name}</h2>
          <dl className="bsc-cmp__facts">
            <div><dt>Estado</dt><dd data-state-text="">{STATES[campaign.state] || 'Desconocido'}</dd></div>
            <div><dt>Segmento</dt><dd>{segmentText(campaign.segment)}</dd></div>
            <div><dt>Salida</dt><dd>{when(campaign.send_at, 'Sin fecha')}</dd></div>
            <div><dt>Canal</dt><dd>{campaign.channel === 'whatsapp' ? 'WhatsApp' : 'Canal desconocido'}</dd></div>
          </dl>
        </section>
      ) : null}

      {campaign ? (
        <section aria-labelledby="bsc-res-send" data-section="send">
          <h2 id="bsc-res-send">Envío</h2>
          <dl className="bsc-res__metrics">
            <Metric id="audience" label="Audiencia" text={built ? fmt.count(campaign.audience_size) : null} reason="La audiencia todavía no se armó." />
            {MEMBERS.filter(([key]) => integer(members[key]) !== null).map(([key, label]) => (
              <Metric key={key} id={key} label={label} text={fmt.count(members[key])} />
            ))}
            {NO_SOURCE.map(([key, label, reason]) => <Metric key={key} id={key} label={label} text={null} reason={reason} />)}
          </dl>
          {Object.keys(members).length === 0 ? <p className="bsc-aut__hint" data-no-members="">El servidor no informa personas por estado para esta campaña.</p> : null}
        </section>
      ) : null}

      {campaign ? (
        <section aria-labelledby="bsc-res-control" data-section="control">
          <h2 id="bsc-res-control">Frente al grupo de control</h2>
          {resultsError ? (
            <div className="bsc-aut__error" role="alert" data-results-error="">
              <p>{resultsError}</p>
              <button type="button" className="bsc-app__button" data-retry-results="" onClick={load}>Reintentar</button>
            </div>
          ) : null}
          {results ? (
            <div data-results="">
              {reading ? <p className="bsc-res__verdict" data-verdict={reading.kind} role="status">{reading.text}</p> : null}
              <div className="bsc-aut__list">
                <table>
                  <thead>
                    <tr>{['Grupo', 'Personas', 'Enviados', 'Compraron', 'Pedidos', 'Ingresos', 'Conversión', 'Ingreso por persona'].map((title) => <th scope="col" key={title}>{title}</th>)}</tr>
                  </thead>
                  <tbody>
                    <GroupRow id="treatment" label="Recibieron la campaña" group={t} />
                    <GroupRow id="control" label="Grupo de control" group={c} />
                  </tbody>
                </table>
              </div>
              <dl className="bsc-res__metrics" data-lift="">
                <Metric id="lift-conversion" label="Diferencia de conversión" text={fmt.points(lift.conversion_points)} reason="Hace falta al menos una persona en cada grupo." />
                <Metric id="lift-relative" label="Diferencia relativa" text={fmt.relative(lift.conversion_relative)} reason="El control no tuvo compras: no hay base para comparar." />
                <Metric id="lift-revenue" label="Ingreso por persona frente al control" text={finite(lift.revenue_per_person) === null ? null : (lift.revenue_per_person > 0 ? '+' : '') + fmt.money(lift.revenue_per_person)} reason="Hace falta al menos una persona en cada grupo." />
              </dl>
              {ignored.length ? (
                <p className="bsc-aut__hint" data-ignored="">Compras descartadas: {ignored.map(([key, value]) => value + ' ' + (IGNORED[key] || 'por otro motivo')).join(', ')}.</p>
              ) : null}
            </div>
          ) : null}
        </section>
      ) : null}

      {campaign ? (
        <section aria-labelledby="bsc-res-cost" data-section="cost">
          <h2 id="bsc-res-cost">Costo y retorno</h2>
          <dl className="bsc-res__metrics">
            <Metric id="cost" label="Costo" text={fmt.money(cost)} reason="El costo por campaña todavía no se calcula." />
            <Metric id="roas" label="Retorno" text={roas === null ? null : new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 }).format(roas / 1000) + ' veces el costo'} reason="Sin costo no hay retorno que calcular." />
          </dl>
        </section>
      ) : null}

      {campaign ? (
        <section aria-labelledby="bsc-res-actions" data-section="actions">
          <h2 id="bsc-res-actions">Pausar y detener</h2>
          <p className="bsc-aut__hint" data-pause-note="">Pausar no está disponible en esta pantalla: se hace desde el detalle de la campaña, en la lista. Detener la cancela del todo.</p>
          {CANCELABLE.includes(campaign.state)
            ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-stop="" disabled={busy} onClick={() => setConfirming(true)}>Detener campaña</button>
            : <p className="bsc-aut__hint" data-stop-off="">Esta campaña ya está {{ cancelled: 'cancelada', archived: 'archivada' }[campaign.state] || 'terminada'}: no hay envíos que detener.</p>}
        </section>
      ) : null}

      <Modal open={confirming} onCancel={() => { if (!working.current) setConfirming(false); }} labelledBy="bsc-res-confirm" className="bsc-aut__dialog" focus="[data-keep]">
        {confirming && campaign ? (
          <div data-confirm="">
            <h2 id="bsc-res-confirm">¿Detener esta campaña?</h2>
            <p>{campaign.name + '. Los envíos pendientes no saldrán y no se puede deshacer.'}</p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-keep="" disabled={busy} onClick={() => setConfirming(false)}>Conservar</button>
              <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-go="" disabled={busy} onClick={stop}>Detener campaña</button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  );
}

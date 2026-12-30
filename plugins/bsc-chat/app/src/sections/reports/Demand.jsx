// Demanda perdida y objeciones (NEG09), en `#/reportes/demanda`.
// Fuente: `GET demand/lost?from&until&days&channel` y `GET demand/objections?from&until&days` (descriptor `routes/demand.php`),
// que devuelven `{ periods: [...] }` con `LostDemand` y `ObjectionReport`. Solo cifras agregadas: ningún texto de clientes.
// Regla de la ficha: un período sin datos no se dibuja como cero. «Sin dato» es que no hubo hechos, «Oculto» es que BI10 o BI12
// ocultaron un grupo pequeño, un cero real es 0. Si hay productos ocultos, el total visible es «N o más». Una muestra pequeña se avisa.
// Todo texto del servidor entra como texto de React.
import { createElement, Fragment, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, fatalKind } from '../assistant/common.jsx';
import { ViewNav } from '../../shell/Nav.jsx';
import { Reports, KINDS, bogota, checkPeriod } from './Reports.jsx';

const NUMBER = new Intl.NumberFormat('es-CO');
const SPANS = [7, 14, 28];
const MAX_PERIODS = 13;
const TOPICS = { price: 'Precio', stock: 'Existencias', shipping: 'Envío', payment: 'Medios de pago', product: 'Producto', other: 'Otro' };
const CHANNELS = [
  { id: 'total', label: 'Ambos canales' },
  { id: 'whatsapp', label: 'WhatsApp' },
  { id: 'instagram', label: 'Instagram' },
];
const STATUS = {
  no_data: 'Sin hechos en este período.',
  suppressed: 'Hay productos pedidos, pero con pocos casos: se ocultan para proteger a las clientas.',
  none_missed: 'Hubo conversaciones y ningún producto quedó sin existencias.',
  no_labels: 'Hubo conversaciones de compra, pero ninguna con objeción etiquetada.',
};

const integer = (value) => (Number.isInteger(value) ? value : null);
const count = (value) => (integer(value) === null ? null : NUMBER.format(value));
const percent = (milli) => (integer(milli) === null ? null : new Intl.NumberFormat('es-CO', { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(milli / 10) + ' %');

/** Nombre legible de un identificador de producto del reporte (`p123` producto, `v456` variación). */
export function productName(sku) {
  const text = typeof sku === 'string' ? sku : '';
  if (/^p\d+$/.test(text)) return 'Producto ' + text.slice(1);
  if (/^v\d+$/.test(text)) return 'Variación ' + text.slice(1);
  return 'Producto sin identificar';
}

/** Cuántos períodos saldrían de un rango, para avisar antes de pedir. */
export function periodCount(from, until, days) {
  const span = (Date.parse(until + 'T00:00:00Z') - Date.parse(from + 'T00:00:00Z')) / 86400000;
  return Math.ceil(span / days);
}

function validPeriods(body, kind) {
  if (!body || !Array.isArray(body.periods) || body.periods.length === 0 || body.periods.length > MAX_PERIODS) return false;
  return body.periods.every((item) => item && typeof item === 'object' && item.period && typeof item.period.from === 'string' && typeof item.period.until === 'string' && typeof item.status === 'string'
    && (kind === 'lost' ? Array.isArray(item.items) : Array.isArray(item.topics)));
}

function Value({ text, reason }) {
  const missing = text === null || text === undefined || text === 'Sin dato' || text === 'Oculto';
  const shown = text === null || text === undefined ? 'Sin dato' : text;
  return (
    <span className="bsc-rep__value" data-missing={missing ? 'true' : 'false'}>
      {shown}
      {missing && reason ? <small>{reason}</small> : null}
    </span>
  );
}

/** Cifra de un período de demanda perdida: «Sin dato», «Oculto», 0 real o «N o más». */
export function lostText(item) {
  if (item.status === 'no_data') return 'Sin dato';
  if (item.status === 'suppressed') return 'Oculto';
  const text = count(item.total);
  if (text === null) return 'Sin dato';
  return item.lower_bound === true ? text + ' o más' : text;
}

/** Cifra de un período de objeciones: episodios con etiqueta no es lo mismo que episodios del período. */
export function objectionText(item) {
  if (item.status === 'no_data') return 'Sin dato';
  if (item.status === 'suppressed') return 'Oculto';
  const text = count(item.episodes);
  return text === null ? 'Sin dato' : text;
}

const label = (item) => item.period.from + ' a ' + item.period.until;

function Periods({ lost, objections, picked, onPick }) {
  const rows = (lost || objections).map((entry, index) => ({
    index,
    period: label(entry),
    lost: lost ? lost[index] : null,
    objection: objections ? objections[index] : null,
  }));
  return (
    <div className="bsc-aut__list bsc-rep__table bsc-dem__periods" data-table="periods">
      <table>
        <caption>Períodos (cada uno por separado)</caption>
        <thead>
          <tr>
            <th scope="col">Período</th>
            {lost ? <th scope="col">Chats sin existencias</th> : null}
            {objections ? <th scope="col">Conversaciones de compra</th> : null}
            <th scope="col"><span className="bsc-app__sr">Detalle</span></th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.period} data-period={row.period} aria-current={picked === row.index ? 'true' : undefined}>
              <th scope="row">{row.period}</th>
              {lost ? <td data-label="Chats sin existencias"><Value text={lostText(row.lost)} reason={row.lost.status === 'no_data' ? STATUS.no_data : null} />{row.lost.small ? <small className="bsc-dem__small" data-small="">muestra pequeña</small> : null}</td> : null}
              {objections ? <td data-label="Conversaciones de compra"><Value text={row.objection.status === 'no_data' ? 'Sin dato' : count(row.objection.episodes)} />{row.objection.small ? <small className="bsc-dem__small" data-small="">muestra pequeña</small> : null}</td> : null}
              <td data-label=""><button type="button" className="bsc-app__button" data-pick={row.index} aria-pressed={picked === row.index ? 'true' : 'false'} onClick={() => onPick(row.index)}>Ver</button></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function LostDetail({ item }) {
  const note = STATUS[item.status];
  return (
    <section className="bsc-dem__block" aria-label="Productos sin existencias" data-detail="lost" data-status-code={item.status}>
      <h2>Productos pedidos sin existencias · {label(item)}</h2>
      {note ? <p className="bsc-rep__gap" role="note" data-gap={item.status}>{note}</p> : null}
      {item.small ? <p className="bsc-aut__hint" role="note" data-note="small">Muestra pequeña: léela como una pista, no como una conclusión.</p> : null}
      {item.lower_bound ? <p className="bsc-aut__hint" role="note" data-note="hidden">{(count(item.hidden) || 'Algunos') + ' producto(s) con pocos casos no se nombran: el total es un mínimo.'}</p> : null}
      {item.items.length ? (
        <div className="bsc-aut__list bsc-rep__table" data-table="lost">
          <table>
            <caption>Más consultados sin existencias (chats distintos, no mensajes)</caption>
            <thead><tr><th scope="col">Producto</th><th scope="col">Chats sin existencias</th><th scope="col">Chats que preguntaron</th><th scope="col">Participación</th></tr></thead>
            <tbody>
              {item.items.map((row) => (
                <tr key={row.sku} data-sku={row.sku}>
                  <th scope="row">{productName(row.sku)}</th>
                  <td data-label="Chats sin existencias"><Value text={count(row.missed)} /></td>
                  <td data-label="Chats que preguntaron"><Value text={count(row.asked)} /></td>
                  <td data-label="Participación"><Value text={percent(row.share_milli)} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </section>
  );
}

function ObjectionDetail({ item }) {
  const note = STATUS[item.status];
  return (
    <section className="bsc-dem__block" aria-label="Objeciones" data-detail="objections" data-status-code={item.status}>
      <h2>Objeciones más frecuentes · {label(item)}</h2>
      {note ? <p className="bsc-rep__gap" role="note" data-gap={item.status}>{note}</p> : null}
      {item.small ? <p className="bsc-aut__hint" role="note" data-note="small">Muestra pequeña: léela como una pista, no como una conclusión.</p> : null}
      {Number.isInteger(item.rejected) && item.rejected > 0 ? <p className="bsc-aut__hint" role="note" data-note="rejected">{count(item.rejected) + ' etiqueta(s) fuera de la lista de temas se descartaron.'}</p> : null}
      {item.topics.length ? (
        <div className="bsc-aut__list bsc-rep__table" data-table="objections">
          <table>
            <caption>Temas (solo conversaciones de compra con más de siete días)</caption>
            <thead><tr><th scope="col">Tema</th><th scope="col">Conversaciones</th><th scope="col">Terminaron en pedido</th><th scope="col">Proporción</th></tr></thead>
            <tbody>
              {item.topics.map((row) => (
                <tr key={row.topic} data-topic={row.topic}>
                  <th scope="row">{TOPICS[row.topic] || 'Otro'}</th>
                  <td data-label="Conversaciones"><Value text={count(row.episodes) === null ? 'Oculto' : count(row.episodes)} /></td>
                  <td data-label="Terminaron en pedido"><Value text={count(row.converted) === null ? 'Oculto' : count(row.converted)} /></td>
                  <td data-label="Proporción"><Value text={percent(row.converted_milli) === null ? 'Oculto' : percent(row.converted_milli)} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </section>
  );
}

export function Demand({ config, client }) {
  const [from, setFrom] = useState(() => bogota(-34));
  const [until, setUntil] = useState(() => bogota(1));
  const [days, setDays] = useState(7);
  const [channel, setChannel] = useState('total');
  const [lost, setLost] = useState(null);
  const [objections, setObjections] = useState(null);
  const [failed, setFailed] = useState({ lost: '', objections: '' });
  const [loading, setLoading] = useState(true);
  const [fatal, setFatal] = useState(null);
  const [picked, setPicked] = useState(null);
  const [tick, setTick] = useState(0);

  const read = useRef(null);
  const blocked = useRef(null);
  const alive = useRef(true);
  const sent = useRef(0);

  const invalid = checkPeriod(from, until) || (periodCount(from, until, days) > MAX_PERIODS ? 'Con ese tamaño salen más de ' + MAX_PERIODS + ' períodos: elige períodos más largos.' : '');

  useEffect(() => {
    alive.current = true;
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, []);

  useEffect(() => {
    if (blocked.current) return undefined;
    if (read.current) read.current.abort();
    setLost(null);
    setObjections(null);
    setFailed({ lost: '', objections: '' });
    setPicked(null);
    if (invalid) {
      setLoading(false);
      return undefined;
    }
    const mine = new AbortController();
    read.current = mine;
    const ticket = ++sent.current;
    setLoading(true);
    const base = { from, until, days };
    const withChannel = channel === 'total' ? base : { ...base, channel };
    const ask = (kind, path, query) => client.get(path, { query, signal: mine.signal }).then((body) => {
      if (!validPeriods(body, kind)) throw new Error('invalid');
      return body.periods;
    });
    Promise.allSettled([ask('lost', 'demand/lost', withChannel), ask('objections', 'demand/objections', base)]).then((results) => {
      if (!alive.current || read.current !== mine || ticket !== sent.current) return;
      const aborted = results.some((result) => result.status === 'rejected' && result.reason && result.reason.name === 'AbortError');
      if (aborted) return;
      for (const result of results) {
        const found = result.status === 'rejected' ? fatalKind(result.reason) : null;
        if (found) {
          blocked.current = found;
          setFatal(found);
          setLoading(false);
          return;
        }
      }
      const text = (result) => {
        if (result.status === 'fulfilled') return '';
        const status = result.reason && result.reason.status;
        if (status === 404) return 'El servidor todavía no tiene activa esta parte. Puedes reintentar.';
        if (status === 400) return 'El servidor no aceptó este período o canal. Revisa los filtros.';
        return 'No se pudo cargar. Puedes reintentar.';
      };
      const a = results[0].status === 'fulfilled' ? results[0].value : null;
      const b = results[1].status === 'fulfilled' ? results[1].value : null;
      setLost(a);
      setObjections(b);
      setFailed({ lost: text(results[0]), objections: text(results[1]) });
      const source = a || b;
      let last = source ? source.length - 1 : null;
      if (source) {
        for (let index = source.length - 1; index >= 0; index -= 1) {
          if ((a && a[index].status !== 'no_data') || (b && b[index].status !== 'no_data')) { last = index; break; }
        }
      }
      setPicked(last);
      setLoading(false);
    });
    return () => mine.abort();
  }, [from, until, days, channel, tick]);

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-rep bsc-dem" data-view="demand">
        <FatalState kind={fatal} heading="Demanda perdida y objeciones" config={config} forbidden="Tu permiso de reportes fue retirado." />
      </div>
    );
  }

  const failures = [failed.lost && ['lost', 'Demanda perdida', failed.lost], failed.objections && ['objections', 'Objeciones', failed.objections]].filter(Boolean);
  const ready = Boolean(lost || objections);

  return (
    <div className="bsc-app__view bsc-aut bsc-rep bsc-dem" data-view="demand">
      <div className="bsc-aut__heading">
        <Heading>Demanda perdida y objeciones</Heading>
        <a className="bsc-app__button" href="#/reportes" data-back="">Reportes</a>
      </div>
      <p className="bsc-aut__hint">Lo que las clientas piden y no hay, y lo que más las frena. Solo cifras agregadas: nunca verás textos de clientas aquí.</p>

      <form className="bsc-aut__filters bsc-rep__filters" data-filters="" onSubmit={(event) => event.preventDefault()}>
        <label><span>Desde</span><input type="date" value={from} data-from="" max={until} onChange={(event) => setFrom(event.target.value)} /></label>
        <label><span>Hasta (sin incluir)</span><input type="date" value={until} data-until="" onChange={(event) => setUntil(event.target.value)} /></label>
        <fieldset className="bsc-rep__channels">
          <legend>Tamaño del período</legend>
          {SPANS.map((span) => (
            <label key={span}><input type="radio" name="span" value={span} checked={days === span} onChange={() => setDays(span)} />{span} días</label>
          ))}
        </fieldset>
        <fieldset className="bsc-rep__channels">
          <legend>Canal (demanda perdida)</legend>
          {CHANNELS.map((entry) => (
            <label key={entry.id}><input type="radio" name="channel" value={entry.id} checked={channel === entry.id} onChange={() => setChannel(entry.id)} />{entry.label}</label>
          ))}
        </fieldset>
      </form>
      <p className="bsc-aut__hint" data-channel-note="">Las objeciones se miden en WhatsApp e Instagram juntos: el canal no las filtra.</p>
      {invalid ? <p className="bsc-aut__error" role="alert" data-period-error="">{invalid}</p> : null}

      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{loading && !invalid ? 'Cargando…' : ''}</p>

      {failures.map(([key, title, text]) => (
        <div className="bsc-aut__error" role="alert" data-error={key} key={key}>
          <p><strong>{title}:</strong> {text}</p>
          <button type="button" className="bsc-app__button" data-retry={key} onClick={() => setTick((value) => value + 1)}>Reintentar</button>
        </div>
      ))}

      {ready ? (
        <section aria-label="Resultado" data-report="demand">
          <p className="bsc-aut__hint" data-fresh="">Horas de Bogotá. Una semana sin hechos aparece como «Sin dato», nunca como cero.</p>
          <Periods lost={lost} objections={objections} picked={picked} onPick={setPicked} />
          {picked !== null && lost && lost[picked] ? <LostDetail item={lost[picked]} /> : null}
          {picked !== null && objections && objections[picked] ? <ObjectionDetail item={objections[picked]} /> : null}
        </section>
      ) : null}
    </div>
  );
}

/** `#/reportes` es el panel de reportes; `#/reportes/demanda` es esta pantalla. */
export function ReportsArea(props) {
  const path = (props.route && props.route.path) || '';
  const current = KINDS.find((item) => item.href === '#' + path) || KINDS[0];
  return (
    <>
      <ViewNav title="Informes" items={KINDS} current={current.id} label="Informe" />
      {current.id === 'demand'
        ? <Demand config={props.config} client={props.client} />
        : <Reports config={props.config} client={props.client} index={props.index} kind={current.id} />}
    </>
  );
}

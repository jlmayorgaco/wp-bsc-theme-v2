// Reportes · campañas, día y hora de pago, productos, atención y comentarios (BI11), en `#/reportes`.
// Fuente: `GET reports/{kind}?from&until&channel` (BI10, contrato docs/chat-bsc/reportes.openapi.yaml), con el bloque `panel` que añaden
// `CampaignReport` y `ConversationReport` cuando el controlador los usa; sin ese bloque la pantalla deduce los mismos vacíos.
// Regla de la ficha: sin datos, sin acceso, sincronización atrasada o costo faltante NO se dibujan como cero. Un valor que no llega es
// «Sin dato»; un grupo pequeño es «Oculto»; un cero real es 0. Cobros, líneas, episodios y gasto van en tablas distintas.
// Cada cambio de filtro cancela la carga anterior. La exportación CSV es agregada y exige permiso de configurar.
// Todo texto del servidor entra como texto de React.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, fatalKind } from '../assistant/common.jsx';

import { Icon } from '../../shell/InboxControls.jsx';
import { sectionHref } from '../../router.js';

export const KINDS = [
  ['campaigns', 'Campañas', '/reportes', 'campaigns'],
  ['hours', 'Día y hora', '/reportes/horas', 'clock'],
  ['products', 'Productos', '/reportes/productos', 'bag'],
  ['service', 'Atención', '/reportes/atencion', 'people'],
  ['comments', 'Comentarios', '/reportes/comentarios', 'messages'],
  ['demand', 'Demanda perdida', '/reportes/demanda', 'chart'],
].map(([id, text, path, icon]) => ({ id, text, href: '#' + path, icon, attrs: id === 'demand' ? { 'data-to-demand': '' } : { 'data-kind': id } }));

const dateFormat = new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });

function periodLabel(from, until) {
  // La API recibe el límite superior exclusivo. En el resumen mostramos el último día incluido.
  return dateFormat.format(Date.parse(from)) + ' – ' + dateFormat.format(Date.parse(until) - 86400000);
}

function reportExplanation(gaps) {
  if (gaps.includes('stale')) return 'Actualización atrasada · Ver detalles';
  if (gaps.includes('no_facts')) return 'Sin datos registrados · Ver detalles';
  if (gaps.includes('suppressed')) return 'Algunas cifras están ocultas · Ver detalles';
  if (gaps.includes('spend_missing')) return 'Falta parte del gasto · Ver detalles';
  if (gaps.includes('partial_period') || gaps.includes('provisional')) return 'Resultados provisionales · Ver detalles';
  return 'Cómo se calculan estas cifras';
}

const CHANNELS = [
  { id: 'total', label: 'Total' },
  { id: 'whatsapp', label: 'WhatsApp' },
  { id: 'instagram', label: 'Instagram' },
];
const GAPS = {
  no_facts: 'Todavía no hay hechos asentados en este período: las cifras no están disponibles (no son cero).',
  stale: 'La sincronización va atrasada: las cifras pueden no incluir lo más reciente.',
  suppressed: 'Hay cifras ocultas porque el grupo es pequeño. Se muestran como «Oculto», no como cero.',
  no_data: 'No hubo casos en este período.',
  few_samples: 'Hay pocas muestras para calcular el P90; se muestra «Sin dato».',
  partial_period: 'El último día todavía no termina; sus cifras están incompletas.',
  no_ads: 'No hay anuncios con gasto registrado en este período.',
  spend_missing: 'Falta el gasto de algún anuncio: su costo y su ROAS se muestran como «Sin dato» y no entran en el ROAS total.',
  no_coverage: 'No hay pedidos para calcular la cobertura de la atribución.',
  provisional: 'El retorno es provisional: aún puede cambiar dentro de la ventana de atribución.',
};
const NOTES = {
  comments_are_not_chats: 'Los comentarios no son chats: se cuentan aparte y no se suman a las conversaciones ni a su tiempo de atención.',
  chats_only: 'Solo chats de WhatsApp e Instagram.',
  percentiles: 'El P90 se calcula sobre las muestras de cada grupo; nunca se promedia entre canales.',
  partial_weeks: 'Las semanas incompletas se dividen por los días completos que hubo.',
  lines_not_chats: 'Cuenta líneas de pedido y preguntas por producto, no chats.',
  currencies_apart: 'Las monedas nunca se suman.',
  roas_basis: 'El ROAS usa solo los anuncios con gasto y moneda coincidente.',
  spend_apart: 'Gasto (anuncios), cobros (pedidos) y chats (episodios) vienen de fuentes distintas y no se mezclan.',
};
const REASONS = {
  no_data: 'Sin gasto registrado',
  zero_spend: 'Gasto en cero',
  currency_mismatch: 'Moneda distinta al gasto',
  suppressed: 'Oculto: grupo pequeño',
  mixed_destinations: 'Destinos mezclados',
  unknown_destination: 'Destino desconocido',
};
const DAYS = { d1: 'Lunes', d2: 'Martes', d3: 'Miércoles', d4: 'Jueves', d5: 'Viernes', d6: 'Sábado', d7: 'Domingo' };
const METRICS = { first_useful: 'Primera respuesta útil', bot: 'Respuesta del bot', handoff: 'Traspaso a asesora', resolution: 'Resolución' };
const PURPOSES = { purchase: 'Compra', support: 'Soporte', comment: 'Comentario', other: 'Otro' };
const NUMBER = new Intl.NumberFormat('es-CO');
const DEFAULT_NOTES = {
  campaigns: ['roas_basis', 'currencies_apart', 'spend_apart'],
  hours: ['chats_only', 'partial_weeks'],
  products: ['lines_not_chats', 'currencies_apart'],
  service: ['chats_only', 'percentiles'],
  comments: ['comments_are_not_chats'],
};
const MAX_DAYS = 92;

const integer = (value) => (Number.isInteger(value) ? value : null);
const count = (value) => (integer(value) === null ? null : NUMBER.format(value));
const channelName = (key) => ({ whatsapp: 'WhatsApp', instagram: 'Instagram' }[key] || 'Otro canal');

export const money = (minor, currency) => {
  if (integer(minor) === null || typeof currency !== 'string' || !/^[A-Z]{3}$/.test(currency)) return null;
  try {
    return new Intl.NumberFormat('es-CO', { style: 'currency', currency, maximumFractionDigits: currency === 'COP' ? 0 : 2 }).format(minor / 100);
  } catch (error) {
    return null;
  }
};
export const ratio = (milli) => (integer(milli) === null ? null : new Intl.NumberFormat('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(milli / 1000) + '×');
export function duration(ms) {
  if (integer(ms) === null || ms < 0) return null;
  if (ms < 1000) return ms + ' ms';
  const seconds = Math.round(ms / 1000);
  if (seconds < 60) return seconds + ' s';
  const minutes = Math.round(seconds / 60);
  if (minutes < 90) return minutes + ' min';
  const hours = Math.round((minutes / 60) * 10) / 10;
  return new Intl.NumberFormat('es-CO').format(hours) + ' h';
}

/** Fecha de Bogotá `Y-m-d`, con un desplazamiento en días. */
export function bogota(offsetDays = 0, now = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
  const date = new Date(parts + 'T00:00:00Z');
  date.setUTCDate(date.getUTCDate() + offsetDays);
  return date.toISOString().slice(0, 10);
}

/** Valida el período; devuelve el motivo en palabras o '' si es válido. */
export function checkPeriod(from, until, now = new Date()) {
  const day = /^\d{4}-\d{2}-\d{2}$/;
  if (!day.test(from) || !day.test(until)) return 'Elige las dos fechas.';
  const a = Date.parse(from + 'T00:00:00Z');
  const b = Date.parse(until + 'T00:00:00Z');
  if (Number.isNaN(a) || Number.isNaN(b)) return 'Elige fechas válidas.';
  if (b <= a) return 'La fecha final debe ser posterior a la inicial.';
  if ((b - a) / 86400000 > MAX_DAYS) return 'El período admite hasta ' + MAX_DAYS + ' días.';
  if (until > bogota(1, now)) return 'La fecha final no puede pasar de mañana.';
  return '';
}

/** Cuerpo principal de cada reporte: ruta del recuento que dice si hubo casos. */
const COUNT = { service: ['metrics', 'first_useful', 'total', 'n'], hours: ['starts', 'total', 'n'], products: ['totals', 'events'], comments: ['created', 'total', 'n'] };

/** Vacíos del reporte: los del servidor si vienen, o los mismos deducidos de sus cifras (misma regla que CampaignReport y ConversationReport). */
export function gapsOf(report) {
  if (report && report.panel && Array.isArray(report.panel.gaps)) return report.panel.gaps.filter((code) => typeof code === 'string');
  const gaps = [];
  if (!report) return gaps;
  const fresh = report.freshness || {};
  const data = report.data || {};
  if (fresh.newest_fact_at === null || fresh.newest_fact_at === undefined) gaps.push('no_facts');
  else if (fresh.stale === true) gaps.push('stale');
  if (report.kind === 'campaigns') {
    const ads = Array.isArray(data.ads) ? data.ads : [];
    const totals = Array.isArray(data.totals) ? data.totals : [];
    if (ads.length === 0) gaps.push('no_ads');
    if (ads.some((ad) => (ad.spend_minor === null || ad.spend_minor === undefined) && ad.suppressed !== true) || totals.some((row) => row.ads_without_spend > 0)) gaps.push('spend_missing');
    if (ads.concat(totals).some((row) => row.suppressed === true)) gaps.push('suppressed');
    if (!data.method || !Number.isInteger(data.method.coverage_pct)) gaps.push('no_coverage');
    if (data.provisional === true) gaps.push('provisional');
  } else if (COUNT[report.kind]) {
    let count = data;
    COUNT[report.kind].forEach((step) => { count = count && typeof count === 'object' && step in count ? count[step] : null; });
    if (count === null) gaps.push('suppressed');
    else if (count === 0 && !gaps.includes('no_facts')) gaps.push('no_data');
    if (report.kind === 'service' && Object.values(data.metrics || {}).some((metric) => metric && metric.total && metric.total.percentile_reason === 'few_samples')) gaps.push('few_samples');
  }
  if (report.period && report.period.partial === true) gaps.push('partial_period');
  return gaps;
}

/** Texto de una celda `{n, suppressed}`: el número, «Oculto» o «Sin dato». Nunca 0 por ausencia. */
function cellText(cell, field = 'n', format = count) {
  if (!cell || typeof cell !== 'object') return 'Sin dato';
  if (cell.suppressed === true) return 'Oculto';
  const text = format(cell[field]);
  return text === null ? 'Sin dato' : text;
}
const flag = (text) => (text === 'Sin dato' || text === 'Oculto' ? 'true' : 'false');

function Value({ text, reason }) {
  const missing = text === null || text === undefined || text === 'Sin dato' || text === 'Oculto';
  const shown = text === null || text === undefined ? 'Sin dato' : text;
  return (
    <span className="bsc-rep__value" data-missing={missing ? 'true' : 'false'}>
      {shown}
      {missing && reason && shown === 'Sin dato' ? <small>{reason}</small> : null}
    </span>
  );
}

function Table({ caption, head, children, id }) {
  return (
    <div className="bsc-aut__list bsc-rep__table" data-table={id}>
      <table>
        <caption>{caption}</caption>
        <thead><tr>{head.map((title) => <th scope="col" key={title}>{title}</th>)}</tr></thead>
        <tbody>{children}</tbody>
      </table>
    </div>
  );
}

function Coverage({ value }) {
  return (
    <dl className="bsc-res__metrics" data-coverage="">
      <div className="bsc-res__metric" data-metric="coverage" data-missing={value === null ? 'true' : 'false'}>
        <dt>Cobertura de la atribución</dt>
        <dd><Value text={value === null ? null : value + ' %'} reason="No hay pedidos para medirla." /></dd>
      </div>
    </dl>
  );
}

function Campaigns({ report }) {
  const data = report.data || {};
  const totals = Array.isArray(data.totals) ? data.totals : [];
  const ads = Array.isArray(data.ads) ? data.ads : [];
  const coverage = data.method && Number.isInteger(data.method.coverage_pct) ? data.method.coverage_pct : null;
  return (
    <div data-kind-view="campaigns">
      <Coverage value={coverage} />
      {totals.length ? totals.map((row) => (
        <section key={row.currency} aria-label={'Totales en ' + row.currency} data-currency={row.currency}>
          <h3>{row.currency}</h3>
          <dl className="bsc-res__metrics">
            <div className="bsc-res__metric" data-metric="spend" data-missing={row.suppressed || integer(row.spend_minor) === null ? 'true' : 'false'}><dt>Gasto</dt><dd><Value text={row.suppressed ? 'Oculto' : money(row.spend_minor, row.currency)} /></dd></div>
            <div className="bsc-res__metric" data-metric="net" data-missing={row.suppressed || integer(row.linked_net_minor) === null ? 'true' : 'false'}><dt>Neto vinculado</dt><dd><Value text={row.suppressed ? 'Oculto' : money(row.linked_net_minor, row.currency)} /></dd></div>
            <div className="bsc-res__metric" data-metric="roas" data-missing={row.suppressed || integer(row.roas_milli) === null ? 'true' : 'false'}><dt>ROAS</dt><dd><Value text={row.suppressed ? 'Oculto' : ratio(row.roas_milli)} reason="Sin gasto con base de cálculo." /></dd></div>
            <div className="bsc-res__metric" data-metric="orders" data-missing={row.suppressed || integer(row.linked_orders) === null ? 'true' : 'false'}><dt>Pedidos vinculados</dt><dd><Value text={row.suppressed ? 'Oculto' : count(row.linked_orders)} /></dd></div>
          </dl>
          {integer(row.ads_without_spend) > 0 ? <p className="bsc-aut__hint" data-no-spend="">{row.ads_without_spend} {row.ads_without_spend === 1 ? 'anuncio sin gasto registrado' : 'anuncios sin gasto registrado'}: no entran en el ROAS.</p> : null}
        </section>
      )) : null}
      {ads.length ? (
        <Table id="ads" caption="Anuncios (gasto y retorno por anuncio)" head={['Anuncio', 'Campaña', 'Moneda', 'Gasto', 'Pedidos', 'Neto', 'ROAS']}>
          {ads.map((ad) => {
            const hidden = ad.suppressed === true;
            const reason = ad.roas_reason ? REASONS[ad.roas_reason] || 'Sin dato' : null;
            return (
              <tr key={String(ad.ad_id)} data-ad={String(ad.ad_id)}>
                <th scope="row">{'#' + String(ad.ad_id)}</th>
                <td data-label="Campaña">{String(ad.campaign_id || '')}</td>
                <td data-label="Moneda">{ad.currency || 'Sin dato'}</td>
                <td data-label="Gasto" data-cell="spend"><Value text={money(ad.spend_minor, ad.currency)} reason={ad.roas_reason === 'no_data' ? REASONS.no_data : null} /></td>
                <td data-label="Pedidos" data-cell="orders"><Value text={hidden ? 'Oculto' : count(ad.orders)} /></td>
                <td data-label="Neto" data-cell="net"><Value text={hidden ? 'Oculto' : money(ad.net_minor, ad.currency)} /></td>
                <td data-label="ROAS" data-cell="roas"><Value text={hidden ? 'Oculto' : ratio(ad.roas_milli)} reason={reason} /></td>
              </tr>
            );
          })}
        </Table>
      ) : <p className="bsc-aut__empty" data-empty="">No hay anuncios con datos en este período.</p>}
    </div>
  );
}

function Hours({ report }) {
  const data = report.data || {};
  const block = (title, source, id) => {
    const rows = source && Array.isArray(source.by_weekday) ? source.by_weekday : [];
    const hours = source && Array.isArray(source.by_hour) ? source.by_hour : [];
    return (
      <section key={id} aria-label={title} data-block={id}>
        <h3>{title}</h3>
        <p data-total="">Total: <strong>{cellText(source && source.total)}</strong></p>
        <Table id={id + '-weekday'} caption={title + ' por día de la semana'} head={['Día', 'Casos', 'Por día']}>
          {rows.map((row) => (
            <tr key={row.key} data-key={row.key}>
              <th scope="row">{DAYS[row.key] || 'Otro día'}</th>
              <td data-label="Casos"><Value text={cellText(row)} /></td>
              <td data-label="Por día"><Value text={row.suppressed ? 'Oculto' : integer(row.per_day_milli) === null ? null : new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 }).format(row.per_day_milli / 1000)} /></td>
            </tr>
          ))}
        </Table>
        <Table id={id + '-hour'} caption={title + ' por hora'} head={['Hora', 'Casos', 'Por día']}>
          {hours.map((row) => (
            <tr key={row.key} data-key={row.key}>
              <th scope="row">{/^h\d\d$/.test(String(row.key)) ? row.key.slice(1) + ':00' : 'Otra hora'}</th>
              <td data-label="Casos"><Value text={cellText(row)} /></td>
              <td data-label="Por día"><Value text={row.suppressed ? 'Oculto' : integer(row.per_day_milli) === null ? null : new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 }).format(row.per_day_milli / 1000)} /></td>
            </tr>
          ))}
        </Table>
        {rows.length === 0 && hours.length === 0 ? <p className="bsc-aut__hint">Sin desglose para este período.</p> : null}
      </section>
    );
  };
  const days = data.denominators && Number.isInteger(data.denominators.days) ? data.denominators.days : null;
  return (
    <div data-kind-view="hours">
      <p className="bsc-aut__hint" data-denominator="">{days === null ? 'Sin días completos para calcular el promedio por día.' : 'Días completos del período: ' + days + '.'}</p>
      {block('Inicios de chat', data.starts, 'starts')}
      {block('Pagos', data.payments, 'payments')}
    </div>
  );
}

function Products({ report }) {
  const data = report.data || {};
  const skus = Array.isArray(data.skus) ? data.skus : [];
  const totals = data.totals && typeof data.totals === 'object' ? data.totals : null;
  const moneyText = (list) => (Array.isArray(list) && list.length ? list.map((m) => money(m.net_minor, m.currency) || 'Sin dato').join(' · ') : null);
  return (
    <div data-kind-view="products">
      {totals ? (
        <p data-total="">Eventos: <strong>{totals.suppressed ? 'Oculto' : count(totals.events) || 'Sin dato'}</strong>{moneyText(totals.money) ? ' · Neto: ' + moneyText(totals.money) : ''}</p>
      ) : null}
      {skus.length ? (
        <Table id="skus" caption="Productos (líneas vendidas y demanda por chat)" head={['Producto', 'Vendidas', 'Devueltas', 'Netas', 'Preguntadas', 'Sin existencias', 'Neto']}>
          {skus.map((row) => {
            const hidden = row.suppressed === true;
            const cell = (value) => (hidden ? 'Oculto' : count(value));
            return (
              <tr key={String(row.sku)} data-sku={String(row.sku)}>
                <th scope="row">{String(row.sku)}</th>
                <td data-label="Vendidas"><Value text={cell(row.sold_units)} /></td>
                <td data-label="Devueltas"><Value text={cell(row.refunded_units)} /></td>
                <td data-label="Netas"><Value text={cell(row.net_units)} /></td>
                <td data-label="Preguntadas"><Value text={cell(row.asked)} /></td>
                <td data-label="Sin existencias"><Value text={cell(row.missed)} /></td>
                <td data-label="Neto"><Value text={hidden ? 'Oculto' : moneyText(row.money)} /></td>
              </tr>
            );
          })}
        </Table>
      ) : <p className="bsc-aut__empty" data-empty="">No hay productos con movimiento en este período.</p>}
    </div>
  );
}

function Service({ report }) {
  const metrics = report.data && report.data.metrics && typeof report.data.metrics === 'object' ? report.data.metrics : {};
  const known = Object.keys(METRICS).filter((key) => metrics[key]);
  const line = (label, cell, key) => {
    const hidden = cell && cell.suppressed === true;
    return (
      <tr key={key} data-row={key}>
        <th scope="row">{label}</th>
        <td data-label="Casos"><Value text={cellText(cell)} /></td>
        <td data-label="Mediana"><Value text={hidden ? 'Oculto' : duration(cell && cell.p50_ms)} /></td>
        <td data-label="P90"><Value text={hidden ? 'Oculto' : duration(cell && cell.p90_ms)} reason={cell && cell.percentile_reason === 'few_samples' ? 'Pocas muestras' : null} /></td>
        <td data-label="Muestras"><Value text={hidden ? 'Oculto' : count(cell && cell.samples)} /></td>
      </tr>
    );
  };
  return (
    <div data-kind-view="service">
      {known.length ? known.map((key) => {
        const metric = metrics[key];
        const byChannel = Array.isArray(metric.by_channel) ? metric.by_channel : [];
        const byPurpose = Array.isArray(metric.by_purpose) ? metric.by_purpose : [];
        return (
          <Table key={key} id={key} caption={METRICS[key]} head={['Grupo', 'Casos', 'Mediana', 'P90', 'Muestras']}>
            {line('Total', metric.total, key + '-total')}
            {byChannel.map((row) => line(channelName(row.key), row, key + '-' + row.key))}
            {byPurpose.map((row) => line(PURPOSES[row.key] || 'Otro', row, key + '-p-' + row.key))}
          </Table>
        );
      }) : <p className="bsc-aut__empty" data-empty="">No hay métricas de atención en este período.</p>}
    </div>
  );
}

function Comments({ report }) {
  const data = report.data || {};
  const blocks = [['created', 'Comentarios recibidos'], ['deleted', 'Comentarios eliminados']];
  const topics = data.created && Array.isArray(data.created.by_topic) ? data.created.by_topic : [];
  const replies = Array.isArray(data.replies) ? data.replies : [];
  const names = { team: 'Del equipo', public: 'Del público', other: 'Otras' };
  return (
    <div data-kind-view="comments">
      {blocks.map(([key, title]) => {
        const source = data[key];
        const rows = source && Array.isArray(source.by_channel) ? source.by_channel : [];
        return (
          <Table key={key} id={key} caption={title} head={['Canal', 'Comentarios']}>
            <tr data-row={key + '-total'}><th scope="row">Total</th><td data-label="Comentarios"><Value text={cellText(source && source.total)} /></td></tr>
            {rows.map((row) => <tr key={row.key} data-row={key + '-' + row.key}><th scope="row">{channelName(row.key)}</th><td data-label="Comentarios"><Value text={cellText(row)} /></td></tr>)}
          </Table>
        );
      })}
      {topics.length ? (
        <Table id="topics" caption="Temas de los comentarios" head={['Tema', 'Comentarios']}>
          {topics.map((row) => <tr key={row.key} data-row={'topic-' + row.key}><th scope="row">{String(row.key)}</th><td data-label="Comentarios"><Value text={cellText(row)} /></td></tr>)}
        </Table>
      ) : null}
      {replies.length ? (
        <Table id="replies" caption="Respuestas a comentarios" head={['Quién responde', 'Respuestas']}>
          {replies.map((row) => <tr key={row.key} data-row={'reply-' + row.key}><th scope="row">{names[row.key] || 'Otras'}</th><td data-label="Respuestas"><Value text={cellText(row)} /></td></tr>)}
        </Table>
      ) : null}
    </div>
  );
}

const BODIES = { campaigns: Campaigns, hours: Hours, products: Products, service: Service, comments: Comments };

const validReport = (data, kind) => data && typeof data === 'object' && data.kind === kind && data.data && typeof data.data === 'object' && data.period && data.freshness;

function download(name, csv) {
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
  const url = window.URL.createObjectURL(blob);
  const link = window.document.createElement('a');
  link.href = url;
  link.download = name;
  window.document.body.appendChild(link);
  link.click();
  link.remove();
  window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
}

export function Reports({ config, client, index, kind }) {
  const [range, setRange] = useState(28);
  const [channel, setChannel] = useState('total');
  const [from, setFrom] = useState(() => bogota(-27));
  const [until, setUntil] = useState(() => bogota(1));
  const [result, setReport] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [fatal, setFatal] = useState(null);
  const [note, setNote] = useState('');
  const [exporting, setExporting] = useState(false);
  const [tick, setTick] = useState(0);

  const read = useRef(null);
  const blocked = useRef(null);
  const alive = useRef(true);
  const sent = useRef(0);

  const invalid = checkPeriod(from, until);
  const report = result?.kind === kind && !invalid ? result : null;
  const channelOff = kind === 'campaigns';
  const query = { from, until };
  if (!channelOff && channel !== 'total') query.channel = channel;

  function deny(failure) {
    const found = fatalKind(failure);
    if (!found) return false;
    blocked.current = found;
    if (read.current) read.current.abort();
    setReport(null);
    setFatal(found);
    return true;
  }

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
    setReport(null);
    setNote('');
    if (invalid) {
      setLoading(false);
      setError('');
      return undefined;
    }
    const mine = new AbortController();
    read.current = mine;
    const ticket = ++sent.current;
    setLoading(true);
    setError('');
    client.get('reports/' + kind, { query, signal: mine.signal }).then((body) => {
      if (!alive.current || read.current !== mine || ticket !== sent.current) return;
      if (!validReport(body, kind)) throw new Error('invalid');
      setReport(body);
      setLoading(false);
    }).catch((failure) => {
      if (!alive.current || read.current !== mine || ticket !== sent.current || (failure && failure.name === 'AbortError')) return;
      if (deny(failure)) return;
      setLoading(false);
      setReport(null);
      setError(failure && failure.status === 404
        ? 'El servidor todavía no tiene activos los reportes. Puedes reintentar.'
        : failure && failure.status === 400
          ? 'El servidor no aceptó este período o canal. Revisa los filtros.'
          : 'No se pudo cargar el reporte. Puedes reintentar.');
    });
    return () => mine.abort();
  }, [kind, channel, from, until, tick]);

  async function exportCsv() {
    if (exporting || blocked.current || invalid) return;
    setExporting(true);
    setNote('');
    try {
      const file = await client.get('reports/' + kind + '/export', { query });
      if (!file || typeof file.csv !== 'string' || typeof file.filename !== 'string' || !/^[A-Za-z0-9_.-]{1,120}$/.test(file.filename)) throw new Error('invalid');
      download(file.filename, file.csv);
      setNote('Exportación lista: ' + file.filename + ' (solo cifras agregadas).');
    } catch (failure) {
      if (!alive.current || deny(failure)) return;
      setNote(failure && failure.status === 403 ? 'No tienes permiso para exportar.' : 'No se pudo exportar. Puedes reintentar.');
    } finally {
      if (alive.current) setExporting(false);
    }
  }

  function preset(days) {
    setRange(days);
    setFrom(bogota(1 - days));
    setUntil(bogota(1));
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-rep" data-view="reports">
        <FatalState kind={fatal} heading="Reportes" config={config} forbidden="Tu permiso de reportes fue retirado." />
      </div>
    );
  }

  const Body = BODIES[kind];
  const campaignHref = sectionHref(index, 'campanas');
  const empty = kind === 'campaigns' && report && !report.data.ads?.length && !report.data.totals?.length && !Number.isInteger(report.data.method?.coverage_pct);
  const gaps = report ? gapsOf(report) : [];
  const notes = report && report.panel && Array.isArray(report.panel.notes) ? report.panel.notes : DEFAULT_NOTES[kind];
  const explanation = reportExplanation(gaps);
  const fresh = report && report.freshness ? report.freshness : null;
  const asOf = fresh && fresh.newest_fact_at ? fresh.newest_fact_at.slice(0, 16) + ' UTC' : null;

  return (
    <div className="bsc-app__view bsc-aut bsc-rep" data-view="reports">
      <header className="bsc-aut__heading">
        <Heading>{KINDS.find((item) => item.id === kind).text}</Heading>
        {config.canConfigure ? (
          <button type="button" className="bsc-app__button" data-export="" disabled={exporting || !report || Boolean(invalid)} onClick={exportCsv}>
            <Icon name="download" />{exporting ? 'Exportando…' : 'Exportar CSV'}
          </button>
        ) : null}
      </header>
      <form className="bsc-aut__filters bsc-rep__filters" data-filters="" onSubmit={(event) => event.preventDefault()}>
        <div className="bsc-rep__presets" role="group" aria-label="Períodos rápidos">
          {[7, 28, 90].map((days) => (
            <button type="button" key={days} data-preset={days} aria-pressed={range === days} onClick={() => preset(days)}>{days} días</button>
          ))}
          <button type="button" aria-pressed={range === null} data-custom="" onClick={() => setRange(null)}>
            <Icon name="calendar" />Fechas
          </button>
        </div>
        {range === null ? (
          <div className="bsc-rep__dates">
            <label>Desde<input type="date" value={from} data-from="" max={until} onChange={(event) => setFrom(event.target.value)} /></label>
            <label>Hasta (sin incluir)<input type="date" value={until} data-until="" onChange={(event) => setUntil(event.target.value)} /></label>
          </div>
        ) : null}
        {!channelOff ? (
          <fieldset className="bsc-rep__channels">
            <legend className="bsc-app__sr">Canal</legend>
            {CHANNELS.map((entry) => (
              <label key={entry.id}><input type="radio" name="channel" value={entry.id} checked={channel === entry.id} onChange={() => setChannel(entry.id)} />{entry.label}</label>
            ))}
          </fieldset>
        ) : null}
      </form>
      {invalid ? <p className="bsc-aut__error" role="alert" data-period-error="">{invalid}</p> : (
        <p className="bsc-rep__period">{periodLabel(from, until)} · Hora de Bogotá</p>
      )}
      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{loading && !invalid ? 'Cargando reporte…' : note}</p>

      {error ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{error}</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={() => setTick((value) => value + 1)}>Reintentar</button>
        </div>
      ) : null}

      {report ? (
        <section aria-label="Resultado" data-report={kind} data-view-channel={channelOff ? 'total' : channel}>
          {empty ? (
            <div className="bsc-rep__empty" data-empty="">
              <Icon name="chart" />
              <h2>No hay anuncios con datos en este período</h2>
              <p>Prueba otras fechas o revisa las campañas que tienes programadas.</p>
              <div className="bsc-app__actions">
                {range !== 90 ? <button type="button" className="bsc-app__button" onClick={() => preset(90)}>Ver últimos 90 días</button> : null}
                {campaignHref ? <a className="bsc-app__button bsc-app__button--solid" href={campaignHref}>Ver campañas</a> : null}
              </div>
            </div>
          ) : <Body report={report} />}
          <details className="bsc-rep__context" key={kind} data-context="">
            <summary>{explanation}</summary>
            {empty ? <Coverage value={null} /> : null}
            <p data-fresh="">{asOf ? 'Última actualización · ' + asOf : 'Sin hechos asentados.'}</p>
            {channelOff ? <p data-channel-note="">Cada anuncio tiene su propio destino. El informe de campañas incluye todos los canales.</p> : null}
            <ul>
              {gaps.map((code) => GAPS[code] ? <li key={code} data-gap={code}>{GAPS[code]}</li> : null)}
              {notes.map((code) => NOTES[code] ? <li key={code} data-note={code}>{NOTES[code]}</li> : null)}
            </ul>
          </details>
        </section>
      ) : null}
    </div>
  );
}

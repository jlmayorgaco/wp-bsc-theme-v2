// Inicio · Centro de control (ADM01), migrado con paridad desde views/home.php y assets/js/home.js.
// Mismas rutas REST (`control`), mismos textos y mismas reglas. Todo dato del servidor entra como texto de React:
// nada se interpreta como HTML.
import { createElement, useEffect, useState } from '@wordpress/element';
import { classify } from '../../api.js';
import { ApiState, Loading } from '../../shell/States.jsx';
import { CHANNELS, channelName, duration } from '../../shell/Header.jsx';
import { sectionHref } from '../../router.js';
import { pathFor } from '../conversations/store.js';
import { Device } from '../../shell/Device.jsx';
import { device } from '../../shell/pwa.js';

const STATES = { active: 'Activo', paused: 'En pausa', down: 'Caído' };
const ACTIONS = { inbox: 'Ver conversaciones', channels: 'Ver qué hacer', assistant: 'Revisar el tope' };
// Hacia qué sección lleva cada alerta (`target` del servidor).
const TARGETS = { inbox: 'conversaciones', channels: 'ajustes', assistant: 'asistente' };
const CAUSES = {
  channel_down: (c) => c + ' está desconectado. Sin conexión no hay respuestas automáticas.',
  inbound_down: (c) => c + ' no está recibiendo mensajes.',
  queue_lagging: (c) => 'Hay una cola atrasada en ' + c + ': los mensajes tardan en salir.',
  failed_jobs: (c) => c + ' tiene envíos fallidos pendientes de reintento.',
  delivery_uncertain: (c) => c + ' tiene entregas sin confirmar. Revisa el acuse y el estado del proveedor con soporte antes de considerar otro envío. No reenvíes mientras el resultado sea incierto.',
  review_pending: (c) => c + ' necesita revisión antes de reanudar.',
  attention_unavailable: () => 'No se pudo leer la cola de espera.',
  spend_unavailable: () => 'No se pudo leer el gasto de IA.',
  budget_near: () => 'El gasto de IA está cerca del tope diario.',
  ai_limit_reached: () => 'Se alcanzó un tope de gasto de IA (diario, mensual o de cuenta): el bot deja de usar el modelo y la atención sigue con reglas locales o una asesora.',
  payments_review: (c, summary) => 'Pagos por revisar: ' + (Number.isInteger(summary && summary.payments_review) ? summary.payments_review : '—') + '. Revisa las notas privadas de esos pedidos en WooCommerce antes de despachar o devolver.',
  budget_exhausted: () => 'Se alcanzó el tope diario de IA: el bot deja de clasificar y la atención pasa a manual.',
};

function usd(micro) {
  return 'US$ ' + (micro / 1e6).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function freshness(channels) {
  const stamps = channels.map((c) => Date.parse(c.checked_at)).filter(Number.isFinite);
  return stamps.length
    ? 'Datos de las ' + new Date(Math.max(...stamps)).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', timeZone: 'America/Bogota' })
    : 'Frescura: sin datos';
}

function Channels({ channels, config, index, control }) {
  const settings = sectionHref(index, 'ajustes');
  if (channels.length === 0) {
    return (
      <p>No hay canales activos.{settings ? <span> <a href={settings}>Ir a Ajustes · Canales</a></span> : null}</p>
    );
  }
  return (
    <ul className="bsc-app__channels">
      {Object.keys(CHANNELS).map((key) => {
        const c = channels.find((item) => item.channel === key);
        const state = c ? c.state : 'inactive';
        return (
          <li className="bsc-app__channel" data-channel-row={key} data-state={state} key={key}>
            <strong>{CHANNELS[key]}</strong>
            <span className="bsc-app__channel-state">{c ? STATES[c.state] || 'Sin datos' : 'Sin activar'}</span>
            {c && c.queue_lag_seconds > 0 ? <small>{'Cola: ' + duration(c.queue_lag_seconds) + ' de demora'}</small> : null}
            {c ? (
              <details>
                <summary>Salud de {CHANNELS[key]}</summary>
                <dl className="bsc-app__facts">
                  <dt>Demora de cola</dt><dd>{Number.isFinite(c.queue_lag_seconds) ? duration(c.queue_lag_seconds) : 'Sin datos'}</dd>
                  <dt>Reintentos</dt><dd>{Number.isFinite(c.retries) ? c.retries : 'Sin datos'}</dd>
                  <dt>Casos inciertos</dt><dd>{Number.isFinite(c.uncertain_jobs) ? c.uncertain_jobs : 'Sin datos'}</dd>
                  <dt>Mayor tiempo hasta completar</dt><dd>{Number.isFinite(c.max_elapsed_s) ? duration(c.max_elapsed_s) : 'Sin datos'}</dd>
                  <dt>Última ejecución</dt><dd>{c.last_execution ? String(c.last_execution) + ' UTC' : 'Sin datos'}</dd>
                  <dt>Coste por canal</dt><dd>Sin desglose</dd>
                </dl>
              </details>
            ) : null}
            {c && config.canConfigure && c.paused ? (
              <button
                type="button"
                className="bsc-app__button bsc-app__row-action"
                aria-label={'Reanudar canal ' + CHANNELS[key]}
                onClick={(event) => control.resume(key, event.currentTarget)}
              >
                Reanudar
              </button>
            ) : null}
          </li>
        );
      })}
    </ul>
  );
}

/**
 * UX08: el siguiente chat es el primero de la bandeja en espera (más antiguo; a igual hora, por identificador estable).
 * Sale de la misma ruta `threads` que la lista, con su filtro de visibilidad. Abrirlo no lo toma.
 * Se vuelve a pedir cada vez que llega una lectura nueva del control, así el enlace se reconcilia tras otra toma.
 */
function useNextChat(client, summary, enabled) {
  const [next, setNext] = useState({ status: 'idle', id: '' });
  const [tick, setTick] = useState(0);
  const waiting = enabled && summary && summary.attention ? summary.attention.waiting : 0;
  useEffect(() => {
    if (!client || waiting < 1) { setNext({ status: 'idle', id: '' }); return undefined; }
    const controller = new AbortController();
    setNext((previous) => ({ status: previous.id ? 'ready' : 'loading', id: previous.id }));
    client.get('threads', { query: { state: 'waiting', limit: 1 }, signal: controller.signal }).then((page) => {
      const first = page && Array.isArray(page.items) ? page.items[0] : null;
      if (first && typeof first.id === 'string' && first.id !== '' && first.state === 'waiting') setNext({ status: 'ready', id: first.id });
      else setNext({ status: 'empty', id: '' });
    }).catch((failure) => {
      if (controller.signal.aborted) return;
      setNext({ status: 'error', id: '', failure });
    });
    return () => controller.abort();
  }, [client, summary, waiting, tick]);
  return { next, retry: () => setTick((now) => now + 1) };
}

function Pending({ config, index, control, client, summary, stale }) {
  const attention = summary.attention;
  const inbox = sectionHref(index, 'conversaciones');
  const canOpen = Boolean(inbox) && inbox.startsWith('#');
  const { next, retry } = useNextChat(client, summary, canOpen && !stale);
  const waiting = attention ? attention.waiting : 0;
  const mode = summary.mode || config.mode;
  let body;
  if (!attention) {
    // Sin lectura confirmada de la cola: nunca se dice «nada pendiente».
    body = (
      <div>
        <p><strong data-queue="unknown">Sin datos de la cola</strong></p>
        <p>No se pudo confirmar cuántos chats esperan. Puede haber chats sin atender.</p>
        <button type="button" className="bsc-app__button" onClick={control.refresh}>Reintentar</button>
        {inbox ? <p><a className="bsc-app__link" href={inbox}>Revisar la bandeja</a></p> : null}
      </div>
    );
  } else if (waiting > 0) {
    body = (
      <div>
        <p><strong data-queue="waiting">
          {waiting === 1 ? '1 chat en espera' : waiting + ' chats en espera'}
          {attention.oldest_seconds === null ? '' : ' · el más antiguo, ' + duration(attention.oldest_seconds)}
        </strong></p>
        {stale ? <p>Es la última lectura; no se pudo actualizar.</p> : null}
        {canOpen && !stale && next.id ? (
          <a className="bsc-app__button bsc-app__button--solid" data-next-chat href={'#' + pathFor(next.id)}>Ver el siguiente chat</a>
        ) : null}
        {canOpen && !stale && !next.id && next.status === 'error' ? (
          <p role="alert" data-next-state="error">
            No se pudo buscar el siguiente chat.{' '}
            <button type="button" className="bsc-app__button" onClick={retry}>Reintentar</button>
          </p>
        ) : null}
        {canOpen && !stale && !next.id && next.status === 'empty' ? (
          <p role="status" data-next-state="empty">El siguiente chat ya no está disponible. <a className="bsc-app__link" href={inbox}>Revisar la bandeja</a></p>
        ) : null}
        {canOpen && !stale && !next.id && (next.status === 'loading' || next.status === 'idle') ? (
          <p role="status" data-next-state="loading">Buscando el siguiente chat…</p>
        ) : null}
        {inbox && !canOpen ? <a className="bsc-app__link" href={inbox}>Ver en la bandeja</a> : null}
        <p className="bsc-app__fresh">Verlo no lo toma: tomarlo es un paso aparte dentro del chat.</p>
      </div>
    );
  } else if (stale) {
    body = (
      <div>
        <p><strong data-queue="unconfirmed">Sin confirmar</strong></p>
        <p>La última lectura no mostraba chats en espera, pero no se pudo actualizar.</p>
      </div>
    );
  } else {
    body = (
      <div>
        <p><strong data-queue="zero">No hay chats en espera</strong></p>
        {config.capabilities?.includes('bsc_chat_simulate') ? (
          <p data-practice>{config.practiceCatalog ? 'Pulsa «Practicar» para probar el catálogo BSC sin hacer cobros ni envíos.'
            : client.runId ? 'Pulsa «Practicar» para simular una venta.' : 'Pulsa «Datos demo» para practicar una venta sin hacer envíos.'} En móvil, entra por «Secciones».</p>
        ) : mode === 'simulation' && inbox ? (
          <p data-practice>Puedes practicar con datos ficticios: abre <a className="bsc-app__link" href={inbox}>Conversaciones</a> y pulsa «Abrir demostración».</p>
        ) : null}
      </div>
    );
  }
  return (
    <section className="bsc-app__card bsc-app__card--wide" aria-labelledby="bsc-app-pending" data-pending>
      <h2 id="bsc-app-pending">Para atender ahora</h2>
      {body}
    </section>
  );
}

export function Home({ config, index, control, client }) {
  const { summary, error } = control;
  const heading = <h1 className="bsc-app__title" tabIndex="-1">Centro de control</h1>;

  if (!summary) {
    // Sin ninguna lectura todavía: cargando, o la primera lectura falló y no hay datos que enseñar.
    return (
      <div className="bsc-app__view" data-view="home">
        {heading}
        {error
          ? <ApiState error={error} config={config} subject="el centro de control" onRetry={control.refresh} />
          : <Loading text="Cargando centro de control…" />}
      </div>
    );
  }

  const attention = summary.attention;
  const spend = summary.spend;
  const alerts = summary.alerts.filter((alert) => CAUSES[alert.code]).sort((a, b) => (a.severity === 'critical' ? 0 : 1) - (b.severity === 'critical' ? 0 : 1));
  const stale = Boolean(error) && classify(error) !== 'session' && classify(error) !== 'forbidden';
  const confirmed = !stale && Boolean(attention) && !summary.alerts.some((alert) => alert.code === 'attention_unavailable');

  return (
    <div className="bsc-app__view" data-view="home">
      {heading}
      <p className="bsc-app__status" role="status" aria-live="polite">
        {stale ? 'No se pudo actualizar. Se muestran los últimos datos.' : ''}
      </p>
      {stale ? <button type="button" className="bsc-app__button" onClick={control.refresh}>Reintentar</button> : null}
      {summary.degraded ? (
        <p className="bsc-app__manual">La atención pasó a manual mientras haya una falla activa. Las asesoras deben responder desde Conversaciones.</p>
      ) : null}
      <div className="bsc-app__grid">
        <Pending config={config} index={index} control={control} client={client} summary={summary} stale={stale} />
        <section className="bsc-app__card bsc-app__card--wide" aria-labelledby="bsc-app-alerts">
          <h2 id="bsc-app-alerts">Requiere atención</h2>
          {alerts.length === 0 ? (
            <p data-alerts-empty>
              {!confirmed ? 'Sin avisos, pero la lectura no está confirmada.' : attention.waiting > 0 ? 'Sin avisos de canales ni de gasto.' : 'Nada pendiente.'}
            </p>
          ) : null}
          <ul className="bsc-app__alerts" aria-label="Requiere atención">
            {alerts.map((alert, position) => {
              const url = alert.target && TARGETS[alert.target] ? sectionHref(index, TARGETS[alert.target]) : '';
              return (
                <li className="bsc-app__alert" data-severity={alert.severity} key={alert.code + ':' + (alert.channel || '') + ':' + position}>
                  <span className="bsc-app__badge">{alert.severity === 'critical' ? 'Urgente' : 'Aviso'}</span>
                  <span>{CAUSES[alert.code](channelName(alert.channel), summary)}</span>
                  {url ? <a href={url}>{ACTIONS[alert.target] || 'Ver'}</a> : null}
                </li>
              );
            })}
          </ul>
        </section>
        <section className="bsc-app__card" aria-labelledby="bsc-app-channels">
          <h2 id="bsc-app-channels">Canales</h2>
          <Channels channels={summary.channels} config={config} index={index} control={control} />
        </section>
        <section className="bsc-app__card" aria-labelledby="bsc-app-attention">
          <h2 id="bsc-app-attention">Atención</h2>
          <dl className="bsc-app__facts">
            <dt>En espera</dt><dd>{attention ? String(attention.waiting) : 'Sin datos'}</dd>
            <dt>Más antigua</dt><dd>{attention ? (attention.oldest_seconds === null ? 'Nadie espera' : duration(attention.oldest_seconds)) : 'Sin datos'}</dd>
            <dt>Con asesora</dt><dd>{attention ? String(attention.with_agent) : 'Sin datos'}</dd>
          </dl>
          <p className="bsc-app__fresh">{freshness(summary.channels)}</p>
          {sectionHref(index, 'conversaciones') ? <a className="bsc-app__link" href={sectionHref(index, 'conversaciones')}>Ver en la bandeja</a> : null}
        </section>
        <section className="bsc-app__card" aria-labelledby="bsc-app-spend">
          <h2 id="bsc-app-spend">Gasto de IA hoy</h2>
          <p className="bsc-app__spend">
            {!spend
              ? 'Sin datos'
              : spend.percent === null
                ? usd(spend.spent_micro) + ' · sin tope definido'
                : usd(spend.spent_micro) + ' de ' + usd(spend.cap_micro) + ' · ' + spend.percent + ' %'}
          </p>
          {spend && spend.percent !== null
            ? <progress className="bsc-app__meter" max="100" value={Math.min(100, spend.percent)} aria-label="Gasto frente al tope diario" />
            : null}
        </section>
        {device() && !client.runId ? <Device client={client} /> : null}
      </div>
    </div>
  );
}

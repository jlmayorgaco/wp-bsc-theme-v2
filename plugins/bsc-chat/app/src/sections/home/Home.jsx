// Inicio · Centro de control (ADM01), migrado con paridad desde views/home.php y assets/js/home.js.
// Mismas rutas REST (`control`), mismos textos y mismas reglas. Todo dato del servidor entra como texto de React:
// nada se interpreta como HTML.
import { createElement } from '@wordpress/element';
import { classify } from '../../api.js';
import { ApiState, Loading } from '../../shell/States.jsx';
import { CHANNELS, channelName, duration } from '../../shell/Header.jsx';
import { sectionHref } from '../../router.js';

const STATES = { active: 'Activo', paused: 'En pausa', down: 'Caído' };
const ACTIONS = { inbox: 'Ver conversaciones', channels: 'Ver qué hacer', assistant: 'Revisar el tope' };
// Hacia qué sección lleva cada alerta (`target` del servidor).
const TARGETS = { inbox: 'conversaciones', channels: 'ajustes', assistant: 'asistente' };
const CAUSES = {
  channel_down: (c) => c + ' está desconectado. Sin conexión no hay respuestas automáticas.',
  inbound_down: (c) => c + ' no está recibiendo mensajes.',
  queue_lagging: (c) => 'Hay una cola atrasada en ' + c + ': los mensajes tardan en salir.',
  failed_jobs: (c) => c + ' tiene envíos fallidos pendientes de reintento.',
  review_pending: (c) => c + ' necesita revisión antes de reanudar.',
  attention_unavailable: () => 'No se pudo leer la cola de espera.',
  spend_unavailable: () => 'No se pudo leer el gasto de IA.',
  budget_near: () => 'El gasto de IA está cerca del tope diario.',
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

export function Home({ config, index, control }) {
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
  const alerts = summary.alerts.filter((alert) => CAUSES[alert.code]);
  const stale = error && classify(error) !== 'session' && classify(error) !== 'forbidden';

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
        <section className="bsc-app__card bsc-app__card--wide" aria-labelledby="bsc-app-alerts">
          <h2 id="bsc-app-alerts">Requiere atención</h2>
          {alerts.length === 0 ? <p>Nada pendiente.</p> : null}
          <ul className="bsc-app__alerts" aria-label="Requiere atención">
            {alerts.map((alert, position) => {
              const url = alert.target && TARGETS[alert.target] ? sectionHref(index, TARGETS[alert.target]) : '';
              return (
                <li className="bsc-app__alert" data-severity={alert.severity} key={alert.code + ':' + (alert.channel || '') + ':' + position}>
                  <span className="bsc-app__badge">{alert.severity === 'critical' ? 'Urgente' : 'Aviso'}</span>
                  <span>{CAUSES[alert.code](channelName(alert.channel))}</span>
                  {url ? <a href={url}>{ACTIONS[alert.target] || 'Ver'}</a> : null}
                </li>
              );
            })}
          </ul>
        </section>
      </div>
    </div>
  );
}

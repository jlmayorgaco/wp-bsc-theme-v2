// Automatizaciones · Acciones internas (OPS06), migrado con paridad desde views/extensions.php y assets/js/extensions.js.
// Cada acción pasa por vista previa, permiso, confirmación ligada a esa vista previa y resultado verificable. Rutas REST:
// `extensions` (lista), `extensions/{acción}/preview` y `extensions/{acción}/confirm`. Todo texto del servidor entra como texto
// de React. La pantalla solo pide las rutas de la lista cerrada que el servidor devolvió (clave `[a-z_]{1,24}`).
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';
import { FatalState, Heading, Notice, fatalKind } from '../assistant/common.jsx';

const KEYS = /^[a-z_]{1,24}$/;
const CAPABILITIES = {
  bsc_chat_sell: 'Vender',
  bsc_chat_reply: 'Responder',
  bsc_chat_orders: 'Ver pedidos',
  bsc_chat_monitor: 'Monitorear',
  bsc_chat_read: 'Leer',
};
const LABELS = { workshop: 'Taller', routine: 'Rutina', balance: 'Saldo de puntos', alert: 'Alerta', delivery_case: 'Caso de entrega' };
const STATUS = { done: 'Hecho y verificado', unverified: 'Aplicado, sin verificar' };
const MESSAGES = {
  400: 'Revisa la referencia: no tiene el formato esperado.',
  404: 'No se encontró esa referencia.',
  409: 'Lo que viste ya cambió o esta solicitud ya se usó. Pide una vista previa nueva y revisa «Últimas acciones» antes de repetir.',
  503: 'No se pudo completar ahora. Puedes reintentar con la misma solicitud. Si responde que ya se usó, revisa «Últimas acciones» y la tienda antes de repetir.',
};

const permission = (capability) => (CAPABILITIES[capability] || 'Permiso del módulo') + ' (' + capability + ')';
const problem = (error) => MESSAGES[error.status] || MESSAGES[503];

function when(seconds) {
  const date = new Date(seconds * 1000);
  if (!Number.isFinite(seconds) || Number.isNaN(date.getTime())) return 'fecha desconocida';
  return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date);
}

function valid(data) {
  return data && typeof data.enabled === 'boolean' && Array.isArray(data.actions) && Array.isArray(data.recent)
    && data.actions.every((a) => a && KEYS.test(a.key) && typeof a.label === 'string' && (a.mode === 'enabled' || a.mode === 'manual'));
}

/** Una tarjeta por acción, con su propio estado: formulario, vista previa y resultado. */
function ActionCard({ action, client, onFatal, onApplied, say }) {
  const [reference, setReference] = useState('');
  const [quantity, setQuantity] = useState('');
  const [busy, setBusy] = useState(false);
  const [out, setOut] = useState({ kind: 'none' });
  const [error, setError] = useState(null);
  const pending = useRef(null);
  const working = useRef(false);
  const alive = useRef(true);
  const go = useRef(null);
  const confirmButton = useRef(null);
  const base = 'extensions/' + action.key;
  const titleId = 'bsc-ext-title-' + action.key;

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);
  useEffect(() => {
    if (out.kind === 'preview' && confirmButton.current) confirmButton.current.focus();
  }, [out]);

  function fail(thrown, retry) {
    if (!alive.current) return;
    const kind = fatalKind(thrown);
    if (kind) { onFatal(kind); return; }
    setError({ text: problem(thrown), retry: retry && (thrown.status === undefined || thrown.status === 503 || thrown.status === 0) ? retry : null });
  }

  async function preview(event) {
    event.preventDefault();
    if (working.current) return;
    const input = { reference: reference.trim() };
    const amount = quantity.trim();
    if (amount !== '') input.quantity = Number(amount);
    if (input.reference === '' || (input.quantity !== undefined && (!Number.isInteger(input.quantity) || input.quantity < 0 || input.quantity > 1000))) {
      setError({ text: 'Escribe una referencia y, si pones cantidad, un número entero de 0 a 1000.', retry: null, warn: true });
      setOut({ kind: 'none' });
      return;
    }
    working.current = true;
    setBusy(true);
    pending.current = null;
    setError(null);
    setOut({ kind: 'loading' });
    try {
      const key = uuid();
      const seen = await client.post(base + '/preview', input, { key: uuid() });
      if (!alive.current) return;
      if (seen.mode !== 'enabled' || !seen.preview) {
        setOut({ kind: 'manual' });
      } else {
        pending.current = { input, version: seen.version, token: seen.token, key };
        setOut({ kind: 'preview', seen });
      }
    } catch (thrown) {
      setOut({ kind: 'none' });
      fail(thrown, null);
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  async function confirm() {
    const current = pending.current;
    if (working.current || !current) return;
    working.current = true;
    setBusy(true);
    setError(null);
    say('Aplicando…');
    try {
      // Reintentar usa la misma clave: el servidor no aplica dos veces la misma solicitud.
      const result = await client.post(base + '/confirm', { ...current.input, version: current.version, token: current.token, key: current.key }, { key: current.key });
      pending.current = null;
      if (!alive.current) return;
      setOut({ kind: 'result', result });
      say(result.replayed ? 'Esta solicitud ya estaba aplicada.' : 'Acción aplicada.');
      onApplied();
    } catch (thrown) {
      say('');
      fail(thrown, confirm);
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  function dismiss() {
    pending.current = null;
    setOut({ kind: 'none' });
    say('Vista previa cancelada.');
    if (go.current) go.current.focus();
  }

  return (
    <li className="bsc-aut__action" data-action={action.key} data-mode={action.mode}>
      <section aria-labelledby={titleId}>
        <h3 id={titleId}>{action.label}</h3>
        <p className="bsc-aut__badge" data-badge="">{action.mode === 'enabled' ? 'Habilitada' : 'Atención manual'}</p>
        <p className="bsc-aut__perm">{'Permiso: ' + permission(action.capability)}</p>
        {action.mode === 'manual' ? (
          <p className="bsc-aut__manual">Atención manual: esta acción todavía no tiene conexión. Resuélvela desde la tienda o con el equipo y deja la nota en la conversación.</p>
        ) : (
          <form className="bsc-aut__form" noValidate onSubmit={preview}>
            <div className="bsc-aut__field">
              <label htmlFor={'bsc-ext-' + action.key + '-reference'}>Referencia</label>
              <input id={'bsc-ext-' + action.key + '-reference'} name="reference" type="text" maxLength="64" autoComplete="off" value={reference} onChange={(event) => setReference(event.target.value)} />
            </div>
            <div className="bsc-aut__field">
              <label htmlFor={'bsc-ext-' + action.key + '-quantity'}>Cantidad (opcional)</label>
              <input id={'bsc-ext-' + action.key + '-quantity'} name="quantity" type="number" min="0" max="1000" inputMode="numeric" value={quantity} onChange={(event) => setQuantity(event.target.value)} />
            </div>
            <button type="submit" className="bsc-app__button" ref={go} disabled={busy}>Ver vista previa</button>
          </form>
        )}
        {action.mode === 'enabled' ? (
          <div className="bsc-aut__out" data-out="" aria-live="polite">
            {out.kind === 'loading' ? <p className="bsc-aut__note">Preparando la vista previa…</p> : null}
            {out.kind === 'manual' ? <p className="bsc-aut__manual" data-manual="">Atención manual: esta acción no tiene conexión.</p> : null}
            {out.kind === 'preview' ? (
              <div className="bsc-aut__preview" data-preview="">
                <h4>Vista previa</h4>
                <dl>
                  {out.seen.preview.rows.map((row, index) => (
                    <div className="bsc-aut__row-pair" key={row.label + index}>
                      <dt>{row.label}</dt>
                      <dd>{row.value}</dd>
                    </div>
                  ))}
                </dl>
                <p className="bsc-aut__effect">{out.seen.preview.effect}</p>
                <p className="bsc-aut__perm">{'Permiso que se usa: ' + permission(out.seen.permission.capability)}</p>
                <p className="bsc-aut__note">{'Confirmar aplica exactamente esto. La vista previa vale ' + Math.round(out.seen.expires_in / 60) + ' minutos.'}</p>
                <div className="bsc-aut__actions">
                  <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm="" ref={confirmButton} disabled={busy} onClick={confirm}>Confirmar y aplicar</button>
                  <button type="button" className="bsc-app__button" disabled={busy} onClick={dismiss}>Cancelar</button>
                </div>
              </div>
            ) : null}
            {out.kind === 'result' ? (
              <div className="bsc-aut__result" data-result={out.result.status}>
                <p className="bsc-aut__result-title">{STATUS[out.result.status] || 'Resultado'}</p>
                <p>{out.result.summary}</p>
                <p>Referencia del resultado: <code>{out.result.reference}</code></p>
                {out.result.status !== 'done' ? <p className="bsc-aut__error">No se pudo releer el resultado. Concílialo contra la tienda antes de repetirlo.</p> : null}
                {out.result.replayed ? <p className="bsc-aut__note">Esta solicitud ya se había aplicado: no se repitió.</p> : null}
              </div>
            ) : null}
            {error ? (
              <p className="bsc-aut__error" data-error="" role="alert">{error.text}</p>
            ) : null}
            {error && error.retry ? <button type="button" className="bsc-app__button" data-retry="" onClick={error.retry}>Reintentar</button> : null}
          </div>
        ) : null}
      </section>
    </li>
  );
}

export function Extensions({ config, client }) {
  const [data, setData] = useState(null);
  const [loaded, setLoaded] = useState(false);
  const [loadText, setLoadText] = useState('Cargando las acciones…');
  const [retry, setRetry] = useState(false);
  const [notice, setNotice] = useState(false);
  const [status, setStatus] = useState('');
  const [fatal, setFatal] = useState(null);
  const [round, setRound] = useState(0);
  const loading = useRef(false);
  const blocked = useRef(null);
  const alive = useRef(true);
  const seen = useRef(false);

  function deny(kind) {
    blocked.current = kind;
    setFatal(kind);
    setData(null);
  }

  async function load() {
    if (blocked.current || loading.current) return;
    loading.current = true;
    setNotice(false);
    if (seen.current) setStatus('Actualizando…');
    else { setLoadText('Cargando las acciones…'); setRetry(false); }
    try {
      const next = await client.get('extensions');
      if (!alive.current) return;
      if (!valid(next)) throw new Error('Respuesta no válida.');
      seen.current = true;
      setData(next);
      setLoaded(true);
      // Una lectura nueva dibuja las tarjetas limpias: una vista previa a medias no sobrevive a «Actualizar».
      setRound((n) => n + 1);
      setStatus('Lista actualizada.');
    } catch (error) {
      if (!alive.current) return;
      const kind = fatalKind(error);
      if (kind) { deny(kind); return; }
      if (seen.current) {
        setStatus('');
        setNotice(true);
      } else {
        setLoadText('No se pudieron leer las acciones.');
        setRetry(true);
      }
    } finally {
      loading.current = false;
    }
  }

  // Tras aplicar se refresca solo «Últimas acciones», sin tocar el resultado que se está mostrando.
  async function reload() {
    try {
      const next = await client.get('extensions');
      if (!alive.current || blocked.current || !valid(next)) return;
      setData((previous) => (previous ? { ...previous, enabled: next.enabled, recent: next.recent } : previous));
    } catch (error) {
      const kind = fatalKind(error);
      if (kind && alive.current) deny(kind);
    }
  }

  useEffect(() => {
    alive.current = true;
    load();
    return () => { alive.current = false; };
  }, []);

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut" data-view="extensions">
        <FatalState kind={fatal} heading="Acciones internas" config={config} forbidden="Tu permiso para usar las acciones internas fue retirado." />
      </div>
    );
  }

  const labels = {};
  if (data) data.actions.forEach((a) => { labels[a.key] = a.label; });
  return (
    <div className="bsc-app__view bsc-aut bsc-aut--extensions" data-view="extensions" aria-busy={loading.current ? 'true' : undefined}>
      <Heading>Acciones internas</Heading>
      <p className="bsc-aut__hint">Talleres, rutinas, saldos, alertas y casos de entrega. Cada acción muestra primero una vista previa con el permiso que pide y no se aplica hasta que la confirmes. La confirmación queda ligada a esa vista previa: si algo cambió, se pide una nueva. Una acción sin conexión queda en atención manual.</p>
      <p className="bsc-app__status" data-status="" role="status" aria-live="polite">{status}</p>
      {notice ? (
        <Notice data-notice="" actions={<button type="button" className="bsc-app__button" data-notice-close="" onClick={() => setNotice(false)}>Cerrar aviso</button>}>
          <p data-notice-text="">No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.</p>
        </Notice>
      ) : null}
      {loaded ? null : (
        <div className="bsc-aut__load" data-load="" role="status" aria-live="polite">
          <span data-load-text="">{loadText}</span>
          {retry ? <button type="button" className="bsc-app__button" data-load-retry="" onClick={() => load()}>Reintentar</button> : null}
        </div>
      )}
      {data ? (
        <div data-main="">
          <div className="bsc-aut__actions">
            <button type="button" className="bsc-app__button" data-refresh="" onClick={() => load()}>Actualizar</button>
          </div>
          {data.enabled ? null : <p className="bsc-aut__off bsc-aut__manual" data-off="">La función está apagada. La tienda sigue funcionando igual y no se pierde ningún dato. Lo ya hecho sigue visible abajo para conciliar.</p>}
          {data.enabled && data.actions.length === 0 ? <p className="bsc-aut__empty" data-empty="">No tienes acciones disponibles con tus permisos.</p> : null}
          <ul className="bsc-aut__cards" data-actions="" aria-label="Acciones">
            {data.actions.map((action) => (
              <ActionCard key={round + ':' + action.key} action={action} client={client} onFatal={deny} onApplied={reload} say={setStatus} />
            ))}
          </ul>
          <section className="bsc-aut__recent" aria-labelledby="bsc-ext-recent-title">
            <h3 id="bsc-ext-recent-title">Últimas acciones</h3>
            {data.recent.length === 0 ? <p className="bsc-aut__empty" data-recent-empty="">Todavía no se aplicó ninguna acción.</p> : null}
            <ul data-recent="" aria-label="Últimas acciones aplicadas">
              {data.recent.map((row, index) => (
                <li className="bsc-aut__row" data-row-status={row.status} key={String(row.reference) + index}>
                  <strong>{labels[row.action] || LABELS[row.action] || 'Acción'}</strong>
                  {' · ' + (STATUS[row.status] || row.status) + ' · '}
                  <code>{row.reference}</code>
                  {' · ' + when(row.at)}
                </li>
              ))}
            </ul>
          </section>
        </div>
      ) : null}
    </div>
  );
}

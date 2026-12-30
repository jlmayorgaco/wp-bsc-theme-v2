// Asistente · Autonomía por intención y canal (ADM02), migrado con paridad desde views/autonomy.php y assets/js/autonomy.js.
// Mismas rutas REST: `autonomy`, `autonomy/levels` y `autonomy/examples`. La pantalla no decide el umbral: muestra el motivo
// que calcula el servidor y deshabilita lo que no puede subir. Lo elegido y no aplicado sobrevive a recargas y a conflictos.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { ApiState, Loading } from '../../shell/States.jsx';
import { FatalState, Heading, Modal, Notice, createAttempts, fatalKind, when } from './common.jsx';

const LEVELS = { suggest: 'Sugerencia a la asesora', template: 'Automático con plantilla', drafted: 'Automático redactado' };
const RANK = { suggest: 0, template: 1, drafted: 2 };
const INTENTS = {
  greeting: 'Saludo', stock: 'Precio y stock', explore: 'Explorar productos', compare_sizes: 'Comparar tamaños',
  human: 'Pide hablar con una persona', buy: 'Quiere comprar', price_concern: 'Le parece caro', lower_spend: 'Quiere gastar menos',
  pause: 'Pide pausar mensajes', decline_offer: 'Rechaza una oferta', other: 'Otras consultas',
};
// Por qué nunca son automáticas (salud, reclamos, dinero y lo que no tiene fuente).
const LOCKED_WHY = { human: 'pide una persona', buy: 'dinero', price_concern: 'dinero', lower_spend: 'dinero', decline_offer: 'dinero', pause: 'decisión de la clienta', other: 'sin fuente' };
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
const REASONS = { manual: 'cambio manual', discard_streak: 'bajó sola por descartes seguidos', low_acceptance: 'bajó sola por aceptación baja' };
const OUTCOMES = { accepted: 'Aceptada', edited: 'Editada', discarded: 'Descartada' };

const intentName = (intent) => INTENTS[intent] || intent;
const channelName = (channel) => CHANNELS[channel] || channel;
const levelName = (level) => LEVELS[level] || level;
const keyOf = (intent, channel) => intent + ':' + channel;

export function Autonomy({ config, client }) {
  const [data, setData] = useState(null);
  const [loadError, setLoadError] = useState(null);
  const [staged, setStaged] = useState({});
  const [notice, setNotice] = useState(null);
  const [status, setStatus] = useState('Cargando la autonomía…');
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [listError, setListError] = useState(false);
  const [dialog, setDialog] = useState(null);
  const [focusKey, setFocusKey] = useState(null);

  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const dataRef = useRef(null);
  dataRef.current = data;
  const stagedRef = useRef({});
  stagedRef.current = staged;
  const read = useRef(null);
  const attempts = useRef(createAttempts());
  const root = useRef(null);

  useEffect(() => {
    if (!focusKey) return;
    const target = root.current ? root.current.querySelector('[data-cell="' + focusKey + '"] select') : null;
    if (target) target.focus();
    setFocusKey(null);
  }, [focusKey, data]);

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    if (read.current) read.current.abort();
    setFatal(kind);
    setData(null);
    setNotice(null);
    setDialog(null);
    return true;
  }

  function find(key, source = dataRef.current) {
    if (!source) return null;
    const [intent, channel] = key.split(':');
    const row = source.intents.find((item) => item.intent === intent);
    const cell = row && row.cells.find((item) => item.channel === channel);
    return cell ? { row, cell, intent, channel } : null;
  }
  function reasonText(cell, source = dataRef.current) {
    const t = source.thresholds;
    if (cell.raise_blocked === 'insufficient_sample') return 'Sin muestra suficiente: ' + cell.sample + ' de ' + t.min_sample + ' desenlaces en ' + t.window_days + ' días.';
    if (cell.raise_blocked === 'rate_below_threshold') return 'Aceptación ' + cell.rate + ' % por debajo del ' + t.min_rate + ' % exigido.';
    return '';
  }
  // Quita lo elegido que el servidor ya refleja o que dejó de existir.
  function reconcile(next, current) {
    const kept = {};
    Object.entries(current).forEach(([key, level]) => {
      const found = find(key, next);
      if (found && found.cell.level !== level) kept[key] = level;
    });
    return kept;
  }

  async function load() {
    if (fatalRef.current) return;
    if (read.current) read.current.abort();
    const mine = new AbortController();
    read.current = mine;
    try {
      const next = await client.get('autonomy', { signal: mine.signal });
      if (read.current !== mine) return;
      setStaged((current) => reconcile(next, current));
      dataRef.current = next;
      setData(next);
      setListError(false);
      setLoadError(null);
      setStatus((now) => (/^Cargando/.test(now) ? '' : now));
    } catch (error) {
      if ((error && error.name === 'AbortError') || read.current !== mine || deny(error)) return;
      setListError(true);
      setLoadError(error);
      setStatus(dataRef.current ? 'No se pudo actualizar. Se muestran los últimos datos.' : '');
    }
  }
  useEffect(() => {
    load();
    return () => { if (read.current) read.current.abort(); };
  }, []);

  function stage(key, level) {
    const found = find(key);
    if (!found) return;
    if (RANK[level] > RANK[found.cell.level] && found.cell.raise_blocked !== null) {
      setStatus('No puede subir ' + intentName(found.intent) + ' en ' + channelName(found.channel) + '. ' + reasonText(found.cell));
      return;
    }
    setStaged((current) => {
      const next = { ...current };
      if (level === found.cell.level) delete next[key]; else next[key] = level;
      return next;
    });
    if (notice && notice.key === key && notice.level !== level) setNotice(null);
    setStatus('');
  }
  function undo(key) {
    setStaged((current) => { const next = { ...current }; delete next[key]; return next; });
    if (notice && notice.key === key) setNotice(null);
    setFocusKey(key);
  }

  function applyChange(key) {
    if (busyRef.current || fatalRef.current) return;
    const found = find(key);
    const level = stagedRef.current[key];
    if (!found || level === undefined) return;
    if (RANK[level] > RANK[found.cell.level]) {
      if (found.cell.raise_blocked !== null) { setStatus('No puede subir. ' + reasonText(found.cell)); return; }
      openDialog(key, level);
      return;
    }
    submit(key, level, false);
  }
  async function submit(key, level, confirmed) {
    const found = find(key);
    if (!found || busyRef.current || fatalRef.current) return;
    const body = { intent: found.intent, channel: found.channel, level, version: found.cell.version, confirmed };
    const signature = JSON.stringify(body);
    const idem = attempts.current.keyFor(signature);
    busyRef.current = true;
    setBusy(true);
    setStatus('Aplicando el cambio…');
    try {
      const next = await client.post('autonomy/levels', body, { key: idem });
      attempts.current.release(signature);
      dataRef.current = next;
      setStaged((current) => { const kept = { ...current }; delete kept[key]; return reconcile(next, kept); });
      setNotice(null);
      setData(next);
      setStatus(intentName(found.intent) + ' en ' + channelName(found.channel) + ': ahora ' + levelName(level) + '. Surte efecto desde el siguiente turno.');
      setFocusKey(key);
    } catch (error) {
      if (error.status === 401 && deny(error)) return;
      if (error.status === 409) {
        // Otro cambio se adelantó. Se relee y se conserva lo elegido para reaplicarlo sobre la versión vigente.
        attempts.current.release(signature);
        setNotice({ kind: 'conflict', key, level });
        busyRef.current = false;
        setBusy(false);
        await load();
        setStatus('');
        return;
      }
      if (error.status && error.status < 500) attempts.current.release(signature);
      setNotice({ kind: error.status === 403 ? 'forbidden' : error.status === 400 ? 'invalid' : 'error', key, level, confirmed });
      setStatus('');
      // Un 403 de escritura es de esta operación: la recarga decide si el permiso de lectura también se retiró.
      if (error.status === 403) await load();
    } finally {
      busyRef.current = false;
      setBusy(false);
    }
  }

  // ---- Subir: tres ejemplos recientes y una confirmación explícita ----
  function openDialog(key, level) {
    const found = find(key);
    setDialog({ key, level, intent: found.intent, channel: found.channel, examples: [], status: 'Cargando ejemplos…', error: false, ready: false });
    loadExamples({ key, level, intent: found.intent, channel: found.channel });
  }
  async function loadExamples(context) {
    setDialog((d) => (d && d.key === context.key ? { ...d, status: 'Cargando ejemplos…', error: false } : d));
    try {
      const result = await client.get('autonomy/examples', { query: { intent: context.intent, via: context.channel } });
      setDialog((d) => {
        if (!d || d.key !== context.key) return d;
        if (result.examples.length === 0) return { ...d, examples: [], status: 'No hay ejemplos recientes que revisar. No se puede subir sin verlos.', ready: false };
        return { ...d, examples: result.examples, status: '', ready: true };
      });
    } catch (error) {
      if (deny(error)) return;
      setDialog((d) => (d && d.key === context.key ? { ...d, status: '', error: true } : d));
    }
  }
  function closeDialog() {
    const key = dialog && dialog.key;
    setDialog(null);
    if (key) setFocusKey(key);
  }
  function confirmRaise(event) {
    event.preventDefault();
    if (!dialog || !dialog.ready) return;
    const { key, level } = dialog;
    setDialog(null);
    submit(key, level, true);
  }
  function retryNotice() {
    if (!notice || busyRef.current) return;
    if (notice.kind !== 'conflict' && notice.confirmed) submit(notice.key, notice.level, true);
    else applyChange(notice.key);
  }

  // ---- Pintado ----
  if (fatal) {
    return (
      <div className="bsc-app__view bsc-asst" data-view="assistant-autonomy">
        <FatalState kind={fatal} heading="Autonomía por intención y canal" config={config} forbidden="Tu permiso para configurar la autonomía fue retirado." />
      </div>
    );
  }
  if (!data) {
    return (
      <div className="bsc-app__view bsc-asst" data-view="assistant-autonomy">
        {listError
          ? <ApiState error={loadError} config={config} heading="Autonomía por intención y canal" subject="la autonomía" onRetry={() => { setListError(false); setStatus('Cargando la autonomía…'); load(); }} />
          : <><Heading>Autonomía por intención y canal</Heading><Loading text="Cargando la autonomía…" /></>}
      </div>
    );
  }

  const t = data.thresholds;
  const empty = data.intents.length === 0;
  let noticeBox = null;
  if (notice) {
    const found = find(notice.key);
    const name = found ? intentName(found.intent) + ' en ' + channelName(found.channel) : notice.key;
    const stale = notice.kind === 'conflict' && found && RANK[notice.level] > RANK[found.cell.level] && found.cell.raise_blocked !== null;
    let text;
    if (notice.kind === 'conflict') {
      text = name + ' cambió mientras decidías.' + (found ? ' Ahora está en ' + levelName(found.cell.level) + '.' : '') + ' Tu cambio: ' + levelName(notice.level) + '.' + (stale ? ' Ya no puede subir: ' + reasonText(found.cell) : '');
    } else {
      const head = 'No se aplicó el cambio de ' + name + ' a ' + levelName(notice.level) + ': ';
      text = notice.kind === 'forbidden' ? head + 'sin permiso para cambiar la autonomía. Tu elección sigue aquí.' : notice.kind === 'invalid' ? head + 'el servidor lo rechazó. Revisa la elección.' : head + 'no se pudo completar. Tu elección sigue aquí.';
    }
    noticeBox = (
      <Notice
        data-notice
        actions={(
          <>
            <button type="button" className="bsc-app__button" data-notice-discard onClick={() => { undo(notice.key); }}>Descartar mi cambio</button>
            {notice.kind === 'invalid' || stale ? null : <button type="button" className="bsc-app__button bsc-app__button--solid" data-notice-retry disabled={busy} onClick={retryNotice}>{notice.kind === 'conflict' ? 'Aplicar sobre la versión actual' : 'Reintentar'}</button>}
          </>
        )}
      >
        <p data-notice-text>{text}</p>
      </Notice>
    );
  }

  return (
    <div className="bsc-app__view bsc-asst bsc-asst--autonomy" data-view="assistant-autonomy" ref={root}>
      <Heading>Autonomía por intención y canal</Heading>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {listError ? <button type="button" className="bsc-app__button" data-retry onClick={() => { setStatus('Cargando la autonomía…'); load(); }}>Reintentar</button> : null}
      {empty ? <p data-empty>No hay intenciones configurables todavía.</p> : null}
      {noticeBox}
      {!empty ? (
        <div className="bsc-asst__grid" data-content>
          <section className="bsc-asst__card bsc-asst__card--wide" aria-labelledby="bsc-autonomy-matrix">
            <h2 id="bsc-autonomy-matrix">Nivel por intención y canal</h2>
            <p className="bsc-asst__hint">Elegir un nivel no lo aplica: pulsa «Aplicar». Bajar a sugerencia surte efecto desde el siguiente turno. Subir pide confirmación y muestra tres ejemplos recientes.</p>
            <ul className="bsc-asst__rows" data-matrix aria-label="Intenciones que pueden ser automáticas">
              {data.intents.filter((row) => row.allowed).map((row) => (
                <li className="bsc-asst__row" data-intent={row.intent} key={row.intent}>
                  <h3>{intentName(row.intent)}</h3>
                  <div className="bsc-asst__cells">
                    {row.cells.map((cell) => {
                      const key = keyOf(row.intent, cell.channel);
                      const id = 'bsc-autonomy-' + row.intent + '-' + cell.channel;
                      const name = intentName(row.intent) + ' en ' + channelName(cell.channel);
                      const level = staged[key];
                      const pending = level !== undefined;
                      return (
                        <div className="bsc-asst__cell" data-cell={key} data-auto={cell.level === 'suggest' ? 'no' : 'yes'} data-pending={pending ? 'yes' : 'no'} key={key}>
                          <label className="bsc-asst__channel" htmlFor={id}>{channelName(cell.channel)}</label>
                          <select id={id} data-role="select" aria-label={'Nivel de ' + name} value={pending ? level : cell.level} onChange={(e) => stage(key, e.target.value)}>
                            {Object.keys(LEVELS).map((option) => <option value={option} key={option} disabled={RANK[option] > RANK[cell.level] && cell.raise_blocked !== null}>{LEVELS[option]}</option>)}
                          </select>
                          <p className="bsc-asst__stat">{cell.sample === 0 ? 'Sin muestra en ' + t.window_days + ' días' : 'Aceptación (' + t.window_days + ' d): ' + cell.rate + ' % · ' + cell.sample}</p>
                          {cell.raise_blocked !== null && cell.level !== 'drafted' ? <p className="bsc-asst__why">{'No puede subir. ' + reasonText(cell)}</p> : null}
                          <p className="bsc-asst__pending" data-pending-text hidden={!pending}>Sin aplicar</p>
                          <div className="bsc-asst__actions">
                            <button type="button" className="bsc-app__button bsc-app__button--solid" data-apply data-role="apply" hidden={!pending} disabled={busy} aria-label={'Aplicar cambio de ' + name} onClick={() => applyChange(key)}>Aplicar</button>
                            <button type="button" className="bsc-app__button" data-undo data-role="undo" hidden={!pending} aria-label={'Descartar cambio de ' + name} onClick={() => undo(key)}>Descartar</button>
                          </div>
                        </div>
                      );
                    })}
                  </div>
                </li>
              ))}
            </ul>
          </section>
          <section className="bsc-asst__card" aria-labelledby="bsc-autonomy-rules">
            <h2 id="bsc-autonomy-rules">Cómo sube y baja un nivel</h2>
            <ul className="bsc-asst__bullets" data-rules>
              <li>{'Subir exige al menos ' + t.min_sample + ' desenlaces en ' + t.window_days + ' días y ' + t.min_rate + ' % de sugerencias aceptadas tal cual. Las editadas cuentan en contra.'}</li>
              <li>Bajar siempre se permite. También baja sola tras una racha de descartes o una aceptación baja, y avisa al equipo.</li>
              {t.sample_every > 0 && t.max_consecutive_auto !== null ? <li>{'En automático, 1 de cada ' + t.sample_every + ' turnos pasa por una asesora para seguir midiendo, así que nunca hay más de ' + t.max_consecutive_auto + ' seguidas sin revisión.'}</li> : null}
            </ul>
          </section>
          <section className="bsc-asst__card" aria-labelledby="bsc-autonomy-never">
            <h2 id="bsc-autonomy-never">Nunca automáticas</h2>
            <p data-never>Nunca son automáticas las respuestas sobre salud, reclamos o dinero ni las que salen sin fuente: siempre responde una asesora. La pantalla no ofrece selector para ellas y el servidor rechaza subirlas.</p>
            <ul className="bsc-asst__bullets" data-locked-list aria-label="Intenciones que siempre atiende una asesora">
              {data.intents.filter((row) => !row.allowed).map((row) => (
                <li className="bsc-asst__locked" data-locked={row.intent} key={row.intent}>
                  <strong>{intentName(row.intent)}</strong> <span>Siempre asesora</span> <small>{LOCKED_WHY[row.intent] || 'sin fuente'}</small>
                </li>
              ))}
            </ul>
          </section>
          <section className="bsc-asst__card bsc-asst__card--wide" aria-labelledby="bsc-autonomy-history">
            <h2 id="bsc-autonomy-history">Historial de cambios</h2>
            {data.history.length === 0 ? <p data-history-empty>Todavía no hay cambios de nivel.</p> : null}
            <ol className="bsc-asst__history" data-history aria-label="Cambios de nivel, del más reciente al más antiguo">
              {data.history.map((change, index) => (
                <li key={index}>
                  <time>{when(change.at, 'Fecha desconocida')}</time>
                  {' · ' + intentName(change.intent) + ' · ' + channelName(change.channel) + ': ' + levelName(change.from) + ' → ' + levelName(change.to) + ' · ' + (change.actor_name || 'Sistema') + ' (' + (REASONS[change.reason] || change.reason) + ')'}
                </li>
              ))}
            </ol>
          </section>
        </div>
      ) : null}

      <Modal open={dialog !== null} onCancel={closeDialog} labelledBy="bsc-autonomy-dialog-title" className="bsc-asst__raise" focus="[data-cancel]">
        {dialog ? (
          <form data-form onSubmit={confirmRaise}>
            <h2 id="bsc-autonomy-dialog-title">{'Subir ' + intentName(dialog.intent) + ' en ' + channelName(dialog.channel) + ' a ' + levelName(dialog.level)}</h2>
            <p>Desde el siguiente turno el asistente responderá esta intención sin una asesora. Revisa tres respuestas recientes que una asesora aceptó.</p>
            <ol className="bsc-asst__examples" data-examples aria-label="Ejemplos recientes">
              {dialog.examples.map((example, index) => <li key={index}><span>{example.text}</span> <small>{(OUTCOMES[example.outcome] || 'Aceptada') + ' · ' + when(example.at, 'Fecha desconocida')}</small></li>)}
            </ol>
            <p className="bsc-asst__hint" data-examples-status role="status" aria-live="polite">{dialog.status}</p>
            {dialog.error ? <p className="bsc-asst__error" data-examples-error role="alert">No se pudieron cargar los ejemplos. No se puede confirmar sin verlos.</p> : null}
            <div className="bsc-asst__actions">
              {dialog.error ? <button type="button" className="bsc-app__button" data-examples-retry onClick={() => loadExamples(dialog)}>Reintentar ejemplos</button> : null}
              <button type="button" className="bsc-app__button" data-cancel onClick={closeDialog}>Cancelar</button>
              <button type="submit" className="bsc-app__button bsc-app__button--solid" data-confirm disabled={!dialog.ready}>Confirmar y subir</button>
            </div>
          </form>
        ) : null}
      </Modal>
    </div>
  );
}

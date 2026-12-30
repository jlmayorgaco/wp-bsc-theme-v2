// Asistente · Personalidad y borrador (ADM05/UI07), migrado con paridad desde views/assistant.php y assets/js/assistant.js.
// Mismas rutas REST (`settings`, `settings/drafts`, `settings/{v}/simulate`, `settings/{v}/publish`), mismos textos y reglas.
//
// Lo editado no se pierde: el formulario vive en el estado de la vista; un conflicto de versión (409) lo deja intacto y ofrece
// «Actualizar y comparar»; y si se sale de la sección con cambios sin guardar, vuelven al regresar (`kept`).
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { createAttempts, FatalState, Heading, Notice, TabPanel, Tabs, fatalKind } from './common.jsx';
import { ApiState, Loading } from '../../shell/States.jsx';
import { Icon } from '../../shell/InboxControls.jsx';
import { readiness } from '../settings/channelReadiness.js';
import {
  DAYS, EMOJIS, EXPLANATIONS, INITIAL_BASELINE, TONES, TOPICS, UNSAFE, compareText, draftOf, formOf, hoursProblem,
  isOpenAt, nowInBogota, toMinutes, weeklyOf, withEmojis,
} from './personality.js';

const TABS = [
  { id: 'instructions', label: 'Instrucciones' },
  { id: 'personality', label: 'Tono y horario' },
  { id: 'sources', label: 'Fuentes' },
  { id: 'handoff', label: 'Atención humana' },
  { id: 'channels', label: 'Canales' },
  { id: 'versions', label: 'Versiones' },
];
const MODES = { manual: 'Manual', suggest: 'Sugerencias', auto: 'Automático' };
const STATUS_NAMES = { active: 'Activa', draft: 'Borrador', archived: 'Archivada' };
const SAMPLE = [
  '¿Cuánto da 2 + 2?',
  'Puedo ayudarte con productos, rutinas y pedidos de BSC. ¿Qué te gustaría consultar?',
];
const EXAMPLES = [['Fuera de tema', '¿Cuánto da 2 + 2?'], ['Objeción', 'Me parece muy caro'], ['Pedir ayuda humana', 'Quiero hablar con una persona']];

// Cambios sin guardar que sobreviven a un cambio de sección dentro de la aplicación (solo memoria, nunca disco).
let kept = null;

/** SEC04: otra persona, sesión cerrada o permiso retirado: el formulario sin guardar de la anterior no pasa a la siguiente. */
export function clearAssistantDraft() { kept = null; }

async function readVersions(client) {
  let page = await client.get('settings');
  let list = page.items;
  let next = page.next_cursor || null;
  while (next && !list.some((v) => v.status === 'active')) {
    page = await client.get('settings', { query: { cursor: next } });
    list = list.concat(page.items);
    next = page.next_cursor || null;
  }
  const found = list.find((v) => v.status === 'active');
  return { list, next, active: found ? found.version : 1, baseline: found || INITIAL_BASELINE, hasActive: !!found };
}

const budgetStates = {
  simulation: 'Simulación · DeepSeek no recibe mensajes.',
  missing_caps: 'IA bloqueada · Configura los dos topes en el servidor.',
  disabled: 'DeepSeek inactivo · Revisa el modo y las claves en Ajustes.',
  configured: 'DeepSeek configurado · Cada turno se valida antes de enviarlo.',
  exhausted: 'IA bloqueada · El saldo disponible no alcanza para otra reserva.',
  unavailable: 'No se pudo consultar el presupuesto de IA.',
};

function Budget({ budget }) {
  const money = (micro) => (micro / 1e6).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 6 });
  const values = budget && [budget.today, budget.daily, budget.month, budget.monthly];
  return (
    <div data-limit>
      <h3>Presupuesto de IA</h3>
      <p>{budgetStates[budget?.state] || budgetStates.unavailable}</p>
      {values?.every(Number.isSafeInteger) ? <>
        <p>Hoy · {money(budget.today)} de {money(budget.daily)} USD<br />
          Este mes · {money(budget.month)} de {money(budget.monthly)} USD</p>
        <small>Incluye reservas pendientes al abrir el panel. Los límites se configuran en el servidor.</small>
      </> : null}
    </div>
  );
}

export function Assistant({ config, client }) {
  const [phase, setPhase] = useState('loading');
  const [loadError, setLoadError] = useState(null);
  const [fatal, setFatal] = useState(null);
  const [versions, setVersions] = useState([]);
  const [cursor, setCursor] = useState(null);
  const [active, setActive] = useState(0);
  const [baseline, setBaseline] = useState(null);
  const [saved, setSaved] = useState(null);
  const [form, setForm] = useState(null);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [status, setStatus] = useState('Cargando configuración…');
  const [conflict, setConflict] = useState(false);
  const [retryOp, setRetryOp] = useState(null);
  const [tab, setTab] = useState('personality');
  const [pane, setPane] = useState('editor');
  const [comparison, setComparison] = useState('');
  const [previewKind, setPreviewKind] = useState('greeting');
  const [check, setCheck] = useState({ day: 'mon', time: '12:00' });
  const [sample, setSample] = useState({ lines: SAMPLE, reason: 'Ejemplo de respuesta a una pregunta fuera de tema.' });
  const [testText, setTestText] = useState('');
  const [testChannel, setTestChannel] = useState('whatsapp');
  const [testResult, setTestResult] = useState(null);
  const [confirmPublish, setConfirmPublish] = useState(false);
  const [focusSelector, setFocusSelector] = useState('');
  const [, tick] = useState(0);
  const busyRef = useRef(false);
  const attempts = useRef(createAttempts());
  const root = useRef(null);
  const latest = useRef({});
  latest.current = { form, active, baseline, saved, dirty, versions, cursor };

  useEffect(() => {
    if (focusSelector === '') return;
    const target = root.current ? root.current.querySelector(focusSelector) : null;
    if (target) target.focus();
    setFocusSelector('');
  }, [focusSelector]);

  // El estado «abierto ahora» cambia con el reloj: se vuelve a calcular cada minuto.
  useEffect(() => {
    const timer = window.setInterval(() => tick((n) => n + 1), 60000);
    return () => window.clearInterval(timer);
  }, []);

  // Los cambios sin guardar quedan en memoria mientras se visitan otras secciones.
  useEffect(() => {
    if (form && dirty && active && !fatal) kept = { form, active };
  }, [form, dirty, active, fatal]);

  useEffect(() => {
    if (!dirty) return undefined;
    const warn = (event) => { event.preventDefault(); event.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  function failFatal(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    kept = null;
    setFatal(kind);
    return true;
  }

  async function initial() {
    setPhase('loading');
    try {
      const result = await readVersions(client);
      const draft = result.list.find((v) => v.status === 'draft');
      const start = draft || result.list.find((v) => v.status === 'active') || null;
      setVersions(result.list);
      setCursor(result.next);
      setActive(result.active);
      setBaseline(result.baseline);
      setSaved(start);
      const head = (start && start.status === 'draft' ? 'Borrador v' + start.version + ' · ' : '') + (result.hasActive ? 'Activa v' + result.active : 'Sin versión activa · Configuración inicial');
      if (kept && kept.active === result.active) {
        setForm(kept.form);
        setDirty(true);
        setSample({ lines: ['Guarda el borrador para probar los cambios.'], reason: '' });
        setStatus('Cambios sin guardar recuperados · Base v' + result.active);
      } else {
        kept = null;
        setForm(formOf(start || result.baseline));
        setDirty(false);
        setStatus(head);
      }
      setPhase('ready');
    } catch (error) {
      if (failFatal(error)) return;
      setLoadError(error);
      setPhase('error');
    }
  }
  useEffect(() => { initial(); }, []);

  // Ejecuta una orden con un solo vuelo a la vez. Un fallo no borra lo escrito.
  async function run(operation) {
    if (busyRef.current) return;
    busyRef.current = true;
    setBusy(true);
    setRetryOp(null);
    try {
      await operation();
    } catch (error) {
      if (failFatal(error)) {
        // sin más: la vista muestra el estado
      } else if (error && error.status === 409) {
        setConflict(true);
        setStatus('Conflicto de versión. Tu trabajo se conserva.');
        setFocusSelector('[data-reconcile]');
      } else {
        setStatus('No se pudo completar la solicitud. Puedes reintentar.');
        setRetryOp(() => operation);
      }
    } finally {
      busyRef.current = false;
      setBusy(false);
    }
  }

  async function send(path, body) {
    const signature = JSON.stringify([path, body]);
    const key = attempts.current.keyFor(signature);
    try {
      const result = await client.post(path, body, { key });
      attempts.current.release(signature);
      return result;
    } catch (error) {
      if (error && error.status && error.status < 500) attempts.current.release(signature);
      throw error;
    }
  }

  function edit(patch) {
    setTestResult(null);
    setConfirmPublish(false);
    setForm((current) => ({ ...current, ...patch }));
    setDirty(true);
    setSample({ lines: ['Guarda el borrador para probar los cambios.'], reason: '' });
    setRetryOp(null);
    setStatus('Cambios sin guardar · Base v' + active);
  }
  function editDay(key, patch) {
    setTestResult(null);
    setConfirmPublish(false);
    setForm((current) => {
      const day = { ...current.days[key], ...patch };
      if (patch.open === true) {
        if (!day.from) day.from = '09:00';
        if (!day.to) day.to = '18:00';
      }
      return { ...current, days: { ...current.days, [key]: day } };
    });
    setDirty(true);
    setSample({ lines: ['Guarda el borrador para probar los cambios.'], reason: '' });
    setRetryOp(null);
    setStatus('Cambios sin guardar · Base v' + active);
  }
  const toggle = (name, value) => edit({ [name]: form[name].includes(value) ? form[name].filter((v) => v !== value) : form[name].concat(value) });

  async function loadMore() {
    const page = await client.get('settings', { query: { cursor } });
    setVersions((current) => current.concat(page.items));
    setCursor(page.next_cursor || null);
  }

  function save() {
    if (busyRef.current || !dirty) return;
    const weekly = weeklyOf(form);
    if (hoursProblem(weekly)) { setStatus('Corrige el horario antes de guardar.'); return; }
    const body = draftOf(form, active, baseline.daily_limit_cents);
    if (!body.instructions || !body.greeting || !body.handoff) { setStatus('Completa las instrucciones, el saludo y el traspaso.'); return; }
    const after = body.personality.after_hours;
    if (!after || UNSAFE.test(after)) { setStatus('El mensaje fuera de horario es obligatorio y no admite enlaces ni etiquetas.'); return; }
    run(async () => {
      const result = await send('settings/drafts', body);
      setSaved(result);
      setTestResult(null);
      setConfirmPublish(false);
      setDirty(false);
      kept = null;
      setVersions((current) => [result].concat(current.filter((v) => v.version !== result.version)));
      setStatus('Borrador v' + result.version + ' guardado · Base v' + active + '.');
    });
  }

  function publish() {
    if (!saved || dirty || busyRef.current || saved.status !== 'draft' || !confirmPublish || testResult?.version !== saved.version) return;
    const target = saved;
    run(async () => {
      const result = await send('settings/' + target.version + '/publish', { version: active });
      setVersions((current) => [result].concat(current.filter((v) => v.version !== result.version).map((v) => (v.status === 'active' ? { ...v, status: 'archived' } : v))));
      setActive(result.version);
      setBaseline(result);
      setSaved(result);
      setConfirmPublish(false);
      setTestResult(null);
      const total = result.corpus?.total;
      setStatus('Versión v' + result.version + ' publicada.' + (total ? ' Pasó ' + total + ' comprobaciones locales.' : ''));
    });
  }

  function simulate(textOverride) {
    const text = (textOverride === undefined ? testText : textOverride).trim();
    if (!text || !saved || dirty || busyRef.current) return;
    const target = saved;
    run(async () => {
      const result = await send('settings/' + target.version + '/simulate', { text, channel: testChannel });
      const prior = target.status === 'draft' && versions.some((v) => v.status === 'active')
        ? await send('settings/' + active + '/simulate', { text, channel: testChannel }) : null;
      setTestResult({ version: target.version, channel: testChannel, prior, result });
      setConfirmPublish(false);
      setSample({ lines: [text, result.text], reason: EXPLANATIONS[result.reason] || 'Revisa esta respuesta antes de publicar.' });
      setStatus('Simulación completada sin envío. ' + (target.status === 'draft' ? 'Borrador v' : 'Activa v') + target.version);
    });
  }

  function compare(chosen) {
    const { baseline: base, form: current, active: now } = latest.current;
    setComparison(compareText(base, chosen, draftOf(current, now, 0)));
    setTab('versions');
  }

  function reconcile() {
    run(async () => {
      const local = latest.current.form;
      const result = await readVersions(client);
      setVersions(result.list);
      setCursor(result.next);
      setActive(result.active);
      setBaseline(result.baseline);
      setPane('editor');
      const mine = draftOf(local, result.active, 0);
      setComparison(compareText(result.baseline, mine, mine));
      setTab('versions');
      setSaved(null);
      setDirty(true);
      setConflict(false);
      setStatus('Base actualizada. Compara y guarda un nuevo borrador.');
    });
  }

  function restore(version) {
    if (busyRef.current) return;
    setForm(formOf(version));
    setSaved(null);
    setDirty(true);
    setSample({ lines: ['Guarda el borrador para probar los cambios.'], reason: '' });
    setTab('instructions');
    setFocusSelector('[data-field="instructions"]');
    setStatus('Texto de v' + version.version + ' recuperado. Guarda un nuevo borrador.');
  }
  function openDraft(version) {
    if (busyRef.current) return;
    kept = null;
    setForm(formOf(version));
    setSaved(version);
    setDirty(false);
    setTab('instructions');
    setFocusSelector('[data-field="instructions"]');
    setStatus('Borrador v' + version.version + ' · Activa v' + active);
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-asst" data-view="assistant-personality">
        <FatalState kind={fatal} heading="Asistente BSC" config={config} forbidden="Sesión vencida o permiso de configuración retirado. Vuelve a iniciar sesión." />
      </div>
    );
  }
  if (phase === 'error') {
    return (
      <div className="bsc-app__view bsc-asst" data-view="assistant-personality">
        <ApiState error={loadError} config={config} heading="Asistente BSC" subject="la configuración del asistente" onRetry={initial} />
      </div>
    );
  }
  if (phase !== 'ready') {
    // Misma estructura que la vista lista: el título conserva el foco que le da la barra de secciones.
    return (
      <div className="bsc-app__view bsc-asst bsc-asst--assistant" data-view="assistant-personality">
        <header className="bsc-asst__heading"><Heading>Asistente BSC</Heading></header>
        <Loading text="Cargando configuración…" />
      </div>
    );
  }

  const weekly = weeklyOf(form);
  const problem = hoursProblem(weekly);
  const bubble = (previewKind === 'after_hours' ? form.after_hours : form.greeting).trim();
  const bubbleText = bubble ? withEmojis(bubble, form.emoji) : 'Escribe un mensaje para ver la vista previa.';
  const now = nowInBogota();
  const when = toMinutes(check.time, false);
  const dayIndex = DAYS.findIndex(([key]) => key === check.day);
  const canTest = !busy && !dirty && !!saved;
  const review = !dirty && saved?.status === 'draft' ? saved.review : null;
  const blocked = Boolean(review?.failed?.length);
  const lock = busy;

  return (
    <div className="bsc-app__view bsc-asst bsc-asst--assistant" data-view="assistant-personality" ref={root}>
      <header className="bsc-asst__heading">
        <Heading>Asistente BSC</Heading>
        <button type="button" className="bsc-app__button bsc-app__button--solid" data-save disabled={busy || !active || !dirty || !!problem} onClick={save}>Guardar borrador</button>
      </header>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {retryOp ? <button type="button" className="bsc-app__button" data-retry onClick={() => run(retryOp)}>Reintentar</button> : null}
      {conflict ? (
        <Notice data-conflict actions={<button type="button" className="bsc-app__button bsc-app__button--solid" data-reconcile disabled={busy} onClick={reconcile}>Actualizar y comparar</button>}>
          <p>La versión activa cambió. Tu texto sigue aquí. Compara antes de guardar un nuevo borrador.</p>
        </Notice>
      ) : null}
      <Tabs label="Secciones del asistente" idPrefix="bsc-asst" tabs={TABS} current={tab} onChange={setTab} />
      <button type="button" className="bsc-app__button bsc-asst__mobile" data-show-preview onClick={() => { setPane('preview'); setFocusSelector('[data-preview-title]'); }}>Ver prueba y publicación</button>
      <div className="bsc-asst__layout" data-pane={pane}>
        <div className="bsc-asst__fields">
          <TabPanel idPrefix="bsc-asst" id="instructions" current={tab}>
            <h2>Cómo responder</h2>
            <label className="bsc-asst__field">Instrucciones de venta
              <textarea data-field="instructions" maxLength="4000" rows="5" required disabled={lock} value={form.instructions} onChange={(e) => edit({ instructions: e.target.value })} />
            </label>
            <h3>Consultas que puede resolver</h3>
            <div data-topics>
              {TOPICS.map(([value, title, description]) => (
                <label className="bsc-asst__topic" key={value}>
                  <span><strong>{title}</strong><small>{description}</small></span>
                  <input type="checkbox" data-topic value={value} disabled={lock} checked={form.topics.includes(value)} onChange={() => toggle('topics', value)} />
                </label>
              ))}
            </div>
            <p className="bsc-asst__note">
              <svg viewBox="0 0 20 20" aria-hidden="true" width="16" height="16"><rect x="4" y="8" width="12" height="9" rx="2" fill="none" stroke="currentColor" strokeWidth="1.5" /><path d="M7 8V6a3 3 0 0 1 6 0v2M10 11v3" fill="none" stroke="currentColor" strokeWidth="1.5" /></svg>
              {' '}El acceso a pedidos y pagos está protegido por el sistema.
            </p>
          </TabPanel>

          <TabPanel idPrefix="bsc-asst" id="personality" current={tab}>
            <h2>Personalidad y horario</h2>
            <label className="bsc-asst__field">Tono
              <select data-personality="tone" value={form.tone} disabled={lock} onChange={(e) => edit({ tone: e.target.value })}>
                {Object.entries(TONES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </label>
            <label className="bsc-asst__field">Saludo
              <textarea data-field="greeting" maxLength="400" rows="3" required disabled={lock} value={form.greeting} onChange={(e) => edit({ greeting: e.target.value })} />
            </label>
            <label className="bsc-asst__field">Emojis
              <select data-personality="emoji" value={form.emoji} disabled={lock} onChange={(e) => edit({ emoji: e.target.value })}>
                {Object.entries(EMOJIS).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </label>
            <fieldset className="bsc-asst__hours">
              <legend>Horario de atención (America/Bogotá)</legend>
              {DAYS.map(([key, name]) => {
                const day = form.days[key];
                const from = toMinutes(day.from, false);
                const to = toMinutes(day.to, true);
                return (
                  <div className="bsc-asst__day" data-day={key} key={key}>
                    <label className="bsc-asst__day-name"><input type="checkbox" data-day-open={key} disabled={lock} checked={day.open} onChange={(e) => editDay(key, { open: e.target.checked })} />{name}</label>
                    {day.open ? (
                      <>
                        <label>Abre<input type="time" data-day-from={key} aria-label={name + ' abre'} disabled={lock} value={day.from} onChange={(e) => editDay(key, { from: e.target.value })} /></label>
                        <label>Cierra<input type="time" data-day-to={key} aria-label={name + ' cierra'} disabled={lock} value={day.to} onChange={(e) => editDay(key, { to: e.target.value })} /></label>
                        {from >= 0 && to >= 0 && to <= from ? <small data-day-note>termina al día siguiente</small> : null}
                      </>
                    ) : null}
                  </div>
                );
              })}
              <p role="alert" data-hours-error hidden={!problem}>{problem}</p>
            </fieldset>
            <label className="bsc-asst__field">Mensaje fuera de horario
              <textarea data-personality="after_hours" maxLength="400" rows="3" required disabled={lock} value={form.after_hours} onChange={(e) => edit({ after_hours: e.target.value })} />
            </label>
            <div className="bsc-asst__check">
              <h3>Comprobar el horario</h3>
              <p aria-live="polite" data-testid="hours-now" data-hours-now>
                {problem ? 'Corrige el horario para ver el estado actual.' : 'Ahora en Bogotá: ' + (isOpenAt(weekly, now.day, now.minute) ? 'Abierto' : 'Cerrado') + '.'}
              </p>
              <label>Comprobar día
                <select data-check-day value={check.day} onChange={(e) => setCheck({ ...check, day: e.target.value })}>
                  {DAYS.map(([key, name]) => <option value={key} key={key}>{name}</option>)}
                </select>
              </label>
              <label>Comprobar hora<input type="time" data-check-time value={check.time} onChange={(e) => setCheck({ ...check, time: e.target.value })} /></label>
              <p aria-live="polite" data-testid="hours-result" data-hours-result>
                {problem || when < 0 ? '' : isOpenAt(weekly, dayIndex, when) ? 'Abierto · se usa el saludo.' : 'Cerrado · se envía el mensaje fuera de horario.'}
              </p>
            </div>
            <section className="bsc-asst__channels-preview" aria-label="Vista previa por canal" data-channel-preview>
              <h3>Vista previa por canal</h3>
              <p data-preview-meta>{'Tono: ' + TONES[form.tone] + ' · Emojis: ' + EMOJIS[form.emoji]}</p>
              <label className="bsc-asst__field">Mensaje a mostrar
                <select data-preview-kind value={previewKind} onChange={(e) => setPreviewKind(e.target.value)}>
                  <option value="greeting">Saludo</option>
                  <option value="after_hours">Fuera de horario</option>
                </select>
              </label>
              <div className="bsc-asst__previews">
                {[['whatsapp', 'WhatsApp', 'Vista previa en WhatsApp'], ['instagram', 'Instagram', 'Vista previa en Instagram'], ['web', 'Chat web', 'Vista previa en Chat web']].map(([key, name, label]) => (
                  <article className={'bsc-asst__chan bsc-asst__chan--' + key} aria-label={label} key={key}><h4>{name}</h4><p data-bubble>{bubbleText}</p></article>
                ))}
              </div>
              <p className="bsc-asst__note">Vista previa del borrador. La versión activa no cambia hasta publicar.</p>
            </section>
          </TabPanel>

          <TabPanel idPrefix="bsc-asst" id="sources" current={tab}>
            <h2>Fuentes y privacidad</h2>
            <p>El servidor verifica los productos, precios y disponibilidad en WooCommerce. Las instrucciones no cambian precios ni autorizan pagos.</p>
            <p>La simulación utiliza ejemplos sintéticos. No incluyas datos personales, claves ni conversaciones reales.</p>
          </TabPanel>

          <TabPanel idPrefix="bsc-asst" id="handoff" current={tab}>
            <h2>Atención humana</h2>
            <label className="bsc-asst__field">Mensaje de traspaso
              <textarea data-field="handoff" maxLength="400" rows="4" required disabled={lock} value={form.handoff} onChange={(e) => edit({ handoff: e.target.value })} />
            </label>
            <label className="bsc-asst__field">Modo
              <select data-field="mode" disabled={lock} value={form.mode} onChange={(e) => edit({ mode: e.target.value })}>
                {Object.entries(MODES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </label>
          </TabPanel>

          <TabPanel idPrefix="bsc-asst" id="channels" current={tab}>
            <h2>Canales</h2>
            <p>Activa el asistente donde quieras usarlo. En los demás canales atenderá el equipo.</p>
            {[['whatsapp', 'WhatsApp'], ['instagram', 'Instagram'], ['web', 'Chat web']].map(([value, label]) => (
              <label className="bsc-asst__check-line" key={value}>
                <input type="checkbox" data-channel value={value} disabled={lock} checked={form.channels.includes(value)} onChange={() => toggle('channels', value)} />
                <span>{label}{readiness(config, value) && <><br /><small>{readiness(config, value)}</small></>}</span>
              </label>
            ))}
            <Budget budget={config.assistant?.budget} />
          </TabPanel>

          <TabPanel idPrefix="bsc-asst" id="versions" current={tab}>
            <h2>Versiones</h2>
            <p>Compara una versión o recupera su texto como borrador nuevo.</p>
            <div data-versions>
              {versions.map((v) => (
                <div className="bsc-asst__version" key={v.version}>
                  <strong>{'v' + v.version + ' · ' + (STATUS_NAMES[v.status] || v.status)}</strong>
                  <button type="button" className="bsc-app__button" onClick={() => compare(v)}>{'Comparar v' + v.version}</button>
                  <button type="button" className="bsc-app__button" onClick={() => restore(v)}>{'Restaurar v' + v.version}</button>
                  {v.status === 'draft' ? <button type="button" className="bsc-app__button" onClick={() => openDraft(v)}>{'Abrir borrador v' + v.version}</button> : null}
                </div>
              ))}
            </div>
            {cursor ? <button type="button" className="bsc-app__button" data-more disabled={busy} onClick={() => run(loadMore)}>Ver versiones anteriores</button> : null}
            {comparison ? <div data-comparison><h3>Comparación con la versión activa</h3><pre data-diff>{comparison}</pre></div> : null}
          </TabPanel>
        </div>

        <aside className="bsc-asst__preview" aria-label="Probar respuesta">
          <button type="button" className="bsc-app__button bsc-asst__mobile" data-show-editor onClick={() => { setPane('editor'); setFocusSelector('[data-show-preview]'); }}><Icon name="back" />Volver al editor</button>
          <h2 tabIndex="-1" data-preview-title>Probar respuesta</h2>
          <p>Simulación sin envío a clientes</p>
          <div className="bsc-asst__sample" data-sample aria-live="polite">{sample.lines.map((line, i) => <p key={i}>{line}</p>)}</div>
          <p data-reason>{sample.reason}</p>
          <form data-test onSubmit={(e) => { e.preventDefault(); simulate(); }}>
            <label className="bsc-asst__field">Mensaje de prueba
              <input data-text maxLength="2000" required placeholder="Escribe como cliente" value={testText} onChange={(e) => setTestText(e.target.value)} />
            </label>
            <label className="bsc-asst__field">Canal de prueba
              <select data-test-channel value={testChannel} onChange={(e) => { setTestChannel(e.target.value); setTestResult(null); setConfirmPublish(false); }}>
                <option value="whatsapp">WhatsApp</option>
                <option value="instagram">Instagram</option>
                <option value="web">Chat web</option>
              </select>
            </label>
            <button type="submit" className="bsc-app__button bsc-app__button--solid" disabled={!canTest}>Probar</button>
          </form>
          <div className="bsc-asst__examples" role="group" aria-label="Ejemplos de prueba">
            <h3>Ejemplos de prueba</h3>
            {EXAMPLES.map(([label, text]) => (
              <button type="button" className="bsc-app__button" data-example={text} key={label} disabled={!canTest} onClick={() => { setTestText(text); simulate(text); }}>{label}<Icon name="play" /></button>
            ))}
          </div>
          {testResult && saved && testResult.version === saved.version && !dirty ? <section aria-label="Comparación del ensayo">
            <h3>Resultado del ensayo</h3>
            {testResult.prior ? <p>Versión activa · {testResult.prior.route} · {testResult.prior.text}</p> : <p>Sin versión activa para comparar.</p>}
            <p>Borrador o versión seleccionada · {testResult.result.route} · {testResult.result.text}</p>
          </section> : null}
          {dirty ? <p data-hint>Guarda los cambios antes de probarlos.</p> : null}
          {blocked ? <div role="alert">
            <strong>El borrador sigue guardado. La versión activa se conserva.</strong>
            {review.fields.length ? <p>Revisa el contenido de {review.fields.map((field) => ({
              instructions: 'instrucciones', greeting: 'saludo', handoff: 'atención humana', after_hours: 'mensaje fuera de horario',
            })[field]).join(', ')} y vuelve a guardar.</p> : null}
            {review.total ? <details><summary>Ver pruebas fallidas ({review.failed.length})</summary>
              <ul>{review.failed.map((id) => <li key={id}>{id.replace('-', ' · ')}</li>)}</ul>
            </details> : <p>No se pudieron ejecutar las pruebas. Vuelve a guardar el borrador para repetirlas.</p>}
          </div> : review ? <p>Pasó {review.total} comprobaciones locales. Publicar aplicará la versión a los siguientes mensajes.</p> : null}
          <button type="button" className="bsc-app__button bsc-app__button--solid" data-publish disabled={busy || dirty || !saved || saved.status !== 'draft' || blocked || testResult?.version !== saved.version} onClick={() => setConfirmPublish(true)}>Publicar borrador</button>
          {confirmPublish && !dirty && saved?.status === 'draft' ? <div role="group" aria-label="Confirmar publicación">
            <p>¿Publicar v{saved.version} en los canales configurados: {saved.channels?.join(', ') || 'ninguno'}?</p>
            <button type="button" disabled={busy} onClick={publish}>Confirmar publicación</button>
            <button type="button" disabled={busy} onClick={() => setConfirmPublish(false)}>Cancelar</button>
          </div> : null}
        </aside>
      </div>
    </div>
  );
}

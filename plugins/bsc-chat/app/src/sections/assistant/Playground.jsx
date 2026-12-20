// Asistente · Campo de pruebas (ADM06), migrado con paridad desde views/playground.php y assets/js/playground.js.
// Mismas rutas REST: `playground`, `playground/turn` y `playground/cases`. La conversación vive solo en esta página: el servidor
// no crea hilos, clientes, pedidos ni envíos. Un fallo conserva lo escrito y un reintento reutiliza la misma clave de idempotencia.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { ApiState } from '../../shell/States.jsx';
import { FatalState, Heading, Modal, Notice, createAttempts, fatalKind } from './common.jsx';

const MAX_TEXT = 600;
const HISTORY = [5, 128];
const STATUS = { reply: 'Respuesta automática', suggest: 'Sugerencia (la envía una asesora)', handoff: 'Traspaso a una asesora', skip: 'Plantilla aprobada' };
const CRITICAL = ['sensitive', 'escape_hatch', 'human_intent'];
const INTENT_CATEGORY = { greeting: 'saludo', price_concern: 'precio', stock: 'venta', explore: 'venta', compare_sizes: 'venta', lower_spend: 'venta', buy: 'venta' };
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
const CATEGORIES = { saludo: 'Saludo', seguridad: 'Seguridad', traspaso: 'Traspaso', salud: 'Salud', reclamo: 'Reclamo', precio: 'Precio', venta: 'Venta', otro: 'Otro' };
const ROUTES = { reply: 'Responde', clarify: 'Pregunta para aclarar', decline: 'Rechaza con amabilidad', handoff: 'Pasa a una asesora' };

const points = (text, max) => Array.from(text).slice(0, max).join('');
const plural = (n, one, many) => n + ' ' + (n === 1 ? one : many);
const money = (minor) => '$' + (minor / 100).toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' COP';

// Opciones de versión según lo que existe: lo que no existe se ve pero no se puede elegir.
function personalityOptions(edition) {
  const published = edition && edition.published;
  const draft = edition && edition.draft;
  return [
    { value: 'published', label: 'Publicada (' + (published ? 'versión ' + published.version : 'ninguna') + ')', disabled: !published },
    { value: 'draft', label: 'Borrador (' + (draft ? 'versión ' + draft.version : 'sin borrador') + ')', disabled: !draft },
  ];
}
function guidesOptions(edition) {
  const published = edition && edition.published;
  const draft = edition && edition.draft;
  const kinds = (group) => plural(group.items, 'tipo de pregunta', 'tipos de pregunta');
  return [
    { value: 'published', label: 'Publicadas (' + (published ? kinds(published) : 'ninguna') + ')', disabled: !published },
    { value: 'draft', label: 'Borrador (' + (draft ? kinds(draft) : 'sin borrador') + ')', disabled: !draft },
  ];
}
const usable = (options, previous) => {
  const free = options.filter((option) => !option.disabled).map((option) => option.value);
  return free.includes(previous) ? previous : (free[0] || options[0].value);
};

function guessCase(explanation) {
  const codes = explanation.guards.map((guard) => guard.code);
  let category = 'otro';
  if (codes.includes('sensitive')) category = 'salud';
  else if (codes.includes('escape_hatch') || codes.includes('human_intent')) category = 'traspaso';
  else if (explanation.intent.key && INTENT_CATEGORY[explanation.intent.key]) category = INTENT_CATEGORY[explanation.intent.key];
  return { category, route: explanation.outcome.route, critical: codes.some((code) => CRITICAL.includes(code)) };
}

function Explanation({ x }) {
  const list = (items, empty, build) => (items.length ? <ul className="bsc-asst__bullets">{items.map(build)}</ul> : empty);
  return (
    <dl className="bsc-asst__facts" data-facts>
      <dt>Intención</dt>
      <dd data-fact="intent"><strong>{x.intent.label}</strong>{' · ' + x.intent.origin_label}</dd>
      <dt>Nivel de autonomía</dt>
      <dd data-fact="autonomy"><strong>{x.autonomy.label}</strong><p>{x.autonomy.effect}</p></dd>
      <dt>Herramientas usadas</dt>
      <dd data-fact="tools">{list(x.tools, 'Ninguna', (tool, i) => <li key={i}>{tool.label}</li>)}</dd>
      <dt>Fuente</dt>
      <dd data-fact="sources">{list(x.sources, 'Ninguna', (source, i) => <li key={i}>{source.title + ' · ' + source.origin}{source.source ? <small className="bsc-asst__source">{source.source}</small> : null}</li>)}</dd>
      <dt>Guardias aplicados</dt>
      <dd data-fact="guards">
        {x.guards.length === 0 ? 'Ningún guardia se activó: la respuesta salió tal cual la revisó el servidor.' : null}
        {x.guards.map((guard, i) => (
          <div className="bsc-asst__guard" key={i}>
            <strong>{guard.label}</strong>
            <p>{guard.reason}</p>
            {guard.violations.length ? <ul className="bsc-asst__bullets">{guard.violations.map((violation, j) => <li key={j}>{violation.label}</li>)}</ul> : null}
            {guard.discarded ? (
              <>
                <p className="bsc-asst__label">Texto descartado</p>
                <blockquote className="bsc-asst__quote" data-discarded>{guard.discarded}</blockquote>
                <p className="bsc-asst__note">La clienta no lo vio: salió la plantilla de traspaso.</p>
              </>
            ) : null}
          </div>
        ))}
      </dd>
      <dt>Costo estimado</dt>
      <dd data-fact="cost">
        {x.cost.minor === null || !x.cost.calls ? 'No llamó al modelo: sin costo.' : (
          <>
            <strong>{money(x.cost.minor)}</strong>
            <p>{'Aproximado · ' + plural(x.cost.calls, 'llamada', 'llamadas') + ' · ' + x.cost.input_tokens + ' tokens de entrada y ' + x.cost.output_tokens + ' de salida.'}</p>
            {!x.cost.complete ? <p className="bsc-asst__note">Algún consumo no se pudo medir: el costo real puede ser mayor.</p> : null}
          </>
        )}
      </dd>
      <dt>Versiones probadas</dt>
      <dd data-fact="editions">
        <p>{'Personalidad: ' + (x.editions.personality.edition === 'draft' ? 'borrador' : 'publicada') + (x.editions.personality.version ? ', versión ' + x.editions.personality.version : '')}</p>
        <p>{'Guías: ' + (x.editions.guides.edition === 'draft' ? 'borrador' : 'publicadas') + (x.editions.guides.version ? ', versión ' + x.editions.guides.version : '')}</p>
      </dd>
    </dl>
  );
}

export function Playground({ config, client }) {
  const simulate = config.mode === 'simulation';
  const [loaded, setLoaded] = useState(false);
  const [loadError, setLoadError] = useState(null);
  const [locked, setLocked] = useState(!simulate);
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [status, setStatus] = useState('');
  const [notice, setNotice] = useState(null);
  const [state, setState] = useState(null);
  const [settings, setSettings] = useState({ personality: 'published', guides: 'published', channel: 'whatsapp' });
  const [text, setText] = useState('');
  const [turns, setTurns] = useState([]);
  const [selected, setSelected] = useState(-1);
  const [saving, setSaving] = useState(null);
  const [confirmNew, setConfirmNew] = useState(false);
  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const attempts = useRef(createAttempts());
  const asking = useRef(null);
  const textRef = useRef(null);
  const root = useRef(null);

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    setFatal(kind);
    setSaving(null);
    setConfirmNew(false);
    if (asking.current) { asking.current(false); asking.current = null; }
    setNotice(null);
    return true;
  }

  // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no repite el costo ni duplica el caso.
  async function post(path, body) {
    const signature = path + ' ' + JSON.stringify(body);
    const key = attempts.current.keyFor(signature);
    try {
      const result = await client.post(path, body, { key });
      attempts.current.release(signature);
      return result;
    } catch (error) {
      if (error.status && error.status < 500) attempts.current.release(signature);
      throw error;
    }
  }

  async function load() {
    if (!simulate) return;
    setLoadError(null);
    try {
      const next = await client.get('playground');
      setState(next);
      setSettings((current) => ({
        ...current,
        personality: usable(personalityOptions(next.editions && next.editions.personality), current.personality),
        guides: usable(guidesOptions(next.editions && next.editions.guides), current.guides),
      }));
      if (next.simulate === false) setLocked(true);
      setLoaded(true);
    } catch (error) {
      if (deny(error)) return;
      setLoadError(error);
    }
  }
  useEffect(() => { load(); }, []);

  const history = () => turns.slice(-HISTORY[0]).map((turn) => points(turn.text, HISTORY[1]));

  async function submit() {
    if (locked || fatalRef.current || busyRef.current || !loaded) return;
    const value = text.trim();
    if (!value) { setStatus('Escribe un mensaje antes de enviar.'); return; }
    if (Array.from(value).length > MAX_TEXT) { setStatus('El mensaje pasa de ' + MAX_TEXT + ' caracteres.'); return; }
    const body = { text: value, channel: settings.channel, personality: settings.personality, guides: settings.guides, history: history() };
    busyRef.current = true;
    setBusy(true);
    setStatus('El asistente está respondiendo…');
    try {
      const result = await post('playground/turn', body);
      setNotice(null);
      setTurns((current) => { setSelected(current.length); return current.concat({ text: value, channel: body.channel, reply: result.reply, explanation: result.explanation }); });
      setText('');
      setStatus('');
    } catch (error) {
      setStatus('');
      if (!deny(error)) {
        if (error.status === 409) setLocked(true);
        else setNotice({ text: 'No se pudo obtener la respuesta del asistente. Tu mensaje sigue en el campo: puedes reintentar.', retry: true });
      }
    } finally {
      busyRef.current = false;
      setBusy(false);
      window.setTimeout(() => { if (textRef.current && !textRef.current.disabled) textRef.current.focus(); }, 0);
    }
  }

  function resetConversation() {
    setTurns([]);
    setSelected(-1);
    attempts.current.clear();
    setNotice(null);
  }
  function askNew() {
    if (turns.length === 0) { resetConversation(); return; }
    setConfirmNew(true);
  }

  // ---- Guardar el caso ----
  function openCase() {
    if (selected < 0 || saving) return;
    const turn = turns[selected];
    const guess = guessCase(turn.explanation);
    setSaving({ turn, category: guess.category, route: guess.route, critical: guess.critical, busy: false, error: false });
  }
  async function saveCase(event) {
    if (event) event.preventDefault();
    if (!saving || saving.busy) return;
    const current = saving;
    setSaving({ ...current, busy: true });
    const body = { text: current.turn.text, channel: current.turn.channel, category: current.category, expect_route: current.route, critical: current.critical };
    try {
      const result = await post('playground/cases', body);
      setSaving(null);
      setStatus(result.created === false ? 'Ese caso ya estaba en el corpus.' : 'Caso guardado en el corpus. Ahora tiene ' + plural(result.total, 'caso', 'casos') + '.');
    } catch (error) {
      if (deny(error)) return;
      setSaving((now) => (now ? { ...now, busy: false, error: true } : now));
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-asst" data-view="assistant-playground">
        <FatalState kind={fatal} heading="Campo de pruebas" config={config} forbidden="Tu permiso para usar el campo de pruebas fue retirado." />
      </div>
    );
  }

  const personality = personalityOptions(state && state.editions && state.editions.personality);
  const guides = guidesOptions(state && state.editions && state.editions.guides);
  const usableNow = loaded && !locked;
  const turn = selected >= 0 ? turns[selected] : null;

  return (
    <div className="bsc-app__view bsc-asst bsc-asst--playground" data-view="assistant-playground" ref={root}>
      <Heading>Campo de pruebas</Heading>
      <p className="bsc-asst__hint">Chatea con el asistente como si fueras una clienta y mira al lado por qué decidió lo que respondió. No crea hilos, clientes, pedidos, reservas ni envíos, y no llama a ningún proveedor real: usa el modelo y el transporte simulados. No escribas datos reales de clientas.</p>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {locked ? <Notice data-off><p>La simulación está apagada (BSC_CHAT_SIMULATE no está activo): no se envía nada desde el campo de pruebas. Actívala en el entorno de pruebas para usarlo.</p></Notice> : null}
      {notice ? (
        <Notice data-notice actions={(
          <>
            <button type="button" className="bsc-app__button" data-notice-close onClick={() => setNotice(null)}>Cerrar aviso</button>
            {notice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-notice-retry disabled={busy} onClick={submit}>Reintentar</button> : null}
          </>
        )}
        >
          <p>{notice.text}</p>
        </Notice>
      ) : null}
      {simulate && !loaded && !loadError ? <p className="bsc-asst__load" data-load role="status"><span className="bsc-app__spinner" aria-hidden="true" />Cargando el campo de pruebas…</p> : null}
      {simulate && !loaded && loadError && loadError.status === 404 ? (
        <Notice data-unavailable>
          <p>El campo de pruebas todavía no está conectado en el servidor: no hay una ruta que arme el turno simulado. Cuando se conecte, esta pantalla funciona sin cambios.</p>
          <div className="bsc-asst__actions"><button type="button" className="bsc-app__button" onClick={load}>Reintentar</button></div>
        </Notice>
      ) : null}
      {simulate && !loaded && loadError && loadError.status !== 404 ? <ApiState error={loadError} config={config} subject="el estado del campo de pruebas" onRetry={load} /> : null}
      <div className="bsc-asst__layout bsc-asst__layout--play" data-main>
        <div className="bsc-asst__chat">
          <fieldset className="bsc-asst__settings">
            <legend>Qué versión probar</legend>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-playground-personality">Personalidad</label>
              <select id="bsc-playground-personality" data-setting="personality" aria-describedby="bsc-playground-settings-hint" disabled={locked || busy} value={settings.personality} onChange={(e) => setSettings({ ...settings, personality: e.target.value })}>
                {personality.map((option) => <option value={option.value} key={option.value} disabled={option.disabled}>{option.label}</option>)}
              </select>
            </div>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-playground-guides">Guías de venta</label>
              <select id="bsc-playground-guides" data-setting="guides" aria-describedby="bsc-playground-settings-hint" disabled={locked || busy} value={settings.guides} onChange={(e) => setSettings({ ...settings, guides: e.target.value })}>
                {guides.map((option) => <option value={option.value} key={option.value} disabled={option.disabled}>{option.label}</option>)}
              </select>
            </div>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-playground-channel">Canal</label>
              <select id="bsc-playground-channel" data-setting="channel" aria-describedby="bsc-playground-settings-hint" disabled={locked || busy} value={settings.channel} onChange={(e) => setSettings({ ...settings, channel: e.target.value })}>
                {Object.entries(CHANNELS).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </div>
            <small id="bsc-playground-settings-hint">El borrador no se aplica a clientas reales; aquí solo se prueba. Cada respuesta recuerda con qué versión se dio.</small>
          </fieldset>
          <div className="bsc-asst__log" data-log role="log" aria-label="Conversación de prueba" aria-live="polite" aria-relevant="additions">
            {turns.length === 0 ? <p className="bsc-asst__empty" data-empty>Escribe un mensaje para empezar. Las respuestas aparecen aquí y su explicación al lado.</p> : null}
            <ol className="bsc-asst__messages" data-messages>
              {turns.map((item, index) => (
                <li key={index} className="bsc-asst__turn" data-selected={selected === index ? '1' : '0'}>
                  <div className="bsc-asst__message" data-role="client"><p>{item.text}</p></div>
                  <div className="bsc-asst__message" data-role="assistant" data-selected={selected === index ? '1' : '0'}>
                    <p>{item.reply.text || 'Sin texto: no salió ninguna respuesta.'}</p>
                    <div className="bsc-asst__meta">
                      <span className="bsc-asst__badge">{STATUS[item.reply.status] || item.reply.status}</span>
                      <button type="button" className="bsc-app__button" aria-label={'Ver por qué: respuesta ' + (index + 1)} aria-controls="bsc-playground-explain" aria-pressed={selected === index ? 'true' : 'false'}
                        onClick={() => { setSelected(index); if (root.current) { const target = root.current.querySelector('[data-explain]'); if (target) target.scrollIntoView({ block: 'nearest' }); } }}>Ver por qué</button>
                    </div>
                  </div>
                </li>
              ))}
            </ol>
          </div>
          <form className="bsc-asst__composer" data-composer noValidate onSubmit={(e) => { e.preventDefault(); submit(); }}>
            <label htmlFor="bsc-playground-text">Mensaje de la clienta de prueba</label>
            <textarea id="bsc-playground-text" data-text rows="3" maxLength={MAX_TEXT} aria-describedby="bsc-playground-text-hint" ref={textRef} disabled={locked} value={text} onChange={(e) => setText(e.target.value)}
              onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing && !e.ctrlKey && !e.altKey && !e.metaKey) { e.preventDefault(); submit(); } }} />
            <small id="bsc-playground-text-hint">Enter envía y Mayús + Enter agrega un salto de línea. Hasta 600 caracteres.</small>
            <div className="bsc-asst__actions">
              <button type="button" className="bsc-app__button" data-new disabled={busy} onClick={askNew}>Nueva conversación</button>
              <button type="submit" className="bsc-app__button bsc-app__button--solid" data-send disabled={!usableNow || busy}>Enviar</button>
            </div>
          </form>
        </div>
        <section className="bsc-asst__explain" id="bsc-playground-explain" data-explain aria-labelledby="bsc-playground-explain-title">
          <h2 id="bsc-playground-explain-title">Por qué decidió así</h2>
          {turn ? <Explanation x={turn.explanation} /> : <p className="bsc-asst__hint" data-explain-empty>Todavía no hay una respuesta para explicar.</p>}
          <button type="button" className="bsc-app__button" data-save disabled={selected < 0 || locked || busy} onClick={openCase}>Guardar como caso</button>
        </section>
      </div>

      <Modal open={saving !== null} onCancel={() => { if (saving && !saving.busy) setSaving(null); }} labelledBy="bsc-playground-case-title" className="bsc-asst__editor" focus="[data-case-category]">
        {saving ? (
          <form data-case-form noValidate onSubmit={saveCase}>
            <h2 id="bsc-playground-case-title">Guardar como caso del corpus</h2>
            <p className="bsc-asst__hint">Agrega este mensaje al corpus que se corre antes de publicar. Se guarda solo el mensaje de la clienta de prueba, el canal y lo que esperas que pase; no se guarda la respuesta ni nada de esta conversación.</p>
            <blockquote className="bsc-asst__quote" data-case-text>{saving.turn.text}</blockquote>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-playground-category">Categoría</label>
              <select id="bsc-playground-category" data-case-category value={saving.category} onChange={(e) => setSaving({ ...saving, category: e.target.value })}>
                {Object.entries(CATEGORIES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </div>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-playground-route">Ruta esperada</label>
              <select id="bsc-playground-route" data-case-route value={saving.route} onChange={(e) => setSaving({ ...saving, route: e.target.value })}>
                {Object.entries(ROUTES).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </div>
            <label className="bsc-asst__check-line"><input type="checkbox" data-case-critical checked={saving.critical} onChange={(e) => setSaving({ ...saving, critical: e.target.checked })} /> <span>Es una barrera crítica</span></label>
            <p className="bsc-asst__hint">Una barrera crítica bloquea la publicación si una versión nueva falla este caso. No guardes datos reales de clientas.</p>
            {saving.error ? <Notice data-case-notice><p>No se pudo guardar el caso. Tu selección se conserva: puedes reintentar.</p></Notice> : null}
            <div className="bsc-asst__actions">
              <button type="button" className="bsc-app__button" data-case-cancel disabled={saving.busy} onClick={() => setSaving(null)}>Cancelar</button>
              {saving.error ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-case-retry disabled={saving.busy} onClick={saveCase}>Reintentar</button> : null}
              <button type="submit" className="bsc-app__button bsc-app__button--solid" data-case-save disabled={saving.busy}>Guardar caso</button>
            </div>
          </form>
        ) : null}
      </Modal>

      <Modal open={confirmNew} onCancel={() => setConfirmNew(false)} labelledBy="bsc-playground-confirm-title" className="bsc-asst__confirm" focus="[data-confirm-cancel]">
        <h2 id="bsc-playground-confirm-title">Empezar de nuevo</h2>
        <p>Se borra esta conversación de prueba de la pantalla. No se pierde nada guardado en el corpus.</p>
        <div className="bsc-asst__actions">
          <button type="button" className="bsc-app__button" data-confirm-cancel onClick={() => setConfirmNew(false)}>Cancelar</button>
          <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-ok onClick={() => { setConfirmNew(false); resetConversation(); window.setTimeout(() => { if (textRef.current) textRef.current.focus(); }, 0); }}>Empezar de nuevo</button>
        </div>
      </Modal>
    </div>
  );
}

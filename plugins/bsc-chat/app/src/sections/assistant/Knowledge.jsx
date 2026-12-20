// Asistente · Conocimiento (ADM03), migrado con paridad desde views/knowledge.php y assets/js/knowledge.js.
// Mismas rutas REST: `knowledge`, `knowledge/{id}`, `knowledge/unanswered`, `knowledge/unanswered/{id}` y `knowledge/answer`.
// Una acción que cambia lo que el asistente dice solo ocurre al confirmarla; un fallo conserva lo escrito y, ante un
// conflicto de versión, muestra lo que guardó la otra persona sin tocar el texto del editor.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';
import { ApiState, Loading } from '../../shell/States.jsx';
import { FatalState, Heading, Modal, Notice, TabPanel, Tabs, clip, createAttempts, fatalKind, when } from './common.jsx';

const TOPICS = { envios: 'Envíos', devoluciones: 'Devoluciones', bubble_points: 'Bubble Points', pagos: 'Pagos', talleres: 'Talleres', producto: 'Producto' };
const GAP_STATES = { open: 'Abierta', resolved: 'Resuelta', dismissed: 'Descartada' };
const PAGE = 25;
const TABS = [{ id: 'entries', label: 'Respuestas' }, { id: 'gaps', label: 'Preguntas sin respuesta' }];
const EMPTY_LIST = { items: [], next: null, loaded: false, error: '' };
const BLANK = { topic: 'envios', title: '', body: '', source: '', valid_from: '', valid_until: '' };
const TARGET = { draft: 'draft', publish: 'published', save_published: 'published', unpublish: 'draft' };

const topicName = (topic) => TOPICS[topic] || topic;
// Día de hoy en Colombia (AAAA-MM-DD): la vigencia se compara por día completo.
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

function validity(entry) {
  if (entry.valid_from && entry.valid_until) return 'Vigente del ' + entry.valid_from + ' al ' + entry.valid_until;
  if (entry.valid_from) return 'Vigente desde ' + entry.valid_from;
  if (entry.valid_until) return 'Vigente hasta ' + entry.valid_until;
  return 'Sin vencimiento';
}
function freshness(entry) {
  if (entry.status !== 'published') return '';
  const day = today();
  if (entry.valid_until && entry.valid_until < day) return 'Vencida';
  if (entry.valid_from && entry.valid_from > day) return 'Aún no vigente';
  return '';
}
const hasEntry = (gap) => gap.entry_id !== null && gap.entry_id !== undefined;
const valuesOf = (fields) => ({ ...fields, title: fields.title.trim(), body: fields.body.trim(), source: fields.source.trim() });

export function Knowledge({ config, client }) {
  const [tab, setTab] = useState('entries');
  const [filters, setFilters] = useState({ stage: '', topic: '', gap: 'open' });
  const [lists, setLists] = useState({ entries: EMPTY_LIST, gaps: EMPTY_LIST });
  const [status, setStatus] = useState('');
  const [notice, setNotice] = useState(null);
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [editorOpen, setEditorOpen] = useState(false);
  const [fields, setFields] = useState(BLANK);
  const [edNotice, setEdNotice] = useState(null);
  const [invalidField, setInvalidField] = useState('');
  const [confirm, setConfirm] = useState(null);
  const [question, setQuestion] = useState('');
  const [answer, setAnswer] = useState(null);
  const [, bump] = useState(0);

  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const fieldsRef = useRef(BLANK);
  const filtersRef = useRef(filters);
  filtersRef.current = filters;
  const listsRef = useRef(lists);
  listsRef.current = lists;
  const aborts = useRef({ entries: null, gaps: null, probe: null });
  const known = useRef(new Map());
  const attempts = useRef(createAttempts());
  const ed = useRef(null);
  const asking = useRef(null);
  const root = useRef(null);

  const setField = (patch) => {
    fieldsRef.current = { ...fieldsRef.current, ...patch };
    setFields(fieldsRef.current);
    if (invalidField) setInvalidField('');
  };
  const setBusyBoth = (value) => { busyRef.current = value; setBusy(value); };
  const say = (text) => setStatus(text);

  // Quita los datos y explica por qué: sesión vencida o permiso retirado. Con un editor abierto no se destruye lo escrito.
  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    setFatal(kind);
    Object.values(aborts.current).forEach((controller) => controller && controller.abort());
    if (asking.current) { asking.current.resolve(false); asking.current = null; setConfirm(null); }
    setNotice(null);
    if (ed.current) {
      setEdNotice({ text: (kind === 'session' ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar el conocimiento fue retirado.') + ' Tu texto sigue aquí para copiarlo; no se puede guardar.' });
    }
    return true;
  }

  // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no duplica la escritura.
  // Una creación (`holder`) fija su clave en el primer intento y la conserva mientras no haya respuesta.
  async function send(path, method, body, holder) {
    const sig = holder ? null : method + ' ' + path + ' ' + JSON.stringify(body);
    const text = JSON.stringify(body);
    const changed = !!holder && !!holder.key && holder.sent !== text;
    if (holder) {
      if (!holder.key) { holder.key = uuid(); holder.sent = text; }
    }
    const key = holder ? holder.key : attempts.current.keyFor(sig);
    const settle = () => { if (holder) holder.key = null; else attempts.current.release(sig); };
    try {
      const result = method === 'DELETE' ? await client.del(path, body, { key }) : await client.post(path, body, { key });
      settle();
      return result;
    } catch (error) {
      error.keyConflict = error.status === 409 && changed;
      // El conflicto de clave conserva la clave: solo el botón explícito la libera.
      if (error.status && error.status < 500 && !error.keyConflict) settle();
      throw error;
    }
  }

  // ---- Lectura ----
  async function load(kind, more = false) {
    if (fatalRef.current) return;
    if (aborts.current[kind]) aborts.current[kind].abort();
    const mine = new AbortController();
    aborts.current[kind] = mine;
    const list = listsRef.current[kind];
    const f = filtersRef.current;
    if (!list.loaded) say(kind === 'entries' ? 'Cargando las entradas…' : 'Cargando las preguntas…');
    const query = { limit: PAGE, cursor: more ? list.next : undefined };
    if (kind === 'entries') { query.stage = f.stage; query.topic = f.topic; } else query.gap_state = f.gap;
    try {
      const page = await client.get(kind === 'entries' ? 'knowledge' : 'knowledge/unanswered', { query, signal: mine.signal });
      if (aborts.current[kind] !== mine) return;
      const items = more ? list.items.concat(page.items) : page.items;
      if (kind === 'entries') items.forEach((entry) => known.current.set(entry.id, entry));
      setLists((current) => ({ ...current, [kind]: { items, next: page.next_cursor || null, loaded: true, error: '' } }));
      setStatus((now) => (/^Cargando/.test(now) ? '' : now));
    } catch (error) {
      if ((error && error.name === 'AbortError') || aborts.current[kind] !== mine || deny(error)) return;
      const text = list.loaded ? 'No se pudo actualizar. Se muestran los últimos datos.' : (kind === 'entries' ? 'No se pudo cargar las entradas.' : 'No se pudieron cargar las preguntas.');
      setLists((current) => ({ ...current, [kind]: { ...current[kind], error: text } }));
      setStatus('');
    }
  }
  const reload = () => Promise.all([load('entries', false), load('gaps', false)]);

  useEffect(() => {
    reload();
    return () => { Object.values(aborts.current).forEach((controller) => controller && controller.abort()); };
  }, []);

  const changeFilter = (name, value) => {
    const next = { ...filtersRef.current, [name]: value };
    filtersRef.current = next;
    setFilters(next);
    load(name === 'gap' ? 'gaps' : 'entries', false);
  };

  // ---- Confirmación ----
  function ask(title, text) {
    if (asking.current) return Promise.resolve(false);
    return new Promise((resolve) => {
      asking.current = { resolve };
      setConfirm({ title, text });
    });
  }
  function reply(value) {
    if (!asking.current) return;
    const { resolve } = asking.current;
    asking.current = null;
    setConfirm(null);
    resolve(value);
  }

  // ---- Editor ----
  const gapFor = (entryId) => listsRef.current.gaps.items.find((gap) => gap.entry_id === entryId && gap.state === 'open') || null;
  function openEditor({ entry, gap }) {
    if (fatalRef.current || ed.current) return;
    const linkedGap = gap || (entry ? gapFor(entry.id) : null);
    const next = entry
      ? { topic: entry.topic, title: entry.title, body: entry.body, source: entry.source || '', valid_from: entry.valid_from || '', valid_until: entry.valid_until || '' }
      : { ...BLANK, topic: linkedGap && TOPICS[linkedGap.topic] ? linkedGap.topic : 'envios' };
    fieldsRef.current = next;
    setFields(next);
    ed.current = { entry: entry || null, id: entry ? entry.id : null, version: entry ? entry.version : null, gap: linkedGap ? linkedGap.id : null, sample: linkedGap ? linkedGap.sample : '', last: 'draft', askAgain: false, initial: JSON.stringify(valuesOf(next)), key: null, sent: null, keyConflict: false };
    setEdNotice(null);
    setInvalidField('');
    setEditorOpen(true);
  }
  async function openLinked(gap) {
    const open = (entry) => openEditor({ entry, gap: gap.state === 'open' ? gap : null });
    const cached = known.current.get(gap.entry_id);
    if (cached) { open(cached); return; }
    try {
      const entry = await client.get('knowledge/' + gap.entry_id);
      known.current.set(entry.id, entry);
      open(entry);
    } catch (error) {
      if (deny(error)) return;
      setNotice({ text: error.status === 404 ? 'La entrada enlazada ya no existe.' : 'No se pudo abrir la entrada enlazada. Inténtalo de nuevo.' });
      if (error.status === 404) reload();
    }
  }
  function closeEditor() {
    ed.current = null;
    setEditorOpen(false);
    setEdNotice(null);
  }
  const dirty = () => ed.current !== null && JSON.stringify(valuesOf(fieldsRef.current)) !== ed.current.initial;
  async function cancelEditor() {
    if (!ed.current || busyRef.current) return;
    if (dirty() && !(await ask('Descartar lo escrito', 'Lo que escribiste en esta entrada no se ha guardado y se perderá.'))) return;
    closeEditor();
  }
  function invalid(name, text) {
    setEdNotice({ text });
    setInvalidField(name);
    window.setTimeout(() => {
      const input = root.current ? root.current.querySelector('dialog [data-field="' + name + '"]') : null;
      if (input) input.focus();
    }, 0);
  }
  function confirmText(mine, target, title) {
    const published = mine.entry !== null && mine.entry.status === 'published';
    if (published && target === 'draft') return ['Pasar «' + title + '» a borrador', 'El asistente dejará de usar esta respuesta hasta que la publiques de nuevo.'];
    if (published) return ['Guardar los cambios de «' + title + '»', 'Los cambios se publican de inmediato: el asistente usará el texto nuevo.'];
    return ['Publicar «' + title + '»', 'Desde ahora el asistente podrá usar esta respuesta citando su fuente. Puedes volver a pasarla a borrador.'];
  }
  async function saveEntry(target, skipAsk) {
    const mine = ed.current;
    if (!mine || busyRef.current || fatalRef.current) return;
    const v = valuesOf(fieldsRef.current);
    setEdNotice(null);
    setInvalidField('');
    if (v.title === '') return invalid('title', 'Escribe un título.');
    if (v.body === '') return invalid('body', 'Escribe la respuesta.');
    if (target === 'published' && v.source === '') return invalid('source', 'Para publicar indica la fuente de esta respuesta.');
    if (v.valid_from && v.valid_until && v.valid_until < v.valid_from) return invalid('valid_until', 'La fecha final no puede ser anterior a la inicial.');
    mine.last = target;
    mine.askAgain = false;
    // Publicar, cambiar lo publicado o despublicarlo afecta lo que el asistente dice: solo ocurre al confirmar.
    const affects = target === 'published' || (mine.entry !== null && mine.entry.status === 'published');
    if (affects && !skipAsk) {
      const [title, text] = confirmText(mine, target, v.title);
      if (!(await ask(title, text)) || ed.current !== mine) return;
    }
    if (busyRef.current) return;
    const body = { ...v, status: target };
    if (mine.gap !== null) body.gap = mine.gap;
    if (mine.id !== null) body.version = mine.version;
    setBusyBoth(true);
    say('Guardando…');
    try {
      const result = await send(mine.id === null ? 'knowledge' : 'knowledge/' + mine.id, 'POST', body, mine.id === null ? mine : null);
      known.current.set(result.id, result);
      setBusyBoth(false);
      closeEditor();
      setNotice(null);
      say(target === 'published' ? 'Entrada publicada.' : 'Borrador guardado.');
      await reload();
      const row = root.current ? root.current.querySelector('[data-entry="' + result.id + '"] [data-edit]') : null;
      if (row && tab !== 'entries') row.focus();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      await failSave(mine, error);
    }
  }
  // Un fallo no cierra el editor: lo escrito sigue en los campos.
  async function failSave(mine, error) {
    if (ed.current !== mine) return;
    if (error.status === 409 && mine.id === null && error.keyConflict) {
      mine.keyConflict = true;
      return setEdNotice({ text: 'Un intento anterior pudo haberse guardado con otro texto. Revisa la lista antes de guardar de nuevo. Tu texto sigue aquí.', retry: true, retryLabel: 'Guardar como nuevo intento' });
    }
    if (error.status === 409 && mine.id === null) return setEdNotice({ text: 'El equipo llegó al máximo de 500 entradas. Borra borradores que ya no uses y vuelve a intentarlo. Tu texto sigue aquí.' });
    if (error.status === 409) {
      try {
        const current = await client.get('knowledge/' + mine.id);
        known.current.set(current.id, current);
        if (ed.current !== mine) return;
        mine.version = current.version;
        mine.askAgain = true;
        return setEdNotice({ text: 'Otra persona guardó antes que tú. Tu texto sigue aquí; la versión guardada está abajo.', retry: true, retryLabel: 'Guardar sobre la versión actual', discard: true, current });
      } catch (inner) {
        if (inner.status === 401 && deny(inner)) return;
        if (inner.status === 404) return setEdNotice({ text: 'Esta entrada ya no existe. Tu texto sigue aquí.', discard: true });
        return setEdNotice({ text: 'No se pudo guardar. Tu texto sigue aquí.', retry: true });
      }
    }
    if (error.status === 404) return setEdNotice({ text: mine.gap !== null ? 'La entrada o la pregunta de origen ya no existe. Tu texto sigue aquí.' : 'Esta entrada ya no existe. Tu texto sigue aquí.', discard: true });
    if (error.status === 403) return setEdNotice({ text: 'Sin permiso para guardar: tu permiso cambió. Tu texto sigue aquí.' });
    if (error.status === 400) return setEdNotice({ text: 'El servidor rechazó el cambio. El texto es plano: no se admiten etiquetas ni marcas HTML, y publicar exige fuente. Tu texto sigue aquí.' });
    return setEdNotice({ text: 'No se pudo guardar. Tu texto sigue aquí.', retry: true });
  }
  function retryEditor() {
    const mine = ed.current;
    if (!mine) return;
    if (mine.keyConflict) {
      // No reenvía: libera la clave y recarga la lista para ver si la primera redacción llegó a guardarse.
      mine.keyConflict = false;
      mine.key = null;
      mine.sent = null;
      setEdNotice(null);
      say('Lista actualizada. Si tu primera redacción ya aparece, no la dupliques; si no, guarda de nuevo.');
      reload();
      return;
    }
    saveEntry(mine.last, !mine.askAgain);
  }

  // ---- Acciones de la lista ----
  async function removeEntry(entry, confirmed) {
    if (busyRef.current || fatalRef.current) return;
    if (!confirmed && !(await ask('Borrar «' + entry.title + '»', 'Se borra este borrador. Las preguntas enlazadas a él quedan sin enlace y conservan su estado.'))) return;
    setNotice(null);
    setBusyBoth(true);
    say('Borrando…');
    try {
      await send('knowledge/' + entry.id, 'DELETE', { version: entry.version });
      known.current.delete(entry.id);
      setBusyBoth(false);
      say('Borrador borrado.');
      await reload();
      const add = root.current ? root.current.querySelector('[data-new]') : null;
      if (add) add.focus();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      if (error.status === 409) setNotice({ text: 'La entrada cambió o ya está publicada, así que no se borró. La lista ya se actualizó.' });
      else if (error.status === 404) setNotice({ text: 'La entrada ya no existe.' });
      else if (error.status === 403) setNotice({ text: 'Sin permiso para borrar entradas.' });
      else setNotice({ text: 'No se pudo borrar «' + entry.title + '». No cambió nada.', retry: () => removeEntry(entry, true) });
      if (error.status === 409 || error.status === 404) await reload();
    }
  }
  async function dismissGap(gap, confirmed) {
    if (busyRef.current || fatalRef.current) return;
    if (!confirmed && !(await ask('Descartar la pregunta', '«' + gap.sample + '» deja de aparecer entre las abiertas. Si vuelve a llegar, seguirá descartada y solo sumará al conteo.'))) return;
    setNotice(null);
    setBusyBoth(true);
    say('Descartando…');
    try {
      await send('knowledge/unanswered/' + gap.id, 'POST', { state: 'dismissed' });
      setBusyBoth(false);
      say('Pregunta descartada.');
      await load('gaps', false);
      const target = root.current ? root.current.querySelector('[data-tab="gaps"]') : null;
      if (target) target.focus();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      if (error.status === 404) { setNotice({ text: 'La pregunta ya no existe.' }); await load('gaps', false); }
      else if (error.status === 403) setNotice({ text: 'Sin permiso para descartar preguntas.' });
      else setNotice({ text: 'No se pudo descartar la pregunta. No cambió nada.', retry: () => dismissGap(gap, true) });
    }
  }

  // ---- «Pregúntale al asistente» ----
  async function probe() {
    const text = question.trim();
    if (text === '') { setAnswer({ kind: 'text', text: 'Escribe una pregunta para probar.' }); return; }
    if (aborts.current.probe) aborts.current.probe.abort();
    const mine = new AbortController();
    aborts.current.probe = mine;
    setAnswer({ kind: 'text', text: 'Probando…' });
    try {
      const result = await client.get('knowledge/answer', { query: { question: text }, signal: mine.signal });
      if (aborts.current.probe !== mine) return;
      setAnswer(!result.found || !result.entry ? { kind: 'text', text: 'Sin respuesta aprobada. El asistente pasaría la conversación a una persona.' } : { kind: 'found', result });
    } catch (error) {
      if ((error && error.name === 'AbortError') || aborts.current.probe !== mine || deny(error)) return;
      setAnswer({ kind: 'text', text: 'No se pudo probar la pregunta. Inténtalo de nuevo.' });
    }
  }

  // ---- Pintado ----
  const linkedText = (gap) => {
    const entry = known.current.get(gap.entry_id);
    const name = entry ? '«' + entry.title + '»' : 'n.º ' + gap.entry_id;
    if (gap.state === 'resolved') return 'Resuelta con la entrada ' + name;
    return (entry && entry.status === 'draft' ? 'Borrador enlazado: ' : 'Entrada enlazada: ') + name;
  };

  const mainHidden = !!fatal;
  const { entries, gaps } = lists;
  const readOnly = !!fatal;
  const published = ed.current !== null && ed.current.entry !== null && ed.current.entry.status === 'published';
  const initialLoading = !entries.loaded && !gaps.loaded && !entries.error && !gaps.error && !fatal;

  return (
    <div className="bsc-app__view bsc-asst bsc-asst--knowledge" data-view="assistant-knowledge" ref={root}>
      <Heading>Conocimiento del asistente</Heading>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{fatal ? (fatal === 'session' ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar el conocimiento fue retirado.') : status}</p>
      {fatal ? <FatalState kind={fatal} config={config} forbidden="Tu permiso para configurar el conocimiento fue retirado." /> : null}
      {notice && !fatal ? (
        <Notice data-notice actions={(
          <>
            <button type="button" className="bsc-app__button" data-notice-close onClick={() => setNotice(null)}>Cerrar aviso</button>
            {notice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-notice-retry disabled={busy} onClick={() => { const retry = notice.retry; setNotice(null); retry(); }}>Reintentar</button> : null}
          </>
        )}
        >
          <p>{notice.text}</p>
        </Notice>
      ) : null}
      <div hidden={mainHidden} data-main>
        <Tabs label="Conocimiento" idPrefix="bsc-knowledge" tabs={TABS} current={tab} onChange={setTab} />
        {initialLoading ? <Loading text="Cargando las entradas…" /> : null}
        <TabPanel idPrefix="bsc-knowledge" id="entries" current={tab}>
          <div className="bsc-asst__toolbar">
            <label>Filtrar por estado
              <select data-filter-stage value={filters.stage} onChange={(e) => changeFilter('stage', e.target.value)}>
                <option value="">Todos los estados</option>
                <option value="draft">Borradores</option>
                <option value="published">Publicadas</option>
                <option value="live">Vigentes hoy</option>
                <option value="expired">Vencidas</option>
              </select>
            </label>
            <label>Filtrar por tema
              <select data-filter-topic value={filters.topic} onChange={(e) => changeFilter('topic', e.target.value)}>
                <option value="">Todos los temas</option>
                {Object.entries(TOPICS).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </label>
            <button type="button" className="bsc-app__button bsc-app__button--solid" data-new onClick={() => openEditor({})}>Nueva entrada</button>
          </div>
          {entries.error ? (
            <div className="bsc-asst__load" role="status">
              <p>{entries.error}</p>
              <button type="button" className="bsc-app__button" data-entries-retry onClick={() => load('entries', false)}>Reintentar</button>
            </div>
          ) : null}
          {entries.loaded && entries.items.length === 0 ? <p data-entries-empty>Todavía no hay entradas. Crea la primera con «Nueva entrada».</p> : null}
          <ul className="bsc-asst__list" data-entries aria-label="Entradas de conocimiento">
            {entries.items.map((entry) => {
              const fresh = freshness(entry);
              const meta = [topicName(entry.topic), entry.source ? 'Fuente: ' + entry.source : 'Sin fuente', validity(entry), 'Actualizada ' + when(entry.updated_at)].join(' · ');
              return (
                <li className="bsc-asst__item" data-entry={String(entry.id)} key={entry.id}>
                  <div className="bsc-asst__head">
                    <h3>{entry.title}</h3>
                    <span className="bsc-asst__badge" data-kind={entry.status}>{entry.status === 'published' ? 'Publicada' : 'Borrador'}</span>
                    {fresh ? <span className="bsc-asst__badge" data-kind="warn">{fresh}</span> : null}
                  </div>
                  <p className="bsc-asst__meta">{meta}</p>
                  <p className="bsc-asst__snippet">{clip(entry.body, 180)}</p>
                  <div className="bsc-asst__actions">
                    <button type="button" className="bsc-app__button" data-edit aria-label={'Editar «' + entry.title + '»'} onClick={() => openEditor({ entry })}>Editar</button>
                    {entry.status === 'draft' ? <button type="button" className="bsc-app__button" data-delete aria-label={'Borrar borrador «' + entry.title + '»'} disabled={busy} onClick={() => removeEntry(entry)}>Borrar</button> : null}
                  </div>
                </li>
              );
            })}
          </ul>
          {entries.next !== null ? <button type="button" className="bsc-app__button" data-entries-more onClick={() => load('entries', true)}>Cargar más entradas</button> : null}
          <section className="bsc-asst__card bsc-asst__ask" aria-labelledby="bsc-knowledge-ask-title">
            <h3 id="bsc-knowledge-ask-title">Pregúntale al asistente</h3>
            <p className="bsc-asst__hint">La prueba solo cuenta lo publicado y vigente hoy: un borrador no responde hasta publicarse. No guarda la pregunta.</p>
            <div className="bsc-asst__ask-row">
              <label htmlFor="bsc-knowledge-ask">Pregunta de prueba</label>
              <input id="bsc-knowledge-ask" type="text" maxLength="500" autoComplete="off" data-ask value={question} onChange={(e) => setQuestion(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); probe(); } }} />
              <button type="button" className="bsc-app__button" data-ask-send onClick={probe}>Probar</button>
            </div>
            <div className="bsc-asst__result" data-ask-result role="status" aria-live="polite">
              {answer && answer.kind === 'text' ? <p>{answer.text}</p> : null}
              {answer && answer.kind === 'found' ? (
                <>
                  <p className="bsc-asst__found">{'El asistente respondería con «' + answer.result.entry.title + '» (' + topicName(answer.result.entry.topic) + '):'}</p>
                  <p className="bsc-asst__answer">{answer.result.entry.text}</p>
                  <p className="bsc-asst__meta">{'Fuente: ' + answer.result.entry.source + (answer.result.entry.valid_until ? ' · Vigente hasta ' + answer.result.entry.valid_until : '') + ' · Coincidencia: ' + Math.round(answer.result.confidence * 100) + ' %'}</p>
                </>
              ) : null}
            </div>
          </section>
        </TabPanel>

        <TabPanel idPrefix="bsc-knowledge" id="gaps" current={tab}>
          <div className="bsc-asst__toolbar">
            <label>Mostrar preguntas
              <select data-filter-gap value={filters.gap} onChange={(e) => changeFilter('gap', e.target.value)}>
                <option value="open">Abiertas</option>
                <option value="resolved">Resueltas</option>
                <option value="dismissed">Descartadas</option>
                <option value="all">Todas</option>
              </select>
            </label>
          </div>
          <p className="bsc-asst__hint">Las preguntas llegan sin correo, teléfono, nombre ni dirección. Se agrupan por parecido y se ordenan de más a menos frecuentes.</p>
          {gaps.error ? (
            <div className="bsc-asst__load" role="status">
              <p>{gaps.error}</p>
              <button type="button" className="bsc-app__button" data-gaps-retry onClick={() => load('gaps', false)}>Reintentar</button>
            </div>
          ) : null}
          {gaps.loaded && gaps.items.length === 0 ? <p data-gaps-empty>No hay preguntas sin respuesta en este estado.</p> : null}
          <ul className="bsc-asst__list" data-gaps aria-label="Preguntas sin respuesta agrupadas">
            {gaps.items.map((gap) => {
              const parts = [gap.hits + (gap.hits === 1 ? ' vez' : ' veces'), 'Última vez ' + when(gap.last_seen)];
              if (gap.topic) parts.push('Tema: ' + topicName(gap.topic));
              const name = clip(gap.sample, 60);
              return (
                <li className="bsc-asst__item" data-gap={String(gap.id)} key={gap.id}>
                  <div className="bsc-asst__head">
                    <p className="bsc-asst__gap-sample">{gap.sample}</p>
                    <span className="bsc-asst__badge" data-kind={gap.state}>{GAP_STATES[gap.state] || gap.state}</span>
                  </div>
                  <p className="bsc-asst__meta">{parts.join(' · ')}</p>
                  {hasEntry(gap) ? <p className="bsc-asst__meta">{linkedText(gap)}</p> : null}
                  <div className="bsc-asst__actions">
                    {hasEntry(gap)
                      ? <button type="button" className="bsc-app__button" aria-label={'Abrir entrada enlazada a la pregunta: ' + name} onClick={() => openLinked(gap)}>Abrir entrada</button>
                      : gap.state === 'open' ? <button type="button" className="bsc-app__button bsc-app__button--solid" aria-label={'Crear entrada desde la pregunta: ' + name} onClick={() => openEditor({ gap })}>Crear entrada</button> : null}
                    {gap.state === 'open' ? <button type="button" className="bsc-app__button" data-dismiss aria-label={'Descartar la pregunta: ' + name} disabled={busy} onClick={() => dismissGap(gap)}>Descartar</button> : null}
                  </div>
                </li>
              );
            })}
          </ul>
          {gaps.next !== null ? <button type="button" className="bsc-app__button" data-gaps-more onClick={() => load('gaps', true)}>Cargar más preguntas</button> : null}
        </TabPanel>
      </div>

      <Modal open={editorOpen} onCancel={cancelEditor} labelledBy="bsc-knowledge-editor-title" className="bsc-asst__editor" focus='[data-field="title"]'>
        <form data-editor-form noValidate onSubmit={(e) => e.preventDefault()}>
          <h2 id="bsc-knowledge-editor-title">{ed.current && ed.current.entry ? 'Editar entrada' : 'Nueva entrada'}</h2>
          {ed.current && ed.current.gap !== null ? <p className="bsc-asst__origin" data-origin><strong>Pregunta de origen:</strong> <span>{ed.current.sample}</span></p> : null}
          <div className="bsc-asst__field">
            <label htmlFor="bsc-knowledge-topic">Tema</label>
            <select id="bsc-knowledge-topic" data-field="topic" disabled={readOnly} value={fields.topic} onChange={(e) => setField({ topic: e.target.value })}>
              {Object.entries(TOPICS).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
            </select>
          </div>
          <div className="bsc-asst__field">
            <label htmlFor="bsc-knowledge-title">Título</label>
            <input id="bsc-knowledge-title" type="text" maxLength="400" autoComplete="off" aria-describedby="bsc-knowledge-title-hint" aria-invalid={invalidField === 'title' ? 'true' : undefined} data-field="title" readOnly={readOnly} value={fields.title} onChange={(e) => setField({ title: e.target.value })} />
            <small id="bsc-knowledge-title-hint">Texto plano de una línea; se recorta a 120 caracteres.</small>
          </div>
          <div className="bsc-asst__field">
            <label htmlFor="bsc-knowledge-body">Respuesta</label>
            <textarea id="bsc-knowledge-body" rows="6" maxLength="4000" aria-describedby="bsc-knowledge-body-hint" aria-invalid={invalidField === 'body' ? 'true' : undefined} data-field="body" readOnly={readOnly} value={fields.body} onChange={(e) => setField({ body: e.target.value })} />
            <small id="bsc-knowledge-body-hint">Texto plano, sin etiquetas HTML; se recorta a 1200 caracteres.</small>
          </div>
          <div className="bsc-asst__field">
            <label htmlFor="bsc-knowledge-source">Fuente</label>
            <input id="bsc-knowledge-source" type="text" maxLength="600" autoComplete="off" aria-describedby="bsc-knowledge-source-hint" aria-invalid={invalidField === 'source' ? 'true' : undefined} data-field="source" readOnly={readOnly} value={fields.source} onChange={(e) => setField({ source: e.target.value })} />
            <small id="bsc-knowledge-source-hint">Obligatoria para publicar. Dónde consta esta respuesta.</small>
          </div>
          <div className="bsc-asst__dates">
            <div className="bsc-asst__field">
              <label htmlFor="bsc-knowledge-from">Vigente desde</label>
              <input id="bsc-knowledge-from" type="date" data-field="valid_from" readOnly={readOnly} value={fields.valid_from} onChange={(e) => setField({ valid_from: e.target.value })} />
            </div>
            <div className="bsc-asst__field">
              <label htmlFor="bsc-knowledge-until">Vigente hasta</label>
              <input id="bsc-knowledge-until" type="date" aria-describedby="bsc-knowledge-until-hint" aria-invalid={invalidField === 'valid_until' ? 'true' : undefined} data-field="valid_until" readOnly={readOnly} value={fields.valid_until} onChange={(e) => setField({ valid_until: e.target.value })} />
            </div>
          </div>
          <small id="bsc-knowledge-until-hint">Fechas de Colombia; el último día cuenta. Vacío: sin límite.</small>
          {edNotice ? (
            <Notice
              data-editor-notice
              actions={(
                <>
                  {edNotice.discard ? <button type="button" className="bsc-app__button" data-editor-discard disabled={busy} onClick={() => { closeEditor(); load('entries', false); }}>Descartar mi cambio</button> : null}
                  {edNotice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-retry disabled={busy} onClick={retryEditor}>{edNotice.retryLabel || 'Reintentar'}</button> : null}
                </>
              )}
            >
              <p>{edNotice.text}</p>
              {edNotice.current ? (
                <details data-current open>
                  <summary>Versión guardada por la otra persona</summary>
                  <dl>
                    <dt>Título</dt><dd>{edNotice.current.title}</dd>
                    <dt>Respuesta</dt><dd>{edNotice.current.body}</dd>
                    <dt>Fuente</dt><dd>{edNotice.current.source || 'Sin fuente'}</dd>
                  </dl>
                </details>
              ) : null}
            </Notice>
          ) : null}
          <div className="bsc-asst__actions">
            <button type="button" className="bsc-app__button" data-editor-cancel onClick={cancelEditor}>Cancelar</button>
            {published ? (
              <>
                <button type="button" className="bsc-app__button" data-editor-action="save_published" disabled={busy || readOnly} onClick={() => saveEntry(TARGET.save_published, false)}>Guardar cambios</button>
                <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-action="unpublish" disabled={busy || readOnly} onClick={() => saveEntry(TARGET.unpublish, false)}>Pasar a borrador</button>
              </>
            ) : (
              <>
                <button type="button" className="bsc-app__button" data-editor-action="draft" disabled={busy || readOnly} onClick={() => saveEntry(TARGET.draft, false)}>Guardar borrador</button>
                <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-action="publish" disabled={busy || readOnly} onClick={() => saveEntry(TARGET.publish, false)}>Publicar</button>
              </>
            )}
          </div>
        </form>
      </Modal>

      <Modal open={confirm !== null} onCancel={() => reply(false)} labelledBy="bsc-knowledge-confirm-title" className="bsc-asst__confirm" focus="[data-confirm-cancel]">
        <h2 id="bsc-knowledge-confirm-title">{confirm ? confirm.title : ''}</h2>
        <p>{confirm ? confirm.text : ''}</p>
        <div className="bsc-asst__actions">
          <button type="button" className="bsc-app__button" data-confirm-cancel onClick={() => reply(false)}>Cancelar</button>
          <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-ok onClick={() => reply(true)}>Confirmar</button>
        </div>
      </Modal>
    </div>
  );
}

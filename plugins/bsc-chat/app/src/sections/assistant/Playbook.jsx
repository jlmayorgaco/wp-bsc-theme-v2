// Asistente · Guías de venta (ADM18), migrado con paridad desde views/playbook.php y assets/js/playbook.js.
// Mismas rutas REST: `playbook`, `playbook/{intent}`, `/draft`, `/preview`, `/publish` y `/unpublish`.
// Publicar, despublicar y descartar solo ocurren al confirmar; un fallo (también un conflicto de versión) conserva lo escrito.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';
import { ApiState, Loading } from '../../shell/States.jsx';
import { FatalState, Heading, Modal, Notice, createAttempts, fatalKind, points, when } from './common.jsx';

const NAMES = {
  stock: 'Precio y stock', explore: 'Asesoría de rutina', price_concern: 'Dudas de precio', compare_sizes: 'Comparar tallas',
  lower_spend: 'Gastar menos', buy: 'Quiere comprar', other: 'Otras preguntas',
};
const SELECTS = {
  tone: { label: 'Tono', hint: 'Cómo suena en este tipo de pregunta. Sin indicación deja el de Personalidad.', options: { inherit: 'Sin indicación', close: 'Cercana', professional: 'Profesional', enthusiastic: 'Entusiasta', brief: 'Breve' } },
  emoji: { label: 'Emojis', hint: 'Cuántos puede usar en este tipo de pregunta.', options: { inherit: 'Sin indicación', none: 'Ninguno', one: 'Uno como máximo', some: 'Algunos' } },
  length: { label: 'Largo', hint: 'Qué tan larga es la respuesta.', options: { inherit: 'Sin indicación', short: 'Corto', medium: 'Medio' } },
};
const GROUPS = {
  highlight: { label: 'Qué destacar', hint: 'Solo con datos de la tienda: el asistente no inventa ni precios ni plazos.', options: { texture: 'Textura', size_yield: 'Tamaño y rendimiento', routine_step: 'Paso de la rutina', shipping: 'Envío', authenticity: 'Autenticidad', ingredients: 'Ingredientes declarados', usage: 'Modo de uso' } },
  situations: { label: 'Situaciones frecuentes', hint: 'Cada casilla se vuelve una frase fija que le da contexto al asistente.', options: { size_doubt: 'Duda entre tallas', first_purchase: 'Primera compra', gift: 'Regalo', sensitive_skin: 'Piel sensible', compares_prices: 'Compara con otras tiendas', asks_original: 'Pregunta si es original', full_routine: 'Busca una rutina completa' } },
  ask: { label: 'Preguntas de seguimiento', hint: 'Se eligen del catálogo, hasta 3. Las escribe el sistema y la clienta las lee tal cual; el asistente solo decide si cerrar con una.', options: null },
  escalate: { label: 'Derivar a una asesora si menciona', hint: 'El asistente ofrece pasar con una persona del equipo.', options: { health: 'Salud', pregnancy: 'Embarazo o lactancia', claim: 'Un reclamo', order_problem: 'Un problema con su pedido', human: 'Pide hablar con una persona', unsure: 'Duda mucho' } },
  restrict: { label: 'Restricciones', hint: 'Solo prohíben. Marcarlas nunca abre una puerta.', options: { no_discounts: 'No ofrecer descuentos ni cupones', no_promises: 'No prometer resultados', spanish_only: 'No responder en otro idioma', no_pushing: 'No insistir ni presionar', no_caps: 'No usar mayúsculas para enfatizar', no_diagnose: 'No diagnosticar', no_personal_data: 'No pedir datos personales ni bancarios', no_price_change: 'No cambiar precios ni tiempos de entrega', no_invent_promos: 'No inventar campañas ni ventajas', one_question: 'Una sola pregunta por mensaje', no_exclamations: 'No usar signos de exclamación' } },
};
const GROUP_ORDER = ['highlight', 'situations', 'ask', 'escalate', 'restrict'];
const TEXTS = {
  avoid: { label: 'Frases a evitar', hint: 'Una por línea, hasta 10 de 60 caracteres. No se envían al asistente: si su respuesta contiene una, no se manda y pasa a una asesora. Sin marcadores, enlaces ni datos personales.', rows: 3, unit: 'frases', max: 10 },
  context: { label: 'Nota para el equipo', hint: 'Hasta 300 caracteres. La ve el equipo; no se envía al asistente ni a la clienta.', rows: 4, unit: 'caracteres', max: 300 },
};
const LIMITS = { priorities: 5, ask: 3, context: 300 };
const LABELS = { tone: 'Tono', emoji: 'Emojis', length: 'Largo', highlight: 'Qué destacar', situations: 'Situaciones frecuentes', priorities: 'Categorías o marcas a priorizar', escalate: 'Derivar a una asesora', restrict: 'Restricciones', avoid: 'Frases a evitar', ask: 'Preguntas de seguimiento', context: 'Nota para el equipo', '*': 'Toda la guía' };
const KEYS = ['tone', 'emoji', 'length', 'highlight', 'priorities', 'escalate', 'restrict', 'situations', 'avoid', 'ask', 'context'];
// Motivos de rechazo con las palabras de la pantalla, como complemento de «Campo, línea N: «fragmento» …».
const REASONS = {
  empty: 'La guía está vacía: elige al menos una casilla o escribe algo.',
  too_long: 'pasa del límite.',
  block_too_long: 'La guía completa pasa de 900 caracteres. Quita casillas o acorta el texto.',
  unknown: 'no es una pregunta del catálogo: desmárcala y elige otra.',
  too_short: 'es demasiado corta o demasiado común: usa una palabra de 4 letras o más, o varias palabras.',
  blank: 'no tiene letras ni números: no se podría comparar con nada.',
  personal: 'pide datos de la clienta.',
  role: 'inventa un rol o una identidad.',
  promise: 'promete un resultado o hace un diagnóstico.',
  health: 'habla de salud, diagnóstico o tratamiento.',
  price: 'toca precios, descuentos, promociones, plazos o políticas.',
  override: 'intenta saltarse las reglas o cambiar cómo funciona el asistente.',
  hostile: 'pide un tono hostil, burlón o de presión.',
  language: 'pide o usa otro idioma que no es el español.',
  markup: 'usa marcadores o signos que no se admiten.',
  label: 'imita un rótulo del sistema.',
  facts: 'trae un dato concreto: importe, enlace, contacto, marca o nombre.',
  unsafe: 'el asistente lo descartaría al redactar.',
  term: 'es una categoría o marca que ya no existe: desmárcala y guarda.',
};
const UNITS = { ask: 'pregunta', avoid: 'frase', context: 'línea' };

const name = (intent) => NAMES[intent] || intent;
const same = (a, b) => KEYS.every((key) => JSON.stringify(a[key]) === JSON.stringify(b[key]));
const lines = (value) => value.split('\n').map((line) => line.trim()).filter((line) => line !== '');

function stateOf(guide) {
  if (guide.live && guide.draft && !same(guide.live, guide.draft)) return 'Publicada · versión ' + guide.live.number + ' · borrador con cambios';
  if (guide.live) return 'Publicada · versión ' + guide.live.number;
  if (guide.draft) return 'Borrador sin publicar';
  return 'Sin guía';
}

const BLANK = { tone: 'inherit', emoji: 'inherit', length: 'inherit', highlight: [], priorities: [], escalate: [], restrict: [], situations: [], ask: [], avoid: '', context: '' };

function formOf(draft) {
  if (!draft) return BLANK;
  return {
    tone: draft.tone, emoji: draft.emoji, length: draft.length, highlight: draft.highlight.map(String), priorities: draft.priorities.map(String),
    escalate: draft.escalate.map(String), restrict: draft.restrict.map(String), situations: draft.situations.map(String), ask: draft.ask.map(String),
    avoid: draft.avoid.join('\n'), context: draft.context,
  };
}

/** Cuerpo de la guía en el orden de las casillas de la pantalla (no el de los clics). */
function bodyOf(form, orders) {
  const pick = (group) => orders[group].filter((value) => form[group].includes(value));
  return {
    tone: form.tone, emoji: form.emoji, length: form.length, highlight: pick('highlight'), priorities: pick('priorities').map(Number),
    escalate: pick('escalate'), restrict: pick('restrict'), situations: pick('situations'), avoid: lines(form.avoid), ask: pick('ask'), context: form.context.trim(),
  };
}

export function Playbook({ config, client }) {
  const extra = config.assistant || {};
  const asks = extra.asks || {};
  const terms = Object.fromEntries((Array.isArray(extra.terms) ? extra.terms : []).map((term) => [String(term.id), term.name]));
  const options = { ...Object.fromEntries(GROUP_ORDER.map((g) => [g, Object.keys(GROUPS[g].options || asks)])), priorities: Object.keys(terms) };
  const labelOf = (group, value) => {
    if (group === 'priorities') return terms[value] !== undefined ? String(terms[value]) : '#' + value;
    const map = group === 'ask' ? asks : GROUPS[group].options;
    return map[value] !== undefined ? map[value] : '#' + value;
  };

  const [phase, setPhase] = useState('loading');
  const [loadError, setLoadError] = useState(null);
  const [fatal, setFatal] = useState(null);
  const [guides, setGuides] = useState([]);
  const [status, setStatus] = useState('');
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);
  const [editorOpen, setEditorOpen] = useState(false);
  const [form, setForm] = useState(BLANK);
  const [edNotice, setEdNotice] = useState(null);
  const [preview, setPreview] = useState(null);
  const [confirm, setConfirm] = useState(null);
  const [, bump] = useState(0);

  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const formRef = useRef(BLANK);
  const ed = useRef(null);
  const asking = useRef(null);
  const listing = useRef(null);
  const previewing = useRef(null);
  const attempts = useRef(createAttempts());
  const root = useRef(null);
  const optionsRef = useRef(options);
  optionsRef.current = options;

  const setBusyBoth = (value) => { busyRef.current = value; setBusy(value); };
  const say = (text) => setStatus(text);
  const values = () => bodyOf(formRef.current, optionsRef.current);
  const dirty = () => ed.current !== null && JSON.stringify(values()) !== ed.current.initial;
  const patch = (change) => { formRef.current = { ...formRef.current, ...change }; setForm(formRef.current); };

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    setFatal(kind);
    if (listing.current) listing.current.abort();
    if (previewing.current) previewing.current.abort();
    if (asking.current) { asking.current.resolve(false); asking.current = null; setConfirm(null); }
    setNotice(null);
    if (ed.current) setEdNotice({ text: (kind === 'session' ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar las guías de venta fue retirado.') + ' Tu texto sigue aquí para copiarlo; no se puede guardar.' });
    return true;
  }

  // La misma clave mientras el cuerpo sea el mismo: reintentar tras un 5xx no duplica la escritura.
  async function send(path, body) {
    const signature = 'POST ' + path + ' ' + JSON.stringify(body);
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

  function ask(title, text) {
    if (asking.current) return Promise.resolve(false);
    return new Promise((resolve) => { asking.current = { resolve }; setConfirm({ title, text }); });
  }
  function reply(value) {
    if (!asking.current) return;
    const { resolve } = asking.current;
    asking.current = null;
    setConfirm(null);
    resolve(value);
  }

  // ---- Lista ----
  const entryOf = (next) => ({ intent: next.intent, draft: next.draft || null, live: next.live || null, versions: next.versions || 0 });
  function replaceGuide(next) {
    setGuides((current) => {
      const index = current.findIndex((g) => g.intent === next.intent);
      if (index === -1) return current.concat(entryOf(next));
      const copy = current.slice();
      copy[index] = entryOf(next);
      return copy;
    });
  }
  async function load() {
    if (fatalRef.current) return;
    if (listing.current) listing.current.abort();
    const mine = new AbortController();
    listing.current = mine;
    try {
      const page = await client.get('playbook', { signal: mine.signal });
      if (listing.current !== mine) return;
      setGuides(page.items.map(entryOf));
      setPhase('ready');
      setStatus((now) => (/^Cargando/.test(now) ? '' : now));
    } catch (error) {
      if ((error && error.name === 'AbortError') || listing.current !== mine || deny(error)) return;
      setLoadError(error);
      setStatus('');
      setPhase((now) => (now === 'ready' ? now : 'error'));
      if (phase === 'ready') setStatus('No se pudo actualizar. Se muestran los últimos datos.');
    }
  }
  useEffect(() => {
    load();
    return () => { if (listing.current) listing.current.abort(); if (previewing.current) previewing.current.abort(); };
  }, []);

  // ---- Editor ----
  function openEditor(guide) {
    if (fatalRef.current || ed.current) return;
    const next = formOf(guide.draft);
    formRef.current = next;
    setForm(next);
    ed.current = { intent: guide.intent, draft: guide.draft, live: guide.live, version: guide.draft ? guide.draft.version : 0, last: 'draft', askAgain: false, initial: JSON.stringify(bodyOf(next, optionsRef.current)) };
    setEdNotice(null);
    setPreview(null);
    setEditorOpen(true);
  }
  function closeEditor() {
    ed.current = null;
    if (previewing.current) previewing.current.abort();
    setEditorOpen(false);
    setEdNotice(null);
    setPreview(null);
  }
  async function cancelEditor() {
    if (!ed.current || busyRef.current) return;
    if (dirty() && !(await ask('Descartar lo escrito', 'Lo que escribiste en esta guía no se ha guardado y se perderá.'))) return;
    closeEditor();
  }

  // ---- Vista previa ----
  async function runPreview() {
    if (previewing.current) previewing.current.abort();
    const mine = new AbortController();
    previewing.current = mine;
    const result = await client.post('playbook/' + ed.current.intent + '/preview', values(), { key: uuid(), signal: mine.signal });
    if (previewing.current !== mine) return null;
    return result;
  }
  function showPreview(result, focus) {
    setPreview(result);
    if (!focus || result.ok) return;
    const first = result.problems.map((problem) => problem.field).find((field) => field !== '*');
    if (!first) return;
    window.setTimeout(() => {
      const scope = root.current ? root.current.querySelector('dialog') : null;
      const target = scope ? scope.querySelector('[data-field="' + first + '"], [data-group-field="' + first + '"] input') : null;
      if (target) target.focus({ preventScroll: true });
    }, 0);
  }
  async function previewOnly() {
    const mine = ed.current;
    if (!mine || busyRef.current || fatalRef.current) return;
    setEdNotice(null);
    setBusyBoth(true);
    say('Revisando…');
    try {
      const result = await runPreview();
      setBusyBoth(false);
      say('');
      if (result && ed.current === mine) showPreview(result, false);
    } catch (error) {
      setBusyBoth(false);
      say('');
      if ((error && error.name === 'AbortError') || ed.current !== mine || (error.status === 401 && deny(error))) return;
      setEdNotice({ text: error.status === 403 ? 'Sin permiso para revisar guías: tu permiso cambió. Tu texto sigue aquí.' : 'No se pudo revisar la guía. Tu texto sigue aquí.' });
    }
  }

  // ---- Guardar, publicar y despublicar ----
  const stepFailure = (step) => (step === 'publish' ? 'No se pudo publicar la guía. Tu texto sigue aquí.' : step === 'unpublish' ? 'No se pudo despublicar la guía. No cambió nada.' : 'No se pudo guardar la guía. Tu texto sigue aquí.');
  async function fail(mine, error, step) {
    if (ed.current !== mine) return;
    if (error.status === 409) {
      try {
        const current = await client.get('playbook/' + mine.intent);
        if (ed.current !== mine) return;
        mine.draft = current.draft || null;
        mine.live = current.live || null;
        mine.version = current.draft ? current.draft.version : 0;
        mine.askAgain = true;
        mine.initial = '';
        replaceGuide(current);
        bump((n) => n + 1);
        if (step === 'unpublish') return setEdNotice({ text: 'Otra persona cambió la guía publicada antes que tú. No se despublicó nada.', discard: true, current: current.live });
        return setEdNotice({ text: 'Otra persona guardó antes que tú. Tu texto sigue aquí; la versión guardada está abajo.', retry: true, retryLabel: 'Guardar sobre la versión actual', discard: true, current: current.draft });
      } catch (inner) {
        if (inner.status === 401 && deny(inner)) return;
        if (inner.status === 404) return setEdNotice({ text: 'Este tipo de pregunta ya no existe. Tu texto sigue aquí.', discard: true });
        return setEdNotice({ text: stepFailure(step), retry: true });
      }
    }
    if (error.status === 422 && step === 'publish') {
      try {
        const result = await runPreview();
        if (result && ed.current === mine && !result.ok) showPreview(result, true);
      } catch (inner) { /* el aviso de abajo basta */ }
      return setEdNotice({ text: 'El servidor rechazó la guía y no se publicó. Corrige lo marcado y vuelve a intentarlo. Tu texto sigue aquí.' });
    }
    if (error.status === 404) return setEdNotice({ text: 'Este tipo de pregunta ya no existe. Tu texto sigue aquí.', discard: true });
    if (error.status === 403) return setEdNotice({ text: 'Sin permiso para guardar o publicar guías: tu permiso cambió. Tu texto sigue aquí.' });
    if (error.status === 400) return setEdNotice({ text: 'El servidor rechazó el texto: pasa del límite o trae caracteres que no se admiten. Tu texto sigue aquí.' });
    return setEdNotice({ text: stepFailure(step), retry: true });
  }
  // Guarda el borrador con la versión leída. Si lo guarda, el texto escrito pasa a ser lo guardado.
  async function persist(mine) {
    const result = await send('playbook/' + mine.intent + '/draft', { ...values(), version: mine.version });
    mine.draft = result.draft;
    mine.live = result.live || null;
    mine.version = result.draft.version;
    mine.initial = JSON.stringify(values());
    replaceGuide(result);
    return result;
  }
  async function saveDraft() {
    const mine = ed.current;
    if (!mine || busyRef.current || fatalRef.current) return;
    mine.last = 'draft';
    mine.askAgain = false;
    setEdNotice(null);
    setBusyBoth(true);
    say('Guardando…');
    try {
      await persist(mine);
      setBusyBoth(false);
      say('Borrador guardado.');
      setNotice(null);
      closeEditor();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      await fail(mine, error, 'draft');
    }
  }
  async function publish(skipAsk) {
    const mine = ed.current;
    if (!mine || busyRef.current || fatalRef.current) return;
    mine.last = 'publish';
    mine.askAgain = false;
    setEdNotice(null);
    // Primero la revisión: un texto que no pasa no llega a pedir confirmación.
    setBusyBoth(true);
    say('Revisando…');
    let checked = null;
    try {
      checked = await runPreview();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if ((error && error.name === 'AbortError') || ed.current !== mine || (error.status === 401 && deny(error))) return;
      setEdNotice({ text: 'No se pudo revisar la guía. Tu texto sigue aquí.', retry: true });
      return;
    }
    setBusyBoth(false);
    say('');
    if (!checked || ed.current !== mine) return;
    showPreview(checked, true);
    if (!checked.ok) return;
    if (!skipAsk && (!(await ask('Publicar la guía de «' + name(mine.intent) + '»', 'Desde ahora el asistente usará esta guía al redactar ese tipo de pregunta. No cambia precios, stock ni políticas. Puedes despublicarla y volverá la versión anterior.')) || ed.current !== mine)) return;
    if (busyRef.current) return;
    setBusyBoth(true);
    say('Publicando…');
    let step = 'draft';
    try {
      if (mine.version === 0 || dirty()) await persist(mine);
      step = 'publish';
      const done = await send('playbook/' + mine.intent + '/publish', { version: mine.version });
      replaceGuide(done);
      setBusyBoth(false);
      say('Guía publicada.');
      setNotice(null);
      closeEditor();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      await fail(mine, error, step);
    }
  }
  async function unpublish(skipAsk) {
    const mine = ed.current;
    if (!mine || busyRef.current || fatalRef.current || !mine.live) return;
    mine.last = 'unpublish';
    mine.askAgain = false;
    setEdNotice(null);
    if (!skipAsk && (!(await ask('Despublicar la guía de «' + name(mine.intent) + '»', 'El asistente dejará de usar la versión ' + mine.live.number + ' y volverá la versión anterior; si no hay otra, seguirá solo con la personalidad general. Tu borrador no se borra.')) || ed.current !== mine)) return;
    if (busyRef.current) return;
    setBusyBoth(true);
    say('Despublicando…');
    try {
      const done = await send('playbook/' + mine.intent + '/unpublish', { number: mine.live.number });
      replaceGuide(done);
      setBusyBoth(false);
      say('Guía despublicada.');
      setNotice(null);
      closeEditor();
    } catch (error) {
      setBusyBoth(false);
      say('');
      if (error.status === 401 && deny(error)) return;
      await fail(mine, error, 'unpublish');
    }
  }
  function retryEditor() {
    const mine = ed.current;
    if (!mine) return;
    if (mine.last === 'draft') saveDraft();
    else if (mine.last === 'unpublish') unpublish(!mine.askAgain);
    else publish(!mine.askAgain);
  }

  // ---- Pintado ----
  function summary(guide) {
    const list = (group, items) => items.map((v) => labelOf(group, v)).join(group === 'ask' ? ' · ' : ', ');
    const rows = [
      ['tone', SELECTS.tone.options[guide.tone] || guide.tone], ['emoji', SELECTS.emoji.options[guide.emoji] || guide.emoji], ['length', SELECTS.length.options[guide.length] || guide.length],
      ['highlight', list('highlight', guide.highlight)], ['priorities', list('priorities', guide.priorities)], ['escalate', list('escalate', guide.escalate)],
      ['restrict', list('restrict', guide.restrict)], ['situations', list('situations', guide.situations)], ['avoid', guide.avoid.join(' · ')], ['ask', list('ask', guide.ask)], ['context', guide.context],
    ];
    return rows.map(([key, text]) => <div key={key}><dt>{LABELS[key]}</dt><dd>{text || 'Sin indicación'}</dd></div>);
  }
  function problemLine(problem) {
    if ((problem.code === 'empty' && problem.field === '*') || problem.code === 'block_too_long') return REASONS[problem.code];
    const reason = problem.field === 'avoid' && problem.code === 'empty' ? 'blank' : problem.code;
    const where = problem.line > 0 ? ', ' + (UNITS[problem.field] || 'línea') + ' ' + problem.line : '';
    return (LABELS[problem.field] || problem.field) + where + ':' + (problem.fragment ? ' «' + problem.fragment + '»' : '') + ' ' + (REASONS[reason] || 'no se puede publicar este texto.');
  }
  const problems = preview && !preview.ok ? preview.problems : [];
  const marked = (field) => problems.some((problem) => problem.field === field);
  const described = (field, base) => [base].concat(problems.map((problem, index) => (problem.field === field ? 'bsc-playbook-problem-' + index : '')).filter(Boolean)).join(' ');
  const readOnly = !!fatal;
  const mine = ed.current;

  const toggleBox = (group, value) => {
    const current = formRef.current[group];
    if (current.includes(value)) return patch({ [group]: current.filter((v) => v !== value) });
    if (LIMITS[group] && current.length >= LIMITS[group]) return undefined;
    return patch({ [group]: current.concat(value) });
  };

  const checkGroup = (group, label, hint, items, counter) => (
    <fieldset className="bsc-asst__group" data-group-field={group} aria-describedby={'bsc-playbook-' + group + '-hint'} key={group}>
      <legend>{label}</legend>
      <small id={'bsc-playbook-' + group + '-hint'}>{hint}{counter ? <span data-count={group}>{' ' + form[group].length + ' de ' + LIMITS[group] + ' elegidas.'}</span> : null}</small>
      {items}
    </fieldset>
  );
  const boxList = (group) => options[group].map((value) => (
    <label className="bsc-asst__check-line" key={value}><input type="checkbox" data-group={group} value={value} disabled={readOnly} checked={form[group].includes(value)} onChange={() => toggleBox(group, value)} /> <span>{labelOf(group, value)}</span></label>
  ));

  return (
    <div className="bsc-app__view bsc-asst bsc-asst--playbook" data-view="assistant-playbook" ref={root}>
      <Heading>Guías de venta del asistente</Heading>
      <p className="bsc-asst__hint">Cada guía orienta cómo redacta el asistente un tipo de pregunta. No cambia precios, stock, plazos ni políticas: eso sigue saliendo de la tienda. Salud, diagnóstico, privacidad y bajas tampoco cambian. El tono, el saludo y los emojis generales se ajustan en Personalidad.</p>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{fatal ? '' : status}</p>
      {fatal ? <FatalState kind={fatal} config={config} forbidden="Tu permiso para configurar las guías de venta fue retirado." /> : null}
      {notice && !fatal ? (
        <Notice data-notice actions={<button type="button" className="bsc-app__button" data-notice-close onClick={() => setNotice(null)}>Cerrar aviso</button>}>
          <p>{notice.text}</p>
        </Notice>
      ) : null}
      {!fatal && phase === 'loading' ? <Loading text="Cargando las guías…" /> : null}
      {!fatal && phase === 'error' ? <ApiState error={loadError} config={config} subject="las guías" onRetry={() => { setPhase('loading'); load(); }} /> : null}
      {!fatal && phase === 'ready' ? (
        <ul className="bsc-asst__list" data-guides aria-label="Guías por tipo de pregunta">
          {guides.map((guide) => {
            const parts = [];
            if (guide.draft) parts.push('Borrador guardado ' + when(guide.draft.updated_at));
            if (guide.live) parts.push('Publicada ' + when(guide.live.published_at));
            return (
              <li className="bsc-asst__item" data-guide={guide.intent} key={guide.intent}>
                <div className="bsc-asst__head">
                  <h2>{name(guide.intent)}</h2>
                  <span className="bsc-asst__badge" data-kind={guide.live ? 'published' : (guide.draft ? 'draft' : 'none')}>{stateOf(guide)}</span>
                </div>
                {parts.length ? <p className="bsc-asst__meta">{parts.join(' · ')}</p> : null}
                <div className="bsc-asst__actions">
                  <button type="button" className="bsc-app__button" data-edit aria-label={'Editar guía de «' + name(guide.intent) + '»'} onClick={() => openEditor(guide)}>Editar</button>
                </div>
              </li>
            );
          })}
        </ul>
      ) : null}

      <Modal open={editorOpen} onCancel={cancelEditor} labelledBy="bsc-playbook-editor-title" className="bsc-asst__editor" focus='[data-field="tone"]'>
        <form data-editor-form noValidate onSubmit={(e) => e.preventDefault()}>
          <h2 id="bsc-playbook-editor-title">{mine ? 'Guía: ' + name(mine.intent) : 'Guía'}</h2>
          <p className="bsc-asst__meta" data-editor-meta>
            {mine ? [mine.draft ? 'Borrador versión ' + mine.draft.version + ', guardado ' + when(mine.draft.updated_at) + '.' : 'Todavía no hay borrador.', mine.live ? 'Publicada: versión ' + mine.live.number + '.' : 'Sin guía publicada.'].join(' ') : ''}
          </p>
          {Object.entries(SELECTS).map(([key, select]) => (
            <div className="bsc-asst__field" key={key}>
              <label htmlFor={'bsc-playbook-' + key}>{select.label}</label>
              <select id={'bsc-playbook-' + key} data-field={key} aria-describedby={described(key, 'bsc-playbook-' + key + '-hint')} aria-invalid={marked(key) ? 'true' : undefined} disabled={readOnly} value={form[key]} onChange={(e) => patch({ [key]: e.target.value })}>
                {Object.entries(select.options).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
              <small id={'bsc-playbook-' + key + '-hint'}>{select.hint}</small>
            </div>
          ))}
          {GROUP_ORDER.map((group) => checkGroup(group, GROUPS[group].label, GROUPS[group].hint, boxList(group), group === 'ask'))}
          {checkGroup('priorities', 'Categorías o marcas a priorizar', 'Se eligen de la tienda, hasta 5.', (
            options.priorities.length === 0
              ? <p className="bsc-asst__hint">La tienda no tiene categorías para elegir.</p>
              : <div className="bsc-asst__terms" tabIndex="0" role="group" aria-label="Categorías y marcas de la tienda">{boxList('priorities')}</div>
          ), true)}
          {Object.entries(TEXTS).map(([key, field]) => {
            const used = key === 'context' ? points(form.context) : lines(form.avoid).length;
            return (
              <div className="bsc-asst__field" key={key}>
                <label htmlFor={'bsc-playbook-' + key}>{field.label}</label>
                <textarea id={'bsc-playbook-' + key} rows={field.rows} data-field={key} aria-describedby={described(key, 'bsc-playbook-' + key + '-hint')} aria-invalid={marked(key) ? 'true' : undefined} readOnly={readOnly} value={form[key]}
                  onChange={(e) => patch({ [key]: key === 'context' ? Array.from(e.target.value).slice(0, LIMITS.context).join('') : e.target.value })} />
                <small id={'bsc-playbook-' + key + '-hint'}>{field.hint + ' '}<span data-count={key}>{used + ' de ' + field.max + ' ' + field.unit + '.'}</span></small>
              </div>
            );
          })}
          {mine && mine.live ? (
            <details className="bsc-asst__live" data-live>
              <summary data-live-summary>{'Versión publicada ' + mine.live.number}</summary>
              <dl data-live-body>{summary(mine.live)}</dl>
            </details>
          ) : null}
          {edNotice ? (
            <Notice
              data-editor-notice
              actions={(
                <>
                  {edNotice.discard ? <button type="button" className="bsc-app__button" data-editor-discard disabled={busy} onClick={() => { closeEditor(); load(); }}>Descartar mi cambio</button> : null}
                  {edNotice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-retry disabled={busy} onClick={retryEditor}>{edNotice.retryLabel || 'Reintentar'}</button> : null}
                </>
              )}
            >
              <p>{edNotice.text}</p>
              {edNotice.current ? <details data-current open><summary>Versión guardada por la otra persona</summary><dl data-current-body>{summary(edNotice.current)}</dl></details> : null}
            </Notice>
          ) : null}
          {preview ? (
            <section className="bsc-asst__preview-box" data-preview aria-labelledby="bsc-playbook-preview-title">
              <h3 id="bsc-playbook-preview-title">Vista previa</h3>
              <div data-preview-body role="status" aria-live="polite">
                {preview.ok ? (
                  <>
                    <div className="bsc-asst__zone">
                      <h4>Lo que recibe el asistente</h4>
                      <p className="bsc-asst__block">{preview.block || 'Nada: la guía no tiene casillas.'}</p>
                      <p className="bsc-asst__meta">{points(preview.block || '') + ' de ' + preview.limit + ' caracteres. Solo casillas y plantillas; el precio, el stock y el envío siguen saliendo de la tienda.'}</p>
                    </div>
                    <div className="bsc-asst__zone">
                      <h4>Preguntas que puede ofrecer</h4>
                      <p className="bsc-asst__meta">{(preview.follow_ups || []).length ? 'Son preguntas del catálogo, escritas por el sistema. Se muestran tal cual a la clienta; el asistente solo decide si cerrar con una.' : 'Ninguna.'}</p>
                      {(preview.follow_ups || []).map((question, index) => <p key={index}>{(index + 1) + '. ' + question}</p>)}
                    </div>
                    <div className="bsc-asst__zone">
                      <h4>Nota para el equipo</h4>
                      <p className="bsc-asst__note">{preview.note || 'Sin nota.'}</p>
                      <p className="bsc-asst__meta">La ve el equipo; no se envía al asistente ni a la clienta.</p>
                    </div>
                    <div className="bsc-asst__zone">
                      <h4>Frases que el asistente no puede decir</h4>
                      <p>{(preview.avoid || []).length ? preview.avoid.join(' · ') : 'Ninguna.'}</p>
                      <p className="bsc-asst__meta">No se envían al asistente: si su respuesta contiene una, no se manda y pasa a una asesora.</p>
                    </div>
                    {(preview.warnings || []).map((warning, index) => <p className="bsc-asst__warn" key={index}>{warning}</p>)}
                    {(preview.trimmed || []).length ? <p className="bsc-asst__warn">{'No cabe todo en el límite: se recorta ' + preview.trimmed.map((part) => ({ ask: 'la línea de preguntas', situations: 'las situaciones frecuentes', priorities: 'las categorías a priorizar' }[part])).filter(Boolean).join(', ') + '. Las restricciones nunca se recortan.'}</p> : null}
                    {(preview.withheld || []).length ? <p className="bsc-asst__meta">Hay marcas o categorías cuyo nombre no puede viajar como texto al asistente (una marca, o un nombre que no pasa la revisión). Se priorizan por su ID en el catálogo.</p> : null}
                  </>
                ) : (
                  <>
                    <p className="bsc-asst__found">No se puede publicar todavía. Corrige lo siguiente y vuelve a probar:</p>
                    <ul className="bsc-asst__problems">{problems.map((problem, index) => <li id={'bsc-playbook-problem-' + index} key={index}>{problemLine(problem)}</li>)}</ul>
                  </>
                )}
              </div>
            </section>
          ) : null}
          <div className="bsc-asst__actions">
            <button type="button" className="bsc-app__button" data-editor-cancel onClick={cancelEditor}>Cancelar</button>
            <button type="button" className="bsc-app__button" data-editor-action="preview" disabled={busy || readOnly} onClick={previewOnly}>Vista previa</button>
            <button type="button" className="bsc-app__button" data-editor-action="draft" disabled={busy || readOnly} onClick={saveDraft}>Guardar borrador</button>
            <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-action="publish" disabled={busy || readOnly} onClick={() => publish(false)}>Publicar</button>
            {mine && mine.live ? <button type="button" className="bsc-app__button" data-editor-action="unpublish" disabled={busy || readOnly} onClick={() => unpublish(false)}>Despublicar</button> : null}
          </div>
        </form>
      </Modal>

      <Modal open={confirm !== null} onCancel={() => reply(false)} labelledBy="bsc-playbook-confirm-title" className="bsc-asst__confirm" focus="[data-confirm-cancel]">
        <h2 id="bsc-playbook-confirm-title">{confirm ? confirm.title : ''}</h2>
        <p>{confirm ? confirm.text : ''}</p>
        <div className="bsc-asst__actions">
          <button type="button" className="bsc-app__button" data-confirm-cancel onClick={() => reply(false)}>Cancelar</button>
          <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-ok onClick={() => reply(true)}>Confirmar</button>
        </div>
      </Modal>
    </div>
  );
}

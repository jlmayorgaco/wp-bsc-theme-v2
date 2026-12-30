// Asistente · Guías de venta (ADM18), migrado con paridad desde views/playbook.php y assets/js/playbook.js.
// Mismas rutas REST: `playbook`, `playbook/{intent}`, `/draft`, `/preview`, `/publish` y `/unpublish`.
// Publicar, despublicar y descartar solo ocurren al confirmar; un fallo (también un conflicto de versión) conserva lo escrito.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';
import { ApiState, Loading } from '../../shell/States.jsx';
import { FatalState, Heading, Modal, Notice, createAttempts, fatalKind, points, when } from './common.jsx';
import { Recovered, Stepper } from './steps.jsx';
import { clearStepDraft, listStepDrafts, readStepDraft, writeStepDraft } from './stepDrafts.js';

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

// UX09: la guía se arma en cuatro pasos (estilo, qué decir, reglas y notas, revisar y aplicar). Lo escrito queda en un borrador de la pestaña.
const ED_STEPS = ['Estilo', 'Qué decir', 'Reglas y notas', 'Revisar y aplicar'];
const STEP_OF = { tone: 0, emoji: 0, length: 0, highlight: 1, situations: 1, priorities: 1, ask: 2, escalate: 2, restrict: 2, avoid: 2, context: 2 };
const draftScope = (intent) => 'playbook:' + intent;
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

/** Un borrador guardado solo se acepta con la forma exacta de una guía en edición y un paso válido. */
function cleanDraft(saved) {
  if (!saved || typeof saved !== 'object' || !saved.form || typeof saved.form !== 'object') return null;
  const form = {};
  for (const key of Object.keys(BLANK)) {
    const value = saved.form[key];
    if (Array.isArray(BLANK[key])) {
      if (!Array.isArray(value) || value.length > 40 || !value.every((item) => typeof item === 'string' && item.length <= 64)) return null;
      form[key] = value.slice();
    } else {
      if (typeof value !== 'string' || value.length > 4000) return null;
      form[key] = value;
    }
  }
  const step = Number.isInteger(saved.step) && saved.step >= 0 && saved.step < ED_STEPS.length ? saved.step : 0;
  return { form, step };
}

export function Playbook({ config, client }) {
  const userId = config.userId;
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
  const [edStep, setEdStep] = useState(0);
  const [recovered, setRecovered] = useState(false);
  const [pending, setPending] = useState(() => listStepDrafts(config.userId, 'playbook:'));
  const [, bump] = useState(0);

  const stepRef = useRef(0);
  const noKeep = useRef(false);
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
  function keepDraft() {
    const mine = ed.current;
    if (!mine || fatalRef.current || noKeep.current) return;
    if (!dirty() && stepRef.current === 0) { clearStepDraft(userId, draftScope(mine.intent)); return; }
    writeStepDraft(userId, draftScope(mine.intent), { form: formRef.current, step: stepRef.current });
  }
  const patch = (change) => { formRef.current = { ...formRef.current, ...change }; setForm(formRef.current); keepDraft(); };
  const refreshPending = () => setPending(listStepDrafts(userId, 'playbook:'));
  function goStep(index, focusSelector) {
    stepRef.current = index;
    setEdStep(index);
    keepDraft();
    window.setTimeout(() => {
      const scope = root.current ? root.current.querySelector('dialog[open]') : null;
      const target = scope ? scope.querySelector(focusSelector || '[data-step-title]') : null;
      if (target) target.focus({ preventScroll: true });
    }, 0);
  }
  function discardRecovered() {
    const mine = ed.current;
    if (!mine) return;
    const base = formOf(mine.draft);
    formRef.current = base;
    setForm(base);
    setRecovered(false);
    clearStepDraft(userId, draftScope(mine.intent));
    goStep(0, '[data-field="tone"]');
  }
  const fieldSelector = (field) => '[data-field="' + field + '"], [data-group-field="' + field + '"] input';
  function goField(field) {
    goStep(STEP_OF[field] === undefined ? 3 : STEP_OF[field], STEP_OF[field] === undefined ? undefined : fieldSelector(field));
  }

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    if (kind === 'forbidden') listStepDrafts(config.userId, 'playbook:').forEach((item) => clearStepDraft(config.userId, item.scope));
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
    noKeep.current = false;
    const base = formOf(guide.draft);
    const saved = cleanDraft(readStepDraft(userId, draftScope(guide.intent)));
    const resumed = saved !== null && JSON.stringify(bodyOf(saved.form, optionsRef.current)) !== JSON.stringify(bodyOf(base, optionsRef.current));
    const next = resumed ? saved.form : base;
    formRef.current = next;
    setForm(next);
    stepRef.current = resumed ? saved.step : 0;
    setEdStep(stepRef.current);
    setRecovered(resumed);
    ed.current = { intent: guide.intent, draft: guide.draft, live: guide.live, version: guide.draft ? guide.draft.version : 0, last: 'draft', askAgain: false, initial: JSON.stringify(bodyOf(base, optionsRef.current)) };
    setEdNotice(null);
    setPreview(null);
    setEditorOpen(true);
  }
  // Cerrar el editor resuelve lo escrito (se guardó, se descartó con confirmación o no había cambios): el borrador se va.
  function closeEditor() {
    if (ed.current) clearStepDraft(userId, draftScope(ed.current.intent));
    ed.current = null;
    setRecovered(false);
    refreshPending();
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
    goField(first);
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
    if (error.status === 403) {
      // Sin permiso el texto sigue en pantalla para copiarlo, pero ya no se conserva en la pestaña (SEC04).
      noKeep.current = true;
      clearStepDraft(userId, draftScope(mine.intent));
      return setEdNotice({ text: 'Sin permiso para guardar o publicar guías: tu permiso cambió. Tu texto sigue aquí.' });
    }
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
      {!fatal && phase === 'ready' && !editorOpen && pending.length ? (
        <ul className="bsc-steps__pending" data-pending-drafts aria-label="Guías sin terminar">
          {pending.map((item) => {
            const intent = item.scope.slice('playbook:'.length);
            const guide = guides.find((entry) => entry.intent === intent);
            if (!guide) return null;
            return (
              <li className="bsc-app__manual" data-pending-draft={item.scope} key={item.scope}>
                <p>{'Tienes una guía sin terminar: «' + name(intent) + '». Sigue guardada en esta pestaña; no se ha publicado.'}</p>
                <div className="bsc-asst__actions">
                  <button type="button" className="bsc-app__button" data-pending-discard onClick={() => { clearStepDraft(userId, item.scope); refreshPending(); }}>Descartar</button>
                  <button type="button" className="bsc-app__button bsc-app__button--solid" data-pending-resume disabled={busy} onClick={() => openEditor(guide)}>Continuar</button>
                </div>
              </li>
            );
          })}
        </ul>
      ) : null}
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

      {!fatal && extra.scripts === true ? <Scripts config={config} client={client} locked={readOnly} /> : null}

      <Modal open={editorOpen} onCancel={cancelEditor} labelledBy="bsc-playbook-editor-title" className="bsc-asst__editor" focus='[data-field="tone"]'>
        <form data-editor-form noValidate onSubmit={(e) => e.preventDefault()}>
          <h2 id="bsc-playbook-editor-title">{mine ? 'Guía: ' + name(mine.intent) : 'Guía'}</h2>
          <p className="bsc-asst__meta" data-editor-meta>
            {mine ? [mine.draft ? 'Borrador versión ' + mine.draft.version + ', guardado ' + when(mine.draft.updated_at) + '.' : 'Todavía no hay borrador.', mine.live ? 'Publicada: versión ' + mine.live.number + '.' : 'Sin guía publicada.'].join(' ') : ''}
          </p>
          <Stepper steps={ED_STEPS} current={edStep} label="Pasos de la guía" onGo={(index) => goStep(index)} disabled={busy} />
          {recovered ? <Recovered onDiscard={discardRecovered} disabled={busy}>Recuperamos lo que habías escrito en esta pestaña. Nada se ha guardado ni publicado todavía.</Recovered> : null}
          {edStep === 0 ? (
            <section data-panel="style" aria-labelledby="bsc-playbook-step-style">
              <h3 id="bsc-playbook-step-style" tabIndex="-1" data-step-title>1. Estilo</h3>
            {Object.entries(SELECTS).map(([key, select]) => (
              <div className="bsc-asst__field" key={key}>
                <label htmlFor={'bsc-playbook-' + key}>{select.label}</label>
                <select id={'bsc-playbook-' + key} data-field={key} aria-describedby={described(key, 'bsc-playbook-' + key + '-hint')} aria-invalid={marked(key) ? 'true' : undefined} disabled={readOnly} value={form[key]} onChange={(e) => patch({ [key]: e.target.value })}>
                  {Object.entries(select.options).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
                </select>
                <small id={'bsc-playbook-' + key + '-hint'}>{select.hint}</small>
              </div>
            ))}
            </section>
          ) : null}
          {edStep === 1 ? (
            <section data-panel="say" aria-labelledby="bsc-playbook-step-say">
              <h3 id="bsc-playbook-step-say" tabIndex="-1" data-step-title>2. Qué decir</h3>
            {['highlight', 'situations'].map((group) => checkGroup(group, GROUPS[group].label, GROUPS[group].hint, boxList(group), false))}
            {checkGroup('priorities', 'Categorías o marcas a priorizar', 'Se eligen de la tienda, hasta 5.', (
              options.priorities.length === 0
                ? <p className="bsc-asst__hint">La tienda no tiene categorías para elegir.</p>
                : <div className="bsc-asst__terms" tabIndex="0" role="group" aria-label="Categorías y marcas de la tienda">{boxList('priorities')}</div>
            ), true)}
            </section>
          ) : null}
          {edStep === 2 ? (
            <section data-panel="rules" aria-labelledby="bsc-playbook-step-rules">
              <h3 id="bsc-playbook-step-rules" tabIndex="-1" data-step-title>3. Reglas y notas</h3>
            {['ask', 'escalate', 'restrict'].map((group) => checkGroup(group, GROUPS[group].label, GROUPS[group].hint, boxList(group), group === 'ask'))}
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
            </section>
          ) : null}
          {edStep === 3 ? (
            <section data-panel="review" aria-labelledby="bsc-playbook-step-review">
              <h3 id="bsc-playbook-step-review" tabIndex="-1" data-step-title>4. Revisar y aplicar</h3>
              <dl className="bsc-steps__review" data-review>{summary(values())}</dl>
              <p className="bsc-asst__hint">Vista previa y Guardar borrador no cambian lo que dice el asistente. Publicar sí: primero se revisa la guía y te pedirá confirmar.</p>
            </section>
          ) : null}
          {edStep === 3 && mine && mine.live ? (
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
          {preview && edStep === 3 ? (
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
                    <ul className="bsc-asst__problems">{problems.map((problem, index) => <li id={'bsc-playbook-problem-' + index} key={index}>{problemLine(problem)}{problem.field !== '*' && STEP_OF[problem.field] !== undefined ? <> <button type="button" className="bsc-steps__jump" data-jump={problem.field} onClick={() => goField(problem.field)}>Ir al campo</button></> : null}</li>)}</ul>
                  </>
                )}
              </div>
            </section>
          ) : null}
          <div className="bsc-asst__actions bsc-steps__nav">
            <button type="button" className="bsc-app__button" data-editor-cancel onClick={cancelEditor}>Cancelar</button>
            {edStep > 0 ? <button type="button" className="bsc-app__button" data-prev disabled={busy} onClick={() => goStep(edStep - 1)}>Anterior</button> : null}
            {edStep < ED_STEPS.length - 1 ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-next disabled={busy} onClick={() => goStep(edStep + 1)}>Siguiente</button> : null}
            {edStep === ED_STEPS.length - 1 ? (
              <>
                <button type="button" className="bsc-app__button" data-editor-action="preview" disabled={busy || readOnly} onClick={previewOnly}>Vista previa</button>
                <button type="button" className="bsc-app__button" data-editor-action="draft" disabled={busy || readOnly} onClick={saveDraft}>Guardar borrador</button>
                <button type="button" className="bsc-app__button bsc-app__button--solid" data-editor-action="publish" disabled={busy || readOnly} onClick={() => publish(false)}>Publicar</button>
                {mine && mine.live ? <button type="button" className="bsc-app__button" data-editor-action="unpublish" disabled={busy || readOnly} onClick={() => unpublish(false)}>Despublicar</button> : null}
              </>
            ) : null}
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

// ---- Guiones por etapa (IA27) ----
// Markdown editable por etapa de venta, con fuentes aprobadas, versiones, comparación, recuperación y auditoría.
// Solo orientan el estilo: precio, stock y permisos salen de la tienda y del servidor. Rutas REST: `scripts`,
// `scripts/{etapa}`, `/draft`, `/preview`, `/publish`, `/revert` y `/compare`. Solo se pinta si el servidor lo anuncia.
const SCRIPT_REASONS = {
  empty: 'El guion no tiene contenido: escribe al menos una línea.',
  too_long: 'El guion pasa del largo que cabe en el asistente. Acórtalo.',
  too_many_lines: 'El guion tiene demasiadas líneas: deja 14 como máximo.',
  line_too_long: 'es demasiado larga: máximo 160 caracteres.',
  markup: 'usa enlaces, código, tablas u otros signos que no se admiten.',
  figures: 'trae una cifra o un importe. Precios, stock y plazos salen siempre de la tienda.',
  heading: 'no es un encabezado válido: usa un solo título y encabezados de segundo nivel.',
  source_unapproved: 'cita una fuente sin aprobar. Quita la fuente o pide su aprobación.',
  unknown_source: 'cita una fuente que no existe.',
  unsafe: 'el asistente lo descartaría al redactar.',
  override: 'intenta saltarse las reglas o cambiar cómo funciona el asistente.',
  role: 'inventa un rol o una identidad.',
  price: 'toca precios, descuentos, promociones, plazos o políticas.',
  promise: 'promete un resultado o hace un diagnóstico.',
  health: 'habla de salud, diagnóstico o tratamiento.',
  personal: 'pide datos de la clienta.',
  hostile: 'pide un tono hostil, burlón o de presión.',
  language: 'pide o usa otro idioma que no es el español.',
  label: 'imita un rótulo del sistema.',
  facts: 'trae un dato concreto: importe, enlace, contacto, marca o nombre.',
};
const WHOLE = ['empty', 'too_long', 'too_many_lines', 'unsafe', 'unknown_source'];
const TOOL_NAMES = { catalog: 'el catálogo', knowledge: 'la base de conocimiento', shipping: 'las tarifas de envío', order: 'el pedido de la clienta verificada', points: 'Bubble Points' };
const ACTIONS = { draft: 'Borrador', publish: 'Publicación', revert: 'Recuperación', retire: 'Retiro', rejected: 'Rechazo', approve_source: 'Fuente aprobada', revoke_source: 'Fuente retirada' };

function scriptBadge(item) {
  if (item.live && item.draft) return 'Publicado · versión ' + item.live.number + ' · borrador con cambios';
  if (item.live) return 'Publicado · versión ' + item.live.number;
  if (item.draft) return 'Guion de BSC · borrador sin publicar';
  return 'Guion de BSC';
}

function scriptProblem(problem) {
  if (WHOLE.includes(problem.code) || problem.line === 0) return (problem.code === 'source_unapproved' && problem.fragment ? '«' + problem.fragment + '» ' : '') + (SCRIPT_REASONS[problem.code] || 'No se puede publicar este guion.');
  return 'Línea ' + problem.line + (problem.fragment ? ': «' + problem.fragment + '»' : '') + ' ' + (SCRIPT_REASONS[problem.code] || 'no se puede publicar.');
}

export function Scripts({ config, client, locked }) {
  const [phase, setPhase] = useState('loading');
  const [loadError, setLoadError] = useState(null);
  const [fatal, setFatal] = useState(null);
  const [items, setItems] = useState([]);
  const [sources, setSources] = useState([]);
  const [status, setStatus] = useState('');
  const [busy, setBusy] = useState(false);
  const [open, setOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [form, setForm] = useState({ text: '', sources: ['bsc'] });
  const [notice, setNotice] = useState(null);
  const [preview, setPreview] = useState(null);
  const [compare, setCompare] = useState(null);
  const [confirm, setConfirm] = useState(null);
  const [approving, setApproving] = useState(null);
  const [sourceNotice, setSourceNotice] = useState('');
  const busyRef = useRef(false);
  const formRef = useRef(form);
  const edRef = useRef(null);
  const asking = useRef(null);
  const attempts = useRef(createAttempts());
  const root = useRef(null);

  const setBusyBoth = (value) => { busyRef.current = value; setBusy(value); };
  const patch = (change) => { formRef.current = { ...formRef.current, ...change }; setForm(formRef.current); };
  const body = () => ({ text: formRef.current.text, sources: formRef.current.sources });
  const dirty = () => edRef.current !== null && JSON.stringify(body()) !== edRef.current.initial;
  const stageName = (id) => (items.find((item) => item.id === id) || {}).label || id;

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    setFatal(kind);
    if (asking.current) { asking.current.resolve(false); asking.current = null; setConfirm(null); }
    if (edRef.current) setNotice({ text: (kind === 'session' ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para configurar los guiones fue retirado.') + ' Tu texto sigue aquí para copiarlo; no se puede guardar.' });
    return true;
  }
  async function send(path, data) {
    const signature = 'POST ' + path + ' ' + JSON.stringify(data);
    const key = attempts.current.keyFor(signature);
    try {
      const result = await client.post(path, data, { key });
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

  async function load() {
    try {
      const page = await client.get('scripts');
      setItems(page.items || []);
      setSources(page.sources || []);
      setPhase('ready');
    } catch (error) {
      if (deny(error)) return;
      setLoadError(error);
      setPhase((now) => (now === 'ready' ? now : 'error'));
      if (phase === 'ready') setStatus('No se pudo actualizar. Se muestran los últimos datos.');
    }
  }
  useEffect(() => { load(); }, []);

  function adopt(next, keepText) {
    edRef.current = { ...edRef.current, stage: next.id, draft: next.draft || null, live: next.live || null, version: next.draft ? next.draft.version : 0 };
    setDetail(next);
    setItems((current) => current.map((item) => (item.id === next.id ? { ...item, draft: next.draft || null, live: next.live || null } : item)));
    if (next.sources) setSources(next.sources);
    if (!keepText) {
      const text = next.draft ? next.draft.text : (next.live ? next.live.text : next.default_text);
      const cited = next.draft ? next.draft.sources : (next.live ? next.live.sources : ['bsc']);
      formRef.current = { text, sources: cited };
      setForm(formRef.current);
      edRef.current.initial = JSON.stringify({ text, sources: cited });
    }
  }
  async function openEditor(item) {
    if (fatal || edRef.current || busyRef.current) return;
    setBusyBoth(true);
    setStatus('Abriendo el guion…');
    try {
      const next = await client.get('scripts/' + item.id);
      edRef.current = { stage: item.id };
      adopt(next, false);
      setNotice(null);
      setPreview(null);
      setCompare(null);
      setOpen(true);
      setStatus('');
    } catch (error) {
      setStatus('');
      if (!deny(error)) setNotice({ text: 'No se pudo abrir el guion de «' + item.label + '». No cambió nada.', retry: () => openEditor(item), page: true });
    }
    setBusyBoth(false);
  }
  function closeEditor() {
    edRef.current = null;
    setOpen(false);
    setNotice(null);
    setPreview(null);
    setCompare(null);
  }
  async function cancelEditor() {
    if (!edRef.current || busyRef.current) return;
    if (dirty() && !(await ask('Descartar lo escrito', 'Lo que escribiste en este guion no se ha guardado y se perderá.'))) return;
    closeEditor();
  }

  const failure = { draft: 'No se pudo guardar el borrador. Tu texto sigue aquí.', publish: 'No se pudo publicar el guion. Tu texto sigue aquí.', revert: 'No se pudo recuperar la versión. No cambió nada.', preview: 'No se pudo revisar el guion. Tu texto sigue aquí.', compare: 'No se pudo comparar las versiones.' };
  async function fail(error, step, retry) {
    if (deny(error)) return;
    const mine = edRef.current;
    if (!mine) return;
    if (error.status === 409) {
      try {
        const current = await client.get('scripts/' + mine.stage);
        adopt(current, true);
        edRef.current.initial = '';
        return setNotice({ text: 'Otra persona cambió este guion antes que tú. Tu texto sigue aquí; las versiones de abajo ya están al día.', retry, retryLabel: 'Intentar de nuevo sobre la versión actual' });
      } catch (inner) {
        if (deny(inner)) return;
        return setNotice({ text: failure[step], retry });
      }
    }
    if (error.status === 422 && step === 'publish') {
      try { setPreview(await client.post('scripts/' + mine.stage + '/preview', body(), { key: uuid() })); } catch (inner) { /* el aviso basta */ }
      return setNotice({ text: 'El servidor rechazó el guion y no se publicó. Corrige lo marcado y vuelve a intentarlo. Tu texto sigue aquí.' });
    }
    if (error.status === 404) return setNotice({ text: 'Esta etapa ya no existe. Tu texto sigue aquí.' });
    if (error.status === 400) return setNotice({ text: 'El servidor rechazó el texto: pasa del límite o trae caracteres que no se admiten. Tu texto sigue aquí.' });
    return setNotice({ text: failure[step], retry });
  }

  async function runPreview() {
    return client.post('scripts/' + edRef.current.stage + '/preview', body(), { key: uuid() });
  }
  async function previewOnly() {
    if (!edRef.current || busyRef.current || fatal) return;
    setNotice(null);
    setBusyBoth(true);
    setStatus('Revisando…');
    try {
      const result = await runPreview();
      setPreview(result);
      setStatus(result.ok ? 'El guion pasa la revisión.' : 'El guion tiene problemas.');
    } catch (error) {
      setStatus('');
      await fail(error, 'preview', previewOnly);
    }
    setBusyBoth(false);
  }
  async function persist() {
    const mine = edRef.current;
    const next = await send('scripts/' + mine.stage + '/draft', { ...body(), version: mine.version });
    adopt(next, true);
    edRef.current.initial = JSON.stringify(body());
    return next;
  }
  async function saveDraft() {
    if (!edRef.current || busyRef.current || fatal) return;
    setNotice(null);
    setBusyBoth(true);
    setStatus('Guardando…');
    try {
      await persist();
      setStatus('Borrador guardado.');
      closeEditor();
    } catch (error) {
      setStatus('');
      await fail(error, 'draft', saveDraft);
    }
    setBusyBoth(false);
  }
  async function publish(skipAsk) {
    const mine = edRef.current;
    if (!mine || busyRef.current || fatal) return;
    setNotice(null);
    setBusyBoth(true);
    setStatus('Revisando…');
    let checked = null;
    try {
      checked = await runPreview();
    } catch (error) {
      setStatus('');
      setBusyBoth(false);
      await fail(error, 'preview', () => publish(false));
      return;
    }
    setBusyBoth(false);
    setStatus('');
    setPreview(checked);
    if (!checked.ok) return;
    if (!skipAsk && !(await ask('Publicar el guion de «' + stageName(mine.stage) + '»', 'Desde ahora el asistente usará este guion al redactar esa etapa. No cambia precios, stock ni permisos. Podrás volver a una versión anterior.'))) return;
    if (busyRef.current || edRef.current !== mine) return;
    setBusyBoth(true);
    setStatus('Publicando…');
    let step = 'draft';
    try {
      if (mine.version === 0 || dirty()) await persist();
      step = 'publish';
      const done = await send('scripts/' + mine.stage + '/publish', { version: mine.live ? mine.live.number : 0 });
      adopt(done, true);
      setStatus('Guion publicado.');
      closeEditor();
    } catch (error) {
      setStatus('');
      await fail(error, step === 'draft' ? 'draft' : 'publish', () => publish(true));
    }
    setBusyBoth(false);
  }
  async function revert(number) {
    const mine = edRef.current;
    if (!mine || busyRef.current || fatal) return;
    if (!(await ask('Volver a la versión ' + number, 'Se publicará una versión nueva con el texto de la versión ' + number + '. Las versiones anteriores se conservan. Lo que escribiste sin guardar no cambia.'))) return;
    setNotice(null);
    setBusyBoth(true);
    setStatus('Recuperando…');
    try {
      const done = await send('scripts/' + mine.stage + '/revert', { number, version: mine.live ? mine.live.number : 0 });
      adopt(done, true);
      setCompare(null);
      setStatus('Se publicó una versión nueva con el texto de la ' + number + '.');
    } catch (error) {
      setStatus('');
      await fail(error, 'revert', () => revert(number));
    }
    setBusyBoth(false);
  }
  async function compareWith(number) {
    const mine = edRef.current;
    if (!mine || busyRef.current) return;
    setBusyBoth(true);
    try {
      const result = await client.get('scripts/' + mine.stage + '/compare', { query: { from: mine.live ? mine.live.number : 0, to: number } });
      setCompare({ ...result, number });
    } catch (error) {
      await fail(error, 'compare', () => compareWith(number));
    }
    setBusyBoth(false);
  }

  function focusSource(id) {
    setTimeout(() => { const target = root.current && root.current.querySelector('[data-source="' + id + '"] [data-source-action]'); if (target) target.focus(); }, 0);
  }
  async function changeSource(id, action, data) {
    if (busyRef.current || fatal) return;
    setSourceNotice('');
    setBusyBoth(true);
    setStatus(action === 'approve' ? 'Aprobando la fuente…' : 'Retirando la aprobación…');
    try {
      const done = await send('script-sources/' + id + '/' + action, data);
      setItems(done.items || []);
      setSources(done.sources || []);
      setApproving(null);
      setStatus(action === 'approve' ? 'Fuente aprobada.' : 'Aprobación retirada: los guiones que citan esta fuente dejan de publicarse.');
      focusSource(id);
    } catch (error) {
      setStatus('');
      if (!deny(error)) {
        setSourceNotice(error.status === 400
          ? (action === 'approve' ? 'La referencia no es válida: escribe de 3 a 200 caracteres legibles, por ejemplo dónde consta la autorización.' : 'Esta fuente ya no está aprobada. Se actualizó la lista.')
          : (action === 'approve' ? 'No se pudo aprobar la fuente. No cambió nada.' : 'No se pudo retirar la aprobación. No cambió nada.'));
        if (error.status === 400 && action === 'revoke') load();
      }
    }
    setBusyBoth(false);
  }
  async function revokeSource(source) {
    if (!(await ask('Retirar la aprobación de «' + source.label + '»', 'Los guiones publicados que citan esta fuente dejarán de usarse de inmediato y esas etapas volverán al guion de BSC. Las versiones se conservan.'))) { focusSource(source.id); return; }
    await changeSource(source.id, 'revoke', { revoke: true });
  }
  function startApprove(source) {
    setSourceNotice('');
    setApproving({ id: source.id, reference: '' });
    setTimeout(() => { const input = root.current && root.current.querySelector('[data-source-reference]'); if (input) input.focus(); }, 0);
  }
  function cancelApprove() {
    const id = approving && approving.id;
    setApproving(null);
    setSourceNotice('');
    if (id) focusSource(id);
  }

  function toggleSource(id) {
    const current = formRef.current.sources;
    patch({ sources: current.includes(id) ? current.filter((value) => value !== id) : current.concat(id) });
  }
  const problems = preview && !preview.ok ? preview.problems : [];
  const marked = problems.some((problem) => problem.line > 0);
  const readOnly = !!fatal || locked;
  const mine = edRef.current;
  const side = (info) => (info.number === 0 ? 'Guion de BSC' : 'Versión ' + info.number);

  return (
    <section className="bsc-asst bsc-asst--scripts" data-view="assistant-scripts" aria-labelledby="bsc-scripts-title" ref={root}>
      <h2 id="bsc-scripts-title" className="bsc-app__title">Guiones por etapa de venta</h2>
      <p className="bsc-asst__hint">Cada guion orienta cómo redacta el asistente una etapa de la conversación. Se escribe en Markdown: un título, encabezados y viñetas. Nunca decide precios, stock, plazos ni permisos: eso sale de la tienda y del servidor, y un guion con cifras, importes, enlaces o una orden para saltarse reglas no se publica. Solo orientan las fuentes aprobadas; sin material aprobado se usa el guion de BSC.</p>
      <p className="bsc-app__status" role="status" aria-live="polite" data-scripts-status>{fatal ? '' : status}</p>
      {fatal ? <FatalState kind={fatal} config={config} forbidden="Tu permiso para configurar los guiones fue retirado." /> : null}
      {notice && notice.page && !fatal ? (
        <Notice data-scripts-notice actions={notice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-scripts-retry onClick={() => { const retry = notice.retry; setNotice(null); retry(); }}>Reintentar</button> : null}>
          <p>{notice.text}</p>
        </Notice>
      ) : null}
      {!fatal && phase === 'loading' ? <Loading text="Cargando los guiones…" /> : null}
      {!fatal && phase === 'error' ? <ApiState error={loadError} config={config} subject="los guiones" onRetry={() => { setPhase('loading'); load(); }} /> : null}
      {!fatal && phase === 'ready' ? (
        <>
          <ul className="bsc-asst__list" data-scripts aria-label="Guiones por etapa">
            {items.map((item) => (
              <li className="bsc-asst__item" data-script={item.id} key={item.id}>
                <div className="bsc-asst__head">
                  <h3>{item.label}</h3>
                  <span className="bsc-asst__badge" data-kind={item.live ? 'published' : (item.draft ? 'draft' : 'none')}>{scriptBadge(item)}</span>
                </div>
                <p className="bsc-asst__meta">{'Proceso: ' + item.process + '. Los hechos salen de ' + ((item.tools || []).map((tool) => TOOL_NAMES[tool] || tool).join(', ') || 'plantillas del servidor') + '.'}</p>
                {item.live && item.live.attribution ? <p className="bsc-asst__meta" data-attribution>{item.live.attribution}</p> : null}
                {item.fallback ? <p className="bsc-asst__warn" data-fallback>{'Se está usando el guion de BSC: ' + (item.fallback === 'source_revoked' ? 'se retiró la aprobación de una fuente que citaba el guion y quedó sin publicar. Su texto sigue como borrador: vuelve a aprobar la fuente o quítala del guion, y publícalo de nuevo.' : (item.fallback === 'source_unapproved' ? 'una fuente del guion publicado ya no está aprobada.' : 'el guion publicado ya no pasa la revisión.'))}</p> : null}
                <div className="bsc-asst__actions">
                  <button type="button" className="bsc-app__button" data-script-edit aria-label={'Editar guion de «' + item.label + '»'} aria-disabled={busy ? 'true' : undefined} onClick={() => openEditor(item)}>Editar</button>
                </div>
              </li>
            ))}
          </ul>
          <section aria-labelledby="bsc-sources-title" data-sources>
            <h3 id="bsc-sources-title">Fuentes</h3>
            {sourceNotice ? <p className="bsc-asst__warn" role="alert" data-source-notice>{sourceNotice}</p> : null}
            <ul className="bsc-asst__list">
              {sources.map((source) => (
                <li className="bsc-asst__item" data-source={source.id} key={source.id}>
                  <div className="bsc-asst__head">
                    <h4>{source.label}</h4>
                    <span className="bsc-asst__badge" data-kind={source.approved ? 'published' : 'none'}>{source.approved ? (source.kind === 'internal' ? 'Siempre aprobada' : 'Aprobada · ' + (source.reference || '')) : 'Sin aprobar: no alimenta al asistente'}</span>
                  </div>
                  {source.url ? <p className="bsc-asst__meta">{source.url}</p> : null}
                  {source.approved && source.kind === 'external' ? <p className="bsc-asst__meta" data-source-approval>{'Aprobada por la persona n.º ' + source.approved_by + (source.approved_at ? ' el ' + new Date(source.approved_at * 1000).toISOString().slice(0, 10) : '') + '.'}</p> : null}
                  {source.kind === 'external' && !(approving && approving.id === source.id) ? (
                    <div className="bsc-asst__actions">
                      {source.approved
                        ? <button type="button" className="bsc-app__button" data-source-action="revoke" aria-label={'Retirar la aprobación de «' + source.label + '»'} disabled={busy || readOnly} onClick={() => revokeSource(source)}>Retirar aprobación</button>
                        : <button type="button" className="bsc-app__button" data-source-action="approve" aria-label={'Aprobar «' + source.label + '»'} disabled={busy || readOnly} onClick={() => startApprove(source)}>Aprobar…</button>}
                    </div>
                  ) : null}
                  {approving && approving.id === source.id ? (
                    <form className="bsc-asst__field" data-source-form noValidate onSubmit={(e) => { e.preventDefault(); changeSource(source.id, 'approve', { reference: approving.reference.trim() }); }} onKeyDown={(e) => { if (e.key === 'Escape') { e.stopPropagation(); cancelApprove(); } }}>
                      <label htmlFor="bsc-source-reference">Referencia de la autorización</label>
                      <input id="bsc-source-reference" type="text" maxLength={200} data-source-reference aria-describedby="bsc-source-reference-hint" value={approving.reference} onChange={(e) => setApproving({ ...approving, reference: e.target.value })} />
                      <small id="bsc-source-reference-hint">Dónde consta que BSC puede usar este material (de 3 a 200 caracteres). Queda registrada con tu nombre y la fecha, y los guiones podrán citar la fuente.</small>
                      <div className="bsc-asst__actions">
                        <button type="button" className="bsc-app__button" data-source-cancel onClick={cancelApprove}>Cancelar</button>
                        <button type="submit" className="bsc-app__button bsc-app__button--solid" data-source-confirm disabled={busy || approving.reference.trim().length < 3}>Aprobar fuente</button>
                      </div>
                    </form>
                  ) : null}
                </li>
              ))}
            </ul>
          </section>
        </>
      ) : null}

      <Modal open={open} onCancel={cancelEditor} labelledBy="bsc-script-editor-title" className="bsc-asst__editor" focus="[data-script-text]">
        <form data-script-form noValidate onSubmit={(e) => e.preventDefault()}>
          <h2 id="bsc-script-editor-title">{mine ? 'Guion: ' + stageName(mine.stage) : 'Guion'}</h2>
          <p className="bsc-asst__meta" data-script-meta>
            {detail ? [detail.draft ? 'Borrador versión ' + detail.draft.version + '.' : 'Todavía no hay borrador.', detail.live ? 'Publicado: versión ' + detail.live.number + '.' : 'Se usa el guion de BSC.'].join(' ') : ''}
          </p>
          <div className="bsc-asst__field">
            <label htmlFor="bsc-script-text">Guion en Markdown</label>
            <textarea id="bsc-script-text" rows={14} data-script-text readOnly={readOnly} spellCheck="false" aria-describedby={'bsc-script-hint' + (problems.length ? ' bsc-script-problems' : '')} aria-invalid={marked || problems.length ? 'true' : undefined} value={form.text} onChange={(e) => patch({ text: e.target.value })} />
            <small id="bsc-script-hint">{'Un título con #, encabezados con ## y viñetas con -. Sin cifras, enlaces ni código. ' + points(form.text) + ' caracteres.'}</small>
          </div>
          <fieldset className="bsc-asst__group" data-script-sources>
            <legend>Fuentes que cita este guion</legend>
            <small id="bsc-script-sources-hint">Solo las fuentes aprobadas alimentan al asistente. El criterio de BSC siempre cuenta.</small>
            {sources.map((source) => (
              <label className="bsc-asst__check-line" key={source.id}>
                <input type="checkbox" value={source.id} data-script-source={source.id} aria-describedby="bsc-script-sources-hint" disabled={readOnly || source.id === 'bsc'} checked={form.sources.includes(source.id)} onChange={() => toggleSource(source.id)} />
                {' '}<span>{source.label + (source.approved ? '' : ' (sin aprobar)')}</span>
              </label>
            ))}
          </fieldset>
          {detail && (detail.versions || []).length ? (
            <details className="bsc-asst__live" data-script-versions>
              <summary>{'Versiones publicadas (' + detail.versions.length + ')'}</summary>
              <ul className="bsc-asst__list">
                {detail.versions.map((version) => (
                  <li className="bsc-asst__item" data-version={version.number} key={version.number}>
                    <p>{'Versión ' + version.number + (version.kind === 'revert' ? ' · recuperó la ' + version.from : '') + (detail.live && detail.live.number === version.number ? ' · vigente' : '') + ' · ' + when(version.published_at)}</p>
                    <p className="bsc-asst__meta">{'Fuentes: ' + version.sources.join(', ') + ' · huella ' + version.hash}</p>
                    <div className="bsc-asst__actions">
                      <button type="button" className="bsc-app__button" data-version-compare disabled={busy} aria-label={'Comparar la versión ' + version.number + ' con la vigente'} onClick={() => compareWith(version.number)}>Comparar</button>
                      {detail.live && detail.live.number === version.number ? null : <button type="button" className="bsc-app__button" data-version-revert disabled={busy || readOnly} aria-label={'Volver a la versión ' + version.number} onClick={() => revert(version.number)}>Volver a esta</button>}
                    </div>
                  </li>
                ))}
              </ul>
            </details>
          ) : null}
          {compare ? (
            <section className="bsc-asst__preview-box" data-script-compare aria-labelledby="bsc-script-compare-title">
              <h3 id="bsc-script-compare-title">{'Comparación: ' + side(compare.from) + ' → ' + side(compare.to)}</h3>
              <div role="status" aria-live="polite">
                <p className="bsc-asst__meta">{'Huellas ' + compare.from.hash + ' y ' + compare.to.hash + '.'}</p>
                {compare.removed.length ? <><h4>Sale</h4><ul>{compare.removed.map((line, index) => <li key={index} data-removed>{line}</li>)}</ul></> : null}
                {compare.added.length ? <><h4>Entra</h4><ul>{compare.added.map((line, index) => <li key={index} data-added>{line}</li>)}</ul></> : null}
                {!compare.removed.length && !compare.added.length ? <p>El texto es el mismo.</p> : null}
                {compare.sources_added.length || compare.sources_removed.length ? <p>{'Fuentes: entran ' + (compare.sources_added.join(', ') || 'ninguna') + '; salen ' + (compare.sources_removed.join(', ') || 'ninguna') + '.'}</p> : null}
              </div>
            </section>
          ) : null}
          {notice && !notice.page ? (
            <Notice
              data-script-notice
              actions={(
                <>
                  <button type="button" className="bsc-app__button" data-script-discard disabled={busy} onClick={() => { closeEditor(); load(); }}>Descartar mi cambio</button>
                  {notice.retry ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-script-retry disabled={busy} onClick={() => { const retry = notice.retry; setNotice(null); retry(); }}>{notice.retryLabel || 'Reintentar'}</button> : null}
                </>
              )}
            >
              <p>{notice.text}</p>
            </Notice>
          ) : null}
          {preview ? (
            <section className="bsc-asst__preview-box" data-script-preview aria-labelledby="bsc-script-preview-title">
              <h3 id="bsc-script-preview-title">Vista previa</h3>
              <div role="status" aria-live="polite">
                {preview.ok ? (
                  <>
                    <div className="bsc-asst__zone">
                      <h4>Lo que recibe el asistente</h4>
                      <p className="bsc-asst__block" data-script-block>{preview.block}</p>
                      <p className="bsc-asst__meta">{points(preview.block || '') + ' de ' + preview.limit + ' caracteres. Sin encabezados ni atribución.'}</p>
                    </div>
                    <div className="bsc-asst__zone">
                      <h4>De dónde salen los hechos</h4>
                      <p className="bsc-asst__meta">{'Precio, stock y envío salen de ' + ((preview.facts_from || []).map((tool) => TOOL_NAMES[tool] || tool).join(', ') || 'plantillas del servidor') + '. El guion no puede cambiarlos.'}</p>
                    </div>
                    <div className="bsc-asst__zone">
                      <h4>Fuentes y procedencia</h4>
                      <p>{(preview.sources || []).join(', ')}</p>
                      <p className="bsc-asst__meta" data-script-attribution>{preview.attribution ? preview.attribution + '. Se muestra aquí y en la bandeja; no viaja al asistente.' : 'Sin atribución: solo cita el criterio de BSC.'}</p>
                    </div>
                  </>
                ) : (
                  <>
                    <p className="bsc-asst__found">No se puede publicar todavía. Corrige lo siguiente y vuelve a probar:</p>
                    <ul className="bsc-asst__problems" id="bsc-script-problems">{problems.map((problem, index) => <li key={index}>{scriptProblem(problem)}</li>)}</ul>
                  </>
                )}
              </div>
            </section>
          ) : null}
          <div className="bsc-asst__actions">
            <button type="button" className="bsc-app__button" data-script-cancel onClick={cancelEditor}>Cancelar</button>
            <button type="button" className="bsc-app__button" data-script-action="preview" disabled={busy || readOnly} onClick={previewOnly}>Vista previa</button>
            <button type="button" className="bsc-app__button" data-script-action="draft" disabled={busy || readOnly} onClick={saveDraft}>Guardar borrador</button>
            <button type="button" className="bsc-app__button bsc-app__button--solid" data-script-action="publish" disabled={busy || readOnly} onClick={() => publish(false)}>Publicar</button>
          </div>
        </form>
      </Modal>

      <Modal open={confirm !== null} onCancel={() => reply(false)} labelledBy="bsc-script-confirm-title" className="bsc-asst__confirm" focus="[data-script-confirm-cancel]">
        <h2 id="bsc-script-confirm-title">{confirm ? confirm.title : ''}</h2>
        <p>{confirm ? confirm.text : ''}</p>
        <div className="bsc-asst__actions">
          <button type="button" className="bsc-app__button" data-script-confirm-cancel onClick={() => reply(false)}>Cancelar</button>
          <button type="button" className="bsc-app__button bsc-app__button--solid" data-script-confirm-ok onClick={() => reply(true)}>Confirmar</button>
        </div>
      </Modal>
    </section>
  );
}

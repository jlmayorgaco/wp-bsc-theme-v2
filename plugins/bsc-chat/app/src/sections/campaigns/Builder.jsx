// Campañas · Constructor (ADM16), en `#/campanas/nueva`. Cuatro pasos: cuándo, a quién, qué mensaje y qué límites.
// Rutas REST de MKT01 (`bsc-chat/v1/campaigns`): crear el borrador, armar la audiencia y programar. Con la audiencia armada se
// puede pedir la vista previa (exclusiones, control, costo y bloqueo) y dejar el texto en el depósito local de pruebas (CNX02).
// Lo que el servidor aún no expone (vista previa con una clienta real y oferta de MKT12) se dice como «no disponible»: la
// pantalla no inventa rutas ni cifras. Todo texto del servidor entra como texto de React.
// Cada escritura lleva versión (si aplica) y una clave de idempotencia que se repite al reintentar; un 4xx la libera.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, Modal, createAttempts, fatalKind, when } from '../assistant/common.jsx';
import { Recovered, StepProgress } from '../assistant/steps.jsx';
import { clearStepDraft, readStepDraft, writeStepDraft } from '../assistant/stepDrafts.js';

const BAJA = 'Responde BAJA si no quieres recibir más mensajes.';
const RECIPES = [
  { id: 'repurchase', label: 'Recompra', hint: 'A quienes compraron un producto hace un tiempo.', kind: 'bought_product', days: 60, name: 'Recompra',
    body: 'Hola, ya pasó un tiempo desde tu última compra. ¿Te enviamos tu producto de nuevo? ' + BAJA },
  { id: 'lapsed', label: 'Reactivación', hint: 'A quienes no compran desde hace meses.', kind: 'lapsed', days: 90, name: 'Reactivación',
    body: 'Hola, te extrañamos en Bubble Skin Care. Mira lo nuevo que tenemos para ti. ' + BAJA },
  { id: 'points', label: 'Puntos por vencer', hint: 'A quienes tienen puntos que vencen pronto.', kind: 'points_expiring', days: 30, name: 'Puntos por vencer',
    body: 'Hola, tienes puntos que vencen pronto. Úsalos en tu próxima compra. ' + BAJA },
  { id: 'asked', label: 'Te lo guardamos', hint: 'A quienes preguntaron por un producto y no compraron.', kind: 'asked_not_bought', days: 14, name: 'Te lo guardamos',
    body: 'Hola, el producto por el que preguntaste sigue disponible. ¿Te ayudamos a pedirlo? ' + BAJA },
  { id: 'category', label: 'Novedades de tu categoría', hint: 'A quienes compraron en una categoría.', kind: 'bought_category', days: 120, name: 'Novedades',
    body: 'Hola, llegaron novedades de la categoría que más te gusta. ' + BAJA },
  { id: 'blank', label: 'Desde cero', hint: 'Tú eliges segmento y mensaje.', kind: 'lapsed', days: 90, name: '', body: '' },
];
const KINDS = {
  bought_product: 'Compraron un producto',
  bought_category: 'Compraron en una categoría',
  lapsed: 'Hace tiempo que no compran',
  points_expiring: 'Tienen puntos por vencer',
  asked_not_bought: 'Preguntaron y no compraron',
};
const STEPS = ['Cuándo', 'A quién', 'Qué mensaje', 'Límites y revisión'];
const STATES = { draft: 'Borrador', ready: 'Lista para programar', scheduled: 'Programada', paused: 'En pausa', completed: 'Terminada', cancelled: 'Cancelada', archived: 'Archivada' };
export const SKIPS = { permission_missing: 'sin autorización vigente', purchased: 'compraron después', replied: 'contestaron después', control_group: 'en el grupo de control', agenda_rejected: 'rechazadas por la agenda' };
/** Motivos por los que el servidor no deja programar. */
const GATES = {
  budget_missing: 'Falta configurar el presupuesto y el costo por mensaje.',
  limit_missing: 'Falta configurar el máximo de personas.',
  limit_exceeded: 'La audiencia supera el máximo de personas.',
  budget_exceeded: 'El costo estimado supera el presupuesto.',
  template_missing: 'No hay una plantilla aprobada para esta campaña.',
  template_not_approved: 'La plantilla de esta campaña no está aprobada.',
  template_changed: 'El texto no coincide con la plantilla aprobada.',
  control_invalid: 'La proporción del grupo de control no es válida.',
  approval_unavailable: 'No se pudo comprobar la aprobación.',
};
const COP = new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 });
const DAY = 86400000;
// UX09: lo escrito se guarda en esta pestaña (sessionStorage, por persona) y la purga de la sesión lo borra.
const DRAFT = 'campaign:new';
const BLANK = { recipe: '', name: '', date: '', time: '10:00', kind: 'lapsed', days: '90', productId: '', categoryId: '', body: '' };

/** Un borrador guardado solo se acepta con todos los campos de texto y un paso entre 0 y 3. */
function restoreDraft(userId, signature) {
  const saved = readStepDraft(userId, DRAFT);
  if (!saved || saved.season !== signature || !saved.form || typeof saved.form !== 'object') return null;
  const form = {};
  for (const key of Object.keys(BLANK)) {
    if (typeof saved.form[key] !== 'string') return null;
    form[key] = saved.form[key];
  }
  if (form.kind !== '' && !Object.prototype.hasOwnProperty.call(KINDS, form.kind)) return null;
  const step = Number.isInteger(saved.step) && saved.step >= 0 && saved.step <= 3 ? saved.step : 0;
  return { form, step };
}

const count = (value) => (Number.isInteger(value) && value >= 0 ? value : 0);
const people = (size) => (size === 1 ? '1 persona' : size + ' personas');
const pad = (n) => String(n).padStart(2, '0');

/** Un instante como AAAA-MM-DD en Bogotá (por defecto, hoy). */
export function bogotaYmd(ms = Date.now()) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(ms));
}

const bogotaToday = () => bogotaYmd();

/** Receta de temporada que pide la URL (`#/campanas/nueva?temporada=clave&fecha=AAAA-MM-DD`), buscada en el calendario de arranque. */
export function seasonFromHash(config, hash = window.location.hash) {
  const query = String(hash || '').split('?')[1] || '';
  const params = new URLSearchParams(query);
  const key = params.get('temporada');
  const day = params.get('fecha');
  const dates = config && config.calendar && Array.isArray(config.calendar.dates) ? config.calendar.dates : [];
  return dates.find((item) => item.key === key && item.date === day) || null;
}

function seasonForm(season) {
  const segment = season.segment || {};
  const kind = Object.prototype.hasOwnProperty.call(KINDS, segment.kind) ? segment.kind : 'lapsed';
  const tomorrow = bogotaYmd(Date.now() + DAY);
  return {
    recipe: '',
    name: season.name + ' ' + season.year,
    date: season.send_day > tomorrow ? season.send_day : tomorrow,
    time: '09:00',
    kind,
    days: String(Number.isInteger(segment.days) ? segment.days : 90),
    productId: segment.product_id ? String(segment.product_id) : '',
    categoryId: segment.category_id ? String(segment.category_id) : '',
    body: season.body,
  };
}

/** Fecha y hora escritas en hora de Bogotá (sin horario de verano: UTC−5) a ISO con zona. Vacío si no son válidas. */
export function sendAt(date, time) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date) || !/^\d{2}:\d{2}$/.test(time)) return '';
  const iso = date + 'T' + time + ':00-05:00';
  return Number.isNaN(Date.parse(iso)) ? '' : iso;
}

/** Errores por campo de un paso. Vacío si el paso está completo. */
export function validate(step, form, now = Date.now()) {
  const errors = {};
  if (step === 0) {
    if (!form.name.trim()) errors.name = 'Escribe un nombre para la campaña.';
    else if (Array.from(form.name.trim()).length > 80) errors.name = 'El nombre admite hasta 80 caracteres.';
    const at = Date.parse(sendAt(form.date, form.time));
    if (Number.isNaN(at)) errors.date = 'Elige la fecha y la hora de salida.';
    else if (at <= now) errors.date = 'La salida no puede estar en el pasado.';
    else if (at > now + 90 * DAY) errors.date = 'La salida no puede ser a más de 90 días.';
  }
  if (step === 1) {
    const days = Number(form.days);
    if (!Number.isInteger(days) || days < 1 || days > 730) errors.days = 'Los días van de 1 a 730.';
    if (form.kind === 'bought_product' && !(Number.isInteger(Number(form.productId)) && Number(form.productId) >= 1)) errors.productId = 'Escribe el número del producto.';
    if (form.kind === 'bought_category' && !(Number.isInteger(Number(form.categoryId)) && Number(form.categoryId) >= 1)) errors.categoryId = 'Escribe el número de la categoría.';
  }
  if (step === 2) {
    const body = form.body.trim();
    if (!body) errors.body = 'Escribe el mensaje.';
    else if (Array.from(body).length > 1000) errors.body = 'El mensaje admite hasta 1000 caracteres.';
    else if (!/\bBAJA\b/i.test(body)) errors.body = 'El mensaje debe incluir cómo darse de baja con la palabra BAJA.';
    else if (body.includes('[[') || body.includes('{{')) errors.body = 'Reemplaza los marcadores entre corchetes o llaves: llegarían tal cual a la persona.';
  }
  return errors;
}

function payload(form) {
  const body = { name: form.name.trim(), kind: form.kind, days: Number(form.days), body: form.body.trim(), send_at: sendAt(form.date, form.time) };
  if (form.kind === 'bought_product') body.product_id = Number(form.productId);
  if (form.kind === 'bought_category') body.category_id = Number(form.categoryId);
  return body;
}

function skippedText(skipped) {
  const parts = Object.entries(skipped || {}).filter(([, value]) => count(value) > 0).map(([reason, value]) => value + ' ' + (SKIPS[reason] || 'por otro motivo'));
  return parts.length ? ' Quedaron fuera: ' + parts.join(', ') + '.' : '';
}

function Field({ id, label, error, hint, children }) {
  return (
    <div className="bsc-cmp__field" data-field={id}>
      <label htmlFor={id}>{label}</label>
      {children}
      {hint ? <small id={id + '-hint'}>{hint}</small> : null}
      {error ? <p className="bsc-cmp__invalid" id={id + '-error'} role="alert" data-error-for={id}>{error}</p> : null}
    </div>
  );
}

const describe = (id, error, hint) => [error ? id + '-error' : '', hint ? id + '-hint' : ''].filter(Boolean).join(' ') || undefined;

/**
 * Vista previa y prueba local de una campaña (CNX02). La vista previa solo lee; la prueba deja el texto en el depósito local
 * del servidor y no contacta a nadie. `onDenied(error)` devuelve verdadero si la sesión o el permiso ya no valen.
 */
export function CampaignPreview({ client, campaign, onDenied }) {
  const [preview, setPreview] = useState(null);
  const [tested, setTested] = useState(false);
  const [problem, setProblem] = useState('');
  const [busy, setBusy] = useState(false);
  const attempts = useRef(createAttempts());
  const working = useRef(false);
  const alive = useRef(true);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);

  useEffect(() => {
    setPreview(null);
    setTested(false);
    setProblem('');
  }, [campaign.id, campaign.version]);

  async function run(task, message) {
    if (working.current) return;
    working.current = true;
    setBusy(true);
    setProblem('');
    try {
      await task();
    } catch (error) {
      if (alive.current && !(onDenied && onDenied(error))) setProblem(message);
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  const path = 'campaigns/' + encodeURIComponent(campaign.id);
  const load = () => run(async () => {
    const result = await client.get(path + '/preview');
    if (!result || !Number.isInteger(result.recipients)) throw new Error('Respuesta no válida.');
    if (alive.current) setPreview(result);
  }, 'No se pudo calcular la vista previa. Puedes reintentar.');

  const test = () => run(async () => {
    const signature = 'test:' + campaign.id + ':' + campaign.version;
    let result;
    try {
      result = await client.post(path + '/test', { version: campaign.version }, { key: attempts.current.keyFor(signature) });
    } catch (error) {
      if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
      throw error;
    }
    attempts.current.release(signature);
    if (alive.current) setTested(Boolean(result) && result.destination === 'local_sink');
  }, 'No se pudo guardar la prueba. Puedes reintentar.');

  const excluded = preview ? Object.entries(preview.excluded || {}).filter(([, value]) => count(value) > 0) : [];
  const money = (value) => (Number.isInteger(value) ? COP.format(value) : 'Sin configurar');

  return (
    <div className="bsc-cmp__preview" data-campaign-preview="">
      <div className="bsc-aut__actions">
        {campaign.state === 'ready'
          ? <button type="button" className="bsc-app__button" data-preview-load="" disabled={busy} onClick={load}>Ver destinatarios y costo</button>
          : null}
        {campaign.state !== 'archived'
          ? <button type="button" className="bsc-app__button" data-test-send="" disabled={busy} onClick={test}>Probar mensaje sin enviar</button>
          : null}
      </div>
      {problem ? <p className="bsc-aut__error" role="alert" data-preview-error="">{problem}</p> : null}
      {tested ? <p role="status" data-test-result="">Prueba guardada en el depósito local. No se envió nada a nadie.</p> : null}
      {preview ? (
        <div data-preview-result="">
          <dl className="bsc-cmp__facts">
            <div><dt>Audiencia</dt><dd data-preview-audience="">{people(count(preview.audience))}</dd></div>
            <div><dt>Quedan fuera</dt><dd data-preview-excluded="">{excluded.length ? excluded.map(([reason, value]) => value + ' ' + (SKIPS[reason] || 'por otro motivo')).join(', ') : 'Nadie'}</dd></div>
            <div><dt>Grupo de control</dt><dd data-preview-control="">{people(count(preview.control))}</dd></div>
            <div><dt>Recibirían</dt><dd data-preview-recipients="">{people(count(preview.recipients))}</dd></div>
            <div><dt>Costo estimado</dt><dd data-preview-cost="">{money(preview.estimated_cost)}</dd></div>
            <div><dt>Presupuesto</dt><dd>{money(preview.budget)}</dd></div>
            <div><dt>Máximo de personas</dt><dd>{Number.isInteger(preview.max_recipients) ? preview.max_recipients : 'Sin configurar'}</dd></div>
          </dl>
          {preview.blocked ? <p className="bsc-aut__error" role="alert" data-preview-blocked={preview.blocked}>No se puede programar. {GATES[preview.blocked] || 'El servidor lo bloquea.'}</p> : null}
        </div>
      ) : null}
    </div>
  );
}

export function Builder({ config, client, focus }) {
  const [season] = useState(() => seasonFromHash(config));
  const signature = season ? season.key + ':' + season.date : '';
  const [restored] = useState(() => restoreDraft(config.userId, signature));
  const fresh = useRef(null);
  if (fresh.current === null) fresh.current = season ? seasonForm(season) : BLANK;
  const [form, setForm] = useState(() => (restored ? restored.form : fresh.current));
  const [step, setStep] = useState(restored ? restored.step : 0);
  const [recovered, setRecovered] = useState(Boolean(restored));
  const [errors, setErrors] = useState({});
  const [campaign, setCampaign] = useState(null);
  const [audience, setAudience] = useState(null);
  const [outcome, setOutcome] = useState('');
  const [note, setNote] = useState('');
  const [failure, setFailure] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [fatal, setFatal] = useState(null);

  const attempts = useRef(createAttempts());
  const alive = useRef(true);
  const working = useRef(false);
  const blocked = useRef(null);
  const again = useRef(null);
  const root = useRef(null);
  const moved = useRef(false);

  useEffect(() => {
    alive.current = true;
    if (focus) {
      const title = root.current ? root.current.querySelector('h1') : null;
      if (title) title.focus();
    }
    return () => { alive.current = false; };
  }, []);

  // Al cambiar de paso o al crear el borrador, el foco va al título de lo nuevo (no al h1, que ya se leyó).
  useEffect(() => {
    if (!moved.current) { moved.current = true; return; }
    const target = root.current ? root.current.querySelector('[data-focus]') : null;
    if (target) target.focus();
  }, [step, campaign === null]);

  // Cada cambio de texto o de paso queda en el borrador; si todo vuelve al inicio, el borrador se quita.
  useEffect(() => {
    if (campaign || fatal || blocked.current) return;
    if (step === 0 && JSON.stringify(form) === JSON.stringify(fresh.current)) clearStepDraft(config.userId, DRAFT);
    else writeStepDraft(config.userId, DRAFT, { season: signature, step, form });
  }, [form, step, campaign, fatal]);

  const set = (patch) => setForm((previous) => ({ ...previous, ...patch }));

  function discard() {
    clearStepDraft(config.userId, DRAFT);
    setForm(fresh.current);
    setStep(0);
    setErrors({});
    setFailure('');
    setRecovered(false);
  }

  function pickRecipe(recipe) {
    set({ recipe: recipe.id, kind: recipe.kind, days: String(recipe.days), name: form.name || recipe.name, body: recipe.body, productId: '', categoryId: '' });
    setErrors({});
  }

  function next() {
    const found = validate(step, form);
    setErrors(found);
    if (Object.keys(found).length) {
      const first = Object.keys(found)[0];
      const field = root.current ? root.current.querySelector('#bsc-cmp-' + first) : null;
      if (field) field.focus();
      return;
    }
    setStep(step + 1);
  }

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    blocked.current = kind;
    // Sin permiso la persona ya no puede conservar lo escrito (SEC04); con la sesión vencida sí, para recuperarlo al volver.
    if (kind === 'forbidden') clearStepDraft(config.userId, DRAFT);
    setFatal(kind);
    return true;
  }

  async function refresh(id) {
    try {
      const current = await client.get('campaigns/' + encodeURIComponent(id));
      if (alive.current && !blocked.current) setCampaign(current);
      return current;
    } catch (error) {
      if (alive.current) deny(error);
      return null;
    }
  }

  /** Escritura común: clave por intento, bloqueo contra doble clic y mensajes por código. */
  async function write(kind, run) {
    if (working.current || blocked.current) return;
    working.current = true;
    setBusy(true);
    setFailure('');
    const signature = kind + ':' + JSON.stringify(run.body) + ':' + (campaign ? campaign.id + ':' + campaign.version : '');
    try {
      const result = await run.send({ key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      if (alive.current) run.done(result);
    } catch (error) {
      if (!alive.current || deny(error)) return;
      setConfirming(false);
      if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
      again.current = () => write(kind, run);
      if (error.status === 400) {
        setFailure(run.invalid || 'El servidor no aceptó los datos. Revísalos.');
        again.current = null;
      } else if (error.status === 409 && campaign) {
        const current = await refresh(campaign.id);
        // Programar sin cambio de versión es una compuerta del servidor, no otra persona editando.
        const gated = kind === 'schedule' && Boolean(current) && current.version === campaign.version;
        const changed = current ? 'La campaña cambió mientras la preparabas. Se recuperó el estado actual (' + (STATES[current.state] || 'desconocido') + '); revisa y sigue.' : '';
        setNote(gated ? 'El servidor no dejó programar: falta el presupuesto, el máximo de personas o la plantilla aprobada, o la salida venció. Revisa «Ver destinatarios y costo».' : changed);
        if (!current) setFailure('No se pudo recuperar el estado de la campaña. Puedes reintentar.');
        again.current = null;
      } else if (error.status === 404) {
        setFailure(campaign ? 'La campaña ya no existe en este equipo.' : 'El servidor todavía no ofrece las campañas (ruta no disponible). Puedes reintentar.');
        if (campaign) again.current = null;
      } else if (error.status === 503 && kind !== 'create') {
        setFailure('Una fuente de compras o puntos no respondió; no se hizo ningún cambio. Puedes reintentar.');
      } else {
        setFailure('No se pudo completar la acción. Puedes reintentar.');
      }
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  /** Antes de crear se revisan los tres pasos de texto: un borrador recuperado puede traer una fecha ya vencida. */
  function createChecked() {
    for (let index = 0; index < 3; index += 1) {
      const found = validate(index, form);
      if (Object.keys(found).length) {
        setStep(index);
        setErrors(found);
        const first = Object.keys(found)[0];
        window.setTimeout(() => {
          const field = root.current ? root.current.querySelector('#bsc-cmp-' + first) : null;
          if (field) field.focus();
        }, 0);
        return;
      }
    }
    create();
  }

  const create = () => write('create', {
    body: payload(form),
    invalid: 'El servidor rechazó la campaña: revisa nombre, hora, segmento y que el texto incluya BAJA.',
    send: (options) => client.post('campaigns', payload(form), options),
    done: (created) => {
      clearStepDraft(config.userId, DRAFT);
      setRecovered(false);
      setCampaign(created);
      setNote('Borrador creado. Falta armar la audiencia y programar.');
    },
  });

  const build = () => write('audience', {
    body: { version: campaign.version },
    send: (options) => client.post('campaigns/' + encodeURIComponent(campaign.id) + '/audience', { version: campaign.version }, options),
    done: (result) => {
      setCampaign(result.campaign);
      setAudience({ size: count(result.size), truncated: Boolean(result.truncated) });
      setNote(count(result.size) === 0
        ? 'La audiencia quedó en cero: nadie con autorización vigente cumple el segmento. No se puede programar.'
        : 'Audiencia armada: ' + people(count(result.size)) + (result.truncated ? ' (se guardaron las primeras 2000).' : '.'));
    },
  });

  const schedule = () => write('schedule', {
    body: { version: campaign.version },
    send: (options) => client.post('campaigns/' + encodeURIComponent(campaign.id) + '/schedule', { version: campaign.version }, options),
    done: (result) => {
      setConfirming(false);
      setCampaign(result.campaign);
      setOutcome((result.status === 'exists' ? 'La campaña ya estaba programada.' : 'Campaña programada: ' + people(count(result.scheduled)) + '.') + skippedText(result.skipped));
      setNote('');
    },
  });

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-cmp" data-view="campaigns" data-builder-view="">
        <FatalState kind={fatal} heading="Nueva campaña" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  const size = campaign ? count(campaign.audience_size) : 0;
  const built = campaign && campaign.built_at;
  const recipe = RECIPES.find((item) => item.id === form.recipe);
  const err = errors;

  return (
    <div className="bsc-app__view bsc-aut bsc-cmp bsc-bld" data-view="campaigns" data-builder-view="" ref={root}>
      <div className="bsc-aut__heading">
        <Heading>Nueva campaña</Heading>
        <a className="bsc-app__button" href="#/campanas" data-back="">Volver a Campañas</a>
      </div>

      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{failure ? '' : (outcome || note)}</p>
      {failure ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{failure}</p>
          {again.current ? <button type="button" className="bsc-app__button" data-retry="" disabled={busy} onClick={() => { if (again.current) again.current(); }}>Reintentar</button> : null}
        </div>
      ) : null}

      {campaign ? (
        <section className="bsc-bld__panel" data-created="" aria-labelledby="bsc-bld-created">
          <h2 id="bsc-bld-created" tabIndex="-1" data-focus="">{campaign.name}</h2>
          <ol className="bsc-bld__progress" aria-label="Avance de la campaña">
            <li data-done="true">Borrador creado</li>
            <li data-done={built ? 'true' : 'false'}>Audiencia armada{built ? ': ' + people(size) : ''}</li>
            <li data-done={campaign.state === 'scheduled' ? 'true' : 'false'}>Programada</li>
          </ol>
          <dl className="bsc-cmp__facts">
            <div><dt>Estado</dt><dd data-state-text="">{STATES[campaign.state] || 'Desconocido'}</dd></div>
            <div><dt>Salida</dt><dd>{when(campaign.send_at, 'Sin fecha')}</dd></div>
            <div><dt>Canal</dt><dd>WhatsApp</dd></div>
          </dl>
          {audience && audience.truncated ? <p className="bsc-aut__hint">Había más de 2000 personas: se guardaron las primeras 2000.</p> : null}
          {built && size === 0 && campaign.state !== 'scheduled' ? (
            <p className="bsc-aut__error" role="alert" data-zero="">Audiencia de cero: no hay a quién escribirle con autorización vigente. Cambia el segmento y crea otra campaña.</p>
          ) : null}
          <div className="bsc-aut__actions">
            {campaign.state === 'draft' || campaign.state === 'ready'
              ? <button type="button" className="bsc-app__button" data-audience="" disabled={busy} onClick={build}>{campaign.state === 'ready' ? 'Rearmar audiencia' : 'Armar audiencia'}</button>
              : null}
            {campaign.state === 'ready'
              ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-schedule="" disabled={busy || size === 0} aria-describedby={size === 0 ? 'bsc-bld-zero-note' : undefined} onClick={() => setConfirming(true)}>Programar</button>
              : null}
            <a className="bsc-app__button" href="#/campanas" data-to-list="">Ver en Campañas</a>
          </div>
          {campaign.state === 'ready' && size === 0 ? <p className="bsc-aut__hint" id="bsc-bld-zero-note">Programar se activa cuando la audiencia tiene al menos una persona.</p> : null}
          <CampaignPreview client={client} campaign={campaign} onDenied={deny} />
        </section>
      ) : (
        <div className="bsc-bld__form" data-form="">
          {recovered ? <Recovered onDiscard={discard} disabled={busy}>Recuperamos lo que habías escrito en esta pestaña. Sigue donde lo dejaste o empieza de cero.</Recovered> : null}
          <StepProgress steps={STEPS} current={step} />
          <ol className="bsc-bld__steps" aria-label="Pasos de la campaña">
            {STEPS.map((label, index) => (
              <li key={label} aria-current={index === step ? 'step' : undefined} data-step={index + 1} data-done={index < step ? 'true' : 'false'}>
                <span aria-hidden="true">{index + 1}</span> {label}
              </li>
            ))}
          </ol>

          {step === 0 ? (
            <section aria-labelledby="bsc-bld-s1" data-panel="when">
              <h2 id="bsc-bld-s1" tabIndex="-1" data-focus="">1. Cuándo</h2>
              {season ? <p className="bsc-aut__hint" data-season="">Receta de temporada: {season.name} {season.year} ({when(season.date + 'T12:00:00-05:00', season.date).replace(/, .*$/, '')}). Ya trae segmento, mensaje y una salida propuesta; ajusta lo que necesites.</p> : null}
              <fieldset className="bsc-bld__recipes">
                <legend>Empieza con una receta</legend>
                {RECIPES.map((item) => (
                  <label key={item.id} className="bsc-bld__recipe">
                    <input type="radio" name="recipe" value={item.id} checked={form.recipe === item.id} onChange={() => pickRecipe(item)} />
                    <span><strong>{item.label}</strong><small>{item.hint}</small></span>
                  </label>
                ))}
              </fieldset>
              <Field id="bsc-cmp-name" label="Nombre de la campaña" error={err.name}>
                <input id="bsc-cmp-name" data-name="" type="text" maxLength="80" value={form.name} aria-invalid={err.name ? 'true' : undefined} aria-describedby={describe('bsc-cmp-name', err.name)} onChange={(event) => set({ name: event.target.value })} />
              </Field>
              <div className="bsc-bld__row">
                <Field id="bsc-cmp-date" label="Fecha de salida" error={err.date} hint="Hora de Bogotá. Hasta 90 días; fuera de 9:00 a 19:00 la salida se aplaza.">
                  <input id="bsc-cmp-date" data-date="" type="date" min={bogotaToday()} value={form.date} aria-invalid={err.date ? 'true' : undefined} aria-describedby={describe('bsc-cmp-date', err.date, true)} onChange={(event) => set({ date: event.target.value })} />
                </Field>
                <Field id="bsc-cmp-time" label="Hora">
                  <input id="bsc-cmp-time" data-time="" type="time" min="09:00" max="19:00" value={form.time} onChange={(event) => set({ time: event.target.value })} />
                </Field>
              </div>
            </section>
          ) : null}

          {step === 1 ? (
            <section aria-labelledby="bsc-bld-s2" data-panel="who">
              <h2 id="bsc-bld-s2" tabIndex="-1" data-focus="">2. A quién</h2>
              <Field id="bsc-cmp-kind" label="Segmento">
                <select id="bsc-cmp-kind" data-kind="" value={form.kind} onChange={(event) => set({ kind: event.target.value })}>
                  {Object.entries(KINDS).map(([value, label]) => <option value={value} key={value}>{label}</option>)}
                </select>
              </Field>
              <Field id="bsc-cmp-days" label="Ventana en días" error={err.days} hint="De 1 a 730 días.">
                <input id="bsc-cmp-days" data-days="" type="number" min="1" max="730" value={form.days} aria-invalid={err.days ? 'true' : undefined} aria-describedby={describe('bsc-cmp-days', err.days, true)} onChange={(event) => set({ days: event.target.value })} />
              </Field>
              {form.kind === 'bought_product' ? (
                <Field id="bsc-cmp-productId" label="Número del producto" error={err.productId}>
                  <input id="bsc-cmp-productId" data-product="" type="number" min="1" value={form.productId} aria-invalid={err.productId ? 'true' : undefined} aria-describedby={describe('bsc-cmp-productId', err.productId)} onChange={(event) => set({ productId: event.target.value })} />
                </Field>
              ) : null}
              {form.kind === 'bought_category' ? (
                <Field id="bsc-cmp-categoryId" label="Número de la categoría" error={err.categoryId}>
                  <input id="bsc-cmp-categoryId" data-category="" type="number" min="1" value={form.categoryId} aria-invalid={err.categoryId ? 'true' : undefined} aria-describedby={describe('bsc-cmp-categoryId', err.categoryId)} onChange={(event) => set({ categoryId: event.target.value })} />
                </Field>
              ) : null}
              <fieldset className="bsc-bld__channels" data-channels="">
                <legend>Canal</legend>
                <label className="bsc-bld__channel"><input type="radio" name="channel" value="whatsapp" checked readOnly /> WhatsApp</label>
                <label className="bsc-bld__channel" data-disabled="true"><input type="radio" name="channel" value="instagram" disabled aria-describedby="bsc-bld-ig" /> Instagram</label>
                <p className="bsc-aut__hint" id="bsc-bld-ig" data-instagram="">Instagram no está disponible: solo permite escribir dentro de las 24 horas siguientes a la última respuesta de la persona, y una campaña sale fuera de esa ventana. Esta receta solo sale por WhatsApp.</p>
              </fieldset>
              <p className="bsc-aut__hint" data-audience-note="">El tamaño de la audiencia se calcula al armarla, después de crear el borrador: solo entran personas con autorización de marketing vigente.</p>
            </section>
          ) : null}

          {step === 2 ? (
            <section aria-labelledby="bsc-bld-s3" data-panel="message">
              <h2 id="bsc-bld-s3" tabIndex="-1" data-focus="">3. Qué mensaje</h2>
              <Field id="bsc-cmp-body" label="Texto del mensaje" error={err.body} hint="Debe incluir la palabra BAJA con la forma de darse de baja.">
                <textarea id="bsc-cmp-body" data-body="" rows="5" maxLength="1000" value={form.body} aria-invalid={err.body ? 'true' : undefined} aria-describedby={describe('bsc-cmp-body', err.body, true)} onChange={(event) => set({ body: event.target.value })} />
              </Field>
              <p className="bsc-aut__hint" data-count="">{Array.from(form.body).length} de 1000 caracteres</p>
              <div className="bsc-bld__preview" data-preview="">
                <h3>Vista previa</h3>
                <p className="bsc-bld__bubble">{form.body.trim() || 'Aquí verás el mensaje.'}</p>
                <small>Ejemplo con el texto tal cual. La vista previa con una clienta real todavía no está disponible.</small>
              </div>
            </section>
          ) : null}

          {step === 3 ? (
            <section aria-labelledby="bsc-bld-s4" data-panel="limits">
              <h2 id="bsc-bld-s4" tabIndex="-1" data-focus="">4. Límites y revisión</h2>
              <dl className="bsc-cmp__facts" data-review="">
                <div><dt>Campaña</dt><dd>{form.name.trim()}{recipe && recipe.label !== form.name.trim() ? ' · ' + recipe.label : ''}</dd></div>
                <div><dt>Salida</dt><dd>{when(sendAt(form.date, form.time), 'Sin fecha')}</dd></div>
                <div><dt>Segmento</dt><dd>{KINDS[form.kind]} · {form.days} días</dd></div>
                <div><dt>Canal</dt><dd>WhatsApp</dd></div>
              </dl>
              <div data-limits="">
                <h3>Condiciones de envío</h3>
                <ul className="bsc-bld__limits">
                  <li data-applies="true"><strong>Permiso</strong> Al programar se revisa el consentimiento de marketing.</li>
                  <li data-applies="true"><strong>Horario</strong> De 9:00 a 19:00, hora de Bogotá.</li>
                  <li data-applies="true"><strong>Frecuencia</strong> Una promoción por persona cada 7 días entre todos los canales.</li>
                </ul>
                <p className="bsc-aut__hint">Crear el borrador no envía mensajes. La salida comercial automática está desactivada.</p>
                <details className="bsc-bld__extras">
                  <summary>Opciones no disponibles en este paso</summary>
                  <ul className="bsc-bld__limits">
                    <li data-applies="false"><strong>Grupo de control</strong> No se puede configurar aquí.</li>
                    <li data-applies="false"><strong>Oferta</strong> El borrador no incluye un cupón.</li>
                    <li data-applies="false"><strong>Costo estimado</strong> No disponible antes de crear el borrador. Después, arma la audiencia y usa «Ver destinatarios y costo».</li>
                    <li data-applies="false"><strong>Envío de prueba y plantilla</strong> Con el borrador creado puedes usar «Probar mensaje sin enviar». Revisa la plantilla en Meta antes de programar.</li>
                  </ul>
                </details>
              </div>
            </section>
          ) : null}

          <div className="bsc-aut__actions bsc-bld__nav">
            {step > 0 ? <button type="button" className="bsc-app__button" data-prev="" disabled={busy} onClick={() => { setErrors({}); setFailure(''); setStep(step - 1); }}>Anterior</button> : null}
            {step < 3 ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-next="" onClick={next}>Siguiente</button> : null}
            {step === 3 ? <button type="button" className="bsc-app__button bsc-app__button--solid" data-create="" disabled={busy} onClick={createChecked}>Crear borrador</button> : null}
          </div>
          <p className="bsc-aut__hint" data-draft-note="">Lo que escribes se guarda en esta pestaña mientras la sesión siga abierta. Nada se publica hasta que programes la campaña.</p>
        </div>
      )}

      <Modal open={confirming} onCancel={() => { if (!working.current) setConfirming(false); }} labelledBy="bsc-bld-confirm" className="bsc-aut__dialog" focus="[data-keep]">
        {confirming && campaign ? (
          <div data-confirm="">
            <h2 id="bsc-bld-confirm">¿Programar esta campaña?</h2>
            <p>{campaign.name + '. Se agendará un mensaje por persona (' + people(size) + ') y se revisará de nuevo la autorización de cada una. Después no se edita.'}</p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-keep="" disabled={busy} onClick={() => setConfirming(false)}>Volver</button>
              <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-go="" disabled={busy} onClick={schedule}>Programar campaña</button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  );
}

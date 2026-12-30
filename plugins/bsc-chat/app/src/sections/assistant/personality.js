// Reglas de personalidad y horario (ADM05/UI07), con el mismo criterio que `BusinessHours.php` y `assistant.js`.
// Funciones puras, sin DOM: el cierre igual o menor que la apertura termina al día siguiente.
export const TOPICS = [
  ['catalog', 'Productos y precios', 'Catálogo público y disponibilidad en la web.'],
  ['bundles', 'Rutinas y combos', 'Solo combinaciones aprobadas por BSC.'],
  ['policies', 'Envíos y devoluciones', 'Políticas y tarifas publicadas en la tienda.'],
  ['promotions', 'Promociones', 'Descuentos vigentes en WooCommerce.'],
];
export const DAYS = [['mon', 'Lunes'], ['tue', 'Martes'], ['wed', 'Miércoles'], ['thu', 'Jueves'], ['fri', 'Viernes'], ['sat', 'Sábado'], ['sun', 'Domingo']];
export const TONES = { formal: 'Formal', close: 'Cercano', fun: 'Divertido' };
export const EMOJIS = { none: 'Ninguno', moderate: 'Moderado', frequent: 'Frecuente' };
export const ZONE = 'America/Bogota';
export const UNSAFE = /https?:\/\/|www\.|[<>]|\{\{/i;
const WEEK = 10080;
const DAY = 1440;

export function defaultPersonality() {
  const weekly = {};
  DAYS.forEach(([key]) => { weekly[key] = []; });
  ['mon', 'tue', 'wed', 'thu', 'fri'].forEach((key) => { weekly[key] = [['09:00', '18:00']]; });
  weekly.sat = [['09:00', '13:00']];
  return { tone: 'close', emoji: 'moderate', after_hours: 'Gracias por escribirnos. Ahora estamos fuera de horario; te respondemos en cuanto abramos.', hours: { timezone: ZONE, weekly } };
}

/** Personalidad de una versión, con los valores por defecto donde el servidor no trae nada. */
export function personalityOf(version) {
  const base = defaultPersonality();
  const p = (version && version.personality) || {};
  const hours = p.hours && p.hours.weekly ? { timezone: ZONE, weekly: { ...base.hours.weekly, ...p.hours.weekly } } : base.hours;
  return {
    tone: TONES[p.tone] ? p.tone : base.tone,
    emoji: EMOJIS[p.emoji] ? p.emoji : base.emoji,
    after_hours: typeof p.after_hours === 'string' ? p.after_hours : base.after_hours,
    hours,
  };
}

export function toMinutes(text, end) {
  if (end && text === '24:00') return DAY;
  const m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(text || '');
  return m ? Number(m[1]) * 60 + Number(m[2]) : -1;
}

function segmentsOf(weekly) {
  const out = [];
  DAYS.forEach(([key], index) => {
    (weekly[key] || []).forEach(([from, to]) => {
      const a = toMinutes(from, false);
      const b = toMinutes(to, true);
      const start = index * DAY + a;
      const stop = start + (b > a ? b - a : b + DAY - a);
      if (stop > WEEK) out.push([start, WEEK, index], [0, stop - WEEK, index]);
      else out.push([start, stop, index]);
    });
  });
  return out.sort((x, y) => x[0] - y[0]);
}

/** Texto del primer problema del horario, o '' si es válido. */
export function hoursProblem(weekly) {
  for (const [key, name] of DAYS) {
    for (const [from, to] of weekly[key] || []) {
      if (toMinutes(from, false) < 0 || toMinutes(to, true) < 0) return name + ': indica la hora de apertura y de cierre.';
      if (from === to) return name + ': la apertura y el cierre no pueden ser la misma hora.';
    }
  }
  const segments = segmentsOf(weekly);
  for (let i = 1; i < segments.length; i += 1) {
    if (segments[i][0] < segments[i - 1][1]) return 'El horario del ' + DAYS[segments[i - 1][2]][1].toLowerCase() + ' se solapa con el del ' + DAYS[segments[i][2]][1].toLowerCase() + '.';
  }
  return '';
}

export function isOpenAt(weekly, dayIndex, minute) {
  const t = dayIndex * DAY + minute;
  return segmentsOf(weekly).some((s) => t >= s[0] && t < s[1]);
}

export function withEmojis(text, level) {
  const plain = text.replace(/[\p{Emoji_Presentation}\p{Emoji_Modifier}]|\p{Extended_Pictographic}\uFE0F|\u200D/gu, '').replace(/ {2,}/g, ' ').trim();
  if (level === 'none') return plain;
  return level === 'frequent' ? '😊 ' + plain + ' ✨💗' : plain + ' 😊';
}

export function describeHours(weekly) {
  return DAYS.map(([key, name]) => name + ' · ' + ((weekly[key] || []).map((r) => r.join('–')).join(', ') || 'cerrado')).join('\n');
}

/** Día (0 = lunes) y minuto actuales en Bogotá. */
export function nowInBogota(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-US', { timeZone: ZONE, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date);
  const part = (type) => parts.find((p) => p.type === type).value;
  return { day: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(part('weekday')), minute: Number(part('hour')) * 60 + Number(part('minute')) };
}

/** Formulario editable a partir de una versión. Los tramos extra de un día (más de uno) se conservan sin mostrarse. */
export function formOf(version) {
  const p = personalityOf(version);
  const days = {};
  DAYS.forEach(([key]) => {
    const spans = p.hours.weekly[key] || [];
    days[key] = { open: spans.length > 0, from: spans[0] ? spans[0][0] : '', to: spans[0] ? spans[0][1] : '', extra: spans.slice(1) };
  });
  return {
    instructions: version.instructions || '',
    greeting: version.greeting || '',
    handoff: version.handoff || '',
    mode: version.mode || 'manual',
    topics: Array.isArray(version.topics) ? version.topics.slice() : [],
    channels: Array.isArray(version.channels) ? version.channels.slice() : [],
    tone: p.tone,
    emoji: p.emoji,
    after_hours: p.after_hours,
    days,
  };
}

export function weeklyOf(form) {
  const weekly = {};
  DAYS.forEach(([key]) => {
    const d = form.days[key];
    weekly[key] = d.open ? [[d.from, d.to]].concat(d.extra || []) : [];
  });
  return weekly;
}

/** Cuerpo de un borrador con lo escrito en el formulario. */
export function draftOf(form, active, dailyLimit) {
  return {
    version: active,
    daily_limit_cents: dailyLimit,
    instructions: form.instructions.trim(),
    greeting: form.greeting.trim(),
    handoff: form.handoff.trim(),
    mode: form.mode,
    topics: form.topics,
    channels: form.channels,
    personality: { tone: form.tone, emoji: form.emoji, after_hours: form.after_hours.trim(), hours: { timezone: ZONE, weekly: weeklyOf(form) } },
  };
}

/** Versión «plana» para comparar con el texto de las pantallas. */
export function flat(item) {
  const p = personalityOf(item);
  return { ...item, tone: TONES[p.tone], emoji: EMOJIS[p.emoji], after_hours: p.after_hours, hours: describeHours(p.hours.weekly) };
}

export const COMPARE_LABELS = { instructions: 'Instrucciones', greeting: 'Saludo', tone: 'Tono', emoji: 'Emojis', hours: 'Horario', after_hours: 'Mensaje fuera de horario', handoff: 'Atención humana', mode: 'Modo', topics: 'Temas', channels: 'Canales' };

export function compareText(baseline, chosen, current) {
  const a = flat(baseline);
  const b = flat(chosen);
  const c = flat(current);
  const keys = Object.keys(COMPARE_LABELS).filter((k) => [b, c].some((item) => JSON.stringify(a[k]) !== JSON.stringify(item[k])));
  const describe = (value) => (Array.isArray(value) ? value.map((v) => (TOPICS.find((t) => t[0] === v) || [])[1] || v).join(', ') : value);
  return keys.map((k) => COMPARE_LABELS[k] + '\nActiva · ' + describe(a[k]) + '\nSelección · ' + describe(b[k]) + '\nEditor · ' + describe(c[k])).join('\n\n') || 'El contenido coincide con la versión activa.';
}

export const INITIAL_BASELINE = { version: 1, status: 'active', instructions: 'Responde con claridad y consulta el catálogo antes de sugerir productos.', greeting: '¡Hola! ¿Qué deseas consultar?', handoff: 'Te pondré en contacto con una asesora.', mode: 'manual', topics: [], channels: [], daily_limit_cents: 0 };

export const EXPLANATIONS = {
  outside_store: 'Fuera de tema · El chat sigue con el asistente.',
  budget_required: 'Objeción de precio · El asistente pregunta por el presupuesto.',
  local_greeting: 'Saludo · Se usa el texto configurado.',
  catalog_requires_verification: 'Catálogo · Hace falta identificar el producto.',
  channel_or_mode_restricted: 'Atención humana · El canal o modo limita las respuestas.',
  review_required: 'Atención humana · Pasa a la cola de revisión.',
};

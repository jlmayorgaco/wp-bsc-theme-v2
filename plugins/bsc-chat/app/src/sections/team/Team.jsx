// Equipo · Horarios y asignación (ADM11), migrado con paridad desde views/team.php y assets/js/team.js.
// Rutas REST: `team` (lectura), `team/settings` (reparto) y `team/shifts` (horario de una persona). Se vuelve a leer cada 30 s,
// salvo mientras se guarda o hay un diálogo abierto. Lo escrito tras un fallo se conserva hasta que se guarde.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, Modal, createAttempts, fatalKind } from '../assistant/common.jsx';
import { duration } from '../settings/format.js';

const REFRESH_MS = 30000;
const MAX_WINDOWS = 28;
const DAYS = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
const DAY_NAMES = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const ZONES = [
  ['America/Bogota', 'Colombia (Bogotá)'],
  ['America/Mexico_City', 'México (Ciudad de México)'],
  ['America/Lima', 'Perú (Lima)'],
  ['America/Guayaquil', 'Ecuador (Guayaquil)'],
  ['America/Panama', 'Panamá'],
  ['America/Santiago', 'Chile (Santiago)'],
  ['America/Argentina/Buenos_Aires', 'Argentina (Buenos Aires)'],
  ['America/New_York', 'Este de EE. UU. (Nueva York)'],
  ['UTC', 'UTC'],
];

// "1 09:00-13:00" → { day: 1, start: '09:00', end: '13:00' }
function parseWindow(text) {
  const m = /^([1-7]) (\d\d:\d\d)-(\d\d:\d\d)$/.exec(String(text));
  return m ? { day: Number(m[1]), start: m[2], end: m[3] } : null;
}
const chats = (n) => (n === 1 ? '1 chat' : n + ' chats');
const summary = (member) => {
  if (!member.configured) return 'Sin horario';
  if (!member.available) return 'No disponible';
  return member.on_duty ? 'En turno' : 'Fuera de turno';
};
const failure = (error, what) => {
  if (error.status === 400) return 'No se guardó ' + what + ': revisa los datos.';
  if (error.status === 403) return 'No se guardó ' + what + ': sin permiso para cambiarlo.';
  return 'No se guardó ' + what + ': no se pudo completar. Vuelve a intentar.';
};
const valid = (data) => data && data.settings && data.review && Array.isArray(data.members);

let counter = 0;
const windowOf = (w) => ({ id: ++counter, day: w.day, start: w.start, end: w.end });

/** Valida los tramos del formulario y los pasa al formato del servidor. */
function collect(windows) {
  for (let i = 0; i < windows.length; i++) {
    if (!windows[i].start || !windows[i].end) return { error: 'Tramo ' + (i + 1) + ': completa la hora de inicio y la final.' };
    if (windows[i].end <= windows[i].start) return { error: 'Tramo ' + (i + 1) + ': debe terminar después de empezar.' };
  }
  const sorted = windows.map((w, i) => ({ ...w, n: i + 1 })).sort((a, b) => a.day - b.day || (a.start < b.start ? -1 : 1));
  for (let i = 1; i < sorted.length; i++) {
    if (sorted[i].day === sorted[i - 1].day && sorted[i].start < sorted[i - 1].end) return { error: 'Los tramos ' + sorted[i - 1].n + ' y ' + sorted[i].n + ' se cruzan.' };
  }
  return { windows: sorted.map((w) => w.day + ' ' + w.start + '-' + w.end) };
}

export function Team({ config, client }) {
  const [data, setData] = useState(null);
  const [status, setStatus] = useState('Cargando el equipo…');
  const [retry, setRetry] = useState(false);
  const [fatal, setFatal] = useState(null);
  const [auto, setAuto] = useState(false);
  const [wait, setWait] = useState('');
  const [settingsNote, setSettingsNote] = useState('');
  const [saving, setSaving] = useState(false);
  const [dialog, setDialog] = useState(null);
  const [focusId, setFocusId] = useState(null);

  const attempts = useRef(createAttempts());
  const busy = useRef(false);
  const fatalRef = useRef(null);
  const kept = useRef(null);
  // Lo escrito y aún no guardado no se pisa con la lectura periódica.
  const dirty = useRef(false);
  const read = useRef(null);
  const timer = useRef(0);
  const dataRef = useRef(null);
  const dialogRef = useRef(null);
  dialogRef.current = dialog;
  const alive = useRef(true);
  const root = useRef(null);

  function deny(error) {
    const kind = fatalKind(error);
    if (!kind) return false;
    fatalRef.current = kind;
    if (read.current) read.current.abort();
    window.clearTimeout(timer.current);
    dataRef.current = null;
    setData(null);
    setDialog(null);
    setFatal(kind);
    return true;
  }

  function fillSettings(next) {
    if (busy.current || dirty.current) return;
    const minutes = Math.max(1, Math.round(next.settings.max_wait_seconds / 60));
    setAuto(kept.current ? kept.current.auto : next.settings.auto_assign);
    setWait(kept.current ? kept.current.wait : String(minutes));
  }

  async function load() {
    if (fatalRef.current) return;
    if (read.current) read.current.abort();
    window.clearTimeout(timer.current);
    const mine = new AbortController();
    read.current = mine;
    try {
      const next = await client.get('team', { signal: mine.signal });
      if (!alive.current || read.current !== mine) return;
      if (!valid(next)) throw new Error('Respuesta no válida.');
      dataRef.current = next;
      setData(next);
      fillSettings(next);
      setRetry(false);
      setStatus('');
    } catch (error) {
      if (!alive.current || (error && error.name === 'AbortError') || read.current !== mine || deny(error)) return;
      setRetry(true);
      setStatus(dataRef.current ? 'No se pudo actualizar. Se muestran los últimos datos.' : 'No se pudo cargar el equipo.');
    }
    if (alive.current && !fatalRef.current && read.current === mine) timer.current = window.setTimeout(tick, REFRESH_MS);
  }
  // Relee cada 30 s, salvo mientras se escribe o hay un diálogo abierto.
  function tick() {
    if (busy.current || dialogRef.current || window.document.hidden) timer.current = window.setTimeout(tick, REFRESH_MS);
    else load();
  }
  useEffect(() => {
    alive.current = true;
    load();
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
      window.clearTimeout(timer.current);
    };
  }, []);

  useEffect(() => {
    if (focusId === null || !root.current) return;
    const button = root.current.querySelector('[data-member="' + focusId + '"] button');
    if (button) button.focus();
    setFocusId(null);
  }, [focusId, data]);

  // ---- Reparto automático ------------------------------------------------------------------------------------
  async function saveSettings(event) {
    event.preventDefault();
    if (busy.current || fatalRef.current || !dataRef.current) return;
    const minutes = Number(wait);
    if (!Number.isInteger(minutes) || minutes < 1 || minutes > 1440) { setSettingsNote('El tiempo debe ser un número entero de 1 a 1440 minutos.'); return; }
    const body = { auto_assign: auto, max_wait_seconds: minutes * 60 };
    const signature = JSON.stringify(body);
    busy.current = true;
    setSaving(true);
    setSettingsNote('Guardando…');
    try {
      await client.post('team/settings', body, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      kept.current = null;
      dirty.current = false;
      busy.current = false;
      await load();
      if (!fatalRef.current && alive.current) setSettingsNote('Reparto guardado.');
    } catch (error) {
      if (!alive.current) return;
      if (error.status === 401 && deny(error)) return;
      if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
      setSettingsNote(failure(error, 'el reparto'));
      kept.current = { auto, wait };
      busy.current = false;
      await load();
    } finally {
      busy.current = false;
      if (alive.current) setSaving(false);
    }
  }

  // ---- Horario de una persona --------------------------------------------------------------------------------
  function openDialog(member) {
    if (fatalRef.current || busy.current) return;
    setDialog({
      member,
      available: member.available,
      timezone: member.timezone,
      windows: member.windows.map(parseWindow).filter(Boolean).map(windowOf),
      error: '',
    });
  }
  function closeDialog() {
    const id = dialogRef.current ? dialogRef.current.member.user_id : null;
    setDialog(null);
    if (id !== null) setFocusId(id);
  }
  const patch = (changes) => setDialog((now) => (now ? { ...now, ...changes } : now));
  const patchWindow = (id, changes) => setDialog((now) => (now ? { ...now, windows: now.windows.map((w) => (w.id === id ? { ...w, ...changes } : w)) } : now));

  async function saveShift(event) {
    event.preventDefault();
    const current = dialogRef.current;
    if (busy.current || fatalRef.current || !current) return;
    const parsed = collect(current.windows);
    if (parsed.error) { patch({ error: parsed.error }); return; }
    const body = { user_id: current.member.user_id, timezone: current.timezone, available: current.available, windows: parsed.windows };
    const signature = JSON.stringify(body);
    busy.current = true;
    setSaving(true);
    patch({ error: '' });
    try {
      await client.post('team/shifts', body, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      const name = current.member.name;
      const id = current.member.user_id;
      busy.current = false;
      setDialog(null);
      await load();
      if (!fatalRef.current && alive.current) { setStatus('Horario de ' + name + ' guardado.'); setFocusId(id); }
    } catch (error) {
      // Un 403 de escritura es de esta operación; el permiso de lectura lo decide la recarga.
      if (!alive.current) return;
      if (error.status === 401 && deny(error)) return;
      if (error.status >= 400 && error.status < 500) attempts.current.release(signature);
      patch({ error: failure(error, 'el horario') });
      busy.current = false;
      await load();
    } finally {
      busy.current = false;
      if (alive.current) setSaving(false);
    }
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-set" data-view="team">
        <FatalState kind={fatal} heading="Equipo" config={config} forbidden="Tu permiso para gestionar el equipo fue retirado." />
      </div>
    );
  }

  const minutes = data ? Math.max(1, Math.round(data.settings.max_wait_seconds / 60)) : 0;
  let reviewNote = '';
  if (data) {
    if (data.review.on_duty === 0) reviewNote = 'Nadie está en turno ahora. Las esperas quedan en Por revisar y se avisa a supervisión pasados ' + minutes + ' min.';
    else if (!data.settings.auto_assign && data.review.waiting > 0) reviewNote = 'El reparto automático está apagado: las esperas se toman a mano y se avisa a supervisión pasados ' + minutes + ' min.';
  }
  const count = dialog ? dialog.windows.length : 0;
  const zones = dialog && !ZONES.some(([value]) => value === dialog.timezone) ? ZONES.concat([[dialog.timezone, dialog.timezone]]) : ZONES;
  return (
    <div className="bsc-app__view bsc-set bsc-set--team" data-view="team" ref={root}>
      <Heading>Equipo</Heading>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {retry ? <button type="button" className="bsc-app__button" data-retry onClick={() => { setStatus('Cargando el equipo…'); load(); }}>Reintentar</button> : null}
      {data ? (
        <div className="bsc-set__grid" data-content>
          <section className="bsc-set__card" aria-labelledby="bsc-team-review">
            <h2 id="bsc-team-review">Esperas por revisar</h2>
            <p className="bsc-set__review-count" data-review>
              {data.review.waiting > 0
                ? data.review.waiting + ' en espera' + (data.review.oldest_seconds === null ? '' : ' · la más antigua, ' + duration(data.review.oldest_seconds))
                : 'Nadie espera'}
            </p>
            {data.review.waiting > 0 && Number.isFinite(data.review.oldest_business_seconds)
              ? <p className="bsc-set__hint" data-review-business>{'De esa espera, en horario hábil: ' + duration(data.review.oldest_business_seconds)}</p>
              : null}
            {reviewNote ? <p className="bsc-app__manual" data-review-note>{reviewNote}</p> : null}
          </section>
          <section className="bsc-set__card" aria-labelledby="bsc-team-settings">
            <h2 id="bsc-team-settings">Reparto automático</h2>
            <form data-settings-form noValidate onSubmit={saveSettings}>
              <label className="bsc-set__check"><input type="checkbox" data-auto="" checked={auto} onChange={(event) => { dirty.current = true; setAuto(event.target.checked); }} /> Asignación automática</label>
              <p className="bsc-set__hint">Reparte cada espera a quien está en turno y tiene menos chats. Nunca quita un chat que ya tiene responsable.</p>
              <label className="bsc-set__field">Avisar a supervisión tras (minutos)
                <input type="number" data-wait="" min="1" max="1440" step="1" inputMode="numeric" required value={wait} onChange={(event) => { dirty.current = true; setWait(event.target.value); }} />
              </label>
              <div className="bsc-set__actions">
                <button type="submit" className="bsc-app__button bsc-app__button--solid" data-settings-save="" disabled={saving}>Guardar reparto</button>
              </div>
              <p className="bsc-set__note" data-settings-status role="status" aria-live="polite">{settingsNote}</p>
            </form>
          </section>
          <section className="bsc-set__card bsc-set__card--wide" aria-labelledby="bsc-team-people">
            <h2 id="bsc-team-people">Personas y horarios</h2>
            {data.members.length === 0 ? <p data-empty>No hay personas con permiso para responder chats en este equipo.</p> : null}
            <ul className="bsc-set__members" data-members aria-label="Personas del equipo">
              {data.members.map((member) => {
                const windows = member.windows.map(parseWindow).filter(Boolean);
                return (
                  <li className="bsc-set__member" data-member={String(member.user_id)} data-state={!member.configured ? 'none' : !member.available ? 'off' : member.on_duty ? 'on' : 'out'} key={member.user_id}>
                    <div className="bsc-set__member-head">
                      <strong>{member.name}</strong>
                      <span className="bsc-set__member-state">{summary(member)}</span>
                      <small>{chats(member.load)}</small>
                    </div>
                    <p className="bsc-set__plan">
                      {windows.length === 0 ? 'Sin tramos de atención' : windows.map((w, index) => <span className="bsc-set__slot" key={index}>{DAYS[w.day - 1] + ' ' + w.start + '–' + w.end}</span>)}
                    </p>
                    <button type="button" className="bsc-app__button" aria-label={'Editar horario de ' + member.name} disabled={saving} onClick={() => openDialog(member)}>Editar horario</button>
                  </li>
                );
              })}
            </ul>
          </section>
        </div>
      ) : null}

      <Modal open={dialog !== null} onCancel={() => { if (!busy.current) closeDialog(); }} labelledBy="bsc-team-dialog-title" className="bsc-set__dialog" focus="[data-available]">
        {dialog ? (
          <form data-form noValidate onSubmit={saveShift}>
            <h2 id="bsc-team-dialog-title" data-dialog-title>{'Horario de ' + dialog.member.name}</h2>
            <label className="bsc-set__check"><input type="checkbox" data-available="" checked={dialog.available} onChange={(event) => patch({ available: event.target.checked })} /> Disponible para recibir chats</label>
            <label className="bsc-set__field">Zona horaria
              <select data-timezone="" value={dialog.timezone} onChange={(event) => patch({ timezone: event.target.value })}>
                {zones.map(([value, label]) => <option value={value} key={value}>{label}</option>)}
              </select>
            </label>
            <fieldset className="bsc-set__windows">
              <legend>Tramos de atención</legend>
              {count === 0 ? <p className="bsc-set__hint" data-no-windows>Sin tramos: no recibirá chats.</p> : null}
              <div data-windows>
                {dialog.windows.map((w) => (
                  <div className="bsc-set__window" data-window="" key={w.id}>
                    <label>Día <select value={String(w.day)} onChange={(event) => patchWindow(w.id, { day: Number(event.target.value) })}>
                      {DAY_NAMES.map((name, i) => <option value={String(i + 1)} key={name}>{name}</option>)}
                    </select></label>
                    <label>Desde <input type="time" value={w.start} required onChange={(event) => patchWindow(w.id, { start: event.target.value })} /></label>
                    <label>Hasta <input type="time" value={w.end} required onChange={(event) => patchWindow(w.id, { end: event.target.value })} /></label>
                    <button
                      type="button"
                      className="bsc-app__button"
                      aria-label="Quitar tramo"
                      onClick={() => {
                        patch({ windows: dialog.windows.filter((x) => x.id !== w.id) });
                        window.setTimeout(() => { const add = document.querySelector('#bsc-chat-app [data-add]'); if (add) add.focus(); }, 0);
                      }}
                    >Quitar</button>
                  </div>
                ))}
              </div>
              <button
                type="button"
                className="bsc-app__button"
                data-add=""
                disabled={count >= MAX_WINDOWS}
                onClick={() => {
                  const last = dialog.windows[count - 1];
                  patch({ windows: dialog.windows.concat([windowOf({ day: last ? last.day : 1, start: '09:00', end: '17:00' })]) });
                  window.setTimeout(() => { const rows = document.querySelectorAll('#bsc-chat-app [data-window] select'); if (rows.length) rows[rows.length - 1].focus(); }, 0);
                }}
              >Agregar tramo</button>
            </fieldset>
            {dialog.error ? <p className="bsc-set__error" data-dialog-error role="alert">{dialog.error}</p> : null}
            <div className="bsc-set__actions">
              <button type="button" className="bsc-app__button" data-cancel onClick={() => { if (!busy.current) closeDialog(); }}>Cancelar</button>
              <button type="submit" className="bsc-app__button bsc-app__button--solid" data-save="" disabled={saving}>Guardar horario</button>
            </div>
          </form>
        ) : null}
      </Modal>
    </div>
  );
}

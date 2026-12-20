// Automatizaciones · una tarjeta por automatización de seguimiento, con interruptor, espera, plantilla y embudo (ADM08).
// Rutas REST (contrato docs/chat-bsc/contratos/ADM08.yaml): `GET automations` y `PUT automations/{key}` con `version`.
// Todas arrancan apagadas. Encender exige una plantilla aprobada (WhatsApp): la lista trae `can_enable` y `missing` y la tarjeta
// dice qué falta; el servidor lo vuelve a exigir (409). Apagar cancela lo agendado y se confirma antes. Un dato del embudo que no
// existe llega como null y se dibuja «Sin dato», nunca 0. Todo texto del servidor entra como texto de React.
// Cada escritura lleva una clave de idempotencia (un 4xx la libera); 401 y 403 retiran los datos y lo dicen.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { Followups } from './Followups.jsx';
import { FatalState, Heading, Modal, createAttempts, fatalKind } from '../assistant/common.jsx';

const MISSING = {
  template_missing: 'Falta elegir una plantilla aprobada.',
  template_not_found: 'La plantilla elegida no está registrada.',
  template_pending: 'La plantilla espera la aprobación de Meta.',
  template_rejected: 'Meta rechazó la plantilla.',
};
const SHORT = {
  template_missing: 'falta elegir una plantilla aprobada',
  template_not_found: 'la plantilla elegida no está registrada',
  template_pending: 'la plantilla espera la aprobación de Meta',
  template_rejected: 'Meta rechazó la plantilla',
};
const TEMPLATE_STATES = { approved: 'Aprobada', pending_meta: 'En espera de Meta', rejected: 'Rechazada' };
const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram' };
const FUNNEL = [['sent', 'Enviados'], ['delivered', 'Entregados'], ['replies', 'Respuestas'], ['sales', 'Ventas']];
const PRESETS = [15, 30, 60, 120, 1440, 2880, 10080, 43200, 129600];
const NAME = /^[a-z0-9_]{1,128}$/;
const NUMBER = new Intl.NumberFormat('es-CO');

const count = (value) => (Number.isInteger(value) && value >= 0 ? NUMBER.format(value) : null);

/** Espera en palabras: 15 minutos, 2 horas, 3 días. */
export function waitText(minutes) {
  if (!Number.isInteger(minutes) || minutes < 1) return 'Sin dato';
  if (minutes % 1440 === 0) return minutes / 1440 + (minutes === 1440 ? ' día' : ' días');
  if (minutes % 60 === 0) return minutes / 60 + (minutes === 60 ? ' hora' : ' horas');
  return minutes + ' minutos';
}

const validList = (data) => data && Number.isInteger(data.version) && Array.isArray(data.items);

function Card({ item, draft, canConfigure, busy, onDraft, onSave, onSwitch, why }) {
  const known = Object.prototype.hasOwnProperty.call(CHANNELS, item.channel);
  const dirty = draft.delay !== item.delay_minutes || draft.template !== (item.template_name || '');
  const nameBad = draft.template !== '' && !NAME.test(draft.template);
  const options = PRESETS.includes(draft.delay) ? PRESETS : [...PRESETS, draft.delay].sort((a, b) => a - b);
  const headline = 'bsc-aut-auto-' + item.key;
  const hold = !item.enabled && !item.can_enable;
  return (
    <li className="bsc-auto__card" data-automation={item.key} data-enabled={item.enabled ? 'true' : 'false'}>
      <div className="bsc-auto__head">
        <div>
          <h2 id={headline}>{item.label}</h2>
          <p className="bsc-auto__trigger">{item.trigger}</p>
        </div>
        <button
          type="button"
          role="switch"
          className="bsc-auto__switch"
          aria-checked={item.enabled ? 'true' : 'false'}
          aria-labelledby={headline}
          aria-describedby={hold ? headline + '-why' : undefined}
          aria-disabled={!canConfigure || busy ? 'true' : undefined}
          data-switch=""
          onClick={() => onSwitch(item)}
        >
          <span className="bsc-auto__state" data-state-text="">{item.enabled ? 'Encendida' : 'Apagada'}</span>
        </button>
      </div>

      {hold ? (
        <ul className="bsc-auto__why" id={headline + '-why'} data-why="">
          {item.missing.map((code) => <li key={code}>{MISSING[code] || 'Falta un requisito.'}</li>)}
        </ul>
      ) : null}

      <dl className="bsc-auto__facts">
        <div><dt>Canal</dt><dd>{known ? CHANNELS[item.channel] : 'Canal desconocido'}</dd></div>
        <div><dt>Espera</dt><dd data-wait="">{waitText(item.delay_minutes)}</dd></div>
        <div>
          <dt>Plantilla</dt>
          <dd data-template-text="">
            {item.template_name ? <span>{item.template_name} · {TEMPLATE_STATES[item.template_status] || 'No registrada'}</span> : (item.requires ? 'Sin plantilla' : 'No la necesita')}
          </dd>
        </div>
      </dl>

      {canConfigure ? (
        <div className="bsc-auto__edit">
          <label>
            <span>Espera antes de escribir</span>
            <select value={draft.delay} disabled={busy} data-delay="" onChange={(event) => onDraft(item.key, { delay: Number(event.target.value) })}>
              {options.map((minutes) => <option key={minutes} value={minutes}>{waitText(minutes)}</option>)}
            </select>
          </label>
          {item.requires ? (
            <label>
              <span>Nombre de la plantilla</span>
              <input type="text" value={draft.template} maxLength={128} disabled={busy} data-template="" autoComplete="off" spellCheck="false" aria-invalid={nameBad ? 'true' : undefined} aria-describedby={nameBad ? headline + '-bad' : undefined} onChange={(event) => onDraft(item.key, { template: event.target.value.trim() })} />
            </label>
          ) : null}
          {nameBad ? <p className="bsc-aut__hint" id={headline + '-bad'} data-name-bad="">Usa minúsculas, números y guion bajo.</p> : null}
          <button type="button" className="bsc-app__button" data-save="" disabled={busy || !dirty || nameBad} onClick={() => onSave(item)}>Guardar cambios</button>
        </div>
      ) : null}

      <div className="bsc-auto__funnel" data-funnel="">
        <h3>Embudo</h3>
        <ol>
          {FUNNEL.map(([key, label]) => {
            const text = count(item.funnel ? item.funnel[key] : null);
            return (
              <li key={key} data-step={key} data-missing={text === null ? 'true' : 'false'}>
                <span>{label}</span>
                <strong>{text === null ? 'Sin dato' : text}</strong>
              </li>
            );
          })}
        </ol>
      </div>
    </li>
  );
}

export function Automations({ config, client, focus }) {
  const [data, setData] = useState(null);
  const [drafts, setDrafts] = useState({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [fatal, setFatal] = useState(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState(null);

  const attempts = useRef(createAttempts());
  const alive = useRef(true);
  const read = useRef(null);
  const working = useRef(false);
  const blocked = useRef(null);

  const canConfigure = Boolean(config.canConfigure);

  function deny(failure) {
    const kind = fatalKind(failure);
    if (!kind) return false;
    blocked.current = kind;
    if (read.current) read.current.abort();
    setData(null);
    setConfirming(null);
    setFatal(kind);
    return true;
  }

  async function load(keep) {
    if (blocked.current) return;
    if (read.current) read.current.abort();
    const mine = new AbortController();
    read.current = mine;
    setLoading(true);
    setError('');
    try {
      const body = await client.get('automations', { signal: mine.signal });
      if (!alive.current || read.current !== mine) return;
      if (!validList(body)) throw new Error('invalid');
      setData(body);
      setDrafts(Object.fromEntries(body.items.map((item) => [item.key, { delay: item.delay_minutes, template: item.template_name || '' }])));
      if (!keep) setNote('');
    } catch (failure) {
      if (!alive.current || read.current !== mine || (failure && failure.name === 'AbortError')) return;
      if (deny(failure)) return;
      setData(null);
      setError(failure && failure.status === 404
        ? 'El servidor todavía no tiene activas las automatizaciones. Puedes reintentar.'
        : 'No se pudieron cargar las automatizaciones. Puedes reintentar.');
    } finally {
      if (alive.current && read.current === mine) setLoading(false);
    }
  }

  useEffect(() => {
    alive.current = true;
    if (focus) {
      const title = window.document.querySelector('[data-view="automations"] h1');
      if (title) title.focus();
    }
    load(false);
    return () => {
      alive.current = false;
      if (read.current) read.current.abort();
    };
  }, []);

  function onDraft(key, change) {
    setDrafts((current) => ({ ...current, [key]: { ...current[key], ...change } }));
  }

  async function send(item, body, success) {
    if (working.current || blocked.current || !data) return;
    working.current = true;
    setBusy(true);
    const payload = { version: data.version, ...body };
    const signature = item.key + ':' + JSON.stringify(payload);
    try {
      const result = await client.put('automations/' + encodeURIComponent(item.key), payload, { key: attempts.current.keyFor(signature) });
      attempts.current.release(signature);
      setConfirming(null);
      working.current = false;
      const cancelled = Number.isInteger(result && result.cancelled) ? result.cancelled : 0;
      setNote(typeof success === 'function' ? success(cancelled) : success);
      await load(true);
    } catch (failure) {
      setConfirming(null);
      working.current = false;
      if (!alive.current || deny(failure)) return;
      if (failure.status >= 400 && failure.status < 500) attempts.current.release(signature);
      if (failure.status === 409) {
        setNote('Esto cambió o falta algo: se recuperó el estado actual. Revisa lo que falta y vuelve a intentar.');
        await load(true);
      } else if (failure.status === 404) {
        setNote('El servidor todavía no tiene activas las automatizaciones. Puedes reintentar.');
      } else {
        setNote('No se pudo guardar el cambio. Puedes reintentar.');
      }
    } finally {
      working.current = false;
      if (alive.current) setBusy(false);
    }
  }

  function onSwitch(item) {
    if (!canConfigure) {
      setNote('Solo quien configura puede encender o apagar automatizaciones.');
      return;
    }
    if (item.enabled) {
      setConfirming(item);
      return;
    }
    const draft = drafts[item.key] || {};
    const pending = draft.template !== (item.template_name || '') && draft.template !== '';
    if (!item.can_enable && !pending) {
      setNote(item.label + ' no se puede encender: ' + item.missing.map((code) => SHORT[code] || 'falta un requisito').join(' y ') + '.');
      return;
    }
    const body = { enabled: true };
    if (pending) body.template_name = draft.template;
    if (draft.delay !== item.delay_minutes) body.delay_minutes = draft.delay;
    send(item, body, item.label + ' quedó encendida para casos nuevos.');
  }

  function onSave(item) {
    const draft = drafts[item.key];
    const body = {};
    if (draft.delay !== item.delay_minutes) body.delay_minutes = draft.delay;
    if (draft.template !== (item.template_name || '') && draft.template !== '') body.template_name = draft.template;
    if (Object.keys(body).length === 0) return;
    send(item, body, 'Cambios guardados en ' + item.label + '.');
  }

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-aut bsc-auto" data-view="automations">
        <FatalState kind={fatal} heading="Automatizaciones" config={config} forbidden="Tu permiso de seguimiento fue retirado." />
      </div>
    );
  }

  return (
    <div className="bsc-app__view bsc-aut bsc-auto" data-view="automations">
      <div className="bsc-aut__heading">
        <Heading>Automatizaciones</Heading>
        <a className="bsc-app__button" href="#/automatizaciones/seguimiento" data-to-followups="">Ver actividad de seguimiento</a>
      </div>
      <p className="bsc-aut__hint" data-intro="">Todas arrancan apagadas. Una automatización encendida escribe solo a casos nuevos; apagarla cancela lo que tenía agendado.</p>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status="">{loading ? 'Cargando automatizaciones…' : note}</p>
      {!canConfigure && data ? <p className="bsc-aut__hint" data-readonly="">Estás viendo las automatizaciones sin permiso para cambiarlas.</p> : null}

      {error ? (
        <div className="bsc-aut__error" role="alert" data-error="">
          <p>{error}</p>
          <button type="button" className="bsc-app__button" data-retry="" onClick={() => load(false)}>Reintentar</button>
        </div>
      ) : null}

      {data && data.items.length === 0 ? <p className="bsc-aut__empty" data-empty="">El servidor no tiene automatizaciones para este equipo.</p> : null}

      {data && data.items.length ? (
        <ul className="bsc-auto__grid" data-grid="">
          {data.items.map((item) => (
            <Card
              key={item.key}
              item={item}
              draft={drafts[item.key] || { delay: item.delay_minutes, template: item.template_name || '' }}
              canConfigure={canConfigure}
              busy={busy}
              onDraft={onDraft}
              onSave={onSave}
              onSwitch={onSwitch}
            />
          ))}
        </ul>
      ) : null}

      <Modal open={Boolean(confirming)} onCancel={() => { if (!working.current) setConfirming(null); }} labelledBy="bsc-auto-confirm" className="bsc-aut__dialog" focus="[data-keep]">
        {confirming ? (
          <div data-confirm="">
            <h2 id="bsc-auto-confirm">{'¿Apagar ' + confirming.label + '?'}</h2>
            <p>Dejará de escribir a casos nuevos y se cancelan los mensajes que tenga agendados. Lo que ya salió no se toca.</p>
            <div className="bsc-aut__actions">
              <button type="button" className="bsc-app__button" data-keep="" disabled={busy} onClick={() => setConfirming(null)}>Dejarla encendida</button>
              <button type="button" className="bsc-app__button bsc-app__button--solid" data-confirm-go="" disabled={busy} onClick={() => send(confirming, { enabled: false }, (cancelled) => confirming.label + ' quedó apagada. ' + (cancelled === 1 ? 'Se canceló 1 mensaje agendado.' : 'Se cancelaron ' + cancelled + ' mensajes agendados.'))}>Apagar y cancelar lo agendado</button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  );
}

/** La pestaña «Seguimiento» tiene dos vistas: la actividad (`#/automatizaciones/seguimiento`) y las tarjetas (`…/automatizaciones`). */
export function Tracking(props) {
  const path = (props.route && props.route.path) || '';
  const first = useRef(true);
  const moved = !first.current;
  useEffect(() => { first.current = false; }, []);
  if (/\/automatizaciones$/.test(path)) return <Automations config={props.config} client={props.client} focus={moved} />;
  return <Followups config={props.config} client={props.client} />;
}

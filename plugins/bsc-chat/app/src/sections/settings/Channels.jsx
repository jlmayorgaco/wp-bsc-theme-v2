// Ajustes · Activación de canales (ADM14), migrado con paridad desde views/channels.php y assets/js/channels.js.
// Solo lee: ninguna acción envía mensajes, cambia ajustes ni llama a Meta. El servidor nunca manda el valor de un secreto,
// solo su estado; aquí tampoco se pide ni se guarda nada. Todo texto del servidor entra como texto de React.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { FatalState, Heading, Notice, fatalKind } from '../assistant/common.jsx';
import { readiness } from './channelReadiness.js';
import { whenYear } from './format.js';

const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
const CHANNEL_STATE = { complete: 'Completo', partial: 'Configuración parcial', not_configured: 'Sin configurar' };
const STEPS = {
  config: 'Configuración presente',
  webhook: 'Webhook verificado',
  templates: 'Plantillas aprobadas',
  inbound: 'Mensaje de prueba recibido',
  outbound: 'Mensaje de prueba enviado',
  pause: 'La pausa del Centro de control cubre el canal web',
};
const STEP_STATE = { done: 'Cumplido', pending: 'Pendiente', unchecked: 'Sin comprobar', not_applicable: 'No aplica' };
const SETTING_STATE = {
  valid: 'Presente · forma correcta · validez ante Meta sin comprobar',
  malformed: 'Forma incorrecta',
  missing: 'Falta',
  off: 'Apagado',
  unchecked: 'Sin comprobar',
};
const ACTIONS = {
  set_settings: 'Completa en el servidor los ajustes marcados como «Falta», «Apagado» o «Forma incorrecta». Sus valores no se escriben aquí.',
  verify_webhook: 'Registra la dirección del webhook en Meta y supera el reto de verificación.',
  approve_templates: 'Envía las plantillas a aprobación en Meta y espera a que queden aprobadas.',
  send_test_inbound: 'Escribe un mensaje de prueba al canal y comprueba que llega a la bandeja.',
  send_test_outbound: 'Responde desde la bandeja a un mensaje de prueba y comprueba que sale.',
  cover_web_pause: 'Extiende la pausa del Centro de control para que también cubra el canal web.',
};
const MISSING = {
  webhook: 'Todavía no hay un reto de verificación superado.',
  inbound: 'Todavía no se recibió ningún mensaje de prueba.',
  outbound: 'Todavía no se envió ningún mensaje de prueba.',
  templates: 'Todavía no hay plantillas aprobadas registradas.',
};

const CONNECTION_STEPS = {
  environment: 'Entorno y configuración local', identity: 'Identidad de la cuenta',
  credentials: 'Credenciales', permissions: 'Permisos del proveedor', callback: 'Callback',
  subscription: 'Suscripción', queue: 'Cola y programador', inbound: 'Recepción',
  outbound: 'Respuesta', template: 'Plantilla',
};
const CONNECTION_STATES = {
  ok: 'Verificado', pending: 'Pendiente', expired: 'Caducado', wrong_account: 'Cuenta incorrecta',
  missing_permission: 'Falta permiso', unverified: 'Sin verificar', stopped: 'Detenido',
  rejected: 'Rechazado', unavailable: 'No disponible',
};
const CONNECTION_HELP = {
  environment: 'Revisa la configuración del servidor para este entorno.',
  identity: 'Confirma la identidad en la cuenta del proveedor.',
  credentials: 'Revisa o rota la clave en Proveedores y vuelve a comprobar.',
  permissions: 'Pide al titular que conceda los permisos necesarios.',
  callback: 'Registra y verifica el callback en el proveedor.',
  subscription: 'Suscribe la aplicación a la cuenta correcta.',
  queue: 'Revisa el programador y la antigüedad de la cola.',
  inbound: 'Recibe un mensaje de un destinatario de prueba autorizado.',
  outbound: 'Prueba la respuesta desde la bandeja con un destinatario permitido.',
  template: 'Revisa la aprobación y vigencia de la plantilla.',
};

/** La comprobación remota solo se ofrece cuando el servidor publica la acción autorizada. */
export function ConnectionGuide({ connection, client, onRefresh }) {
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  if (!connection || !Array.isArray(connection.steps)) return null;
  async function verify() {
    setBusy(true);
    try {
      await client.post('connection-check/verify', {
        channel: connection.channel, environment: connection.environment,
        purpose: connection.purpose, confirm: true,
      });
      setMessage('Comprobación terminada. Actualiza la lista para ver los resultados.');
      setConfirm(false);
      onRefresh?.();
    } catch {
      setMessage('No se pudo comprobar el acceso. Revisa los permisos y vuelve a intentar.');
    } finally { setBusy(false); }
  }
  return (
    <section aria-label="Guía de conexión" data-connection-guide>
      <p>{connection.environment} · {connection.purpose}{connection.account_ref ? ' · Cuenta ' + connection.account_ref : ''}</p>
      {connection.channel === 'deepseek' ? <p>La comprobación consulta la lista de modelos. El acceso a la lista no confirma el saldo ni permite dar por probada una respuesta del chat.</p> : null}
      <ol>
        {connection.steps.filter(step => CONNECTION_STEPS[step.id]).map(step => (
          <li key={step.id}>
            <strong>{CONNECTION_STEPS[step.id]}</strong>{' · '}{CONNECTION_STATES[step.state] || 'Sin comprobar'}
            {step.at ? <small> · Última comprobación {whenYear(new Date(step.at * 1000).toISOString())}</small> : null}
            {step.expires_at ? <small> · Caduca {whenYear(new Date(step.expires_at * 1000).toISOString())}</small> : null}
            {step.state !== 'ok' ? <p>{CONNECTION_HELP[step.id]}</p> : null}
          </li>
        ))}
      </ol>
      {connection.can_configure && onRefresh ? <button type="button" className="bsc-app__button" disabled={busy} onClick={onRefresh}>Validar localmente</button> : null}
      {connection.can_configure && connection.remote_action === true ? (
        confirm ? <div role="group" aria-label="Autorizar comprobación remota">
          <p>La comprobación consultará al proveedor para esta cuenta y entorno. No enviará mensajes.</p>
          <button type="button" disabled={busy} onClick={verify}>Autorizar comprobación remota</button>{' '}
          <button type="button" disabled={busy} onClick={() => setConfirm(false)}>Cancelar</button>
        </div> : <button type="button" className="bsc-app__button" onClick={() => setConfirm(true)}>Comprobar acceso remoto</button>
      ) : null}
      <p role="status">{message}</p>
      {connection.channel === 'deepseek'
        ? <p>En el entorno local puedes probar una consulta de catálogo desde Datos demo → Practicar. Activar DeepSeek en la práctica consume saldo.</p>
        : <p>Para probar una respuesta, abre una conversación con un destinatario permitido y verifica su ventana. Habilita el modo supervisado desde Ajustes cuando se completen las comprobaciones. Guardar una clave no activa envíos.</p>}
    </section>
  );
}

const names = (settings, states) => settings.filter((s) => states.includes(s.state)).map((s) => s.name).join(', ');

function detailText(step) {
  const settings = step.settings || [];
  switch (step.detail) {
    case 'missing_settings': return 'Falta configurar: ' + names(settings, ['missing', 'off']) + '.' + (settings.some((s) => s.state === 'malformed') ? ' Revisa el formato de: ' + names(settings, ['malformed']) + '.' : '') + (settings.some((s) => s.state === 'unchecked') ? ' No se pudo comprobar: ' + names(settings, ['unchecked']) + '.' : '');
    case 'malformed_settings': return 'Revisa el formato de: ' + names(settings, ['malformed']) + '.';
    case 'unchecked_settings': return 'No se pudo comprobar: ' + names(settings, ['unchecked']) + '.' + (settings.some((s) => ['missing', 'off'].includes(s.state)) ? ' Falta configurar: ' + names(settings, ['missing', 'off']) + '.' : '');
    case 'blocked_by_config': return 'Primero completa la configuración.';
    case 'provider_acceptance_missing': return 'Aún falta que Meta acepte una respuesta. Usa un destinatario de prueba y revisa el estado del mensaje en la bandeja.';
    case 'no_record': return MISSING[step.id] || 'Todavía no hay registro.';
    case 'source_unavailable': return 'No hay evidencia local para comprobarlo todavía.';
    case 'invalid_data': return 'El registro local no es válido: no se da por cumplido.';
    case 'templates_incomplete': return step.progress ? 'Aprobadas: ' + step.progress.approved + ' de ' + step.progress.expected + '.' : 'Faltan plantillas por aprobar.';
    case 'no_templates': return 'No hay plantillas definidas para este canal.';
    case 'not_covered': return 'La pausa del Centro de control solo cubre WhatsApp e Instagram. Mientras no cubra el canal web, no se puede activar en producción.';
    default: return '';
  }
}

function Step({ channel, step }) {
  const label = CHANNELS[channel] || channel;
  const text = detailText(step);
  return (
    <li className="bsc-set__step" data-step={step.id} data-state={step.state}>
      <p className="bsc-set__step-head">
        <span className="bsc-set__step-name">{STEPS[step.id] || step.id}</span>
        <span className="bsc-set__badge" data-step-state="">{STEP_STATE[step.state] || 'Sin comprobar'}</span>
      </p>
      {step.id === 'pause' ? <small className="bsc-set__tag">Prerrequisito de producción del canal web</small> : null}
      {step.state === 'not_applicable' ? <small className="bsc-set__note">Este canal no usa este paso.</small> : null}
      {step.state === 'done' && step.at ? <small className="bsc-set__note">Comprobado el <time>{whenYear(step.at)}</time></small> : null}
      {step.state !== 'not_applicable' && text && step.state !== 'done' ? <p className="bsc-set__detail">{text}</p> : null}
      {step.state !== 'not_applicable' && Array.isArray(step.settings) ? (
        <details className="bsc-set__support" data-support>
        <summary>Detalles para soporte: ajustes del servidor</summary>
        <ul className="bsc-set__settings" aria-label={'Ajustes de ' + label}>
          {step.settings.map((setting) => (
            <li className="bsc-set__setting" data-setting={setting.name} data-state={setting.state} key={setting.name}>
              <code>{setting.name}</code>
              {' — '}
              {/* Una bandera no es una credencial: no se dice nada de Meta. */}
              <span>{setting.state === 'valid' && setting.name.endsWith('_ENABLED') ? 'Presente · encendida' : (SETTING_STATE[setting.state] || 'Sin comprobar')}</span>
            </li>
          ))}
        </ul>
        </details>
      ) : null}
    </li>
  );
}

function MetaSetup({ config, channel, demo }) {
  if (channel !== 'whatsapp' && channel !== 'instagram') return null;
  const wa = channel === 'whatsapp';
  const base = new URL(config.restUrl, window.location.origin);
  const route = 'webhooks/' + channel;
  if (base.searchParams.has('rest_route')) {
    base.searchParams.set('rest_route', '/bsc-chat/v1/' + route);
  } else {
    base.pathname = base.pathname.replace(/\/?$/, '/') + route;
  }
  const local = /(?:\.local|\.invalid|\.test|localhost|127\.0\.0\.1)$/.test(base.hostname);
  return (
    <details className="bsc-page__details bsc-meta-setup">
      <summary>Cómo conectar {wa ? 'WhatsApp' : 'Instagram'}</summary>
      <ol>
        <li>{wa ? 'Identifica el número mediante su Phone Number ID y la cuenta empresarial mediante su WABA ID.' : 'Elige Instagram Login y usa el ID de la cuenta profesional que recibirá los mensajes.'}</li>
        <li>Configura {wa ? 'BSC_CHAT_WHATSAPP_ACCOUNT y BSC_CHAT_WHATSAPP_WABA' : 'BSC_CHAT_INSTAGRAM_ACCOUNT'} y la versión de Graph en el servidor. Guarda el token de acceso, el secreto de la app y el token de verificación en Ajustes → Proveedores.</li>
        <li>Configura en Meta el webhook público y suscribe el campo <code>messages</code>.
          <code className="bsc-meta-setup__url">{local || demo ? 'https://tu-dominio.com/wp-json/bsc-chat/v1/' + route : base.href}</code>
          {local || demo ? <strong>Esta es una dirección de ejemplo. Meta necesita un dominio HTTPS público.</strong> : null}
        </li>
        <li>Con la salida en pausa, comprueba el reto y recibe un mensaje de prueba autorizado. En un entorno de ensayo, reanuda el canal, responde a esa persona y vuelve a comprobar la lista. La aceptación de Meta y la entrega al teléfono son pasos distintos.</li>
        {wa ? <li>Para avisos de cupos, configura el ID de la plantilla y sincroniza su aprobación con <code>wp bsc-chat sync-templates</code>. La consulta no envía mensajes.</li> : null}
      </ol>
      {demo || config.mode === 'simulation' ? <p>En simulación puedes probar el recorrido desde Practicar. Las claves y los envíos reales se validan por separado.</p> : null}
    </details>
  );
}

function Channel({ item, config, demo, client, onRefresh }) {
  const label = CHANNELS[item.channel] || item.channel;
  const open = item.steps.filter((step) => step.state !== 'done' && step.state !== 'not_applicable');
  const titleId = 'bsc-channels-title-' + item.channel;
  const evidence = readiness(config, item.channel, demo);
  return (
    <li className="bsc-set__channel" data-channel={item.channel} data-state={item.state}>
      <section aria-labelledby={titleId}>
        <div className="bsc-set__summary">
          <h2 id={titleId}>{label}</h2>
          <p className="bsc-set__state">{CHANNEL_STATE[item.state] || 'Sin comprobar'}</p>
        </div>
        <p className="bsc-set__activation" data-activation="">
          {demo || config.mode === 'simulation'
            ? evidence || 'Práctica local'
            : item.can_activate
            ? 'Listo para activar: todos los pasos están cumplidos.'
            : 'No se puede activar: ' + open.length + (open.length === 1 ? ' paso pendiente.' : ' pasos pendientes.')}
        </p>
        <details className="bsc-page__details">
          <summary>{item.next ? 'Revisar pasos pendientes' : 'Ver comprobaciones'}</summary>
          {item.next ? <p className="bsc-set__next" data-next=""><strong>Siguiente paso: </strong>{(STEPS[item.next.step] || item.next.step) + '. ' + (ACTIONS[item.next.action] || '')}</p> : null}
          <ol className="bsc-set__steps" aria-label={'Pasos de ' + label}>
            {item.steps.map((step) => <Step channel={item.channel} step={step} key={step.id} />)}
          </ol>
        </details>
        <MetaSetup channel={item.channel} config={config} demo={demo} />
        <ConnectionGuide connection={item.connection} client={client} onRefresh={onRefresh} />
      </section>
    </li>
  );
}

const valid = (data) => data && Array.isArray(data.channels) && data.channels.every((item) => item && typeof item.channel === 'string' && Array.isArray(item.steps));

export function Channels({ config, client }) {
  const [data, setData] = useState(null);
  const [status, setStatus] = useState('');
  const [firstFailed, setFirstFailed] = useState(false);
  const [notice, setNotice] = useState(false);
  const [fatal, setFatal] = useState(null);
  const [busy, setBusy] = useState(false);
  const busyRef = useRef(false);
  const fatalRef = useRef(null);
  const loaded = useRef(false);
  const alive = useRef(true);

  async function load() {
    if (fatalRef.current || busyRef.current) return;
    busyRef.current = true;
    setBusy(true);
    setNotice(false);
    setFirstFailed(false);
    if (loaded.current) setStatus('Actualizando…');
    try {
      const next = await client.get('channel-setup');
      if (!alive.current) return;
      if (!valid(next)) throw new Error('Respuesta no válida.');
      loaded.current = true;
      setData(next);
      setStatus('Lista actualizada.');
    } catch (error) {
      if (!alive.current) return;
      const kind = fatalKind(error);
      if (kind) {
        fatalRef.current = kind;
        setFatal(kind);
        setData(null);
        setStatus('');
        return;
      }
      if (loaded.current) {
        setStatus('');
        setNotice(true);
      } else {
        setFirstFailed(true);
      }
    } finally {
      busyRef.current = false;
      if (alive.current) setBusy(false);
    }
  }
  useEffect(() => {
    alive.current = true;
    load();
    return () => { alive.current = false; };
  }, []);

  if (fatal) {
    return (
      <div className="bsc-app__view bsc-set" data-view="settings-channels">
        <FatalState kind={fatal} heading="Activación de canales" config={config} forbidden="Tu permiso para ver la activación de canales fue retirado." />
      </div>
    );
  }
  return (
    <div className="bsc-app__view bsc-set bsc-set--channels" data-view="settings-channels" aria-busy={busy ? 'true' : undefined}>
      <header className="bsc-page__heading">
        <Heading>Activación de canales</Heading>
        {data ? <button type="button" className="bsc-app__button" data-refresh disabled={busy} onClick={load}>Actualizar</button> : null}
      </header>
      <p className="bsc-set__hint">Revisa qué falta para activar cada canal. Esta consulta usa los registros locales y no envía mensajes ni llama a Meta.</p>
      <p className="bsc-app__status" role="status" aria-live="polite" data-status>{status}</p>
      {notice ? (
        <Notice data-notice actions={<button type="button" className="bsc-app__button" data-notice-close onClick={() => setNotice(false)}>Cerrar aviso</button>}>
          <p data-notice-text>No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.</p>
          <p data-notice-next>Pulsa «Actualizar». Si sigue igual, avisa a quien administra el sitio.</p>
        </Notice>
      ) : null}
      {!data ? (
        <div className="bsc-set__load" data-load role="status" aria-live="polite">
          <span data-load-text>{firstFailed ? 'No se pudo leer el estado de los canales.' : 'Cargando los canales…'}</span>
          {firstFailed ? <span data-load-next>{' Pulsa «Reintentar». Si sigue igual, pide acceso o ayuda a quien administra el sitio.'}</span> : null}
          {firstFailed ? <button type="button" className="bsc-app__button" data-load-retry onClick={load}>Reintentar</button> : null}
        </div>
      ) : (
        <div data-main>
          {data.degraded ? <p className="bsc-app__manual bsc-set__degraded" data-degraded>No se pudieron leer todos los registros locales. Los pasos que dependen de ellos aparecen como «Sin comprobar».</p> : null}
          {data.channels.length === 0 ? <p className="bsc-set__empty" data-empty>No hay canales para mostrar.</p> : null}
          <ul className="bsc-set__list" data-channels aria-label="Canales">
            {data.channels.map((item) => <Channel item={item} key={item.channel} config={config} demo={Boolean(client.runId)} client={client} onRefresh={load} />)}
          </ul>
          {data.deepseek ? <ConnectionGuide connection={data.deepseek} client={client} onRefresh={load} /> : null}
        </div>
      )}
    </div>
  );
}

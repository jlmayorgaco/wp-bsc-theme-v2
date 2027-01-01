// Avisos e instalación en este dispositivo (CNX06, UX14). La suscripción es voluntaria y el aviso interno de la
// cabecera y de Inicio no depende de ella.
import { createElement, useEffect, useState } from '@wordpress/element';
import { classify } from '../api.js';
import { canInstall, device, install, onInstallable } from './pwa.js';

const TEXT = {
  loading: 'Comprobando los avisos de este dispositivo…',
  unsupported: 'Este navegador no admite avisos. Los chats en espera se siguen viendo aquí y en la cabecera.',
  unconfigured: 'Los avisos al dispositivo aún no están configurados. Los chats en espera se ven aquí y en la cabecera.',
  denied: 'El navegador tiene bloqueados los avisos de este sitio. Cámbialo en sus permisos; mientras tanto, los chats en espera se ven aquí y en la cabecera.',
  off: 'Recibe un aviso cuando un chat quede esperando. Solo dice el canal y el motivo, sin datos de la clienta.',
  on: 'Avisos activados en este dispositivo.',
};

const remover = (client) => (endpoint) => client.post('notify/subscriptions/delete', { endpoint });

async function read(client, config) {
  const notify = window.BscChat && window.BscChat.Notify;
  if (!notify || !notify.supported()) return { status: 'unsupported' };
  // Un permiso retirado en el navegador deja el extremo en el servidor. Un fallo se reintenta en la próxima visita.
  await notify.prune({ workerUrl: config.workerUrl, scope: config.scope, remove: remover(client) }).catch(() => {});
  const server = await client.get('notify');
  if (!server.public_key) return { status: 'unconfigured', server };
  let status = await notify.status(config.workerUrl, config.scope);
  // El navegador puede conservar una suscripción que el servidor ya borró, o la persona haber silenciado los avisos.
  if (status === 'on' && (server.subscriptions === 0 || !server.enabled || !server.push)) status = 'off';
  return { status, server };
}

export function Device({ client }) {
  const config = device();
  const [state, setState] = useState({ status: 'loading' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [installable, setInstallable] = useState(canInstall);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => onInstallable(setInstallable), []);
  useEffect(() => {
    let live = true;
    read(client, config).then((next) => {
      if (live) { setState(next); setError(''); }
    }).catch((failure) => {
      if (live) setError(classify(failure) === 'forbidden' ? 'Ya no tienes permiso para recibir avisos.' : 'No se pudo comprobar el estado de los avisos.');
    });
    return () => { live = false; };
  }, [client, attempt]);

  async function run(action) {
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      await action(window.BscChat.Notify);
      setState(await read(client, config));
    } catch (failure) {
      setError('No se pudo cambiar los avisos. Revisa la conexión e intenta de nuevo.');
    } finally {
      setBusy(false);
    }
  }

  const enable = () => run(async (notify) => {
    const result = await notify.enable({
      workerUrl: config.workerUrl,
      scope: config.scope,
      publicKey: state.server.public_key,
      save: (subscription) => client.post('notify/subscriptions', {
        endpoint: subscription.endpoint, p256dh: subscription.keys.p256dh, auth: subscription.keys.auth,
      }),
    });
    if (result === 'on') await client.post('notify/preferences', { enabled: true, push: true, mail: Boolean(state.server.mail) });
  });
  const disable = () => run((notify) => notify.disable({
    workerUrl: config.workerUrl,
    scope: config.scope,
    remove: remover(client),
  }));

  return (
    <section className="bsc-app__card" aria-labelledby="bsc-app-device" data-device data-device-state={state.status}>
      <h2 id="bsc-app-device">Avisos en este dispositivo</h2>
      <p role="status">{error && state.status === 'loading' ? '' : TEXT[state.status]}</p>
      {error ? (
        <div role="alert">
          <p>{error}</p>
          <button type="button" className="bsc-app__button" onClick={() => { setError(''); setAttempt((now) => now + 1); }}>Reintentar</button>
        </div>
      ) : null}
      {state.status === 'off' ? <button type="button" className="bsc-app__button bsc-app__button--solid" disabled={busy} onClick={enable}>Activar avisos</button> : null}
      {state.status === 'on' ? <button type="button" className="bsc-app__button" disabled={busy} onClick={disable}>Desactivar avisos</button> : null}
      {installable ? <p><button type="button" className="bsc-app__button" data-install onClick={() => install().catch(() => {})}>Instalar como aplicación</button></p> : null}
    </section>
  );
}

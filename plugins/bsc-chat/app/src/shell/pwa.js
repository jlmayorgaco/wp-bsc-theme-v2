// Worker, instalación y avisos de este dispositivo (CNX06, UX14).
// `window.bscChatDevice` solo lo entrega PHP en la pantalla de la aplicación a quien tiene permiso: sin él nada de esto actúa.
let promptEvent = null;
const listeners = new Set();

function offer(event) {
  promptEvent = event;
  listeners.forEach((listener) => listener(event !== null));
}

export function device() {
  return window.bscChatDevice || null;
}

// El navegador puede ofrecer la instalación antes de que Inicio se monte: se guarda al cargar el paquete.
window.addEventListener('beforeinstallprompt', (event) => {
  if (!device()) return;
  event.preventDefault();
  offer(event);
});
window.addEventListener('appinstalled', () => offer(null));

export function canInstall() {
  return promptEvent !== null;
}

export function onInstallable(listener) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** El aviso de instalación del navegador solo se puede mostrar una vez. */
export async function install() {
  const event = promptEvent;
  if (!event) return;
  offer(null);
  await event.prompt();
}

/** La aplicación se abrió desde su icono. */
export function standalone() {
  return Boolean(window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
}

/** Registra el worker sin pedir permiso de avisos. Un fallo no afecta a la aplicación. */
export function startWorker() {
  const config = device();
  const notify = window.BscChat && window.BscChat.Notify;
  if (!config || !notify) return;
  Promise.resolve().then(() => notify.register(config)).catch(() => {});
}

/** `bsc-chat:clear` cierra los avisos de espera; `bsc-chat:logout` borra cachés, suscripción y avisos. */
export function tellWorker(type) {
  const config = device();
  const workers = window.navigator.serviceWorker;
  if (!config || !workers) return;
  // Si el worker ya controla la página, el mensaje sale de inmediato, antes de que un cierre de sesión la abandone.
  if (workers.controller) {
    workers.controller.postMessage({ type });
    return;
  }
  workers.getRegistration(config.scope).then((registration) => {
    if (registration && registration.scope === config.scope && registration.active) registration.active.postMessage({ type });
  }).catch(() => {});
}

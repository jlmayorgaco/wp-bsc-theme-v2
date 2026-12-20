// Carcasa de la aplicación: cabecera, navegación y la vista de la ruta actual.
// Al cambiar de vista actualiza `document.title`, mueve el foco al h1 de la vista y lo anuncia en una región `aria-live`.
// El estado del centro de control (modo, cola, pausa) vive aquí porque la cabecera lo muestra en todas las secciones.
import { createElement, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { classify, isFatal } from '../api.js';
import { buildIndex, defaultPath, hrefOf, resolve, useRoute } from '../router.js';
import { Header } from './Header.jsx';
import { Nav } from './Nav.jsx';
import { Empty, Forbidden, RouteState } from './States.jsx';
import { createSession, purgeSession } from '../sections/conversations/store.js';
import { clearAssistantDraft } from '../sections/assistant/Assistant.jsx';
import { clearNames } from '../sections/conversations/List.jsx';

const NOTICE_MS = 10000;

/** Lectura compartida del tema `control` y las acciones que la cabecera y Inicio usan sobre ella. */
function useControl(live) {
  const [data, setData] = useState({ summary: null, error: null });
  const [notice, setNotice] = useState('');
  const resumeHandler = useRef(null);

  useEffect(() => live.subscribe('control', (event) => {
    if (event.type === 'data') {
      setData({ summary: event.data, error: null });
    } else {
      // Una falla de sesión o de permiso retira los datos; cualquier otra conserva los últimos para no dejar la pantalla vacía.
      setData((previous) => ({ summary: isFatal(event.error) ? null : previous.summary, error: event.error }));
    }
  }), [live]);

  useEffect(() => {
    if (notice === '') return undefined;
    const timer = window.setTimeout(() => setNotice(''), NOTICE_MS);
    return () => window.clearTimeout(timer);
  }, [notice]);

  return {
    summary: data.summary,
    error: data.error,
    notice,
    refresh: () => live.refresh('control'),
    announce: setNotice,
    fail: (error) => setData({ summary: null, error }),
    // SEC04: otra persona o sesión cerrada: se olvida el resumen y el aviso de la anterior.
    reset: () => { setData({ summary: null, error: null }); setNotice(''); },
    resume: (channel, opener) => { if (resumeHandler.current) resumeHandler.current(channel, opener); },
    onResume: (handler) => {
      resumeHandler.current = handler;
      return () => { if (resumeHandler.current === handler) resumeHandler.current = null; };
    },
  };
}

function useOnline() {
  const [online, setOnline] = useState(() => window.navigator.onLine !== false);
  useEffect(() => {
    const up = () => setOnline(true);
    const down = () => setOnline(false);
    window.addEventListener('online', up);
    window.addEventListener('offline', down);
    return () => { window.removeEventListener('online', up); window.removeEventListener('offline', down); };
  }, []);
  return online;
}

function titleOf(route) {
  if (route.kind === 'forbidden') return 'Sin acceso';
  if (route.kind === 'missing') return 'No encontramos esta sección';
  return route.tab.title;
}

/**
 * @param {{config:object, client:object, live:object, views:Object<string,Function>}} props
 */
export function Shell({ config, client, live, views }) {
  const index = useMemo(() => buildIndex(config, views), [config, views]);
  const fallback = defaultPath(index);
  const path = useRoute(fallback);
  const route = useMemo(() => resolve(path, index), [path, index]);
  const control = useControl(live);
  const online = useOnline();
  const [role, setRole] = useState(live.role());
  const [announcement, setAnnouncement] = useState('');
  const main = useRef(null);
  const base = useRef(window.document.title);
  const first = useRef(true);
  const lastTab = useRef('');
  // Última entrada del usuario: solo con teclado el título que recibe el foco dibuja contorno (UX01).
  const keyboard = useRef(false);

  useEffect(() => {
    const onKey = () => { keyboard.current = true; };
    const onPointer = () => { keyboard.current = false; };
    window.addEventListener('keydown', onKey, true);
    window.addEventListener('pointerdown', onPointer, true);
    return () => {
      window.removeEventListener('keydown', onKey, true);
      window.removeEventListener('pointerdown', onPointer, true);
    };
  }, []);

  // El primer rol se anuncia al suscribir el tema, antes de que este efecto escuche: se lee una vez.
  useEffect(() => {
    setRole(live.role());
    return live.onRole(setRole);
  }, [live]);

  useEffect(() => {
    const title = titleOf(route);
    const focusPath = route.tab?.route === '/conversaciones' ? route.tab.route : path;
    window.document.title = title + ' ‹ ' + base.current;
    if (first.current) {
      first.current = false;
      lastTab.current = focusPath;
      return;
    }
    // Dentro de una misma sección (p. ej. de un chat a otro) la vista decide su foco; aquí solo se cambia de sección.
    const sameTab = lastTab.current === focusPath;
    lastTab.current = focusPath;
    if (sameTab) return;
    setAnnouncement(title + (route.tab ? ', sección ' + route.tab.sectionLabel : ''));
    const heading = main.current ? main.current.querySelector('h1') : null;
    if (heading) {
      // El foco se mueve para el lector de pantalla; sin teclado de por medio (ratón, Atrás, enlace) no se dibuja recuadro.
      if (!keyboard.current) {
        heading.setAttribute('data-quiet', '');
        heading.addEventListener('blur', () => heading.removeAttribute('data-quiet'), { once: true });
      }
      heading.focus({ preventScroll: true });
      if (window.scrollY > 0) window.scrollTo(0, 0);
    }
  }, [path]);

  const View = route.kind === 'view' ? views[route.tab.route] : null;
  // UX06: la salida de una ruta sin permiso o inexistente es siempre una pantalla que esta persona sí puede abrir: Inicio si lo
  // tiene; si no, la primera sección autorizada (hay roles sin Inicio ni Conversaciones). Sin ninguna, no se ofrece enlace.
  const home = index.tabs.find((tab) => tab.section === 'inicio');
  const exit = home || index.tabs.find((tab) => tab.route === fallback) || null;
  const exitLabel = !exit ? '' : exit === home ? 'Volver a Inicio' : 'Ir a ' + exit.sectionLabel;
  const inbox = Boolean(View && route.tab.route === '/conversaciones');
  const frame = useRef(null);
  // Los borradores viven aquí, solo en memoria, para sobrevivir a cambiar de hilo o de sección (MSG01). No sobreviven a
  // recargar. Se purgan al cambiar de persona, al perder el acceso (403), al cerrar la sesión, al desmontar y al recargar.
  // Con 401 se conservan.
  const lastSession = useRef(null);
  const session = useMemo(() => {
    purgeSession(lastSession.current);
    lastSession.current = createSession(config.userId);
    return lastSession.current;
  }, [config.userId]);
  // SEC04: la purga alcanza a toda la aplicación, no solo a los borradores. `wave` cambia la clave de las vistas: cada una
  // se desmonta y la siguiente nace sin hilos, historial, bolsa, pedidos, clienta ni formularios de la anterior.
  const [wave, setWave] = useState(0);
  const [ended, setEnded] = useState(false);
  const user = useRef(config.userId);
  useEffect(() => {
    // Solo el permiso retirado purga; con la sesión vencida la persona sigue siendo la misma y conserva lo escrito.
    if (isFatal(control.error) && classify(control.error) === 'forbidden') {
      purgeSession(session);
      clearAssistantDraft();
      clearNames();
      live.purge();
      setWave((now) => now + 1);
    }
  }, [session, control.error]);
  // Otra pestaña perdió el permiso: aquí se purga igual que con un 403 propio (el transporte ya olvidó lo suyo).
  useEffect(() => live.onPurge(() => {
    purgeSession(lastSession.current);
    clearAssistantDraft();
    clearNames();
    control.reset();
    setWave((now) => now + 1);
  }), [live]);
  useEffect(() => {
    if (user.current === config.userId) return;
    user.current = config.userId;
    clearAssistantDraft();
    clearNames();
    live.purge();
    control.reset();
    setWave((now) => now + 1);
  }, [config.userId]);
  // Cerrar la sesión desde esta pantalla (el enlace de la barra de WordPress): se descarta todo antes de salir. El clic
  // sigue su camino. Si la página vuelve de la caché del navegador, solo encuentra este aviso.
  useEffect(() => {
    const onClick = (event) => {
      const link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
      if (!link || !/[?&]action=logout(?:&|$)/.test(link.getAttribute('href') || '')) return;
      purgeSession(lastSession.current);
      clearAssistantDraft();
      clearNames();
      live.purge();
      live.destroy();
      control.reset();
      setEnded(true);
    };
    window.document.addEventListener('click', onClick, true);
    return () => window.document.removeEventListener('click', onClick, true);
  }, [live]);
  useEffect(() => () => purgeSession(lastSession.current), []);

  // Solo Inicio depende del resumen en vivo. Los pulsos de la barra no deben redibujar formularios ni informes.
  const homeControl = route.tab?.route === '/inicio' ? control : null;
  const content = useMemo(() => View && !ended ? (
    <View key={'u' + config.userId + ':' + wave} config={config} index={index} client={client} live={live} control={homeControl} route={route} session={inbox ? session : undefined} />
  ) : null, [View, config, index, client, live, homeControl, route, session, inbox, wave, ended]);

  // La barra, los avisos y los márgenes de wp-admin pueden cambiar después del montaje.
  // Solo la bandeja ocupa el alto restante. El menú lateral conserva el control de su ancho.
  useLayoutEffect(() => {
    if (!inbox) return undefined;
    const node = frame.current;
    const viewport = window.visualViewport;
    const measure = () => {
      const top = node.getBoundingClientRect().top + window.scrollY;
      const height = Math.floor((viewport?.height || window.innerHeight) - top - 12);
      node.style.setProperty('--bsc-inbox-height', height + 'px');
    };
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(node.closest('#wpbody-content') || node);
    viewport?.addEventListener('resize', measure);
    window.addEventListener('resize', measure);
    return () => {
      observer.disconnect();
      viewport?.removeEventListener('resize', measure);
      window.removeEventListener('resize', measure);
      node.style.removeProperty('--bsc-inbox-height');
    };
  }, [inbox]);

  return (
    <div className="bsc-app__frame" data-live={role} data-inbox={inbox || undefined} ref={frame}>
      <Header config={config} index={index} client={client} control={control} active={route.tab?.section} />
      <div className="bsc-app__banners" role="status" aria-live="polite">
        {online ? null : <p className="bsc-app__banner bsc-app__banner--warn" data-banner="offline">Sin conexión. Los datos se actualizan solos cuando regrese la red.</p>}
        {control.notice ? <p className="bsc-app__banner" data-banner="notice">{control.notice}</p> : null}
      </div>
      <div className="bsc-app__main" ref={main} id="bsc-app-main">
        {View ? <Nav index={index} tab={route.tab} /> : null}
        {/* wp-admin ya envuelve la página en role="main": un segundo <main> duplicaría el punto de referencia. */}
        {ended ? (
          <Empty heading="Chat BSC" title="Sesión cerrada" text="Se descartó lo que estaba en pantalla. Recarga la página o inicia sesión de nuevo para volver a entrar.">
            {config.loginUrl ? <a className="bsc-app__button" href={config.loginUrl}>Iniciar sesión</a> : null}
          </Empty>
        ) : content || (route.kind === 'forbidden' ? (
          <Forbidden heading="Sin acceso" text="No tienes permiso para ver esta sección." href={exit ? hrefOf(exit) : ''} linkText={exitLabel} />
        ) : route.kind === 'missing' ? (
          <Empty heading="No encontramos esta sección" text="La dirección no corresponde a ninguna sección de Chat BSC.">
            {exit ? <a className="bsc-app__button" href={hrefOf(exit)}>{home ? 'Volver al inicio' : exitLabel}</a> : null}
          </Empty>
        ) : <RouteState kind={route.kind} tab={route.tab} homeHref="" />)}
      </div>
      <p className="bsc-app__sr" role="status" aria-live="polite" data-announce>{announcement}</p>
    </div>
  );
}

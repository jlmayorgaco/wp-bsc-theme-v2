// Carcasa de la aplicación: cabecera, navegación y la vista de la ruta actual.
// Al cambiar de vista actualiza `document.title`, mueve el foco al h1 de la vista y lo anuncia en una región `aria-live`.
// El estado del centro de control (modo, cola, pausa) vive aquí porque la cabecera lo muestra en todas las secciones.
import { createElement, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { isFatal } from '../api.js';
import { buildIndex, defaultPath, hrefOf, resolve, useRoute } from '../router.js';
import { Header } from './Header.jsx';
import { Nav } from './Nav.jsx';
import { RouteState } from './States.jsx';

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
  const route = resolve(path, index);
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
    window.document.title = title + ' ‹ ' + base.current;
    if (first.current) {
      first.current = false;
      lastTab.current = route.tab ? route.tab.route : path;
      return;
    }
    // Dentro de una misma sección (p. ej. de un chat a otro) la vista decide su foco; aquí solo se cambia de sección.
    const tabRoute = route.tab ? route.tab.route : path;
    const sameTab = lastTab.current === tabRoute;
    lastTab.current = tabRoute;
    if (sameTab) return;
    setAnnouncement(title + (route.tab ? ', sección ' + route.tab.sectionLabel : ''));
    const heading = main.current ? main.current.querySelector('h1') : null;
    if (heading) {
      // El foco se mueve para el lector de pantalla; sin teclado de por medio (ratón, Atrás, enlace) no se dibuja recuadro.
      if (!keyboard.current) {
        heading.setAttribute('data-quiet', '');
        heading.addEventListener('blur', () => heading.removeAttribute('data-quiet'), { once: true });
      }
      heading.focus();
    }
  }, [path]);

  const View = route.kind === 'view' ? views[route.tab.route] : null;
  const home = index.tabs.find((tab) => tab.section === 'inicio');

  return (
    <div className="bsc-app__frame" data-live={role}>
      <Header config={config} index={index} client={client} control={control} />
      <Nav index={index} route={route} />
      <div className="bsc-app__banners" role="status" aria-live="polite">
        {online ? null : <p className="bsc-app__banner bsc-app__banner--warn" data-banner="offline">Sin conexión. Los datos se actualizan solos cuando regrese la red.</p>}
        {control.notice ? <p className="bsc-app__banner" data-banner="notice">{control.notice}</p> : null}
      </div>
      <div className="bsc-app__main" ref={main} id="bsc-app-main">
        {/* wp-admin ya envuelve la página en role="main": un segundo <main> duplicaría el punto de referencia. */}
        {View
          ? <View config={config} index={index} client={client} live={live} control={control} route={route} />
          : <RouteState kind={route.kind} tab={route.tab} homeHref={home ? hrefOf(home) : ''} />}
      </div>
      <p className="bsc-app__sr" role="status" aria-live="polite" data-announce>{announcement}</p>
    </div>
  );
}

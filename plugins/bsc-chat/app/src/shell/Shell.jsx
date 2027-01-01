// Carcasa de la aplicación: cabecera, navegación y la vista de la ruta actual.
// Al cambiar de vista actualiza `document.title`, mueve el foco al h1 de la vista y lo anuncia en una región `aria-live`.
// El estado del centro de control (modo, cola, pausa) vive aquí porque la cabecera lo muestra en todas las secciones.
import { createElement, useEffect, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { classify, isFatal, uuid } from '../api.js';
import { createLive } from '../live.js';
import { buildIndex, defaultPath, hrefOf, navigate, resolve, useRoute } from '../router.js';
import { Header } from './Header.jsx';
import { Search, useSearchShortcut } from './Search.jsx';
import { Nav } from './Nav.jsx';
import { Empty, Forbidden, RouteState } from './States.jsx';
import { startWorker, tellWorker } from './pwa.js';
import { createSession, purgeSession } from '../sections/conversations/store.js';
import { clearAssistantDraft } from '../sections/assistant/Assistant.jsx';
import { clearNames } from '../sections/conversations/List.jsx';
import { createDemoClient, DEMO_EVENT, forgetDemo, rememberDemo, storedDemo } from '../sections/simulation/DemoClient.js';
import Practice from '../sections/simulation/Practice.jsx';

const NOTICE_MS = 10000;

// La ruta de tienda pertenece a esta pestaña y a esta ejecución.
function storeReturn(user, run, path) {
  try {
    const key = 'bsc-chat-return:' + user;
    if (path) window.sessionStorage.setItem(key, JSON.stringify({ run, path }));
    else window.sessionStorage.removeItem(key);
  } catch (error) { /* almacenamiento no disponible */ }
}

function readReturn(user, run) {
  try {
    const value = JSON.parse(window.sessionStorage.getItem('bsc-chat-return:' + user) || 'null');
    return value?.run === run && /^\/[a-z0-9_/-]+$/i.test(value.path) ? value.path : '';
  } catch (error) { return ''; }
}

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
export function Shell({ config, client: storeClient, live: storeLive, views }) {
  const index = useMemo(() => buildIndex(config, views), [config, views]);
  // SIM09: fuente de datos. La tienda es la que llega por props; la demostración es una ejecución aislada con su propio cliente,
  // su propia capa `live` (concesión, canal y ETag propios) y su propia sesión de borradores. Mientras hay demostración, ninguna
  // vista recibe el cliente ni la capa de la tienda: no existe un camino de respaldo hacia la API comercial.
  const [demo, setDemo] = useState(() => config.capabilities?.includes('bsc_chat_simulate') ? storedDemo(config.userId) : null);
  const [expired, setExpired] = useState(false);
  const source = useMemo(() => {
    if (!demo) return { client: storeClient, live: storeLive, demo: null };
    const demoClient = createDemoClient({ client: storeClient, runId: demo.run_id, onExpired: () => setExpired(true) });
    return { client: demoClient, live: createLive({ client: demoClient, scope: demoClient.scope }), demo };
  }, [demo ? demo.run_id : '', storeClient, storeLive]);
  const { client, live } = source;
  useEffect(() => () => {
    // Al cambiar de fuente o desmontar: se cierra la demostración (se cancela lo pendiente y se descarta lo tardío).
    if (source.demo) { source.live.destroy(); source.client.dispose(); }
  }, [source]);
  const fallback = defaultPath(index);
  const path = useRoute(fallback);
  const route = useMemo(() => resolve(path, index), [path, index]);
  const control = useControl(live);
  const online = useOnline();
  const [searchOpen, setSearchOpen] = useState(false);
  const searchOpener = useRef(null);
  function openSearch() { const active = document.activeElement; searchOpener.current = active?.closest('.bsc-conv__disclosure')?.querySelector('button') || active; setSearchOpen(true); }
  function closeSearch(restore = true) { setSearchOpen(false); if (restore) window.requestAnimationFrame(() => { if (searchOpener.current?.isConnected) searchOpener.current.focus(); }); }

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

  useEffect(startWorker, []);
  // CNX06: con la cola de la tienda vacía, los avisos de espera ya mostrados en este dispositivo sobran.
  const waiting = demo ? undefined : control.summary?.attention?.waiting;
  useEffect(() => { if (waiting === 0) tellWorker('bsc-chat:clear'); }, [waiting]);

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
  const storeSession = useMemo(() => {
    purgeSession(lastSession.current);
    lastSession.current = createSession(config.userId);
    return lastSession.current;
  }, [config.userId]);
  // Los borradores de la demostración son otros: nunca se mezclan con los de la tienda y se descartan al salir. Los de la tienda
  // se conservan mientras dura la demostración para recuperarlos al volver (siguen solo en memoria).
  const lastDemoSession = useRef(null);
  const demoSession = useMemo(() => {
    purgeSession(lastDemoSession.current);
    lastDemoSession.current = demo ? createSession(config.userId, true) : null;
    return lastDemoSession.current;
  }, [config.userId, demo ? demo.run_id : '']);
  const session = demo ? demoSession : storeSession;
  // SEC04: la purga alcanza a toda la aplicación, no solo a los borradores. `wave` cambia la clave de las vistas: cada una
  // se desmonta y la siguiente nace sin hilos, historial, bolsa, pedidos, clienta ni formularios de la anterior.
  const [wave, setWave] = useState(0);
  const [ended, setEnded] = useState(false);
  useSearchShortcut(!ended && !(demo && expired), openSearch);
  const user = useRef(config.userId);
  // SIM09: la demostración es parte de lo que purga SEC04. Un 403, otra persona, el cierre de sesión o la purga de otra pestaña
  // la cierran igual que a la tienda: se descartan sus borradores, su caché y su ejecución, y la persona vuelve a la tienda.
  const demoRef = useRef(demo);
  demoRef.current = demo;
  const savedPath = useRef(readReturn(config.userId, demo?.run_id));
  const entering = useRef(false);
  const entryVersion = useRef(0);
  const [demoBusy, setDemoBusy] = useState(false);
  const [allowance, setAllowance] = useState(config.practiceAI);
  const [practice, setPractice] = useState(null);
  const practiceOpener = useRef(null);
  const openPractice = (channel = 'whatsapp') => {
    practiceOpener.current = document.activeElement;
    setPractice(channel);
  };
  const actions = useRef({});
  const closeDemo = (message, remove = true) => {
    const current = demoRef.current;
    if (!current) return;
    entryVersion.current += 1;
    setPractice(false);
    demoRef.current = null;
    forgetDemo(user.current);
    storeReturn(user.current, '', '');
    // Se borra solo el mundo de esta ejecución; si falla, caduca sola.
    if (remove) storeClient.del('simulation/runs/' + current.run_id, { confirm: true }).catch(() => {});
    purgeSession(lastDemoSession.current);
    clearAssistantDraft();
    clearNames();
    // Lo leído de la tienda antes de la demostración no se entrega al volver: se vuelve a pedir y el servidor confirma el permiso.
    storeLive.reset();
    control.reset();
    if (message) control.announce(message);
    setExpired(false);
    setDemo(null);
    setWave((now) => now + 1);
    if (savedPath.current) {
      navigate(savedPath.current, { replace: true });
      savedPath.current = '';
    }
  };
  const enterDemo = async (scenario, seed, practiceNow = false) => {
    if (entering.current) return;
    entering.current = true;
    setDemoBusy(true);
    const version = ++entryVersion.current;
    try {
      if (!config.capabilities?.includes('bsc_chat_simulate')) return;
      const created = await storeClient.post('simulation/runs', seed === undefined ? { scenario } : { scenario, seed }, { key: uuid() });
      const next = { run_id: created.run.run_id, scenario, generation: created.run.generation };
      if (version !== entryVersion.current) {
        storeClient.del('simulation/runs/' + next.run_id, { confirm: true }).catch(() => {});
        return;
      }
      const previous = demoRef.current;
      if (previous) {
        storeClient.del('simulation/runs/' + previous.run_id, { confirm: true }).catch(() => {});
        purgeSession(lastDemoSession.current);
      } else savedPath.current = path;
      rememberDemo(user.current, next);
      storeReturn(user.current, next.run_id, savedPath.current);
      clearAssistantDraft();
      clearNames();
      storeLive.reset();
      control.reset();
      demoRef.current = next;
      setExpired(false);
      setDemo(next);
      if (practiceNow) setPractice('whatsapp');
      setWave((now) => now + 1);
      // La ruta de un hilo o de una ficha de la tienda no existe en la demostración: se queda en la sección.
      if (route.tab && path !== route.tab.route) navigate(route.tab.route, { replace: true });
    } catch (error) {
      control.announce(error && error.status === 429 ? 'Ya tienes demostraciones abiertas. Cierra una antes de abrir otra.' : 'No se pudo abrir la demostración. Intenta de nuevo.');
    } finally {
      entering.current = false;
      setDemoBusy(false);
    }
  };
  actions.current = { enter: enterDemo, close: closeDemo };
  useEffect(() => {
    const onDemo = (event) => {
      const detail = (event && event.detail) || {};
      if (detail.action === 'enter' && typeof detail.scenario === 'string') actions.current.enter(detail.scenario, Number.isInteger(detail.seed) ? detail.seed : undefined);
      else if (detail.action === 'exit') actions.current.close('Saliste de la demostración. Vuelves a ver los datos de la tienda.');
    };
    window.addEventListener(DEMO_EVENT, onDemo);
    return () => window.removeEventListener(DEMO_EVENT, onDemo);
  }, []);
  useEffect(() => {
    // Solo el permiso retirado purga; con la sesión vencida la persona sigue siendo la misma y conserva lo escrito.
    if (isFatal(control.error) && classify(control.error) === 'forbidden') {
      purgeSession(storeSession);
      purgeSession(lastDemoSession.current);
      clearAssistantDraft();
      clearNames();
      live.purge();
      // La purga de la demostración también sale por el canal de la tienda: se descarta su caché y la de las demás pestañas.
      if (storeLive !== live) storeLive.purge();
      if (demoRef.current) closeDemo('Se cerró la demostración porque tu acceso cambió.', false);
      else {
        // Permiso retirado en la tienda: el dispositivo tampoco conserva la suscripción. El servidor ya la borra.
        tellWorker('bsc-chat:logout');
        setWave((now) => now + 1);
      }
    }
  }, [session, control.error]);
  // Otra pestaña perdió el permiso: aquí se purga igual que con un 403 propio (el transporte ya olvidó lo suyo).
  useEffect(() => live.onPurge(() => {
    purgeSession(lastSession.current);
    purgeSession(lastDemoSession.current);
    clearAssistantDraft();
    clearNames();
    storeLive.reset();
    if (demoRef.current) { closeDemo('Se cerró la demostración porque tu acceso cambió.', false); return; }
    control.reset();
    setWave((now) => now + 1);
  }), [live]);
  useEffect(() => {
    if (user.current === config.userId) return;
    // La demostración de la persona anterior no se conserva ni se reanuda con otra sesión.
    forgetDemo(user.current);
    storeReturn(user.current, '', '');
    entryVersion.current += 1;
    setPractice(false);
    savedPath.current = '';
    user.current = config.userId;
    clearAssistantDraft();
    clearNames();
    live.purge();
    if (storeLive !== live) storeLive.purge();
    if (demoRef.current) {
      // La ejecución era de la persona anterior: no se reutiliza ni se intenta borrar con otra sesión.
      demoRef.current = null;
      purgeSession(lastDemoSession.current);
      setExpired(false);
      setDemo(config.capabilities?.includes('bsc_chat_simulate') ? storedDemo(config.userId) : null);
    }
    control.reset();
    setWave((now) => now + 1);
  }, [config.userId]);
  // Cerrar la sesión desde esta pantalla (el enlace de la barra de WordPress): se descarta todo antes de salir. El clic
  // sigue su camino. Si la página vuelve de la caché del navegador, solo encuentra este aviso.
  useEffect(() => {
    const onClick = (event) => {
      const link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
      if (!link || !/[?&]action=logout(?:&|$)/.test(link.getAttribute('href') || '')) return;
      entryVersion.current += 1;
      setPractice(false);
      purgeSession(lastSession.current);
      purgeSession(lastDemoSession.current);
      clearAssistantDraft();
      clearNames();
      live.purge();
      if (storeLive !== live) storeLive.purge();
      live.destroy();
      // CNX06/UX14: el dispositivo no conserva cachés, suscripción ni avisos de quien sale.
      tellWorker('bsc-chat:logout');
      if (demoRef.current) {
        // Se intenta borrar la ejecución antes de salir; si el clic ya navegó, caduca sola. La tienda deja de consultar también.
        storeClient.del('simulation/runs/' + demoRef.current.run_id, { confirm: true }).catch(() => {});
        forgetDemo(user.current);
        storeReturn(user.current, '', '');
        storeLive.destroy();
      }
      control.reset();
      setEnded(true);
    };
    window.document.addEventListener('click', onClick, true);
    return () => window.document.removeEventListener('click', onClick, true);
  }, [live]);
  useEffect(() => () => { purgeSession(lastSession.current); purgeSession(lastDemoSession.current); }, []);

  // Solo Inicio depende del resumen en vivo. Los pulsos de la barra no deben redibujar formularios ni informes.
  const homeControl = route.tab?.route === '/inicio' ? control : null;
  const content = useMemo(() => View && !ended ? (
    <View key={'u' + config.userId + ':' + (demo ? demo.run_id : 'tienda') + ':' + wave} config={config} index={index} client={client} live={live} control={homeControl} route={route} session={inbox ? session : undefined} onPractice={demo && inbox ? openPractice : undefined} />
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
      <Header config={config} index={index} client={client} control={control} active={route.tab?.section} onSearch={openSearch} simulation={{
        demo, allowed: Boolean(config.capabilities?.includes('bsc_chat_simulate')) && !ended, busy: demoBusy,
        onEnter: enterDemo,
        onExit: () => closeDemo('Saliste de la demostración. Vuelves a ver los datos de la tienda.'),
        directPractice: config.practiceCatalog === true,
        onPractice: () => {
          if (demo) return openPractice();
          if (config.practiceCatalog !== true) return;
          practiceOpener.current = document.activeElement;
          return enterDemo('tienda_minima', undefined, true);
        },
      }} />
      <div className="bsc-app__banners" role="status" aria-live="polite">
        {demo ? (
          <p className="bsc-app__banner" data-banner="demo">
            <strong>Demostración</strong>{expired ? ' caducada. ' : ' · ' + (demo.scenario === 'tienda_completa' ? '50 perfiles' : '8 perfiles') + ' · sin envíos'}
            <button type="button" className="bsc-app__button" data-demo-exit onClick={() => closeDemo('Saliste de la demostración. Vuelves a ver los datos de la tienda.')}>Salir de la demostración</button>
          </p>
        ) : null}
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
        ) : demo && expired ? (
          <Empty heading="Demostración" title="La demostración caducó" text="Se borró su información ficticia. No se cambió a los datos de la tienda: elige qué hacer.">
            <button type="button" className="bsc-app__button" data-demo-restart onClick={() => enterDemo(demo.scenario)}>Abrir otra demostración</button>
            <button type="button" className="bsc-app__button" data-demo-leave onClick={() => closeDemo('Saliste de la demostración. Vuelves a ver los datos de la tienda.', false)}>Volver a la tienda</button>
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
      {searchOpen && !ended && !(demo && expired) ? <Search key={config.userId + ':' + (demo?.run_id || 'store')} config={config} index={index} client={client} demo={Boolean(demo)} onClose={closeSearch} /> : null}
      {practice && demo && !expired && !ended ? <Practice initialChannel={practice} client={storeClient} demo={demo} remaining={allowance} setRemaining={setAllowance} storeCatalog={config.practiceCatalog === true}
        onForbidden={() => closeDemo('Se cerró la demostración porque tu acceso cambió.', false)}
        onClose={() => {
        setPractice(false);
        window.requestAnimationFrame(() => { if (practiceOpener.current?.isConnected) practiceOpener.current.focus(); });
      }} onChange={() => { live.refresh('inbox'); live.refresh('control'); setWave((now) => now + 1); }} /> : null}
    </div>
  );
}

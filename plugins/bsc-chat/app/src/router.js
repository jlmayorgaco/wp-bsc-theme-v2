// Router por hash de la aplicación: `admin.php?page=bsc-chat#/asistente/conocimiento`.
// Atrás, adelante, recargar y abrir en otra pestaña funcionan porque la ruta vive en la URL y no hay estado oculto.
// El servidor decide qué secciones existen para esta persona (`config.sections`); el router solo las busca.
import { createElement, useEffect, useState } from '@wordpress/element';

const FALLBACK = '/inicio';

/** `#/asistente/conocimiento?x=1` -> `/asistente/conocimiento`. Cualquier otra cosa devuelve ''. */
export function pathFromHash(hash) {
  const raw = String(hash || '').replace(/^#/, '').split('?')[0];
  if (!raw.startsWith('/')) return '';
  return raw.length > 1 ? raw.replace(/\/+$/, '') : '/';
}

export function currentPath(win = window) {
  return pathFromHash(win.location.hash);
}

/** Cambia de vista sin recargar. `replace` no deja entrada en el historial (redirecciones internas). */
export function navigate(path, { replace = false, win = window } = {}) {
  const target = '#' + path;
  if (win.location.hash === target) return;
  if (replace) win.history.replaceState(null, '', target);
  else win.location.hash = target;
  // replaceState no emite hashchange: se avisa a mano para que las vistas se enteren.
  if (replace) win.dispatchEvent(new win.HashChangeEvent('hashchange'));
}

/**
 * Índice de rutas a partir de la configuración del servidor.
 * `views` son las secciones ya migradas, por ruta: una pestaña sin vista nueva sigue abriendo su URL PHP (`legacyUrl`).
 * @param {{sections:Array, known:Array<string>}} config
 * @param {Object<string,Function>} views
 */
export function buildIndex(config, views = {}) {
  const tabs = [];
  config.sections.forEach((section) => {
    section.tabs.forEach((tab, position) => tabs.push({
      ...tab,
      native: Object.prototype.hasOwnProperty.call(views, tab.route),
      section: section.key,
      sectionLabel: section.label,
      first: position === 0,
    }));
  });
  return { tabs, sections: config.sections, known: new Set(config.known || []) };
}

/** La bandeja es la entrada del equipo que puede leerla. Se respetan enlaces directos y otros roles. */
export function defaultPath(index) {
  const inbox = index.tabs.find((tab) => tab.native && tab.route === '/conversaciones');
  if (inbox) return inbox.route;
  const migrated = index.tabs.find((tab) => tab.native);
  return (migrated || index.tabs[0] || { route: FALLBACK }).route;
}

function under(path, route) {
  return path === route || path.startsWith(route + '/');
}

/**
 * Decide qué mostrar para una ruta.
 *  - `view`: la sección ya vive en la aplicación (`tab.native`).
 *  - `legacy`: es una pantalla permitida que aún se abre en su vista PHP.
 *  - `forbidden`: la ruta existe pero esta persona no tiene permiso.
 *  - `missing`: la ruta no existe.
 */
export function resolve(path, index) {
  let match = null;
  index.tabs.forEach((tab) => {
    if (under(path, tab.route) && (!match || tab.route.length > match.route.length)) match = tab;
  });
  // `/asistente` equivale a la primera pestaña de la sección.
  if (!match) match = index.tabs.find((tab) => tab.first && path === '/' + tab.section) || null;
  if (match) return { kind: match.native ? 'view' : 'legacy', tab: match, path };
  const known = [...index.known].some((route) => under(path, route));
  return { kind: known ? 'forbidden' : 'missing', tab: null, path };
}

/** Ruta actual como estado de React. Vacía, se reemplaza por la ruta de entrada. */
export function useRoute(fallback) {
  const [path, setPath] = useState(() => currentPath());
  useEffect(() => {
    const sync = () => {
      const now = currentPath();
      if (now === '') navigate(fallback, { replace: true });
      else setPath(now);
    };
    window.addEventListener('hashchange', sync);
    sync();
    return () => window.removeEventListener('hashchange', sync);
  }, [fallback]);
  return path || fallback;
}

/** Enlace a una ruta de la aplicación. El hash lo resuelve el navegador, sin recargar la página. */
export function Link({ to, children, ...props }) {
  return createElement('a', { href: '#' + to, ...props }, children);
}

/** Destino de una pestaña: la ruta de la aplicación si ya está migrada o su URL PHP si no. */
export function hrefOf(tab) {
  return tab.native ? '#' + tab.route : tab.legacyUrl;
}

/** Destino de una sección: el de su primera pestaña. Vacío si la persona no ve la sección. */
export function sectionHref(index, key) {
  const section = index.sections.find((item) => item.key === key);
  return section && section.tabs.length > 0 ? hrefOf(index.tabs.find((tab) => tab.section === key && tab.first)) : '';
}

/** Va a un destino de `hrefOf`: un hash cambia de vista sin recargar; una URL PHP solo si es de wp-admin en este sitio. */
export function go(href, win = window) {
  if (href.startsWith('#')) {
    navigate(href.slice(1), { win });
    return;
  }
  let url;
  try { url = new URL(href, win.location.href); } catch (error) { return; }
  if (url.origin === win.location.origin && url.pathname.includes('/wp-admin/')) win.location.assign(url.href);
}

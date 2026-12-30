// Piezas comunes de las cinco pantallas del Asistente (APP03): diálogo nativo, aviso, claves de idempotencia y fechas.
// Todo texto del servidor entra como texto de React: nada se interpreta como HTML.
import { createElement, useEffect, useRef } from '@wordpress/element';
import { classify, uuid } from '../../api.js';
import { Forbidden, SessionExpired } from '../../shell/States.jsx';

export const CLASS = 'bsc-asst';

/** Fecha corta de Colombia, igual que las pantallas PHP. */
export function when(iso, fallback = 'fecha desconocida') {
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return fallback;
  return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }).format(date).replace(/\.$/, '');
}

export const clip = (text, size) => (text.length > size ? text.slice(0, size - 1) + '…' : text);
export const points = (text) => Array.from(text).length;

/**
 * Claves de idempotencia por intento: la misma clave mientras el cuerpo sea el mismo, de modo que reintentar tras una
 * respuesta perdida o un 5xx no repite el efecto. Un 4xx libera la clave (ya hubo respuesta).
 */
export function createAttempts() {
  const map = new Map();
  return {
    keyFor(signature) {
      if (!map.has(signature)) map.set(signature, uuid());
      return map.get(signature);
    },
    release(signature) { map.delete(signature); },
    clear() { map.clear(); },
  };
}

/** Falla de sesión o de permiso: la vista deja de pintar datos y lo dice. `null` si la falla no es de ese tipo. */
export function fatalKind(error) {
  const kind = classify(error);
  return kind === 'session' || kind === 'forbidden' ? kind : null;
}

/** Estado de sesión vencida o permiso retirado, con el texto de cada pantalla. */
export function FatalState({ kind, heading, config, forbidden }) {
  return kind === 'session'
    ? <SessionExpired heading={heading} loginUrl={config.loginUrl} />
    : <Forbidden heading={heading} text={forbidden} href={config.appUrl + '#/inicio'} />;
}

/** Aviso en línea (amarillo de la aplicación) con acciones opcionales. */
export function Notice({ children, actions, role = 'alert', ...rest }) {
  return (
    <div className="bsc-app__manual bsc-asst__notice" role={role} {...rest}>
      {children}
      {actions ? <div className="bsc-asst__actions">{actions}</div> : null}
    </div>
  );
}

/**
 * Diálogo nativo modal. `open` lo abre y lo cierra; Escape y «cancel» llaman a `onCancel` (la vista decide si cierra).
 * El foco vuelve al elemento que lo tenía al abrir, o al que la vista indique en `returnTo`.
 */
export function Modal({ open, onCancel, labelledBy, className = '', children, focus }) {
  const ref = useRef(null);
  const origin = useRef(null);
  useEffect(() => {
    const dialog = ref.current;
    if (!dialog) return undefined;
    if (open && !dialog.open) {
      origin.current = window.document.activeElement;
      dialog.showModal();
      const target = focus ? dialog.querySelector(focus) : null;
      if (target) target.focus();
    } else if (!open && dialog.open) {
      dialog.close();
      const back = origin.current;
      if (back && back.isConnected && !back.hidden && !back.disabled) back.focus();
    }
    return undefined;
  }, [open, focus]);
  useEffect(() => () => {
    const dialog = ref.current;
    if (dialog && dialog.open) dialog.close();
  }, []);
  return (
    <dialog
      ref={ref}
      className={'bsc-asst__dialog ' + className}
      aria-labelledby={labelledBy}
      onCancel={(event) => { event.preventDefault(); onCancel(); }}
    >
      {open ? children : null}
    </dialog>
  );
}

/** Títulos de página: el h1 recibe el foco al entrar a la sección (Shell). */
export function Heading({ children }) {
  return <h1 className="bsc-app__title" tabIndex="-1">{children}</h1>;
}

/**
 * Pestañas con el patrón ARIA: flechas, Inicio y Fin mueven el foco; solo la pestaña activa entra en el orden de Tab.
 * @param {{label:string, idPrefix:string, tabs:Array<{id:string,label:string}>, current:string, onChange:Function}} props
 */
export function Tabs({ label, idPrefix, tabs, current, onChange }) {
  const refs = useRef([]);
  const go = (index) => { onChange(tabs[index].id); if (refs.current[index]) refs.current[index].focus(); };
  return (
    <div role="tablist" aria-label={label} className="bsc-asst__tabs">
      {tabs.map((tab, index) => (
        <button
          type="button"
          role="tab"
          key={tab.id}
          id={idPrefix + '-tab-' + tab.id}
          aria-controls={idPrefix + '-panel-' + tab.id}
          aria-selected={current === tab.id ? 'true' : 'false'}
          tabIndex={current === tab.id ? 0 : -1}
          data-tab={tab.id}
          ref={(node) => { refs.current[index] = node; }}
          onClick={() => onChange(tab.id)}
          onKeyDown={(event) => {
            const last = tabs.length - 1;
            const to = { ArrowRight: index === last ? 0 : index + 1, ArrowLeft: index === 0 ? last : index - 1, Home: 0, End: last }[event.key];
            if (to === undefined) return;
            event.preventDefault();
            go(to);
          }}
        >
          {tab.label}
        </button>
      ))}
    </div>
  );
}

/** Panel de una pestaña de `Tabs`. Se mantiene montado (con `hidden`) para no perder lo escrito. */
export function TabPanel({ idPrefix, id, current, children, ...rest }) {
  return (
    <div role="tabpanel" id={idPrefix + '-panel-' + id} aria-labelledby={idPrefix + '-tab-' + id} tabIndex="0" hidden={current !== id} data-panel={id} {...rest}>
      {children}
    </div>
  );
}

// Estados comunes de toda vista (PANEL.md §5): cargando, vacío, error recuperable, sesión vencida,
// permiso retirado y sin red. Cada vista los usa con `ApiState` para no repetir textos ni decisiones.
import { createElement } from '@wordpress/element';
import { classify } from '../api.js';

/** Bloque base. Con `heading` pinta el h1 de la vista: es el elemento que recibe el foco al navegar. */
function Notice({ kind, heading, title, role = 'status', children }) {
  return (
    <section className={'bsc-app__state bsc-app__state--' + kind} role={role} data-state={kind}>
      {heading ? <h1 className="bsc-app__title" tabIndex="-1">{heading}</h1> : null}
      {title ? <h2 className="bsc-app__state-title">{title}</h2> : null}
      {children}
    </section>
  );
}

export function Loading({ heading, text = 'Cargando…' }) {
  return (
    <Notice kind="loading" heading={heading}>
      <p><span className="bsc-app__spinner" aria-hidden="true" />{text}</p>
    </Notice>
  );
}

export function Empty({ heading, title, text, children }) {
  return (
    <Notice kind="empty" heading={heading} title={title}>
      <p>{text}</p>
      {children}
    </Notice>
  );
}

// UX07: cada falla dice qué hacer después, en una frase aparte para que el mensaje principal siga corto.
const NEXT_RETRY = 'Prueba de nuevo en un momento. Si sigue igual, avisa a quien administra el sitio.';
const NEXT_ACCESS = 'Si lo necesitas, pide acceso a quien administra el sitio.';

export function ErrorState({ heading, text = 'No se pudo cargar.', onRetry }) {
  return (
    <Notice kind="error" heading={heading} role="alert">
      <p>{text}</p>
      <p className="bsc-app__state-next" data-next>{NEXT_RETRY}</p>
      {onRetry ? <button type="button" className="bsc-app__button" onClick={onRetry}>Reintentar</button> : null}
    </Notice>
  );
}

export function SessionExpired({ heading, loginUrl }) {
  return (
    <Notice kind="session" heading={heading} role="alert">
      <p>Sesión vencida. Vuelve a iniciar sesión en WordPress.</p>
      <p className="bsc-app__state-next" data-next>Después de entrar, vuelve a esta página para seguir.</p>
      {loginUrl ? <a className="bsc-app__button" href={loginUrl}>Iniciar sesión</a> : null}
    </Notice>
  );
}

export function Forbidden({ heading, text = 'Tu permiso de Chat BSC fue retirado.', href, linkText = 'Volver a Inicio' }) {
  return (
    <Notice kind="forbidden" heading={heading} role="alert">
      <p>{text}</p>
      <p className="bsc-app__state-next" data-next>{NEXT_ACCESS}</p>
      {href ? <a className="bsc-app__button" href={href}>{linkText}</a> : null}
    </Notice>
  );
}

export function Offline({ heading, onRetry }) {
  return (
    <Notice kind="offline" heading={heading} role="alert">
      <p>Sin conexión. Se muestran los últimos datos y se vuelve a intentar solo cuando regrese la red.</p>
      <p className="bsc-app__state-next" data-next>Revisa tu internet; no hace falta recargar la página.</p>
      {onRetry ? <button type="button" className="bsc-app__button" onClick={onRetry}>Reintentar ahora</button> : null}
    </Notice>
  );
}

/**
 * Elige el estado que corresponde a una falla de la API.
 * @param {{error:object, config:{loginUrl:string}, subject?:string, heading?:string, onRetry?:Function}} props
 */
export function ApiState({ error, config, subject = 'los datos', heading, onRetry }) {
  switch (classify(error)) {
    case 'session':
      return <SessionExpired heading={heading} loginUrl={config.loginUrl} />;
    case 'forbidden':
      return <Forbidden heading={heading} />;
    case 'offline':
      return <Offline heading={heading} onRetry={onRetry} />;
    case 'conflict':
      return <ErrorState heading={heading} text={'Alguien más cambió ' + subject + '. Recarga para ver la versión actual.'} onRetry={onRetry} />;
    default:
      return <ErrorState heading={heading} text={'No se pudo cargar ' + subject + '.'} onRetry={onRetry} />;
  }
}

/** Ruta sin vista en la aplicación: legada (se abre en su vista PHP), sin permiso o inexistente. */
export function RouteState({ kind, tab, homeHref }) {
  if (kind === 'legacy') {
    return (
      <Notice kind="legacy" heading={tab.title}>
        <p>Esta sección todavía se abre en su vista anterior de WordPress.</p>
        <a className="bsc-app__button" href={tab.legacyUrl}>Abrir {tab.label}</a>
      </Notice>
    );
  }
  if (kind === 'forbidden') {
    return <Forbidden heading="Sin acceso" text="No tienes permiso para ver esta sección." href={homeHref} />;
  }
  return <Empty heading="No encontramos esta sección" text="La dirección no corresponde a ninguna sección de Chat BSC.">{homeHref ? <a className="bsc-app__button" href={homeHref}>Volver al inicio</a> : null}</Empty>;
}

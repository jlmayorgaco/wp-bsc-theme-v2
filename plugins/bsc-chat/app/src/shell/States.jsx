// Estados comunes de toda vista (PANEL.md §5): cargando, vacío, error recuperable, sesión vencida,
// permiso retirado y sin red. Cada vista los usa con `ApiState` para no repetir textos ni decisiones.
import { Component, createElement, useEffect, useRef, useState } from '@wordpress/element';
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

// UX05: tras este tiempo la carga avisa de que sigue en marcha, para que no parezca colgada.
export const SLOW_MS = 4000;
const SLOW_NOTE = ' Sigue trabajando; puede tardar unos segundos más.';

/**
 * Carga con el tamaño del contenido reservado (bloques fijos, sin animación) para que nada salte al llegar los datos.
 * El texto de estado y el bloque ocupado van aparte: `aria-busy` marca solo lo que aún no tiene contenido y el aviso sigue
 * siendo legible. El giro del indicador lo desactiva `prefers-reduced-motion`.
 */
export function Loading({ heading, text = 'Cargando…' }) {
  const [slow, setSlow] = useState(false);
  useEffect(() => {
    const timer = window.setTimeout(() => setSlow(true), SLOW_MS);
    return () => window.clearTimeout(timer);
  }, []);
  return (
    <section className="bsc-app__state bsc-app__state--loading" data-state="loading" data-slow={slow ? '' : undefined}>
      {heading ? <h1 className="bsc-app__title" tabIndex="-1">{heading}</h1> : null}
      <p role="status"><span className="bsc-app__spinner" aria-hidden="true" />{text + (slow ? SLOW_NOTE : '')}</p>
      <div className="bsc-app__reserve" aria-busy="true" aria-hidden="true" data-reserve>
        <span /><span /><span />
      </div>
    </section>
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
  // Mientras se repite la lectura el botón sigue en su sitio (aria-disabled, no disabled) para no perder el foco del teclado.
  const [retrying, setRetrying] = useState(false);
  const alive = useRef(true);
  useEffect(() => () => { alive.current = false; }, []);
  const retry = () => {
    if (retrying) return;
    setRetrying(true);
    Promise.resolve().then(onRetry).catch(() => {}).then(() => { if (alive.current) setRetrying(false); });
  };
  return (
    <Notice kind="error" heading={heading} role="alert">
      <p>{text}</p>
      <p className="bsc-app__state-next" data-next>{NEXT_RETRY}</p>
      {onRetry ? <button type="button" className="bsc-app__button" aria-disabled={retrying ? 'true' : undefined} onClick={retry}>{retrying ? 'Reintentando…' : 'Reintentar'}</button> : null}
    </Notice>
  );
}

/**
 * UX11-D02: límite de errores de una vista. Si la vista falla al dibujar (por ejemplo, con una respuesta del servidor que no tiene
 * la forma esperada), la cabecera, «Secciones» y el menú siguen en pantalla y la vista muestra un error con «Reintentar».
 */
export class ViewBoundary extends Component {
  constructor(props) {
    super(props);
    this.state = { failed: false };
    this.retry = () => this.setState({ failed: false });
  }

  static getDerivedStateFromError() {
    return { failed: true };
  }

  render() {
    if (this.state.failed) return <ErrorState heading={this.props.heading || 'Chat BSC'} text="No se pudo mostrar esta sección." onRetry={this.retry} />;
    return this.props.children;
  }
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

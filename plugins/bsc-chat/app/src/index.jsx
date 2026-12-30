// Punto de entrada de la aplicación de Chat BSC. La página PHP (src/Admin/App.php) deja `#bsc-chat-app`
// con la configuración en `data-config`; aquí se monta React de WordPress (`wp.element`).
import { createElement, createRoot, render } from '@wordpress/element';
import { createClient } from './api.js';
import { createLive } from './live.js';
import { Shell } from './shell/Shell.jsx';
import { ViewBoundary } from './shell/States.jsx';
import { Home } from './sections/home/Home.jsx';
import { Inbox } from './sections/conversations/Inbox.jsx';
import { Assistant } from './sections/assistant/Assistant.jsx';
import { Autonomy } from './sections/assistant/Autonomy.jsx';
import { Knowledge } from './sections/assistant/Knowledge.jsx';
import { Playbook } from './sections/assistant/Playbook.jsx';
import { Playground } from './sections/assistant/Playground.jsx';
import { Channels } from './sections/settings/Channels.jsx';
import { Providers } from './sections/settings/Providers.jsx';
import { Privacy } from './sections/settings/Privacy.jsx';
import { Team } from './sections/team/Team.jsx';
import { ReportsArea } from './sections/reports/Demand.jsx';
import { Campaigns } from './sections/campaigns/Campaigns.jsx';
import { Tracking } from './sections/automations/Automations.jsx';
import { Extensions } from './sections/automations/Extensions.jsx';

// Secciones de la aplicación, por ruta. Cada ficha APP agrega la suya. Desde APP05 no queda ninguna vista PHP anterior.
const SECTIONS = {
  '/inicio': Home,
  '/conversaciones': Inbox,
  '/campanas': Campaigns,
  '/reportes': ReportsArea,
  '/asistente/personalidad': Assistant,
  '/asistente/conocimiento': Knowledge,
  '/asistente/guias': Playbook,
  '/asistente/autonomia': Autonomy,
  '/asistente/pruebas': Playground,
  '/ajustes/canales': Channels,
  '/ajustes/proveedores': Providers,
  '/ajustes/privacidad': Privacy,
  '/automatizaciones/seguimiento': Tracking,
  '/automatizaciones/acciones': Extensions,
  '/equipo/horarios': Team,
};

// UX11-D02: cada vista queda dentro de un límite de errores; un fallo al dibujar no se lleva la cabecera ni el menú.
const VIEWS = Object.fromEntries(Object.entries(SECTIONS).map(([route, View]) => [route, function Guarded(props) {
  return <ViewBoundary heading={props.route && props.route.tab ? props.route.tab.title : ''}><View {...props} /></ViewBoundary>;
}]));

function boot() {
  const root = window.document.getElementById('bsc-chat-app');
  if (!root) return;
  let config;
  try {
    config = JSON.parse(root.getAttribute('data-config') || '');
    const client = createClient({ restUrl: config.restUrl, nonce: config.nonce });
    const live = createLive({ client });
    const tree = <Shell config={config} client={client} live={live} views={VIEWS} />;
    root.replaceChildren();
    if (createRoot) createRoot(root).render(tree);
    else render(tree, root);
    root.removeAttribute('data-config');
  } catch (error) {
    const note = window.document.createElement('p');
    note.className = 'bsc-app__boot';
    note.setAttribute('role', 'alert');
    note.textContent = 'No se pudo iniciar Chat BSC. Recarga la página; si sigue igual, avisa a quien administra el sitio.';
    root.replaceChildren(note);
  }
}

boot();

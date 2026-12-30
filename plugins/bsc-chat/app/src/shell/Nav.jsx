// La barra global y el selector local se construyen con las rutas autorizadas por PHP.
import { createElement } from '@wordpress/element';
import { go, hrefOf } from '../router.js';
import { Disclosure, Icon } from './InboxControls.jsx';
import { DemoSelector } from '../sections/simulation/DemoSelector.jsx';

const icons = {
  inicio: 'home', conversaciones: 'messages', campanas: 'campaigns', automatizaciones: 'flow',
  asistente: 'assistant', reportes: 'chart', informes: 'chart', equipo: 'people', ajustes: 'settings',
  personalidad: 'assistant', conocimiento: 'book', guias: 'guide', autonomia: 'sliders', pruebas: 'play',
  canales: 'messages', proveedores: 'plug', privacidad: 'lock', seguimiento: 'clock', acciones: 'flow',
};

export function Sections({ index, active, simulation, onSearch }) {
  const entries = index.tabs.filter((tab) => tab.first);
  const shortcut = entries.find((tab) => tab.route === (active === 'conversaciones' ? '/inicio' : '/conversaciones'));
  if (entries.length < 2 && entries[0]?.section === active && !simulation?.allowed && !simulation?.demo && !onSearch) return null;
  return (
    <nav className="bsc-conv__nav" aria-label="Secciones de Chat BSC">
      {shortcut ? <a className="bsc-conv__home" href={hrefOf(shortcut)}>{shortcut.sectionLabel}</a> : null}
      <Disclosure label="Más secciones de Chat BSC" caption="Secciones">
        {onSearch ? <button type="button" onClick={onSearch}>Buscar en Chat BSC</button> : null}
        {simulation ? <DemoSelector {...simulation} mobile /> : null}
        {entries.map((tab) => (
          <a key={tab.slug} href={hrefOf(tab)} aria-current={tab.section === active ? 'page' : undefined}>
            <Icon name={icons[tab.section] || 'guide'} />{tab.sectionLabel}
          </a>
        ))}
      </Disclosure>
    </nav>
  );
}

// Una sola lista lateral. En móvil el selector ocupa una línea y conserva las mismas URL.
export function ViewNav({ title, items, current, label = 'Pestaña' }) {
  return (
    <nav className="bsc-app__tabs" aria-label={'Pestañas de ' + title}>
      <h2>{title}</h2>
      <ul className="bsc-app__links">
        {items.map(({ id, href, text, icon, attrs }) => (
          <li key={id}>
            <a href={href} aria-current={current === id ? 'page' : undefined} {...attrs}>
              <Icon name={icon || 'guide'} />{text}
            </a>
          </li>
        ))}
      </ul>
      <label className="bsc-app__select">
        <span>{title}</span>
        <select aria-label={label} value={current} onChange={(event) => go(items.find((item) => item.id === event.target.value).href)}>
          {items.map((item) => <option key={item.id} value={item.id}>{item.text}</option>)}
        </select>
      </label>
    </nav>
  );
}

export function Nav({ index, tab }) {
  if (!tab) return null;
  const items = index.tabs.filter((entry) => entry.section === tab.section).map((entry) => ({
    id: entry.slug,
    text: entry.label,
    href: hrefOf(entry),
    icon: icons[entry.route.split('/').pop()],
  }));
  if (items.length < 2) return null;
  return <ViewNav title={tab.sectionLabel} items={items} current={tab.slug} />;
}

// Navegación de dos niveles (PANEL.md §2): secciones y, debajo, las pestañas de la sección activa.
// Solo trae lo que el servidor permitió. En móvil cada nivel es un selector.
import { createElement } from '@wordpress/element';
import { go, hrefOf } from '../router.js';

export function Nav({ index, route }) {
  const active = route.tab ? route.tab.section : '';
  const section = index.sections.find((item) => item.key === active) || null;
  const first = (item) => index.tabs.find((tab) => tab.section === item.key && tab.first);

  return (
    <div className="bsc-app__nav">
      <nav className="bsc-app__sections" aria-label="Secciones de Chat BSC">
        <ul className="bsc-app__links">
          {index.sections.map((item) => (
            <li key={item.key}>
              <a href={hrefOf(first(item))} aria-current={item.key === active ? 'page' : undefined}>{item.label}</a>
            </li>
          ))}
        </ul>
        <label className="bsc-app__select">
          <span>Sección</span>
          <select value={active} onChange={(event) => go(hrefOf(first(index.sections.find((item) => item.key === event.target.value))))}>
            {active === '' ? <option value="">Elige una sección</option> : null}
            {index.sections.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
          </select>
        </label>
      </nav>
      {section && section.tabs.length > 1 ? (
        <nav className="bsc-app__tabs" aria-label={'Pestañas de ' + section.label}>
          <ul className="bsc-app__links bsc-app__links--tabs">
            {index.tabs.filter((tab) => tab.section === section.key).map((tab) => (
              <li key={tab.slug}>
                <a href={hrefOf(tab)} aria-current={route.tab && tab.slug === route.tab.slug ? 'page' : undefined}>{tab.label}</a>
              </li>
            ))}
          </ul>
          <label className="bsc-app__select">
            <span>Pestaña</span>
            <select value={route.tab ? route.tab.slug : ''} onChange={(event) => go(hrefOf(index.tabs.find((tab) => tab.slug === event.target.value)))}>
              {index.tabs.filter((tab) => tab.section === section.key).map((tab) => <option key={tab.slug} value={tab.slug}>{tab.label}</option>)}
            </select>
          </label>
        </nav>
      ) : null}
    </div>
  );
}

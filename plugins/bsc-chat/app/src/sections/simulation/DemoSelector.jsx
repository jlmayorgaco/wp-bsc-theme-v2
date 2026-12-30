import { createElement } from '@wordpress/element';
import { SimulationDialog } from './SimulationDialog.jsx';
import { Icon } from '../../shell/InboxControls.jsx';

export function DemoSelector({ demo, allowed, busy, onChoose, onPractice, directPractice, mobile = false }) {
  if (!allowed && !demo) return null;
  return (
    <div className={'bsc-demo-selector bsc-demo-selector--' + (mobile ? 'mobile' : 'desktop')}>
      {demo || directPractice ? <button type="button" className="bsc-demo-selector__practice" aria-haspopup="dialog" disabled={busy || !allowed} onClick={onPractice}><Icon name="play" />Practicar</button> : null}
      <button type="button" aria-haspopup="dialog" disabled={busy || !allowed} onClick={onChoose}>
        {busy ? 'Preparando…' : demo ? 'Cambiar demo' : 'Datos demo'}
      </button>
    </div>
  );
}

// El menú móvil se desmonta al elegir una acción. La elección pertenece a la cabecera.
export function DemoChoice({ demo, busy, onEnter, scenario, setScenario, onClose }) {
  const title = 'bsc-demo-choose';
  return (
    <SimulationDialog selector title={title} className="bsc-demo-selector__dialog" onClose={onClose}>
      <h2 id={title}>{demo ? 'Cambiar de escenario' : 'Explora la tienda demo'}</h2>
      <p>Prueba una venta con datos ficticios en las ocho secciones. No se enviarán mensajes ni se harán cobros.</p>
      {demo ? <p className="bsc-demo-selector__notice">Al continuar se reemplaza la práctica actual de esta pestaña.</p> : null}
      <label>Escenario
        <select value={scenario} disabled={busy} aria-describedby="bsc-demo-size" onChange={(event) => setScenario(event.target.value)}>
          <option value="tienda_completa">Tienda completa</option>
          <option value="tienda_minima">Tienda pequeña</option>
        </select>
      </label>
      <p id="bsc-demo-size" role="status">{scenario === 'tienda_minima' ? '8 perfiles y 1 mes de actividad' : '50 perfiles y 6 meses de actividad'}</p>
      <div>
        <button type="button" onClick={onClose}>Cancelar</button>
        <button type="button" className="bsc-demo-selector__practice" data-enter-demo disabled={busy} onClick={() => {
          onClose();
          onEnter(scenario);
        }}>{demo ? 'Iniciar otra demo' : 'Abrir tienda demo'}</button>
      </div>
    </SimulationDialog>
  );
}

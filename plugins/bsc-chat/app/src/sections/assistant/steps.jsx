// UX09 · Pasos visibles para los ajustes largos: progreso, lista de pasos y aviso de borrador recuperado.
// Solo pinta; el estado y la validación son de cada pantalla. Todo texto entra como texto de React.
import { createElement } from '@wordpress/element';

/** «Paso 2 de 4: A quién» con barra. No es un control: el avance lo mueven los botones de la pantalla. */
export function StepProgress({ steps, current }) {
  const total = steps.length;
  const percent = Math.round(((current + 1) / total) * 100);
  return (
    <div className="bsc-steps__progress" data-step-progress="">
      <p className="bsc-steps__now" data-step-now="" role="status" aria-live="polite">{'Paso ' + (current + 1) + ' de ' + total + ': ' + steps[current]}</p>
      <div className="bsc-steps__bar" data-step-bar={String(percent)} aria-hidden="true"><span style={{ width: percent + '%' }} /></div>
    </div>
  );
}

/** Lista de pasos. Los ya hechos son botones para volver sin perder lo escrito. */
export function Stepper({ steps, current, label, onGo, disabled }) {
  return (
    <div className="bsc-steps" data-steps="">
      <StepProgress steps={steps} current={current} />
      <ol className="bsc-steps__list" aria-label={label}>
        {steps.map((name, index) => {
          const state = index < current ? 'done' : (index === current ? 'current' : 'todo');
          return (
            <li key={name} data-step-item={String(index + 1)} data-state={state} aria-current={index === current ? 'step' : undefined}>
              {state === 'done' && onGo
                ? <button type="button" className="bsc-steps__go" data-go-step={String(index + 1)} disabled={disabled} onClick={() => onGo(index)}><span aria-hidden="true">{index + 1}</span> {name}<span className="bsc-app__sr"> (hecho, volver)</span></button>
                : <span className="bsc-steps__label"><span aria-hidden="true">{index + 1}</span> {name}</span>}
            </li>
          );
        })}
      </ol>
    </div>
  );
}

/** Aviso de que se recuperó lo escrito antes de recargar o de salir de la sección, con salida explícita. */
export function Recovered({ children, onDiscard, disabled }) {
  return (
    <div className="bsc-steps__recovered" data-recovered="" role="status">
      <p>{children}</p>
      <button type="button" className="bsc-app__button" data-recovered-discard="" disabled={disabled} onClick={onDiscard}>Descartar y empezar de cero</button>
    </div>
  );
}

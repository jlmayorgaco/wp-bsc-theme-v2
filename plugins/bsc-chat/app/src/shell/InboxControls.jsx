// Controles de la bandeja compartidos por la barra de secciones y el hilo.
import { createElement, useEffect, useRef, useState } from '@wordpress/element';

const paths = {
  add: 'M12 5v14M5 12h14',
  person: 'M16 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0ZM4 21v-1a8 6 0 0 1 16 0v1',
  tag: 'M3 3h9l9 9-9 9-9-9ZM8 8h.1',
  forward: 'm9 6 6 6-6 6',
  waves: 'M1 6q2.2-2.8 4.4 0t4.4 0 4.4 0 4.4 0 4.4 0M1 12q2.2-2.8 4.4 0t4.4 0 4.4 0 4.4 0 4.4 0M1 18q2.2-2.8 4.4 0t4.4 0 4.4 0 4.4 0 4.4 0',
  search: 'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0Zm-2 5 6 6',
  bag: 'M4 8h16l1 13H3L4 8Zm4 1V6a4 4 0 0 1 8 0v3',
  back: 'm15 5-7 7 7 7',
  nextChat: 'M5 4h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-6 4V6a2 2 0 0 1 2-2ZM8 11h8m-3-3 3 3-3 3',
  send: 'M12 20V4m-7 7 7-7 7 7',
  lock: 'M5 10h14v11H5zM8 10V7a4 4 0 0 1 8 0v3',
  close: 'm6 6 12 12M6 18 18 6',
  down: 'm6 9 6 6 6-6',
  web: 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM2 12h20M12 2q-8 10 0 20 8-10 0-20Z',
  home: 'M3 10 12 3l9 7v11h-6v-7H9v7H3Z',
  messages: 'M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-6 4V6a2 2 0 0 1 1-2ZM7 9h10M7 13h6',
  campaigns: 'M3 9h4l12-5v16L7 15H3ZM7 9v6l2 6h4l-2-5M22 10v4',
  flow: 'M3 3h6v6H3ZM15 15h6v6h-6ZM6 9v6a3 3 0 0 0 3 3h6M9 6h6a3 3 0 0 1 3 3v2m-3-2 3 3 3-3',
  assistant: 'M12 2a9 9 0 1 0 7 15l3 1-1.5-5A9 9 0 0 0 12 2Zm-3 8h.2m5.6 0h.2m-6 4q3 3 6 0',
  chart: 'M4 20V4m0 16h17M8 15v-3m5 3V6m5 9V9',
  people: 'M12 8a4 4 0 1 1-8 0 4 4 0 1 1 8 0ZM2 20a6 5 0 0 1 12 0m2-16a4 4 0 0 1 0 8m1 3q5 0 5 5',
  settings: 'M9 4l1-2h4l1 2 3 2 2 .3 2 3-1.5 2v2l1.5 2-2 3-2 .3-3 2-1 2h-4l-1-2-3-2-2-.3-2-3 1.5-2v-2L2 9l2-3 2-.3ZM16 12a4 4 0 1 1-8 0 4 4 0 1 1 8 0Z',
  book: 'M12 6Q9 3 2 4v15q6-1 10 2 4-3 10-2V4Q15 3 12 6Zm0 0v15',
  guide: 'M5 3h14v18H5ZM9 8h6M9 12h6m-6 4h3',
  sliders: 'M3 7h3m4 0h11M3 17h11m4 0h3M6 4h4v6H6Zm8 10h4v6h-4Z',
  play: 'M6 3v18l15-9Z',
  plug: 'M7 3v5m10-5v5M5 8h14v3a7 7 0 1 1-14 0ZM12 18v4',
  clock: 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM12 6v6l4 2',
  download: 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
  calendar: 'M3 6h18v15H3Zm0 5h18M8 3v5m8-5v5',
  more: 'M5 12h.1M12 12h.1M19 12h.1',
};

export function Icon({ name }) {
  return (
    <svg className="bsc-conv__icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeLinecap="round" strokeLinejoin="round" strokeWidth={name === 'more' ? 3.5 : 1.8}>
      <path d={paths[name]} />
    </svg>
  );
}

// Desplegable de enlaces o botones nativos, con su orden de tabulación normal.
export function Disclosure({ label, caption, children }) {
  const [open, setOpen] = useState(false);
  const root = useRef(null);
  const trigger = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const closeOutside = (event) => { if (!root.current?.contains(event.target)) setOpen(false); };
    const closeEsc = (event) => {
      if (event.key !== 'Escape') return;
      setOpen(false);
      trigger.current?.focus();
    };
    document.addEventListener('keydown', closeEsc);
    document.addEventListener('pointerdown', closeOutside);
    document.addEventListener('focusin', closeOutside);
    return () => {
      document.removeEventListener('keydown', closeEsc);
      document.removeEventListener('pointerdown', closeOutside);
      document.removeEventListener('focusin', closeOutside);
    };
  }, [open]);
  return (
    <div className="bsc-conv__disclosure" ref={root}>
      <button className="bsc-conv__trigger" type="button" ref={trigger} aria-label={label} aria-expanded={open} onClick={() => setOpen(!open)}>
        {caption}<Icon name={caption ? 'down' : 'more'} />
      </button>
      {open ? (
        <div className="bsc-conv__options" role="group" aria-label={label} onClick={(event) => {
          if (event.target.closest('a,button')) { setOpen(false); trigger.current?.focus(); }
        }}>
          {children}
        </div>
      ) : null}
    </div>
  );
}

import { createElement, createPortal, useEffect, useLayoutEffect, useRef } from '@wordpress/element';

// La demo ocupa el espacio de Chat BSC. WordPress conserva su barra, menú y navegación por teclado.
export function SimulationDialog({ title, className, onClose, children, selector = false }) {
  const dialog = useRef(null);
  const root = document.getElementById('bsc-chat-app');
  useLayoutEffect(() => {
    const frame = root.querySelector('.bsc-app__frame');
    const opener = document.activeElement;
    const node = dialog.current;
    const wasInert = frame.inert;
    frame.inert = true;
    node.show();
    return () => {
      node.close();
      frame.inert = wasInert;
      if (opener?.isConnected) opener.focus({ preventScroll: true });
    };
  }, [root]);

  useEffect(() => {
    function handleKey(event) {
      if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
      // Mientras se guarda el turno, el botón deshabilitado cede el foco al documento.
      if (event.target === document.body || dialog.current?.contains(event.target)) {
        event.preventDefault();
        onClose();
      }
    }
    document.addEventListener('keydown', handleKey);
    return () => document.removeEventListener('keydown', handleKey);
  }, [onClose]);

  return createPortal(
    <div className={selector ? 'bsc-sim-layer bsc-sim-layer--selector' : 'bsc-sim-layer'} onClick={(event) => event.stopPropagation()}>
      <dialog className={className} ref={dialog} aria-labelledby={title} onCancel={(event) => { event.preventDefault(); onClose(); }}>
        {children}
      </dialog>
    </div>,
    root,
  );
}

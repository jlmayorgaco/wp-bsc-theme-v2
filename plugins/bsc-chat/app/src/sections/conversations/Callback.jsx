import { createElement, useEffect, useState } from '@wordpress/element';

/** Lee el contacto al abrir, por si la visitante lo retiró o el hilo cambió de responsable. */
export function Callback({ thread, api, onError }) {
  const [open, setOpen] = useState(false);
  const [text, setText] = useState('');
  useEffect(() => {
    if (!open) return undefined;
    const controller = new AbortController();
    const timeout = window.setTimeout(() => { setText(''); setOpen(false); }, 30000);
    api.get('threads/' + encodeURIComponent(thread.id), { signal: controller.signal }).then((current) => {
      if (controller.signal.aborted) return;
      const valid = current.state === 'human' && current.owner_id === thread.owner_id && current.callback?.verified === false;
      setText(valid ? current.callback.phone + ' · Número sin verificar. Confirma la identidad antes de hablar de pedidos. Solo para esta consulta.' : 'La solicitud ya no está disponible.');
    }).catch((error) => {
      if (!controller.signal.aborted && !onError(error)) setText('No se pudo comprobar el permiso de contacto. Vuelve a intentarlo.');
    });
    return () => { controller.abort(); window.clearTimeout(timeout); };
  }, [open, api, thread.id, thread.owner_id, onError]);
  return (
    <div className="bsc-page__details">
      <button type="button" className="bsc-conv__button" aria-expanded={open} onClick={() => { setText(''); setOpen(!open); }}>
        {open ? 'Ocultar contacto' : 'Ver solicitud de ' + (thread.callback.preference === 'call' ? 'llamada' : 'WhatsApp')}
      </button>
      {open ? <p role="status">{text || 'Comprobando la solicitud…'}</p> : null}
    </div>
  );
}

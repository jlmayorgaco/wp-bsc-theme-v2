// IA33: vista protegida de la foto de una clienta. Solo la pide la asesora responsable, con propósito declarado. La imagen vive en
// memoria mientras la vista está abierta: sin enlaces, sin descarga y sin almacenamiento. Nada de aquí toca la bolsa ni el pedido.
import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { uuid } from '../../api.js';

const OPEN_MS = 10 * 60 * 1000;
const TYPES = /^image\/(jpeg|png|webp)$/;
const BLOCKED = {
  revoked: 'La clienta retiró el permiso: la imagen ya no se puede ver.',
  expired: 'La vista venció. Pide a la clienta que envíe la foto de nuevo.',
  unavailable: 'La imagen no está disponible. Pide a la clienta que la describa o la envíe de nuevo.',
  closed: 'Vista cerrada.',
  error: 'No se pudo abrir la imagen. Inténtalo otra vez.',
};

export function MediaPreview({ api, thread, event, canCorrect }) {
  const [view, setView] = useState({ status: 'closed', src: '' });
  const [opened, setOpened] = useState(false);
  const [zoom, setZoom] = useState(false);
  const [text, setText] = useState('');
  const [feedback, setFeedback] = useState('');
  const [saving, setSaving] = useState(false);
  const alive = useRef(true);
  const timer = useRef(0);
  // La misma nota se reintenta con el mismo cuerpo y la misma clave: un corte no la duplica.
  const attempt = useRef(null);

  useEffect(() => {
    alive.current = true;
    return () => { alive.current = false; window.clearTimeout(timer.current); };
  }, []);

  const close = (status) => {
    window.clearTimeout(timer.current);
    setZoom(false);
    setView({ status, src: '' });
  };

  const open = async () => {
    setOpened(true);
    setView({ status: 'loading', src: '' });
    try {
      const data = await api.get('threads/' + encodeURIComponent(thread.id) + '/media/' + encodeURIComponent(event), { query: { purpose: 'atencion' } });
      if (!alive.current) return;
      if (data.state !== 'ready' || !TYPES.test(data.mime || '')) { close(BLOCKED[data.state] ? data.state : 'unavailable'); return; }
      // El vencimiento lo decide el servidor; abierta, la vista se cierra sola.
      const left = Math.max(0, Math.min((Number(data.expires_at) || 0) * 1000 - Date.now(), OPEN_MS));
      setView({ status: 'ready', src: 'data:' + data.mime + ';base64,' + data.data });
      window.clearTimeout(timer.current);
      timer.current = window.setTimeout(() => close('closed'), left);
    } catch (error) {
      if (alive.current) close('error');
    }
  };

  const correct = async (submit) => {
    submit.preventDefault();
    const value = text.trim();
    if (!value || saving) return;
    if (!attempt.current || attempt.current.value !== value) {
      attempt.current = { value, key: uuid(), body: { version: thread.version, text: 'Corrección de la lectura de la foto: ' + value } };
    }
    setSaving(true);
    setFeedback('');
    try {
      await api.post('threads/' + encodeURIComponent(thread.id) + '/notes', attempt.current.body, { key: attempt.current.key });
      if (!alive.current) return;
      setText('');
      attempt.current = null;
      setFeedback('Corrección guardada como nota interna. La bolsa no cambió.');
    } catch (error) {
      // Un rechazo definitivo (p. ej. la conversación cambió) libera el intento; ante un corte o un 5xx se conserva.
      if (error && error.status >= 400 && error.status < 500) attempt.current = null;
      if (alive.current) setFeedback('No se guardó la corrección. Lo escrito sigue aquí; inténtalo otra vez.');
    } finally {
      if (alive.current) setSaving(false);
    }
  };

  return (
    <div className="bsc-conv__media" data-media-view={view.status}>
      {view.status === 'ready' ? (
        <>
          <div className={'bsc-conv__media-frame' + (zoom ? ' bsc-conv__media-frame--zoom' : '')} tabIndex="0" role="group" aria-label="Imagen de la clienta">
            <img src={view.src} alt="Foto enviada por la clienta" draggable="false" />
          </div>
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary" aria-pressed={zoom} onClick={() => setZoom(!zoom)}>Ampliar captura</button>
          <button type="button" className="bsc-conv__button bsc-conv__button--secondary" onClick={() => close('closed')}>Ocultar foto</button>
        </>
      ) : (
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary" disabled={view.status === 'loading' || view.status === 'revoked' || view.status === 'expired'} onClick={open}>
          {view.status === 'loading' ? 'Abriendo foto…' : 'Ver foto'}
        </button>
      )}
      {opened && BLOCKED[view.status] ? <p role="status">{BLOCKED[view.status]}</p> : null}
      {opened && canCorrect ? (
        <form onSubmit={correct}>
          <label>Corregir lectura<input type="text" maxLength={500} value={text} onChange={(change) => setText(change.target.value)} /></label>
          <button type="submit" className="bsc-conv__button bsc-conv__button--secondary" disabled={saving || !text.trim()}>Guardar corrección</button>
          {feedback ? <p role="status">{feedback}</p> : null}
        </form>
      ) : null}
    </div>
  );
}

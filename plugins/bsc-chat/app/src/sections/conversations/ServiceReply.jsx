import { createElement, useEffect, useRef, useState } from '@wordpress/element';

// Siempre se prepara un borrador. El envío pasa por las mismas revisiones que una respuesta manual.
export function ServiceReply({ thread, routineUpload, disabled, prepare }) {
  const special = thread.reason === 'bsc_special';
  const [price, setPrice] = useState('');
  const [product, setProduct] = useState('');
  const [term, setTerm] = useState('');
  const [uploading, setUploading] = useState(false);
  const [problem, setProblem] = useState('');
  const [ready, setReady] = useState('');
  const request = useRef(null);
  useEffect(() => () => request.current?.abort(), []);
  async function attach(file) {
    if (!file) return;
    setProblem('');
    setReady('');
    if (!/\.pdf$/i.test(file.name) || file.size > 2097152 || file.size < 10) {
      setProblem('Elige un PDF de hasta 2 MB.');
      return;
    }
    const controller = new AbortController();
    request.current = controller;
    setUploading(true);
    const body = new FormData();
    body.append('_ajax_nonce', routineUpload.nonce);
    body.append('action', 'bsc_routine_upload');
    body.append('thread', thread.id);
    body.append('routine', file);
    try {
      const response = await fetch(routineUpload.url, { method: 'POST', credentials: 'same-origin', body, signal: controller.signal });
      const data = await response.json();
      if (!response.ok || !data.success || !data.data?.link) throw new Error();
      if (!controller.signal.aborted) setReady(data.data.link);
    } catch {
      if (!controller.signal.aborted) setProblem('No se guardó el PDF. Verifica el archivo, tus permisos y la ventana de WhatsApp.');
    } finally {
      if (!controller.signal.aborted) setUploading(false);
    }
  }
  const quote = () => prepare('¡Listooo! ✨ Podemos traerte ' + product.trim() + ' por $' + Number(price).toLocaleString('es-CO') + ' COP antes del envío. El plazo estimado es ' + term.trim() + '. ¿Te gustaría que coordinemos el encargo?');
  return <details className="bsc-service-reply">
    <summary>{special ? 'Preparar cotización de encargo' : 'Asesoría personalizada'}</summary>
    {special ? <div>
      <input aria-label="Referencia del encargo" placeholder="Producto y presentación" maxLength={120} value={product} onChange={e => setProduct(e.target.value)} />
      <input aria-label="Precio en pesos" placeholder="Precio COP" inputMode="numeric" maxLength={9} value={price} onChange={e => setPrice(e.target.value.replace(/\D/g, ''))} />
      <input aria-label="Plazo estimado" placeholder="Plazo estimado" maxLength={80} value={term} onChange={e => setTerm(e.target.value)} />
      <button type="button" className="bsc-conv__button" disabled={disabled || !product.trim() || !term.trim() || !Number(price)} onClick={quote}>Preparar respuesta</button>
    </div> : <div>
      <p>Verifica el pago de la asesoría y el permiso antes de solicitar el formulario por el medio privado acordado.</p>
      {routineUpload?.questions ? <details>
        <summary>Consultar las 11 preguntas del formulario</summary>
        <p>{routineUpload.questions}</p>
      </details> : null}
      <button type="button" className="bsc-conv__button" disabled={disabled} onClick={() => prepare('¡Listooo! 💖 Recibimos tu formulario y tus fotos. Revisamos cada asesoría por orden de llegada. Te enviaremos tu rutina con los pasos y recomendaciones. ¡Gracias por tu paciencia! 🙏🏻')}>Preparar acuse del formulario</button>
      {routineUpload && thread.channel === 'whatsapp' ? <>
        <label>Rutina en PDF · hasta 2 MB<input type="file" accept=".pdf,application/pdf" disabled={uploading || disabled} onChange={e => attach(e.target.files[0])} /></label>
        {uploading ? <span role="status">Protegiendo el archivo…</span> : null}
        {problem ? <span role="alert">{problem}</span> : null}
        {ready ? <button type="button" className="bsc-conv__button" disabled={disabled} onClick={() => prepare('¡Listo! 💖 Te comparto tu rutina personalizada. Descárgala en las próximas 24 horas y no compartas este enlace privado.\n' + ready)}>Incluir enlace privado al PDF</button> : null}
      </> : null}
    </div>}
    <p>Revisa el borrador, envíalo y confirma la entrega antes de devolver el chat al bot.</p>
  </details>;
}

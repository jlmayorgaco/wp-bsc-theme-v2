// Bolsa de la conversación (APP06): lo que la clienta tiene en el chat, con edición para la titular del hilo y el paso
// «Preparar enlace» → confirmación → «Enviar enlace». Rutas del contrato de CON03 (`threads/{id}/cart`, `/cart/link`,
// `/cart/share`, `products`, `threads/{id}/orders`). El precio y el stock los decide el servidor: aquí nunca se envía un importe.
//
// Reglas: se edita solo con el hilo en `human`, de la usuaria y con permiso de vender; si no, solo lectura con el motivo.
// Una acción a la vez (el doble clic no repite nada) y la misma clave de idempotencia mientras el resultado sea incierto.
// Un conflicto de versión conserva lo editado, relee y pide guardar otra vez.
import { Fragment, createElement, useEffect, useLayoutEffect, useRef, useState } from '@wordpress/element';
import { ApiError, classify, isUncertain, recovery, uuid, waitUntil } from '../../api.js';
import { LinkDialog, LinkStatus } from './Link.jsx';
import { Icon } from '../../shell/InboxControls.jsx';
import { MAX_QUANTITY, draftLine, isOwner, lineKey, lockReason, money, sameLines, subtotalOf, wireLines } from './store.js';

const MARKS = { price: 'Cambió el precio', stock: 'Sin stock' };
const MAX_LINES = 20;
const encode = (value) => encodeURIComponent(value);

function Line({ line, mark, before, editable, busy, onStep, onRemove }) {
  const product = line.product || line;
  const total = line.total_cents ?? product.unit_cents * line.quantity;
  const name = product.label || product.name || 'Producto';
  return (
    <div className={'bsc-conv__product' + (mark ? ' bsc-conv__product--changed' : '')} data-line={lineKey(line)}>
      <span className="bsc-conv__product-art" aria-hidden="true"><Icon name="bag" /></span>
      <div className="bsc-conv__product-info">
        {product.sku ? <span className="bsc-conv__channel">{product.sku}</span> : null}
        <strong>{name}</strong>
        <span className="bsc-conv__channel">{product.variant_key || product.variant || ''}</span>
        {mark ? (
          <span className="bsc-conv__mark" role="status">
            {MARKS[mark]}
            {mark === 'price' && before ? ' · antes ' + money(before.unit * line.quantity) : ''}
          </span>
        ) : null}
        {product.available === false && !mark ? <span className="bsc-conv__mark" role="status">Sin stock</span> : null}
        <div className="bsc-conv__detail-line">
          {editable ? (
            <span className="bsc-conv__qty" role="group" aria-label={'Cantidad de ' + name}>
              <button type="button" className="bsc-conv__step" aria-label={'Quitar una unidad de ' + name} disabled={busy || line.quantity <= 1} onClick={() => onStep(-1)}>−</button>
              <output data-qty>{line.quantity}</output>
              <button type="button" className="bsc-conv__step" aria-label={'Agregar una unidad de ' + name} disabled={busy || line.quantity >= MAX_QUANTITY} onClick={() => onStep(1)}>+</button>
            </span>
          ) : <span className="bsc-conv__channel">{'Cant. ' + line.quantity}</span>}
          <strong>{money(total)}</strong>
        </div>
        {editable ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__remove" disabled={busy} aria-label={'Quitar ' + name} onClick={onRemove}>Quitar</button> : null}
      </div>
    </div>
  );
}

function Catalog({ api, enabled, editable, reason, busy, lines, onAdd, onForbidden }) {
  const [term, setTerm] = useState('');
  const [search, setSearch] = useState({ status: 'idle', items: [] });
  const generation = useRef(0);
  const submit = async (event) => {
    event.preventDefault();
    const text = term.trim();
    if (!editable) return;
    const mine = ++generation.current;
    if (!text) { setSearch({ status: 'idle', items: [] }); return; }
    setSearch({ status: 'loading', items: [] });
    try {
      const page = await api.get('products', { query: { query: text, limit: 20 } });
      if (mine !== generation.current) return;
      const items = (page.items || []).filter((item) => item && Number.isInteger(item.product_id) && typeof item.label === 'string' && Number.isInteger(item.unit_cents));
      setSearch({ status: items.length ? 'ready' : 'empty', items });
    } catch (error) {
      if (mine !== generation.current) return;
      if (classify(error) === 'forbidden') onForbidden();
      setSearch({ status: classify(error) === 'forbidden' ? 'forbidden' : 'error', items: [] });
    }
  };
  if (!enabled) return null;
  return (
    <section className="bsc-conv__catalog" aria-label="Catálogo" data-state="catalog">
      <h3 className="bsc-conv__detail-heading">Agregar producto</h3>
      <form className="bsc-conv__search" role="search" onSubmit={submit}>
        <input type="search" aria-label="Buscar producto" placeholder="Nombre o referencia" value={term} disabled={!editable} aria-describedby={editable ? undefined : 'bsc-catalog-why'} onChange={(event) => setTerm(event.target.value)} />
        <button type="submit" className="bsc-conv__button bsc-conv__button--secondary" disabled={!editable || search.status === 'loading'}>Buscar</button>
      </form>
      {editable ? null : <p className="bsc-conv__channel" id="bsc-catalog-why" data-state="catalog-locked">{'Buscar y agregar productos está desactivado. ' + (reason || 'Toma el chat para editar la bolsa.')}</p>}
      {search.status === 'loading' ? <p className="bsc-conv__channel" role="status">Buscando…</p> : null}
      {search.status === 'empty' ? <p className="bsc-conv__channel" role="status">Sin resultados.</p> : null}
      {search.status === 'error' ? <p className="bsc-conv__channel" role="alert">No se pudo consultar el catálogo.</p> : null}
      {search.status === 'forbidden' ? <p className="bsc-conv__channel" role="alert">El servidor no autorizó la búsqueda de catálogo para este chat.</p> : null}
      {search.items.map((item) => {
        const inBag = lines.some((line) => line.key === lineKey(item));
        return (
          <div className="bsc-conv__offer" key={lineKey(item)} data-offer={lineKey(item)}>
            <div>
              <strong>{item.label}</strong>
              <span className="bsc-conv__channel">{[item.variant_key, item.available === false ? 'Sin stock' : ''].filter(Boolean).join(' · ')}</span>
            </div>
            <strong>{money(item.unit_cents)}</strong>
            {editable ? (
              <button type="button" className="bsc-conv__button bsc-conv__button--secondary" disabled={busy || item.available === false || (!inBag && lines.length >= MAX_LINES)} onClick={() => onAdd(item)}>
                {inBag ? 'Sumar uno' : 'Agregar'}
              </button>
            ) : null}
          </div>
        );
      })}
    </section>
  );
}

function Body({ cart, changes, confirmed, canOrders, thread, userId, api, history, onConfirm, onReload, onThread, announce }) {
  const threadId = thread.id;
  const path = 'threads/' + encode(threadId);
  const pane = useRef(null);
  const server = cart.data;
  const serverLines = server && server.lines ? server.lines.map((line) => draftLine(line)) : [];
  const serverVersion = server ? server.version : 0;
  const owner = isOwner(thread, userId);
  const [draft, setDraft] = useState(null);
  const base = useRef(serverVersion);
  const [busy, setBusy] = useState('');
  const busyRef = useRef('');
  const pending = useRef(new Map());
  const alive = useRef(true);
  const [alert, setAlert] = useState('');
  const [notice, setNotice] = useState('');
  const [link, setLink] = useState(null);
  const [open, setOpen] = useState(false);
  const [linkError, setLinkError] = useState('');
  const [sent, setSent] = useState(null);
  const [orders, setOrders] = useState({ status: 'idle', items: [] });
  const [wait, setWait] = useState(0);
  const ordersWait = useRef(0);
  const [now, setNow] = useState(() => Date.now());
  const [denied, setDenied] = useState(-1);
  // Body se monta con la clave del hilo. Invalida su permiso para escribir en
  // cuanto cambia la vista, antes de que se ejecute otra continuación asíncrona.
  useLayoutEffect(() => {
    alive.current = true;
    return () => { alive.current = false; };
  }, []);
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 15000);
    return () => window.clearInterval(timer);
  }, []);

  useEffect(() => {
    if (wait <= Date.now()) return undefined;
    const timer = window.setTimeout(() => setNow(Date.now()), wait - Date.now() + 50);
    return () => window.clearTimeout(timer);
  }, [wait]);
  const waiting = wait > now;

  // Un 403 en una acción bloquea el hilo hasta que llegue otra versión (otra titular u otro estado).
  const forbidden = denied === thread.version;
  const reason = forbidden ? 'Ya no puedes actuar en este chat (cambió la titular o el estado): la bolsa es de solo lectura.' : lockReason(thread, userId, true);
  const editable = owner && !reason;
  const lines = draft || serverLines;
  const dirty = draft !== null;
  const stale = dirty && serverVersion !== base.current;
  const marked = Object.keys(changes).length > 0;
  const priceBlock = marked && !confirmed;
  const unavailable = lines.some((line) => line.available === false);
  const diffs = Object.keys(changes).filter((key) => changes[key] === 'price').map((key) => {
    const was = cart.before && cart.before[key];
    const line = serverLines.find((item) => item.key === key);
    return was && line ? { key, label: line.label, was: was.unit * line.quantity, now: line.unit_cents * line.quantity } : null;
  }).filter(Boolean);

  // Pedidos del hilo (cada 10 s con la pestaña visible).
  // Solo la titular consulta los pedidos: antes de tomar el chat el servidor los niega (MVP01), y no hace falta pedirlos para recibir un 403.
  // CNX07: un error de lectura no es «sin pedidos». 404 retira el hilo (vía la bolsa), 403 retira el permiso,
  // 429 espera el Retry-After y cualquier otro fallo (503 incluido) deja los últimos datos con un aviso y permite reintentar.
  const loadOrders = async (manual = false) => {
    if (!canOrders || !owner) return;
    if (!manual && ordersWait.current > Date.now()) return;
    try {
      const page = await api.get(path + '/orders', { query: { limit: 10 } });
      if (!alive.current) return;
      ordersWait.current = 0;
      const items = (page.items || []).filter((order) => order && (typeof order.number === 'string' || Number.isInteger(order.number)));
      setOrders({ status: items.length ? 'ready' : 'empty', items: items.map((order) => ({ ...order, number: String(order.number) })), wait: 0 });
    } catch (error) {
      if (!alive.current) return;
      const kind = recovery(error);
      if (kind === 'gone') { await onReload(); return; }
      if (kind === 'purge') { setOrders({ status: 'forbidden', items: [] }); return; }
      if (kind === 'wait') ordersWait.current = waitUntil(error);
      setOrders((current) => (current.status === 'ready' ? { ...current, stale: true } : { status: 'error', items: [], wait: ordersWait.current }));
      if (kind === 'wait') setNow(Date.now());
    }
  };
  useEffect(() => {
    loadOrders();
    const timer = window.setInterval(() => {
      if (document.visibilityState !== 'hidden' && pane.current?.clientWidth) loadOrders();
    }, 10000);
    return () => window.clearInterval(timer);
  }, [threadId, canOrders, owner]);

  // La orden de una acción (cuerpo y clave) se fija la primera vez y se repite tal cual mientras el resultado sea incierto:
  // si el servidor ya la aplicó y solo se perdió la respuesta, la misma clave devuelve el mismo resultado y no se repite el efecto.
  // `sig` identifica lo que se quiere hacer; si cambia (otro borrador, otro enlace), la orden pendiente se descarta.
  const command = async (name, sig, build) => {
    if (!alive.current || !editable || cart.id !== threadId || (server && server.thread_id !== threadId)) throw new ApiError(403);
    const known = pending.current.get(name);
    if (known && known.sig === sig) return known;
    const latest = await fresh();
    if (!isOwner(latest, userId)) throw new ApiError(403);
    const made = { sig, key: uuid(), body: build(latest) };
    pending.current.set(name, made);
    return made;
  };
  const fresh = async () => {
    const latest = await api.get(path);
    if (!alive.current || latest?.id !== threadId) throw new ApiError(403);
    onThread(latest);
    return latest;
  };

  // Una acción a la vez. `run` devuelve true si terminó bien.
  const act = async (name, run) => {
    if (busyRef.current) return;
    busyRef.current = name;
    setBusy(name);
    setAlert('');
    setLinkError('');
    try {
      await run();
    } catch (error) {
      if (!alive.current) return;
      const kind = classify(error);
      const how = recovery(error);
      const say = name === 'share' ? setLinkError : setAlert;
      // Solo una falla sin respuesta definitiva (red, 5xx, sesión, espera por 429) deja la orden pendiente para reintentarla con la misma clave.
      if (!['offline', 'server', 'session'].includes(kind) && how !== 'wait') pending.current.delete(name);
      if (how === 'gone') {
        // 404: el hilo ya no es visible. Se borra lo local y la relectura de la bolsa lo retira y vuelve a la lista.
        pending.current.clear();
        setDraft(null);
        setLink(null);
        setOpen(false);
        say('Este chat ya no está disponible para ti. Volviendo a la lista.');
        await onReload();
      } else if (how === 'wait') {
        const until = waitUntil(error);
        setWait(until);
        setNow(Date.now());
        say('Hay demasiadas solicitudes. Podrás reintentar en ' + Math.max(1, Math.ceil((until - Date.now()) / 1000)) + ' s con el mismo botón; no se repetirá el efecto.');
      } else if (kind === 'forbidden') {
        // 403: el permiso se retiró. Se borra lo editado y las órdenes pendientes de este hilo.
        pending.current.clear();
        setDraft(null);
        setDenied(thread.version);
        say('Ya no puedes actuar en este chat (cambió la titular o el estado).');
        setOpen(false);
        setLink(null);
        try { await fresh(); } catch (inner) { /* la vista ya muestra el bloqueo */ }
      } else if (kind === 'conflict') {
        setLink(null);
        setOpen(false);
        say(name === 'save'
          ? 'La bolsa o el chat cambió mientras editabas. Se conservó lo que escribiste; revisa y vuelve a guardar.'
          : 'La bolsa o el chat cambió (precio, stock o caducidad). Revisa y prepara el enlace otra vez.');
        try { await fresh(); } catch (inner) { /* se relee con el siguiente ciclo */ }
        if (!alive.current) return;
        await onReload();
        if (!alive.current) return;
        base.current = (await readVersion()) ?? base.current;
        setNow(Date.now());
      } else if (kind === 'session') {
        say('Tu sesión caducó. Lo que editaste sigue aquí; vuelve a iniciar sesión y reintenta.');
      } else if (name === 'share' && error && error.code === 'unverified') {
        say('No se pudo comprobar si el enlace salió. No se reenvía: reintenta la comprobación con el mismo botón.');
      } else if (isUncertain(error)) {
        say(name === 'share'
          ? 'No se confirmó si el enlace salió. Al reintentar se consulta primero el estado y se usa la misma clave: no se duplicará.'
          : 'No se confirmó la operación. Reintenta con el mismo botón: no se repetirá el efecto.');
      } else {
        say('El servidor no aceptó la operación. Revisa la bolsa y vuelve a intentarlo.');
      }
    } finally {
      busyRef.current = '';
      if (alive.current) setBusy('');
    }
  };
  const readVersion = async () => {
    try {
      const latest = await api.get(path + '/cart');
      return latest?.thread_id === threadId ? latest.version : null;
    } catch (error) { return null; }
  };

  const edit = (change) => {
    if (!editable || busyRef.current) return;
    const current = draft || serverLines.map((line) => ({ ...line }));
    if (!draft) base.current = serverVersion;
    const next = change(current).filter((line) => line.quantity > 0);
    setDraft(sameLines(next, serverLines) ? null : next);
    setNotice('');
  };
  const step = (key, delta) => edit((current) => current.map((line) => (line.key === key ? { ...line, quantity: Math.min(MAX_QUANTITY, Math.max(1, line.quantity + delta)) } : line)));
  const remove = (key) => {
    edit((current) => current.filter((line) => line.key !== key));
    announce('Producto quitado de la bolsa (sin guardar).');
  };
  const add = (item) => {
    edit((current) => (current.some((line) => line.key === lineKey(item))
      ? current.map((line) => (line.key === lineKey(item) ? { ...line, quantity: Math.min(MAX_QUANTITY, line.quantity + 1) } : line))
      : [...current, draftLine(item, 1)]));
    announce('Producto agregado a la bolsa (sin guardar).');
  };

  const save = () => act('save', async () => {
    if (!draft || draft.length === 0) return;
    const wire = wireLines(draft);
    const { key, body } = await command('save', JSON.stringify([wire, base.current]), (latest) => ({ version: latest.version, cart_version: base.current, lines: wire }));
    if (!alive.current) return;
    await api.put(path + '/cart', body, { key });
    pending.current.delete('save');
    if (!alive.current) return;
    await onReload();
    if (!alive.current) return;
    setDraft(null);
    setNotice('Bolsa guardada.');
    announce('Bolsa guardada.');
  });

  const postShare = async (order) => {
    order.sent = true;
    const result = await api.post(path + '/cart/share', order.body, { key: order.key, withStatus: true });
    // Un 202 es «aceptado en cola»: el estado pasa a entregado solo con el acuse del canal.
    return result.status;
  };

  const prepare = () => act('link', async () => {
    const { key, body } = await command('link', String(serverVersion), (latest) => ({ version: latest.version, cart_version: serverVersion }));
    if (!alive.current) return;
    const result = await api.post(path + '/cart/link', body, { key });
    pending.current.delete('link');
    if (!alive.current) return;
    setLink(result);
    setOpen(true);
    setNotice('');
    announce('Enlace preparado. Revisa y envíalo.');
  });

  // Mensajes de enlace del servidor: `tail` (última secuencia de cualquier enlace) y `own` (la mayor secuencia cuyo
  // `body` es el id de ESTE enlace; ShareLink guarda ahí la referencia). Un enlace ajeno durante el corte no cuenta como propio.
  const linkTail = async () => {
    const page = await api.get(path + '/messages', { query: { limit: 20 } });
    const links = (page.items || []).filter((message) => message && message.kind === 'link' && Number.isInteger(message.sequence));
    const top = (list) => list.reduce((best, message) => Math.max(best, message.sequence), 0);
    return { tail: top(links), own: top(links.filter((message) => message.body === link.link_id)) };
  };
  const send = () => act('share', async () => {
    const made = await command('share', link.link_id, (latest) => ({ version: latest.version, link_id: link.link_id, cart_version: link.cart_version }));
    if (!alive.current) return;
    let status = 202;
    if (made.sent) {
      // Tras un corte se consulta antes de repetir: si el enlace ya aparece, el envío se aplicó y no se vuelve a pedir.
      let tail;
      try { tail = await linkTail(); } catch (inner) { throw new ApiError(0, { code: 'unverified', key: made.key }); }
      if (!alive.current) return;
      if (tail.own <= made.after) status = await postShare(made);
    } else {
      made.after = (await linkTail()).tail;
      if (!alive.current) return;
      status = await postShare(made);
    }
    pending.current.delete('share');
    if (!alive.current) return;
    setSent({ expires_at: link.expires_at, queued: status === 202 });
    setLink(null);
    setOpen(false);
    setNotice(status === 202 ? 'Enlace enviado a la cola. Se marcará como entregado cuando el canal lo confirme.' : 'Enlace enviado a la clienta.');
    announce(status === 202 ? 'Enlace en cola.' : 'Enlace enviado.');
    try { await fresh(); } catch (error) { /* la lista lo relee */ }
    if (!alive.current) return;
    await onReload();
    if (alive.current) loadOrders();
  });

  const subtotal = dirty ? subtotalOf(lines) : (server ? server.subtotal_cents : 0);
  const linkMessage = [...history.items].reverse().find((message) => message.kind === 'link' && message.thread_id === threadId) || null;
  const canPrepare = editable && !dirty && server && lines.length > 0 && !priceBlock && !unavailable;
  const prepareHint = !editable ? '' : dirty ? 'Guarda los cambios antes de preparar el enlace.' : priceBlock ? 'Confirma el nuevo total antes de preparar el enlace.' : unavailable ? 'Hay productos sin stock: quítalos o cámbialos.' : '';
  const linkLive = link && Date.parse(link.expires_at) > now;

  return (
    <>
      {reason ? <p className="bsc-conv__lock" role="status" data-state="locked">{reason}</p> : null}
      {cart.status === 'error' ? <p className="bsc-conv__channel" role="status" data-state="cart-stale-read">No se pudo actualizar la bolsa; se muestran los últimos datos y se reintentará.</p> : null}
      {notice ? <p className="bsc-conv__ok" role="status" data-state="cart-notice">{notice}</p> : null}
      {alert ? <p className="bsc-conv__note-warn" role="alert" data-state="cart-alert">{alert}</p> : null}
      {stale ? <p className="bsc-conv__note-warn" role="status" data-state="cart-stale">La bolsa cambió en el servidor mientras editabas. Se conserva tu versión; guardar la reemplaza.</p> : null}
      <h3 className="bsc-conv__detail-heading" ref={pane}>Carrito</h3>
      {lines.length === 0 ? <p className="bsc-conv__empty">No hay productos asociados.</p> : null}
      {lines.map((line) => (
        <Line
          key={line.key}
          line={line}
          mark={dirty ? undefined : changes[line.key]}
          before={cart.before ? cart.before[line.key] : null}
          editable={editable}
          busy={Boolean(busy)}
          onStep={(delta) => step(line.key, delta)}
          onRemove={() => remove(line.key)}
        />
      ))}
      {marked && !confirmed ? (
        <div className="bsc-conv__warn" role="alert" data-state="price-changed">
          <p>El precio o el stock de una línea cambió. Revisa el total antes de compartir la compra.</p>
          <button type="button" className="bsc-conv__button" onClick={onConfirm}>Confirmar nuevo total</button>
        </div>
      ) : null}
      <div className="bsc-conv__detail-line">
        <strong>Subtotal</strong>
        <strong data-subtotal>{money(subtotal)}</strong>
      </div>
      {dirty ? <p className="bsc-conv__channel">Estimado, sin guardar.</p> : null}
      {thread.practice ? <p className="bsc-conv__channel">{thread.practice.order ? 'Pedido ' + thread.practice.order : 'Carrito de prueba'}</p> : (
        <>
          <p className="bsc-conv__channel">Envío · Por calcular</p>
          <Catalog api={api} enabled editable={editable} reason={reason} busy={Boolean(busy)} lines={lines} onAdd={add} onForbidden={() => {}} />
        </>
      )}
      {editable ? (
        <div className="bsc-conv__bag-actions">
          {dirty ? (
            <>
              <button type="button" className="bsc-conv__button" disabled={Boolean(busy) || waiting || lines.length === 0} onClick={save}>{busy === 'save' ? 'Guardando…' : 'Guardar cambios'}</button>
              <button type="button" className="bsc-conv__button bsc-conv__button--secondary" disabled={Boolean(busy)} onClick={() => { setDraft(null); setNotice(''); }}>Descartar cambios</button>
              {lines.length === 0 ? <p className="bsc-conv__channel">La bolsa necesita al menos un producto.</p> : null}
            </>
          ) : null}
          {linkLive && !open ? (
            <button type="button" className="bsc-conv__button" onClick={() => setOpen(true)}>Revisar y enviar enlace</button>
          ) : (
            <button type="button" className="bsc-conv__button" disabled={Boolean(busy) || waiting || !canPrepare} onClick={prepare} data-action="prepare">{busy === 'link' ? 'Preparando…' : 'Preparar enlace de pago'}</button>
          )}
          {prepareHint ? <p className="bsc-conv__channel" data-state="prepare-hint">{prepareHint}</p> : null}
        </div>
      ) : null}
      <LinkStatus message={linkMessage} link={sent} orders={orders} now={now} onRetryOrders={() => loadOrders(true)} />
      {open && link ? (
        <LinkDialog
          thread={thread}
          link={link}
          lines={lines}
          subtotal={subtotal}
          diffs={diffs}
          blocked={waiting ? 'Hay demasiadas solicitudes: espera unos segundos para enviar.' : priceBlock ? 'Confirma el nuevo total antes de enviar.' : dirty ? 'Hay cambios sin guardar.' : ''}
          busy={busy === 'share'}
          error={linkError}
          now={now}
          onSend={send}
          onClose={() => setOpen(false)}
        />
      ) : null}
    </>
  );
}

/**
 * @param {{cart:{id:string,status:string,data:object|null,before:object|null}, changes:object, confirmed:boolean, canSell:boolean,
 *   canOrders:boolean, hasThread:boolean, thread:object|null, userId:number, api:object, history:object, titleRef:object,
 *   onBack:Function, onConfirm:Function, onRetry:Function, onReload:Function, onThread:Function, announce:Function}} props
 */
export function Cart({ cart, changes, confirmed, canSell, canOrders, hasThread, thread, userId, api, history, titleRef, onBack, onConfirm, onRetry, onReload, onThread, announce }) {
  let body;
  const reason = thread ? lockReason(thread, userId, canSell) : '';
  if (!hasThread) body = <p className="bsc-conv__empty">Selecciona una conversación para ver su contexto.</p>;
  else if (!canSell) {
    body = (
      <>
        <p className="bsc-conv__empty">Sin acceso al detalle de venta.</p>
        <p className="bsc-conv__lock" role="status" data-state="locked">{reason}</p>
      </>
    );
  } else if (!thread || cart.id !== thread.id || (cart.status === 'loading' && !cart.data)) {
    body = <p className="bsc-conv__empty" role="status">Cargando la bolsa…</p>;
  } else if (cart.status === 'forbidden') {
    body = (
      <>
        <p className="bsc-conv__empty" role="status" data-state="cart-forbidden">No puedes ver la bolsa de este chat.</p>
        <p className="bsc-conv__lock" role="status" data-state="locked">{reason || 'El servidor no te deja consultarla en este momento.'}</p>
      </>
    );
  } else if ((cart.status === 'error' && !cart.data) || (cart.data && cart.data.thread_id !== thread.id)) {
    body = (
      <div data-state="error">
        <p className="bsc-conv__empty" role="alert">No se pudo consultar la bolsa.</p>
        <button type="button" className="bsc-conv__button" onClick={onRetry}>Reintentar</button>
      </div>
    );
  } else {
    body = (
      <Body
        key={thread.id}
        cart={cart}
        changes={changes}
        confirmed={confirmed}
        canOrders={canOrders}
        thread={thread}
        userId={userId}
        api={api}
        history={history}
        onConfirm={onConfirm}
        onReload={onReload}
        onThread={onThread}
        announce={announce}
      />
    );
  }
  return (
    <aside className="bsc-conv__detail" aria-label="Detalle de la conversación">
      <div className="bsc-conv__detail-head">
        <h2 tabIndex="-1" ref={titleRef}>Venta</h2>
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__back" onClick={onBack} aria-label="← Volver al chat"><Icon name="close" /></button>
      </div>
      <div data-detail-body>{body}</div>
    </aside>
  );
}

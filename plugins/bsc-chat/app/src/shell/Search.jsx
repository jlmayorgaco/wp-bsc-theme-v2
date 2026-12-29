import { Fragment, createElement, useEffect, useRef, useState } from '@wordpress/element';
import { go as goTo, hrefOf } from '../router.js';
import { pathFor } from '../sections/conversations/store.js';

const tabs = { sections: 'Secciones', clients: 'Clientas', products: 'Productos', orders: 'Pedidos' };
const editable = (node) => node instanceof Element && Boolean(node.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"])'));

// El diálogo usa el cliente de la fuente activa. Los pedidos requieren un hilo verificado.
export function Search({ config, index, client, demo, onClose }) {
  const dialog = useRef(null);
  const input = useRef(null);
  const orderHeading = useRef(null);
  const revision = useRef(0);
  const orderRequest = useRef(null);
  const [kind, setKind] = useState('sections');
  const [term, setTerm] = useState('');
  const [thread, setThread] = useState(null);
  const [openedOrder, setOpenedOrder] = useState(null);
  const [blocked, setBlocked] = useState(false);
  const [result, setResult] = useState({ status: 'idle', items: [] });
  const caps = config.capabilities || [];
  const can = (name) => caps.includes('bsc_chat_' + name) && index.tabs.some((tab) => tab.route === '/conversaciones' && tab.native);
  const kinds = ['sections', ...(can('read') ? ['clients'] : []), ...(can('sell') ? ['products'] : []), ...(can('read') && can('orders') && !demo ? ['orders'] : [])];

  useEffect(() => {
    const node = dialog.current;
    const opener = document.activeElement;
    node.showModal();
    input.current?.focus();
    return () => { node.close(); if (opener?.isConnected) opener.focus(); };
  }, []);
  useEffect(() => () => orderRequest.current?.abort(), []);
  useEffect(() => { if (openedOrder) orderHeading.current?.focus(); }, [openedOrder]);

  useEffect(() => {
    const controller = new AbortController();
    if (blocked) return () => controller.abort();
    const stamp = revision.current;
    const query = term.trim();
    if (kind === 'sections') {
      const items = index.tabs.filter((tab) => (tab.sectionLabel + ' ' + tab.label).toLocaleLowerCase('es').includes(query.toLocaleLowerCase('es')));
      setResult({ status: 'ready', items });
      return () => controller.abort();
    }
    const exactOrder = kind === 'orders' && Boolean(thread);
    if (query.length < (exactOrder ? 1 : 2)) {
      setResult({ status: 'idle', items: [] });
      return () => controller.abort();
    }
    if (exactOrder && !/^[1-9][0-9]{0,12}$/.test(query)) {
      setResult({ status: 'invalid', items: [] });
      return () => controller.abort();
    }
    setResult({ status: 'loading', items: [] });
    const timer = window.setTimeout(async () => {
      try {
        const path = exactOrder ? 'threads/' + encodeURIComponent(thread.id) + '/search-order' : kind === 'products' ? 'products' : 'threads';
        const page = await client.get(path, { query: { query, ...(exactOrder ? {} : { limit: 20 }) }, signal: controller.signal });
        if (!controller.signal.aborted && stamp === revision.current) {
          const items = Array.isArray(page.items) ? page.items : [];
          setResult({ status: page.limited ? 'limited' : 'ready', items: exactOrder
            ? (page.thread_id === thread.id ? items.filter((item) => item.number === query).slice(0, 1) : [])
            : items });
        }
      } catch (error) {
        if (!controller.signal.aborted && stamp === revision.current) {
          if ([401, 403, 404].includes(error.status)) { setThread(null); setBlocked(true); }
          setResult({ status: error.status === 401 || error.status === 403 || error.status === 404 ? 'forbidden' : 'error', items: [] });
        }
      }
    }, 250);
    return () => { window.clearTimeout(timer); controller.abort(); };
  }, [kind, term, thread, client, index, blocked]);

  function changeKind(value) {
    revision.current += 1;
    orderRequest.current?.abort(); setOpenedOrder(null); setBlocked(false);
    setKind(value); setTerm(''); setThread(null); setResult({ status: 'idle', items: [] });
    input.current?.focus();
  }
  function pickThread(item) {
    revision.current += 1;
    setThread({ id: item.id, name: item.display_name });
    setTerm(''); setResult({ status: 'idle', items: [] }); input.current?.focus();
  }
  async function openOrder(number) {
    orderRequest.current?.abort();
    const controller = new AbortController();
    orderRequest.current = controller;
    const stamp = revision.current;
    setResult({ status: 'loading', items: [] });
    try {
      const page = await client.get('threads/' + encodeURIComponent(thread.id) + '/search-order', {
        query: { query: number }, signal: controller.signal,
      });
      if (controller.signal.aborted || stamp !== revision.current) return;
      const order = page.thread_id === thread.id && Array.isArray(page.items) ? page.items.find((item) => item.number === number) : null;
      if (!order) { setResult({ status: 'ready', items: [] }); return; }
      setOpenedOrder(order);
      setResult({ status: 'ready', items: [] });
    } catch (error) {
      if (controller.signal.aborted || stamp !== revision.current) return;
      setThread(null);
      if ([401, 403, 404].includes(error.status)) setBlocked(true);
      setResult({ status: error.status === 401 || error.status === 403 || error.status === 404 ? 'forbidden' : 'error', items: [] });
    }
  }
  function go(href) { onClose(false); goTo(href); }
  function move(event) {
    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
    const buttons = [...dialog.current.querySelectorAll('[data-search-result]')];
    if (!buttons.length) return;
    event.preventDefault();
    const i = buttons.indexOf(document.activeElement);
    buttons[(i + (event.key === 'ArrowDown' ? 1 : i < 0 ? 0 : -1) + buttons.length) % buttons.length].focus();
  }
  return (
    <dialog ref={dialog} className="bsc-app__dialog" aria-labelledby="bsc-search-title" onCancel={(event) => { event.preventDefault(); onClose(); }} onKeyDown={move}>
      <h2 id="bsc-search-title">Buscar en Chat BSC</h2>
      {openedOrder ? <section aria-label={'Pedido ' + openedOrder.number}>
        <h3 tabIndex="-1" ref={orderHeading}>Pedido {openedOrder.number}</h3>
        <p>Estado · {openedOrder.state}</p>
        <p>Pago · {openedOrder.payment}</p>
        <p>Envío · {openedOrder.shipping}</p>
        <p>Total · {(openedOrder.total_cents / 100).toLocaleString('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 })}</p>
        <button type="button" onClick={() => onClose()}>Volver al borrador</button>
      </section> : <>
      <div role="group" aria-label="Tipo de búsqueda">
        {kinds.map((value) => <button type="button" key={value} aria-pressed={kind === value} onClick={() => changeKind(value)}>{tabs[value]}</button>)}
      </div>
      {kind === 'orders' && thread ? <p>Clienta verificada · {thread.name} <button type="button" onClick={() => { revision.current += 1; setThread(null); setTerm(''); setResult({ status: 'idle', items: [] }); }}>Cambiar clienta</button></p> : null}
      <label>{kind === 'orders' ? (thread ? 'Número exacto de pedido' : 'Buscar clienta verificada') : 'Texto de búsqueda'}
        <input ref={input} value={term} maxLength={128} onChange={(event) => { revision.current += 1; setBlocked(false); setTerm(event.target.value); setResult({ status: 'idle', items: [] }); }} />
      </label>
      <p role="status" aria-live="polite">{{
        idle: 'Escribe para buscar.', loading: 'Buscando…', forbidden: 'Acceso retirado o recurso no disponible.',
        error: 'No se pudo buscar. Cambia el texto para reintentar.', invalid: 'Escribe un número de pedido válido.',
        limited: 'El hilo tiene más de 20 pedidos. No se pudo verificar un número único.',
      }[result.status] || (result.items.length ? result.items.length + ' resultados' : 'Sin resultados.')}</p>
      <ul>
        {result.items.map((item) => {
          if (kind === 'sections') return <li key={item.slug}><button data-search-result type="button" onClick={() => go(hrefOf(item))}>{item.sectionLabel} · {item.label}</button></li>;
          if (kind === 'products') return <li key={item.product_id + ':' + (item.variation_id || item.variant_key || '')}><span>{item.label}{Number.isFinite(item.unit_cents) ? ' · ' + (item.unit_cents / 100).toLocaleString('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }) : ''}</span></li>;
          if (kind === 'orders' && thread) return <li key={item.number}><button data-search-result type="button" onClick={() => openOrder(item.number)}>Abrir pedido {item.number}</button></li>;
          if ((kind === 'clients' || kind === 'orders') && item.id && (kind !== 'orders' || item.verified === true)) return (
            <li key={item.id}><button data-search-result type="button" onClick={() => kind === 'orders' ? pickThread(item) : go('#' + pathFor(item.id))}>{item.display_name}</button></li>
          );
          return null;
        })}
      </ul>
      </>}
      <button type="button" onClick={() => onClose()}>Cerrar búsqueda</button>
    </dialog>
  );
}

export function useSearchShortcut(enabled, open) {
  useEffect(() => {
    if (!enabled) return undefined;
    function key(event) {
      if (event.key.toLowerCase() !== 'k' || !event.ctrlKey || event.altKey || event.metaKey || editable(event.target) || document.querySelector('dialog[open]')) return;
      if (event.target !== document.body && !event.target?.closest?.('#bsc-chat-app')) return;
      event.preventDefault(); open();
    }
    window.addEventListener('keydown', key);
    return () => window.removeEventListener('keydown', key);
  }, [enabled, open]);
}

// Lista de conversaciones agrupada (Por revisar, Mis chats, Equipo, Con el bot, Resueltas), con búsqueda y canal.
// Paridad con assets/js/inbox.js. Todo texto del servidor entra como texto de React.
import { Fragment, createElement, useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import { CHANNELS, SEARCH_FIELDS, STATE_NAMES, channelName, clock, initials, previewOf } from './store.js';
import { Icon } from '../../shell/InboxControls.jsx';

// UX07: nombre que se muestra. El servidor (InboxReader::alias) genera el alias legible y estable de quien no tiene nombre autorizado
// («Clienta de WhatsApp · Menta 42», solo del id de la identidad, nunca de teléfono ni correo) y es la fuente única. El cálculo de aquí
// es solo respaldo para un marcador técnico antiguo («Contacto 1b26b5af») o para vistas que no traen el nombre.
const ALIAS_WORDS = ['Ámbar', 'Azul', 'Bambú', 'Cedro', 'Coral', 'Dalia', 'Fresa', 'Jade', 'Lirio', 'Menta', 'Nube', 'Oliva', 'Perla', 'Rosa', 'Sol', 'Tulipán'];
const PLACEHOLDER = /^(?:contacto|contact)\s*[:#]?\s*(?:[•*·.]+\s*)?([0-9a-f]{4,})$/i;

function hashOf(text) {
  let value = 7;
  for (const char of String(text)) value = (value * 31 + char.codePointAt(0)) % 1000003;
  return value;
}

/** @returns {{name:string, alias:boolean}} */
export function nameOf(thread) {
  const raw = String((thread && thread.display_name) || '').trim();
  const match = raw.match(PLACEHOLDER);
  if (raw && !match && !/^sin nombre$/i.test(raw)) return { name: raw, alias: /^Clienta de /.test(raw) };
  const seed = match ? match[1] : String((thread && thread.id) || raw);
  const where = CHANNELS[thread && thread.channel];
  return { name: 'Clienta' + (where ? ' de ' + where : '') + ' · ' + ALIAS_WORDS[hashOf(seed) % ALIAS_WORDS.length], alias: true };
}

// Nombres ya resueltos de la lista visible, para que el encabezado del hilo use el mismo (con la misma marca de homónimas).
const resolved = new Map();

/** Una marca corta y estable para distinguir homónimas sin mostrar teléfono ni correo. */
function tagOf(thread) {
  const value = hashOf(thread.id);
  return ALIAS_WORDS[value % ALIAS_WORDS.length] + ' ' + (10 + (Math.floor(value / 16) % 90));
}

/** Etiqueta visible de cada hilo: el nombre autorizado o un alias; con homónimas en la lista, una marca para distinguirlas. */
export function labelsFor(threads) {
  const base = threads.map((thread) => ({ thread, ...nameOf(thread) }));
  const count = new Map();
  base.forEach(({ name }) => count.set(name.toLocaleLowerCase('es'), (count.get(name.toLocaleLowerCase('es')) || 0) + 1));
  const map = new Map();
  base.forEach(({ thread, name }) => map.set(thread.id, count.get(name.toLocaleLowerCase('es')) > 1 ? name + ' · ' + tagOf(thread) : name));
  return map;
}

/** Calcula las etiquetas de una lista y las recuerda para el encabezado del hilo. */
export function rememberNames(threads) {
  const map = labelsFor(threads);
  map.forEach((label, id) => resolved.set(id, label));
  return map;
}

/** SEC04: olvida los nombres de la lista. Se llama al purgar la sesión (permiso retirado, cambio de usuario, cierre de sesión). */
export function clearNames() {
  resolved.clear();
}

/** Nombre para el encabezado del hilo y otras vistas que no ven la lista completa. */
export function labelOf(thread) {
  return (thread && resolved.get(thread.id)) || nameOf(thread).name;
}

export function ChannelBadge({ channel }) {
  if (channel === 'whatsapp') {
    return (
      <span className="bsc-conv__badge bsc-conv__badge--whatsapp" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
          <path d="M4.7 17.1a8.9 8.9 0 1 1 3 2.9L3 21.2Z" />
          <path fill="currentColor" stroke="none" d="M9 7c.4 0 .6.2 1.3 2 .2.5-.5 1.2-1 1.7.8 1.6 2 2.6 3.9 3.4.6-.8 1-1.5 1.5-1.3l2 1c.6.3.3 1.7-.2 2.2-1 1.2-2.9.9-4.8-.2C9.5 14.7 7 12 7 9.5 7 8 8 7 9 7Z" />
        </svg>
      </span>
    );
  }
  if (channel === 'instagram') {
    return (
      <span className="bsc-conv__badge bsc-conv__badge--instagram" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <rect x="4" y="4" width="16" height="16" rx="5" /><circle cx="12" cy="12" r="3.7" /><circle cx="17" cy="7.5" r="1" fill="currentColor" stroke="none" />
        </svg>
      </span>
    );
  }
  if (channel === 'web') {
    return <span className="bsc-conv__badge bsc-conv__badge--web" aria-hidden="true"><Icon name="web" /></span>;
  }
  return null;
}

export function Avatar({ thread }) {
  const { name, alias } = nameOf(thread);
  return (
    <span className="bsc-conv__avatar" data-channel={thread.channel} aria-hidden="true">
      {alias ? 'C' : initials(name)}
      <ChannelBadge channel={thread.channel} />
    </span>
  );
}

function Row({ thread, name, selected, onOpen }) {
  const label = [name, CHANNELS[thread.channel], STATE_NAMES[thread.state], clock(thread.last_at), thread.unread ? 'Sin leer' : ''].filter(Boolean).join(', ');
  return (
    <button
      type="button"
      className="bsc-conv__row"
      data-id={thread.id}
      aria-current={selected ? 'true' : undefined}
      aria-label={label}
      onClick={() => onOpen(thread.id)}
    >
      <Avatar thread={thread} />
      <span className="bsc-conv__row-text">
        <span className="bsc-conv__row-top">
          <strong>{name}</strong>
          <span className="bsc-conv__time">{clock(thread.last_at)}</span>
        </span>
        <span className={'bsc-conv__row-preview' + (thread.unread ? ' bsc-conv__unread' : '')}>{previewOf(thread) || channelName(thread.channel)}</span>
      </span>
    </button>
  );
}

/**
 * @param {{groups:Array, status:string, selectedId:string, onOpen:Function,
 *   onRetry:Function, onMore:Function|null, filters:{term:string, channel:string}, setFilters:Function,
 *   search:{active:boolean, status:string, loadingMore:boolean}, onSearchRetry:Function}} props
 * `search` describe la búsqueda en el servidor (UX12): `status` es idle | loading | ready | error.
 */
export function List({ groups, status, selectedId, onOpen, onRetry, onMore, filters, setFilters, search = { active: false, status: 'idle', loadingMore: false }, onSearchRetry, mine = null, onSaveMine, onForgetMine, mineOff = '' }) {
  const [collapsed, setCollapsed] = useState(() => new Set(['resolved']));
  const searchInput = useRef(null);
  const { term, channel, state } = filters;
  const filtering = Boolean(term.trim() || channel || state);
  const pending = groups.filter((group) => group.key !== 'resolved').length;
  const names = useMemo(() => {
    return rememberNames(groups.flatMap((group) => group.items));
  }, [groups]);

  // UX12: al buscar se guarda dónde iba la lista y, al limpiar, se vuelve ahí.
  const rows = useRef(null);
  const lastTop = useRef(0);
  const savedTop = useRef(null);
  const activeNow = useRef(false);
  activeNow.current = search.active;
  useLayoutEffect(() => {
    const el = rows.current;
    if (!el) return;
    if (search.active && savedTop.current === null) { savedTop.current = lastTop.current; el.scrollTop = 0; }
    else if (!search.active && savedTop.current !== null) { el.scrollTop = savedTop.current; lastTop.current = savedTop.current; savedTop.current = null; }
  }, [search.active]);

  const toggle = (key) => setCollapsed((previous) => {
    const next = new Set(previous);
    if (next.has(key)) next.delete(key); else next.add(key);
    return next;
  });
  const clear = () => {
    setFilters({ term: '', channel: '', state: '' });
    if (searchInput.current) searchInput.current.focus();
  };

  // UX10: con el foco en una fila, las flechas recorren la cola y Inicio/Fin saltan a los extremos. Solo actúan con el foco
  // dentro de la lista (no son atajos globales) y nunca con modificadores, así no chocan con el navegador ni el lector.
  const onRowsKey = (event) => {
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.isComposing) return;
    if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
    const current = event.target && event.target.closest ? event.target.closest('.bsc-conv__row') : null;
    if (!current || !rows.current) return;
    const all = Array.from(rows.current.querySelectorAll('.bsc-conv__row'));
    const at = all.indexOf(current);
    let target = null;
    if (event.key === 'Home') target = all[0];
    else if (event.key === 'End') target = all[all.length - 1];
    else target = all[at + (event.key === 'ArrowDown' ? 1 : -1)];
    event.preventDefault();
    if (target) target.focus();
  };

  const same = (a, b) => Boolean(a && b && a.channel === b.channel && a.state === b.state);
  const current = { channel, state };
  const canSave = Boolean(onSaveMine && (channel || state) && !same(mine, current));
  const canUse = Boolean(mine && !same(mine, current));
  const mineLabel = mine ? [mine.channel ? CHANNELS[mine.channel] : '', mine.state ? STATE_NAMES[mine.state] : ''].filter(Boolean).join(' · ') : '';

  let body;
  if (search.active && search.status === 'error') {
    body = (
      <div data-state="search-error">
        <p className="bsc-conv__empty" role="alert">No se pudo buscar. Tus conversaciones no se han perdido; limpia los filtros para verlas. También puedes reintentar la búsqueda.</p>
        <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={onSearchRetry}>Reintentar búsqueda</button>
        <button type="button" className="bsc-conv__button bsc-conv__button--secondary bsc-conv__list-action" onClick={clear}>Limpiar filtros</button>
      </div>
    );
  } else if (search.active && search.status !== 'ready' && groups.length === 0) {
    body = <p className="bsc-conv__empty" role="status" data-state="searching">Buscando…</p>;
  } else if (status === 'loading') {
    body = <p className="bsc-conv__empty" role="status" data-state="loading">Cargando conversaciones…</p>;
  } else if (status === 'error') {
    body = (
      <div data-state="error">
        <p className="bsc-conv__empty" role="alert">No se pudieron cargar las conversaciones. Pulsa «Reintentar»; si sigue igual, avisa a quien administra el sitio.</p>
        <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={onRetry}>Reintentar</button>
      </div>
    );
  } else {
    body = (
      <>
        {groups.length === 0 || (pending === 0 && !filtering) ? (
          <p className="bsc-conv__empty" role="status" data-state="empty">
            {filtering ? (search.active ? 'No hay coincidencias. ' + SEARCH_FIELDS : 'No hay coincidencias.') : 'No hay conversaciones pendientes.'}
          </p>
        ) : null}
        {groups.length === 0 && filtering ? (
          <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={clear}>Limpiar filtros</button>
        ) : null}
        {groups.map((group) => {
          const open = !collapsed.has(group.key) || filtering;
          return (
            <section key={group.key} aria-label={group.label}>
              <h2 className="bsc-conv__group-title">
                <button type="button" className="bsc-conv__group-toggle" data-group={group.key} aria-expanded={open} onClick={() => toggle(group.key)}>
                  <span>{group.label}</span>
                  <span className="bsc-conv__group-count">{group.items.length}</span>
                  <span className="bsc-conv__chevron" aria-hidden="true">{open ? '⌃' : '⌄'}</span>
                </button>
              </h2>
              {open ? group.items.map((thread) => <Row key={thread.id} thread={thread} name={names.get(thread.id)} selected={thread.id === selectedId} onOpen={onOpen} />) : null}
            </section>
          );
        })}
        {onMore ? <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={onMore}>Cargar más conversaciones</button> : null}
        {search.active && search.loadingMore ? <p className="bsc-conv__empty" role="status">Cargando más resultados…</p> : null}
      </>
    );
  }

  return (
    <section className="bsc-conv__list" aria-label="Lista de conversaciones">
      <div className="bsc-conv__list-head">
        <div className="bsc-conv__filters">
          <h1 className="bsc-app__title" tabIndex="-1">Conversaciones</h1>
          <span className="bsc-conv__selects">
          <label>
            <span className="bsc-app__sr">Canal</span>
            <select value={channel} onChange={(event) => setFilters({ term, channel: event.target.value, state })}>
              <option value="">Todos los canales</option>
              {Object.entries(CHANNELS).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
            </select>
          </label>
          <label>
            <span className="bsc-app__sr">Estado</span>
            <select value={state} onChange={(event) => setFilters({ term, channel, state: event.target.value })}>
              <option value="">Todos los estados</option>
              {Object.entries(STATE_NAMES).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
            </select>
          </label>
          </span>
          <label className="bsc-conv__search-field">
            <Icon name="search" />
            <span className="bsc-app__sr">Buscar conversación</span>
            <span className="bsc-app__sr" id="bsc-conv-search-fields">{SEARCH_FIELDS}</span>
            <input ref={searchInput} type="search" placeholder="Buscar conversación" maxLength="128" aria-describedby="bsc-conv-search-fields" title={SEARCH_FIELDS} value={term} onChange={(event) => setFilters({ term: event.target.value, channel, state })} />
          </label>
        </div>
        {mineOff && (channel || state) ? (
          <div className="bsc-conv__mine" data-mine>
            <button type="button" className="bsc-conv__button bsc-conv__button--secondary" data-mine-save disabled aria-describedby="bsc-conv-mine-off">Guardar como mi filtro</button>
            <span id="bsc-conv-mine-off" className="bsc-conv__empty" data-mine-off>{mineOff}</span>
          </div>
        ) : null}
        {canSave || canUse || mine ? (
          <div className="bsc-conv__mine" data-mine>
            {canUse ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary" data-mine-use onClick={() => setFilters({ term, channel: mine.channel, state: mine.state })}>Usar mi filtro ({mineLabel})</button> : null}
            {canSave ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary" data-mine-save onClick={onSaveMine}>Guardar como mi filtro</button> : null}
            {mine ? <button type="button" className="bsc-conv__button bsc-conv__button--secondary" data-mine-forget onClick={onForgetMine}>Olvidar mi filtro</button> : null}
          </div>
        ) : null}
        <details className="bsc-conv__shortcuts" data-shortcuts>
          <summary>Atajos de teclado</summary>
          <ul>
            <li><kbd>↓</kbd> <kbd>↑</kbd> con el foco en una conversación de la lista: pasa a la siguiente o a la anterior. <kbd>Inicio</kbd> y <kbd>Fin</kbd>: primera y última. <kbd>Enter</kbd>: abrir.</li>
            <li><kbd>Alt</kbd> + <kbd>↓</kbd> / <kbd>Alt</kbd> + <kbd>↑</kbd>: abrir la conversación siguiente o anterior de la lista.</li>
            <li><kbd>Esc</kbd>: volver a la lista, con el foco en la misma conversación.</li>
            <li>Al escribir en un campo (búsqueda, respuesta, nota) ningún atajo actúa.</li>
          </ul>
        </details>
      </div>
      <div className="bsc-conv__rows" data-rows ref={rows} onKeyDown={onRowsKey} aria-busy={search.active && search.status === 'loading' ? 'true' : undefined} onScroll={(event) => { if (!activeNow.current) lastTop.current = event.currentTarget.scrollTop; }}>{body}</div>
    </section>
  );
}

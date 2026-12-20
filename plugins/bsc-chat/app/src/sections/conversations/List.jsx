// Lista de conversaciones agrupada (Por revisar, Mis chats, Equipo, Con el bot, Resueltas), con búsqueda y canal.
// Paridad con assets/js/inbox.js. Todo texto del servidor entra como texto de React.
import { Fragment, createElement, useRef, useState } from '@wordpress/element';
import { CHANNELS, STATE_NAMES, channelName, clock, initials, previewOf } from './store.js';
import { Icon } from '../../shell/InboxControls.jsx';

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
  return (
    <span className="bsc-conv__avatar" data-channel={thread.channel} aria-hidden="true">
      {initials(thread.display_name)}
      <ChannelBadge channel={thread.channel} />
    </span>
  );
}

function Row({ thread, selected, onOpen }) {
  const label = [thread.display_name, CHANNELS[thread.channel], STATE_NAMES[thread.state], clock(thread.last_at), thread.unread ? 'Sin leer' : ''].filter(Boolean).join(', ');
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
          <strong>{thread.display_name || 'Sin nombre'}</strong>
          <span className="bsc-conv__time">{clock(thread.last_at)}</span>
        </span>
        <span className={'bsc-conv__row-preview' + (thread.unread ? ' bsc-conv__unread' : '')}>{previewOf(thread) || channelName(thread.channel)}</span>
      </span>
    </button>
  );
}

/**
 * @param {{groups:Array, status:string, selectedId:string, onOpen:Function,
 *   onRetry:Function, onMore:Function|null, filters:{term:string, channel:string}, setFilters:Function}} props
 */
export function List({ groups, status, selectedId, onOpen, onRetry, onMore, filters, setFilters }) {
  const [collapsed, setCollapsed] = useState(() => new Set(['resolved']));
  const search = useRef(null);
  const { term, channel } = filters;
  const filtering = Boolean(term.trim() || channel);
  const pending = groups.filter((group) => group.key !== 'resolved').length;

  const toggle = (key) => setCollapsed((previous) => {
    const next = new Set(previous);
    if (next.has(key)) next.delete(key); else next.add(key);
    return next;
  });
  const clear = () => {
    setFilters({ term: '', channel: '' });
    if (search.current) search.current.focus();
  };

  let body;
  if (status === 'loading') {
    body = <p className="bsc-conv__empty" role="status" data-state="loading">Cargando conversaciones…</p>;
  } else if (status === 'error') {
    body = (
      <div data-state="error">
        <p className="bsc-conv__empty" role="alert">No se pudieron cargar las conversaciones.</p>
        <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={onRetry}>Reintentar</button>
      </div>
    );
  } else {
    body = (
      <>
        {groups.length === 0 || (pending === 0 && !filtering) ? (
          <p className="bsc-conv__empty" role="status" data-state="empty">
            {filtering ? 'No hay coincidencias.' : 'No hay conversaciones pendientes.'}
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
              {open ? group.items.map((thread) => <Row key={thread.id} thread={thread} selected={thread.id === selectedId} onOpen={onOpen} />) : null}
            </section>
          );
        })}
        {onMore ? <button type="button" className="bsc-conv__button bsc-conv__list-action" onClick={onMore}>Cargar más conversaciones</button> : null}
      </>
    );
  }

  return (
    <section className="bsc-conv__list" aria-label="Lista de conversaciones">
      <div className="bsc-conv__list-head">
        <div className="bsc-conv__filters">
          <h1 className="bsc-app__title" tabIndex="-1">Conversaciones</h1>
          <label>
            <span className="bsc-app__sr">Canal</span>
            <select value={channel} onChange={(event) => setFilters({ term, channel: event.target.value })}>
              <option value="">Todos los canales</option>
              {Object.entries(CHANNELS).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
            </select>
          </label>
          <label className="bsc-conv__search-field">
            <Icon name="search" />
            <span className="bsc-app__sr">Buscar conversación</span>
            <input ref={search} type="search" placeholder="Buscar conversación" maxLength="128" value={term} onChange={(event) => setFilters({ term: event.target.value, channel })} />
          </label>
        </div>
      </div>
      <div className="bsc-conv__rows" data-rows>{body}</div>
    </section>
  );
}

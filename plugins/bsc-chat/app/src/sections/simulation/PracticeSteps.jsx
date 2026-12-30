import { createElement, useState } from '@wordpress/element';
import { Icon } from '../../shell/InboxControls.jsx';
import { ChannelBadge } from '../conversations/List.jsx';
import { roles } from './Roles.jsx';

const money = new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 });

// La API determina los permisos y las etapas. Aquí solo ordenamos las acciones que devolvió.
const nextActions = [
  'consult_request', 'consult_form', 'consult_paid', 'consult_pdf', 'special_reply', 'bank_exact', 'bank_proof',
  'add_proposed', 'recommend', 'take', 'reply', 'wompi_approved', 'dispatch', 'deliver', 'received',
  'wa_consent', 'wa_consumer', 'wa_recipient', 'wa_review', 'saved_address', 'new_address',
  'wompi', 'pay', 'shipping', 'confirm', 'quote',
];
const icons = {
  member: 'person', guest: 'bag', product: 'search', add: 'add', add_second: 'add', add_proposed: 'bag',
  recommend: 'messages', first_option: 'search', second_option: 'search', alternative: 'search',
  human: 'people', coupon: 'tag', change_qty: 'sliders', remove_second: 'close', tracking: 'bag',
  note: 'guide', resume: 'play', quote: 'bag', reply: 'messages', take: 'messages',
};
const groups = [
  ['Otras formas de pago', ['nequi', 'bancolombia', 'breb']],
  ['Productos', ['first_option', 'second_option', 'alternative', 'product', 'add', 'add_second']],
  ['Tu compra', ['member', 'guest', 'coupon', 'change_qty', 'remove_second']],
  ['Atención', ['tracking', 'change_order', 'human']],
];

function StepButton({ action, primary, busy, update }) {
  const { id, label } = action;
  if (id === 'special_reply' || id === 'consult_pdf') {
    return <ServiceStep key={id} action={action} busy={busy} update={update} />;
  }
  return <button type="button" data-practice-action={id} data-primary={primary || undefined} disabled={busy} onClick={() => update(id)}>
    {icons[id] ? <Icon name={icons[id]} /> : null}
    <span>{label}</span>
    {!primary ? <Icon name="forward" /> : null}
  </button>;
}

function ServiceStep({ action, busy, update }) {
  const [price, setPrice] = useState('85000');
  const [file, setFile] = useState(null);
  const quote = action.id === 'special_reply';
  const invalid = file && (file.size < 10 || file.size > 2097152 || file.type !== 'application/pdf');
  return <div className="bsc-practice__service">
    {quote ? <label>Valor sin envío (COP)
      <input inputMode="numeric" disabled={busy} maxLength={7} value={price} onChange={e => setPrice(e.target.value.replace(/\D/g, ''))} />
    </label> : <label>PDF de ejemplo (opcional)
      <input type="file" accept="application/pdf" disabled={busy} onChange={e => setFile(e.target.files[0] || null)} />
      {invalid ? <span role="alert">Usa un PDF de hasta 2 MB.</span> : <small>Solo en esta ventana. No se sube a WordPress.</small>}
    </label>}
    <button type="button" data-primary data-practice-action={action.id} disabled={busy || (quote ? !Number(price) : Boolean(invalid))}
      onClick={() => update(action.id, '', 0, quote ? { price: Number(price) } : { file })}>{action.label}</button>
  </div>;
}

const storeLabels = { add: 'Buscar protector solar', add_second: 'Buscar limpiador', product: 'Ver producto disponible', coupon: 'Simular cupón DEMO10' };

export function PracticeSteps({ state, role, busy, update, changeRole, storeCatalog }) {
  const { next_role: next, actions, stage } = state;
  const alternateRole = next && role !== next;
  const available = new Map(actions.filter(({ id }) => id !== 'reset' && !id.startsWith('meta_')).map((action) => [action.id, action]));
  const samples = [];
  if (storeCatalog && role === 'customer') {
    for (const [id, label] of [['photo_catalog', 'Foto de sérum'], ['photo_external', 'Foto fuera de catálogo'], ['voice_sample', 'Nota de voz']]) {
      if (available.has(id) || !state.messages.length) samples.push({ id, label });
      available.delete(id);
    }
  }
  if (storeCatalog) {
    if (available.has('recommend') || available.has('alternative')) {
      for (const id of ['product', 'add', 'add_second']) available.delete(id);
    }
    for (const [id, label] of Object.entries(storeLabels)) {
      if (available.has(id)) available.set(id, { id, label });
    }
  }
  const priority = nextActions.find((id) => available.has(id)) || (stage === 'browse' ? 'product' : null);
  const primary = !alternateRole && available.get(priority);
  if (primary) available.delete(primary.id);
  const sections = groups.map(([title, ids]) => {
    const rows = ids.map((id) => available.get(id)).filter(Boolean);
    rows.forEach(({ id }) => available.delete(id));
    return { title, rows };
  });
  // Una acción nueva siempre queda visible aunque aún no tenga grupo propio.
  if (available.size) sections.unshift({ title: role === 'supervisor' ? 'Pruebas' : 'Opciones', rows: [...available.values()] });
  return <div className="bsc-practice__steps">
    {alternateRole ? <button type="button" disabled={busy} data-primary onClick={() => changeRole(next)}>
      <Icon name="nextChat" />Continuar como {roles[next].toLowerCase()}
    </button> : null}
    {primary ? <StepButton action={primary} busy={busy} update={update} primary /> : null}
    {samples.length ? <details className="bsc-practice__actions">
      <summary>Probar fotos y voz</summary>
      <p>Ejemplos simulados, sin usar cámara, micrófono ni saldo.</p>
      {samples.map(action => <StepButton key={action.id} action={action} busy={busy} update={update} />)}
    </details> : null}
    {sections.map(({ title, rows }) => rows.length ? <div className="bsc-practice__actions" key={title} role="group" aria-label={title}>
      {rows.map((action) => <StepButton key={action.id} action={action} busy={busy} update={update} />)}
    </div> : null)}
  </div>;
}

export function PracticeCart({ state }) {
  if (!state.items.length) return null;
  return <div className="bsc-practice__items">
    {state.items.map((item) => <p key={item.sku}><span>{item.quantity} × {item.name}</span><span>{money.format(item.price * item.quantity)}</span></p>)}
    {state.discount > 0 ? <p className="bsc-practice__discount"><span>Cupón {state.coupon}</span><span>−{money.format(state.discount)}</span></p> : null}
    {state.destination ? <p><span>Envío a {state.destination}</span><span>{money.format(state.freight)}</span></p> : null}
    <p><strong>{state.account && !state.destination ? 'Subtotal sin envío' : 'Total'}</strong><strong>{money.format(state.total)}</strong></p>
  </div>;
}

export function ChannelActivity({ activity, channels, current, busy, choose }) {
  return <div className="bsc-practice__activity" role="group" aria-label="Hilos con actividad">
    <h4>Actividad por canal</h4>
    {activity.map(({ channel, count }) => channels[channel] ? <button key={channel} type="button"
      disabled={busy || channel === current} aria-pressed={channel === current}
      aria-label={channels[channel] + ' · ' + (Number(count) || 0) + ' mensajes'} onClick={() => choose(channel)}>
      <ChannelBadge channel={channel} />{channels[channel]}<span>{Number(count) || 0} {count === 1 ? 'mensaje' : 'mensajes'}</span>
    </button> : null)}
  </div>;
}

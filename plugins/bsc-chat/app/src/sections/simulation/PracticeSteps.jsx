import { createElement } from '@wordpress/element';
import { Icon } from '../../shell/InboxControls.jsx';
import { ChannelBadge } from '../conversations/List.jsx';
import { roles } from './Roles.jsx';

const money = new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 });

// La API determina los permisos y las etapas. Aquí solo ordenamos las acciones que devolvió.
const nextActions = [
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
  ['Productos', ['first_option', 'second_option', 'alternative', 'product', 'add', 'add_second']],
  ['Tu compra', ['member', 'guest', 'coupon', 'change_qty', 'remove_second']],
  ['Atención', ['tracking', 'change_order', 'human']],
];

function StepButton({ action, primary, busy, update }) {
  const { id, label } = action;
  return <button type="button" data-practice-action={id} data-primary={primary || undefined} disabled={busy} onClick={() => update(id)}>
    {icons[id] ? <Icon name={icons[id]} /> : null}
    <span>{label}</span>
    {!primary ? <Icon name="forward" /> : null}
  </button>;
}

const storeLabels = { add: 'Buscar protector solar', add_second: 'Buscar limpiador', product: 'Ver producto disponible', coupon: 'Simular cupón DEMO10' };

export function PracticeSteps({ state, role, busy, update, changeRole, storeCatalog }) {
  const { next_role: next, actions, stage } = state;
  const alternateRole = next && role !== next;
  const available = new Map(actions.filter(({ id }) => id !== 'reset' && !id.startsWith('meta_')).map((action) => [action.id, action]));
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

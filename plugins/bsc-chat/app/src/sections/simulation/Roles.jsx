import { createElement } from '@wordpress/element';
import { ChannelBadge } from '../conversations/List.jsx';

export const roles = { customer: 'Clienta', agent: 'Asesora', supervisor: 'Supervisión' };

export function Choices({ label, entries, selected, disabled, choose, channels = false }) {
  return <div className={'bsc-practice__choices bsc-practice__' + (channels ? 'channels' : 'roles')} role="group" aria-label={label}>
    {Object.entries(entries).map(([key, name]) => (
      <button key={key} type="button" aria-disabled={disabled} aria-pressed={selected === key} onClick={() => { if (!disabled) choose(key); }}>
        {channels ? <ChannelBadge channel={key} /> : null}{name}
      </button>
    ))}
  </div>;
}

export function RoleChoices({ role, disabled, choose }) {
  return <Choices label="Ver como" entries={roles} selected={role} disabled={disabled} choose={choose} />;
}

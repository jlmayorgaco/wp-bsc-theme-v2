(function (root) {
  'use strict';
  // Pestaña «Chat» de la ficha de Clientes BSC (ADM09). El servidor ya pintó el panel con todo escapado: aquí solo se
  // alterna entre la ficha y el panel. Ningún dato se lee ni se interpreta como HTML; los rótulos entran con textContent.
  const PANEL_ID = 'bsc-customer-chat';
  const FORM_ID = 'bsc-customer-editor-form';

  function init() {
    const doc = root.document;
    const panel = doc.getElementById(PANEL_ID);
    const form = doc.getElementById(FORM_ID);
    if (!panel || !form || !form.parentNode || doc.getElementById('bsc-customer-tabs')) return;

    const tabs = [
      { id: 'bsc-customer-tab-profile', label: 'Ficha', target: form },
      { id: 'bsc-customer-tab-chat', label: 'Chat', target: panel }
    ];
    const bar = doc.createElement('div');
    bar.id = 'bsc-customer-tabs';
    bar.className = 'nav-tab-wrapper';
    bar.setAttribute('role', 'tablist');
    bar.setAttribute('aria-label', 'Secciones de la clienta');

    const buttons = tabs.map(function (tab) {
      const button = doc.createElement('button');
      button.type = 'button';
      button.id = tab.id;
      button.className = 'nav-tab';
      button.textContent = tab.label;
      button.setAttribute('role', 'tab');
      button.setAttribute('aria-controls', tab.target.id);
      bar.appendChild(button);
      tab.target.setAttribute('role', 'tabpanel');
      tab.target.setAttribute('aria-labelledby', tab.id);
      return button;
    });

    function select(index, focus) {
      tabs.forEach(function (tab, i) {
        const active = i === index;
        tab.target.hidden = !active;
        buttons[i].setAttribute('aria-selected', active ? 'true' : 'false');
        buttons[i].tabIndex = active ? 0 : -1;
        buttons[i].classList.toggle('nav-tab-active', active);
      });
      if (focus) buttons[index].focus();
    }

    buttons.forEach(function (button, index) {
      button.addEventListener('click', function () { select(index, false); });
      button.addEventListener('keydown', function (event) {
        let next = -1;
        if (event.key === 'ArrowRight') next = (index + 1) % buttons.length;
        else if (event.key === 'ArrowLeft') next = (index + buttons.length - 1) % buttons.length;
        else if (event.key === 'Home') next = 0;
        else if (event.key === 'End') next = buttons.length - 1;
        if (next < 0) return;
        event.preventDefault();
        select(next, true);
      });
    });

    form.parentNode.insertBefore(bar, form);
    // Un enlace con #bsc-customer-chat abre la pestaña de chat; sin él se queda la ficha, como antes.
    select(root.location && root.location.hash === '#' + PANEL_ID ? 1 : 0, false);
  }

  if (root.document.readyState === 'loading') root.document.addEventListener('DOMContentLoaded', init);
  else init();
})(window);

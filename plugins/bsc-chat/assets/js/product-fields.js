(function (root) {
  'use strict';
  // Indicador de ficha completa en Editar Producto BSC (ADM04). Es solo una ayuda mientras se escribe: el servidor
  // valida cada campo al guardar. Los textos llegan en atributos data-* de la pantalla y se escriben con textContent.
  const REQUIRED = ['skin_types', 'ingredients', 'routine_step', 'duration_days'];
  const MIN_DAYS = 7;
  const MAX_DAYS = 730;
  const COMPLETE_CLASS = 'bsc-admin-badge--success';
  const MISSING_CLASS = 'bsc-admin-badge--warning';

  function isFilled(card, field) {
    const controls = Array.prototype.slice.call(card.querySelectorAll('[data-bsc-chat-required="' + field + '"]'));
    if (field === 'skin_types') {
      return controls.some(control => control.checked);
    }
    const value = controls.length ? String(controls[0].value || '').trim() : '';
    if (field === 'ingredients') {
      return value.split(/\r?\n/).some(line => line.trim() !== '');
    }
    if (field === 'duration_days') {
      const days = Number(value);
      return /^[0-9]{1,3}$/.test(value) && days >= MIN_DAYS && days <= MAX_DAYS;
    }
    return value !== '';
  }

  function update(card) {
    const badge = card.querySelector('[data-bsc-chat-facts-status]');
    if (!badge) {
      return;
    }
    const missing = REQUIRED.filter(field => !isFilled(card, field)).length;
    const complete = missing === 0;
    badge.textContent = complete
      ? (card.getAttribute('data-text-complete') || '')
      : (card.getAttribute('data-text-missing') || '').replace('%d', String(missing));
    badge.classList.toggle(COMPLETE_CLASS, complete);
    badge.classList.toggle(MISSING_CLASS, !complete);
  }

  function init() {
    const card = root.document.querySelector('[data-bsc-chat-facts]');
    if (!card) {
      return;
    }
    card.addEventListener('input', () => update(card));
    card.addEventListener('change', () => update(card));
    update(card);
  }

  if (root.document.readyState === 'loading') {
    root.document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
}(window));

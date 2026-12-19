(function (root) {
  'use strict';
  // Activación guiada de canales (ADM14). Solo lee: ninguna acción de la pantalla envía mensajes, cambia ajustes ni
  // llama a Meta. Todo texto dinámico entra con textContent: ningún dato del servidor se interpreta como HTML. El
  // servidor nunca manda el valor de un secreto, solo su estado; aquí tampoco se pide ni se guarda nada del navegador.
  const CHANNELS = { whatsapp: 'WhatsApp', instagram: 'Instagram', web: 'Chat web' };
  const CHANNEL_STATE = { complete: 'Completo', partial: 'Configuración parcial', not_configured: 'Sin configurar' };
  const STEPS = {
    config: 'Configuración presente',
    webhook: 'Webhook verificado',
    templates: 'Plantillas aprobadas',
    inbound: 'Mensaje de prueba recibido',
    outbound: 'Mensaje de prueba enviado',
    pause: 'La pausa del Centro de control cubre el canal web'
  };
  const STEP_STATE = { done: 'Cumplido', pending: 'Pendiente', unchecked: 'Sin comprobar', not_applicable: 'No aplica' };
  const SETTING_STATE = {
    valid: 'Presente · forma correcta · validez ante Meta sin comprobar',
    malformed: 'Forma incorrecta',
    missing: 'Falta',
    off: 'Apagado',
    unchecked: 'Sin comprobar'
  };
  const ACTIONS = {
    set_settings: 'Completa en el servidor los ajustes marcados como «Falta», «Apagado» o «Forma incorrecta». Sus valores no se escriben aquí.',
    verify_webhook: 'Registra la dirección del webhook en Meta y supera el reto de verificación.',
    approve_templates: 'Envía las plantillas a aprobación en Meta y espera a que queden aprobadas.',
    send_test_inbound: 'Escribe un mensaje de prueba al canal y comprueba que llega a la bandeja.',
    send_test_outbound: 'Responde desde la bandeja a un mensaje de prueba y comprueba que sale.',
    cover_web_pause: 'Extiende la pausa del Centro de control para que también cubra el canal web.'
  };
  const MISSING = {
    webhook: 'Todavía no hay un reto de verificación superado.',
    inbound: 'Todavía no se recibió ningún mensaje de prueba.',
    outbound: 'Todavía no se envió ningún mensaje de prueba.',
    templates: 'Todavía no hay plantillas aprobadas registradas.'
  };

  function node(tag, value, className) {
    const el = document.createElement(tag);
    if (value !== undefined) el.textContent = value;
    if (className) el.className = className;
    return el;
  }
  function when(iso) {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) return 'fecha desconocida';
    return new Intl.DateTimeFormat('es-CO', { timeZone: 'America/Bogota', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(date);
  }
  const names = (settings, states) => settings.filter(s => states.includes(s.state)).map(s => s.name).join(', ');

  function detailText(channel, step) {
    const settings = step.settings || [];
    switch (step.detail) {
      case 'missing_settings': return 'Falta configurar: ' + names(settings, ['missing', 'off']) + '.' + (settings.some(s => s.state === 'malformed') ? ' Revisa el formato de: ' + names(settings, ['malformed']) + '.' : '') + (settings.some(s => s.state === 'unchecked') ? ' No se pudo comprobar: ' + names(settings, ['unchecked']) + '.' : '');
      case 'malformed_settings': return 'Revisa el formato de: ' + names(settings, ['malformed']) + '.';
      case 'unchecked_settings': return 'No se pudo comprobar: ' + names(settings, ['unchecked']) + '.' + (settings.some(s => ['missing', 'off'].includes(s.state)) ? ' Falta configurar: ' + names(settings, ['missing', 'off']) + '.' : '');
      case 'blocked_by_config': return 'Primero completa la configuración.';
      case 'no_record': return MISSING[step.id] || 'Todavía no hay registro.';
      case 'source_unavailable': return 'No hay evidencia local para comprobarlo todavía.';
      case 'invalid_data': return 'El registro local no es válido: no se da por cumplido.';
      case 'templates_incomplete': return step.progress ? 'Aprobadas: ' + step.progress.approved + ' de ' + step.progress.expected + '.' : 'Faltan plantillas por aprobar.';
      case 'no_templates': return 'No hay plantillas definidas para este canal.';
      case 'not_covered': return 'La pausa del Centro de control solo cubre WhatsApp e Instagram. Mientras no cubra el canal web, no se puede activar en producción.';
      default: return '';
    }
  }

  function renderStep(channel, step) {
    const li = node('li', undefined, 'bsc-channels__step');
    li.dataset.step = step.id;
    li.dataset.state = step.state;
    const head = node('p', undefined, 'bsc-channels__step-head');
    head.append(node('span', STEPS[step.id] || step.id, 'bsc-channels__step-name'));
    const state = node('span', STEP_STATE[step.state] || 'Sin comprobar', 'bsc-channels__badge');
    state.dataset.stepState = '';
    head.append(state);
    li.append(head);
    if (step.id === 'pause') li.append(node('small', 'Prerrequisito de producción del canal web', 'bsc-channels__tag'));
    if (step.state === 'not_applicable') {
      li.append(node('small', 'Este canal no usa este paso.', 'bsc-channels__note'));
      return li;
    }
    if (step.state === 'done' && step.at) {
      const stamp = node('small', undefined, 'bsc-channels__note');
      stamp.append('Comprobado el ', node('time', when(step.at)));
      li.append(stamp);
    }
    const text = detailText(channel, step);
    if (text && step.state !== 'done') li.append(node('p', text, 'bsc-channels__detail'));
    if (Array.isArray(step.settings)) {
      const list = node('ul', undefined, 'bsc-channels__settings');
      list.setAttribute('aria-label', 'Ajustes de ' + (CHANNELS[channel] || channel));
      step.settings.forEach(setting => {
        const item = node('li', undefined, 'bsc-channels__setting');
        item.dataset.setting = setting.name;
        item.dataset.state = setting.state;
        // Una bandera no es una credencial: no se dice nada de Meta.
        const text = setting.state === 'valid' && setting.name.endsWith('_ENABLED') ? 'Presente · encendida' : (SETTING_STATE[setting.state] || 'Sin comprobar');
        item.append(node('code', setting.name), ' — ', node('span', text));
        list.append(item);
      });
      li.append(list);
    }
    return li;
  }

  function renderChannel(item) {
    const label = CHANNELS[item.channel] || item.channel;
    const li = node('li', undefined, 'bsc-channels__channel');
    li.dataset.channel = item.channel;
    li.dataset.state = item.state;
    const section = node('section');
    const title = node('h3', label);
    title.id = 'bsc-channels-title-' + item.channel;
    section.setAttribute('aria-labelledby', title.id);
    section.append(title);
    section.append(node('p', CHANNEL_STATE[item.state] || 'Sin comprobar', 'bsc-channels__state'));
    const open = item.steps.filter(step => step.state !== 'done' && step.state !== 'not_applicable');
    if (item.next) {
      const next = node('p', undefined, 'bsc-channels__next');
      next.dataset.next = '';
      next.append(node('strong', 'Siguiente paso: '), (STEPS[item.next.step] || item.next.step) + '. ' + (ACTIONS[item.next.action] || ''));
      section.append(next);
    }
    const gate = node('p', undefined, 'bsc-channels__activation');
    gate.dataset.activation = '';
    gate.textContent = item.can_activate
      ? 'Listo para activar: todos los pasos están cumplidos.'
      : 'No se puede activar: ' + open.length + (open.length === 1 ? ' paso pendiente.' : ' pasos pendientes.');
    section.append(gate);
    const steps = node('ol', undefined, 'bsc-channels__steps');
    steps.setAttribute('aria-label', 'Pasos de ' + label);
    item.steps.forEach(step => steps.append(renderStep(item.channel, step)));
    section.append(steps);
    li.append(section);
    return li;
  }

  function mount(el, client) {
    const $ = s => el.querySelector(s);
    const say = text => { $('[data-status]').textContent = text; };
    let blocked = false, busy = false, loaded = false;

    // Quita todo y explica por qué: sesión vencida o permiso retirado.
    function deny(error) {
      if (error.status !== 401 && error.status !== 403) return false;
      blocked = true;
      $('[data-main]').remove();
      $('[data-notice]').hidden = true;
      $('[data-load]').hidden = true;
      say(error.status === 401 ? 'Sesión vencida. Vuelve a iniciar sesión en WordPress.' : 'Tu permiso para ver la activación de canales fue retirado.');
      return true;
    }

    function valid(data) {
      return data && Array.isArray(data.channels) && data.channels.every(item => item && typeof item.channel === 'string' && Array.isArray(item.steps));
    }

    function paint(data) {
      const list = $('[data-channels]');
      list.replaceChildren(...data.channels.map(renderChannel));
      $('[data-empty]').hidden = data.channels.length > 0;
      $('[data-degraded]').hidden = !data.degraded;
    }

    async function load() {
      if (blocked || busy) return;
      busy = true;
      el.setAttribute('aria-busy', 'true');
      $('[data-notice]').hidden = true;
      if (loaded) say('Actualizando…');
      else {
        $('[data-load]').hidden = false;
        $('[data-load-text]').textContent = 'Cargando los canales…';
        $('[data-load-retry]').hidden = true;
      }
      try {
        const data = await client.request('channel-setup');
        if (!valid(data)) throw new Error('Respuesta no válida.');
        paint(data);
        loaded = true;
        $('[data-load]').hidden = true;
        $('[data-main]').hidden = false;
        say('Lista actualizada.');
      } catch (error) {
        if (deny(error)) return;
        if (loaded) {
          say('');
          $('[data-notice-text]').textContent = 'No se pudo actualizar la lista. Lo que ves es la última lectura. Intenta de nuevo en un momento.';
          $('[data-notice]').hidden = false;
        } else {
          $('[data-load-text]').textContent = 'No se pudo leer el estado de los canales.';
          $('[data-load-retry]').hidden = false;
        }
      } finally {
        busy = false;
        el.removeAttribute('aria-busy');
      }
    }

    $('[data-refresh]').addEventListener('click', () => load());
    $('[data-load-retry]').addEventListener('click', () => load());
    $('[data-notice-close]').addEventListener('click', () => { $('[data-notice]').hidden = true; });
    $('[data-nav-select]')?.addEventListener('change', event => {
      // Solo mismo origen y dentro de wp-admin; admin_url() puede ser absoluta o relativa.
      let url;
      try { url = new URL(event.target.value, root.location.href); } catch (error) { return; }
      if (url.origin === root.location.origin && url.pathname.startsWith('/wp-admin/')) root.location.assign(url.href);
    });
    load();
  }
  const el = document.querySelector('[data-bsc-channels]');
  if (el) {
    try { mount(el, new root.BscChat.Client(el.dataset.rest, el.dataset.nonce)); }
    catch (error) { el.querySelector('[data-status]').textContent = 'No se pudo iniciar la activación de canales.'; }
  }
})(globalThis);

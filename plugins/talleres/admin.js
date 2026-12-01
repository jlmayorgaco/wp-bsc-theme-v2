(() => {
  const markDirty = (form) => {
    const flag = form.querySelector('[data-dirty]');
    if (flag) flag.hidden = false;
  };

  const hero = document.querySelector('[data-workshop-hero]');
  if (hero) {
    const input = hero.elements.hero_image;
    const preview = hero.querySelector('[data-hero-preview]');
    const status = hero.querySelector('[data-hero-status]');
    const reset = hero.querySelector('[data-reset-hero-image]');
    const show = (src, text, custom) => {
      preview.querySelector('img').src = src;
      status.textContent = text;
      reset.hidden = !custom;
      markDirty(hero);
    };
    let frame;
    hero.querySelector('[data-choose-hero-image]').addEventListener('click', () => {
      frame = frame || wp.media({ title: 'Imagen del encabezado de Talleres', library: { type: 'image' }, multiple: false, button: { text: 'Usar esta imagen' } });
      frame.off('select').on('select', () => {
        const image = frame.state().get('selection').first().toJSON();
        const small = image.width && image.width < 1920 ? ' · Mide ' + image.width + ' px de ancho: puede verse borrosa en pantallas grandes.' : '';
        input.value = image.id;
        show(image.sizes?.large?.url || image.url, 'Imagen personalizada: ' + (image.title || image.filename) + small, true);
      });
      frame.open();
    });
    reset.addEventListener('click', () => {
      input.value = '';
      show(preview.dataset.defaultSrc, 'Imagen original del tema.', false);
    });
  }

  const gallery = document.querySelector('[data-workshop-gallery]');
  if (gallery) {
    const ids = gallery.elements.video_ids;
    const list = gallery.querySelector('[data-workshop-videos]');
    const template = gallery.querySelector('[data-workshop-video-template]');
    const empty = gallery.querySelector('[data-videos-empty]');
    const items = () => Array.from(list.children);
    const sync = (dirty = true) => {
      const all = items();
      ids.value = all.map((item) => item.dataset.videoId).join(',');
      all.forEach((item, index) => {
        item.querySelector('[data-video-position]').textContent = (index + 1) + ' de ' + all.length;
        item.querySelector('[data-move-video="-1"]').disabled = index === 0;
        item.querySelector('[data-move-video="1"]').disabled = index === all.length - 1;
      });
      empty.hidden = all.length > 0;
      if (dirty) markDirty(gallery);
    };
    const build = (video) => {
      const existing = list.querySelector('[data-video-id="' + video.id + '"]');
      if (existing) return existing;
      const item = template.content.firstElementChild.cloneNode(true);
      const player = item.querySelector('video');
      const poster = video.image && video.image.src;
      item.dataset.videoId = video.id;
      player.src = video.url;
      player.removeAttribute('poster');
      if (poster && !poster.includes('/wp-includes/')) player.poster = poster;
      const title = item.querySelector('[data-video-title]');
      title.name = 'video_titles[' + video.id + ']';
      title.value = video.title || video.filename;
      return item;
    };

    // Videos without a poster get one from their first frame, so Safari/iOS show a preview instead of a grey box.
    const settings = window.bscWorkshopsAdmin;
    const pending = new Set();
    let queue = Promise.resolve();
    const captureFrame = (url) => new Promise((resolve, reject) => {
      const source = document.createElement('video');
      let timer = 0;
      const done = (error, blob) => {
        window.clearTimeout(timer);
        source.removeAttribute('src');
        source.load();
        if (error) reject(error); else resolve(blob);
      };
      timer = window.setTimeout(() => done(new Error('timeout')), 30000);
      source.muted = true;
      source.playsInline = true;
      source.preload = 'auto';
      source.addEventListener('error', () => done(new Error('video')), { once: true });
      source.addEventListener('loadeddata', () => { source.currentTime = 0.001; }, { once: true });
      source.addEventListener('seeked', () => {
        const scale = Math.min(1, 1280 / Math.max(source.videoWidth, source.videoHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(source.videoWidth * scale);
        canvas.height = Math.round(source.videoHeight * scale);
        if (!canvas.width || !canvas.height) { done(new Error('size')); return; }
        canvas.getContext('2d').drawImage(source, 0, 0, canvas.width, canvas.height);
        canvas.toBlob((blob) => (blob ? done(null, blob) : done(new Error('blob'))), 'image/jpeg', 0.85);
      }, { once: true });
      source.src = url;
    });
    const ensurePoster = (item) => {
      const player = item.querySelector('video');
      const id = item.dataset.videoId;
      if (!settings || !id || id === '0' || player.getAttribute('poster') || pending.has(id)) return;
      const status = item.querySelector('[data-video-poster-status]');
      pending.add(id);
      status.textContent = 'Creando portada…';
      queue = queue.then(async () => {
        try {
          const body = new FormData();
          body.append('action', 'bsc_workshops_video_poster');
          body.append('_ajax_nonce', settings.posterNonce);
          body.append('video_id', id);
          body.append('poster', await captureFrame(player.currentSrc || player.src), 'poster.jpg');
          const response = await fetch(settings.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
          const result = await response.json();
          if (!result.success) throw new Error((result.data && result.data.message) || 'error');
          player.poster = result.data.url;
          status.textContent = 'Portada creada';
        } catch (error) {
          status.textContent = 'No se pudo crear la portada';
        } finally {
          pending.delete(id);
        }
      });
    };

    const frame = wp.media({ title: 'Elegir videos de talleres', library: { type: 'video' }, multiple: 'add', button: { text: 'Usar estos videos' } });
    frame.on('open', () => {
      const selected = ids.value ? ids.value.split(',').map((id) => wp.media.attachment(id)) : [];
      selected.forEach((attachment) => attachment.fetch());
      frame.state().get('selection').reset(selected);
    });
    frame.on('select', () => {
      list.querySelectorAll('video').forEach((player) => player.pause());
      list.replaceChildren(...frame.state().get('selection').toJSON().map(build));
      items().forEach(ensurePoster);
      sync();
    });
    gallery.querySelector('[data-choose-workshop-videos]').addEventListener('click', () => frame.open());
    gallery.querySelector('[data-clear-workshop-videos]').addEventListener('click', () => {
      if (!items().length || !window.confirm('¿Quitar todos los videos del carrusel?')) return;
      list.replaceChildren();
      sync();
    });

    list.addEventListener('input', (event) => {
      if (event.target.matches('[data-video-title]')) markDirty(gallery);
    });
    // Let the title field select text instead of starting a card drag.
    list.addEventListener('focusin', (event) => {
      if (event.target.matches('[data-video-title]')) event.target.closest('[data-video-id]').draggable = false;
    });
    list.addEventListener('focusout', (event) => {
      if (event.target.matches('[data-video-title]')) event.target.closest('[data-video-id]').draggable = true;
    });
    list.addEventListener('click', (event) => {
      const item = event.target.closest('[data-video-id]');
      if (!item) return;
      const move = event.target.closest('[data-move-video]');
      if (move) {
        const back = move.dataset.moveVideo === '-1';
        const sibling = back ? item.previousElementSibling : item.nextElementSibling;
        if (sibling) sibling.insertAdjacentElement(back ? 'beforebegin' : 'afterend', item);
        sync();
        (move.disabled ? item.querySelector('[data-move-video]:not(:disabled)') : move)?.focus();
      } else if (event.target.closest('[data-remove-video]')) {
        item.querySelector('video').pause();
        item.remove();
        sync();
      }
    });

    let dragged = null;
    list.addEventListener('dragstart', (event) => {
      dragged = event.target.closest && event.target.closest('[data-video-id]');
      if (!dragged) return;
      dragged.classList.add('is-dragging');
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', dragged.dataset.videoId);
    });
    list.addEventListener('dragover', (event) => {
      if (!dragged) return;
      event.preventDefault();
      const target = event.target.closest('[data-video-id]');
      if (!target || target === dragged) return;
      const box = target.getBoundingClientRect();
      target.insertAdjacentElement(event.clientX > box.left + box.width / 2 ? 'afterend' : 'beforebegin', dragged);
    });
    list.addEventListener('drop', (event) => event.preventDefault());
    list.addEventListener('dragend', () => {
      if (!dragged) return;
      dragged.classList.remove('is-dragging');
      dragged = null;
      sync();
    });
    sync(false);
    items().forEach(ensurePoster);
  }

  const editor = document.querySelector('.bsc-workshops-admin__editor');
  if (!editor) return;

  const slots = editor.querySelector('[data-workshop-slots]');
  const template = editor.querySelector('[data-workshop-slot-template]');
  editor.querySelector('[data-add-workshop-slot]').addEventListener('click', () => {
    const key = typeof window.crypto.randomUUID === 'function'
      ? window.crypto.randomUUID()
      : Array.from(window.crypto.getRandomValues(new Uint8Array(16)), (byte, index) => {
          if (index === 6) byte = (byte & 15) | 64;
          if (index === 8) byte = (byte & 63) | 128;
          return ([4, 6, 8, 10].includes(index) ? '-' : '') + byte.toString(16).padStart(2, '0');
        }).join('');
    const row = template.content.cloneNode(true);
    row.querySelectorAll('[name]').forEach((input) => {
      input.name = input.name.replace('__new__', key);
    });
    const firstInput = row.querySelector('input');
    slots.append(row);
    firstInput.focus();
  });
  slots.addEventListener('click', (event) => {
    const button = event.target.closest('[data-remove-workshop-slot]');
    if (button) {
      button.closest('[data-workshop-slot]').remove();
      editor.querySelector('[data-add-workshop-slot]').focus();
    }
  });

  const imageId = editor.elements.image;
  const preview = editor.querySelector('[data-workshop-image]');
  editor.querySelector('[data-choose-workshop-image]')?.addEventListener('click', () => {
    const frame = wp.media({ title: 'Elegir foto del taller', library: { type: 'image' }, multiple: false });
    frame.on('select', () => {
      const attachment = frame.state().get('selection').first().toJSON();
      const img = document.createElement('img');
      img.src = attachment.sizes?.thumbnail?.url || attachment.url;
      img.alt = '';
      imageId.value = attachment.id;
      preview.replaceChildren(img);
    });
    frame.open();
  });
  editor.querySelector('[data-clear-workshop-image]')?.addEventListener('click', () => {
    imageId.value = '';
    preview.replaceChildren();
  });
  document.querySelectorAll('[data-cancel-workshop-booking]').forEach((button) => {
    button.addEventListener('click', (event) => {
      if (!window.confirm('¿Confirmas que quieres continuar con ' + button.textContent.toLowerCase() + '?')) event.preventDefault();
    });
  });
})();

(() => {
  // The browser owns the final srcset, priority and lazy loading, even without JS.
  // Only add a small temporary layer if the full image is still on its way.
  const showPreview = async (image) => {
    const ready = () => image.complete && image.naturalWidth > 0;
    if (ready() || navigator.connection?.saveData || document.hidden) return;
    const mobile = window.matchMedia('(max-width: 760px)');
    const { workshopPreview, workshopPreviewMobile } = image.dataset;
    const source = () => mobile.matches && workshopPreviewMobile ? workshopPreviewMobile : workshopPreview;
    const url = source();
    if (!url || image.currentSrc === url) return;

    const preview = new Image();
    const target = image.closest('picture') || image;
    const motion = preview.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (motion && target !== image) {
      // If the full photo wins the race, blend it directly over the tiny background.
      image.addEventListener('load', () => {
        if (!preview.isConnected) image.animate({ opacity: [0.3, 1] }, 140);
      }, { once: true });
    }
    preview.alt = '';
    preview.className = 'bsc-workshops__preview';
    preview.setAttribute('aria-hidden', 'true');
    if (workshopPreviewMobile) preview.dataset.artDirected = '';
    preview.fetchPriority = image.fetchPriority === 'high' ? 'high' : 'low';
    preview.src = url;
    try {
      await preview.decode();
    } catch {
      return; // A missing preview must never interrupt the original download.
    }
    if (ready() || source() !== url) return;

    target.before(preview);
    if (motion) preview.animate({ opacity: [0, 1] }, 140);
    const remove = () => {
      preview.remove();
      image.removeEventListener('load', reveal);
      if (workshopPreviewMobile) mobile.removeEventListener('change', remove);
    };
    const reveal = async () => {
      try {
        await image.decode();
        if (motion && preview.isConnected) {
          // Start at the current opacity if the preview was still fading in.
          await preview.animate({ opacity: [getComputedStyle(preview).opacity, 0] }, 180).finished;
        }
      } catch {
        // A resize or a cancelled animation may interrupt decoding.
      } finally {
        remove();
      }
    };
    image.addEventListener('load', reveal, { once: true });
    if (workshopPreviewMobile) mobile.addEventListener('change', remove, { once: true });
  };

  const hero = document.querySelector('.bsc-workshops__hero img[data-workshop-preview]');
  if (hero) showPreview(hero);
  if ('IntersectionObserver' in window) {
    const near = new IntersectionObserver((entries, observer) => {
      for (const entry of entries) {
        if (!entry.isIntersecting) continue;
        observer.unobserve(entry.target);
        showPreview(entry.target);
      }
    }, { rootMargin: '160px 0px' });
    document.querySelectorAll('.bsc-workshops img[loading="lazy"][data-workshop-preview]').forEach(image => near.observe(image));
  }

  const carousel = document.querySelector('[data-workshop-carousel]');
  if (carousel) {
    const slides = [...carousel.querySelectorAll('.bsc-workshops__slide')];
    const videos = [...carousel.querySelectorAll('video')];
    // Keep the native play controls. Only videos without an uploaded cover need a first frame.
    const prepareVisibleVideos = () => {
      for (const video of videos) {
        if (!video.closest('[data-position]')) continue;
        if (video.dataset.poster) {
          if (!video.hasAttribute('poster')) video.poster = video.dataset.poster;
        } else {
          video.preload = 'metadata';
        }
      }
    };
    if ('IntersectionObserver' in window) {
      const observer = new IntersectionObserver((entries) => {
        if (!entries.some(entry => entry.isIntersecting)) return;
        observer.disconnect();
        prepareVisibleVideos();
      }, { rootMargin: '600px 0px' });
      observer.observe(carousel);
    } else {
      prepareVisibleVideos();
    }
    videos.forEach((video) => video.addEventListener('play', () => {
      videos.forEach((other) => { if (other !== video && !other.paused) other.pause(); });
    }));

    if (slides.length > 1) {
      const status = carousel.querySelector('[data-workshop-slide-status]');
      let current = slides.findIndex((slide) => slide.dataset.position === '0');
      const step = (direction) => {
        current = (current + direction + slides.length) % slides.length;
        slides.forEach((slide) => { delete slide.dataset.position; });
        videos.forEach((video) => { if (!video.paused) video.pause(); });
        const next = (current + 1) % slides.length;
        if (slides.length > 2) slides[(current + slides.length - 1) % slides.length].dataset.position = '-1';
        slides[current].dataset.position = '0';
        slides[next].dataset.position = '1';
        prepareVisibleVideos();
        status.textContent = slides[current].querySelector('figcaption').textContent;
      };
      carousel.querySelectorAll('[data-workshop-direction]').forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => step(Number(button.dataset.workshopDirection)));
      });
      let touchStart;
      carousel.addEventListener('touchstart', (event) => {
        touchStart = undefined;
        if (event.touches.length !== 1 || event.target.closest('button')) return;
        const {clientX, clientY} = event.touches[0];
        const video = event.target.closest('video');
        if (video && (!video.paused || clientY > video.getBoundingClientRect().bottom - 48)) return;
        touchStart = {clientX, clientY};
      }, {passive: true});
      carousel.addEventListener('touchend', (event) => {
        if (!touchStart || event.touches.length) return;
        const x = event.changedTouches[0].clientX - touchStart.clientX;
        const y = event.changedTouches[0].clientY - touchStart.clientY;
        touchStart = undefined;
        if (Math.abs(x) > 42 && Math.abs(x) > Math.abs(y) * 1.3) step(x < 0 ? 1 : -1);
      }, {passive: true});
      carousel.addEventListener('touchcancel', () => { touchStart = undefined; });
    }
  }

  const next = document.querySelector('.bsc-workshops__next');
  if (next) {
    const cells = next.querySelectorAll('[data-workshop-countdown]');
    const start = Number(next.dataset.start);
    const render = () => {
      const minutes = Math.max(0, Math.ceil((start - Date.now() / 1000) / 60));
      const values = [Math.floor(minutes / 1440), Math.floor(minutes % 1440 / 60), minutes % 60];
      cells.forEach((cell, index) => { cell.textContent = String(values[index]).padStart(2, '0'); });
      return minutes > 0;
    };
    if (render()) {
      const timer = window.setInterval(() => { if (!render()) window.clearInterval(timer); }, 5000);
    }
  }

  const numberFormat = new Intl.NumberFormat('es-CO', { useGrouping: 'always' });
  document.querySelectorAll('.bsc-workshops__booking').forEach((form) => {
    const seats = form.elements.seats;
    if (!seats) return;
    const remaining = form.querySelector('[data-remaining]');
    const price = form.querySelector('[data-price]');
    const unitPrice = Number(price.dataset.price);
    const groupPrice = Number(price.dataset.groupPrice);
    const amount = form.querySelector('.bsc-workshops__amount');
    const discount = form.querySelector('[data-discount]');
    const original = form.querySelector('[data-original]');
    const less = form.querySelector('[data-step="-1"]');
    const more = form.querySelector('[data-step="1"]');

    const refresh = (normalize = false) => {
      const slot = form.querySelector('input[name="slot"]:checked');
      const available = Number(slot.dataset.seats);
      const quantity = Math.max(1, Math.min(available, Math.trunc(seats.valueAsNumber || 1)));
      seats.max = available;
      if (normalize) seats.value = quantity;
      less.disabled = quantity <= 1;
      more.disabled = quantity >= available;
      remaining.textContent = available === 1 ? '¡Queda el último cupo!' :
        (available <= 3 ? '¡Quedan los últimos ' + available + ' cupos!' : 'Quedan ' + available + ' cupos');
      const discounted = quantity > 1 && groupPrice < unitPrice;
      price.textContent = '$' + numberFormat.format((discounted ? groupPrice : unitPrice) * quantity);
      if (discount) {
        discount.hidden = !discounted;
        amount.classList.toggle('bsc-workshops__amount--discount', discounted);
        original.textContent = discounted ? '$' + numberFormat.format(unitPrice * quantity) : '';
      }
    };
    form.querySelectorAll('input[name="slot"]').forEach((radio) => radio.addEventListener('change', () => refresh(true)));
    less.addEventListener('click', () => { seats.stepDown(); refresh(true); });
    more.addEventListener('click', () => { seats.stepUp(); refresh(true); });
    seats.addEventListener('input', () => refresh());
    seats.addEventListener('change', () => refresh(true));
    refresh();
  });
})();

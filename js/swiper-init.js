/**
 * BSC Hero Slider — Swiper initialization.
 * Extracted from swiper.php inline script for cacheability.
 * Depends on: swiper-js (vendor/swiper/swiper-bundle.min.js)
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    var wrapper = document.querySelector('.bsc__home-swiper .swiper-wrapper');
    if (!wrapper) return;

    var hero = wrapper.closest('.bsc__home-swiper');
    var swiper;
    var timer;

    // A tab can stay open beyond the cache lifetime or return from the back-forward cache.
    function refreshOffers() {
      clearTimeout(timer);
      var now = Date.now();
      var next = Infinity;
      var expired = [];
      wrapper.querySelectorAll('[data-bsc-ends-at]').forEach(function (slide) {
        var end = Number(slide.dataset.bscEndsAt) * 1000;
        if (end > now) next = Math.min(next, end);
        else expired.push(slide);
      });
      if (Number.isFinite(next)) {
        timer = setTimeout(refreshOffers, Math.min(next - now, 2147483647));
      }
      if (swiper && !expired.length) return;
      var active = wrapper.querySelector('.swiper-slide-active');
      // Restore the original DOM order before rebuilding loop indices.
      if (swiper) swiper.destroy(true, true);
      expired.forEach(function (slide) { slide.remove(); });
      var slides = Array.from(wrapper.querySelectorAll('.swiper-slide'));
      if (!slides.length) {
        hero.style.display = 'none';
        return;
      }
      /* global Swiper */
      swiper = new Swiper(hero, {
        loop: slides.length > 1,
        autoHeight: true,
        initialSlide: Math.max(0, slides.indexOf(active)),
        autoplay: false,
        speed: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 300,
        navigation: {
          nextEl: '.bsc-swiper__nav--next',
          prevEl: '.bsc-swiper__nav--prev',
        },
      });
      swiper.on('realIndexChange', prepareSlides);
      swiper.on('slideChange', syncInert);
      swiper.on('transitionEnd', syncInert);
      prepareSlides();
      syncInert();
    }

    // Lazy slide images can change height after Swiper has measured the slide.
    // Only the active slide may drive auto-height: loading an off-screen image
    // with a different aspect ratio must not resize the visible hero.
    function observeHeight(image) {
      function updateHeight() {
        var slide = image.closest('.swiper-slide');
        if (!slide || !slide.classList.contains('swiper-slide-active')) return;

        window.requestAnimationFrame(function () {
          // The active slide can change before this frame runs.
          if (swiper && !swiper.destroyed && wrapper.contains(slide) && slide.classList.contains('swiper-slide-active')) {
            swiper.updateAutoHeight(0);
          }
        });
      }

      if (image.complete) {
        if (image.naturalWidth) updateHeight();
      } else {
        image.addEventListener('load', updateHeight, { once: true });
      }
    }

    // Swiper reorders nodes in loop mode. Resolve neighbors by their original slide index.
    function prepareSlides() {
      var count = swiper.slides.length;
      swiper.slides.forEach(function (slide) {
        var distance = Math.abs(Number(slide.dataset.swiperSlideIndex || 0) - swiper.realIndex);
        if (distance > 1 && distance !== count - 1) return;
        // Upgrade lazy images of the neighbors so a swipe never reveals an unrequested picture.
        slide.querySelectorAll('img[loading="lazy"]').forEach(function (lazy) {
          lazy.loading = 'eager';
        });
        var template = slide.querySelector('template[data-slide-picture]');
        if (template) {
          var image = template.content.querySelector('img');
          image.loading = 'eager';
          template.replaceWith(template.content);
          observeHeight(image);
        }
      });
    }

    // ACC01: only the visible slide can take keyboard focus or be read; the others stay inert
    // until the arrows bring them in, so Tab never lands on an off-screen banner button.
    function syncInert() {
      swiper.slides.forEach(function (slide, index) {
        slide.inert = index !== swiper.activeIndex;
      });
    }
    wrapper.querySelectorAll('img').forEach(observeHeight);
    if (wrapper.querySelector('[data-bsc-ends-at]')) {
      window.addEventListener('pageshow', refreshOffers);
      document.addEventListener('visibilitychange', refreshOffers);
    }
    refreshOffers();
  });
}());

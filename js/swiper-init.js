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

    // A cached page must never show a promotion past its end: drop expired slides before Swiper measures.
    var now = Math.floor(Date.now() / 1000);
    wrapper.querySelectorAll('[data-bsc-ends-at]').forEach(function (slide) {
      if (Number(slide.getAttribute('data-bsc-ends-at')) <= now) slide.remove();
    });
    if (!wrapper.querySelector('.swiper-slide')) {
      var hero = wrapper.closest('.bsc__home-swiper');
      if (hero) hero.style.display = 'none';
      return;
    }

    /* global Swiper */
    var swiper = new Swiper('.bsc__home-swiper', {
      loop: true,
      autoHeight: true,
      initialSlide: 0,
      autoplay: false,
      speed: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 300,
      navigation: {
        nextEl: '.bsc-swiper__nav--next',
        prevEl: '.bsc-swiper__nav--prev',
      },
    });

    // Lazy slide images can change height after Swiper has measured the slide.
    // Only the active slide may drive auto-height: loading an off-screen image
    // with a different aspect ratio must not resize the visible hero.
    function observeHeight(image) {
      function updateHeight() {
        var slide = image.closest('.swiper-slide');
        if (!slide || !slide.classList.contains('swiper-slide-active')) return;

        window.requestAnimationFrame(function () {
          // The active slide can change before this frame runs.
          if (slide.classList.contains('swiper-slide-active')) {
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

    wrapper.querySelectorAll('img').forEach(observeHeight);

    // Swiper reorders nodes in loop mode. Resolve neighbors by their original slide index.
    function prepareSlides() {
      var count = swiper.slides.length;
      swiper.slides.forEach(function (slide) {
        var distance = Math.abs(Number(slide.dataset.swiperSlideIndex) - swiper.realIndex);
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
    swiper.on('realIndexChange', prepareSlides);
    prepareSlides();

    // ACC01: only the visible slide can take keyboard focus or be read; the others stay inert
    // until the arrows bring them in, so Tab never lands on an off-screen banner button.
    function syncInert() {
      swiper.slides.forEach(function (slide, index) {
        slide.inert = index !== swiper.activeIndex;
      });
    }
    swiper.on('slideChange', syncInert);
    swiper.on('transitionEnd', syncInert);
    syncInert();
  });
}());

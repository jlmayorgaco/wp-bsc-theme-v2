/**
 * BSC Mobile Menu — toggle sidebar open/close.
 * Extracted from header.php inline script for cacheability.
 */
(function () {
  'use strict';

  var menuToggleBtn = document.getElementById('mobileMenuToggle');
  var mobileHeader  = document.getElementById('mobileHeader');
  var sidebar       = document.getElementById('mobileSidebar');
  var body          = document.body;
  var root          = document.documentElement;
  var offsetFrameId = 0;

  if (!menuToggleBtn || !mobileHeader || !sidebar) return;

  function syncMobileOverlayTop() {
    offsetFrameId = 0;

    var headerBottom = Math.max(0, Math.ceil(mobileHeader.getBoundingClientRect().bottom));
    root.style.setProperty('--header-mobile-overlay-top', headerBottom + 'px');
  }

  function requestOverlayTopSync() {
    if (offsetFrameId) return;

    offsetFrameId = window.requestAnimationFrame(syncMobileOverlayTop);
  }

  var focusableSelector = 'a[href], button:not([disabled]), summary, input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  // Visible, enabled controls inside the open sidebar, in DOM order (closed <details> content is skipped).
  function getSidebarFocusables() {
    return Array.prototype.filter.call(sidebar.querySelectorAll(focusableSelector), function (el) {
      var closedDetails = el.closest('details:not([open])');
      if (closedDetails && !(el.tagName === 'SUMMARY' && el.parentNode === closedDetails)) return false;
      return el.getClientRects().length > 0;
    });
  }

  function setMobileMenuState(isOpen) {
    sidebar.classList.toggle('is-open', isOpen);
    body.classList.toggle('mobile-menu-open', isOpen);
    sidebar.setAttribute('aria-hidden', String(!isOpen));
    sidebar.inert = !isOpen;
    menuToggleBtn.setAttribute('aria-expanded', String(isOpen));
    menuToggleBtn.setAttribute('aria-label', isOpen ? 'Cerrar menú' : 'Abrir menú');

    requestOverlayTopSync();
  }

  function toggleMobileMenu() {
    var opening = !sidebar.classList.contains('is-open');
    setMobileMenuState(opening);
    if (opening) {
      var first = getSidebarFocusables()[0];
      if (first) first.focus({ preventScroll: true });
    } else {
      menuToggleBtn.focus({ preventScroll: true });
    }
  }

  menuToggleBtn.addEventListener('click', toggleMobileMenu);

  document.addEventListener('keydown', function (e) {
    if (!sidebar.classList.contains('is-open')) return;

    if (e.key === 'Escape') {
      setMobileMenuState(false);
      menuToggleBtn.focus();
      return;
    }

    // Keep Tab inside the open menu: sidebar controls plus the toggle that closes it.
    if (e.key !== 'Tab') return;

    // The cycle is: toggle -> sidebar controls -> toggle (other header controls stay out of reach).
    var items = getSidebarFocusables();
    if (!items.length) return;
    var first = items[0];
    var last = items[items.length - 1];
    var active = document.activeElement;
    var target = null;

    if (active === menuToggleBtn) {
      target = e.shiftKey ? last : first;
    } else if (!sidebar.contains(active)) {
      target = e.shiftKey ? last : first;
    } else if (e.shiftKey && active === first) {
      target = menuToggleBtn;
    } else if (!e.shiftKey && active === last) {
      target = menuToggleBtn;
    }

    if (target) {
      e.preventDefault();
      target.focus();
    }
  });

  // Close menu when clicking the overlay (outside sidebar)
  document.addEventListener('click', function (e) {
    if (
      sidebar.classList.contains('is-open') &&
      !sidebar.contains(e.target) &&
      !menuToggleBtn.contains(e.target)
    ) {
      setMobileMenuState(false);
    }
  });

  window.addEventListener('scroll', requestOverlayTopSync, { passive: true });
  window.addEventListener('resize', function () {
    if (window.getComputedStyle(mobileHeader).display === 'none') {
      setMobileMenuState(false);
    }

    requestOverlayTopSync();
  }, { passive: true });
  window.addEventListener('orientationchange', requestOverlayTopSync);
  window.addEventListener('load', requestOverlayTopSync);

  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', requestOverlayTopSync);
  }

  if ('ResizeObserver' in window) {
    var headerResizeObserver = new ResizeObserver(requestOverlayTopSync);
    headerResizeObserver.observe(mobileHeader);

    var adminBar = document.getElementById('wpadminbar');
    if (adminBar) headerResizeObserver.observe(adminBar);
  }

  syncMobileOverlayTop();
}());

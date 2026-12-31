document.querySelectorAll('.bsc__menu-nav--button').forEach((btn) => {
  const targetId = btn.dataset.target;
  const targetMenu = document.getElementById(targetId);
  if (!targetMenu) return;

  let hideTimeout;

  const showMenu = () => {
    clearTimeout(hideTimeout);
    targetMenu.hidden = false;
    targetMenu.classList.add('visible');
    btn.setAttribute('aria-expanded', 'true');
    targetMenu.querySelectorAll('img[data-src]').forEach((image) => {
      image.src = image.dataset.src;
      image.removeAttribute('data-src');
    });
  };

  const hideMenu = () => {
    targetMenu.classList.remove('visible');
    targetMenu.hidden = true;
    btn.setAttribute('aria-expanded', 'false');
  };

  const delayedHideMenu = () => {
    hideTimeout = setTimeout(() => {
      const isHoveringBtn = btn.matches(':hover');
      const isHoveringMenu = targetMenu.matches(':hover');
      const hasFocus = btn.matches(':focus-visible, :focus') || targetMenu.contains(document.activeElement);
      if (!isHoveringBtn && !isHoveringMenu && !hasFocus) {
        hideMenu();
      }
    }, 200); // Adjust delay if needed
  };

  // Show on hover
  btn.addEventListener('mouseenter', showMenu);
  targetMenu.addEventListener('mouseenter', showMenu);

  // Delay hide if mouse leaves both button and menu
  btn.addEventListener('mouseleave', delayedHideMenu);
  targetMenu.addEventListener('mouseleave', delayedHideMenu);

  // ACC01 (WCAG 2.4.11): the panel no longer opens just because the button takes focus. Tabbing across
  // the header used to leave every panel open on top of the page; now Enter or Space opens it and moves
  // focus to its first link, and the panel closes once focus leaves both the button and the panel.
  btn.addEventListener('blur', delayedHideMenu);
  btn.addEventListener('click', (event) => {
    event.preventDefault();
    if (targetMenu.classList.contains('visible')) {
      hideMenu();
    } else {
      showMenu();
      // detail is 0 for a click produced by the keyboard. Inner transitions keep the links
      // hidden for a few frames, so retry until focus lands (about a third of a second at most).
      const first = event.detail === 0 && targetMenu.querySelector('a[href], button:not([disabled])');
      const focusFirst = (tries) => {
        first.focus();
        if (document.activeElement !== first && tries > 0) window.requestAnimationFrame(() => focusFirst(tries - 1));
      };
      if (first) focusFirst(20);
    }
  });

  targetMenu.addEventListener('focusout', delayedHideMenu);

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && targetMenu.classList.contains('visible')) {
      hideMenu();
      btn.focus();
    }
  });
});



document.addEventListener('DOMContentLoaded', () => {
  const profileBtn = document.getElementById('profile-button');
  const dropdown = document.getElementById('profile-dropdown');

  if (!profileBtn || !dropdown) return;

  let hoverTimeout;

  const showDropdown = () => {
    clearTimeout(hoverTimeout);
    dropdown.classList.add('visible');
    profileBtn.setAttribute('aria-expanded', 'true');
  };

  const hideDropdown = () => {
    dropdown.classList.remove('visible');
    profileBtn.setAttribute('aria-expanded', 'false');
  };

  // Show dropdown on hover
  profileBtn.addEventListener('mouseenter', showDropdown);

  dropdown.addEventListener('mouseenter', showDropdown);

  // Hide dropdown when leaving both
  profileBtn.addEventListener('mouseleave', () => {
    hoverTimeout = setTimeout(() => {
      if (!dropdown.contains(document.activeElement)) {
        hideDropdown();
      }
    }, 200); // slight delay to allow moving between btn and dropdown
  });

  dropdown.addEventListener('mouseleave', () => {
    hoverTimeout = setTimeout(() => {
      if (document.activeElement !== profileBtn && !dropdown.contains(document.activeElement)) {
        hideDropdown();
      }
    }, 200);
  });

  profileBtn.addEventListener('focus', showDropdown);

  dropdown.addEventListener('focusout', () => {
    window.setTimeout(() => {
      if (document.activeElement !== profileBtn && !dropdown.contains(document.activeElement)) {
        hideDropdown();
      }
    }, 0);
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && dropdown.classList.contains('visible')) {
      hideDropdown();
      profileBtn.focus();
    }
  });
});

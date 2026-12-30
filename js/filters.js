document.addEventListener('DOMContentLoaded', () => {
  const minInput = document.getElementById('min_price');
  const maxInput = document.getElementById('max_price');
  const minOutput = document.getElementById('min_price_output');
  const maxOutput = document.getElementById('max_price_output');
  const priceWrapper = minInput?.closest('.bsc__filters-price-wrapper');

  if (!minInput || !maxInput || !minOutput || !maxOutput || !priceWrapper) {
    return;
  }

  const priceFormatter = new Intl.NumberFormat('es-CO', {
    maximumFractionDigits: 0,
  });

  const formatPrice = (value) => `$${priceFormatter.format(Number(value))}`;

  const syncOutputs = () => {
    const rangeMin = Number(minInput.min);
    const rangeMax = Number(minInput.max);
    const rangeSize = rangeMax - rangeMin || 1;
    const minPercent = ((Number(minInput.value) - rangeMin) / rangeSize) * 100;
    const maxPercent = ((Number(maxInput.value) - rangeMin) / rangeSize) * 100;
    const formattedMin = formatPrice(minInput.value);
    const formattedMax = maxInput.value === maxInput.max ? 'Sin límite' : formatPrice(maxInput.value);

    minOutput.value = formattedMin;
    maxOutput.value = formattedMax;
    minInput.setAttribute('aria-valuetext', formattedMin);
    maxInput.setAttribute('aria-valuetext', formattedMax);
    priceWrapper.style.setProperty('--bsc-range-min', `${minPercent}%`);
    priceWrapper.style.setProperty('--bsc-range-max', `${maxPercent}%`);
  };

  minInput.addEventListener('input', () => {
    if (parseInt(minInput.value) > parseInt(maxInput.value)) {
      maxInput.value = minInput.value;
    }

    syncOutputs();
  });

  maxInput.addEventListener('input', () => {
    if (parseInt(maxInput.value) < parseInt(minInput.value)) {
      minInput.value = maxInput.value;
    }

    syncOutputs();
  });

  syncOutputs();
});


document.addEventListener("DOMContentLoaded", () => {
  const filterGroups = document.querySelectorAll(".bsc__filters-group");

  filterGroups.forEach((group) => {
    const summary = group.querySelector("summary");

    summary?.addEventListener("click", (e) => {
      e.preventDefault(); // Prevents native toggle
      const isOpen = group.classList.contains("is-open");
      document.querySelectorAll(".bsc__filters-group").forEach(g => {
        g.classList.remove("is-open")
        g.open = false;
      });
      if (!isOpen) {
        group.open = true;
        group.classList.add("is-open");
      }
    });
  });
});






document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('bscFiltersForm');
  const activeFilters = document.querySelector('[data-bsc-active-filters]');

  if (!form || !activeFilters) {
    return;
  }

  const getInputLabel = (input) => {
    const label = input.closest('.bsc__filters-option');
    const text = label ? label.textContent.trim() : '';

    return text || input.value;
  };

  const getSelectedFilterInputs = () => Array.from(
    form.querySelectorAll('.bsc__filters-input[type="checkbox"]:checked, .bsc__filters-input[type="radio"]:checked')
  );

  const updateActiveFilters = () => {
    const selectedInputs = getSelectedFilterInputs();
    const fragment = document.createDocumentFragment();

    selectedInputs.forEach((input) => {
      const label = getInputLabel(input);
      const badge = document.createElement('button');
      const badgeLabel = document.createElement('span');
      const closeIcon = document.createElement('span');

      badge.type = 'button';
      badge.className = 'bsc__active-filter-badge';
      badge.dataset.filterName = input.name;
      badge.dataset.filterValue = input.value;
      badge.setAttribute('aria-label', `Quitar filtro ${label}`);

      badgeLabel.className = 'bsc__active-filter-badge-label';
      badgeLabel.textContent = label;

      closeIcon.className = 'bsc__active-filter-badge-close';
      closeIcon.setAttribute('aria-hidden', 'true');
      closeIcon.textContent = 'x';

      badge.append(badgeLabel, closeIcon);
      fragment.appendChild(badge);
    });

    activeFilters.replaceChildren(fragment);
    activeFilters.hidden = selectedInputs.length === 0;
  };

  form.addEventListener('change', (event) => {
    if (event.target.matches('.bsc__filters-input')) {
      updateActiveFilters();
    }
  });

  activeFilters.addEventListener('click', (event) => {
    const badge = event.target.closest('.bsc__active-filter-badge');

    if (!badge) {
      return;
    }

    const input = Array.from(form.querySelectorAll('.bsc__filters-input')).find((candidate) => (
      candidate.name === badge.dataset.filterName && candidate.value === badge.dataset.filterValue
    ));

    if (!input) {
      return;
    }

    input.checked = false;
    updateActiveFilters();
    input.dispatchEvent(new Event('change', { bubbles: true }));
  });

  updateActiveFilters();
});

document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('bscFiltersForm');
  const sidebar = form?.closest('.shop__sidebar');
  const toggle = sidebar?.querySelector('.bsc__filters-mobile-toggle');
  const closeButton = sidebar?.querySelector('.bsc__filters-mobile-close');
  const count = sidebar?.querySelector('.bsc__filters-mobile-count');

  if (!form || !sidebar || !toggle || !closeButton || !count) {
    return;
  }

  sidebar.classList.add('has-mobile-filter-toggle');

  const setOpen = (isOpen, returnFocus = false) => {
    sidebar.classList.toggle('is-filters-open', isOpen);
    toggle.setAttribute('aria-expanded', String(isOpen));

    if (returnFocus) {
      toggle.focus();
    }
  };

  const updateCount = () => {
    const selectedCount = form.querySelectorAll(
      '.bsc__filters-input[type="checkbox"]:checked, .bsc__filters-input[type="radio"]:checked'
    ).length;

    count.textContent = String(selectedCount);
    count.hidden = selectedCount === 0;
  };

  toggle.addEventListener('click', () => {
    setOpen(!sidebar.classList.contains('is-filters-open'));
  });

  closeButton.addEventListener('click', () => {
    setOpen(false, true);
  });

  form.addEventListener('change', updateCount);

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && sidebar.classList.contains('is-filters-open')) {
      setOpen(false, true);
    }
  });

  updateCount();
});


(() => {
  const PUBLIC_URL_EXCLUDED_NAMES = new Set([
    'group',
    'subgroup',
    'category',
    'action',
    'nonce',
    '_wpnonce',
    'paged',
  ]);

  const getPageOnePath = (pathname) => pathname.replace(/\/page\/\d+\/?$/, '/');

  // Choosing a brand or sorting should not silently apply a price ceiling.
  const isDefaultValue = (form, name, value) => (
    (name === 'min_price' && value === form.elements.min_price?.min)
    || (name === 'max_price' && value === form.elements.max_price?.max)
    || (name === 'orderby' && value === 'menu_order')
  );

  const buildCatalogPublicUrl = (form) => {
    const params = new URLSearchParams();

    for (const [name, value] of new FormData(form).entries()) {
      if (!name || PUBLIC_URL_EXCLUDED_NAMES.has(name) || value === '' || isDefaultValue(form, name, value)) {
        continue;
      }

      params.append(name, value);
    }

    const path = getPageOnePath(window.location.pathname);
    const query = params.toString();

    return `${path}${query ? `?${query}` : ''}${window.location.hash}`;
  };

  window.bscBuildCatalogPublicUrl = buildCatalogPublicUrl;

  jQuery(document).ready(function ($) {
    const $form = $('#bscFiltersForm');

    if (!$form.length || typeof bsc_ajax === 'undefined') {
      return;
    }

    let activeRequest = null;
    const showRetry = (url) => {
      const message = $('<div>', { class: 'bsc__products-empty', role: 'status' });
      $('<p>', { text: 'No pudimos cargar los productos.' }).appendTo(message);
      $('<a>', { href: url, text: 'Volver a cargar con estos filtros' }).appendTo(message);
      $('#bscProductsContainer').empty().append(message);
      $('#bscPaginationContainer').empty();
      document.dispatchEvent(new CustomEvent('bsc:catalog-updated'));
    };

    $form.on('change', 'input, select', function () {
      const report = window.bscBeginObservation?.();
      const sort = this.name === 'orderby';
      const filterType = this.name === 'subcat' ? 'category'
        : ['min_price', 'max_price'].includes(this.name) ? 'price' : 'attribute';
      const sortType = new Map([
        ['price', 'price'], ['price-desc', 'price_desc'], ['date', 'date'],
        ['popularity', 'popularity'], ['rating', 'rating'], ['menu_order', 'default']
      ]).get(this.value) || 'other';
      const form = $form[0];
      const publicUrl = buildCatalogPublicUrl(form);
      const ajaxData = $form.serializeArray().filter(({ name, value }) => !isDefaultValue(form, name, value));

      ajaxData.push(
        { name: 'action', value: 'bsc_filter_products' },
        { name: 'nonce', value: bsc_ajax.nonce }
      );

      window.history.replaceState(window.history.state, '', publicUrl);

      if (activeRequest) {
        activeRequest.abort();
      }

      activeRequest = $.ajax({
        type: 'GET',
        url: bsc_ajax.ajax_url,
        data: ajaxData,
        beforeSend: function () {
          $('#bscProductsContainer').attr('aria-busy', 'true').html(`
            <div class="bsc__loading" role="status">
              <div class="bsc__spinner"></div>
              <p class="bsc__loading-text">Cargando productos...</p>
            </div>
          `);
        },
        success: function (response) {
          const cards = response?.data?.['#bscProductsContainer'];
          if (!response?.success || typeof cards !== 'string' || !cards.trim()) {
            report?.('catalog_load_error', 'invalid');
            showRetry(publicUrl);
            return;
          }
          $('#bscProductsContainer').html(cards);
          if (sort) report?.('catalog_sort_change', sortType);
          else report?.('catalog_filter_apply', filterType);
          if (document.querySelector('#bscProductsContainer .bsc__products-empty')) {
            report?.('catalog_no_results', sort ? 'sort' : 'filter');
          }
          $('#bscPaginationContainer').html(response.data['#bscPaginationContainer'] || '');
          document.dispatchEvent(new CustomEvent('bsc:catalog-updated', { detail: response.data.catalog_list }));
        },
        error: function (_jqXHR, textStatus) {
          if (textStatus === 'abort') {
            return;
          }

          report?.('catalog_load_error', 'network');
          showRetry(publicUrl);
        },
        complete: function () {
          $('#bscProductsContainer').removeAttr('aria-busy');
          activeRequest = null;
        },
      });
    });
  });
})();

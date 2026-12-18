(function () {
  'use strict';

  var root = document.body;

  if (!root || !root.classList.contains('bsc-order-label-print')) {
    return;
  }

  var defaultWidth = parseFloat(root.dataset.defaultWidthMm || '100');
  var defaultHeight = parseFloat(root.dataset.defaultHeightMm || '153');
  var autoPrint = root.dataset.autoprint === '1';
  var widthInput = document.getElementById('bsc-label-width-mm');
  var heightInput = document.getElementById('bsc-label-height-mm');
  var sizeStyle = document.getElementById('bsc-label-dynamic-size');
  var pdfWidthInput = document.getElementById('bsc-label-pdf-width');
  var pdfHeightInput = document.getElementById('bsc-label-pdf-height');
  var pdfForm = document.getElementById('bsc-label-pdf-export-form');

  if (!widthInput || !heightInput || !sizeStyle || !pdfWidthInput || !pdfHeightInput || !pdfForm) {
    return;
  }

  function normalizeMm(value, fallbackValue) {
    var parsed = parseFloat(value);

    if (!isFinite(parsed) || parsed < 10) {
      return fallbackValue;
    }

    return Math.round(parsed * 100) / 100;
  }

  function applySize(widthMm, heightMm) {
    var width = normalizeMm(widthMm, defaultWidth);
    var height = normalizeMm(heightMm, defaultHeight);

    widthInput.value = width;
    heightInput.value = height;
    pdfWidthInput.value = width;
    pdfHeightInput.value = height;
    sizeStyle.textContent = [
      '@page { size: ' + width + 'mm ' + height + 'mm; margin: 0; }',
      'body {',
      '  --label-width: ' + width + 'mm;',
      '  --label-height: ' + height + 'mm;',
      '  --label-ratio: ' + width + ' / ' + height + ';',
      '}',
    ].join('\n');
  }

  function applyInputs() {
    applySize(widthInput.value, heightInput.value);
  }

  var api = {
    downloadPdf: function () {
      applyInputs();
      pdfForm.submit();
    },
    print: function () {
      applyInputs();
      window.print();
    },
    resetSize: function () {
      applySize(defaultWidth, defaultHeight);
    },
    closeWindow: function () {
      window.close();
    },
  };

  window.BSCLabelPrint = api;

  widthInput.addEventListener('change', applyInputs);
  heightInput.addEventListener('change', applyInputs);
  window.addEventListener('beforeprint', applyInputs);

  document.addEventListener('click', function (event) {
    var actionButton = event.target.closest('[data-bsc-label-action]');

    if (!actionButton) {
      return;
    }

    event.preventDefault();

    switch (actionButton.dataset.bscLabelAction) {
      case 'download-pdf':
        api.downloadPdf();
        break;
      case 'print':
        api.print();
        break;
      case 'reset-size':
        api.resetSize();
        break;
      case 'close-window':
        api.closeWindow();
        break;
      default:
        break;
    }
  });

  applySize(defaultWidth, defaultHeight);

  if (autoPrint) {
    window.addEventListener('load', function () {
      api.print();
    });
  }
})();

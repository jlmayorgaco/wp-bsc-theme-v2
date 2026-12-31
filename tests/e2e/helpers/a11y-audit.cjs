// ACC01: comprobaciones locales de accesibilidad sin dependencias externas (no hay axe-core en el repo).
// Revisa nombres accesibles, etiquetas de campos, zonas táctiles, contraste de texto sobre fondo liso,
// ids repetidos, reflujo horizontal y foco visible al recorrer con Tab. Solo mide lo que está visible.

function scan(opts) {
  const minTarget = opts.minTarget;
  const scope = opts.scope ? document.querySelector(opts.scope) : document.body;
  const vis = el => {
    const s = getComputedStyle(el), b = el.getBoundingClientRect();
    return s.visibility !== 'hidden' && s.display !== 'none' && b.width > 1 && b.height > 1 && !el.closest('[inert],[aria-hidden="true"]');
  };
  const desc = el => {
    let d = el.tagName.toLowerCase();
    if (el.id) d += '#' + el.id;
    const c = (el.getAttribute('class') || '').trim().split(/\s+/).filter(Boolean).slice(0, 2);
    if (c.length) d += '.' + c.join('.');
    else if (el.parentElement && el.parentElement.className) d = (String(el.parentElement.className).trim().split(/\s+/)[0] || '') + '>' + d;
    return d;
  };
  const textOf = el => (el.innerText || el.textContent || '').trim();
  const name = el => {
    const lb = el.getAttribute('aria-labelledby');
    if (lb) {
      const t = lb.split(/\s+/).map(id => (document.getElementById(id) || {}).textContent || '').join(' ').trim();
      if (t) return t;
    }
    const al = (el.getAttribute('aria-label') || '').trim();
    if (al) return al;
    if (/^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName)) {
      if (el.labels && [...el.labels].some(l => textOf(l))) return 'label';
      if (['submit', 'button', 'reset'].includes(el.type) && el.value) return el.value;
      if (el.type === 'image' && el.alt) return el.alt;
      return (el.getAttribute('title') || '').trim();
    }
    const t = textOf(el);
    if (t) return t;
    for (const i of el.querySelectorAll('img[alt],svg title,svg[aria-label]')) {
      const a = (i.getAttribute('alt') || i.getAttribute('aria-label') || i.textContent || '').trim();
      if (a) return a;
    }
    return (el.getAttribute('title') || '').trim();
  };
  const lum = c => {
    const m = String(c).match(/[\d.]+/g);
    if (!m) return null;
    const [r, g, b] = m.slice(0, 3).map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
    return { L: 0.2126 * r + 0.7152 * g + 0.0722 * b, a: m[3] === undefined ? 1 : +m[3] };
  };
  // Fondo liso efectivo; null si hay imagen, degradado o transparencia parcial (no se puede medir con fiabilidad).
  const bgOf = el => {
    for (let e = el; e; e = e.parentElement) {
      const s = getComputedStyle(e);
      if (s.backgroundImage !== 'none') return null;
      const l = lum(s.backgroundColor);
      if (l && l.a > 0.9) return l;
      if (l && l.a > 0.05) return null;
    }
    return lum('rgb(255,255,255)');
  };
  const out = { unnamed: [], unlabelled: [], targets: [], contrast: [], ids: [], overflow: 0 };
  const controls = [...scope.querySelectorAll('a[href],button,input:not([type=hidden]),select,textarea,summary,[role=button],[tabindex]:not([tabindex="-1"])')].filter(vis);
  for (const el of controls) {
    const field = /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName) && !['submit', 'button', 'reset', 'image'].includes(el.type);
    if (!name(el)) (field ? out.unlabelled : out.unnamed).push(desc(el));
    // Zonas táctiles: controles y enlaces con forma de botón. Excepciones WCAG 2.5.8: enlaces de texto
    // (títulos, listas, párrafos) y casillas nativas con etiqueta.
    if (!el.matches(opts.targets) || ['checkbox', 'radio'].includes(el.type)) continue;
    const inline = el.tagName === 'A' && getComputedStyle(el).display === 'inline' && el.closest('p,li,label,small,td');
    if (inline) continue;
    const b = el.getBoundingClientRect();
    if (Math.round(b.width) < minTarget || Math.round(b.height) < minTarget) out.targets.push(desc(el) + ' ' + Math.round(b.width) + '×' + Math.round(b.height));
  }
  const walker = document.createTreeWalker(scope, NodeFilter.SHOW_TEXT);
  const seen = new Set();
  for (let t; (t = walker.nextNode());) {
    const el = t.parentElement;
    if (!el || seen.has(el) || !t.textContent.trim()) continue;
    seen.add(el);
    if (!vis(el) || el.closest('script,style,noscript,.screen-reader-text,.sr-only,.visually-hidden,[disabled],:disabled')) continue;
    const s = getComputedStyle(el), fg = lum(s.color), bg = bgOf(el);
    if (!fg || !bg || fg.a < 0.9 || parseFloat(s.opacity) < 1) continue;
    const ratio = (Math.max(fg.L, bg.L) + 0.05) / (Math.min(fg.L, bg.L) + 0.05);
    const size = parseFloat(s.fontSize), bold = parseInt(s.fontWeight, 10) >= 700;
    const need = size >= 24 || (bold && size >= 18.66) ? 3 : 4.5;
    if (ratio + 0.005 < need) out.contrast.push(desc(el) + ' ' + ratio.toFixed(2) + ':1 «' + t.textContent.trim().slice(0, 24) + '»');
  }
  const ids = {};
  for (const e of document.querySelectorAll('[id]')) ids[e.id] = (ids[e.id] || 0) + 1;
  out.ids = Object.entries(ids).filter(([, n]) => n > 1).map(([k, n]) => k + '×' + n);
  out.overflow = document.documentElement.scrollWidth - window.innerWidth;
  return out;
}

async function audit(page, opts = {}) {
  const targets = opts.targets || 'button,input,select,textarea,summary,[role=button],a[class*="button"],a[class*="btn"]';
  return page.evaluate(scan, { minTarget: opts.minTarget || 24, scope: opts.scope || null, targets });
}

// Recorre `max` paradas de Tab: cada parada visible debe mostrar contorno o sombra y ninguna puede
// caer en contenido oculto (aria-hidden, inert o fuera de pantalla).
async function tabStops(page, max) {
  const noRing = new Set(), hidden = new Set();
  for (let i = 0; i < max; i++) {
    await page.keyboard.press('Tab');
    const s = await page.evaluate(() => {
      const el = document.activeElement;
      if (!el || el === document.body) return null;
      const d = el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + ((el.getAttribute('class') || '').trim() ? '.' + el.getAttribute('class').trim().split(/\s+/).slice(0, 2).join('.') : '');
      const cs = getComputedStyle(el), b = el.getBoundingClientRect();
      const ring = (cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) >= 1) || cs.boxShadow !== 'none';
      // checkVisibility también mira la opacidad y la visibilidad de los ancestros (un panel transparente).
      const painted = typeof el.checkVisibility !== 'function' || el.checkVisibility({ opacityProperty: true, visibilityProperty: true });
      const shown = painted && b.width > 1 && b.height > 1 && b.bottom > 0 && b.right > 0 && b.left < window.innerWidth;
      return { d, ring, shown, inert: !!el.closest('[aria-hidden="true"],[inert]') };
    });
    if (!s) continue;
    if (s.shown && !s.ring) noRing.add(s.d);
    if (!s.shown || s.inert) hidden.add(s.d);
  }
  return { noRing: [...noRing], hidden: [...hidden] };
}

module.exports = { audit, tabStops };

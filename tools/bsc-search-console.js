'use strict';

// Shared by the private CLI and the self-contained offline report. Only dates,
// controlled labels, row numbers and aggregate metrics may leave this module.
const BSCSearchConsole = (() => {
  const day = 86400000;
  const dimensions = new Map([
    ['fecha', 'dias'], ['fechas', 'dias'], ['date', 'dias'], ['dates', 'dias'],
    ['consulta', 'consultas'], ['consultas', 'consultas'], ['consultas principales', 'consultas'], ['consultas mas frecuentes', 'consultas'],
    ['query', 'consultas'], ['queries', 'consultas'], ['top queries', 'consultas'],
    ['pagina', 'paginas'], ['paginas', 'paginas'], ['paginas principales', 'paginas'], ['paginas mas populares', 'paginas'],
    ['page', 'paginas'], ['pages', 'paginas'], ['top pages', 'paginas'],
    ['dispositivo', 'dispositivos'], ['dispositivos', 'dispositivos'],
    ['device', 'dispositivos'], ['devices', 'dispositivos'],
  ]);
  const labels = { dias: 'Fechas', consultas: 'Consultas', paginas: 'Páginas', dispositivos: 'Dispositivos' };
  const limits = { files: 16, bytes: 16 * 1024 * 1024 };
  const normalize = s => s.trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ');
  const round = n => Math.round(n * 100) / 100;
  const iso = ms => new Date(ms).toISOString().slice(0, 10);
  class InputError extends Error {}
  function check(condition, message) {
    if (!condition) throw new InputError(message);
  }

  function pacificToday(now = new Date()) {
    const parts = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'America/Los_Angeles', year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(now);
    const part = key => parts.find(p => p.type === key).value;
    return [part('year'), part('month'), part('day')].join('-');
  }

  function dateNumber(s) {
    const time = Date.parse(s + 'T00:00:00Z');
    check(/^\d{4}-\d{2}-\d{2}$/.test(s) && Number.isFinite(time) && iso(time) === s,
      'Revisa las fechas. Usa días válidos en formato AAAA-MM-DD.');
    return time;
  }

  function windows(end, today = pacificToday()) {
    const final = dateNumber(end);
    check(final < dateNumber(today), 'Elige el último día completo en hora del Pacífico, sin datos preliminares.');
    const span = last => ({ inicio: iso(last - 27 * day), fin: iso(last) });
    return { anterior: span(final - 28 * day), actual: span(final), proximoCorte: iso(final + 28 * day) };
  }

  // Google exports may contain quoted commas, newlines and escaped double quotes.
  function csv(input) {
    const text = input.replace(/^\ufeff/, '').replace(/\r\n?/g, '\n');
    check(!/[\u0000\ufffd]/.test(text), 'Vuelve a exportar los CSV en UTF-8.');
    const separator = text.split('\n', 1)[0].match(/[,;\t]/)?.[0];
    check(separator, 'Selecciona los CSV descomprimidos, sin modificar.');
    const rows = [];
    let row = [], cell = '', inside = false, closed = false;
    for (let i = 0; i <= text.length; i++) {
      const char = i === text.length ? '\n' : text[i];
      if (inside) {
        if (char !== '"') cell += char;
        else if (text[i + 1] === '"') { cell += '"'; i++; }
        else { inside = false; closed = true; }
      } else if (char === separator || char === '\n') {
        row.push(cell.trim());
        cell = '';
        closed = false;
        check(row.length <= 32, 'Demasiadas columnas en el CSV. Exporta cada periodo por separado.');
        if (char === '\n') {
          if (row.some(Boolean)) rows.push(row);
          row = [];
          check(rows.length <= 10001, 'Hay demasiadas filas. Usa el informe de rendimiento diario.');
        }
      } else if (char === '"' && !cell && !closed) inside = true;
      else {
        check(!closed && char !== '"', 'El CSV tiene comillas o separadores incorrectos.');
        cell += char;
      }
      check(cell.length <= 16384, 'Hay una celda demasiado larga en el CSV.');
    }
    check(!inside && rows.length, 'El CSV está vacío o incompleto.');
    return rows;
  }

  function number(s, integer) {
    if (integer) {
      if (/^\d{1,3}([., \u00a0\u202f])\d{3}(?:\1\d{3})*$/.test(s)) s = s.replace(/\D/g, '');
      check(/^\d+$/.test(s) && Number.isSafeInteger(Number(s)), 'Revisa las columnas de clics e impresiones.');
      return Number(s);
    }
    if (/^(?:|[-–—]+|n\/a|~)$/i.test(s)) return null;
    check(/^\d+(?:[.,]\d+)?$/.test(s), 'Revisa el formato de la posición media.');
    const value = Number(s.replace(',', '.'));
    check(Number.isFinite(value) && value <= 1e7, 'Posición media fuera de rango.');
    return value || null;
  }

  function queryGroup(value) {
    const words = normalize(value).replace(/[^a-z0-9]+/g, ' ');
    if (/\bbubbles?\s*skin\s*care(?:colombia|co)?\b|\bbubbles\s*(?:colombia|kbeauty)\b/.test(words)) return 'Marca BSC';
    if (/\b(?:bsc|bubbles?)\b/.test(words)) return 'Marca ambigua';
    return 'Sin mención de BSC';
  }

  function deviceGroup(value) {
    const s = normalize(value);
    if (/^(desktop|ordenador(?:es)?|escritorio|computadoras?|computadores?|pc)$/.test(s)) return 'Escritorio';
    if (/^(mobile|movil(?:es)?|dispositivo(?:s)? movil(?:es)?|celular(?:es)?|telefono(?:s)? movil(?:es)?|smartphones?)$/.test(s)) return 'Móvil';
    if (/^tablet(?:a)?s?$/.test(s)) return 'Tableta';
    throw new InputError('No se reconoce el dispositivo. Exporta en español o inglés.');
  }

  function pageGroup(s) {
    let url;
    try { url = new URL(s); } catch { throw new InputError('La tabla de páginas contiene una URL inválida.'); }
    check(['http:', 'https:'].includes(url.protocol) && !url.port && !url.username && !url.password &&
      /^(?:[a-z0-9-]+\.)*bubblesskincare\.com$/.test(url.hostname), 'Comprueba que todas las páginas pertenezcan al dominio de BSC.');
    if (url.protocol !== 'https:' || url.hostname !== 'bubblesskincare.com') return 'Otro host o protocolo';
    if (url.search || url.hash) return 'Con parámetros o fragmentos';
    if (url.pathname === '/') return 'Portada';
    if (/\/page\/[1-9]\d*\/?$/.test(url.pathname)) return 'Paginación';
    if (/^\/product\/[^/]+\/?$/.test(url.pathname)) return 'Producto';
    if (/^\/product-category\//.test(url.pathname)) return 'Categoría';
    if (/^\/shop\/?$/.test(url.pathname)) return 'Tienda';
    return 'Otras rutas';
  }

  function filters(rows) {
    return rows.map(row => {
      check(row.length === 2, 'Revisa la tabla de filtros.');
      const [name, value] = row.map(normalize);
      if (/^(fecha|fechas|date|dates|periodo|intervalo de fechas|date range)$/.test(name)) return '';
      if (/^(tipo de busqueda|search type)$/.test(name)) {
        if (value === 'web') return 'web';
        // Keep text-only results distinct from an unspecified Web export.
        check(value === 'web (basada en texto)', 'Selecciona el tipo de búsqueda Web en los dos informes.');
        return 'web-text';
      }
      return JSON.stringify([name, value]);
    }).filter(Boolean).sort();
  }

  function parseFiles(files) {
    check(files.length && files.length <= limits.files, 'Selecciona los CSV de una sola exportación por periodo.');
    const tables = {};
    for (const input of files) {
      const [header, ...body] = csv(input);
      const headings = header.map(normalize);
      const first = headings[0];
      if (['filtro', 'filtrar', 'filter', 'filtros', 'filters'].includes(first)) {
        check(!tables.filtros, 'Hay dos tablas de filtros en el mismo periodo.');
        tables.filtros = filters(body);
        continue;
      }
      if (/^(paises|pais|principales paises|top countries|countries|country|search appearance|apariencia.*|aspecto.*|aparicion.*|search type|tipo de busqueda)$/.test(first)) continue;
      const dimension = dimensions.get(first);
      check(dimension, 'No se reconoce una tabla. Selecciona Fechas, Consultas, Páginas y Dispositivos en español o inglés.');
      check(!tables[dimension], 'Hay dos tablas de ' + labels[dimension] + ' en el mismo periodo.');
      const clicks = headings.findIndex(s => /^(clics|clicks)$/.test(s));
      const views = headings.findIndex(s => /^(impresiones|impressions)$/.test(s));
      const rank = headings.findIndex(s => /^(posicion|posicion media|posicion promedio|average position|position)$/.test(s));
      check(clicks > 0 && views > 0 && new Set(headings).size === headings.length && headings.length <= 5,
        'Usa dos exportaciones diarias sin comparación, con clics e impresiones.');
      const seen = new Set();
      tables[dimension] = body.map((row, i) => {
        check(row.length === header.length && row[0], 'Falta un valor en ' + labels[dimension] + ', registro ' + (i + 2) + '.');
        let key = row[0], group = '';
        if (dimension === 'dias') {
          if (first.startsWith('fecha')) key = key.replace(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/, (_, d, m, y) => y + '-' + m.padStart(2, '0') + '-' + d.padStart(2, '0'));
          dateNumber(key);
        } else if (dimension === 'consultas') group = queryGroup(key);
        else if (dimension === 'paginas') group = pageGroup(key);
        else group = key = deviceGroup(key);
        check(!seen.has(key), 'Hay registros duplicados en ' + labels[dimension] + '. Revisa el periodo.');
        seen.add(key);
        const clics = number(row[clicks], true), impresiones = number(row[views], true);
        check(impresiones > 0 || clics === 0, 'Hay clics sin impresiones. Revisa los datos exportados.');
        return { key, group, line: i + 2, clics, impresiones, posicion: rank < 0 ? null : number(row[rank], false) };
      });
    }
    check(tables.dias?.length, 'Incluye la tabla de fechas del gráfico, con agrupación diaria.');
    return tables;
  }

  function totals(rows) {
    if (!rows?.length) return null;
    let clics = 0, impresiones = 0, weighted = 0, missing = false;
    for (const row of rows) {
      clics += row.clics;
      impresiones += row.impresiones;
      weighted += row.posicion * row.impresiones;
      if (row.impresiones && row.posicion == null) missing = true;
    }
    check(Number.isSafeInteger(clics) && Number.isSafeInteger(impresiones), 'Hay valores demasiado grandes.');
    return {
      clics, impresiones, ctr: impresiones ? round(100 * clics / impresiones) : null,
      posicion: !impresiones || missing ? null : round(weighted / impresiones),
    };
  }

  function groupRows(rows) {
    const groups = new Map();
    for (const row of rows || []) {
      if (!groups.has(row.group)) groups.set(row.group, []);
      groups.get(row.group).push(row);
    }
    return Object.fromEntries(Array.from(groups, ([name, items]) => [name, totals(items)]));
  }

  function period(tables, range) {
    const dates = new Set(tables.dias.map(row => row.key));
    check(tables.dias.every(row => row.key >= range.inicio && row.key <= range.fin),
      'Hay fechas fuera del intervalo. Revisa el último día, el orden y las fechas de las dos exportaciones.');
    const faltantes = Array.from({ length: 28 }, (_, i) => iso(dateNumber(range.inicio) + i * day)).filter(d => !dates.has(d));
    const avisos = [];
    if (faltantes.length) avisos.push('Faltan ' + faltantes.length + ' días. Se suspende la comparación.');
    const total = faltantes.length ? null : totals(tables.dias);
    if (total && total.impresiones && total.posicion == null) avisos.push('Falta posición en uno o más días con impresiones.');
    const ordered = [...tables.dias].sort((a, b) => a.key.localeCompare(b.key));
    const semanas = total ? [0, 7, 14, 21].map(i => ({
      inicio: ordered[i].key, fin: ordered[i + 6].key, total: totals(ordered.slice(i, i + 7)),
    })) : [];
    const result = { ...range, dias: dates.size, faltantes, total, semanas, avisos };
    if (!tables.filtros?.length) avisos.push('Confirma la propiedad y los filtros. No hay filtros verificables en los CSV.');
    for (const d of ['consultas', 'paginas', 'dispositivos']) {
      const rows = tables[d];
      if (!rows?.length) avisos.push('Sin filas de ' + labels[d] + '.');
      if (rows?.length >= 1000) avisos.push(labels[d] + ' llega a 1.000 filas. Puede haber más resultados.');
      result[d] = groupRows(rows);
    }
    const queries = totals(tables.consultas);
    const devices = totals(tables.dispositivos);
    if (total && devices && (total.clics !== devices.clics || total.impresiones !== devices.impresiones)) {
      avisos.push('El desglose de dispositivos difiere del gráfico. Revisa filtros y cobertura.');
    }
    const share = metric => total?.[metric] && queries ? round(100 * queries[metric] / total[metric]) : null;
    result.coberturaConsultas = { clics: share('clics'), impresiones: share('impresiones') };
    if (total && queries && (queries.clics > total.clics || queries.impresiones > total.impresiones)) {
      avisos.push('La tabla de consultas supera al gráfico. Revisa las exportaciones antes de interpretar segmentos.');
      result.coberturaConsultas = { clics: null, impresiones: null };
    }
    return result;
  }

  // Absent rows are not evidence of zero traffic. Match identical URLs only.
  function opportunities(before, after) {
    const old = new Map((before || []).map(r => [r.key, r]));
    const matches = [];
    for (const row of after || []) {
      const prior = old.get(row.key);
      if (!prior || prior.clics <= row.clics) continue;
      matches.push({
        tipo: row.group, registroAnterior: prior.line, registroActual: row.line,
        cambioClics: row.clics - prior.clics, anterior: totals([prior]), actual: totals([row]),
      });
    }
    return matches.sort((a, b) => a.cambioClics - b.cambioClics || a.registroActual - b.registroActual).slice(0, 10);
  }

  function compare(previous, current, end, today) {
    const ranges = windows(end, today);
    const a = parseFiles(previous), b = parseFiles(current);
    if (a.filtros && b.filtros) {
      check(JSON.stringify(a.filtros) === JSON.stringify(b.filtros), 'Los filtros difieren. Repite las dos exportaciones con la misma configuración.');
    }
    const anterior = period(a, ranges.anterior);
    const actual = period(b, ranges.actual);
    const complete = anterior.total && actual.total;
    const delta = (k) => anterior.total[k] == null || actual.total[k] == null ? null : round(actual.total[k] - anterior.total[k]);
    return {
      anterior, actual, proximoCorte: ranges.proximoCorte,
      cambio: complete ? { clics: delta('clics'), impresiones: delta('impresiones'), ctrPuntos: delta('ctr'), posicion: delta('posicion') } : null,
      paginasConCaida: complete ? opportunities(a.paginas, b.paginas) : [],
    };
  }

  return { compare, windows, pacificToday, limits, InputError };
})();

if (typeof module !== 'undefined' && module.exports) module.exports = BSCSearchConsole;

#!/usr/bin/env node
'use strict';

/**
 * CONTR01 · Contraste de las rutas REST reales de BSC Chat con sus contratos.
 *
 * Solo lectura y determinista: lee archivos (PHP como texto, YAML y JSON), no ejecuta PHP, no abre la red ni la
 * base de datos y no escribe nada. La salida está ordenada y no lleva fechas ni rutas absolutas.
 *
 * Qué compara (fuente real -> contrato):
 *   - Rutas montadas: `Routes::OPERATIONS` (35 operaciones base), `routes/*.php` (descriptores) y los
 *     webhooks de `WebhookController`.
 *   - Contratos: `docs/chat-bsc/openapi.yaml`, `docs/chat-bsc/contratos/*.yaml` y los dos mapas de la raíz
 *     (`extensiones.openapi.yaml`, `reportes.openapi.yaml`).
 *   - Inventario declarado: `docs/chat-bsc/contratos/registro.json`.
 *   - Referencia humana: `docs/chat-bsc/API.md`.
 * Por operación: método, ruta, capacidad, estado de éxito, marcadores de ruta, parámetros de consulta, cuerpo,
 * encabezado Idempotency-Key y códigos de error (401/403, 400, 404, 409, 422 window_closed, 404 uniforme de la
 * bolsa de SEC01, 429 de rutas públicas). También rutas huérfanas, contratos huérfanos, operaciones duplicadas
 * y rutas que se solapan.
 *
 * Uso:
 *   node tools/check-chat-contracts.cjs                 informe y código de salida 1 si hay divergencias
 *   node tools/check-chat-contracts.cjs --json          lo mismo en JSON
 *   node tools/check-chat-contracts.cjs --print-registry imprime el registro.json que corresponde al estado actual
 *                                                       (no escribe: redirigir a mano y revisar el diff)
 */

const fs = require('fs');
const path = require('path');

// BSC_CONTRACTS_ROOT solo sirve para las pruebas con una copia mutada; por defecto es el repositorio.
const ROOT = process.env.BSC_CONTRACTS_ROOT ? path.resolve(process.env.BSC_CONTRACTS_ROOT) : path.resolve(__dirname, '..');
const PLUGIN = path.join(ROOT, 'plugins', 'bsc-chat');
const DOCS = path.join(ROOT, 'docs', 'chat-bsc');
const CONTRACTS = path.join(DOCS, 'contratos');

function rel(file) {
  return path.relative(ROOT, file).split(path.sep).join('/');
}

function read(file) {
  return fs.readFileSync(file, 'utf8');
}

function yamlLib() {
  try {
    return require('js-yaml');
  } catch (error) {
    console.error('Falta js-yaml (npm install).');
    process.exit(2);
  }
}

/* ------------------------------------------------------------------ PHP estático */

const PHP_STOP = new Set([';', ',', ')', ']']);

/** Convierte código PHP en fichas, sin ejecutarlo. Comentarios y espacio se descartan. */
function tokenize(source) {
  const tokens = [];
  let i = 0;
  const n = source.length;
  while (i < n) {
    const c = source[i];
    if (/\s/.test(c)) {
      i++;
    } else if (source.startsWith('<?php', i)) {
      i += 5;
    } else if (c === '#' && source[i + 1] === '[') {
      // Atributo PHP: se salta hasta el cierre de corchete.
      let depth = 0;
      while (i < n) {
        if (source[i] === '[') depth++;
        if (source[i] === ']' && --depth === 0) { i++; break; }
        i++;
      }
    } else if (c === '#' || source.startsWith('//', i)) {
      while (i < n && source[i] !== '\n') i++;
    } else if (source.startsWith('/*', i)) {
      const end = source.indexOf('*/', i + 2);
      i = end < 0 ? n : end + 2;
    } else if (c === "'") {
      let out = '';
      i++;
      while (i < n && source[i] !== "'") {
        if (source[i] === '\\' && (source[i + 1] === "'" || source[i + 1] === '\\')) { out += source[i + 1]; i += 2; } else out += source[i++];
      }
      i++;
      tokens.push({ t: 'str', v: out });
    } else if (c === '"') {
      let out = '';
      let dynamic = false;
      i++;
      while (i < n && source[i] !== '"') {
        if (source[i] === '\\') { out += source[i + 1]; i += 2; continue; }
        if (source[i] === '$' || source[i] === '{') dynamic = true;
        out += source[i++];
      }
      i++;
      tokens.push({ t: dynamic ? 'dyn' : 'str', v: out });
    } else if (/[0-9]/.test(c)) {
      let j = i;
      while (j < n && /[0-9._xA-Fa-f]/.test(source[j])) j++;
      tokens.push({ t: 'num', v: Number(source.slice(i, j).replace(/_/g, '')) });
      i = j;
    } else if (c === '$') {
      let j = i + 1;
      while (j < n && /[A-Za-z0-9_]/.test(source[j])) j++;
      tokens.push({ t: 'var', v: source.slice(i + 1, j) });
      i = j;
    } else if (/[A-Za-z_\\]/.test(c)) {
      let j = i;
      while (j < n && /[A-Za-z0-9_\\]/.test(source[j])) j++;
      tokens.push({ t: 'id', v: source.slice(i, j) });
      i = j;
    } else if (source.startsWith('=>', i) || source.startsWith('::', i) || source.startsWith('||', i)) {
      tokens.push({ t: 'op', v: source.slice(i, i + 2) });
      i += 2;
    } else {
      tokens.push({ t: 'op', v: c });
      i++;
    }
  }
  return tokens;
}

/** Evalúa un literal PHP (array(), [], cadenas, números, booleanos, null y variables ya asignadas). */
class PhpReader {
  constructor(tokens, vars = {}) {
    this.tokens = tokens;
    this.pos = 0;
    this.vars = vars;
  }

  peek() { return this.tokens[this.pos]; }

  next() { return this.tokens[this.pos++]; }

  expect(value) {
    const token = this.next();
    if (!token || token.v !== value) throw new Error(`se esperaba «${value}»`);
  }

  /** Primario y unión de arreglos (`$a + array(...)`): gana la clave del lado izquierdo, como en PHP. */
  value() {
    let left = this.primary();
    while (this.peek() && this.peek().t === 'op' && this.peek().v === '+') {
      this.next();
      const right = this.primary();
      if (left === null || typeof left !== 'object' || right === null || typeof right !== 'object') throw new Error('«+» solo entre arreglos');
      left = Array.isArray(left) && Array.isArray(right) ? left.concat(right) : { ...right, ...left };
    }
    return left;
  }

  primary() {
    const token = this.next();
    if (!token) throw new Error('fin inesperado');
    if (token.t === 'str') return token.v;
    if (token.t === 'num') return token.v;
    if (token.t === 'op' && token.v === '-' && this.peek() && this.peek().t === 'num') return -this.next().v;
    if (token.t === 'dyn') throw new Error('cadena con interpolación');
    if (token.t === 'var') {
      if (!(token.v in this.vars)) throw new Error(`variable $${token.v} sin asignar`);
      return this.vars[token.v];
    }
    if (token.t === 'id') {
      const lower = token.v.toLowerCase();
      if (lower === 'true') return true;
      if (lower === 'false') return false;
      if (lower === 'null') return null;
      if (lower === 'array' && this.peek() && this.peek().v === '(') { this.next(); return this.list(')'); }
    }
    if (token.t === 'op' && token.v === '[') return this.list(']');
    throw new Error(`expresión no estática «${token.v}»`);
  }

  list(close) {
    const items = [];
    let isMap = false;
    while (this.peek() && this.peek().v !== close) {
      let first = this.value();
      if (this.peek() && this.peek().v === '=>') {
        this.next();
        isMap = true;
        items.push([first, this.value()]);
      } else {
        items.push([null, first]);
      }
      if (this.peek() && this.peek().v === ',') this.next();
    }
    this.expect(close);
    if (!isMap) return items.map((item) => item[1]);
    const out = {};
    let auto = 0;
    for (const [key, val] of items) out[key === null ? auto++ : key] = val;
    return out;
  }
}

/** Devuelve el valor del `return` de un archivo de descriptores, resolviendo `$var = literal;`. */
function readDescriptorFile(file) {
  const tokens = tokenize(read(file));
  const vars = {};
  for (let i = 0; i < tokens.length; i++) {
    const t = tokens[i];
    if (t.t === 'var' && tokens[i + 1] && tokens[i + 1].v === '=' && tokens[i + 2]) {
      const reader = new PhpReader(tokens.slice(i + 2), vars);
      vars[t.v] = reader.value();
      i += 2 + reader.pos - 1;
    } else if (t.t === 'id' && t.v === 'return') {
      return new PhpReader(tokens.slice(i + 1), vars).value();
    }
  }
  throw new Error('sin return');
}

/** Valor de una constante de clase (`const NAME = literal;`) de un archivo PHP. */
function readClassConst(file, name) {
  const tokens = tokenize(read(file));
  for (let i = 0; i < tokens.length - 3; i++) {
    if (tokens[i].v === 'const' && tokens[i + 1].v === name && tokens[i + 2].v === '=') {
      return new PhpReader(tokens.slice(i + 3)).value();
    }
  }
  throw new Error(`constante ${name} no encontrada en ${rel(file)}`);
}

/* ------------------------------------------------------------------ fuentes reales */

const OPERATION_KEYS = ['method', 'path', 'capability', 'schema', 'status'];

function loadMounted(divergences) {
  const mounted = {};
  const routesFile = path.join(PLUGIN, 'src', 'Http', 'Routes.php');
  const operations = readClassConst(routesFile, 'OPERATIONS');
  const bag = readClassConst(routesFile, 'CART_OPERATIONS');
  const known = readClassConst(path.join(PLUGIN, 'src', 'Admin', 'Capabilities.php'), 'ALL');
  const routesSource = read(routesFile);

  // Parámetros de consulta de la base: el `match` de Routes::valid_query.
  const queryKeys = {};
  const match = /\$fields = null !== \$declared \? \$declared : match \( \$operation \) \{([\s\S]*?)\};/.exec(routesSource);
  if (match) {
    for (const row of match[1].split('\n')) {
      const m = /^\s*((?:'[A-Za-z_]+'(?:,\s*)?)+)\s*=>\s*array\(([^)]*)\)/.exec(row);
      if (!m) continue;
      const keys = [...m[2].matchAll(/'([a-z_]+)'/g)].map((x) => x[1]);
      for (const op of m[1].matchAll(/'([A-Za-z_]+)'/g)) queryKeys[op[1]] = keys;
    }
  }

  for (const [id, tuple] of Object.entries(operations)) {
    const [method, route, capability, schema, status] = tuple;
    mounted[id] = { id, method, path: route, capability, schema, status, access: 'private', source: 'Routes.php', query: queryKeys[id] || [], builtin: true };
  }

  const queryRules = readClassConst(path.join(PLUGIN, 'src', 'Http', 'RouteDescriptors.php'), 'BUILTIN_MARKERS');
  const files = fs.readdirSync(path.join(PLUGIN, 'routes')).filter((f) => f.endsWith('.php')).sort();
  for (const name of files) {
    let list;
    try {
      list = readDescriptorFile(path.join(PLUGIN, 'routes', name));
    } catch (error) {
      divergences.push({ code: 'ESTATICO', where: `routes/${name}`, text: `no se pudo leer el descriptor sin ejecutarlo: ${error.message}` });
      continue;
    }
    for (const d of list) {
      const access = d.access || 'private';
      const queryList = d.query || [];
      const keys = [];
      for (const [k, v] of Object.entries(queryList)) keys.push(typeof k === 'string' && Number.isNaN(Number(k)) ? k : v);
      if (mounted[d.operation]) {
        divergences.push({ code: 'DUPLICADA', where: d.operation, text: `la operación se declara en ${mounted[d.operation].source} y en routes/${name}` });
        continue;
      }
      mounted[d.operation] = {
        id: d.operation, method: d.method, path: d.path, capability: access === 'public' ? null : d.capability,
        schema: d.schema || '', status: d.status, access, source: `routes/${name}`, body: d.body || null, handler: (d.handler && d.handler.class) || null,
        query: keys, queryTyped: queryList, markers: d.markers || {}, builtin: false,
      };
      if (access !== 'public' && !known.includes(d.capability)) {
        divergences.push({ code: 'PERMISO', where: d.operation, text: `capacidad «${d.capability}» fuera de Capabilities::ALL` });
      }
    }
  }
  void queryRules;

  // Webhooks: se registran en WebhookController, no en Routes.
  const hook = read(path.join(PLUGIN, 'src', 'Http', 'WebhookController.php'));
  const channels = /foreach \( array\(([^)]*)\) as \$channel \)/.exec(hook);
  const methods = [...hook.matchAll(/'methods'\s*=>\s*'([A-Z]+)'/g)].map((m) => m[1]);
  const base = /'\/webhooks\/'\s*\.\s*\$channel/.test(hook);
  const webhooks = [];
  if (channels && base) {
    for (const channel of [...channels[1].matchAll(/'([a-z]+)'/g)].map((m) => m[1])) {
      for (const method of methods) webhooks.push({ channel, method });
    }
  }
  return { mounted, bag, known, webhooks };
}

/* ------------------------------------------------------------------ contratos */

const HTTP_METHODS = ['get', 'put', 'post', 'delete', 'patch'];

function resolveRef(doc, node) {
  let guard = 0;
  while (node && typeof node === 'object' && typeof node.$ref === 'string' && guard++ < 20) {
    const parts = node.$ref.replace(/^#\//, '').split('/');
    let target = doc;
    for (const part of parts) target = target ? target[part.replace(/~1/g, '/').replace(/~0/g, '~')] : undefined;
    if (target === undefined) return { __missing: node.$ref };
    node = target;
  }
  return node;
}

/** Esquema con `$ref` y `allOf` aplanados: propiedades, obligatorios y cierre de campos extra. */
function flatten(doc, node, depth = 0) {
  const base = resolveRef(doc, node) || {};
  if (!base || base.__missing || !Array.isArray(base.allOf) || depth > 8) return base;
  const merged = { ...base, properties: { ...(base.properties || {}) }, required: [...(base.required || [])] };
  delete merged.allOf;
  for (const part of base.allOf) {
    const piece = flatten(doc, part, depth + 1);
    Object.assign(merged.properties, piece.properties || {});
    merged.required.push(...(piece.required || []));
    if (piece.additionalProperties === false) merged.additionalProperties = false;
  }
  return merged;
}

function refName(node) {
  return node && typeof node.$ref === 'string' ? node.$ref.split('/').pop() : null;
}

function parseContract(file, yaml) {
  const out = { file: rel(file), ok: true, ops: {}, paths: 0, schemas: 0, pathCount: 0, error: null, doc: null };
  let doc;
  try {
    doc = yaml.load(read(file));
  } catch (error) {
    out.ok = false;
    out.error = `YAML inválido (línea ${(error.mark && error.mark.line + 1) || '?'}): ${error.reason || error.message}`;
    return out;
  }
  out.doc = doc;
  out.brokenRefs = [];
  const walk = (node) => {
    if (Array.isArray(node)) { node.forEach(walk); return; }
    if (!node || typeof node !== 'object') return;
    if (typeof node.$ref === 'string') {
      const target = resolveRef(doc, { $ref: node.$ref });
      if (!target || target.__missing) out.brokenRefs.push(node.$ref);
    }
    Object.values(node).forEach(walk);
  };
  walk(doc);
  out.schemas = Object.keys((doc.components && doc.components.schemas) || {}).length;
  const paths = doc.paths || {};
  out.pathCount = Object.keys(paths).length;
  for (const [route, item] of Object.entries(paths)) {
    for (const method of HTTP_METHODS) {
      const op = item[method];
      if (!op || typeof op !== 'object') continue;
      const params = [...(item.parameters || []), ...(op.parameters || [])].map((p) => resolveRef(doc, p));
      const responses = {};
      for (const [code, value] of Object.entries(op.responses || {})) {
        const resolved = resolveRef(doc, value) || {};
        responses[code] = { ref: refName(value), description: resolved.description || '', schema: refName((((resolved.content || {})['application/json'] || {}).schema)) };
      }
      const body = op.requestBody ? resolveRef(doc, op.requestBody) : null;
      const bodySchema = body && body.content && body.content['application/json'] ? body.content['application/json'].schema : null;
      const entry = {
        id: op.operationId, file: rel(file), method: method.toUpperCase(), path: route, capability: op['x-wp-capability'] || null,
        params, responses, bodyRef: refName(bodySchema), body: bodySchema ? flatten(doc, bodySchema) : null, doc,
        security: Array.isArray(op.security) ? op.security : null,
        descriptor: op['x-descriptor'] || null,
        prose: `${op.summary || ''} ${op.description || ''} ${(doc.info && doc.info.description) || ''}`,

      };
      if (!op.operationId) continue;
      if (out.ops[op.operationId]) out.dup = (out.dup || []).concat(op.operationId);
      out.ops[op.operationId] = entry;
    }
  }
  return out;
}

function contractFiles() {
  const files = [path.join(DOCS, 'openapi.yaml'), path.join(DOCS, 'extensiones.openapi.yaml'), path.join(DOCS, 'reportes.openapi.yaml')];
  for (const name of fs.readdirSync(CONTRACTS).filter((f) => f.endsWith('.yaml')).sort()) files.push(path.join(CONTRACTS, name));
  return files;
}

/* ------------------------------------------------------------------ comparaciones */

function sorted(list) {
  return [...list].sort();
}

function sameSet(a, b) {
  const x = sorted(a);
  const y = sorted(b);
  return x.length === y.length && x.every((v, i) => v === y[i]);
}

function markersOf(route) {
  return [...route.matchAll(/\{([a-z][a-z0-9_]*)\}/g)].map((m) => m[1]);
}

const TYPE_MAP = { int: 'integer', string: 'string', bool: 'boolean', enum: 'string', list: 'array' };

function compareField(doc, name, spec, schema, push) {
  const field = resolveRef(doc, schema) || {};
  if (field.__missing) { push(`campo «${name}»: referencia rota ${field.__missing}`); return; }
  const type = Array.isArray(field.type) ? field.type.find((x) => x !== 'null') : field.type;
  if (type !== TYPE_MAP[spec.type]) push(`campo «${name}»: tipo ${type || 'sin tipo'} en el contrato, ${TYPE_MAP[spec.type]} en la ruta`);
  if (spec.type === 'int') {
    if ((field.minimum ?? 0) !== (spec.min ?? 0)) push(`campo «${name}»: mínimo ${field.minimum ?? 'ausente'} frente a ${spec.min ?? 0}`);
    if (field.maximum !== spec.max) push(`campo «${name}»: máximo ${field.maximum ?? 'ausente'} frente a ${spec.max}`);
  } else if (spec.type === 'string') {
    if ((field.minLength ?? 0) !== (spec.min ?? 0)) push(`campo «${name}»: minLength ${field.minLength ?? 'ausente'} frente a ${spec.min ?? 0}`);
    if (field.maxLength !== spec.max) push(`campo «${name}»: maxLength ${field.maxLength ?? 'ausente'} frente a ${spec.max}`);
  } else if (spec.type === 'enum') {
    if (!Array.isArray(field.enum) || !sameSet(field.enum.map(String), spec.values)) push(`campo «${name}»: valores ${JSON.stringify(field.enum)} frente a ${JSON.stringify(spec.values)}`);
  } else if (spec.type === 'list') {
    if ((field.minItems ?? 0) !== (spec.min ?? 0)) push(`campo «${name}»: minItems ${field.minItems ?? 'ausente'} frente a ${spec.min ?? 0}`);
    if (field.maxItems !== spec.max) push(`campo «${name}»: maxItems ${field.maxItems ?? 'ausente'} frente a ${spec.max}`);
    const items = resolveRef(doc, field.items) || {};
    if (items.type !== TYPE_MAP[spec.items]) push(`campo «${name}»: elementos ${items.type || 'sin tipo'} frente a ${TYPE_MAP[spec.items]}`);
  }
}

function compareOperation(m, c, ctx) {
  const push = (code, text) => ctx.divergences.push({ code, where: m.id, text });
  if (m.method !== c.method) push('METODO', `${c.method} en ${c.file}, ${m.method} en ${m.source}`);
  if (m.path !== c.path) push('RUTA', `${c.path} en ${c.file}, ${m.path} en ${m.source}`);
  if ((m.capability || null) !== (c.capability || null)) push('PERMISO', `x-wp-capability ${c.capability || 'ausente'} en ${c.file}, ${m.capability || 'ninguna (pública)'} en ${m.source}`);
  if (c.descriptor && m.source !== 'Routes.php' && c.descriptor !== `plugins/bsc-chat/${m.source}`) push('RUTA', `x-descriptor apunta a ${c.descriptor} y la ruta sale de plugins/bsc-chat/${m.source}`);
  const success = Object.keys(c.responses).filter((k) => /^2/.test(k));
  if (!success.includes(String(m.status))) push('ESTADO', `éxito ${m.status} en ${m.source}, el contrato declara ${success.join(',') || 'ninguno'}`);
  else if (success.length > 1) push('ESTADO', `el contrato declara varios éxitos (${success.join(',')}); la ruta devuelve solo ${m.status}`);

  const inPath = c.params.filter((p) => p.in === 'path').map((p) => p.name);
  if (!sameSet(inPath, markersOf(m.path))) push('PARAMETRO_RUTA', `marcadores de la ruta [${markersOf(m.path)}] frente a parámetros de ruta del contrato [${inPath}]`);

  const inQuery = c.params.filter((p) => p.in === 'query').map((p) => p.name);
  if (m.method === 'GET') {
    if (!sameSet(inQuery, m.query)) push('CONSULTA', `parámetros de consulta [${sorted(inQuery)}] en el contrato, [${sorted(m.query)}] en la ruta`);
  } else if (inQuery.length) {
    push('CONSULTA', `la ruta ${m.method} rechaza toda consulta y el contrato declara [${inQuery}]`);
  }
  if (m.builtin) {
    const limit = c.params.find((p) => p.in === 'query' && p.name === 'limit');
    const expected = m.id === 'Campaigns_list' ? 100 : 50;
    if (limit && limit.schema && limit.schema.maximum !== expected) push('CONSULTA', `limit con máximo ${limit.schema.maximum} frente a ${expected}`);
  }

  const header = c.params.some((p) => p.in === 'header' && p.name.toLowerCase() === 'idempotency-key');
  const command = m.access === 'private' && m.method !== 'GET';
  if (command && !header && !/Idempotency-Key/.test(c.prose)) push('ENCABEZADO', 'comando sin el encabezado Idempotency-Key, ni como parámetro ni en el texto (el servidor lo exige)');
  if (!command && header && m.access === 'private') push('ENCABEZADO', 'lectura con Idempotency-Key: el servidor no la usa');

  // Cuerpo.
  if (m.method === 'GET') {
    if (c.body) push('CUERPO', 'una lectura GET no admite cuerpo y el contrato declara requestBody');
  } else if (m.body) {
    if (!c.body) {
      push('CUERPO', 'la ruta declara un cuerpo cerrado y el contrato no declara requestBody');
    } else {
      const messages = [];
      const schema = c.body;
      const props = schema.properties || {};
      if (!sameSet(Object.keys(props), Object.keys(m.body))) messages.push(`campos [${sorted(Object.keys(props))}] en el contrato, [${sorted(Object.keys(m.body))}] en la ruta`);
      if (schema.additionalProperties !== false) messages.push('additionalProperties no es false (la ruta rechaza campos extra)');
      const required = (schema.required || []);
      const expected = Object.entries(m.body).filter(([, s]) => s.required !== false).map(([k]) => k);
      if (!sameSet(required, expected)) messages.push(`obligatorios [${sorted(required)}] en el contrato, [${sorted(expected)}] en la ruta`);
      for (const [name, spec] of Object.entries(m.body)) if (props[name]) compareField(c.doc, name, spec, props[name], (t) => messages.push(t));
      for (const t of messages) push('CUERPO', t);
    }
  } else if (m.schema) {
    if (c.bodyRef !== m.schema) push('CUERPO', `esquema de entrada ${c.bodyRef || 'ausente'} en el contrato, ${m.schema} en la ruta`);
  } else if (c.body) {
    push('CUERPO', 'la ruta no declara cuerpo y el contrato declara requestBody');
  }

  // Códigos de error.
  const has = (code) => Object.prototype.hasOwnProperty.call(c.responses, code);
  const need = (code, why) => { if (!has(code)) push('ERROR', `falta ${code} (${why})`); };
  const inputs = m.method !== 'GET' || markersOf(m.path).length > 0 || m.query.length > 0;
  const bag = ctx.bag.includes(m.id);
  if (m.access === 'private') {
    need('401', 'sin sesión');
    if (bag) {
      need('404', 'SEC01: la bolsa responde siempre 404 a quien no tiene acceso');
      if (has('403')) push('ERROR', 'documenta 403, pero la bolsa responde 404 uniforme también sin permiso (SEC01)');
    } else {
      need('403', 'sin capacidad o ámbito');
    }
    if (m.method !== 'GET' && m.id !== 'Assistant_simulate') need('409', 'Idempotency-Key reutilizada con otro cuerpo o versión atrasada');
  } else if (m.source.startsWith('routes/')) {
    need('403', 'la guardia pública rechaza la sesión');
    need('429', 'límite de frecuencia de la guardia pública');
  }
  if (inputs) need('400', 'entrada no válida');
  if (markersOf(m.path).includes('thread_id') && !bag) need('404', 'hilo fuera del ámbito o inexistente');
  if (ctx.windowClosed.includes(m.id)) {
    const r = c.responses['422'];
    if (!r) push('ERROR', 'falta 422 window_closed (SEC03: sin ventana abierta el texto libre no sale)');
    else if (!/window_closed/.test(r.description)) push('ERROR', '422 sin el motivo window_closed (SEC03)');
  }
}

/** Dos rutas del mismo método que pueden recibir la misma petición. */
function overlaps(a, b, markerPatterns) {
  const sa = a.path.split('/');
  const sb = b.path.split('/');
  if (a.method !== b.method || sa.length !== sb.length) return false;
  const pattern = (op, name) => (op.markers && op.markers[name]) || ({ thread_id: '[0-9a-fA-F-]{36}', job_id: '[0-9a-fA-F-]{36}', version: '[1-9][0-9]*' }[name]) || '[A-Za-z0-9_-]{1,64}';
  void markerPatterns;
  for (let i = 0; i < sa.length; i++) {
    const ma = /^\{(.+)\}$/.exec(sa[i]);
    const mb = /^\{(.+)\}$/.exec(sb[i]);
    if (!ma && !mb) { if (sa[i] !== sb[i]) return false; continue; }
    if (ma && mb) {
      // Dos marcadores: se solapan si el patrón de uno acepta el ejemplo del otro o son idénticos.
      if (pattern(a, ma[1]) === pattern(b, mb[1])) continue;
      return true;
    }
    const marker = ma ? pattern(a, ma[1]) : pattern(b, mb[1]);
    const literal = ma ? sb[i] : sa[i];
    try { if (!new RegExp(`^(?:${marker})$`).test(literal)) return false; } catch (error) { return true; }
  }
  return true;
}

/* ------------------------------------------------------------------ API.md */

function parseApiMd(divergences, openapi, mounted) {
  const file = path.join(DOCS, 'API.md');
  const text = read(file);
  const rows = {};
  for (const line of text.split('\n')) {
    const m = /^\|\s*`([A-Z]+) ([^`]+)`\s*\|\s*`([A-Za-z_]+)`\s*\|\s*`([a-z_]+)`\s*\|\s*([^|]+?)\s*\|\s*(\d{3}) ([A-Za-z]+)\s*\|/.exec(line);
    if (m) rows[m[3]] = { method: m[1], path: m[2], capability: `bsc_chat_${m[4]}`, input: m[5] === '—' ? '' : m[5], status: Number(m[6]), output: m[7] };
  }
  const base = Object.values(mounted).filter((op) => op.builtin);
  for (const op of base) {
    const row = rows[op.id];
    if (!row) { divergences.push({ code: 'API_MD', where: op.id, text: 'la operación base no está en la tabla de API.md' }); continue; }
    if (row.method !== op.method || row.path !== op.path) divergences.push({ code: 'API_MD', where: op.id, text: `API.md dice ${row.method} ${row.path}, la ruta es ${op.method} ${op.path}` });
    if (row.capability !== op.capability) divergences.push({ code: 'API_MD', where: op.id, text: `API.md dice ${row.capability}, la ruta exige ${op.capability}` });
    if (row.input !== op.schema) divergences.push({ code: 'API_MD', where: op.id, text: `API.md dice entrada «${row.input || '—'}», la ruta usa «${op.schema || '—'}»` });
    if (row.status !== op.status) divergences.push({ code: 'API_MD', where: op.id, text: `API.md dice ${row.status}, la ruta devuelve ${op.status}` });
    const c = openapi && openapi.ops[op.id];
    if (c) {
      const ok = Object.values(c.responses).find((r, i) => Object.keys(c.responses)[i] === String(op.status));
      if (ok && ok.schema && ok.schema !== row.output) divergences.push({ code: 'API_MD', where: op.id, text: `API.md dice respuesta ${row.output}, openapi.yaml usa ${ok.schema}` });
    }
  }
  for (const id of Object.keys(rows)) if (!mounted[id]) divergences.push({ code: 'API_MD', where: id, text: 'API.md documenta una operación base que no está montada' });
  const counts = /describe (\d+) operaciones, (\d+) rutas y (\d+) esquemas/.exec(text);
  if (!counts) divergences.push({ code: 'API_MD', where: 'API.md', text: 'falta la frase «describe N operaciones, M rutas y K esquemas»' });
  else if (openapi && openapi.ok) {
    const actual = [Object.keys(openapi.ops).length, openapi.pathCount, openapi.schemas];
    if (counts.slice(1).map(Number).join() !== actual.join()) divergences.push({ code: 'API_MD', where: 'API.md', text: `cuenta ${counts.slice(1).join('/')} operaciones/rutas/esquemas; openapi.yaml tiene ${actual.join('/')}` });
  }
  return text;
}

/* ------------------------------------------------------------------ registro */

function buildRegistry(contracts, mounted, webhookOps) {
  const out = [];
  for (const c of contracts) {
    const ops = c.ok ? Object.keys(c.ops) : null;
    out.push({ file: c.file, ops, ok: c.ok });
  }
  void mounted; void webhookOps;
  return out;
}

/* ------------------------------------------------------------------ aislamiento de la simulación */

const SIM_ALLOWED = /^BSC\\Chat\\(Application\\OperationRejected|Application\\Simulation\\[A-Za-z\\]+|Infrastructure\\Simulation\\[A-Za-z\\]+|Ports\\[A-Za-z\\]+|Domain\\[A-Za-z\\]+)$/;
const SIM_FORBIDDEN_IDS = new Set(['wpdb', 'Module', 'WC_Order', 'WC_Cart', 'WC_Product', 'wc_get_order', 'wc_get_product', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'curl_init', 'file_get_contents', 'wp_mail']);

/** SIM02: una operación simulada nunca delega en el manejador real ni toca pedidos, productos, red o la base del sitio. */
function checkSimulationIsolation(mounted, divergences) {
  const sim = Object.values(mounted).filter((op) => op.path.startsWith('/simulation'));
  const handler = 'BSC\\Chat\\Http\\SimulationController';
  for (const op of sim) {
    if (op.capability !== 'bsc_chat_simulate') divergences.push({ code: 'SIMULACION', where: op.id, text: `la ruta de simulación exige ${op.capability} y no bsc_chat_simulate` });
    if (op.handler !== handler) divergences.push({ code: 'SIMULACION', where: op.id, text: `delega en ${op.handler || 'otro manejador'} y no en SimulationController` });
  }
  for (const op of Object.values(mounted)) {
    if (!op.path.startsWith('/simulation') && op.handler === handler) divergences.push({ code: 'SIMULACION', where: op.id, text: 'una ruta fuera de /simulation usa el manejador de simulación' });
  }
  // El cotizador compartido se comprueba también. Sus puertos en SalesScenario son efímeros.
  const quote = path.join(PLUGIN, 'src', 'Application', 'Sales', 'QuoteCart.php');
  const files = [path.join(PLUGIN, 'src', 'Http', 'SimulationController.php'), quote];
  const dir = path.join(PLUGIN, 'src', 'Application', 'Simulation');
  if (fs.existsSync(dir)) for (const name of fs.readdirSync(dir).filter((x) => x.endsWith('.php')).sort()) files.push(path.join(dir, name));
  for (const file of files) {
    const text = read(file);
    for (const m of text.matchAll(/^use ([A-Za-z0-9_\\]+)(?: as [A-Za-z0-9_]+)?;/gm)) {
      const pureQuote = file === path.join(dir, 'SalesScenario.php') && m[1] === 'BSC\\Chat\\Application\\Sales\\QuoteCart';
      if (m[1].startsWith('BSC\\') && !pureQuote && !SIM_ALLOWED.test(m[1])) divergences.push({ code: 'SIMULACION', where: rel(file), text: `importa ${m[1]}, fuera de los permitidos para una simulación aislada` });
    }
    for (const token of tokenize(text)) {
      if (token.t === 'id' && SIM_FORBIDDEN_IDS.has(token.v)) divergences.push({ code: 'SIMULACION', where: rel(file), text: `usa ${token.v}: la simulación no toca el sitio real` });
    }
  }
  return sim.length;
}

/* ------------------------------------------------------------------ principal */

function main() {
  const args = new Set(process.argv.slice(2));
  const yaml = yamlLib();
  const divergences = [];
  const notes = [];
  const { mounted, bag, known, webhooks } = loadMounted(divergences);

  const registryFile = path.join(CONTRACTS, 'registro.json');
  let registry = null;
  if (fs.existsSync(registryFile)) {
    try { registry = JSON.parse(read(registryFile)); } catch (error) { divergences.push({ code: 'REGISTRO', where: 'registro.json', text: `JSON inválido: ${error.message}` }); }
  } else if (!args.has('--print-registry')) {
    divergences.push({ code: 'REGISTRO', where: 'registro.json', text: 'no existe docs/chat-bsc/contratos/registro.json' });
  }

  const contracts = contractFiles().map((file) => parseContract(file, yaml));
  const byOp = {};
  const contractOps = [];
  for (const c of contracts) {
    if (!c.ok) { divergences.push({ code: 'YAML', where: c.file, text: c.error }); continue; }
    for (const ref of [...new Set(c.brokenRefs)].sort()) divergences.push({ code: 'REF', where: c.file, text: `referencia sin destino: ${ref}` });
    for (const d of c.dup || []) divergences.push({ code: 'DUPLICADA', where: d, text: `operationId repetido dentro de ${c.file}` });
    for (const [id, op] of Object.entries(c.ops)) {
      if (byOp[id]) divergences.push({ code: 'DUPLICADA', where: id, text: `operationId declarado en ${byOp[id].file} y en ${c.file}` });
      else byOp[id] = op;
      contractOps.push(id);
    }
  }

  if (args.has('--print-registry')) {
    process.stdout.write(`${JSON.stringify(registryDraft(contracts, mounted, bag, registry), null, 2)}\n`);
    return;
  }

  // Webhooks frente al contrato base: operación por método y canal.
  const openapi = contracts.find((c) => c.file === 'docs/chat-bsc/openapi.yaml');
  const webhookContract = Object.values(byOp).filter((op) => op.path.startsWith('/webhooks/'));
  for (const hook of webhooks) {
    const found = webhookContract.find((op) => op.path === `/webhooks/${hook.channel}` && op.method === hook.method);
    if (!found) divergences.push({ code: 'HUERFANA_RUTA', where: `${hook.method} /webhooks/${hook.channel}`, text: 'ruta montada por WebhookController sin operación en el contrato' });
    else if (!found.security || found.security.some((entry) => Object.prototype.hasOwnProperty.call(entry, 'WordPressCookie'))) divergences.push({ code: 'PERMISO', where: found.id, text: 'el webhook no usa sesión de WordPress, pero el contrato lo deja con la seguridad global de cookie y nonce' });
  }
  for (const op of webhookContract) {
    if (!webhooks.some((h) => op.path === `/webhooks/${h.channel}` && op.method === h.method)) divergences.push({ code: 'HUERFANO_CONTRATO', where: op.id, text: `${op.method} ${op.path} no la monta WebhookController` });
  }

  const missingFiles = new Set(contracts.filter((c) => !c.ok).map((c) => c.file));
  const pending = {};
  if (registry) {
    for (const entry of registry.contracts || []) if (missingFiles.has(entry.file)) for (const id of entry.operations || []) pending[id] = entry.file;
  }
  const ctx = {
    divergences, bag,
    windowClosed: (registry && registry.errors && registry.errors.window_closed) || [],
  };

  for (const m of Object.values(mounted)) {
    const c = byOp[m.id];
    if (!c) {
      if (pending[m.id]) continue;
      const internal = registry && (registry.internal || []).find((x) => x.operation === m.id);
      if (!internal) divergences.push({ code: 'HUERFANA_RUTA', where: m.id, text: `${m.method} ${m.path} (${m.source}) está montada y ningún contrato la declara` });
      continue;
    }
    compareOperation(m, c, ctx);
  }
  for (const id of Object.keys(byOp).sort()) {
    if (mounted[id] || (byOp[id].path.startsWith('/webhooks/') && webhooks.length)) continue;
    divergences.push({ code: 'HUERFANO_CONTRATO', where: id, text: `${byOp[id].method} ${byOp[id].path} (${byOp[id].file}) no está montada por ninguna ruta` });
  }

  // Duplicadas y solapadas entre las rutas montadas.
  const ops = Object.values(mounted).sort((a, b) => a.id.localeCompare(b.id));
  for (let i = 0; i < ops.length; i++) {
    for (let j = i + 1; j < ops.length; j++) {
      const a = ops[i];
      const b = ops[j];
      if (a.method === b.method && a.path.replace(/\{[^}]+\}/g, '{}') === b.path.replace(/\{[^}]+\}/g, '{}')) divergences.push({ code: 'DUPLICADA', where: `${a.id} / ${b.id}`, text: `misma ruta ${a.method} ${a.path}` });
      else if (overlaps(a, b)) divergences.push({ code: 'SOLAPADA', where: `${a.id} / ${b.id}`, text: `${a.method} ${a.path} y ${b.path} aceptan la misma petición` });
    }
  }

  // Registro frente a la realidad.
  if (registry) {
    const listed = new Set();
    for (const entry of registry.contracts || []) {
      listed.add(entry.file);
      const real = contracts.find((c) => c.file === entry.file);
      if (!real) { divergences.push({ code: 'REGISTRO', where: entry.file, text: 'el registro lista un contrato que no existe' }); continue; }
      if (!real.ok) continue;
      const actual = Object.keys(real.ops);
      if (!sameSet(actual, entry.operations || [])) divergences.push({ code: 'REGISTRO', where: entry.file, text: `operaciones del archivo [${sorted(actual)}] frente al registro [${sorted(entry.operations || [])}]` });
    }
    for (const c of contracts) if (!listed.has(c.file)) divergences.push({ code: 'REGISTRO', where: c.file, text: 'contrato sin entrada en registro.json' });
    for (const id of registry.retired || []) {
      if (mounted[id] || byOp[id]) divergences.push({ code: 'REGISTRO', where: id, text: 'operación retirada que sigue montada o documentada' });
    }
    if (!sameSet(registry.errors && registry.errors.not_found_uniform || [], bag)) divergences.push({ code: 'REGISTRO', where: 'errors.not_found_uniform', text: `el registro lista [${sorted(registry.errors && registry.errors.not_found_uniform || [])}] y Routes::CART_OPERATIONS es [${sorted(bag)}]` });
    for (const id of (registry.errors && registry.errors.window_closed) || []) if (!mounted[id]) divergences.push({ code: 'REGISTRO', where: id, text: 'window_closed apunta a una operación no montada' });
    const baseline = registry.baseline || {};
    const baseOps = Object.values(mounted).filter((o) => o.builtin).length + webhooks.length;
    if (baseline.operations !== baseOps) divergences.push({ code: 'REGISTRO', where: 'baseline.operations', text: `el registro dice ${baseline.operations} operaciones base y hay ${baseOps} montadas (35 del panel + webhooks)` });
    if (openapi && openapi.ok) {
      const actual = { operations: Object.keys(openapi.ops).length, paths: openapi.pathCount, schemas: openapi.schemas };
      for (const key of ['operations', 'paths', 'schemas']) if (baseline.openapi && baseline.openapi[key] !== actual[key]) divergences.push({ code: 'REGISTRO', where: `baseline.openapi.${key}`, text: `registro ${baseline.openapi[key]}, openapi.yaml ${actual[key]}` });
    }
    const routeFiles = fs.readdirSync(path.join(PLUGIN, 'routes')).filter((f) => f.endsWith('.php')).map((f) => `routes/${f}`).sort();
    if (!sameSet(Object.keys(registry.routeFiles || {}), routeFiles)) divergences.push({ code: 'REGISTRO', where: 'routeFiles', text: `archivos de rutas [${routeFiles}] frente al registro [${sorted(Object.keys(registry.routeFiles || {}))}]` });
    for (const [file, spec] of Object.entries(registry.routeFiles || {})) {
      const real = Object.values(mounted).filter((o) => o.source === file).map((o) => o.id);
      if (!sameSet(real, spec.operations || [])) divergences.push({ code: 'REGISTRO', where: file, text: `operaciones montadas [${sorted(real)}] frente al registro [${sorted(spec.operations || [])}]` });
      if (spec.condition) {
        const module = read(path.join(PLUGIN, 'src', 'Module.php'));
        if (!module.includes(spec.condition)) divergences.push({ code: 'REGISTRO', where: file, text: `la condición ${spec.condition} ya no aparece en Module.php` });
      }
    }
  }

  const apiText = parseApiMd(divergences, openapi, mounted);
  if (registry) {
    const block = /<!-- contratos:inicio -->([\s\S]*?)<!-- contratos:fin -->/.exec(apiText);
    if (!block) divergences.push({ code: 'API_MD', where: 'API.md', text: 'falta el bloque «contratos:inicio / contratos:fin» con el inventario de contratos' });
    else {
      for (const entry of registry.contracts || []) {
        if (!block[1].includes(`\`${path.basename(entry.file)}\``)) divergences.push({ code: 'API_MD', where: entry.file, text: 'el contrato no figura en el inventario de API.md' });
        for (const id of entry.operations || []) if (!block[1].includes(`\`${id}\``)) divergences.push({ code: 'API_MD', where: id, text: `la operación no figura en el inventario de API.md (${path.basename(entry.file)})` });
      }
    }
  }

  const simulated = checkSimulationIsolation(mounted, divergences);
  // Cobertura.
  const baseOps = Object.values(mounted).filter((o) => o.builtin).length;
  const extOps = Object.values(mounted).length - baseOps;
  const covered = Object.values(mounted).filter((o) => byOp[o.id]).length;
  notes.push(`Operaciones base montadas por Routes::OPERATIONS: ${baseOps}; webhooks de WebhookController: ${webhooks.length}; total base ${baseOps + webhooks.length}.`);
  notes.push(`Operaciones montadas por routes/*.php: ${extOps} en ${new Set(Object.values(mounted).filter((o) => !o.builtin).map((o) => o.source)).size} archivos.`);
  notes.push(`Rutas montadas por descriptor o Routes (sin webhooks): ${Object.values(mounted).length}; con operación en algún contrato: ${covered}.`);
  notes.push(`Rutas de simulación comprobadas (capacidad, manejador e importaciones): ${simulated}.`);
  notes.push(`Contratos leídos: ${contracts.length}; con YAML válido: ${contracts.filter((c) => c.ok).length}; operaciones declaradas: ${contractOps.length}.`);
  if (openapi && openapi.ok) notes.push(`openapi.yaml: ${Object.keys(openapi.ops).length} operaciones, ${openapi.pathCount} rutas, ${openapi.schemas} esquemas.`);
  void known;

  divergences.sort((a, b) => `${a.code}|${a.where}|${a.text}`.localeCompare(`${b.code}|${b.where}|${b.text}`));
  const seen = new Set();
  const unique = divergences.filter((d) => { const k = `${d.code}|${d.where}|${d.text}`; if (seen.has(k)) return false; seen.add(k); return true; });

  // Excepciones temporales del registro: una divergencia conocida de código frente a contrato, con motivo y dueño.
  // No se ocultan: se imprimen siempre, `--strict` las cuenta como fallo y una excepción que ya no coincide con nada falla.
  const exceptions = (registry && registry.exceptions) || [];
  const used = new Set();
  const accepted = [];
  const failing = [];
  for (const d of unique) {
    const index = exceptions.findIndex((e) => e.operation === d.where && e.code === d.code && d.text.includes(e.contains || ''));
    if (index >= 0) { used.add(index); accepted.push({ ...d, reason: exceptions[index].reason, owner: exceptions[index].owner, resolve: exceptions[index].resolve }); } else failing.push(d);
  }
  exceptions.forEach((e, index) => {
    if (!e.reason || !e.owner || !e.resolve) failing.push({ code: 'REGISTRO', where: e.operation, text: 'excepción sin reason, owner o resolve' });
    else if (!used.has(index)) failing.push({ code: 'REGISTRO', where: e.operation, text: `excepción vencida: ${e.code} «${e.contains}» ya no coincide con ninguna divergencia; quitarla del registro` });
  });
  const strict = args.has('--strict');
  const failed = strict ? failing.concat(accepted) : failing;

  if (args.has('--json')) {
    process.stdout.write(`${JSON.stringify({ notes, divergences: failing, exceptions: accepted }, null, 2)}\n`);
  } else {
    console.log('check-chat-contracts: rutas REST reales frente a contratos');
    for (const note of notes) console.log(`  ${note}`);
    const counts = {};
    for (const d of failing) counts[d.code] = (counts[d.code] || 0) + 1;
    if (!failing.length) console.log('\nSin divergencias.');
    else {
      console.log(`\n${failing.length} divergencias (${Object.entries(counts).map(([k, v]) => `${k}: ${v}`).join(', ')}):`);
      for (const d of failing) console.log(`  [${d.code}] ${d.where}: ${d.text}`);
    }
    if (accepted.length) {
      console.log(`\n${accepted.length} EXCEPCIONES TEMPORALES del registro (código frente a contrato; no son verdes: ${strict ? 'cuentan como fallo con --strict' : 'usar --strict para fallar'}):`);
      for (const d of accepted) console.log(`  [${d.code}] ${d.where}: ${d.text}\n      motivo: ${d.reason}\n      dueño: ${d.owner}; para cerrarla: ${d.resolve}`);
    }
  }
  process.exit(failed.length ? 1 : 0);
}

/** Borrador de registro.json a partir del estado real. Solo se imprime. */
function registryDraft(contracts, mounted, bag, previous) {
  const ticket = (file) => {
    const name = path.basename(file, '.yaml');
    if (/^[A-Z]+[0-9]+$/.test(name)) return name;
    return null;
  };
  const kinds = { 'docs/chat-bsc/openapi.yaml': 'base', 'docs/chat-bsc/extensiones.openapi.yaml': 'extension', 'docs/chat-bsc/reportes.openapi.yaml': 'extension' };
  const prior = {};
  for (const e of (previous && previous.contracts) || []) prior[e.file] = e;
  const entries = contracts.map((c) => {
    const old = prior[c.file] || {};
    const ops = c.ok ? Object.keys(c.ops).sort() : (old.operations || []);
    return {
      file: c.file,
      ticket: ticket(c.file) || old.ticket || null,
      kind: kinds[c.file] || old.kind || (ops.length ? 'extension' : 'schema'),
      operations: ops,
      ...(old.extends ? { extends: old.extends } : {}),
      ...(old.note ? { note: old.note } : {}),
    };
  });
  const routeFiles = {};
  for (const m of Object.values(mounted).filter((o) => !o.builtin)) {
    routeFiles[m.source] = routeFiles[m.source] || { operations: [] };
    routeFiles[m.source].operations.push(m.id);
  }
  for (const spec of Object.values(routeFiles)) spec.operations.sort();
  const oldRoutes = (previous && previous.routeFiles) || {};
  for (const [file, spec] of Object.entries(routeFiles)) if (oldRoutes[file] && oldRoutes[file].condition) spec.condition = oldRoutes[file].condition;
  const ordered = {};
  for (const key of Object.keys(routeFiles).sort()) ordered[key] = routeFiles[key];
  return {
    version: 1,
    descripcion: 'Inventario de contratos HTTP activos de BSC Chat. Lo valida tools/check-chat-contracts.cjs contra las rutas reales.',
    baseline: { openapi: { operations: 39, paths: 33, schemas: 42 }, operations: 39 },
    contracts: entries,
    routeFiles: ordered,
    internal: (previous && previous.internal) || [],
    retired: (previous && previous.retired) || [],
    errors: {
      not_found_uniform: sorted(bag),
      window_closed: (previous && previous.errors && previous.errors.window_closed) || ['Inbox_send'],
    },
  };
}

main();

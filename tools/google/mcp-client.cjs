'use strict';
const { spawn } = require('node:child_process');
const { createInterface } = require('node:readline');
const path = require('node:path');
const property = '558061553';

async function connect() {
  const python = path.join(process.env.LOCALAPPDATA, 'BSC', 'panel', 'venv', 'Scripts', 'python.exe');
  const child = spawn(python, ['-I', '-X', 'utf8', path.join(__dirname,'analytics_mcp_stdio.py'), process.execPath],
    { windowsHide: true, stdio: ['pipe','pipe','ignore'] });
  const pending = new Map();
  let id = 0;
  function close() {
    for (const task of pending.values()) task.reject(Error('MCP de Google no disponible.'));
    pending.clear();
    child.stdin.end();
    if (!child.killed && child.exitCode === null) child.kill();
  }
  child.on('exit', close);
  child.on('error', close);
  child.stdin.on('error', close);
  const lines = createInterface({ input: child.stdout });
  lines.on('line', line => {
    let packet;
    try { packet = JSON.parse(line); } catch { close(); return; }
    const task = pending.get(packet.id);
    if (!task) return;
    pending.delete(packet.id);
    if (packet.error || packet.result?.isError) task.reject(Error('Google no pudo completar la consulta MCP.'));
    else task.resolve(packet.result);
  });
  function send(method, params, notify = false) {
    if (child.killed || child.exitCode !== null) return Promise.reject(Error('Sesión MCP cerrada.'));
    const key = notify ? undefined : ++id;
    const message = JSON.stringify({ jsonrpc:'2.0', id:key, method, params }) + '\n';
    if (notify) return child.stdin.write(message);
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        pending.delete(key);
        reject(Error('Tiempo de espera agotado en Google Analytics.'));
        close();
      }, 90000);
      pending.set(key, { resolve: value => { clearTimeout(timer); resolve(value); },
        reject: err => { clearTimeout(timer); reject(err); } });
      child.stdin.write(message);
    });
  }
  try {
    const hello = await send('initialize', { protocolVersion:'2025-06-18', capabilities:{},
      clientInfo:{ name:'bsc-panel', version:'1.0.0' } });
    if (hello?.serverInfo?.name !== 'Google Analytics MCP Server') throw Error('Servidor MCP inesperado.');
    send('notifications/initialized', {}, true);
    const tools = (await send('tools/list', {})).tools.map(t => t.name);
    if (!tools.includes('run_report') || tools.some(t => /^(create|delete|update)_/.test(t))) {
      throw Error('Se requiere el MCP oficial de lectura.');
    }
    return {
      tools, close,
      async query(name, args) {
        if (!['run_report','run_funnel_report','run_realtime_report','get_metadata'].includes(name)
            || !tools.includes(name)) throw Error('Consulta no admitida.');
        const result = await send('tools/call', { name, arguments: { ...args, property_id:property } });
        let data;
        try { data = JSON.parse(result.content[0].text); } catch { throw Error('Respuesta MCP ilegible.'); }
        if (!data || data.error) throw Error('Informe MCP no disponible.');
        return data;
      },
    };
  } catch (error) { close(); throw error; }
}
module.exports = { connect };

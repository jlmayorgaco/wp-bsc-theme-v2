'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { collect } = require('./data.cjs');

function render(snapshot) {
  const html=fs.readFileSync(path.join(__dirname,'panel.html'),'utf8');
  const ui=fs.readFileSync(path.join(__dirname,'panel-ui.js'),'utf8');
  // Data is inert JSON, never part of JavaScript source, even for product names containing markup.
  const json=JSON.stringify(snapshot).replaceAll('<','\\u003c').replaceAll('>','\\u003e').replaceAll('&','\\u0026');
  return html.replace('__BSC_VIEW__',()=>ui).replace('__BSC_DATA__',()=>json);
}
function publish(file,content) {
  const temp=file+'.'+process.pid+'.tmp';
  try {
    fs.writeFileSync(temp,content,{flag:'wx',encoding:'utf8'});
    fs.renameSync(temp,file);
  } finally {
    if (fs.existsSync(temp)) fs.unlinkSync(temp);
  }
}
async function update({directory, load=collect, automatic=false}) {
  const file=path.join(directory,'Bubbles.html');
  const status=path.join(directory,'estado.json');
  const lock=path.join(directory,'actualizando.lock');
  fs.mkdirSync(directory,{recursive:true});
  if (automatic && fs.existsSync(file) && Date.now()-fs.statSync(file).mtimeMs<2*3600000) return;
  if (fs.existsSync(lock) && Date.now()-fs.statSync(lock).mtimeMs>25*60000) fs.unlinkSync(lock);
  try { fs.writeFileSync(lock,'',{flag:'wx'}); } catch(e) { if(e.code==='EEXIST') return; throw e; }
  try {
    const snapshot=await load();
    if (!snapshot.generatedAt || ![28,7].every(days=>snapshot.periods?.some(p=>p.days===days &&
        p.ga?.counts && Number.isFinite(p.bsc?.cash?.net)))) throw Error('Informe incompleto.');
    const gaps=snapshot.periods.flatMap(p=>[...(p.ga.gaps||[]),...(!p.bsc.products?['Inventario']:[])]);
    if (!snapshot.catalog) gaps.push('Catálogo público');
    const html=render(snapshot);
    publish(file,html);
    publish(status,JSON.stringify({updated:snapshot.generatedAt,success:true,partial:[...new Set(gaps)]}));
    return file;
  } catch(e) {
    // Do not log MCP payloads or command arguments.
    publish(status,JSON.stringify({attempted:new Date().toISOString(),success:false,
      message:'No se pudo completar la lectura. Revisa los permisos de BSC y de Analytics, y la conexión a Internet.'}));
    throw e;
  } finally { fs.unlinkSync(lock); }
}
if (require.main===module) {
  update({directory:path.join(process.env.LOCALAPPDATA,'BSC','panel'),automatic:process.argv.includes('--auto')})
    .then(file=>console.log(file?'Panel actualizado.':'Ya hay un corte reciente o en curso.'))
    .catch(()=>{console.error('No se completó la actualización. Revisa estado.json.');process.exitCode=1;});
}
module.exports={update,render};

/**
 * Bubbles Skin Care · Avisos de disponibilidad en Google Apps Script (V8).
 * 1. Crea un proyecto privado en https://script.google.com/ con la cuenta de Bubbles.
 *    Sustituye el contenido inicial de Código.gs por este archivo y guarda.
 * 2. Ejecuta probarBubbles. Lee el registro y confirma que ambas páginas dan OK.
 *    Google puede pedir permisos para consultar páginas, gestionar el activador,
 *    identificar tu cuenta y enviar avisos. La prueba no envía mensajes.
 * 3. Solo si quieres iniciar los avisos, ejecuta activarBubbles una vez.
 *    Comprueba en Activadores que figura revisarBubbles. Para parar, ejecuta detenerBubbles.
 * El único destinatario es la cuenta que crea el activador. No publiques el proyecto.
 * Solo hace GET de dos páginas públicas. No usa credenciales, pedidos ni formularios.
 * Comprueba HTML, sin ejecutar JavaScript. No comprueba el pago ni el inventario real.
 * Si cambian las plantillas, revisa la comprobación de enlaces a productos.
 */

const PAGINAS_BSC = [
  { id: 'inicio', nombre: 'Portada', url: 'https://bubblesskincare.com/' },
  { id: 'categoria', nombre: 'Skin Care', url: 'https://bubblesskincare.com/product-category/group-skin-care/' }
];
const CLAVE_BSC = 'bsc_disponibilidad_v1';

function probarBubbles() {
  const resultados = PAGINAS_BSC.map(comprobarPaginaBsc_);
  console.log(resultados.map(r => r.nombre + ' · ' + r.estado).join('\n'));
  return resultados.every(r => r.estado === 'OK');
}

function activarBubbles() {
  const bloqueo = LockService.getUserLock();
  bloqueo.waitLock(10000);
  try {
    if (activadoresBsc_().length) {
      console.log('El monitor ya está activo para esta cuenta.');
      return;
    }
    if (!probarBubbles()) throw new Error('Revisa el registro antes de activar el monitor.');
    destinoBsc_();
    if (MailApp.getRemainingDailyQuota() < 1) throw new Error('Sin cuota para avisos por correo.');
    const props = PropertiesService.getUserProperties();
    props.deleteProperty(CLAVE_BSC);
    ScriptApp.newTrigger('revisarBubbles').timeBased().everyMinutes(15).create();
    console.log('Monitor activado. Los avisos irán a la cuenta que lo activó.');
  } finally {
    bloqueo.releaseLock();
  }
}

function detenerBubbles() {
  const bloqueo = LockService.getUserLock();
  bloqueo.waitLock(10000);
  try {
    activadoresBsc_().forEach(t => ScriptApp.deleteTrigger(t));
    PropertiesService.getUserProperties().deleteProperty(CLAVE_BSC);
    console.log('Monitor detenido para esta cuenta.');
  } finally {
    bloqueo.releaseLock();
  }
}

function activadoresBsc_() {
  return ScriptApp.getProjectTriggers().filter(t => t.getHandlerFunction() === 'revisarBubbles');
}

function destinoBsc_() {
  const correo = Session.getEffectiveUser().getEmail();
  if (!correo || !/^[^\s,;@]+@[^\s,;@]+$/.test(correo)) {
    throw new Error('Google no ha podido identificar el correo de la cuenta ejecutora.');
  }
  return correo;
}

function comprobarPaginaBsc_(pagina) {
  let estado;
  try {
    const respuesta = UrlFetchApp.fetch(pagina.url, {
      method: 'get', followRedirects: false, muteHttpExceptions: true,
      validateHttpsCertificates: true, headers: { Accept: 'text/html' }
    });
    const codigo = respuesta.getResponseCode();
    if (codigo !== 200) {
      estado = 'HTTP ' + codigo;
    } else {
      const html = respuesta.getContentText();
      const enlaces = html.match(/<a\b[^>]*>/gi) || [];
      const fichas = enlaces.some(a =>
        /\bclass\s*=\s*["'][^"']*\bcard__images\b[^"']*["']/i.test(a) &&
        /\bhref\s*=\s*["'](?:https:\/\/bubblesskincare\.com)?\/product\/[^"'/?#\s]+/i.test(a)
      );
      estado = fichas ? 'OK' : 'HTTP 200 sin fichas de producto detectables';
    }
  } catch (error) {
    estado = 'Sin respuesta verificable desde Google';
  }
  return { id: pagina.id, nombre: pagina.nombre, url: pagina.url, estado: estado };
}

// Solo confirma cambios después de dos lecturas seguidas del mismo tipo por página.
function evaluarBsc_(previo, resultados) {
  const nuevo = {};
  const cambios = [];
  for (const r of resultados) {
    const antes = previo[r.id] || { incidencia: false, seguidas: 0 };
    const falla = r.estado !== 'OK';
    const seguidas = falla === antes.incidencia ? 0 : antes.seguidas + 1;
    const cambio = seguidas >= 2;
    nuevo[r.id] = { incidencia: cambio ? falla : antes.incidencia, seguidas: cambio ? 0 : seguidas };
    if (cambio) {
      cambios.push((falla ? 'Revisar ' : 'Recuperada · ') + r.nombre + ' · ' + r.estado + '\n' + r.url);
    }
  }
  return { nuevo: nuevo, cambios: cambios };
}

function revisarBubbles(evento) {
  // Un clic manual en Revisar no debe simular un intervalo ni enviar correo.
  if (!evento || !evento.triggerUid) return probarBubbles();
  const bloqueo = LockService.getUserLock();
  if (!bloqueo.tryLock(1000)) return;
  try {
    const props = PropertiesService.getUserProperties();
    const previo = JSON.parse(props.getProperty(CLAVE_BSC) || '{}');
    const resultados = PAGINAS_BSC.map(comprobarPaginaBsc_);
    const lectura = evaluarBsc_(previo, resultados);
    console.log(resultados.map(r => r.nombre + ' · ' + r.estado).join('\n'));
    if (lectura.cambios.length) {
      if (MailApp.getRemainingDailyQuota() < 1) throw new Error('Sin cuota de correo. Se reintentará en el próximo ciclo si persiste el cambio.');
      const momento = Utilities.formatDate(new Date(), 'America/Bogota', 'yyyy-MM-dd HH:mm');
      const hayFallo = Object.keys(lectura.nuevo).some(k => lectura.nuevo[k].incidencia);
      const asunto = hayFallo ? 'Bubbles · Revisar tienda' : 'Bubbles · Tienda recuperada';
      const cuerpo = [
        momento + ' · Hora de Bogotá', lectura.cambios.join('\n\n'),
        'Dos comprobaciones consecutivas. Verifica en el celular con datos móviles. Un bloqueo de Google o un cambio de plantilla puede provocar un aviso.',
        'Este control solo lee la portada y la categoría. El pago se verifica por separado en WooCommerce y Wompi.'
      ].join('\n\n');
      MailApp.sendEmail(destinoBsc_(), asunto, cuerpo);
    }
    props.setProperty(CLAVE_BSC, JSON.stringify(lectura.nuevo));
  } finally {
    bloqueo.releaseLock();
  }
}

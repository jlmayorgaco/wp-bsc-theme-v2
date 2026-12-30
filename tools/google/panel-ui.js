'use strict';
const data = JSON.parse(document.querySelector('#source').textContent);
const $ = selector => document.querySelector(selector);
const safe = value => String(value).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
const n = x => Number.isFinite(x) ? x.toLocaleString('es-CO') : '—';
const cop = x => Number.isFinite(x) ? '$'+n(Math.round(x)) : '—';
const pct = (a,b) => b && Number.isFinite(a) ? (100*a/b).toFixed(1).replace('.',',')+' %' : '—';
const date = d => new Date(d+'T12:00:00Z').toLocaleDateString('es-CO',{day:'numeric',month:'short',timeZone:'UTC'});
const rangeLabel = r => date(r.start_date)+' – '+date(r.end_date)+' '+r.end_date.slice(0,4);
const delta = (value,prev) => !Number.isFinite(value)||!Number.isFinite(prev)?'Sin comparación':
  prev===value?'Sin variación':prev<=0?'Anterior · '+n(prev):(value>prev?'↑ ':'↓ ')+pct(Math.abs(value-prev),prev)+' vs. anterior';
const badge = (s,w=false) => '<span class="status'+(w?' warn':'')+'">'+safe(s)+'</span>';
const link = (url,text) => '<a href="'+safe(url)+'" target="_blank" rel="noreferrer">'+safe(text)+' ↗</a>';
const product = p => link('https://bubblesskincare.com'+p.path,p.title);
const note = str => '<small class="note">'+str+'</small>';
const wrap = (a,b,equal=false) => '<div class="split'+(equal?' half':'')+'">'+a+b+'</div>';
const block = (title,subtitle,body,extra='') => '<section><div class="title"><div><h2>'+title+'</h2>'+
  (subtitle?'<p>'+subtitle+'</p>':'')+'</div>'+extra+'</div>'+body+'</section>';
const metrics = list => '<div class="kpis">'+list.map(([k,v,text])=>
  '<div class="kpi"><span>'+k+'</span><b>'+v+'</b><small>'+text+'</small></div>').join('')+'</div>';
function table(head,rows,empty='No hay filas para este corte.') {
  return rows?.length ? '<div class="scroll" tabindex="0"><table><thead><tr>'+head.map(v=>'<th scope="col">'+v+'</th>').join('')+
    '</tr></thead><tbody>'+rows.map(row=>'<tr>'+row.map(v=>'<td>'+v+'</td>').join('')+'</tr>').join('')+'</tbody></table></div>'
    : '<p class="muted">'+empty+'</p>';
}
function bars(rows) {
  const max = Math.max(1,...rows.map(r=>r[1]));
  return '<div>'+rows.map(([label,value])=>'<div class="barrow"><span>'+safe(label)+'</span><span class="bar"><i style="width:'+
    100*value/max+'%"></i></span><b>'+n(value)+'</b></div>').join('')+'</div>';
}
function chart(series,index,label) {
  const values = series.map(r=>r[index]);
  const highest = Math.max(1,...values.filter(Number.isFinite));
  const max = Math.ceil(highest/4)*4;
  const width = Math.max(310,Math.min(740,window.innerWidth<760?window.innerWidth-68:window.innerWidth<1100?630:(window.innerWidth-300)*0.53));
  const step = (width-52)/values.length;
  let marks = '';
  for (let i=0;i<5;i++) {
    const y=16+i*40;
    marks+='<line x1="41" y1="'+y+'" x2="'+(width-3)+'" y2="'+y+'" stroke="#e1e9e5"/><text x="33" y="'+(y+4)+'" text-anchor="end">'+n(max-i*max/4)+'</text>';
  }
  series.forEach(([d],i)=>{
    const value=values[i],x=42+(i+0.5)*step,height=160*(value||0)/max;
    const w=Math.min(39,step*.74);
    marks+='<rect x="'+(x-w/2)+'" y="'+(176-height)+'" width="'+w+'" height="'+(value===null?0:Math.max(height,1))+
      '" rx="2.4" fill="'+(value===highest?'#124c45':'#70b5a2')+'"><title>'+date(d)+' · '+n(value)+'</title></rect>';
    if(value===null) marks+='<circle cx="'+x+'" cy="176" r="2.5" fill="#ac6334"/>';
    const interval=Math.ceil((values.length-1)/(width<400?3:5));
    if(i===0||i===values.length-1||i%interval===0 && (values.length-1-i)*step>=75)
      marks+='<text text-anchor="middle" y="202" x="'+Math.min(width-26,x)+'">'+date(d).replace(' de ',' ')+'</text>';
  });
  return '<svg class="chart" role="img" aria-label="'+label+'" viewBox="0 0 '+width+' 210">'+marks+'</svg>'+
    '<details><summary>Ver datos por día</summary>'+table(['Día',label],series.map(r=>[date(r[0]),n(r[index])]))+'</details>';
}
const stepNames=['Vieron una ficha','Añadieron al carrito','Iniciaron el pago','Compraron'];
const funnelKeys=['view_item','add_to_cart','begin_checkout','purchase'];
const sections=[
  ['ventas','Ventas','M3 4v16h18 M7 15l4-5 4 2 6-8 M17 4h4v4',salesView],
  ['embudo','Embudo','M3 4h18l-7 9v6l-4 2v-8z',funnelView],
  ['seo','SEO','M20 20l-5-5 M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0',seoView],
  ['redes','Redes sociales','M5 12l14-7M5 12l14 7 M7 12a2.5 2.5 0 1 0-5 0 2.5 2.5 0 1 0 5 0M21 5a2.5 2.5 0 1 0-5 0 2.5 2.5 0 1 0 5 0 M21 19a2.5 2.5 0 1 0-5 0 2.5 2.5 0 1 0 5 0',socialView],
  ['productos','Productos','M4 7h16l1 14H3z M8 10V6a4 4 0 1 1 8 0v4',productsView],
  ['observabilidad','Observabilidad','M1 13h5l4-10 4 18 4-10 2 2h3',healthView],
  ['diagnostico','Diagnóstico','M8 4H4v17h16V4h-4 M8 3h8v4H8z M8 14l3 3 5-6',diagnosisView],
];
let days=28;
function salesView({bsc:b,ga:g}) {
  const c=b.cash,o=b.oldCash,t=data.pulse;
  return '<div class="strip"><strong>'+date(data.today)+'</strong><span>Pagos web · '+n(t.cash.paid)+'</span><span>Neto · '+cop(t.cash.net)+'</span><span>'+
    'Compras GA4 · '+n(t.counts.purchase)+'</span><small>Día en curso al actualizar</small></div>'+
    metrics([['Neto web · COP',cop(c.net),delta(c.net,o.net)],['Pedidos pagados',n(c.paid),delta(c.paid,o.paid)],
      ['Ticket promedio',cop(c.average_ticket),'Bruto por cobro'],['Sesiones GA4',n(g.totals[0]),delta(g.totals[0],g.prev[0])]])+
    wrap(block('Sesiones diarias','Google Analytics · '+n(g.totals[1])+' usuarios y '+n(g.totals[2])+' vistas',chart(g.trend,1,'Sesiones')+
      note('Los puntos marrones indican días sin fila en Google.')),
      block('Cierre de la tienda','WooCommerce · fecha de pago',table(['Movimiento','Actual','Anterior'],[
        ['Bruto',cop(c.gross),cop(o.gross)],['Devoluciones',cop(c.refunds),cop(o.refunds)],
        ['Neto','<strong>'+cop(c.net)+'</strong>',cop(o.net)],['Pagos',n(c.paid),n(o.paid)]
      ])+note('Solo pedidos web verificados en COP. Se excluyen las ventas presenciales.')))+
    '<div class="strip '+(c.paid!==g.counts.purchase?'warn':'')+'"><strong>Medición de compras</strong><span>'+n(c.paid)+' pagos de la tienda · '+n(g.counts.purchase)+' eventos purchase en GA4</span><a href="#diagnostico">Revisar diagnóstico →</a></div>';
}
function paymentJourney(c) {
  if(!c) return block('Pedidos y pago','Desglose de WooCommerce pendiente de verificación.','');
  const devices={mobile:'Móvil',desktop:'Escritorio',tablet:'Tableta',unknown:'Sin identificar'};
  const labels={paid:'Pagados',failed:'Fallidos',cancelled:'Cancelados',expired:'Plazo vencido',pending:'Pendientes',review:'Por revisar'};
  return wrap(block('Pedidos web por dispositivo','Pedidos creados en el período y pagos verificados hasta el corte',
    table(['Dispositivo','Pedidos','Pagados','% pagado'],Object.entries(c.devices).map(([key,[created,paid]])=>
      [devices[key],n(created),n(paid),pct(paid,created)]))+
    note('Las cifras de Ventas usan la fecha del cobro. Un pago posterior puede cambiar esta tabla.')),
    block('De WooCommerce a Wompi',n(c.count)+' pedidos con esta pasarela · todos los canales por fecha de creación',
      table(['Estado actual','Pedidos','Proporción'],Object.entries(c.wompi).map(([key,value])=>[labels[key],n(value),pct(value,c.count)]))+
      note('El estado cancelado no demuestra un abandono. Antes de pedir otro pago, comprueba la transacción en Wompi.')),true);
}
function conversionChecks(b,g) {
  const a=b.carts||{}, w=b.gateway, users=g.buying;
  const stats=w?.result, phases=w?.stages;
  const ledger=w ? table(['Evidencia','Pedidos'],[
    ['Aprobados conciliados',n(stats.matched_paid)],['Sin ID de transacción',n(stats.no_id)],
    ['Rechazados',n(stats.declined)],['Pendientes',n(stats.pending)],
    ['Para revisión',n(w.orders-stats.matched_paid-stats.no_id-stats.declined-stats.pending)],
    ['Con más de un intento',n(w.retries)]
  ])+note('Entre los pedidos sin ID, '+(phases?n(phases.checkout)+' solo registraron el pedido, '+n(phases.prepared)+' llegaron a preparar el módulo y '+n(phases.unknown)+' carecen de etapa.':'el detalle de etapas no está disponible en este corte.')+
    ' Preparar la página no demuestra que el cliente vio la pasarela. Revisiones incompletas · '+n(w.incomplete)+'. Reintentos pueden coincidir con otros estados.')+
    note('Motivos en intentos rechazados · Autenticación '+n(w.reasons.authentication)+' · Rechazo del usuario '+n(w.reasons.user_rejected)+' · Sin precisar '+n(w.reasons.unspecified))+
    (w.ages ? table(['Antigüedad','Pedidos','Sin ID','% sin ID','Pagados','En curso','Rechazos'],w.ages.map((row,i)=>
      [i?'≥ 7 días':'≥ 24 h',n(row.eligible),n(row.no_id),pct(row.no_id,row.eligible),n(row.matched_paid),n(row.pending),n(row.declined)]))+
      note('Estado al actualizar el panel. Los pedidos de siete días también entran en el grupo de 24 horas.'):'')
    : '<p>Conciliación no disponible o incompleta. Revisa BSC antes de interpretar la diferencia.</p>';
  return wrap(block('Carritos con recordatorio','Actividad del período · los grupos pueden solaparse',
    table(['Acción','Registros'],[['Capturas',n(a.capture)],['Recordatorios',n(a.email)],['Reabiertos por enlace',n(a.recovered)],
      ['Con pedido vinculado',n(a.order)],['Con pago verificado',n(a.paid)],['Reabiertos y pagados',n(a.recovered_paid)]])+
      note('Un pedido detiene el recordatorio. Solo una reapertura seguida de un pago verificado acredita una recuperación. El guion indica falta de cobertura.'+
        (a.days!=null?' Días con los contadores nuevos · '+n(a.days)+'.':''))),
    block('Conciliación web de Wompi','Pedidos por fecha de creación · solo transacciones conocidas',ledger),true)+
    (a.windows?.[0]?.[0]?block('Qué pasó después de guardar la bolsa','Desde la última captura con permiso · solo registros conservados',
      table(['Plazo','Bolsas','Sin pedido vinculado','Pedido sin pago','Pagadas','Vaciadas','Seguimiento detenido','Pagaron más tarde'],
        a.windows.map((row,i)=>[['30 minutos','24 horas','7 días'][i],...row.map(n)]))+
      note('Cada fila incluye solo bolsas que cumplieron el plazo. Los pagos posteriores se solapan con los estados anteriores. Sin pedido vinculado no demuestra abandono. Se excluyen invitados sin captura y registros vencidos.')):'')+
    block('De la bolsa al pago','Usuarios de GA4 · incluye adición directa desde el catálogo',
      users?table(['Etapa','Usuarios','Sin avance observado','Avance'],['Añadieron','Iniciaron checkout','Validaron formulario','Pedido aceptado','Compra registrada'].map((label,i)=>
        [label,n(users[i]),i===4?'—':n(users[i]-users[i+1]),i===4?'—':pct(users[i+1],users[i])]))+
        note('Secuencia cerrada. Una etapa sin etiqueta, un cambio de dispositivo o la ausencia de permiso pueden cortar la secuencia.'):
        '<p>Sin recorrido medible todavía. No se calcula un porcentaje de abandono con los contadores de acciones.</p>');
}
function funnelView({ga:g,bsc:b}) {
  const a=b.actions, u=g.users;
  return metrics([['Usuarios con ficha',n(u?.[0]),'Inicio del embudo GA4'],['Llegaron al pago',n(u?.[2]),'En la misma secuencia'],
    ['Conversión',pct(u?.[3],u?.[0]),'De ficha a compra · GA4'],['Pagos web',n(b.cash.paid),'Confirmados en la tienda']])+
    wrap(block('Usuarios por paso','Embudo cerrado de GA4 · se permiten acciones intermedias',u?
      table(['Paso','Usuarios','Avance al siguiente'],stepNames.map((s,i)=>[s,n(u[i]),i===3?'—':pct(u[i+1],u[i])])):
      '<p>Google no devolvió usuarios para esta secuencia. El embudo quedará visible cuando haya datos suficientes.</p>'+
      note('El guion evita confundir un informe vacío con una conversión del 0 %.')),
      block('Acciones en la tienda','BSC · cada acción puede repetirse',bars([['Vistas de fichas',a.view_item],['Añadir al carrito',a.add_to_cart],['Inicio de pago',a.begin_checkout]])+note('Un inicio de pago puede incluir una visita con el carrito vacío.')),true)+
    conversionChecks(b,g)+paymentJourney(b.checkout)+
    block('Eventos de GA4 por dispositivo','Los recuentos de acciones pueden superar los usuarios del embudo.',
      table(['Evento','Móvil','Escritorio','Tableta','Todos'],[...funnelKeys.slice(0,3),'add_shipping_info','add_payment_info','form_validated','checkout_accepted','wompi_step','checkout_error','purchase'].map(k=>
        [k,...Object.values(g.devices).map(d=>n(d[k])),n(g.counts[k])]))+note('Un pedido aceptado por WooCommerce todavía puede quedar impagado. La columna Todos incluye otros dispositivos.'));
}
function seoView({ga:g,bsc:b}) {
  const s=g.seo,a=b.actions;
  return metrics([['Clics orgánicos',n(s?.clicks),delta(s?.clicks,s?.previous?.[0])],['Impresiones',n(s?.impressions),delta(s?.impressions,s?.previous?.[1])],
    ['CTR de Google',pct(s?.clicks,s?.impressions),'Anterior · '+pct(s?.previous?.[0],s?.previous?.[1])],
    ['Sin resultados',pct(a.search_no_results,a.search),n(a.search_no_results)+' de '+n(a.search)+' búsquedas en la tienda']])+
    wrap(block('Clics desde Google','Search Console vía GA4',s?chart(s.daily,1,'Clics'):'<p>Faltan datos de Search Console para este período.</p>'),
      block('Resultados en móvil','Solo búsqueda orgánica de Google',table(['Indicador','Móvil'],[
        ['Clics',n(s?.mobile?.[0])],['Impresiones',n(s?.mobile?.[1])],['CTR',pct(s?.mobile?.[0],s?.mobile?.[1])],
        ['Parte de los clics',pct(s?.mobile?.[0],s?.clicks)]])+note('Las fechas de Search Console siguen la hora del Pacífico. Las visitas y los clics pueden diferir.')))+
    block('Fichas con demanda y stock','Hasta diez páginas por clics e impresiones. Se omiten ofertas con alerta de marca.',
      table(['Producto','Desde · COP','Clics','Impresiones','CTR'],g.top?.map(p=>[product(p),cop(p.price),n(p.clicks),n(p.impressions),pct(p.clicks,p.impressions)]),
        'No se pudo identificar una ficha disponible en el cruce.')+note('Los clics son por página. La presentación y su precio corresponden a la oferta disponible más económica al actualizar. Verifica las variantes antes de publicar.'));
}
const promos=[['instagram','social','historia_textura','Instagram · Historia de textura'],['instagram','social','historia_tamano','Instagram · Historia de tamaño'],
  ['tiktok','social','perfil','TikTok · Perfil'],['whatsapp','messaging','asesoria','WhatsApp · Asesoría']];
function socialView({ga:g,bsc:b}) {
  return block('Adquisición y pagos por origen','GA4 agrupa por fuente de sesión. La tienda agrupa por origen del pedido.',
    table(['Origen','Sesiones GA4','Inicios de pago GA4','Compras GA4','Pedidos creados BSC','Pagados de esos pedidos'],
    Object.entries(g.channels).map(([k,v])=>[k,...v.map(n),...b.web[k].map(n)]))+
    note('Las dos últimas columnas siguen la fecha de creación y el estado actual del pedido. El cierre de Ventas usa la fecha de pago. Los enlaces sin etiquetar pueden quedar como tráfico directo u otros.'))+
    block('Campaña bsc_catalogo','Resultados de los enlaces etiquetados',
      table(['Origen','Pieza','Sesiones','Compras GA4'],g.creatives?.map(([s,c,v,p])=>[safe(s),safe(c),n(v),n(p)]),
        g.creatives?'Sin sesiones atribuidas todavía. Usa los enlaces de abajo en las publicaciones externas.':'No hay un desglose disponible de esta campaña.'))+
    block('Enlaces para redes','Confirma existencias antes de publicar. Cada enlace identifica la pieza de origen.',
      !g.top?.length?'<p>Sin fichas aptas para generar enlaces.</p>':
      '<label>Producto<select id="item">'+g.top.map((p,i)=>'<option value="'+i+'">'+safe(p.title)+'</option>').join('')+'</select></label>'+
      promos.map((p,i)=>'<div><label for="url'+i+'">'+p[3]+'</label><div class="copy"><input readonly id="url'+i+'"><button type="button" data-copy="'+i+'">Copiar</button></div></div>').join('')+
      '<p role="status" id="copymsg"></p>');
}
function productRows(records) {
  const term=$('#find').value.trim().toLowerCase(),filter=$('#stock').value;
  const list=records.filter(([name,stock,views,added,paid])=>name.toLowerCase().includes(term)&&(
    filter==='all'||filter==='out'&&stock!==null&&stock<=0||filter==='interest'&&views>0&&stock>0&&!paid||filter==='sold'&&paid>0));
  $('#matches').textContent=n(list.length)+' productos por vistas';
  $('#rows').innerHTML=table(['Producto','Stock actual','Vistas','Unidades añadidas','Unidades web pagadas'],
    list.map(([name,stock,v,a,s])=>[safe(name),stock==null?'—':stock<=0?badge('Agotado',true):n(stock),n(v),n(a),n(s)]),'Sin coincidencias. Prueba otro filtro.');
}
function productsView({bsc:b}) {
  const s=data.stock,c=data.catalog;
  return metrics([['Ofertas en stock',n(c?.live),'De '+n(c?.count)+' en el catálogo para Google'],['Stock bajo',n(s?.low),'De 1 a 5 unidades · BSC'],
    ['Agotados',n(s?.out),'Productos en BSC'],['Marcas por revisar',n(c?.reviews.length),'Ofertas con indicios de error']])+
    block('Demanda por producto','Acciones del período y existencias al actualizar. Una ficha puede incluir varias ofertas.',b.products?
      '<div class="row"><input type="search" id="find" aria-label="Buscar producto" placeholder="Buscar producto"><select id="stock" aria-label="Filtrar inventario"><option value="all">Todos los productos</option><option value="interest">Con vistas y stock, sin ventas web</option><option value="sold">Con ventas web</option><option value="out">Agotados</option></select><small id="matches"></small></div><br><div id="rows"></div>'+
      note('Las unidades siguen la fecha de pago. El guion indica falta de stock verificable o de ficha actual.'):'<p>El cruce de inventario está incompleto. Se omitieron las filas parciales.</p>')+
    block('Calidad del catálogo para Google','Los datos proceden del archivo público de la tienda.',c?
      table(['Ficha','Marca que debe comprobarse'],c.reviews.map(p=>[product(p),safe(p.review)]),'No se detectaron alertas de marca.')+
      note(n(c.noId)+' ofertas sin GTIN ni MPN. Comprueba las marcas y los identificadores en el envase. El cruce de nombres es orientativo. Solo '+link('https://merchants.google.com/','Merchant Center')+' confirma las aprobaciones.'):'<p>Catálogo sin respuesta verificable.</p>');
}
function paymentCoverage(cash,g) {
  const t=data.pulse, period=cash.delivery, now=t.cash.delivery;
  const reasons={accepted:'Respuesta correcta del servidor de Google (HTTP 2xx)',
    no_consent:'Sin permiso de analítica',revoked:'Permiso retirado',no_receipt:'Falta el comprobante de permiso',
    no_client:'Sin identificador de Google',no_stream:'Flujo sin configurar',storage_error:'Error al guardar el contexto',
    ineligible:'Permiso o configuración sin vigencia',unverified:'Envío sin confirmar',
    unconfirmed:'Respuesta incierta',no_context:'Sin contexto ni motivo registrado'};
  const rows=[['<strong>Pagos web verificados</strong>',n(cash.paid),n(t.cash.paid)]];
  for (const [key,label] of Object.entries(reasons)) {
    if (period?.[key] || now?.[key] || (key==='accepted' && (period || now))) rows.push([label,n(period?.[key]),n(now?.[key])]);
  }
  rows.push(['<strong>Compras en los informes de GA4</strong>',n(g.counts.purchase),n(t.counts.purchase)]);
  return block('Del pago a Google Analytics','WooCommerce · cobros por fecha de pago y estado del envío al actualizar',
    table(['Etapa o motivo','Período',date(data.today)],rows)+
    note((!period || !now?'Desglose de servidor pendiente para uno o ambos cortes. ':'')+
      'El envío por servidor se incorporó el 29 de diciembre de 2026. HTTP 2xx indica recepción. GA4 puede tardar en procesar los eventos. '+
      link('https://bubblesskincare.com/wp-admin/admin.php?page=bsc-conversion&range=today','Ver el informe privado de hoy')));
}
function interactionDetails(g) {
  const rows=g.interactions||[];
  const labels={cta_visible:'Botón visible',cta_click:'Activación',cart_feedback:'Respuesta de bolsa',
    checkout_section:'Bloque de pago',shipping_quote:'Cotización',action_timing:'Tiempo de respuesta',
    ui_friction:'Fricción',section_visible:'Sección visible',step_duration:'Tiempo activo',web_vital:'Rendimiento',
    nav_select:'Navegación',search_submit:'Búsqueda',search_response:'Sugerencias',product_details_open:'Detalle abierto',
    cart_quantity_change:'Cantidad',checkout_field_error:'Error de campo',checkout_retry:'Reintento',
    wompi_load:'Carga de Wompi',wompi_action:'Acción en Wompi',checkout_resume:'Regreso al pago'};
  const phases={wompi_opening:'Apertura solicitada',wompi_waiting:'En espera',wompi_web_checkout:'Paso a web externa',
    wompi_closed:'Cierre observado',wompi_return:'Retorno observado',wompi_check_status:'Consulta ofrecida'};
  return block('Interacciones y tiempo','Categorías permitidas · eventos y usuarios con permiso',
    table(['Señal','Control o etapa','Resultado','Eventos','Usuarios'],rows.map(([name,slot,kind,total,users])=>
      [safe(labels[name]||name),safe(slot),safe(kind),n(total),n(users)]),'Sin señales clasificadas para este período. La instrumentación nueva no reconstruye visitas anteriores.')+
    note('La visibilidad estima exposición. Un clic rápido también acredita exposición. Los tiempos activos excluyen la pestaña oculta. Los usuarios de filas diferentes se pueden repetir.'))+
    block('Actividad del módulo de pago','GA4 · señales de navegador, independientes de la aprobación bancaria',
    table(['Estado observado','Veces'],g.details.filter(([e])=>e==='wompi_step').map(([,s,v])=>[safe(phases[s]||s),n(v)]),'Sin estados observados en este corte.'));
}
function healthView({ga:g,bsc:b}) {
  const today=data.pulse.counts;
  return paymentCoverage(b.cash,g)+wrap(block('Disponibilidad al actualizar','Lectura pública desde este equipo',table(['Página','HTML con fichas','Tiempo'],data.checks.map(c=>[safe(c.name),badge(c.ok?'Detectado':'Revisar',!c.ok),c.ms==null?'—':n(c.ms)+' ms']))+
      note('Tiempo de descarga del HTML. El monitor de Google ejecuta su propia comprobación cada 15 minutos. Este panel no consulta el registro de ese monitor.')),
    block('Fricción detectada','GA4 · durante el período',table(['Evento','Veces'],['search_suggestions_error','catalog_load_error','cart_add_error','checkout_error'].map(k=>[k,n(g.counts[k])]))+
      note(link('https://pagespeed.web.dev/analysis?url=https%3A%2F%2Fbubblesskincare.com%2F','Medir rendimiento en PageSpeed'))),true)+
    interactionDetails(g)+block('Detalle de los eventos','Parámetros permitidos de bsc_detail, placement y checkout_stage',
      table(['Evento','Detalle','Veces'],g.details.map(([e,d,v])=>[safe(e),safe(d),n(v)]),'GA4 aún no envió detalles clasificados para este corte.'))+
    block('Cobertura de la medición','Comparación de actividad registrada. Hoy es provisional.',
      table(['Evento','Período',date(data.today)],Object.entries(g.counts).map(([k,v])=>[safe(k),n(v),n(today[k])]))+
      note('Un cero indica que GA4 no reportó eventos. Revisa la fecha de publicación de las etiquetas, el consentimiento y los retrasos de procesamiento. back_in_stock_request indica un clic de intención. Puede coincidir con whatsapp_click.'));
}
function diagnosisView({ga:g,bsc:b,range}) {
  const list=[],c=data.catalog,a=b.actions,s=g.seo;
  const add=(tag,title,text,to,warn=true)=>list.push('<div class="action">'+badge(tag,warn)+'<div><h3>'+safe(title)+'</h3><p>'+safe(text)+'</p><p><a href="#'+to+'">Ver datos →</a></p></div></div>');
  if(data.checks.some(x=>!x.ok)) add('Prioridad alta','Hay una página sin fichas verificables','Comprueba la tienda desde el móvil. Puede ser un error de carga, un bloqueo o un cambio en la plantilla.','observabilidad');
  if(b.cash.paid!==g.counts.purchase) add('Medición',n(b.cash.paid)+' pagos web y '+n(g.counts.purchase)+' eventos de compra',
    range.end_date<'2026-12-29'?'Este corte es anterior al envío por servidor. Conserva WooCommerce como fuente de ventas y comprueba los próximos pagos con permiso.':
    'Compara el permiso, la entrega por servidor y las compras de GA4. Revisa los pagos con error técnico antes de atribuir la diferencia a abandonos.','observabilidad');
  const d=data.pulse.cash.delivery;
  const w=b.checkout?.wompi;
  const gateway=b.gateway;
  if(gateway?.result.no_id) add('Pago sin referencia',n(gateway.result.no_id)+' de '+n(gateway.orders)+' pedidos web sin transacción conocida',
    'Comprueba si se preparó la página, si el módulo cargó y si Wompi devolvió un resultado. Un pedido sin referencia puede necesitar conciliación.','embudo');
  if(w && (w.failed || w.cancelled || w.expired)) add('Wompi',n(w.failed)+' fallidos y '+n(w.cancelled+w.expired)+' cancelados o vencidos',
    'Comprueba en móvil si abre la pasarela. Revisa el estado de cada intento antes de proponer un nuevo cobro.','embudo');
  if(d && (d.no_receipt || d.no_stream || d.storage_error || d.no_client)) add('Hoy','Revisar la captura de datos del pago',
    'Hay '+n(d.no_receipt+d.no_stream+d.storage_error+d.no_client)+' pagos con datos incompletos. Consulta el desglose para localizar el paso que falló.','observabilidad');
  if(!g.users) add('Cobertura','Sin secuencia de usuarios en GA4','Confirma que una visita consentida emita view_item, add_to_cart y begin_checkout. Evita calcular el abandono con recuentos de acciones.','embudo');
  else {
    const rates=g.users.slice(0,-1).map((v,i)=>v?(v-g.users[i+1])/v:0),idx=rates.indexOf(Math.max(...rates));
    if(rates[idx]) add('Embudo','Mayor caída después de «'+stepNames[idx]+'»',n(g.users[idx]-g.users[idx+1])+' usuarios no llegaron al siguiente paso. Verifica la experiencia en móvil y la medición.','embudo');
  }
  const issues=['search_suggestions_error','cart_add_error','catalog_load_error','checkout_error'].filter(k=>g.counts[k]);
  if(issues.length) add('Errores','GA4 registró fallos en el recorrido',issues.map(k=>k+' · '+n(g.counts[k])).join(' / '),'observabilidad');
  if(a.search_no_results) add('Búsqueda',pct(a.search_no_results,a.search)+' de búsquedas internas sin resultados',
    'Revisa en BSC las consultas frecuentes. Prueba sinónimos y errores de escritura antes de impulsar una categoría.','seo');
  if(c?.reviews.length) add('Catálogo',n(c.reviews.length)+' ofertas requieren verificar la marca','Coteja el nombre del producto y el fabricante con el envase antes de modificar o promocionar estas fichas.','productos');
  if(s?.previous && s.previous[1] && s.impressions && s.clicks/s.impressions<s.previous[0]/s.previous[1])
    add('SEO','El CTR bajó de '+pct(...s.previous)+' a '+pct(s.clicks,s.impressions),'Compara las consultas y páginas con muchas impresiones en Search Console. Verifica la intención de compra y revisa títulos y descripciones.','seo');
  const best=b.products?.find(r=>r[1]>0&&r[2]>0&&!r[4]);
  if(best) add('Producto',best[0],n(best[2])+' vistas y ninguna unidad web pagada. Revisa precio, fotos, disponibilidad de variantes y coste de envío.','productos',false);
  if(!g.creatives?.length) add('Redes','Identifica qué pieza genera visitas','Etiqueta enlaces de historias, perfil y asesoría. Compara sesiones y compras después de publicar.','redes',false);
  return block('Acciones sugeridas','Estas reglas usan el período elegido. Las señales orientan la revisión y no demuestran la causa.',list.join('')||'<p>No se detectaron incidencias con las reglas actuales.</p>')+
    block('Fuentes y cobertura','Corte generado por código en este equipo',table(['Fuente','Alcance'],[['Google Analytics MCP','GA4 · solo lectura'],['Search Console','Vinculación de GA4'],['WooCommerce','Pagos y actividad web'],['Catálogo público','Disponibilidad publicada'],['Merchant Center','Sin acceso a aprobaciones']])+
      note('El reporte conserva la última lectura válida si falla una fuente principal. Los cortes terminan tres días antes de hoy para dejar dos días completos de procesamiento.'));
}
function bind(p) {
  if($('#find')) {
    const refresh=()=>productRows(p.bsc.products);
    $('#find').oninput=refresh;
    $('#stock').onchange=refresh;
    refresh();
  }
  if($('#item')) {
    $('#item').onchange=()=>{
      $('#copymsg').textContent='';
      const path=p.ga.top[Number($('#item').value)].path;
      promos.forEach(([source,medium,content],i)=>{
        const url=new URL('https://bubblesskincare.com'+path);
        url.search=new URLSearchParams({utm_source:source,utm_medium:medium,utm_campaign:'bsc_catalogo',utm_content:content});
        $('#url'+i).value=url.href;
      });
    };
    $('#item').onchange();
    document.querySelectorAll('[data-copy]').forEach(btn=>btn.onclick=async()=>{
      const field=$('#url'+btn.dataset.copy);
      const status=$('#copymsg');
      field.select();
      try { await navigator.clipboard.writeText(field.value); status.textContent='Enlace copiado.'; }
      catch { status.textContent='Usa Ctrl+C para copiar la selección.'; }
    });
  }
}
function render() {
  const p=data.periods.find(r=>r.days===days);
  const [key,label,,view]=sections.find(r=>r[0]===location.hash.slice(1))||sections[0];
  document.querySelectorAll('nav a').forEach(a=>a.hash==='#'+key?a.setAttribute('aria-current','page'):a.removeAttribute('aria-current'));
  document.querySelectorAll('[data-days]').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.days)===days)));
  $('h1').textContent=label;
  $('#period').textContent=rangeLabel(p.range)+'   ·   Anterior '+rangeLabel(p.prior);
  $('#content').innerHTML=view(p);
  $('#foot').textContent='Bubbles Skin Care · Uso interno · COP · Hora de Bogotá · Datos agregados. El guion indica información no disponible o un cálculo sin base.';
  const gaps=[...p.ga.gaps];
  if(!p.bsc.products||!data.stock) gaps.push('Inventario parcial.');
  if(!data.catalog) gaps.push('Falta el catálogo para Google.');
  if(Date.now()-Date.parse(data.generatedAt)>36*3600000) gaps.push('Este corte tiene más de 36 horas. Revisa la tarea de Windows y vuelve a abrir el archivo.');
  $('#notice').innerHTML=gaps.length?'<div class="strip warn">'+safe(gaps.join(' · '))+'</div>':'';
  bind(p);
  window.scrollTo(0,0);
}
$('nav').innerHTML=sections.map(([id,title,d])=>'<a href="#'+id+'"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="'+d+'"/></svg>'+title+'</a>').join('');
$('#stamp').textContent='Actualizado el '+new Date(data.generatedAt).toLocaleString('es-CO',{timeZone:'America/Bogota',dateStyle:'medium',timeStyle:'short'})+' · Bogotá';
$('#print').onclick=()=>window.print();
document.querySelectorAll('[data-days]').forEach(b=>b.onclick=()=>{days=Number(b.dataset.days);render();});
window.addEventListener('hashchange',render);
render();

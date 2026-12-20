# BSC Chat · Roadmap a producción

Revisión del 20 de diciembre de 2026 sobre `MVP2` (`74af05c`). Su meta es el producto completo y no el MVP: un módulo que las asesoras usan a diario sin fricción, que vende y hace seguimiento solo, y que se puede operar y auditar en producción.

[Roadmap original](ROADMAP.md) · [Diagnóstico de UI y rendimiento](DIAGNOSTICO-UX.md) · [Contrato de la app](APP.md) · [Cómo probar en local](../PROBAR-LOCAL.md)

## 1. Dónde estamos

- **Fichas:** 181 de 189 cerradas en local, en simulación. La suite PHP pasa 158 de 158. Hay 89 rutas REST activas en `bsc.local`.
- **Lo que funciona de punta a punta en local:**
  - el chat web con el asistente simulado;
  - la bandeja de asesoras y la cotización, el enlace de pago y el pago simulado;
  - la guía, la entrega y la consulta del pedido;
  - las campañas (borrador, audiencia, calendario, resultados), los reportes, la demanda y las automatizaciones (lista);
  - talleres, puntos y extensiones detrás de banderas.
- **Lo construido sin conectar:** el envío de casi todo el seguimiento (carrito, recompra, posventa, cumpleaños, secuencias, avisos de producto). El dominio está probado, pero falta el adaptador de datos de contacto y algunas decisiones de negocio.
- **Lo que necesita cuentas reales:** 8 fichas (IA10, IA11, IA22, IA24, QA02, QA05, QA06, POS06).
- **Calidad:** todo se hizo en modo rápido. El coordinador verificó cada ficha, pero no hubo revisor independiente, así que la revisión especializada está pendiente.
- **Experiencia:** el [diagnóstico del 20 de diciembre](DIAGNOSTICO-UX.md) encontró que la app se siente lenta y confusa por causas concretas y corregibles. No hace falta rehacerla.

## 2. Cómo se ordena

Hay siete fases. Las fases A a C se hacen en local y no dependen de nadie. La fase D son tus decisiones. Las fases E a G necesitan cuentas, staging y un piloto.

| Fase | Qué entrega | Depende de | Esfuerzo |
|---|---|---|---|
| A. Experiencia y rendimiento | La app se ve terminada, carga rápido y se entiende sin ayuda | Nada | 3 a 4 días |
| B. Conectar lo construido | Seguimiento, campañas, talleres, puntos y reportes funcionando de verdad en simulación | D, en parte | 3 a 4 días |
| C. Robustez | Seguridad, datos, migraciones y observabilidad listas para producción | Nada | 2 a 3 días |
| D. Decisiones de negocio | Reglas confirmadas por BSC | Tú | Una sesión |
| E. Cuentas reales | IA, Meta, Wompi y transportadoras en modo de pruebas | Cuentas | 2 a 3 días |
| F. Revisión y staging | Revisión especializada, staging saneado y ensayo de carga real | A a E | 3 a 4 días |
| G. Lanzamiento gradual | Piloto interno, luego web, WhatsApp y campañas | F | 3 a 4 semanas de calendario |

El esfuerzo es de trabajo con agentes, no de calendario. La fase G se mide en semanas porque depende de observar a clientas reales.

## 3. Fase A · Experiencia, diseño y rendimiento

El objetivo es que una asesora nueva entienda cada pantalla en cinco segundos, que nada parpadee y que la app responda en menos de un segundo. Se apoya en el [diagnóstico](DIAGNOSTICO-UX.md) y en las guías de diseño (Google modern-web-guidance, Impeccable, UI UX Pro Max, design-taste y ux-writing). La identidad visual actual se conserva: la paleta, la tipografía del sistema y el tono de BSC.

### A1. Arreglos que se notan de inmediato

| Ficha | Qué resuelve | Evidencia |
|---|---|---|
| **UX01** · Foco y carga sin saltos | El recuadro que aparece en los títulos («Seguimiento» como caja de texto) es el foco del `h1` al cambiar de sección: va con `:focus-visible` y sin contorno para el foco programático. Una carcasa del mismo tamaño reemplaza la caja «Cargando Chat BSC…». El botón del bot reserva su ancho y no dice «Pausar» antes de saber el estado. | Diagnóstico, hallazgos 1 y 2. Aparece en las 14 secciones. El CLS en móvil es 0,06. |
| **UX02** · Controles que parecen controles | Los selectores recuperan su flecha y su borde, y las etiquetas «Canal» y «Estado» se ven. Los campos miden lo mismo en toda la app (44 px). Hay un solo botón principal (color, peso y radio). | Hallazgos 3 y 9. Hay 30 selectores sin flecha y campos de 40, 44 y 48 px. |
| **PERF01** · Quitar lo que la app no usa | Se desencolan el editor de bloques, la paleta de comandos y los datos del núcleo en la pantalla de la app. | Hallazgo 6. El JS pasa de 1.277 KB a unos 300 KB; el CPU de script, de 260 a 80 ms; la memoria, de 19,8 a 5,9 MB. |
| **PERF02** · Sondeos baratos | `ETag` y `304` en las rutas que se consultan seguido. Un solo pulso (`control` + `threads`) en lugar de dos. El sondeo se detiene con la pestaña oculta y espacia los intervalos cuando no hay cambios. | Hallazgo 4. Hay unas 20 llamadas por minuto y sección, de unos 200 ms cada una. |
| **BLD01** · Que `npm run lint` pase | Los retoques a mano de `admin/bsc-products.css` y `bsc-showroom.css` vuelven a su SCSS, y los 4 CSS sin entrada Sass se registran. Queda un único `npm run check` que compila y valida todo. | Hallazgo 10. Seis errores ajenos a la app rompen el lint. Ejecutar `compile:css` hoy borraría esos retoques. |

### A2. Sistema de diseño

| Ficha | Qué resuelve |
|---|---|
| **UX03** · Tokens y componentes | Una escala de espaciado, una escala tipográfica en `rem`, radios, sombras y colores como tokens, sin valores sueltos. Componentes únicos en `app/src/ui/`: `Button`, `Field`, `Select`, `Card`, `Table`, `Notice`, `Empty`, `Skeleton`, `Badge` y `Stat`. Cada sección usa solo esos componentes. |
| **UX04** · Partir `app.scss` | Las 4.333 líneas se reparten en parciales: tokens, base, componentes y una por sección. Se borran los estilos muertos que dejaron las pantallas PHP retiradas. |
| **UX05** · Carga con esqueletos | Cada sección pinta su esqueleto con la forma real del contenido (`aria-busy`, sin cambios de altura, animación solo si el usuario no pidió reducir el movimiento). Al volver a una sección se muestra lo último que se vio mientras se actualiza. |

### A3. Navegación y lenguaje

| Ficha | Qué resuelve |
|---|---|
| **UX06** · Navegación de dos niveles | Hoy hay tres niveles y nombres repetidos: «Seguimiento» aparece cuatro veces en 300 px, y hay dos «Personalidad». Se reorganiza en sección y pestaña, con nombres únicos. En móvil, la cabecera y los selectores pasan de ocupar 505 px a menos de 150 px. |
| **UX07** · Lenguaje de tienda, no de sistema | Se quita la jerga: «404», «ruta no disponible», «Webhook», «token», `BSC_CHAT_*_KEY`, rutas de disco, «hechos asentados», «episodios», «ROAS» sin explicar y «Contacto 1b26b5af». Cada error dice qué pasó y qué hacer. Los avisos se agrupan en uno solo con su acción. La guía de voz y tono se escribe a partir de ux-writing. |
| **UX08** · Cada pantalla dice para qué sirve | Una línea de propósito bajo cada título. Los vacíos llevan una siguiente acción. En Inicio va una lista de puesta en marcha: conectar canales, cargar el conocimiento, revisar la personalidad, probar en el campo de pruebas y activar. Hay ayuda contextual donde hoy hay dudas: autonomía, topes y grupo de control. |
| **UX09** · Pantallas largas en pasos | Privacidad mide 12.908 px en móvil y se divide en pestañas o pasos. Lo mismo para Conocimiento, Playbook y el Constructor de campañas, que tienen más de 450 líneas cada uno. |
| **UX10** · Bandeja de asesoras de primer nivel | Es la pantalla que más se usa. Lleva atajos de teclado, filtros guardados, vista previa del hilo, respuesta sugerida editable, indicador de quién atiende y contador de espera. La meta es abrir, leer y responder en tres acciones. |

### A4. Verificación de la fase

| Ficha | Qué resuelve |
|---|---|
| **UX11** · Auditoría de diseño y accesibilidad | `npx impeccable detect`, `npx modern-web-guidance legacy-scan` y axe sobre las 15 secciones. Contraste de 4,5:1, foco visible, teclado completo y lectores de pantalla. Revisión a 375, 768, 1024 y 1440 px, y con zoom del 200 %. |
| **QA08** · Regresión visual | Capturas de referencia por sección y tamaño. Un cambio visual sin aprobar hace fallar la prueba. |

Criterio de salida de la fase A:
- tiempo hasta contenido útil menor de 1 s con la caché caliente;
- cero recuadros o parpadeos al navegar;
- `npm run check` en verde;
- cinco personas nuevas completan cinco tareas sin preguntar.

## 4. Fase B · Conectar lo construido

| Ficha | Qué resuelve | Desbloquea |
|---|---|---|
| **CNX01** · Datos de contacto y agenda | El adaptador real de `ContactFacts` (consentimientos, canal, última compra y cumpleaños desde WooCommerce y el tema). Los propósitos propios en la agenda: campaña, posventa, recompra, taller y segundo recordatorio. El despachador de trabajos retenidos. La clave de la automatización en cada trabajo. | OUT04 a OUT08, MKT02, MKT05, MKT08, NEG04, NEG08 y POS03 |
| **CNX02** · Campañas completas | Estado pausada, editar, duplicar y archivar. Envío de prueba al propio teléfono y costo estimado antes de programar. El árbitro de topes (MKT10) antes de agendar. La oferta (MKT12) con su candado. El enlace de baja y el envoltorio de correo de campaña. | ADM16 y ADM17 completos, y MKT11 |
| **CNX03** · Talleres de punta a punta | Copiar el hilo al pedido. La lista de espera y el recordatorio (TAL03). La asistencia por QR con su tabla de clave única (TAL04). Un solo canal por aviso. Un barrido de avisos pendientes. | TAL02 a TAL04 |
| **CNX04** · Posventa y fidelización | La guía de uso y la reseña (POS03). El piloto de transportadora (POS04). El paso «Entregado» en la barra de progreso del tema (POS05). Los puntos, regalos y recomendaciones (CRM02 y CRM03). El cierre conversacional (SALE08). | Posventa completa |
| **CNX05** · Reportes que faltan | Las rutas de retención (BI12), preguntas sobre datos (BI13) y resumen diario. Nombres de producto en lugar de números. Conciliación con la muestra de `analytics/demo.php`. | BI11, BI12, BI13 y NEG09 completos |
| **CNX06** · Avisos al equipo | El service worker, push con claves cifradas (QA07-H01), el resumen programado y avisos de hilo sin dueño o espera larga. | ADM con notificaciones |
| **CNX07** · Errores legibles en la app | `api.js` conserva el código HTTP. Con eso la app distingue «sin conexión», «sin permiso», «no existe» y «el servidor falló», y muestra el texto de UX07. | Toda la app |

Criterio de salida: con las banderas encendidas en local, cada automatización muestra en Seguimiento los mensajes que enviaría, a quién y por qué, o el motivo exacto por el que no envía.

## 5. Fase C · Robustez para producción

| Ficha | Qué resuelve |
|---|---|
| **SEC01** · Hallazgos de permisos | QA07-H04 (el carrito de un hilo pide permiso de venta), H01 (suscripciones push cifradas), H02 (permiso antes que existencia) y H03 (pertenencia de equipo por persona, antes del segundo equipo). |
| **SEC02** · Secretos y claves | Claves fuera del webroot en producción, rotación documentada y ninguna ruta de disco visible en la interfaz. Rotar la clave de Gemini del `wp-config.php` local. Auditoría de dependencias. |
| **DB05** · Migraciones que alteran tablas | Hoy `Schema` solo crea tablas. Hace falta un mecanismo versionado para agregar índices y columnas a tablas existentes. Primer uso: `jobs(ref_id, state)`, más las consultas de `OperationsRecovery` y `WooOrders`. |
| **OPS07** · Operación observable | Logs estructurados sin datos personales. Panel de salud con la edad de la cola, los fallos del proveedor y los envíos bloqueados. Alertas. Cron real del servidor en lugar de WP-Cron, y `fastcgi_finish_request` para no alargar las respuestas. |
| **OPS08** · Respaldo y apagado | Respaldo y restauración ensayados en el servidor real. Runbook de apagado por bandera y de reversión sin pérdida de datos. |
| **A11Y01** · WCAG 2.2 AA | La revisión completa del widget de la tienda y del panel, más allá de la auditoría de UX11. |

## 6. Fase D · Decisiones de negocio

Sin estas respuestas el seguimiento no envía nada. Las propuestas están entre paréntesis; si te sirven, basta con confirmarlas.

1. **Entregas:** días por transportadora, umbral de envío gratis, regla de anticipo, ventana para confirmar contraentrega (24 h) y qué hacer cuando un pedido no se entrega.
2. **Carrito y recordatorios:** espera del carrito abandonado (60 min), segundo recordatorio con cupón (porcentaje, tope y periodo) y qué pasa si el tope semanal bloquea un aviso (se pospone, no se pierde).
3. **Avisos de producto:** marcar como avisado antes o después de que se confirme el envío (después: puede haber un duplicado pero nunca se pierde un aviso).
4. **Cupones y descuentos:** topes por cupón y por periodo, quién aprueba, si una oferta vencida se cotiza a precio normal (no), vigencia por defecto de una campaña (3 días) y gracia (30 días).
5. **Cumpleaños:** separar el cupón del correo, el 29 de febrero (se celebra el 28) y el consentimiento del correo del tema.
6. **Fidelización:** programa de referidas, vencimiento de puntos, fechas del Día sin IVA y del aniversario de BSC.
7. **Canales:** qué cuenta como autorización de correo, si un fallo de WhatsApp pasa a correo, y elegir un solo canal por aviso para evitar duplicados con los correos del tema.
8. **Talleres:** un pago tardío que deja dos cobros para una sola plaza (reembolso automático o asesora).
9. **Datos y reportes:** qué es una clienta vinculada (cuenta verificada), grupo mínimo para mostrar cifras (5), y GA4 frente a Meta en los pedidos del chat pagados en la página de pago.
10. **Asistente:** política de textos fijos del asistente y temas que siempre pasan a una asesora.

## 7. Fase E · Cuentas reales en modo de pruebas

| Ficha | Necesita |
|---|---|
| IA10 · DeepSeek real | La clave en Ajustes → Proveedores |
| IA24 · Transcripción de voz real | La clave de OpenAI o del proveedor elegido |
| IA22 · Producto por foto | Un proveedor con visión |
| IA11 · Corpus de objeciones | Conversaciones reales anonimizadas, después del piloto interno |
| QA02 · Meta de pruebas | Cuenta de desarrollador de Meta, número de prueba de WhatsApp e Instagram de prueba |
| QA06 · Wompi de pruebas | Llaves sandbox de Wompi y conciliación con Meta |
| POS06 · Transportadora | Credenciales de prueba de Envía e Interrapidísimo |
| QA05 · Paquete y publicación | Lista de verificación de despliegue (`DEPLOYMENT.md`) |
| **CNX08** · Plantillas de Meta reales (nueva) | El adaptador real de `TemplateStore`: un nombre duplicado cuenta como éxito y se sincroniza el estado de aprobación |
| **CNX09** · Medición real (nueva) | GA4 y Meta Ads con la conciliación de BI09, más el gasto por anuncio para el ROAS |

## 8. Fase F · Revisión y staging

| Ficha | Qué resuelve |
|---|---|
| **REV01** · Revisión especializada | Una revisión independiente de las fichas hechas en modo rápido, por límite de confianza: pagos y libro (PAY y SALE), permisos y privacidad, concurrencia y cola, IA y textos fijos, y correo y consentimiento. Cada hallazgo se corrige o se acepta por escrito. |
| **STG01** · Staging saneado | Copia de producción con correos y teléfonos de clientas reemplazados. El mismo servidor y PHP que producción. Las protecciones del plugin de seguridad local se llevan a staging. |
| **QA09** · Carga real en staging | Las mismas pruebas de QA04, ahora con WooCommerce, en Linux y con dos asesoras reales. Objetivos: acuse p95 menor de 1 s y la caja sin degradarse más de un 10 %. |
| **QA10** · Recorridos por rol | Pruebas de navegador para clienta, asesora, supervisora y administradora con datos de staging, que corren antes de cada despliegue. |

## 9. Fase G · Lanzamiento gradual

| Ficha | Etapa | Criterio para pasar a la siguiente |
|---|---|---|
| **LAN01** · Capacitación | Guía de uso dentro de la app y una sesión con las asesoras | Cada asesora completa el recorrido de prueba |
| **LAN02** · Piloto interno | Una semana con el bot solo en borrador: propone y la asesora aprueba | Más del 80 % de los borradores se aprueban sin cambios grandes y no hay errores de precio ni de stock |
| **LAN03** · Chat web al 10 % | Una de cada diez visitas ve el chat | Conversión igual o mayor sin el chat, y cero quejas de salud o precio |
| **LAN04** · Chat web al 100 % y WhatsApp | Todos los canales con atención asistida | Tiempo de primera respuesta menor de 1 min y la tienda intacta si se apaga el chat |
| **LAN05** · Seguimiento automático | Carrito, posventa y recompra, uno por uno | Tasa de bajas menor del 1 % por envío |
| **LAN06** · Campañas | La primera campaña con grupo de control | Resultado medible frente al control |

## 10. Después del lanzamiento: lo que lo haría excelente

Son fichas propuestas que no bloquean el lanzamiento. Se ordenan con datos del piloto.

- **Copiloto de la asesora:** respuesta sugerida en vivo, resumen del hilo al abrirlo y la siguiente mejor acción (ofrecer muestra, recordar el carrito).
- **Búsqueda y comandos:** `Ctrl+K` dentro de la app para buscar clientas, pedidos y productos.
- **Ficha de clienta compartida:** tipo de piel, preferencias, notas del equipo y etiquetas manuales que alimentan segmentos.
- **Diagnóstico de piel conversacional:** un cuestionario corto en el chat que arma una rutina con productos en stock.
- **Catálogo visual en el chat:** tarjetas con foto, variante y botón de agregar, y el carrito visible en la conversación.
- **Encuesta corta después de cada chat:** la satisfacción aparece en los reportes de atención.
- **Tiempo real:** SSE o WebSocket para la bandeja en lugar de sondeos, cuando el servidor lo permita.
- **Turnos y SLA por equipo:** asignación por horario, espera máxima y escalamiento.
- **Pruebas A/B de guiones automáticas:** a partir de BI12, con parada cuando el resultado sea concluyente.
- **App instalable para asesoras:** PWA con notificaciones y la bandeja en el celular.

## 11. Orden recomendado

1. **Ya:** fase A1 (UX01, UX02, PERF01, PERF02, BLD01). Es lo que más se nota y no depende de nadie.
2. **En paralelo:** tú respondes la fase D.
3. **Después:** el resto de la fase A, luego las fases B y C.
4. **Con las cuentas:** la fase E.
5. **Al final:** las fases F y G.

Las fichas nuevas se agregan a `backlog.json` y al tablero cuando se aprueben, con la numeración de este documento.

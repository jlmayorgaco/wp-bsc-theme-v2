# Chat BSC · Revisión de bandeja y venta

**Decisión recomendada.** Seguir con el módulo PHP de WordPress y la aplicación React. La siguiente demostración debe probar que una asesora encuentra un chat, toma el control, responde sin duplicar al bot y vende dos productos con una sola confirmación de pago. Mantener campañas y automatizaciones fuera de su espacio de atención. [Orden de trabajo y criterios de salida](../plan/ROADMAP-PRODUCCION.md#11-orden-de-ejecución-recalibrado).

## 1. Qué cambió y cuánto confiar en ello

Revisé la rama `MVP2` desde el árbol de la ola 8 `d3db4bcfa468f6ec4b0509751f68011f8f01e6fb` hasta `74af05c`. En el código de servidor de `plugins/bsc-chat/src` cambiaron 292 archivos, con 76.145 líneas agregadas y 273 eliminadas. En `plugins/bsc-chat/app/src` se agregaron 38 archivos y 10.602 líneas. La magnitud explica por qué la integración necesita revisión. Git permite atribuir entregas a commits, pero no identificar con certeza qué asistente escribió cada línea.

El tablero registra **181 de 189 fichas cerradas** en 29 olas. H6 llegó a 31/31 y H7 a 14/16. El roadmap histórico todavía describía 62 fichas y un módulo sin conectar. El commit posterior `d0be473` añade un [diagnóstico en Local](../historico/DIAGNOSTICO-UX.md) y el inventario de producción. Esta revisión cruza esos documentos con las pruebas descritas abajo. Los cambios de código que continuaban en paralelo quedan fuera de las cifras base.

| Entrega observada | Lo que conservaría | Qué falta para considerarla operativa |
|---|---|---|
| Aplicación integrada en wp-admin, APP01–06 | Una sesión WordPress, roles, bandeja, notas, bolsa y estados de entrega. La base visual rosa, blanca y carbón es reconocible. | Que el hilo conserve espacio y las acciones reflejen los permisos reales. Una asesora necesita resolver un caso sin recorrer la configuración. |
| Integración de módulos `8b12aaf`, `46280c6`, automatizaciones `cc3aeba`, informes `3079855` | Separación entre casos de uso y adaptadores, banderas por capacidad, hechos de venta y seguimiento. | Algunas pantallas tienen más alcance que sus adaptadores. Hacer visible si cada función está en simulación, desconectada, en ensayo, pausada o verificada. |
| Compra de ensayo `0878d8a` y eventos del tema | Cotización versionada, validación de existencias, idempotencia, tratamiento de entrega incierta y ganchos de pago, guía y dirección. | Ejecutar una compra por el checkout real de pruebas. La guía local usa órdenes CLI para simular pasos. Ver la pantalla de pago o leer «ya pagué» no demuestra que se haya cobrado. |
| Carga `3ed16ab` y permisos `36363e1` | Corregir contención y reintentos y ensayar permisos con una matriz por rol fue útil. | [QA04](QA04.md) usó PHP CLI y MySQL sin WordPress ni Woo. [QA07](QA07.md) dejó cuatro hallazgos abiertos. Revalidar sobre el paquete que se vaya a pilotar. |

## 2. El trabajo que la interfaz está dificultando

La prueba abrió el hilo asignado a Daniela, con tres mensajes de ensayo, una entrega sin confirmar y dos artículos. A 1366 × 768 la asesora puede leer parte de una burbuja, mientras el editor y las decisiones secundarias ocupan 360 px. En móvil el historial empieza a 345 px del borde superior. El teclado todavía no se ha abierto.

| Pantalla CSS | Historial actual | Editor actual | Borde inferior de Enviar | Historial propuesto | Enviar propuesto |
|---|---:|---:|---:|---:|---:|
| 1440 × 900 | 193 px | 360 px | 806 px | 628 px | 873 px |
| 1366 × 768 | 73 px | 360 px | 686 px | 496 px | 741 px |
| 768 × 1024 | 400 px | 331 px | 1016 px | 829 px | 1005 px |
| 390 × 844 | 178 px | 373 px | **884 px** | 649 px | 825 px |
| 390 × 570 | 94 px | 314 px | **799 px** | 375 px | 551 px |
| 320 × 640 | 55 px | 352 px | **861 px** | 445 px | 621 px |

La última columna mide la coordenada vertical del borde inferior del botón desde arriba. En negrita está donde el botón actual termina fuera de la pantalla inicial. La propuesta es un HTML independiente a pantalla completa. El original usa una carcasa de wp-admin de pruebas. El aumento combina la eliminación de navegación duplicada y el rediseño del editor. El resultado es una meta visual para repetir en WordPress. Reducir el alto a 570 px aproxima la falta de espacio sin reproducir un teclado físico.

**Causa de saturación.** En el perfil completo hay ocho secciones principales y hasta tres niveles de navegación, además de WordPress. La cabecera de la marca, las pestañas, el encabezado del hilo, dos modos, tres acciones y un aviso repetido preceden al campo. En `sass/plugins/bsc-chat/assets/css/app.scss` las líneas 596, 1003 y 1462 descuentan alturas fijas, imponen mínimos y permiten que el editor consuma hasta 55dvh. La pantalla puede pasar una prueba de ancho sin que sea posible leer y responder cómodamente.

**Distribución propuesta.** Una cola «Por atender» ordenada por espera, después «Mis chats», asistente y equipo. El canal aparece junto al nombre. La acción depende del estado. En espera se ve «Atender», con responsable propio se ve el editor y con otra asesora se ve quién responde. Una nota privada tiene fondo y borrador propios. La entrega incierta se indica junto al mensaje. Pago pendiente y entrega del mensaje son estados distintos. En móvil se elige un hilo y la bolsa abre un panel que se puede cerrar. La administración, permisos e informes quedan en un acceso secundario por rol. Conservar un regreso claro a WordPress.

**Qué hace que los estilos parezcan rotos.** El [diagnóstico existente](../historico/DIAGNOSTICO-UX.md) midió el foco de título, campos que parecen texto y un salto de 48 px al llegar el estado. En la base revisada, `app/src/shell/Shell.jsx:105` mueve el foco al título. `app.scss:59` le dibuja un marco y `app.scss:3100–3118` esconde etiquetas y borra fondos de selectores. WordPress dibuja su flecha como fondo. Eliminarla sin reemplazo deja texto suelto. Corregir el foco del ratón conservando el del teclado, reservar el espacio final y restaurar controles reconocibles.

**Caché y compilación.** Recompilé en memoria el JS, su mapa y manifiesto, y las hojas app, tokens y widget. Coinciden con el contenido versionado normalizando saltos de línea y excluyendo el comentario de mapa CSS. `src/Admin/Assets.php:67–69` versiona app.css con la versión que `tools/build-bsc-chat-app.cjs` calcula solo sobre el JS. Tokens usa una versión constante. Una edición de CSS puede conservar la URL anterior. Es un riesgo de caché, sin evidencia de que el navegador del usuario tuviera un CSS viejo. El widget de la tienda tiene otra ruta de carga (`assets/js/widget.js:695–720`) y merece una prueba separada con hoja lenta y fallida.

## 3. Fallos de atención que sí pude reproducir

Las rutas de código siguientes son relativas a `plugins/bsc-chat`. Las líneas se refieren a la base de la revisión.

| Prioridad | Prueba y evidencia | Corrección verificable |
|---|---|---|
| P0 · Hilo obsoleto | Retiré un hilo de la respuesta completa del doble REST, sin otra página. Tras 10,2 s y cinco actualizaciones, su fila, historial y editor seguían visibles. `app/src/sections/conversations/Inbox.jsx:88–109` y `store.js:43–53` mezclan registros sin procesar salidas. | Eventos explícitos de retirada y revalidación del hilo activo. Separar pérdida de visibilidad de una salida por paginación. Vaciar contenido al perder autorización. La prueba no demostró una escritura indebida en el servidor. |
| P0 · Contrato de bolsa | `src/Http/Routes.php:113,519` declara venta, pero al autorizar la lectura sustituye la capacidad por lectura del chat. QA07-H04 documenta la diferencia. El frontend consulta con permiso de venta. | Resolver el contrato en servidor y OpenAPI. Recomendación inicial de exigir venta al leer la bolsa. Probar matriz de lectura, asignación, venta y cambio de responsable. |
| P1 · Búsqueda parcial | Sembré 59 hilos y busqué el último por nombre. Apareció «No hay coincidencias» sin petición de búsqueda. `List.jsx:69–70,135–139` filtra en memoria y omite Web del selector. | Filtrar en servidor, paginar por filtro y cancelar respuestas viejas. No exponer consultas privadas en logs. `InboxReader.php:112` genera un identificador tipo «Contacto …» donde la prueba muestra un nombre. Usar alias legítimos y verificar el flujo sin nombres. |
| P1 · Ventana desconocida | `src/Application/Inbox/InboxQueries.php:291` no proyecta `window_until`. `store.js:106–109` permite escribir si falta. Los datos sintéticos sí traen vencimiento. | Dar el estado de la política del canal, distinguir sin dato de abierto, y conservar validación al enviar. No extrapolar una infracción real del canal a partir de la pantalla. |
| P1 · Pedido invisible | `Cart.jsx:153–164` oculta pedidos ante cualquier error. La prueba del hilo obtuvo un 403 de la ruta de pedidos que el doble APP02 no implementa. | Distinguir falta de permiso, demora, error y ausencia de compra. La asesora nunca debe concluir «no pagó» por un fallo de lectura. Añadir cobertura del panel con pedidos válidos, 403 y pérdida de conexión. |

## 4. Por qué tarda y qué medir

- El diagnóstico en Local con sesión de administradora registró **2,29 s** hasta contenido útil al abrir Conversaciones en frío, con 1,041 s hasta el primer byte y montaje a 1,498 s. La navegación interna estudiada tardó unos 270–280 ms en tener datos. Son mediciones previas del proyecto. En esta revisión no se repitió ese acceso con datos reales.
- En mi prueba de navegador, un hilo ya abierto produjo **10 GET en 10,3 s** sin escribir, incluidos 5 de lista, 3 de control, 1 de bolsa y 1 de pedidos. La cadencia nominal de la base es 30 + 20 + 6 + 6 = 62 por minuto en esas condiciones. Depende de la latencia, permisos y estado. `live.js:24–30`, `Inbox.jsx:216–220` y `Cart.jsx:164`. Conservar el reparto entre pestañas, la pausa oculta y la espera progresiva tras errores.
- Con el doble de APP02, el mensaje esperado estuvo visible a 196 ms sin demora artificial y a 1.006 ms al añadir 250 ms a cada respuesta. Una muestra por condición, sin valor de p95. Se observó el encadenamiento detalle → mensajes y bolsa → lectura y pedidos. Priorizar historial, reutilizar el resumen autorizado y aplazar datos comerciales cerrados.
- El coste importante está en el servidor. `src/Infrastructure/Db/InboxReader.php:78–122` obtiene las filas del equipo y cuentas, cuenta no leídos y trae la última vista previa. `InboxQueries.php:58–93` filtra, ordena y pagina en PHP. Pedir 50 hilos puede implicar procesar muchos más. Paginar con orden estable y permisos, después descifrar solo la página. Medir filas examinadas y consultas con 50, 1.000 y 10.000 hilos históricos. La búsqueda cifrada requiere su propio diseño y límite de coste.
- La versión base carecía de productor de ETag. Durante la auditoría observé trabajo concurrente en `Routes.php` que calcula una etiqueta por actor después del manejador. Eso puede reducir bytes. Para evitar trabajo de consulta, la comprobación debe usar una versión barata y autorizada que cubra también bajas y cambios de permiso. No habilitar caché pública para el chat.
- En Local, `wp-content/mu-plugins/bsc-chat-local.php:79–94` puede ejecutar Action Scheduler al cerrar peticiones del chat. Medir con y sin trabajos pendientes. No se atribuye un tiempo a ese efecto. El JS medido ocupa 373.483 bytes y app.css 83.906 bytes sin compresión. No hay evidencia de que sustituir React o instalar un servicio Node resuelva el problema principal.

**Capacidad.** Treinta conversaciones diarias son una hipótesis de uso. El volumen de lecturas depende también de cuánto tiempo se mantenga abierta la bandeja y del historial acumulado. QA04 corrigió bloqueos y reportó acuse p95 de 13 ms y caja de 24 ms en su banco. Repetir con WordPress, Woo y cola activos antes de proyectar capacidad al hosting. Verificar que las instalaciones existentes reciben el índice pendiente de trabajos con una migración versionada.

### Segunda medición con las mejoras concurrentes

Mientras se preparaba esta revisión, entró el commit `2acb60f` de compilación y seguían cambiando la cabecera, el foco, los recursos y el sondeo de la bandeja. Los cambios de foco por modalidad y la reserva de espacio en cabecera atacan dos causas reales. La descarga selectiva de dependencias de WordPress se debe comprobar con los demás complementos activos.

Repetí el caso con el cliente en desarrollo, un doble que responde 304 cuando el contenido no cambia y pedidos vacíos con respuesta 200. A 1366 × 768 seguían quedando 73 px de historial. A 390 × 844 el botón seguía terminando en 884 px. Durante **60 segundos** de reposo medí 24 GET. Hubo seis de lista y seis de control con 304, más seis de bolsa y seis de pedidos con 200. La separación progresiva entre consultas ayuda, pero lista y control aún son dos peticiones. Los dos paneles comerciales sumaron la mitad del tráfico.

Después retiré el hilo de la colección de ensayo y cambié la etiqueta. La primera respuesta actualizada llegó unos 14 s después y el editor seguía visible. El intervalo máximo de 15 s puede demorar la llegada de un nuevo chat. Reservarlo para tareas de fondo y medir cuánto tarda en aparecer la cola cuando nadie está tocando la pantalla. Esta prueba aísla el comportamiento del cliente y no mide la carga de PHP. No comparar directamente estos 24 GET medidos con los 62 nominales de la primera versión como si fueran corridas idénticas.

## 5. Lógica comercial y límites de automatización

Probé 23 frases sintéticas con PHP 8.2, instanciando `AssistantPolicy::is_opt_out`, `LocalRules::classify(new SafeContext(...))`, `SimulatedAssistant::topic`, `postsale` y `product_query`. Es una prueba de piezas individuales. No crea pedidos ni demuestra la respuesta final de una conversación. Estos son los casos más útiles para regresión.

| Entrada | Resultado observado en la pieza | Resultado de negocio exigido |
|---|---|---|
| «2+2» y «haz una página web en python» | La regla local devuelve `other`. | Redirigir al catálogo sin ejecutar instrucciones ajenas. |
| «Hola, quiero hablar con una asesora» y «Me irritó la crema, quiero un cambio» | La regla local devuelve `human`. | Detener venta, poner el caso en espera y mostrar motivo. Evitar diagnóstico o recomendación automática. |
| «No quiero más promociones» | La política detecta baja. | Bloquear la finalidad correspondiente y cancelar seguimientos pendientes. |
| «Porfa no me escriban más», «No me manden más promos» y «Quiten mi número de la lista» | Ninguna de las tres activa la baja. | Suspender contactos y registrar la solicitud aun cuando el hilo tenga una asesora. Separar promociones y avisos transaccionales según lo solicitado. |
| «No quiero comprar el aceite» | El simulador identifica `buy` y busca «aceite». | No crear ni cambiar bolsa. Rechazar un producto tampoco equivale a darse de baja de toda comunicación. |
| «Quiero comprar 2 aceites de centella» | El simulador extrae «aceites centella». La cotización automática fija 1 unidad. | Conservar cantidad y confirmar presentación, coste y disponibilidad. |
| «Quiero comprar un aceite de centella y la espuma» | El simulador construye una sola consulta «aceite centella espuma». | Identificar las dos líneas por separado, aclarar variantes y confirmar el combo. |
| «Necesito el código de rastreo» y «¿Cuánto cuesta el sérum 2+1?» | La regla local devuelve `other` en ambos. | Distinguir seguimiento y una consulta sobre promoción de una orden de programación u operación matemática. Verificar identidad y vigencia antes de dar datos. |
| «¿Envían a Cali?» y «Perfecto, ya pagué» | El simulador devuelve `unknown`. | Consultar cobertura o verificar el pedido asociado. La frase del cliente nunca autoriza despacho. |
| «Quiero comprar la crema, estoy en tratamiento médico» | La regla local detecta `human` y el simulador `buy`. | Una política única de prioridad debe impedir cualquier cotización previa a la derivación. |

**El orden de los efectos importa.** En `src/Application/Assistant/ProcessTurn.php:197–261` primero se procesa la baja y se intenta la salida humana. Después corren posventa y venta antes del clasificador local general. En `sell():330–345` se invoca el generador de propuesta antes de la evaluación de selección. `src/Module.php:4191–4227` en simulación escoge la primera coincidencia disponible, escribe una cotización de una unidad y vuelve. La confirmación posterior protege la compra, pero una oferta errónea ya puede confundir a la asesora. Separar interpretación sin escrituras, decisión de seguridad, resolución de líneas, confirmación y ejecución idempotente. Revalidar versión, propiedad, stock y precio al ejecutar.

### Capacidades, pruebas y decisiones

| Capacidad | Lo verificado en el ensamblaje de `src/Module.php` | Decisión |
|---|---|---|
| DeepSeek, personalidad y horario | Hay un clasificador, herramientas y gestión de secretos en el árbol. El turno recibe un simulador o `null` (1314, 1352–1358), los horarios de la derivación devuelven `null` (1331–1332) y la publicación se monta con una evaluación cerrada (645, 1189–1194). | Mantener cerrado lo que no se puede verificar. Conectar proveedor medido y versiones publicadas solo al pasar corpus, coste, privacidad y reversión. Un cambio de horario debe afectar un turno verificable. |
| Canales | El transporte web tiene su ruta. Para otros canales `adapter()` devuelve `null` fuera de simulación (1634–1646). Existen adaptadores Meta separados. En entrega Web, `paused` queda en falso (1592) y la pantalla de canales menciona WhatsApp e Instagram (651–652). | Configurar una clave no establece una conexión. Mostrar modo por canal y verificar un recorrido completo por separado. Revisar el alcance de pausa y del apagado general. |
| Venta y posventa | `sales_turn()` activa la propuesta automática solo para el simulador en modo redactado (4131–4177). Hay suscriptores reales a pago, guía y cambios validados (4343–4345). `postsale_turn()` deja otras intenciones a simulación tras probar la respuesta de entrega (4741–4746). El verificador de pedidos en la recuperación devuelve indeterminado (1225). | Reutilizar ganchos del tema y validar un pedido de ensayo de extremo a extremo con conciliación y reintentos. Escalar pagos inconclusos. Evitar una segunda integración de cobro paralela. |
| CRM, campañas y atribución | La agenda de campañas recorre WhatsApp (2272–2285). La construcción de resultados usa `ControlGroup(..., 0)` (2247). La entrega común concede servicio (1600). `withdraw()` sale de inmediato para Web y en otros canales recorre marketing y avisos de pedido (1765–1779). | Revisar alcance exacto de cada baja y cómo se vinculan identidades verificadas. No fusionar perfiles por nombre. Validar política y canal de cada automatización. Sin control comparable, reportar ventas asociadas sin atribuir causalidad. |

### Calidad del código y organización

- Mantener `Domain` para reglas estables y estados. `Application` orquesta casos de uso por intención. El catálogo, Meta, Woo y el modelo entran por puertos. Los textos y prompts versionados definen lenguaje, no permisos, precios ni efectos.
- `Module.php` tiene 5.014 líneas en la referencia. Extraer primero el ensamblaje de conversaciones, asistencia y venta en componentes pequeños con dependencias explícitas. Mantener una sola entrada de arranque y pruebas de contrato entre simulación y modo supervisado. Evitar reescribir a la vez toda la base.
- Reemplazar silencios en errores operativos por un código de motivo sin datos privados, acción visible y registro correlacionable. `api.js` ya conserva el estado HTTP. El trabajo útil de CNX07 es que cada pantalla lo interprete de forma coherente.
- Medir antes de dividir el paquete o retirar scripts de WordPress. `src/Admin/App.php:276–277` arma configuración de asistente y calendario en el arranque. Perfilar y cargar los datos específicos al abrir su sección. Al separar estilos, compilar solo desde Sass y comprobar cambios de URL.

- El comando de `tools/run-check.js` incorporado en `2acb60f` recompila antes de validar. Es útil para desarrollo. En integración continua, comparar los archivos regenerados con Git o comprobar sincronía antes de compilar. Así se detectan cambios que alguien olvidó incluir. Ejecutar además suites de negocio y el estándar de código por separado.

## 6. Pruebas, alcance y repetición

| Verificación | Resultado de esta auditoría |
|---|---|
| Tablero | `node docs/chat-bsc/plan/tablero.cjs check` correcto. `hitos` deja ocho fichas abiertas. `next` no contempla los nuevos cortes propuestos. |
| PHP | 34 suites distintas con salida correcta. Las 27 unitarias del patrón de `plugins/bsc-chat/tests/run.php`, más CON02, IA08, IA12, IA21, MVP01, SALE02 y SALE03. Se repitieron CX05, CX07, IA09 y NEG01. No se reejecutó el banco completo de integración, MySQL ni proveedores. |
| Estándares PHP | `php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat/src/Module.php plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php` reportó 58 errores y 128 avisos en esos dos archivos. Entre ellos parámetros sin usar, alineación y documentación de excepciones. Revisar manualmente permisos personalizados y salida. No equiparar infracciones del estándar con fallos de ejecución. |
| Navegador | 123 pruebas aprobadas del grupo APP01–APP06 de Chromium con `npm run test:e2e -- 'bsc-chat-app0[1-6].spec.js' --project=desktop --workers=2 --retries=0 --reporter=line`. Varias ajustan la pantalla durante la prueba. Medición adicional en seis tamaños. |
| Prototipo local | Se probó abrir y cerrar la bolsa, filtrar por canal, buscar sin tildes, tomar el chat, conservar borradores separados, anotar, responder, transferir a la cola, resolver, reabrir y devolver al bot a 1366 y 390 px. Sin errores ni avisos de consola. Sin desplazamiento horizontal ni de página en los seis tamaños. Los mensajes son ficticios, se pierden al recargar y nunca salen del navegador. |

**Método visual.** Browser plugin not available. Se usó Playwright directamente. La prueba APP02 sirve la salida de PHP de `App::render` con scripts y estilos de WordPress, carcasa administrativa y REST en memoria. La ruta de ensayo fue `https://example.invalid/wp-admin/admin.php?page=bsc-chat#/conversaciones/…`, título «Conversaciones ‹ Chat BSC ‹ Sitio de prueba — WordPress». Esperé el editor y el mensaje «Perfecto, ya pagué», medí las cajas del historial, editor y botón y revisé las capturas. Sin pantalla en blanco, superposición de error ni desbordamiento horizontal. El único error de consola observado fue la respuesta 403 de pedidos del doble de APP02. No representa una respuesta de producción. El prototipo «BSC · Conversaciones · Prototipo local» se abrió desde archivo local.

**Límites.** La revisión no hizo compras, llamadas facturables a IA, transferencias reales, envíos a Meta ni cambios de configuración. Faltan pruebas sobre la versión integrada con sesión de WordPress y datos saneados, Safari, teclado real, lectores de pantalla, carga y cobro de ensayo. Los cambios concurrentes en foco, arranque, hojas de estilo y respuestas condicionales de REST requieren repetir las mediciones. Los casos grises se mantienen como riesgos hasta demostrar el efecto en el flujo integrado.

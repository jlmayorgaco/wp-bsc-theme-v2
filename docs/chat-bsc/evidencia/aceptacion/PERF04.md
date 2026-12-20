# PERF04 · Reducir el coste del refresco sin perder avisos — evidencia de aceptación

Base `e45fdce` (MVP2), ejecutor sonnet-perf04. MySQL 8 desechable en Docker (127.0.0.1:33406) y servidor REST doble en memoria para el navegador. Datos sintéticos, sin red externa, sin credenciales. Cada ejecución PHP usa un prefijo de tablas propio y lo borra al terminar. El e2e corta cualquier destino distinto del sitio de prueba y cuenta los cortes (resultado: 0).

## Hallazgo inicial (antes del cambio)
- Servidor: `Routes::dispatch` ejecutaba siempre el caso de uso completo y calculaba el ETag sobre el cuerpo ya proyectado. Un `If-None-Match` vigente ahorraba solo los bytes: cada 304 de la lista seguía leyendo la página y **descifrando 50 vistas previas**.
- Navegador: el sondeo de PERF02 espaciaba hasta 15 s. Con la bandeja en calma un aviso tardaba hasta 8 s (p95 7,99 s), por encima del criterio de 5 s. La pestaña oculta y la líder compartida ya funcionaban (SEC04, BOL01 y APP01 intactos).
- Venta: `Cart.jsx` pedía `threads/{id}/orders` al montarse aunque la columna de Venta no estuviera a la vista (móvil, cerrada).

## Qué cambia
- `src/Infrastructure/Db/InboxRevision.php` (nuevo): huella de la lista con **una consulta agregada** sobre el mismo ámbito autorizado que `InboxReader` (equipo, cuentas concedidas, responsable según `bsc_chat_assign`, pospuestos, canal, estado, solo propios). Resume por hilo versión, estado, responsable, secuencia, actividad, espera, verificación y lectura de la persona, más el último `change_id` de los hilos que la persona ve (mismo `$where`: join a threads e identities, cuentas, responsable salvo `bsc_chat_assign`; solo thread, message, cart, order, delivery y remove; sin notas). No toca `messages` ni descifra. El texto de búsqueda no se aplica en SQL (la huella cubre todo el ámbito, un superconjunto): así no repite la expresión del nombre visible, que UX07 está cambiando en `InboxReader`. Entra el minuto del reloj (ventana de respuesta y nombres de responsables dependen del tiempo y de WordPress).
- `Routes::bind()` admite un sexto argumento opcional `revision`. En un GET privado con huella, si `If-None-Match` coincide se responde 304 **antes** de leer, descifrar o proyectar. Si no coincide, se ejecuta el caso de uso y el ETag es la huella calculada antes de leer (si los datos cambian durante la lectura, la siguiente petición recibe 200: nunca se pierde un aviso). Un fallo al calcular la huella cae al camino anterior (ETag por cuerpo).
- `InboxController`: 8.º parámetro opcional y `revision()` para `Inbox_list`; exige `bsc_chat_read` vigente y devuelve null ante cualquier fallo.
- `Module.php`: dos ediciones pequeñas (import de `InboxRevision` y el cierre `inbox_revision()` que arma las cuentas como `reader()`; pasa el cierre al controlador).
- `live.js`: techo del sondeo en calma de 15 s a **4 s** (`MAX_IDLE`), para que un aviso llegue en ≤5 s. Es posible porque cada 304 ya no descifra. Se conservan intactos: purga de SEC04 con `BroadcastChannel`, reactivación de BOL01 tras 401/403 y el ETag con retroceso de APP01.
- `Inbox.jsx`: `canOrders` solo es verdadero con la columna de Venta a la vista (`ResizeObserver` sobre `.bsc-conv__detail`, ancho > 0). Con Venta cerrada, oculta por el ancho o sin hilo no hay pedidos.

## Mediciones (antes → después)

### Servidor · `PERF04_MEDIR=1`, 2.000 hilos y 10.000 mensajes cifrados, página de 50, camino real Routes → InboxController → InboxQueries → InboxReader

| Petición | Consultas | Descifrados | Bytes de cuerpo |
|---|---|---|---|
| Antes · lectura completa (200) | 1 | 50 | 19.018 |
| **Antes · repetición con If-None-Match (304)** | 1 | **50** | 0 |
| Después · lectura completa (200) | 2 (huella + página) | 50 | 19.018 |
| **Después · repetición con If-None-Match (304)** | 1 (agregada) | **0** | 0 |

El cuerpo del 200 es idéntico con y sin huella. Un 304 inactivo pasa de 50 descifrados a 0. Tiempos del revisor con 2.000 hilos: un 304 pasa de 331 ms a 7,5 ms y un 200 sigue en unos 339 ms. Por minuto, el servidor pasa de 4 × 331 ms a 15 × 7,5 ms.

### Navegador · e2e, bundle compilado en el scratchpad, servidor doble con ETag/304, pestaña visible en reposo 60 s (techo ya alcanzado)

| Escenario | Antes (15 s) | Después (4 s) |
|---|---|---|
| Visible, reposo: solicitudes/min (control + threads) | 8 | 30 (15 + 15) |
| Visible, reposo: 304 / 200 / bytes | 8 / 0 / 0 | 30 / 0 / 0 |
| Una pestaña, 20 s | 2 | 8 |
| Dos pestañas visibles, 20 s (la líder reparte) | 2 | 10 (la segunda no duplica el pulso) |
| **Oculta, 30 s** | **0** | **0** |
| Regreso a visible: tiempo hasta ver el dato nuevo | 29 ms | 34 ms |
| Aviso con la bandeja en calma (10 muestras, semilla fija) p50 / p95 / máx | 1,92 s / **7,99 s** / 7,99 s | 1,91 s / **3,93 s** / 3,93 s |

Lectura honesta: las solicitudes visibles suben de 8 a 30 por minuto, todas 304 sin cuerpo; a cambio cada 304 de la lista deja de descifrar (de 50 a 0 por solicitud) y el p95 de un aviso baja de 7,99 s a 3,93 s. Por minuto, en el servidor: antes ≈ 4 lecturas de lista × 50 descifrados = 200 descifrados; después 15 agregadas × 0 = 0 descifrados. El coste de DB por solicitud es una agregada sobre el ámbito (no medida en ms).

## Criterios (esperado → observado)

| Criterio | Observado |
|---|---|
| 60 s en reposo: 304 sin descifrado, cero pedidos con panel cerrado | Servidor: 304 con 0 descifrados y 1 consulta (`PERF04.php`). Navegador: 60 s, 30 solicitudes, todas 304, 0 bytes, 0 pedidos sin hilo abierto, 0 solicitudes ajenas |
| Ráfaga y p95 ≤ 5 s | 10 avisos: p95 3,93 s. Ráfaga de 6 mensajes en tres hilos: los tres hilos muestran su último mensaje en la siguiente lectura. Servidor: 20 mensajes seguidos, cada uno cambia la etiqueta (200) |
| Ningún aviso perdido | 10 cambios (mensaje, lectura, responsable, espera, verificación, registro de cambios, pospuesto, hilo nuevo, cambio fuera de la primera página, minuto): la etiqueta anterior nunca recibe 304 cuando la lista cambió; luego vuelve a estabilizarse en 304 |
| Reconectar con 200 al cambiar filtro, cuenta o permiso | Otro filtro, otra página, otra persona y otro alcance (pierde `assign`): la etiqueta anterior no sirve, 200. Sin `bsc_chat_read`: 403 sin descifrar, nunca 304. Sesión caída: 401/403. Al volver el permiso la misma etiqueta vuelve a servir. Navegador: 403 → la lista se purga en 1,9 s, el tema se detiene (0 consultas en 9 s), y tras recargar con el permiso la primera lectura es 200 sin `If-None-Match` |
| Otro equipo, otro responsable, notas | Un cambio de otro equipo, en un hilo de otro responsable sin `assign`, o una nota, no mueve la huella (`PERF04.php`) |
| Fallo de la huella | Cae al ETag por cuerpo: 200 completo y luego 304 |
| Pedidos solo con Venta a la vista | 1366 × 768: con Venta abierta se piden; cerrada (botón «← Volver al chat»), 0 pedidos en 12 s. 390 × 844: chat con Venta oculta por el ancho, 0 pedidos en 12 s; al abrir `/carrito`, se piden |
| 1366 × 768 y 390 × 844: navegación nativa, teclado, recuperación | `#adminmenuwrap` visible (1366); botón de menú de WordPress visible (390, donde el menú se pliega); fila alcanzable con foco y abierta con Enter; volver atrás; con el servidor caído la lista conserva lo último y al volver llega el aviso sin recargar |
| Cero solicitudes a proveedores reales | `state.foreign` vacío en las 7 pruebas |

## Comandos y resultados
- `bash tools/chat-test.sh PERF04 OPS03 PERF03 HTTP01 HTTP02 F09 F02 QA07 SEC01 SEC03 MSG02` → Pasaron 11 de 11 (con el trabajo ajeno ya presente en el árbol: UX07 cambió `InboxReader` y `PERF03.php`; repetí `PERF04 PERF03 OPS03 HTTP01` tras quitar el texto de la huella: 4 de 4).
- `php -n -l` en `Module.php`, `Routes.php`, `InboxController.php`, `InboxRevision.php` y `PERF04.php`: sin errores.
- Revisión: `bsc-chat-app01.spec.js` actualizado a la escalera 2/4/4 s y con `BSC_APP01_BUNDLE`; app01 y sec04 con el bundle nuevo: 32 de 32.
- `npx playwright test tests/e2e/smoke/bsc-chat-perf04.spec.js --project=desktop --workers=1 --retries=0` con `BSC_PERF04_BUNDLE`/`BSC_PERF04_CSS` compilados en el scratchpad: 7 de 7 (4,7 min). No reescribe capturas de `MVP01-capturas`. Sobre el bundle anterior (HEAD de `live.js` e `Inbox.jsx`) el mismo spec falla donde debe: 8 solicitudes/min, p95 7,99 s y pedidos con la Venta no visible.
- `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check`: limpio (solo el aviso LF/CRLF de `Inbox.jsx`, de la configuración local).

## Límites sin verificar
- El 304 del navegador usa un doble de servidor que emula el protocolo; el servidor real se probó aparte contra MySQL con el camino Routes → controlador. No se probó en un WordPress completo ni con una base de producción.
- No se midieron milisegundos del servidor ni el coste de la agregada con decenas de miles de hilos; el índice `team_queue`/`team_recent` no la cubre del todo (recorre los hilos del equipo y sus cuentas).
- La ventana de respuesta y los nombres de responsables solo se refrescan por minuto en la huella; un cambio de nombre en WordPress puede tardar hasta 1 min en verse en la lista.
- `Cart.jsx` sigue pidiendo pedidos al montarse sin mirar el ancho; el cierre se hace desde `Inbox.jsx` (propiedad `canOrders`). Si otra pantalla monta `Cart`, esa garantía no aplica.
- El techo de 4 s duplica con creces las solicitudes en reposo (de 8 a 30/min por navegador): conviene vigilar la carga si hay muchas asesoras conectadas. Subirlo a 5 s sin salir del criterio exige mejorar el margen (p95 hoy 3,93 s).
- Safari/WebKit no se ejecutó.

## Reversión
Quitar el sexto argumento de `Routes::bind()` y su uso en `dispatch`, el 8.º parámetro de `InboxController` y el cierre de `Module::routes`, y restaurar `MAX_IDLE = 15000` en `live.js` y `canOrders={can('orders')}` en `Inbox.jsx`; borrar `InboxRevision.php`. Recompilar `assets/app/*` desde las fuentes. No hay migraciones ni datos nuevos: el ETag por cuerpo sigue funcionando como respaldo.

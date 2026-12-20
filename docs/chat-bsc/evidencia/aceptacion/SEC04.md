# SEC04 · Purgar datos al perder permisos durante la sesión

Base `adbe28f` (rama `MVP2`), alias `sonnet-sec04`. Estado: en revisión. Datos sintéticos, sin red externa ni proveedores.

## Qué cambió

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/live.js` | `purge()` (transporte y `createLive`): olvida el último evento por tema, el ETag y la lectura vigente, aborta lo que va en vuelo y descarta su respuesta (contador de generación). Un 403 de cualquier tema purga solo y avisa por `BroadcastChannel` (`purge`) a las demás pestañas. Un 401 no purga. |
| `plugins/bsc-chat/app/src/sections/conversations/store.js` | `purgeThreadDrafts`, `emptyHistory`, `emptyCart`, `needsRecheck` y `RECHECK_AFTER_MS` (5 s). |
| `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx` | `wipe()` en todo 403: lista, hilos, historial, bolsa, pedidos, clienta, borradores, órdenes en curso, filtros, avisos, agentes, demostración y la caché de `live`. Contador de época: cualquier respuesta que empezó antes del 403 (historial, bolsa, lista, más páginas, agentes, `read`, envíos, acuses) se descarta. Con el acceso retirado no se abre ni se sondea ningún hilo; al volver el acceso el hilo se abre desde cero. Al volver a la vista tras ≥ 5 s fuera, o al volver de la caché del navegador, consulta permisos (`live.refresh('inbox')` + `GET threads/{id}`) y mientras tanto lista, hilo, borrador y bolsa se quitan del DOM («Comprobando permisos…»). 403 purga; 404 retira el hilo; 401 conserva y avisa; red caída no es una negativa. |
| `plugins/bsc-chat/app/src/shell/Shell.jsx` | Control 403: purga la sesión y `live`, y cambia la clave de las vistas (todas las secciones se desmontan). Cambio de `userId`: purga sesión y `live`, borra el resumen de control y remonta las vistas. Clic en un enlace `action=logout` (barra de WordPress): purga, destruye `live` y muestra «Sesión cerrada» (el clic sigue su camino). |
| `tests/e2e/smoke/bsc-chat-sec04.spec.js` | Nuevo: 12 pruebas (2 de `live.js` sin navegador y 10 de integración con el servidor doble de MSG01, ampliado con respuestas retenidas). |

El 401 sigue la decisión de MSG01: no se borra trabajo; se avisa («Tus borradores siguen en esta pantalla»).

## Resultado inicial (antes del cambio)

Mismo spec contra el bundle compilado de las fuentes `HEAD` de mis cuatro archivos: **10 fallan, 2 pasan** (los dos que ya cumplían: ausencia corta/401 y enlace que no cierra sesión). Fallos: `live.purge` no existe; una lectura de historial retenida durante el 403 se pinta al volver el acceso («Texto viejo que se retira»); sin comprobación al volver a la pestaña; sin pantalla de «Sesión cerrada»; el cambio de persona sin recargar no remonta la bandeja.

## Resultado observado frente a esperado

| Criterio | Esperado | Observado |
|---|---|---|
| 1 · 403 y respuesta vieja | Tras el 403 la respuesta retenida no repinta y no hay sondeos del hilo (2,5 s sin llamadas a `threads`, `threads/{id}*`). Al volver el acceso se lee todo de nuevo. | Cumple a 1366 × 768 y 390 × 844. Tras `pageshow` persistido: mensajes y bolsa se vuelven a pedir, borrador vacío, sin el texto viejo, nada en `sessionStorage`/`localStorage`. |
| 2 · otra asesora y foco | El hilo reasignado se muestra solo tras consultar `threads/{id}`; sin texto, historial, bolsa ni borrador en el DOM durante la consulta. | Cumple a ambos tamaños (`innerText` sin datos de la clienta, 0 `textarea`). Con permiso retirado al volver, un observador de mutaciones registra 0 fugas. |
| 3 · 1366 × 768 y 390 × 844 | Barra y menú de WordPress presentes, teclado, recuperación. | `#wpadminbar` visible y `#adminmenuwrap` presente a ambos tamaños; tras recuperar se escribe y envía con teclado (Ctrl+Enter), una sola orden con clave nueva. 0 solicitudes externas. |
| Usuario | Cambio de persona sin recargar: borradores, notas y lecturas de la anterior no aparecen. | Cumple (carcasa de prueba que redibuja `Shell` con otro `userId`): editor y nota vacíos, `live.purge` llamado, historial releído. |
| Cierre de sesión | Se descarta todo y se detienen las consultas. | Cumple: «Sesión cerrada», sin editor, 2,6 s sin llamadas, nada en el navegador. Un enlace que no es de cierre no purga. |
| Orden en vuelo | El acuse tardío tras un 403 no pinta y la orden no se reutiliza. | Cumple: tras recuperar, el mismo texto sale con clave distinta. |
| 401 | Se conserva y se avisa. | Cumple: borrador e historial siguen, banner de sesión; al volver con la sesión aún vencida la comprobación termina sin borrar. |

## Comandos y resultados

- Sin PHP modificado: `bash tools/chat-test.sh DB04` → `Pasaron 1 de 1` (referencia).
- Bundle y CSS compilados en el scratchpad (nada escrito en `assets/`):
  `NODE_PATH=<tema>/node_modules node build.cjs app.js` y `sass sass/plugins/bsc-chat/assets/css/app.scss app.css --no-source-map`.
- `BSC_SEC04_BUNDLE=… BSC_SEC04_CSS=… BSC_WP_ROOT=… npx --no-install playwright test tests/e2e/smoke/bsc-chat-sec04.spec.js --project=desktop --workers=1 --retries=0` → **12 passed**.
- Regresión con el mismo bundle: `bsc-chat-msg01.spec.js` y `bsc-chat-sec03.spec.js` → 19 passed; `bsc-chat-ux01.spec.js` y `bsc-chat-app06.spec.js` → 35 passed, 1 failed (`doble clic`: espera «Enlace enviado» y la interfaz dice «Enlace en cola…»; es texto de `Cart.jsx`/`Link.jsx` de CNX07 sin integrar, falla igual con el bundle base. No es de esta ficha).
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta. `git diff --check` sobre mis archivos → sin errores.
- El spec no reescribe capturas en `docs/chat-bsc/evidencia/MVP01-capturas`.

## Límites sin verificar

- No hay prueba en WordPress real ni con dos navegadores: la propagación de `purge` entre pestañas por `BroadcastChannel` no se ejecutó (sin canal en la prueba de `live.js`).
- El cierre de sesión solo se detecta por el clic en un enlace `action=logout` de esta pantalla. Un cierre desde otra pestaña llega como 401 y, por decisión de MSG01, conserva y avisa. Tampoco se probó el regreso de la caché del navegador tras salir de verdad (solo el evento `pageshow` persistido).
- El umbral de 5 s para comprobar al volver es una decisión de esta ficha; con menos tiempo fuera no se consulta (probado a 0,6 s).
- Otras secciones (Equipo, Informes…) solo se cubren por la clave de `Shell` (se desmontan con un 403 de `control` o un cambio de usuario); no hay prueba e2e propia de cada una.
- `Cart.jsx`, `Composer.jsx`, `Thread.jsx` (ajenos) no se editaron: se desmontan con una clave de época; su estado interno depende de eso.
- La prueba de cambio de persona usa una carcasa compilada al vuelo, no el arranque de producción (que no vuelve a dibujar con otra identidad).

## Reversión

Revertir los cuatro archivos fuente a `adbe28f` (`live.js`, `store.js`, `Inbox.jsx`, `Shell.jsx`), quitar `bsc-chat-sec04.spec.js` y recompilar. No hay cambios de datos, permisos ni PHP. Integración debe recompilar `assets/app/*` y `assets/css/*` desde las fuentes.

## Ronda de cambios (revisión)

- `Assistant.jsx` exporta `clearAssistantDraft()` (limpia `kept`); `Shell` la llama en cambio de usuario, 403 de `control`, cierre de sesión y purga ajena.
- `live.js`: un `purge` recibido por `BroadcastChannel` hace `forget()` y avisa con `live.onPurge`; `Shell` purga sesión, borrador del Asistente y resumen, y remonta las vistas.
- `Inbox.jsx`: la comprobación de permisos tiene límite de 10 s (`VERIFY_TIMEOUT_MS`); pasado, muestra aviso con «Reintentar» y sigue sin mostrar datos.
- Spec: 3 casos nuevos (Asistente entre personas y con 403 de control, purga desde otra pestaña, límite de 10 s). Resultado: sec04 + msg01 + app06 con el bundle propio → 51 passed.

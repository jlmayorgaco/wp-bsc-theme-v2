# ADM17 · Resultados de campaña

Estado: entregado para revisión. No está marcado como aprobado. Ejecutor: sonnet-ADM17. Rama `MVP2`, sin Git que cambie estado. No se tocaron `Module.php`, `Routes.php` ni `App.php` (los edita OPS04), ni `Screens.php` ni `Shell.jsx`.

## Qué hace

Vista `#/campanas/<id>` (el router solo conoce la pestaña `/campanas`; `Campaigns.jsx` decide la vista por la ruta, como ya hacía con `nueva` y `calendario`). Se llega con el botón «Resultados» de cada fila de la lista y con el enlace de cada campaña en el calendario.

- **Envío** (dato real de `GET campaigns/{id}`, MKT01): audiencia y personas por estado (`sent`, `blocked`, …). Solo se dibujan los estados que el servidor trae.
- **Entregados, leídos, respuestas, bajas, costo y retorno:** no existe ninguna ruta que los entregue (ni MKT10, ni BI04, ni BI08 están conectados al REST). Se dibujan como **«Sin dato»** con su motivo, en trazo discontinuo, nunca como 0. Si el servidor los trae (`cost_minor`, `roas_milli`), se muestran.
- **Frente al control:** la vista pide `GET campaigns/{id}/results`, con la forma exacta que calcula `CampaignResults::compute` (MKT10): grupos `treatment`/`control` (personas, enviados, compraron, pedidos, ingresos, conversión, ingreso por persona), `lift`, `significant`, `reason`, `contaminated`, `ignored`. **Esa ruta no existe todavía** (es una propuesta; pendiente de conexión, igual que «Exponerlo por ReportsController (BI10) o un endpoint nuevo» de MKT10). Mientras no exista la pantalla lo dice con «Reintentar» y el resto sigue visible.
- **No concluyente:** menos de 30 personas en un grupo (`MIN_GROUP` de MKT10), `reason: sample_too_small`, o grupo de control contaminado. Las cifras siguen visibles con la marca. Un cero real se dibuja 0; una cifra ausente («Sin dato») no.
- **Pausar:** no existe (el contrato MKT01 no tiene estado `paused` ni ruta; la pausa de MKT12 vive en una opción del servidor). La pantalla lo dice y no ofrece un botón muerto.
- **Detener:** `POST campaigns/{id}/cancel` con `version`, clave de idempotencia, confirmación (foco en «Conservar», Escape cancela) y doble clic sin segundo envío. Solo en borrador, lista y programada. 409 recupera el estado; 503 avisa; 401/403 retiran los datos.

## Archivos

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/sections/campaigns/Results.jsx` | Nuevo. |
| `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx` | Rama `#/campanas/<id>`, botón «Resultados» por fila. |
| `plugins/bsc-chat/app/src/sections/campaigns/Calendar.jsx` | El enlace de cada campaña va a sus resultados. |
| `sass/plugins/bsc-chat/assets/css/app.scss` | Bloque `.bsc-res*` (más `assets/css/app.css(.map)` compilados solo de este archivo). |
| `plugins/bsc-chat/assets/app/app.js`, `.map`, `app.asset.php` | Reconstruidos (328 558 B, 92 126 B gzip). |
| `tests/e2e/smoke/bsc-chat-adm17.spec.js` | Nuevo, 16 casos × 3 proyectos. |
| `tests/e2e/smoke/bsc-chat-adm15.spec.js` | Una aserción: el enlace del calendario ahora apunta a `#/campanas/<id>`. |

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- `playwright test bsc-chat-adm17.spec.js`: 48/48 (desktop, tablet, móvil).
- Regresión `adm07 + adm16 + adm15 + adm17`: 180/180 (antes del último ajuste de texto del 404; después `adm07 + adm17`: 93/93).
- `bash tools/chat-test.sh ADM15 APP01 APP05 MKT01`: 4/4.

## Sitio real (bsc.local, cookie de administración)

`#/campanas/<uuid inexistente>` carga sin romper (sin desborde, sin errores de JS). `GET campaigns/{id}` y `…/results` dan 404 porque las rutas no están conectadas en `Module.php`. La pantalla dice «No se encontró esta campaña… o el servidor todavía no tiene activas las rutas de campañas» con «Reintentar».

## Lo que no funcionó / límites

- El cliente `api.js` descarta el código de error del servidor, así que no se distingue «ruta sin conectar» de «campaña inexistente» (ambos 404). Se resolvió con un texto que cubre las dos causas y «Reintentar». Cambiarlo exigiría tocar `api.js`, compartido; queda como mejora.
- Primer intento: distinguir por `rest_no_route`; no funciona por lo anterior y se retiró (con su prueba).
- Ruta `campaigns/{id}/results` y datos de entregas, lecturas, respuestas, bajas, costo y retorno: **sin servidor**; deben conectarse (MKT10/BI08/BI10) para que la vista los muestre. La prueba usa un servidor sintético con la forma de `CampaignResults`.
- Unidades: la vista asume centavos (como BI08 y MKT10: importes enteros) y formatea en COP.

## Capturas (`docs/chat-bsc/evidencia/ADM17-capturas/`, revisadas con Read)

`adm17-1440-resultados`, `-no-concluyente`, `-error-404`, `-detenida`, `adm17-390-resultados`, `adm17-390-sin-resultados`, y `real-1440-resultados`, `real-390-resultados` (sitio real). Sin datos reales.

Riesgo: bajo (solo lectura salvo «Detener», que usa la ruta MKT01 existente). Reversión: quitar la rama en `Campaigns.jsx` y `Results.jsx`.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con Campaigns.jsx, Calendar.jsx y el spec de ADM15. Pendiente para OPS05: la ruta GET campaigns/{id}/results (forma de CampaignResults::compute), las métricas de entrega, lectura, bajas y costo, y el estado paused. Pendiente: que api.js conserve el código HTTP para distinguir una ruta sin conectar de una campaña inexistente.

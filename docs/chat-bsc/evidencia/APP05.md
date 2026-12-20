# APP05 — Automatizaciones en la aplicación y retiro de vistas PHP

Ejecutor: sonnet-APP05. Rama MVP2, sin commits.

## Qué se hizo
- **Seguimiento** (`app/src/sections/automations/Followups.jsx`): lista con destinatario enmascarado, motivo, condición, estado y fecha; pestañas Actividad/Pedidos/Carritos/Autorizaciones; filtros de canal y estado; «Ver más» con cursor; cancelar con confirmación (POST `followups/{id}/cancel` con versión y clave de idempotencia); reglas de envío solo con permiso de configurar (GET/PUT `rules`, validación 15–10080 min, 409 conserva lo escrito); estados 401/403/error con reintento. Paridad con la vista OUT anterior.
- **Acciones internas** (`.../Extensions.jsx`): tarjeta por acción, vista previa, confirmación ligada (token + clave), reintento con la misma clave, resultado verificado/sin verificar, «Últimas acciones», acción sin conexión en atención manual. Paridad OPS06.
- **Retiro de vistas PHP**: las 13 `page=bsc-chat-*` antiguas redirigen a su ruta hash (`App::redirect_legacy_automations()` + las ya existentes, invocadas desde `Menu::add_menu()`); `thread` de la bandeja se conserva. Solo queda registrada la página `bsc-chat` (más descriptores declarados, mecanismo F09 intacto). Nada de los recursos retirados se encola.

## Archivos
Creados: `Followups.jsx`, `Extensions.jsx`, `tests/integration/APP05.php` (12 escenarios), `tests/e2e/smoke/bsc-chat-app05.spec.js` (22 pruebas × 3 proyectos).
Modificados (fuera de la lista inicial, anotados): `src/Admin/App.php` (LEGACY_AUTOMATIONS + redirect), `src/Admin/Menu.php` (sin inbox/assistant/followups, llama redirects), `src/Admin/Screens.php` (`APP_ONLY`, `RESERVED` ampliado), `src/Admin/Assets.php` (solo app y descriptores), `app/src/index.jsx` (2 rutas), `sass/.../app.scss` + `assets/css/app.css(.map)` (bloque `.bsc-aut*`), `assets/app/app.js(.map)`, `app.asset.php` (recompilados, 271 847 B / 77 904 B gzip).
Pruebas PHP ajustadas mínimamente (vista retirada ya no existe / menú solo `bsc-chat`): ADM02, ADM11, ADM18, ADM21 (reescrito), APP01, F09, IA25, OPS03. E2E: `bsc-chat-app01.spec.js` (2 tests obsoletos reescritos, `about:blank` antes de goto en capturas).
Eliminados: `views/*.php` de 13 pantallas + `partials/nav.php`; `screens/*.php` (10 descriptores); JS `assets/js/{app,assistant,autonomy,channels,extensions,followups,home,inbox,knowledge,playbook,playground,privacy,providers,team,store,sync,thread,navigation}.js`; CSS+scss de assistant, autonomy, channels, extensions, followups, home, knowledge, list, playbook, playground, privacy, providers, responsive, team, thread; specs Playwright `adm01/02/03/05/06/11/13/14/18/20, inbox, ops06, out08, ui01/02/03/04/06/07` y `visual/bsc-chat-responsive` (+snapshots): cubrían vistas/JS retirados; la cobertura vive en APP01–APP06.
Conservados a propósito (huérfanos que aún prueban otros specs): `assets/js/{api,cart,composer,inbox-tools,thread-summary,window-clock,notify,notify-worker,customer-tab,product-fields,widget*}.js`, `assets/css/{tokens,inbox,composer,cart,inbox-tools,thread-summary,customer,widget,app}.css`, specs ui05, cx05, sale07, mvp, web02. Candidatos a decidir por el coordinador.
(ui01.spec.js lo retiré al final: 21 fallos porque cargaba `assets/js/*.js` retirados.)

## Verificación
- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- PHPCS (App, Menu, Assets, Screens + 9 tests PHP): 0 errores.
- `tools/chat-test.sh APP05` pasa; con la llamada `redirect_legacy_automations` comentada falla («bsc-chat-home va a /inicio»), restaurado.
- Playwright: app05 22/22 en desktop, y verde en mobile/tablet; app01, app02, app03, app04, app06, cx05, mvp, sale07, ui05, web02: 537 pasan, 6 saltadas, únicos fallos eran ui01 (retirado).
- Suite PHP completa: ver resultado final en la respuesta.
- Línea base previa: 129/130, solo CON01 (ajeno, `replenish.md` de MKT02 sin registrar).

## Sitio real https://bsc.local (cookie admin)
- Las 13 `page=bsc-chat-*` redirigen a la ruta correcta; `bsc-chat-inbox&thread=abc-123` → `#/conversaciones/abc-123`.
- Menú: una sola entrada «Chat BSC» (`page=bsc-chat`); solo cargan `tokens.css`, `app.css`, `app.js`.
- Las 13 secciones abren a 1440 y 390 px sin desborde ni errores de consola (salvo 404 de red).
- **Hallazgo (no es mío):** en el sitio real devuelven 404 `GET followups`, `extensions`, `playground`, `channel-setup`, `audit`. `Module.php` no conecta `FollowupsController` ni `ExtensionsController` (solo se usan en pruebas OPS06), y las rutas de playground/channel-setup/audit tampoco responden. La app lo muestra con «No se pudo cargar… Reintentar», sin romperse. Ya fallaba igual con las vistas PHP antiguas. No toqué `Module.php`/`Schema::ready()`; hace falta un ticket de cableado.
- No apliqué ninguna acción ni guardé reglas en el sitio real (solo lecturas).

## Capturas (`docs/chat-bsc/evidencia/APP05-capturas/`)
`app05-{1440,390}-{seguimiento,acciones,acciones-vista-previa}.png`, `app05-390-seguimiento-reglas.png` (spec con datos simulados) y `real-{1440,390}-<sección>.png` (sitio real, 13 secciones a 1440; ver carpeta para 390). Revisadas con Read.

## Lo que no funcionó / notas
- `npm run compile:css` completo modifica CSS ajenos; los restauré desde HEAD.
- `lint:css-build` da errores por CSS retirados que git aún rastrea (se resuelve al commitear) y por archivos ajenos previos.
- Un test de app01 («pestañas aún no migradas») estaba obsoleto desde APP03/04; reescrito.
- ADM14 no tiene suite PHP propia.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. Se retiraron las vistas, pantallas, JS, CSS y specs antiguos (detalle arriba); solo queda una entrada, Chat BSC, y las 13 page= antiguas redirigen a la app. Las pruebas ADM02, ADM11, ADM18, ADM21, APP01, F09, IA25 y OPS03 se ajustaron al mínimo. Pendiente para la ficha de conexión: FollowupsController, ExtensionsController, playground, channel-setup y audit responden 404 en bsc.local, y hay que decidir si se retiran los JS y CSS huérfanos que aún usan otros specs.

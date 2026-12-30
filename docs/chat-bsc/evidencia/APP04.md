# APP04 · Ajustes y Equipo en la aplicación

Ejecutor: sonnet-APP04. Rama `MVP2`. Sin commits. `Routes.php` y `Module.php` no se tocaron.

## Qué se hizo

Cuatro pantallas migradas con paridad a la aplicación, sobre las rutas REST existentes:

| Ruta | Origen | REST |
|---|---|---|
| `#/ajustes/canales` | ADM14 | `GET channel-setup` (solo lee) |
| `#/ajustes/proveedores` | ADM20 | `GET providers`, `PUT/DELETE providers/{id}`, `POST providers/encryption/generate` |
| `#/ajustes/privacidad` | ADM13 | `GET audit`, `POST audit/privacy/{review,export,erase}`, `POST audit/privacy/exports/{id}/download` |
| `#/equipo/horarios` | ADM11 | `GET team`, `POST team/settings`, `POST team/shifts` |

**Claves (ADM20), conservado literalmente.** Campo `type=password`, `autocomplete="new-password"`, `maxlength=512`. No es controlado: no hay `value` ni estado de React con la clave; se vacía siempre al enviar (éxito, formato inválido o error) y al desmontar. Se conservan los textos de ayuda, las dos confirmaciones en línea (borrar, generar; Escape y Cancelar devuelven el foco; el foco entra en «Cancelar»), los casos clave perdida, distinta, con forma incorrecta, archivo no escribible y variable del servidor (solo lectura). Una acción a la vez; clave de idempotencia nueva por acción. Una prueba de mutación (quitar el vaciado del campo) hizo fallar el spec; restaurado.

**Privacidad (ADM13).** Filtros validados igual que antes (fechas de Colombia UTC-5), «Ver más antiguos», revisar, exportar (descarga única como `exportacion-chat-bsc.json`), borrar con la frase `BORRAR correo` y la misma clave de idempotencia al reintentar tras 503; 409, 500 y borrado parcial piden revisar de nuevo; 403 quita solo la herramienta.

**Equipo (ADM11).** Esperas, reparto, personas, diálogo de horario (cruces, tramos, zona desconocida conservada). Mejora menor sobre el original: la relectura de 30 s no pisa lo escrito y aún no guardado en el reparto, y se pausa con la pestaña oculta.

**Redirecciones.** `page=bsc-chat-channels|providers|privacy|team` redirigen a su ruta con el patrón de APP03: `App::redirect_legacy_settings()` se llama desde `Menu::add_menu()` (sin ganchos nuevos), con el permiso de cada pantalla (`bsc_chat_configure`; Equipo, `bsc_chat_assign`) y el de abrir la aplicación.

## Diff por archivo

Nuevos: `app/src/sections/settings/{Channels,Providers,Privacy}.jsx`, `settings/format.js` (fuera de la lista: fechas y duración), `app/src/sections/team/Team.jsx`, `tests/integration/APP04.php`, `tests/e2e/smoke/bsc-chat-app04.spec.js`, `docs/chat-bsc/evidencia/APP04-capturas/` (con los guiones `app04-*.cjs` usados en el sitio real).

Modificados:

| Archivo | Cambio |
|---|---|
| `app/src/index.jsx` | registra las cuatro vistas |
| `src/Admin/App.php` | `LEGACY_SETTINGS`, `legacy_settings_target()`, `redirect_legacy_settings()`, `can_manage_keys()` y `canManageKeys` en `config()` (`manage_options`, y superadministradora en multisitio; solo ordena la pantalla, el servidor lo exige igual). Realineado el array de `config()` |
| `src/Admin/Menu.php` | 2 líneas: llama `App::redirect_legacy_settings()` |
| `sass/.../app.scss` + `assets/css/app.css(.map)` | bloque `.bsc-set__*` (~630 líneas), sin estilos en línea |
| `assets/app/app.js(.map)`, `app.asset.php` | recompilado: 247 663 B, 71 266 B gzip |

Divergencia con ADM20: sin `manage_options` la vista antigua no emitía nonce; en la aplicación el nonce ya viaja en la configuración común, así que solo se oculta la pantalla («Solo quien administra el sitio…») y no se pide `providers`.

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`, `lint:scss-quality`, `lint:encoding`: pasan.
- `bash tools/chat-test.sh APP01 APP02 APP03 APP04 ADM20 ADM14 ADM13 F01 OPS07`: pasaron 8 de 9; **ADM14 no existe como suite PHP** («Suite not found»; solo tiene Playwright). APP04 verde (10 escenarios, orden directo, inverso y directo).
- `npx playwright test tests/e2e/smoke/bsc-chat-app04.spec.js` (desktop, mobile, tablet; requiere `BSC_PHP` y `PHPRC` con las extensiones): **96 pasan** (32 por proyecto). Servidor REST doble con versiones, idempotencia y permisos; datos sintéticos; cero errores de consola.
  - Cubre: estados de cada proveedor; guardar con doble clic (una sola `PUT`); la clave sintética no aparece en DOM, almacenamiento ni respuestas; formato inválido, 503/409/400/500 y respuesta perdida; borrar y generar con cancelar/Escape; clave perdida/distinta; archivo no escribible; sin `manage_options`; permiso retirado y sesión vencida en cada pantalla; filtros, paginación y errores del registro; revisión, exportación y vencimiento; borrado con frase exacta, 503 con la misma clave, 409, 500, parcial, 403; reparto y horario con cuerpo, clave y doble clic; sin desborde a 1440, 1120, 760 y 390 px y objetivos táctiles de 44 px.
- PHPCS: **no se pudo ejecutar** (no hay `vendor/bin/phpcs` en este checkout). Solo `php -l` implícito en la suite.

## Sitio real (https://bsc.local, simulación)

Probado antes de que el servidor perdiera las rutas (ver abajo):
- Las cuatro rutas cargan dentro de wp-admin; las cuatro `page=` antiguas redirigen a su ruta.
- Equipo: cruce de tramos rechazado sin petición; guardé el horario de «uwoi7s» (Lun y Mar 09:00–17:00, 200) y el reparto (automático, 20 min; 200). **Deshecho** borrando esas dos filas (`team_shifts`, `team_settings`, que estaban en 0). Quedan 2 filas nuevas en `events` (auditoría) que no se pueden quitar desde la interfaz.
- Proveedores: `GET providers` 200; campo `password`/`new-password`, vacío; una clave corta se rechaza en el cliente y el campo se vacía; 0 escrituras. **No cambié ninguna clave ni generé clave de cifrado.** Esas confirmaciones solo se probaron con el doble.
- Canales y Auditoría: `GET channel-setup` y `GET audit` devuelven **404** en el servidor (rutas sin conectar; ADM14 ya lo dejó pendiente en `Module`). La interfaz muestra «No se pudo leer…» con «Reintentar» (`real-1440-canales-404.png`, `real-1440-privacidad-404.png`). Por eso, revisar/exportar/borrar solo se probó con el doble.

## Lo que no funcionó o queda abierto

1. **`channel-setup` y `audit` sin controlador en el servidor real** (404). Hace falta enlazarlos en `Module`, fuera de este ticket.
2. **A mitad de la sesión, el sitio real dejó de registrar todas las rutas REST de `bsc-chat/v1`** (`rest_get_server()` da 0 rutas; también `control`, `team`, `providers`). El módulo sigue en simulación y `Module.php` no está modificado; `bsc-chat.env` ya no existe en `app/` y la clave de cifrado llegaba como variable o constante del servidor, así que sospecho un cambio de entorno ajeno (otro ejecutor o el mu-plugin de la demo). No lo investigué más ni toqué nada. Consecuencia: las capturas `real-*-servidor-sin-rutas.png` muestran ese estado roto; las capturas buenas de proveedores y equipo en real las revisé antes (1440 y 390) y se sobrescribieron al repetir la sonda, así que no quedan en disco. Quedan `real-1440-equipo-{cruce,guardado,reparto}.png`, `real-1440-proveedores-formato.png`, `real-1440-canales-404.png` y `real-1440-privacidad-404.png`, tomadas antes de la rotura.
3. Las capturas del doble en fullPage muestran la barra de WordPress a mitad de página cuando hay un diálogo (artefacto de `fullPage` con barra fija).
4. El bundle sigue siendo uno solo (71 KB gzip, bajo el límite de 150 KB), sin dividir por sección.

## Capturas (`APP04-capturas/`)

`app04-1440-*` y `app04-390-*` (doble): canales, proveedores (estados, guardada, borrar, generar, clave perdida), privacidad (registro, revisión, exportación, borrar), equipo (lista, reparto, horario), más `app04-390-privacidad-borrar` y `app04-390-equipo-horario`. Las revisé con Read; a 390 px no desbordan, el registro pasa a fichas y los botones ocupan el ancho.

## Riesgo y reversa

Aditivo, salvo 2 líneas en `Menu.php` y la configuración de `App.php`. Para revertir: quitar la llamada a `App::redirect_legacy_settings()` y las vistas PHP anteriores (intactas) vuelven a abrirse.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. PHPCS limpio en App.php y Menu.php (lo corrió el coordinador). La ficha se amplió con format.js, index.jsx, App.php y Menu.php. Las 404 del sitio real no vienen de APP04: la migración 019 de MKT01, todavía sin instalar, deja el esquema incompleto y el módulo no registra rutas. Se resuelve instalándola al integrar MKT01. Pendiente del servidor: channel-setup y audit dan 404 (falta conectarlos). Antes de producción: la revisión especializada de los campos de clave.

# ADM07 · Campañas: lista y ciclo de vida

Ejecutor: `sonnet-ADM07`. Rama `MVP2`, sin Git que cambie estado, sin red externa. Sección de la aplicación React (`#/campanas`), no una vista PHP.

## Qué hace

`app/src/sections/campaigns/Campaigns.jsx`, sobre las 6 rutas de MKT01 (`bsc-chat/v1/campaigns`, capacidad `bsc_chat_followup`):

- **Lista** (`GET campaigns?limit=50&status=`): nombre y segmento, estado, canal, audiencia («Sin armar» hasta que exista `built_at`), próxima salida (solo borrador, lista y programada) y acciones. Filtro de estado pedido al servidor.
- **Ciclo de vida** con los estados del contrato: borrador → lista para programar → programada → terminada, y cancelada.
  - Borrador: Armar audiencia, Cancelar.
  - Lista: Rearmar audiencia, Programar (con confirmación), Cancelar.
  - Programada: solo Cancelar (con confirmación). No se edita.
  - Terminada y cancelada: solo Detalle.
- **Detalle** (`GET campaigns/{id}`): segmento, salida, mensaje y conteo de la audiencia por estado.
- Cada escritura envía `{version}` y `Idempotency-Key`. El reintento reutiliza la clave; un 4xx la libera. 409 y 404 recargan la lista y avisan. 401 y 403 retiran los datos (permiso retirado / sesión vencida).
- Lista vacía: explica y ofrece «Abrir el constructor» (`#/campanas/nueva`). El constructor es ADM16 y aún no existe: esa ruta muestra «aún no está disponible» con «Volver a Campañas».
- Todo texto del servidor entra como texto de React; estados desconocidos se pintan como «Desconocido».

## Lo que el contrato no expone (no se inventó)

Pausar, reanudar, duplicar y archivar **no existen** en MKT01: no hay botones. Detener una campaña programada es Cancelar, que cancela los contactos abiertos. El estado `paused` no existe en `Campaign`: la pausa por presupuesto de MKT12 vive solo en la opción `bsc_chat_offer_pause_<campaña>` (MKT12 §6) y no llega a esta pantalla. El ticket habla de «pausada», «en aprobación», «activa» y «terminada»; la pantalla usa los cinco estados reales (`completed` se muestra «Terminada»). Falta decidir con el coordinador si se añade `paused` a `Campaign` y rutas pause/resume/duplicate/archive. Los criterios «Pausar una campaña programada evita su salida» no se cumplen tal cual; lo más cercano es Cancelar.

## Diff por archivo

| Archivo | Cambio |
|---|---|
| `plugins/bsc-chat/app/src/sections/campaigns/Campaigns.jsx` | Nuevo, la sección. |
| `plugins/bsc-chat/app/src/index.jsx` | Import y ruta `'/campanas': Campaigns`. |
| `plugins/bsc-chat/src/Admin/Screens.php` *(fuera de la lista; anotado)* | `APP_ONLY['bsc-chat-campaigns']` (título/etiqueta «Campañas», sección `campanas`, capacidad `bsc_chat_followup`, orden 10) y el slug en `RESERVED`. Sin esto la sección no aparece en la navegación. |
| `plugins/bsc-chat/src/Admin/App.php` *(fuera de la lista; anotado)* | `ROUTES['bsc-chat-campaigns'] => '/campanas'` (si no, la ruta derivaba `/campanas/campaigns`). |
| `plugins/bsc-chat/app/src/shell/*.jsx` | Sin cambios: la navegación sale de `config.sections`. |
| `sass/plugins/bsc-chat/assets/css/app.scss` | Bloque `.bsc-cmp*` (estado, acciones, detalle, miembros); reutiliza `.bsc-aut*`. |
| `plugins/bsc-chat/assets/css/app.css(.map)` | Compilados solo de `app.scss` (`sass app.scss:app.css`), sin tocar otros CSS. |
| `plugins/bsc-chat/assets/app/app.js(.map)`, `app.asset.php` | `npm run build:app`: 283 265 B, 80 723 B gzip. |
| `tests/e2e/smoke/bsc-chat-adm07.spec.js` | Nuevo, 15 pruebas × 3 proyectos. |
| `plugins/bsc-chat/tests/integration/APP01.php`, `APP05.php`, `F09.php` | Ajuste mínimo: la navegación pasa de 13 a 14 rutas y suma la sección `campanas`; con solo `bsc_chat_followup` se ve Campañas y Seguimiento; el descriptor de ejemplo `campaigns` de F09 pasa a `promos` porque el slug `bsc-chat-campaigns` ahora está reservado. |

No toqué `Module.php`, `Outreach`, `Analytics`, `Notify` ni `messages/`.

## Comandos y resultados

- `npm run build:app`, `lint:app-build`, `lint:js`, `lint:scss`, `lint:stylelint`, `lint:inline-styles`: OK.
- `bash tools/chat-test.sh APP01 APP05 MKT01`: pasan. Además `F09 ADM21 ADM02 ADM11 ADM18 IA25 OPS03`: 10 de 10.
- `npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm07.spec.js --workers=1` (con `BSC_PHP` y `PHPRC`): 45/45 (desktop, tablet, mobile).
- `bsc-chat-app01…app06.spec.js` en `desktop`: 123/123.
- Cubierto: navegación sin recargar y foco en el h1; sin permiso la sección no se ofrece y la ruta directa dice que no hay acceso; lista y acciones por estado; filtro; armar, programar y cancelar con versión y clave, doble clic en una sola solicitud, persistencia tras recargar; 503 con la misma clave; respuesta perdida; 409; 404 con «Reintentar»; sin red; 403 y 401; vacío con constructor; detalle con foco devuelto y Escape; XSS como texto; 390 px sin desborde.

## Sitio real https://bsc.local (cookie de administradora)

`#/campanas` carga con la entrada «Campañas» en la navegación; `GET campaigns?limit=50` responde **404** (rutas de MKT01 sin conectar en `Module.php`). La pantalla muestra «No se pudieron cargar las campañas. Puedes reintentar.» con «Reintentar»; reintentar vuelve a pedir (otro 404) y sigue estable. Sin errores de página; solo los «Failed to load resource 404». Sin desborde a 1440 ni 390. Solo lecturas, sin acciones.

## Capturas (`docs/chat-bsc/evidencia/ADM07-capturas/`, revisadas con Read)

`adm07-1440-{lista,programar,detalle,error-404,vacio-constructor}.png`, `adm07-390-{lista,programar}.png` (datos sintéticos del servidor simulado) y `real-{1440,390}-campanas.png` (sitio real con el 404).

## Lo que no funcionó / notas

- El `cookie.php` del scratchpad con el `php.ini` de Local falló (sin mysqli); con el `PHPRC` de `chat-test.sh` funcionó. Las advertencias de PHP entraban en la cookie: se descartaron stderr y saltos de línea.
- Primera captura: «WhatsApp» se partía en dos líneas y en móvil el nombre y el segmento quedaban en filas distintas; se corrigió (celda sin salto, nombre y segmento en un solo `span`).
- No se probó el flujo contra el servidor real: no hay rutas. Cuando `Module.php` conecte `CampaignsController::bind()` hace falta una prueba real de armar, programar y cancelar.
- Falta (decisión de producto): `paused`/pausar/reanudar/duplicar/archivar y la audiencia estimada «en vivo» son de fichas posteriores o de una ampliación de MKT01.

## Integración del coordinador

Ficha en modo rápido y solo local: la verificó el coordinador, sin revisor independiente. La ficha se amplió con Screens.php y App.php (APP_ONLY y ROUTES) y el ajuste de APP01, APP05 y F09. Pendiente: decidir si MKT01 incorpora el estado paused y las rutas para pausar, reanudar, duplicar y archivar; y conectar las rutas de campañas (hoy dan 404).

# APP01 · Base de la aplicación de Chat BSC en wp-admin

Ejecutor: sonnet-APP01. Rama `MVP2`. Sin Git que cambie estado; no se instaló nada ni se usó la red.

## Resumen

`admin.php?page=bsc-chat` es ahora la entrada «Chat BSC» del lateral. Monta `#bsc-chat-app` dentro de `.wrap`, con el lateral y la barra superior de WordPress visibles, y carga una aplicación de React de WordPress (`wp.element`, `wp.apiFetch`) compilada con esbuild.

- Router por hash (`#/inicio`, `#/asistente/conocimiento`): sin recarga; Atrás, Adelante y recargar funcionan. Al cambiar de vista el foco pasa al `h1`, cambia `document.title` y una región `aria-live` lo anuncia.
- Cabecera con franja rosa, marca, «Chat BSC», píldora de modo con texto, cola, pausa del bot y enlace «WordPress». Navegación de dos niveles con `aria-current`; en móvil cada nivel es un selector. Solo trae lo que el servidor permite.
- Las pestañas cuya sección aún no existe en la aplicación enlazan a su URL PHP; abrir su ruta por hash muestra un aviso con el enlace.
- `api.js` sobre `wp.apiFetch` (nonce, `Idempotency-Key` en cada escritura, 401/403/409/5xx y sin red traducidos a estados comunes). `live.js` con `subscribe(topic, handler)`.
- Estados comunes: cargando, vacío, error recuperable, sesión vencida (enlace a iniciar sesión), permiso retirado, sin red.
- Inicio migrado con paridad: misma ruta REST (`control`, `pause`), mismos textos y reglas, incluida la pausa y la reanudación con confirmación, alcance y clave por canal.

## Archivos

Nuevos (todos de la lista de la ficha salvo lo indicado):

| Archivo | Qué es |
|---|---|
| `plugins/bsc-chat/src/Admin/App.php` | Registra la página, calcula su capacidad, arma la configuración inicial y dibuja el contenedor |
| `plugins/bsc-chat/app/src/index.jsx`, `router.js`, `api.js`, `live.js` | Arranque, router por hash, cliente REST, capa `live` |
| `plugins/bsc-chat/app/src/shell/{Shell,Header,Nav,States}.jsx` | Carcasa, cabecera (con el diálogo de pausa), navegación y estados comunes |
| `plugins/bsc-chat/app/src/sections/home/Home.jsx` | Inicio |
| `plugins/bsc-chat/assets/app/app.js`, `app.js.map`, `app.asset.php` | Compilado versionado |
| `sass/plugins/bsc-chat/assets/css/app.scss`, `plugins/bsc-chat/assets/css/app.css`, `app.css.map` | Estilos, acotados a `#bsc-chat-app` |
| `tools/build-bsc-chat-app.cjs`, `tools/check-app-build-sync.js` | Compilación y comprobación de sincronía |
| `plugins/bsc-chat/tests/integration/APP01.php`, `tests/e2e/smoke/bsc-chat-app01.spec.js` | Pruebas |
| `docs/chat-bsc/evidencia/APP01-capturas/` | Diez capturas |

Modificados:

- `package.json`: scripts `build:app` y `lint:app-build`; este último entra en `lint`.
- `plugins/bsc-chat/src/Admin/Menu.php` (+27/−8): si existe `App`, `add_menu()` la registra como la única entrada visible y esconde todas las pantallas PHP, incluida la de entrada anterior; `Menu::entry()` devuelve `bsc-chat`, así que el resaltado de BSC → Chat BSC sigue en cualquier pantalla del módulo. Reinicia `App` junto a los demás estáticos. Usa `class_exists( App::class )`, de modo que un arranque sin `App` (F09, ADM21, OPS07 las cargan a mano) conserva el comportamiento anterior sin tocar esas pruebas.
- `plugins/bsc-chat/src/Admin/Assets.php` (+23): en la pantalla de la aplicación encola `css/app.css` (después de `tokens.css`) y `app/app.js` en el pie, con las dependencias y la versión de `app.asset.php`. No añade `bsc-chat-screen`, que es la clase que oculta el lateral y la barra.

No se tocó `Screens.php`, `generated/copy.php`, `openapi.yaml`, tablero ni `estado.json`. La ficha `estado.json` aparecía modificada antes de empezar y no es mío.

## Decisiones

- **Capacidad de la página.** No hay un permiso nuevo: `App::capability()` es el de la primera pantalla que la persona puede ver. Quien abre alguna pantalla del módulo abre la aplicación; cada sección y cada ruta REST siguen exigiendo el suyo.
- **Configuración sin secretos.** `data-config` lleva modo, URL REST, nonce de `wp_rest` (el que WordPress entrega a cualquier script de wp-admin), permisos, `appUrl`, `loginUrl`, secciones permitidas con su ruta y URL PHP, y la lista de rutas conocidas (para decir «Sin acceso» y no «no existe»). La aplicación lo borra del DOM al montar.
- **Un `div` y no `<main>`.** wp-admin ya envuelve la página en `role="main"`; un segundo `main` duplicaría el punto de referencia. El `h1` de cada vista es el título de la pantalla («Centro de control»); la cabecera usa «Chat BSC» como texto, no como `h1`.
- **Contenedor y no ventana.** Móvil y tableta se deciden con `@container` sobre `#bsc-chat-app` (760 y 1120 px), porque el lateral de WordPress ocupa 160, 36 o 0 px.
- **`wp-i18n`.** No se importa: los textos son en español y no hay traducciones. La dependencia llega igual por `wp-api-fetch`. `app.asset.php` declara `wp-api-fetch` y `wp-element`.
- **`live`.** Tema `control` cada 3 s con `ETag`/`If-None-Match` (el servidor actual no emite `ETag`; la capa lo aprovecha cuando la ruta lo haga). Líder por concesión en `localStorage` (vence a los 6 s, se renueva cada 2 s) y reparto con `BroadcastChannel`; sin `BroadcastChannel` cada pestaña consulta sola. Espera ×2 ante un error hasta 60 s. Un 401/403 detiene el tema hasta un reintento. Oculta: no consulta y suelta el liderazgo; al mostrarse consulta de inmediato. Cambiar a WebSockets es pasar otro `transport` a `createLive` (la forma está documentada en el encabezado de `live.js`).
- **Cobertura extra.** Una recuperación con respuesta 304 tras una falla reenvía el último dato vigente; sin eso la vista habría quedado en «No se pudo actualizar» para siempre (lo encontró la prueba).

## Comandos y resultados

| Comando | Resultado |
|---|---|
| `npm run build:app` | `app.js` 27 677 B, 9 870 B comprimido (gzip). Dependencias: `wp-api-fetch`, `wp-element` |
| `npm run lint:app-build` | pasa. Se comprobó que falla si la fuente cambia sin recompilar (APP01 lo detectó a mitad de trabajo) |
| `npm run lint:js`, `lint:scss`, `lint:scss-quality`, `lint:stylelint`, `lint:inline-styles`, `lint:encoding` | pasan |
| `npm run lint:css-build` | falla por tres CSS ajenos sin entrada Sass: `plugins/bsc-chat/assets/css/customer.css`, `plugins/talleres/admin.css`, `plugins/talleres/talleres.css`. `app.css` no figura en los errores |
| `npm run lint:local-urls` | falla por `.Codex/tmp/checkout-ui-auth.php:4` (`bsc.local`), ajeno |
| `bash tools/chat-test.sh APP01 ADM21 F09 F01 OPS07 WEB05` | 6 de 6 |
| `bash tools/chat-test.sh` (suite completa) | 110 de 111; el fallo era APP01 porque edité `Shell.jsx` mientras corría; recompilado, APP01 pasa. Ejecución de las seis anteriores después: 6 de 6 |
| `tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist` sobre `App.php`, `Menu.php`, `Assets.php` | sin avisos |
| `tools/php-vendor/bin/phpstan analyse` sobre esos tres | sin errores |
| `bash tools/chat-test.sh --php -l` sobre `App.php`, `Menu.php`, `Assets.php` | sin errores de sintaxis |
| `git diff --check` en lo modificado | limpio |
| `npx playwright test tests/e2e/smoke/bsc-chat-app01.spec.js --workers=1` | 13 de 13 en `desktop`, 13 de 13 en `mobile`, 13 de 13 en `tablet` |

`APP01.php` corre en orden directo, inverso y directo, y cubre: la página es la única entrada visible y se registra con su capacidad (y las 13 pantallas PHP siguen registradas y accesibles); la capacidad sigue a la primera pantalla visible; sin permisos no hay página, salida ni recursos; módulo apagado, sin página; la configuración inicial no expone secretos (se ponen claves de ensayo en el entorno y se buscan en la página y en las claves del JSON); la asesora solo recibe sus secciones; los recursos solo se encolan en la aplicación; lo compilado coincide con las fuentes (hash de `app.asset.php` y recompilación en memoria).

El spec de Playwright prueba: carga dentro de wp-admin con lateral y barra visibles y paridad de Inicio; navegación sin recarga (marca en `window` que sobrevive), Atrás/Adelante/recargar/enlace directo, foco en el `h1`, título y aviso; pestañas no migradas con su URL PHP; teclado (orden, foco de 2 px, objetivos de 44 px, diálogo con retorno de foco); pausa con clave por canal y reanudación de un canal; conflicto 409 y 403 al pausar; sin red, 500, 403 y 401 con recuperación; persona sin permiso; `live` con reloj simulado (3 s, `ETag`, retroceso 6 s/12 s, parada con 403); `live` pausada con la pestaña oculta; una sola pestaña líder con dos pestañas y relevo; móvil con selectores y sin desborde a 390, 768, 820, 1024, 1440 y 1920 px, con el lateral expandido y plegado; movimiento reducido.

## Capturas (`docs/chat-bsc/evidencia/APP01-capturas/`)

Revisadas con Read.

- `app-1440-inicio.png` y `php-1440-inicio.png`; `app-390-inicio.png` y `php-390-inicio.png`: lado a lado con la vista PHP de Inicio. Mismos colores, tipografía, franja rosa, tarjetas, alertas e insignias. Diferencias conocidas: la aplicación va dentro de wp-admin (tarjeta blanca con borde en el área de contenido y el lateral a la izquierda) y alinea el contenido a la izquierda; la vista PHP oculta el lateral y lo centra. La línea de gasto de IA se ve a 15 px en negrita; en la vista PHP WordPress la reduce a 13 px por su estilo de `p`, así que la aplicación sigue lo que el diseño pretendía.
- `app-1440-inicio-plegado.png`, `app-1920-inicio.png`, `app-1920-inicio-plegado.png`: lateral expandido y plegado en pantallas grandes.
- `app-1440-asistente.png`, `app-390-asistente.png`: navegación de dos niveles y su versión de selectores.
- `app-1440-asesora.png`: persona con solo lectura; solo ve sus secciones.

## Peso

- `app.js`: 27 677 B sin comprimir, 9 870 B en gzip. Objetivo de APP.md: menos de 150 KB comprimido.
- `app.css`: 10 955 B, 2 261 B en gzip.
- `app.js.map`: 33 219 B, sin contenido de fuentes (rutas relativas).

Cada sección se cargará por separado cuando se migre; hoy el único código de sección es Inicio.

## Lo que no se probó

- **wp-admin real.** No hay credenciales de administrador en este equipo. Las pruebas montan la salida real de `App::render()` en una carcasa con las hojas reales de WordPress (`common`, `forms`, `admin-menu`, `admin-bar`, colores) y los scripts reales `wp-element` y `wp-api-fetch` del sitio local, pero el lateral es un HTML mío con seis entradas, no el menú real, y no se ejecutó el JavaScript de wp-admin (plegado automático entre 783 y 960 px, botón de menú móvil). El plegado se probó con la clase `folded` fija. Falta una pasada manual con una sesión de administradora y otra de asesora.
- Que WordPress registra de verdad la página y resalta BSC → Chat BSC: se probó con un doble de `add_submenu_page`, igual que ADM21.
- `wp-api-fetch` con las capas de middleware que WordPress añade al encolarlo (raíz y nonce): el cliente pasa URL y `X-WP-Nonce` propios, que esas capas respetan, pero no se vio con las capas puestas.
- Lector de pantalla real, dispositivos físicos, Safari/WebKit y Firefox: solo Chromium.
- Redirecciones de las URL PHP antiguas a la aplicación: no son de esta ficha (APP05); hoy las dos conviven.
- `npm run lint` completo: pasa lo que toca a esta ficha; `lint:css-build` y `lint:local-urls` fallan por archivos ajenos (arriba). `lint:php` (`node tools/lint-php.js`) pasa sin errores de sintaxis; además PHPCS y PHPStan sobre lo tocado.
- Specs de Playwright de otras fichas (ADM01 y demás): no se ejecutaron. Sus vistas PHP no cambian; solo cambia qué entrada ve el lateral.
- El mapa `app.js.map` queda fuera del ZIP del tema (`bundle-theme.js` excluye `.map`): en producción `app.js` apunta a un mapa que no existe, sin efecto salvo con las herramientas de desarrollo abiertas.

## Riesgo y reversión

- **Riesgo medio-bajo.** Cambia el destino de la entrada del lateral: antes abría Inicio en PHP, ahora abre la aplicación. Los enlaces antiguos `admin.php?page=bsc-chat-*` siguen funcionando con su permiso. Si `app.js` no carga, la página muestra «Cargando Chat BSC…» o, si falla al montar, un aviso con instrucciones; entonces las URL PHP siguen siendo el camino.
- **Cosas a vigilar.** `Menu.php` y `Assets.php` los comparten F09, ADM21, OPS07 y WEB05; las cuatro pasan. La concesión de liderazgo usa `localStorage`; un navegador que lo bloquee hace que cada pestaña consulte sola.
- **Reversión.** Restaurar `Menu.php`, `Assets.php` y `package.json` desde HEAD; borrar `App.php`, `plugins/bsc-chat/app/`, `plugins/bsc-chat/assets/app/`, `app.scss`, `app.css(.map)`, las dos herramientas, `APP01.php`, el spec y esta evidencia. Con solo restaurar `Menu.php` la entrada vuelve a abrir Inicio en PHP y la aplicación queda inaccesible por el lateral, sin otro efecto.

## Integración del coordinador

**Verificación en el wp-admin real del sitio Local.** Usé una cookie de administradora generada por CLI y Playwright en modo de solo lectura.

- `admin.php?page=bsc-chat` responde 200. La aplicación se monta dentro de wp-admin, con el lateral y la barra visibles, y «Chat BSC» queda marcada como actual.

**Fallo encontrado y corregido**

- **Síntoma:** Inicio mostraba «No se pudo cargar el centro de control» porque `GET /control` respondía 400.
- **Causa:** `wp.apiFetch` añade `_locale=user` a cada petición, y la validación estricta de `Routes` lo rechazaba como parámetro desconocido. Las pruebas no lo detectaban porque usan una carcasa que no añade ese parámetro.
- **Corrección:** `Routes.php` descarta solo `_locale=user`, el parámetro estándar de WordPress, igual que ya hacía con `rest_route`. Cualquier otro parámetro desconocido se sigue rechazando.
- **Resultado:** `/control` responde 200, Inicio muestra canales, atención y gasto, y la consola no registra errores.

**Cambios en `package.json`**

- Se añade `lint:chat-copy`, el chequeo de CON01, a `npm run lint`.

**Pendiente**

- `lint:css-build` y `lint:local-urls` fallan por archivos ajenos a esta ficha: `customer.css`, `talleres` y `.Codex/tmp`.
- El foco visible en el `h1` tras navegar es muy marcado; queda para APP02.

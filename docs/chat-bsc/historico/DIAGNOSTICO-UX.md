# Diagnóstico de la app de administración de BSC Chat

> Archivo histórico. Para decidir qué ejecutar, consultar la [guía de continuidad](../CLAUDE.md).

Medición histórica anterior a los cambios en el shell de WordPress. Contrastar cada hipótesis con [las pruebas por rol](../plan/PRUEBAS-ADVERSARIALES.md) y las fichas UX y PERF del [plan vigente](../plan/ROADMAP-PRODUCCION.md) antes de modificar.

Fecha de medición: 2026-12-20. Entorno: https://bsc.local (Local, PHP 8.2 con la cola de Action Scheduler en `shutdown`), Chromium con Playwright, sesión de administradora.
No se cambió ningún archivo del repo (`git status` limpio antes y después). Las compilaciones se hicieron en una copia en `uxdiag\buildcopy\`.
Capturas: `uxdiag\shots\` (15 secciones × 1440 y 390 px), `uxdiag\frames\` (cuadros de carga con su marca de tiempo) y hojas de contactos `sheet-seg-cold.png`, `sheet-seg-warm.png`.
Datos crudos: `c1440.json`, `c390.json`, `probe-warm-1440.json`, `ux.json`.

Ruta base de código: `plugins/bsc-chat/` dentro del tema. SCSS: `sass/plugins/bsc-chat/assets/css/app.scss`.

---

## Resumen: dónde está el problema

1. **El «cuadro de texto» en los títulos no es un fallo de carga de CSS. Es el anillo de foco del `h1`.** Cada vez que cambias de sección dentro de la app, el código llama a `focus()` sobre el título y el CSS le pinta un borde de 1 px. Aparece a los 7–16 ms de navegar y se queda hasta que haces clic en otro sitio. No hay FOUC (flash de contenido sin estilo) en el CSS de la app: el `h1` siempre se crea con hoja de estilos cargada.
2. **La lentitud viene sobre todo de WordPress, no de la app.** En una carga en frío, la app aporta 101 KB de los 1.277 KB de JS transferidos (8 %) y unos 60 ms de CPU. El tiempo hasta el primer píxel (0,95–1,3 s) y las 64 etiquetas `<script>` son del administrador de WordPress.
3. **La app sondea cada 2–3 s sin que el servidor soporte `304`.** El servidor nunca envía `ETag`, así que cada sondeo ejecuta una petición REST completa de unos 200 ms.
4. **Selectores sin aspecto de selector, tres niveles de pestañas y textos técnicos** explican la sensación de «no sé qué hay que hacer».
5. **`compile:css` y `build:app` funcionan. `lint:css-build` falla** por CSS ajenos a la app (admin de productos y showroom, Talleres), y eso hace fallar `npm run lint`.

---

## Hallazgos priorizados

### H1 (alta) · El título aparece dentro de una caja tras cada cambio de sección

- **Evidencia.**
  - En `ux.json`, las 14 secciones recorridas dentro de la app (todas menos Inicio, la de partida) dan `h1Focused: true` con `outline: solid 1px`, y el `h1` es la sección (`Seguimiento`, `Campañas`, `Reportes`…).
  - Captura `shots/1440-campanas.png`: «Campañas» con borde granate. `shots/1440-ajustes_proveedores.png`: el borde ocupa todo el ancho de la página porque el `h1` es un bloque. `shots/390-automatizaciones_seguimiento.png`: lo mismo en móvil.
  - `sheet-seg-warm.png`: a 16 ms del `hashchange` el título ya tiene la caja, y a 276 ms (cuando llegan los datos) sigue.
  - En la carga en frío no ocurre (`first.current` evita el foco), por eso el síntoma es «a veces».
- **Causa raíz.**
  - `app/src/shell/Shell.jsx:104-105`: `if (heading) heading.focus();` (el `heading` se obtiene en la línea anterior con `main.current.querySelector("h1")`).
  - `sass/plugins/bsc-chat/assets/css/app.scss:59-64`: `h1:focus, h1:focus-visible { outline: 1px solid $focus; outline-offset: 4px; }`.
  - `States.jsx:10`: el `h1` lleva `tabIndex="-1"`.
- **Corrección.**
  - Mantener el foco por accesibilidad (lectores de pantalla) pero sin contorno visible cuando el foco lo movió el código: `h1[tabindex="-1"]:focus:not(:focus-visible) { outline: 0 }`. Alternativa: quitar el contorno del `h1` y dejar el `aria-live` de `Shell.jsx:101-103` como único aviso.
  - Si se prefiere ver el foco, que desaparezca a los 600 ms. Hoy se queda hasta el siguiente clic.

### H2 (alta) · Parpadeo de estado al cargar: caja blanca «Cargando Chat BSC…» y cabecera que cambia

- **Evidencia (`sheet-seg-cold.png`, `frames/cold-1440-automatizaciones_seguimiento-*`).**
  - 1021 ms: aparece el administrador de WordPress con una caja blanca de «Cargando Chat BSC…».
  - 1268 ms: monta la app. El botón de la cabecera dice «Pausar bot» (deshabilitado).
  - 1736 ms: llega `control` y el botón pasa a «Reanudar bot», con el texto «13 en espera · 16 h 21 min».
  - Mediciones en frío, 1440 px: caja de carga visible de 230 a 330 ms (primer pintado 948–1332 ms, montaje 1216–1589 ms).
  - Mediciones en móvil: el texto de la cabecera se envuelve a otra línea y empuja todo 48 px (CLS 0,060–0,066 en las 7 rutas; fuente: `DIV.bsc-app__main 423→471`, `A.bsc-app__wp 198→246`).
- **Causa raíz.**
  - `src/Admin/App.php:427`: el esqueleto PHP es solo un `<p>` de texto, sin forma ni altura de la cabecera.
  - `app/src/shell/Header.jsx:167`: `{allPaused ? 'Reanudar bot' : 'Pausar bot'}` se pinta antes de tener `summary` (`disabled={!summary}` en la línea 164).
  - `Header.jsx:118-125`: el estado y la cola dependen de `control.summary`.
- **Corrección.**
  - Mientras `summary` es null, mostrar el botón con una etiqueta neutra («Bot») o un esqueleto del mismo ancho.
  - Reservar la línea de estado (`min-height`) en la cabecera para que no empuje el contenido en móvil.
  - Dar al `<p class="bsc-app__boot">` (`App.php:427`) la altura y el fondo de la cabecera rosada, para que no cambie la caja al montar.

### H3 (alta) · Los selectores parecen texto: sin borde, sin flecha, y sin la etiqueta visible

- **Evidencia.**
  - `sel.cjs`: en Seguimiento y Campañas los `select` tienen `border 0`, fondo transparente y `font-size 14px`. Las etiquetas «Canal» y «Estado» están ocultas por `font-size: 0`. En pantalla se ve «Todos los canales / Todos los estados» como texto suelto (`shots/1440-automatizaciones_seguimiento.png`).
  - Los 30 selectores medidos tienen `appearance: none`. Los que sí tienen borde («Tono: Cercano», «Emojis», «Canal de prueba») tampoco muestran flecha (`shots/1440-asistente_personalidad.png`).
- **Causa raíz.**
  - `app.scss:3109-3118`: `.bsc-aut__filters label { font-size: 0 }` y `select { border: 0; background: transparent }`.
  - Conflicto con WordPress: `forms.css` del administrador pone `appearance: none` y la flecha como imagen de fondo del `select`. El reset de la app (`app.scss:1020-1027`, `background: #fff`) borra esa imagen y no la sustituye.
  - La lista de `appearance: auto` en `app.scss:3544, 3619, 4149` es puntual y no cubre estos casos.
- **Corrección.**
  - Una regla única para todo `select` de la app: borde, `appearance: none` más una flecha propia con `background-image` (SVG en data-URI), `padding-right: 32px`.
  - Quitar `font-size: 0` y `border: 0` de `.bsc-aut__filters` y mostrar «Canal», «Estado» como etiqueta pequeña.

### H4 (alta) · Cada petición REST cuesta ~200 ms y la app sondea sin `304`

- **Evidencia.**
  - `etag.cjs`: `control`, `threads` y `followups` responden 200 con `Cache-Control: no-store` y **sin cabecera `ETag`**.
  - `poll.cjs`, 14 s en Conversaciones: 9 × `threads` (cada 2 s) y 6 × `control` (cada 3 s), todas 200 con cuerpo completo (4,7 KB y 1 KB). Un administrador con la pestaña visible genera unas 30 peticiones por minuto en Conversaciones y 20 en las demás secciones.
  - `restbench.cjs`: base de REST en este sitio ≈ 210–260 ms con cualquier ruta, incluso `wp/v2/types`. Con `/bsc-chat/` en la URI (cola corriendo) la mediana es 232–257 ms; con la ruta codificada (sin cola) 205–259 ms. La diferencia no es medible con la cola vacía.
  - Las dos peticiones «paralelas» de la carga se serializan en Local: `followups` TTFB 232 ms y `control` 419 ms, es decir 232 + ~190 (`c1440.json`).
- **Causa raíz.**
  - `app/src/live.js:24-26` declara `interval: 3000` y `2000` y el cliente envía `If-None-Match` (`api.js` `conditional`), pero `grep -ri etag plugins/bsc-chat/src` devuelve 0 resultados: ninguna ruta emite `ETag` ni responde 304.
  - Cada sondeo arranca WordPress completo (`bsc-chat-local.php` solo añade trabajo en `shutdown`).
- **Corrección.**
  - Emitir `ETag` (hash del cuerpo o de la versión) y responder 304 en `control` y `threads`. El cuerpo vacío no evita el arranque de WP, pero reduce bytes y trabajo de React.
  - Subir los intervalos a 5–10 s fuera de Conversaciones, y no sondear `control` en vistas que no lo usan salvo para la cabecera.
- **Sobre el mu-plugin.** `bsc-chat-local.php` ejecuta `ActionScheduler_QueueRunner` en `shutdown` tras cada petición `/bsc-chat/`. El PHP de Local es CLI/CGI y no tiene `fastcgi_finish_request` (`function_exists` → false), así que si hay acciones pendientes la respuesta tarda en cerrarse. Con la cola vacía no se midió retraso. Con acciones pendientes no se pudo medir sin crear datos: queda pendiente.

### H5 (media-alta) · El tiempo hasta ver contenido es 1,7–2,3 s, y casi todo es WordPress

- **Evidencia, carga en frío a 1440 px (`c1440.json`).**

| Sección | TTFB doc | Primer pintado | Montaje de la app | Contenido útil (último cuadro) |
|---|---|---|---|---|
| inicio | 667 ms | 948 ms | 1226 ms | 1,71 s |
| conversaciones | 1041 ms | 1260 ms | 1498 ms | 2,29 s |
| seguimiento | 865 ms | 1296 ms | 1574 ms | 2,01 s |
| asistente | 1057 ms | 1332 ms | 1610 ms | 2,23 s |
| campañas | 659 ms | 1000 ms | 1346 ms | 1,82 s |
| reportes | 720 ms | 968 ms | 1227 ms | 1,93 s |
| ajustes | 900 ms | 1156 ms | 1411 ms | 1,90 s |

  - TTFB del documento: 0,62–0,92 s repetido con `curl` (5 muestras), igual que cualquier pantalla de WordPress (`index.php` 0,77–1,47 s). La primera petición tras un rato de inactividad tardó 3,95 s (OPcache frío). Un `edit.php?post_type=page` tarda 2,3–4,8 s y pesa 8,4 MB.
  - La app, una vez montada, tarda 0,26–0,69 s en tener datos (peticiones de 0,2–0,5 s).
  - En navegación interna el título aparece a los 7 ms y los datos a 270–280 ms (`probe-warm-1440.json`).
- **Causa raíz.** El tiempo hasta el primer píxel y hasta el montaje es el del administrador de WordPress (ver H6). Ninguna sección bloquea la pantalla entera esperando a una petición: la cabecera, la navegación y el título se pintan antes que los datos.
- **Corrección.** Ver H6 y H4. Dentro de la app queda poco que ganar en tiempo.

### H6 (media-alta) · La página carga 64 scripts y 3,2 MB de editor de bloques que la app no usa

- **Evidencia (`c1440.json`, Seguimiento en frío).**
  - 64 scripts: 1.277 KB transferidos y 4.045 KB descomprimidos. 7 hojas de estilo: 139 KB / 643 KB.
  - Subconjunto del editor de bloques, comandos y datos del núcleo (`block-editor` 1.378 KB, `components` 817 KB, `core-data` 226 KB, `blocks`, `commands`, `abilities-api`, `rich-text`…): 979 KB transferidos / 3.175 KB descomprimidos, es decir el 77 % del JS.
  - La app: `app.js` 101 KB transferidos / 364 KB; `app.css` 12 KB transferidos / 82 KB.
  - Peticiones externas en el administrador: `stats.wp.com/w.js`, `pixel.wp.com/g.gif`, `secure.gravatar.com`.
  - `metrics.cjs` (3 repeticiones cada una): CPU de script 242–270 ms con todo. Sin `app.js`: 225–238 ms. Con los scripts del editor bloqueados: 76–81 ms. Montón de JS 19,8 MB frente a 5,9 MB. La app suma ≈30 ms de script y ≈20 ms de layout; el editor suma ≈170 ms de script y 14 MB.
  - Tareas largas (>50 ms) por carga: 1–5, de 50–148 ms, todas antes del montaje.
- **Causa raíz.** Las dependencias de la app son solo `wp-api-fetch` y `wp-element` (`assets/app/app.asset.php`). El resto lo encola la paleta de comandos de WordPress y WooCommerce en todas las pantallas del administrador (`wp-commands`, `wp-core-commands`, `wc-admin-scripts/command-palette`, Jetpack Stats). `Assets.php:64-70` no los quita en la pantalla de la app.
- **Corrección.** En `Assets::enqueue_app()`, para la pantalla de la app, desencolar `wp-commands`, `wp-core-commands`, `wp-block-editor`, `wp-blocks`, `wp-core-data`, `wp-components` y los de la paleta de WooCommerce. Medir antes y después: el objetivo es bajar el primer pintado y los 14 MB de montón. Hay que comprobar que nada en el administrador falla sin ellos.

### H7 (media) · Tres niveles de pestañas con nombres repetidos y un título que repite la pestaña

- **Evidencia.**
  - `shots/1440-automatizaciones_seguimiento.png`: el nivel 1 «Automatizaciones», el nivel 2 «Seguimiento / Acciones internas», el título «Seguimiento», el nivel 3 «Actividad / Pedidos / Carritos / Autorizaciones» y un `h2` «Mensajes de seguimiento». «Seguimiento» sale cuatro veces; en la parte alta ocupa 4 filas (~300 px) antes del contenido.
  - `shots/1440-asistente_personalidad.png`: dos niveles de pestañas con el mismo nombre, «Personalidad» (nivel 2) y «Personalidad» (nivel 3); el título es «Asistente BSC».
  - En móvil la cabecera, los dos selectores «Sección» y «Pestaña» y el aviso de WordPress ocupan 505 px de 844 antes del título (`shots/390-automatizaciones_seguimiento.png`).
  - `shots/1440-reportes.png`: 5 pestañas, botón «Demanda perdida y objeciones» y «Exportar CSV» en el mismo nivel visual.
- **Causa raíz.** Nav de dos niveles (`shell/Nav.jsx`) más pestañas internas por vista (`Followups.jsx:260-264`, `assistant/common.jsx`, `Reports.jsx`). No hay una regla de jerarquía común.
- **Corrección.**
  - Una regla: el título de la página es el nombre de la pestaña activa; las pestañas internas llevan un nombre distinto del título.
  - Quitar el `h2` que repite el título («Mensajes de seguimiento» bajo «Seguimiento»).
  - Pasar «Automatizaciones» y «Reglas de envío» a una fila de acciones secundaria.
  - En móvil, plegar la cabecera: un solo selector o la navegación en un menú.

### H8 (media) · Textos técnicos y estados vacíos sin siguiente paso

- **Evidencia (`ux.json`, capturas).**
  - Nombres de contacto con identificador: «Contacto 1b26b5af», «Contacto e26bbc70» (`shots/1440-conversaciones.png`).
  - Jerga en la interfaz: «ruta no disponible» (`Builder.jsx:232`, `Results.jsx:170`), «Webhook» (3 veces en Canales), «token» (4 veces en Proveedores), `BSC_CHAT_DEEPSEEK_KEY` y la ruta `<sitio>/bsc-chat.env` (`Providers.jsx`), «Ficha», «Cobertura de la atribución», «ROAS», «hechos asentados», «episodios», «tema» (en Personalidad y Conocimiento).
  - Reportes sin datos apila 5 avisos amarillos en negrita, uno de ellos «las cifras no están disponibles (no son cero)» (`shots/1440-reportes.png`); no dice qué hacer.
  - Vacíos sin acción: «Nada pendiente.» (Inicio); «No hay seguimientos para estos filtros.» (Seguimiento); «Sin dato» / «No hay anuncios con datos en este período.» (Reportes). En Conversaciones dos paneles repiten «Selecciona una conversación» (centro y «Detalle»).
  - «Reanudar bot» en el encabezado sin explicar qué canales están en pausa: el panel de Inicio sí lo dice («WhatsApp — En pausa»).
  - Pantallas largas: Privacidad mide 12.908 px de alto en móvil; Autonomía 4.277 px (`ux.json`).
  - El único texto de «404» es «No encontramos esta sección» (`States.jsx:102`). Ninguna sección migrada cae hoy en el estado «legada» (`States.jsx:94`).
- **Causa raíz.** Los textos están escritos para quien construyó el sistema (la parte de ingeniería), no para la asesora. `lint:chat-copy` pasa porque comprueba el copy contra un contrato, no su claridad.
- **Corrección.**
  - Sustituir los identificadores por un nombre amigable cuando no hay nombre («Clienta nueva · WhatsApp 16:25»).
  - Esconder rutas de archivo, nombres de variable y «webhook» bajo «Detalles técnicos» plegado, solo para administradoras.
  - Cada vacío con una acción: «Aún no hay campañas → Crear campaña» (ya existe en Campañas, falta en el resto).
  - Reportes: un aviso resumen en vez de cinco.
  - Dividir Privacidad y Autonomía en secciones plegables o en pestañas.

### H9 (media) · Inconsistencias de componentes entre secciones

- **Evidencia (`sel.cjs`, 15 secciones).**
  - Altura de campos: 40 px (fechas de Reportes), 44 px (texto y select), 48 px (hora y fecha en Personalidad y Privacidad). Radio 4 px en los campos aunque el SCSS dice 8 px en `app.scss:1015`; botones con radio 4 px y el botón de pausa con 28 px.
  - Botones: «Guardar borrador» y «Publicar borrador» en gris deshabilitado; «Guardar» en negro; «Calendario», «Actualizar» y «Reanudar» en contorno; «Reglas de envío» y «Nueva campaña» en negro (`shots/1440-asistente_personalidad.png`).
  - Etiquetas pegadas al campo: «Comprobar día» y «Comprobar hora» sin espacio (`shots/1440-asistente_personalidad.png`, zona «Comprobar el horario»).
  - Radios de «Canal» en Reportes con aspecto deshabilitado aunque son operables (`shots/1440-reportes.png`).
  - El fondo de página (gris de WordPress), el contenedor blanco con borde y las tarjetas gris claro: tres niveles de «caja» sin jerarquía clara.
  - Tipografía: la app usa `Helvetica, Arial` (`app.scss:17`); WordPress usa su pila de sistema. Visible en la comparación entre la barra lateral y el contenido.
  - Archivo `app.scss` de 4.333 líneas con 294 bloques de clase de primer nivel, sin partes.
- **Causa raíz.** Cada sección define su propio bloque de estilos (`bsc-aut__`, `bsc-cmp__`, `bsc-set__`, …) en lugar de componentes comunes de campo, botón y tarjeta.
- **Corrección.**
  - Definir tokens de altura de control (44 px), radio, separación y jerarquía de botón (primario negro, secundario contorno, deshabilitado claro con texto).
  - Reutilizarlos en todas las secciones.
  - Trocear `app.scss` por sección en parciales (`_shell.scss`, `_forms.scss`, `_cards.scss`).

### H10 (media) · La compilación: lo de la app funciona; `lint:css-build` falla por otro lado

- **Evidencia (copia en `buildcopy\`, comandos del repo).**
  - `npm run build:app`: 0,9 s; `app.js` 373.483 B (103.331 B gzip); `app.js`, `app.js.map` y `app.asset.php` **idénticos byte a byte** a los versionados. Sin errores ni advertencias.
  - `npm run compile:css` (`sass sass:./`): compila **37 entradas** en 2,0 s, sin salida. `app.css` idéntico al versionado.
  - `npm run lint:app-build`: pasa (1,5 s). `lint:scss`, `lint:scss-quality`, `lint:chat-copy`, `lint:js`, `lint:encoding`, `lint:inline-styles`, `lint:php` y `npx stylelint "sass/**/*.scss"` (7 s): pasan, sin advertencias.
  - **`npm run lint:css-build` falla** con 6 errores (`lint-css.txt`):
    - `admin/bsc-products.css` y `admin/bsc-showroom.css` no coinciden con su SCSS: al recompilar, el repo tiene reglas que el SCSS no tiene (por ejemplo `.bsc-admin-products__col-offer`, `.bsc-showroom__deposit-line`). Retoques a mano en el CSS compilado.
    - Cuatro CSS sin entrada Sass: `plugins/bsc-chat-demo/admin.css`, `plugins/bsc-chat/assets/css/customer.css`, `plugins/talleres/admin.css`, `plugins/talleres/talleres.css`.
  - Como `npm run lint` encadena `lint:css-build` (`package.json`), el lint completo falla aunque el CSS de la app esté sincronizado.
  - `compile:css` compila todo el tema (37 archivos) de una vez; es rápido, pero cualquier ejecución reescribiría los 2 CSS de admin y borraría los retoques a mano.
  - Detalle: `app.js` (03:50) y `app.css` (03:53) se compilaron con tres minutos de diferencia y los dos están sincronizados.
- **Causa raíz.** Edición manual de `admin/bsc-products.css` y `admin/bsc-showroom.css` (último commit del CSS 2026-11-24, del SCSS 2026-09-03) y CSS añadidos sin entrada Sass. `tools/check-css-build-sync.js` los detecta.
- **Corrección.**
  - Pasar a SCSS las reglas que solo viven en los dos CSS de admin y recompilar.
  - Crear entradas Sass para `customer.scss` y los demás, o listarlos como excepción en el verificador.
  - Mientras tanto, ejecutar los verificadores de la app por separado (`lint:app-build`, `lint:scss-quality`, `stylelint`).

---

## Otras observaciones

- **Fuentes.** No hay `@font-face` ni fuentes web en `app.css` ni `tokens.css`: `font-display` no interviene.
- **CSS en el footer.** No. `app.css` y `tokens.css` se encolan en `<head>` con `wp_enqueue_style` (`Assets.php:67-68`) y bloquean el pintado; el script, `in_footer = true` (`Assets.php:69`). El `h1` siempre se crea con 2 hojas de la app cargadas (`sheets: 2` en `L.h`). No hay selectores que fallen en el primer render.
- **Aviso de WordPress.** «WordPress 7.2 is available!» ocupa la parte alta de todas las secciones (es el LCP en 2 de 7 secciones en frío a 1440 px y en 5 de 7 a 390 px). No es de la app, pero la empuja.
- **Renders.** Con la sección quieta durante 10 s hay 0–1 mutaciones de DOM (`idle.cjs`): React no repinta aunque lleguen datos nuevos cada 2–3 s. No hay tormenta de renders.
- **Bundle.** Un solo `app.js` con las 15 secciones (`app/src/index.jsx:1-18`, importaciones estáticas) y 10.602 líneas de fuente. El coste de parseo medido es ≈30 ms; dividirlo por sección no compensa hoy.
- **Errores de consola.** Ninguno en las 14 cargas en frío.
- **Desbordamiento horizontal.** Ninguna sección desborda a 390 ni a 1440 px (`docOv 0`, `ovCount 0`).
- **Por medir.** El efecto del mu-plugin con la cola de Action Scheduler llena. No se creó ningún dato.

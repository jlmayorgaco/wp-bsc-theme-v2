# Evidencia WEB02 · Widget de chat en la tienda

Estado: entregado para revisión. No se marca como aprobado.
Ejecutor: sonnet-WEB02. Base: `MVP2` con el árbol local en curso. Sin comandos Git que cambien estado y sin red.

## Resumen

Burbuja y ventana de chat para la tienda con la identidad de BSC (franja rosa, botón oscuro, burbujas de salida y entrada del contrato de INTERFAZ). Móvil primero: pantalla completa hasta 600 px y panel flotante desde ahí. Usa las tres rutas de WEB01 con la sesión en el cuerpo. Las rutas siguen inertes hasta la integración, así que las pruebas corren contra un doble del servidor que cumple `contratos/WEB01.yaml`.

No se tocó ningún archivo existente. Los siete archivos de la ficha son nuevos.

## Archivos (todos nuevos; no hay modificados)

| Archivo | Líneas | Qué hace |
|---|---|---|
| `plugins/bsc-chat/src/Storefront/Widget.php` | 124 | `BSC\Chat\Storefront\Widget`. Registra `wp_enqueue_scripts` y `wp_footer`. Encola un solo script diferido en el pie y emite un `<div data-bsc-web>` vacío con `data-rest` y `data-css`. Decide dónde aparece. |
| `plugins/bsc-chat/assets/js/widget.js` | 638 | Cliente completo (IIFE, sin bibliotecas). Burbuja, diálogo, hilo, envío, sesión, consulta, almacenamiento. |
| `sass/plugins/bsc-chat/assets/css/widget.scss` | 375 | Fuente de estilos. Colores propios del widget (la tienda no carga `tokens.css`). |
| `plugins/bsc-chat/assets/css/widget.css` y `.css.map` | 6,4 KB | Generados con `npx --no-install sass sass/plugins/bsc-chat/assets/css/widget.scss:plugins/bsc-chat/assets/css/widget.css --style=expanded --source-map` (el mismo comando de ADM05 y UI06). |
| `tests/e2e/smoke/bsc-chat-web02.spec.js` | 775 | 34 pruebas × 3 proyectos (mobile, tablet, desktop) = 102. |
| `docs/chat-bsc/evidencia/WEB02-capturas/` | 4 PNG | Capturas sintéticas (ver abajo). |

Tamaño: `widget.js` 24 KB (7,6 KB comprimido); `widget.css` 6,4 KB (1,8 KB comprimido). Todos los archivos nuevos usan LF.

## Diseño y decisiones

**Dónde aparece (`Widget.php`).**
- Con el módulo apagado `Module` no llama a `register()`: no existe ni un gancho. Aun registrado, `$enabled` (módulo activo **y** canal web encendido, leído en cada petición) debe responder verdadero.
- No aparece en `is_admin()`, feeds ni vista previa del personalizador, ni con `is_checkout()`, `is_cart()`, `is_account_page()`, `is_checkout_pay_page()`, `is_order_received_page()`, `is_wc_endpoint_url('order-pay')` ni `('order-received')`.
- Si WooCommerce no ofrece alguno de esos condicionales, **no aparece** (no se puede descartar el checkout, así que falla cerrado).
- La decisión se calcula una vez por petición y primero lo barato; el interruptor va al final.

**Rendimiento (qué elegí y por qué).**
- *Script `defer` en el pie, sin dependencias* (`in_footer` + `strategy => defer`): no bloquea el análisis ni el pintado.
- *Sin hoja en la cola de WordPress.* Un `<link rel=stylesheet>` en `<head>` bloquea el pintado, y uno en el pie bloquea lo que le sigue. En su lugar el script inserta la hoja cuando la página está en reposo (`requestIdleCallback`, tope 2,5 s; `setTimeout` de 1,5 s si no existe) o en la primera interacción (`pointerdown`, `keydown`, `touchstart`, `scroll`), lo que ocurra antes. La burbuja solo se dibuja cuando la hoja cargó: no hay botón sin forma ni salto de diseño (es `position: fixed`).
- *Cero peticiones al chat al cargar.* La sesión se abre al **enviar el primer mensaje**, no al abrir la ventana. Así abrir y cerrar no consume el límite de 10 aperturas/10 min por IP ni deja filas huérfanas.
- *Consulta prudente* (ver abajo): nada se consulta sin sesión, y con la ventana cerrada solo durante 10 minutos tras la última actividad.
- Medido en prueba: `renderBlockingStatus` de `widget.js` y `widget.css` es `non-blocking`; la página emite un solo `<script defer>` y ninguna hoja en el marcado; `[data-bsc-web]` no tiene hijos antes del reposo; `srv.calls` queda en 0 tras cargar.

**Sesión y envío (contrato WEB01).**
- `sessionStorage` (clave `bsc-web-chat`): sesión, cursor, hilo (máx. 100 mensajes) y última actividad. Nada en `localStorage` (la prueba lo exige). El hilo de la visitante se guarda en el navegador porque `poll` solo devuelve respuestas del equipo.
- La sesión viaja **solo en el cuerpo**; `credentials: 'omit'`, sin nonce ni cabeceras de autorización; ninguna URL lleva sesión ni consulta. La ruta de la página se limpia al alfabeto del contrato.
- Una respuesta con `session` sustituye a la actual (rotación). El cursor `after` evita duplicados al recargar.
- Una clave UUID por mensaje, **reutilizada al reintentar**. Los envíos se serializan en una cola para conservar el orden.
- Validación local con la misma regla del servidor (vacío, 1000 caracteres o 4000 bytes, marcado `<` + letra, `/`, `!` o `?`, controles y formato Unicode): avisa sin gastar una petición y deja el texto en el campo. El servidor sigue siendo la autoridad y el 400 también se atiende.
- Todo texto (propio y del servidor) con `textContent`. No hay `innerHTML`, `style` ni `localStorage` en el código (una prueba lo comprueba sobre la fuente).

**Errores.**
- 429 al enviar: «Estás escribiendo muy rápido…», mensaje `No se envió` con Reintentar y pausa de 15 s (60 s si el 429 fue al abrir sesión) en el cliente.
- 403 al abrir: «El chat no está disponible…», campo y botón deshabilitados, sin más consultas; el foco pasa a Cerrar.
- 403 con sesión existente (caducada o revocada): abre una nueva, reenvía con la misma clave y avisa «Abrimos una conversación nueva…». Si la nueva también da 403, estado de permiso retirado.
- 5xx, red, 400 y 409: mensaje reintentable, sin reenvío automático.
- Un envío que quedó «Enviando» al recargar vuelve como `No se envió` con Reintentar (misma clave: idempotente).

**Consulta (poll).** Intervalo base 2 s que crece ×1,5 por consulta vacía hasta 15 s; vuelve a 1,5 s tras enviar. Se multiplica ×2ⁿ por errores seguidos (n ≤ 5), ×3 con la ventana cerrada y ×6 con la pestaña oculta, con tope de 60 s. Con la ventana cerrada solo se consulta mientras haya actividad en los últimos 10 min. Al volver a la pestaña o abrir la ventana consulta enseguida. La burbuja anuncia «N mensajes nuevos» en su nombre accesible. Una sola consulta a la vez.

**Accesibilidad.**
- Burbuja `button` con `aria-expanded`, `aria-controls` y `aria-haspopup`; nombre «Abrir chat con BSC». Objetivos de 44 px o más.
- Ventana `role="dialog"` `aria-modal="true"` con título. Foco al campo al abrir; Tab y Mayús+Tab atrapados (y un `focusin` que devuelve el foco si se escapa); Escape y Cerrar devuelven el foco al origen.
- Hilo `role="log"` `aria-live="polite"`, con prefijo oculto «Tú:» / «BSC:». Una región `role="status"` (conectando, cargando, esperando respuesta, reconectando, sesión nueva). Los avisos de acción usan `role="alert"` creado en el momento para que se anuncien.
- Aviso permanente: «Te responde un asistente virtual de Bubble Skin Care. No compartas datos de pago ni contraseñas.»
- Contraste: la prueba mide cada texto contra su fondo real y exige ≥ 4,5:1. Foco de 3 px.
- `prefers-reduced-motion: reduce` anula animaciones y transiciones (con `!important`, porque debe ganar a cualquier regla del widget).
- Indicador de espera: «Esperando respuesta» con tres puntos animados; tras 90 s pasa a «Seguimos esperando la respuesta. Puedes cerrar el chat y volver más tarde.»

**Una corrección durante el trabajo:** un reinicio `.bsc-web button { color: inherit }` ganaba por especificidad a `.bsc-web__launcher { color: #fff }` y dejaba el icono oscuro sobre oscuro. La prueba de contraste lo detectó. Los reinicios pasaron a `:where()` (especificidad cero).

## Comandos y resultados

Desde la raíz del tema. `BSC_PHP` = PHP 8.2.29 de Local (`%APPDATA%/Local/lightning-services/php-8.2.29+0/bin/win64/php.exe`).

**Primero en rojo.** Con la especificación y sin implementación: `playwright test … --project=desktop` → `33 failed` (Widget.php inexistente).

```
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --workers=1 --retries=0   (pasada 1)  → 102 passed (2.4m)
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --workers=1 --retries=0   (pasada 2)  → 102 passed (2.4m)
npm run lint:js                                  → salida 0 (incluye la spec). La fuente de widget.js no está en su alcance: node --check plugins/bsc-chat/assets/js/widget.js → sin errores
npm run lint:inline-styles                       → OK
npm run lint:scss                                → OK (incluye widget.scss)
npm run lint:scss-quality                        → OK
npx --no-install stylelint sass/plugins/bsc-chat/assets/css/widget.scss → sin avisos
bash tools/chat-test.sh --php -l plugins/bsc-chat/src/Storefront/Widget.php → No syntax errors detected
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist plugins/bsc-chat/src/Storefront/Widget.php → 0 errores, 0 avisos
node tools/audit-php-output-escaping.js / audit-php-request-inputs.js → ningún hallazgo en Storefront/
```

(Con `tools/php-vendor/bin/phpcs` directo falla `env: php` porque `php` no está en el PATH de Git Bash; se ejecutó con `tools/chat-test.sh --php`.)

`npm run lint:css-build` falla por archivos ajenos sin entrada Sass (`plugins/talleres/*.css`, `plugins/bsc-chat/assets/css/customer.css`, `plugins/bsc-chat-demo/admin.css`); no menciona `widget.css`, que sí tiene su entrada y su mapa en sincronía. No se tocaron.

## Criterios de aceptación

- **Abrir, escribir, recibir respuesta y recargar conserva el hilo; 320, 390 y 1366; teclado.** Pruebas «éxito…», «recargar conserva el hilo…» (sesión reutilizada, cursor `after` = 1, sin duplicados), «a 320/390/1366 px…» (burbuja ≥ 44 px, ventana dentro de pantalla, controles dentro, sin desborde horizontal ni con 300 caracteres seguidos), «teclado…» y «nombres accesibles…». **Lector de pantalla: sin probar con uno real** (ver abajo); sí se verifican roles, nombres y regiones.
- **Con el módulo apagado no se emite marcado ni script.** Prueba «módulo apagado, canal apagado o página de pago…»: 10 casos con `html === ''` y `enqueued === []`; sin `register()` no hay ni ganchos. **Página de producto sin peticiones bloqueantes:** prueba «ningún recurso del widget bloquea el pintado» (`renderBlockingStatus: non-blocking`) y las de carga diferida.
- **Carga, vacío, error recuperable, éxito y permiso retirado.** Carga: «carga: con sesión guardada muestra Cargando…» y «Conectando…». Vacío: «Escribe tu pregunta…» sin peticiones. Error recuperable: 503, red y 429 con Reintentar y misma clave. Éxito: «Enviando… → Enviado → Esperando respuesta → respuesta». Permiso retirado: 403 al abrir (campo deshabilitado, sin más consultas) y sesión caducada que abre otra. Teclado y foco: pruebas de teclado y de Reintentar con Enter. Capturas abajo.

Cobertura adicional pedida: HTML en la respuesta del equipo y en el texto de la visitante se muestra literal y no se ejecuta (`window.pwned` indefinido); el marcado escrito por la visitante se detiene con aviso sin llamar al servidor; widget ausente en checkout, carrito, cuenta, pago, pedido recibido y administrador; `prefers-reduced-motion` (con `reduce` no hay transición ni animación; con `no-preference` sí); sin atributos `style` en lo que dibuja; consulta que se espacia con pestaña oculta y con errores y se normaliza tras un éxito; con la ventana cerrada deja de consultar a los 10 min.

## Capturas sintéticas (sin datos reales)

En `docs/chat-bsc/evidencia/WEB02-capturas/` (se regeneran con `BSC_WEB02_SHOTS=<carpeta>`; además se adjuntan al informe de Playwright):
- `WEB02-conversacion-390.png` y `WEB02-conversacion-1366.png`: conversación con envío y respuesta.
- `WEB02-ventana-390.png` y `WEB02-ventana-1366.png`: ventana abierta con un texto largo sin espacios.

## Riesgo y reversión

- **Sin conectar no hay efecto.** `Widget` no se registra hasta que `Module` lo haga; ni la tienda ni el checkout cambian.
- **Estilos del tema.** Las pruebas montan la página con un cascarón, no con el CSS real de la tienda. Las reglas del widget llevan prefijo `.bsc-web*` y los reinicios son de especificidad cero, pero un estilo global del tema sobre `button`, `textarea` o `p` podría alterar el aspecto. Hay que mirarlo en el sitio de ensayo.
- **Choques de posición.** La burbuja va abajo a la izquierda (el WhatsApp y el carrito del tema ocupan abajo a la derecha). (Corregido en la ronda 2: el carrito y el WhatsApp del tema están en z-index 100 y la burbuja, en 99999996, queda sobre ellos.) El aviso de analítica ahora tiene prioridad y la burbuja se oculta mientras esté visible. El diálogo abierto (z-index 99999999) cubre todo.
- **Datos en el navegador.** El texto de la visitante queda en `sessionStorage` de la pestaña hasta cerrarla. Es dato personal; el aviso legal es de H6 (decisión 4 de WEB01).
- **Textos.** Los textos están en `widget.js` (objeto `TEXT`), no en `generated/copy.php`, que no podía tocar.
- **Reversión.** Borrar los siete archivos (más la carpeta de capturas) y, cuando exista, la línea de `Module` que registra el widget. No hay tablas ni opciones nuevas.

## Pruebas que no se ejecutaron

- **Lector de pantalla real** (NVDA, VoiceOver, TalkBack): no. Solo roles, nombres y regiones por Playwright.
- **WebKit y Firefox:** no se ejecutaron (`PW_ENABLE_WEBKIT_GATE` no se activó). Solo Chromium. `field-sizing: content` del campo no existe en navegadores sin soporte: allí el campo queda en una línea de 44 px (`rows="1"`) y se desplaza.
- **Tienda real:** ni WordPress, ni WooCommerce, ni el tema completo. `Widget.php` se ejecutó con funciones de WordPress simuladas (condicionales de WooCommerce incluidos). No se midieron LCP/CLS ni peticiones en una página de producto real; `is_checkout()` y compañía no se probaron con consultas reales.
- **Servidor real:** las rutas de WEB01 no están conectadas. El doble reproduce el contrato (formas de cuerpo, 201/202/200, 400, 403, 429, rotación) pero no los límites de frecuencia ni las firmas.
- **Zoom y texto ampliado** y teclado virtual de móvil real (`100dvh`): no.
- **PHPStan:** no disponible en este equipo, como en WEB01.

## Plan de conexión (para la integración, no hecho)

1. En `Module::boot()`, dentro de la rama con el módulo activo (junto a `Assets::register()`):
   ```php
   ( new \BSC\Chat\Storefront\Widget(
       static fn(): bool => 'off' !== self::mode() && /* canal web encendido en ConfigStore/ChannelPolicy, leído en cada petición */
   ) )->register();
   ```
   `register()` ya comprueba `function_exists( 'add_action' )`. Requiere que la carga de clases cubra `BSC\Chat\Storefront\` (si es un mapa explícito en `bootstrap.php`, añadirlo).
2. **Antes** de encender el interruptor: `Module::resolve()` devolviendo `WebChatController` (dependencia 5 de WEB01), migración 006 instalada (`Schema::migrate()`), lector de IP del proxy de confianza, y el trabajo `web_ingest` y el despacho de salida de WEB01 (dependencias 1, 3 y 4). Sin ellos el widget abriría sesión y enviaría, pero la visitante nunca vería respuesta. Mientras tanto, `$enabled` debe devolver falso.
3. Si en la tienda se prefiere un texto distinto del aviso o de los mensajes, moverlos a `generated/copy.php` con `node tools/build-bsc-chat-copy.cjs` (hoy están en `TEXT` de `widget.js`).
4. Probar en el sitio de ensayo: página de producto, home, checkout (debe estar ausente), `?rest_route` sin enlaces permanentes (el cliente ya concatena `/web/...` a `rest_route`), y mirar el solape con el WhatsApp, el carrito y el aviso de analítica.
5. WEB03, WEB04, CX01 y CX02 dependen de este ticket. CX01 puede necesitar la ruta de entrada, que WEB01 ya no guarda (ronda 2).

## Ronda 2 (veredicto CORREGIR, sin bloqueantes)

Cada punto con primero la prueba en rojo (`R2-n` en la spec) y después el cambio mínimo. Rojo observado con `--project=desktop`: R2-1 (6 mutaciones en lugar de 0), R2-2 (la sesión nunca se reabría: `opened` 1), R2-2 cerrada, R2-3 (nunca pasaba a denied), R2-7 (la entrada seguía en `sessionStorage`), R2-4 (la burbuja seguía visible) y R2-6 (Escape desde fuera cerraba). **R2-5 no se vio en rojo aislado:** al cambiar el doble de PHP para definir `get_stylesheet_directory_uri()` (tema hijo) distinto de `get_template_directory_uri()`, todas las pruebas con página fallaron por la URL; apliqué el cambio de una línea antes de repetir.

1. **Anuncio repetido (media).** `refresh()` solo escribe `status` cuando cambia el texto (o el indicador de puntos), con una clave `shownStatus`. Prueba con `MutationObserver`: cero mutaciones durante más de tres consultas vacías con «Esperando respuesta»; un cambio real (llega la respuesta) sí escribe.
2. **403 en la consulta y `/sessions` falla (media).** `poll()` delega en `renewSession()`; mientras falte la sesión por una renovación pendiente (`renew`), `allowed()` es verdadero solo con la ventana abierta y `schedule()` reintenta con el retroceso habitual. Con la ventana cerrada no insiste y reabre al abrirla (`openWindow` programa la consulta si hay `renew`). Pruebas: `/sessions` 503 y luego fallo de red y luego 200 → recupera sola (4 llamadas a `/sessions`); ventana cerrada: un intento fallido, nueve segundos sin más, y al abrir se reabre.
3. **Bucle de 403 (baja).** `renewals` cuenta renovaciones seguidas sin una consulta correcta en medio. Al segundo 403 consecutivo pasa a `denied`. Prueba: la consulta siempre da 403; se abren exactamente 2 sesiones, aparece «El chat no está disponible», y 6 s después no hay más aperturas ni consultas.
4. **Capas y aviso de analítica (baja).** Comentario corregido: el carrito y el WhatsApp están en z-index 100 (`style.css`). Decisión del coordinador aplicada con lo mínimo: una regla CSS `body:has([data-bsc-cookie-panel]:not([hidden])) .bsc-web__launcher { display: none }`; sin JS. El doble de la página incluye el panel con ese atributo (el real es `bsc_cookie_preferences_render()`); la prueba lo muestra y lo oculta y comprueba la burbuja. Efecto secundario: si la burbuja tenía el foco cuando aparece el aviso, lo pierde.
5. **Tema padre (baja).** `Widget::assets()` usa `get_template_directory_uri()`. Prueba con un tema hijo simulado: script y hoja salen del padre.
6. **Escape (baja).** El manejador pasó del documento al diálogo (`keys()`), así que solo actúa con el foco dentro. Prueba: un `keydown` Escape lanzado sobre `body` no cierra; con el foco en el campo sí. (El `focusin` ya devuelve el foco al diálogo si se escapa.)
7. **Privacidad (baja).** `deny()` borra la entrada `bsc-web-chat` de `sessionStorage` y `save()` no escribe mientras esté denegado. Pruebas: tras 403 al abrir, tras 403 al enviar con sesión previa y tras el bucle de 403 en la consulta, la entrada es `null` (y sigue así tras cerrar la ventana). El hilo sigue visible en memoria hasta recargar.

**Notas para el revisor y el piloto (comportamiento que se mantiene a propósito):**
- **La consulta no se detiene con la ventana abierta.** Mientras esté abierta consulta con el intervalo creciente (hasta 15 s; hasta 60 s con errores o pestaña oculta), sin límite de tiempo, porque la visitante puede estar leyendo y esperando. Consume del límite de 60 consultas por minuto y sesión solo en ráfagas tras enviar.
- **Pestañas duplicadas.** Cada pestaña tiene su `sessionStorage`; una pestaña duplicada hereda una copia de la misma sesión, de modo que dos pestañas pueden consultar y enviar con la misma sesión y sumar contra los mismos límites (12 envíos/min y 60 consultas/min). Pueden llegar a 429; se recupera con el retroceso y las pausas del cliente. Las claves de idempotencia no chocan (una por mensaje). Los cursores son independientes, así que cada pestaña ve todas las respuestas.
- Las pruebas lentas de reintento usan esperas reales del cliente y `test.setTimeout(120000)`.

### Verificación de la ronda 2

```
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --workers=1 --retries=0   (pasada 1) → 126 passed (5.1m)
npx --no-install playwright test tests/e2e/smoke/bsc-chat-web02.spec.js --workers=1 --retries=0   (pasada 2) → 126 passed (5.1m)
npm run lint:js → 0 · npm run lint:inline-styles → OK · npm run lint:scss → OK · lint:scss-quality → OK · stylelint widget.scss → sin avisos
node --check widget.js → sin errores · bash tools/chat-test.sh --php -l Widget.php → sin errores
bash tools/chat-test.sh --php tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist Widget.php → 0 errores, 0 avisos
node tools/audit-php-output-escaping.js → ningún hallazgo en Storefront/ · `widget.css` regenerado con el mismo comando de sass y todos los archivos con LF
```

42 pruebas × 3 proyectos = 126 (eran 34; la ronda 2 añade 8). `lint:css-build` sigue fallando solo por CSS ajenos sin entrada Sass, sin mención de `widget.css`.

## Ronda 3

**1. «con la ventana cerrada solo consulta poco tiempo…» (fallo de la prueba, no regresión).**
- Diagnóstico: `allowed()` y la rama `renew` de la ronda 2 no intervienen (con sesión válida `allowed()` se evalúa igual que antes y `renew` es falso). La prueba medía `srv.polls` en el servidor justo después de `runFor`, pero el reloj simulado avanza al instante y la petición real llega al doble con retraso. Una consulta emitida antes de los 10 minutos se contaba después de la foto («stopped») y parecía una consulta de más. En 6 ejecuciones el valor de `stopped` fue 2 o 3 según el momento de llegada, y la aserción de igualdad nunca ve el desfase real.
- Corrección de la prueba (el comportamiento era correcto): la página registra la hora simulada de cada `fetch` a `/web/poll` (`addInitScript`), y se afirma que **ninguna consulta se emite pasados 10 minutos del cierre** y que sí hubo al menos una tras cerrar (`>=`: la consulta de reapertura vence en el mismo instante del cierre). Después se deja asentar la red y se comprueba que otros 5 minutos no añaden consultas. Una primera versión con `>` falló 2 de 8 ejecuciones por ese empate y se corrigió.
- Resultado: la prueba sola, 10 de 10 seguidas en desktop (y 3 de 3 en cada proyecto en las pasadas completas).

**2. Foco con el aviso de analítica (baja).** Primero tres pruebas en rojo (`R3-2`).
- `closeWindow()`: si el origen o la burbuja no se ven, el foco va al aviso (su primer control) si está visible; si no, `document.activeElement.blur()` (foco explícito en `body`). Ya no se llama a `focus()` sobre un elemento oculto.
- Trampa de foco: el `focusin` no actúa si el foco llega al aviso visible (`[data-bsc-cookie-panel]`).
- Cambio de capas necesario para que el aviso tenga prioridad también en móvil: el diálogo pasó de z-index 99999999 a 99999997, bajo el aviso (99999998) y sobre el carrito y el WhatsApp del tema (100). Prueba incluida.

### Verificación de la ronda 3
```
playwright test …bsc-chat-web02.spec.js --workers=1 --retries=0 (pasada 1) → 135 passed (5.2m)
playwright test …bsc-chat-web02.spec.js --workers=1 --retries=0 (pasada 2) → 135 passed (5.2m)
npm run lint:js → 0 · lint:inline-styles → OK · lint:scss → OK · lint:scss-quality → OK · stylelint widget.scss → sin avisos
widget.css regenerado; node --check widget.js sin errores; archivos con LF. Widget.php no cambió en esta ronda.
```
45 pruebas × 3 proyectos = 135.

## Integración del coordinador

- **Revisión estándar en tres rondas.**
  - **Ronda 1: CORREGIR.** Hallazgos:
    - el anuncio de estado se repetía;
    - el widget no se recuperaba tras un 403 seguido de un 5xx;
    - un 403 repetido creaba un bucle;
    - el aviso de analítica tapaba la burbuja;
    - se usaba `get_stylesheet_directory_uri`;
    - Escape actuaba de forma global;
    - `sessionStorage` no se borraba al denegar.
  - **Ronda 2: CORREGIR.** Una prueba fallaba de forma reproducible por una carrera entre el reloj simulado y el doble, y había un caso borde de foco.
  - **Ronda 3: APTO.**
- **Decisión del coordinador:** el aviso de analítica tiene prioridad. Mientras está visible, la burbuja se oculta con `:has()`. Sin soporte de `:has()`, la burbuja queda tapada, lo que es aceptable.
- **Comentario de capas en `widget.scss`:** lo corrigió el coordinador. El carrito declara 99999997 dentro de `.footer`, con z-index 1, así que su capa efectiva es 1. Se cambió solo el comentario, en la misma línea, y el CSS y el mapa no varían.
- **Pendiente de integración (WEB05):**
  - el interruptor del widget en `Module`, que debe dar falso hasta que existan la ingesta y la salida web;
  - mover los textos de `widget.js` al catálogo antes de H6.

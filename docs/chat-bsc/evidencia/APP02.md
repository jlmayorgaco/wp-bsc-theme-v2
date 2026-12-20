# APP02 · Conversaciones en la aplicación

Ejecutor: sonnet-APP02. Rama `MVP2`. Sin Git que cambie estado; sin red externa; no se tocaron `Module.php`, `ComposeReply`, `ToolRegistry`, `GroundingGuard`, `LocalRules`, `ActionRegistry` ni `SimulatedAssistant`.

## Resumen

`admin.php?page=bsc-chat#/conversaciones` y `#/conversaciones/<id>` (y `/<id>/carrito`) muestran la bandeja dentro de wp-admin, con el lateral y la barra visibles y sin recargas.

- **Distribución por ancho del contenedor** (`@container` sobre `#bsc-chat-app`, no por ventana): tres paneles desde 1120 px útiles, dos entre 760 y 1120 (la bolsa sustituye al chat), uno por debajo con lista → chat → carrito. Atrás sube un nivel; el Atrás del navegador y el Adelante funcionan porque cada nivel es una ruta. Probado con el lateral expandido y plegado.
- **Paridad con la bandeja PHP**: lista agrupada (Por revisar, Mis chats, Equipo, Con el bot, Resueltas plegada), búsqueda sin tildes, filtro por canal, hilo con autor, hora y estado de entrega, editor con Ctrl+Enter, nota privada (fondo amarillo y «Guardar nota privada»), tomar chat, devolver al bot, resolver y transferir, bolsa de solo lectura, «Cargar más» y «Cargar mensajes anteriores», marcado de lectura.
- **Mismas rutas REST y claves**: `threads`, `threads/{id}`, `/messages`, `/read`, `/take`, `/notes`, `/resume`, `/resolve`, `/assign`, `/cart`, `agents`. Cada escritura lleva `Idempotency-Key`. Mismo texto tras una falla: misma clave y mismo cuerpo (también si la versión cambió). Los permisos los decide el servidor; la interfaz solo oculta lo que `config.capabilities` no trae.
- **Tiempo real** por `live.js`: tema nuevo `inbox` (`GET threads?limit=50`, cada 2 s con la pestaña visible, una sola pestaña líder). El hilo abierto se relee cuando cambian su versión o su última actividad. La bolsa se relee además cada 10 s.
- **Estados de DESIGN.md**: bandeja vacía (queda el acceso a Resueltas), búsqueda sin resultados (se conserva el término y se ofrece «Limpiar filtros»), mensaje nuevo leyendo más arriba (posición intacta y «Mensajes nuevos · Saltar al último»), dos asesoras (gana la primera, se cierra el envío, se dice quién atiende y el borrador queda guardado por hilo y modo), fuera de ventana (bloquea texto libre, explica y ofrece la nota privada), sin red (aviso, borrador intacto, reintento sin duplicar), entrega incierta («Por confirmar · Revisa antes de reenviar» y aviso en el editor; nunca se reenvía solo), cambio de precio y falta de stock (línea marcada y «Confirmar nuevo total»), sesión vencida, permiso retirado, 500 en la lista con «Reintentar».
- **Redirección**: `admin.php?page=bsc-chat-inbox[&thread=ID]` → `admin.php?page=bsc-chat#/conversaciones[/ID]`.
- **Foco del `h1`**: contorno de 1 px a 4 px de distancia (antes la caja gruesa). La carcasa ya no vuelve a enfocar el `h1` al cambiar de chat dentro de Conversaciones; solo al cambiar de sección. Dentro de Conversaciones el foco va al título del chat, del carrito o a la fila al volver.
- **Demostración**: en modo simulado aparece «Modo simulado · Sin conexión a canales externos» con «Abrir demostración». Abre los mismos datos ficticios de la bandeja PHP, en memoria (cero peticiones).

## Diff por archivo

Nuevos:

| Archivo | Qué es |
|---|---|
| `plugins/bsc-chat/app/src/sections/conversations/Inbox.jsx` (454) | Rutas, datos, `live`, órdenes al servidor, idempotencia, demostración, foco |
| `.../List.jsx` (146), `Thread.jsx` (148), `Composer.jsx` (234), `Cart.jsx` (79) | Lista, hilo con lectura estable, editor y traspaso, bolsa |
| `.../store.js` (138) | Agrupar, filtrar, mezclar, ventana, cambios de precio, rutas |
| `.../demo.js` (87) | Cliente de demostración en memoria (archivo no listado en la ficha) |
| `plugins/bsc-chat/tests/integration/APP02.php` (241) | Redirección y permisos |
| `tests/e2e/smoke/bsc-chat-app02.spec.js` (677) | 18 pruebas de navegador |
| `docs/chat-bsc/evidencia/APP02-capturas/` | 24 capturas |

Modificados:

| Archivo | Cambio |
|---|---|
| `app/src/index.jsx` (+2/−1) | Registra `/conversaciones` → `Inbox` |
| `app/src/live.js` (+4/−2) | Tema `inbox` y `query` por tema (se pasa a `client.conditional`) |
| `app/src/shell/Shell.jsx` (+7) | No refocalizar el `h1` si solo cambia el subtramo de la misma sección |
| `sass/.../app.scss` (+790/−) y `assets/css/app.css(.map)` | Estilos `.bsc-conv__*` acotados a `#bsc-chat-app`; foco del `h1` |
| `assets/app/app.js(.map)`, `app.asset.php` | Recompilado |
| `src/Admin/App.php` (+31) | `userId` en la configuración; `legacy_inbox_target()` y `redirect_legacy_inbox()` |
| `src/Admin/Menu.php` (+4) | `add_menu()` llama a `App::redirect_legacy_inbox()` al final |

**Dónde va la redirección y por qué.** Primero la colgué de `admin_init`, pero F01 y OPS07 fijan la lista exacta de ganchos del módulo (ARQUITECTURA §5) y fallaron. La llamada va al final de `Menu::add_menu()`, que corre en `admin_menu` antes de cualquier salida, sin ganchos nuevos. Redirige solo si hay módulo, la persona tiene `bsc_chat_read` y la capacidad de la aplicación; `thread` solo pasa si cumple `^[A-Za-z0-9_-]{1,64}$` (si no, se descarta y va a la lista). La vista PHP de la bandeja no se borró (APP05).

## Decisiones

- **`userId` en la configuración.** La bandeja PHP lo traía en `data-user`; la aplicación no lo tenía y sin él no se sabe qué chats son «Mis chats». Es un número, no un secreto.
- **Lista por `threads`, no por `changes`.** `live.js` entrega lecturas con ruta fija; `threads?limit=50` trae versión, última actividad y responsable, así que cubre mensajes nuevos y cambios de asignación sin cursor. La lista PHP usaba `changes` cada 10 s. Costo: una lectura de 50 hilos cada 2 s por navegador (una sola pestaña líder).
- **Intervalo de 2 s y no 3.** Con 3 s exactos más la latencia de la lectura del historial, el criterio de «≤ 3 s» quedaba sin margen. Medido en la prueba: mensaje nuevo visible en ≤ 3 s.
- **Simulación.** La bandeja PHP no consulta al servidor en modo simulado. Aquí sí se carga la lista real (lo que el servidor permita) y «Abrir demostración» cambia a datos ficticios en memoria. Así se ven los chats del widget de prueba en el sitio local.
- **«Transferir» = `assign`** (permiso `bsc_chat_assign`), con la lista de `agents`. «Devolver al bot» = `resume`. `handoff` (pasar de bot a persona) no se usa: la bandeja PHP tampoco.
- **Falla de red y respuesta perdida son indistinguibles** para el navegador. Solo se dice «Sin conexión» si `navigator.onLine` es falso; si no, «No se confirmó el envío…». En ambos casos el texto y la clave se conservan.
- **Un 403 al leer la bolsa es del chat**, no de toda la sesión («No puedes ver la bolsa de este chat»). Lo encontré en el sitio real: el administrador recibe 403 en `/cart` de un chat sin asignar y mi primera versión cerraba toda la vista como «permiso retirado».
- **Códigos del servidor** (`reason: action_or_classification_unavailable`) no se muestran crudos: texto conocido o «Necesita atención de una asesora». La bandeja PHP los muestra tal cual.

## Comandos y resultados

| Comando | Resultado |
|---|---|
| `npm run build:app` | `app.js` 65 615 B (21 539 B gzip); antes 27 677 B (9 870 B). Dependencias: `wp-api-fetch`, `wp-element` |
| `npm run lint:app-build`, `lint:js`, `lint:scss`, `lint:scss-quality`, `lint:stylelint`, `lint:inline-styles`, `lint:encoding` | pasan |
| `bash tools/chat-test.sh APP02 APP01 ADM21` | 3 de 3 |
| `bash tools/chat-test.sh APP02 F01 F09 ADM21 APP01 OPS07` | 6 de 6 |
| `bash tools/chat-test.sh` (completa) | 111 de 113. Fallan `WEB05` y `ADM09`; `ADM09` pasó al repetirla sola. `WEB05` falla también sola: «el widget aparece si y solo si las tres rutas están conectadas» (rutas de web y carrito en `Module.php`/`CartRoute.php`, trabajo de otros). No toqué `Module.php` ni esas rutas |
| `tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist` sobre `App.php`, `Menu.php` | sin avisos |
| `tools/php-vendor/bin/phpstan analyse` (`--memory-limit=1G`) sobre los mismos | sin errores |
| `npx playwright test tests/e2e/smoke/bsc-chat-app02.spec.js` | 18 de 18 en `desktop`, `mobile` y `tablet` (54 de 54) |
| `npm run lint:css-build`, `lint:local-urls` | siguen fallando por archivos ajenos (`customer.css`, `talleres`, `.Codex/tmp`, `admin/bsc-products.css`, `admin/bsc-showroom.css`); `app.css` no figura |

`APP02.php` corre en orden directo, inverso y directo: redirección con y sin `thread`; `thread` inseguro descartado (`../x`, `<script>`, espacios, `#`, `/`, `?`, 65 caracteres, lista); otras páginas intactas; sin `bsc_chat_read` o con el módulo apagado no hay redirección; `Menu` no añade ganchos y redirige al montar el menú; la configuración trae `userId` y solo las capacidades de la persona, sin secretos; lo compilado coincide con las fuentes.

Pruebas de navegador (servidor doble con versiones, idempotencia y permisos; cada prueba exige cero errores de consola o de página): lista agrupada, búsqueda y canal; bandeja vacía; abrir hilo sin recargar (marca en `window`), foco, autor/hora/estado, entrega incierta, bolsa, hilo inexistente; responder con respuesta perdida y reintento con la misma clave y un solo efecto; nota privada (fondo, botón, ruta, no entra en el historial, borrador por modo y por hilo); tomar, transferir, devolver al bot (con cancelar) y resolver; dos asesoras; fuera de ventana; sin red; tiempo real (≤ 3 s, posición intacta, «Saltar al último», seguir el final, cambio de grupo y de asignación del hilo abierto, anuncio); cambio de precio y stock; 403 de la bolsa; Atrás/Adelante en 390 px; distribución en 1440, 1400, 1120, 1100, 760 y 390 px con el lateral expandido y plegado (3, 2 o 1 panel, sin desborde); foco del `h1` de 1 px; permisos (solo leer, sin notas, sin asignar, permiso retirado al enviar); 500 y 401; modo simulado sin ninguna escritura al servidor.

## Verificación en el sitio real (`https://bsc.local`, cookie de administradora, solo lectura)

- `admin.php?page=bsc-chat#/conversaciones` carga dentro de wp-admin con el lateral real. Lista de 14 chats del widget (7 Por revisar, 7 Con el bot). Sin errores de página. Errores de consola: ninguno en la lista; al abrir un chat, un `403` de recurso en `/cart` (la política del servidor para ese chat; la vista lo muestra como «No puedes ver la bolsa de este chat»).
- Abrir un chat llamó a `GET threads/{id}`, `/messages`, `/cart` y `POST /read` (marca como leído un chat del widget local). **No se envió ni se tomó ningún chat.**
- Redirección: `page=bsc-chat-inbox&thread=demo-0` → `#/conversaciones/demo-0`; sin `thread` → `#/conversaciones`.
- «Abrir demostración» funciona y no genera peticiones.
- Capturas: `real-1440-lista.png`, `real-1440-hilo.png`, `real-390-lista.png`, `real-390-hilo.png`, `real-1440-demostracion.png`.

## Capturas (`docs/chat-bsc/evidencia/APP02-capturas/`)

Revisadas con Read.

- Distribución: `app02-1440-hilo.png`, `-1440-hilo-plegado`, `-1400-hilo`, `-1120-hilo`, `-1120-hilo-plegado`, `-1100-hilo`, `-760-hilo`, `-390-hilo`, `-390-lista`, `-390-carrito`, `-760-carrito`.
- Estados: `-1440-sin-coincidencias`, `-nota`, `-dos-asesoras`, `-fuera-de-ventana`, `-sin-red`, `-mensaje-nuevo`, `-cambio-de-precio`, `-demostracion`.
- Parecido con `01-escritorio.png`: mismos colores, franja rosa, tipografía, geometría de filas, burbujas, píldoras y paneles; la lista, el hilo y la bolsa tienen la misma estructura. Diferencias conocidas: la aplicación va dentro de wp-admin (tarjeta con borde y lateral de WordPress) y, como la bandeja PHP, no tiene fotos de clientas, filtro de lista, «Asignar» en la cabecera ni «Consultar catálogo»; la bolsa muestra un frasco dibujado en lugar de la foto del producto.
- Corregido tras revisarlas: la fila de acciones (Transferir, Devolver al bot, Resolver) comparte línea con el tipo de mensaje (el historial quedaba demasiado bajo); en móvil caben las tres en una fila y el editor es más bajo; la línea de estado de un mensaje ya no se sale de la burbuja a 390 px.

## Lo que no se probó

- **Escrituras en el sitio real.** Tomar, responder y notas se probaron contra el servidor doble y la demostración, no contra `bsc.local`. No creé un hilo propio en el widget.
- **Editor de compra de SALE07** (`assets/js/cart.js`) y herramientas de CX06 (`inbox-tools.js`, respuestas rápidas, etiquetas, posponer): no están conectados en la bandeja PHP (`Assets.php` no los encola; las rutas de CX06 no tienen controlador). La bolsa es de solo lectura, igual que en la bandeja PHP. Falta un ticket que los conecte.
- **Nombre de quien atiende.** El `Thread` del servidor solo trae `owner_id`. Se muestra el nombre si la persona puede ver `agents` (permiso de asignar); si no, «otra asesora».
- **Plegado automático de wp-admin** entre 783 y 960 px y su botón de menú móvil: la carcasa de prueba usa las hojas reales (`auto-fold`) pero no el JavaScript de WordPress.
- **`ETag`**: la ruta `threads` no lo emite; cada lectura trae 50 hilos.
- Más de 50 conversaciones (solo «Cargar más» contra el doble, no en el sitio real, que tiene 14).
- Lector de pantalla real, dispositivos físicos, teclado móvil abierto, Safari/WebKit y Firefox: solo Chromium (desktop, mobile y tablet de Playwright).
- Pestañas múltiples de `live` con esta vista (la prueba de líder de APP01 sigue valiendo; aquí hay una sola pestaña).
- `ADM09` y `WEB05` de la suite completa: ver arriba.

## Riesgo y reversión

- **Riesgo medio-bajo.** El enlace «Conversaciones» ahora abre la vista nueva y la URL antigua redirige. La vista PHP, `inbox.js` y `app.js` siguen en el repositorio.
- **Vigilar**: la lectura de `threads` cada 2 s con la pestaña visible; `Menu::add_menu()` ahora puede terminar la petición (solo con `page=bsc-chat-inbox` y permiso).
- **Reversión**: quitar las cuatro líneas de `Menu.php` y la redirección de `App.php`; revertir `index.jsx` (quita la sección y la vista PHP vuelve a ser la del lateral); `Shell.jsx` y `live.js` son aditivos. Borrar `sections/conversations/`, `APP02.php`, el spec y esta evidencia; recompilar con `npm run build:app` y `app.css` con Sass.

## Integración del coordinador

Esta ficha va en modo rápido y solo local: la verifica el coordinador, sin un revisor independiente.

**Revisión visual de `real-1440-hilo.png`**
- La pantalla corre dentro de wp-admin con el lateral visible.
- La distribución es de tres paneles: lista agrupada, hilo y detalle.
- La franja de simulación muestra «Abrir demostración».
- El pie de traspaso tiene el botón «Tomar chat».

**WEB05 en el árbol**
- Lo hacen fallar los cambios en curso de CON03 (rutas web y del carrito).
- Este commit no los incluye. Se verifica en un worktree.

**Pendiente**
- La bolsa editable, cuando CON03 conecte las rutas de venta.
- La pasada con escrituras reales en `bsc.local`.

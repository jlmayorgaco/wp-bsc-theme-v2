# ADM21 · Sección única «Chat BSC» en BSC Admin (alcance reducido)

Ejecutor: sonnet-ADM21. A mitad del trabajo el coordinador redujo el alcance: una aplicación de una sola página dentro de wp-admin, con el lateral de WordPress visible, sustituirá a las vistas PHP. Aquí queda solo el lateral.

## Qué se entrega
- `plugins/bsc-chat/src/Admin/Menu.php`
  - `add_menu()` registra todas las pantallas con el mismo slug, la misma capacidad y la misma función de salida.
  - Solo una cuelga de BSC, con el texto «Chat BSC»: `Screens::entry()` (Inicio, o la primera pantalla permitida si no hay permiso para Inicio).
  - Las demás se registran con `parent_slug` vacío: no salen en el lateral, `admin.php?page=slug` sigue funcionando con su permiso y `get_plugin_page_hook` las resuelve.
  - Filtros `parent_file` y `submenu_file` (`Menu::parent_file()` y `Menu::submenu_file()`) resaltan BSC → Chat BSC en cualquier pantalla del módulo.
  - Se enganchan dentro de `add_menu()`, no en el arranque. Así la lista exacta de ganchos de F01, OPS07 y WEB05 no cambia, y sin entrada no hay filtros.
  - Módulo apagado: no se registra nada. Sin ninguna pantalla permitida: no hay entrada.
  - `render()` calcula los destinos de la bandeja con las pantallas registradas y no con `get_plugin_page_hook( $slug, 'bsc-dashboard' )`, que ya no resolvería.
- `plugins/bsc-chat/src/Admin/Screens.php`: `entry()` y `section_of()` nuevos. La etiqueta de la pantalla propia del asistente pasa a «Personalidad».
- Descriptores `screens/*.php`: solo `label` y `order`.
  - Canales (10), Proveedores (20), Auditoría y privacidad (30).
  - Personalidad (10), Conocimiento (20), Guías de venta (30), Autonomía (40), Campo de pruebas (50).
- `plugins/bsc-chat/tests/integration/ADM21.php` (nuevo): ocho escenarios que corren en orden directo, inverso y directo.
  - Una sola entrada visible, y que abre Inicio.
  - Las trece pantallas siguen registradas, con capacidad, función de salida, hook y acceso.
  - La asesora con solo `bsc_chat_read` ve únicamente lo suyo.
  - Sin Inicio, la entrada abre la primera pantalla permitida.
  - Sin permisos del módulo no hay nada.
  - `parent_file` y `submenu_file` resaltan Chat BSC en las trece pantallas y no tocan las ajenas.
  - Con el módulo apagado no hay entrada ni recursos.
  - Nombres sin duplicados y en orden lógico.
- `plugins/bsc-chat/tests/integration/F09.php`: la pantalla demo ahora se registra oculta y la primera pantalla permitida es la entrada «Chat BSC».
- Archivos fuera de la lista del ticket: ninguno nuevo. Se tocaron `F09.php` y los descriptores, que sí estaban.

## Comandos y resultados
- `bash tools/chat-test.sh ADM21 F09 ADM19 ADM20 OPS03 F01 OPS07 WEB05`: todos pasan. ADM01 no tiene suite PHP, solo Playwright.
- Suite completa: 108 de 109. Falló OUT03 en la ejecución completa y pasó 1 de 1 al repetirla sola. Es de otro agente, con archivos sin confirmar, y no depende de esta entrega.
- Playwright de chat (adm01, 02, 03, 05, 06, 11, 13, 14, 18, 20, ops06, out08, inbox), proyecto desktop: pasan salvo 3 de ADM05 («sin soporte del almacén…»). Las vistas están como en HEAD y esas pruebas esperan `$personality_store = false`, pero `views/assistant.php` lo fija en `true` (IA25). Es un fallo previo y no lo causa este cambio.
- `php -l` en lo tocado, `npm run lint:js` y `stylelint` sobre `sass/plugins/bsc-chat`: sin avisos. Finales de línea LF en lo tocado.
- No se ejecutó PHPCS: no hay `vendor/bin/phpcs` ni `composer` en este equipo.
- `admin-dashboard.spec.js` y `admin-roles.spec.js` no mencionan el menú del chat. No se tocaron ni se ejecutaron: necesitan el sitio con sesión.

## Qué se hizo y se revirtió
Se había construido una cabecera común PHP (`views/partials/nav.php`), con navegación de dos niveles, `nav.scss`/`nav.css`, `nav.js` y los cambios en las trece vistas y en los SCSS de bandeja, asistente y seguimiento. Estaba a medias: rompía 23 pruebas Playwright (ADM01, ADM05 y OUT08). Con el nuevo alcance se revirtió todo a HEAD con `git show HEAD:<ruta>`, sin cambiar el estado de Git.
- El spec `bsc-chat-adm21.spec.js` (nuevo) se borró.
- La cabecera común y los selectores móviles se quedan para la aplicación nueva.

## Para la aplicación nueva (alcance original que no se entrega aquí)
- Cabecera común en todas las pantallas: marca, «Chat BSC», píldora de modo con texto y salida a WordPress. Incluye bandeja, asistente y seguimiento.
- Navegación de dos niveles, con `aria-current` y un selector por nivel en móvil.
- Estilos `nav.scss` → `nav.css` y `assets/js/nav.js`.
- Playwright `bsc-chat-adm21.spec.js`: teclado, `aria-current`, foco de 2 px, objetivos de 44 px y capturas de 1440 y 390 px de Inicio, Conversaciones, Asistente → Conocimiento y Ajustes → Proveedores, para administradora y asesora. La asesora recibe la negativa en las pantallas que no puede ver.
- Las etiquetas y el orden de las pestañas ya quedaron en los descriptores y se pueden reutilizar.

## No probado
- Capturas del lateral de escritorio y de móvil: no están. `bsc.local` responde, pero no hay credenciales de wp-admin para entrar y ver el lateral real. Falta una pasada manual con una sesión de administradora y otra de asesora.
- El resaltado y el acceso a las páginas ocultas se probaron con un doble de WordPress. No se vieron en un wp-admin real. Es el mecanismo estándar de páginas ocultas con padre vacío.

## Riesgo y reversión
- Riesgo bajo.
  - Los enlaces antiguos `admin.php?page=…` conservan su slug y su permiso.
  - Una persona con enlaces guardados al lateral ahora ve una sola entrada.
  - La entrada cambia de destino si la persona pierde el permiso de Inicio.
- Reversión: restaurar `Menu.php`, `Screens.php`, los descriptores y `F09.php` desde HEAD, y borrar `ADM21.php` y esta evidencia.

## Integración del coordinador

**Alcance.** El usuario decidió pasar a una aplicación React dentro de wp-admin (APP01–APP05). Por eso el coordinador redujo ADM21 al lateral: una entrada «Chat BSC», las pantallas ocultas con sus mismas URL y el resaltado. La cabecera y la navegación comunes pasan a APP01.

**Verificación en el wp-admin real del sitio Local.** Hecha con una cookie de administrador generada por CLI; nada salió del equipo.
- `admin.php?page=bsc-chat-home|knowledge|inbox|providers` responde 200.
- El lateral de BSC muestra una sola entrada del chat, «Chat BSC», marcada como `current`.

**Correcciones del coordinador**
- Las pantallas ocultas dejaban vacía la pestaña del navegador (« ‹ BubblesSkinCare»). Ahora `Menu::admin_title` antepone «Título · Chat BSC».
- `Menu.php:103`: se corrigió una condición Yoda que marcaba PHPCS. Con eso PHPCS queda limpio en `Menu.php`, `Screens.php` y `screens/`.
- `plugins/bsc-chat-demo/admin.php`, fuera de la ficha y con autorización del coordinador: el prototipo local anterior añadía una segunda entrada, «Conversaciones», bajo BSC. Ahora se registra sin padre, así que sigue accesible por su URL y ya no duplica el lateral.

**Pruebas**
- `bash tools/chat-test.sh ADM21 F09 ADM19 ADM20 OPS03 F01 OPS07 WEB05`: pasan las 8. ADM01 no tiene suite de integración.

**Pendiente para APP01**
- Capturas del lateral.
- Smoke de administración con sesión.

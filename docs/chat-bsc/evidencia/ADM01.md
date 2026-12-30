# Evidencia ADM01 · Centro de control y navegación del módulo

Estado: entregado para revisión. No se marca como aprobado.

## Resumen

Pantalla de inicio de Chat BSC (`bsc-chat-home`, sección «inicio») y barra de navegación común. Muestra el estado de cada canal, el modo, los chats en espera con el más antiguo, el gasto de IA frente al tope y las alertas con su causa. Pausa y reanuda el bot por canal o en todos, con permiso de configuración, confirmación y escritura por la operación `Ops_pause` existente (que ya deja auditoría en `OperationsStore::pause`). No hay secretos ni datos de clientas en la respuesta ni en el DOM.

La ruta de lectura `Control_summary` (`GET /control`, capacidad `bsc_chat_read`) queda **declarada pero inerte**: falta la conexión en `Module` (ver «Integración pendiente»).

## Archivos

Nuevos (todos propios de la ficha):
- `plugins/bsc-chat/src/Application/Operations/ControlSummary.php`
- `plugins/bsc-chat/screens/home.php`
- `plugins/bsc-chat/routes/control.php`
- `plugins/bsc-chat/views/home.php`
- `plugins/bsc-chat/views/partials/nav.php`
- `plugins/bsc-chat/assets/js/home.js`
- `sass/plugins/bsc-chat/assets/css/home.scss`
- `plugins/bsc-chat/assets/css/home.css` y `home.css.map` (compilados con `sass --style=expanded --source-map`, solo este archivo)
- `tests/e2e/smoke/bsc-chat-adm01.spec.js`
- `docs/chat-bsc/contratos/ADM01.yaml` (`openapi.yaml` sin tocar)
- `docs/chat-bsc/evidencia/ADM01.md` y `docs/chat-bsc/evidencia/ADM01-capturas/ADM01-escritorio.png`, `ADM01-movil.png`

Modificados: ninguno (la ronda de corrección solo tocó archivos propios).

## Integración pendiente (dependencia del coordinador)

La conexión real queda registrada como dependencia de integración; no es archivo propio:

1. **`handler` de `Control_summary`.** Un `RouteHandler` bajo `BSC\Chat\Http\` o `Routes::bind( 'Control_summary', ... )` en `Module`. Llama a `ControlSummary::summarize( account, team, channels, Module::mode(), current_user_can('bsc_chat_configure') )`. Sin él, la pantalla muestra «No se pudo cargar el centro de control» con Reintentar.
2. **Fuentes de cola y gasto.** `ControlSummary` recibe dos `Closure` (espera: `waiting`, `oldest_seconds`, `with_agent`; gasto del día: `spent_micro`, `cap_micro`, `period`). Hoy no hay puerto que lea esos datos. Sin ellas el panel dice «Sin datos» y avisa.
3. **`Ops_pause` para WhatsApp e Instagram.** `OpsController` está ligado a un solo canal y responde 403 `forbidden` si `body.channel` no coincide. La pantalla ya no lo toma por permiso retirado (ver ronda de corrección), pero la pausa global solo funciona de verdad si ambos canales están conectados. El canal «Web» de PANEL no existe en el dominio.

Además: la barra `views/partials/nav.php` solo la usa `home.php`; las pantallas históricas conservan su cabecera (adoptarla exige editar `Menu`/sus vistas). Y `F09.php:314` supone que el módulo real no declara rutas; ver «Comandos».

## Ronda de corrección (veredicto CORREGIR)

Cada punto: prueba escrita primero (fallaron las de los puntos 1, 2 y 4 por la conducta ausente; la del punto 3 por el desbordamiento), luego el cambio mínimo.

1. **Selector móvil con `admin_url()` absoluta.** `home.js` valida con `new URL( valor, location.href )`: mismo origen y ruta bajo `/wp-admin/`. Pruebas: «selector móvil con admin_url absoluta navega; otro origen o ruta ajena no» (el doble de PHP ahora puede devolver `https://example.invalid/wp-admin/...`; adversos: otro origen, misma origen fuera de wp-admin, `//host` y `javascript:`, ninguno navega).
2. **403 de `/pause` ≠ 403 de lectura.** `home.js` ya no llama a `deny()` por un 403 de pausa: informa «No se pudo cambiar Instagram: sin permiso sobre ese canal. Se aplicó a 1 de 2…», recarga `control` y solo bloquea si la lectura devuelve 401/403 (un 401 de pausa sí bloquea). Pruebas: «403 de /pause por un canal no bloquea la pantalla…» (pausa global con Instagram en 403; controles intactos, WhatsApp en pausa, `control` releído) y «permiso retirado a mitad de la pausa (lectura también 403)…» (ahora con 403 en ambas rutas).
3. **Desbordamiento.** `ControlSummary::percent()` acota en 999 cuando el gasto supera diez veces el tope y reduce la escala si el tope es enorme; sin multiplicar valores cercanos a `PHP_INT_MAX`. Prueba: «ControlSummary: valores cerca de PHP_INT_MAX…» (MAX/MAX = 100, MAX/(MAX-1) = 100, MAX/1000 = 999, (MAX/2)/MAX = 49, 95/100 = 95).
4. **«En espera» enlaza a la bandeja y frescura.** La cabecera (`data-queue-summary`) es un enlace a la bandeja y la tarjeta tiene «Ver en la bandeja»; la tarjeta muestra «Datos de las 10:00» (hora de Bogotá, de la `checked_at` más reciente) o «Frescura: sin datos». Prueba: «En espera enlaza a la bandeja y la tarjeta muestra la frescura del dato». Si no hay pantalla de conversaciones visible, la cabecera queda como texto.

## Comandos y resultados

Ejecutados con PHP 8.2.29 de Local (`BSC_PHP`); `php` no está en el PATH de este equipo.

```
npx --no-install playwright test tests/e2e/smoke/bsc-chat-adm01.spec.js --workers=1
48 passed (16 casos × proyectos mobile, tablet y desktop)

npm run lint:js            OK (salida sin errores)
npm run lint:inline-styles Inline style check passed
npm run lint:scss          OK sass/... (incluye home.scss)
npx --no-install stylelint sass/plugins/bsc-chat/assets/css/home.scss   sin avisos
git diff --check           sin hallazgos en mis archivos (solo aviso CRLF previo de Module.php, ajeno)

bash tools/chat-test.sh --php -l <ControlSummary.php, screens/home.php, routes/control.php, views/home.php, views/partials/nav.php>
No syntax errors detected (5 de 5)

bash tools/chat-test.sh F09
Hoy falla por un error de sintaxis ajeno en Module.php:539 (OPS03 en curso) y, antes, por F09.php:314 (premisa de que el módulo real no declara rutas).
Copia temporal de F09 con solo la línea 314 adaptada (ya borrada), invocada con --php antes del cambio de Module: «F09 OK»
```

La copia temporal con la línea 314 ajustada confirma que `routes/control.php` y `screens/home.php` se aceptan sin rechazos (`Routes::rejected()` y `Screens::rejected()` vacíos). Esa corrida omitió los casos de enlaces simbólicos y MySQL (sin permiso de enlaces; sin configuración desechable al invocar el archivo directamente).

**Rojo previo.** Las pruebas se escribieron antes que el código. La primera corrida falló en los 36, pero por `spawnSync php ENOENT` y por la ausencia de `home.css`/`home.js`, no solo por la conducta. No se repitió el rojo aislado por caso tras definir `BSC_PHP`.

## Criterios de aceptación

1. **Pausar un canal detiene las respuestas automáticas, se refleja tras recargar; reanudar no reenvía sin revisión.** Casos «pausa global…» (dos POST con canal, versión y `paused:true`, claves distintas; tras remontar la pantalla ambos canales figuran «En pausa» y el botón dice «Reanudar bot») y «pausa de un solo canal…» (un solo POST; el diálogo de reanudar dice «no se reenvía lo pendiente»). La detención real de salidas y la conciliación previa a reanudar son de `PauseChannel` (OPS01); aquí el servidor es sintético.
2. **Alerta con causa con cola atrasada o canal caído; sin permiso no se ofrece la pausa.** «estado de canales…» (WhatsApp caído y cola atrasada con su texto de causa, banner de atención manual); `ControlSummary` genera `channel_down`, `queue_lagging`, `budget_near`; «sin permiso de configuración…» (ni botón ni diálogo en el DOM, porque la vista no los emite).
3. **Carga, vacío, error recuperable, éxito y permiso retirado; teclado y foco; capturas.** «carga, vacío, error recuperable…» (Cargando, «No hay canales activos», 503 con Reintentar, 401 «Sesión vencida», 403 «permiso»); «permiso retirado a mitad de la pausa» (403 en `/pause` elimina controles y diálogo); «teclado» (foco en el alcance al abrir, Tab contenido, Escape devuelve el foco al botón); sin desbordamiento horizontal a 320, 390, 412, 768, 1024, 1366 y 1536 px; capturas en `docs/chat-bsc/evidencia/ADM01-capturas/` con datos sintéticos.

Adversos cubiertos: doble clic (un POST por canal, no cuatro), reanudación con 409 (el diálogo pide revisión y el estado no cambia), fuente caída («Sin datos» y alerta, no cero), canal o modo inválidos rechazados con `invalid_request`, lista cerrada de claves del resumen y ausencia de secretos o contactos en el DOM.

## Lo que no se probó

- Nada contra WordPress real: la vista se renderiza con PHP y dobles de funciones de WP; el servidor REST es un doble de Playwright. No se verificó `Menu::screen` ni el encolado real de los recursos.
- La ruta `Control_summary` no se ejecuta de punta a punta (falta la conexión). `ControlSummary` se probó con un almacén falso, sin MySQL.
- Auditoría de la pausa: se confía en `OperationsStore::pause` (OPS01); aquí no se verifica la fila escrita.
- No se corrió PHPStan ni PHPCS. No se comprobó WebKit.
- El valor «Tope» no se edita desde la pantalla (no hay pantalla de destino).

## Riesgos

- Una pausa global es una serie de peticiones: si una falla a mitad, quedan algunos canales pausados. La pantalla lo dice («Se aplicó a N de M canales») y recarga el estado.
- Los umbrales de alerta (cola > 300 s, gasto ≥ 80 %) son constantes de `ControlSummary`; conviene confirmarlos con operaciones.
- `home.js` consulta cada 30 s; se cancela con cada recarga y se detiene al perder el permiso.

## Reversión

Borrar los archivos nuevos de la lista. No hay datos, opciones, tablas ni cambios en archivos compartidos; el módulo sigue como antes y la pantalla desaparece del menú.

## Integración del coordinador

- Segunda revisión: APTO (revisor-ADM01).
- `tests/integration/F09.php` se ajusta en este commit: el módulo real puede declarar rutas propias si las iniciales van primero, intactas, y ninguna declarada se rechaza (ADM01 declara la primera, `Control_summary`).
- Dependencia de integración con dueño pendiente de asignar (OPS03 en su siguiente ronda o un ticket posterior): `handler` o `bind` de `Control_summary`, fuentes reales de cola de espera y gasto del día, y `Ops_pause` para WhatsApp e Instagram. Hasta entonces la pantalla muestra «No se pudo cargar».
- Aviso menor: `home.js:218` exige `/wp-admin/` en la raíz; una instalación en subdirectorio no navegaría con el selector móvil.

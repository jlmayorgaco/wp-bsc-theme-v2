# ADM12 · Avisos al equipo y resumen diario

Estado: corregido tras la revisión (CORREGIR); pendiente de nueva revisión. No se marca como aprobado.

## Resumen

Reglas de aviso y resumen con transportes inyectados (sin red, claves ni base de datos).

- `NotifyTeam` avisa a quien está en turno, una vez por persona, hilo y motivo. Usa push y, si no llega o no está activo, correo. El aviso solo lleva canal, motivo, un texto fijo y una etiqueta opaca (hash), nunca el hilo ni datos de la clienta. Cualquier fallo de preferencias, turno o transporte se contiene y se cuenta; el reclamo se libera si nadie recibió el aviso.
- `DailyDigest` envía por correo cifras del día anterior en hora de Bogotá (zona inyectable): chats, esperas, pedidos y ventas originadas en chat, preguntas sin respuesta. Valida la forma exacta de las cifras, sale una vez por persona y día y respeta el silencio.
- `WebPush` valida la carga (cinco campos exactos). Solo acepta https hacia una lista cerrada de servicios push (`fcm.googleapis.com`, `updates.push.services.mozilla.com`, `web.push.apple.com`, `*.notify.windows.com`), sin userinfo, sin IP literal y con puerto ausente o 443. Retira suscripciones con 404/410. La firma VAPID es del transporte inyectado; no hay claves en el código.
- `Mail` resuelve la dirección en infraestructura y rechaza saltos de línea en asunto y dirección.
- `notify.js` activa y desactiva avisos en el navegador con `save`/`remove` inyectados y la clave pública recibida del servidor. `notify-worker.js` reconstruye el texto desde listas cerradas y abre la bandeja del mismo origen.

## Archivos (todos propios)

- `plugins/bsc-chat/src/Application/Operations/NotifyTeam.php`
- `plugins/bsc-chat/src/Application/Operations/DailyDigest.php`
- `plugins/bsc-chat/src/Infrastructure/Notify/WebPush.php`
- `plugins/bsc-chat/src/Infrastructure/Notify/Mail.php`
- `plugins/bsc-chat/assets/js/notify.js`
- `plugins/bsc-chat/assets/js/notify-worker.js`
- `plugins/bsc-chat/tests/integration/ADM12.php`
- `docs/chat-bsc/evidencia/ADM12.md`

## Comandos

- Antes de implementar: `bash tools/chat-test.sh ADM12` → `Class "...NotifyTeam" not found`, `Fallaron: ADM12`.
- `bash tools/chat-test.sh ADM12 F03` → `Pasaron 2 de 2.`
- `bash tools/chat-test.sh --php -l <cada PHP propio>` → `No syntax errors detected` (5 archivos).
- `npm run lint:js` → todas las líneas `OK`. No lista los JS del plugin; además `node --check` sobre `notify.js` y `notify-worker.js` → sin errores.
- `node docs/chat-bsc/plan/tablero.cjs check` → `Validación correcta · 168 fichas`.

## Criterios

1. **Espera nueva avisa a quien está en turno y no se repite.** Caso «espera nueva avisa…»: 2 avisos al primer mensaje, 0 al repetir el mismo hilo (2 duplicados), otro hilo y otro motivo sí avisan.
2. **Silenciado no envía; un fallo no bloquea.** Casos «silenciar no envía nada» (sin push, correo ni reclamo consumido; reactivar vuelve a avisar), «un fallo del servicio…» (push y correo que lanzan, preferencias ilegibles y turno ilegible: sin excepción, reclamo liberado, el siguiente mensaje reintenta), «respaldo por correo». Resumen silenciado o con correo caído en «resumen silenciado, con fallo…».
3. **Normal y adverso con datos sintéticos, sin residuos ni orden.** Diez casos en memoria con estado propio, ejecutados en orden y en orden inverso. Adversos: canal, motivo, cuenta e hilo inválidos; cifras negativas, moneda o campo extra en el resumen; campo extra en push; endpoint http; inyección de cabeceras; ausencia de hilo, teléfono y nombre en las cargas.

## Integración pendiente (no tocada por no ser mis archivos)

- `Module`: construir `NotifyTeam`/`DailyDigest` con sus funciones, programar el cron del resumen diario y registrar el service worker (`notify-worker.js?inbox=<url de la bandeja>`).
- Llamar a `NotifyTeam::notify()` al pasar un hilo a espera y al traspasar (IN02), siempre fuera de la transacción.
- Persistencia que aún no existe y requiere ajuste mínimo del coordinador: (a) preferencias por persona (`enabled`, `push`, `mail`); (b) suscripciones push; (c) reclamo atómico con caducidad (p. ej. `INSERT` único o `add_option`/transient) con liberación; (d) fuente de «en turno» (ADM11, `Shift`); (e) cifras del resumen diario (BI/analítica).
- Rutas para guardar/retirar suscripción y activar/silenciar (no se creó ninguna); texto de interfaz de esos controles en `generated/copy.php`.
- Textos de los avisos y del correo del resumen están como constantes en español dentro de las clases, no en `generated/copy.php`.
- Ajustes del servidor: claves VAPID y transporte HTTP/VAPID reales, `wp_mail` como transporte de correo.

## No probado

Push real, firma VAPID, `wp_mail`, service worker en navegador (Playwright), cron, concurrencia entre dos conexiones del reclamo atómico, PHPStan/WPCS (`composer run lint:quality`), `npm run lint` completo. `lint:js` no cubre los JS nuevos.

## Riesgos

- Si el reclamo se implementa sin atomicidad, dos mensajes simultáneos podrían duplicar el aviso.
- Si la liberación del reclamo falla, ese hilo no vuelve a avisar hasta que caduque.
- La fuente de cifras debe respetar el rango `[desde, hasta)` en UTC que recibe.
- Importes con dos decimales fijos (unidad menor /100).

## Reversión

Borrar los siete archivos nuevos listados. No hay migraciones, rutas ni cambios en archivos compartidos.

## Correcciones de la revisión

1. **Hosts de push (alto).** `WebPush::allowed()` reemplaza la regex: `parse_url`, https, sin userinfo, puerto ausente o 443, sin IP literal ni corchetes, host exacto o sufijo con punto. Prueba «hosts de push: lista cerrada…» con `localhost`, `127.0.0.1:6379`, `169.254.169.254`, `[::1]`, `10.0.0.5:22`, `user:pw@evil.test`, `user:pw@fcm…`, `0x7f.1`, `fcm.googleapis.com.evil.test`, `evilnotify.windows.com`, `notify.windows.com` pelado, puerto 8443 y punto final; solo llegan los cinco permitidos. La reproducción del revisor (`adm12rev_adv.php`) solo muestra `fcm.googleapis.com` en el transporte.
2. **Día local (medio).** `DailyDigest` recibe `$timezone` (por defecto `America/Bogota`) y llama a `stats(cuenta, equipo, desde, hasta)` con el rango `[00:00, 24:00)` local convertido a UTC (`Y-m-d H:i:s`). El correo muestra la fecha local, sin «UTC». Prueba «el resumen usa el día local…»: 03:00 UTC → día 8, rango 05:00 del 8 a 05:00 del 9; 12:00 UTC → día 9, rango 05:00 del 9 a 05:00 del 10.
3. **Ids (bajo).** `NotifyTeam` y `DailyDigest` normalizan con `ctype_digit` a enteros positivos (máx. 18 dígitos), sin repetir; lo inválido suma a `failed`. Prueba «ids numéricos en texto…»: `['5',6,6,'x',-3,'0','7.5','']` → avisa a 5 y 6, `failed` = 5; el resumen con `['3','z']` envía 1 y falla 1.
4. **Asunto (bajo).** `Mail` filtra `\x{2028}` y `\x{2029}` con `/u`; un asunto con UTF-8 inválido también se rechaza. Prueba «el asunto rechaza separadores Unicode de línea» (acepta «Resumen de chats · 2026-03-09»).

## Requisito para el ticket de conexión: contrato del reclamo

El reclamo (`claim(clave): bool`, `release(clave)`) que cablee `Module` debe ser:

- **Atómico**: dos procesos que reclaman la misma clave a la vez, uno solo recibe `true` (p. ej. `INSERT` con clave única o `add_option`, nunca leer y luego escribir).
- **Con caducidad (TTL)**: la clave expira por sí sola, para que un hilo que vuelve a esperar con el mismo motivo pueda avisar otra vez, y para que una liberación fallida no silencie el hilo para siempre. TTL sugerido: unos minutos a pocas horas; lo fija el ticket de conexión.
- **Liberable**: `release` borra la clave cuando nadie recibió el aviso, para permitir el reintento.
- **Probado con dos conexiones reales** en MySQL desechable (carrera de dos reclamos simultáneos, expiración y liberación). Los dobles en memoria de ADM12 solo cubren las reglas, no esta garantía; el código depende por completo de la atomicidad del reclamo.

## Verificación de la corrección

- `bash tools/chat-test.sh ADM12 F03` → `Pasaron 2 de 2.` (14 casos de ADM12, en orden y en inverso).
- `--php -l` en los 5 PHP propios sin errores; `node --check` en `notify.js` y `notify-worker.js` sin errores.

## Integración del coordinador

- Revisión: CORREGIR (SSRF en `WebPush`, día del resumen en UTC, ids en texto, separadores Unicode). Corregido en la segunda ronda; el coordinador verificó `WebPush::allowed()` sobre el código, la suite ADM12 y el script adverso del revisor, sin una segunda revisión completa.
- Pendiente para el ticket de conexión: persistencia, rutas, cron del resumen, registro del service worker, llamadas a `NotifyTeam::notify()`, textos en `generated/copy.php` y el contrato del reclamo atómico con TTL probado con dos conexiones.

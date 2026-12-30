# Evidencia OPS07 · Conectar en el módulo las piezas aprobadas apagadas

Ejecutor: sonnet-OPS07. Rama `MVP2`. No se ejecutó ningún comando Git que cambie estado. No se tocó red, credenciales ni producción.

## Resultado

`bash tools/chat-test.sh OPS07` pasa (1 de 1), con MySQL 8 desechable. Tras la revisión, la suite completa da 71 de 71 en dos pasadas seguidas (OPS03 y F09 ya traen las ediciones del coordinador).

## Diff por archivo (solo los míos)

| Archivo | Cambio |
|---|---|
| `src/Module.php` | Servicios bajo demanda: `team_store`, `tools`, `notify_store`, `auto_assign`, `notify_team` (en turno), `alert_team` (supervisión), `web_push`, `mailer`, `daily_digest`, `quick_replies`, `snoozes`, `tags`. `extend()` conecta Control, Equipo, Avisos y Herramientas de bandeja, cada grupo contenido por separado. `override()` admite `push`, `mail`, `clock` y `null` (solo simulación). Avisos de espera en cola estática, entregados en `flush()` tras confirmar (nunca dentro de la transacción). Despertar de pospuesto al entrar un mensaje (envuelve `fresh` dentro de la ingesta). `waiting` filtra pospuestos. Trabajo periódico dentro de `bsc_chat_watchdog` (`periodic()`): despertar por hora, reparto, resumen diario, purga de reclamos. Fuentes reales de cola (`InboxToolsStore::attention`) y gasto (`spend()`, suma de `ai.usage` del día). Pausa en WhatsApp e Instagram. |
| `src/Http/OpsController.php` | Parámetro opcional `$channels` al final; sin él, comportamiento anterior (OPS01 intacto). |
| `src/Http/ControlController.php`, `TeamController.php`, `InboxToolsController.php`, `NotifyController.php` | Nuevos. Conectan con `Routes::bind()`. Traducen `duplicate_shortcut`, `version_conflict`, `limit_reached` a `conflict` y `thread_not_found` a `not_found`. |
| `routes/notify.php` | Cuatro operaciones (`Notify_status/preferences/subscribe/unsubscribe`), sin `handler` (se conectan con `bind()`; con `handler` F09 rechaza el descriptor porque su `Routes` no tiene resolutor). |
| `migrations/012_notify.php` | `notify_prefs`, `notify_subs`, `notify_claims`. |
| `src/Infrastructure/Db/NotifyStore.php` | Preferencias, suscripciones (tope 10 por persona), reclamo atómico con TTL (`INSERT IGNORE` + `UPDATE` condicional por caducidad, sin interbloqueos), `holds`, `purge`, cifras del resumen. |
| `src/Infrastructure/Db/InboxToolsStore.php` | Respuestas rápidas con versión condicional, etiquetas por diferencias, filtros, pospuestos (`snooze/release/hidden/due`), `attention`. |
| `src/Infrastructure/Db/InboxReader.php` | `threads(team, actor, id, tag)`: la lista excluye pospuestos y filtra por etiqueta; el detalle no. |
| `tests/integration/OPS07.php` | Prueba nueva, escrita primero y en rojo. |
| `docs/chat-bsc/contratos/OPS07.yaml` | Contrato de las cuatro rutas de avisos. |

`Module.php` ya tenía cambios sin confirmar de otros tickets antes de OPS07; el `git diff` del archivo los incluye.

## Comandos y resultados

- `bash tools/chat-test.sh OPS07` → «Pasaron 1 de 1».
- `bash tools/chat-test.sh --php -l <archivo>` sobre cada PHP tocado o nuevo (Module, los cuatro controladores, OpsController, notify.php, NotifyStore, InboxToolsStore, InboxReader, 012_notify.php, OPS07.php) → sin errores de sintaxis.
- `bash tools/chat-test.sh` → «Pasaron 69 de 71. Fallaron: F09 OPS03».
- Copia temporal de OPS03 con las dos aserciones `21 === count(rutas)` cambiadas a 40 (archivo borrado después) → pasa. Es decir, esas dos son lo único que rompe OPS03.
- No se tocó JS: `npm run lint:js` y `lint:inline-styles` no se ejecutaron por eso.

## Aserciones ajenas (resueltas por el coordinador)

1. `OPS03.php:367` y `:457`: `21 === count($GLOBALS['routes'])`. Con OPS07 hay 40 rutas (tras arranque simulado y en supervisado). Hay que actualizar el número a 40 en OPS03.
2. `F09.php:825`: «La bandeja conserva sus recursos» espera 6 scripts; hay 7. No viene de OPS07: lo causa el cambio sin confirmar de `Assets.php` (añade `navigation` y `responsive`, de QA01/UI). Hay que actualizar F09 o `Assets.php` según decida el coordinador.
3. F01 (11 ganchos exactos) pasa: OPS07 no añade ganchos; reparto, despertar y resumen cuelgan de `bsc_chat_watchdog`.

## Qué de H1 queda demostrado en simulación

Con la base desechable y transporte simulado, por los ganchos y rutas reales de `Module`:
- Entra un mensaje simulado → el chat queda en espera → un único aviso a quien está en turno y atiende el canal (no a quien no lo está; otro mensaje del mismo chat no repite; silenciar evita el aviso; sin push cae a correo).
- El reparto asigna las esperas a quien está en turno sin pisar una toma manual (también cuando la toma ocurre entre la lectura de la cola y el reclamo).
- El Centro de control muestra la espera (cola, más antigua, atendidos) y el gasto de IA; pausar detiene WhatsApp **e** Instagram (versión obsoleta → `conflict`).
- Espera larga → aviso de supervisión una sola vez.
- Pospuestos: salen de lista, Control y reparto; despiertan por mensaje y por hora; etiquetas y filtro por etiqueta (a nivel de lector); respuestas rápidas con control de versión; filtros guardados.
- Resumen diario: un correo por persona y día, a partir de las 07:00 de Bogotá, con el día anterior.
- Carreras con conexiones reales: seis procesos reclamando la misma clave (gana uno), dos pasadas de reparto (un solo dueño), alertas simultáneas (un solo aviso).
- Apagado (`BSC_CHAT_ENABLED=0`): ninguna ruta, ningún trabajo ni aviso, datos y tablas intactos; reactivar no agrega ganchos.

## Qué NO queda demostrado

- El aviso real al celular: no hay transporte VAPID ni navegador. `web_push` devuelve 0 sin un sustituto y el aviso cae a correo. Hace falta navegador con push, clave VAPID (`BSC_CHAT_VAPID_PUBLIC_KEY`) y el service worker servido.
- `wp_mail` real (solo se usa en modo supervisado; en pruebas se sustituye), el cron real de Action Scheduler (se invoca el gancho), lectura real de WooCommerce para cupones y ventas del resumen.
- WPCS y PHPStan: no están instalados en el entorno.
- Interfaz: ninguna pantalla monta aún `inbox-tools.js`/`notify.js` (UI08).

## Riesgo y reversión

- **Migración 012:** en una base ya instalada `Schema::ready()` es falso hasta ejecutar `install()`. Mientras tanto `schema_guard` contiene todo el módulo, no solo los avisos: no se registra ninguna ruta ni corre ningún trabajo. **El despliegue debe ejecutar `wp eval 'BSC\Chat\Module::install();'` antes de activar el módulo.**
- **Reversión:** `BSC_CHAT_ENABLED=0` apaga todo sin borrar datos. Revertir los archivos de la tabla devuelve el estado anterior; las tres tablas nuevas pueden quedar vacías sin efecto.
- **Reloj:** `Module::override('clock', …)` solo funciona en simulación.

## Dependencias y decisiones para el coordinador

1. `TeamStore::waiting()` no excluye pospuestos; lo hace `Module` filtrando 500 filas. Conviene moverlo a SQL en TeamStore.
2. La lista REST `/threads` no acepta `tag` (`InboxQueries`/`Routes` no son míos): el filtro por etiqueta funciona en el lector pero no llega por REST.
3. `Assets.php`/pantalla (UI08) deben encolar `inbox-tools.js/.css` y `notify.js`; `generated/copy.php` no trae los textos de los avisos (se usan textos fijos de `NotifyTeam`).
4. `CX06.yaml` dice que `tags` es `string[]`; el código devuelve `{tag,label}`.
5. Regla de AutoAssign: si una pasada pierde el reclamo contra otra que sí asignó, la primera aún puede alertar a supervisión de un chat ya asignado.
6. Decisiones que tomé y que se pueden cambiar: preferencias por defecto todas activas; TTL de aviso 4 h y del resumen 3 días; destinatarias del resumen = quien tiene `bsc_chat_monitor`; tope de gasto 0 («sin tope») salvo `BSC_CHAT_AI_DAILY_CAP_MICRO`; supervisión de alertas = quien tiene `bsc_chat_assign`.
7. Actualizar OPS03 (21→40) y resolver F09 (ver arriba).

## Corrección tras la revisión (CORREGIR)

Cada punto se escribió primero como prueba en rojo en `OPS07.php` y luego se aplicó el cambio mínimo.

| # | Cambio | Prueba |
|---|---|---|
| 1 | `Module::notify_waiting()` y `alert_supervisors()` pasan a `notify()` la clave `hilo@waiting_since` (texto de `CAST(waiting_since AS CHAR)`), así cada episodio de espera tiene su aviso y su alerta aunque el reclamo anterior siga vivo. Si no se puede leer el episodio, la alerta lanza y AutoAssign la deshace. | Resolver, nuevo mensaje a los 30 min → aviso nuevo; alerta de supervisión del primer y del segundo episodio. Falló en rojo en las dos. |
| 2 | `WebPush::allowed()` pasó de `private` a `public static` (misma regla, sin cambios). `NotifyStore::subscribe()` la aplica y la ruta responde `invalid_request` (400). | `169.254.169.254`, `127.0.0.1:8080`, `evil.example` y `fcm.googleapis.com:8443` rechazados; `fcm.googleapis.com/…` válido guardado. |
| 3 | `InboxToolsStore::attention()` calcula la antigüedad con `TIMESTAMPDIFF(SECOND, waiting_since, UTC_TIMESTAMP())`. | `/control` con `SET time_zone` `-05:00`, `+09:00` y `SYSTEM`: ≈600 s. En rojo con `-05:00` (daba 0). |
| 4 | `NotifyStore` recuerda la caducidad de cada reclamo propio y `release()` borra solo la fila con esa caducidad; una clave que la instancia no reclamó no se borra. | A reclama, caduca, B reclama, A libera tarde: B conserva el suyo. |
| 5 | `put_thread_tags()` aplica altas y bajas por fila, con el hilo bloqueado (`FOR UPDATE`) y la base de comparación leída por `thread_tags()`; el máximo de 8 se comprueba bajo el bloqueo (`limit_reached`). | Dos conexiones: dos altas conservan ambas; con siete etiquetas, dos altas dejan ocho y la segunda se rechaza. |
| 6a | `subscribe()` comprueba el tope de 10 y escribe bajo `GET_LOCK` propio de la persona. | Seis procesos a la vez con ocho guardados: aceptan exactamente dos y quedan diez. En rojo (aceptaba las seis). |
| 6b | `InboxReader` recibe el reloj del módulo (`Module::reader()` pasa `self::now()`). | Con el reloj real el pospuesto no sale; con `override('clock')` en 2031 sí. |
| 6c | `holders()` recibe los canales y comprueba la pertenencia por el canal del chat (el resumen, cualquiera de los dos). | Alerta de una espera larga de Instagram llega a supervisión. Pasaba antes también: `member()` hoy acepta ambos canales; el cambio evita depender de eso. |
| 6d | `InboxToolsStore::waiting()` excluye pospuestos en SQL antes del `LIMIT`; el cierre `waiting` de AutoAssign lo usa en vez de filtrar 500 filas. | Con la espera más antigua pospuesta, la cola con límite 1 trae la siguiente real. |
| 7 | Comentario de `012_notify.php` corregido (`INSERT IGNORE` + `UPDATE` condicional, liberar con la misma caducidad). Riesgo de `install()` explicado arriba. | — |

Archivo adicional editado con autorización: `src/Infrastructure/Notify/WebPush.php` (solo visibilidad de `allowed()`).

Verificación: `bash tools/chat-test.sh` completa, dos pasadas, 71 de 71; `--php -l` sin errores en Module, InboxToolsController, WebPush, NotifyStore, InboxToolsStore, InboxReader, 012_notify.php y OPS07.php.

## Ronda 3

Regresión de la ronda 2: `put_thread_tags()` abría `START TRANSACTION`. `Inbox_tag` corre dentro de la transacción de `RequestGuard::command()`, así que MySQL confirmaba la exterior de forma implícita: el recibo de idempotencia quedaba `pending` y, tras un rechazo, el reintento con la misma clave daba `receipt_incomplete` (500).

| # | Cambio | Prueba (en rojo antes) |
|---|---|---|
| 1 | `InboxToolsStore::put_thread_tags()` ya no abre ni cierra transacciones. Bloquea con `SELECT … FOR UPDATE` (el hilo y sus etiquetas, lectura bloqueante para ver lo último confirmado). `Module` envuelve la escritura en `UnitOfWork::run_or_join`: se une a la del guardia y, fuera de ella, abre la suya. | Por la ruta real con `RequestGuard`: otra conexión llena el último lugar entre la lectura y la escritura; el alta responde `conflict` (409), no deja ningún recibo `pending` y el reintento con la misma `Idempotency-Key` vuelve a dar `conflict`, no 500. Marca del revisor: dentro de una transacción exterior con una fila de marca, `put_thread_tags()` (alta y alta rechazada por tope) y `ROLLBACK` dejan la marca en 0. La prueba de concurrencia de dos conexiones envuelve las escrituras en `run_or_join`, como `Module`. |
| 1b | Revisé `NotifyStore` e `InboxReader`: ninguno abre transacciones (`grep` de `START TRANSACTION`/`COMMIT`/`ROLLBACK` sin resultados; `NotifyStore` solo usa `GET_LOCK`, que no confirma). | — |
| 2 | `NotifyStore::lock_name($prefix, $database, $user)`: `bsc_` + 56 hex de SHA-256 sobre base, prefijo y persona (60 caracteres; MySQL admite 64). | Con un prefijo de 46 caracteres cabe en 64, difiere entre bases y entre personas. |
| 3 | `NotifyStore::$held` acotado a 64 entradas (`remember()` olvida la más antigua; liberar un reclamo olvidado no hace nada y caduca solo). | 300 reclamos en una instancia dejan como mucho 64 recordados. |

Archivos: `src/Infrastructure/Db/InboxToolsStore.php`, `src/Infrastructure/Db/NotifyStore.php`, `src/Module.php`, `tests/integration/OPS07.php`.
Verificación: suite completa en dos pasadas y `--php -l` de los cuatro archivos (resultados arriba en la respuesta).

## Integración del coordinador

- Revisión especializada en tres rondas:
  - Ronda 1, CORREGIR: avisos sin episodio, allowlist de push al suscribir, zona horaria y carreras menores.
  - Ronda 2, CORREGIR: transacción propia en `put_thread_tags()`, que confirmaba la del guardia.
  - Ronda 3, APTO.
- La tercera ronda la autorizó la persona usuaria («continúa con todo lo que hace falta sin mi autorización»), en lugar de detenerse tras dos rondas fallidas.
- Ediciones autorizadas fuera del alcance:
  - `WebPush.php`: solo la visibilidad de `allowed()`.
  - `tests/integration/OPS03.php`: 21 → 40 rutas, editado por el coordinador.
- Decisiones aceptadas:
  - Avisos activos por defecto.
  - Supervisión: quien tenga `bsc_chat_assign`.
  - Resumen diario: quien tenga `bsc_chat_monitor`.
  - El gasto de IA no tiene tope, salvo `BSC_CHAT_AI_DAILY_CAP_MICRO`.
- Despliegue: ejecutar `Module::install()` antes de activar el módulo. Sin la migración 012, `schema_guard` mantiene todo el módulo contenido.
- Pendientes sin dueño:
  - `tag` en `/threads` por REST (`InboxQueries`, `Routes`).
  - `CX06.yaml` describe `tags` como `string[]`, pero el código devuelve `{tag,label}`.
  - Tope de gasto unificado con `GuardBudget.daily`.
  - Alerta de supervisión sobre un chat ya asignado (regla de ADM11).

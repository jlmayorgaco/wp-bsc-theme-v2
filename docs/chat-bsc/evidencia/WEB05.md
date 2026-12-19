# Evidencia WEB05 · Conectar el canal web al núcleo

Ejecutor: sonnet-WEB05. Rama `MVP2`. No se ejecutó ningún comando Git que cambie estado. Sin red ni credenciales. No se marca como aprobada.

## Estado: BLOQUEADO por tres archivos ajenos (una palabra cada uno)

Todo lo que cabe en los archivos propios está hecho y probado. El canal **no se puede encender** hasta que tres archivos que la ficha no lista admitan `web`. No los edité (regla 8 de `AGENTES.md`). El interruptor lo hace cumplir solo: con la bandera encendida y esas piezas sin cambiar, `Module` no registra rutas ni widget.

`bash tools/chat-test.sh WEB05` **falla en el árbol real a propósito**, con el mensaje `BLOQUEADO: …`, justo en el primer punto que necesita esas piezas. Todo lo anterior (listas de canal, ventana, apagado por defecto) pasa. Con el parche de abajo aplicado en una copia de ensayo, `WEB05` pasa de punta a punta, tres veces seguidas.

### Dependencias (parche exacto, 3 líneas)

| Archivo (no propio) | Por qué | Cambio |
|---|---|---|
| `src/Infrastructure/Db/InboxReader.php:60` | `__construct` lanza `invalid_inbox_scope` con cualquier canal que no sea Meta. Sin esto la bandeja no puede mostrar el hilo web, y con la cuenta web incluida **rompería la bandeja de WhatsApp e Instagram**. | `array( 'whatsapp', 'instagram' )` → `array( 'whatsapp', 'instagram', 'web' )` |
| `src/Infrastructure/Db/MessageDeliveryStore.php:90` (`provider_key`) | `DeliverMessage` exige un `remote_id` para `Delivery::Sent`, y `record()` lo convierte en clave con `provider_key`, que rechaza `web`. Sin esto la respuesta ya publicada en el poll queda sin registrar como enviada. | misma ampliación de la lista |
| `src/Application/Operations/NotifyTeam.php` (`CHANNELS`) | `notify()` lanza `OperationRejected` con `web`: ni el aviso de turno ni la alerta de supervisión salen para un chat web en espera. | añadir `'web' => 'Chat web'` |

`Module::web_ready()` sondea las tres piezas sin escribir nada (construye un `InboxReader` con la cuenta web, llama a `provider_key('web', …)` y a `NotifyTeam::notify('web', …)` con transportes vacíos). Cuando el coordinador aplique el parche el canal se enciende solo, sin tocar `Module`.

Otras dependencias que **no** bloquean pero conviene registrar:

- `docs/chat-bsc/openapi.yaml`: los enums de `channel` (`Inbox_list`, resumen de hilo) deben incluir `web`. No lo toqué.
- `EventStore::claim`/`batches` solo conocen los trabajos `meta_ingest_*` y el resumen de contenido de Meta. Para no editarlo, `Module` trae un `web_claim` (≈30 líneas) que hace lo mismo que `claim` con el resumen del formato web (`web_ingest`). Alternativa más limpia: que `EventStore` admita `web_ingest` y entonces se borra `web_claim`, `ingest_web` y `process_web`. Decisión del coordinador.
- `docs/chat-bsc/entorno.md` (no lo toqué): documentar la bandera nueva `BSC_CHAT_WEB_ENABLED`.

## Resumen de lo construido

El canal web entra por el mismo núcleo que WhatsApp e Instagram:

1. **Entrada.** `WebChatController` registra el mensaje con `EventStore::record(…, 'web_ingest')`. `Module` avisa de trabajo nuevo (decora el `EventStore` que recibe el controlador), `flush()` lo agenda y `handle_job` lo consume con `ingest_web`: lee el hecho pendiente, lo descifra con la clave del evento, lo convierte en `ChannelEvent` (`sender` = `sid`, `event_id` = `sid:key`, hora = recepción) y lo pasa por el mismo `ProcessEvent` (identidad, hilo, bot, espera). La reclamación es `web_claim`.
2. **Bandeja.** `InboxQueries`, `Routes` (solo `Inbox_list`), `TeamPolicy` y `Module::member/reader/thread_channel` admiten `web`. Identidad anónima: `customer_id` y `verified_at` nulos; nada la vincula con una cuenta.
3. **Salida.** `adapter('web', 'bsc-web')` devuelve `WebChannel` (su propia bandeja cifrada, sin red, igual en simulación y supervisado). El poll de la visitante la lee.
4. **Ventana.** Ver decisión 1.
5. **Rutas y widget.** `Module::resolve(WebChatController)` devuelve el controlador solo si `web_on()`. `Widget` se engancha en `boot()` solo con la bandera encendida; aun así solo emite si `web_on()` confirma en cada petición.
6. **Purga.** `VisitorSession::purge()` cuelga del barrido de un minuto (`periodic`, paso `web_unavailable`), solo con la bandera encendida.
7. **Apagado.** `BSC_CHAT_WEB_ENABLED` (apagada por defecto; un valor inválido cuenta como apagado). Con ella apagada o el módulo apagado: ningún gancho nuevo, ninguna ruta pública, ningún widget, ninguna escritura.

## Diff por archivo

Estadística (`git diff --stat`, solo mis archivos de código): 8 archivos, +495 −58. Más `tests/integration/WEB05.php` (nuevo, 763 líneas, LF).

| Archivo | Cambio |
|---|---|
| `src/Application/Data/InboundEvent.php` | Lista de canales: + `'web'`. |
| `src/Domain/Inbox/Identity.php` | Lista de canales: + `'web'`. |
| `src/Application/Inbox/InboxQueries.php` | Filtro de canal de la lista: + `'web'`. |
| `src/Application/Inbox/WindowStatus.php` | Solo documentación: por qué el canal web no tiene ventana (el comportamiento `none`/`text`/`no_window` ya estaba por CX07). |
| `src/Application/Data/CommandInput.php` | `channel` admite `web` salvo en `Pause` (la pausa es de Meta); `channels` del borrador admite `web`. |
| `src/Admin/TeamPolicy.php` | `allows()`: + `'web'`. |
| `src/Http/Routes.php` | Filtro `channel`: `web` solo en `Inbox_list`; `Followups_list` sigue siendo de Meta. |
| `src/Module.php` | Ver abajo. |

`Module.php` (cambios por bloque; el resto de OPS07 y fichas anteriores intacto):

- `use` nuevos; constante `WEB_ACCOUNT = 'bsc-web'`; `JOB_KINDS` + `'web_ingest'`; `$widget_hooked`.
- `boot()`: registra `Widget` solo con la bandera.
- `resolve()`: devuelve `WebChatController` con `web_on()`; el resto sigue lanzando.
- `handle_job()`: rama `web_ingest`.
- `process_event()` se parte en `process_event()` + `process_web()` + `build_process_event($claim)`. **Es el único cambio que reindenta código existente** (≈40 líneas de las 495); la conducta de Meta no cambia.
- `turn_text()` y `window_events()` leen el contenido con `event_item()` (formato Meta o web).
- `deliver()`: política con `delivery_policy()`, pausa solo de Meta, permiso `granted` ligado a la sesión viva en la web.
- `adapter()`: rama web. `withdraw()`: sin efecto en web. `thread_channel()`, `member()`, `reader()`, `notify_waiting()`: admiten `web` (`member` y `reader` solo con `web_on()`).
- `periodic()`: paso de purga web.
- Nuevos: `channel_account`, `web_flag`, `web_on`, `web_ready`, `web_session_alive`, `web_sessions`, `web_channel`, `web_events`, `web_controller`, `delivery_policy`, `event_item`, `ingest_web`, `web_claim`, `frame`.

## Comandos y resultados

Desde la raíz del tema, base desechable `bsc-chat-test-mysql` en 127.0.0.1:33406.

```
bash tools/chat-test.sh WEB05 WEB01 F03 F09 OPS03 OPS07
  → Pasaron 5 de 6. Falla WEB05 con «BLOQUEADO: … tres rutas web (0)» (esperado hasta aplicar el parche).
bash tools/chat-test.sh        (suite completa, árbol real)
  → Pasaron 80 de 81. Falla solo WEB05, por lo mismo.
```

OPS03 sigue esperando **40** rutas y F09 pasa: con la bandera apagada no se registra ninguna ruta web, así que **no hay conteo nuevo que anotar**. Solo si una suite encendiera `BSC_CHAT_WEB_ENABLED` serían 43 (40 + 3).

Con el parche de tres líneas en una copia de ensayo (`scratchpad/shadow`, copia de `plugins/`, `docs/` y `tools/`; los archivos propios idénticos a los del árbol real):

```
WEB05 (tres ejecuciones seguidas)                       → OK, OK, OK
suite completa sin parche (copia)  → fallan WEB05, ADM04 y CRM02
suite completa con parche (copia)  → fallan solo ADM04 y CRM02
```

ADM04 y CRM02 fallan igual **sin** el parche en la copia (la copia no trae `admin/` ni otros archivos fuera de `plugins/`, `docs/`, `tools/`; ADM04 es además trabajo ajeno en curso). No hay regresión atribuible al parche ni a mis cambios.

Mutaciones (en la copia, restauradas después): `web_session_alive` siempre verdadero → falla «la respuesta a una sesión caducada se cancela»; la política web desviada → falla «WhatsApp dentro de la ventana: sale por su transporte».

```
bash tools/chat-test.sh --php -l <los 9 PHP tocados>     → No syntax errors detected (9 de 9)
phpcs --standard=phpcs.xml.dist WEB05.php                 → 0 errores, 0 avisos
phpcs sobre los 8 archivos de código: las 7 piezas pequeñas quedan igual que antes (0 nuevas);
  Module.php: mismo conjunto de avisos que en HEAD salvo el fin de línea (ver nota).
git diff --check (los 9 archivos)                         → sin avisos
tests/architecture/edges.php                              → rc 0
```

Nota de PHPCS: `Module.php` y los otros siete están en CRLF en el árbol (como pidió la tarea, conservé los finales). PHPCS marca `Generic.Files.LineEndings` en `Module.php` por eso; es previo a mi cambio. El conjunto de errores y avisos de `Module.php` es el de `HEAD` (92), sin ninguno nuevo. `WEB05.php` es nuevo y va en LF.

Sin residuos: el número de tablas de la base desechable no cambió tras ejecutar `WEB05` (2066 antes y después; esas tablas son de otras ejecuciones, no mías). El `finally` borra solo las tablas del prefijo propio.

## Criterios de aceptación

| Criterio | Cómo queda demostrado | Estado |
|---|---|---|
| Una visitante abre sesión y escribe; el hilo aparece en la bandeja con canal web; la asesora lo toma y responde; la visitante lo recibe en su consulta | `WEB05`, sección «Extremo a extremo»: `GET /threads` (canal `web`, `waiting`, anónimo, `Contacto xxxxxxxx`), filtro `channel=web`, toma y respuesta de Ana, poll con la respuesta y cursor | Demostrado **con el parche** en la copia; pendiente en el árbol real |
| Sin duplicados con reintentos | Misma clave y texto: 0 eventos, trabajos o mensajes nuevos; misma clave con otro texto: 409 sin escribir; repetir el mismo trabajo dos veces: un solo mensaje | Idem |
| Otra sesión no lee el hilo | Visitante nueva y otra con hilo propio: cada poll devuelve solo lo suyo; sesión con `sid` alterado: 403; cada sesión llena su propio hilo | Idem |
| WhatsApp e Instagram siguen igual | Siguen entrando y quedando en espera; WhatsApp dentro de la ventana sale por su transporte; a las 25 h no sale; el Centro de control sigue con dos canales; `Pause` con `web` es `invalid_request`; `Module::receive` rechaza `web` | Idem |
| Canal apagado: sin rutas ni widget, nada escrito | Sin bandera: mismos ganchos que OPS07, ninguna ruta web, `resolve` lanza, `wp_footer` vacío. Bandera apagada con rutas ya capturadas: 403 en las tres y los contadores de `events`, `jobs`, `web_sessions`, `web_outbox`, `web_rate` y `messages` no cambian | **Demostrado en el árbol real** (la parte sin bandera) y con parche (la parte con rutas capturadas) |
| Camino normal y adverso con dos conexiones reales y sin residuos | Camino normal y adverso: sí. Dos conexiones: la prueba usa una segunda conexión real solo para **leer** el estado. Carrera real entre procesos: **no** | Parcial (ver «Sin ejecutar») |

Otros casos cubiertos: sesión caducada (403 al escribir y al leer sin escribir nada; la respuesta de la asesora se cancela y no se publica), rotación a las 23 h y respuesta a las 25 h, límite de tasa (12 envíos por minuto y 2 `429` con 14), origen ajeno (403), cuerpo inválido (400), purga con y sin bandera, `TeamPolicy` con `web`, `InboundEvent`/`Identity`/`CommandInput`/`Routes` con `web` y con canales no permitidos.

## Decisiones para el coordinador

1. **Ventana web (decidida y justificada).** No hay 24 h ni plantillas de Meta. Se puede responder con texto libre mientras la visitante haya escrito en el hilo **y su sesión siga viva** (no revocada, no vencida su vida de 7 días y la cadena vigente sin caducar: `rotated_at + 24 h`). `WindowStatus` ya devolvía `none/text/no_window` para web (CX07); sigue igual. Sin sesión viva la respuesta se **cancela** (como una ventana cerrada), no se da por enviada.
   - **Hallazgo en WEB01:** `WebChannel::send` solo mira la vida de 7 días de la fila, así que publicaría una respuesta que la visitante ya no puede leer (su cadena caducó a las 24 h y su widget abre otra sesión y otro hilo). La política de `Module` lo evita con `web_session_alive`. Ajuste opcional en `WebChannel::send`: exigir también `rotated_at + TOKEN_TTL > now`.
   - La UI no sabe aún que una sesión caducada cancela la respuesta (`WindowStatus` no tiene el dato de la sesión). Una ficha de UI podría mostrarlo.
2. **Pausa.** La pausa del Centro de control es de WhatsApp e Instagram y **no** detiene el canal web. La respuesta web salió con ambos canales de Meta pausados (así nacen instalados). Si se quiere una pausa de emergencia que también cubra la web, hace falta una ficha propia: `OperationsStore` no admite `web`.
3. **Bandera.** `BSC_CHAT_WEB_ENABLED=1`, apagada por defecto, vale en simulación y en supervisado. Hace falta además el esquema completo (`Schema::migrate()` con `006_web.php`): sin él `web_on()` es falso.
4. **Purga.** Solo corre con la bandera encendida (cuatro `DELETE` por minuto no tienen sentido si el canal nunca se usó). Si se apaga la bandera, las filas caducadas se quedan hasta reactivarla. Alternativa: purgar también con la bandera apagada pero con un reclamo horario. Pedir decisión de privacidad/retención (30 días tras caducar es la constante de WEB01).
5. **IP del cliente.** `REMOTE_ADDR`, con el filtro `bsc_chat_web_remote_ip` para que el sitio ponga la IP validada detrás de su proxy. Si el hosting va detrás de un proxy y no se configura, todas las visitantes comparten la cubeta de IP (240/min).
6. **`web_claim` duplicado.** Ver «Dependencias». Recomiendo ampliar `EventStore` en una ficha de integración y borrar la copia.
7. **IA.** No se conectó IA13, ADM02, ADM03, IA14, IA17, IA18 ni IA23. El hilo web pasa por el mismo `ProcessTurn` con reglas locales que WhatsApp (saludo, alcance, derivación); la autonomía por canal (`AutonomyStore`) ya conocía `web`. Lo que cada una de esas fichas añada para web va en su integración.
8. **Privacidad.** No se comprobó que `PrivacyExporter`/`PrivacyEraser` alcancen las identidades web (son anónimas; la clave de exportación sería el correo o el teléfono, que aquí no existen). Revisar en la ficha de privacidad de H6.
9. **Verificación posterior.** No hay ninguna vinculación automática con una cuenta. Cuando exista un flujo de verificación (`Identity_request`), `Identity` ya admite `customer_id` y `verified_at` para `web`.

## Riesgo y reversión

- **Riesgo.** Con la bandera apagada (por defecto), nulo: no hay ganchos nuevos, rutas, widget ni escrituras; `Module::resolve` sigue lanzando. Los cambios que afectan a Meta son: las listas ampliadas (aceptan `web` además), `process_event` refactorizado (misma conducta, probada por OPS07, OPS03 y las suites de Meta) y `deliver()` que ahora pasa por `delivery_policy`, que para Meta delega en la política anterior sin cambios (probado con la mutación).
- **Con la bandera encendida.** Riesgos propios del canal público (WEB01): abuso por IP/sesión (límites ya probados), texto de la visitante como dato personal, bot respondiendo a anónimos. El hilo web no puede pausarse con el Centro de control (decisión 2).
- **Reversión.** Quitar los cambios de los 8 archivos (listas a `array( 'whatsapp', 'instagram' )`, `Module.php` a `HEAD`) y borrar `WEB05.php` y esta evidencia. Los datos web (`web_*`, eventos, hilos) quedan; no hay claves foráneas ni nada que migrar. Para apagar sin revertir: `BSC_CHAT_WEB_ENABLED=0`.

## Pruebas sin ejecutar

- **Carrera real entre procesos** de dos trabajos `web_ingest` sobre el mismo evento (la exclusión se apoya en `GET_LOCK` por remitente y `SELECT … FOR UPDATE`, igual que `EventStore::claim`; lo probado es la repetición secuencial) y de dos envíos a la vez del mismo mensaje.
- **WordPress real:** servidor REST, Action Scheduler, `wpdb` con reconexión, `rest_url` y orígenes. La prueba usa dobles de WordPress y un `wpdb` respaldado por `mysqli`.
- **Widget en navegador** con todo conectado (WEB02 se probó con dobles de PHP; aquí solo se comprueba que `wp_footer` imprime el contenedor con el canal listo y no con el canal sin conectar).
- **Filtro `bsc_chat_web_remote_ip`**: el doble de WordPress no define `apply_filters`; la rama con filtro no está ejercida.
- **Hilo web sin mensaje previo** (política `no_visitor_message`) y **`delivery_policy` con otra cuenta**: no hay forma de construirlos por las rutas; sin prueba directa.
- **PHPStan:** no se ejecutó (no está en la lista de comandos de la ficha).
- **Prueba del parche en el árbol real:** no se puede sin editar archivos ajenos. Se ejecutó solo en la copia.

## Ronda 1b

Estado: **CERRADO salvo la pausa web** (punto 5). Sustituye al estado «BLOQUEADO» de arriba y a las decisiones 2 (pausa) y 6 (`web_claim`), y al hallazgo de `WebChannel::send` en la decisión 1.

### Cambios (archivos ampliados por el coordinador)

| Archivo | Cambio |
|---|---|
| `Infrastructure/Db/InboxReader.php` | La lista de canales admite `web`. |
| `Infrastructure/Db/MessageDeliveryStore.php` | `provider_key` admite `web` (CRLF conservado). |
| `Application/Operations/NotifyTeam.php` | `CHANNELS` suma `'web' => 'Chat web'` (CRLF conservado). |
| `Infrastructure/Web/WebChannel.php` | `send` solo publica si `revoked=0`, `expires_at>now` **y** `rotated_at>now−TOKEN_TTL`: el mismo criterio de caducidad de la cadena firmada que `VisitorSession`. Con la cadena caducada devuelve `Failed` y no escribe en la bandeja. |
| `Infrastructure/Db/EventStore.php` | `claim` reconoce el formato `web_ingest` (resumen del JSON `{v,sid,key,text}`) cuando el canal es `web`; Meta no cambia. |
| `Module.php` | Se borró `web_claim`. `process_web()` usa `events()->claim`. |
| `docs/chat-bsc/openapi.yaml` | `web` en 5 enums: `Inbox_list.channel` (query), `Thread.channel`, los dos `channels` de configuración y `TestInput.channel`. No se tocó `Followups_list`, `Followup`, `Consent`, `ChannelStatus` ni `Pause`, porque `Routes`/`CommandInput` no aceptan `web` ahí. El archivo es LF; el YAML se valida con `yaml.safe_load`. |

### Pruebas nuevas (`tests/integration/WEB05.php`)

- **Carrera con dos conexiones reales** (reemplaza la comprobación de lectura): la conexión A reclama el hecho pendiente dentro de su transacción; la B, con su propio `UnitOfWork`, intenta lo mismo y falla con `resource_lock_timeout` mientras A retiene el bloqueo; confirmada A, B ya no encuentra nada pendiente. Solo A gana y el trabajo posterior no duplica el mensaje.
- **`WebChannel::send`**: sesión vigente publica; con `rotated_at=1` y la fila viva (`expires_at` lejano) devuelve `Failed` y la bandeja no cambia.
- Mutaciones: quitar la condición `rotated_at` de `send` hace fallar la prueba; el escenario de «25 horas» sigue pasando porque la sesión rota a las 23 h.

### Comandos y resultados

- `bash tools/chat-test.sh WEB05 WEB01 F03 F09 OPS03 OPS07`: **6 de 6**.
- `bash tools/chat-test.sh` (suite completa): **82 de 82** (ADM18 pasó en esta ejecución).
- OPS03 sigue en 40 rutas con la bandera apagada; META y OPS pasan con el `EventStore` ampliado.
- `bash tools/chat-test.sh --php -l` sobre los PHP tocados: sin errores.
- PHPCS: `EventStore`, `WebChannel`, `WEB05.php` limpios; `Module.php` igual que antes (92 hallazgos + el aviso de fin de línea CRLF de HEAD); `MessageDeliveryStore` y `NotifyTeam` solo el aviso de CRLF que ya traían.
- `git diff --check`: sin errores de espacios (solo avisos de conversión de fin de línea de Git).

### Punto 5: pausa del Centro de control, **no cabe en los archivos asignados**

La pausa sigue sin cubrir el canal web. Para hacerlo faltan, fuera de la lista:

- `Infrastructure/Db/OperationsStore.php:75` rechaza canales distintos de `whatsapp`/`instagram` (también hace falta que el canal web tenga estado propio y nazca en el estado deseado).
- `OpsController`/`ControlSummary`/`HealthQueries` y la lista `CHANNELS` de `Module` para mostrar y aplicar el interruptor.
- Después, en mis archivos: permitir `web` en `CommandInput` para `Pause` y cambiar en `Module::deliver` el `'paused' => false` del canal web por `$ops->state(...)`, y en `ingest_web` no consumir si está en pausa. Con esos cambios la prueba sería: pausa → el mensaje se acepta pero no se ingesta ni se despacha.

Hoy: `Pause` con `web` devuelve 400 `invalid_request` (verificado en WEB05) y el control manual del canal web es la bandera `BSC_CHAT_WEB_ENABLED`.

### `BSC_CHAT_WEB_ENABLED` (para `entorno.md`)

Interruptor estricto (`1`/`true` encienden, `0`/`false` o vacío apagan, otro valor se marca como configuración inválida). Apagada por defecto. Con ella apagada, o con el módulo en `off`, o si falta el esquema o alguna pieza de las que sondea `web_ready()`, no se registran rutas, ganchos, widget ni purga. Opcional: el filtro `bsc_chat_web_remote_ip` para la IP validada detrás de proxy.

## Ronda 2

Cambios en `Module.php`, `MessageDeliveryStore.php`, `NotifyTeam.php` y `tests/integration/WEB05.php`. La prueba nueva se escribió primero y falló (`[[2,1,1,1,1,2],[3,1,1,1,1,3]]`: con el canal apagado se ingestó un mensaje).

1. **Media, `handle_job`.** La rama `web_ingest` devuelve `retry` si `! web_on()`: no consume, no escribe, no avisa. La cola reintenta con espera (30 s, 120 s, 600 s) y, tras 4 intentos con el canal apagado, queda en `failed`, visible en la cola; el hecho sigue `pending` y se puede reprocesar. Prueba (`WEB05`, antes de «Canal apagado»): se encola con la bandera encendida, se apaga, se drena y no cambian mensajes, hilos, identidades, eventos procesados ni avisos (push y correo). Al encender (con el reloj adelantado para vencer la espera) se ingesta una sola vez, y repetir el trabajo no duplica. Mutación (quitar la guarda): la prueba falla.
2. **Baja, purga.** En el árbol real la purga ya usa `web_flag()` (línea de `web_unavailable` en `periodic()`), no `web_on()`; se mantiene así a propósito: una purga sin canal conectado es inofensiva y los pasos del barrido contienen sus fallos. No hay cambio.
3. **Baja, motivo visible.** `MessageDeliveryStore::start` audita `session_expired` (en lugar de `authorization_denied`) cuando el canal es web y `grant.granted` es falso. La prueba lo comprueba en `bsc_chat_changes`; con mutación falla. **El motivo no llega a la bandeja**: la tabla de mensajes no tiene columna de motivo y `InboxReader` no lee la auditoría. Para mostrarlo a la asesora hace falta una ficha de UI (columna o lectura de la auditoría).
4. **Deuda: entrega web `uncertain`.** Un `COMMIT` sin confirmación en `WebChannel::send` devuelve `Uncertain`, y nada la concilia: `Reconcile` y `OperationsRecovery` solo conocen Meta y no son de WEB05. Riesgo: la respuesta puede haberse publicado o no, y el mensaje queda en `uncertain` sin cierre. Hace falta una ficha para conciliar contra `web_outbox` por la secuencia.
5. **Nits.** `process_web()` y `web_claim` se unificaron en `process_event()` (misma construcción y `EventStore::claim` para ambos formatos); `Module::frame()` se borró por muerto.
6. **Finales de línea.** `git ls-files --eol` mostraba `i/lf w/crlf attr/text eol=lf` en los tres archivos: el índice y `.gitattributes` son LF y solo la copia de trabajo era CRLF (de ahí `Generic.Files.LineEndings`). Se normalizó la copia de trabajo a LF; ahora `i/lf w/lf`. El diff de Git no cambia los finales de línea de ningún archivo entero (`Module.php`: 434 inserciones y 50 borrados reales).
7. **Requisito antes de producción.** La pausa del Centro de control para el canal web (ver «Ronda 1b», punto 5) **debe existir antes de encender `BSC_CHAT_WEB_ENABLED` en producción**: hoy el único freno del canal es la bandera, y `Pause` con `web` responde 400.

### Verificación

- `bash tools/chat-test.sh WEB05 WEB01 F03 F09 OPS03 OPS07 META05`: 7 de 7.
- Suite completa: 82 de 83. Falla solo `NEG01`, ticket ajeno sin confirmar (`tests/unit/NEG01.php` sin seguimiento), que no toca los archivos de WEB05.
- PHPCS contra `HEAD` (copias de `HEAD` analizadas igual): `Module.php` 36 errores y 56 avisos en ambos (sin el aviso `LineEndings`); `MessageDeliveryStore` 0/1 y `NotifyTeam` 0/2 en ambos; `EventStore` y `WEB05.php` limpios. Sin hallazgos nuevos.
- `--php -l`: sin errores. `git diff --check`: sin errores (solo avisos de conversión de Git en `openapi.yaml`).

## Integración del coordinador

- **Revisión especializada** (seguridad, concurrencia e integración).
  - Ronda 1: BLOQUEADO para el ejecutor. Tres archivos ajenos no admitían `web`. El coordinador amplió los archivos propios: `InboxReader`, `MessageDeliveryStore`, `NotifyTeam`, `WebChannel`, `EventStore` y `openapi.yaml`.
  - Ronda 1b: CORREGIR. Encontró `web_ingest` consumido con el canal apagado, el motivo de cancelación genérico y código duplicado.
  - Ronda 2: APTO.
- **Corrección de la evidencia (ronda 2, punto 1).** Si un `web_ingest` se reintenta con el canal apagado, pasa a `failed` al cuarto intento, unos 12,5 minutos después. Desde `failed` no se reprocesa solo: solo se recupera a mano. Los mensajes que se pierden son los aceptados en los minutos previos al apagado.
- **Requisitos antes de encender `BSC_CHAT_WEB_ENABLED` en producción:**
  - que la pausa del Centro de control detenga el canal web;
  - documentar la bandera en `evidencia/entorno.md`.
- **Deuda:**
  - Reencolar los `web_ingest` en `failed` cuyo hecho siga `pending`.
  - Una entrega web `uncertain` no se concilia, porque `Reconcile` y `OperationsRecovery` son solo para Meta.
  - El motivo `session_expired` queda en la auditoría, pero no aparece en la bandeja.
  - La purga usa `web_flag()`. Es aceptable.

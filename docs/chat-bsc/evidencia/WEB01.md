# Evidencia WEB01 · Adaptador del canal web y sesión firmada

Estado: Ronda 2 entregada tras el veredicto CORREGIR (ver «Ronda 2» al final, que prevalece sobre lo anterior). No se marca como aprobado.
Ejecutor: sonnet-WEB01. Base: `MVP2` con el árbol local en curso; sin comandos Git que cambien estado.

## Resumen

Tercer canal sobre `ChannelAdapter`. Una visitante anónima abre una sesión firmada, envía mensajes por REST y lee las respuestas del equipo con una consulta incremental. El mensaje entra por el mismo registro idempotente de eventos que Meta (`EventStore::record`). Las tres rutas son públicas, se declaran con el descriptor de F09 y quedan **inertes hasta que el coordinador conecte el módulo** (ver «Plan de conexión»).

No se tocó ningún archivo existente. Todos los archivos son nuevos y propios de la ficha. La tienda y el checkout no se tocan.

## Hallazgo sobre la migración 006

La ficha reserva `migrations/006_web.php`, pero 008 a 012 ya existen. Se comprobó en `Schema` y con una prueba real que **no hay problema**:

- `Schema::discover_migrations` solo exige número ≥ 6, nombre válido y número no repetido. No ordena ni compara con lo instalado. `FIRST_DISCOVERED = 6`.
- `Schema::migrate()` recorre **todo** el catálogo en cada ejecución con `CREATE TABLE IF NOT EXISTS` y verifica cada tabla. La versión (`bsc_chat_schema_version = 2`) no depende del número de archivo. Una migración de número menor añadida después se aplica junto a las posteriores.
- `Schema::ready()` pasa a falso con el archivo 006 nuevo hasta que se ejecute `migrate()`. Es el mismo efecto que tuvo cada 008 a 012: **tras desplegar hay que ejecutar la instalación explícita** (activación o la operación de OPS).
- `007` sigue libre y reservado a IA13 (`007_knowledge.php`). No se cambió `Schema`. 013 y 014 no hicieron falta.

Demostrado en `WEB01.php`: una base con una `008_sonda` instalada recibe `006_web.php` después, deja de estar lista y `migrate()` crea las tablas web y conserva la sonda. Además `Schema` sobre el módulo real instala, verifica y reanuda (`migrate()` dos veces) y `rejected()` queda vacío.

## Archivos

Nuevos (7). No hay archivos modificados.

| Archivo | Qué hace |
|---|---|
| `plugins/bsc-chat/migrations/006_web.php` | Tres tablas: `web_sessions` (`sid`, generación, gracia, vida, contador de respuestas, ruta de entrada), `web_outbox` (respuestas cifradas, clave `sid,seq`) y `web_rate` (contadores de ventana fija por huella con clave). Sin IP ni texto en claro. |
| `plugins/bsc-chat/src/Infrastructure/Web/VisitorSession.php` | Emite, verifica, rota y revoca la sesión. Contador de tasa atómico. |
| `plugins/bsc-chat/src/Infrastructure/Web/WebChannel.php` | `ChannelAdapter`: `normalize()`, `send()` (publica en la bandeja de la sesión) y `replies()` (lectura incremental). `plain()` deja texto plano. |
| `plugins/bsc-chat/src/Http/WebChatController.php` | `PublicGuard` y manejador de las tres operaciones. |
| `plugins/bsc-chat/routes/web.php` | Descriptor: `Web_open` `POST /web/sessions` 201, `Web_send` `POST /web/messages` 202, `Web_poll` `POST /web/poll` 200. Todas `access: public`, con `guard` y `handler`. |
| `docs/chat-bsc/contratos/WEB01.yaml` | Contrato OpenAPI 3.1 de las tres rutas, versionado, sin tocar `openapi.yaml`. |
| `plugins/bsc-chat/tests/integration/WEB01.php` | Suite de integración sobre el MySQL desechable. |

## Diseño y decisiones de seguridad

**Sesión.** Cadena `bsc1.<sid>.<generación>.<caducidad>.<firma>`.
- *No adivinable.* `sid` son 128 bits de `random_bytes`; nada deriva de la visitante. La firma es un HMAC-SHA256 con la clave de huellas de `Encryption` (separada de la de cifrado) sobre cuenta, `sid`, generación y caducidad.
- *Otro sitio.* La clave de huellas es del sitio y la cuenta va dentro de lo firmado. Una sesión de otra instalación o de otra cuenta no valida.
- *Tiempo constante.* La firma se compara con `hash_equals` **antes** de leer la base: sin firma válida no hay consulta.
- *Sin detalle.* Forma, firma, caducidad, generación, revocación y sesión inexistente devuelven lo mismo (`null` en el servicio, `forbidden` 403 con un solo código y mensaje en HTTP). La prueba lo comprueba comparando las respuestas.
- *Caducidad y rotación.* Vale 24 h sin uso (`TOKEN_TTL`), vida máxima 7 días (`LIFETIME`) aunque se rote sin parar. Una petición válida pasada 1 h recibe una sesión nueva (`ROTATE_AFTER`). La generación anterior vale 120 s más (`GRACE`) para no romper peticiones en vuelo y después muere aunque su caducidad no haya llegado. La generación 1 no vuelve tras dos rotaciones. La rotación es un compare-and-swap sobre la generación: con dos peticiones simultáneas avanza una sola y ambas quedan con la misma sesión vigente.
- *Atada al hilo.* El `sid` es el sujeto de identidad del canal: la bandeja de salida se lee por `sid` y la clave de idempotencia es `sid:key`. Una sesión no lee ni escribe lo de otra, y una clave no cruza sesiones.
- *Sin URL.* La sesión viaja en el cuerpo JSON. Por eso la lectura es `POST /web/poll` y no un GET: una URL con sesión acaba en registros de acceso y en `Referer`.

**Límite de tasa.** Ventana fija, una sentencia atómica (`INSERT … ON DUPLICATE KEY UPDATE` con `LAST_INSERT_ID(expr)`). Cubetas: global por IP 240/min, aperturas por IP 10/10 min, envío por sesión 12/min, lectura por sesión 60/min (ajustables por constructor). La IP se normaliza (IPv6 por prefijo /64, IPv4 mapeada como IPv4) y solo se guarda como huella con clave. Un contador caído **niega** (`unavailable`), nunca concede. No se usa `X-Forwarded-For`: la IP es `REMOTE_ADDR` o la que inyecte el módulo.

**Tamaño y HTML.** Descriptor: texto de 1 a 1000 caracteres, cuerpo máx. 65 536 bytes (Routes). Guardia: cuerpo máx. 16 384 bytes antes de interpretarlo. Manejador: 4000 bytes y 1000 caracteres. `WebChannel::plain()` rechaza controles (antes de limpiar, porque `strip_tags` descarta NUL en silencio), quita etiquetas en pasadas hasta que no cambia y rechaza lo que aún parezca una (`<<b>script>` no sobrevive). Conserva símbolos legítimos (`2 < 3`). Se aplica al mensaje de la visitante y a la respuesta del equipo. Las respuestas son JSON; el contrato obliga a mostrar con `textContent`.

**Idempotencia.** `EventStore::record('web', cuenta, "sid:key", 'message.text', payload, 'web_ingest')`. Mismo texto y misma clave: mismo evento, un solo trabajo. Otro texto con la misma clave: `event_content_conflict` → 409. El payload es determinista (`v`, `sid`, `key`, `text`), sin hora.

**Registros.** El código nuevo no emite salida ni registros. La prueba (a) captura `error_log` y avisos de PHP con datos sintéticos sensibles durante los caminos adversos, (b) comprueba que ningún error, traza ni respuesta contiene sesión, `sid`, texto, IP o ruta de entrada, (c) vuelca todas las tablas y busca IP y texto en claro (y en hex), (d) busca por regex funciones de salida y registro en los tres archivos de código.

**Apagado.** La guardia comprueba `enabled` primero; apagado, 403 en las tres rutas y **cero escrituras** (ni contadores). Los manejadores lo comprueban otra vez por si alguien los invoca sin la guardia.

**Respuestas del equipo.** `WebChannel::send( cuenta, sid, texto )` reserva la secuencia dentro de una transacción corta que retiene la fila de la sesión, cifra con contexto `web_out:<sid>:<seq>` y confirma. Dos emisores nunca publican fuera de orden, así que el cursor no se salta respuestas. Sesión inexistente, revocada, caducada o cuenta ajena: `Failed`. Fallo del almacén antes de confirmar: `Pending` (reintento). `COMMIT` sin confirmar: `Uncertain` (conciliar). `remote_id` no contiene el `sid`. `send()` abre su propia transacción, por lo que **no debe llamarse dentro de otra** (el contrato de entrega ya exige que el transporte ocurra fuera de la transacción).

## Comandos y resultados

Desde la raíz del tema. Base desechable `bsc-chat-test-mysql` en 127.0.0.1:33406.

```
bash tools/chat-test.sh WEB01            → Pasaron 1 de 1   (repetida 6 veces seguidas tras corregir una aserción de la carrera de rotación, sin fallos ni residuos)
bash tools/chat-test.sh --php -l <cada PHP nuevo>  → No syntax errors detected (6 de 6)
bash tools/chat-test.sh WEB01 F09 F03    → Pasaron 2 de 3. Falla F09 (ver abajo)
bash tools/chat-test.sh                  → Pasaron 72 de 73. Falla solo F09 (ver abajo)
git diff --check (archivos nuevos)       → sin avisos
```

Primero la prueba en rojo: sin implementación falló por falta de `006_web.php`. Después se implementó el cambio mínimo. Se comprobó que la prueba muerde con mutaciones temporales (restauradas y comparadas byte a byte): guardia sin comprobar apagado, manejador sin recomprobar apagado, lectura sin filtro por `sid`, sin `strip_tags`, firma sin verificar, sesión sin verificar en la guardia, contador sin acumular y rotación sin compare-and-swap. Todas hicieron fallar la suite.

### Aserción ajena que cambia legítimamente: F09

`F09.php:189` construye `new Routes( $guard )` **sin resolvedor** sobre el módulo real y exige `rejected() === array()`. Sin resolvedor, `RouteDescriptors` rechaza por diseño toda ruta con `handler` o `guard` («ruta pública sin guardia válida o sin resolvedor»). Con `routes/web.php` presente el resultado es `{"web.php":"ruta pública sin guardia válida o sin resolvedor"}`. Con resolvedor (`discover($root, array(), true)`, que es lo que usa `Module`) `rejected()` queda vacío. No se editó F09. La aserción debe pasar a construir `Routes` con un resolvedor, o a ignorar los archivos con guardia, en la ficha de integración. Toda esta caída ocurre antes de registrar nada, así que no cambia el comportamiento en producción.

OPS03 sigue contando 40 rutas: hoy `Module::resolve()` lanza siempre, así que `web.php` se rechaza en `register()` y no se registra ninguna ruta web.

## Criterios de aceptación

- **Un solo mensaje por clave y respuesta a la sesión correcta.** Casos «reintento idempotente» (1 evento, 1 trabajo; conflicto 409 con otro texto; otra sesión no choca) y «la respuesta llega a la sesión correcta y a ninguna otra» (B no ve lo de A, sesión revocada, cuenta ajena, destinatario inválido). Carrera con dos conexiones: dos envíos simultáneos de la misma clave crean un evento y un trabajo.
- **Sesión manipulada, vencida o de otro sitio: rechazo sin detalle. Límite: 429 y sin trabajo.** Caso «firma alterada…» con 9 variantes por dos rutas, todas 403 con el mismo código y mensaje. Caso «caducidad, rotación y vida máxima». Caso «límites de tasa»: tras superar el límite, eventos y trabajos no cambian. **El 429 no se puede demostrar hoy**: ver dependencia 2. La suite demuestra que la guardia lanza `rate_limited` (leyendo el código del `Errors`) y que la ruta rechaza; el estado HTTP es 503 hasta que `Errors` conozca el código. La prueba acepta 429 o 503 para no romperse cuando se corrija.
- **Camino normal y adverso con datos sintéticos, sin residuos ni dependencia del orden.** Cada caso parte de tablas vacías; la lista se ejecuta directa e invertida. Las tablas con prefijo aleatorio se eliminan en `finally`. Sin red.

## Dependencias y bloqueos para el coordinador

1. **`InboundEvent` no admite `web`** (`src/Application/Data/InboundEvent.php:44`, archivo de META02). `WebChannel::normalize()` valida el evento y delega en `InboundEvent`, así que hoy lanza `invalid_channel`; la prueba acepta ese rechazo o un evento `web`. Mismo patrón de lista cerrada `whatsapp|instagram` en `Identity` (`Domain/Inbox/Identity.php:36`), `InboxReader`, `MessageDeliveryStore`, `ConsentStore`, `ChannelPolicy`, `CommandInput`, `Routes::valid_query`, `TeamPolicy` y varios más. Ajuste mínimo: añadir `web` a esas listas en la ficha que posea cada archivo. **Sin esto el mensaje queda registrado pero ningún proceso lo convierte en hilo de la bandeja.**
2. **`Errors` no tiene `rate_limited` ni 429** (`src/Http/Errors.php`, `MESSAGES`). Ajuste mínimo: `'rate_limited' => array( 429, 'Demasiadas solicitudes. Espera un momento.' )`. La guardia ya lanza `new Errors( 'rate_limited' )`.
3. **Nadie consume `web_ingest`.** `EventStore::batches()` solo toma trabajos `meta_ingest_whatsapp|instagram` y decodifica con `EventCodec` (que usa `InboundEvent`). Hace falta un consumidor que lea el payload `{v, sid, key, text}`, resuelva `Identity('web', cuenta, sid)` y agregue el mensaje al hilo. Hasta entonces los eventos web quedan `pending`, sin efecto.
4. **Quién llama a `WebChannel::send()`.** El despachador de salida debe elegir el adaptador por canal del hilo y pasar `sender = sid`. Hoy `DeliverMessage` solo conoce los adaptadores de Meta.
5. **Resolvedor.** `Module::resolve()` lanza siempre (`handler_not_wired`).

## Plan de conexión en `Module` (ficha de integración)

1. En el arranque, junto a `Encryption`, `UnitOfWork`, `EventStore`, `Clock` y `wpdb` ya construidos:
   ```php
   $sessions = new VisitorSession( $db, $crypto, $clock, 'bsc-web' );
   $channel  = new WebChannel( $db, $crypto, $clock, 'bsc-web' );
   $web      = new WebChatController( $sessions, $channel, $events, $enabled, $remote_ip, 'bsc-web' );
   ```
   `$enabled`: `static fn(): bool => ` módulo en modo activo **y** canal web encendido en `ConfigStore`/`ChannelPolicy` (leído en cada petición, no cacheado). `$remote_ip`: `null` usa `REMOTE_ADDR`; detrás de un proxy, un lector propio que valide la cadena del proxy de confianza.
2. `Module::resolve( string $class )`: devolver `$web` para `WebChatController::class`, y seguir lanzando para el resto.
3. Registrar `$channel` en el despachador de salida para el canal `web`, y un trabajador `web_ingest` (dependencias 3 y 4).
4. Ejecutar la instalación (`Schema::migrate()`) en el sitio antes de encender el canal.
5. Ajustar F09 (aserción de `rejected()`), añadir `web` a las listas de canal (dependencia 1) y `rate_limited` a `Errors` (dependencia 2). OPS03 pasará de 40 a 43 rutas cuando `resolve()` devuelva el controlador; esa aserción debe actualizarse en la misma ficha.
6. WEB02 (widget): guardar la sesión en `sessionStorage`, enviarla en el cuerpo, **sustituirla cuando una respuesta traiga `session`**, generar una clave UUID por mensaje y reutilizarla al reintentar, mostrar el texto con `textContent`, y no cargarse en checkout.

## Riesgos y reversión

- **Sin conectar no hay efecto.** Las rutas se rechazan en `register()` mientras `resolve()` lance; ninguna tabla se usa. Nada del tema ni de WooCommerce cambia.
- **Datos que quedan en la base** (por diseño, no se borra al desactivar): sesiones (`sid`, hora, ruta de entrada), respuestas cifradas y contadores con huella. No hay política de retención todavía: **decisión abierta** (ver abajo). Las filas caducadas no se purgan salvo los contadores de más de un día, que se podan al abrir sesión.
- **Contador de tasa.** Ventana fija: una ráfaga en el borde puede admitir hasta el doble en un instante. Aceptable para este uso; el límite global por IP acota el resto. Una oficina o un NAT compartido comparte la cubeta de IP (de ahí 240/min).
- **IP detrás de proxy.** Sin lector propio, todas las visitantes compartirían la IP del proxy y se limitarían entre sí. Hay que configurarlo en la conexión.
- **Sin protección contra bots.** El límite de aperturas por IP frena abuso simple, no uno distribuido. Si hace falta, un captcha o prueba de trabajo va en otra ficha.
- **Reversión.** Borrar los 6 archivos de código, el descriptor y el contrato. Las tablas `web_*` pueden quedar vacías sin efecto; si se quieren retirar, `DROP TABLE` de las tres (no hay claves foráneas). `Schema` no se modificó. Retirar `006_web.php` hace que `Schema::ready()` vuelva a ser verdadero sin tocar la base.

## Pruebas que no se ejecutaron

- **PHPCS (WPCS) y PHPStan** no están disponibles en este equipo (`vendor/bin` no existe). No se ejecutaron: pendientes para el coordinador (`composer run lint:quality`). Se añadió un `phpcs:ignore` justificado en la lectura de `REMOTE_ADDR`.
- **WordPress real.** La suite usa dobles de `WP_REST_Request`, `WP_Error` y `register_rest_route` y un `wpdb` respaldado por `mysqli`; no se probó con el servidor REST de WordPress ni con el `wpdb` real (en concreto `LAST_INSERT_ID()` tras `wpdb::query` sobre la misma conexión, y `wpdb::query` devolviendo filas afectadas). Probar en el sitio de ensayo al integrar.
- **Reconexión de `wpdb`** en mitad de `send()` o del contador (la transacción corta y `LAST_INSERT_ID` dependen de la conexión). No cubierto.
- **Latencia del checkout** y efecto con 10 conversaciones simultáneas: no medido; no hay widget todavía.
- **Enlaces simbólicos en el descriptor:** no aplica a esta ficha.

## Decisiones para el coordinador

1. **¿Añadir `web` a las listas de canal ahora o dentro de WEB03/integración?** Sin ellas el canal no llega a la bandeja (dependencia 1). Propongo una ficha corta de «canal `web` en el núcleo» antes de WEB02.
2. **Retención.** ¿Cuánto se conservan sesiones y respuestas caducadas (propongo 30 días tras caducar) y quién purga? Hoy no se purgan.
3. **Texto de la visitante: ¿rechazar o limpiar?** Hoy se retiran las etiquetas y se rechaza lo sospechoso. Es la política más conservadora que no estorba a quien escribe «2 < 3». Confirmar con operaciones.
4. **Aviso de privacidad y consentimiento.** La sesión es anónima y solo guarda lo descrito, pero el texto de la visitante es dato personal. El aviso lo muestra WEB02; el texto legal es de H6.
5. **Límites por defecto** (12 mensajes/min por sesión, 240/min por IP, 10 aperturas/10 min). Ajustables por constructor; confirmar tras medir con el piloto.
6. **Tamaño del mensaje:** 1000 caracteres. WhatsApp admite mucho más; para la tienda se eligió corto. Subirlo exige cambiar descriptor, contrato y constantes a la vez.

## Ronda 2 (veredicto CORREGIR)

Cada punto con primero la prueba en rojo (la suite falló por lo que faltaba) y después el cambio mínimo. Lo que contradice a la primera entrega queda sustituido por esto.

1. **Caracteres invisibles y de dirección.** `WebChannel::plain()` rechaza `\p{Cc}` salvo `\n` y `\t`, `\p{Cf}` (bidi U+202E/U+2066, ancho cero U+200B/U+200D/U+2060, BOM U+FEFF) y U+2028/U+2029, con el mismo error de validación (400 en la ruta, `InvalidArgumentException` en `send()`). Se examina antes de recortar, porque `trim()` descarta NUL y tabulación vertical sin avisar. Prueba con 13 casos, en mensaje de la visitante y en respuesta del equipo.
2. **Sin `strip_tags`.** El texto ya no se reescribe: o se rechaza o se conserva igual. Rechaza si aparece `<[a-zA-Z/!?]`. Conserva `te quiero <3 mucho`, `precio <100 mil y envio`, `2 < 3`, saltos de línea, tabulaciones y entidades literales. Rechaza `<script>…`, `<img …>`, el anidado `<<b>script>`, comentarios `<!-- -->`, `<?php`, `<script` sin cerrar, `<b>Hola</b>` y `</p>`. **Consecuencia aceptada:** `si a<b entonces` también se rechaza (letra tras `<`), porque la regla pedida no distingue una etiqueta de ese caso; se muestra como error de validación. La prueba comprueba que el texto guardado es idéntico al enviado.
3. **429.** Edité `src/Http/Errors.php` solo para añadir `'rate_limited' => array( 429, 'Demasiadas solicitudes. Espera un momento.' )`. La prueba exige ahora `429` y el código `bsc_chat_rate_limited`. Ninguna otra suite enumera los errores: suite completa sin fallos nuevos por este cambio.
4. **Retención.**
   - `VisitorSession::purge( int $batch = 500 )` borra las sesiones con `expires_at` + 30 días (`RETENTION`) cumplidos junto con su `web_outbox`, y los contadores de `web_rate` de más de un día. Devuelve `{sessions, replies, counters}`, procesa un lote por pasada (repetir hasta que `sessions` sea 0), es idempotente y no depende de abrir una sesión. Se quitó la poda dentro de `open()`.
   - **Conexión al watchdog (para la integración):** `Watchdog` debe llamar `$sessions->purge()` en su barrido periódico (o una acción de Action Scheduler propia cada hora), repitiendo mientras `sessions` sea igual al lote, y solo con el módulo activo. No se tocó `Watchdog`.
   - `entry_path` ya no existe: fuera de `006_web.php` (no está instalada en ningún sitio) y de `open()`. La ruta `page` se sigue validando como campo requerido (el cuerpo no puede ir vacío) pero no se guarda; si CX01 la necesita, añadirá su propia columna.
   - Prueba de la purga: antes del plazo no borra sesiones; a los 30 días borra una con su bandeja y deja las demás; lote de 1; repetir es seguro; contadores viejos; lote inválido.
5. **Origen.** `WebChatController` recibe `?array $origins` (por defecto se derivan de `home_url()`: el sitio con y sin www, y las mismas con https). Si la cabecera `Origin` existe y no coincide (insensible a mayúsculas, con puerto exacto; `null`, otro esquema, sufijos y rutas se rechazan) responde el mismo 403 genérico, antes de contar nada y sin escribir. Sin `Origin` se acepta. Prueba con los tres casos en las tres rutas y con la lista derivada.
6. **PHPCS.** `tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist` sobre los PHP del ticket: 0 errores y 0 avisos (eran 17 errores y un aviso). `WebChannel.php` pasó a LF; todos los archivos son LF.
7. **Riesgos para el piloto.**
   - **CGNAT y CDN.** El límite de 10 aperturas cada 10 minutos por IP y el global de 240/min usan `REMOTE_ADDR`. Detrás de CGNAT (operadores móviles) muchas visitantes comparten IP y pueden bloquearse entre sí; detrás de un CDN o proxy sin lector propio, **todas** compartirían una IP. Medir en el piloto las 429 por IP, y configurar el lector de IP del proxy de confianza en la integración antes de encender el canal.
   - **`normalize()` débil.** Mientras `InboundEvent` no admita `web`, la prueba acepta tanto un evento web como el rechazo `invalid_channel`, así que no certifica la normalización. Cuando se amplíe `InboundEvent`, la prueba debe exigir el evento y quitar la rama de rechazo.

### Verificación de la ronda 2

```
bash tools/chat-test.sh WEB01 F03 OPS03   → Pasaron 3 de 3
bash tools/chat-test.sh WEB01             → Pasaron 1 de 1 (repetida 4 veces)
tools/php-vendor/bin/phpcs --standard=phpcs.xml.dist <PHP del ticket>  → sin errores
bash tools/chat-test.sh --php -l <cada PHP>                            → sin errores de sintaxis
bash tools/chat-test.sh                   → Pasaron 72 de 73; falla solo OPS07
```

F09 pasa con el ajuste del coordinador. **OPS07 falla y no es de este ticket**: falla igual retirando `routes/web.php` (`OPS07.php:330`, resumen del día local anterior). Pasaba en mi primera ronda; sugiere una dependencia de fecha u hora o un cambio de otro agente en curso. No se tocó.

Archivos modificados en la ronda 2: `src/Http/Errors.php` (una línea, autorizada), además de los archivos nuevos de la ficha. El contrato `WEB01.yaml` se actualizó: 403 también por origen no permitido y texto rechazado en vez de limpiado.

## Ronda 3

Defecto: `WP_REST_Request::get_header()` devuelve `null` cuando la cabecera falta. Con `strict_types`, `strtolower( null )` lanzaba `TypeError` y una petición sin `Origin` terminaba en 503. Mi doble devolvía `''`, por eso la ronda 2 no lo vio.

1. Prueba en rojo: el doble de `WEB01.php` devuelve ahora `?string` con `null` si falta la cabecera, como WordPress. La suite falló en el primer caso («No se abrió la sesión: 503»).
2. Cambio: `WebChatController.php` usa `(string) $request->get_header( 'Origin' )`. El caso «sin cabecera pasa» exige que la petición se acepte (200) y las tres rutas sin `Origin` funcionan en toda la suite.
3. Revisión de otras lecturas de la petición en el ticket: solo hay `get_header( 'Origin' )`, `get_method()`, `get_route()` y `get_body()`. Los tres últimos devuelven siempre `string` en WordPress. No hay `get_param` ni `get_header` en `WebChannel.php` ni `VisitorSession.php`. `Routes` lee `Content-Type` y `X-WP-Nonce` con `(string)`.

Verificación: `bash tools/chat-test.sh WEB01 F09` → 2 de 2; PHPCS sin errores; `--php -l` sin errores de sintaxis.

## Integración del coordinador

**Revisión especializada en tres rondas.**
- Ronda 1, CORREGIR: caracteres invisibles, `strip_tags` que recortaba el texto, 503 en vez de 429, falta de retención y de comprobación de `Origin`, PHPCS.
- Ronda 2, CORREGIR: `get_header()` devuelve `null` sin `Origin`.
- Ronda 3: el coordinador verificó la corrección con la reproducción del revisor (`adv/origin.php`). Sin `Origin`, la petición pasa el control; los nueve orígenes manipulados siguen en 403.

**Ediciones fuera de la ficha.**
- `Errors.php`: `rate_limited` → 429, autorizado.
- `F09.php` (coordinador): requiere `WebChatController` y construye `Routes` con resolvedor.

**Pendiente: ficha de integración del canal `web` en el núcleo.**
- `InboundEvent` y las listas de canal tienen que admitir `web`.
- El trabajo `web_ingest` necesita un consumidor.
- `WebChannel::send()` debe llamarse desde el despachador.
- `Module::resolve()` debe devolver el controlador; OPS03 pasa de 40 a 43 rutas.
- `VisitorSession::purge()` debe colgar del watchdog.

**Riesgo abierto.** Medir en el piloto el límite de 10 aperturas cada 10 minutos por IP, por CGNAT y CDN.

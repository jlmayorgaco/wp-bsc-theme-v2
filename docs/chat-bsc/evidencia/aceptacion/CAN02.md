# CAN02 · Instagram con identidad propia · evidencia de aceptación

Ejecutor: `sonnet-can02`. Incluye la ampliación de reserva (entradas visibles, `HUMAN_AGENT`, respuesta privada, acuses, credenciales y dos cuentas). Base: `8b597eb` (rama MVP2, árbol sin confirmar). Todo es local: transporte HTTP falso inyectado, base MySQL desechable de `tools/chat-test.sh`, sin red externa, sin credenciales reales y sin enviar mensajes. Cuenta, secretos, token e identificadores de la prueba son valores sintéticos.

## Qué cambió

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Meta/Instagram.php` | Adaptador ahora también `ChannelAdapter`. Distingue mensaje, eco, reacción, «visto» (`status.read`), mensaje retirado, adjunto, mención de historia, respuesta a historia, mensaje no soportado y comentario. Adjunto, mención, respuesta a historia y no soportado llevan `needs_review`. Solo se conserva el **tipo** del adjunto (lista cerrada), nunca su URL. Campos de `changes` que no son comentarios se ignoran. Destinatario válido solo si es IGSID numérico distinto de la cuenta. Marca de tiempo futura relanza el error para que Meta repita el lote (antes se descartaba el mensaje en silencio). Nuevos: `send_human_agent` (apagado por defecto, solo `agent`, máx. 7 días) y `send_private_reply`/`private_reply_open` (7 días). |
| `src/Infrastructure/Meta/Transport.php` | `send_tagged` (solo Instagram, solo `HUMAN_AGENT`, `messaging_type=MESSAGE_TAG`) y `send_private_reply` (destino `comment_id`; la respuesta trae el IGSID). Clasificación de errores sin tocar: 5xx/timeout `Uncertain`, 429 `Pending`, 4xx `Failed`. |
| `src/Infrastructure/Meta/EventCodec.php` | Un registro de Instagram con `audio_ref` o `message.audio` no se reconstruye; `attachment_type` solo `[a-z_]{1,32}`. |
| `src/Http/MetaEndpoints.php` | `connect()`: un solo `WebhookController` con WhatsApp, Instagram o ambos (dos controladores registrarían dos veces la misma ruta). `whatsapp()` no cambia. |
| `src/Module.php` (ediciones mínimas) | `override('meta_instagram')`; `instagram_config()`, `instagram_adapter()`; `connect_meta()` usa `MetaEndpoints::connect`; `adapter()` devuelve el adaptador de Instagram con cuenta, claves y cliente completos; `use` de `Instagram`. |
| `src/Infrastructure/Meta/GraphHttp.php` | Sin cambios (ya aceptaba `graph.instagram.com`; se prueba). |
| `src/Http/WebhookController.php` | Sin cambios (su validación de `entry.id` y firma por canal ya cubría Instagram; se prueba). |
| `tests/integration/CAN02.php` | 9 escenarios en la entrega original (hoy son 25; los del eco están en [SIM06.md](SIM06.md)), cada uno en ambos órdenes sobre el arranque real de QA07. |

## Resultado frente a lo esperado

| Criterio | Esperado | Observado |
|---|---|---|
| Callback, suscripción y permiso | Sin cuenta, secreto, verify, token o versión no hay ruta; reto literal; token de un canal no abre el otro | `can02_ruta_reto_y_firma`: cumplido. Firma de WhatsApp/otro secreto/byte de más/JSON reformateado/mayúsculas: 403 y 0 eventos. Lote con una entrada ajena invalida todo. 400 (JSON, objeto ajeno, sin entradas), 413 |
| IGSID acotado a la cuenta | Alias, teléfono o la propia cuenta no son destinatario | `can02_identidad_propia`: 6 destinatarios inválidos y cuenta no configurada → `Failed` con 0 peticiones |
| Dos cuentas, mismo alias | Nunca comparten hilo | Mismo `username` en dos IGSID → 2 identidades y 2 hilos; mismo IGSID con otro nombre → mismo hilo; mismo IGSID en otra cuenta de Instagram, en WhatsApp con la cuenta de Instagram y en WhatsApp con la de WhatsApp → 4 identidades y 4 hilos |
| Eco no responde; reintento no duplica | 0 respuesta, 0 hilo, 0 turno, 0 salida | `can02_idempotencia_y_eco`: eco repetido, eco falso (otro remitente), reacción y «visto» (a una persona sin hilo también) no crean hilo, mensaje, turno ni revisión. Lote repetido 3 veces e invertido: 1 turno |
| Adjunto/historia/mención no compatible | Revisión humana; sin URL | `can02_adjuntos_e_historias`: imagen, audio, tipo desconocido, mención, respuesta a historia y no soportado pasan a revisión sin turno; 0 peticiones HTTP; la URL no está en el hecho codificado ni en el almacén |
| Comentario | Lo atiende una persona; el propio y los campos ajenos no hacen nada | Comentario de otra persona: hilo en revisión, 0 turnos, 0 salidas. Comentario propio, `mentions` y `media`: 0 hilos |
| Respuesta privada elegible | Un comentario ajeno, ≤ 7 días | `can02_etiqueta_y_privada`: 604799 s sí, 604800 s no, futuro no, propio no; el cuerpo usa `comment_id` |
| Ventana de 24 h | Cierra a las 24 h exactas, 422 `window_closed`, la nota se conserva, un mensaje nuevo reabre | `can02_ventana_y_pausa`: 86399 s abierta y sale; 86400 s `closed/none`, 422, 0 mensajes nuevos, nota guardada; reabre al escribir la persona |
| `HUMAN_AGENT` | Solo respuesta humana y si la política lo permite | Apagado por defecto (0 s). Solo `agent`; bot/sistema/campaña/vacío fallan; 7 días exactos fallan; más de 7 días no se admite en el constructor; 5xx incierto |
| Salida | Una vez, al host de Instagram, IGSID del hilo, token solo en cabecera | `can02_salida_y_errores`: 1 petición; `{recipient:{id}, message:{text}}`; reejecutar el trabajo no reenvía |
| Errores | 5xx/timeout/ilegible `Uncertain` sin reintento; 429 reintenta (30 s); 4xx `Failed` visible | Cumplido. Una respuesta de Graph que nombra a otro IGSID no se da por enviada |
| Interrupción | Lote guardado y no procesado se completa una vez; reloj adelantado no pierde el mensaje | `can02_interrupcion`: 2 trabajos pendientes → 1 hilo, 2 mensajes, 2 hechos; reenvíos no duplican. Marca futura: 400, 0 eventos guardados (Meta repite) |
| Cliente de producción | Solo `graph.instagram.com/vNN.N/<id>/messages` | `can02_cliente_graph`: 6 URL ajenas rechazadas; redirecciones 0, TLS; fallo de red lanza (queda incierto) |
| Secretos y datos personales | No aparecen en la evidencia | Esta evidencia no cita tokens ni identificadores reales |

## Comandos y resultados

- `bash tools/chat-test.sh META04` antes del cambio: pasó. Después: pasó.
- Estado inicial de CAN02: la ficha no tenía prueba. Reproducido por lectura del código: «visto» y menciones se clasificaban `unsupported` y provocaban revisión humana; respuesta a historia, adjunto y no soportado se descartaban sin dejar rastro; una marca de tiempo futura perdía el mensaje en silencio; no existía salida de Instagram en `Module::adapter()` ni ruta propia en `MetaEndpoints`.
- `bash tools/chat-test.sh CAN02 CAN01 META04 QA07 SEC03 F02 F03 IA16` → `Pasaron 8 de 8`.
- Mutación comprobada: con `REVIEW_KINDS` vaciado, CAN02 falla en «clasificación: imagen».
- `php -n -l` de los 6 PHP tocados: sin errores. `node tools/check-chat-contracts.cjs --strict`: sin divergencias (no cambió ninguna ruta REST). `node docs/chat-bsc/plan/tablero.cjs check`: validación correcta. `git diff --check` sobre `src` y `tests`: limpio.

## Ampliación (segunda vuelta)

| Punto | Cambio | Prueba |
|---|---|---|
| Entradas visibles | `ProcessEvent` añade al hilo, solo en Instagram y una vez por hecho, una entrada del cliente: «Respuesta a una historia. «texto»», «Comentario público. «texto»», o tipo (Imagen, Video, Mención en historia…) con la nota «Ábrelo en Instagram: el medio no se descarga aquí». Sin URL. `Thread.jsx` ya pinta `unsupported` («Contenido no compatible»), no se tocó | `can02_entradas_visibles` |
| `HUMAN_AGENT` | Puerto `HumanAgentChannelAdapter`; `ChannelPolicy` permite `human_agent` solo en Instagram, servicio, autor humano (`grant.human`), opción encendida (`human_agent_seconds`, apagada por defecto; en producción `BSC_CHAT_INSTAGRAM_HUMAN_AGENT_DAYS` de 1 a 7), pasadas 24 h y antes de 7 días. `WindowStatus` lo muestra como abierto; `DeliverMessage` envía con la etiqueta | `can02_agente_humano_30h`: asesora a 23 h (sin etiqueta), a 30 h con opción apagada (422) y encendida (sale con `MESSAGE_TAG/HUMAN_AGENT`), a 7 días (422); política: bot, pedido, campaña, plantilla, WhatsApp y 0 s se bloquean |
| Respuesta privada | `ChannelPolicy` permite `private_reply` a un comentario de menos de 7 días sin contestar; `Module::comment_open` lo cierra tras la primera respuesta aceptada; sale con `recipient.comment_id` | `can02_respuesta_privada`: ofrecida, enviada una vez, segunda 422, después de un DM sale como DM, a 8 días 422 |
| «Visto» | `Receipts` acepta Instagram: aplica `read` por mid, aparca el que llega antes y no retrocede | `can02_acuses_y_eco` |
| Eco | `message.echo` de Instagram llega a `Receipts`: por mid confirma un envío conocido; si no, confirma el **único** envío incierto del mismo destinatario con el mismo texto (cifrado, comparado en `Module`) y le guarda el mid. Eco de la aplicación nativa o ambiguo: no concilia ni se aparca; desde el lote 18 detiene el hilo para revisión ([SIM06.md](SIM06.md)). WhatsApp no cambia | `can02_acuses_y_eco`, `can02_eco_*`, META05 |
| Credenciales | `Secrets`: `meta_ig_token`, `meta_ig_app`, `meta_ig_verify` (`BSC_CHAT_META_IG_*`). Instagram exige las tres propias juntas; nunca usa las de WhatsApp como respaldo | `can02_credenciales` (solo el mapa de `Secrets`; el respaldo está en `Module::instagram_config`, en modo supervisado, que no se ejecuta en pruebas) |
| Dos cuentas | Dos cuentas de Instagram con secretos y tokens propios, webhooks intercalados con el mismo IGSID y el mismo mid | `can02_dos_cuentas` (controlador, adaptador e identidades) |

Archivos añadidos o tocados en esta vuelta: `Application/Inbox/ProcessEvent.php`, `DeliverMessage.php`, `WindowStatus.php`, `Infrastructure/Meta/ChannelPolicy.php`, `Receipts.php`, `Infrastructure/Security/Secrets.php`, `Ports/HumanAgentChannelAdapter.php` (nuevo) y `tests/unit/META04.php` (una línea `require_once` del puerto nuevo). `Module.php`: grant `human`, política `human_agent_seconds`, `window_events`/`thread_windows` con comentarios, eco hacia `Receipts`, credenciales.

Pruebas: `bash tools/chat-test.sh CAN02 CAN01 META01 META02 META03 META04 META05 META06 META07 QA07 SEC03 F01 F02 F03 IA16 MSG02 ADM20` → `Pasaron 17 de 17`. `check-chat-contracts --strict` sin divergencias. No se tocó `Thread.jsx`: no hay e2e que ejecutar.

Segunda vuelta: `bash tools/chat-test.sh CAN02 CAN01 META04 QA07 SEC03 F03 ADM20 SEC02` pasa. El e2e es `tests/e2e/smoke/bsc-chat-sec02.spec.js` (9 de 9, `--project=desktop --workers=1 --retries=0`); necesita la variable `BSC_PHP` con la ruta del `php.exe` y `NODE_PATH` hacia `node_modules` del tema. OPS13 no existe.

## Límites sin verificar

1. **Una sola cuenta de Instagram en `Module`** (`BSC_CHAT_INSTAGRAM_ACCOUNT`). Dos cuentas se probaron en webhook, adaptador, salida e identidades, no a través de `Module::receive`, que rechaza cuentas no configuradas.
2. **Ventana**: solo un `message.text` entrante abre las 24 h (conservador). Una respuesta a historia o un adjunto no la abren aunque Meta los cuente.
3. **Respuesta privada**: «ya contestado» se deduce de que una persona haya escrito en el hilo después del comentario con un envío aceptado o incierto. La interfaz muestra la ventana abierta, pero no distingue visualmente «respuesta privada» de un mensaje normal.
4. **Eco**: sin el texto exacto (o con dos envíos inciertos iguales) no concilia; el envío queda «Por confirmar». Corregido en el lote 18: una respuesta desde la aplicación nativa detiene el hilo, sin asignarlo. Límites en [SIM06.md](SIM06.md).
5. **Credenciales**: resuelto. Instagram exige sus tres claves propias juntas (`InstagramCredentials::decide`, función pura, sin respaldo clave a clave con WhatsApp). `ProviderKeys`, `ChannelChecklist`, `ProjectViews` y la pantalla de claves (`Providers.jsx`) las muestran y validan; probado en `can02_todo_o_nada` y `can02_lista_de_claves`, y en el e2e de `sec02`. No queda límite.
6. Todo es doble: ningún comportamiento real de Meta (formato exacto de `entry`, `read`, `is_echo`, `reply_to`, límites de 1000 bytes, códigos de error, aceptación de la etiqueta) está confirmado.

## Pendiente para FIN02 (ensayo externo; no autorizado por esta ficha)

| Punto | Responsable |
|---|---|
| Confirmar modalidad (Instagram Login), cuenta profesional, titular y nivel de acceso de la app | BSC (titular) con Meta |
| Permisos `instagram_business_basic`, `instagram_business_manage_messages` y, para comentarios, `instagram_business_manage_comments`, con revisión de la app | BSC |
| Cargar `BSC_CHAT_META_IG_TOKEN`, `BSC_CHAT_META_IG_APP_SECRET` y `BSC_CHAT_META_IG_VERIFY_TOKEN` (si faltan se usan los de WhatsApp: solo válido si ambos canales comparten app y token, lo que Instagram Login normalmente no permite) | BSC (valores) |
| Crear en Meta las tres claves reales de Instagram y cargarlas en el servidor (las pruebas usan valores de ensayo) | Operación, en FIN02 |
| Definir `BSC_CHAT_INSTAGRAM_ACCOUNT` (ID numérico), `BSC_CHAT_META_GRAPH_VERSION` y `BSC_CHAT_META_ENABLED`; HTTPS público y suscripción de `messages`, `messaging_postbacks`, `messaging_reactions`, `messaging_seen`, `messaging_referrals` y `comments` | BSC / titular técnico |
| Decidir si se solicita la ampliación `HUMAN_AGENT` y por cuántos días (`BSC_CHAT_INSTAGRAM_HUMAN_AGENT_DAYS`, 1 a 7); apagada por defecto. Verificar con Meta la elegibilidad y que la respuesta no sea promocional | BSC (decisión) |
| Distinguir en la interfaz la respuesta privada y la de agente humano (texto de ayuda, aviso de «una sola vez») | UX / CAN06 |
| Proponer tomar el hilo desde la interfaz tras una respuesta desde la aplicación nativa (la detección y la detención ya están, lote 18) | IA31 / ficha de canales posterior |
| Prueba con cuenta de prueba autorizada: reto, firma, mensaje, eco, reacción, visto, adjunto, mención, comentario, respuesta privada, etiqueta y ventana reales | QA02 con autorización expresa del titular |
| Revisión de privacidad de los datos de Instagram (Ley 1581) | BSC |

## Reversión

Las ediciones son aditivas. Para volver a la implementación anterior: restaurar `Instagram.php`, `Transport.php`, `EventCodec.php` y `MetaEndpoints.php` desde `HEAD`, y quitar de `Module.php` `instagram_config()`, `instagram_adapter()`, el `use`, la rama de Instagram en `adapter()` y los nombres `meta_instagram` en `override()`; `connect_meta()` vuelve a llamar a `MetaEndpoints::whatsapp`. Sin `override('meta_instagram')` ni claves de Instagram en supervisado, el comportamiento ya es el anterior (la ruta de Instagram responde 403 y la salida de Instagram sigue por el transporte simulado en simulación). Las claves de deduplicación y los datos ya guardados no se tocan: el formato de los hechos es el mismo, solo se añaden los tipos `message.attachment`, `story.mention`, `message.deleted` y `status.read`.

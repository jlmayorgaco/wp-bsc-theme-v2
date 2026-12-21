# CAN01 · Conectar WhatsApp mediante transporte inyectado — evidencia de aceptación

Base `c73a90c` (MVP2), ejecutor sonnet-can01. Datos sintéticos (cuenta, secreto de la app, token de verificación y token de acceso son valores de ensayo), base MySQL desechable, **sin red externa**: ninguna prueba llama a `graph.facebook.com`. El «HTTP» es un doble que anota cada petición, y `wp_remote_post` de QA07 lanza ante cualquier salida a la red.

## Estado inicial (antes del cambio)
Comprobado leyendo el código y con la matriz de QA07 (`no_conectadas`: «ninguna ruta pública al arrancar»):
- `WebhookController` existía y estaba probado aislado (META01), pero **nadie lo construía**: el módulo no registraba la ruta de WhatsApp, ni siquiera con claves.
- `Module::adapter()` solo devolvía el transporte simulado o el doble de pruebas; no existía ningún cliente HTTP de producción ni resolución de la cuenta por entorno.
- Los acuses `status.*` quedaban en el registro de eventos y no actualizaban el mensaje (`static function ( ChannelEvent $item ): void {}`).
- `Transport` trataba un 5xx como «incierto» (sin reintento) y solo un 429 como «pendiente».
- No existía envío de plantillas.

## Qué cambia
| Pieza | Cambio |
|---|---|
| `Infrastructure/Meta/GraphHttp.php` (nuevo) | Cliente de producción. Solo acepta `https://graph.(facebook\|instagram).com/vNN.N/<id>/messages`, token **solo** en la cabecera `Authorization`, sin redirecciones, TLS, 10 s, respuesta ≤ 64 KiB. Un fallo de red, respuesta rota o enorme lanza → el transporte lo deja «incierto». `wp_remote_post` es inyectable, así que se prueba sin red. |
| `Infrastructure/Meta/Transport.php` | 429 y los códigos de tasa de Graph (`4`, `80007`, `130429`, `131056`, dentro de un 4xx) → `Pending` (la cola reintenta). Cualquier otro 4xx → `Failed`. **Cualquier 5xx**, excepción/timeout, 408 o cuerpo ilegible → `Uncertain` (no se repite a ciegas). `with_reference()` añade `biz_opaque_callback_data` = ID del trabajo. Nuevo `send_template()`. `send()` comparte la ruta `post()`. |
| `Ports/ReferencedChannelAdapter.php` (nuevo), `Application/Inbox/DeliverMessage.php` | `DeliverMessage` pasa el ID del trabajo al adaptador que lo admite (`TemplateSender`), sin cambiar nada más. |
| `Infrastructure/Meta/TemplateSender.php` (nuevo) | Adaptador de plantillas (`TemplateChannelAdapter`) con **lista cerrada** nombre→idioma: una plantilla fuera de la lista no genera petición. Segunda barrera tras `ChannelPolicy`. |
| `Infrastructure/Meta/Receipts.php` (nuevo) | Aplica `sent/delivered/read/failed` al mensaje con ese ID de proveedor, sin retroceder (`Delivery::apply_receipt`), idempotente. Concilia por `biz_opaque_callback_data` un envío incierto sin ID de proveedor (le pone el ID y el estado del acuse). Un acuse sin mensaje se aparca (fila de `options` `bsc_chat_pending_receipts`, ≤ 200 entradas, 24 h) leída y escrita **bajo un bloqueo** de la unidad de trabajo, y se aplica al guardarse el ID. |
| `Http/MetaEndpoints.php` (nuevo) | Construye y registra el `WebhookController` de WhatsApp solo con cuenta, WABA, secreto de la app y token de verificación completos. |
| `Http/WebhookController.php` | Un `change` cuyo `field` no es `messages` (plantillas, calidad…) se acusa sin guardar (antes: 403, con riesgo de que Meta repitiera sin fin y desactivara la suscripción). |
| `Module.php` (ediciones pequeñas) | `use` de las piezas; `override()` admite `meta` y `http` (solo simulación); `rest()` llama a `connect_meta()`; métodos nuevos `meta_config()`, `meta_transport()`, `connect_meta()`, `receipts()`, `drain_receipts()`; `adapter()` devuelve `TemplateSender` si hay configuración completa; el callback de acuses llama a `receipts()->record()`; `handle_job()` aplica los acuses aparcados tras ingerir y tras enviar y, en el último intento, `fail_exhausted()` deja el mensaje `failed`. |

`Signature.php` y `WhatsApp.php` no cambian: la firma ya usa `hash_equals` sobre `hash_hmac('sha256', bytes originales)` y el adaptador ya separaba mensajes y estados. `Routes.php` no cambia (las rutas siguen declaradas por `WebhookController`, con el mismo patrón que lee `check-chat-contracts`).

### Configuración que resuelve el módulo (supervisado)
Todo con bandera apagada por defecto. Las tres claves viven en `Secrets` (`BSC_CHAT_META_TOKEN`, `BSC_CHAT_META_APP_SECRET`, `BSC_CHAT_META_VERIFY_TOKEN`); lo no secreto se lee con `Configuration` (`BSC_CHAT_WHATSAPP_ACCOUNT` = ID del número, `BSC_CHAT_WHATSAPP_WABA`, `BSC_CHAT_META_GRAPH_VERSION`, sin valor por omisión: la versión se fija a propósito). Falta **cualquiera** de ellas, o la bandera `BSC_CHAT_META_ENABLED`, y no hay ruta ni transporte.

## Resultados (esperado → observado)
Suite: `plugins/bsc-chat/tests/integration/CAN01.php` (10 escenarios, en ambos órdenes, sobre el arranque real de QA07: módulo, rutas, base y roles).

| Criterio | Observado |
|---|---|
| Arranque registra la ruta pública de WhatsApp con GET y POST | `can01_ruta_y_reto`: con las cinco piezas, existen `GET/POST /webhooks/whatsapp` con `permission_callback` público; sin cualquiera de ellas no hay ninguna ruta `/webhooks`. En modo supervisado, `can01_supervisado` lo comprueba desde las variables de entorno. Instagram (del contrato) existe pero responde 403 sin cuenta |
| Reto | 200 y el valor literal sin comillas ni envoltorio (`challenge_text`); token ajeno, modo inválido, sin reto, reto con marcado o sin token → 403 y el rechazo no repite el token. El token de acceso no sirve como token de verificación |
| Firma sobre bytes originales, tiempo constante | `can01_firma_y_ajenos`: sin cabecera, secreto ajeno, sin prefijo, hexadecimal en mayúsculas, **un byte de más** y **el mismo JSON reformateado** → 403 y 0 eventos; con la firma sobre los mismos bytes → 200 y guardado. El token de acceso tampoco sirve como secreto. `Signature` usa `hash_equals`; secreto vacío nunca valida |
| Número ajeno | número ajeno, cuenta empresarial ajena y lote mixto (un cambio válido y uno ajeno) → 403 y **0 eventos** guardados. Tras cambiar `BSC_CHAT_WHATSAPP_ACCOUNT`, el número anterior es rechazado |
| Cuerpo inválido | JSON roto 400; objeto de otra plataforma 400; > 1 MiB 413; campo distinto de `messages` → 200 sin guardar nada |
| Fallo de almacenamiento | `can01_almacenamiento_caido`: 503 `unavailable` sin detalle, para que Meta repita el lote |
| Lote repetido | `can01_idempotencia_y_salida`: el mismo lote 3 veces y un lote invertido con un mensaje repetido y uno nuevo → un hilo, un turno (`assistant.turn`), solo el mensaje nuevo se añade; repetir otra vez no cambia ningún contador |
| La salida va al transporte HTTP inyectado | La respuesta de la asesora produce **una** petición: `https://graph.facebook.com/v22.0/<ID del número>/messages`, `messaging_product/recipient_type/to/type=text`; el token llega solo como argumento de cabecera (no está en la URL ni en el cuerpo). El mensaje queda `accepted` con `provider_key` guardada; el trabajo `done` en 1 intento; reejecutar el trabajo no reenvía |
| Acuses fuera de orden | `can01_acuses`: `read`→`delivered`→`sent` termina en `read`; `delivered`→`sent` termina en `delivered`; un `failed` tardío no deshace un `read`; el mismo acuse repetido no se guarda dos veces; un estado desconocido no cambia nada; los acuses nunca disparan una salida |
| Acuse antes del ID de proveedor | `read` de `wamid.OUT.temprano` queda aparcado (1 entrada); el envío que después recibe ese ID lo aplica (`read`) y la lista queda vacía |
| 429: espera creciente y fallo visible | `can01_errores_del_proveedor`: 429 → código 131056 → éxito: esperas 30 s y 120 s, un único mensaje entregado. 429 persistente → esperas 30, 120 y 600 s, 4 peticiones, trabajo `failed` y **mensaje `failed`** (no `pending`), sin más al reejecutar. La asesora lo repite con un envío nuevo (el mecanismo existente: no hay ruta de reintento en el servidor) y sale una vez, conservando el fallido |
| 5xx no se repite | 500 sin cuerpo, 502, 503, 504 y un 500 con código de tasa → `uncertain`, 1 petición, no se repite solo ni al relanzar el trabajo. El envío lleva `biz_opaque_callback_data` = ID del trabajo |
| Conciliación del incierto | `can01_conciliacion_incierta`: el acuse con esa referencia le pone ID y estado (`delivered`), y el siguiente acuse por ID ya aplica (`read`); una referencia desconocida o de un mensaje ya identificado no secuestra nada y se aparca; conciliar no envía |
| Acuses aparcados concurrentes | `can01_acuses_concurrentes`: dos acuses aparcados se conservan; con otra conexión reteniendo el bloqueo el tercero falla recuperable (`resource_lock_timeout`) sin tocar lo guardado; liberado, se guarda; uno viejo no pisa uno avanzado. Quitar el bloqueo hace fallar la prueba |
| 4xx de política: sin reintento | 400/131047 (ventana), 400/132015 (plantilla), 401/190 (token), 403/200 (permiso) y 400/131026 (destinatario): 1 petición, `failed`, nada vuelve a la cola. Un 400 con código de tasa (130429) sí se reintenta |
| Timeout incierto corta la salida | excepción, cuerpo ilegible y 408 → `uncertain`, 1 petición, no se repite solo ni al relanzar el trabajo |
| Pausa, sin clave, cuenta desconocida | `can01_cortes_y_politicas`: en pausa (así arranca el canal) → `cancelled` y 0 peticiones; sin token → sin configuración ni transporte; sin cliente HTTP → sin transporte; cuenta desconocida → `Failed` sin petición. `can01_supervisado`: sin token no hay ruta ni transporte (`adapter()` devuelve `null`) |
| Solo plantillas aprobadas fuera de la ventana | `ChannelPolicy` con la ventana cumplida: texto libre `window_closed`; plantilla no aprobada `template_not_approved`; plantilla de otra finalidad, sin permiso de contacto → bloqueadas; aprobada → permitida. `TemplateSender`: fuera de su lista no hay petición; aprobada envía `type=template`, nombre e idioma. (El texto libre fuera de ventana ya lo rechaza el servidor: SEC03) |
| Adaptador real apagado | `can01_supervisado`: con **todo** configurado el módulo construye el transporte real, pero (1) el canal arranca en pausa, (2) la reanudación se rechaza con 409 porque el estado observado sigue «sin conectar» (la sonda remota no existe), (3) el cliente real, bajo la prohibición de red de las pruebas, deja el envío `uncertain` |
| Desde estado limpio y tras interrupción | `can01_interrupcion`: lote guardado y no procesado (0 hilos, 2 trabajos pendientes); Meta lo reenvía (sigue 2); la recuperación lo procesa una vez (1 hilo, 2 mensajes) y otro reenvío no duplica nada. Cada escenario arranca de tablas vacías y corre en ambos órdenes |
| Cliente de producción | `can01_cliente_graph`: rechaza `http://`, dominios con sufijo, URL anidada, query, `..` y rutas que no son `/messages`; rechaza token vacío, con espacio o salto; sin redirecciones, TLS, 10 s; `WP_Error`, respuesta enorme o sin código lanzan; un 503 con cuerpo ilegible conserva su estado |

## Comandos y resultados
- `bash tools/chat-test.sh CAN01` → pasa (12 escenarios en ambos órdenes + matriz QA07: 119 filas, 93 rutas).
- `bash tools/chat-test.sh META01 META02 META03 META04 META05 META06 META07 QA07 SEC03 OPS04 F02 F03` → pasan (13 de 13 con CAN01; CNX07 no tiene suite).
- `node tools/check-chat-contracts.cjs --strict` → «Sin divergencias» (exit 0).
- `node docs/chat-bsc/plan/tablero.cjs check` → validación correcta. `git diff --check` → sin avisos. `php -l` de cada PHP tocado → sin errores.
- No se ejecutó la suite completa ni e2e (no se tocó la app React).

## Límites sin verificar
- **Ninguna petición real.** Formato del cuerpo y códigos de error se basan en la documentación de la Cloud API y en el comportamiento del doble, no en respuestas reales de Meta. Los códigos de tasa (`4`, `80007`, `130429`, `131056`) deben confirmarse en FIN02.
- **Sin idempotencia en la Cloud API:** un 5xx o timeout queda `uncertain` y solo se concilia si llega un acuse con la referencia; si Meta no lo envía, el mensaje queda «por confirmar» y la asesora decide.
- Un `failed` por intentos agotados solo se aplica en el último intento de la cola; si la reserva caduca antes (`recover()`), el mensaje puede seguir `pending`.
- El estado `failed` de un acuse no retrocede un mensaje ya aceptado (regla del dominio `Delivery::apply_receipt`): un fallo asíncrono posterior a «enviado» no se refleja en el mensaje. Queda como evento guardado.
- Las plantillas aprobadas no llegan a `window_policies()` (siguen vacías) ni existe aún el envío de plantillas desde el chat: `TemplateSender` y la política están probados por separado, no de punta a punta (CNX08).
- `probe()` sigue sin consultar a Meta: el canal no puede reanudarse (409) hasta que FIN02 aporte la comprobación remota. Es deliberado.
- Instagram no se conecta aquí; su ruta responde 403.
- Los acuses solo se aplican a mensajes de WhatsApp.

## Lo que falta para FIN02 (separado por responsable)
Nada de esto se pidió ni se hizo; sin esto no hay envío real.

| Qué falta | Responsable | Notas |
|---|---|---|
| Aplicación de Meta, cuenta de WhatsApp Business (WABA) y número registrado y verificado; acceso técnico del equipo | Titular de BSC | Confirmar si el número está en uso (migración o coexistencia) antes de tocarlo |
| Token de acceso permanente (usuario del sistema), secreto de la app y token de verificación, con rotación | Titular de BSC y administración técnica | Entran por `BSC_CHAT_META_TOKEN`, `BSC_CHAT_META_APP_SECRET`, `BSC_CHAT_META_VERIFY_TOKEN`; nunca por chat, captura ni traza |
| `BSC_CHAT_WHATSAPP_ACCOUNT` (ID del número), `BSC_CHAT_WHATSAPP_WABA`, `BSC_CHAT_META_GRAPH_VERSION` (versión fijada y fecha de revisión) y `BSC_CHAT_META_ENABLED=1` | Administración técnica | Con la bandera apagada no hay ruta ni transporte |
| URL pública HTTPS del callback, suscripción del campo `messages` (`POST /{WABA_ID}/subscribed_apps`) y verificación del webhook con Meta | Administración técnica con el titular | La comprobación GET local no demuestra que llegue un mensaje real; hay que verificarlo en staging autorizado |
| Plantillas aprobadas por Meta (nombre, idioma, categoría) cargadas en el registro y en `window_policies()` | Titular (contenido) y revisión de Meta | Depende de CNX08; sin ellas, fuera de ventana no sale nada |
| Plantilla `workshop_seat_available` (aviso de cupo de la lista de espera de talleres, CNX03): categoría **UTILITY**, idioma `es_CO`, 2 variables: {{1}} nombre del taller, {{2}} horario. Cuerpo propuesto en `SeatTemplate::BODY`; solo se usa si figura en las plantillas aprobadas de la configuración (`window_policies()` → `service`) | Titular (contenido) y revisión de Meta | Sin ella, un aviso de cupo fuera de las 24 h no sale y queda `template_not_approved`; dentro de la ventana sale como texto de servicio |
| Comprobación remota de conexión y permisos que permita reanudar el canal (hoy 409) | Equipo de desarrollo (FIN02/OPS13) | Sin ella el canal real no se puede activar |
| Destinatario de ensayo autorizado y ventana de prueba | Titular | Sin mensajes a clientes reales |
| Revisión de privacidad de BSC y consentimiento por finalidad | Titular de BSC | Antes de abrir el canal |
| Conciliación de fallos de entrega (acuses de envíos inciertos o fallidos, cola «por confirmar») | Equipo de desarrollo con la asesora responsable | Define qué se hace con lo que Meta no confirma |
| Verificación del negocio y revisión de la app en Meta (permisos `whatsapp_business_messaging` y `_management`, acceso avanzado) | Titular de BSC | Sin ella el número queda limitado |
| Política de retención de eventos, acuses aparcados y trabajos de envío | Titular de BSC con asesoría legal | Hoy `bsc_chat_pending_receipts` caduca a las 24 h; el resto sigue la retención del módulo |
| Acuses `failed` asíncronos posteriores a «aceptado» (hoy se guardan como evento y no cambian el mensaje) | Equipo de desarrollo | Requiere decidir si el dominio puede pasar de aceptado a fallido |

## Reversión
No hay datos ni esquema nuevos. Apagar `BSC_CHAT_META_ENABLED` retira la ruta y el transporte sin tocar nada guardado. Para volver a la implementación anterior: revertir `Transport.php` y `WebhookController.php`, eliminar `GraphHttp.php`, `TemplateSender.php`, `Receipts.php`, `MetaEndpoints.php` y `CAN01.php`, y quitar de `Module.php` los `use` de Meta, `meta` y `http` de `override()`, la llamada `connect_meta()` en `rest()`, los métodos `meta_config`, `meta_transport`, `connect_meta`, `receipts` y `drain_receipts`, el bloque de WhatsApp de `adapter()` y los dos `drain_receipts()` de `handle_job()`; el callback de acuses vuelve a ser vacío. Se conservan las claves de deduplicación de eventos y los mensajes ya confirmados. La opción `bsc_chat_pending_receipts` se puede borrar sin efecto.

# Contratos HTTP de BSC Chat

> Referencia de diseño. El registro efectivo se contrasta con [Routes.php](../../plugins/bsc-chat/src/Http/Routes.php), [descriptores](../../plugins/bsc-chat/routes/) y [Module.php](../../plugins/bsc-chat/src/Module.php). Consultar [CONTR01](plan/tickets/CONTR01.md) y [la guía de canales](plan/CANALES.md) antes de configurar un callback. La lista inicial no certifica una conexión activa.

**Versión propuesta 0.1.0.** [OpenAPI 3.1](openapi.yaml) describe 40 operaciones, 34 rutas y 44 esquemas: las 35 del panel de la tabla siguiente y los 4 retos y entregas de Meta. Las ampliaciones por ficha viven en `contratos/` y se inventarían al final, en [Contratos activos](#contratos-activos). El servidor relativo es `/wp-json/bsc-chat/v1`. [Arquitectura y flujos](ARQUITECTURA.md).

[Ver la separación entre Domain y Application](CAPAS.md). La última columna identifica el método propuesto que recibe el caso ya validado. Los dos retos GET de Meta se resuelven en el adaptador HTTP.

## Bandeja y gestión

Cada fila mapea directamente a un `operationId` del contrato. Por ejemplo, `Inbox_take` se implementaría en `Http/InboxController::take`. La capacidad de cada fila lleva el prefijo `bsc_chat_`. Usar [rutas REST de WordPress con permission_callback](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/) y [autenticación por cookie y nonce](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/).

| Método y ruta | Operación | Capacidad | Entrada JSON | Respuesta | Método en `Application/` |
|---|---|---|---|---|---|
| `GET /threads` | `Inbox_list` | `read` | — | 200 ThreadPage | `Inbox/InboxQueries::list` |
| `GET /changes` | `Inbox_changes` | `read` | — | 200 ChangePage | `Inbox/InboxQueries::changes` |
| `GET /agents` | `Inbox_agents` | `assign` | — | 200 AgentPage | `Inbox/InboxQueries::agents` |
| `GET /threads/{thread_id}` | `Inbox_get` | `read` | — | 200 Thread | `Inbox/InboxQueries::get` |
| `GET /threads/{thread_id}/messages` | `Inbox_history` | `read` | — | 200 MessagePage | `Inbox/InboxQueries::history` |
| `POST /threads/{thread_id}/read` | `Inbox_seen` | `read` | Seen | 200 Thread | `Inbox/MarkRead::handle` |
| `POST /threads/{thread_id}/take` | `Inbox_take` | `reply` | Version | 200 Thread | `Inbox/Transfer::take` |
| `POST /threads/{thread_id}/handoff` | `Inbox_handoff` | `reply` | Transfer | 200 Thread | `Inbox/Transfer::request` |
| `POST /threads/{thread_id}/assign` | `Inbox_assign` | `assign` | Claim | 200 Thread | `Inbox/Transfer::assign` |
| `POST /threads/{thread_id}/resume` | `Inbox_resume` | `reply` | Version | 200 Thread | `Inbox/Transfer::resume` |
| `POST /threads/{thread_id}/resolve` | `Inbox_resolve` | `reply` | Version | 200 Thread | `Inbox/Transfer::resolve` |
| `POST /threads/{thread_id}/messages` | `Inbox_send` | `reply` | TextInput | 202 Message | `Inbox/SendReply::handle` |
| `GET /threads/{thread_id}/notes` | `Notes_list` | `notes` | — | 200 MessagePage | `Inbox/InboxQueries::notes` |
| `POST /threads/{thread_id}/notes` | `Notes_create` | `notes` | TextInput | 201 Message | `Inbox/AddNote::handle` |
| `GET /products` | `Sales_search` | `sell` | — | 200 ProductPage | `Sales/SalesQueries::products` |
| `GET /threads/{thread_id}/cart` | `Sales_quote` | `sell` | — | 200 Cart | `Sales/SalesQueries::cart` |
| `PUT /threads/{thread_id}/cart` | `Sales_replace` | `sell` | CartInput | 200 Cart | `Sales/QuoteCart::handle` |
| `POST /threads/{thread_id}/cart/cancel` | `Sales_cancel` | `sell` | LinkInput | 200 Cart | `Sales/CancelCart::handle` |
| `POST /threads/{thread_id}/cart/link` | `Sales_link` | `sell` | LinkInput | 201 LinkPreview | `Sales/PrepareLink::handle` |
| `POST /threads/{thread_id}/cart/share` | `Sales_share` | `sell` | Share | 202 Message | `Sales/ShareLink::handle` |
| `GET /threads/{thread_id}/orders` | `Sales_orders` | `orders` | — | 200 OrderSummaryPage | `Sales/SalesQueries::orders` |
| `GET /threads/{thread_id}/search-order` | `Search_order` | `orders` | query exacta | 200 OrderSummaryPage | `Http/SearchController::order` |
| `POST /threads/{thread_id}/verify` | `Identity_request` | `reply` | Version | 202 Command | `Sales/VerifyCustomer::request` |
| `GET /threads/{thread_id}/consents` | `Privacy_list` | `privacy` | — | 200 ConsentPage | `Outreach/OutreachQueries::consents` |
| `POST /threads/{thread_id}/withdraw` | `Privacy_withdraw` | `privacy` | Withdrawal | 200 Consent | `Outreach/WithdrawConsent::handle` |
| `GET /settings` | `Assistant_get` | `configure` | — | 200 BotConfigPage | `Assistant/ConfigQueries::versions` |
| `POST /settings/drafts` | `Assistant_save` | `configure` | ConfigDraft | 201 BotConfig | `Assistant/SaveDraft::handle` |
| `POST /settings/{version}/simulate` | `Assistant_simulate` | `configure` | TestInput | 200 Simulation | `Assistant/Simulate::handle` |
| `POST /settings/{version}/publish` | `Assistant_publish` | `configure` | Version | 200 BotConfig | `Assistant/PublishConfig::handle` |
| `GET /channels` | `Channels_status` | `configure` | — | 200 ChannelStatusPage | `Operations/HealthQueries::channels` |
| `GET /followups` | `Followups_list` | `followup` | — | 200 FollowupPage | `Outreach/OutreachQueries::jobs` |
| `POST /followups/{job_id}/cancel` | `Followups_cancel` | `followup` | Transfer | 200 Followup | `Outreach/CancelFollowup::handle` |
| `GET /rules` | `Followups_rules` | `configure` | — | 200 Rules | `Outreach/OutreachQueries::rules` |
| `PUT /rules` | `Followups_update` | `configure` | Rules | 200 Rules | `Outreach/UpdateRules::handle` |
| `GET /health` | `Ops_status` | `monitor` | — | 200 Health | `Operations/HealthQueries::status` |
| `POST /pause` | `Ops_pause` | `configure` | Pause | 200 Command | `Operations/PauseChannel::handle` |

### Invariantes del servidor

- Cada petición del panel lleva `X-WP-Nonce` de `wp_rest` y la cookie de sesión. Exigir además capacidad, equipo, canal y visibilidad del objeto. Resolver el actor desde WordPress. Para responder, anotar o editar el carrito comprobar la asignación actual. Un supervisor puede reasignar. Los datos de pedidos requieren acceso al pedido y titularidad comprobada para comunicarlo al cliente.
- Una asesora ve la cola del equipo, sus casos y los chats del bot permitidos. Un supervisor puede abrir todos los casos dentro de su ámbito. Al cambiar de equipo, vaciar datos locales y descartar respuestas antiguas. Para `notes` devolver solo notas autorizadas. Excluirlas de `messages`, búsqueda general, IA, exportación de conversación ordinaria y transporte.
- Los cambios del panel usan `Idempotency-Key` UUID. Guardar de forma atómica un HMAC de actor, método, ruta y clave, un resumen del cuerpo normalizado y la referencia al resultado. Repetir la misma solicitud con permisos aún vigentes recupera el resultado sin nuevos efectos. Otra carga con la misma clave produce 409. Verificar duplicados antes de validar la versión del reintento. No guardar cuerpos de respuesta con datos personales en claro.
- `version` protege el hilo o el recurso editado. En el carrito, `version` pertenece al hilo y `cart_version` al carrito, con 0 solo para crearlo. Publicar usa la versión del borrador en la URL y la versión activa esperada en el cuerpo. La instalación crea una configuración manual inicial. `read` aplica un máximo monotónico por actor sin invalidar la composición de mensajes.
- `202` significa trabajo aceptado localmente. Solo los eventos del proveedor cambian la entrega a `delivered` o `read`. Un `409` obliga a recargar el recurso sin perder el texto escrito. Un `422` incluye el motivo de negocio: `Inbox_send` responde `422 window_closed` cuando la ventana del canal está cerrada o no se pudo verificar (SEC03), y el texto libre no sale. Las cinco operaciones de la bolsa (`Sales_quote`, `Sales_replace`, `Sales_cancel`, `Sales_link`, `Sales_share`) responden siempre `404` a quien no tenga acceso, también sin permiso o con un hilo ajeno o inexistente (SEC01), y nunca `403`. Un `429` indica la próxima hora permitida mediante `Retry-After`. No repetir envíos con resultado incierto.
- Las páginas se leen mediante cursores opacos ligados al ámbito, máximo 50. `before` usa la secuencia local del hilo. `changes` expone referencias a refrescar, nunca el contenido. Si caduca el cursor, devolver 409 `resync_required` y obtener una instantánea nueva. Capturar el cursor inicial antes de pedir la lista y reproducir los cambios posteriores. Evitar búsquedas sobre texto cifrado, limitar la consulta por nombre a contactos visibles y un conjunto acotado o índice de coincidencias por HMAC.
- En `LineInput` una variante nativa y una clave de matriz son mutuamente excluyentes salvo una correspondencia explícita validada por BSC. Rechazar importes del navegador. Multiplicar en unidades monetarias menores. `16980000` centavos de COP se muestran como **$169.800**.

### Ejemplo de toma y edición

```http
POST /wp-json/bsc-chat/v1/threads/29a2d780-8fca-4a03-a96e-25458fc89510/take
Content-Type: application/json
X-WP-Nonce: <nonce de sesión>
Idempotency-Key: 9ee3c603-522a-4c0d-b36f-34d15981ec40

{"version":7}
```

El ganador ve `state=human` y `version=8`. Una segunda asesora con la versión 7 recibe un conflicto. Para enviar la selección se prepara primero la cotización.

```http
PUT /wp-json/bsc-chat/v1/threads/29a2d780-8fca-4a03-a96e-25458fc89510/cart
Content-Type: application/json
X-WP-Nonce: <nonce de sesión>
Idempotency-Key: d75350eb-fb04-45c3-b8ad-69868419598c

{"version":8,"cart_version":0,"lines":[{"product_id":41,"quantity":1},{"product_id":56,"quantity":1}]}
```

Identificadores ficticios. `POST …/cart/link` devuelve una vista previa con `link_id`, dominio y caducidad. `POST …/cart/share` exige confirmar el mismo carrito y enlace. El servidor construye la URL y fija el destinatario desde el hilo. El agente no recibe el token de uso del cliente en la respuesta de preparación.

## Entradas de Meta

| Método y ruta | Control | Resultado | Operación y destino |
|---|---|---|---|
| `GET /webhooks/whatsapp` | Modo subscribe, token propio del canal, reto acotado | 200 texto plano o 403 | `Meta_verify_whatsapp` → `Http/WebhookController::challengeText` |
| `POST /webhooks/whatsapp` | Cuerpo original firmado, WABA y número de negocio configurados | 200 tras persistir, incluido duplicado | `Meta_ingest_whatsapp` → `Application/Inbox/IngestBatch::handle` |
| `GET /webhooks/instagram` | Modo subscribe, token propio del canal, reto acotado | 200 texto plano o 403 | `Meta_verify_instagram` → `Http/WebhookController::challengeText` |
| `POST /webhooks/instagram` | Firma y cuenta profesional permitida | 200 tras persistir, incluido duplicado | `Meta_ingest_instagram` → `Application/Inbox/IngestBatch::handle` |

En PHP contemplar la normalización de `hub.mode`, `hub.verify_token` y `hub.challenge` a nombres con guion bajo. Servir el reto literal con `rest_pre_serve_request` exclusivamente en estas rutas y peticiones de verificación válidas. El POST usa los bytes originales y `X-Hub-Signature-256`, con comparación constante antes de procesar los datos. El token del GET no autentica las entregas.

Limitar longitud antes de decodificar, rechazar método o esquema inválido y separar cada entrada del lote. Un tipo nuevo firmado y reconocido como perteneciente a BSC se registra como no soportado. No genera respuestas libres ni bucles de reintento. Un fallo de escritura devuelve 503. Excluir las rutas de caché y de redirecciones a inicio de sesión, manteniendo la validación de firma. Evitar registros de cuerpo, token y parámetros sensibles. Seguir las guías de [WhatsApp](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint) e [Instagram](https://developers.facebook.com/documentation/instagram-platform/webhooks/setup).

## Salidas y páginas de la tienda

| Límite | Contrato |
|---|---|
| WhatsApp Cloud API | `POST https://graph.facebook.com/{version}/{phone_number_id}/messages` con token del servidor, remitente autorizado, destinatario derivado del contacto y tipo permitido. [Envío oficial](https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/send-messages) |
| Instagram con Instagram Login | `POST https://graph.instagram.com/{version}/{ig_id}/messages` con token de esa cuenta e identificador del remitente específico del canal. Confirmar permisos, entre ellos `instagram_business_manage_messages`, y el nivel de acceso. [API de mensajes de Instagram](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api) |
| Modelo | `IntentClassifier::classify(SafeContext) → Intent`. Adaptador local por defecto y adaptador HTTP opcional con URL fija, esquema estricto, límite, tiempo máximo y salida validada |
| Entrada de compra | `GET /compra-chat/#<secreto>` muestra la página propia sin alterar carrito. El fragmento permanece en el navegador y se elimina de la barra al leerlo. `POST /compra-chat/` con `preview` o `apply` y confirmación solo en el segundo caso. Respuesta 303 al checkout al completar. Si los clientes incrustados eliminan el fragmento, ofrecer un código manual de uso limitado |
| Titularidad | `GET /verificar-chat/#<secreto>` y `POST /verificar-chat/` mediante controlador web, con inicio de sesión o verificación por un canal ya registrado y consentimiento de vinculación. Un enlace reenviado por sí mismo no acredita la cuenta |
| WooCommerce y Wompi | Checkout existente, pago de pedido tras verificación y callback `?wc-api=wc_wompi`. El módulo de chat escucha el resultado guardado. No registrar una segunda ruta pública para marcar pagos |
| Transportadora | Puerto futuro `CarrierGateway` para cotizar, emitir y consultar guías. Sin URL inventada. Habilitar por proveedor solo tras validar contrato, entorno de pruebas, cancelaciones y duplicados |

Las vistas HTML de cliente y las API externas quedan fuera del contrato REST del panel. Las páginas propias usan HTTPS, `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, sesión de WooCommerce, desafío CSRF único por sesión, validación de origen y limitación de intentos. Sin rastreadores ni scripts externos en el intercambio. Mantener la versión de Graph fijada y probada por canal. Tratar el identificador del usuario como opaco aunque en algunos eventos tenga forma de teléfono.

## Contratos activos

<!-- contratos:inicio -->
Inventario de [`contratos/registro.json`](contratos/registro.json). Lo contrasta con las rutas reales `node tools/check-chat-contracts.cjs`, de solo lectura y determinista. Falla ante una ruta montada sin contrato, un contrato sin ruta, una operación o ruta duplicada o solapada, y cualquier diferencia de método, ruta, capacidad, estado de éxito, parámetros, cuerpo, `Idempotency-Key` y códigos de error. Las diferencias entre el código y un contrato que no se corrigen en el documento van en `exceptions` del registro, con motivo, dueño y cómo cerrarlas; el verificador las imprime siempre y `--strict` las cuenta como fallo.

| Contrato | Ficha | Tipo | Operaciones | Rutas |
|---|---|---|---|---|
| [`openapi.yaml`](openapi.yaml) | HTTP02 | base | `Assistant_get`, `Assistant_publish`, `Assistant_save`, `Assistant_simulate`, `Channels_status`, `Followups_cancel`, `Followups_list`, `Followups_rules`, `Followups_update`, `Identity_request`, `Inbox_agents`, `Inbox_assign`, `Inbox_changes`, `Inbox_get`, `Inbox_handoff`, `Inbox_history`, `Inbox_list`, `Inbox_resolve`, `Inbox_resume`, `Inbox_seen`, `Inbox_send`, `Inbox_take`, `Meta_ingest_instagram`, `Meta_ingest_whatsapp`, `Meta_verify_instagram`, `Meta_verify_whatsapp`, `Notes_create`, `Notes_list`, `Ops_pause`, `Ops_status`, `Privacy_list`, `Privacy_withdraw`, `Sales_cancel`, `Sales_link`, `Sales_orders`, `Search_order`, `Sales_quote`, `Sales_replace`, `Sales_search`, `Sales_share` | `Routes.php`, `WebhookController` |
| [`extensiones.openapi.yaml`](extensiones.openapi.yaml) | OPS06 | extension | `Extensions_confirm`, `Extensions_list`, `Extensions_preview` | `routes/extensions.php` |
| [`reportes.openapi.yaml`](reportes.openapi.yaml) | BI10 | extension | `Reports_export`, `Reports_get` | `routes/reports.php` |
| [`ADM01.yaml`](contratos/ADM01.yaml) | ADM01 | extension | `Control_summary` | `routes/control.php` |
| [`ADM02.yaml`](contratos/ADM02.yaml) | ADM02 | extension | `Autonomy_change`, `Autonomy_examples`, `Autonomy_matrix` | `routes/autonomy.php` |
| [`ADM06.yaml`](contratos/ADM06.yaml) | ADM06 | extension | `Playground_save`, `Playground_state`, `Playground_turn` | `routes/playground.php` |
| [`ADM08.yaml`](contratos/ADM08.yaml) | ADM08 | extension | `Automations_list`, `Automations_update` | `routes/automations.php` |
| [`ADM11.yaml`](contratos/ADM11.yaml) | ADM11 | extension | `Team_roster`, `Team_settings`, `Team_shift` | `routes/team.php` |
| [`ADM13.yaml`](contratos/ADM13.yaml) | ADM13 | extension | `Audit_download`, `Audit_erase`, `Audit_export`, `Audit_list`, `Audit_review` | `routes/audit.php` |
| [`CAN04.yaml`](contratos/CAN04.yaml) | CAN04 | extension | `ChannelSetup_saveWhatsappNumber`, `ChannelSetup_whatsappNumber` | `routes/channel-setup.php` |
| [`ADM14.yaml`](contratos/ADM14.yaml) | ADM14 | extension | `ChannelSetup_checklist` | `routes/channel-setup.php` |
| [`ADM18.yaml`](contratos/ADM18.yaml) | ADM18 | extension | `Playbook_draft`, `Playbook_get`, `Playbook_list`, `Playbook_preview`, `Playbook_publish`, `Playbook_unpublish` | `routes/playbook.php` |
| [`ADM20.yaml`](contratos/ADM20.yaml) | ADM20 | extension | `Providers_delete`, `Providers_generate`, `Providers_save`, `Providers_status` | `routes/providers.php` |
| [`CX06.yaml`](contratos/CX06.yaml) | CX06 | extension | `Attachments_coupon`, `Attachments_product`, `Filters_delete`, `Filters_list`, `Filters_save`, `Inbox_snooze`, `Inbox_tag`, `Inbox_unsnooze`, `QuickReplies_delete`, `QuickReplies_list`, `QuickReplies_save` | `routes/inbox-tools.php` |
| [`IA13.yaml`](contratos/IA13.yaml) | IA13 | extension | `Knowledge_answer`, `Knowledge_close`, `Knowledge_create`, `Knowledge_delete`, `Knowledge_gaps`, `Knowledge_get`, `Knowledge_list`, `Knowledge_update` | `routes/knowledge.php` |
| [`IA27.yaml`](contratos/IA27.yaml) | IA27 | extension | `Scripts_approve`, `Scripts_compare`, `Scripts_draft`, `Scripts_get`, `Scripts_list`, `Scripts_preview`, `Scripts_publish`, `Scripts_retire`, `Scripts_revert`, `Scripts_revoke` | `routes/scripts.php` |
| [`IA23.yaml`](contratos/IA23.yaml) | IA23 | internal | — | — |
| [`IA33.yaml`](contratos/IA33.yaml) | IA33 | extension | `Media_view` | `routes/media.php` |
| [`InboxPage.yaml`](contratos/InboxPage.yaml) | PERF03 | schema | — | — |
| [`Sincronizacion.yaml`](contratos/Sincronizacion.yaml) | CAN05 | schema | — | — |
| [`CapacidadesCanal.yaml`](contratos/CapacidadesCanal.yaml) | CAN06 | schema | — | — |
| [`NEG09.yaml`](contratos/NEG09.yaml) | NEG09 | extension | `Demand_lost`, `Demand_objections` | `routes/demand.php` |
| [`MKT01.yaml`](contratos/MKT01.yaml) | MKT01 | extension | `Campaigns_audience`, `Campaigns_cancel`, `Campaigns_create`, `Campaigns_get`, `Campaigns_lifecycle`, `Campaigns_list`, `Campaigns_preview`, `Campaigns_results`, `Campaigns_schedule`, `Campaigns_test`, `Campaigns_update` | `routes/campaigns.php` |
| [`OPS07.yaml`](contratos/OPS07.yaml) | OPS07 | extension | `Notify_preferences`, `Notify_status`, `Notify_subscribe`, `Notify_unsubscribe` | `routes/notify.php` |
| [`PracticaIA.yaml`](contratos/PracticaIA.yaml) | IA10 | extension | `PracticeAdvice_turn` | `routes/practice-advice.php` |
| [`OPS13.yaml`](contratos/OPS13.yaml) | OPS13 | extension | `Connection_verify` | `routes/connection-check.php` |
| [`Simulacion.yaml`](contratos/Simulacion.yaml) | SIM02 | extension | `Simulation_advance`, `Simulation_command`, `Simulation_create`, `Simulation_delete`, `Simulation_event`, `Simulation_read`, `Simulation_scenarios`, `Simulation_view` | `routes/simulation.php` |
| [`WEB01.yaml`](contratos/WEB01.yaml) | WEB01 | extension | `Web_contact`, `Web_continue`, `Web_open`, `Web_poll`, `Web_send` | `routes/web.php` |
| [`WEB03.yaml`](contratos/WEB03.yaml) | WEB03 | extension | `Web_cartAdd`, `Web_cartCheckout`, `Web_cartOffer`, `Web_context`, `Web_nudge` | `routes/web-cart.php` |
<!-- contratos:fin -->

Cobertura. La base cubre las 39 operaciones de [openapi.yaml](openapi.yaml): 35 de `Routes::OPERATIONS` y 4 de `WebhookController`. Las rutas montadas por `routes/*.php` son aparte: cada archivo de rutas debe tener su contrato en la tabla anterior. Un archivo de rutas sin contrato, o con operaciones que su contrato no declara, es una ruta huérfana.

- **Públicas sin sesión de WordPress.** Los 4 webhooks (firma HMAC de Meta, `security` propia) y las rutas `/web/*` (guardia `WebChatController` y `WebCartController`, límite de frecuencia). Nunca llevan capacidad.
- **Condicionales.** `routes/simulation.php` solo se monta con `BSC_CHAT_SIMULATION_RUNS` encendida y exige la capacidad propia `bsc_chat_simulate`; apagada, responde 404. Las rutas `/web/*` solo se montan con el canal Web encendido.
- **Sin ruta HTTP.** `IA23.yaml` (puertos y configuración de transcripción), `InboxPage.yaml` (cómo se resuelve `GET /threads` por dentro, PERF03), `Sincronizacion.yaml` (recuperación por cursor de `GET /threads/{thread_id}/messages?sync=`, CAN05) y `CapacidadesCanal.yaml` (objeto `capabilities` de los hilos y avisos de canal del historial, CAN06).
- **Fuera del verificador.** `POST /web/photo` (VT12) recibe multipart, así que `Module.php` la registra sin descriptor. La protege la guardia `WebChatController` (sesión firmada, origen y límite de frecuencia), solo existe con la lectura de fotos web encendida y no la cubren este verificador ni la matriz de acceso.
- **Retiradas.** Ninguna operación está retirada. Si se retira una, va en `retired` del registro y el verificador exige que ya no esté montada ni documentada.

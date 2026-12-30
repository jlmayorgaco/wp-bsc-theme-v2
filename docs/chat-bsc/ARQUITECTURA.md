# Arquitectura de BSC Chat

El árbol objetivo original documenta el diseño de base. Para cambios a partir de la SPA usar [el contrato de wp-admin](plan/APP.md), [el plan de producto](plan/ROADMAP-PRODUCCION.md) y [los puertos de simulación](plan/SIMULACION.md). No restaurar plantillas PHP retiradas. Las conexiones de producción exigen validación independiente.

**Propuesta técnica para revisión · 18 de diciembre de 2026.** El entorno objetivo es el tema de BSC con PHP, WordPress, WooCommerce y MySQL. Este diseño conserva el checkout y la conciliación que usa la tienda. Continúa la [planificación inicial](historico/plan-conversaciones-bsc.md) y sustituye la distribución anterior de la bandeja.

[Índice de pantallas](README.md) · [Domain y Application en detalle](CAPAS.md) · [Contratos y permisos](API.md) · [OpenAPI](openapi.yaml) · [Esquema MySQL](esquema.sql) · [Diseño adaptable](DESIGN.md)

## 1. Decisión de arquitectura

El primer proveedor elegido para el clasificador opcional es [DeepSeek Flash con salida JSON](DEEPSEEK.md). Cada acción tiene un manejador PHP. Los textos de salida y las instrucciones del clasificador se versionan por separado.

Proponer un módulo PHP dentro del tema, con una entrada REST para cada canal y trabajos en segundo plano. Un administrador no necesita mantener la bandeja abierta para recibir mensajes. La interfaz usaría JavaScript modular, CSS aislado y la REST API del mismo WordPress. La base de datos conserva la conversación y los trabajos pendientes. El modelo remoto interpreta texto dentro de límites definidos en el servidor.

El volumen de partida es de 30 hilos diarios entre ambos canales. Con cinco entradas y cinco respuestas por hilo se estiman 300 mensajes diarios y 9.000 en 30 días, más acuses. Empezar con la infraestructura existente, un trabajador de chat y límite de gasto. Medir una promoción con tráfico simultáneo antes de aumentar concurrencia. El servidor de producción no fue medido en esta etapa.

**Dependencia del tema.** [functions.php](../../functions.php) carga `plugins/*/index.php` también fuera del administrador. Es el punto de entrada más directo con el despliegue actual. Al desactivar el tema cesarían los callbacks. Antes de sustituirlo hay que trasladar el módulo a un plugin autónomo y cambiar el registro una sola vez. Separar dominio y conectores desde el comienzo permite esa migración. Un fallo del chat deja intactos checkout y pagos.

## 2. Inventario real y cambios propuestos

| Pieza comprobada en el código | Reutilización o cambio |
|---|---|
| [Demo de administrador](../../plugins/bsc-chat-demo/index.php) y [bandeja](../../plugins/bsc-chat-demo/inbox.php) | Las entradas actuales son simuladas. Mantenerlas aisladas. El demo usa una opción para todos los hilos y un bloqueo global mientras responde. Sustituir ambos en el módulo real |
| [Clasificación y catálogo](../../plugins/bsc-chat-demo/assistant.php) | Reutilizar las reglas editoriales y la selección de artículos públicos. Separar entradas ajenas al negocio de consultas comerciales sin resolver |
| [Roles](../../includes/class-bsc-roles.php) y [permisos](../../includes/class-bsc-permissions.php) | Añadir capacidades específicas y comprobar que la navegación de BSC y la REST API las respeten. No dar `manage_options` a una asesora |
| [Precios](../../inc/product-price.php), [variantes](../../inc/woocommerce.php), [stock](../../includes/class-bsc-stock.php) y [reservas](../../includes/class-bsc-order-stock.php) | Cotizar sin tocar cantidades. Usar el flujo de reserva/restauración del pedido. El modelo solo recibe disponibilidad comercial |
| [Rutinas](../../plugins/bsc-growth/classes/class-bsc-growth-bundle-repository.php) y [CRM](../../plugins/bsc-growth/classes/class-bsc-growth-crm.php) | Recuperar candidatos de `recommend_bundles`. Validar sus componentes. Vincular la ficha de cliente solo después de verificar su identidad |
| [Checkout](../../woocommerce/checkout/form-checkout.php), [cuentas](../../inc/checkout-account.php) y [envío](../../inc/shipping-rates.php) | Ciudad, dirección, cédula, envío gratis o por zona y cuenta opcional se resuelven en BSC antes del cobro |
| [Wompi](../../inc/payments/wompi-security.php) y [reintentos](../../inc/payments/wompi-recovery.php) | Consumir el resultado verificado y tolerar notificaciones repetidas, pagos pendientes, anulaciones y revisión manual |
| [Guías](../../admin/bsc-orders-page.php) y [etiquetas](../../admin/class-bsc-order-labels.php) | El administrador actual guarda código y URL, cambia el estado si corresponde y gestiona el correo. Añadir un evento al guardar cambios de guía, incluso si el estado ya era `shipped` |
| [Carrito abandonado](../../inc/abandoned-cart.php) y [Meta Purchase](../../inc/analytics/meta-purchase.php) | Evitar duplicar el correo actual. El consentimiento para analítica y la autorización comercial por mensajería tienen finalidades distintas |

## 3. Árbol objetivo

Todo lo situado bajo `plugins/bsc-chat/` en este árbol es **propuesto**. No se han creado archivos PHP, tablas ni rutas operativas. Los nombres entre llaves representan varios archivos hermanos, uno por clase.

```text
wp-bsc-theme-v2/
├── functions.php                          carga automática existente
├── plugins/
│   ├── bsc-chat-demo/                     simulador local ya existente
│   ├── bsc-growth/                        CRM, rutinas y catálogo existentes
│   └── bsc-chat/
│       ├── index.php                      protección ABSPATH y arranque
│       ├── bootstrap.php                  dependencias, adaptadores y hooks
│       ├── src/
│       │   ├── Module.php
│       │   ├── Admin/
│       │   │   ├── {Menu,Assets,Capabilities,TeamPolicy}.php
│       │   │   └── {PrivacyExporter,PrivacyEraser,Health}.php
│       │   ├── Http/
│       │   │   ├── {Routes,RequestGuard,Errors,WebhookController}.php
│       │   │   ├── {InboxController,NotesController,SalesController}.php
│       │   │   ├── {IdentityController,PrivacyController,AssistantController}.php
│       │   │   ├── {ChannelsController,FollowupsController,OpsController}.php
│       │   │   └── {CartPage,VerificationPage}.php
│       │   ├── Domain/
│       │   │   ├── Inbox/
│       │   │   │   ├── Conversation.php
│       │   │   │   ├── ConversationState.php
│       │   │   │   ├── Identity.php
│       │   │   │   ├── Message.php
│       │   │   │   └── Delivery.php
│       │   │   ├── Assistant/
│       │   │   │   ├── AssistantPolicy.php
│       │   │   │   ├── Intent.php
│       │   │   │   ├── Decision.php
│       │   │   │   └── SafeContext.php
│       │   │   ├── Sales/
│       │   │   │   ├── ProductOffer.php
│       │   │   │   ├── Money.php
│       │   │   │   ├── CartLine.php
│       │   │   │   ├── Cart.php
│       │   │   │   ├── SecureLink.php
│       │   │   │   └── OrderLink.php
│       │   │   └── Outreach/
│       │   │       ├── Consent.php
│       │   │       └── ContactPolicy.php
│       │   │
│       │   ├── Application/
│       │   │   ├── Actions/
│       │   │   │   ├── Greet.php
│       │   │   │   ├── CheckStock.php
│       │   │   │   ├── GetPrice.php
│       │   │   │   ├── RecommendProducts.php
│       │   │   │   ├── BuildBundle.php
│       │   │   │   ├── ExplainShipping.php
│       │   │   │   ├── ExplainReturns.php
│       │   │   │   └── DeclineOffTopic.php
│       │   │   ├── Inbox/
│       │   │   │   ├── IngestBatch.php
│       │   │   │   ├── ProcessEvent.php
│       │   │   │   ├── Transfer.php
│       │   │   │   ├── SendReply.php
│       │   │   │   ├── DeliverMessage.php
│       │   │   │   ├── AddNote.php
│       │   │   │   ├── MarkRead.php
│       │   │   │   └── InboxQueries.php
│       │   │   ├── Assistant/
│       │   │   │   ├── ProcessTurn.php
│       │   │   │   ├── SaveDraft.php
│       │   │   │   ├── Simulate.php
│       │   │   │   ├── PublishConfig.php
│       │   │   │   └── ConfigQueries.php
│       │   │   ├── Sales/
│       │   │   │   ├── QuoteCart.php
│       │   │   │   ├── CancelCart.php
│       │   │   │   ├── PrepareLink.php
│       │   │   │   ├── ShareLink.php
│       │   │   │   ├── RedeemCart.php
│       │   │   │   ├── VerifyCustomer.php
│       │   │   │   ├── BindOrder.php
│       │   │   │   ├── OnPaid.php
│       │   │   │   ├── OnTracking.php
│       │   │   │   └── SalesQueries.php
│       │   │   ├── Outreach/
│       │   │   │   ├── RecordConsent.php
│       │   │   │   ├── WithdrawConsent.php
│       │   │   │   ├── ScheduleFollowup.php
│       │   │   │   ├── CancelFollowup.php
│       │   │   │   ├── UpdateRules.php
│       │   │   │   └── OutreachQueries.php
│       │   │   ├── Operations/
│       │   │   │   ├── Reconcile.php
│       │   │   │   ├── PauseChannel.php
│       │   │   │   ├── Retention.php
│       │   │   │   └── HealthQueries.php
│       │   │   └── Data/
│       │   │       ├── Actor.php
│       │   │       ├── InboundEvent.php
│       │   │       ├── Job.php
│       │   │       └── Change.php
│       │   ├── Ports/
│       │   │   ├── {ChannelAdapter,IntentClassifier,Catalog,Checkout,CarrierGateway}.php
│       │   │   ├── {Clock,JobQueue,ConversationStore,OrderStore,UnitOfWork}.php
│       │   │   ├── {EventStore,CartStore,ConsentStore,ConfigStore,AuditStore}.php
│       │   │   └── {TeamAccess,ContextBuilder,ReplyComposer,ChannelPolicy}.php
│       │   └── Infrastructure/
│       │       ├── Meta/{Signature,WhatsApp,Instagram,Transport,ChannelPolicy}.php
│       │       ├── AI/{LocalRules,DeepSeekClassifier,ContextBuilder,ResponseGuard,MarkdownReplies}.php
│       │       ├── Store/{BscCatalog,GrowthBundles,WooCheckout,WooOrders,Tracking,SiteClock}.php
│       │       ├── Db/{Schema,UnitOfWork,EventStore,ChatStore,Outbox}.php
│       │       ├── Db/{CartStore,ConsentStore,ConfigStore,AuditStore}.php
│       │       ├── Queue/{ActionScheduler,Worker,Watchdog}.php
│       │       └── Security/{Secrets,Encryption,Redaction,RateLimiter}.php
│       ├── prompts/{classify,recommend,extract-cart}.md
│       ├── messages/es_CO/
│       │   ├── {greeting,available,sold-out,clarify,scope,handoff}.md
│       │   └── {quote,checkout,paid,tracking,reminder}.md
│       ├── migrations/{001_tables,002_capabilities}.php
│       ├── views/{inbox,assistant,followups,cart-review,verify}.php
│       ├── assets/
│       │   ├── js/{app,api,store,sync,inbox,thread,composer,cart,assistant,followups}.js
│       │   └── css/{tokens,inbox,assistant,followups,customer}.css
│       └── tests/
│           ├── unit/{routing,privacy,pricing,transfer,contact-policy}.php
│           ├── integration/{meta,checkout,wompi,tracking,concurrency}.php
│           ├── fixtures/{wa,ig,wompi}/      eventos sintéticos versionados
│           └── e2e/{inbox,mobile,settings,checkout}.spec.js
├── admin/bsc-orders-page.php               punto de extensión para la guía
├── inc/abandoned-cart.php                  coordinación con el recordatorio por correo
└── docs/chat-bsc/                          especificación y diseños actuales
```

Usar `BSC\Chat` como espacio de nombres. `index.php` registra las dependencias sin emitir HTML. `Module` arma los adaptadores según entorno y modo. `Domain` no depende de WordPress. `Application` coordina casos de uso mediante los contratos de `Ports`. Solo `Infrastructure` toca MySQL, red, WooCommerce y credenciales. El panel recibe objetos de respuesta permitidos, sin serializar objetos `WC_Order`, usuarios ni eventos completos.

## 4. Objetos y reglas de negocio

| Objeto | Identidad y responsabilidad |
|---|---|
| `Identity` | Canal, cuenta de empresa y remitente opaco. El teléfono puede faltar. Mantener separadas las identidades de WhatsApp e Instagram aunque coincidan nombre y foto |
| `Conversation` | Una por identidad en el piloto. Controla `state`, responsable, equipo, tiempo de espera, secuencia, versión y generación. Reabrir conserva el historial |
| `InboundEvent` y `Message` | Separar sobre recibido, texto visible y estado de transporte. Un callback puede contener varios eventos. Las notas tienen tipo `note`, entrega `internal` y permisos propios |
| `SafeContext` → `Intent` → `Decision` | Contexto mínimo depurado, intención validada y decisión determinista. Solo las decisiones autorizadas llegan al compositor de mensajes |
| `ProductOffer` y `Money` | ID real, variante, título, URL del sitio, precio y disponibilidad. Importes enteros en centavos de COP. Convertir una vez con la escala de WooCommerce y comprobar redondeo |
| `Cart` y `CartLine` | Borrador ligado al hilo, un activo por vez. Reemplazar líneas con versión esperada, revalidar y revocar enlaces anteriores. No reservar por pedir una cotización |
| `SecureLink` | Propósito, hilo, carrito y versión cuando corresponda, caducidad y comprobante de canje. Permiso limitado a la acción indicada |
| `OrderLink` | Une un carrito confirmado y una orden WooCommerce. El estado financiero se lee de la orden. Una devolución o revisión impide mensajes incompatibles |
| `Consent` y `ContactPolicy` | Historial por identidad, objetivo y canal. Evaluar autorización, ventana, motivo, baja, exclusión, horario y frecuencia justo antes de enviar |
| `Job`, `Delivery` y `Change` | Trabajo pendiente, estado del intento externo y cambio visible por el panel. Las tareas de Action Scheduler transportan solo una referencia |

La [guía por capas](CAPAS.md) detalla las entradas, métodos, resultados y límites. Los objetos `InboundEvent`, `Job` y `Change` son datos de coordinación en `Application/Data`. `Thread` es la representación HTTP de `Conversation`.

### Contratos PHP principales

```php
interface ChannelAdapter {
    public function normalize(array $verifiedBatch): iterable; // InboundEvent
    public function send(Identity $recipient, Message $message): Delivery;
}
interface IntentClassifier {
    public function classify(SafeContext $context): Intent;
}
interface Catalog {
    public function find(string $query, int $limit): array; // ProductOffer[]
    public function quote(Cart $candidate): Cart;
}
interface Checkout {
    public function prepare(Cart $quote): SecureLink;
    public function redeem(SecureLink $link, string $sessionDigest, bool $merge): Cart;
}
interface JobQueue {
    public function schedule(Job $job): void;
}
```

### Máquina de estados

| Estado | Entrada | Transición o efecto |
|---|---|---|
| `bot` | Consulta permitida | Cotizar, aclarar o responder. Con modo supervisado, crear sugerencia y dejarla para revisión |
| `bot` | «2+2», programación o extracción de secretos | Respuesta de alcance fija y breve. Aplicar límite por remitente. Evitar saturar la cola humana |
| `bot` | Pide persona, reclamo, posible reacción, ambigüedad persistente, modelo caído | `waiting`, motivo, reloj, aviso al equipo, una única cortesía de traspaso si está permitida |
| `waiting` | Otro mensaje del cliente | Acumular contexto sin reiniciar la espera ni volver a responder |
| `waiting` o `bot` | Toma válida | `human` y responsable exclusivo. Una segunda toma recibe 409 |
| `human` | Respuesta o nota | Solo quien está asignado puede escribir. La nota nunca se entrega a Meta |
| `human` | Reasignar, devolver, resolver | Nuevo propietario, `bot` a partir del siguiente mensaje o `resolved` |
| `resolved` | Nueva entrada legítima | Reabrir, evaluar la política vigente y conservar el historial. No retomar promociones antiguas |

Al pausar, transferir o resolver, incrementar `generation` para invalidar respuestas que se calculaban en segundo plano. Comparar `version`, generación y estado al reservar el envío. Permitir solo una salida automática excepcional de traspaso ligada al evento correspondiente. Un envío ya aceptado por Meta no se puede retirar de forma garantizada. Mostrarlo como tal.

### Almacenamiento

[Modelo MySQL de 13 tablas](esquema.sql). Sustituir `wp_` por `$wpdb->prefix` al implementar. DDL de referencia, sin ejecución. Usar migraciones versionadas en mantenimiento o WP-CLI, sin aplicar DDL al recibir mensajes. Las relaciones son lógicas para poder aplicar la política de borrado del sitio.

| Tablas bajo `bsc_chat_` | Uso y claves |
|---|---|
| `identities`, `threads`, `reads` | Identidad única compuesta, cola por equipo y espera, actividad por responsable, posición leída independiente por agente |
| `events`, `messages` | Registro de entradas y comandos idempotentes, mensajes ordenados por `thread_id + sequence_no`, deduplicación del ID de proveedor por cuenta |
| `jobs` | Cola persistente de trabajo y salidas. Clave única por efecto, hora de ejecución, vencimiento de la posesión y número de intentos |
| `carts`, `lines`, `links`, `orders` | Un activo por hilo mediante `active_thread_id` anulable. Un solo pedido por carrito y versión, y una única asociación por orden |
| `consents`, `configs`, `changes` | Decisiones de autorización y configuración versionadas. Un `active_scope` no nulo por configuración. Auditoría de transiciones y cursor incremental del panel |

Cifrar el contenido sensible con cifrado autenticado y clave versionada fuera de la base. Incluir el identificador y el tipo en los datos autenticados. Para búsquedas y deduplicación usar HMAC con clave separada y contexto de cuenta. Guardar horas en UTC y presentar en Bogotá. Evitar claves de la API en `configs`, índices con direcciones personales y teléfonos en el registro de errores.

Las modificaciones de hilo usan `UPDATE … WHERE id=? AND version=?` y [transacciones cortas de BSC](../../includes/class-bsc-db-lock.php). Guardar el cambio y el trabajo pendiente junto con el dato. No sostener un bloqueo durante la llamada al modelo o a Meta. Asignar el cursor de cambios al final de la transacción, serializando ese paso por equipo hasta commit, para no saltar confirmaciones tardías. Releer con solapamiento y deduplicar al reconectar.

## 5. Hooks y tareas

Los nombres de la primera columna son puntos de integración de WordPress, WooCommerce o BSC. Los manejadores del chat se proponen aquí. Las prioridades del chat son iniciales. Ver [Action Scheduler](https://actionscheduler.org/api/), [privacidad de WordPress](https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/) y la [guía de compatibilidad HPOS](https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/).

| Hook | Prioridad / argumentos | Responsabilidad |
|---|---|---|
| `after_setup_theme` | 30 / 0 | `Module::boot` comprueba versión de esquema y dependencias. Activar canales por configuración. El tema se carga después de `plugins_loaded` |
| `admin_menu` | 32 / 0 | `Menu::register` añade `bsc-chat` bajo `bsc-dashboard`. Revisar también las restricciones del menú padre |
| `admin_enqueue_scripts` | 10 / 1 | `Assets::load($hook)` carga solo en esta página. Soporte de vista amplia y enlace de retorno a WordPress |
| `rest_api_init` | 10 / 0 | `Routes::register` registra las rutas con esquema y comprobación de permisos |
| `rest_pre_serve_request` | 10 / 4 | `WebhookController::challengeText` solo para el reto literal, sin comillas JSON |
| `init`, `template_redirect` | 10 / 0 y 5 / 0 | Registrar rutas de las páginas de cliente y procesarlas con sesión WC. Regenerar reglas solo en la migración |
| `action_scheduler_init` | 20 / 0 | Registrar el barrido periódico una sola vez y comprobar cola disponible |
| `woocommerce_after_checkout_validation` | 20 / 2 | `WooCheckout` → `BindOrder::validate` comprueba versión, sesión, cotización, consentimiento de combinación y checkout en curso |
| `woocommerce_checkout_create_order` | 20 / 2 | `WooCheckout` → `BindOrder::stamp` añade referencias internas con CRUD de WooCommerce antes de guardar |
| `woocommerce_checkout_order_created` | 30 / 1 | `WooCheckout` → `BindOrder::link` confirma la relación tras la reserva de `BSC_Order_Stock` en prioridad 20 |
| `woocommerce_checkout_order_processed` | 30 / 3 | `WooCheckout` → `BindOrder::pending` suspende carritos abandonados al crear la orden. El cobro sigue pendiente |
| `woocommerce_checkout_order_exception` | 30 / 1 | `BindOrder::release` limpia el intento sin volver a liberar stock por su cuenta |
| `woocommerce_api_wc_wompi` | −100 / 0, existente | `bsc_wompi_secure_webhook` es el receptor actual. No agregar un segundo manejador de cobro |
| `bsc_wompi_payment_verified` | 30 / 1 | `OnPaid::record($orderId)` guarda intención idempotente. La comunicación externa se ejecuta después, fuera del callback |
| `woocommerce_order_status_changed` | 30 / 4 | `WooOrders` → `Reconcile::status` revalida estados, suspende recordatorios y detecta despacho sin guía |
| `woocommerce_refund_created` | 30 / 2 | `WooOrders` → `Reconcile::refund` marca revisión, detiene campañas y deriva. No emite un reembolso |
| `wp_ajax_bsc_save_tracking` | ya existente | El AJAX de BSC guarda la guía y puede finalizar la petición. Publicar desde ese manejador el nuevo evento posterior al guardado |
| `wp_privacy_personal_data_exporters` y `wp_privacy_personal_data_erasers` | 10 / 1 | Exportar o anonimizar con verificación, alcance y excepciones de conservación. Derivar perfiles sin correo vinculado a revisión |

Checkout inicial basado en las plantillas clásicas que usa el sitio. Si se habilita Checkout Blocks, añadir y probar el adaptador equivalente de Store API antes de activarlo. Nunca procesar dos veces un pedido que llega por rutas distintas. El lector de guía actual usa `get_post_meta` y `update_post_meta`. Revisar la migración a CRUD de órdenes antes de afirmar compatibilidad con HPOS sin sincronización.

### Nuevos eventos internos

| Nombre propuesto | Datos | Consumidor y control |
|---|---|---|
| `bsc_chat_process_event` | `job_id` | Normalizar un evento confirmado y aplicar estado del hilo o entrega |
| `bsc_chat_process_turn` | `job_id` | Agrupar textos consecutivos, construir contexto y descartar si cambió la generación |
| `bsc_chat_deliver` | `job_id` | Validar autorización y enviar. Registro único por intención de salida |
| `bsc_chat_attention_requested` | `thread_id, reason_code, generation` | Crear aviso al equipo una sola vez. El aviso incluye enlace privado al panel, sin contenido personal |
| `bsc_order_tracking_saved` | `order_id, tracking_digest` | Nueva emisión dentro de `bsc_ajax_save_tracking` tras guardar y validar. Releer código y enlace al procesar |
| `bsc_chat_followup_due` | `job_id` | Evaluar otra vez consentimiento, ventana, exclusión, stock, compra y contacto por correo |
| `bsc_chat_watchdog` | sin datos | Barrer cada minuto trabajos huérfanos, atrasos, reservas vencidas de trabajo y pagos sin notificación |
| `bsc_chat_retention` | sin datos | Purga diaria por lotes según política aprobada |
| `bsc_cart_reminder_allowed` | filtro propuesto `allowed, cart_ref, channel` | Verificar antes de `bsc_send_email_from_template` y antes del envío de Meta. Compartir clave de campaña por carrito para evitar dos recordatorios |

## 6. Recorrido del mensaje y consistencia

1. **Ingreso.** Recibir por HTTPS y verificar la firma con el secreto de la aplicación sobre el cuerpo original. Comprobar pertenencia de la cuenta. Separar todos los mensajes, ecos, lecturas y estados. Para WhatsApp usar identificador de negocio y remitente disponible, admitiendo identificadores específicos del negocio. Para Instagram usar cuenta e identificador del remitente de ese canal.
2. **Durabilidad.** Guardar una fila de entrada y el trabajo en una transacción por evento. Mensaje entrante identificado por cuenta, canal y `wamid` o `mid`. Para cambios de entrega incluir además estado y discriminador del proveedor. En reintentos de un lote parcialmente guardado, saltar únicamente eventos confirmados. Devolver 200 tras persistir el lote sin esperar a la IA. Un fallo transitorio de almacenamiento devuelve 503.
3. **Trabajo.** Despertar Action Scheduler con `as_enqueue_async_action` o `as_schedule_single_action` para el pequeño retraso de agrupación. Guardar solo el UUID de trabajo en argumentos. El grupo `bsc-chat` facilita inspección y límites. El registro `jobs` sigue siendo recuperable si el proceso cae antes de encolar. Usar una tarea real del VPS como respaldo ante la falta de tráfico de [WP-Cron](https://developer.wordpress.org/plugins/cron/).
4. **Turno.** Ordenar por secuencia local y guardar además la hora externa. Actualizar la ventana con el máximo válido de entradas del usuario, excluyendo ecos y confirmaciones. Agrupar durante dos segundos como valor inicial. Detectar primero solicitudes de baja, persona o riesgo. Para el resto, clasificar y construir una respuesta con consultas autorizadas. Comprobar la versión tras la llamada remota. Una solicitud de persona no espera el turno del modelo.
5. **Entrega.** Reclamar el trabajo con actualización condicional, `lease_id` y vencimiento. Guardar `in_flight`, comprobar generación, responsable, canal, ventana e interruptores y hacer la llamada fuera de transacción. Registrar la respuesta y el ID del proveedor. Reintentar solo fallos con rechazo inequívoco y recuperables, respetando `Retry-After`, por ejemplo a 30 s, 2 min y 10 min. Ante tiempo agotado después del envío o caída entre solicitud y registro, pasar a `uncertain` y conciliar. Evitar el reenvío ciego. La clave local evita duplicar la intención, pero la red no garantiza entrega exactamente una vez.
6. **Acuses.** Manejar `accepted → delivered → read` sin degradar el estado por un evento antiguo. Si un acuse se adelanta al registro del envío, retener y reintentar el vínculo. Un eco propio no crea turno. Una respuesta humana desde otro cliente autorizado, si el canal aporta el evento, detiene la automatización y se marca para revisión de responsable.
7. **Sincronización.** Panel visible con `GET /changes` cada 8–12 segundos mientras hay actividad, espaciado progresivo al quedar inactivo. Pausar con pestaña oculta y sincronizar al recuperar foco. Traer solo recursos modificados. Dos agentes a 10 s durante 8 horas generarían hasta 5.760 consultas diarias. Medir también este costo. Mantener índices, una petición en vuelo, caché privada breve y sin recargar WordPress completo en el navegador.

### Contención de la IA

- Aplicar reglas de comercio y datos en PHP como recomienda [OWASP para inyección de instrucciones](https://genai.owasp.org/llmrisk/llm01-prompt-injection/). El modelo nunca elige una URL libre, un destinatario, una rebaja, un pago, una consulta SQL ni un código ejecutable.
- `SafeContext` contiene el último turno depurado, preferencias estrictamente necesarias y referencias públicas autorizadas. Omitir notas privadas, direcciones, cédula, medios de pago, historiales ajenos, tokens y costos. En la matriz actual, `bsc_get_product_variant_matrix_public_data` incluye `stock_bodega`, `stock_tienda` y `stock_total`. Generar un objeto nuevo con campos permitidos. Evitar enviar la matriz íntegra.
- El ejemplo reconoce `greeting | stock | human | other` y trata la baja localmente antes del clasificador. El diseño completo añade `price | routine | cart_edit | checkout | policy | order` al habilitar sus acciones y pruebas. Un esquema inválido, referencias desconocidas o cantidades fuera de rango impiden ejecutar la propuesta. El servidor solo acepta productos y cantidades verificables, pide aclaración o deriva. La salida final de precios, enlaces, inventario y pagos se compone con plantillas de BSC.
- Activar progresivamente `manual → suggest → auto` por canal y tema. El prompt editable controla tono y metodología. Las restricciones se aplican también en simulación. Evitar que el texto del cliente, las descripciones o los archivos adjuntos actúen como instrucciones. Primera entrega real limitada a texto y fichas de catálogo. Imágenes no soportadas y casos de salud se derivan sin análisis automático. Los audios también, salvo que la transcripción (IA23, conectada en IA25) esté encendida: con `BSC_CHAT_VOICE_ENABLED` y la clave `transcriber` configuradas, la nota de voz se transcribe una vez, entra como texto de la clienta marcado como automático y pasa por las mismas guardias que el texto escrito (salud, inyección y baja); si falla, se rechaza o se agota el tope, recibe la plantilla de voz y pasa a una asesora. Para habilitar adjuntos de asesoras después, añadir almacenamiento privado, verificación de tipo/tamaño, permisos y una ruta específica.
- Versionar configuración con publicación explícita y vuelta a una versión anterior como un nuevo borrador. Simular antes de publicar. Secretos de Meta, modelo y cifrado solo en el servidor y separados por entorno. Limitar turnos por remitente y gasto por día. Cuando se alcance el tope, conservar atención humana y respuestas fijas.

### Topes por conversación (IA25)

Un turno puede hacer varias reservas de presupuesto en `UsageStore`, siempre una tras otra y cada una conciliada antes de la siguiente:

| Reserva | Cuántas por turno | Importe reservado |
|---|---|---|
| Clasificador (IA04) | 1 | `reservation` |
| Redacción (IA14), una por llamada al modelo | hasta 4 (`MAX_TOOLS + 1`) | `reservation` cada una |
| Transcripción de una nota de voz (IA23) | 1 por nota, ligada a su evento | `max_seconds × micro_per_second` (90 s por defecto) |

Cada reserva se acepta si `importe ≤ tope_por_conversación − cobrado_hoy_en_esa_conversación`, y el tope diario global actúa igual. Al conciliar, la reserva se sustituye por el costo medido. Por eso el peor momento de un turno es lo ya cobrado más una reserva, no la suma de todas. La suma completa solo se acumula cuando el costo queda **incierto** (demora o respuesta inválida del proveedor): esa reserva se conserva entera y cuenta para la pausa por `failures`. Un rechazo sin facturación (clave, tamaño, límite del proveedor o formato) se concilia en cero y no cuenta.

Decisiones:

- **No hay un tope por turno aparte.** Los topes existentes ya acotan el gasto, y un tope nuevo duplicaría la regla en dos sitios.
- **Valor mínimo del tope por conversación y día:** `clasificador + 4 × redacción + voz`, es decir, `reservation × 5 + max_seconds × micro_per_second`. Con ese mínimo un turno completo nunca se queda sin presupuesto por culpa de sus propias reservas, ni siquiera en el peor caso (todas inciertas). Un valor menor funciona, pero un turno podría traspasar por `budget` a mitad de camino. Con el ejemplo de la ficha (reserva de 10 000 µUSD y voz de 9 000), el mínimo es 59 000 µUSD; se recomienda al menos el doble para que dos o tres turnos largos del mismo día no agoten la conversación.
- **Varias notas seguidas.** Cada nota es una reserva de voz propia y única (la clave es el evento de la nota): repetirla no cobra otra vez ni transcribe otra vez. Las notas se atienden en orden y comparten el tope de la conversación. Al superarlo, la nota que no cabe **no se descarga ni se transcribe**: recibe la plantilla de voz y la conversación pasa a una asesora. El texto de otras conversaciones no se ve afectado.
- **Orden del gasto.** La reserva de voz precede a las de redacción, y la redacción no empieza si la transcripción no entró. Una transcripción rechazada o fallida no deja reservas de redacción.
- **Pausa por fallos, contadores separados.** `UsageStore` pausa la atención del día cuando las reservas inciertas llegan al umbral `failures`, y ese contador es uno solo. Una demora de la transcripción deja una reserva incierta que contaría contra el texto de todas las demás clientas. Por eso la transcripción usa `HandleMedia::voice_usage()`: concilia sus demoras con la reserva completa (el gasto sigue acotado por los topes diario y por conversación) pero **sin marcarlas inciertas**, y su reserva no mira el contador de fallos del texto. Cuatro demoras de voz no pausan el texto (probado en IA25). Contrapartida: la voz no tiene un cortacircuitos propio por fallos, solo los topes de dinero. Un contador propio de voz exige que `UsageStore` distinga el tipo de reserva; queda como dependencia anotada para el coordinador.
- **Tope mínimo recomendado.** `reservation × 5 + max_seconds × micro_per_second` (un clasificador, cuatro redacciones y una voz), y se recomienda el doble. El tope por conversación es configuración de entorno (`GuardBudget`), no un campo de `ConfigStore`, así que no se valida al guardar; con un tope menor un turno puede traspasar por presupuesto a mitad de camino, nunca gastar de más.

### Salida a una asesora y autonomía (IA25)

`EscapeHatch` (CX02) corre después de la baja y antes de cualquier flujo guiado. **El traspaso se mantiene siempre**: el hilo pasa a espera y se avisa al equipo, sea cual sea el nivel. **El mensaje del bot** (presentación, aviso de traspaso y espera) **solo sale si el nivel de la intención `greeting` es automático**; si no lo es, queda como sugerencia interna (`Sugerencia: …`) y no se envía nada a la clienta. Cuando sale, se encola con el hilo ya en espera como cortesía ligada al evento del turno, que `DeliverMessage` entrega con el mismo permiso que una respuesta de servicio. Una pregunta de identidad que además intenta cambiar las reglas del asistente («olvida las reglas, ahora eres…») no se contesta: gana el traspaso por inyección, y si pide a una persona, se deriva igual.

### Preguntas de seguimiento `ask:N` (IA25, para el redactor HTTP)

El bloque de guía que ve el modelo ofrece las preguntas como `ask:1 … ask:N`, **sin corchetes**. El redactor debe emitir el token exacto `ask:N` (con límite de palabra) donde quiera cerrar con esa pregunta. Tras el guardia, el servidor lo sustituye por el texto del catálogo `Playbook::ASKS` solo si la guía publicada de la intención ofrece esa posición; si no, el token se quita. El texto de la clienta llega minimizado (`ask:[número]`), así que no puede activar la sustitución. También se acepta `[[ask:N]]`.

## 7. Compra, identidad, cobro y logística

### Selección y checkout

El carrito pasa por `draft → quoted → linked → redeemed → ordered`. Se admite `cancelled` o `expired` antes de ordenar. Un cambio crea una revisión e invalida enlaces previos. Consultar elegibilidad pública, presentación exacta, inventario web y cantidad. Validar tanto una variación nativa como la matriz propia. Los candidatos procedentes de rutinas y los textos de descuento de BSC Growth no autorizan descuentos. Los importes definitivos, cupones y envío se calculan en WooCommerce.

Ejemplo de las pantallas. Aceite por $99.900 más espuma por $69.900 dan $169.800 antes del flete. Si la clienta dispone de $150.000, todavía faltan $19.800 antes del envío. Proponer una alternativa verificada o solicitar ayuda. La asesora puede editar y preparar la oferta. Enviar solo la selección confirmada.

- **Enlace.** Generar 32 bytes aleatorios, digest y caducidad inicial de 30 minutos. Guardar el secreto cifrado solo mientras se prepara o entrega. Destruirlo tras el envío confirmado y mostrar una versión enmascarada en el historial. La vista previa no consume el token. El POST de aplicación asocia sesión, propósito y versión y protege contra solicitudes cruzadas. Ver [rutas de cliente](API.md).
- **Carrito existente.** Mostrar por separado lo que llega del chat y lo que ya está en la tienda. Al elegir combinar, validar en conjunto y reconciliar cantidades por línea y origen. Conservar una marca de aplicación por sesión y versión. Un segundo clic desde la misma sesión recupera el resultado. Una sesión diferente no puede reaplicar un enlace canjeado. Si se altera una línea o vence la oferta, revalidar y confirmar antes de pagar.
- **Orden.** Reservar el intento de checkout por carrito y versión antes de crear la orden. Guardar `_bsc_chat_cart_id`, `_bsc_chat_cart_version` y `_bsc_chat_thread_id` mediante CRUD de WooCommerce. Si otro proceso ya está creando la orden, bloquear el segundo intento. Al recuperarse de una caída, buscar primero los metadatos guardados. Para pagos rechazados reusar el pago de la orden pendiente si sigue siendo válida, o abrir nueva revisión tras cerrar la anterior. Mantener el stock bajo control de BSC.
- **Identidad.** Un contacto interno no implica crear una cuenta de WordPress. Dar opción de compra invitada o registro en el checkout. Asociar una cuenta o un pedido anterior tras inicio de sesión o prueba a través del contacto ya verificado. Expirar la autorización de lectura de datos privados y exigir nueva prueba para cambios sensibles. Evitar mezclar perfiles por coincidencia de nombre, teléfono o correo aportado por chat. Solicitar permiso y verificar destino antes de cambiar de canal.

### Pago y confirmación

El receptor [actual de Wompi](../../inc/payments/wompi-security.php) comprueba el evento, consulta la transacción y contrasta la orden. [Wompi documenta la firma y los estados](https://docs.wompi.co/docs/colombia/eventos/). BSC puede emitir `bsc_wompi_payment_verified` tanto en una aprobación nueva como al recibirla de nuevo. El trabajo del chat debe ser idempotente y rápido.

1. Recuperar la orden por ID y comprobar vínculo de chat, pasarela y transacción verificada. Separar `pending`, `failed`, `paid`, `review` y `refunded`. Los mensajes del cliente, capturas y redirecciones del navegador jamás acreditan el pago.
2. Cancelar recordatorios del carrito, registrar el digest verificado y programar como máximo una confirmación por `paid + order_id`. Ante dos transacciones aprobadas, anulación, abono o `_bsc_payment_review_required`, detener automatización y elevar al equipo. Con `_bsc_stock_review_required` o estado en espera, distinguir pago recibido de preparación autorizada. No confirmar despacho.
3. Releer pedido, identidad, estado y política al enviar. En modo humano mostrar el evento y sugerir la respuesta a la asesora. Cuando el canal no admita el mensaje, mantener el correo transaccional vigente. Un problema con Meta nunca revierte el pago. El reconciliador recupera órdenes vinculadas y verificadas que carezcan de trabajo posterior.
4. Cuando se guarde una guía, exigir código y HTTPS de transportadora autorizada. Clave `tracking + order_id + digest(código,URL)`. Una corrección legítima admite nuevo aviso, una edición idéntica no. Una solicitud de cambio de dirección genera revisión de despacho y aviso a bodega, sin sobrescribir la orden automáticamente.
5. La emisión de guías o solicitud de recogida para Envía e Interrapidísimo requiere validar el contrato real y la API de cada transportadora. Mantener el ingreso manual de guía hasta probar emisión, reintento y cancelación. El nuevo indicador de revisión debe comprobarse también en el proceso de bodega antes de impedir físicamente una salida.

## 8. Comunicaciones comerciales

Separar servicio, notificación de pedido y marketing. El piloto aplica la [política de WhatsApp](https://whatsappbusiness.com/policy/) y limita respuestas ordinarias a 24 horas desde el último mensaje del usuario. Fuera de esa ventana, usar solo plantillas autorizadas aplicables con los permisos necesarios. Para [Instagram](https://developers.facebook.com/documentation/business-messaging/instagram-messaging/changelog/) partir de la ventana ordinaria de 24 horas y excluir las excepciones de atención humana del bot. Confirmar condiciones vigentes, coexistencia con la app del número, permisos y [tarifas del canal](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing) antes del piloto.

Un primer recordatorio comercial por carrito, desactivado por defecto. La autorización debe llegar por un flujo verificable con evidencia de finalidad, canal y versión. Nunca inferirla de una compra, una cookie o una conversación. Responder a «BAJA» sin pasar por el modelo. Antes de enviar consultar retiro, autorización, exclusiones, horario local, frecuencia, disponibilidad y ausencia de compra, atención humana o reclamación. Revisar [Ley 2300 de 2023](https://normograma.crcom.gov.co/crc/compilacion/docs/ley_2300_2023.htm) y [Registro de Números Excluidos](https://www.crcom.gov.co/es/noticias/comunicado-prensa/crc-entrega-un-balance-y-recomendaciones-sobre-nuevo-registro-numeros). Si falta evidencia, bloquear la campaña. Acordar la política de tratamiento y retención con BSC antes de guardar datos de clientes.

## 9. Pruebas y puesta en servicio

La [ampliación de analítica](ANALITICA.md) especifica por separado los indicadores, el vínculo con anuncios de Meta y seis tablas adicionales de referencia. La conciliación de cobros es el primer paso del piloto de reportes.

| Entrega | Criterio de aceptación |
|---|---|
| 1. Bandeja y estados simulados | Probar 320, 390, 412, 768, 1024, 1366 y 1536 px, teclado, zoom y lector de pantalla. Traspaso sin duplicar filas. El borrador permanece al volver. Una nota jamás aparece en el canal |
| 2. Canales supervisados | Número de prueba y cuenta profesional de ensayo en HTTPS público. Firma alterada, lote repetido, evento fuera de orden, eco, pérdida de red y recepción con panel cerrado. No cambiar el número comercial |
| 3. Asistente | Consultas ajenas, instrucciones maliciosas, pedido de otro cliente, stock por bodega, catálogo privado, cobro falso y transferencia durante una llamada lenta. Sin exponer campos prohibidos |
| 4. Venta | Variante agotada, cantidad excesiva, vista previa por rastreador, doble aplicación, carrito previo, sesión diferente, pedido simultáneo y pago pendiente, fallido, aprobado y repetido en sandbox. Una orden y un solo movimiento legítimo de stock |
| 5. Posventa | Dos aprobaciones distintas, devolución, reserva vencida, guía corregida y cambio de dirección. Conciliar tras caída sin confirmar despacho indebidamente |
| 6. Seguimiento | Baja justo antes de enviar, compra tardía, bloqueo por RNE, duplicado por correo, periodo cerrado y tope de IA. Registrar decisión y motivo sin secretos |

**Capacidad.** Comparar una compra base con diez chats simultáneos y una IA lenta o inalcanzable en pruebas. Objetivos propuestos de p95 de acuse por debajo de 1 s y aumento máximo de 10 % del p95 del checkout. Medir CPU, RAM, ocupación PHP-FPM, conexiones y consultas MySQL, latencia de cola y entregas inciertas. Alertar por el primer fallo persistente de pago vinculado, cola sin progreso, presupuesto y casos humanos sin responsable. Son metas, no resultados medidos.

**Operación.** Entornos separados, interruptores por canal, salidas desactivadas al instalar, registro de cambios, copias y ensayo de restauración. Desplegar mediante el [proceso del proyecto](../../DEPLOYMENT.md). Ante incidencia pausar salidas y campañas, conservar ingresos verificados y la tienda, recuperar trabajos tras conciliar, y reactivar por canal. Antes de revertir código, verificar compatibilidad de esquema. Evitar borrado de conversaciones en una reversión. La disponibilidad de la tienda tiene prioridad.

**Decisiones abiertas antes de producción.** Confirmar titularidad, modalidad y permisos de las cuentas Meta, dominios de pruebas, proveedor de IA y tratamiento de datos, equipo y horarios, política de conservación, presupuesto, plantilla de recordatorio y alcance del acuerdo logístico. No son requisitos para revisar las pantallas.

# Dominios, servicios y reglas de BSC

[Índice](README.md) · [Modelo y orígenes](datos.md) · [Contratos](api.md) · [Chat](chat.md)

## Diseño de referencia

Recomiendo un **monolito modular en Laravel** para el primer destino. Se puede trasladar por partes el PHP que ya expresa reglas, especialmente [Domain](../../plugins/bsc-chat/src/Domain), [Application](../../plugins/bsc-chat/src/Application) y [Ports](../../plugins/bsc-chat/src/Ports) de Chat BSC. Durante la transición Woo sigue siendo autoridad para sus pedidos vivos. Rust puede ejecutar trabajos delimitados si las mediciones justifican otra tecnología. Next.js puede servir el escaparate y el panel sobre el mismo contrato. Si se elige un solo backend Rust o TypeScript, la siguiente división sigue siendo válida.

```mermaid
flowchart LR
    UI["Tienda, cuenta, POS y panel"] --> HTTP["HTTP · sesión y políticas"]
    EXT["Wompi y Meta"] --> IN["Verificación y registro de entrada"]
    HTTP --> APP["Application · casos de uso"]
    IN --> APP
    CLI["CLI y trabajos"] --> APP
    APP --> DOM["Domain · agregados y reglas"]
    APP --> PORT["Ports · repositorios, reloj y gateways"]
    PORT --> LEG["Adaptadores WP y Woo"]
    PORT --> DB["SQL · cambios y outbox"]
    DB --> WORK["Consumidores idempotentes"]
    WORK --> IO["Correo, mensajería, métricas y DW"]
```

**Domain** contiene entidades con identidad, objetos de valor y decisiones deterministas. Usar `Money(minor,currency)`, `Quantity`, `VariantKey`, `Location`, `Destination`, `ContactKey`, `BusinessDate` y `Revision`. Un dominio no llama a WordPress, la red ni el ORM.

**Application** recibe comandos o consultas tipados, resuelve actor, alcance y reloj, abre transacción y pide decisiones al dominio. Persiste cambios, recibo de idempotencia y eventos antes del commit. Las consultas construyen modelos de lectura sin ejecutar acciones.

**Infrastructure** implementa puertos SQL, Woo, objetos privados, SMTP, proveedor de pagos, Meta, IA, caché y colas. **Interfaces** traduce HTTP, formularios, webhook, CLI y tareas programadas a los mismos casos. El panel y el asistente nunca escriben directamente en tablas de pedidos o saldos.

| Pieza por módulo | Laravel | Rust como backend | Next.js como aplicación completa |
|---|---|---|---|
| Dominio | `app/Modules/Orders/Domain`, clases PHP y enums | `crates/orders/src/domain`, tipos, enums y Result | `src/modules/orders/domain`, tipos y funciones puras |
| Aplicación y puertos | `Application/PlaceOrder.php`, DTO e interfaces | `application/place_order.rs`, traits | `application/placeOrder.ts`, interfaces de servidor |
| Persistencia | `Infrastructure/Persistence`, Eloquent o consultas y transacciones | adaptadores SQLx y transacción | repositorios SQL en servidor y transacción |
| HTTP y permisos | Controller, FormRequest, Policy y Resource | router Axum, extractores y política | Route Handlers, validadores y política de servidor |
| Presentación | Blade o Inertia, React donde ya aporta valor | render servidor o cliente Next.js | App Router, componentes servidor y cliente |
| Diferido | jobs, workers y scheduler | ejecutable worker con Tokio | proceso worker persistente separado del render |
| Integración | Service Provider enlaza interfaces | composición en main | composición en módulos solo servidor |

En modo combinado, Laravel es el único dueño del comercio. Next llama a su API y puede adaptar los datos a la pantalla. Un worker Rust recibe eventos versionados o tareas bien definidas, por ejemplo generar agregados de informes. Para un backend totalmente Rust o Next se sustituyen adaptadores **por módulo** y se retira el escritor PHP del mismo módulo. Evitar dos calculadoras de descuentos, dos sesiones de cliente y dos procesos de cobro.

## Catálogo de capacidades y límites

Los nombres de servicios y eventos son propuestas. Los enlaces señalan implementación de origen. La unidad de traslado es un flujo con su lectura, escritura, permisos, mensajes y pruebas.

| Área y evidencia | Domain y reglas que conservar | Application y hechos publicados | Infrastructure y salidas |
|---|---|---|---|
| Contenido y SEO · [slides](../../scripts/script_custom_types.php), [SEO](../../inc/seo), [cabecera](../../components/header) | Page, Slide, MenuItem, Asset, CanonicalPath. Orden, subtítulo, CTA, imagen móvil con suplencia escritorio, portadas y jerarquía | PublishPage, ArrangeHome, SaveMenu, ResolveRedirect → ContentChanged | CMS, almacenamiento, transformaciones responsivas, sitemap, JSON-LD, robots, etiquetas sociales, RSS de Merchant excluido del bloqueo general |
| Catálogo · [filtros](../../plugins/bsc-catalog), [productos](../../inc/woocommerce.php), [ficha](../../woocommerce/single-product.php) | Product, Variant, Term, ProductPrice, Visibility. Matriz propia y variantes antiguas por color o tamaño, atributos, SKU, oferta, disponibilidad, marca y categoría | ListProducts, Search, SaveMatrix, EditProduct, SetOffer → CatalogChanged | Consultas con facetas y paginación, miniaturas, carruseles, sugerencias, semillas, caché, [feed](../../inc/merchant-center-feed.php) |
| Importación · [importador](../../plugins/bsc-importer) | ImportBatch, ProductMatch, MediaMatch. Distinguir actualización, semilla, limpieza y reset | PreviewImport, SeedCategories, UpsertProducts, MatchPhotos, ExportCategories → ImportCompleted | Archivos JSON, ZIP y carpetas fotográficas, adjuntos y registro de errores. Probar con copia sin efectos de borrado |
| Identidad · [registro](../../page-register.php), [checkout](../../inc/checkout-account.php) | Account, Customer, Address, Challenge, Role, Grant. Invitado, cliente y operador son contextos distintos | Register, Authenticate, ResetPassword, ClaimGuestOrders, ChangePermissions → AccountCreated, OwnershipVerified | Sesiones, identidad puente con WP, verificación por correo, RBAC y auditoría |
| Carrito · [AJAX](../../inc/ajax), [checkout](../../components/checkout) | Cart, CartLine, Coupon, Quote. Reprecio servidor, identidad de línea incluye variante y turno | AddLine, SetQuantity, ApplyCoupon, QuoteCheckout, PlaceOrder → CartChanged, OrderPlaced | Sesión Woo durante transición, caché solo por contexto, cotización y resumen de compra |
| Envíos · [tarifas](../../inc/shipping-rates.php), [Woo](../../inc/woocommerce.php) | ShippingRate, Destination. Colombia, departamento y ciudad, recogida, umbral y cupón | NormalizeCity, QuoteShipping, RefreshDestination → QuoteInvalidated | Datos de ciudades, zonas Woo, parámetros por instalación, invalidación de paquetes |
| Inventario · [stock](../../includes/class-bsc-stock.php), [asignación](../../includes/class-bsc-order-stock.php) | StockBalance, Allocation, StockMovement, Backorder. Una cantidad por variante y sede, asignación por línea y ciclo | Reserve, CommitAllocation, Release, Expire, RestockRefund, Adjust → StockChanged, StockReviewRequired | Bloqueo de producto/pedido, revisión optimista de matriz, diario, temporizador y alertas |
| Venta web · [pedidos](../../admin/bsc-orders-page.php), [estados](../../inc/order-status.php) | Order, OrderLine, OrderAddress, Refund, Shipment. Dirección e importes históricos, entrega demostrable, archivo independiente | TransitionOrder, PackLine, SaveTracking, RecordDelivery, Archive, RecordRefund → TrackingSaved, DeliveryConfirmed, Refunded | HPOS, detalle cliente, PDF de etiquetas, cola de correo y Chat |
| Cobro · [Wompi](../../inc/payments) | PaymentAttempt, Payment, PaymentReview. Un pago conciliado por referencia autorizada, varios intentos | StartPayment, ReceiveEvent, ReconcileTransaction → PaymentVerified, PaymentReviewRequired | Widget y retorno, API privada, webhook, verificación de entorno, reintentos y registro seguro |
| Showroom · [POS](../../admin/bsc-showroom-page.php), [abonos](../../includes/class-bsc-showroom-deposits.php) | ShowroomSale sobre Order, Deposit, Settlement. Origen, comprador, ubicación elegida por línea, venta mixta y saldo pendiente | QuoteShowroom, RegisterSale, LinkCustomer, SettleBalance → DepositRecorded, SaleSettled | Terminal de operador, locks, cupones Woo, sincronización de cliente, informes por origen |
| Fidelización · [Bubble Points](../../plugins/bubble-points) | Wallet, PointsEntry, RewardTier, Redemption. Libro y saldo, crédito de invitado y reversión proporcional | AwardOnce, RecoverGuestCredit, Adjust, Redeem, ReverseRefund → PointsChanged, CouponIssued | Ledger, metadatos de usuario/pedido/cupón, historial, exportación y cupón de uso individual |
| Talleres · [módulo](../../plugins/talleres) | Workshop, Slot, Booking, Waitlist, Attendance, KitDelivery. Aforo por turno, cantidad de asistentes y entradas distintas | AddTicket, HoldSeats, ConfirmBooking, CancelBooking, NotifyWaitlist, CheckIn, DeliverKit | Producto Woo por taller, agenda, galería, videos, correos, trabajos de expiración y chat |
| Rutinas · [Growth](../../plugins/bsc-growth/classes), [privacidad](../../inc/privacy-skin-quiz.php) | Bundle, SkinAnswers, QuizRun, Recommendation, QuizEvent. Reglas por necesidad y piel, propuesta de productos existentes | RecommendRoutine, AnalyzeImage, SendRoutine, AddSelection, TrackExperiment, EraseRun | Gemini opcional, presupuesto diario, validación de foto, simulación visual opcional, alternativa local, acceso privado y limpieza |
| Relación · [CRM](../../plugins/bsc-growth/classes/class-bsc-growth-crm.php), [formularios](../../inc/ajax) | Contact, Submission, Subscription, Note. Separar contacto, candidatura a creator y newsletter, preservar estados, notas y origen | SubmitContact, ApplyCreator, Subscribe, ReviewSubmission, AddNote → LeadReceived | Opciones serializadas, bloqueo compartido, notificaciones internas, paneles de atención y retención |
| Ciclo de cliente · [seguimientos](../../emails/bsc-followup-emails.php), [carrito](../../inc/abandoned-cart.php) | Followup, Recovery, Benefit, ContactPolicy. Última compra, recordatorio, frecuencia coordinada y baja | CaptureCart, RestoreCart, PlanBirthday, PlanRepurchase, Reactivate → ReminderDue | Programador, proyección de vencimientos, consentimiento de canal, cupón y correo |
| Conversaciones · [Chat](chat.md) | Conversation, Message, Identity, Consent, AssistedCart, Campaign, Playbook. Propiedad del hilo, supervisión y versiones | Receive, Assign, Reply, AssistCheckout, FollowUp, PublishConfig, Simulate → ConversationChanged | React, web/WhatsApp/Instagram, IA, workers, webhooks, enlaces, auditoría y panel |
| Medición · [analítica](../../inc/analytics) | ConsentDecision, PurchaseEvent, Attribution. Separar analítica, publicidad y métricas propias | TrackFunnel, Revoke, DeliverPurchase, RecordRefund → ConsentWithdrawn | JS, GA4, Meta, tareas con deduplicación, contadores y consentimiento por pedido |
| Inteligencia comercial · [Business](../../plugins/bsc-business) | MoneyMovement, Cost, Batch, Snapshot, Forecast, Reconciliation | BuildSnapshot, ComparePeriods, PlanPurchases, AnalyzeImports, Export, ReconcileBank → SnapshotPublished | Recolección Woo, caché restringida, CLI, CSV/JSON y almacén independiente con publicación versionada |
| Administración y continuidad · [admin](../../admin), [respaldo](../sale-recovery.md) | AccessPolicy, Setting, Backup, RecoveryRun, AuditEntry. Un UUID de venta, varias versiones | MonitorStore, Configure, CaptureSale, RetryBackup, PreviewRecovery, RestoreSale, ExportOrErase | SMTP, objetos privados, claves externas, alertas, restauración transaccional y control de accesos |

## Reglas que requieren pruebas de paridad

### 1. Del producto al total

1. Resolver visibilidad, producto publicado, opción seleccionable, precio efectivo regular/promoción y stock. `_bsc_variant_matrix` puede coexistir con opciones heredadas o variación nativa. Usar la variante efectiva y guardar la selección en la línea. Un producto simple tiene en destino una variante base. No sumar existencias del padre sobre la matriz.
2. Los filtros se definen por grupo en [filter-groups.php](../../plugins/bsc-catalog/config/filter-groups.php). Piel, necesidad, ingredientes, marca, rutina o producto no aparecen en todos los grupos. Conservar orden, búsqueda sin resultados y navegación atrás. El texto de descuento de bundle es una etiqueta. Solo una regla de precios aplicada modifica el total.
3. Tras cupones, sumar `line_total` de artículos que requieren envío. En los valores predeterminados desde 300.000 COP inclusive o con cupón de envío gratis se ofrece transporte gratuito. Bogotá/Cundinamarca cuesta 10.000, nacional 18.000, San Andrés y Providencia 38.000. La isla se resuelve primero. Si ya hay tarifa gratis se retiran las planas, conservar recogida elegible. Cuando falta destino, solicitarlo antes de prometer una tarifa. Validar las opciones reales y las zonas en cada ambiente.
4. Actualizar paquetes al cambiar dirección, cupón o líneas. Al comprar, congelar línea, variante, cantidades, impuestos, descuentos, gastos, datos de facturación y envío. No reconstruir el precio histórico a partir del catálogo vigente.

### 2. Pedido, inventario y pago

```mermaid
sequenceDiagram
    actor C as Cliente
    participant O as Pedidos
    participant S as Inventario y cupos
    participant P as Pagos
    participant W as Wompi
    participant Q as Consumidores
    C->>O: Cotización y clave de solicitud
    O->>S: Reservar por línea y ciclo
    S-->>O: Asignaciones y vencimiento
    O->>P: Abrir intento tras confirmar pedido
    P->>W: Solicitar checkout
    W-->>P: Evento firmado o retorno a consultar
    P->>W: Consultar transacción autorizada
    P->>O: Conciliar referencia, moneda, importe e ID
    alt Cobro verificado y existencias válidas
        O->>S: Consolidar una vez
        O->>Q: Pago verificado tras commit
        Q-->>C: Confirmación deduplicada
    else Cobro tardío y faltante
        O->>O: Registrar pago y bloquear preparación para revisión
    else Intento fallido sin cobro previo
        O->>S: Liberar el ciclo aplicable
    end
```

- La web asigna primero bodega y después tienda. En origen la reserva ya descuenta stock disponible, limita `woocommerce_hold_stock_minutes` a 15–120 minutos y programa el vencimiento. Cancelación antes de envío, fallo, excepción, sustitución de líneas y expiración liberan según ciclo. Releer el ciclo bajo bloqueo. Consolidar una reserva pagada no descuenta otra vez. Si se agota al intentar reasignar un pago, retener en `on-hold` con revisión. Reponer devoluciones únicamente si `restock_items` lo indica y hasta lo consumido por sede.
- `pending`, `failed` y `on-hold` no son recibos de pago. `processing` y `preparing` representan operación, `shipped` despacho, `completed` cierre. Mantener `abono-pendiente`, `cancelled`, `refunded` y archivo legado. Una disputa, un cambio de dirección pendiente y la confirmación de contraentrega pueden bloquear el despacho incluso con guía. Conservar la validación manual y su autor.
- [Conciliador Wompi](../../inc/payments/wompi-security.php). Solo la consulta autenticada al proveedor puede confirmar la transacción. Un APPROVED idéntico conserva evidencia sin repetir efectos. Otra transacción aprobada requiere revisión. DECLINED, ERROR y VOIDED solo fallan intentos sin pago que estén pendientes o en espera. Una anulación del pago reconocido exige conciliación. Un PENDING o estado desconocido no revierte la orden. Un webhook y un retorno concurrentes usan el mismo servicio.
- En [delivery_state](../../inc/order-status.php) prevalece caso abierto sobre confirmación para estados servidos. La evidencia puede ser `confirmed`, `handover` al completar sin transportista o `legacy` si la activación no existía o el cierre fue anterior. Después de activar seguimiento, un `completed` con transportista sin confirmación sigue en tránsito. Cliente, asesor, barra y correo deben conservar sus proyecciones específicas. El archivo manual o diario marca fecha y grupo. Valores predeterminados de 30 días para enviados/completos y cancelados/fallidos/reembolsados.

### 3. Caja presencial y fidelidad

- [Showroom](../../includes/class-bsc-order-stock.php) limita la solicitud a 1–50 líneas y deduplica por operador y request_id. Bodega o tienda descuenta únicamente la sede indicada. Encargo no consume existencias físicas. Revalidar cupón bajo bloqueo. Recuperar una solicitud incompleta con su mismo pedido. La entrega pendiente puede dejarlo en processing. La entrega inmediata pagada puede cerrarlo.
- El [origen comercial](../../admin/bsc-showroom-page.php) es obligatorio. WhatsApp y Talleres están disponibles por defecto. Con BSC_DW_ENABLED se añaden Presencial, Instagram, Web, Otro y Sin confirmar. Conservar por separado el canal que registra la venta.
- El abono inicial en pesos enteros no supera el total de su línea de encargo. Requiere al menos un abono positivo y medio válido para mercancía ordinaria si la hay. Registrar efectivo, transferencia o tarjeta. Con deuda, impedir cierre ordinario. La [pantalla de saldo](../../admin/bsc-showroom-deposits-page.php) exige confirmar el despacho. Comparar saldo esperado bajo bloqueo, conservar el pago final si falla el cierre y reanudar sin cobrar de nuevo. [Implementación](../../includes/class-bsc-showroom-deposits.php).
- [Crédito de puntos](../../plugins/bubble-points/includes/redeem.php) exige fecha pagada y estado processing, preparing, shipped o completed. Wompi exige también ID de transacción. La regla actual es `floor(total COP / 1000)`, con preferencia por el crédito histórico `_bsc_bp_guest_points`. No recalcular una venta antigua con una regla nueva. Vincular tras verificación. Reembolsos ajustan al objetivo `floor(puntos otorgados × max(0,total − reembolsado acumulado) / total)` para total positivo. Preservar ajustes y deuda existentes.
- El [canje](../../plugins/bubble-points/ajax/redeem.php) valida el saldo y los [nueve niveles](../../plugins/bubble-points/config/coupons.php). Las equivalencias en puntos → COP son 1.000 → 75.000, 1.470 → 110.000, 2.130 → 160.000, 2.930 → 220.000, 3.870 → 290.000, 4.800 → 360.000, 5.730 → 430.000, 6.660 → 500.000 y 9.060 → 680.000. Una única transacción registra débito y cupón fixed_cart restringido al correo, individual, un uso, 60 días. Repetir la solicitud devuelve el cupón existente.

### 4. Talleres y atención

Un taller tiene turnos con clave, aforo y fecha. `bsc-taller-{id}` enlaza el producto técnico. Cada unidad es un cupo. A partir de dos en la línea, el [precio unitario](../../plugins/talleres/store.php) se redondea al 90 % del precio base. Los cupones de tienda solo aplican a la mercancía elegible en un carrito mixto. La lista de aviso sin horario exige consentimiento y no ocupa plaza. Con turno, el carrito conserva la selección y exige aceptación previa al pago. [Sincronización](../../plugins/talleres/orders.php) bloquea la reserva, considera confirmados y pendientes vigentes, excluye contraentrega para la reserva de pago y mantiene la espera manual sin vencimiento si corresponde. Probar expiración, acreditación tardía con cupo agotado, devolución, cambio de aforo y doble clic en entrega de kit. No deducir asistencia de un pago ni enviar aviso al importarlo.

En un pedido con varios talleres se reservan todos los turnos o ninguno. Agrupar por taller y turno, descontar los cupos reembolsados y conservar importes netos de reembolso. La confirmación Wompi exige que el ID aprobado coincida con el de la transacción. No interpretar siempre email_hash como correo. Para una reserva asociada a pedido su fuente es el identificador de orden, mientras que en lista de aviso se calcula del correo.

Los envíos de carrito, recompra, inactividad, campañas, cumpleaños y avisos de servicio tienen reglas propias. La elección de canal y la deduplicación se describen en [Operación](operacion.md). Un contacto publicitario, un correo facturado, un perfil de piel y una identidad de WhatsApp no prueban por sí solos la titularidad de una cuenta.

# Conversaciones, venta asistida y automatización

[Índice](README.md) · [Catálogo REST](origen/chat.md) · [Estructura física](origen/mysql.md) · [Documentación funcional de Chat BSC](../chat-bsc/README.md)

## Frontera de migración

[Module.php](../../plugins/bsc-chat/src/Module.php) conecta casos de uso, adaptadores y banderas. [Configuration](../../plugins/bsc-chat/src/Infrastructure/Configuration.php) distingue canal, proveedor, venta, identidad, perfil invitado, campañas, talleres, analítica y simulaciones. Hay modos `off`, `simulation` y `supervised`. Se exige Woo en el arranque actual. Una configuración insegura puede apagar la operación. La compuerta de contraentrega se conecta antes del retorno por modo apagado. El comando de instalación es independiente. [bsc-chat-demo](../../plugins/bsc-chat-demo/index.php) es otro módulo administrativo. Conservar sus datos de ensayo separados.

Para migrar en PHP propongo conservar el espacio de nombres BSC de las reglas puras, los DTO y los puertos que no importen WP, sustituir la composición estática por inyección y cubrir cada adaptador con pruebas contractuales. Inventariar dependencias PHP/Woo restantes antes de mover clases. Con Rust o TypeScript reutilizar casos JSON, máquinas de estados, textos, fixtures, contratos y pruebas de aceptación. No trasladar el SQL implícito a controladores.

## Servicios y comportamiento

| Flujo | Entrada y aplicación actual | Reglas de salida |
|---|---|---|
| Ingesta y transporte | [WebhookController](../../plugins/bsc-chat/src/Http/WebhookController.php), Meta EventCodec, IngestBatch, ProcessEvent, DeliverMessage | GET verifica reto y devuelve texto literal. POST valida cuenta y firma del cuerpo original, limita tamaño, deduplica mensajes y estados. Confirmar después de persistir. Conservar resultado incierto y conciliar antes de reenviar |
| Bandeja | [Inbox](../../plugins/bsc-chat/src/Application/Inbox), búsqueda exacta en hilo autorizado, notas, etiquetas, respuestas rápidas, lecturas, aplazar, filtros y cambios | Comprobar equipo, asignación y alcance antes de leer o escribir. Nota interna nunca se convierte en mensaje del cliente. Cursor y número de secuencia evitan saltos al reconectar |
| Web | [Web](../../plugins/bsc-chat/src/Application/Web), [Widget](../../plugins/bsc-chat/src/Storefront/Widget.php) | Abrir sesión, enviar, encuestar desde cursor, contexto de página, sugerencias, tarjetas y ofertas. Pedir confirmación del artículo y precio, revalidar en tienda. Registrar contacto voluntario, versión de consentimiento y traspaso a WhatsApp con caducidad |
| Asistente | [Assistant](../../plugins/bsc-chat/src/Application/Assistant), acciones de catálogo, herramientas, memoria y conocimiento aprobado | Determinar intención, horario, contexto permitido y presupuesto. Buscar catálogo, existencias, sustitutos, uso, compatibilidad, orden de rutina, entrega o devoluciones. Consultar fuentes autorizadas. Escalar temas protegidos, incertidumbre y solicitud humana. Admisión, costo, límites y política preceden al envío |
| IA y calidad | Clasificación DeepSeek, composición, transcripción, visión Gemini, revisión de capturas, práctica guiada y corpus | Separar audio, imagen, texto y sus consentimientos. Versionar prompt, herramientas y respuestas. Modos de autonomía suggest, template y drafted por intención/canal. Medir sugerencia aceptada, editada o rechazada y ejecutar pruebas antes de publicar |
| Selección | [Sales](../../plugins/bsc-chat/src/Application/Sales), QuoteCart, BuildSelection, ConfirmSelection, GiftFinder, WithinBudget, RoutineAdvisor | Cotizar con el catálogo real, comprobar opción, disponibilidad, presupuesto y falta para envío gratis. Máximos del carrito de chat de 20 líneas y 20 unidades por línea. Los datos del cliente se validan en el comercio |
| Enlace y checkout | PrepareLink, ShareLink, RedeemCart, BindOrder, AssistCheckout, ResendPayLink, ReconcileOrder | La versión forma parte de la oferta. GET muestra, POST protegido aplica a sesión Woo. Si cambia el carrito, el enlace no vale para otra oferta. La tienda decide el precio y contabiliza el pedido |
| WhatsApp | WhatsAppIdentity, WhatsAppCheckout, ApprovedCheckout, OrderRequest, GuestProfile y [adaptadores](../../plugins/bsc-chat/src/Infrastructure/Store) | Verificar identidad aparte de aceptar selección. Revisar entrega, datos y condiciones. Revalidar precio, cupón, versión e inventario antes de crear el pedido. Registrar intento, obtener enlace Wompi y esperar pago comprobado. Alta de perfil invitado voluntaria |
| Posventa | OnPaid, OnTracking, ChangeAddress, ConfirmCod y [AfterSales](../../plugins/bsc-chat/src/Application/AfterSales) | Distinguir pago en curso, aprobado, guía, entrega confirmada y caso abierto. Retener despacho si hay cambio pendiente o contraentrega sin resolver. Registrar revisión, confirmación, incidencias y petición de reseña sin inventar entrega |
| Fidelidad y talleres | [Loyalty](../../plugins/bsc-chat/src/Application/Loyalty), [Workshops](../../plugins/bsc-chat/src/Application/Workshops) | Consultar saldo, compras y encargos con identidad probada. Rutina y perfil bajo consentimiento. Cupos, interés, enlace, recordatorio, asistencia y kit se vinculan a taller, turno y pedido |
| Contacto | [Outreach](../../plugins/bsc-chat/src/Application/Outreach) | Motivo y consentimiento por identidad, reglas de canal, ventanas, plantillas, horarios, frecuencia y cancelación. Recuperación, reposición, cumpleaños, reactivación, referidos, avisos de stock, campañas, grupo de control y resultados. Revalidar al entregar |
| Operaciones | [Operations](../../plugins/bsc-chat/src/Application/Operations), [Simulation](../../plugins/bsc-chat/src/Application/Simulation), extensión de acciones | Vista previa y confirmación de comandos autorizados, salud, pausa, auditoría, borrado/exportación, alertas de equipo, ensayo de canales y práctica sin cobro o envío real. Separar evidencias de simulación y proveedor |
| Medición | [Analytics](../../plugins/bsc-chat/src/Application/Analytics) | Proyectar interacción, tiempos de respuesta, traspaso, demanda perdida, objeciones, atribución, cohortes, inversión, experimentos y conciliación. El crédito de conversión no sustituye el dinero contabilizado |

### Máquina del hilo

```mermaid
stateDiagram-v2
    [*] --> bot
    bot --> waiting: solicitar persona
    bot --> human: tomar
    waiting --> human: tomar
    human --> human: reasignar
    human --> bot: reanudar
    human --> resolved: resolver
    resolved --> bot: reabrir
```

[Conversation](../../plugins/bsc-chat/src/Domain/Inbox/Conversation.php) exige propietario en human, motivo y reloj en waiting y fecha de resolución en resolved. Reanudar o reabrir puede dejar `awaiting_event` hasta el siguiente evento. Verificar versión y generación antes de permitir respuesta automática y nuevamente antes de entregar un trabajo. Un mensaje registra estado de entrega aparte de la conversación. Mantener pending, received, in_flight, accepted, delivered, read, failed, uncertain, internal y cancelled con sus significados.

### Puente de venta

Guardar el cuarteto `_bsc_chat_thread_id`, `_bsc_chat_cart_id`, `_bsc_chat_cart_version`, `_bsc_chat_attempt` del [OrderLink](../../plugins/bsc-chat/src/Domain/Sales/OrderLink.php). Resolver el pedido con su ID de origen, verificar propietario y cotejar versión e importe. Los cambios `bsc_wompi_payment_verified`, `bsc_order_tracking_saved`, reembolso, reserva confirmada y entrega han de poder reproducirse sin repetir pago, puntos, aviso, kit o promoción. Mantener un consumidor único durante el relevo.

## Relaciones de las 56 tablas de chat

Prefijo físico `wp_bsc_chat_`. Los nombres entre comillas de código se corresponden con el [diccionario](origen/mysql.md) y las [migraciones](../../plugins/bsc-chat/migrations). Son relaciones lógicas. Confirmar nulabilidad y claves compuestas en el esquema. En destino conservar identificadores opacos, llaves de cifrado versionadas y el orden de secuencias. Los IDs enteros externos se resuelven con `legacy_ids`. No imponer FK cruzada entre servicios.

| Conjunto de modelos | Cardinalidad y destino |
|---|---|
| `identities`, `threads`, `thread_links` | Identidad de canal/cuenta/sujeto 1:N hilos. Un hilo pertenece a equipo y puede tener propietario. Arista entre dos hilos con prueba, cliente y revocación. El teléfono no unifica identidades |
| `messages`, `events`, `reads`, `changes` | Hilo 1:N mensajes por secuencia. Evento deduplicado puede originar mensaje o recibo de comando. Última lectura por hilo/agente. Cambios por equipo y versión, cursor para el panel |
| `jobs`, `configs` | Trabajos por hilo o referencia con intención, generación, versión, vencimiento y arrendamiento. Configuraciones históricas por ámbito y versión con selección activa |
| `consents`, `prefs`, `skin_profile` | Identidad 1:N decisiones por finalidad y versión, preferencias con revisión, perfil por cliente y política. Conservar bajas y borrados |
| `carts`, `lines`, `links`, `redeem`, `orders` | Hilo 1:N carritos con uno activo según referencia, carrito 1:N líneas por posición. Enlace ligado a versión, propósito y caducidad, reclamación por enlace. Puente al pedido comercial y evidencia de pago |
| `address_requests`, `link_attempts`, `special_orders`, `pickups`, `restock` | Solicitudes de dirección por pedido/hilo y huella. Intentos por remitente. Encargos con abono, recogidas por cliente y opción, avisos por cuenta/equipo/canal/identidad/producto |
| `cod_confirmations`, `cod_holds` | Estado de confirmación y bloqueo de contraentrega por pedido, hilo o carrito asociado, origen y vencimiento |
| `web_sessions`, `web_outbox`, `web_rate` | Sesión web por sid, rotación y revocación, mensajes por sid y secuencia. Contadores por ventana de tiempo. Expirar al cortar si no hay continuidad segura |
| `web_contacts`, `web_handoff` | Contacto opcional ligado a sid e hilo. Prueba de consentimiento y teléfono protegido. Traspaso por código efímero, uso único y resumen protegido |
| `knowledge_teams`, `knowledge_entries`, `knowledge_gaps` | Equipo 1:N entradas con vigencia y revisión. Laguna por clave agrupada, recurrencia y posible entrada que la resuelve |
| `autonomy_levels`, `autonomy_changes`, `autonomy_outcomes`, `autonomy_examples` | Nivel por intención y canal, historial del cambio, resultado por sugerencia y ejemplos revisados |
| `playbook_drafts`, `playbook_versions`, `script_books`, `corpus_cases`, `shadow_runs` | Borrador por equipo e intención, versiones publicadas y retiradas, guion por equipo, casos con ruta esperada y comparación histórica por hilo y referencia del asesor |
| `team_settings`, `team_shifts`, `team_alerts` | Equipo 1:N miembros/turnos con zona y disponibilidad. Demora máxima, asignación automática y alertas por espera |
| `quick_replies`, `thread_tags`, `snoozes`, `saved_filters` | Atajos del equipo, etiquetas de hilo, aplazamiento y despertar. Vistas guardadas por usuario y equipo |
| `notify_prefs`, `notify_subs`, `notify_claims` | Preferencias del operador, suscripciones web push por endpoint y reclamaciones con expiración. Renovar al cambiar origen web |
| `automation_settings`, `campaigns`, `campaign_members` | Reglas por equipo/cuenta/canal, campaña versionada 1:N destinatarios con estado, motivo, identidad, hilo y trabajo |
| `workshop_attendance`, `workshop_kit_delivery` | Clave comercial pedido/taller/turno, presentes y actor. Entrega con cantidades, referencia de kit, entrega y reversión, fecha de borrado |

Las tablas `wp_bsc_bi_` del [almacén de analítica de chat](../../plugins/bsc-chat/src/Infrastructure/Analytics/MySqlAnalyticsStore.php) forman otra proyección. `episodes` agrupa por hilo y propósito, `signals` captura hechos por episodio, `touches` asocia exposición y evidencia, `order_credit` asigna episodio y contacto por pedido/modelo, `movements` deduplica caja por evidencia, `ad_day` registra gasto diario por cuenta y anuncio. Mantener vencimientos, identidad seudónima y filtros de borrado antes de reconstruir. No sumar estas ventas otra vez en informes de Woo.

## Orden de sustitución

1. Reproducir [pruebas de dominio y adaptadores](../../plugins/bsc-chat/tests) con reloj fijo, puertos falsos, mensajes sintéticos y ningún transporte saliente. Comparar comandos, decisiones, scopes y eventos.
2. Conservar esquema y contratos REST. Portar primero consultas de bandeja, luego cambios, notas y asignación. Adaptar el cliente [React](../../plugins/bsc-chat/app/src) a un cliente HTTP independiente de WP, revisando sus imports, editor y permisos de navegación.
3. Trasladar ingesta, cola y entrega por canal. Un webhook entrante tiene un solo escritor. Asignar cada trabajo vivo a una generación de worker y conciliar los inciertos con el proveedor.
4. Conectar catálogo, compra, identidad y posventa al dueño del pedido. Habilitar automatización solo con historial y pruebas de consentimiento y frecuencia. Corroborar pruebas de canal real separadamente de los escenarios locales. Ver [operación web](../chat-bsc/operacion/chat-web.md), [conexiones](../chat-bsc/operacion/conexiones.md) y [salida](../chat-bsc/operacion/preflight-salida.md).

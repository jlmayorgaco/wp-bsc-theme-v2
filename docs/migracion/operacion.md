# Identidad, comunicaciones, jobs e infraestructura

[Índice](README.md) · [Eventos de origen](origen/eventos.md) · [Acciones](api.md) · [Chat](chat.md)

## Autenticación actual y transición

- [Login](../../page-login.php) publica en `wp_login_url()`. La cookie WP representa la sesión. [security-hooks](../../inc/security/security-hooks.php) limita fuera de local tras cinco fallos por IP durante 15 minutos y protege respuestas privadas. [Enrutamiento](../../inc/routing/frontend-routing.php) envía al visitante de cuenta al login salvo recuperación de contraseña y conserva el retorno de verificación de email.
- [Registro personalizado](../../page-register.php) valida nonce, campo trampa, frecuencia de cinco intentos en 15 minutos, nombre, correo único y contraseña con `strlen >= 10`. Crea customer con login por correo, inicia sesión persistente, dispara bienvenida y solicitud de verificación y redirige a la bienvenida. Conservar la distinción entre sesión iniciada y email verificado.
- [Checkout](../../inc/checkout-account.php) permite alta opcional incluso cuando la opción de Woo está apagada. Usuario y contraseña se generan y se identifica `_bsc_checkout_account`. Un correo existente ofrece login o compra invitada. La plantilla de alta incluye configuración de contraseña. No abrir una segunda cuenta al repetir checkout.
- [Compras invitadas](../../plugins/bubble-points/includes/guest-orders.php) usa la verificación Woo y el hook de asociación de órdenes anteriores. Revalidar pedido, titularidad y crédito bajo bloqueo. El mensaje de verificación no revela la existencia de compras. En ventas por chat separar identidad del hilo, autorización de lectura del cliente y alta voluntaria. [Identity](../../plugins/bsc-chat/src/Domain/Inbox/Identity.php) limita la verificación de lectura de WhatsApp a menos de 86.400 segundos.
- Recuperación y cambio de contraseña pasan por WP y Woo. Mantener enlaces vigentes en el proveedor antiguo por una ventana acotada o reemitirlos bajo demanda. En destino usar desafíos de un solo uso por finalidad, vencimiento, límite de intentos y revocación. Mantener el mismo comportamiento ante cuentas existentes y ausentes en recuperación.

**Transición propuesta.** Un solo emisor de sesiones en cada etapa. Mientras WP autentica, un adaptador privado valida el usuario y emite una concesión corta de un uso para el backend. Regenerar sesión al iniciar, elevar privilegios o cambiar contraseña. Usar cookie HttpOnly y Secure, política SameSite compatible con el retorno de pago, sesión revocable, CSRF y redirecciones locales autorizadas. Nunca compartir cookies, salts o tokens antiguos mediante JS. Al cambiar el emisor, exigir restablecimiento verificado para cuentas sin credencial compatible. Como alternativa temporal, autenticar con el verificador oficial de WP y establecer una credencial nativa al primer login correcto. Retirar el puente al final de la ventana, invalidar sesiones anteriores y ofrecer recuperación. Probar que no se pierden compras ni carritos y que una solicitud de cambio de email no transfiere pedidos ajenos.

## Autorización

El acceso actual combina [roles](../../includes/class-bsc-roles.php), [restricciones de navegación](../../includes/class-bsc-permissions.php), [control de acceso](../../admin/bsc-access-page.php), [menú](../../admin/bsc-admin-menu.php) y [guardias AJAX](../../inc/security/admin-action-permissions.php). El permiso de página no basta para autorizar una mutación.

| Actor en origen | Concesión que revisar | Política propuesta |
|---|---|---|
| Visitante | Conoce su carrito, prueba de compra, enlace o sesión web | Alcance temporal por recurso y finalidad. No enumerar compradores |
| customer | Cuenta propia, direcciones, pedidos vinculados, puntos y rutinas | Verificar titularidad en consulta, descarga, comando y reproducción idempotente |
| bsc_operator | Por defecto dashboard, pedidos y showroom | Operación de pedidos y caja según página. Separar imprimir, despachar, liquidar, devolver y exportar |
| bsc_employee | Por defecto añade productos, edición y cupones. Incluye capacidades de producto y subida | Exigir permiso por objeto y acción, incluso en lotes. Editar no implica eliminar ni leer finanzas |
| shop_manager y usuarios con manage_woocommerce | Amplio acceso comercial, además de capacidades Woo concedidas por filtro | Distinguir gestión de tienda, comunicaciones, informes y finanzas. No asumir manage_options |
| bsc_shop_manager | Reconocido por los helpers de acceso. No figura entre los dos roles creados por BSC_Roles | Comprobar si existe en el ambiente y traducir sus permisos efectivos, sin fusionarlo automáticamente con shop_manager |
| administrator / manage_options | Configuración, roles, recuperación, importador, clientes, correo y monitoreo | Autorización específica y auditoría para datos nominales, permisos, exportación privada, cambios de proveedor y restauración |
| Piloto de Skin Quiz | [can_access](../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz.php) exige manage_options y una lista de identidades explícitas, incluso con hooks nopriv. El panel, la página y las acciones tienen controles propios | Migrar la lista a una concesión explícita quiz.access, sin copiar nombres personales al código. Exigirla también para imagen y borrado. Probar visitante, cliente y administrador ajeno al piloto |
| Operador de Chat | Capacidades independientes de Woo, navegación autorizada, equipo, propiedad y estado | Preservar read, reply, assign, notes, sell, orders, privacy, configure, followup, monitor y simulate con prefijo bsc_chat_. Ver [matriz por operación](origen/chat.md) |
| Worker o proveedor | No hay usuario de navegador implícito | Identidad de servicio con alcance limitado por operación. Validar receptor, entorno, fuente y finalidad |

El control configurable obliga dashboard y pedidos para operator/employee y vincula edición a productos. El menú puede ocultar una página, y los manejadores comprueban además capacidades específicas. Revisar usuarios con múltiples roles porque los helpers y redirecciones recorren roles en distinto orden. [Clientes](../../admin/bsc-customers-page.php) exige manage_options y list_users. [Business](../../plugins/bsc-business/admin.php) exige página de informes y visibilidad financiera, y restringe más los datos de personas y los movimientos. [Finanzas](../../plugins/bsc-business/finance-admin.php) suma manage_options y edit_others_shop_orders. Registrar pruebas positivas y negativas de cada combinación antes de conceder permisos.

## Matriz de correos

Los archivos cortos se ubican en [emails](../../emails). La cabecera, pie, estilos, helpers, tabla de líneas y previsualizaciones son compartidos. El transporte actual usa `wp_mail` y configuración SMTP. Conservar textos en español, datos congelados del pedido, zona, links de acción válidos y alternativa de texto cuando exista. El destino propuesto es NotificationService con renderizadores versionados y una entrega por evento, plantilla, canal y destinatario.

| Disparador y destinatario | Plantilla o emisor actual | Efecto y deduplicación |
|---|---|---|
| Registro directo, cliente | bsc-welcome-email.php | Bienvenida habilitada, una por usuario mediante _bsc_welcome_email_sent_at. Excluir alta de checkout |
| Alta opcional en checkout | [customer-new-account](../../woocommerce/emails/customer-new-account.php) y versión plain | Datos de cuenta y enlace para establecer contraseña. No duplicar bienvenida |
| Verificación de compras previas | VerificationController de Woo con texto de Bubble Points | Correo de prueba de titularidad y enlace para volver tras login |
| Solicitud de contraseña y aviso de cambio | bsc-password-reset-email.php, bsc-password-changed-email.php, [override Woo](../../woocommerce/emails/customer-reset-password.php) y plain | Respetar el emisor WP o Woo y enlaces de un solo uso. Invalidar al consumir. No registrar el secreto |
| Pedido processing o pago completo | bsc-order-confirmed.php | Confirmación. Si pasa de pending, on-hold o failed directo a completed, se encola esta plantilla. Callback de pago puede llegar además del cambio de estado |
| Preparación | bsc-order-preparing.php | Cambio a preparing, comprobar pedido y destinatario |
| Guía guardada | bsc-order-shipped.php y [acción de seguimiento](../../admin/bsc-orders-page.php) | El cambio a shipped solo no dispara esta plantilla. Incluir guía y enlace, distinguir corrección de repetición |
| Entrega | bsc-order-delivered.php | Completed sujeto a evidencia de [entrega](../../inc/order-status.php). Retener si falta. Cancelled → completed no envía correo al cliente |
| Cancelación | bsc-order-cancelled.php | Transición a cancelled. El mapa BSC no define una plantilla propia para todos los demás estados. Auditar correos nativos Woo restantes |
| Cumpleaños | bsc-birthday-email.php | Marca anual, beneficio CUMPLE de 10 %, siete días, un uso, correo restringido. Reconciliar cupón y envío |
| Recompra | bsc-followup-repurchase.php | Por defecto 90 días, productos recomendados y última compra vigente. Estado por contacto, vencimiento y reintento |
| Inactividad | bsc-followup-inactive.php | Por defecto cinco meses, cupón VUELVE de envío gratuito por un mes y un uso. Reservar contacto antes de crearlo |
| Carrito abandonado | bsc-abandoned-cart.php | Por defecto cuatro horas, retención 14 días y máximo 250 filas. Omitir convertidos, recuperados, suprimidos o ya atendidos según reglas. Enlace de recuperación |
| Taller | bsc-workshop.php y [mail.php](../../plugins/talleres/mail.php) | Solicitud, confirmación de pago, recordatorio unas 24 h antes o manual, disponibilidad a lista y cancelación. Marcas por reserva, tipo y horario |
| Contacto, newsletter y creadores | [handlers de formularios](../../inc/ajax) | Avisos internos al destino configurado por flujo. Contacto guarda mensaje y marca mail_sent, newsletter evita alta idéntica. Un fallo de correo no elimina la solicitud |
| Enviar rutina | [Skin Quiz Store](../../plugins/bsc-growth/classes/class-bsc-growth-skin-quiz-store.php) | Entregar la rutina autorizada al correo indicado. Respetar expiración y privacidad de adjuntos |
| Perfil y vinculación de Chat | WooProfile, WhatsAppIdentity y WooGuestProfile desde [Module](../../plugins/bsc-chat/src/Module.php) | Finalidades distintas para verificar chat, verificar WhatsApp y crear perfil tras compra. Vencimiento y sesión propios |
| Campañas y alertas | [CampaignMail y Mail](../../plugins/bsc-chat/src/Infrastructure/Notify) | Promoción con baja y elegibilidad, aviso interno al agente según preferencias. Tratar entrega incierta aparte del rechazo |
| Copia de venta | [Sale Backup](../../includes/class-bsc-sale-backup.php) | Adjunto cifrado .bsc-sale al destinatario administrativo autorizado. Cinco intentos. Clave fuera del correo y del servidor |
| Prueba y vista previa | bsc-email-previews.php y [panel](../../admin/bsc-followup-emails-page.php) | Aislar destinatario y fixture de pruebas, ocultar valores SMTP, no marcar envíos del cliente |

[Correo de pedido](../../emails/bsc-emails.php) deshabilita los duplicados nativos de processing y completed, serializa por pedido y deduplica por estado y guía/enlace. El job contempla cinco intentos y demoras de 60, 120, 240 y 480 segundos. Mantener el historial de fallos y reenvío explícito. El éxito de SMTP significa aceptación del transporte. En el destino distinguir aceptado, entregado, rebote, fallo conocido e incierto.

### Contactabilidad y privacidad

[Seguimiento](../../emails/bsc-followup-emails.php) coordina carrito, recompra e inactividad mediante identidad de usuario y alias de correo, reserva por motivo y semana ISO en Bogotá y filtros de contacto. [FrequencyCap](../../plugins/bsc-chat/src/Domain/Outreach/FrequencyCap.php) usa por defecto una promoción por persona cada siete días móviles entre 09:00 y antes de 19:00, hora de Bogotá. Prioridad base carrito, recompra, reposición, inactividad, campaña. Las comunicaciones de servicio siguen reglas propias. [ContactPolicy](../../plugins/bsc-chat/src/Domain/Outreach/ContactPolicy.php) vuelve a comprobar finalidad, permiso vigente, canal, exclusiones y atención humana. Bloquea marketing de Instagram en ese flujo. Confirmar qué filtros están conectados en cada instalación antes de asumir coordinación efectiva.

Conservar evidencia de consentimiento por versión, finalidad y canal. Volver a comprobar antes de entregar y cancelar pendientes retirados. Mantener separación entre datos de marketing, analítica, publicidad, foto y ejecución de compra. [Formularios](../../inc/privacy-data.php) tienen por defecto 730 días con metadatos de retención por entrada. La foto de quiz se guarda en almacenamiento privado con retención configurable de 1–90 días, por defecto 90. Revisar también exportadores y borradores de [quiz](../../inc/privacy-skin-quiz.php), [talleres](../../plugins/talleres/privacy.php), Chat y DW. Un borrado debe llegar a objetos, proyecciones y reimportaciones sucesivas. Registrar el resultado sin guardar de nuevo el dato eliminado.

## Trabajos y dependencias operativas

Las bajas de [GA4](../../inc/analytics/ga4-delivery.php) y [Meta](../../inc/analytics/meta-purchase.php) reciben POST y resuelven el recibo por cookie, no por ID de pedido. Si se retira el permiso y existe una concesión temporal, la denegación se guarda por 180 días para GA4 y una semana para Meta. Mantener puente de recibos o suprimir entregas no demostrables durante la transición.

| Mecanismo identificado | Activación actual | Sustitución y condición de salida |
|---|---|---|
| bsc_expire_stock_reservation, bsc_retry_stock_refund | Vencimiento de orden y reintentos de reposición | Comparar ciclo, saldo y pago bajo bloqueo, liberar o reponer una vez por evento |
| bsc_sync_showroom_customer, bsc_sync_showroom_customer_orders, bsc_bp_recover_linked_order_points | Reintentos y recorridos paginados | Vincular cuenta tras verificar y liquidar diferencias sin doble abono |
| bsc_wompi_retry_transaction | [Reconciliación](../../inc/payments/wompi-recovery.php) con esperas de 1, 5, 15, 30, 60, 180, 360 y 720 minutos | Dedupe por ambiente, intento e ID. Consultar proveedor y cerrar o escalar |
| bsc_order_email_job | Cola diferida y reintentos | Registrar entrega lógica, revalidar estado y suprimir duplicados |
| bsc_run_daily_followup_emails | Diario a las 02:15 America/Bogota | Reconstruir y procesar por lotes [estado](../../emails/bsc-followup-state.php), último pedido, límites y cupones |
| bsc_process_abandoned_carts | Cada hora | Evaluar demora y elegibilidad, limpiar vencidos y conservar deduplicación |
| bsc_auto_archive_orders | Diario | Aplicar fechas de corte por grupo. Archivar sin cambiar cobro o entrega |
| bsc_workshops_expire_order, bsc_workshops_retry_order | Por vencimiento o error | Releer cupos y pago actual, resolver o marcar conflicto |
| bsc_workshops_mail_tick, bsc_workshops_mail_now | Hora y ejecución puntual | Seleccionar reservas vencidas para correo y actualizar marcas |
| bsc_privacy_prune_form_data, bsc_skin_quiz_cleanup, bsc_skin_quiz_migrate_images | Limpieza diaria y migración puntual reanudable | Purga por vigencia, cursor y traslado protegido de imágenes antiguas |
| bsc_sale_backup_send, bsc_sale_backup_sweep | Por versión y barrido horario | Capturar al concluir cambios, reintentar fallos, expirar copias aceptadas a los 30 días |
| bsc_ga4_deliver_order_event, bsc_meta_send_wompi_purchase | Evento de comercio y reintento | Revisar consentimiento, comprobante de pago y event_id. Evitar duplicar navegador/servidor |
| bsc_chat_job, bsc_chat_watchdog | Action Scheduler, recuperación cada 60 s si habilitado | Reclamar con lease, verificar generación, no reintentar a ciegas entregas inciertas, pausa por canal |
| bsc_business_daily_v1 | Diario, arranque a las 03:15 de la zona WP | Publicar corte coherente tras conciliación. Conservar último válido al fallar |
| wp bsc-business, wp bsc-chat, wp bsc-dw | CLI de exportación, minería, ingesta, diagnóstico, instalación o carga | Sustituir con comandos auditables y permisos separados. DW requiere habilitación explícita y base independiente |

**Infraestructura propuesta.** Base transaccional, caché efímera y cola persistente con workers, reloj único de planificación, almacenamiento de activos públicos y privados, proveedor SMTP, gestor de secretos y observabilidad. Empezar con una base y outbox. Añadir Redis u otro broker solo si se necesita. Los locks del [adaptador MySQL actual](../../includes/class-bsc-db-lock.php) no se comparten automáticamente con el nuevo backend. Mientras ambos existan, todo comando del mismo agregado pasa por un solo dueño. Ordenar bloqueos por recurso, acotar reintentos y confirmar transacción antes de contactar proveedores.

En el panel medir antigüedad de cola, trabajos vencidos, pagos sin conciliar, stock retenido, cupones sin débito, correo fallido, mensajes inciertos, cortes BI obsoletos y purgas atrasadas. Registrar trace_id y códigos, sin cuerpos de mensajes, direcciones, datos de pago, fotos ni tokens. Mantener destinos de prueba aislados y rotar claves por entorno sin copiarlas a este directorio.

## Negocio, almacén y recuperación

- [Análisis comercial](../analisis-comercial.md) separa resumen operativo y datos restringidos con un identificador de corte compartido. Reproducir 84 días/12 semanas, comparación de 28 contra 28, perfiles por hora, productos, marcas, categorías, combinaciones, compra por canal, previsión y ventana de clientes de 365 días. No sumar pedidos únicos de grupos solapados. Conservar tratamiento separado de invitados, devoluciones por fecha y restricciones de exportación.
- [Entradas de finanzas](../../plugins/bsc-business/inputs.php) admiten costo por referencia, gasto y conciliación por pedido, tarifa estimada, cotización de importación y presupuesto. Interfaz y CSV comparten validación y previsualización. Mantener vigencias, actor, costo en origen, conversión, logística, plazo, mínimo, múltiplo y unidades en tránsito. Ver [rentabilidad](../rentabilidad-importaciones.md).
- [DW](../data-warehouse.md) es una implementación local opcional. [Schema](../../plugins/bsc-business/warehouse/Schema.php) define dw_schema, dw_runs y dw_cursor para lotes, dw_money 1:N dw_line, dw_excluded, dw_bank, dw_cost, dw_adjustment, dw_stock, dw_daily, dw_publication, dw_closed, dw_suppressed y dw_archive. [Contrato](../../plugins/bsc-business/warehouse/Contract.php) usa centésimas COP y día America/Bogota. **Neto = productos + talleres. Caja = neto + flete + impuestos + cargos + variación de anticipos + por asignar.** Preservar conciliación bancaria, reanudación, cierres y supresión. Publicar solo datos consistentes. No declarar que el DW esté desplegado.
- [Recuperación](../sale-recovery.md) protege una venta con historial de puntos, canjes y notas. Mantener importación de .bsc-sale con su .bsc-key privada y lector heredado. Comparar UUID, transacción, huella y existencia previa, revisar vista previa y resolver cuenta por correo comprobado. Conservar direcciones actuales, remapear ID histórico y evitar cualquier cobro, email o devolución bancaria. Por defecto se conserva stock. Ajustarlo solo cuando se demuestre que faltan movimientos. La copia de una venta complementa el respaldo completo de base y objetos.

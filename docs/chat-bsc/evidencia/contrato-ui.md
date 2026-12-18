# Contrato de interfaz · F08

Fuentes [DESIGN](../DESIGN.md), [recorridos](../plan/INTERFAZ.md) y [OpenAPI](../openapi.yaml). Los nombres de operación son operationId. El contrato es propuesto y no tiene rutas activas.

## Datos de prueba

[synthetic.json](../../../tests/e2e/fixtures/chat/synthetic.json) contiene respuestas ficticias por componente de components/schemas. NotesPage y WaitingHistory son alias de MessagePage. NotesPage se usa exclusivamente con GET /threads/{thread_id}/notes. TakenThread es un alias de Thread tras tomar el hilo de WhatsApp. Las demás claves coinciden con el componente. Los ejemplos no autorizan acciones.

ThreadPage contiene WhatsApp en espera e Instagram atendido. Thread representa el segundo hilo. MessagePage contiene mensajes generales de Instagram y NotesPage su nota privada. Cart y LinkPreview pertenecen al hilo de WhatsApp. ChangePage señala cambios de hilo y nota. ProductPage, OrderSummaryPage, BotConfigPage, FollowupPage y Error cubren contexto adicional. Los dos contactos carecen de foto para verificar el uso de iniciales y el nombre accesible. Los importes se expresan en centavos de COP. example.invalid es ficticio.

## Pantallas y operaciones

| Referencia | Operaciones y resultado | Campos visibles y comportamiento |
|---|---|---|
| 01 escritorio | Inbox_list → ThreadPage · Inbox_get → Thread · Inbox_history → MessagePage · Inbox_changes → ChangePage | channel, state, waiting_since, reason, preview, last_at, unread. Mantener waiting_since al recibir otro mensaje. Inbox_take → Thread para tomar el chat. |
| 02 atención | Inbox_take, Inbox_assign, Inbox_handoff, Inbox_resume, Inbox_resolve → Thread · Inbox_history → MessagePage · Notes_list → MessagePage · Notes_create e Inbox_send → Message | owner_id, version, author, actor_name, kind, delivery, at. Separar nota privada de historial general. Ante 409 mostrar responsable actual y bloquear envío. |
| 03 asistente | Assistant_get → BotConfigPage · Assistant_save → BotConfig · Assistant_simulate → Simulation · Assistant_publish → BotConfig | version, status, instructions, topics, greeting, handoff, mode, channels. Comparar versiones antes de publicar. El servidor conserva los límites de seguridad. |
| 04 móvil bandeja | Inbox_list → ThreadPage · Inbox_changes → ChangePage | display_name, channel, state, unread, waiting_since. Conservar búsqueda y posición al volver. |
| 05 móvil chat | Inbox_get → Thread · Inbox_history → MessagePage · Inbox_take → Thread | display_name, channel, reason, window_until, version. Volver devuelve foco a la fila. |
| 06 móvil respuesta | Inbox_send → Message · Notes_create → Message | body, kind, delivery, actor_name. Modos y borradores separados por hilo en memoria. Tras guardar devolver foco al editor correspondiente. |
| 07 móvil carrito | Sales_search → ProductPage · Sales_quote y Sales_replace → Cart · Sales_link → LinkPreview · Sales_share para compartir | product_id, variation_id, label, unit_cents, quantity, total_cents, subtotal_cents, delivery_cost, expires_at, cart_version. Preparar conserva el enlace sin enviarlo. Confirmar destinatario y canal antes de compartir. |
| 08 tableta | Inbox_get, Inbox_history, Sales_quote | Mantener thread_id y borrador al alternar chat y bolsa. Verificar 760, 761, 1120 y 1121 px útiles. |
| 09 Instagram | Sales_orders → OrderSummaryPage · Identity_request para verificación | number, state, payment, shipping, verified_at. Pago paid y cambio de destino pendiente de bodega. Una guía no confirma entrega. |
| 10 seguimiento | Followups_list → FollowupPage · Followups_cancel para cancelar · Followups_rules para reglas | purpose, reason, status, due_at, version. Separar notificaciones de compra de promociones y mostrar bloqueos. |

Reportes de DESIGN y plan/INTERFAZ requieren contrato analítico independiente. ANALITICA.md describe cobertura y frescura. No hay operación de reportes en openapi.yaml.

## Permisos y foco

La asesora de una conversación necesita lectura y permiso para responder. Las notas y las ventas tienen permisos separados. La persona supervisora requiere permiso de asignación para reasignar. La administración del asistente requiere configuración. Son perfiles funcionales propuestos. El ticket F04 debe validar cada capacidad y el acceso al equipo, objeto y canal. Tener acceso al menú de BSC por sí solo no concede acceso a los chats.

Consultar capacidades x-wp-capability de cada operación en openapi.yaml. Lectura bsc_chat_read, respuesta bsc_chat_reply, notas bsc_chat_notes, asignación bsc_chat_assign, venta bsc_chat_sell, pedidos bsc_chat_orders, configuración bsc_chat_configure y seguimiento bsc_chat_followup. Ocultar acciones sin permiso y validar siempre en servidor. Al abrir un chat enfocar su encabezado en móvil. Al abrir la bolsa enfocar el título y al volver restaurar el control de origen. En diálogo de envío enfocar la decisión y restaurar el disparador al cerrar. Anunciar cambios de asignación y estado con una región de estado. En escritorio preservar el foco de la lista al actualizarla.

## Estados y discrepancias

Carga, vacío, error recuperable y sesión vencida se representan en la interfaz. Error incluye code, message y data. Desconexión conserva el borrador en memoria y exige revalidar sesión. Deshabilitar doble envío mientras hay una operación pendiente. delivery uncertain requiere revisión sin reenvío automático. Ante cambio de precio o stock, volver a consultar y confirmar el total.

- openapi.yaml, Thread e Inbox_take. waiting expresa espera, pero no hay campo explícito de pausa del bot ni identidad legible del dueño. Representar la espera a partir de state y waiting_since. Mantener en el servidor la comprobación de que el bot sigue detenido. Resolver el nombre de la persona asignada antes de mostrarlo.
- openapi.yaml, Message y Notes_list. Ambos listados usan MessagePage. El esquema no impide mezclar notas con mensajes. Exigir separación en servicio y pruebas de autorización. Product no está estructurado en Message para fichas del historial.
- openapi.yaml, Cart y Sales_share. Cart expone precio actual y vigencia opcional, pero falta detalle explícito del cambio de precio y del resumen de destinatario para confirmar. Revisar contrato antes de implementar confirmación.
- openapi.yaml, OrderSummary. shipping es texto libre y faltan guía estructurada, conciliación y autorización de despacho. No inferirlos de payment.
- openapi.yaml, BotConfig y Assistant_publish. Verificar soporte para restaurar versiones y comparación concurrente. Followup no expresa permiso ni clase de campaña promocional. Resolver estas diferencias antes de habilitar envíos.
- DESIGN y plan/INTERFAZ, estados de red, foco y navegación. Requieren pruebas de UI y dispositivos. Los ejemplos de datos no verifican comportamiento.

## Verificación y entrega

Se validaron los 14 ejemplos con JSON Schema Draft 2020-12 y formatos UUID, fecha y URI. Se resolvieron las referencias de OpenAPI localmente y se comprobaron los 26 nombres de operación de la tabla. Se contrastaron los identificadores, versiones, notas, estados, importes y vigencia del enlace entre ejemplos.

Las diez referencias se revisaron en el contrato. Las pruebas de navegador, teclado y permisos reales corresponden a las pantallas y rutas futuras. El riesgo principal es interpretar como garantizado un estado que la API todavía no distingue. La reversión de F08 consiste en retirar este documento y el archivo de ejemplos.

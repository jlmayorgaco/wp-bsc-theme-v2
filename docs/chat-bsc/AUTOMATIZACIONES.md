# BSC · Qué más puede hacer el bot

Propuesta de producto para unas 30 conversaciones al día. El objetivo del primer piloto es que una clienta pueda resolver una tarea completa desde el chat y que la asesora vea lo que queda pendiente. Verificar cada conexión en el [plan vigente](plan/ENTREGA.md). Los escenarios y frecuencias de este documento son propuestas sujetas a reglas comerciales, consentimiento y [condiciones de canal](plan/CANALES.md).

## Primera entrega

### 1. Reservar juntas y comprar lo probado en el taller

> «Quiero ir el sábado con mi hermana. ¿Cuánto nos cuesta?»

1. Consultar las fechas publicadas y los cupos por horario. Para dos personas, mostrar únicamente horarios con dos lugares disponibles, precio por persona y total. El módulo actual calcula un 10 % de descuento por cupo desde dos personas. Leer siempre el cálculo vigente.
2. Si el grupo elige un horario, preparar un enlace al carrito con esa fecha y cantidad. Volver a comprobar disponibilidad al abrirlo y al pagar. La aceptación de condiciones se hace en la tienda. Un enlace por sí solo no aparta cupos.
3. Mostrar «pendiente de pago» cuando exista la reserva pendiente. Comunicar el vencimiento solo si la reserva lo tiene. Confirmar cuando Talleres registre la reserva confirmada. Si llegó un pago y hay conflicto de cupos, pasar a una asesora antes de prometer asistencia.
4. Si se llena, ofrecer otro horario o la lista de aviso. Al liberarse cupos, verificar que quepa el grupo antes de avisar. El aviso tampoco garantiza un lugar.
5. Dar ubicación, hora, indicaciones y opción de añadir al calendario. Coordinar el recordatorio con el correo existente de unas 24 horas antes. Para ceder un cupo, derivar al equipo según las condiciones de BSC.
6. **Del taller al carrito.** La instructora prepara una lista de referencias por sesión. Un QR abre «Lo que probamos hoy». La persona elige qué llevar, descarta lo que ya tiene y ve el total actualizado. Un kit para recoger el día del taller requiere confirmación de inventario y de la logística de entrega. No confundir el pedido de productos con la reserva de asistencia.

La lista de aviso actual es por taller y correo. Preferencia de horario, tamaño del grupo, permiso para otro canal, registro de asistencia y lista de productos por sesión son ampliaciones propuestas. La asistencia real o una solicitud de la clienta habilita la guía posterior. Un pago por sí solo no acredita asistencia.

### 2. Detectar problemas de entrega

El [panel de pedidos](../../admin/bsc-orders-page.php) y los [estados de la tienda](../../inc/order-status.php) agrupan `completed` y `shipped` como «Enviado». Los [correos](../../emails/bsc-emails.php) asocian `completed` con «Entregado». Alinear estos criterios antes de automatizar la posventa.

- **Guía guardada.** Ofrecer el rastreo verificado. Una guía indica despacho. Excluir cupos sin productos físicos y separar los pedidos para recoger.
- **Fecha estimada cumplida.** Si la tienda cuenta con un plazo fiable y aún no hay confirmación, preguntar una sola vez «¿Te llegó el pedido completo y en buen estado?». Si falta el plazo, ofrecer consulta de seguimiento y revisión interna. Evitar fechas inventadas.
- **Sí, todo bien.** Registrar quién confirmó y cuándo. Ofrecer la guía de uso de los productos comprados. Pedir una reseña voluntaria más adelante si procede.
- **No llegó / Faltó algo / Llegó dañado.** Abrir un único caso por incidencia en **Por revisar**, con pedido vinculado, guía, motivo, responsable y próxima acción. Pausar promociones y solicitudes de reseña. Si la transportadora dice «entregado» y la clienta lo niega, mantener abierto el caso.
- **Sin respuesta.** Mantener la entrega sin confirmar. Evitar nuevas preguntas automáticas sobre el mismo envío.

### 3. Recuperar una venta con intención clara

| Lo que dice la persona | Respuesta y siguiente acción | Cuándo se detiene |
|---|---|---|
| «Avísame cuando llegue el de 50 ml» | Guardar solicitud para esa variante y canal. Avisar una vez cuando vuelva a estar disponible para compra y ofrecer enlace actualizado | Compra, aviso enviado, solicitud vencida o cancelación |
| «Falló el pago, ¿me cobraron?» | Revisar la misma orden. Si el pago está pendiente o hay dudas, escalar antes de sugerir otro intento | Pago confirmado, revisión humana o pedido cancelado |
| «Está caro» | Aplicar la [guía de venta de BSC](VENTAS.md). Aclarar qué genera la duda si aún no lo dijo. Si hay un tope, respetarlo y aclarar si falta el envío | La persona decide o pide ayuda |
| «Te compro después» | Ofrecer guardar la cotización y preguntar si desea un recordatorio y en qué fecha. Volver a cotizar antes de compartir | Compra por cualquier canal vinculado, retiro o primer recordatorio |

## Siguiente entrega

| Función | Valor para la clienta | Control de BSC |
|---|---|---|
| Mi rutina | Guardar pasos de mañana y noche y recordar el orden de uso según fichas aprobadas. Preguntar qué productos ya tiene | Guardado voluntario. El cuestionario de piel actual tiene acceso restringido. No abrir registros privados ni enviar fotos al modelo. Derivar reacciones o consultas clínicas |
| Recompra parcial | «Repíteme el pedido, pero sin el tónico». Elegir una o varias referencias y ajustar el próximo aviso a «todavía me queda» | Verificar titularidad y recalcular existencias, precio y envío. La fecha de reposición es estimada |
| Cumpleaños | Consultar el beneficio disponible y mostrar cuándo vence. Solicitar solo día y mes si faltan y la persona quiere participar | Reutilizar el cupón emitido por la tienda. Hoy el flujo de correo configura 10 %, uso único y vencimiento a siete días. Comprobar el cupón real y evitar duplicados por persona y año |
| Bubble Points | Consultar saldo y explicar cómo usarlo en una compra | Verificar la cuenta. Calcular el canje en la tienda y solicitar confirmación antes de aplicarlo |
| Encargos de showroom | Consultar abono, saldo pendiente y cuándo se puede recoger | Leer el pedido verificado. El equipo confirma disponibilidad física. No cobrar un saldo a partir de un mensaje o una captura |
| Regalos | Proponer dos opciones para un presupuesto y fecha. Permitir compartir la selección sin revelar datos de la cuenta | Verificar disponibilidad y plazo. La persona comparte el enlace con quien desee |
| Opinión tras la compra | Preguntar qué funcionó, recoger mejoras y facilitar una reseña voluntaria | Una novedad abre atención humana. No publicar respuestas del chat como reseñas |

## Una sola agenda para correo, WhatsApp e Instagram

1. Clasificar cada salida como respuesta solicitada, aviso de servicio o promoción. Aplicar la [política de contacto del proyecto](ARQUITECTURA.md) en el momento del envío. En el piloto, usar Instagram para conversaciones iniciadas por la persona. Mantener desactivadas las campañas proactivas allí.
2. Para promociones, verificar permiso por finalidad y canal, exclusiones, horarios, plantillas aplicables y baja. No trasladar al chat una autorización de correo. Habilitar «BAJA», «pausar» y «recordarme después» sin usar IA.
3. Piloto propuesto con hasta una promoción por persona cada siete días entre los canales vinculados. Dar preferencia a lo que pidió la persona. Si ya salió un correo equivalente, omitir el otro mensaje. Mantener avisos necesarios de servicio separados de promociones.
4. Releer compra, stock, reclamos, intervención humana y permiso justo antes de enviar. Guardar el resultado y el motivo. Si hay dos trabajos para el mismo cupón, reserva o aviso, solo uno puede reclamar ese envío. Mientras el correo y el chat no compartan ese control, mantener la automatización existente por correo y mostrar sugerencias internas.
5. Empezar con borradores revisables. Medir pedidos efectivamente pagados y vinculados, costos por canal, bajas y quejas. Comparar campañas con un grupo sin recordatorio cuando haya suficientes casos. Una compra posterior al aviso no demuestra por sí sola una venta adicional.

## Qué ve el equipo cada mañana

- **Por revisar** ordenado por urgencia y tiempo. Pagos sin reserva confirmada, entregas con novedad, cambios antes del despacho y conversaciones sin responsable.
- **Oportunidades** con referencias y tamaños solicitados sin stock, productos que no se encontraron, presupuestos que no se pudieron atender y grupos que quedaron sin cupos. Mostrar personas únicas y distinguir solicitudes de ventas pagadas.
- **Pendientes para hoy** con talleres próximos, encargos listos, promesas de contacto de asesoras y recordatorios bloqueados con su motivo. Un resumen interno agregado evita leer los chats uno por uno.

## Cómo encaja en PHP

Propuesta de ampliación de [Application y Domain](CAPAS.md). Cada archivo bajo `Application/` representa una acción con entradas y salidas comprobables. Los nombres son propuestas. No cambian el contrato REST actual.

| Proceso propuesto | Regla de dominio | Integración que se puede aprovechar |
|---|---|---|
| `Workshops/QuoteSeats.php`, `PrepareBookingLink.php`, `OnBookingConfirmed.php` | Horario abierto, aforo y reserva confirmada | [Cupos y descuento](../../plugins/talleres/store.php), [carrito](../../plugins/talleres/checkout.php), [reservas](../../plugins/talleres/orders.php), [avisos](../../plugins/talleres/mail.php) |
| `Workshops/BuildSessionCart.php` | Selección por sesión y stock de cada variante | Lista curada nueva y cotización de WooCommerce |
| `AfterSales/AskAboutDelivery.php`, `RecordDeliveryReply.php`, `OpenIssue.php` | Evidencia de entrega y caso abierto | Pedido, guía e `Inbox/Transfer.php` |
| `Outreach/WatchVariant.php`, `NotifyRestock.php` | Aviso individual, vigente y de un solo uso | Disponibilidad de la variante para el canal de venta |
| `Outreach/PlanBirthday.php`, `PlanReorder.php` | Un beneficio por año y cancelación tras compra | [Correos de seguimiento](../../emails/bsc-followup-emails.php), [recompra](../../plugins/bsc-growth/classes/class-bsc-growth-repurchase.php), [carrito abandonado](../../inc/abandoned-cart.php) |
| `Loyalty/GetBalance.php`, `Sales/GetDepositStatus.php` | Titular verificado y acceso de solo lectura | [Bubble Points](../../plugins/bubble-points/includes/store.php) y [abonos de showroom](../../includes/class-bsc-showroom-deposits.php) |
| `Reports/SummarizeDemand.php` | Contar intenciones únicas por producto y motivo | Eventos del chat y pedidos asociados, sin copiar textos privados al informe |

PHP resuelve hechos, permisos, cálculos y cancelaciones. Las respuestas fijas viven en `messages/es_CO/*.md`. Reservar DeepSeek para interpretar peticiones ambiguas o comparar opciones permitidas. Los trabajos con fecha pasan por la cola y `Outreach/ScheduleFollowup.php`. La baja o una compra posterior cancelan los seguimientos afectados.

**Pruebas del piloto.** Dos personas intentan obtener el último cupo. Un pago se notifica dos veces. La clienta compra en la web antes del recordatorio. Solo vuelve el tamaño equivocado. Dos canales intentan enviar el saludo de cumpleaños. Una queja permanece abierta cuando vence un aviso de recompra. En cada caso, verificar el estado final, el número de mensajes y lo que ve la asesora.

# BSC · Qué convierte una conversación en una venta

**Propuesta y simulación local.** Empezar con WordPress, PHP, MySQL y trabajos en segundo plano. A 30 conversaciones diarias hay unas 10.950 al año, con más eventos que conversaciones. Medir el volumen real de mensajes, comentarios y visitas antes de contratar infraestructura adicional. El ejemplo usa datos sintéticos. Las credenciales, el funcionamiento de las cuentas y las cifras de producción quedan sin verificar.

## Qué decisiones podrá tomar BSC

| Decisión | Qué comparar | Acción y precaución |
|---|---|---|
| Dónde invertir | Gasto, chats con intención, compradores nuevos verificados, pedidos pagados, reembolsos y margen por anuncio | Comparar períodos maduros de la misma duración. Si se desconoce el costo del producto, mostrar margen pendiente |
| Cuándo atender | Inicios por hora, traspasos pendientes, tiempo hasta la asesora y pedidos por hora de pago | Probar un turno adicional donde coincidan demanda y espera. La compra puede ocurrir horas después del mensaje |
| Qué reponer | Personas o episodios que pidieron una variante agotada, días sin stock, sustitutos aceptados y ventas al reponer | Priorizar referencias con demanda persistente. Una pregunta no equivale a una venta perdida |
| Qué explicar mejor | Temas de comentarios y chats por publicación, ausencia de respuesta y dudas antes de pagar | Si preguntan repetidamente cuánto trae un producto, probar una ficha o anuncio con los ml visibles |
| Cómo mejorar a la asesora virtual | Versión de la guía, objeción, respuesta útil, siguiente paso, compra, devolución y queja | Probar una modificación por vez. Comparar dentro del mismo canal, horario, producto y disponibilidad |
| Cuándo proponer recompra | Días entre compras de la misma referencia, segundo pedido a 30/60/90 días y devoluciones | Calcular sobre clientes verificables con suficiente tiempo observado. Aplicar permisos de contacto aparte |
| Qué genera un taller | Cupos solicitados, reservados, confirmados, asistencia real y kits comprados después | Vincular el QR de la sesión al carrito. Distinguir pedidos, asistentes y unidades |
| Qué está fallando | Pago sin pedido conciliado, envío con incidencia, chat sin responsable, comentario sin respuesta | Pasar tareas al equipo. Interrumpir promociones ante reclamo abierto |

## Punto de partida en el tema

| Hallazgo del código | Tratamiento |
|---|---|
| [Métricas web](../../inc/analytics/metrics.php) en el árbol local ahora calcula ventas por fecha de pago y reembolsos por su propia fecha con [reglas compartidas](../../inc/analytics/orders.php) | Cambio local observado durante la revisión. Verificar qué versión se integró antes de programar BI01. Tratar el antiguo contador de creación como histórico separado |
| [Reportes](../../admin/bsc-reports-page.php) tiene pestañas de ventas y stock. Filtra por estado y `date_created` y suma `get_total()` | Separar creada, cobrada y reembolsada por sus propias fechas. Conciliar con el informe anterior antes de cambiarlo |
| [GA4](../../inc/analytics/ga4.php) y la [entrega por servidor](../../inc/analytics/ga4-delivery.php) del árbol local incluyen pagos y reembolsos | Comprobar versión desplegada, autorización, reintentos y deduplicación antes de añadir otro emisor. Verificar avisos repetidos y pedidos pendientes |
| [Wompi](../../inc/payments/wompi-security.php) emite `bsc_wompi_payment_verified` y puede repetir el aviso | Consumir el evento como señal y releer la orden. Exigir la transacción aprobada correspondiente. Deduplicar y revisar aprobaciones conflictivas |
| [Compra de Meta](../../inc/analytics/meta-purchase.php), [permisos](../../inc/analytics/consent.php) y [navegador](../../js/analytics.js) prevén envío por servidor y Pixel con identificador compartido y consentimiento | Reutilizar este único circuito para compras web. El comprobador de envío limita la antigüedad a dos días. Para reconstruir históricos usar órdenes y comprobantes, sin reenviar conversiones antiguas |
| [Diseño del chat](esquema.sql) ya propone eventos, mensajes, contactos, carritos y relación con la orden | Reutilizar sus identificadores y generar datos de análisis sin duplicar el contenido de los chats |

## Tres recorridos desde Meta

**1. Anuncio a tienda.** Configurar etiquetas estables por campaña, conjunto y anuncio en los enlaces de destino. Usar identificadores, además de nombres legibles. Con permiso, capturar en entrada los valores admitidos, comprobarlos contra anuncios conocidos y conservar la referencia de sesión hasta el pedido. La [atribución propia de WooCommerce](https://woocommerce.com/document/order-attribution-tracking/) puede servir de contraste si está activa. Se limita a la sesión. Una visita directa posterior puede quedar sin origen.

**2. Anuncio a WhatsApp.** Al recibir un [mensaje de WhatsApp con referencia](https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/text), examinar `referral.source_type` y `source_id`. Si es anuncio verificable, resolver su ID contra la cuenta publicitaria. Puede llegar `ctwa_clid`, identificador del clic, y también puede faltar. No identifica a la persona. Si está autorizado y se necesita para una integración concreta, custodiarlo aparte y con vencimiento. El panel solo necesita la relación con el anuncio. Mantener por separado la publicación orgánica, un QR y el origen desconocido.

**3. Comentario o mensaje de Instagram.** Suscribirse a [eventos disponibles de la cuenta profesional](https://developers.facebook.com/documentation/instagram-platform/webhooks/). Con los permisos aplicables, distinguir comentario, respuesta pública, mención, reacción y mensaje privado. Conservar el vínculo con el contenido o anuncio únicamente cuando venga respaldado por el evento o una consulta autorizada. Agrupar respuestas mediante su comentario padre. Ignorar ecos y procesar ediciones y eliminaciones. No asumir que quien comenta abrió el chat o compró. Un enlace de carrito único o una identidad verificada permiten estudiar vínculos confirmados.

### De la conversación al pago

1. El ingreso deduplicado crea un episodio comercial. El hilo puede tener muchos episodios. Conservar el primer origen y las interacciones posteriores por separado.
2. Una cotización emite un enlace opaco, temporal y asociado al carrito, su versión y el episodio. No incluir datos personales en la URL. Abrir la vista previa del enlace no equivale a crear pedido ni a identificar a una persona.
3. Al confirmar el carrito, vincular la orden de WooCommerce con el episodio del chat. Si cambió la identidad, se reenvió el enlace o hay conflicto, mantener el origen del enlace separado de la identidad del comprador.
4. Al verificar pago, registrar un solo movimiento y las líneas vendidas. Un reembolso total o parcial tendrá su propia clave e importe negativo. Si el reembolso no detalla productos, asignar el ajuste a «sin distribuir» y evitar inventar devoluciones por SKU. Separar abonos de showroom y saldos pendientes de una venta totalmente cobrada.
5. En compras web conservar el mismo `Purchase` y `event_id` para Pixel y servidor según la [deduplicación de Meta](https://developers.facebook.com/documentation/ads-commerce/conversions-api/deduplicate-pixel-and-server-events). No emitir otra compra porque hubo un chat. Un cierre íntegro en mensajería requerirá un diseño de eventos independiente, permisos y pruebas previas. El Pixel de la web no observa por sí solo el contenido de WhatsApp e Instagram.
6. Traer gasto, impresiones y clics por anuncio y día desde [Ads Insights](https://developers.facebook.com/documentation/ads-commerce/marketing-api/insights) con una app y acceso de lectura `ads_read` a la cuenta autorizada. Empezar con un CSV de Ads Manager si el acceso está pendiente. Mantener la inversión y las ventas en agregados separados para que diez pedidos no multipliquen por diez el gasto.

**Regla interna propuesta v1.** Asignar como máximo un anuncio por pedido pagado, el último contacto publicitario verificable dentro de los siete días anteriores al pago, vinculado a esa sesión o episodio. Resolver empates por clave estable. Guardar la primera fuente y los demás contactos como asistencias sin duplicar crédito. Si solo hay una etiqueta ambigua, registrar «sin atribuir». Una campaña orgánica verificada merece su propia categoría. Mostrar ventana, fecha de corte, método y cobertura. Los resultados de Meta van en una columna independiente. La atribución de un pedido no prueba que el anuncio haya causado la venta.

## Definiciones para el panel

- **Episodio.** Primer mensaje entrante y los siguientes hasta resolución o 24 horas de inactividad, como regla analítica configurable. Separar compra, servicio y posventa. No confundir hilos, personas, mensajes y episodios.
- **Interacciones.** Medir entradas, respuestas, entregas y lecturas disponibles. Agrupar varios mensajes seguidos de una misma parte en un turno. Marcar entregas y lecturas desconocidas cuando no haya evidencia. Registrar hasta dónde llegó la persona sin adivinar por qué abandonó.
- **Primera respuesta útil.** Desde el inicio hasta la primera respuesta enviada que resuelve o pide un dato necesario. Excluir acuses automáticos, notas, mensajes fallidos y saludos vacíos. Medir aparte tiempo del bot, del cliente entre turnos, desde traspaso hasta respuesta humana y hasta resolución. Conservar tiempo real y eventualmente tiempo hábil con calendario aprobado. Usar mediana y P90, el tiempo dentro del que respondió el 90 % de los casos contestados. Mostrar tamaño de muestra y pendientes aparte. No promediar percentiles diarios.
- **Comentarios.** Contar una vez cada comentario inicial por cuenta y publicación. Separar respuestas del equipo, respuestas del público y mensajes privados. Clasificar intención y tema con etiquetas limitadas, origen de la etiqueta y categoría «sin clasificar». Revisar una muestra de errores. La etiqueta «precio» no indica insatisfacción.
- **Conversión.** Episodios comerciales con al menos un pago vinculado dividido por episodios comerciales elegibles. Mostrar también el número de pedidos únicos. Una persona puede comprar dos veces en una conversación. Para el embudo de enlace contar cada paso una vez por episodio y en orden. Mostrar compras por otra ruta aparte.
- **Hora.** Guardar UTC y agrupar por `America/Bogota`. Un gráfico por hora de inicio y otro por hora real del pago. Para comparar días de semana dividir por ocurrencias del día y separar promociones, festivos, talleres y quiebres de stock. En gasto diario respetar la zona de la cuenta publicitaria. Si difiere, evitar cruces horarios sin datos más finos.
- **Cobros netos.** Cobros verificados menos reembolsos válidos. Separar envío, impuestos, descuentos y ventas de producto. El ticket se calcula sobre órdenes pagadas únicas. Mostrar devoluciones y pedidos totalmente reembolsados. Usar importes enteros en unidad menor y moneda explícita. No sumar monedas diferentes.
- **ROAS vinculado.** Cobro neto con crédito publicitario dividido por todo el gasto de esa pauta y período, incluidos anuncios sin ventas. Sin gasto conocido, mostrar «sin dato». No incluir ventas sin anuncio en el numerador. Si una campaña mezcla destinos y no se puede separar el gasto, ocultar ROAS por canal. Comparar por fecha de contacto y permitir siete días adicionales para el pago. Mostrar los últimos días como provisionales. Para caja, usar por separado las fechas de cada movimiento.
- **Rentabilidad.** Para decidir presupuesto, descontar costo de mercancía, comisiones, envíos asumidos, mensajería, IA y pauta del ingreso comercial comparable. Si faltan costos, informar qué falta. El costo por cliente nuevo exige compradores identificados y primera compra verificable, no equivale a costo por pedido.
- **Clientes.** Para cuentas verificadas, calcular recencia, frecuencia, gasto neto y valor observado a 90 días. Comparar grupos por mes de primera compra con el mismo tiempo de seguimiento. Mantener invitados sin vínculo como desconocidos. No unir personas por coincidencia de nombre, usuario o número sin verificar.

## Implementación propuesta

[Seis tablas adicionales en MySQL](analitica.sql) complementan las 13 tablas propuestas del chat. Ninguna se instala con esta documentación.

| Tabla, sin el prefijo de WordPress | Unidad y responsabilidad |
|---|---|
| `bsc_bi_episodes` | Un episodio por hilo e inicio. Eventos de atención, intención y versión de guía. El detalle de traspasos repetidos queda en señales |
| `bsc_bi_signals` | Un hecho por objeto, evento y versión. Comentarios con padre, pasos del embudo, motivos, producto y variante, unidades e importe de línea. El importe del pedido nunca se repite por línea |
| `bsc_bi_touches` | Un contacto de origen permitido. Evidencia, sesión, episodio y referencia al comprobante de permiso |
| `bsc_bi_order_credit` | Un crédito por orden y versión de modelo, incluido crédito desconocido. Consultar una sola versión por informe |
| `bsc_bi_movements` | Un movimiento verificado por clave estable de pasarela, cuenta, comercio, tipo e ID externo. Retención de acuerdo con la política contable. Las claves de identidad quedan separadas |
| `bsc_bi_ad_day` | Una fila por cuenta, anuncio y fecha local. Actualización por reemplazo. Sin sumar totales de campaña con su desglose por anuncio |

**Diccionario inicial.** Usar `message.in`, `reply.useful`, `handoff.requested`, `handoff.answered`, `thread.resolved`, `comment.created`, `comment.replied`, `comment.deleted`, `product.asked`, `stock.missed`, `offer.sent`, `objection.tagged`, `link.sent`, `cart.accepted`, `order.created`, `line.paid`, `line.refunded`, `workshop.attended` y `claim.opened`. Actor del hecho, fecha original y fecha de llegada son independientes. Si falta fecha fiable, excluir la demora y contar el dato faltante. El libro de cobros es la fuente monetaria.

**Procesos PHP propuestos**

```text
Domain/Analytics/
  EpisodePolicy.php        ResponseClock.php       AttributionPolicy.php
  MoneyMovement.php        MetricDefinitions.php
Application/Analytics/
  ProjectInteraction.php   LinkOrder.php           ReconcilePayments.php
  ImportAdSpend.php        AssignOrderCredit.php   BuildReport.php
  RebuildWindow.php        EraseSubject.php
Infrastructure/Analytics/
  WooOrderReader.php       MetaInsightsReader.php  MySqlAnalyticsStore.php
Admin/Reports/
  ConversationReport.php   CampaignReport.php      ExportAggregates.php
```

- Reutilizar ingreso firmado, mensajes y traspasos existentes en la propuesta. Consumir pagos mediante `bsc_wompi_payment_verified`. Comprobar reembolsos en WooCommerce y conciliarlos con pasarela o constancia de devolución. Reprocesar períodos afectados ante eventos tardíos, no sumar nuevamente. Registrar conflictos para revisión.
- Ejecutar proyecciones por lotes en Action Scheduler, con bloqueo por lote, reintentos limitados y registro de última sincronización. Nada de solicitar datos a Meta ni llamar al modelo en el checkout. Importar diariamente con paginación, recalcular días recientes y contrastar con el CSV de la misma cuenta, período y moneda. Mantener una fecha hasta la cual se sabe que la carga está completa.
- Ampliar `BSC → Reportes` con agregados de solo lectura. Propuesta interna `GET /bsc-chat/v1/reports/{campaigns|service|products|hours|comments}`, rutas aún fuera de OpenAPI. Validar fechas, canal, autorización de equipo y capacidad específica. Limitar rangos y cachear por filtros, versión y permisos. Mostrar frescura y cobertura de datos. Exportaciones agregadas con auditoría.
- Calcular en SQL recuentos y sumas. Calcular percentiles sobre las duraciones individuales del intervalo, con límites y trabajos diferidos para rangos grandes. Usar DeepSeek solo si mejora la clasificación de asuntos ambiguos con datos depurados y permiso. Medir calidad y costo frente a reglas de PHP y revisión humana.

## Privacidad y límites del piloto

Aplicar finalidad informada, acceso restringido, seguridad y atención a derechos del titular según la [Ley 1581 de 2012](https://normograma.crcom.gov.co/crc/compilacion/docs/ley_1581_2012.htm). Separar atención de pedidos, analítica vinculada, publicidad y contacto comercial. Documentar base y permiso correspondientes antes de activar cada uso. El consentimiento para hablar por chat no se extiende automáticamente a la publicidad. Habilitar consulta, corrección, retiro y supresión cuando corresponda. Revisar con BSC los proveedores, los flujos internacionales, las finalidades y la política de conservación antes de producción.

Usar claves internas y seudónimos con secreto aparte. La seudonimización no vuelve anónimos los datos. Evitar duplicar textos, imágenes, usuarios, documentos, contactos, información clínica y direcciones en la capa analítica. Prohibir en eventos publicitarios mensajes, comentarios, resultados del cuestionario, reacciones cutáneas y etiquetas sensibles de salud. Revisar además los campos enviados por el complemento de Meta, incluidas URL y referencias de catálogo. Sin prueba de autorización aplicable, bloquear el envío. No crear audiencias por condiciones de salud.

Propuesta de piloto sujeta a aprobación de BSC. Conservar vínculos analíticos detallados hasta 90 días, mantener totales anonimizados cuando proceda y ocultar desgloses personales de grupos pequeños. Separar la retención operativa y contable. Revisar semanalmente bajas, errores de enlace y accesos. Evitar que un grupo pequeño permita identificar a una persona combinando filtros.

## Orden de trabajo y pruebas de salida

1. **Conciliar ventas.** Reconstruir en lectura los últimos 90 días disponibles. Contrastar creados, pagados, reembolsados y neto por pasarela y día. Conservar «sin verificar» cuando falte evidencia. No reconstruir chats ni anuncios inexistentes.
2. **Medir atención.** Conectar eventos de prueba y simular una respuesta útil, una ráfaga de mensajes, una solicitud humana, una espera abierta y una edición de comentario. No mezclar comentarios públicos y privados.
3. **Vincular campañas.** Empezar con CSV y anuncios identificables. Validar chat sin referencia, compra sin chat, dos anuncios para una venta, reembolso posterior, gasto sin pedidos, distinta zona horaria y retirada de consentimiento antes de enviar. Revisar en pruebas que Pixel y servidor produzcan una conversión por venta.
4. **Optimizar.** Verificar consultas lentas y carga de cola con el checkout activo. Revisar resultados semanales. Probar un cambio a la vez y comparar también quejas, devoluciones y bajas.

### Prueba sin datos de clientes

Desde la raíz del tema ejecutar `php tests/bsc-chat-reference/analytics/demo.php` para obtener agregados JSON o añadir `--csv` para el resumen por campaña. La aceptación integrada se rige por BI14–16 y CNX05. Funciona sin red, claves ni WordPress. La simulación genera 840 chats de compra iniciados del 2 al 29 de noviembre de 2026, con una referencia y hasta un pedido por episodio. Los pagos y reembolsos de esos chats pueden ocurrir después de la hora o fecha inicial. Los comentarios son una serie independiente. El gasto ficticio corresponde a campañas de un solo destino. Las comprobaciones incluyen repetición, orden inverso, suma por canales, embudo y conciliación por producto. No prueban la clasificación de texto, los permisos de Meta ni las ventas reales.

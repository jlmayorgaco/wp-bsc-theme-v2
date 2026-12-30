# Respuestas rápidas de BSC

**[Probar una venta en WordPress](probar-ventas.md)** reúne los recorridos de clienta, asesora y supervisión. Las reglas integradas están en [StoreReplies](../../../plugins/bsc-chat/src/Domain/Assistant/StoreReplies.php) y las operaciones simuladas en [PracticeDesk](../../../plugins/bsc-chat/src/Application/Simulation/PracticeDesk.php). El texto exacto sobre INVIMA sigue pendiente de confirmación.

Primera entrega del equipo de ventas, 29 de diciembre de 2026. Se conservan los [mensajes originales de WhatsApp](fuente-whatsapp.md) para cotejar el tono y las reglas. Las respuestas de esta guía son propuestas editables. El equipo debe revisarlas antes de publicarlas. Guardar estos archivos no modifica WordPress.

**Para elegir la respuesta**, mira primero qué está comprando la persona y qué ya se confirmó. Una clienta puede comprar productos, pagar una asesoría o hacer ambas cosas. Si el pedido ya identifica el servicio, evita volver a preguntarlo. Ante un comprobante sin pedido identificado, pregunta «¿El pago es de tu pedido de productos o de la asesoría?» y pide ayuda al equipo para verificarlo.

| Cuando la persona… | Seguir | Quién puede confirmar el siguiente paso |
|---|---|---|
| Envía un comprobante | [RR01](#rr01) | Wompi y el pedido vinculado, o el equipo tras verificar el cobro por otro medio |
| Ya dio los datos de envío | [RR02](#rr02) | Pedido, bodega y transportadora |
| Pide catálogo o pregunta qué venden | [RR03](#rr03) | Catálogo de WooCommerce para cada referencia |
| Duda de la originalidad | [RR04](#rr04) | Preguntas frecuentes de BSC o revisión humana del caso |
| Pagó la asesoría | [RR05](#rr05) | Equipo de asesoría, con el servicio y pago verificados |
| Envió el formulario y las fotos | [RR06](#rr06) | Persona que revisa la recepción y gestiona los turnos |

Hablar de tú, contestar primero la duda y usar un «¡Listooo!» o un emoji en momentos de celebración. Si hay un problema de pago o una queja, explicar con calma el siguiente paso. No volver a saludar en cada turno. Si pide una persona, pasarle el caso con el avance y pausar el bot.

## RR01

### Comprobante y datos de entrega

El mensaje original pedía en un solo envío nombre, cédula, correo, cumpleaños, teléfono, ciudad y dirección. Conservar la comodidad de responder de una vez y aceptar también mensajes separados.

**Mientras se verifica** · «¡Gracias por el comprobante! ✨ El pago todavía está pendiente de verificación. Por favor, no vuelvas a pagar mientras lo revisamos.»

**Pago de productos verificado y entrega incompleta** · «¡Listo, ya recibimos tu pago! 💖» Continuar solo con los campos pendientes. Si faltan los tres datos y ya hay autorización, el flujo de entrega puede pedirlos así.

> Si te queda más fácil, envíame estos datos en un solo mensaje, uno por línea ✨
>
> - Nombre y apellido de quien recibe
> - Ciudad y departamento
> - Dirección con apartamento o referencia, si aplica

En el [checkout de WhatsApp](../operacion/gestor-compras.md) la entrega se cotiza antes de pagar. Mantener ese orden. La variante después del pago corresponde a una venta ya cobrada que el equipo ha verificado. Si cambia el flete o el destinatario después del pago, pasar a revisión.

- Usar el celular del hilo con autorización. Pedir el correo por el paso privado previsto, solo si falta y es necesario. No copiar datos privados al modelo.
- Reservar la cédula para el proceso de facturación verificado fuera del chat. Tratar el cumpleaños como un dato opcional para beneficios, con permiso independiente. Omitirlo nunca frena el pedido.
- La captura y el texto «ya pagué» no acreditan dinero. Si se repite la imagen o el aviso del pago, conservar el avance y evitar otro cobro, otro formulario u otro despacho.

## RR02

### Datos recibidos, despacho y guía

**Sin fecha confirmada** · «¡Listooo! Ya tenemos tus datos de envío 💖 Te compartiremos la guía cuando despachemos tu pedido. ¡Gracias por tu compra! 🌈〰️»

**Solo con programación para el día siguiente y aviso por correo confirmado como canal** · «¡Listooo! Tu pedido quedó programado para despacho mañana por transportadora. Te enviaremos la guía al correo que nos indicaste 💖 ¡Gracias por tu compra! 🌈〰️»

La [página de envíos del tema](../../../page-shipping-returns.php) indica despacho al siguiente día hábil tras confirmar el pago en condiciones normales y de 1 a 5 días hábiles en alta demanda. Excluye fines de semana y festivos. No tenemos hora de corte confirmada. El plazo de entrega empieza aparte y depende del destino y la transportadora. Una guía creada tampoco acredita la entrega del paquete a la transportadora.

Si falta un dato, pedir solo ese dato. Si preguntan por la guía, consultar el pedido de la titular. Decir «te la enviamos» solo con constancia del envío del aviso. No inferirlo del registro de la guía.

## RR03

### Catálogo y recomendación

**«¿Tienen catálogo?»** · «¡Sí! Aquí puedes ver nuestro catálogo [bubblesskincare.com](https://bubblesskincare.com) 🌈✨ En el menú puedes filtrar por tónicos, sérums, protectores solares y mascarillas. Si prefieres, te ayudo a elegir por aquí 🥰»

**«¿Qué venden?»** · «Tenemos productos de cuidado coreano para la piel, como limpiadores, tónicos, sérums y protectores solares ✨ ¿Buscas algo en especial o quieres que te ayude a armar una rutina?»

**«Vi un sérum acuoso en Instagram, pero no sé la marca»** · «¡Claro! Podemos buscar uno de textura acuosa sin saber la marca 💖 ¿Qué te gustaría que aportara a tu rutina?» Si ya explicó su objetivo, ir directamente a las opciones verificadas. No asegurar que se identificó la publicación sin una referencia.

Si ya pidió un producto, continuar dentro del chat con precio y existencia de WooCommerce. El enlace es opcional y debe salir de una fuente aprobada. Ante «la segunda», conservar la selección del último listado válido. Ante «no, gracias», despedirse sin otra oferta.

## RR04

### Originalidad

**Consulta general** · «¡Sí! Nuestros productos son originales 🇰🇷 Importamos directamente desde Corea y trabajamos con proveedores directos. También puedes ver las experiencias de nuestras clientas en redes 💖»

**Duda sobre un producto recibido** · «Entiendo tu preocupación. ¿Qué te llamó la atención del producto o del empaque?» Conservar la referencia si ya la dio y derivar el caso al equipo. Los sellos, el empaque y el código de barras pueden orientar la revisión. Evitar certificar un artículo por una foto o un código.

La [página de preguntas frecuentes del tema](../../../page-faq.php) respalda la declaración general de la tienda. El guion menciona más de siete años y la página más de cinco. Omitir la cifra hasta unificar el dato con el año de inicio de importaciones.

## RR05

### Pago confirmado de asesoría personalizada

**Si solo quiere una recomendación de compra**, ayudarla a elegir. No exigir fotos, cuestionario ni pago de una asesoría para consultar un producto.

**Si compró la asesoría y se verificó el pago de ese servicio** · «¡Perfecto! 😊✨ Ya recibimos el pago de tu asesoría. Para que la asesora conozca tu rutina, te comparto el formulario por el medio que acordamos.» Utilizar esta frase únicamente al entregar el [formulario de 11 preguntas](asesoria.md). Mientras no haya un medio privado disponible, coordinar la entrega con una persona del equipo.

Un pedido de asesoría por sí solo no necesita dirección de entrega. En una compra mixta, seguir por separado la preparación del paquete y la asesoría. No prometer precios, saldos redimibles ni vencimientos sin comprobar las condiciones vigentes.

## RR06

### Recepción de la asesoría y turno

**Tras verificar que el equipo recibió los materiales y registró el turno** · «¡Listo! Ya recibimos tu información y tus fotos 💖 Revisamos cada asesoría de forma personalizada y por orden de llegada. Te enviaremos tu rutina coreana con los pasos, la forma de usar cada producto y recomendaciones para ti. ¡Gracias por tu paciencia! 🙏🏻»

Si la asesora confirmó disponibilidad esa semana, puede añadir «Te llegará en el transcurso de esta semana ✨». Si falta algo, identificar solo lo pendiente en el medio privado y ofrecer ayuda. Si la clienta envía archivos por partes, actualizar el mismo caso y respetar el turno ya asignado. No pedir una foto de maquillaje a quien no lo usa.

## Material para probar

- Revisar los [tres borradores de conocimiento](borradores.json) en **Asistente → Conocimiento**. Cada objeto sigue los campos de [SaveEntry](../../../plugins/bsc-chat/src/Application/Knowledge/SaveEntry.php). El archivo no se importa automáticamente. Revisar versiones existentes antes de crear entradas.
- Usar los [casos de conversación](ejemplos.jsonl) como pruebas manuales. Incluyen mensajes sintéticos y criterios para evaluarlos. No enviarlos como historial de clientas al modelo.
- Separar las respuestas generales de los pasos que exigen verificar el estado de un pedido. Nunca publicar el cuestionario, las confirmaciones de pago, las reservas de turno o las fechas individuales como respuestas generales.

### Cómo buscar las respuestas generales

La [herramienta de conocimiento](../../../plugins/bsc-chat/src/Application/Assistant/Tools/KnowledgeTool.php) exige dos palabras de contenido. Las preguntas generales «¿Tienen catálogo?» y «¿Qué venden?» tienen respuesta directa en StoreReplies para que la clienta pueda seguir eligiendo por el chat. Para comprobar los borradores por separado usa «catálogo de productos».

| Consulta interna para probar | Resultado esperado con las tres entradas en memoria |
|---|---|
| catálogo de productos | RR03 |
| ¿Sus productos son originales? | RR04 |
| tiempos de despacho | RR02, política general |
| ¿Me pueden ayudar con un sérum? | Ninguna ficha general. Buscar opciones en WooCommerce |
| ¿Ya les llegó mi pago? | Ninguna ficha general. Verificar el pedido |
| Foto de mi piel | Ninguna ficha general. Atención humana |

En una pregunta por un pedido concreto, consultar su estado antes de cualquier búsqueda general. Nunca deducir el estado de un pedido a partir de una política. Falta comprobar el recorrido completo con el enrutamiento del chat y las demás entradas de cada tienda.

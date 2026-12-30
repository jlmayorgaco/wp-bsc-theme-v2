# Probar una venta como clienta

Abre [Chat BSC → Conversaciones](https://bsc.local/wp-admin/admin.php?page=bsc-chat#/conversaciones), entra en la demostración y pulsa **Practicar → WhatsApp → Clienta**. Si hay una historia anterior, en **Supervisión** puedes reiniciar solo ese canal. El encabezado debe indicar **Catálogo BSC**. Precios, fotos y disponibilidad se consultan en la copia local de WooCommerce. El inventario, los pedidos y el dinero de la tienda quedan intactos. Usa solo los datos ficticios del ejercicio.

Deja **Usar DeepSeek** apagado para la primera vuelta. Si lo enciendes, algunas consultas de catálogo pueden consumir saldo. Las preguntas frecuentes, los permisos, la selección de artículos, los pagos y la entrega se comprueban en el servidor. Ningún botón de esta práctica envía un mensaje por Meta.

## Venta por WhatsApp

1. Escribe «¿Tienen catálogo?» y después «Hola, vi un sérum acuoso en Instagram. ¿Tienen?». Si hay varias opciones, verás las fichas con precio, foto cuando exista y enlace. La asistente no presupone que conoce la publicación.
2. Escribe «No sé la marca, ¿cuál me recomiendas?», «¿Son originales?» y «Sí, agrégalo». Comprueba que la duda sobre originalidad no borró el producto. También puedes buscar un segundo producto y añadirlo.
3. Pide «Cotizar mi carrito». Revisa los productos y escribe «Confirmo la cotización».
4. Para una primera compra, prueba «Soy nueva», «Sí autorizo», «Acepto consumidor final», «Laura Demo» y «Medellín». Si quieres probar una cuenta verificada en otra vuelta, usa «Tengo cuenta», «Sí autorizo» y «Usar guardada». Revisa el resumen antes de escribir «Confirmo el pedido». Los destinos y tarifas de práctica son ficticios.
5. Elige Nequi, Bancolombia, llave Bre-B o Wompi. Para probar una transferencia, envía el comprobante de ejemplo o escribe «Ya pagué». El pedido sigue pendiente.
6. En **Supervisión** prueba un faltante de $900 o un abono de la décima parte. No debe aparecer el despacho. Simula el ingreso completo verificado y luego registra la guía. Para Wompi usa el evento de aprobación de prueba.
7. Vuelve a **Clienta**. Escribe «¿Me pasas la guía?» y «Ya lo recibí». En atención real se exige un vínculo verificado con el pedido. Un número escrito en el mensaje no prueba titularidad.

## Conversaciones que requieren a Alejandra

| Caso | Cómo probarlo | Resultado |
|---|---|---|
| Foto de un producto ajeno | En **Probar fotos y voz**, pulsa **Foto fuera de catálogo**. Escribe «algo similar» para ver alternativas, o «sí» a la pregunta de encargo. | Se abre una tarea en **Encargos por cotizar**. Con el rol **Asesora**, toma el chat, escribe el valor y envía la cotización. Un «sí» de la clienta devuelve la coordinación a la asesora. No se descuenta stock. |
| Nota de voz | Elige **Nota de voz**. | Se simula una transcripción sobre un limpiador. La búsqueda usa el catálogo local. La lectura de fotos y audios reales requiere los proveedores y permisos correspondientes. |
| Asesoría | Escribe «Tengo manchas, poros y acné» y acepta. Prueba también «¿Qué más necesito para mi rutina?». | Cuesta $30.000 redimibles. En **Supervisión** simula el pago. En **Clienta** aparecen las 11 preguntas y el botón para simular formulario y fotos. En **Asesora** toma el caso y entrega la rutina. Puedes seleccionar un PDF de ejemplo de hasta 2 MB. Solo está disponible en esa ventana hasta cambiar de canal, cerrar o reiniciar. |
| Recogida o INVIMA | «¿Puedo recogerlo?» o «¿Tiene registro INVIMA?» | Se detiene la venta automática y se solicita revisión humana. Falta incorporar la respuesta exacta aprobada sobre INVIMA. |
| Carrito sin terminar | Después de agregar un producto escribe «Recuérdame el carrito». Prueba el aviso en **Supervisión** o escribe «No me recuerdes» antes del envío. | El simulador permite un aviso con permiso y respeta la baja. No activa campañas. |

## Antes de activar los canales reales

- En la bandeja de WordPress los encargos y las asesorías son conversaciones pendientes. La asesora revisa la cotización o la rutina, envía la respuesta, comprueba la entrega y devuelve el chat al bot. Una cotización por encargo no equivale a un pedido de WooCommerce.
- La asesoría requiere comprobar el pago y obtener permiso para la recogida privada de información. Las once preguntas sirven de guía interna. Faltan el formulario privado de producción y el canje contable automático del importe. Evita solicitar fotos de piel, diagnósticos, documentos o datos bancarios por el chat.
- En modo supervisado la rutina se comparte por WhatsApp mediante un enlace de descarga de 24 horas. El sistema rechaza otro hilo, una ventana no habilitada o una clave caducada. Quien tenga el enlace completo puede descargarlo mientras esté vigente. No lo reenvíes. El almacenamiento temporal de WordPress puede caducar antes. Conserva el original en el medio privado autorizado.
- En Meta, para una oferta única admitida por el canal se intenta construir una tarjeta desde la ficha pública. Una miniatura WebP local puede generar una copia JPEG. Si no hay una imagen compatible o hay varias opciones se conservan los enlaces de texto. Verificar con las cuentas reales, en un dominio HTTPS accesible para Meta.
- Para Wompi comprobar los [eventos firmados](https://docs.wompi.co/docs/colombia/eventos/) y el estado final, comercio, referencia, moneda e importe de la transacción. Una captura o un «ya pagué» no acredita el ingreso.
- Para transferencias directas, confirmar en la cuenta receptora el movimiento abonado y el saldo pendiente antes de liberar el pedido. La automatización requiere un servicio autorizado que cubra esas cuentas y modalidades. Para Bancolombia, revisar qué transacciones cubre el [callback contratado](https://soportedevs.bancolombia.com/hc/es-419/articles/21331561653140-Funcionalidad-Callback). Conciliar con identificador único de movimiento, referencia del pedido, importe y moneda. Si falta alguno, hay diferencia o el movimiento ya fue aplicado, revisar manualmente.
- La recuperación comercial real requiere consentimiento vigente, ventana o plantilla autorizada, límites de frecuencia y comprobar que sigue sin pagar. No se ha conectado una cuenta nueva de GA4. No incluir texto de chats, enlaces privados, fotos ni datos de asesoría en analítica.

# Contrato de diseño y comportamiento

Pantallas, navegación y permisos del módulo en [PANEL](PANEL.md). Fuente visual en [DESIGN](../DESIGN.md) y [galería](../README.md). Usar la identidad de Bubble Skin Care. El objetivo de la bandeja es localizar una espera, entender el motivo, tomarla y continuar con el historial intacto.

## Plantilla estable

- **Escritorio desde 1121 px útiles.** Lista de 321–425 px, conversación flexible y venta de 319–420 px. Desplazamiento independiente. Franja rosa de 70 px. Conservar retorno a WordPress.
- **Tableta de 761 a 1120 px.** Lista de 320 px y detalle. La bolsa sustituye el detalle. El botón Volver conserva selección y posición.
- **Móvil hasta 760 px.** Una sola pantalla, cabecera de 57 px, navegación lista → chat → compra, teclado y zona segura. No esconder Tomar chat, Enviar o Volver al abrir el teclado. Medir el contenedor con barras de WordPress y zoom.
- **Color.** Cabecera #F7C0CD, selección #FDF1F5, entrada #F4F4F3, salida #FCE6EC, espera #FDF4C6, información #C7E7F1, tinta #303030. Bordes planos, fondo blanco, tipografía Helvetica o Arial, cuerpo 14–16 px, títulos 19–23 px, importes tabulares. Foco de 2 px y objetivos de 44 × 44 px. No depender del color para expresar canal o estado.
- **Acceso.** Orden lógico de tabulación, nombres legibles para iconos, estados anunciados sin leer el hilo entero, foco devuelto al origen tras diálogo, movimiento reducido, contraste y texto ampliado. Botón principal único por decisión. Mantener el borrador por hilo y por modo solo en memoria.

## Recorridos de aceptación

| Pantalla y referencia | Requisito comprobable | Tickets |
|---|---|---|
| [Espera](../diseno/01-escritorio.png) | Entradas de ambos canales, motivo, reloj y bot detenido. Al llegar otro mensaje la espera conserva su origen | UI01, UI03, UI05 |
| [Tomada](../diseno/02-escritorio-atencion.png) | Se mueve a Mis chats. Nota privada tiene otro fondo, acción y borrador. Dos pestañas no pueden enviar como dueñas distintas | IN02, IN04, UI04, UI05 |
| [Asistente](../diseno/03-escritorio-asistente.png) | Editar borrador, comparar, simular, publicar y restaurar sin sobrescribir una versión ajena | IA07, UI07 |
| [Lista móvil](../diseno/04-movil-bandeja.png), [chat](../diseno/05-movil-chat.png) y [respuesta](../diseno/06-movil-respuesta.png) | Volver conserva búsqueda, posición, historial y texto por hilo. Ayuda y canal aparecen como texto accesible | UI03–06 |
| [Bolsa y confirmación](../diseno/07-movil-carrito.png) | Referencia, cantidad y precio, envío pendiente, canal y vigencia. Preparar no envía. Cambio de precio exige aceptación nueva | SALE01–03, SALE07 |
| [Tableta](../diseno/08-tableta.png) | Cambio chat y detalle sin cortar textos ni perder la selección. Verificar 760, 761, 1120 y 1121 px útiles | UI06 |
| [Instagram y pedido](../diseno/09-escritorio-instagram.png) | Pago acreditado y cambio de dirección pendiente de bodega. No presentar una guía como confirmación de entrega | POS01, POS02, SALE07 |
| [Seguimiento](../diseno/10-escritorio-seguimiento.png) | Motivo y próxima acción, permiso, bloqueo y cancelación. En móvil usar campos etiquetados | OUT08 |
| [Reportes](../ANALITICA.md) | Canal, período, cobertura, muestra y frescura. Separar comentarios, servicio, pedidos y anuncios. Una métrica ausente no se dibuja como cero | BI10–11 |

Para cada pantalla cubrir carga inicial, vacío, error recuperable, sesión vencida y éxito. Para mutaciones cubrir doble clic, respuesta demorada y conflicto de versión. Probar teclado, foco y navegación a 320, 390, 412, 768, 1024, 1366 y 1536 px. Entregar como mínimo el estado decisivo en móvil y escritorio. Las imágenes son ejemplos, no fuentes de datos de prueba.

# BSC Conversaciones · Diseño de interfaz

**Tarea principal.** Una asesora identifica quién necesita ayuda, entiende la petición y ve los productos implicados antes de contestar. La bandeja mantiene el lenguaje visual de la tienda y reduce el trabajo repetitivo.

## Decisiones a partir de las referencias

- **Tienda BSC.** En las capturas, las ondas negras, la franja rosa, los botones oscuros y los productos sobre fondo blanco identifican la tienda. Se reutilizan el archivo original del logotipo, el icono de cuenta, los colores del tema y fotos de la biblioteca local. El carrito usa filas, importes alineados y separadores como el historial de pedidos.
- **Bandeja única.** De [Kommo](https://support.kommo.com/docs/manage-chat-inbox-in-kommo) se toma la lectura conjunta de canales y el filtrado. La conversación aparece una sola vez. En la propuesta previa se repetía la cola en la derecha y el carrito competía con ella. Aquí los casos prioritarios abren la columna izquierda.
- **Contexto práctico.** La [bandeja de Intercom](https://www.intercom.com/help/en/articles/7911926-customize-the-inbox-to-suit-you-and-how-you-work-best) sirve de referencia para dar espacio a la conversación y permitir ocultar el detalle auxiliar. En BSC ese detalle contiene el carrito, el pedido o la guía, según la etapa.
- **Navegación móvil.** El patrón [lista y detalle de Google](https://developer.android.com/develop/ui/compose/layouts/adaptive/canonical-layouts) permite volver a la lista o abrir la bolsa y regresar sin reiniciar el chat. [Modern Web Guidance de Google Chrome](https://github.com/GoogleChrome/modern-web-guidance) orienta el uso de altura dinámica, consultas de contenedor y proporciones reservadas.
- **Criterio de acabado.** Se aplicaron las pautas de [Impeccable para herramientas de trabajo](https://github.com/pbakaus/impeccable/blob/main/skill/reference/operate.md), la revisión visual de Design Taste y las comprobaciones de legibilidad y uso táctil de UI UX Pro Max. El formato de [design-md de Google Stitch](https://github.com/google-labs-code/stitch-skills/blob/main/plugins/stitch-utilities/skills/design-md/SKILL.md) sirve de referencia para describir formas, color y composición. No se subieron datos ni capturas del cliente a Stitch.

## Composición

| Espacio útil del módulo | Distribución | Navegación |
|---|---|---|
| Desde 1121 px | Lista de 321–425 px, conversación flexible y venta de 319–420 px | Los tres paneles permanecen visibles. Lista, historial y detalle tienen desplazamiento independiente |
| 761–1120 px | Lista de 320 px e historial flexible | Abrir la bolsa sustituye el detalle. Volver conserva el hilo y el texto |
| Hasta 760 px | Una pantalla a la vez | Lista → chat → carrito. Flecha de retorno y Back del navegador retroceden un nivel. Menú principal en la esquina izquierda |

Se propone una **vista amplia dentro del administrador**, con acceso desde BSC → Conversaciones y retorno a WordPress. Los PNG muestran esta modalidad sin las barras normales del administrador. Ofrecer salida visible y conservar autenticación, permisos y avisos importantes. Al implementar, calcular la distribución con el ancho disponible del módulo, incluyendo barras laterales o zoom. Los puntos de corte son hipótesis verificadas visualmente en la maqueta.

### Estructura de la vista

1. **Cabecera.** Franja rosa de 70 px en escritorio y 57 px en móvil. Logotipo BSC y tres destinos estables. La sección activa tiene un subrayado oscuro. Ocultar destinos sin permiso.
2. **Conversaciones.** Buscar y filtrar por canal. Agrupar en Por revisar, Mis chats, Con el bot y Resueltas. Priorizar la espera más antigua dentro de Por revisar. Para supervisores añadir la vista del resto del equipo. Destacar los no leídos con peso y punto. Mostrar canal por distintivo y nombre accesible. Si falta foto, mostrar iniciales.
3. **Chat.** Encabezado con contacto, origen y acciones secundarias. Mensajes entrantes a la izquierda, mensajes de BSC a la derecha con autor, hora y estado. Las fichas de producto muestran miniatura y precio. Eventos internos sobrios, separados del texto entregado.
4. **Traspaso.** Al pedir ayuda, sustituir el editor por motivo, espera, pausa del bot y `Tomar chat`. Al tomarlo el caso se mueve a Mis chats y queda abierto. La respuesta y la nota interna viven en modos separados. El modo de nota cambia fondo y botón a `Guardar nota privada` para evitar envíos de notas a clientes. Devolver al bot y transferir a otra persona se encuentran en el menú de acciones.
5. **Compra.** Mostrar productos, variantes, cantidades, subtotal y flete pendiente. En revisión la asesora puede consultar catálogo. Tras tomar el chat puede editar líneas y preparar el enlace. La confirmación del envío muestra destinatario, canal, resumen, caducidad y cambios de precio. Reservar `Enviar enlace` para ese paso final. Tras el pago mostrar pedido, resultado de conciliación, guía y excepciones.
6. **Asistente.** Edición en borrador y prueba lateral con conversaciones sintéticas. Versionar, comparar y publicar solo con permiso. El apartado de seguridad explica qué límites conserva el servidor aunque cambie el texto.
7. **Seguimiento.** Mostrar motivo, condición, estado y hora. Separar notificaciones de compra de campañas promocionales. En teléfono transformar cada fila en una lista de campos con etiquetas y mantener visible el estado.

## Sistema visual

| Elemento | Decisión |
|---|---|
| Color | `#F7C0CD` en cabecera y selección, `#FDF1F5` en hilo activo, `#FCE6EC` en salidas de BSC, `#F4F4F3` en entradas. Blanco en superficie de trabajo |
| Señales | `#FDF4C6` para espera, `#C7E7F1` para confirmación informativa. Con icono y texto. Colores propios de WhatsApp e Instagram solo en su identificador |
| Texto | Helvetica, Arial, sans-serif. Tinta `#303030` y secundario `#666463`. Escala de 12–13 px en metadatos, 14–16 px en contenido, 19–23 px en títulos. Cifras tabulares para precios y horas |
| Geometría | Bordes planos de 1 px. Márgenes de 26–38 px en escritorio y 16–20 px en móvil. El botón principal conserva la forma redonda de la tienda. Radios asimétricos en mensajes para identificar emisor |
| Imágenes | Fotografías de producto sin recorte y retratos circulares de ejemplo. Iconos lineales consistentes. [Licencia de Lucide](diseno/LICENSE-lucide.txt) |
| Interacción | Foco de 2 px con contraste, etiquetas visibles o nombres accesibles, objetivos de al menos 44 × 44 px también en +/−. Respetar escala de texto, área segura y movimiento reducido |

## Estados que deben implementarse y probarse

| Situación | Respuesta de la interfaz |
|---|---|
| Bandeja vacía | «No hay conversaciones pendientes». Conservar acceso al filtro de resueltas |
| No coincide la búsqueda | Mantener el término y ofrecer limpiar filtros |
| Nuevo mensaje durante lectura | Mantener la posición si la asesora está revisando el historial. Ofrecer saltar al último |
| Dos asesoras toman el hilo | Mostrar quién lo tomó, cerrar el envío y mantener borrador local separado por hilo |
| Fuera de ventana | Bloquear envío libre, explicar el motivo y ofrecer alternativas autorizadas |
| Se perdió la red | Indicar desconexión, conservar el borrador en memoria y revalidar al recuperar la sesión |
| Entrega incierta | Mostrar «Por confirmar» y ruta de revisión. Evitar un segundo envío automático |
| Cambio de precio o falta de stock | Marcar la línea afectada y exigir nueva confirmación del total |
| Pago en revisión | Separar importe recibido, estado de la orden y permiso para despachar |
| Teclado móvil abierto | Mantener el editor visible con altura dinámica y desplazar solo el historial |
| Lectura asistida | Anunciar cambios de asignación y estado mediante regiones de estado y conservar foco al cambiar de vista |

Los PNG representan decisiones de diseño. Las pruebas de teclado, lector de pantalla, foco, desplazamiento, red, acciones, permisos y dispositivos físicos corresponden a la implementación.

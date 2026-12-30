# Chat BSC · Bandeja dentro de WordPress

La referencia es la aplicación que abre **BSC → Chat BSC**. Se integra en el área disponible de wp-admin y conserva barra superior, menú, avisos y controles de WordPress. Las imágenes son capturas de ensayo con contenido ficticio. [Contrato de interfaz](plan/INTERFAZ.md) · [Panel completo](plan/PANEL.md) · [Pruebas reales del rediseño](evidencia/USABILIDAD-OPERARIA.md).

![Bandeja y menú de WordPress en escritorio](diseno/wp-admin/chat-1366x768.png)

[Inicio](diseno/wp-admin/inicio-wp.png) · [Tableta](diseno/wp-admin/chat-768x1024.png) · [Lista móvil](diseno/wp-admin/lista-390x844.png) · [Chat móvil](diseno/wp-admin/chat-390x844.png) · [Venta móvil](diseno/wp-admin/venta-390x844.png) · [Aviso en 320 px](diseno/wp-admin/aviso-320.png)

## Navegación compartida

**Secciones**, arriba a la derecha, abre las áreas que correspondan al rol. En escritorio el acceso directo lleva a Conversaciones desde las otras áreas y a Inicio desde la bandeja. La navegación dentro de cada área usa una lista local cuando hay espacio y un selector en pantallas estrechas. Cada vista se puede abrir por enlace y permite volver con Atrás.

[Menú de secciones](diseno/wp-admin/menu.png) · [Campañas](diseno/wp-admin/campanas-1366.png) · [Ajustes de canales](diseno/wp-admin/ajustes-canales-1366.png)

En **Informes** el período y los resultados van primero. Si faltan registros se ofrece ampliar las fechas. Los detalles del cálculo, las lagunas de información y las cifras provisionales se pueden consultar en el mismo lugar.

[Informe con resultados](diseno/wp-admin/reportes-1366.png) · [Sin datos en escritorio](diseno/wp-admin/sin-datos-1366.png) · [Sin datos en móvil](diseno/wp-admin/sin-datos-390.png)

## Decisiones a partir de las referencias

El equipo reconoce la franja rosa, las ondas y la tipografía de la tienda. La prioridad visual es el nombre, el canal y el turno pendiente. Separar filas con divisores ligeros, fondos planos y selección perceptible. Mantener el menú nativo como única navegación lateral permanente. La información secundaria se consulta bajo demanda.

## Composición

| Ancho útil del módulo | Disposición |
|---|---|
| Más de 1120 px | Cola de 306–380 px, hilo flexible y Venta de 302–402 px solo al abrirla |
| 761 a 1120 px | Lista e hilo. Venta sustituye el contenido necesario sin comprimir el redactor |
| Hasta 760 px | Una vista a la vez. Lista → conversación → bolsa, regreso con borrador, posición y foco |

### Estructura de la vista

La cabecera muestra marca, estado comprobado y acciones autorizadas. Inicio en escritorio, Secciones para destinos secundarios. La lista ofrece búsqueda, filtros de estado y canal, última actividad y distintivos accesibles Web, WhatsApp e Instagram. El hilo conserva autor, tiempo y estado de entrega. El redactor crece de una a cuatro líneas. La nota privada se distingue por texto y estilo. Solo la persona con permiso de venta consulta o altera la bolsa.

## Sistema visual

Usar la raíz del módulo, fuente del sistema y variables de Sass. Rosa de cabecera `#f7c0cd`, fila seleccionada `#fdf1f5`, burbuja saliente `#fbe1e9`, superficies blancas y texto carbón. Reservar colores de canal para distintivos y acompañarlos con nombre accesible. Conservar contraste, foco visible y estados perceptibles sin color. Usar una acción primaria por paso. Las vistas históricas de la carpeta superior no definen la nueva geometría.

## Estados que deben implementarse y probarse

| Situación | Respuesta de la interfaz |
|---|---|
| Bandeja vacía | «No hay conversaciones pendientes». Conservar acceso al filtro de resueltas |
| No coincide la búsqueda | Mantener el término y ofrecer limpiar filtros |
| Nuevo mensaje durante lectura | Mantener la posición si la asesora está revisando el historial. Ofrecer saltar al último |
| Dos asesoras toman el hilo | Mostrar quién lo tomó, cerrar el envío y mantener borrador separado por hilo solo mientras siga autorizado |
| Fuera de ventana | Bloquear envío libre, explicar el motivo y ofrecer alternativas autorizadas |
| Se perdió la red | Indicar desconexión, conservar el borrador en memoria y revalidar al recuperar la sesión |
| Entrega incierta | Mostrar «Por confirmar» y ruta de revisión. Evitar un segundo envío automático |
| Cambio de precio o falta de stock | Marcar la línea afectada y exigir nueva confirmación del total |
| Pago en revisión | Separar importe recibido, estado de la orden y permiso para despachar |
| Teclado móvil abierto | Mantener el editor visible con altura dinámica y desplazar solo el historial |
| Lectura asistida | Anunciar cambios de asignación y estado mediante regiones de estado y conservar foco al cambiar de vista |

Los PNG representan decisiones de diseño. Las pruebas de teclado, lector de pantalla, foco, desplazamiento, red, acciones, permisos y dispositivos físicos corresponden a la implementación.

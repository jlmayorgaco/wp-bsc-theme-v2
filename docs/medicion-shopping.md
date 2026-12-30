# Medir ventas y revisar Google Shopping

## Antes de publicar

1. Probar el candidato en una copia aislada. Mantener Wompi en Sandbox. Usar un destino de Analytics de ensayo y bloquear mensajes a clientes. Comprobar que cada página carga una sola etiqueta con el ID previsto.
2. Revisar que el caché de página y el CDN respeten `bsc_option`. Abrir dos presentaciones del mismo producto en incógnito y en orden inverso. Contrastar nombre, precio vigente, oferta, atributos seleccionados, bolsa y checkout. Un enlace vencido debe mostrar un aviso y permitir una nueva elección.
3. Validar el [marcado de variantes](https://developers.google.com/search/docs/appearance/structured-data/product-variants?hl=es) en la [prueba de resultados enriquecidos](https://search.google.com/test/rich-results). Mantener una URL canónica común si las variantes comparten ficha. Contrastar el HTML y el XML con una referencia sin variantes, una en oferta y otra agotada.
4. Seguir [el proceso de publicación](../DEPLOYMENT.md). Comparar el código servido, vaciar la caché necesaria y repetir las comprobaciones. Si divergen las ofertas, detener la promoción afectada hasta conciliarlas y aplicar la reversión acordada.

## Embudo y atribución

En GA4 → Explorar → Exploración de embudos, crear un embudo abierto para incluir entradas directas a producto. Usar pasos indirectos y desglosar por dispositivo, fuente y medio de sesión. Comparar también con un embudo cerrado desde la lista. Seguir [las definiciones de comercio de GA4](https://developers.google.com/analytics/devguides/collection/ga4/ecommerce?hl=es).

| Etapa | Evento | Revisión |
|---|---|---|
| Catálogo | `view_item_list`, `select_item` | Lista, artículo y posición correctos tras filtrar. Separar `sold_out_alternatives` para las alternativas. |
| Ficha | `view_item` | Verificar artículo, variante de entrada y precio efectivo. |
| Bolsa | `add_to_cart`, `remove_from_cart`, `view_cart` | Usar cantidades confirmadas. La visita a la bolsa puede omitirse en una compra directa. |
| Checkout | `begin_checkout`, `add_shipping_info`, `add_payment_info` | Comprobar método único, recarga y reintento. Tras 30 minutos sin actividad del checkout se admite un nuevo intento de la misma bolsa. |
| Errores | `checkout_error` | Distingue validación, ciudades, transporte, recálculo, envío del pedido y apertura de la pasarela. Los resultados bancarios se consultan en la conciliación del proveedor. |
| Venta | `purchase`, `refund` | Revisar ID de transacción, artículos, impuestos, transporte, valor y COP. Reconciliar devoluciones parciales. |
| Asesoría | `whatsapp_click` | Es intención de contacto. El parámetro `placement` distingue la ficha agotada con `sold_out`. |

Probar con y sin consentimiento. El rechazo debe impedir el envío opcional y permitir comprar. En DebugView comprobar una sesión autorizada de ensayo. Las pruebas de Sandbox están excluidas de los pagos reales de GA4. Validar el formato con [Measurement Protocol](https://developers.google.com/analytics/devguides/collection/protocol/ga4/validating-events?hl=es) en un entorno separado. No introducir datos financieros ni compras ficticias en la propiedad comercial.

En **BSC → Conversión**, Wompi muestra el estado actual por día de creación. El denominador de fallidos y pendientes son los pedidos de ese día, no los intentos de tarjeta. Una cancelación se marca vencida solo si se registró la tarea automática. Comparar con la pasarela. El panel de GA4 agrupa pagos verificados y devoluciones por su propia fecha. HTTP 2xx significa recepción técnica. Puede existir envío del navegador sin constancia del servidor. Conciliar por transacción y fecha, excluir pruebas y separar versiones anteriores, consentimiento, bloqueadores y retrasos de procesamiento.

### Control diario de lectura

Con Node 20 o posterior, usar un proceso autorizado con acceso de lectura a la propiedad y la [Google Analytics Data API](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/properties/runReport). Inyectar `BSC_GA4_PROPERTY_ID` numérico y `BSC_GA4_ACCESS_TOKEN` temporal de OAuth con alcance `analytics.readonly`. El secreto de Measurement Protocol sirve para envíos y no concede acceso a informes. No guardar credenciales en Git ni pasarlas por argumentos.

```sh
node tools/bsc-ga4-daily.cjs
node tools/bsc-ga4-daily.cjs 2026-12-28 28
```

El primer comando devuelve siete días completos con dos días adicionales de espera, en horario de Colombia. El segundo acepta fecha final y número de días de 1 a 90. Examinar `notes` y `daily[].checks`. Son señales para investigar. Los conteos de eventos no equivalen a usuarios únicos ni a una tasa de abandono. Para programarlo se requiere un ejecutor autorizado que renueve OAuth. No se instala una tarea recurrente al activar el tema.

### Conectar el perfil local de Windows a GA4

El propietario de la aplicación debe habilitar Google Analytics Data API y crear un cliente OAuth de escritorio. El usuario necesita acceso de lectura a la propiedad y, si la aplicación está en pruebas, figurar en su lista de prueba. La autorización de Google se aplica a las propiedades accesibles a la cuenta. El programa guarda un solo ID de propiedad para los informes de BSC.

1. Mantener el JSON descargado de Google fuera de WordPress, Git y carpetas sincronizadas. Ejecutar `node tools/bsc-ga4-connect.cjs ID_NUMERICO RUTA_JSON` sustituyendo ambos argumentos. Solo se pasa la ruta.
2. Abrir la dirección local de un solo uso en el navegador, elegir la cuenta autorizada y comprobar el alcance `analytics.readonly`. La aplicación usa OAuth de escritorio con PKCE y espera diez minutos. Antes de guardar la autorización comprueba una consulta real.
3. Windows protege el cliente y la renovación con DPAPI para el usuario actual en `%LOCALAPPDATA%\BSC\ga4\reports.dpapi`. Mantener la copia del JSON original bajo custodia segura. El comando de informes usa el perfil automáticamente si no hay credenciales por variables de entorno.
4. Ejecutar `node tools/bsc-ga4-daily.cjs 2026-12-28 7 --segments` para añadir dispositivo, navegador, canal, campaña y producto. No publicar resultados reales en el repositorio. Una dimensión ausente o sujeta a umbral limita la cobertura. Google puede omitir cifras. Comparar la compra por fecha con el cierre de WooCommerce y la cobertura separada de Wompi.
5. Para retirar el acceso, revocar la autorización en la cuenta de Google y quitar el archivo cifrado local. En modo de prueba Google puede requerir volver a autorizar después de siete días. [Guía de OAuth de escritorio](https://developers.google.com/identity/protocols/oauth2/native-app) y [política del modo de prueba](https://support.google.com/cloud/answer/15549945).

Para renovar un permiso vencido en el mismo equipo, ejecutar `node tools/bsc-ga4-connect.cjs ID_NUMERICO --renew`. El cliente se lee del perfil protegido de la misma propiedad. El permiso anterior solo se reemplaza cuando Google acepta la nueva autorización y la lectura de prueba funciona.

El desglose por canal cuenta eventos agrupados por el canal de la sesión. El desglose por producto usa las métricas de unidades `itemsViewed`, `itemsAddedToCart`, `itemsCheckedOut` e `itemsPurchased`. Una acción puede incluir varias unidades. Una respuesta sin filas no permite determinar si faltó actividad o medición.

La dimensión de evento `checkout_stage` clasifica los códigos de formulario y pasarela. Los totales anteriores a su registro no permiten reconstruir cada etapa. Después de registrarla revisar una vez que Google procese eventos nuevos y contrastar `checkout_error` con la suma desglosada. No transmitir texto de errores, identificadores de pago o valores de los campos.

En [#87](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/87), `shipping` identifica un rechazo de dirección o método de entrega marcado por WooCommerce. Un recálculo fallido corresponde a `order_review`. Los demás fallos al enviar el pedido usan `order_submission`. Un mismo rechazo de envío se cuenta una sola vez. El lector diario muestra en `checkout_error_coverage` los eventos clasificados y los que carecen de etapa. Un valor `null` indica que falta detalle o que el total y el desglose son incompatibles.

Para [#86](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/86), al proporcionar el informe diario mediante `BSC_GA4_DAILY_FILE`, el cierre incluye `ga4_comparison`. Cada diferencia resta el conteo del servidor a los eventos de GA4 del mismo día de Colombia. Se contrastan inicios, pedidos creados y pagos web por separado. Consentimiento, reintentos y tiempos de procesamiento pueden explicar diferencias. Estas cifras no permiten atribuir una venta individual ni deducir abandonos. Consultar el campo `wompi` para los resultados de transacciones conocidas por fecha de creación del pedido.

### Comparación de fichas desde Instagram

Para sesiones de Instagram orgánico dirigidas al mismo producto disponible, conservar el precio publicado y la misma selección de catálogo. Usar la URL canónica del producto y los parámetros `utm_source=instagram&utm_medium=social&utm_campaign=bsc_ficha&utm_content=compacta` para el diseño móvil compacto. Sustituir el último valor por `habitual` para la ficha estándar. Las etiquetas identifican dos enlaces. No reparten tráfico ni inician una campaña. La presentación funciona sin aceptar analítica. La atribución depende del consentimiento.

Comparar periodos, productos y audiencias equivalentes. Revisar el acceso a variantes, el estado de agotado, las adiciones y las compras confirmadas. No interpretar los conteos de eventos como usuarios únicos. Para suspender la prueba basta con volver a enlazar la ficha canónica.

## Operación del catálogo

- Según [VEN-02 #135](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/135), el feed omite las ofertas agotadas, incluidas las temporales. Cada oferta vuelve con su ID al reponer. Si una presentación se agota, las demás siguen disponibles. Los encargos que aún admiten compra se conservan como `backorder`. Verificar el XML publicado y la siguiente lectura de Merchant Center por separado.
- En **Productos → Google Shopping**, buscar por nombre o ID. Revisar las referencias con stock y demanda primero. Abrir cada enlace y contrastar la presentación con su envase y la foto disponible. Comprobar que cada tono se vea correctamente en la imagen usada. La vista permite detectar omisiones internas. La aprobación se consulta en Merchant Center.
- En **Datos del producto → Inventario**, guardar primero los tonos y tamaños y después sus GTIN o MPN reales. Revisarlos al renombrar la presentación. El dígito de control válido no demuestra titularidad. No reutilizar códigos entre tamaños ni sustituirlos por SKU internos. En **Productos vinculados**, escoger hasta tres alternativas revisadas. Si no hay sustituto, dejar la selección vacía.
- Comprobar la fuente existente `/?feed=bsc-google-merchant` y el historial de IDs antes de cambiar de versión. Las combinaciones BSC usan IDs individuales. Revisar correspondencia con las campañas y evitar duplicar fuentes. Verificar dominio, país de venta, idioma, COP, imágenes, tiempos y tarifas de envío, cambios y devoluciones, contacto y [fichas gratuitas](https://support.google.com/merchants/answer/9199328?hl=es). No anunciar agotados como comprables.
- Tras la descarga, comprobar en Merchant Center la cantidad de artículos aprobados, limitados y rechazados, por motivo y destino. Revisar diez referencias en ficha, XML y checkout. En Search Console inspeccionar una URL de producto, su categoría, una página paginada y la portada. Comparar consultas, impresiones, clics y CTR con los 28 días previos.

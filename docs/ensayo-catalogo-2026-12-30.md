# Ensayo de catálogo y ofertas del 30 de diciembre de 2026

## OPS-06 · Lote para revisión en OPS-05

La versión que sirve la tienda es `6af323d08f602460c195b89c2a77fffc8036991b`. El árbol de archivos de esa versión coincide con el de la base de MVP2, `e322f6e2a7491bca71ef38424f8ee9b9139a3290`. Se preparó el candidato `f03467a8e05bd71c4281b1e6175ab8c1f57f1660` en un directorio de trabajo con HEAD separado.

Solo cambian dos archivos de ejecución. El resto del lote contiene las tres pruebas de PHP que figuran abajo, este informe y el plan. Cualquier cambio adicional requiere volver a comparar el alcance antes de publicar.

| Archivo | Cambio |
| --- | --- |
| `inc/seo/meta.php` | Mantiene un único índice propio en la respuesta de WordPress, conserva otros mapas y separa las reglas de rastreadores específicos. |
| `plugins/bsc-importer/admin/seed-products.php` | Limpia las marcas editoriales de la descripción corta y de los ingredientes antes de guardar. |

### Entorno y reversión

Se compararon WordPress 7.1.5, WooCommerce 11.3.2, Wompi 3.2.1, departamentos y ciudades 1.2.1, complemento de catálogo 1.0.1, pedidos HPOS y moneda COP. Se comprobaron los archivos PHP de los complementos de pago, ciudades y catálogo contra la instalación. En la réplica se inhabilitaron credenciales de administración ajenas al ensayo. La réplica usa PHP 8.3.38 con el búfer de salida de 4096 bytes del servidor, que ejecuta PHP web 8.3.36. Se ensayó el comportamiento del tema sin reproducir la infraestructura de red del alojamiento.

En producción no hay caché persistente de objetos ni caché de página de WordPress activada. La portada y la tienda permiten caché compartida. Bolsa y checkout devuelven respuestas privadas. WP-Cron está habilitado y el inventario no detectó tareas con más de 15 minutos de demora. En ensayo se desactivaron la ejecución automática de tareas y los envíos al exterior. Solo se usaron datos ficticios de WooCommerce.

1. Restaurar en la réplica los dos archivos de la base y registrar las opciones de pago, envío y tienda, además de los estados e importes de pedidos y devoluciones.
2. Aplicar ambos archivos del candidato y verificar el contenido frente a Git. En Chromium y WebKit a 390 × 844, entrar a la portada, abrir Skin Care, filtrar por piel grasa de dos fichas a una, elegir la crema, agregar una unidad y abrir checkout. Ambos mostraron Wompi y un único botón de pago.
3. Crear un pedido pendiente con un intento simulado después del cambio. Volver a los archivos de la base sin restaurar la base de datos. Comprobar los 12 registros previos, el nuevo pedido y su intento, las opciones y el envío. Repetir el recorrido en los dos navegadores.
4. Reaplicar el candidato y comparar de nuevo los registros y opciones. Se conservaron en todas las comprobaciones. Retirar solo el pedido de prueba. No hubo cobro ni envío de formularios de pago.

| Comprobación con PHP 8.3 | Resultado |
| --- | --- |
| `tests/storefront-seo-integration.php` | 29 comprobaciones |
| `tests/shopping-integration.php` | 37 comprobaciones |
| `tests/checkout-shipping-integration.php` | 29 comprobaciones |
| `tests/wompi-woocommerce-integration.php` | 32 comprobaciones con respuestas de prueba interceptadas y HPOS local |
| `tests/importer-description-cleaning.php` | Alta y actualización con y sin marcas editoriales |

Las cuatro pruebas de integración necesitan una instalación de ensayo de WordPress con WooCommerce y `BSC_LOCAL_INTEGRATION=1`. Ejecutar la última por separado con `php -n tests/importer-description-cleaning.php`. Ninguna prueba recibe claves de producción.

## CAP-11 · Comparación de presentaciones

El XML generado directamente en el servidor, en una transacción de solo lectura, coincide byte por byte con el [RSS público](https://bubblesskincare.com/?feed=bsc-google-merchant). La huella SHA-256 del corte es `500daaab53baf061a19837353f53fcd9dbcbee0fb5f4f3f49af7751eb1cb1182`. Contiene 654 ofertas con enlaces distintos y cero marcas editoriales.

| Comprobación | Resultado del corte |
| --- | --- |
| Muestra histórica | 76 de 76 fichas con HTTP 200 sin redirecciones y 76 resultados de Store API. Las 105 ofertas de esas fichas se encontraron en el XML. |
| Precio inicial | Coincidió con Store API y con el mínimo de la presentación disponible en las 74 fichas con existencias. Las otras dos coincidieron como agotadas y conservaron su precio informativo. |
| Enlaces con `bsc_option` | Se abrieron los 126 enlaces de 87 productos. Los 126 respondieron 200, seleccionaron la clave anunciada y coincidieron en precio visible, moneda COP y oferta estructurada con disponibilidad en stock. |
| Cambio de precio y agotamiento | En ensayo se cambió el precio manteniendo la misma URL y se verificó la renovación de la clave de caché. Al agotar la presentación desapareció del XML regenerado y quedó disponible la otra. |

Para repetir el cotejo, conservar la consulta completa del enlace. Comparar el precio promocional cuando exista y el precio normal en el resto, leyendo los decimales del RSS en COP. En la ficha comprobar la clave seleccionada, el precio efectivo y la oferta de la misma URL en Product o ProductGroup. Comparar por separado el precio inicial de la ficha sin parámetros. Por ejemplo, en [Reedle Shot](https://bubblesskincare.com/product/reedle-shot-vt-cosmetics/) el sobre de 2 ml costaba 12.900 COP y la otra presentación 139.900 COP. Ambas coincidían con su oferta.

Este cotejo complementa el ensayo previo de bolsa y checkout con 16 presentaciones sintéticas. En la tienda pública solo se hicieron lecturas del catálogo. CAP-07 mantiene la revisión de la fuente que descarga Google, los identificadores y el diagnóstico de aprobación de Merchant Center.

## CAP-01 y CAP-02 · Trabajo pendiente

El índice y los tres mapas hijos pasaron dos lecturas XML estrictas con 9 páginas, 373 productos y 231 categorías. El servidor responde a `/robots.txt` antes de WordPress y omite el índice. Verificar por separado esa ruta y `/?robots=1`. La corrección del tema solo afecta la segunda cuando el alojamiento intercepta la primera. Antes de cambiar la respuesta del alojamiento, conservar sus reglas y comprobar que haya una sola directiva `Sitemap: https://bubblesskincare.com/wp-sitemap.xml`. Queda confirmar las lecturas de Search Console.

Se guardó una copia privada de las descripciones cortas afectadas y se ensayaron la limpieza y la reversión de las 23, con 13 productos disponibles en este corte. La copia y el contenido de los productos quedan fuera del repositorio. No se modificaron fichas, precios ni existencias de producción. Falta validar inventario físico y aplicar la corrección de origen con autorización.

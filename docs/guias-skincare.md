# Guías de skincare y asesoría online

El blog usa páginas de WordPress. La sección vive en `/blog/` y cada guía es una hija directa. Así se conserva el mapa nativo de páginas y las reglas de privacidad actuales. La asesoría vive en `/asesoria-skincare/`.

## Doce guías para revisión editorial · #351

El lote queda en `tools/seo/guide-drafts.php`. El tema y los comandos de lanzamiento habituales no publican estas doce páginas. Para preparar copias editables en WordPress se usa el siguiente comando desde la raíz del sitio.

```sh
wp eval-file wp-content/themes/wp-bsc-theme-v2/tools/seo/install-guides.php draft demanda --use-include
```

Se reutiliza el índice del blog o se crea en borrador si falta. El instalador conserva el contenido y el estado de páginas ya gestionadas y se detiene si hay rutas ajenas. El calendario es una propuesta de dos guías semanales tras aprobar temas y tono. No programa publicaciones.

| Semana | Primera guía | Segunda guía |
| --- | --- | --- |
| 1 | Rutina coreana para piel grasa en tres pasos | Limpiador coreano en gel o espuma, ¿cuál elegir? |
| 2 | Cómo elegir hidratante para usar antes del maquillaje | Protector solar coreano con color o sin color |
| 3 | Qué skincare llevar de viaje en un neceser pequeño | Cómo comparar el precio por mililitro de tu skincare |
| 4 | Rutina coreana de noche con dos productos | Skincare mini o tamaño completo para probar una marca |
| 5 | Cómo usar un tónico coreano en tu rutina | Protector solar en barra o en crema para llevar en la bolsa |
| 6 | Cómo regalar skincare coreano sin adivinar el tipo de piel | Qué revisar si tu producto de skincare está agotado |

Antes de publicar una por una, revisar en vista previa el texto, la descripción y las presentaciones disponibles. La selección de `bsc_guide_selections()` se filtra al mostrar cada página. Si falta un producto, se oculta. La guía del tónico enlaza los pasos que lo acompañan. Revisar si conviene añadir un tónico del catálogo aprobado.

Con el índice y cada guía publicados, comprobar URL canónica, datos de BlogPosting, enlaces y sitemap. Registrar fecha, URL, primera impresión, clics y consultas por URL en Search Console. Una página en borrador no aporta evidencia de impresiones. Para retirar una guía, volverla a borrador sin borrar la edición.

## Medición de la guía de selección y las alternativas

En un episodio con permiso de analítica, la ficha reconoce la última selección válida de ese producto durante 30 minutos. Para la categoría se requiere un referente local que coincida con la ruta de la categoría del producto. Un navegador que omita el referente puede dejar esa visita sin atribuir. Para un sustituto se comprueba la relación editorial y el inventario al entrar. La guía enlaza sin enviar el referente con las preferencias.

Comparar en GA4 las sesiones elegibles por `item_list_id` de artículo con selección, alta en bolsa y compra. Los valores son `skin_guide`, `catalog` y `sold_out_alternatives`. La bolsa vincula la elección a la clave de línea que aceptó WooCommerce. Si se retira el permiso antes del pedido, la línea no recibe esa etiqueta. Una devolución hereda la lista de la línea original. No sumar sesiones de listas distintas como si fueran personas únicas.

## Lanzamiento

1. Revisar en WordPress las nueve páginas de lanzamiento, la tarifa y el plazo para redimir la asesoría, la dirección y el horario. Comparar con preguntas frecuentes y el perfil de Google. El horario del showroom es de lunes a sábado de 10 a. m. a 6 p. m. La atención online tiene su propio horario.
2. Seguir [el proceso de revisión del tema](../DEPLOYMENT.md). Confirmar la versión publicada antes de activar las páginas en la raíz de WordPress con WP-CLI.

    ```sh
    wp eval-file wp-content/themes/wp-bsc-theme-v2/tools/seo/install-guides.php publish --use-include
    ```

    El modo `draft` prepara borradores. El modo `publish` comprueba que se cargó la plantilla y activa los borradores marcados por el instalador. Conserva las ediciones en WordPress y rechaza conflictos de rutas. La publicación es explícita e independiente del despliegue. Comprobar las nueve líneas de salida. Si se interrumpe, revisar los estados antes de repetir.
3. Renovar la caché de las páginas afectadas. Verificar sin sesión la portada, el catálogo, contacto, preguntas frecuentes, talleres, asesoría, índice y siete guías. Comprobar HTTP 200, un título principal, URL canónica, mapa de páginas, enlaces, fotos, precios y disponibilidad. Revisar la presentación móvil y las rutas con y sin productos en stock.
4. En Search Console comprobar el mapa e inspeccionar las URL principales. Revisar el informe de indexación en los días siguientes. En Merchant Center comprobar las fichas gratuitas, sus diagnósticos y los envíos a Colombia. Registrar el GTIN real de cada tamaño y tono según el envase o proveedor. Conservar los ceros iniciales.
5. Si se debe revertir, pasar primero las guías a borrador y luego el índice y la asesoría. Revisar los enlaces editoriales, limpiar caché y seguir el procedimiento de reversión del tema. El instalador conserva los contenidos editados.

## Edición y medición

En **Páginas** crear una guía como hija directa de **Guías de skincare coreano**. Escribir una pregunta real de compra, una respuesta breve, criterios verificables y enlaces a los productos o categorías pertinentes. Completar extracto, metadescripción e imagen destacada. Revisar el resultado en móvil. Las selecciones automáticas se mantienen en `inc/seo/guides.php`. La ficha de servicio y los horarios requieren revisión conjunta del texto visible y de los datos estructurados cuando cambien las condiciones.

Cada semana revisar las consultas de Colombia y separar las que incluyen Bubbles de las búsquedas de categoría, marca de cosméticos, producto y ubicación. Comparar ventanas de 28 días. Priorizar páginas con impresiones y pocos clics. Comprobar qué guías llevan a una ficha, una asesoría o una visita. Los eventos `bsc_directions_click`, `bsc_showroom_stock_click`, `bsc_consultation_click`, `bsc_workshop_dates_click`, `bsc_workshop_notice_click` y `bsc_guide_product_click` miden clics con consentimiento. Contrastar los pedidos pagados en WooCommerce con las compras de GA4 que tengan consentimiento. Separar showroom y web.

## Pruebas locales

Usar la instalación de desarrollo en `bsc.local` y PHP configurado por Local. Estos comandos crean las páginas que falten solo en esa instalación.

```powershell
$env:BSC_LOCAL_INTEGRATION = '1'
php tools/seo/install-guides.php publish
php tests/storefront-seo-integration.php
$env:PLAYWRIGHT_BASE_URL = 'https://bsc.local'
$env:BSC_REQUIRE_GUIDES = '1'
$env:PW_ENABLE_WEBKIT_GATE = '0'
npx playwright test tests/e2e/regression/seo-guides.spec.js --workers=1
$env:PW_ENABLE_WEBKIT_GATE = '1'
npx playwright test tests/e2e/regression/seo-guides.spec.js --workers=1
```

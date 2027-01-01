# Lote 16 · #315, VEN-12 (#143) y #369

Base `7c74ea58832b92363d6d1c265c102d26e42da61d`. Estado de los tres puntos: **parcial**. Quien preparó este cambio no ejecutó comandos ni pruebas. No hubo SSH, producción, datos reales ni participantes.

## Controles

| Control | Quién | Resultado |
| --- | --- | --- |
| `php tests/lote-16-local.php` | Coordinador | 62 correctas, 0 fallidas |
| `node --test tests/ux/compra-sin-ayuda.test.cjs` | Coordinador | 4 de 4 correctas: dos en Chromium y dos en WebKit; 0 fallidas, 0 omitidas |
| `php -l` y `node --check`, sobre los cambios aplicables | Coordinador | Correctos (solo sintaxis) |
| `git diff --check` | Coordinador | Correcto |

Los resultados corresponden a esta versión del código y de las pruebas. Quien redactó este documento no los ejecutó, y la revisión de Opus fue solo de lectura y búsqueda. Los casos de la guía cubren, con sesiones sintéticas, los datos guardados por la versión anterior, la exclusión de ensayos, la persistencia de la marca, los importes erróneos y la exportación. No son observaciones con personas. Después de los controles solo cambió este documento: repetir `git diff --check` antes del commit.

## Comandos

```sh
php -l tools/bsc-deploy-precheck.php
php -l tests/lote-16-local.php
php -l admin/bsc-product-edit-page.php
php -l admin/bsc-products-page.php
php tests/lote-16-local.php
node --test tests/ux/compra-sin-ayuda.test.cjs
git diff --check
```

Registro compartido pendiente: añadir `php tests/lote-16-local.php` en `.github/workflows/checkout.yml`, junto a `php tests/contact-permission.php`. La prueba de la guía ya está registrada.

## #315 · Duplicación retirada

| Regla | Antes | Ahora | Prueba |
| --- | --- | --- | --- |
| Saneado de precio (riesgo: importes distintos según la pantalla) | Tres copias idénticas: `inc/woocommerce.php`, tabla de productos y editor de variantes | `bsc_product_variants_sanitize_price_value` | `tests/lote-16-local.php` |
| Variante activa | Copia en el editor equivalente a `bsc_product_variant_bool` | `bsc_product_variant_bool` | `tests/lote-16-local.php` |

Se conserva `bsc_sanitize_product_price_value` como nombre de la tabla de productos y delega en la regla única. La prueba carga las funciones reales de cada archivo, con dobles solo para WordPress y WooCommerce. No sustituye una edición de producto en un WordPress local: falta guardar una variante desde el editor y un precio desde la tabla.

### Deuda identificada que no se cambió

| Deuda | Por qué sigue | Alcance | Responsable |
| --- | --- | --- | --- |
| Color hexadecimal en `bsc_product_edit_normalize_color_hex` y `bsc_product_variants_normalize_hex` | No son equivalentes: solo la segunda aplica `sanitize_text_field`, así que cambia qué entradas sucias se rechazan | Editor de producto y matriz | Sin asignar |
| Neutralización de fórmulas CSV en `bsc_csv_safe_value` y `bsc_influencer_csv_cell` (riesgo) | Difieren ante espacios, tabulador y retorno iniciales. Unificar exige decidir la regla más estricta | Exportaciones de administración | Sin asignar |
| Copias de la regla CSV en informes de Chat | Fuera de este lote | `plugins/bsc-chat` | Sin asignar |

El criterio de responsable de #315 sigue abierto hasta que el coordinador asigne estas filas y el reparto del riesgo por archivo.

### Recuento WPCS

Línea base aportada por el coordinador (PHPCS 3.13.6, sin cambios de este lote): 16.815 infracciones de 182 reglas; 9.459 marcadas como corregibles automáticamente. No se volvió a medir.

Suma, sobre ese reporte, del subconjunto de seguridad y base de datos que usa `ROADMAP_BSC.md`:

| Control | Infracciones |
| --- | ---: |
| `ValidatedSanitizedInput` | 131 |
| `NonceVerification` | 103 |
| `DirectDatabaseQuery` | 155 |
| `PreparedSQL` | 97 |
| `EscapeOutput` | 88 |
| **Riesgo** | **574** |
| Resto (estilo, documentación, nombres, compatibilidad y otros) | 16.241 |

El roadmap registra ese subconjunto en verde el 2026-05-25. Según este reporte ya no lo está. Son avisos por revisar en su contexto, no vulnerabilidades confirmadas. El reporte por regla no dice en qué módulo están.

```sh
composer run lint:wpcs -- --parallel=1 --report=source
composer run lint:wpcs -- --parallel=1 --report=summary --sniffs=WordPress.Security.ValidatedSanitizedInput,WordPress.Security.NonceVerification,WordPress.Security.EscapeOutput,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
composer run lint:wpcs -- --parallel=1 --report=source tools/bsc-deploy-precheck.php admin/bsc-product-edit-page.php admin/bsc-products-page.php
```

El segundo comando entrega el reparto del riesgo por archivo, necesario para asignar responsables.

## VEN-12 · Prevalidación

`tools/bsc-deploy-precheck.php`, con procedimiento y plantilla del lote en `DEPLOYMENT.md`.

La plantilla del lote se mantiene solo en `DEPLOYMENT.md`.

| Criterio | Prueba |
| --- | --- |
| Bloquea SHA candidato, SHA publicado o contenido distinto | `tests/lote-16-local.php` |
| Bloquea reversión de código o de datos ausente, ensayo de otro candidato y plantilla sin completar | Igual |
| La plantilla de `DEPLOYMENT.md` es JSON válido y, una vez completada, pasa | Igual |
| No escribe y rechaza rutas de red o con envoltorio | Igual: instantánea de archivos y revisión de llamadas |

Límites: las copias y los valores guardados son declaraciones; el listado del lote no se descubre solo. Faltan el acceso SSH, inventario, copias, ensayo de reversión, publicación, purga de caché y comprobaciones en móvil, Wompi y GA4.

## #369 · Guía de observación

Dos defectos corregidos en `tests/ux/compra-sin-ayuda.html`:

- No había forma de marcar un ensayo: una práctica en el mismo navegador contaba como participante. Ahora se marca, queda fuera de todos los recuentos y el resumen informa `ensayosExcluidos`.
- Un importe incorrecto en una sesión incompleta se mostraba como cero errores. Ahora cuenta.

Los datos guardados con la versión anterior se conservan. La marca es manual: quien observa debe activarla antes de practicar. Faltan las cinco observaciones con personas y la repetición.

## Reversión

Revertir el commit del lote. No hay cambios de base de datos ni de opciones. La versión anterior de la guía ignora la marca de ensayo y volvería a contar esas sesiones: descargar el resumen o vaciarlas antes de volver atrás.

# Ensayo privado de combos y complementos BSC

Este ensayo prepara una lista revisable con reglas explícitas de compatibilidad. No añade productos a la bolsa, no cambia precios ni cupones y no activa recomendaciones en la tienda.

## Piezas del ensayo

- `inc/product/complement-preview.php` arma sugerencias reversibles, exige evidencia y aprobación, descarta duplicados y consulta disponibilidad vigente. Para variaciones Woo exige el ID de variación exacto. Para opciones BSC exige `variant_key` de la matriz actual y stock positivo de bodega/tienda.
- `tools/bsc-complement-preview.php` lee JSON únicamente por stdin mediante WP-CLI, con un límite de 64 KiB. Rechaza campos desconocidos y texto libre en reglas. El sitio solo se consulta. No se escribe.
- `tests/complement-preview.php` ejercita compatibilidad, stock simple y por variante BSC, cantidades por componente, duplicados, combinaciones incompletas, margen sin costo, reversibilidad y validación de entradas.
- `inc/woocommerce.php` calcula el umbral a partir del subtotal físico después de descuentos, quita envío gratis bajo el mínimo y aplica la tarifa del destino. `inc/shipping-rates.php` y `inc/checkout-review-summary-helpers.php` generan el texto y progreso con la misma configuración.

## Entrada JSON

El objeto raíz admite únicamente las claves de la tabla.

| Clave | Tipo y regla |
| --- | --- |
| `source_ids` | Lista obligatoria de 1 a 100 IDs enteros positivos, únicos al normalizar. WP-CLI comprueba que cada fuente exista, sea pública, comprable y tenga stock. |
| `existing_ids` | Lista opcional de hasta 100 IDs enteros positivos ya presentes en la bolsa. Se usan para excluir duplicados. El valor predeterminado es `[]`. |
| `rules` | Lista obligatoria de hasta 100 reglas de pares compatibles. Puede estar vacía. |
| `combos` | Se admiten hasta 20 combos completos. Por defecto `[]`. |
| `limit` | Entero opcional entre 0 y 20. Por defecto `5`. |

Este ejemplo de regla sirve para `rules` y `combos[].components`.

```json
{
  "source_id": 101,
  "product_id": 202,
  "approved": true,
  "reason_code": "routine_pair",
  "evidence_ref": "BSC-95-R1",
  "variant_key": "tono-01",
  "gross_item_revenue_cop": 48000,
  "discount_cop": 0,
  "cogs_cop": 22000,
  "incremental_shipping_cop": 0,
  "minimum_contribution_rate": 0.25
}
```

`source_id` debe estar en `source_ids`. `product_id` es un ID entero positivo. `approved` debe ser `true`. `reason_code` solo puede ser `routine_pair`, `bundle_component` o `cross_sell`. `evidence_ref` debe seguir `BSC-[A-Z0-9][A-Z0-9_-]{1,32}`. No se aceptan motivos libres, nombres de clientes, correos, teléfonos ni campos adicionales.

Para un producto Woo variable, usa `variation_id` con la variación que se revisó. Para una opción personalizada BSC, usa `variant_key` exacta de la matriz de variantes. Son alternativas excluyentes. Sin selección exacta, la vista previa excluye el producto. La variante debe seguir habilitada y tener unidades en bodega o tienda al ejecutar la consulta.

Los cinco campos económicos son opcionales para un complemento individual. Si faltan o no forman un conjunto finito y válido, la vista previa indica que el margen no está disponible y no lo aprueba. El descuento no puede superar el ingreso bruto y el piso debe estar entre 0 y 1. El cálculo usa ingreso de productos antes de IVA, resta descuento, COGS y envío incremental. No incluye impuestos ni devoluciones.

Cada objeto de `combos` requiere exactamente `source_ids`, `components`, `economics`, `approved`, `reason_code` y `evidence_ref`. Tiene entre 2 y 10 componentes. Cada componente admite `quantity`, un entero de 1 a 10 con valor predeterminado 1, que indica las unidades que lleva un combo. La vista previa compara esa cantidad con el stock que usa la bolsa: matriz de variantes BSC, bodega y tienda, o stock administrado de WooCommerce. Si un producto no tiene cantidad administrada, solo se admite una unidad. Las reglas sueltas no aceptan `quantity`. Las fuentes del combo deben pertenecer a `source_ids`, y la fuente de cada componente debe pertenecer a las del combo. El combo completo también requiere aprobación y evidencia. `economics` requiere los cinco campos de arriba. Si falta uno, el combo se rechaza. La vista previa solo presenta el combo cuando cada componente tiene regla aprobada, es distinto, público, comprable y disponible, y supera el piso de contribución.

## Ejemplo sintético

El ejemplo usa la fuente ficticia `101` y los complementos `202` y `203`. Para que WP-CLI produzca sugerencias, sustituye esos IDs por productos sintéticos publicados en un WordPress local con stock. El validador puede comprobar el JSON sin acceder al catálogo.

```json
{
  "source_ids": [101],
  "existing_ids": [],
  "rules": [
    {
      "source_id": 101,
      "product_id": 202,
      "approved": true,
      "reason_code": "routine_pair",
      "evidence_ref": "BSC-95-R1"
    },
    {
      "source_id": 101,
      "product_id": 203,
      "approved": true,
      "reason_code": "bundle_component",
      "evidence_ref": "BSC-95-R2"
    }
  ],
  "combos": [
    {
      "source_ids": [101],
      "components": [
        {
          "source_id": 101,
          "product_id": 202,
          "approved": true,
          "reason_code": "bundle_component",
          "evidence_ref": "BSC-95-R1"
        },
        {
          "source_id": 101,
          "product_id": 203,
          "approved": true,
          "reason_code": "bundle_component",
          "evidence_ref": "BSC-95-R2"
        }
      ],
      "approved": true,
      "reason_code": "bundle_component",
      "evidence_ref": "BSC-95-C1",
      "economics": {
        "gross_item_revenue_cop": 90000,
        "discount_cop": 5000,
        "cogs_cop": 42000,
        "incremental_shipping_cop": 8000,
        "minimum_contribution_rate": 0.25
      }
    }
  ],
  "limit": 5
}
```

Los valores comerciales del ejemplo son sintéticos y solo ilustran el esquema. No son costos o precios de BSC. Con esos números, la vista previa calcula ingreso neto sin incluir IVA de 85.000 COP, contribución de 35.000 COP y tasa de 41,18 %, que supera el piso ficticio de 25 %.

El siguiente comando verifica el contrato y las reglas con datos de prueba.

```powershell
php tests/complement-preview.php
```

Para consultar el catálogo real del entorno local, guarda el JSON en un archivo privado temporal, selecciona IDs de productos sintéticos locales y ejecútalo con el WP-CLI de ese sitio.

```powershell
Get-Content -Raw .\rules.json | wp --path="C:\ruta\al\sitio-local\app\public" eval-file tools/bsc-complement-preview.php
```

El comando devuelve JSON con `complements.suggestions`, `complements.excluded`, `combos.combos` y razones de exclusión. Los bloques `complements` y `combos` mantienen `activation_allowed: false`. La salida no agrega nada a la bolsa.

## Margen del combo en un pedido

`bsc_combo_order_lines()` lee de un pedido WooCommerce las líneas de cada componente. Distingue la variación o la clave BSC exacta y toma cantidad, subtotal, total con descuento, IVA y lo reembolsado. No escribe nada. `bsc_calculate_combo_order_economics()` calcula con esas líneas y con estos costos, todos obligatorios: `incentive_cost_cop` (puntos, regalo o muestra que asume la tienda), `shipping_charged_ex_tax_cop`, `shipping_cost_cop`, `return_shipping_cost_cop` y `minimum_contribution_rate`. El COGS unitario se informa por componente.

- El ingreso es la venta sin IVA después de descuentos y reembolsos, más el envío cobrado y menos el incentivo. El IVA se informa en `tax_collected_cop` y no cuenta como ingreso.
- La contribución resta el COGS, el envío que paga la tienda y la guía de devolución. La tasa se calcula sobre la venta neta.
- Una unidad devuelta recupera su costo solo si se repuso. Si llegó dañada, el costo sigue contando. La reposición se lee del pedido o se declara por componente.
- `combo_status` vale `intact` sin devoluciones, `partially_returned` si queda al menos un combo completo y `dissolved` si falta un componente. Un combo disuelto no pasa el piso. `sets_kept` y `contribution_per_kept_set_cop` muestran cuántos combos quedan y su contribución.
- Si un dato falta o no cuadra, por ejemplo un reembolso mayor que la venta, no se calcula margen.

`tests/combo-economics.php` (sin WordPress) y `tests/combo-integration.php` (WordPress local, `BSC_LOCAL_INTEGRATION=1`) cubren estos casos: agotamiento de un componente simple y de la variación elegida, cantidades por encima del stock, IVA del 19 % calculado por WooCommerce sobre el precio con descuento, cambio de uno a tres combos, devolución parcial con y sin reposición, guía de devolución y combo disuelto. La prueba de integración crea productos, una clase de impuesto, una tasa y pedidos sintéticos, y los borra al terminar. Los importes son ficticios.

## Envío gratis y pruebas

El umbral vigente se lee de `bsc_free_shipping_threshold` (300.000 COP como valor por defecto del código). El subtotal que cuenta es el de líneas que requieren envío tras descuento. Los productos virtuales quedan fuera. Un cupón de envío gratis se respeta. Al cambiar cantidad, cupón o destino, WooCommerce vuelve a calcular paquetes y totales. La bolsa, checkout y pedido muestran el total ya calculado por WooCommerce.

`tests/checkout-shipping-integration.php` cubre el mínimo antes, en y después. Descuentos por cupón; Bogotá/Cundinamarca, Antioquia y San Andrés. Direcciones distintas. Envío gratis. Impuestos y totales de pedido. La prueba requiere la instalación local de WordPress de BSC.

```powershell
$env:BSC_LOCAL_INTEGRATION = '1'
php tests/checkout-shipping-integration.php
Remove-Item Env:BSC_LOCAL_INTEGRATION
```

El carrito de cada caso debe restablecerse de forma independiente para que cantidad, cupón y dirección no hereden el estado del caso anterior.

## Bloque «Complétalo con» en ficha y bolsa

El bloque de la tienda (`inc/product/complementary.php`) usa las reglas de `inc/product/complement-rules.php` y la misma vista previa. Está apagado por defecto: BSC Admin → Configuración → Ficha de producto.

- Adición explícita. Cada sugerencia tiene un botón «Añadir» que llama al mismo endpoint de la bolsa que las tarjetas. Mostrar el bloque no añade nada.
- Retiro. Después de añadir aparece «Quitar», que retira la línea entera aunque la clienta haya subido la cantidad. Los controles − y + siguen funcionando, y al bajar a 0 «Quitar» desaparece.
- Variante exacta. Para un producto variable de WooCommerce, la regla debe nombrar la variación por SKU o ID. El botón añade esa variación. Si se agota, no se ofrece. Las variaciones con un atributo «cualquiera», el producto variable sin variación y las opciones BSC (`variant_key`) no se ofrecen.
- Totales. El alta y el retiro pasan por WooCommerce, que recalcula subtotal, envío y total. En la bolsa, el bloque vuelve a pintar la lista y el aviso de envío gratis.
- Botón de compra. En la ficha, el bloque va después del botón de compra. En móvil ese botón es una barra fija abajo, así que el bloque no lo empuja ni lo tapa. En la bolsa caben como mucho 2 sugerencias, debajo de los productos y fuera del bloque de pago.
- Carga. `js/complementary.js` (unos 5 KB sin comprimir) solo se encola cuando el bloque se pinta. Apagado, sin reglas o con menos sugerencias que el mínimo, la página no descarga nada extra. Los estilos van en `style.css` y las fotos son diferidas, con una caja fija de 64 px.

Pruebas:

```powershell
php tests/complementary-layout.php   # sin WordPress: orden, CSS compilado y encolado
$env:BSC_LOCAL_INTEGRATION = '1'
php tests/complementary-integration.php        # reglas, exclusiones y envío gratis
php tests/complementary-cart-integration.php   # bolsa real: añadir, quitar, variante, totales e interruptor
Remove-Item Env:BSC_LOCAL_INTEGRATION
```

## Pendiente antes de activar

- Seleccionar pares y rutinas con evidencia comercial real. La herramienta no crea ni guarda reglas. Solo procesa las que recibe.
- Confirmar compatibilidad de uso y textos con quien revisa catálogo. El código no infiere compatibilidad desde categoría, marca o historial.
- Ingresar COGS, descuento propuesto, envío incremental y piso de margen reales por combo. Sin ellos no se presenta margen aprobado.
- Impuestos, cantidades y devoluciones ya se prueban con pedidos sintéticos locales. Falta confirmar con contabilidad la tarifa de IVA de cada producto real y medir adopción, margen por pedido, venta de unidades sueltas y conversión final por zona.
- Revisar el estado del umbral con tarifas y carritos agregados actuales antes de proponer cualquier ajuste, con la [simulación de umbrales](envio-gratis-simulacion.md) y su registro de aprobación. Este trabajo no modifica tarifas ni la configuración del umbral.

No usar datos o identificadores sintéticos como evidencia comercial. Mantener los tickets #95–#97 abiertos hasta completar revisión y medición local con datos aprobados.

# Ensayo privado de combos y complementos BSC

Este ensayo prepara una lista revisable con reglas explícitas de compatibilidad. No añade productos a la bolsa, no cambia precios ni cupones y no activa recomendaciones en la tienda.

## Piezas del ensayo

- `inc/product/complement-preview.php` arma sugerencias reversibles, exige evidencia y aprobación, descarta duplicados y consulta disponibilidad vigente. Para variaciones Woo exige el ID de variación exacto; para opciones BSC exige `variant_key` de la matriz actual y stock positivo de bodega/tienda.
- `tools/bsc-complement-preview.php` lee JSON únicamente por stdin mediante WP-CLI, con un límite de 64 KiB. Rechaza campos desconocidos y texto libre en reglas. El sitio solo se consulta; no se escribe.
- `tests/complement-preview.php` ejercita compatibilidad, stock simple y por variante BSC, duplicados, combinaciones incompletas, margen sin costo, reversibilidad y validación de entradas.
- `inc/woocommerce.php` calcula el umbral a partir del subtotal físico después de descuentos, quita envío gratis bajo el mínimo y aplica la tarifa del destino. `inc/shipping-rates.php` y `inc/checkout-review-summary-helpers.php` generan el texto y progreso con la misma configuración.

## Entrada JSON

El objeto raíz admite únicamente estas claves:

| Clave | Tipo y regla |
| --- | --- |
| `source_ids` | Requerida: lista de 1 a 100 IDs enteros positivos, únicos al normalizar. WP-CLI comprueba que cada fuente exista, sea pública, comprable y tenga stock. |
| `existing_ids` | Opcional: lista de hasta 100 IDs enteros positivos ya presentes en la bolsa; se usan para excluir duplicados. Por defecto `[]`. |
| `rules` | Requerida: lista de hasta 100 reglas de pares compatibles. Puede estar vacía. |
| `combos` | Opcional: hasta 20 combos completos; por defecto `[]`. |
| `limit` | Opcional: entero entre 0 y 20; por defecto `5`. |

Cada regla de `rules` y `combos[].components` acepta exactamente:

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

`source_id` debe estar en `source_ids`; `product_id` es un ID entero positivo. `approved` debe ser `true`. `reason_code` solo puede ser `routine_pair`, `bundle_component` o `cross_sell`. `evidence_ref` debe seguir `BSC-[A-Z0-9][A-Z0-9_-]{1,32}`. No se aceptan motivos libres, nombres de clientes, correos, teléfonos ni campos adicionales.

Para un producto Woo variable, usa `variation_id` con la variación que se revisó. Para una opción personalizada BSC, usa `variant_key` exacta de la matriz de variantes. Son alternativas excluyentes. Sin selección exacta, el preview excluye el producto. La variante debe seguir habilitada y tener unidades en bodega o tienda al ejecutar la consulta.

Los cinco campos económicos son opcionales para un complemento individual. Si faltan o no forman un conjunto finito y válido, el preview indica que el margen no está disponible y no lo aprueba. El descuento no puede superar el ingreso bruto y el piso debe estar entre 0 y 1. El cálculo usa ingreso de productos antes de IVA, resta descuento, COGS y envío incremental. No incluye impuestos ni devoluciones.

Cada objeto de `combos` requiere exactamente `source_ids`, `components`, `economics`, `approved`, `reason_code` y `evidence_ref`. Tiene entre 2 y 10 componentes. Las fuentes del combo deben pertenecer a `source_ids`, y la fuente de cada componente debe pertenecer a las del combo. El combo completo también requiere aprobación y evidencia. `economics` requiere los cinco campos de arriba; si falta uno, el combo se rechaza. El preview solo presenta el combo cuando cada componente tiene regla aprobada, es distinto, público, comprable y disponible, y supera el piso de contribución.

## Ejemplo sintético

IDs de ejemplo: fuente `101`, complementos `202` y `203`. Son datos ficticios. Para que WP-CLI produzca sugerencias, sustituye esos IDs por productos sintéticos publicados en un WordPress local con stock; el parser valida este JSON sin acceder al catálogo:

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

Los valores comerciales del ejemplo son sintéticos y solo ilustran el esquema; no son costos o precios de BSC. Con esos números, el preview calcula ingreso neto exento de IVA de 85.000 COP, contribución de 35.000 COP y tasa de 41,18 %, que supera el piso ficticio de 25 %.

Para verificar solo el contrato y las reglas puras, ejecuta:

```powershell
php tests/complement-preview.php
```

Para consultar el catálogo real del entorno local, guarda el JSON en un archivo privado temporal, selecciona IDs de productos sintéticos locales y ejecútalo con el WP-CLI de ese sitio:

```powershell
Get-Content -Raw .\rules.json | wp --path="C:\ruta\al\sitio-local\app\public" eval-file tools/bsc-complement-preview.php
```

El comando devuelve JSON con `complements.suggestions`, `complements.excluded`, `combos.combos` y razones de exclusión. Tanto el objeto raíz como cada resultado mantienen `activation_allowed: false`. La salida no agrega nada a la bolsa.

## Envío gratis y pruebas

El umbral vigente se lee de `bsc_free_shipping_threshold` (300.000 COP como valor por defecto del código). El subtotal que cuenta es el de líneas que requieren envío tras descuento; los productos virtuales quedan fuera. Un cupón de envío gratis se respeta. Al cambiar cantidad, cupón o destino, WooCommerce vuelve a calcular paquetes y totales. La bolsa, checkout y pedido muestran el total ya calculado por WooCommerce.

`tests/checkout-shipping-integration.php` cubre el mínimo antes, en y después; descuentos por cupón; Bogotá/Cundinamarca, Antioquia y San Andrés; direcciones distintas; envío gratis; impuestos y totales de pedido. Su ejecución requiere el WordPress local BSC:

```powershell
$env:BSC_LOCAL_INTEGRATION = '1'
php tests/checkout-shipping-integration.php
Remove-Item Env:BSC_LOCAL_INTEGRATION
```

El carrito de cada caso debe restablecerse de forma independiente para que cantidad, cupón y dirección no hereden el estado del caso anterior.

## Pendiente antes de activar

- Seleccionar pares y rutinas con evidencia comercial real. El CLI no crea ni guarda reglas; solo procesa las que recibe.
- Confirmar compatibilidad de uso y textos con quien revisa catálogo. El código no infiere compatibilidad desde categoría, marca o historial.
- Ingresar COGS, descuento propuesto, envío incremental y piso de margen reales por combo. Sin ellos no se presenta margen aprobado.
- Validar impuestos y devoluciones en pedidos de prueba y medir adopción, margen, venta de unidades sueltas y conversión final por zona.
- Revisar el estado del umbral con tarifas y carritos agregados actuales antes de proponer cualquier ajuste. Este trabajo no modifica tarifas ni la configuración del umbral.

No usar fixture o IDs sintéticos como evidencia comercial. Mantener los tickets #95–#97 abiertos hasta completar revisión y medición local con datos aprobados.

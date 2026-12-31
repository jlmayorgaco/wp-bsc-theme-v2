# Simulación del umbral de envío gratis

Ticket [#97](https://github.com/jlmayorgaco/wp-bsc-theme-v2/issues/97) · épica #105.

`inc/free-shipping-simulation.php` compara umbrales candidatos con una distribución agregada y anónima de carritos. No consulta WooCommerce ni escribe opciones. El umbral (`bsc_free_shipping_threshold`) y las tarifas por zona no cambian (`rates_changed` siempre es `false`). Todo resultado lleva `approval_required: true`.

## Uso

```bash
php tools/free-shipping-simulate.php --example
php tools/free-shipping-simulate.php --input distribucion.json
```

La herramienta solo funciona sin WordPress: se niega a correr dentro de `wp eval-file`. Termina con 0 si la simulación es válida, 1 si la entrada se rechaza y 2 si el archivo o los argumentos no sirven.

`--example` toma la línea base del código de `inc/shipping-rates.php`: umbral de 300.000 COP y tarifas de 10.000 (Bogotá/Cundinamarca), 18.000 (nacional) y 38.000 COP (San Andrés). Para obtenerla, sustituye `get_option` por una función que devuelve el valor por defecto que le pasa el código. Así no se copian los números. Si el panel guardó otros valores, el ejemplo no los ve. Los costes del transportista y los carritos del ejemplo son sintéticos y no sirven como evidencia comercial.

## Entrada

```json
{
  "currency": "COP",
  "current_threshold_cop": 300000,
  "candidate_thresholds_cop": [200000, 250000, 350000],
  "minimum_margin_rate": 0.35,
  "zones": {
    "bogota_cundinamarca": { "charged_shipping_cop": 10000, "carrier_cost_cop": 9000 }
  },
  "carts": [
    { "zone": "bogota_cundinamarca", "count": 40, "subtotal_cop": 150000, "discount_cop": 0, "cogs_cop": 80000 }
  ]
}
```

- Cada fila de `carts` agrupa `count` carritos con los mismos importes por pedido. No hay identificadores ni datos de clientes.
- `subtotal_cop` es la mercancía que requiere envío. `discount_cop` es el descuento de cupones y `cogs_cop` el coste de esa mercancía.
- `charged_shipping_cop` es lo que paga el cliente sin envío gratis. `carrier_cost_cop` es lo que la tienda paga al transportista, haya o no envío gratis.
- `minimum_margin_rate` es el piso de contribución sobre el ingreso, en `[0, 1)`.

La entrada se rechaza completa, sin resultados parciales, en estos casos: zona no declarada; importes que no son enteros COP no negativos, incluidos decimales, cadenas y booleanos; descuento mayor que el subtotal; coste del transportista ausente; piso fuera de rango; claves no previstas, como `email`, `city` u `order_id`; listas vacías o demasiado grandes.

## Cálculo

Las reglas son las del checkout (`inc/woocommerce.php`). El umbral es inclusivo y se compara con `subtotal_cop - discount_cop`. Por pedido:

- ingreso = mercancía neta + envío cobrado (0 con envío gratis);
- contribución = ingreso − `cogs_cop` − `carrier_cost_cop`;
- margen = contribución / ingreso. Un pedido sin ingreso no cumple el piso.

El umbral vigente siempre se incluye. Los candidatos se ordenan y se quitan los repetidos. El orden de filas y zonas no cambia el resultado.

## Resultado

Cada escenario de `scenarios` informa, en total y en `by_zone`:

- `free_orders`, y frente al umbral vigente `newly_free_orders` (pasan a envío gratis) y `no_longer_free_orders` (dejan de tenerlo);
- `absorbed_shipping_cop` (transportista pagado en pedidos gratis) y `foregone_shipping_revenue_cop` (tarifa que se deja de cobrar);
- `revenue_cop`, `contribution_cop`, `contribution_per_order_cop`, `margin_rate` y `orders_below_floor`;
- `min_order_margin_rate`, el peor margen por pedido del escenario.

`breaks_margin_floor` es `true` si el margen total o el de alguna zona con pedidos queda bajo el piso. Esas zonas aparecen en `failing_zones`. `thresholds_within_floor` lista los umbrales que no rompen el piso. Una zona declarada sin carritos aparece sin veredicto (`passes_margin_floor: null`).

Con el ejemplo, 200.000 COP rompe el piso de 0,35 en San Andrés. 250.000, 300.000 y 350.000 lo cumplen. Son datos sintéticos y solo muestran el funcionamiento.

## Límites

- La simulación es estática. No supone que los carritos crezcan para alcanzar otro umbral ni que cambie la conversión.
- El margen no descuenta impuestos, comisión de pasarela ni devoluciones.
- Un umbral dentro del piso no es una recomendación. El resultado no autoriza cambiar tarifas.

## Aprobación antes de cambiar el umbral o las tarifas

Ningún cambio de `bsc_free_shipping_threshold` ni de las tarifas por zona se hace a partir de esta simulación sin un registro de aprobación en #97 (o en el ticket que lo sustituya) con:

1. Fecha de corte y periodo de la distribución de carritos, agregada por zona y sin datos de clientes.
2. Coste real del transportista por zona y su fuente (tarifa contratada o facturas del periodo).
3. Piso de margen aprobado y quién lo aprueba por parte del negocio.
4. Salida completa de `tools/free-shipping-simulate.php --input` con esos datos y el commit usado.
5. Umbral y tarifas propuestos, fecha de entrada en vigor y valores anteriores para revertir.
6. Plan de medición: margen y conversión por zona antes y después durante un periodo fijado de antemano, con el criterio para revertir.

El cambio se aplica en el panel de BSC. Después se verifica con `tests/checkout-shipping-integration.php`: bolsa, checkout y pedido deben mostrar el mismo coste.

## Pendiente

- Costes reales del transportista por zona, distribución real de carritos y piso de margen aprobado. Hoy solo hay datos sintéticos.
- Medir margen y conversión por zona después de cualquier cambio aprobado. Necesita datos de producción y no se puede cerrar con pruebas locales.

## Pruebas

```bash
php tests/free-shipping-simulation.php
```

30 comprobaciones offline con datos sintéticos. Cubren importes calculados a mano, límites en el umbral y después del descuento, umbral cero, piso exacto y por zona, pedidos sin ingreso, determinismo y entradas mal formadas que fallan cerradas. También verifican que el módulo no toca opciones de la tienda y que la CLI usa la línea base del código y rechaza archivos y argumentos inválidos.

# Puente de ventas por canal (BI-01)

Refs #155. Explica la diferencia de ventas netas en COP entre dos ventanas homogéneas, separada por canal y por efecto. El cálculo se hace sin conexión a partir de agregados. No lee la base de datos ni la red y no recibe datos de clientes.

- Cálculo: `BSC_Business_Analysis::bridge( $previo, $actual )` en `plugins/bsc-business/analysis.php`. Sigue la misma convención que `drivers()`, que usa el Resumen del informe.
- Herramienta: `tools/bsc-sales-bridge.php`.
- Pruebas: `php tests/business-bridge.php`, con datos sintéticos y 500 casos aleatorios de semilla fija.

## Uso

```sh
php tools/bsc-sales-bridge.php --example          # datos sintéticos
php tools/bsc-sales-bridge.php --input agregados.json [--json]
```

La entrada lleva una fila por canal y ventana. Solo admite números JSON, no texto.

```json
{
  "prior":   { "label": "1–28 nov", "channels": { "web": { "orders": 40, "sales": 4800000, "returned": 120000, "sessions": 2000 } } },
  "current": { "label": "1–28 dic", "channels": { "web": { "orders": 30, "sales": 3900000, "returned": 0, "sessions": 2100 } } }
}
```

| Campo | Obligatorio | Nota |
| --- | --- | --- |
| `orders` | sí | Entero de pedidos cobrados. |
| `sales` (o `paid`) | sí, o `ticket` | Ventas cobradas en COP. Con solo `ticket` se calcula `orders × ticket`. Si llegan ambos, el ticket debe coincidir con una tolerancia de 1 peso. |
| `returned` | no | Devoluciones en COP de la ventana. Si falta, cuenta como cero y aparece en fuentes ausentes. |
| `sessions` o `conversion` | no | Con sesiones en ambas ventanas se añade el detalle de tráfico y conversión del canal. No puede haber más pedidos que sesiones. |

También acepta las filas de `BSC_Business_Analysis::period()['channels']`. Un canal que solo aparece en una ventana cuenta como cero en la otra y figura en fuentes ausentes como `(sin fila)`.

## Método

Sean O los pedidos, S las ventas y T = S/O el ticket. El subíndice 0 indica la ventana previa, 1 la actual y c el canal. Sin subíndice de canal, el valor corresponde al total de la tienda.

| Efecto | Fórmula por canal | Lectura |
| --- | --- | --- |
| Volumen | S0c · (O1 − O0) / O0 | Cambio total de pedidos repartido con la participación previa del canal. |
| Mezcla | (O1c − O0c) · T0c − Volumen | Cambio de participación del canal en los pedidos, valorado al ticket previo. En un canal nuevo es toda su venta. |
| Ticket | ΔSc − (O1c − O0c) · T0c | Cambio de ticket valorado con los pedidos actuales. |
| Devoluciones | R0c − R1c | Menos devoluciones suman y más devoluciones restan. |
| Tráfico (detalle) | (N1c − N0c) · S0c / N0c | Con sesiones N, sustituye a volumen y mezcla del canal. |
| Conversión (detalle) | (O1c − O0c) · T0c − Tráfico | Cambio de pedidos por sesión, valorado al ticket previo. |

- **Cierre.** Cada efecto se redondea a pesos enteros. El ticket absorbe el redondeo, de modo que cada canal y el total cierran exactamente con la diferencia observada en pesos. Si la entrada trae centavos, `residual` muestra la diferencia frente al valor sin redondear y `exact` vale `false`. Con entradas enteras el residuo es 0.
- **Sin base.** Si la ventana previa tiene cero, o un neto menor o igual a cero, las variaciones porcentuales (`change_pct`, `orders_pct`, `ticket_pct`), el ticket, la participación y la conversión previos valen `null`. La herramienta muestra «sin base». Si la tienda no tuvo pedidos en la ventana previa, todo el crecimiento se asigna a volumen.
- **Canales.** El estado de cada canal es `continuing` si tuvo pedidos en ambas ventanas, `new` si solo los tuvo en la actual, `gone` si solo los tuvo en la previa e `inactive` si no los tuvo en ninguna. Un canal desaparecido pierde toda su venta previa entre volumen y mezcla, sin efecto de ticket.
- **Límites.** El puente descompone una diferencia, pero no prueba causas. El orden de los efectos (pedidos antes que ticket) es una convención: con otro orden cambia el reparto, aunque el total sigue siendo el mismo. Las ventanas deben ser homogéneas: mismo número de días, mismos días de la semana, mismo criterio de fecha (pago o creación) y reintentos agrupados. Antes de interpretar el resultado, se deben aislar campañas, festivos, descuentos, talleres y disponibilidad.

## Plantilla de las tres hipótesis

Pendiente. Hay que llenarla con datos reales agregados de Informes BSC, en un documento privado fuera del repositorio. No se debe copiar aquí información de clientes ni cifras privadas. Cada hipótesis parte del efecto del puente que intenta explicar.

| Campo | Hipótesis 1 | Hipótesis 2 | Hipótesis 3 |
| --- | --- | --- | --- |
| Enunciado (qué causa qué, en qué canal) | _pendiente_ | _pendiente_ | _pendiente_ |
| Efecto del puente que explica (COP y canal) | _pendiente_ | _pendiente_ | _pendiente_ |
| Evidencia favorable (fuente, ventana, cifra agregada) | _pendiente_ | _pendiente_ | _pendiente_ |
| Evidencia contraria o que falta | _pendiente_ | _pendiente_ | _pendiente_ |
| Fuentes ausentes que limitan la conclusión | _pendiente_ | _pendiente_ | _pendiente_ |
| Grado de certeza (alta / media / baja) y por qué | _pendiente_ | _pendiente_ | _pendiente_ |
| Siguiente prueba (qué medir, umbral que la refuta, fecha) | _pendiente_ | _pendiente_ | _pendiente_ |

Criterios de llenado:

- La evidencia favorable y la contraria deben citar la misma ventana y la misma fuente que el puente.
- Se marca certeza alta solo si existe una prueba que pudo refutar la hipótesis y no lo hizo. Una coincidencia temporal justifica, como máximo, certeza media.
- La siguiente prueba debe indicar qué resultado descartaría la hipótesis.
- Sin dato de una fuente, se anota «sin dato». No se estima.

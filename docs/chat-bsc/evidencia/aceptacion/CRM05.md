# CRM05 · Evidencia local

Estado: **parcial**; requiere revisión independiente.

Versión: base `7c74ea58` más los cambios del lote sin confirmar. Resultado informado por el control externo: `CRM05` pasó en el lanzador (sin salida ni versión de PHP adjuntas). La regresión `CRM03` (`GiftSelection`) fue informada en verde en la base y en la copia con los cambios (PHP 8.2.29 CLI). `CRM02`, `NEG06` y `NEG10` no tienen resultados adjuntos.

## Cambio

`GiftSelection::open` (lo que ve quien recibe el regalo) devolvía precio y moneda. Ahora devuelve solo referencia, nombre y enlace. El presupuesto se sigue validando en el servidor.

## Criterio y prueba

| Criterio | Prueba |
| --- | --- |
| El regalo no comparte precio ni datos privados; interrupción y reintento sin duplicar | `tests/integration/CRM05.php` |
| Saldo solo a la titular | `CRM02.php` (existente) |
| Encargo agotado sin venta | `NEG06.php` (existente) |
| Última unidad: un apartado; al vencer repone una vez | `NEG10.php` (existente; la parte SQL necesita MySQL desechable) |

## Sin verificar o pendiente

- `GiftSelection` no está montado en `Module`: no hay todavía ruta pública de regalo.
- El enlace del producto lleva a la tienda, donde el precio es público. Ocultarlo allí es una decisión de negocio que no se tomó.
- «No otorga puntos antes de pago»: abrir o crear una selección no crea pedido. La regla de puntos de la tienda no se revisó ni se cambió.

## Reversión

Restaurar `GiftSelection.php`. No hay datos que migrar.

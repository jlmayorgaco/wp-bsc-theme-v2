# Contrato de medición BI01

## Alcance

El archivo `ledger.json` almacena centavos de COP en enteros. La tabla resume esos mismos importes en pesos colombianos. Las entradas son sintéticas y están fechadas en UTC. Cada día se calcula en `America/Bogota`.

| Día Bogotá | Pedidos creados (importe nominal) | Cobros | Reembolsos | Neto de caja |
|---|---:|---:|---:|---:|
| 17 diciembre | 170000 | 100000 | 0 | 100000 |
| 18 diciembre | 90000 | 90000 | 0 | 90000 |
| 19 diciembre | 0 | 20000 | 80000 | -60000 |
| Total | 260000 | 210000 | 80000 | 130000 |

O1 queda pendiente. O2 tiene un cobro Wompi repetido con el mismo ID y un reembolso parcial. El cobro a las 04:30 UTC pertenece al día anterior en Bogotá. O3 tiene cobro COD confirmado y devolución total. O4 recibe dos abonos por 50000 sobre 90000 y conserva 40000 pendientes. Los dos pedidos con pago completo incluyen el posteriormente reembolsado. El saldo de 40000 corresponde al pedido abonado, excluye O1. La visita V1 a la página de confirmación de O1 carece de movimiento monetario y no entra en el libro.

## Fuentes y diferencias

- Creación desde WooCommerce sirve para demanda de pedidos. Cobros requieren evidencia de pasarela o constancia COD. El estado processing de COD puede preceder el cobro. Los reembolsos tienen ID y fecha propios y reducen caja en su fecha. Los abonos de showroom se separan de pedidos totalmente pagados.
- En la base f50d245, metrics.php registra compra en checkout_order_processed mediante metadato y contadores de día corriente. Ese contador no acredita pago y puede omitir devoluciones. No existen inc/analytics/orders.php ni ga4-delivery.php en esa base.
- En la instantánea local de analytics, orders.php exige fecha de pago y aprobación Wompi coincidente con el ID de transacción. Para COD exige ID de transacción. metrics.php consulta date_paid para pedidos y date_created para devoluciones, separa checkout y toma líneas de producto para el desglose. Es una mejora local pendiente de integrar y verificar en el entorno real. El importe de pedido y las unidades de línea tienen denominadores distintos.
- admin/bsc-reports-page.php local selecciona pedidos por date_created y muestra la fecha de creación. Sus vistas operativas de showroom y pedidos pueden incluir ventas aún no cobradas y omitir cobros de pedidos creados antes del intervalo. Cotejar con movimientos antes de equiparar sus totales a caja. No inferir cobro de un abono a partir del total del pedido.
- ga4.php construye eventos de navegación y compra. ga4-delivery.php local encola pagos y devoluciones con bloqueo y contexto de consentimiento. meta-purchase.php local coordina Purchase con ID compartido entre navegador y servidor para Wompi. Estas señales dependen de permisos, configuración y entrega. Una visita a confirmación no demuestra cobro. No se verificaron cuentas ni publicación de integraciones.
- analytics/demo.php de referencia simula episodios, pagos deduplicados y devoluciones. Su cohorte de chats y gasto publicitario tiene ejes propios. BI01 usa movimientos y pedidos sintéticos independientes para cubrir COD y abonos. No sumar gasto por pedido ni repetir el total por línea.

## Reglas y límites

La clave estable identifica un movimiento dentro del ámbito de la fuente y cuenta. Una repetición idéntica se ignora y un conflicto se deriva a conciliación. El fixture presupone evidencia verificada, moneda única y claves ya normalizadas. Cada devolución tiene una magnitud positiva en la columna de reembolsos y se resta al calcular el neto. El contrato de prueba no certifica webhooks, concurrencia, fechas de WooCommerce ni atribución de anuncios.

La prueba ejecuta el cálculo en ambos órdenes y rechaza conflictos y devoluciones superiores al cobro. No consulta producción ni transmite datos. Para integrar se requiere contrastar fechas, referencias y comprobantes en un entorno aislado.

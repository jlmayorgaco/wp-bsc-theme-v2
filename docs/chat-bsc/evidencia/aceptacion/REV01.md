# REV01 · Revisión independiente de cobros y concurrencia

Base: MVP2 `babc0a9`. WordPress local `bsc.local`, WooCommerce 11.1.2 con HPOS activo, MySQL REPEATABLE-READ. Datos sintéticos que la prueba borra al terminar (pedidos con `delete( true )`, productos, usuaria, puntos, eventos de Action Scheduler y cron, buzón Wompi de pruebas). Sin red: la API de Wompi está interceptada, los eventos se firman con un secreto efímero y el correo está bloqueado. Sin WhatsApp ni modelos.

Hallazgos y recorrido: [revisión de pagos](../../pruebas/revision-pagos.md).

## Pasos

1. `bash rt2.sh <worktree> tests/rev01-payment-concurrency-integration.php` (carga el worktree como tema, `BSC_LOCAL_INTEGRATION=1`).
2. Antes de la corrección: 19 de 21; fallan 5a y 5c (sobreventa y unidad fantasma). Se repitió dos veces con el mismo resultado.
3. Después: 21 de 21, cuatro corridas seguidas desde estado limpio.
4. Regresiones locales: `wompi-woocommerce-integration` 67, `points-stock-variants-integration` 50, `order-stock-reuse` 9, `returns-reconciliation-integration` 17, `sale-recovery-integration` 26, todas en verde. `bash tools/chat-test.sh QA03 QA04`: 2 de 2 (QA03 fallaba en la base, F8).

## Criterios

| Criterio | Esperado | Observado |
|---|---|---|
| Caída después de persistir y antes del acuse | una reserva, una venta, un solo aviso | Caso 3, dos cortes: una asignación, la misma fecha de pago, un abono de puntos y una nota de verificación; los reintentos de Wompi responden 200. El aviso al chat se deduplica en `OnPaid` (QA03). |
| Una diferencia económica bloquea la integración con prueba mínima | prueba que la reproduce y responsable | F1/F2: casos 5a y 5c, corregidos en `includes/class-bsc-stock.php`. El responsable del inventario y la decisión sobre cobros tardíos sin unidad (caso 4) quedan para el dueño. |
| Repetir desde estado limpio y tras interrupción, sin efectos duplicados ni datos personales | igual resultado | Cuatro corridas limpias e idénticas. Las interrupciones son procesos que terminan con `exit` a mitad de la conciliación. La salida solo muestra identificadores sintéticos y conteos. |

## Reversión

Revertir el commit de `includes/class-bsc-stock.php` devuelve la lectura sin bloqueo. No hay migraciones ni marcas nuevas: las claves de deduplicación (`_bsc_wompi_events`, `_bsc_stock_allocation_cycle`, `_bsc_stock_restore_events`, `event_key` de puntos) y los datos confirmados se conservan igual. La prueba nueva volvería a fallar en 5a y 5c.

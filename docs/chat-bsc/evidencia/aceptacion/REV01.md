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

## Segunda entrega: laboratorio aislado y pedido del chat con tablas reales

Base `1ccde6a`, Windows 11, PHP 8.2.29, MySQL 8.0.35 temporal en `127.0.0.1:39519`, WooCommerce 11.1.2. Sustituye al entorno `bsc.local` de los pasos anteriores, que no se usó. No cambia código de producción.

### Qué se añadió

| Archivo | Cambio |
|---|---|
| `tools/test-payment-lab.ps1` (nuevo) | MySQL y WordPress temporales: verifica `@@datadir`, usa claves efímeras, corta red y correo y borra solo su carpeta. |
| `tests/support/isolated-wp.php` (nuevo) | Instala y carga WordPress, WooCommerce (con o sin HPOS) y Wompi con llaves sintéticas, con el tema de la copia. |
| `tests/rev01-payment-concurrency-integration.php` | Los mismos cinco escenarios, ahora en el laboratorio. |
| `tests/rev01-whatsapp-order-integration.php` (nuevo) | `WhatsAppOrder::place` real con carrito, hilo, vínculo, cola y `OnPaid` reales; cortes en procesos independientes y tres reintentos. |

### Comandos y resultados

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Woo tests/rev01-payment-concurrency-integration.php -Hpos 1
powershell -NoProfile -ExecutionPolicy Bypass -File tools/test-payment-lab.ps1 -Woo tests/rev01-whatsapp-order-integration.php -Hpos 1
```

Repetir con `-Hpos 0`. Cada orden crea un estado limpio.

| Prueba | HPOS | Sin HPOS |
|---|---|---|
| Concurrencia (escenarios 1 a 5) | 21 de 21 | 21 de 21 |
| Pedido del chat | 21 de 21 | 21 de 21 |

### Pedido del chat: observado

| Corte | Resultado |
|---|---|
| Antes del COMMIT del turno | No queda pedido, asignación, mensaje ni entrega. De tres reintentos, el primero crea y los otros dos reciben `cart_conflict`. |
| Después del COMMIT y antes del acuse | Los tres reintentos reciben `cart_conflict`: un pedido, un vínculo, una unidad asignada, un enlace y una entrega. |
| Justo después de `payment_complete` | El pedido queda pagado sin la marca de aprobación del tema; la primera reentrega la completa. Sin duplicar inventario. |
| Dentro de la transacción del aviso | No queda marca ni mensaje. Tres reentregas, tres `handle()` y el barrido dejan **un solo aviso** de pago y una sola nota de verificación. |

Observación para quien lleve los pagos del tema: entre el corte posterior a `payment_complete` y la siguiente conciliación, `OnPaid` considera el pedido sin acreditar y su barrido no lo recoge. El aviso depende de que Wompi reenvíe o de que corra la conciliación programada. No hay doble efecto.

Batería completa del chat en el laboratorio (`-Suites` con los 248 identificadores de `tests/unit` y `tests/integration`): 243 en verde y 5 en rojo. `ADM18`, `MKT02`, `NEG03`, `QA04` y `WA13` fallan con el mismo mensaje en una copia limpia de la base. `QA04` exige Docker; `WA13` busca WooCommerce en una ruta relativa al sitio y pasa desde una copia colocada como tema.

### Criterios

| Criterio | Estado |
|---|---|
| Caída después de persistir y antes del acuse: una reserva, una venta y un aviso | Cumplido en local, con Wompi interceptado |
| Una diferencia económica o un comando sin propietario bloquea con prueba mínima | Sin diferencias nuevas. Sigue pendiente la decisión humana sobre el cobro tardío sin unidad (F7) |
| Repetir desde estado limpio y tras interrupción | Cumplido en local |
| Verificación de la ficha: `npm run check` | **Abierto**: no se ejecutó (recompila artefactos compartidos con el PR #444) |
| Revisor distinto | **Abierto**: falta la revisión independiente de esta entrega |

### Límites y reversión

No se probó con Wompi real, con el plugin de puntos canjeando desde el chat, con cupones en el pedido del chat ni con dos conversaciones simultáneas sobre `place` (las carreras de inventario están en el escenario 5). El turno de la prueba reproduce la transacción de `Module::whatsapp_checkout_turn`, sin su diálogo de aprobación. Revertir es quitar los archivos nuevos y el cambio de arranque de la prueba de concurrencia; no hay datos ni migraciones.

# Bodega, guías y posventa: interruptores y pendientes

## Interruptores (todos apagados por defecto)

| Opción | Efecto al poner `1` |
|---|---|
| `bsc_carrier_labels_enabled` | Muestra en Picking las guías de PRUEBA. |
| `bsc_carrier_sandbox_enabled` | Activa el operador simulado (`carrier-sandbox.invalid`, sin red). |
| `bsc_claim_promo_hold_enabled` | Un reclamo abierto suspende las promociones por correo (filtros del tema: recordatorios, carrito y puerta de contacto). No cubre las promociones por WhatsApp del chat. |

No hay transportadora real. El cliente solo acepta hosts `.invalid`.

## Reclamo abierto

`bsc_claim_status( $user_id, $email )` devuelve `open`, `suspended` y `reasons`. Cuenta un caso de envío abierto o una solicitud de reclamo, retracto o garantía en «Nuevo» o «En seguimiento».

El formulario es público: alguien podría radicar con un correo ajeno y detener sus promociones hasta que Atención responda. No afecta compras, precios, cupones ni puntos.

## Devoluciones

- `wc_create_refund()` rechaza devolver más unidades de las vendidas en una línea, sumando reembolsos anteriores y sin contar el reembolso en curso. Este control no tiene interruptor. Dos reembolsos simultáneos no están serializados.
- El cierre del caso se rechaza con un caso de envío abierto o una guía `requested` o `review`.

## Candados de guías

Emitir, cotizar y resolver una revisión toman un candado por pedido y otro por paquete: las guías de un pedido se procesan en serie. `bsc_label_reconcile_invoice()` no los toma; hoy no tiene llamadas en producción y debe tomarlos antes de conectarse.

## Pendiente de aprobación o de terceros

- Las promociones por WhatsApp del chat no consultan todavía el estado de reclamo abierto.
- Transportadora: contrato, cobertura, dimensiones, costos y reparto de líneas entre paquetes. Hoy cada guía de prueba describe el bulto completo.
- Revisión de guías de pedidos que ya salieron de preparación: Picking no los lista.
- Verificación de lote: no hay un dato de lote por producto.
- Costo del retorno y responsable de aprobar la devolución como campos propios.
- Estimación de entrega por zona.
- Jurídico: plazos de garantía y reclamos (no se publican), excepciones del retracto, titular responsable y textos. Revisar también el contenido editado en WordPress, que reemplaza el texto del tema en `/claims/`.
- Política de puntos ante devoluciones: se conserva la conciliación actual.
- Correo real entregado y ensayo de reintegro con la pasarela.

## Reversión

Apagar las tres opciones y revertir el PR. No hay migraciones ni tablas nuevas. Quedan metadatos de pedido sin efecto (`_bsc_label_parcel_count` y `test` dentro de `_bsc_label_parcels`).

# CNX04 · Evidencia local

Estado: **parcial**. No se cambió código de producción.

Versión: base `7c74ea58` más los cambios del lote sin confirmar. Resultado informado por el control externo: `CNX04` pasó en el lanzador (sin salida ni versión de PHP adjuntas). `POS02`, `POS03` y `MKT04` no tienen resultados adjuntos.

## Criterio y prueba

`tests/integration/CNX04.php` usa reales `AskAboutDelivery`, `RecordDeliveryReply`, `OpenIssue`, `Transfer`, `OfferGuide` y `RequestReview` sobre un libro de entregas, hilos y transacción en memoria.

| Criterio | Qué comprueba |
| --- | --- |
| «No llegó» abre una sola incidencia | Interrupción sin escrituras a medias, reintento, repetición y un «todo bien» posterior que no cierra el caso |
| «Sí» solo confirma la entrega consultada | Botón de otro pedido y guía cambiada no confirman |
| Incidencia detiene guía y reseña | Novedad posterior a la confirmación las cancela |
| Baja o devolución impiden reseña | Dos casos tras confirmar |
| Ayuda conserva el hilo y pasa a asesora | Una sola nota y ningún caso |

## Sin verificar o pendiente

- `OfferGuide`, `RequestReview` y `Survey` no están montados en `Module`: no hay efecto en producción.
- La encuesta recibe `open_complaint` de un cierre que todavía no existe; debe leer la marca de caso del pedido. «Detiene encuesta» queda sin cumplir hasta conectarlo.
- Con dos preguntas abiertas, un texto libre se aplica a la última preguntada (`Delivery::asked_order`).
- SQL, concurrencia real y reflejo en el pedido de WooCommerce: repetir `POS02` (MySQL desechable), `POS03` y `MKT04`.

## Reversión

Borrar la prueba y este archivo.

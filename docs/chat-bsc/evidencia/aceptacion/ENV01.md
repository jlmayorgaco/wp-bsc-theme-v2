# ENV01 · Preparar despacho y conciliar guía

Base: rama MVP2 sobre `b0e830d` con cambios locales sin confirmar de otras personas. PHP 8.2, MySQL desechable de `tools/chat-test.sh`. Sin red, sin credenciales; la transportadora es `CarrierSandbox`.

## Qué cambió

- `src/Application/AfterSales/PrepareShipment.php` (nuevo): `prepare()`, `reconcile()`, `observe()` y `sweep()`.
- `src/Ports/ShipmentLedger.php` (nuevo, fuera de la reserva original: el libro tiene que ser un puerto para que Application no importe Infrastructure).
- `src/Infrastructure/Store/Delivery.php`: implementa `ShipmentLedger` (métodos `ship_*`), fila `order.shipment` por pedido que solo avanza y fila `order.shipment.review` por pedido y motivo. `Delivery::carrier()` entrega el adaptador de ensayo para que `Module` no lo nombre (POS04 lo exige).
- `src/Module.php`: ganchos, paso de `periodic` y fábrica (ver informe).
- `tests/integration/ENV01.php` (nuevo).

## Reglas verificadas

| Criterio | Observado |
|---|---|
| Dos workers: una solicitud y un aviso | Dos procesos reales a la vez, 4 rondas: una fila, una nota, un `requested` y un `duplicate`. Con un decorador que adelanta al otro trabajador entre la lectura y la escritura: el segundo ve `duplicate`. Dos conciliaciones de la misma guía: un avance y un repetido. |
| Evento viejo no baja entregado a tránsito | `delivered` → `in_transit`/`picked_up` devuelven `stale` y el estado sigue `delivered`. `delivered` de la transportadora no escribe la confirmación de la clienta. |
| Fallo incierto o dirección incompleta a revisión | `timeout_lost` → `review`, caso abierto, sin segunda emisión (`issues=1`). Sin línea, ciudad, departamento o teléfono → `review`, sin fila de despacho. Fallo cierto (`down`) → `retry` sin caso y reintento seguro. |
| Sin contrato, modo manual | Transportadora real sin la opción de contrato, o con contrato pero de ensayo (`live()` falso): nunca emite. |
| Pago y dirección antes del despacho | Sin pago, cobro o inventario en revisión, contraentrega sin aprobar: `not_ready`, sin escritura. Contraentrega con `_bsc_cod_state=confirmed`: se prepara. Guía sobre pedido sin pago: `review`. Caso abierto, cambio de dirección pendiente o revisión de envío sin liberar: `blocked`. |
| Guía distinta no avisa dos veces | Guía fijada A; B → `review`, caso abierto (OnTracking lo deja como borrador), una revisión y una nota aunque se repita; volver a A no libera. Evento de otra guía → `review` sin cambiar el estado. |
| Avisos a la clienta | Este servicio no escribe a la clienta. El aviso sigue siendo `OnTracking` (canal, ventana, plantillas compiladas, BAJA01); la conciliación corre antes (prioridad 5 frente a 10). No se añadieron plantillas. |
| Apagado | Sin `bsc_chat_ship_prepare_on=1` no lee ni escribe nada. |
| Hilo | Con pedido vinculado, solicitud y revisión llevan el hilo; sin hilo, quedan sin hilo. |
| Repetición | Lista directa, invertida y tablas borradas al final, sin residuos. |

## Comandos

- `bash tools/chat-test.sh ENV01`: pasa (también repetido).
- `bash tools/chat-test.sh ENV01 POS04 POS01 POS02 POS03 POS05 CON03 CON04 VENTA08 PAGO01 PAGO02 NEG03 NEG04 BAJA01`: 13 de 13 (sin POS03 en la primera tanda).
- `bash tools/chat-test.sh QA07 F01 F03 OPS03 ADM19 F04 F09`: 7 de 7.
- `bash tools/chat-test.sh ENV01 CAN03 CX08 IA16 IA19 IAR31 META07 WEB05 POS03`: 9 de 9 (las que mencionan `Delivery`).
- `php -l` en cada PHP tocado, `tablero.cjs check` y `git diff --check`: limpios (solo avisos CRLF de archivos ajenos).

## Límites sin verificar

- No hay transportadora real: la emisión con contrato solo se probó con el ensayo declarado real en la prueba.
- Una guía emitida por la transportadora queda en el libro (huella) y no se escribe en el pedido: aún no hay contrato que autorice publicarla. El código de municipio se lee de `_bsc_city_code`, que hoy no existe en el pedido; sin él, el modo con transportadora pasa a revisión (el manual no lo necesita).
- El sondeo del estado de la guía (`poll`) solo corre con contrato; no tiene prueba contra una transportadora real.
- POS04 comprueba que `Module.php` no nombra la transportadora; se cumple porque el adaptador sale de `Delivery::carrier()`. Cuando exista un adaptador real, esa aserción deberá revisarse.
- Sin prueba de navegador ni de WordPress real: los ganchos se verifican por lectura de código y la prueba de cableado.

## Reversión

Dejar `bsc_chat_ship_prepare_on` en `0` (valor por omisión): no se cuelga ningún gancho ni corre el barrido. Las filas `order.shipment*` y las marcas de caso ya escritas se conservan (claves de deduplicación incluidas); un caso abierto se cierra con `Tracking::close_case()`. Para quitar el código, revertir los hunks de `Module.php` y los métodos `ship_*` de `Delivery.php`.

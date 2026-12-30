# POS01 · Guía y avisos de despacho

P3 · Posventa · ola 12 · revisión estándar · trabajo local

## Vigencia de la ficha

**Base histórica cerrada.** El cierre de POS01 acredita su alcance original. Para continuar «Guía y avisos de despacho» revisar [ENV01](ENV01.md) (Preparar despacho y conciliar guía). Reservar únicamente la ficha vigente que corresponda.

**Caso que debe seguir pasando al ampliar esta capacidad.** Dos workers crean una solicitud de guía y un aviso. Un evento viejo no cambia entregado a tránsito.

La especificación de [wp-admin](../INTERFAZ.md) y el [plan de producción](../ROADMAP-PRODUCCION.md) prevalecen. Los apartados siguientes conservan la evidencia y los criterios originales, incluidas referencias a pantallas o comandos de esa etapa.

## Resultado y alcance

Emitir bsc_order_tracking_saved tras guardar guía válida. Releer orden por CRUD y permitir solo enlaces de transportadora verificados. Coordinar aviso existente por correo y borrador para la asesora.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [SALE05](SALE05.md) Confirmación única del pago Wompi
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `admin/bsc-orders-page.php`
- `plugins/bsc-chat/src/Infrastructure/Store/Tracking.php`
- `plugins/bsc-chat/src/Application/Sales/OnTracking.php`
- `plugins/bsc-chat/src/Ports/TrackingLedger.php`
- `plugins/bsc-chat/messages/es_CO/tracking.md`
- `plugins/bsc-chat/tests/integration/POS01.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Una guía repetida origina un evento por huella. Una corrección legítima queda auditada. Recogida y taller sin envío se excluyen.
- [ ] URL externa no autorizada y código vacío no se envían. No declarar entrega por guía, shipped ni completed.
- [ ] Ejecutar el camino normal y el adverso con datos sintéticos. Repetir la suite sin residuos ni dependencia del orden.

## Verificación y entrega

`php plugins/bsc-chat/tests/run.php POS01` con el ejecutor de F02. Si requiere integración, adjuntar además el resultado del entorno aislado. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. Un segundo responsable contrasta el comportamiento con los criterios. Desbloquea [POS02](POS02.md), [POS04](POS04.md).

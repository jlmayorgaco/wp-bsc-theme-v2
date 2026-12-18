# POS06 · Preparación, despacho y transportadora conectada en pruebas

P5 · Posventa · ola 15 · revisión especializada · prueba externa, solo con acceso autorizado

## Resultado y alcance

Solo con contrato y entorno de pruebas disponibles conectar una primera transportadora. Verificar preparación y autorización de bodega antes de solicitar guía y recogida. Conservar ruta manual en ausencia de integración.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS04](POS04.md) Contrato de transportadora y piloto sin despachos
- [POS05](POS05.md) Unificar estado de entrega visible
- [AUTOMATIZACIONES](../../AUTOMATIZACIONES.md), entrega, novedades y atención. [Compra y guía](../../ARQUITECTURA.md).
- [Reglas de ejecución](../AGENTES.md) y [calidad](../CALIDAD.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Store/CarrierAdapter.php`
- `plugins/bsc-chat/src/Application/AfterSales/RequestDispatch.php`
- `plugins/bsc-chat/tests/live/carrier.md`
- `plugins/bsc-chat/tests/live/POS06.php`

El resto se consulta en lectura. Si falta un contrato o hace falta editar otro archivo, registrar la dependencia con el coordinador. Conservar los cambios anteriores en archivos compartidos.

## Criterios de aceptación

- [ ] Con pedido validado, dirección confirmada y revisión cerrada se genera una sola guía de prueba. Consultar, cancelar y conciliar una recogida simulada.
- [ ] Bloqueo por dirección pendiente, doble solicitud y error incierto no despachan. No simular contrato real si no hay API o autorización.
- [ ] Adjuntar entorno, límites, evidencia externa mínima y constancia de que los canales reales permanecen sin cambios.

## Verificación y entrega

Revisión manual autorizada. Seguir [las comprobaciones externas](../CALIDAD.md). Probar primero el bloqueo sin configuración. Ejecutar también `php -l` por cada PHP modificado.

Entregar al revisor el diff limitado, comandos y resultados, riesgo, reversión y cualquier prueba sin ejecutar. El revisor comprueba el límite de confianza o concurrencia afectado antes de integrar. Entrega final de esta línea de trabajo.

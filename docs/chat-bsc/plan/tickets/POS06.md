# POS06 · Preparación, despacho y transportadora conectada en pruebas

R4 · Validación y entornos · ola 43 · revisión especializada · entorno externo con autorización específica

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Solo con contrato y entorno de pruebas disponibles conectar una primera transportadora. Verificar preparación y autorización de bodega antes de solicitar guía y recogida. Conservar ruta manual en ausencia de integración.

Separar cobro, preparación, despacho y entrega. Un caso abierto suspende promociones. Verificar titularidad antes de compartir datos de orden.

## Entradas

- [POS04](POS04.md) Contrato de transportadora y piloto sin despachos
- [POS05](POS05.md) Unificar estado de entrega visible
- [ENV01](ENV01.md) Preparar despacho y conciliar guía
- [STG01](STG01.md) Preparar staging saneado y cerrado
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Store/CarrierAdapter.php`
- `plugins/bsc-chat/src/Application/AfterSales/RequestDispatch.php`
- `plugins/bsc-chat/tests/live/carrier.md`
- `plugins/bsc-chat/tests/live/POS06.php`
- `docs/chat-bsc/evidencia/aceptacion/POS06.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Ports/CarrierGateway.php` y `plugins/bsc-chat/src/Infrastructure/Store/CarrierSandbox.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh POS04`

## Secuencia de trabajo

1. Validar primero bloqueo sin cuenta y con dobles. Registrar entorno, titular, autorización, presupuesto, responsable de parada y alcance antes de usar cualquier servicio.
2. Limitarse a los destinos autorizados y documentar cada efecto. No habilitar producción por el mero hecho de reservar.
3. Documentar el resultado observable para [LAN05](LAN05.md).

## Criterios de aceptación

- [ ] Validar contrato y entorno de cada transportadora aprobada, precio y conciliación de guía con destino sintético.
- [ ] Repetir solicitud incierta primero consulta. Si genera una recogida real o no hay sandbox seguro, mantener guía manual.
- [ ] Con pedido validado, dirección confirmada y revisión cerrada se genera una sola guía de prueba. Consultar, cancelar y conciliar una recogida simulada.
- [ ] Bloqueo por dirección pendiente, doble solicitud y error incierto no despachan. No simular contrato real si no hay API o autorización.
- [ ] Adjuntar entorno, límites, evidencia externa mínima y constancia de que los canales reales permanecen sin cambios.
- [ ] Registrar los límites ensayados, los resultados por entorno y la desactivación o reversión verificada. Ningún caso simulado cuenta como evidencia real.

## Verificación y entrega

- Seguir el protocolo de [pruebas con autorización](../CALIDAD.md). Verificar primero denegación sin acceso. No ejecutar en CI ordinaria.
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/POS06.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Restituir las banderas y permisos del ensayo, reconciliar efectos antes de repetir.

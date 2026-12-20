# CNX04 · Verificar entrega, atender incidencias y pedir reseña

R3 · Operación y fidelización · ola 29 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Conectar entrega a «¿Te llegó?», guía de uso y reseña opcional. Suspender promoción durante incidencia y reflejar evolución en el pedido.

## Entradas

- [ENV01](ENV01.md) Preparar despacho y conciliar guía
- [CNX01](CNX01.md) Resolver hechos reales y programar contactos
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [POS02](POS02.md), [POS03](POS03.md), [MKT04](MKT04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/AfterSales/AskAboutDelivery.php`
- `plugins/bsc-chat/src/Application/AfterSales/RecordDeliveryReply.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CNX04.php`
- `docs/chat-bsc/evidencia/aceptacion/CNX04.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Store/Delivery.php` y `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh POS02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SEG01](SEG01.md), [BI14](BI14.md).

## Criterios de aceptación

- [ ] «No llegó» abre una sola incidencia y detiene encuesta y promociones. «Sí» solo confirma la entrega consultada.
- [ ] Una devolución o baja impide reseña. Solicitud de ayuda conserva hilo y pasa a asesora.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CNX04`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX04.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

# PAGO02 · Contraentrega, cancelación y pago tardío

R1 · Venta y práctica · ola 25 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Resolver confirmación de contraentrega, anticipo configurable, vencimiento y liberación de reserva con reloj de tienda. Marcar pago tardío en revisión.

## Entradas

- [PAGO01](PAGO01.md) Conciliar cobros y devoluciones una sola vez
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [NEG04](NEG04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/ConfirmCod.php`
- `plugins/bsc-chat/src/Application/Sales/CancelCart.php`
- `plugins/bsc-chat/src/Domain/Sales/CodConfirmation.php`
- `plugins/bsc-chat/tests/integration/PAGO02.php`
- `docs/chat-bsc/evidencia/aceptacion/PAGO02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Analytics/ReconcilePayments.php` y `plugins/bsc-chat/src/Infrastructure/AI/MarkdownReplies.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh NEG04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SIM05](SIM05.md), [CNX03](CNX03.md), [ENV01](ENV01.md).

## Criterios de aceptación

- [ ] Confirmación duplicada conserva una reserva. Cancelar dos veces repone una vez. Sin configuración no ofrecer contraentrega.
- [ ] Si se agotó al llegar un pago tardío, detener despacho y abrir caso con conciliación, sin reembolsar a ciegas.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh PAGO02`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/PAGO02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

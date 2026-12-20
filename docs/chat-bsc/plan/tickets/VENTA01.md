# VENTA01 · Confirmación inequívoca ligada a una propuesta

R0 · Atención y protección · ola 13 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Exigir afirmación inequívoca para la última revisión ofrecida a esa identidad. Invalidar al corregir, rechazar, vencer o cambiar el carrito.

Consultar el [contrato de esta entrega](../ASISTENTE.md) y conservar los flujos ya probados.

## Entradas

- [SALE08](SALE08.md) Cierre conversacional con aprobación explícita
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [SALE02](SALE02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Sales/ConfirmSelection.php`
- `plugins/bsc-chat/src/Application/Sales/AssistCheckout.php`
- `plugins/bsc-chat/tests/integration/VENTA01.php`
- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Sales/PrepareLink.php` y `plugins/bsc-chat/src/Application/Sales/ShareLink.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh SALE08`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA02](VENTA02.md).

## Criterios de aceptación

- [ ] Registrar entrada, propuesta y confirmación en orden causal. Una respuesta retrasada no puede publicar la cotización anterior detrás de una nueva aceptación. Repetir con la misma hora y dos trabajadores.
- [ ] «¿Sí?», «Dale?», «Sí 👎» y «Sí ❌» piden aclaración, sin aprobación, enlace ni evento de venta.
- [ ] Tras «No, quiero quitar el tónico» un sí aislado no revive la propuesta. Repetir el sí válido causa un efecto.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

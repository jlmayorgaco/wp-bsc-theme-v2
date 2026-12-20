# VENTA07 · Verificar identidad y pedido exacto

R1 · Venta y práctica · ola 18 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Vincular referencia solicitada con pedido autorizado. Verificar propiedad antes de mostrar estado y solicitar verificación segura en canal anónimo.

## Entradas

- [SALE06](SALE06.md) Identidad comprobada y perfil opcional
- [CON04](CON04.md) Pago, guía, entrega y pedido conectados
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [NEG03](NEG03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Assistant/Tools/OrderTool.php`
- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WooOrders.php`
- `plugins/bsc-chat/tests/integration/VENTA07.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA07.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Sales/VerifyCustomer.php` y `plugins/bsc-chat/src/Http/IdentityController.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh SALE06`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA08](VENTA08.md), [UX13](UX13.md), [CRM04](CRM04.md).

## Criterios de aceptación

- [ ] Sesión 7 pide 5678. Nunca responder por 1234 aunque sea la última compra de la misma cuenta.
- [ ] ID ajeno e inexistente dan salida indistinguible. Sin sesión no mostrar dirección, documento, teléfono ni enlace.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA07`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA07.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

# CNX03 · Conectar reservas y espera de talleres

R3 · Operación y fidelización · ola 26 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Vincular hilo al pedido y horario, validar cupos de grupo, convertir reserva pagada y ofertar plaza liberada por orden.

## Entradas

- [PAGO02](PAGO02.md) Contraentrega, cancelación y pago tardío
- [TAL02](TAL02.md) Reserva por carrito y confirmación del taller
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [TAL01](TAL01.md), [TAL03](TAL03.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Workshops/OnBookingConfirmed.php`
- `plugins/bsc-chat/src/Application/Workshops/NotifySeats.php`
- `plugins/bsc-chat/src/Infrastructure/Store/WorkshopCheckout.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CNX03.php`
- `docs/chat-bsc/evidencia/aceptacion/CNX03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Sales/ConfirmCod.php` y `plugins/bsc-chat/src/Application/Sales/CancelCart.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CON01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [TAL05](TAL05.md).

## Criterios de aceptación

- [ ] Dos pagos por una plaza dejan una reserva y una incidencia pendiente, sin segundo cobro iniciado por bot.
- [ ] Cancelar libera una vez y avisa al siguiente con permiso. No reservar parcialmente un grupo sin aprobación.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CNX03`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

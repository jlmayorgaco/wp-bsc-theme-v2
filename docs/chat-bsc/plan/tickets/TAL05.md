# TAL05 · Registrar asistencia y entregar kit sin duplicar

R3 · Operación y fidelización · ola 27 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Conectar recordatorio configurable, QR de sesión opaco, índice único de asistencia y entrega de kit con autorización.

## Entradas

- [CNX03](CNX03.md) Conectar reservas y espera de talleres
- [DB05](DB05.md) Migraciones pequeñas reanudables y compatibles
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [TAL04](TAL04.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Admin/WorkshopKits.php`
- `plugins/bsc-chat/src/Http/WorkshopPage.php`
- `plugins/bsc-chat/src/Infrastructure/Db/Attendance.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/TAL05.php`
- `docs/chat-bsc/evidencia/aceptacion/TAL05.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Workshops/OnBookingConfirmed.php` y `plugins/bsc-chat/src/Application/Workshops/NotifySeats.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh TAL04`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [SIM07](SIM07.md).

## Criterios de aceptación

- [ ] Repetir escaneo o guardar simultáneo entrega una vez y da estado verificable.
- [ ] QR caducado, de otro taller o una asistente no autorizada nunca revelan la lista ni registran entrega.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh TAL05`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/TAL05.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

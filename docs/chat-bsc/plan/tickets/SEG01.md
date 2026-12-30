# SEG01 · Recuperar compra y recompra sin duplicar

R3 · Operación y fidelización · ola 30 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Distinguir cotización, abandono y pago fallido. Calcular recompra por duración y última línea no devuelta. Cupón solo con regla y tope vigentes.

## Entradas

- [CNX01](CNX01.md) Resolver hechos reales y programar contactos
- [CNX04](CNX04.md) Verificar entrega, atender incidencias y pedir reseña
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT04](OUT04.md), [OUT07](OUT07.md), [MKT02](MKT02.md), [NEG08](NEG08.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/RecoverCart.php`
- `plugins/bsc-chat/src/Application/Outreach/PlanReorder.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/SEG01.php`
- `docs/chat-bsc/evidencia/aceptacion/SEG01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php` y `plugins/bsc-chat/src/Application/AfterSales/AskAboutDelivery.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CON01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [MKT14](MKT14.md).

## Criterios de aceptación

- [ ] Compra completada el mismo minuto cancela ambos seguimientos. Recompra parcial actualiza solo su variante.
- [ ] Incidencia o falta de permiso cancela. Agotado permite aviso voluntario, sin sustitución automática.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh SEG01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEG01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

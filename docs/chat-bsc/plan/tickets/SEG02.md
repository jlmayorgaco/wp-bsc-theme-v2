# SEG02 · Activar reposición y cumpleaños consentidos

R3 · Operación y fidelización · ola 31 · revisión estándar · trabajo local sin red externa

**Agente sugerido** Luna. Requiere una segunda persona o agente para cerrar.

## Resultado y alcance

Unificar aviso por variante y persona y premio anual por fecha mínima. Comprobar stock y consentimiento al ejecutar y conciliar acuse antes de marcar.

## Entradas

- [CNX01](CNX01.md) Resolver hechos reales y programar contactos
- [CRM05](CRM05.md) Puntos, regalos, encargos y apartado en tienda
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT05](OUT05.md), [OUT06](OUT06.md), [MKT05](MKT05.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Outreach/NotifyRestock.php`
- `plugins/bsc-chat/src/Application/Outreach/NotifyInterested.php`
- `plugins/bsc-chat/src/Application/Outreach/BirthdayOffer.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/SEG02.php`
- `docs/chat-bsc/evidencia/aceptacion/SEG02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php` y `plugins/bsc-chat/src/Application/Loyalty/TakeSpecialOrder.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OUT05`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [MKT14](MKT14.md).

## Criterios de aceptación

- [ ] Repetición de stock y doble cron de cumpleaños generan un contacto elegible y un premio anual como máximo.
- [ ] Probar 29 de febrero, retiro de permiso y rechazo del proveedor. Sin política aprobada dejar pendiente con razón.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh SEG02`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/SEG02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

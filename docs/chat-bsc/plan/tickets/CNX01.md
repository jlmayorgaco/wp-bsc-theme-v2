# CNX01 · Resolver hechos reales y programar contactos

R3 · Operación y fidelización · ola 28 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Componer consentimiento por fin, última compra, agenda, canal y cumpleaños mínimo desde fuentes existentes. Revalidar al despachar con reloj de tienda.

## Entradas

- [BAJA01](BAJA01.md) Dar prioridad al retiro de permiso
- [CAN03](CAN03.md) Evitar envíos tardíos tras toma o pausa
- [OPS09](OPS09.md) Medir salud y recuperar cola estancada
- [OUT02](OUT02.md) Motor de contacto y agenda cancelable
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT01](OUT01.md), [OUT08](OUT08.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Store/ContactFactsAdapter.php`
- `plugins/bsc-chat/src/Application/Outreach/ScheduleFollowup.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CNX01.php`
- `plugins/bsc-chat/src/Application/Outreach/RecoverCart.php`
- `plugins/bsc-chat/src/Domain/Outreach/ContactPolicy.php`
- `plugins/bsc-chat/tests/integration/OUT04.php`
- `docs/chat-bsc/evidencia/aceptacion/CNX01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php` y `plugins/bsc-chat/src/Application/Outreach/WithdrawConsent.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OUT02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CRM04](CRM04.md), [CNX04](CNX04.md), [SEG01](SEG01.md), [SEG02](SEG02.md), [MKT14](MKT14.md).

## Criterios de aceptación

- [ ] Reprocesar el mismo evento no duplica la tarea. Baja posterior o compra nueva cancela aun con worker en curso.
- [ ] Dato desconocido bloquea con motivo. Ningún envío real en simulación.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CNX01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CNX01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

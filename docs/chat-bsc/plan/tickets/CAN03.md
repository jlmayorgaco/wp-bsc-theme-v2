# CAN03 · Evitar envíos tardíos tras toma o pausa

R2 · Canales y asistencia · ola 26 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Comprobar generación, vigencia, cuenta y autorización justo antes de enviar. Separar error permanente, temporal e incierto y reconciliar antes de repetir.

Consultar el [contrato de esta entrega](../CANALES.md) y conservar los flujos ya probados.

## Entradas

- [CAN02](CAN02.md) Conectar Instagram con identidad propia
- [SEC04](SEC04.md) Purgar datos al perder permisos durante la sesión
- [META07](META07.md) Entregar con protección de generación
- [MSG02](MSG02.md) Ordenar ráfagas y conservar la versión que se respondió
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [IN01](IN01.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Inbox/DeliverMessage.php`
- `plugins/bsc-chat/src/Infrastructure/Db/MessageDeliveryStore.php`
- `plugins/bsc-chat/tests/integration/CAN03.php`
- `docs/chat-bsc/evidencia/aceptacion/CAN03.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Infrastructure/Meta/Instagram.php` y `plugins/bsc-chat/src/Infrastructure/Meta/EventCodec.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh META07`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CAN04](CAN04.md), [CAN05](CAN05.md), [IA29](IA29.md), [OPS09](OPS09.md), [CNX01](CNX01.md), [QA02](QA02.md).

## Criterios de aceptación

- [ ] Reevaluar el permiso justo antes del transporte. Ensayar vencimiento entre redacción y envío, baja fuera del chat, pausa por cuenta, toma humana y plantilla retirada. El cambio bloquea también el reintento programado.
- [ ] Tomar o pausar entre generación y entrega cancela la respuesta del bot. Dos workers compiten y solo uno entrega.
- [ ] 429 reprograma con límite. Timeout aplicado queda en conciliación. Repetir acuse no abre otro turno.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CAN03`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CAN03.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

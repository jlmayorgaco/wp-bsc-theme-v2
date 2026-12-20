# CAN01 · Conectar WhatsApp mediante transporte inyectado

R2 · Canales y asistencia · ola 24 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Resolver cuenta y transporte por entorno. Validar reto, firma y evento antes del acuse. Encolar por clave de proveedor y procesar fuera de HTTP con transporte falso.

Consultar el [contrato de esta entrega](../CANALES.md) y conservar los flujos ya probados.

## Entradas

- [SUP02](SUP02.md) Mostrar el alcance exacto del interruptor
- [SEC02](SEC02.md) Secretos protegidos y rotación verificable
- [META03](META03.md) Adaptador de WhatsApp
- [META05](META05.md) Ingreso confirmado y procesamiento ordenado
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [META01](META01.md), [META02](META02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Infrastructure/Meta/WhatsApp.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/Transport.php`
- `plugins/bsc-chat/src/Module.php`
- `plugins/bsc-chat/tests/integration/CAN01.php`
- `plugins/bsc-chat/src/Http/WebhookController.php`
- `plugins/bsc-chat/src/Http/MetaEndpoints.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/GraphHttp.php`
- `plugins/bsc-chat/src/Infrastructure/Meta/Signature.php`
- `plugins/bsc-chat/src/Http/Routes.php`
- `docs/chat-bsc/evidencia/aceptacion/CAN01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/app/src/shell/Header.jsx` y `plugins/bsc-chat/app/src/shell/InboxControls.jsx`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh META03`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [CAN02](CAN02.md).

## Criterios de aceptación

- [ ] Arrancar el módulo y registrar la ruta pública de WhatsApp con GET y POST. Probar reto, firma sobre bytes originales, lote repetido y número ajeno. La petición de texto sale a un transporte HTTP inyectado e interceptado. Guardar ID de proveedor y verificar estado posterior.
- [ ] Evento repetido crea un turno y una salida. Acuses enviados, entregados y leídos fuera de orden no retroceden.
- [ ] Sin clave, cuenta desconocida, pausa o timeout incierto corta salida. Dejar adaptador real apagado.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh CAN01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/CAN01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

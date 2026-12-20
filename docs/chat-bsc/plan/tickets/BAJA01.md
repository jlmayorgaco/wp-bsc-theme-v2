# BAJA01 · Dar prioridad al retiro de permiso

R0 · Atención y protección · ola 6 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Normalizar variantes de baja en español y grabar finalidad y canal antes de clasificar o responder. Revalidar en cola.

Consultar el [contrato de esta entrega](../ASISTENTE.md) y conservar los flujos ya probados.

## Entradas

- [OUT01](OUT01.md) Permisos, retiro y supresión por finalidad
- [IA02](IA02.md) Reglas locales de seguridad e intención
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [OUT02](OUT02.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php`
- `plugins/bsc-chat/src/Application/Outreach/WithdrawConsent.php`
- `plugins/bsc-chat/tests/integration/BAJA01.php`
- `docs/chat-bsc/evidencia/aceptacion/BAJA01.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Domain/Outreach/Consent.php` y `plugins/bsc-chat/src/Application/Outreach/RecordConsent.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh OUT01`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA02](VENTA02.md), [IA32](IA32.md), [CNX01](CNX01.md).

## Criterios de aceptación

- [ ] Probar «porfa no me escriban más», «STOP 🙏» y «no me manden más promos», variantes con tildes y mayúsculas y un control positivo que sí desea recibir información. No enviar una promoción ya en cola tras la baja.
- [ ] «Porfa no me escriban más», «No me vuelvan a escribir, por favor» y «No me manden más promos» suprimen promoción incluso ya programada.
- [ ] Un duplicado no reactiva. «No quiero ese serum» descarta el artículo sin inventar una baja general.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh BAJA01`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/BAJA01.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.

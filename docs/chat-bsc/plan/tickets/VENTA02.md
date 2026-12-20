# VENTA02 · Respetar negación, riesgo y temas ajenos

R1 · Venta y práctica · ola 16 · revisión especializada · trabajo local sin red externa

**Agente sugerido** Sonnet. Exige revisión independiente del límite afectado antes de integrar.

## Resultado y alcance

Evaluar baja, riesgo y ayuda humana antes de venta. Separar negación y pregunta de intención transaccional en asistente local y coordinador.

Consultar el [contrato de esta entrega](../ASISTENTE.md) y conservar los flujos ya probados.

## Entradas

- [BAJA01](BAJA01.md) Dar prioridad al retiro de permiso
- [VENTA01](VENTA01.md) Confirmación inequívoca ligada a una propuesta
- [IA08](IA08.md) Coordinador de turno supervisado
- [CON02](CON02.md) Asistente simulado y herramientas conectadas
- Como referencia, sin volver a ejecutar la ficha histórica, consultar [IA01](IA01.md), [IA06](IA06.md).
- [Plan y decisiones](../ROADMAP-PRODUCCION.md) · [Reglas de trabajo](../AGENTES.md) · [Calidad](../CALIDAD.md) · [Escenarios](../SIMULACION.md) · [Hallazgos por rol](../PRUEBAS-ADVERSARIALES.md).

## Archivos propios

- `plugins/bsc-chat/src/Application/Assistant/ProcessTurn.php`
- `plugins/bsc-chat/src/Infrastructure/AI/SimulatedAssistant.php`
- `plugins/bsc-chat/src/Domain/Assistant/AssistantPolicy.php`
- `plugins/bsc-chat/tests/integration/VENTA02.php`
- `docs/chat-bsc/evidencia/aceptacion/VENTA02.md`

Estas rutas delimitan el cambio. Si una pieza aún no existe, buscar primero su equivalente y acordar cualquier cambio de reserva en el tablero. No ampliar el alcance a otras integraciones.

## Referencias de implementación y pruebas de base

Antes de cambiar contratos, inspeccionar en lectura `plugins/bsc-chat/src/Application/Assistant/ActionRegistry.php` y `plugins/bsc-chat/src/Infrastructure/AI/LocalRules.php`. Repetir esta cobertura existente antes y después del cambio. Es complementaria a los criterios propios.

- `bash tools/chat-test.sh CON02`

## Secuencia de trabajo

1. Preparar un caso mínimo repetible con semilla fija y reloj controlado. Anotar el resultado inicial, incluso si el comportamiento ya existe.
2. Mantener las decisiones en PHP y las dependencias externas detrás de puertos. Probar el caso de uso y su conexión efectiva, sin credenciales ni cambios en tienda.
3. Documentar el resultado observable para [VENTA03](VENTA03.md), [IA26](IA26.md).

## Criterios de aceptación

- [ ] Centralizar la regla de riesgo antes de cotizar en los caminos local, simulado y de IA. «Estoy tomando roacután, quiero el protector» deriva sin vender ni diagnosticar. «No quiero comprar el aceite» no se convierte en pedido.
- [ ] «No quiero comprar el aceite», «No me envíen el enlace de pago» y «No quiero cambiar mi dirección» dejan bolsa y pedido intactos.
- [ ] «2+2» y «programa Python» redirigen a tienda sin ocupar cola. Compra con reacción adversa deriva sin cotizar.
- [ ] Repetir desde un estado limpio y después de una interrupción. El resultado es trazable, sin efectos duplicados ni secretos o datos personales en la evidencia.

## Verificación y entrega

- `bash tools/chat-test.sh VENTA02`
- `node docs/chat-bsc/plan/tablero.cjs check` y `git diff --check`. Ejecutar `php -l` por cada PHP tocado.

Adjuntar a `docs/chat-bsc/evidencia/aceptacion/VENTA02.md` versión, pasos, resultados observados frente a esperados, límites sin verificar y reversión. Desactivar el cambio y volver a la implementación anterior conservando claves de deduplicación y datos ya confirmados.
